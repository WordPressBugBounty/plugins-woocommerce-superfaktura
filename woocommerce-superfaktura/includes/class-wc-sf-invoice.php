<?php
/**
 * SuperFaktúra WooCommerce Invoice Generation.
 *
 * @package SuperFaktúra WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * WC_SF_Invoice class.
 */
class WC_SF_Invoice {

	/**
	 * API log status of a document not created, because the order has no stored VAT percentages that the plugin
	 * could rely on.
	 */
	const LOG_STATUS_NO_TAX_PERCENT = 991;

    /**
     * Instance of WC_SuperFaktura.
     *
     * @var WC_SuperFaktura
     */
    private $wc_sf;

    /**
     * Constructor.
     *
     * @param WC_SuperFaktura $wc_sf Instance of WC_SuperFaktura.
     */
    public function __construct( $wc_sf ) {
        $this->wc_sf = $wc_sf;
    }

	/**
	 * Check if invoices can be regenerated.
	 *
	 * @param WC_Order $order Order.
	 */
	public function sf_can_regenerate( $order ) {
		$can_regenerate = true;

		if ( 'completed' === $order->get_status() ) {
			$can_regenerate = false;
		}

		if ( 'processing' === $order->get_status() && 'cod' !== $order->get_payment_method() ) {
			$can_regenerate = false;
		}

		// An invoice sent via Peppol (eFaktúra) is corrected by a credit note only.
		if ( $this->wc_sf->peppol->is_locked( $order, $order->get_meta( 'wc_sf_internal_regular_id', true ) ) ) {
			$can_regenerate = false;
		}

		/**
		 * Filters whether the documents of an order can be regenerated.
		 *
		 * By default they cannot once the order is completed, or processing with another payment method than cash on delivery,
		 * or once the invoice was sent via Peppol (eFaktúra). A document sent via Peppol is never edited, whatever this returns.
		 * When this returns false, an existing document is not replaced and the regenerate link is hidden.
		 *
		 * @since 1.11.9
		 *
		 * @param bool     $can_regenerate Whether the documents can be regenerated.
		 * @param WC_Order $order          Order.
		 */
		return apply_filters( 'sf_can_regenerate', $can_regenerate, $order );
	}



	/**
	 * Credit notes of the order's refunds, created when credit notes for refunds are on.
	 *
	 * Kept in the order, not in the refund, so a credit note stays listed when its refund is deleted.
	 *
	 * @param WC_Order $order Order.
	 * @return array Refund ID => array with 'id' (SuperFaktura ID), 'number' and 'pdf'.
	 */
	public static function get_refund_credit_notes( $order ) {
		$credit_notes = $order->get_meta( 'wc_sf_refund_credit_notes', true );

		return is_array( $credit_notes ) ? $credit_notes : array();
	}

	/**
	 * Refunds of the order that still need a credit note: those without one, none once the whole invoice is credited.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order_Refund[]
	 */
	public static function get_refunds_without_credit_note( $order ) {
		if ( $order->get_meta( 'wc_sf_internal_cancel_id', true ) ) {
			return array();
		}

		$credit_notes = self::get_refund_credit_notes( $order );

		return array_filter(
			$order->get_refunds(),
			function( $refund ) use ( $credit_notes ) {
				return ! isset( $credit_notes[ $refund->get_id() ] );
			}
		);
	}



	/**
	 * ID of the invoice SuperFaktura issued from a paid proforma invoice.
	 *
	 * @param mixed $proforma Proforma invoice from /invoices/view.
	 * @return string|null Invoice ID, or null when the proforma is not paid or has no such invoice.
	 */
	private function paid_proforma_invoice_id( $proforma ) {
		if ( ! is_object( $proforma ) || ! isset( $proforma->Invoice ) || 'proforma' !== ( $proforma->Invoice->type ?? '' ) || 3 != ( $proforma->Invoice->status ?? 0 ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			return null;
		}

		$invoice_id = null;
		foreach ( isset( $proforma->RelatedItems ) ? (array) $proforma->RelatedItems : array() as $related_item ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( isset( $related_item->Invoice->id ) && 'regular' === ( $related_item->Invoice->type ?? '' ) && empty( $related_item->Invoice->tax_document ) ) {
				$invoice_id = (string) $related_item->Invoice->id;
			}
		}

		return $invoice_id;
	}



	/**
	 * Create the lock file of setting Prevent document duplicity.
	 *
	 * @param string $lock_file Path of the lock file.
	 * @return resource Handle of the created lock file.
	 * @throws Exception When the lock exists (a concurrent request holds it) or cannot be created.
	 */
	private function acquire_document_lock( $lock_file ) {
		// An existing lock is the expected outcome for a concurrent request, not an error worth a PHP warning.
		error_clear_last();
		$fp = @fopen( $lock_file, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $fp ) {
			return $fp;
		}

		// The error of fopen(), read before file_exists() can replace it (a warning outside open_basedir). "File exists":
		// the lock existed, even if the concurrent request has removed it since.
		$error = error_get_last();
		if ( false !== strpos( (string) ( $error['message'] ?? '' ), 'File exists' ) || @file_exists( $lock_file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			throw new Exception( __( 'Request failed because of concurrency check.', 'woocommerce-superfaktura' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- written to the API log, escaped when shown.
		}

		// E.g. a temporary directory that is not writable or outside open_basedir. Not reported as a concurrent request.
		// The text matches WC_SuperFaktura::LOG_LOCK_FAILED_PATTERN.
		throw new Exception( sprintf( 'Lock file %s of setting Prevent document duplicity could not be created: %s', $lock_file, $error['message'] ?? 'unknown error' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- written to the API log, escaped when shown.
	}

	/**
	 * Stop creating or editing a document because a check in SuperFaktura failed, and log why.
	 *
	 * Going on without the check could create the document twice or double its items.
	 *
	 * @param WC_Order  $order   Order.
	 * @param string    $type    Document type.
	 * @param WC_SF_Api $api     API client that made the failed request.
	 * @param string    $context What could not be checked, for the API log.
	 * @return WP_Error
	 */
	private function document_check_failed( $order, $type, $api, $context ) {
		$error = $api->getLastError();
		$this->wc_sf->wc_sf_log(
			array(
				'order_id'         => $order->get_id(),
				'document_type'    => $type,
				'request_type'     => 'create',
				'response_status'  => (int) ( $error['status'] ?? 999 ),
				'response_message' => $context . ': ' . (string) ( $error['message'] ?? '' ),
			)
		);

		return new WP_Error( 'check_failed', __( 'The document was not created or changed, because the plugin could not check its current state in SuperFaktura. Try again later.', 'woocommerce-superfaktura' ) );
	}



	/**
	 * SuperFaktura API credentials for the documents of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array Credentials, empty when the plugin settings apply.
	 */
	public function get_order_api_credentials( $order ) {
		/**
		 * Filters the SuperFaktura API credentials used for the documents of an order.
		 *
		 * Lets one shop invoice into more SuperFaktura accounts or companies. Each key that is missing is taken
		 * from the plugin settings.
		 *
		 * @since 1.10.4
		 *
		 * @param array    $credentials API credentials, empty by default. Keys: woocommerce_sf_email,
		 *                              woocommerce_sf_apikey, woocommerce_sf_company_id, woocommerce_sf_lang
		 *                              ('sk', 'cz' or 'at') and woocommerce_sf_sandbox ('yes' or 'no').
		 * @param WC_Order $order       Order.
		 */
		$credentials = apply_filters( 'sf_order_api_credentials', array(), $order );

		return is_array( $credentials ) ? $credentials : array();
	}



	/**
	 * Whether the plugin asks SuperFaktura to add a cash rounding item to a document of the order: cash on delivery
	 * with the rounding setting on. A credit note of refunds totals exactly the refunded amounts, so it gets none.
	 *
	 * @param WC_Order $order     Order.
	 * @param bool     $is_refund Whether the document is a credit note of refunds (of one refund, or of the whole
	 *                            order with refunds).
	 * @return bool
	 */
	public function asks_cash_rounding( $order, $is_refund ) {
		return ! $is_refund
			&& 'cod' === get_option( 'woocommerce_sf_gateway_' . $order->get_payment_method() )
			&& 'yes' === get_option( 'woocommerce_sf_cod_add_rounding_item', 'no' );
	}



	/**
	 * Generate or update an invoice.
	 *
	 * @param WC_Order             $order        Order.
	 * @param string               $type         Invoice type.
	 * @param bool                 $force_create Force creation of new invoice.
	 * @param WC_Order_Refund|null $refund       Refund for a credit note of one refund only (type 'cancel').
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function generate_invoice( $order, $type, $force_create = false, $refund = null ) {

		if ( 'cancel' !== $type ) {
			$refund = null;
		}

		// When credit notes for refunds are on, an issued credit note is never edited: each change gets a new one.
		$auto_credit_notes = 'cancel' === $type && $this->wc_sf->auto_credit_notes();

		/**
		 * Filters whether to skip creating or updating a document of the order.
		 *
		 * Return true to create no document of any type for this order.
		 *
		 * @since 1.9.63
		 *
		 * @param bool     $skip_invoice Whether to skip the document. Default false.
		 * @param WC_Order $order        Order.
		 */
		$skip_invoice = apply_filters( 'sf_skip_invoice', false, $order );
		if ( $skip_invoice ) {
			return false;
		}

		// A retry after a failed request first looks for the document SuperFaktura may have created anyway. Creating it
		// another way before that could create it twice. The retries end within two hours, so an older record is left
		// over (e.g. a deleted scheduled action) and blocks nothing.
		$retry_match = $refund || $force_create ? null : $order->get_meta( 'wc_sf_' . $type . '_retry_match', true );
		if ( is_array( $retry_match ) && time() - (int) ( $retry_match['sent_at'] ?? 0 ) < 6 * HOUR_IN_SECONDS ) {
			return new WP_Error( 'retry_pending', __( 'The previous attempt to create the document failed. A retry is scheduled. It first checks in SuperFaktura whether the document was created and creates it only if it was not. Wait for the retry.', 'woocommerce-superfaktura' ) );
		}

		// VAT rates of the order. Without them every item would go at 0 %.
		$tax_rates = $this->get_order_tax_rates( $order );
		if ( is_wp_error( $tax_rates ) ) {
			$this->wc_sf->wc_sf_log(
				array(
					'order_id'         => $order->get_id(),
					'document_type'    => $type,
					'request_type'     => 'create',
					'response_status'  => self::LOG_STATUS_NO_TAX_PERCENT,
					'response_message' => $tax_rates->get_error_data(),
				)
			);
			$order->add_order_note( $tax_rates->get_error_message() );
			return $tax_rates;
		}

		try {

			$api = $this->wc_sf->sf_api( $this->get_order_api_credentials( $order ) );

			if ( $refund ) {
				if ( ! $force_create && isset( self::get_refund_credit_notes( $order )[ $refund->get_id() ] ) ) {
					return new WP_Error( 'duplicate_document', __( 'Document was not created, because it already exists.', 'woocommerce-superfaktura' ) );
				}

				$sf_id = null;
				$edit  = false;
			} elseif ( $force_create ) {
				$sf_id = null;
				$edit = false;
			} else {
				$sf_id = $order->get_meta( 'wc_sf_internal_' . $type . '_id', true );

				$edit = false;
				if ( ! empty( $sf_id ) ) {

					if ( $this->wc_sf->peppol->is_locked( $order, $sf_id ) ) {
						return new WP_Error( 'peppol_sent', __( 'Document was not changed, because it was sent via Peppol (eFaktúra). It can be corrected by a credit note only.', 'woocommerce-superfaktura' ) );
					}

					$old_invoice_exists = true;
					$old_invoice        = $api->invoice( $sf_id );
					if ( empty( $old_invoice ) ) {
						$error = $api->getLastError();
						if ( isset( $error['status'] ) && 404 === (int) $error['status'] ) {
							$old_invoice_exists = false;
						} else {
							// Without the document it is not known whether to edit it or create a new one.
							return $this->document_check_failed( $order, $type, $api, sprintf( 'Document %s could not be loaded', $sf_id ) );
						}
					}

					if ( $old_invoice_exists ) {
						if ( $auto_credit_notes || ! $this->sf_can_regenerate( $order ) ) {
							return new WP_Error( 'duplicate_document', __( 'Document was not created, because it already exists.', 'woocommerce-superfaktura' ) );
						}

						// It may have been sent via Peppol directly in SuperFaktura.
						if ( $this->wc_sf->peppol->is_sent_in_superfaktura( $order, $sf_id ) ) {
							return new WP_Error( 'peppol_sent', __( 'Document was not changed, because it was sent via Peppol (eFaktúra). It can be corrected by a credit note only.', 'woocommerce-superfaktura' ) );
						}

						$cleaned = $this->wc_sf->sf_clean_invoice_items( $sf_id, $api );
						if ( is_wp_error( $cleaned ) ) {
							// The edit would add the new items next to the old ones that are still there.
							return $this->document_check_failed( $order, $type, $api, $cleaned->get_error_message() );
						}
						if ( false === $cleaned ) {
							return new WP_Error( 'regeneration_refused', __( 'Document was not regenerated, because replacing its items was refused.', 'woocommerce-superfaktura' ) );
						}
						$edit = true;
					}
				}
			}

			if ( 'yes' === get_option( 'woocommerce_sf_prevent_concurrency', 'no' ) ) {
				// The site part keeps e-shops on one server, whose order IDs overlap, from blocking each other. It does not
				// use home_url(), which multilingual plugins change per request.
				$lock_file = get_temp_dir() . sprintf( 'lock_%s_%s_%s_%s', substr( md5( ABSPATH . get_current_blog_id() ), 0, 8 ), $order->get_id(), $type . ( $refund ? '_' . $refund->get_id() : '' ), date( 'YmdHi' ) );
				$fp = $this->acquire_document_lock( $lock_file );
			}

			// A missed payment notification, or a proforma invoice marked as paid directly in SuperFaktura, leaves the
			// order without the invoice SuperFaktura issued from the proforma. Attach that invoice instead of creating
			// a second one. The proforma is loaded here instead of below, so this costs no extra API request.
			$proforma_loaded = false;
			if ( 'regular' === $type && ! $force_create && ! $edit ) {
				$sf_proforma_id = $order->get_meta( 'wc_sf_internal_proforma_id', true );
				if ( $sf_proforma_id ) {
					$proforma        = $api->invoice( $sf_proforma_id );
					$proforma_loaded = true;
					$proforma_error  = $api->getLastError();
					if ( empty( $proforma ) && 404 !== (int) ( $proforma_error['status'] ?? 0 ) ) {
						// SuperFaktura may have issued the invoice from the paid proforma, so creating one could make a second.
						if ( isset( $fp ) && $fp ) {
							fclose( $fp );
							unlink( $lock_file );
							$fp = null;
						}

						$failed = $this->document_check_failed( $order, $type, $api, sprintf( 'Proforma invoice %s could not be loaded', $sf_proforma_id ) );

						// A failed connection is retried like a failed request to create the document. Nothing was sent,
						// so the retry finds nothing and creates the invoice.
						if ( ! isset( $_GET[ 'sf_invoice_' . $type . '_create' ] ) && 'yes' === get_option( 'woocommerce_sf_retry_failed_api_calls', 'no' ) && 501 === (int) ( $proforma_error['status'] ?? 0 ) ) {
							$this->wc_sf->retry_generate_invoice_schedule(
								$order,
								$type,
								array(
									'order_no'    => (string) $order->get_order_number(),
									'type'        => $type,
									'sequence_id' => (string) get_option( 'woocommerce_sf_invoice_sequence_id', '' ),
									'sent_at'     => time(),
								)
							);
						}

						return $failed;
					}
					$related_id = $this->paid_proforma_invoice_id( $proforma );
					if ( $related_id ) {
						$attached = $this->wc_sf->attach_regular_invoice( $order, $related_id, $api );

						if ( isset( $fp ) && $fp ) {
							fclose( $fp );
							unlink( $lock_file );
							$fp = null;
						}

						if ( ! $attached ) {
							// Creating a new invoice now would make the duplicate this is meant to prevent.
							$error = $api->getLastError();
							$this->wc_sf->wc_sf_log(
								array(
									'order_id'         => $order->get_id(),
									'document_type'    => $type,
									'request_type'     => 'create',
									'response_status'  => (int) ( $error['status'] ?? 999 ),
									'response_message' => sprintf( 'Invoice %s issued from the paid proforma invoice could not be loaded: %s', $related_id, (string) ( $error['message'] ?? '' ) ),
								)
							);

							return new WP_Error( 'attach_failed', __( 'The invoice SuperFaktura issued from the paid proforma invoice could not be attached to the order. Try again later.', 'woocommerce-superfaktura' ) );
						}

						$order = wc_get_order( $order->get_id() );
						$order->add_order_note(
							sprintf(
								// Translators: %s Invoice number.
								__( 'Invoice %s, which SuperFaktura issued from the paid proforma invoice, was attached to the order instead of creating a new one.', 'woocommerce-superfaktura' ),
								$order->get_meta( 'wc_sf_regular_invoice_number', true )
							)
						);

						return true;
					}
				}
			}

			/* CLIENT DATA */

			$client_data = $this->get_client_data( $order );

			$api->setClient( $client_data );

			/* INVOICE DATA */

			$delivery_type = null;
			$shipping_methods = $order->get_shipping_methods();
			if ( !empty( $shipping_methods ) ) {
				$shipping_method  = reset( $shipping_methods );
				if ( class_exists( 'WC_Shipping_Zones' ) ) {
					$delivery_type = get_option( 'woocommerce_sf_shipping_' . $shipping_method['method_id'] . ':' . $shipping_method['instance_id'] );
				} else {
					$delivery_type = get_option( 'woocommerce_sf_shipping_' . $shipping_method['method_id'] );
				}
			}

			$set_invoice_data = array(
				'invoice_currency' => $order->get_currency(),
				'payment_type'     => get_option( 'woocommerce_sf_gateway_' . $order->get_payment_method() ),
				'delivery_type'    => $delivery_type,
				'rounding'         => get_option( 'woocommerce_sf_rounding', ( wc_prices_include_tax() ) ? 'item_ext' : 'item' ),
				'issued_by'        => get_option( 'woocommerce_sf_issued_by' ),
				'issued_by_phone'  => get_option( 'woocommerce_sf_issued_phone' ),
				'issued_by_web'    => get_option( 'woocommerce_sf_issued_web' ),
				'issued_by_email'  => get_option( 'woocommerce_sf_issued_email' ),
				'internal_comment' => $order->get_customer_note(),
				'order_no'         => $order->get_order_number(),
			);

			// A credit note of refunds totals exactly the refunded amounts.
			if ( $this->asks_cash_rounding( $order, $refund || ( 'cancel' === $type && $order->get_refunds() ) ) ) {
				$set_invoice_data['add_rounding_item'] = true;
			}

			/* document relations */
			switch ( $type ) {
				case 'regular':
					$sf_proforma_id = $order->get_meta( 'wc_sf_internal_proforma_id', true );
					if ( $sf_proforma_id ) {
						$set_invoice_data['proforma_id'] = $sf_proforma_id;

						if ( ! $proforma_loaded ) {
							$proforma = $api->invoice( $set_invoice_data['proforma_id'] );
						}
					}
					break;

				case 'cancel':
					$sf_invoice_id = $order->get_meta( 'wc_sf_internal_regular_id', true );
					if ( $sf_invoice_id ) {
						$set_invoice_data['parent_id'] = $sf_invoice_id;
					}
					break;
			}

			/* sequence */
			switch ( $type ) {
				case 'proforma':
					$set_invoice_data['sequence_id'] = get_option( 'woocommerce_sf_proforma_invoice_sequence_id' );
					break;

				case 'regular':
					$set_invoice_data['sequence_id'] = get_option( 'woocommerce_sf_invoice_sequence_id' );
					break;

				case 'cancel':
					$set_invoice_data['sequence_id'] = get_option( 'woocommerce_sf_cancel_sequence_id' );
					break;
			}

			/* logo */
			$set_invoice_data['logo_id'] = get_option( 'woocommerce_sf_logo_id' );

			/* bank account */
			$bank_account_id = get_option( 'woocommerce_sf_bank_account_id', null );
			if ( $bank_account_id ) {
				$set_invoice_data['bank_accounts'] = array(
					array( 'id' => $bank_account_id ),
				);
			}

			/* create date */
			if ( 'yes' === get_option( 'woocommerce_sf_created_date_as_order' ) ) {
				$set_invoice_data['created'] = (string) $order->get_date_created();
			}

			/* variable symbol */
			switch ( get_option( 'woocommerce_sf_variable_symbol' ) ) {

				case 'invoice_nr':
					if ( isset( $old_invoice ) && isset( $old_invoice->Invoice ) ) {
						$set_invoice_data['variable'] = $old_invoice->Invoice->invoice_no_formatted_raw;
					}
					break;

				case 'invoice_nr_match':
					if ( 'proforma' == $type && isset( $old_invoice ) && isset( $old_invoice->Invoice ) ) {
						$set_invoice_data['variable'] = $old_invoice->Invoice->invoice_no_formatted_raw;
					}

					if ( 'regular' === $type && isset( $proforma ) && isset( $proforma->Invoice ) ) {
						$set_invoice_data['variable'] = $proforma->Invoice->variable;
					}
					break;

				case 'order_nr':
					$set_invoice_data['variable'] = $order->get_order_number();
					break;
			}

			/* delivery date */
			switch ( get_option( 'woocommerce_sf_delivery_date_value', 'invoice_created' ) ) {

				case 'invoice_created':
					// Do nothing, SuperFaktura API will use invoice creation date by default.
					break;

				case 'order_paid':
					$delivery_date = $order->get_date_paid();
					if ( $delivery_date ) {
						$set_invoice_data['delivery'] = $delivery_date->date( 'Y-m-d' );
					}
					break;

				case 'order_created':
					$delivery_date = $order->get_date_created();
					if ( $delivery_date ) {
						$set_invoice_data['delivery'] = $delivery_date->date( 'Y-m-d' );
					}
					break;

				case 'none':
					$set_invoice_data['delivery'] = -1;
					break;

			}

			// A credit note is issued today and its delivery date is the day of the correction (the refund), whatever
			// the order dates settings say: the date decides the tax period of the correction.
			if ( $auto_credit_notes ) {
				$correction_date              = $refund ? $refund->get_date_created() : null;
				$set_invoice_data['created']  = current_time( 'Y-m-d' );
				$set_invoice_data['delivery'] = $correction_date ? $correction_date->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
			}

			/* reverse charge */
			// The flag is tax data, so it does not depend on the comments setting below. Only its text is a comment.
			$vat_transfer = ( $client_data['ic_dph'] && WC()->countries->get_base_country() !== $order->get_billing_country() ) || ( in_array( WC()->countries->get_base_country(), array( 'SK', 'CZ' ), true ) && $order->get_billing_country() && ! in_array( $order->get_billing_country(), $this->wc_sf->eu_countries, true ) );
			if ( $vat_transfer ) {
				$set_invoice_data['vat_transfer'] = 1;
			} elseif ( $edit ) {
				$set_invoice_data['vat_transfer'] = 0;
			}

			/* comment */
			if ( 'yes' === get_option( 'woocommerce_sf_comments' ) ) {
				$comment_parts = array();

				if ( 'yes' === get_option( 'woocommerce_sf_comment_add_proforma_payment', 'no' ) && isset( $proforma ) && isset( $proforma->Invoice ) && 1 != $proforma->Invoice->status ) {
					$comment_parts[] = sprintf(
						// Translators: %1$s Invoice number, %2$s Payment date.
						__( 'Paid with proforma invoice %1$s on %2$s.', 'woocommerce-superfaktura' ),
						$proforma->Invoice->invoice_no_formatted,
						date( 'j.n.Y', strtotime( $proforma->Invoice->paydate ) )
					);
				}

				if ( $vat_transfer ) {
					$sf_tax_liability = get_option( 'woocommerce_sf_tax_liability' );
					if ( $sf_tax_liability ) {
						$comment_parts[] = $sf_tax_liability;
					}
				}

				$sf_comment = get_option( 'woocommerce_sf_comment' );
				if ( $sf_comment ) {
					$comment_parts[] = $sf_comment;
				}

				if ( 'yes' === get_option( 'woocommerce_sf_comment_add_order_note' ) ) {
					$customer_note = $order->get_customer_note();
					if ( $customer_note ) {
						$comment_parts[] = $customer_note;
					}
				}

				$set_invoice_data['comment'] = implode( "\r\n\r\n", $comment_parts );
			}

			// The reason for the correction belongs on the credit note (required in the Czech Republic).
			if ( 'cancel' === $type ) {
				if ( $refund ) {
					$reason = trim( (string) $refund->get_reason() );
				} elseif ( $auto_credit_notes ) {
					$reason = '';
				} else {
					// A credit note for the whole order covers all its refunds.
					$reasons = array();
					foreach ( $order->get_refunds() as $order_refund ) {
						$refund_reason = trim( (string) $order_refund->get_reason() );
						if ( '' !== $refund_reason ) {
							$reasons[ $refund_reason ] = true;
						}
					}
					$reason = implode( '; ', array_keys( $reasons ) );
				}

				if ( '' === $reason ) {
					// Without a refund, the whole order is credited because it was cancelled (or failed).
					$reason = ( ! $refund && ( 'cancelled' === $order->get_status() || ( ! $auto_credit_notes && ! $order->get_refunds() ) ) ) ? __( 'Order cancellation', 'woocommerce-superfaktura' ) : __( 'Refund to the customer', 'woocommerce-superfaktura' );
				}

				// Translators: %s Reason for the correction.
				$reason_text = sprintf( __( 'Reason for correction: %s', 'woocommerce-superfaktura' ), $reason );

				$set_invoice_data['comment'] = empty( $set_invoice_data['comment'] ) ? $reason_text : $reason_text . "\r\n\r\n" . $set_invoice_data['comment'];
			}

			// Override invoice settings for specific countries based on customer billing address.
			$country_settings = json_decode( get_option( 'woocommerce_sf_country_settings', false ), true );
			if ( $country_settings ) {
				$country_settings = array_column( $country_settings, null, 'country' );

				$billing_country = $order->get_billing_country();

				$override_settings = $country_settings[ $billing_country ] ?? null;
				if ( empty( $override_settings ) ) {
					$override_settings = $country_settings[ '*' ] ?? null;
				}

				if ( ! empty( $override_settings ) ) {

					$client_country_data = array();

					/* override VAT */
					if ( $override_settings['vat_id'] ) {
						if ( empty( $override_settings['vat_id_only_final_consumer'] ) || ( ! empty( $override_settings['vat_id_only_final_consumer'] ) && empty( $client_data['ic_dph'] ) ) ) {
							$client_country_data['ic_dph'] = $override_settings['vat_id'];
							$client_country_data['tax_payer'] = 1;
						}
					}

					/* override TAX ID */
					if ( $override_settings['tax_id'] ) {
						if ( empty( $override_settings['vat_id_only_final_consumer'] ) || ( ! empty( $override_settings['vat_id_only_final_consumer'] ) && empty( $client_data['ic_dph'] ) ) ) {
							$client_country_data['dic'] = $override_settings['tax_id'];
						}
					}

					// Webikon, 20201001: Added a filter that allows to modify client data based on country.
					/**
					 * Filters the shop's own company data overridden for the customer's country.
					 *
					 * Applies only when the plugin settings for countries override the VAT ID or the tax ID for the customer's country.
					 *
					 * @since 1.9.65
					 *
					 * @param array    $client_country_data Company data to override, such as ic_dph, dic and tax_payer.
					 * @param WC_Order $order               Order.
					 */
					$client_country_data = apply_filters( 'sf_client_country_data', $client_country_data, $order );

					if ( ! empty( $client_country_data ) ) {
						$api->setMyData( $client_country_data );
					}

					/* override bank account */
					if ( $override_settings['bank_account_id'] ) {
						$set_invoice_data['bank_accounts'] = array(
							array(
								'id' => $override_settings['bank_account_id'],
							),
						);
					}

					/* override sequences */
					switch ( $type ) {
						case 'proforma':
							if ( $override_settings['proforma_sequence_id'] ) {
								$set_invoice_data['sequence_id'] = $override_settings['proforma_sequence_id'];
							}
							break;

						case 'regular':
							if ( $override_settings['invoice_sequence_id'] ) {
								$set_invoice_data['sequence_id'] = $override_settings['invoice_sequence_id'];
							}
							break;

						case 'cancel':
							if ( $override_settings['cancel_sequence_id'] ) {
								$set_invoice_data['sequence_id'] = $override_settings['cancel_sequence_id'];
							}
							break;
					}
				}
			}

			// Webikon, 20200521: added extra attribute $type to be able to identify credit note in the hook.
			/**
			 * Filters the document data sent to SuperFaktura, such as the currency, payment and delivery type, order number,
			 * sequence and bank account.
			 *
			 * @since 1.6.21
			 *
			 * @param array    $set_invoice_data Document data for the SuperFaktura API.
			 * @param WC_Order $order            Order.
			 * @param string   $type             Document type: 'proforma', 'regular' or 'cancel'.
			 */
			$set_invoice_data = apply_filters( 'sf_invoice_data', $set_invoice_data, $order, $type );

			$api->setInvoice( $set_invoice_data );

			/* INVOICE SETTINGS */

			$settings = array(
				'language'     => $this->wc_sf->get_language( $order->get_id(), get_option( 'woocommerce_sf_invoice_language' ), true ),
				'signature'    => true,
				'payment_info' => true,
				'bysquare'     => 'yes' === get_option( 'woocommerce_sf_bysquare', 'yes' ),
			);

			if ( 'multi' === get_option( 'woocommerce_sf_sync_type', 'single' ) ) {
				$settings['callback_payment'] = site_url( '/' ) . '?callback=wc_sf_order_paid&secret_key=' . get_option( 'woocommerce_sf_sync_secret_key', false );
			}

			$api->setInvoiceSettings( $settings );

			$extras = array();

			if ( 'yes' === get_option( 'woocommerce_sf_oss', 'no' ) && $this->get_oss_status( $order, $client_data )['oss'] ) {
				$extras['oss'] = true;
			}

			/* packeta */
			$pickup_point_id = $order->get_meta( 'zasilkovna_id_pobocky', true );
			if ( $pickup_point_id ) {
				$extras['pickup_point_id'] = $pickup_point_id;
			}

			$weight = $order->get_meta( 'zasilkovna_custom_weight', true );
			if ( empty( $weight ) ) {
				$weight = $order->get_meta( '_cart_weight', true );
			}
			if ( $weight ) {
				$extras['weight'] = $weight;
			}

			/**
			 * Filters the extra document data sent to SuperFaktura, such as the OSS flag, the pickup point and the weight.
			 *
			 * @since 1.51.0
			 *
			 * @param array    $extras Extra data for the SuperFaktura API (InvoiceExtra).
			 * @param WC_Order $order  Order.
			 * @param string   $type   Document type: 'proforma', 'regular' or 'cancel'.
			 */
			$extras = apply_filters( 'sf_invoice_extras', $extras, $order, $type );

			$api->setInvoiceExtras( $extras );

			/* PAYMENT STATUS */

			// A refund returns money the customer paid, so its credit note is paid whenever the order was paid,
			// whatever status the order has at the moment.
			$is_paid = $refund ? ( $order->get_date_paid() || $refund->get_refunded_payment() ) : ( $this->wc_sf->order_is_paid( $order ) || 'yes' === get_option( 'woocommerce_sf_invoice_' . $type . '_' . $order->get_payment_method() . '_set_as_paid', 'no' ) );

			if ( $is_paid ) {

				// Check if proforma was already paid.
				$proforma_already_paid = false;
				if ( isset( $set_invoice_data['proforma_id'] ) ) {
					if ( isset( $proforma ) && isset( $proforma->Invoice ) && 1 != $proforma->Invoice->status ) {
						$proforma_already_paid = true;
					}
				}

				if ( ! $proforma_already_paid ) {
					$api->setInvoice(
						array(
							'already_paid'     => true,
							'cash_register_id' => get_option( 'woocommerce_sf_cash_register_' . $order->get_payment_method() ),
						)
					);
				}
			}

			$possible_discount_tax_rates = array();
			foreach ( $order->get_items( 'tax' ) as $tax_item ) {
				if ( $tax_item instanceof WC_Order_Item_Tax && 0 < $tax_item->get_tax_total() && isset( $tax_rates[ $tax_item->get_rate_id() ] ) ) {
					$possible_discount_tax_rates[ $tax_item->get_rate_id() ] = $tax_rates[ $tax_item->get_rate_id() ];
				}
			}

			$refunds = $order->get_refunds();
			if ( $refund ) {

				/* ONE REFUND */

				$this->add_refund_items( $api, $order, $refund, $tax_rates );

			} elseif ( 'cancel' === $type && $refunds ) {

				/* REFUNDS */

				// Each refund as in its own credit note: every item at its rate, the amount refunded outside the
				// items split by the rates of the order.
				foreach ( $refunds as $order_refund ) {
					$this->add_refund_items( $api, $order, $order_refund, $tax_rates );
				}

			} else {

				/* ITEMS */

				// Array of WC_Order_Item_Product.
				$items = $order->get_items();

				// With refunded quantities left out, the discount of the whole order would fall on fewer pieces: the
				// discount goes on each line as a percentage instead, so it follows the quantity that is left.
				$subtracts_quantities = 'yes' === get_option( 'woocommerce_sf_product_subtract_refunded_qty', 'no' ) && 0.0 !== (float) $order->get_total_qty_refunded();
				$discount_per_line    = $subtracts_quantities || 'per_item' === get_option( 'woocommerce_sf_coupon_invoice_items', 'total' );

				foreach ( $items as $item_id => $item ) {
					$product = $item->get_product();

					$item_tax = $this->get_item_tax_rate_from_map( $item->get_taxes(), $tax_rates );

					$quantity = $item['qty'];

					// Subtract refunded items quantity.
					if ( 'yes' === get_option( 'woocommerce_sf_product_subtract_refunded_qty', 'no' ) ) {
						$quantity -= abs( $order->get_qty_refunded_for_item( $item_id ) );

						// Skip item if whole quantity was refunded.
						if ( $quantity <= 0 ) {
							continue;
						}
					}

					$item_data = array(
						'name'       => wp_strip_all_tags( html_entity_decode( $item['name'] ) ),
						'quantity'   => $quantity,
						// SKU requires the product to exist in the database (not deleted).
						'sku'        => $product ? $product->get_sku() : '',
						'unit'       => 'ks',
						'unit_price' => $order->get_item_subtotal( $item, false, false ),
						'tax'        => $item_tax,
					);

					if ( 'cancel' === $type ) {
						$item_data['unit_price'] *= -1;
					}

					if ( $discount_per_line ) {
						$item_discount = $order->get_item_subtotal( $item, true, false ) - $order->get_item_total( $item, true, false );
						if ( $item_discount && (float) $order->get_item_subtotal( $item, true, false ) ) {
							$item_discount_percent             = $item_discount / $order->get_item_subtotal( $item, true, false ) * 100;
							$item_data['discount']             = $item_discount_percent;
							$item_data['discount_description'] = __( get_option( 'woocommerce_sf_discount_name', 'Zľava' ), 'woocommerce-superfaktura' );

							$discount_description = $this->wc_sf->get_discount_description( $order );
							if ( $discount_description ) {
								$item_data['discount_description'] .= ', ' . $discount_description;
							}
						}
					}

					$product_id = ( isset( $item['variation_id'] ) && $item['variation_id'] > 0 ) ? $item['variation_id'] : $item['product_id'];
					$product    = wc_get_product( $product_id );

					// Description requires the product to exist in the database (not deleted).
					if ( $product ) {
						$attributes                = $this->wc_sf->format_item_meta( $item, $product );
						$non_variations_attributes = $this->wc_sf->get_non_variations_attributes( $item['product_id'] );
						if ( $product->is_type( 'variation' ) ) {
							$variation = $this->wc_sf->convert_to_plaintext( $product->get_description() );

							$parent_product = wc_get_product( $item['product_id'] );
							$short_descr = $parent_product ? $this->wc_sf->convert_to_plaintext( $parent_product->get_short_description() ) : '';
						} else {
							$variation   = '';
							$short_descr = $this->wc_sf->convert_to_plaintext( $product->get_short_description() );
						}

						$template = get_option( 'woocommerce_sf_product_description', $this->wc_sf->product_description_template_default );

						$item_data['description'] = strtr(
							$template,
							array(
								'[ATTRIBUTES]'                => $attributes,
								'[NON_VARIATIONS_ATTRIBUTES]' => $non_variations_attributes,
								'[VARIATION]'                 => $variation,
								'[SHORT_DESCR]'               => $short_descr,
								'[SKU]'                       => $product->get_sku(),
								'[WEIGHT]'                    => $product->get_weight(),
								'[CATEGORY]'                  => $this->wc_sf->get_product_category_names( $item['product_id'] ),
							)
						);
						$item_data['description'] = trim( $this->wc_sf->replace_single_attribute_tags( $item['product_id'], $item_data['description'] ) );

						// Compatibility with WooCommerce Wholesale Pricing plugin.
						$wprice = get_post_meta( $product->get_id(), 'wholesale_price', true );

						if ( ! $wprice && $product->is_on_sale() ) {
							$tax      = 1 + ( ( wc_get_price_excluding_tax( $product ) == 0 ) ? 0 : round( ( ( wc_get_price_including_tax( $product ) - wc_get_price_excluding_tax( $product ) ) / wc_get_price_excluding_tax( $product ) ), 2 ) );
							$discount = floatval( $product->get_regular_price() ) - floatval( $product->get_sale_price() );

							if ( 'yes' === get_option( 'woocommerce_sf_product_description_show_discount', 'yes' ) && $discount ) {
								$item_data['description'] = trim( $item_data['description'] . PHP_EOL . __( get_option( 'woocommerce_sf_discount_name', 'Zľava' ), 'woocommerce-superfaktura' ) . ' -' . $discount . ' ' . html_entity_decode( get_woocommerce_currency_symbol() ) );
							}
						}
					}

					/* accounting */
					$item_type_product = get_option( 'woocommerce_sf_item_type_product' );
					if ( $item_type_product ) {
						$item_data['AccountingDetail']['type'] = $item_type_product;
					}

					$analytics_account_product = get_option( 'woocommerce_sf_analytics_account_product' );
					if ( $analytics_account_product ) {
						$item_data['AccountingDetail']['analytics_account'] = $analytics_account_product;
					}

					$synthetic_account_product = get_option( 'woocommerce_sf_synthetic_account_product' );
					if ( $synthetic_account_product ) {
						$item_data['AccountingDetail']['synthetic_account'] = $synthetic_account_product;
					}

					$preconfidence_product = get_option( 'woocommerce_sf_preconfidence_product' );
					if ( $preconfidence_product ) {
						$item_data['AccountingDetail']['preconfidence'] = $preconfidence_product;
					}

					/**
					 * Filters SuperFaktura invoice item data.
					 *
					 * Return null or false to leave the item out of the document.
					 *
					 * @since 1.8.21
					 *
					 * @param array|null|false      $item_data Invoice item data.
					 * @param WC_Order              $order     Order.
					 * @param WC_Product|false      $product   Product.
					 * @param WC_Order_Item_Product $item      Current order item.
					 */
					$item_data = apply_filters( 'sf_item_data', $item_data, $order, $product, $item );

					// The filter left the item out.
					if ( ! $item_data ) {
						continue;
					}

					// skip free products
					if ( empty( $item_data['unit_price'] ) && 'yes' === get_option( 'woocommerce_sf_skip_free_products', 'no' ) ) {
						continue;
					}

					// Add tax to $possible_discount_tax_rates if the item has a quantity and a unit price, even if get_tax_total() previously returned 0 because the price was fully discounted
					if ( $item_data['quantity'] && $item_data['unit_price'] && $item_data['tax'] ) {
						$possible_discount_tax_rates['item_' . $item_id] = $item_data['tax'];
					}

					$api->addItem( $item_data );
				}

				// Compatibility with WooCommerce Gift Cards (https://woocommerce.com/products/gift-cards/) plugin.
				if ( is_plugin_active( 'woocommerce-gift-cards/woocommerce-gift-cards.php' ) ) {

					$giftcards = $order->get_items( 'gift_card' );
					if ( $giftcards ) {
						foreach ( $giftcards as $giftcard ) {

							// Retrieve the tax rate for the gift card from the order it was purchased with.
							$giftcard_data = $giftcard->get_giftcard();
							$gc_order = wc_get_order( $giftcard_data->get_order_id() );
							$gc_item = $gc_order->get_item( $giftcard_data->get_order_item_id() );

							$gc_tax_rates = $this->get_order_tax_rates( $gc_order );
							if ( is_wp_error( $gc_tax_rates ) ) {
								$gc_tax_rates = array();
							}

							$gc_item_tax = $this->get_item_tax_rate_from_map( $gc_item->get_taxes(), $gc_tax_rates );

							// Add gift card to the invoice.
							$item_data = array(
								'name'        => __( 'Gift Card', 'woocommerce-superfaktura' ),
								'quantity'    => '',
								'unit'        => '',
								'unit_price'  => $giftcard->get_amount() / ( 1 + $gc_item_tax / 100 ) * -1,
								'tax'         => $gc_item_tax,
								'description' => $giftcard->get_code(),
							);

							if ( 'cancel' === $type ) {
								$item_data['unit_price'] *= -1;
							}

							/**
							 * Filters the invoice item of a gift card applied to the order (WooCommerce Gift Cards).
							 *
							 * @since 1.45.4
							 *
							 * @param array                 $item_data Invoice item data for the SuperFaktura API.
							 * @param WC_Order              $order     Order.
							 * @param WC_Order_Item_Product $gc_item   Order item the gift card was bought with.
							 */
							$item_data = apply_filters( 'sf_giftcard_data', $item_data, $order, $gc_item );

							$api->addItem( $item_data );
						}
					}
				}

				// Compatibility with WooCommerce PDF Product Vouchers (https://woocommerce.com/products/pdf-product-vouchers/) plugin.
				// A multi-purpose voucher applies its credit directly to the order total (like store credit),
				// not through WooCommerce discounts, so the order's discount total never includes it. The credit
				// used is persisted on the voucher's coupon line item.
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
				if ( is_plugin_active( 'woocommerce-pdf-product-vouchers/woocommerce-pdf-product-vouchers.php' ) || class_exists( 'WC_PDF_Product_Vouchers' ) ) {

					foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {

						$voucher_credit = (float) $coupon_item->get_discount();
						if ( ! $voucher_credit ) {
							continue;
						}

						// Read the coupon type from the snapshot stored on the order item, so old orders
						// keep working even after the voucher's coupon is deleted.
						$discount_type = '';
						$coupon_data   = $coupon_item->get_meta( 'coupon_data', true );
						if ( is_array( $coupon_data ) && ! empty( $coupon_data['discount_type'] ) ) {
							$discount_type = $coupon_data['discount_type'];
						} else {
							$coupon_info = $coupon_item->get_meta( 'coupon_info', true );
							$coupon_info = $coupon_info ? json_decode( $coupon_info, true ) : null;
							if ( is_array( $coupon_info ) && isset( $coupon_info[2] ) ) {
								$discount_type = $coupon_info[2];
							}
						}
						if ( '' === $discount_type ) {
							$coupon        = new WC_Coupon( $coupon_item->get_code() );
							$discount_type = $coupon->get_discount_type();
						}

						if ( 'multi_purpose_voucher' !== $discount_type ) {
							continue;
						}

						// The credit reduces only the amount due. The goods above stay fully taxed, because
						// with a multi-purpose voucher the redemption is the taxable supply, so the credit
						// line must not carry any tax of its own.
						$item_data = array(
							'name'        => __( 'Voucher credit used', 'woocommerce-superfaktura' ),
							'quantity'    => '',
							'unit'        => '',
							'unit_price'  => $voucher_credit * -1,
							'tax'         => 0,
							'description' => $coupon_item->get_code(),
						);

						if ( 'cancel' === $type ) {
							$item_data['unit_price'] *= -1;
						}

						/**
						 * Filters the invoice item of the credit used from a multi-purpose voucher (WooCommerce PDF Product Vouchers).
						 *
						 * Return null or false to leave the item out of the document.
						 *
						 * @since 1.53.5
						 *
						 * @param array|null|false     $item_data   Invoice item data for the SuperFaktura API.
						 * @param WC_Order             $order       Order.
						 * @param WC_Order_Item_Coupon $coupon_item Coupon item of the voucher.
						 */
						$item_data = apply_filters( 'sf_voucher_credit_data', $item_data, $order, $coupon_item );

						if ( $item_data ) {
							$api->addItem( $item_data );
						}
					}
				}

				/* FEES */

				if ( $order->get_fees() ) {
					foreach ( $order->get_fees() as $fee ) {
						// One item per VAT rate of the fee: net amount and rate.
						$fee_parts = $this->get_fee_parts( $fee, $tax_rates );

						foreach ( $fee_parts as $fee_part ) {
						$item_data = array(
							'name'       => $fee['name'],
							'quantity'   => '',
							'unit'       => '',
							'unit_price' => $fee_part['net'],
							'tax'        => $fee_part['tax'],
						);

						if ( 'cancel' === $type ) {
							$item_data['unit_price'] *= -1;
						}

						/* accounting */
						$item_type_fees = get_option( 'woocommerce_sf_item_type_fees' );
						if ( $item_type_fees ) {
							$item_data['AccountingDetail']['type'] = $item_type_fees;
						}

						$analytics_account_fees = get_option( 'woocommerce_sf_analytics_account_fees' );
						if ( $analytics_account_fees ) {
							$item_data['AccountingDetail']['analytics_account'] = $analytics_account_fees;
						}

						$synthetic_account_fees = get_option( 'woocommerce_sf_synthetic_account_fees' );
						if ( $synthetic_account_fees ) {
							$item_data['AccountingDetail']['synthetic_account'] = $synthetic_account_fees;
						}

						$preconfidence_fees = get_option( 'woocommerce_sf_preconfidence_fees' );
						if ( $preconfidence_fees ) {
							$item_data['AccountingDetail']['preconfidence'] = $preconfidence_fees;
						}

						/**
						 * Filters the invoice item of an order fee.
						 *
						 * A fee with VAT in several rates (WooCommerce spreads a negative fee over the rates of the order)
						 * is one item per rate, the filter is called for each.
						 *
						 * @since 1.50.1
						 * @since 1.65.0 Called once per VAT rate of the fee, the rate is passed as $tax_rate.
						 *
						 * @param array|null|false  $item_data Invoice item data for the SuperFaktura API.
						 * @param WC_Order          $order     Order.
						 * @param WC_Order_Item_Fee $fee       Fee item.
						 * @param float             $tax_rate  VAT rate of this item, in percent.
						 */
						$item_data = apply_filters( 'sf_fee_data', $item_data, $order, $fee, (float) $fee_part['tax'] );

						if ( $item_data ) {
							$api->addItem( $item_data );
						}
						}
					}
				}

				/* SHIPPING */

				// Ensure consistency with WooCommerce rounding settings.
				$shipping_price = round($order->get_shipping_total() + $order->get_shipping_tax(), wc_get_price_decimals());

				// The rate of the shipping VAT in the order. Shipping without VAT in the order (tax status None, VAT
				// exempt, free shipping) is at 0 %, even when the shop's rate applies to shipping.
				$shipping_tax = 0;
				$first_rate   = null;
				foreach ( $order->get_items( 'tax' ) as $tax_item ) {
					if ( ! $tax_item instanceof WC_Order_Item_Tax || ! isset( $tax_rates[ $tax_item->get_rate_id() ] ) ) {
						continue;
					}
					if ( null === $first_rate ) {
						$first_rate = $tax_rates[ $tax_item->get_rate_id() ];
					}
					if ( 0.0 !== (float) $tax_item->get_shipping_tax_total() ) {
						$shipping_tax = $tax_rates[ $tax_item->get_rate_id() ];
					}
				}

				// The line of free shipping has no amount, so its rate changes no sum. A rate of the order keeps it from
				// adding a 0 % row to the VAT recapitulation of the document.
				if ( 0.0 === (float) $shipping_price && null !== $first_rate ) {
					$shipping_tax = $first_rate;
				}

				$shipping_item_name = ( $shipping_price > 0 ) ? __( get_option( 'woocommerce_sf_shipping_item_name', 'Poštovné' ), 'woocommerce-superfaktura' ) : __( get_option( 'woocommerce_sf_free_shipping_name' ), 'woocommerce-superfaktura' );

				if ( $shipping_item_name ) {
					$item_data = array(
						'name'       => $shipping_item_name,
						'quantity'   => '',
						'unit'       => '',
						'unit_price' => $shipping_price / ( 1 + $shipping_tax / 100 ),
						'tax'        => $shipping_tax,
					);

					if ( 'cancel' === $type ) {
						$item_data['unit_price'] *= -1;
					}

					/* accounting */
					$item_type_shipping = get_option( 'woocommerce_sf_item_type_shipping' );
					if ( $item_type_shipping ) {
						$item_data['AccountingDetail']['type'] = $item_type_shipping;
					}

					$analytics_account_shipping = get_option( 'woocommerce_sf_analytics_account_shipping' );
					if ( $analytics_account_shipping ) {
						$item_data['AccountingDetail']['analytics_account'] = $analytics_account_shipping;
					}

					$synthetic_account_shipping = get_option( 'woocommerce_sf_synthetic_account_shipping' );
					if ( $synthetic_account_shipping ) {
						$item_data['AccountingDetail']['synthetic_account'] = $synthetic_account_shipping;
					}

					$preconfidence_shipping = get_option( 'woocommerce_sf_preconfidence_shipping' );
					if ( $preconfidence_shipping ) {
						$item_data['AccountingDetail']['preconfidence'] = $preconfidence_shipping;
					}

					/**
					 * Filters the invoice item of the shipping.
					 *
					 * Return null or false to leave the shipping out of the document.
					 *
					 * @since 1.9.72
					 *
					 * @param array|null|false $item_data Invoice item data for the SuperFaktura API.
					 * @param WC_Order         $order     Order.
					 */
					$item_data = apply_filters( 'sf_shipping_data', $item_data, $order );

					if ( $item_data ) {
						$api->addItem( $item_data );
					}
				}

				/* DISCOUNT */

				if ( ! $discount_per_line ) {
					if ( $order->get_total_discount() ) {

						$discount_description = $this->wc_sf->get_discount_description( $order );

						// One discount item per VAT rate, so that the VAT of each rate matches the order.
						$discounts = $this->get_discount_by_tax_rate( $order, $tax_rates, $set_invoice_data['rounding'] );

						// The lines must carry the whole discount of the order; a plugin may add a discount outside the
						// lines. The order's discount differs from what the lines deducted by the rounding of the VAT of
						// each line (up to a cent per line).
						if ( null !== $discounts ) {
							$discount_gap = abs( array_sum( wp_list_pluck( $discounts, 'gross' ) ) - (float) $order->get_total_discount( false ) );
							if ( $discount_gap > 0.01 * count( $order->get_items() ) + 0.005 ) {
								$discounts = null;
							}
						}

						// An empty list: the discount is cancelled by the rounding of the VAT of the lines, no item.
						if ( null === $discounts ) {
							// The discount is not recorded on the order lines (or only partly): one item at the highest tax rate.
							$discount_tax = ( $possible_discount_tax_rates ) ? max( $possible_discount_tax_rates ) : 0;
							$discounts    = array(
								array(
									'tax'   => $discount_tax,
									'gross' => ( 0 == $discount_tax ) ? (float) $order->get_total_discount() : (float) $order->get_total_discount( false ),
								),
							);
						}

						// The name set in the settings goes through translation filters (string translation plugins).
						$discount_name = __( get_option( 'woocommerce_sf_discount_name', 'Zľava' ), 'woocommerce-superfaktura' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- name from the settings, translated by string translation plugins.

						foreach ( $discounts as $discount ) {
							$discount_data = array(
								'name'        => $discount_name,
								'description' => $discount_description ? $discount_description : '',
								'quantity'    => '',
								'unit'        => '',
								'unit_price'  => $discount['gross'] / ( 1 + $discount['tax'] / 100 ) * -1,
								'tax'         => $discount['tax'],
							);

							if ( 'cancel' === $type ) {
								$discount_data['unit_price'] *= -1;
							}

							/* accounting */
							$item_type_discount = get_option( 'woocommerce_sf_item_type_discount' );
							if ( $item_type_discount ) {
								$discount_data['AccountingDetail']['type'] = $item_type_discount;
							}

							$analytics_account_discount = get_option( 'woocommerce_sf_analytics_account_discount' );
							if ( $analytics_account_discount ) {
								$discount_data['AccountingDetail']['analytics_account'] = $analytics_account_discount;
							}

							$synthetic_account_discount = get_option( 'woocommerce_sf_synthetic_account_discount' );
							if ( $synthetic_account_discount ) {
								$discount_data['AccountingDetail']['synthetic_account'] = $synthetic_account_discount;
							}

							$preconfidence_discount = get_option( 'woocommerce_sf_preconfidence_discount' );
							if ( $preconfidence_discount ) {
								$discount_data['AccountingDetail']['preconfidence'] = $preconfidence_discount;
							}

							/**
							 * Filters the invoice item of a discount.
							 *
							 * Called once for each VAT rate of the discounted products (since 1.65.0).
							 * Return null or false to leave this discount item out of the document.
							 *
							 * @since 1.8.21
							 * @since 1.65.0 Called once per VAT rate, the rate is passed as $tax_rate.
							 *
							 * @param array|null|false $discount_data Invoice item data for the SuperFaktura API.
							 * @param WC_Order         $order         Order.
							 * @param float            $tax_rate      VAT rate of this discount item, in percent.
							 */
							$discount_data = apply_filters( 'sf_discount_data', $discount_data, $order, $discount['tax'] );

							if ( $discount_data ) {
								$api->addItem( $discount_data );
							}
						}
					}
				}
			}

			/* TAG */

			$tag = get_option( 'woocommerce_sf_invoice_tag' );
			if ( $tag ) {
				$tags   = (array) $api->getTags();
				$tag_id = array_search( strtolower( $tag ), array_map( 'strtolower', $tags ), true );

				if ( ! $tag_id ) {
					$add_tag_result = $api->addTag( array( 'name' => $tag ) );
					if ( $add_tag_result && ! $add_tag_result->error ) {
						$tag_id = $add_tag_result->tag_id;
					}
				}

				if ( $tag_id ) {
					$api->addTags( array( $tag_id ) );
				}
			}

			// 2019/05/31 webikon: added invoice items as an extra argument
			// 2020/05/07 webikon: added document type as an extra argument
			/**
			 * Filters the extra items added at the end of the document.
			 *
			 * @since 1.6.48
			 *
			 * @param array    $extra_items Extra items, each an array of item data for the SuperFaktura API. Default empty.
			 * @param WC_Order $order       Order.
			 * @param array    $items       Items already on the document.
			 * @param string   $type        Document type: 'proforma', 'regular' or 'cancel'.
			 */
			foreach ( apply_filters( 'woocommerce_sf_invoice_extra_items', array(), $order, $api->data['InvoiceItem'], $type ) as $extra_item ) {
				$api->addItem( $extra_item );
			}
		} catch ( Throwable $e ) {

			// A lock left behind would block the next attempt for the rest of the minute.
			if ( isset( $fp, $lock_file ) && $fp ) {
				fclose( $fp );
				unlink( $lock_file );
			}

			// Add log entry.
			$this->wc_sf->wc_sf_log(
				array(
					'order_id'         => $order->get_id(),
					'document_type'    => $type,
					'request_type'     => ( $edit ) ? 'edit' : 'create',
					'response_status'  => 990,
					'response_message' => sprintf( '%s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine() ),
				)
			);

			return false;
		}

		/**
		 * Fires after all invoice data is assembled on the API object, right before the API call.
		 *
		 * @since 1.51.0
		 *
		 * @param WC_SF_Api $api   The API client with all data (Client, Invoice, InvoiceItem, InvoiceExtra, etc.) assembled.
		 * @param WC_Order  $order The WooCommerce order.
		 * @param string    $type  Document type: 'proforma', 'regular', or 'cancel'.
		 */
		do_action( 'sf_before_invoice_create', $api, $order, $type );

		if ( $edit ) {
			$api->setInvoice(
				array(
					/**
					 * Filters the document type sent to SuperFaktura.
					 *
					 * @since 1.6.14
					 *
					 * @param string $type   Document type: 'proforma', 'regular' or 'cancel'.
					 * @param string $action 'create' for a new document, 'edit' when an existing document is regenerated.
					 */
					'type' => apply_filters( 'woocommerce_sf_invoice_type', $type, 'edit' ),
					'id'   => $sf_id,
				)
			);

			$response = $api->edit();
		} else {
			$args = array(
				/** This filter is documented in includes/class-wc-sf-invoice.php */
				'type' => apply_filters( 'woocommerce_sf_invoice_type', $type, 'create' ),
			);

			/**
			 * Filters the SuperFaktura sequence used for numbering a new document.
			 *
			 * Return a sequence ID to number the document by that sequence instead of the plugin settings.
			 *
			 * @since 1.5.12
			 *
			 * @param int|false $sequence_id Sequence ID. Default false.
			 * @param string    $type        Document type: 'proforma', 'regular' or 'cancel'.
			 * @param WC_Order  $order       Order.
			 */
			$sequence_id = apply_filters( 'wc_sf_sequence_id', false, $type, $order );

			if ( ! $sequence_id ) {
				$sequence_id = '';
			}

			if ( $sequence_id ) {
				$args['sequence_id'] = $sequence_id;
			} else {
				/**
				 * Filters the number of a new document.
				 *
				 * Used when no sequence is set by the wc_sf_sequence_id filter. Return a number to use it as the document number.
				 *
				 * @since 1.5.7
				 *
				 * @param string|false $invoice_id Document number. Default false.
				 * @param string       $type       Document type: 'proforma', 'regular' or 'cancel'.
				 * @param WC_Order     $order      Order.
				 */
				$invoice_id = apply_filters( 'wc_sf_invoice_id', false, $type, $order );

				if ( ! $invoice_id ) {
					if ( $refund ) {
						// The custom number is kept per order and type, and every refund's credit note needs its own.
						$order->delete_meta_data( 'wc_sf_invoice_cancel_id' );
					}
					$invoice_id = 'yes' === get_option( 'woocommerce_sf_invoice_custom_num' ) ? $this->wc_sf->generate_invoice_id( $order, $type ) : '';
				}

				$args['invoice_no_formatted'] = $invoice_id;
			}

			$api->setInvoice( $args );

			$response = $api->save();
		}

		if ( 'yes' === get_option( 'woocommerce_sf_prevent_concurrency', 'no' ) ) {
			if ( isset( $_GET['callback'] ) && 'wc_sf_order_paid' === $_GET['callback'] ) {
				// Wait for all duplicate callbacks to be blocked.
				sleep( 1 );
			}

			fclose( $fp );
			unlink( $lock_file );
		}

		// Add log entry.
		$log_data = array(
			'order_id'      => $order->get_id(),
			'document_type' => $type,
			'request_type'  => ( $edit ) ? 'edit' : 'create',
		);

		if ( empty( $response ) ) {
			$error                        = $api->getLastError();
			$log_data['response_status']  = ( isset( $error['status'] ) ) ? $error['status'] : 999;
			$log_data['response_message'] = ( ! empty( $error['message'] ) ) ? $error['message'] : WC_SuperFaktura::LOG_NO_REASON;

			// If request to create the document failed because SF API did not respond, we'll try again later
			if ( ! $edit &&                                                              // only for creating a new document
				! $refund &&                                                             // not for a refund's credit note, the order box offers it again
				! isset( $_GET['sf_invoice_' . $type . '_create'] ) &&                   // not for manual document creation
				'yes' === get_option( 'woocommerce_sf_retry_failed_api_calls', 'no' ) && // only if "Retry failed API calls" is enabled in plugin settings
				isset( $error['code'] ) && 'http_request_failed' == $error['code']       // only if the API call failed with "http_request_failed"
			) {
				// The retry looks for a document SuperFaktura may have created anyway, by the values this request sent.
				$sent = $api->getInvoiceData();
				$this->wc_sf->retry_generate_invoice_schedule(
					$order,
					$type,
					array(
						'order_no'             => (string) ( $sent['order_no'] ?? '' ),
						'type'                 => (string) ( $sent['type'] ?? $type ),
						'sequence_id'          => empty( $sent['sequence_id'] ) ? '' : (string) $sent['sequence_id'],
						'invoice_no_formatted' => (string) ( $sent['invoice_no_formatted'] ?? '' ),
						'sent_at'              => time(),
					)
				);
			}

		} elseif ( isset( $response->error ) && $response->error ) {
			$log_data['response_status']  = $response->error;

			if ( isset( $response->message ) ) {
				$log_data['response_message'] = $response->message;
			} elseif ( isset( $response->error_message ) ) {
				if ( is_object( $response->error_message ) ) {
					$log_data['response_message'] = implode(
						' ',
						array_map(
							function( $a ) {
								if ( is_array( $a ) ) {
									return implode( ' ', $a );
								} elseif ( is_object( $a ) ) {
									return json_encode( $a );
								} else {
									return (string) $a;
								}
							},
							get_object_vars( $response->error_message )
						)
					);
				}
				else {
					$log_data['response_message'] = $response->error_message;
				}
			}
		} elseif ( empty( $response->data->Invoice->id ) ) {
			// Response without an error flag, but also without an actual invoice.
			$log_data['response_status']  = 999;
			$log_data['response_message'] = WC_SuperFaktura::LOG_NO_INVOICE;
		}

		$this->wc_sf->wc_sf_log( $log_data );

		if ( empty( $response ) || ( isset( $response->error ) && 0 !== $response->error ) || empty( $response->data->Invoice->id ) ) {
			// Treat a response without a real invoice id as a failure, so we do not
			// save empty meta or add a "created" note for an invoice that does not exist.
			return false;
		}

		if ( $refund ) {
			$internal_id    = $response->data->Invoice->id;
			$invoice_number = $response->data->Invoice->invoice_no_formatted;
			$language       = $this->wc_sf->get_language( $order->get_id(), get_option( 'woocommerce_sf_invoice_language' ), true );

			$credit_notes                       = self::get_refund_credit_notes( $order );
			$credit_notes[ $refund->get_id() ] = array(
				'id'     => $internal_id,
				'number' => $invoice_number,
				'pdf'    => ( ( 'yes' === get_option( 'woocommerce_sf_sandbox', 'no' ) ) ? $api::SANDBOX_URL : $api::SFAPI_URL ) . '/' . $language . '/invoices/pdf/' . $internal_id . '/token:' . $response->data->Invoice->token,
			);
			$order->update_meta_data( 'wc_sf_refund_credit_notes', $credit_notes );

			// Translators: %1$s Credit note number, %2$d Refund ID.
			$order->add_order_note( sprintf( __( 'Credit note %1$s created for refund #%2$d.', 'woocommerce-superfaktura' ), $invoice_number, $refund->get_id() ) );

			$order->update_meta_data( 'wc_sf_client_id', $response->data->Client->id );
			$order->save();

			/** This action is documented in includes/class-wc-sf-invoice.php */
			do_action( 'sf_after_invoice_create', $response, $order, $type );

			return true;
		}

		if ( isset( $response->data->PaymentLink ) && 3 != $response->data->Invoice->status ) {
			// Save payment link if there is one and the invoice is not paid yet.
			$order->update_meta_data( 'wc_sf_payment_link', $response->data->PaymentLink );
		} else {
			// Delete payment link otherwise.
			$order->delete_meta_data( 'wc_sf_payment_link' );
		}

		// Save document ID.
		$internal_id = $response->data->Invoice->id;
		$order->update_meta_data( 'wc_sf_internal_' . $type . '_id', $internal_id );

		// Save formatted invoice number.
		$invoice_number = $response->data->Invoice->invoice_no_formatted;
		$order->update_meta_data( 'wc_sf_' . $type . '_invoice_number', $invoice_number );

		// Save pdf url.
		$language = $this->wc_sf->get_language( $order->get_id(), get_option( 'woocommerce_sf_invoice_language' ), true );
		$pdf      = ( ( 'yes' === get_option( 'woocommerce_sf_sandbox', 'no' ) ) ? $api::SANDBOX_URL : $api::SFAPI_URL ) . '/' . $language . '/invoices/pdf/' . $internal_id . '/token:' . $response->data->Invoice->token;
		$order->update_meta_data( 'wc_sf_invoice_' . $type, $pdf );

		switch ( $type ) {
			case 'proforma':
				$order->add_order_note( __( 'Proforma invoice created.', 'woocommerce-superfaktura' ) );
				break;

			case 'regular':
				$order->add_order_note( __( 'Invoice created.', 'woocommerce-superfaktura' ) );
				break;

			case 'cancel':
				$order->add_order_note( __( 'Credit note created.', 'woocommerce-superfaktura' ) );
				break;

			default:
				$order->add_order_note( __( 'Document created.', 'woocommerce-superfaktura' ) );
				break;
		}

		// Save client ID.
		$client_id = $response->data->Client->id;
		$order->update_meta_data( 'wc_sf_client_id', $client_id );

		$order->save();

		/**
		 * Fires after an invoice is successfully created or edited via the SuperFaktura API.
		 *
		 * @since 1.51.0
		 *
		 * @param object   $response The full SuperFaktura API response (contains ->data->Invoice, ->data->Client, ->data->PaymentLink, etc.).
		 * @param WC_Order $order    The WooCommerce order (already saved with updated meta).
		 * @param string   $type     Document type: 'proforma', 'regular', or 'cancel'.
		 */
		do_action( 'sf_after_invoice_create', $response, $order, $type );

		return true;

	}

	/**
	 * Client of the document: name, company IDs, addresses. Company IDs come from the plugin's checkout fields
	 * or from supported VAT plugins; the result goes through the sf_client_data filter.
	 *
	 * @param WC_Order $order  Order.
	 * @param bool     $repair Repair company data of orders from versions up to 1.53.2 (writes order meta).
	 * @return array Client data for the SuperFaktúra API.
	 */
	public function get_client_data( $order, $repair = true ) {
		$missing = null;

		if ( $this->wc_sf->wc_nastavenia_skcz_activated ) {
			$plugin  = Webikon\Woocommerce_Plugin\WC_Nastavenia_SKCZ\Plugin::get_instance();
			$details = $plugin->get_customer_details( $order->get_id() );
			$ico     = $details->get_company_id();
			$ic_dph  = $details->get_company_vat_id();
			$dic     = $details->get_company_tax_id();
		} else {
			// Versions up to 1.53.2 could leave a block-checkout order without the plugin's
			// company meta while WooCommerce kept the entered values under its own
			// additional-field keys. Repair the order before reading, so the invoice
			// (including a regeneration of an older document) carries the company data.
			if ( $repair ) {
				$this->wc_sf->checkout_block->repair_order_company_meta( $order );
			} else {
				// Only showing information: use the data the repair would save, without saving it.
				$missing = $this->wc_sf->checkout_block->find_missing_company_data( $order );
			}

			$ico    = $missing ? $missing['id'] : $order->get_meta( 'billing_company_wi_id', true );
			$ic_dph = $missing ? $missing['vat'] : $order->get_meta( 'billing_company_wi_vat', true );
			$dic    = $missing ? $missing['tax'] : $order->get_meta( 'billing_company_wi_tax', true );
		}

		if ( empty( $ic_dph ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';

			// Compatibility with WooCommerce EU VAT Number plugin.
			if ( is_plugin_active( 'woocommerce-eu-vat-number/woocommerce-eu-vat-number.php' ) && 'true' === $order->get_meta( '_vat_number_is_valid', true ) ) {
				$ic_dph = $order->get_meta( '_vat_number', true );
				if ( empty( $ic_dph ) ) {
					$ic_dph = $order->get_meta( '_billing_vat_number', true );
				}
			}

			// Compatibility with WooCommerce EU VAT Assistant plugin.
			if ( is_plugin_active( 'woocommerce-eu-vat-assistant/woocommerce-eu-vat-assistant.php' ) && 'valid' === $order->get_meta( '_vat_number_validated', true ) ) {
				$ic_dph = $order->get_meta( 'vat_number', true );
			}

			// Compatibility with WooCommerce EU/UK VAT Compliance (Premium).
			if ( is_plugin_active( 'woocommerce-eu-vat-compliance-premium/eu-vat-compliance-premium.php' ) && 'true' === $order->get_meta( 'VAT number validated', true ) ) {
				$ic_dph = $order->get_meta( 'VAT Number', true );
			}

			// Compatibility with EU/UK VAT Manager for WooCommerce.
			if ( is_plugin_active( 'eu-vat-for-woocommerce/eu-vat-for-woocommerce.php' ) || is_plugin_active( 'eu-vat-for-woocommerce-pro/eu-vat-for-woocommerce-pro.php' ) ) {
				$ic_dph = $order->get_meta( '_billing_eu_vat_number', true );
			}

			// Compatibility with WPify Woo Česko a Slovensko
			if ( is_plugin_active( 'wpify-woo/wpify-woo.php' ) ) {
				$wpify_settings = get_option( 'wpify-woo-settings-general', [] );
				if ( $wpify_settings && in_array( 'ic_dic', $wpify_settings['enabled_modules'] ?? [] ) ) {
					$ico    = $order->get_meta( '_billing_ic', true );
					$ic_dph = $order->get_meta( ( $order->get_billing_country() === 'SK' ) ? '_billing_dic_dph' : '_billing_dic', true );
					$dic    = $order->get_meta( '_billing_dic', true );
				}
			}
		}

		// eFaktúra needs the DIČ, which a Slovak company has in its IČ DPH (SK followed by the DIČ).
		if ( '' === trim( (string) $dic ) && 'SK' === strtoupper( (string) $order->get_billing_country() ) && $this->wc_sf->peppol->enabled() && $this->wc_sf->peppol->is_sk_account( $order ) ) {
			$dic_from_vat_number = WC_SF_Peppol::dic_from_vat_number( $ic_dph );
			if ( '' !== $dic_from_vat_number ) {
				$dic = $dic_from_vat_number;
			}
		}

		$billing_company = $order->get_billing_company();
		if ( '' === (string) $billing_company && ! empty( $missing['company'] ) ) {
			// The repair also fills an empty billing company.
			$billing_company = $missing['company'];
		}

		$client_data = array(
			'name'               => ( $billing_company ) ? $billing_company : $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
			'ico'                => $ico,
			'dic'                => $dic,
			'ic_dph'             => $ic_dph,
			'email'              => $order->get_billing_email(),
			'address'            => $order->get_billing_address_1() . ( ( $order->get_billing_address_2() ) ? ' ' . $order->get_billing_address_2() : '' ),
			'country_iso_id'     => $order->get_billing_country(),
			'city'               => $order->get_billing_city(),
			'zip'                => $order->get_billing_postcode(),
			'phone'              => $order->get_billing_phone(),
			'update_addressbook' => ( 'yes' === get_option( 'woocommerce_sf_invoice_update_addressbook', 'no' ) ),
		);

		$state = $order->get_billing_state();
		if ( $state ) {
			$client_data['state'] = $state;
		}

		if ( ( $order->get_formatted_billing_address() !== $order->get_formatted_shipping_address() ) || 'yes' === get_option( 'woocommerce_sf_invoice_delivery_name' ) ) {
			if ( $order->get_shipping_company() ) {
				if ( 'yes' === get_option( 'woocommerce_sf_invoice_delivery_name' ) ) {
					$shipping_name = sprintf( '%s - %s %s', $order->get_shipping_company(), $order->get_shipping_first_name(), $order->get_shipping_last_name() );
				} else {
					$shipping_name = $order->get_shipping_company();
				}
			} else {
				$shipping_name = $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name();
			}

			$client_data['delivery_address']        = $order->get_shipping_address_1() . ( ( $order->get_shipping_address_2() ) ? ' ' . $order->get_shipping_address_2() : '' );
			$client_data['delivery_city']           = $order->get_shipping_city();
			$client_data['delivery_country_iso_id'] = $order->get_shipping_country();
			$client_data['delivery_name']           = $shipping_name;
			$client_data['delivery_zip']            = $order->get_shipping_postcode();

			$state = $order->get_shipping_state();
			if ( $state ) {
				$client_data['delivery_state'] = $state;
			}
		}

		$shipping_phone = $order->get_shipping_phone();
		if ( $shipping_phone ) {
			$client_data['delivery_phone'] = $shipping_phone;
		}

		$client_id = $order->get_meta( 'wc_sf_client_id', true );
		if ( $client_id ) {
			$client_data['id'] = $client_id;
		}

		/**
		 * Filters the customer data sent to SuperFaktura, such as the name, company IDs and addresses.
		 *
		 * @since 1.6.21
		 *
		 * @param array    $client_data Client data for the SuperFaktura API.
		 * @param WC_Order $order       Order.
		 */
		return apply_filters( 'sf_client_data', $client_data, $order );
	}

	/**
	 * Whether a document of the order is a One Stop Shop (OSS) sale, and why.
	 *
	 * A customer from another EU country who is a private person or a company without IČ DPH. The country is the one
	 * WooCommerce taxed the order by (shipping or billing address per the tax settings, the shop base for local
	 * pickup), so the OSS flag always matches the VAT rates on the invoice.
	 *
	 * @param WC_Order $order       Order.
	 * @param array    $client_data Client data (get_client_data()).
	 * @return array 'oss' (bool, after the sf_invoice_oss filter), 'reason' (vat_id, no_country, base_country,
	 *               not_eu or eu_without_vat_id), 'tax_country', 'ic_dph' and 'filtered' (the filter changed the result).
	 */
	public function get_oss_status( $order, $client_data ) {
		$tax_country = $this->get_order_tax_country( $order );

		if ( ! empty( $client_data['ic_dph'] ) ) {
			$reason = 'vat_id';
		} elseif ( '' === $tax_country ) {
			$reason = 'no_country';
		} elseif ( WC()->countries->get_base_country() === $tax_country ) {
			$reason = 'base_country';
		} elseif ( ! in_array( $tax_country, $this->wc_sf->eu_countries, true ) ) {
			$reason = 'not_eu';
		} else {
			$reason = 'eu_without_vat_id';
		}
		$is_oss = 'eu_without_vat_id' === $reason;

		/**
		 * Filter whether the document is flagged as a One Stop Shop (OSS) sale.
		 *
		 * @since 1.55.3
		 *
		 * @param bool     $is_oss      Whether to send the OSS flag.
		 * @param WC_Order $order       Order.
		 * @param string   $tax_country Country the order was taxed by.
		 */
		$filtered = (bool) apply_filters( 'sf_invoice_oss', $is_oss, $order, $tax_country );

		return array(
			'oss'         => $filtered,
			'reason'      => $reason,
			'tax_country' => $tax_country,
			'ic_dph'      => is_scalar( $client_data['ic_dph'] ?? null ) ? (string) $client_data['ic_dph'] : '',
			'filtered'    => $filtered !== $is_oss,
		);
	}

	/**
	 * Country the order was taxed by, as WooCommerce determines it.
	 *
	 * Follows "Calculate tax based on" (shipping address with a billing fallback, billing address, or shop base)
	 * and uses the shop base for local pickup orders. WooCommerce 7.6+ exposes this directly, including filters
	 * third-party plugins apply; older versions get the same rules without the local pickup special case.
	 *
	 * @param WC_Order $order Order.
	 * @return string Upper-case country code, or empty string.
	 */
	private function get_order_tax_country( $order ) {
		if ( is_callable( array( $order, 'get_taxable_location' ) ) ) {
			$location = $order->get_taxable_location();
			return strtoupper( (string) ( $location['country'] ?? '' ) );
		}

		$based_on = get_option( 'woocommerce_tax_based_on', 'shipping' );
		if ( 'base' === $based_on ) {
			return strtoupper( (string) WC()->countries->get_base_country() );
		}
		if ( 'shipping' === $based_on && $order->get_shipping_country() ) {
			return strtoupper( (string) $order->get_shipping_country() );
		}

		$country = $order->get_billing_country() ? $order->get_billing_country() : WC()->countries->get_base_country();
		return strtoupper( (string) $country );
	}

	/**
	 * Net amount of a fee by VAT rate, as the order has it (get_tax_parts()).
	 *
	 * @param WC_Order_Item_Fee $fee       Fee item.
	 * @param array             $tax_rates Tax rate percent by rate ID.
	 * @return array List of array( 'net' => amount without VAT, 'tax' => rate ).
	 */
	private function get_fee_parts( $fee, $tax_rates ) {
		// No VAT on the fee in the order (not taxable, VAT exempt, reverse charge): the parts are all at 0 %.
		$taxes = ( 'taxable' === $fee->get_tax_status() ) ? $this->get_item_taxes( $fee ) : array();

		return $this->get_tax_parts( (float) $fee->get_total(), $taxes, $tax_rates );
	}

	/**
	 * VAT of an order or refund item by tax rate ID, without the rates where it has none.
	 *
	 * @param WC_Order_Item_Product|WC_Order_Item_Shipping|WC_Order_Item_Fee $item Item.
	 * @return array Rate ID => VAT.
	 */
	private function get_item_taxes( $item ) {
		$taxes = array();
		foreach ( (array) ( $item->get_taxes()['total'] ?? array() ) as $rate_id => $tax ) {
			if ( '' !== $tax && 0.0 !== (float) $tax ) {
				$taxes[ $rate_id ] = (float) $tax;
			}
		}
		return $taxes;
	}

	/**
	 * Net amount of an item by VAT rate, as the order has it.
	 *
	 * VAT in one rate: the whole amount at that rate (e.g. the rate of the customer's country for OSS). VAT in several
	 * rates (WooCommerce spreads a negative fee over the tax classes of the order): each rate gets the net amount its
	 * VAT was computed from (VAT / rate), the share without VAT stays at 0 %. A made-up average rate would not exist
	 * in the VAT recapitulation.
	 *
	 * @param float $total     Net amount of the item.
	 * @param array $taxes     Non-zero VAT by tax rate ID (get_item_taxes()).
	 * @param array $tax_rates Tax rate percent by rate ID.
	 * @return array List of array( 'net' => amount without VAT, 'tax' => rate ).
	 */
	private function get_tax_parts( $total, $taxes, $tax_rates ) {
		if ( ! $taxes ) {
			return array( array( 'net' => $total, 'tax' => 0 ) );
		}

		if ( 1 === count( $taxes ) && isset( $tax_rates[ key( $taxes ) ] ) && (float) $tax_rates[ key( $taxes ) ] ) {
			return array( array( 'net' => $total, 'tax' => $tax_rates[ key( $taxes ) ] ) );
		}

		$parts = array();
		$net   = 0.0;
		foreach ( $taxes as $rate_id => $tax ) {
			// Every rate with VAT in the order has its percent (get_order_tax_rates()); VAT at a rate the order does
			// not list cannot be placed, its net amount stays in the part without VAT.
			$rate = isset( $tax_rates[ $rate_id ] ) ? (float) $tax_rates[ $rate_id ] : 0.0;
			if ( ! $rate ) {
				continue;
			}
			$parts[ (string) $rate ] = array(
				'net' => ( $parts[ (string) $rate ]['net'] ?? 0.0 ) + $tax / ( $rate / 100 ),
				'tax' => $rate,
			);
			$net += $tax / ( $rate / 100 );
		}

		// What is left belongs to products without VAT; a difference of rounded VAT stays with the largest part.
		$rest = $total - $net;
		if ( ! $parts || abs( $rest ) >= 0.01 * count( $parts ) ) {
			$parts['0'] = array(
				'net' => $rest,
				'tax' => 0,
			);
		} else {
			uasort(
				$parts,
				function ( $a, $b ) {
					return abs( $b['net'] ) <=> abs( $a['net'] );
				}
			);
			$parts[ key( $parts ) ]['net'] += $rest;
		}

		return array_values( $parts );
	}

	/**
	 * VAT rates of the order in percent, by tax rate ID.
	 *
	 * Orders created before WooCommerce 3.7, or imported without recalculation, have no percent stored in their tax
	 * items (WooCommerce reads it as 0). The percent of such a rate is taken from the shop's tax table, but only when
	 * it matches the order's own lines (each line's VAT = its base times the percent, within rounding): a rate changed
	 * in the table since the order was placed would put the wrong VAT on the document.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error Rate ID => percent. WP_Error (data: text for the API log) when a percent is missing and
	 *                        the shop's tax table does not give one that matches the order.
	 */
	public function get_order_tax_rates( $order ) {
		$tax_rates = array();
		foreach ( $order->get_items( 'tax' ) as $tax_item ) {
			if ( ! $tax_item instanceof WC_Order_Item_Tax ) {
				continue;
			}
			$rate_id = $tax_item->get_rate_id();
			$percent = $tax_item->get_rate_percent();

			// A stored percent, or a rate without VAT in the order (its percent changes no amount).
			if ( 0.0 !== (float) $percent || ( 0.0 === (float) $tax_item->get_tax_total() && 0.0 === (float) $tax_item->get_shipping_tax_total() ) ) {
				$tax_rates[ $rate_id ] = $percent;
				continue;
			}

			$rate    = WC_Tax::_get_tax_rate( $rate_id );
			$percent = isset( $rate['tax_rate'] ) ? (float) $rate['tax_rate'] : 0.0;
			$matches = 0.0 !== $percent;
			$checked = 0;
			foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
				if ( ! ( $item instanceof WC_Order_Item_Product || $item instanceof WC_Order_Item_Shipping || $item instanceof WC_Order_Item_Fee ) ) {
					continue;
				}
				// Only lines with VAT in this one rate show it: a line with VAT in several rates (a negative fee spread
				// over the rates of the order, compound rates) carries a share of each.
				$taxes = $this->get_item_taxes( $item );
				if ( ! isset( $taxes[ $rate_id ] ) || count( $taxes ) > 1 ) {
					continue;
				}
				++$checked;
				if ( abs( (float) $item->get_total() * $percent / 100 - $taxes[ $rate_id ] ) > 0.01 ) {
					$matches = false;
				}
			}

			// No line to check the rate with: it cannot be relied on.
			$matches = $matches && $checked > 0;

			if ( ! $matches ) {
				return new WP_Error(
					'no_tax_percent',
					__( 'The document was not created, because the order does not store its VAT rates and the current tax rates of the shop do not match its VAT. Issue the document in SuperFaktura manually.', 'woocommerce-superfaktura' ),
					sprintf( 'Tax rate %d (%s) of the order has no stored percent, the shop\'s rate (%s %%) does not match the VAT of its lines.', $rate_id, $tax_item->get_label(), $percent ? $percent : 'deleted' )
				);
			}

			$tax_rates[ $rate_id ] = $percent;
		}

		return $tax_rates;
	}

	/**
	 * Get the last matching tax rate percent for an order item from a rate map.
	 *
	 * @param array  $taxes     Item taxes array returned by WooCommerce.
	 * @param array  $tax_rates Tax rates indexed by rate ID.
	 * @param string $key       Part of the taxes to read: 'subtotal' (product lines) or 'total' (fees have only this).
	 * @return float|int
	 */
	private function get_item_tax_rate_from_map( $taxes, $tax_rates, $key = 'subtotal' ) {
		if ( empty( $taxes[ $key ] ) || ! is_array( $taxes[ $key ] ) ) {
			return 0;
		}

		$item_tax = 0;

		foreach ( $taxes[ $key ] as $rate_id => $tax ) {
			if ( empty( $tax ) || ! isset( $tax_rates[ $rate_id ] ) ) {
				continue;
			}

			$item_tax = $tax_rates[ $rate_id ];
		}

		return $item_tax;
	}

	/**
	 * Discount with VAT of the order's product lines, by VAT rate.
	 *
	 * A product line is sent at its price before discount, so the discount at a rate is what the document will show
	 * for its lines with VAT (as SuperFaktura rounds them in the document's rounding mode) minus what the customer
	 * paid for them: their totals and the order's VAT of that rate (without the VAT of fees), rounded the way
	 * WooCommerce rounds the order total. The document total then equals the order total.
	 *
	 * @param WC_Order $order     Order.
	 * @param array    $tax_rates Tax rate percent by rate ID.
	 * @param string   $rounding  VAT rounding of the document: item, item_ext or document.
	 * @return array|null List of array( 'tax' => rate, 'gross' => amount with VAT ), highest rate first, only for rates
	 *                    with a discounted line; empty when the discount rounds to nothing; null when it cannot be
	 *                    computed (a line has more than one tax rate).
	 */
	private function get_discount_by_tax_rate( $order, $tax_rates, $rounding ) {
		// Lines before and after the discount, by tax rate ID (0 = without tax). Unless tax is rounded at subtotal,
		// WooCommerce rounds each line total before adding it to the order total.
		$round_lines = 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' );
		$subtotal    = array();
		$total       = array();
		$discounted  = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$taxes    = $item->get_taxes();
			$rate_ids = array();
			foreach ( array( 'subtotal', 'total' ) as $part ) {
				foreach ( (array) ( $taxes[ $part ] ?? array() ) as $rate_id => $tax ) {
					if ( '' !== $tax && 0.0 !== (float) $tax && isset( $tax_rates[ $rate_id ] ) ) {
						$rate_ids[ $rate_id ] = true;
					}
				}
			}
			if ( count( $rate_ids ) > 1 ) {
				return null;
			}
			$rate_id = $rate_ids ? key( $rate_ids ) : 0;
			$rate    = $rate_id ? (float) $tax_rates[ $rate_id ] : 0.0;

			// The line with VAT as the document has it: "item" rounds the line, "item_ext" the unit price (then times
			// the quantity), "document" rounds only the sum of the rate.
			$gross_before = (float) $item->get_subtotal() * ( 1 + $rate / 100 );
			$quantity     = (float) $item->get_quantity();
			if ( 'item' === $rounding ) {
				$gross_before = round( $gross_before, wc_get_price_decimals() );
			} elseif ( 'item_ext' === $rounding && $quantity > 0 ) {
				$gross_before = round( $gross_before / $quantity, wc_get_price_decimals() ) * $quantity;
			}
			$subtotal[ $rate_id ] = ( $subtotal[ $rate_id ] ?? 0 ) + $gross_before;
			if ( abs( (float) $item->get_subtotal() - (float) $item->get_total() ) > 0.000001 ) {
				$discounted[ $rate_id ] = true;
			}
			$total[ $rate_id ]    = ( $total[ $rate_id ] ?? 0 ) + ( $round_lines ? round( (float) $item->get_total(), wc_get_price_decimals() ) : (float) $item->get_total() );
		}

		// VAT of the lines as the order has it: the tax item minus the VAT of fees at that rate.
		$line_tax = array();
		foreach ( $order->get_items( 'tax' ) as $tax_item ) {
			if ( $tax_item instanceof WC_Order_Item_Tax ) {
				$line_tax[ $tax_item->get_rate_id() ] = ( $line_tax[ $tax_item->get_rate_id() ] ?? 0 ) + (float) $tax_item->get_tax_total();
			}
		}
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( ! $fee instanceof WC_Order_Item_Fee ) {
				continue;
			}
			foreach ( (array) ( $fee->get_taxes()['total'] ?? array() ) as $rate_id => $tax ) {
				if ( isset( $line_tax[ $rate_id ] ) ) {
					// WooCommerce adds the fee's VAT to the tax item rounded per line, unless tax is rounded at subtotal.
					$line_tax[ $rate_id ] -= $round_lines ? (float) wc_round_tax_total( (float) $tax ) : (float) $tax;
				}
			}
		}

		// No line carries a discount: the discount of the order is outside the lines.
		if ( ! $discounted ) {
			return null;
		}

		$by_rate = array();
		foreach ( $subtotal as $rate_id => $gross_before ) {
			// A rate without a discounted line gets no discount item: what is left there is only the rounding of VAT.
			if ( empty( $discounted[ $rate_id ] ) ) {
				continue;
			}
			$rate = $rate_id ? (float) $tax_rates[ $rate_id ] : 0.0;
			$key  = (string) $rate;

			$by_rate[ $key ] = ( $by_rate[ $key ] ?? 0 ) + $gross_before - $total[ $rate_id ] - ( $rate_id ? ( $line_tax[ $rate_id ] ?? 0 ) : 0 );
		}

		// Round each rate so that the rounded amounts add up to the rounded total (largest remainder): rounding
		// each rate on its own could move the document total by a cent.
		$decimals = wc_get_price_decimals();
		$unit     = pow( 10, -$decimals );
		$rounded  = array();
		foreach ( $by_rate as $rate => $gross ) {
			$rounded[ $rate ] = round( $gross, $decimals );
		}
		$steps = (int) round( ( round( array_sum( $by_rate ), $decimals ) - array_sum( $rounded ) ) / $unit );
		if ( $steps ) {
			$errors = array();
			foreach ( $by_rate as $rate => $gross ) {
				$errors[ $rate ] = ( $gross - $rounded[ $rate ] ) * ( $steps > 0 ? 1 : -1 );
			}
			arsort( $errors );
			foreach ( array_slice( array_keys( $errors ), 0, abs( $steps ) ) as $rate ) {
				$rounded[ $rate ] = round( $rounded[ $rate ] + ( $steps > 0 ? $unit : -$unit ), $decimals );
			}
		}

		$discounts = array();
		foreach ( $rounded as $rate => $gross ) {
			if ( 0.0 !== (float) $gross ) {
				$discounts[] = array(
					'tax'   => (float) $rate,
					'gross' => (float) $gross,
				);
			}
		}

		usort(
			$discounts,
			function ( $a, $b ) {
				return $b['tax'] <=> $a['tax'];
			}
		);

		return $discounts;
	}

	/**
	 * Add the items of one refund to its credit note.
	 *
	 * Each refunded product, shipping and fee keeps the tax rate of the order, and its price without tax is
	 * worked out from the refunded amount with tax, so the credit note totals exactly what was refunded.
	 * An amount refunded without items is split by the tax rates of the order in the ratio of their amounts.
	 *
	 * @param WC_SF_Api       $api       API client.
	 * @param WC_Order        $order     Order.
	 * @param WC_Order_Refund $refund    Refund.
	 * @param array           $tax_rates Tax rate ID => rate in percent, from the order.
	 */
	private function add_refund_items( $api, $order, $refund, $tax_rates ) {
		$decimals = wc_get_price_decimals();
		$left     = round( (float) $refund->get_amount(), $decimals );

		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			if ( ! ( $item instanceof WC_Order_Item_Product || $item instanceof WC_Order_Item_Shipping || $item instanceof WC_Order_Item_Fee ) ) {
				continue;
			}

			// Refund items are negative; a refunded item of negative value (e.g. a discount fee) comes out negative here.
			$gross = round( -1 * ( (float) $item->get_total() + (float) $item->get_total_tax() ), $decimals );
			if ( 0.0 === $gross ) {
				continue;
			}

			$quantity = $item->is_type( 'line_item' ) ? abs( (float) $item->get_quantity() ) : 0;

			// VAT refunded in several rates (e.g. a negative fee spread over the rates of the order): one item per rate,
			// each with the net amount of its VAT. Otherwise one item at the item's rate, its price without VAT worked
			// out from the refunded amount with VAT.
			$taxes = $this->get_item_taxes( $item );
			if ( count( $taxes ) > 1 ) {
				$parts = $this->get_tax_parts( (float) $item->get_total(), $taxes, $tax_rates );
			} else {
				$rate  = $this->get_refund_item_tax_rate( $item, $order, $tax_rates );
				$parts = array(
					array(
						'net' => $gross / ( 1 + $rate / 100 ) * -1,
						'tax' => $rate,
					),
				);
			}

			switch ( $item->get_type() ) {
				case 'shipping':
					$name = __( get_option( 'woocommerce_sf_shipping_item_name', 'Poštovné' ), 'woocommerce-superfaktura' );
					$kind = 'shipping';
					break;

				case 'fee':
					$name = $item->get_name();
					$kind = 'fees';
					break;

				default:
					$name = wp_strip_all_tags( html_entity_decode( $item->get_name() ) );
					$kind = 'product';
					break;
			}

			foreach ( $parts as $part ) {
				$item_data = array(
					'name'       => $name,
					// Without a quantity (an amount refunded on a line) the whole amount is one line without a unit.
					'quantity'   => $quantity ? $quantity : '',
					'unit'       => $quantity ? 'ks' : '',
					'unit_price' => $part['net'] / ( $quantity ? $quantity : 1 ),
					'tax'        => (float) $part['tax'],
				);

				if ( 'product' === $kind ) {
					$product          = $item->get_product();
					$item_data['sku'] = $product ? $product->get_sku() : '';
				}

				$this->add_credit_note_item( $api, $order, $item_data, $kind );
			}

			$left -= $gross;
		}

		$left = round( $left, $decimals );
		if ( 0.0 === $left ) {
			return;
		}

		// Amount refunded without items: split by the tax rates of the order, the last rate takes the rounding.
		$amounts_by_rate = array();
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			if ( ! ( $item instanceof WC_Order_Item_Product || $item instanceof WC_Order_Item_Shipping || $item instanceof WC_Order_Item_Fee ) ) {
				continue;
			}

			// An item with VAT in several rates counts at each of them.
			$taxes = $this->get_item_taxes( $item );
			if ( count( $taxes ) > 1 ) {
				foreach ( $this->get_tax_parts( (float) $item->get_total(), $taxes, $tax_rates ) as $part ) {
					$rate = (string) (float) $part['tax'];

					$amounts_by_rate[ $rate ] = ( $amounts_by_rate[ $rate ] ?? 0 ) + $part['net'] * ( 1 + (float) $part['tax'] / 100 );
				}
				continue;
			}

			$rate = (string) $this->get_refund_item_tax_rate( $item, $order, $tax_rates );

			$amounts_by_rate[ $rate ] = ( $amounts_by_rate[ $rate ] ?? 0 ) + (float) $item->get_total() + (float) $item->get_total_tax();
		}
		$amounts_by_rate = array_filter(
			$amounts_by_rate,
			function( $amount ) {
				return $amount > 0;
			}
		);
		if ( empty( $amounts_by_rate ) ) {
			$amounts_by_rate = array( '0' => 1 );
		}

		$order_amount = array_sum( $amounts_by_rate );
		$rest         = $left;
		$last_rate    = array_key_last( $amounts_by_rate );
		foreach ( $amounts_by_rate as $rate => $amount ) {
			$part  = ( (string) $rate === (string) $last_rate ) ? $rest : round( $left * $amount / $order_amount, $decimals );
			$rest -= $part;

			if ( 0.0 === round( $part, $decimals ) ) {
				continue;
			}

			$this->add_credit_note_item(
				$api,
				$order,
				array(
					'name'        => __( 'Refund', 'woocommerce-superfaktura' ),
					'description' => (string) $refund->get_reason(),
					'quantity'    => '',
					'unit'        => '',
					'unit_price'  => $part / ( 1 + (float) $rate / 100 ) * -1,
					'tax'         => (float) $rate,
				),
				''
			);
		}
	}

	/**
	 * Add an item of a refund's credit note, with the accounting details of its kind.
	 *
	 * @param WC_SF_Api $api       API client.
	 * @param WC_Order  $order     Order.
	 * @param array     $item_data Item data for the SuperFaktura API.
	 * @param string    $kind      'product', 'shipping', 'fees', or empty for no accounting details.
	 */
	private function add_credit_note_item( $api, $order, $item_data, $kind ) {
		if ( $kind ) {
			$accounting = array(
				'type'              => get_option( 'woocommerce_sf_item_type_' . $kind ),
				'analytics_account' => get_option( 'woocommerce_sf_analytics_account_' . $kind ),
				'synthetic_account' => get_option( 'woocommerce_sf_synthetic_account_' . $kind ),
				'preconfidence'     => get_option( 'woocommerce_sf_preconfidence_' . $kind ),
			);
			$accounting = array_filter( $accounting );
			if ( $accounting ) {
				$item_data['AccountingDetail'] = $accounting;
			}
		}

		/**
		 * Filters a credit note item created from a refund.
		 *
		 * Called for each item of a credit note of refunds (of one refund, or of the whole order with refunds): each
		 * refunded order item, one per VAT rate when its VAT is in several rates, and each VAT rate of an amount
		 * refunded outside the items. Return null or false to leave the item out of the credit note.
		 *
		 * @param array|null|false $refund_data Credit note item data for the SuperFaktura API.
		 * @param WC_Order         $order       Order.
		 */
		$item_data = apply_filters( 'sf_refund_data', $item_data, $order );

		if ( $item_data ) {
			$api->addItem( $item_data );
		}
	}

	/**
	 * Tax rate of an order or refund item in percent.
	 *
	 * A refund item refunded without its tax takes the rate of the original order item, because the refunded
	 * amount of a taxed sale includes the tax.
	 *
	 * @param WC_Order_Item $item      Item of the order or of a refund.
	 * @param WC_Order      $order     Order.
	 * @param array         $tax_rates Tax rate ID => rate in percent, from the order.
	 * @return float
	 */
	private function get_refund_item_tax_rate( $item, $order, $tax_rates ) {
		$taxes = $item->get_taxes();
		foreach ( array( 'total', 'subtotal' ) as $key ) {
			foreach ( (array) ( $taxes[ $key ] ?? array() ) as $rate_id => $tax ) {
				if ( '' !== $tax && 0.0 !== (float) $tax && isset( $tax_rates[ $rate_id ] ) ) {
					return (float) $tax_rates[ $rate_id ];
				}
			}
		}

		$original_id = (int) $item->get_meta( '_refunded_item_id', true );
		$original    = $original_id ? $order->get_item( $original_id ) : false;
		if ( $original ) {
			return $this->get_refund_item_tax_rate( $original, $order, $tax_rates );
		}

		return 0.0;
	}

}
