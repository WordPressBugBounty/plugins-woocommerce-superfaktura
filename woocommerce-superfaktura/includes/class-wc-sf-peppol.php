<?php
/**
 * Sending invoices and credit notes via Peppol (eFaktúra).
 *
 * @package SuperFaktura WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_SF_Peppol class.
 *
 * Sends the invoice of an order for a Slovak company with DIČ via Peppol when the order reaches the chosen status, or
 * as soon as the invoice is created, then its credit notes, and follows the sending status. A document sent via
 * Peppol is never edited again.
 */
class WC_SF_Peppol {

	/**
	 * Order meta with the Peppol state of the order's documents, keyed by the SuperFaktura document ID.
	 */
	const META = 'wc_sf_peppol';

	/**
	 * Order meta with the tax documents for a received payment SuperFaktura created, keyed by the SuperFaktura ID.
	 */
	const TAX_DOCUMENTS_META = 'wc_sf_tax_documents';

	/**
	 * Minutes before another attempt to send, when SuperFaktura could not be reached.
	 */
	const RETRY_MINUTES = array( 5, 30, 60 );

	/**
	 * Seconds before each check of the sending status, counted from the previous one, until it is final: about
	 * 2 minutes, an hour and a day after sending. Few checks, because status reads count to the daily API limit.
	 */
	const CHECK_DELAYS = array( 120, 3600, 86400 );

	/**
	 * Provider outcomes that mean the document did not reach the customer.
	 */
	const FAILED_PROVIDER_STATUSES = array( 'rejected', 'failed_delivery' );

	/**
	 * Plugin log status of a sending status check that found a failed sending.
	 */
	const LOG_STATUS_FAILED = 920;

	/**
	 * Plugin log status of a document not sent because its total differs from the order.
	 */
	const LOG_STATUS_TOTAL_MISMATCH = 921;

	/**
	 * Text of a successful answer without the expected data, for the API log.
	 */
	const UNEXPECTED_RESPONSE = 'Unexpected response.';

	/**
	 * Error code in the Peppol state of a document not sent because its total differs from the order.
	 */
	const TOTAL_MISMATCH = 'total_mismatch';

	/**
	 * Value of the "When to send eFaktúra" setting that sends the invoice as soon as it is created, instead of at an order
	 * status.
	 * Stored in the same option as the order status, so a custom order status with this slug could not be chosen.
	 */
	const SEND_ON_CREATE = 'invoice_created';

	/**
	 * Order statuses the invoice is never sent at automatically: they are not offered in the settings, and an invoice
	 * created in such an order does not go when it is sent on creation.
	 */
	const SKIPPED_STATUSES = array( 'cancelled', 'refunded', 'failed' );

	/**
	 * Order status at which an invoice not sent yet still goes when it is sent on creation, e.g. an invoice that waited
	 * for the order status before the setting changed.
	 */
	const ON_CREATE_FALLBACK_STATUS = 'completed';

	/**
	 * Instance of WC_SuperFaktura.
	 *
	 * @var WC_SuperFaktura
	 */
	private $wc_sf;

	/**
	 * Orders whose documents are being regenerated, with the documents to send once they are all done:
	 * order ID => array( 'depth' => nested holds, 'regular' => bool, 'cancel' => SuperFaktura IDs of credit notes ).
	 *
	 * @var array
	 */
	private $held = array();

	/**
	 * Documents held for their total in this request, by SuperFaktura ID, so the order does not get the same note twice.
	 *
	 * @var WP_Error[]
	 */
	private $held_for_total = array();

	/**
	 * Constructor.
	 *
	 * @param WC_SuperFaktura $wc_sf Instance of WC_SuperFaktura.
	 */
	public function __construct( $wc_sf ) {
		$this->wc_sf = $wc_sf;
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		// Sends scheduled again and status checks finish even when sending is turned off in the meantime.
		add_action( 'sf_peppol_retry_send', array( $this, 'scheduled_send' ), 10, 3 );
		add_action( 'sf_peppol_check_status', array( $this, 'scheduled_check' ), 10, 3 );
		add_action( 'wp_loaded', array( $this, 'receive_webhook' ) );

		if ( ! $this->enabled() ) {
			return;
		}

		// Priority 6: after the invoice created at the same status (priority 5), before the order e-mail (priority 10).
		$status = $this->sends_on_create() ? self::ON_CREATE_FALLBACK_STATUS : $this->get_send_status();
		add_action( 'woocommerce_order_status_' . $status, array( $this, 'order_status_reached' ), 6 );
		add_action( 'sf_after_invoice_create', array( $this, 'document_created' ), 10, 3 );
	}

	/**
	 * Whether sending via Peppol is turned on.
	 *
	 * @return bool
	 */
	public function enabled() {
		return 'yes' === get_option( 'woocommerce_sf_peppol', 'no' );
	}

	/**
	 * When the invoice is sent via Peppol: the order status, or SEND_ON_CREATE.
	 *
	 * @return string Status without the wc- prefix, or SEND_ON_CREATE.
	 */
	public function get_send_status() {
		$status = (string) get_option( 'woocommerce_sf_peppol_status', 'completed' );

		return '' !== $status ? $status : 'completed';
	}

	/**
	 * Whether the invoice is sent as soon as it is created instead of at an order status.
	 *
	 * @return bool
	 */
	public function sends_on_create() {
		return self::SEND_ON_CREATE === $this->get_send_status();
	}

	/**
	 * Choices of the "When to send eFaktúra" setting: as soon as the invoice is created, or at an order status.
	 *
	 * A saved value the list does not offer, e.g. the status of a plugin that was turned off, stays among the choices,
	 * so saving never changes it.
	 *
	 * @param array  $statuses Order statuses (slug without the wc- prefix => name) the invoice can be sent at.
	 * @param string $current  Saved value.
	 * @return array Value => label.
	 */
	public static function send_options( $statuses, $current = '' ) {
		$current  = (string) $current;
		$names    = $statuses;
		$statuses = array_diff_key( $statuses, array_flip( self::SKIPPED_STATUSES ) );
		if ( '' !== $current && self::SEND_ON_CREATE !== $current && ! isset( $statuses[ $current ] ) ) {
			$statuses[ $current ] = isset( $names[ $current ] ) ? $names[ $current ] : $current;
		}

		$options = array( self::SEND_ON_CREATE => __( 'When the invoice is created', 'woocommerce-superfaktura' ) );
		foreach ( $statuses as $status => $name ) {
			/* translators: %s: order status name, e.g. Completed */
			$options[ $status ] = sprintf( __( 'At order status %s', 'woocommerce-superfaktura' ), $name );
		}

		return $options;
	}

	/**
	 * Whether a new invoice of the order goes via Peppol now: when sending on creation, unless the order is cancelled,
	 * refunded or failed, otherwise when the order already has the chosen status. Whether the customer gets
	 * eFaktúra at all is decided by should_send().
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public function sends_new_invoice( $order ) {
		if ( $this->sends_on_create() ) {
			return ! in_array( $order->get_status(), self::SKIPPED_STATUSES, true );
		}

		return $order->get_status() === $this->get_send_status();
	}

	/**
	 * Whether an order e-mail carries the PDF of a document. The PDF is left out only when chosen in the settings and
	 * the document goes via Peppol, or went there; a sending that failed keeps it.
	 *
	 * @param WC_Order $order       Order.
	 * @param string   $type        Document type: 'regular' or 'cancel'. Other types always keep the PDF.
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @return bool
	 */
	public function pdf_in_emails( $order, $type = 'regular', $document_id = 0 ) {
		if ( 'no' !== get_option( 'woocommerce_sf_peppol_email_pdf', 'yes' ) || ! in_array( $type, array( 'regular', 'cancel' ), true ) ) {
			return true;
		}

		if ( ! $this->should_send( $order, 'regular' ) ) {
			return true;
		}

		// The e-mail may carry an order object loaded before the document was sent.
		$fresh = wc_get_order( $order->get_id() );
		$order = $fresh ? $fresh : $order;

		$regular_id = (int) $order->get_meta( 'wc_sf_internal_regular_id', true );
		if ( 'cancel' === $type ) {
			// A credit note goes via Peppol only after its invoice.
			return ! $this->is_locked( $order, $regular_id ) || self::is_failed( $this->get_state( $order, $document_id ) );
		}

		return self::is_failed( $this->get_state( $order, $document_id ? $document_id : $regular_id ) );
	}

	/**
	 * Whether the documents of the order are created in a SuperFaktura SK account, the only one that sends via Peppol.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public function is_sk_account( $order ) {
		$credentials = $this->wc_sf->invoice_generator->get_order_api_credentials( $order );

		return 'sk' === ( $credentials['woocommerce_sf_lang'] ?? get_option( 'woocommerce_sf_lang', 'sk' ) );
	}

	/**
	 * DIČ of a Slovak company from its IČ DPH, which is SK followed by the DIČ.
	 *
	 * @param string $vat_number IČ DPH.
	 * @return string DIČ, or an empty string when the number is not a Slovak IČ DPH.
	 */
	public static function dic_from_vat_number( $vat_number ) {
		$vat_number = strtoupper( preg_replace( '/[^A-Z0-9]/i', '', (string) $vat_number ) );

		return preg_match( '/^SK(\d{10})$/', $vat_number, $matches ) ? $matches[1] : '';
	}

	/**
	 * DIČ of the customer who gets the order's documents via Peppol: a company from Slovakia with DIČ, invoiced
	 * from a SuperFaktura SK account.
	 *
	 * @param WC_Order $order Order.
	 * @return string DIČ, or an empty string when the documents go as before.
	 */
	public function get_recipient( $order ) {
		if ( ! $this->enabled() || 'SK' !== strtoupper( (string) $order->get_billing_country() ) || ! $this->is_sk_account( $order ) ) {
			return '';
		}

		// The block checkout stores the business checkbox; the classic one keeps company data only for a business.
		$checkbox = $order->get_meta( '_wc_other/superfaktura/wi-as-company', true );
		if ( '' !== $checkbox && ! in_array( $checkbox, array( true, 1, '1', 'true', 'yes' ), true ) ) {
			return '';
		}

		$client = $this->wc_sf->invoice_generator->get_client_data( $order, false );
		$dic    = preg_replace( '/\s+/', '', (string) ( $client['dic'] ?? '' ) );
		if ( '' === $dic ) {
			$dic = self::dic_from_vat_number( $client['ic_dph'] ?? '' );
		}

		return $dic;
	}

	/**
	 * Whether a document of the order goes via Peppol.
	 *
	 * @param WC_Order $order         Order.
	 * @param string   $document_type 'regular' or 'cancel'.
	 * @return bool
	 */
	public function should_send( $order, $document_type ) {
		$send = '' !== $this->get_recipient( $order );

		/**
		 * Filters whether a document of the order is sent via Peppol (eFaktúra).
		 *
		 * By default it is, when sending via Peppol is on and the customer is a company from Slovakia with DIČ
		 * (or with IČ DPH, which contains the DIČ). The filter can add exceptions both ways.
		 *
		 * @since 1.61.0
		 *
		 * @param bool     $send          Whether to send the document via Peppol.
		 * @param WC_Order $order         Order.
		 * @param string   $document_type Document type: 'regular' (invoice), 'tax' (tax document for a received payment)
		 *                                or 'cancel' (credit note).
		 */
		return (bool) apply_filters( 'sf_peppol_send', $send, $order, $document_type );
	}

	/**
	 * Invoice, tax documents for a received payment and credit notes of the order that can go via Peppol.
	 *
	 * @param WC_Order $order Order.
	 * @return array SuperFaktura ID => array with 'type' ('regular', 'tax' or 'cancel'), 'number' and 'refund_id'.
	 */
	public function get_documents( $order ) {
		$documents = array();

		$regular_id = (int) $order->get_meta( 'wc_sf_internal_regular_id', true );
		if ( $regular_id ) {
			$documents[ $regular_id ] = array(
				'type'      => 'regular',
				'number'    => (string) $order->get_meta( 'wc_sf_regular_invoice_number', true ),
				'refund_id' => 0,
			);
		}

		$cancel_id = (int) $order->get_meta( 'wc_sf_internal_cancel_id', true );
		if ( $cancel_id ) {
			$documents[ $cancel_id ] = array(
				'type'      => 'cancel',
				'number'    => (string) $order->get_meta( 'wc_sf_cancel_invoice_number', true ),
				'refund_id' => 0,
			);
		}

		foreach ( self::get_tax_documents( $order ) as $tax_id => $tax_document ) {
			$documents[ (int) $tax_id ] = array(
				'type'      => 'tax',
				'number'    => (string) ( $tax_document['number'] ?? '' ),
				'refund_id' => 0,
			);
		}

		foreach ( WC_SF_Invoice::get_refund_credit_notes( $order ) as $refund_id => $credit_note ) {
			if ( ! empty( $credit_note['id'] ) ) {
				$documents[ (int) $credit_note['id'] ] = array(
					'type'      => 'cancel',
					'number'    => (string) ( $credit_note['number'] ?? '' ),
					'refund_id' => (int) $refund_id,
				);
			}
		}

		return $documents;
	}

	/**
	 * Peppol state of the order's documents.
	 *
	 * @param WC_Order $order Order.
	 * @return array SuperFaktura ID => state.
	 */
	public function get_states( $order ) {
		$states = $order->get_meta( self::META, true );

		return is_array( $states ) ? $states : array();
	}

	/**
	 * Peppol state of a document.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @return array|null State with 'status' (queued, processing, pending, accepted, failed or error), 'provider_status',
	 *                    'failure_code', 'operation_id', 'error_code', 'message' (translated), 'response' (of SuperFaktura,
	 *                    as it came), 'sent_at' and 'checked_at'; a document held for its total also has
	 *                    'total_cents' and 'expected_cents'. Null when the document was never sent.
	 */
	public function get_state( $order, $document_id ) {
		$states = $this->get_states( $order );

		return $states[ (int) $document_id ] ?? null;
	}

	/**
	 * Save the Peppol state of a document.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @param array    $state       State to merge into the saved one.
	 */
	private function save_state( $order, $document_id, $state ) {
		// A new message replaces the response of SuperFaktura to the previous one too.
		if ( array_key_exists( 'message', $state ) && ! array_key_exists( 'response', $state ) ) {
			$state['response'] = '';
		}

		// Merge into the states saved in the database, not into this request's copy: a notification from SuperFaktura
		// may have saved the state of another document meanwhile.
		$states                        = $this->get_stored_states( $order );
		$states[ (int) $document_id ] = array_merge( $states[ (int) $document_id ] ?? array(), $state );

		$order->update_meta_data( self::META, $states );
		$order->save();

		WC_SF_Notices::flush_errors();
	}

	/**
	 * Peppol states as saved in the database right now, bypassing the order objects cached in this request.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function get_stored_states( $order ) {
		$data_store = $order->get_data_store();
		$rows       = is_callable( array( $data_store, 'read_meta' ) ) ? $data_store->read_meta( $order ) : array();

		foreach ( (array) $rows as $row ) {
			if ( isset( $row->meta_key ) && self::META === $row->meta_key ) {
				$states = maybe_unserialize( $row->meta_value );
				return is_array( $states ) ? $states : array();
			}
		}

		return is_array( $rows ) ? array() : $this->get_states( $order );
	}

	/**
	 * Whether the sending of a document failed: refused before sending, failed, rejected or not delivered.
	 *
	 * @param array|null $state Peppol state.
	 * @return bool
	 */
	public static function is_failed( $state ) {
		if ( empty( $state['status'] ) ) {
			return false;
		}

		return in_array( $state['status'], array( 'failed', 'error' ), true ) || in_array( $state['provider_status'] ?? '', self::FAILED_PROVIDER_STATUSES, true );
	}

	/**
	 * Whether the outcome of a sending is known, so its status is not checked again.
	 *
	 * @param array|null $state Peppol state.
	 * @return bool
	 */
	public static function is_final( $state ) {
		if ( self::is_failed( $state ) ) {
			return true;
		}

		return 'accepted' === ( $state['status'] ?? '' ) && 'accepted' === ( $state['provider_status'] ?? '' );
	}

	/**
	 * Whether a document was not sent because its total differed from the order. Such a document is sent automatically
	 * like one never sent, e.g. after its regeneration: the total is checked again.
	 *
	 * @param array|null $state Peppol state.
	 * @return bool
	 */
	public static function is_total_mismatch( $state ) {
		return 'error' === ( $state['status'] ?? '' ) && self::TOTAL_MISMATCH === ( $state['error_code'] ?? '' );
	}

	/**
	 * Whether a document goes automatically: it was never sent, or it was held because its total differed.
	 *
	 * @param array|null $state Peppol state.
	 * @return bool
	 */
	public static function sends_automatically( $state ) {
		return null === $state || self::is_total_mismatch( $state );
	}

	/**
	 * Whether a document was sent via Peppol, or is being sent, so it must not be changed any more.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @return bool
	 */
	public function is_locked( $order, $document_id ) {
		if ( empty( $document_id ) ) {
			return false;
		}

		$state = $this->get_state( $order, $document_id );

		return ! empty( $state['status'] ) && ! self::is_failed( $state );
	}

	/**
	 * Name of a document in notes and messages, e.g. "invoice IN260614".
	 *
	 * @param array $document Document from get_documents().
	 * @return string
	 */
	public function document_label( $document ) {
		if ( 'cancel' === $document['type'] ) {
			// Translators: %s Credit note number.
			return sprintf( __( 'credit note %s', 'woocommerce-superfaktura' ), $document['number'] );
		}

		if ( 'tax' === $document['type'] ) {
			// Translators: %s Tax document number.
			return sprintf( __( 'tax document %s', 'woocommerce-superfaktura' ), $document['number'] );
		}

		// Translators: %s Invoice number.
		return sprintf( __( 'invoice %s', 'woocommerce-superfaktura' ), $document['number'] );
	}

	/**
	 * Human readable Peppol state of a document.
	 *
	 * @param array $state Peppol state.
	 * @return string
	 */
	public function state_label( $state ) {
		if ( 'error' === ( $state['status'] ?? '' ) ) {
			return __( 'Not sent', 'woocommerce-superfaktura' );
		}

		if ( 'rejected' === ( $state['provider_status'] ?? '' ) ) {
			return __( 'Rejected', 'woocommerce-superfaktura' );
		}

		if ( self::is_failed( $state ) ) {
			return __( 'Not delivered', 'woocommerce-superfaktura' );
		}

		if ( self::is_final( $state ) ) {
			return __( 'Delivered', 'woocommerce-superfaktura' );
		}

		if ( 'accepted' === ( $state['status'] ?? '' ) ) {
			return __( 'Sent', 'woocommerce-superfaktura' );
		}

		return __( 'Sending', 'woocommerce-superfaktura' );
	}

	/**
	 * Send the order's invoice and its credit notes when the order reaches the chosen status. When the invoice is sent
	 * on creation, an invoice not sent yet goes when the order is completed.
	 *
	 * @param int $order_id Order ID.
	 */
	public function order_status_reached( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$this->send_order_documents( $order );
	}

	/**
	 * Send a document created via the API: the invoice when it is sent on creation or the order already has the chosen
	 * status, a credit note when its invoice was sent via Peppol.
	 *
	 * @param object   $response API response.
	 * @param WC_Order $order    Order.
	 * @param string   $type     Document type.
	 */
	public function document_created( $response, $order, $type ) {
		// A new or regenerated document is checked again.
		$this->held_for_total = array();

		// While the documents of the order are regenerated, sending waits until all of them are done, so a credit note
		// does not go with its old content after its invoice.
		if ( isset( $this->held[ $order->get_id() ] ) ) {
			if ( 'regular' === $type ) {
				$this->held[ $order->get_id() ]['regular'] = true;
			} elseif ( 'cancel' === $type && ! empty( $response->data->Invoice->id ) ) {
				$this->held[ $order->get_id() ]['cancel'][] = (int) $response->data->Invoice->id;
			}
			return;
		}

		if ( 'regular' === $type ) {
			if ( $this->sends_new_invoice( $order ) ) {
				$this->send_order_documents( $order );
			}
			return;
		}

		if ( 'cancel' === $type && ! empty( $response->data->Invoice->id ) ) {
			$this->send_credit_note( $order, (int) $response->data->Invoice->id );
		}
	}

	/**
	 * Hold sending via Peppol for the order while its documents are regenerated one by one.
	 *
	 * @param WC_Order $order Order.
	 */
	public function hold( $order ) {
		$this->held_for_total = array();

		if ( isset( $this->held[ $order->get_id() ] ) ) {
			$this->held[ $order->get_id() ]['depth']++;
			return;
		}

		$this->held[ $order->get_id() ] = array(
			'depth'   => 1,
			'regular' => false,
			'cancel'  => array(),
		);
	}

	/**
	 * Send what was held for the order, now that all its documents are regenerated: the invoice first, then the
	 * credit notes, under the same rules as without holding.
	 *
	 * When the regeneration stopped before all documents were done, nothing is sent: a credit note would otherwise go
	 * with its old content, or without items when its edit failed. The invoice then goes at the next regeneration, at
	 * the order status, or with the "Send via Peppol" link.
	 *
	 * @param WC_Order $order    Order.
	 * @param bool     $complete Whether all documents were regenerated.
	 */
	public function release( $order, $complete = true ) {
		$order_id = $order->get_id();
		if ( ! isset( $this->held[ $order_id ] ) ) {
			return;
		}

		if ( ! $complete ) {
			$this->held[ $order_id ]['incomplete'] = true;
		}
		if ( --$this->held[ $order_id ]['depth'] > 0 ) {
			return;
		}

		$held = $this->held[ $order_id ];
		unset( $this->held[ $order_id ] );

		if ( ! empty( $held['incomplete'] ) || ( ! $held['regular'] && ! $held['cancel'] ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( $held['regular'] && $this->sends_new_invoice( $order ) ) {
			$this->send_order_documents( $order );
		}
		foreach ( array_unique( $held['cancel'] ) as $document_id ) {
			$this->send_credit_note( $order, $document_id );
		}
	}

	/**
	 * Send a document that was attached to the order without being created by the plugin, e.g. the invoice
	 * SuperFaktura created from a paid proforma invoice.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  Document type.
	 */
	public function document_attached( $order, $type ) {
		if ( ! $this->enabled() ) {
			return;
		}

		// An invoice attached while the order's documents are regenerated waits like a regenerated one.
		if ( 'regular' === $type && isset( $this->held[ $order->get_id() ] ) ) {
			$this->held[ $order->get_id() ]['regular'] = true;
			return;
		}

		if ( 'regular' === $type && $this->sends_new_invoice( $order ) ) {
			$this->send_order_documents( $order );
		} elseif ( 'cancel' === $type ) {
			$this->send_credit_note( $order, (int) $order->get_meta( 'wc_sf_internal_cancel_id', true ) );
		}
	}

	/**
	 * Tax documents for a received payment SuperFaktura created for the order's proforma invoice.
	 *
	 * @param WC_Order $order Order.
	 * @return array SuperFaktura ID => array with 'number' and 'pdf'.
	 */
	public static function get_tax_documents( $order ) {
		$tax_documents = $order->get_meta( self::TAX_DOCUMENTS_META, true );

		return is_array( $tax_documents ) ? $tax_documents : array();
	}

	/**
	 * Attach the tax documents for a received payment that SuperFaktura created from the paid proforma invoice,
	 * and send them via Peppol. They are final documents, so they go at once, whatever the order status.
	 *
	 * Only while sending via Peppol is on: otherwise the order stays as before.
	 *
	 * @param WC_Order $order    Order.
	 * @param object   $proforma Proforma invoice details from the SuperFaktura API, with Invoice and RelatedItems.
	 */
	public function attach_tax_documents( $order, $proforma ) {
		if ( ! $this->enabled() || ! $this->is_sk_account( $order ) || ! is_object( $proforma ) ) {
			return;
		}

		$ids = array();
		foreach ( (array) ( $proforma->RelatedItems ?? array() ) as $item ) {
			if ( isset( $item->Invoice ) && 'regular' === ( $item->Invoice->type ?? '' ) && ! empty( $item->Invoice->tax_document ) ) {
				$ids[] = (int) $item->Invoice->id;
			}
		}

		$known = self::get_tax_documents( $order );
		$new   = array_diff( array_filter( $ids ), array_keys( $known ) );
		if ( ! $new ) {
			return;
		}

		$api      = $this->wc_sf->sf_api( $this->wc_sf->invoice_generator->get_order_api_credentials( $order ) );
		$language = $this->wc_sf->get_language( $order->get_id(), get_option( 'woocommerce_sf_invoice_language' ), true );
		$attached = array();
		foreach ( $new as $tax_id ) {
			$details = $api->getInvoiceDetails( $tax_id );
			if ( ! is_object( $details ) || ! isset( $details->{$tax_id}->Invoice ) ) {
				continue;
			}

			$invoice          = $details->{$tax_id}->Invoice;
			$known[ $tax_id ] = array(
				'number' => (string) ( $invoice->invoice_no_formatted ?? '' ),
				'pdf'    => ( ( 'yes' === get_option( 'woocommerce_sf_sandbox', 'no' ) ) ? $api::SANDBOX_URL : $api::SFAPI_URL ) . '/' . $language . '/invoices/pdf/' . $tax_id . '/token:' . ( $invoice->token ?? '' ),
			);
			$attached[]       = $tax_id;

			// Translators: %s Tax document number.
			$order->add_order_note( sprintf( __( 'Tax document %s for the received payment, created in SuperFaktura, was attached to the order.', 'woocommerce-superfaktura' ), $known[ $tax_id ]['number'] ) );
		}

		if ( ! $attached ) {
			return;
		}

		$order->update_meta_data( self::TAX_DOCUMENTS_META, $known );
		$order->save();

		if ( ! $this->should_send( $order, 'tax' ) ) {
			return;
		}

		foreach ( $attached as $tax_id ) {
			$this->send_document( $order, $tax_id );
		}
	}

	/**
	 * Send the order's invoice if it was not sent yet. Its credit notes follow it, see send_credit_notes().
	 *
	 * @param WC_Order $order Order.
	 */
	private function send_order_documents( $order ) {
		$regular_id = (int) $order->get_meta( 'wc_sf_internal_regular_id', true );
		if ( ! $regular_id || ! $this->should_send( $order, 'regular' ) ) {
			return;
		}

		if ( self::sends_automatically( $this->get_state( $order, $regular_id ) ) ) {
			$this->send_document( $order, $regular_id );
		} else {
			$this->send_credit_notes( $order );
		}
	}

	/**
	 * Send the credit notes of the order that were not sent yet, once its invoice was sent via Peppol.
	 *
	 * @param WC_Order $order Order.
	 */
	private function send_credit_notes( $order ) {
		if ( ! $this->can_follow_invoice( $order ) || ! $this->should_send( $order, 'cancel' ) ) {
			return;
		}

		foreach ( $this->get_documents( $order ) as $document_id => $document ) {
			if ( 'cancel' === $document['type'] && self::sends_automatically( $this->get_state( $order, $document_id ) ) ) {
				$this->send_document( $order, $document_id );
			}
		}
	}

	/**
	 * Whether the credit notes of the order can go via Peppol: its invoice went there or is being sent, and is not
	 * waiting for another attempt.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public function can_follow_invoice( $order ) {
		$regular_id = (int) $order->get_meta( 'wc_sf_internal_regular_id', true );
		$state      = $this->get_state( $order, $regular_id );

		return $this->is_locked( $order, $regular_id ) && 'retry' !== $state['status'];
	}

	/**
	 * Send a new credit note. An invoice that was not sent yet goes first: once a credit note corrects it, it is final.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the credit note.
	 */
	private function send_credit_note( $order, $document_id ) {
		if ( ! $document_id || ! self::sends_automatically( $this->get_state( $order, $document_id ) ) ) {
			return;
		}

		$regular_id = (int) $order->get_meta( 'wc_sf_internal_regular_id', true );
		if ( $regular_id && self::sends_automatically( $this->get_state( $order, $regular_id ) ) ) {
			// Sends the invoice, then its credit notes.
			$this->send_order_documents( $order );
			return;
		}

		$this->send_credit_notes( $order );
	}

	/**
	 * Send a document via Peppol.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @param int      $attempt     Number of the attempt, for sends scheduled again.
	 * @param bool     $skip_check  Whether to send without checking the total ("Send despite the difference").
	 * @return true|WP_Error
	 */
	public function send_document( $order, $document_id, $attempt = 0, $skip_check = false ) {
		$documents = $this->get_documents( $order );
		if ( ! isset( $documents[ $document_id ] ) ) {
			return new WP_Error( 'peppol_unknown_document', __( 'The document does not belong to this order.', 'woocommerce-superfaktura' ) );
		}

		$document = $documents[ $document_id ];
		$state    = $this->get_state( $order, $document_id );
		if ( $this->is_locked( $order, $document_id ) && 'retry' !== $state['status'] ) {
			return new WP_Error( 'peppol_already_sent', __( 'The document was already sent via Peppol.', 'woocommerce-superfaktura' ) );
		}

		// A credit note goes via Peppol only after its invoice: an invoice not sent yet goes first and takes it along.
		if ( 'cancel' === $document['type'] ) {
			$regular_id    = (int) $order->get_meta( 'wc_sf_internal_regular_id', true );
			$regular_state = $this->get_state( $order, $regular_id );
			if ( $regular_id && self::sends_automatically( $regular_state ) ) {
				return $this->send_document( $order, $regular_id );
			}
			if ( ! $this->can_follow_invoice( $order ) ) {
				return new WP_Error( 'peppol_invoice_first', __( 'The invoice of this credit note has to be sent via Peppol first.', 'woocommerce-superfaktura' ) );
			}
		}

		$api         = $this->wc_sf->sf_api( $this->wc_sf->invoice_generator->get_order_api_credentials( $order ) );
		$webhook_url = $this->webhook_url( $order );
		$label       = $this->document_label( $document );

		// A sending scheduled again after its total was checked, or after "Send despite the difference", is not checked again.
		if ( null !== $state && 'retry' === $state['status'] && ! empty( $state['checked'] ) ) {
			$skip_check = true;
		}

		if ( ! $skip_check && isset( $this->held_for_total[ $document_id ] ) ) {
			return $this->held_for_total[ $document_id ];
		}

		$checked = $skip_check ? true : $this->check_total( $order, $document_id, $document, $api );
		if ( is_wp_error( $checked ) && ! empty( $checked->get_error_data()['keep'] ) ) {
			return $checked;
		}
		if ( is_wp_error( $checked ) ) {
			$this->held_for_total[ $document_id ] = $checked;

			$this->save_state(
				$order,
				$document_id,
				array(
					'status'          => 'error',
					'provider_status' => '',
					'failure_code'    => '',
					'error_code'      => self::TOTAL_MISMATCH,
					'message'         => $checked->get_error_message(),
					'sent_at'         => time(),
					'total_cents'     => $checked->get_error_data()['total_cents'],
					'expected_cents'  => $checked->get_error_data()['expected_cents'],
				)
			);

			// Translators: %1$s Document, e.g. "invoice IN260614", %2$s Reason.
			$order->add_order_note( sprintf( __( 'Not sent via Peppol (eFaktúra): %1$s. %2$s', 'woocommerce-superfaktura' ), $label, $checked->get_error_data()['note'] ) );

			return $checked;
		}

		// The document could not be loaded: handled like a failed sending (another attempt when SuperFaktura was not reached).
		$response = false === $checked ? null : $api->sendPeppol( $document_id, $webhook_url, '' !== $webhook_url ? $this->webhook_secret() : '' );

		if ( is_object( $response ) && empty( $response->error ) ) {
			$this->save_state(
				$order,
				$document_id,
				array(
					'status'          => (string) ( $response->data->status ?? 'queued' ),
					'provider_status' => '',
					'failure_code'    => '',
					'operation_id'    => (string) ( $response->data->operation_id ?? '' ),
					'error_code'      => '',
					'message'         => '',
					'sent_at'         => time(),
					'webhook'         => '' !== $webhook_url,
				)
			);
			$this->log( $order, $document, 'peppol_send', null, 'Queued for sending via Peppol (operation ' . ( $response->data->operation_id ?? '?' ) . ').' );

			// Translators: %s Document, e.g. "invoice IN260614".
			$order->add_order_note( sprintf( __( 'Handed over for sending via Peppol (eFaktúra): %s.', 'woocommerce-superfaktura' ), $label ) );

			// With the notification from SuperFaktura only the last check stays, for a document that never gets one.
			$this->schedule_check( $order, $document_id, '' !== $webhook_url ? count( self::CHECK_DELAYS ) - 1 : 0 );

			if ( 'regular' === $document['type'] ) {
				$this->send_credit_notes( $order );
			}

			return true;
		}

		$error = $this->response_error( $api, $response );

		$status     = (int) ( $error['status'] ?? 999 );
		$error_code = (string) ( $error['error_code'] ?? '' );
		$message    = $this->error_message( $error );
		$response   = $this->error_response( $error );
		$this->log( $order, $document, 'peppol_send', $status, $this->log_text( $error ) );

		// Already sent or being sent: follow the existing sending.
		if ( in_array( $error_code, array( 'peppol.invoice_already_sent', 'peppol.send_already_pending' ), true ) ) {
			$this->save_state(
				$order,
				$document_id,
				array(
					'status'          => 'queued',
					'provider_status' => '',
					'failure_code'    => '',
					'error_code'      => '',
					'message'         => '',
					'sent_at'         => time(),
				)
			);
			$this->check_status( $order, $document_id, 0 );

			if ( 'regular' === $document['type'] ) {
				$this->send_credit_notes( $order );
			}

			return true;
		}

		// SuperFaktura could not be reached or was busy: try again later. Until then the document is not changed,
		// SuperFaktura may have queued it anyway.
		if ( 501 === $status || 429 === $status || 500 <= $status ) {
			if ( isset( self::RETRY_MINUTES[ $attempt ] ) ) {
				$minutes = self::RETRY_MINUTES[ $attempt ];
				$args    = array(
					'order_id'    => $order->get_id(),
					'document_id' => (int) $document_id,
					'attempt'     => $attempt + 1,
				);

				$this->save_state(
					$order,
					$document_id,
					array(
						'status'          => 'retry',
						'provider_status' => '',
						'failure_code'    => '',
						'error_code'      => $error_code,
						'message'         => $message,
						'response'        => $response,
						'sent_at'         => time(),
						'checked'         => true === $checked,
					)
				);

				if ( false === as_next_scheduled_action( 'sf_peppol_retry_send', $args, 'woocommerce-superfaktura' ) ) {
					as_schedule_single_action( time() + MINUTE_IN_SECONDS * $minutes, 'sf_peppol_retry_send', $args, 'woocommerce-superfaktura' );
				}

				// Translators: %1$s Document, e.g. "invoice IN260614", %2$d Minutes.
				$order->add_order_note( sprintf( __( 'Sending via Peppol (eFaktúra) failed: %1$s. We will try again in %2$d minutes.', 'woocommerce-superfaktura' ), $label, $minutes ) );

				return new WP_Error( 'peppol_retry', $message );
			}
		}

		$this->save_state(
			$order,
			$document_id,
			array(
				'status'          => 'error',
				'provider_status' => '',
				'failure_code'    => '',
				'error_code'      => $error_code,
				'message'         => $message,
				'response'        => $response,
				'sent_at'         => time(),
			)
		);

		// Translators: %1$s Document, e.g. "invoice IN260614", %2$s Reason.
		$order->add_order_note( sprintf( __( 'Not sent via Peppol (eFaktúra): %1$s. %2$s', 'woocommerce-superfaktura' ), $label, $message ) . $this->wc_sf->technical_response_html( $response ) );

		return new WP_Error( 'peppol_not_sent', $message );
	}

	/**
	 * Whether the check of the document total before sending via Peppol is on.
	 *
	 * @return bool
	 */
	public function checks_total() {
		return 'no' !== get_option( 'woocommerce_sf_peppol_check_total', 'yes' );
	}

	/**
	 * API requests that send an invoice or a credit note: the check of its total loads it first.
	 *
	 * @return int
	 */
	public function requests_per_send() {
		return $this->checks_total() ? 2 : 1;
	}

	/**
	 * Total with VAT the document should have: the order total for the invoice, minus the refunded amount for the
	 * credit note of a refund, minus the order total (or of its refunds) for the credit note of the whole order.
	 * Not known for an invoice that leaves out refunded quantities.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @param array    $document    Document from get_documents().
	 * @return float|null Expected total, null when it cannot be known (e.g. the refund was deleted).
	 */
	public function expected_total( $order, $document_id, $document ) {
		$expected = null;

		if ( 'regular' === $document['type'] ) {
			// With refunded quantities subtracted, the invoice total depends on the refunds made before it was created
			// and on how they were made (quantities only), so it is not known.
			$expected = $this->subtracts_refunds( $order ) ? null : (float) $order->get_total();
		} elseif ( 'cancel' === $document['type'] && $document['refund_id'] ) {
			$refund   = wc_get_order( $document['refund_id'] );
			$expected = $refund instanceof WC_Order_Refund ? -1 * (float) $refund->get_amount() : null;
		} elseif ( 'cancel' === $document['type'] ) {
			// Without credit notes per refund, one credit note has all refunds of the order, or the whole order.
			$expected = -1 * ( $order->get_refunds() ? (float) $order->get_total_refunded() : (float) $order->get_total() );
		}

		/**
		 * Filters the total with VAT a document must have to be sent via Peppol (eFaktúra).
		 *
		 * Shops that change the document items with other filters can return the total they expect. Return null (or
		 * false, or an empty string) to send the document without checking its total.
		 *
		 * @since 1.65.0
		 *
		 * @param float|null $expected    Expected total with VAT, negative for a credit note. Null when not known.
		 * @param WC_Order   $order       Order.
		 * @param string     $type        Document type: 'regular' (invoice) or 'cancel' (credit note).
		 * @param int        $document_id SuperFaktura ID of the document.
		 */
		$expected = apply_filters( 'sf_peppol_expected_total', $expected, $order, $document['type'], (int) $document_id );

		return ( null === $expected || false === $expected || '' === $expected || ! is_numeric( $expected ) ) ? null : (float) $expected;
	}

	/**
	 * Whether the invoice of the order leaves out refunded quantities: the setting is on and the order has a refund.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function subtracts_refunds( $order ) {
		return 'yes' === get_option( 'woocommerce_sf_product_subtract_refunded_qty', 'no' ) && (bool) $order->get_refunds();
	}

	/**
	 * Step in cents to which SuperFaktura rounds the cash payment of the document, when the plugin asked it to add
	 * a rounding item: 5 cents in euros, whole crowns in Czech crowns. Other currencies are not rounded.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $document Document from get_documents().
	 * @return int 0 when the document has no rounding item.
	 */
	private function cash_rounding_step( $order, $document ) {
		// A credit note of refunds (one refund, or the whole order with refunds) has no rounding item.
		$of_refunds = ! empty( $document['refund_id'] ) || ( 'cancel' === $document['type'] && $order->get_refunds() );
		if ( ! $this->wc_sf->invoice_generator->asks_cash_rounding( $order, $of_refunds ) ) {
			return 0;
		}

		$steps = array(
			'EUR' => 5,
			'CZK' => 100,
		);

		return $steps[ $order->get_currency() ] ?? 0;
	}

	/**
	 * Check before sending via Peppol that the document total in SuperFaktura equals the order, to the cent. A
	 * document created or regenerated before the order changed, or one rounded differently, is not sent. A deducted
	 * deposit counts as billed, and a cash rounding item the plugin asked for may change the total by half a rounding
	 * step.
	 *
	 * @param WC_Order  $order       Order.
	 * @param int       $document_id SuperFaktura ID of the document.
	 * @param array     $document    Document from get_documents().
	 * @param WC_SF_Api $api         API client.
	 * @return bool|WP_Error True when the document can be sent, false when it could not be loaded, WP_Error when
	 *                       its total differs.
	 */
	private function check_total( $order, $document_id, $document, $api ) {
		// Tax documents for a received payment are created by SuperFaktura from the payment.
		if ( ! $this->checks_total() || ! in_array( $document['type'], array( 'regular', 'cancel' ), true ) ) {
			return true;
		}

		$expected = $this->expected_total( $order, $document_id, $document );
		if ( null === $expected ) {
			// A document held for its total stays held: it goes only with "Send despite the difference".
			$state = $this->get_state( $order, $document_id );
			if ( self::is_total_mismatch( $state ) ) {
				return new WP_Error( 'peppol_total_mismatch', $this->total_mismatch_message( $order, $state ), array( 'keep' => true ) );
			}

			if ( 'regular' === $document['type'] && $this->subtracts_refunds( $order ) ) {
				$this->log( $order, $document, 'peppol_send', null, 'Total not checked: refunded quantities are subtracted on the invoice.' );
			}
			return true;
		}

		$view = $api->invoice( $document_id );
		if ( ! is_object( $view ) || ! isset( $view->Invoice->amount, $view->Invoice->vat ) ) {
			return false;
		}

		$total = (float) $view->Invoice->amount + (float) $view->Invoice->vat;

		// The invoice of a proforma invoice with a tax document deducts the paid deposit as items marked tax_deposit;
		// the invoice still bills the whole order.
		foreach ( (array) ( $view->InvoiceItem ?? array() ) as $item ) {
			if ( ! empty( $item->tax_deposit ) ) {
				$total -= (float) ( $item->item_price_vat ?? 0 );
			}
		}

		// SuperFaktura keeps totals to the cent, also when the shop shows prices with more or fewer decimals.
		$decimals       = 2;
		$total_cents    = (int) round( $total * 100 );
		$expected_cents = (int) round( $expected * 100 );
		if ( $total_cents === $expected_cents ) {
			return true;
		}

		// SuperFaktura rounds the cash payment to the nearest step: the total is a multiple of the step, at most half
		// a step from the order.
		$step = $this->cash_rounding_step( $order, $document );
		if ( $step && 0 === $total_cents % $step && 2 * abs( $total_cents - $expected_cents ) <= $step ) {
			return true;
		}

		// Held before with the same totals (checked again by a credit note, a bulk action or a status change): the
		// order already has the note and the log its row.
		$state = $this->get_state( $order, $document_id );
		if ( self::is_total_mismatch( $state ) && isset( $state['total_cents'], $state['expected_cents'] ) && $total_cents === (int) $state['total_cents'] && $expected_cents === (int) $state['expected_cents'] ) {
			return new WP_Error( 'peppol_total_mismatch', $this->total_mismatch_message( $order, $state ), array( 'keep' => true ) );
		}

		$this->log( $order, $document, 'peppol_send', self::LOG_STATUS_TOTAL_MISMATCH, sprintf( 'Not sent: document total %s, expected %s.', wc_format_decimal( $total, $decimals ), wc_format_decimal( $expected, $decimals ) ) );

		return new WP_Error(
			'peppol_total_mismatch',
			$this->total_mismatch_text( $order, $total, $expected, false ),
			array(
				'total_cents'    => $total_cents,
				'expected_cents' => $expected_cents,
				// The order notes are outside the Invoices box, so the note says where the link and the PDF are.
				'note'           => $this->total_mismatch_text( $order, $total, $expected, true ),
			)
		);
	}

	/**
	 * What to do with a document whose total differs from the order.
	 *
	 * @param WC_Order $order    Order.
	 * @param float    $total    Total of the document.
	 * @param float    $expected Total the document should have.
	 * @param bool     $in_note  True for the order note, which also says where the link and the PDF are.
	 * @return string
	 */
	private function total_mismatch_text( $order, $total, $expected, $in_note ) {
		$total_text    = html_entity_decode( wp_strip_all_tags( wc_price( $total, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
		$expected_text = html_entity_decode( wp_strip_all_tags( wc_price( $expected, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );

		if ( $in_note ) {
			// Translators: %1$s Document total, %2$s Expected total.
			return sprintf( __( 'The document total (%1$s) differs from the order (%2$s). If the difference is only rounding, send the document with the "Send despite the difference" link in the Invoices box. If the order changed after the document was created, check the PDF of the document there before sending.', 'woocommerce-superfaktura' ), $total_text, $expected_text );
		}

		// Shown in the Invoices box, next to the "Send despite the difference" link.
		// Translators: %1$s Document total, %2$s Expected total.
		return sprintf( __( 'The document total (%1$s) differs from the order (%2$s). If the difference is only rounding, send the document with the "Send despite the difference" link. If the order changed after the document was created, check the PDF of the document before sending.', 'woocommerce-superfaktura' ), $total_text, $expected_text );
	}

	/**
	 * Message of a document held for its total, built from the saved totals. The saved message is in the language
	 * and with the link names of the moment the document was held; version 1.65.0 named the link "Send anyway".
	 *
	 * @param WC_Order $order Order.
	 * @param array    $state Peppol state of a document held for its total.
	 * @return string
	 */
	public function total_mismatch_message( $order, $state ) {
		if ( ! isset( $state['total_cents'], $state['expected_cents'] ) ) {
			return (string) ( $state['message'] ?? '' );
		}

		return $this->total_mismatch_text( $order, (int) $state['total_cents'] / 100, (int) $state['expected_cents'] / 100, false );
	}

	/**
	 * Send a document again, scheduled after SuperFaktura could not be reached.
	 *
	 * @param int $order_id    Order ID.
	 * @param int $document_id SuperFaktura ID of the document.
	 * @param int $attempt     Number of the attempt.
	 */
	public function scheduled_send( $order_id, $document_id, $attempt ) {
		$order = wc_get_order( $order_id );
		$state = $order ? $this->get_state( $order, $document_id ) : null;
		if ( ! $order || ( null !== $state && 'retry' !== $state['status'] ) ) {
			return;
		}

		$this->send_document( $order, (int) $document_id, (int) $attempt );
	}

	/**
	 * Schedule a check of the sending status.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @param int      $attempt     Index in CHECK_DELAYS.
	 */
	private function schedule_check( $order, $document_id, $attempt ) {
		if ( ! isset( self::CHECK_DELAYS[ $attempt ] ) ) {
			return;
		}

		$args = array(
			'order_id'    => $order->get_id(),
			'document_id' => (int) $document_id,
			'attempt'     => (int) $attempt,
		);

		if ( 0 === (int) $attempt ) {
			// A new chain of checks only when the document has none pending.
			foreach ( array_keys( self::CHECK_DELAYS ) as $index ) {
				if ( false !== as_next_scheduled_action( 'sf_peppol_check_status', array_merge( $args, array( 'attempt' => $index ) ), 'woocommerce-superfaktura' ) ) {
					return;
				}
			}
		} elseif ( false !== as_next_scheduled_action( 'sf_peppol_check_status', $args, 'woocommerce-superfaktura' ) ) {
			return;
		}

		as_schedule_single_action( time() + self::CHECK_DELAYS[ $attempt ], 'sf_peppol_check_status', $args, 'woocommerce-superfaktura' );
	}

	/**
	 * Scheduled check of the sending status.
	 *
	 * @param int $order_id    Order ID.
	 * @param int $document_id SuperFaktura ID of the document.
	 * @param int $attempt     Index in CHECK_DELAYS.
	 */
	public function scheduled_check( $order_id, $document_id, $attempt ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// The notification from SuperFaktura may have brought the outcome already.
		if ( self::is_final( $this->get_state( $order, (int) $document_id ) ) ) {
			return;
		}

		$this->check_status( $order, (int) $document_id, (int) $attempt );
	}

	/**
	 * Read the sending status of a document from SuperFaktura and save it.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @param int|null $attempt     Index in CHECK_DELAYS for a scheduled check, null for a check from the order box.
	 * @return true|WP_Error
	 */
	public function check_status( $order, $document_id, $attempt = null ) {
		$documents = $this->get_documents( $order );
		$state     = $this->get_state( $order, $document_id );
		if ( ! isset( $documents[ $document_id ] ) || null === $state ) {
			return new WP_Error( 'peppol_unknown_document', __( 'The document was not sent via Peppol.', 'woocommerce-superfaktura' ) );
		}

		if ( in_array( $state['status'], array( 'error', 'retry' ), true ) ) {
			return true;
		}

		$document = $documents[ $document_id ];
		$api      = $this->wc_sf->sf_api( $this->wc_sf->invoice_generator->get_order_api_credentials( $order ) );
		$response = $api->getPeppolStatus( $document_id );

		if ( ! is_object( $response ) || ! empty( $response->error ) || empty( $response->data->status ) ) {
			$error   = $this->response_error( $api, $response );
			$message = $this->error_message( $error );
			$this->log( $order, $document, 'peppol_status', (int) ( $error['status'] ?? 999 ), $this->log_text( $error ) );

			if ( null !== $attempt ) {
				$this->schedule_check( $order, $document_id, $attempt + 1 );
			}

			return new WP_Error( 'peppol_status_failed', $message );
		}

		$state = $this->apply_status( $order, $document, $document_id, $state, $response->data );

		if ( null !== $attempt && ! self::is_final( $state ) ) {
			$this->schedule_check( $order, $document_id, $attempt + 1 );
		}

		return true;
	}

	/**
	 * Save a sending status from SuperFaktura, write it to the log and the order notes and announce a change.
	 *
	 * @param WC_Order $order       Order.
	 * @param array    $document    Document from get_documents().
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @param array    $state       Saved state.
	 * @param object   $data        Status with status, provider_status, failure_code and operation_id.
	 * @param string   $source      'check' for a status check, 'webhook' for a notification from SuperFaktura.
	 * @param string   $event_at    Time of the notification, for notifications only.
	 * @return array New state.
	 */
	private function apply_status( $order, $document, $document_id, $state, $data, $source = 'check', $event_at = '' ) {
		$text      = function( $value ) {
			return is_scalar( $value ) ? (string) $value : '';
		};
		$new_state = array(
			'status'          => $text( $data->status ?? '' ),
			'provider_status' => $text( $data->provider_status ?? '' ),
			'failure_code'    => $text( $data->failure_code ?? '' ),
			'operation_id'    => $text( $data->operation_id ?? ( $state['operation_id'] ?? '' ) ),
			'error_code'      => '',
			'message'         => '',
			'checked_at'      => time(),
		);
		if ( '' !== $event_at ) {
			$new_state['event_at'] = $event_at;
		}
		$failed    = self::is_failed( $new_state );

		$this->log(
			$order,
			$document,
			'peppol_status',
			$failed ? self::LOG_STATUS_FAILED : null,
			( 'webhook' === $source ? 'Notification from SuperFaktura. ' : '' ) . sprintf( 'Status: %s, provider status: %s, failure code: %s', $new_state['status'], $new_state['provider_status'] ? $new_state['provider_status'] : '-', $new_state['failure_code'] ? $new_state['failure_code'] : '-' )
		);

		$old_label = $this->state_label( $state );
		$this->save_state( $order, $document_id, $new_state );
		$state     = $this->get_state( $order, $document_id );
		$new_label = $this->state_label( $state );

		if ( $old_label !== $new_label ) {
			if ( $failed && '' !== $new_state['failure_code'] ) {
				$new_label .= ' (' . $new_state['failure_code'] . ')';
			}

			// Translators: %1$s Document, e.g. "invoice IN260614", %2$s State, e.g. "Delivered".
			$order->add_order_note( sprintf( __( 'eFaktúra, %1$s: %2$s.', 'woocommerce-superfaktura' ), $this->document_label( $document ), $new_label ) );

			/**
			 * Fires when the Peppol (eFaktúra) state of an invoice or a credit note changes.
			 *
			 * @since 1.61.0
			 *
			 * @param WC_Order $order       Order.
			 * @param int      $document_id SuperFaktura ID of the document.
			 * @param array    $state       State with 'status', 'provider_status', 'failure_code' and more, see the
			 *                              SuperFaktura API documentation of the Peppol sending status.
			 */
			do_action( 'sf_peppol_status_changed', $order, $document_id, $state );
		}

		return $state;
	}

	/**
	 * URL SuperFaktura notifies when the outcome of a sending is known, or empty when the shop cannot receive it.
	 *
	 * SuperFaktura needs a public HTTPS address, so local sites and sites without HTTPS check the status only.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function webhook_url( $order ) {
		$url       = add_query_arg(
			array(
				'callback' => 'wc_sf_peppol_status',
				'order_id' => $order->get_id(),
			),
			site_url( '/' )
		);
		$available = 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && 'local' !== wp_get_environment_type();

		/**
		 * Filters whether SuperFaktura notifies the shop when the outcome of a Peppol (eFaktúra) sending is known.
		 *
		 * Without the notification, the plugin checks the status in SuperFaktura several times after sending.
		 *
		 * @since 1.63.0
		 *
		 * @param bool     $available Whether the shop can receive the notification. Default true for HTTPS sites
		 *                            that are not local.
		 * @param WC_Order $order     Order.
		 */
		return apply_filters( 'sf_peppol_webhook', $available, $order ) ? $url : '';
	}

	/**
	 * Secret SuperFaktura signs the notifications with.
	 *
	 * @return string
	 */
	private function webhook_secret() {
		$secret = (string) get_option( 'wc_sf_peppol_webhook_secret', '' );
		if ( '' === $secret ) {
			// add_option() does not overwrite a secret another request created meanwhile, so read it back.
			add_option( 'wc_sf_peppol_webhook_secret', bin2hex( random_bytes( 32 ) ), '', false );
			$secret = (string) get_option( 'wc_sf_peppol_webhook_secret', '' );
		}

		return $secret;
	}

	/**
	 * Receive the notification about the outcome of a Peppol sending.
	 */
	public function receive_webhook() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Signed by SuperFaktura.
		if ( ! isset( $_GET['callback'] ) || 'wc_sf_peppol_status' !== $_GET['callback'] ) {
			return;
		}

		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$body      = (string) file_get_contents( 'php://input' );
		$timestamp = isset( $_SERVER['HTTP_X_SUPERFAKTURA_WEBHOOK_TIMESTAMP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SUPERFAKTURA_WEBHOOK_TIMESTAMP'] ) ) : '';
		$signature = isset( $_SERVER['HTTP_X_SUPERFAKTURA_WEBHOOK_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SUPERFAKTURA_WEBHOOK_SIGNATURE'] ) ) : '';
		$secret    = (string) get_option( 'wc_sf_peppol_webhook_secret', '' );

		// A signed request older than a day is not accepted again.
		if ( '' === $secret || '' === $timestamp || '' === $signature || ! ctype_digit( $timestamp ) || DAY_IN_SECONDS < abs( time() - (int) $timestamp ) || ! hash_equals( 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret ), $signature ) ) {
			status_header( 401 );
			exit();
		}

		$event = json_decode( $body );
		if ( ! is_object( $event ) || empty( $event->event_id ) ) {
			status_header( 400 );
			exit();
		}

		// Other events are accepted and left alone.
		if ( 'invoice.peppol.status_changed' !== ( $event->event_type ?? '' ) || ! isset( $event->data->invoice_id, $event->data->status ) || ! is_scalar( $event->data->status ) ) {
			status_header( 200 );
			exit();
		}

		// Deliveries are retried, an event already accepted is accepted again without a change.
		$events = get_option( 'wc_sf_peppol_webhook_events', array() );
		$events = is_array( $events ) ? $events : array();
		if ( in_array( (string) $event->event_id, $events, true ) ) {
			status_header( 200 );
			exit();
		}

		// Two deliveries of the same event at the same moment: only one of them is processed.
		$claim = $this->claim_webhook_event( (string) $event->event_id );
		if ( ! $claim ) {
			status_header( 200 );
			exit();
		}

		// Another request may have finished the same event just before the claim.
		$done = get_option( 'wc_sf_peppol_webhook_events', array() );
		if ( is_array( $done ) && in_array( (string) $event->event_id, $done, true ) ) {
			$this->release_webhook_event( $claim );
			status_header( 200 );
			exit();
		}

		$order       = $order_id ? wc_get_order( $order_id ) : false;
		$document_id = (int) $event->data->invoice_id;
		$documents   = $order ? $this->get_documents( $order ) : array();
		$state       = $order ? $this->get_state( $order, $document_id ) : null;
		$event_at    = isset( $event->occurred_at ) && is_string( $event->occurred_at ) ? (string) strtotime( $event->occurred_at ) : '';

		// The sending request has not saved the state yet: SuperFaktura retries the notification later. The same
		// holds for a document sent again after a failure, while the state still belongs to the earlier sending.
		$event_operation = isset( $event->data->operation_id ) && is_scalar( $event->data->operation_id ) ? (string) $event->data->operation_id : '';
		$other_operation = null !== $state && '' !== $event_operation && ! empty( $state['operation_id'] ) && $event_operation !== (string) $state['operation_id'];
		if ( isset( $documents[ $document_id ] ) && ( null === $state || ( $other_operation && self::is_final( $state ) ) ) ) {
			$this->release_webhook_event( $claim );
			status_header( 409 );
			exit();
		}

		// A document the shop does not know any more (for example a deleted order) is accepted so it is not sent
		// again. A known outcome is not replaced, and an older notification that arrives late changes nothing.
		$older = '' !== $event_at && ! empty( $state['event_at'] ) && (int) $event_at < (int) $state['event_at'];
		if ( isset( $documents[ $document_id ] ) && ! self::is_final( $state ) && ! $older ) {
			$state = $this->apply_status( $order, $documents[ $document_id ], $document_id, $state, $event->data, 'webhook', $event_at );

			// Without the outcome yet, one check later in case no further notification comes.
			if ( ! self::is_final( $state ) ) {
				$this->schedule_check( $order, $document_id, count( self::CHECK_DELAYS ) - 1 );
			}
		}

		$events   = get_option( 'wc_sf_peppol_webhook_events', array() );
		$events   = is_array( $events ) ? $events : array();
		$events[] = (string) $event->event_id;
		update_option( 'wc_sf_peppol_webhook_events', array_slice( $events, -200 ), false );
		$this->release_webhook_event( $claim );

		status_header( 200 );
		exit();
	}

	/**
	 * Claim a notification for processing. The database accepts the claim only once, so a second delivery at the
	 * same moment is not processed. A claim older than five minutes belongs to a request that did not finish.
	 *
	 * @param string $event_id Event ID.
	 * @return string Claim name, or empty when another request is processing the event.
	 */
	private function claim_webhook_event( $event_id ) {
		global $wpdb;

		$claim = 'wc_sf_peppol_event_' . md5( $event_id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- An atomic insert, add_option() would overwrite.
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $claim, (string) time() ) ) ) {
			return $claim;
		}

		$claimed_at = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $claim ) );

		// Released by the other request meanwhile: claim it once more.
		if ( null === $claimed_at ) {
			return $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $claim, (string) time() ) ) ? $claim : '';
		}

		$claimed_at = (int) $claimed_at;
		if ( time() - $claimed_at < 5 * MINUTE_IN_SECONDS ) {
			return '';
		}

		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), $claim, (string) $claimed_at ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return $taken ? $claim : '';
	}

	/**
	 * Release a claimed notification.
	 *
	 * @param string $claim Claim name.
	 */
	private function release_webhook_event( $claim ) {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => $claim ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether a document the plugin wants to change was sent via Peppol from SuperFaktura itself.
	 *
	 * The plugin knows only what it sent, so before it changes an invoice or a credit note while sending via Peppol
	 * is on, it asks SuperFaktura. A document found there is followed like one the plugin sent.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the document.
	 * @return bool
	 */
	public function is_sent_in_superfaktura( $order, $document_id ) {
		$documents = $this->get_documents( $order );
		if ( ! $document_id || ! isset( $documents[ $document_id ] ) || ! $this->should_send( $order, $documents[ $document_id ]['type'] ) ) {
			return false;
		}

		// A document held for its total may have been sent directly in SuperFaktura.
		$state = $this->get_state( $order, $document_id );
		if ( null !== $state && ! self::is_total_mismatch( $state ) ) {
			return $this->is_locked( $order, $document_id );
		}

		$api      = $this->wc_sf->sf_api( $this->wc_sf->invoice_generator->get_order_api_credentials( $order ) );
		$response = $api->getPeppolStatus( $document_id );
		if ( ! is_object( $response ) || ! empty( $response->error ) || empty( $response->data->status ) ) {
			// Not sent (404), or not known now: the document stays as the plugin knows it.
			$error = $this->response_error( $api, $response );
			if ( 'peppol.send_status_not_found' === ( $error['error_code'] ?? '' ) ) {
				$this->log( $order, $documents[ $document_id ], 'peppol_status', null, 'Not sent via Peppol yet.' );
			} else {
				$this->log( $order, $documents[ $document_id ], 'peppol_status', (int) ( $error['status'] ?? 999 ), $this->log_text( $error ) );
			}
			return false;
		}

		$state = array(
			'status'          => (string) $response->data->status,
			'provider_status' => (string) ( $response->data->provider_status ?? '' ),
			'failure_code'    => (string) ( $response->data->failure_code ?? '' ),
			'operation_id'    => (string) ( $response->data->operation_id ?? '' ),
			'error_code'      => '',
			'message'         => '',
			'sent_at'         => time(),
			'checked_at'      => time(),
		);
		$this->log( $order, $documents[ $document_id ], 'peppol_status', self::is_failed( $state ) ? self::LOG_STATUS_FAILED : null, sprintf( 'Sent from SuperFaktura. Status: %s, provider status: %s', $state['status'], $state['provider_status'] ? $state['provider_status'] : '-' ) );
		$this->save_state( $order, $document_id, $state );

		if ( ! self::is_final( $state ) ) {
			$this->schedule_check( $order, $document_id, 0 );
		}

		return ! self::is_failed( $state );
	}

	/**
	 * Error of a request: the API client's last error, or an error answered with a successful HTTP status.
	 *
	 * @param WC_SF_Api $api      API client.
	 * @param mixed     $response Response.
	 * @return array Keys status, message, error_code and data.
	 */
	private function response_error( $api, $response ) {
		if ( is_object( $response ) && ! empty( $response->error ) ) {
			return array(
				'status'     => (int) $response->error,
				'message'    => is_scalar( $response->error_message ?? null ) ? (string) $response->error_message : '',
				'error_code' => is_scalar( $response->error_code ?? null ) ? (string) $response->error_code : '',
				'data'       => $response->data ?? null,
			);
		}

		$error = $api->getLastError();
		if ( ! $error && is_object( $response ) ) {
			// A successful answer without the expected data.
			$error = array(
				'status'  => 999,
				'message' => self::UNEXPECTED_RESPONSE,
			);
		}

		return $error;
	}

	/**
	 * Translated reason of a refused or failed request. The response itself is in error_response().
	 *
	 * @param array $error Last error of the API client.
	 * @return string
	 */
	public function error_message( $error ) {
		$error_code = (string) ( $error['error_code'] ?? '' );
		$data       = $error['data'] ?? null;

		if ( 'peppol.sending_not_available' === $error_code && is_object( $data ) && 'REGISTRATION_MISSING' === ( $data->reason ?? '' ) ) {
			return __( 'eFaktúra is not activated for the company in SuperFaktura.', 'woocommerce-superfaktura' );
		}

		if ( 'peppol.precheck_failed' === $error_code && $this->get_issues( $error ) ) {
			return __( 'SuperFaktura found problems in the document. Correct them, then send the document again.', 'woocommerce-superfaktura' );
		}

		// Nothing came back at all: no message, no error code and no reason.
		$reason = is_object( $data ) && ! empty( $data->reason ) && is_scalar( $data->reason );
		if ( '' === trim( (string) ( $error['message'] ?? '' ) ) && '' === $error_code && ! $reason ) {
			return __( 'SuperFaktura did not answer.', 'woocommerce-superfaktura' );
		}

		return __( 'The request to SuperFaktura failed.', 'woocommerce-superfaktura' );
	}

	/**
	 * Response of SuperFaktura to a refused or failed request, as it came, to show apart from the translated reason.
	 *
	 * @param array $error Last error of the API client.
	 * @return string
	 */
	public function error_response( $error ) {
		$error_code = (string) ( $error['error_code'] ?? '' );
		$data       = $error['data'] ?? null;

		if ( 'peppol.sending_not_available' === $error_code && is_object( $data ) && 'REGISTRATION_MISSING' === ( $data->reason ?? '' ) ) {
			return '';
		}

		$issues = $this->get_issues( $error );
		if ( 'peppol.precheck_failed' === $error_code && $issues ) {
			return implode( '; ', $issues );
		}

		$message = trim( (string) ( $error['message'] ?? '' ) );
		if ( self::UNEXPECTED_RESPONSE === $message ) {
			// The plugin's own text.
			$message = '';
		}
		if ( '' === $message ) {
			// Without a message the error code is what SuperFaktura said.
			$message = $error_code;
		}
		if ( is_object( $data ) && ! empty( $data->reason ) && is_scalar( $data->reason ) ) {
			$message .= ' (' . $data->reason . ')';
		}

		return trim( $message );
	}

	/**
	 * Problems SuperFaktura found when checking a document before sending it.
	 *
	 * @param array $error Last error of the API client.
	 * @return string[]
	 */
	private function get_issues( $error ) {
		$data = $error['data'] ?? null;
		if ( ! is_object( $data ) || empty( $data->issues ) ) {
			return array();
		}

		$issues = array();
		foreach ( (array) $data->issues as $issue ) {
			if ( is_scalar( $issue ) ) {
				$issues[] = (string) $issue;
			} elseif ( is_object( $issue ) || is_array( $issue ) ) {
				$issue    = (array) $issue;
				$text     = $issue['message'] ?? ( $issue['description'] ?? ( $issue['text'] ?? '' ) );
				$issues[] = is_scalar( $text ) && '' !== (string) $text ? (string) $text : wp_json_encode( $issue );
			}
		}

		return $issues;
	}

	/**
	 * Untranslated text of a refused or failed request for the API log: error code, reason, message and problems.
	 *
	 * @param array $error Last error of the API client.
	 * @return string
	 */
	private function log_text( $error ) {
		$data = $error['data'] ?? null;
		$text = (string) ( $error['error_code'] ?? '' );
		if ( is_object( $data ) && ! empty( $data->reason ) && is_scalar( $data->reason ) ) {
			$text .= ' (' . $data->reason . ')';
		}

		$message = trim( (string) ( $error['message'] ?? '' ) );
		if ( '' !== $message ) {
			$text .= ( '' !== $text ? ': ' : '' ) . $message;
		}

		$issues = $this->get_issues( $error );
		if ( $issues ) {
			$text .= ' ' . implode( '; ', $issues );
		}

		return '' !== $text ? $text : WC_SuperFaktura::LOG_NO_REASON;
	}

	/**
	 * Write a Peppol request to the API log.
	 *
	 * @param WC_Order $order        Order.
	 * @param array    $document     Document from get_documents().
	 * @param string   $request_type 'peppol_send' or 'peppol_status'.
	 * @param int|null $status       Status, null on success.
	 * @param string   $message      Message.
	 */
	private function log( $order, $document, $request_type, $status, $message ) {
		$this->wc_sf->wc_sf_log(
			array(
				'order_id'         => $order->get_id(),
				'document_type'    => $document['type'],
				'request_type'     => $request_type,
				'response_status'  => $status,
				'response_message' => mb_substr( ( '' !== $document['number'] ? $document['number'] . ': ' : '' ) . $message, 0, 1024 ),
			)
		);
	}
}
