<?php
/**
 * SuperFaktúra WooCommerce Admin.
 *
 * @package   SuperFaktúra WooCommerce
 * @author    2day.sk <superfaktura@2day.sk>
 * @copyright 2022 2day.sk s.r.o., Webikon s.r.o.
 * @license   GPL-2.0+
 * @link      https://www.superfaktura.sk/integracia/
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * WC_SF_Admin.
 *
 * @package SuperFaktúra WooCommerce
 * @author  2day.sk <superfaktura@2day.sk>
 */
class WC_SF_Admin {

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

		add_action( 'admin_init', array( $this, 'admin_init' ) );
        add_action( 'admin_notices', array( $this, 'admin_notices' ) );
        add_action( 'admin_notices', array( __CLASS__, 'order_number_notice_all' ) );
        add_action( 'woocommerce_settings_superfaktura', array( __CLASS__, 'order_number_notice' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'admin_enqueue_scripts' ) );
        add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
        add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_oss_status' ) );
    }

    /**
     * Initialize hooks.
     */
	public function init() {
        add_action( 'admin_head', array( $this, 'add_admin_css' ) );
		add_action( 'woocommerce_get_settings_pages', array( $this, 'woocommerce_settings' ) );
        add_filter( 'woocommerce_admin_order_actions', array( $this, 'add_custom_order_status_actions_button' ), 100, 2 );
	}

	/**
     * Process input for admin pages.
     */
    public function admin_init() {
		if ( isset( $_GET['sf_regen'] ) || isset( $_GET['sf_invoice_proforma_create'] ) || isset( $_GET['sf_invoice_regular_create'] ) || isset( $_GET['sf_invoice_cancel_create'] ) || isset( $_GET['sf_peppol_send'] ) || isset( $_GET['sf_peppol_check'] ) ) {
			if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_GET['sf_order'] ) ) {
				wp_die( 'Unauthorized' );
			}

			$order_id = (int) $_GET['sf_order'];

			// The links carry a nonce, so that a document cannot be created or regenerated from a link on another site.
			// A link without a valid nonce (built elsewhere, or from a page open for too long) asks for confirmation first.
			$nonce_action = 'wc_sf_document_action_' . $order_id;
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), $nonce_action ) ) {
				$this->confirm_document_action( $nonce_action );
			}

			$result     = true;
			$result_msg = '';
			if ( isset( $_GET['sf_regen'] ) ) {
				$result      = $this->wc_sf->sf_regen_invoice( $order_id );
				$result_msg .= 'regen';
			} elseif ( isset( $_GET['sf_invoice_proforma_create'] ) ) {
				$order       = wc_get_order( $order_id );
				$result      = $this->wc_sf->invoice_generator->generate_invoice( $order, 'proforma', isset( $_GET['force_create'] ) );
				$result_msg .= 'proforma';
			} elseif ( isset( $_GET['sf_invoice_regular_create'] ) ) {
				$order       = wc_get_order( $order_id );
				$result      = $this->wc_sf->invoice_generator->generate_invoice( $order, 'regular', isset( $_GET['force_create'] ) );
				$result_msg .= 'regular';
			} elseif ( isset( $_GET['sf_invoice_cancel_create'] ) ) {
				$order  = wc_get_order( $order_id );
				$refund = null;
				if ( isset( $_GET['sf_refund'] ) ) {
					// Credit note of one refund of this order.
					$refund = wc_get_order( (int) $_GET['sf_refund'] );
					if ( ! ( $refund instanceof WC_Order_Refund ) || (int) $refund->get_parent_id() !== $order_id ) {
						wp_die( 'Unauthorized' );
					}
				}
				$result      = $this->wc_sf->invoice_generator->generate_invoice( $order, 'cancel', isset( $_GET['force_create'] ), $refund );
				$result_msg .= 'cancel';
			} elseif ( isset( $_GET['sf_peppol_send'] ) || isset( $_GET['sf_peppol_check'] ) ) {
				$order       = wc_get_order( $order_id );
				$document_id = (int) ( $_GET['sf_document'] ?? 0 );
				if ( ! $order ) {
					wp_die( 'Unauthorized' );
				}

				if ( isset( $_GET['sf_peppol_send'] ) ) {
					// "Send despite the difference" skips the check only for a document held for its total.
					$anyway      = isset( $_GET['sf_peppol_anyway'] ) && WC_SF_Peppol::is_total_mismatch( $this->wc_sf->peppol->get_state( $order, $document_id ) );
					$result      = $this->wc_sf->peppol->send_document( $order, $document_id, 0, $anyway );
					$result_msg .= 'peppol_send';
				} else {
					$result      = $this->wc_sf->peppol->check_status( $order, $document_id );
					$result_msg .= 'peppol_check';
				}
			}

			if ( is_wp_error( $result ) ) {
				$result_msg = array_key_first( $result->errors );
			} elseif ( $result_msg ) {
				$result_msg .= ( false === $result ) ? '_failed' : '_ok';
			}

			wp_safe_redirect( admin_url( 'post.php?post=' . $order_id . '&action=edit&sf_msg=' . $result_msg ) );
			die();
		}

		if ( isset( $_GET['sf_hide_order_number_notice'] ) ) {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( 'Unauthorized' );
			}
			check_admin_referer( 'wc_sf_hide_order_number_notice' );

			update_option( 'wc_sf_order_number_notice_hidden', 1 );
			wp_safe_redirect( remove_query_arg( array( 'sf_hide_order_number_notice', '_wpnonce' ) ) );
			exit;
		}
    }

    /**
     * Ask for confirmation of a document action requested by a link without a valid nonce, then stop.
     *
     * Uses WordPress's own texts, so the screen is translated without plugin language files.
     *
     * @param string $nonce_action Nonce action for the confirmed link.
     */
    private function confirm_document_action( $nonce_action ) {
		$confirm_url = wp_nonce_url( remove_query_arg( '_wpnonce' ), $nonce_action );
		$cancel_url  = wp_get_referer() ? wp_get_referer() : admin_url();

		wp_die(
			'<p>' . esc_html__( 'Are you sure you want to do this?' ) . '</p>' .
			'<p><a class="button button-primary" href="' . esc_url( $confirm_url ) . '">' . esc_html__( 'Continue' ) . '</a> ' .
			'<a class="button" href="' . esc_url( $cancel_url ) . '">' . esc_html__( 'Cancel' ) . '</a></p>',
			'',
			array( 'response' => 403 )
		);
    }

    /**
     * URL of a document action (create or regenerate a document) for the order edit screen.
     *
     * The URL is already HTML-escaped by wp_nonce_url(), ready for an href attribute.
     *
     * @param string $action       Action query argument, e.g. sf_invoice_regular_create.
     * @param int    $order_id     Order ID.
     * @param bool   $force_create Create a new document even if the order already has one.
     * @param int    $refund_id    Refund for the credit note of one refund, 0 for none.
     * @param int    $document_id  SuperFaktura ID of the document for a Peppol action, 0 for none.
     * @return string
     */
    private function document_action_url( $action, $order_id, $force_create = false, $refund_id = 0, $document_id = 0, $extra_args = array() ) {
		$args = array_merge( array( $action => 1 ), $extra_args );
		if ( $force_create ) {
			$args['force_create'] = 1;
		}
		$args['sf_order'] = $order_id;
		if ( $refund_id ) {
			$args['sf_refund'] = $refund_id;
		}
		if ( $document_id ) {
			$args['sf_document'] = $document_id;
		}

		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin.php' ) ), 'wc_sf_document_action_' . $order_id );
    }

    /**
     * Process notices for admin pages.
     */
    public function admin_notices() {
		// Show API usage notice.
		$api_usage = get_option( 'woocommerce_sf_api_usage', [] );
		if ( $api_usage && 0 >= $api_usage['dailyremaining'] && time() < strtotime( $api_usage['dailyreset'] ) ) {
			$api_usage_notice = '
				<strong><big>' . __( 'SuperFaktúra', 'woocommerce-superfaktura' ) . '</big></strong><br>
				<p>' . __( 'You have exceeded the allowed number of API requests / day. If you issue a large number of invoices, you can increase this number.', 'woocommerce-superfaktura' ) . '</p>
				<a class="button button-primary" href="https://moja.superfaktura.sk/shoppings/index/api_limit_increase/recommended_increase:' . ( ceil ( ( abs( $api_usage['dailyremaining'] ) + 100 ) / 1000 ) * 1000 ) . '/recommended_duration:8">' . __( 'Increase the number of API requests', 'woocommerce-superfaktura' ) . '</a>
			';

			echo sprintf( wp_kses( '<div class="notice notice-error"><p>%s</p></div>', $this->wc_sf->allowed_tags ), $api_usage_notice );
		}

		// Show notices saved in database.
		$admin_notices = get_option( 'woocommerce_sf_admin_notices', array() );
		if ( ! empty( $admin_notices ) ) {
			foreach ( $admin_notices as $admin_notice ) {
				echo sprintf( wp_kses( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $this->wc_sf->allowed_tags ), $admin_notice['type'], $admin_notice['text'] );
			}
			delete_option( 'woocommerce_sf_admin_notices' );
		}

		// Show notices based on GET parameter.
		if ( ! isset( $_GET['sf_msg'] ) || empty( $_GET['sf_msg'] ) ) {
			return;
		}

		// Translators: %s API log URL.
		$see_api_log = sprintf( __( 'See <a href="%s">API log</a> for more information.', 'woocommerce-superfaktura' ), admin_url( 'admin.php?page=wc-settings&tab=superfaktura&section=api_log' ) );

		switch ( $_GET['sf_msg'] ) {

			case 'proforma_ok':
				echo wp_kses( '<div class="notice notice-success is-dismissible"><p>' . __( 'Proforma invoice was created.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'regular_ok':
				echo wp_kses( '<div class="notice notice-success is-dismissible"><p>' . __( 'Invoice was created.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'cancel_ok':
				echo wp_kses( '<div class="notice notice-success is-dismissible"><p>' . __( 'Credit note was created.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'attach_failed':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'The invoice SuperFaktura issued from the paid proforma invoice could not be attached to the order. Try again later.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'regen_ok':
				echo wp_kses( '<div class="notice notice-success is-dismissible"><p>' . __( 'Documents were regenerated.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'proforma_failed':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'Proforma invoice was not created.', 'woocommerce-superfaktura' ) . ' ' . $see_api_log . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'regular_failed':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'Invoice was not created.', 'woocommerce-superfaktura' ) . ' ' . $see_api_log . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'cancel_failed':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'Credit note was not created.', 'woocommerce-superfaktura' ) . ' ' . $see_api_log . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'regen_failed':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'Documents were not regenerated.', 'woocommerce-superfaktura' ) . ' ' . $see_api_log . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'retry_pending':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'The previous attempt to create the document failed. A retry is scheduled. It first checks in SuperFaktura whether the document was created and creates it only if it was not. Wait for the retry.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'check_failed':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'The document was not created or changed, because the plugin could not check its current state in SuperFaktura. Try again later.', 'woocommerce-superfaktura' ) . ' ' . $see_api_log . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'duplicate_document':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'Document was not created, because it already exists.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'peppol_sent':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'Document was not changed, because it was sent via Peppol (eFaktúra). It can be corrected by a credit note only.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'peppol_send_ok':
				echo wp_kses( '<div class="notice notice-success is-dismissible"><p>' . __( 'The document was handed over for sending via Peppol (eFaktúra).', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'peppol_check_ok':
				echo wp_kses( '<div class="notice notice-success is-dismissible"><p>' . __( 'The eFaktúra status was updated.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'peppol_retry':
				echo wp_kses( '<div class="notice notice-warning is-dismissible"><p>' . __( 'SuperFaktúra could not be reached. The plugin will try to send the document via Peppol again later.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'peppol_already_sent':
				echo wp_kses( '<div class="notice notice-warning is-dismissible"><p>' . __( 'The document was already sent via Peppol.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'peppol_not_sent':
			case 'peppol_unknown_document':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'The document was not sent via Peppol (eFaktúra). The reason is in the order notes.', 'woocommerce-superfaktura' ) . ' ' . $see_api_log . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'peppol_total_mismatch':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'The document was not sent via Peppol (eFaktúra), because its total in SuperFaktura differs from the order. The amounts are in the order notes.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'peppol_invoice_first':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'The invoice of this credit note has to be sent via Peppol first.', 'woocommerce-superfaktura' ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			case 'peppol_status_failed':
				echo wp_kses( '<div class="notice notice-error is-dismissible"><p>' . __( 'The eFaktúra status could not be read.', 'woocommerce-superfaktura' ) . ' ' . $see_api_log . '</p></div>', $this->wc_sf->allowed_tags );
				break;

			default:
				echo wp_kses( '<div class="notice notice-warning is-dismissible"><p>' . wp_unslash( $_GET['sf_msg'] ) . '</p></div>', $this->wc_sf->allowed_tags );
				break;
		}
    }

    /**
     * Avoid double notice on superfaktura settings tab.
     */
    public static function order_number_notice_all() {
		if ( isset( $_GET['page'], $_GET['tab'] ) && 'wc-settings' === $_GET['page'] && 'superfaktura' === $_GET['tab'] ) {
			return;
		}

		self::order_number_notice();
    }

    /**
     * Display warning if we use custom numbering + [ORDER_NUMBER] variable and do not have active plugin Woocommerce Sequential Order Numbers.
     */
    public static function order_number_notice() {
		if ( ! is_admin() || defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return;
		}

		// Only users who manage the shop can fix the numbering or hide the warning.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( is_plugin_active( 'woocommerce-sequential-order-numbers/woocommerce-sequential-order-numbers.php' )
			|| is_plugin_active( 'woocommerce-sequential-order-numbers-pro/woocommerce-sequential-order-numbers.php' )
			|| is_plugin_active( 'woocommerce-sequential-order-numbers-pro/woocommerce-sequential-order-numbers-pro.php' )
		) {
			return;
		}

		if ( 'no' === get_option( 'woocommerce_sf_invoice_custom_num' ) ) {
			return;
		}

		if ( get_option( 'wc_sf_order_number_notice_hidden' ) ) {
			return;
		}

		$tmpl1 = get_option( 'woocommerce_sf_invoice_proforma_id' ) ?? '';
		$tmpl2 = get_option( 'woocommerce_sf_invoice_regular_id' ) ?? '';
		$tmpl3 = get_option( 'woocommerce_sf_invoice_cancel_id' ) ?? '';
		if ( false !== strpos( $tmpl1 . $tmpl2 . $tmpl3, '[ORDER_NUMBER]' ) ) {
			// Translators: %1$s Order number, %2$s Plugin name.
			echo '<div class="notice notice-error is-dismissible">';
			echo '<p><strong>SuperFaktúra Woocommerce</strong>: ' . sprintf( __( 'You use variable %1$s in your invoice nr. or proforma invoice nr., but the plugin "%2$s" is not activated. This may cause that your invoice numbers will not be sequential.', 'woocommerce-superfaktura' ), '[ORDER_NUMBER]', 'WooCommerce Sequential Order Numbers' ) . '</p>';
			echo '<p><a href="' . esc_url( wp_nonce_url( add_query_arg( 'sf_hide_order_number_notice', 1 ), 'wc_sf_hide_order_number_notice' ) ) . '">' . __( 'Hide notification forever', 'woocommerce-superfaktura' ) . '</a></p>';
			echo '</div>';
		}
    }

    /**
     * Register scripts for admin pages.
     */
    public function admin_enqueue_scripts() {
		wp_enqueue_script( 'wc-sf-admin-js', plugins_url( 'assets/js/admin.js', WC_SF_FILE_PATH ), array( 'jquery' ), $this->wc_sf->version, true );
		wp_localize_script(
			'wc-sf-admin-js',
			'wc_sf',
			array(
				'ajaxnonce' => wp_create_nonce( 'ajax_validation' ),
				'i18n'      => array(
					'show'   => __( 'Show', 'woocommerce-superfaktura' ),
					'hide'   => __( 'Hide', 'woocommerce-superfaktura' ),
					'copy'   => __( 'Copy', 'woocommerce-superfaktura' ),
					'copied' => __( 'Copied', 'woocommerce-superfaktura' ),
				),
			)
		);
    }

    /**
     * Create invoices meta box in order screen.
     */
    public function add_meta_boxes() {
		try {
			$screen = $this->wc_sf->hpos_enabled() ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		} catch ( Exception $e ) {
			$screen = 'shop_order';
		}

		add_meta_box( 'wc_sf_invoice_box', __( 'Invoices', 'woocommerce-superfaktura' ), array( $this, 'add_box' ), $screen, 'side' );
    }

    /**
     * Create invoices meta box content.
     *
     * @param WP_Post $post Post.
     */
    public function add_box( $post ) {
		if ( $post instanceof WC_Order ) {
			$order = $post;
		}
		else {
			$order = wc_get_order( $post->ID );
		}

		$proforma = $order->get_meta( 'wc_sf_invoice_proforma', true );
		$invoice  = $order->get_meta( 'wc_sf_invoice_regular', true );
		$cancel   = $order->get_meta( 'wc_sf_invoice_cancel', true );

		echo wp_kses( '<p><strong>' . __( 'View Generated Invoices', 'woocommerce-superfaktura' ) . '</strong>:', $this->wc_sf->allowed_tags );
		if ( empty( $proforma ) && empty( $invoice ) ) {
			echo wp_kses( '<br>' . __( 'No invoice was generated', 'woocommerce-superfaktura' ), $this->wc_sf->allowed_tags );
		}
		echo wp_kses( '</p>', $this->wc_sf->allowed_tags );

		if ( ! empty( $proforma ) ) {
			$error_html = sprintf( '%s<br><a href="%s">%s</a>', __( 'Proforma could not be found in SuperFaktura.', 'woocommerce-superfaktura' ), $this->document_action_url( 'sf_invoice_proforma_create', $order->get_id(), true ), __( 'Create new proforma invoice', 'woocommerce-superfaktura' ) );
			echo wp_kses( '<p><a href="' . $proforma . '" class="button sf-url-check" data-error="' . htmlentities( $error_html ) . '" target="_blank">' . __( 'Proforma', 'woocommerce-superfaktura' ) . '</a></p>', $this->wc_sf->allowed_tags );
		} elseif ( 'yes' === get_option( 'woocommerce_sf_invoice_proforma_manual', 'no' ) ) {
			echo wp_kses( '<p><a href="' . $this->document_action_url( 'sf_invoice_proforma_create', $order->get_id() ) . '" class="sf-prevent-duplicity">' . __( 'Create proforma invoice', 'woocommerce-superfaktura' ) . '</a></p>', $this->wc_sf->allowed_tags );
		}

		foreach ( WC_SF_Peppol::get_tax_documents( $order ) as $tax_id => $tax_document ) {
			// Translators: %s Tax document number.
			$label = sprintf( __( 'Tax document %s', 'woocommerce-superfaktura' ), $tax_document['number'] );
			echo wp_kses( '<p><a href="' . esc_url( $tax_document['pdf'] ) . '" class="button sf-url-check" data-error="' . htmlentities( __( 'Tax document could not be found in SuperFaktura.', 'woocommerce-superfaktura' ) ) . '" target="_blank">' . esc_html( $label ) . '</a></p>', $this->wc_sf->allowed_tags );
			$this->peppol_box( $order, (int) $tax_id );
		}

		if ( ! empty( $invoice ) ) {
			$error_html = sprintf( '%s<br><a href="%s">%s</a>', __( 'Invoice could not be found in SuperFaktura.', 'woocommerce-superfaktura' ), $this->document_action_url( 'sf_invoice_regular_create', $order->get_id(), true ), __( 'Create new invoice', 'woocommerce-superfaktura' ) );
			echo wp_kses( '<p><a href="' . $invoice . '" class="button sf-url-check" data-error="' . htmlentities( $error_html ) . '" target="_blank">' . __( 'Invoice', 'woocommerce-superfaktura' ) . '</a></p>', $this->wc_sf->allowed_tags );
			$this->peppol_box( $order, (int) $order->get_meta( 'wc_sf_internal_regular_id', true ) );
		} elseif ( 'yes' === get_option( 'woocommerce_sf_invoice_regular_manual', 'no' ) ) {
			echo wp_kses( '<p><a href="' . $this->document_action_url( 'sf_invoice_regular_create', $order->get_id() ) . '" class="sf-prevent-duplicity">' . __( 'Create invoice', 'woocommerce-superfaktura' ) . '</a></p>', $this->wc_sf->allowed_tags );
		}

		if ( ! empty( $cancel ) ) {
			$error_html = sprintf( '%s<br><a href="%s">%s</a>', __( 'Credit note could not be found in SuperFaktura.', 'woocommerce-superfaktura' ), $this->document_action_url( 'sf_invoice_cancel_create', $order->get_id(), true ), __( 'Create new credit note', 'woocommerce-superfaktura' ) );
			echo wp_kses( '<p><a href="' . $cancel . '" class="button sf-url-check" data-error="' . htmlentities( $error_html ) . '" target="_blank">' . __( 'Credit note', 'woocommerce-superfaktura' ) . '</a></p>', $this->wc_sf->allowed_tags );
			$this->peppol_box( $order, (int) $order->get_meta( 'wc_sf_internal_cancel_id', true ) );
		} elseif ( ! empty( $invoice ) && ( $this->wc_sf->auto_credit_notes() ? ! $order->get_refunds() && in_array( $order->get_status(), array( 'cancelled', 'failed' ), true ) : ( $order->get_refunds() || in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ) ) ) ) {
			// With credit notes for refunds, a refunded order gets them per refund below.
			echo wp_kses( '<p><a href="' . $this->document_action_url( 'sf_invoice_cancel_create', $order->get_id() ) . '" class="sf-prevent-duplicity">' . __( 'Create credit note', 'woocommerce-superfaktura' ) . '</a></p>', $this->wc_sf->allowed_tags );
		}

		$this->refund_credit_notes_box( $order, $invoice );

		if ( ( ! empty( $proforma ) || ! empty( $invoice ) ) && $this->wc_sf->invoice_generator->sf_can_regenerate( $order ) ) {
			echo wp_kses( '<p><a href="' . esc_url( $this->document_action_url( 'sf_regen', $order->get_id() ) ) . '" class="sf-prevent-duplicity">' . __( 'Regenerate existing invoices', 'woocommerce-superfaktura' ) . '</a></p>', $this->wc_sf->allowed_tags );
		}

		/**
		 * Fires at the end of the SuperFaktura box in the order edit screen, after the document buttons and links.
		 *
		 * @since 1.9.59
		 *
		 * @param WC_Order $order   Order.
		 * @param string   $invoice Link to the invoice PDF, empty when the order has no invoice.
		 */
		do_action( 'sf_metabox_after_invoice_generate_button', $order, $invoice );
    }

	/**
	 * eFaktúra state of a document under its button in the SuperFaktura box, with links to send it via Peppol
	 * or to check the sending status.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $document_id SuperFaktura ID of the document.
	 */
	private function peppol_box( $order, $document_id ) {
		$peppol    = $this->wc_sf->peppol;
		$documents = $peppol->get_documents( $order );
		if ( ! $document_id || ! isset( $documents[ $document_id ] ) ) {
			return;
		}

		$state = $peppol->get_state( $order, $document_id );
		$send  = $peppol->enabled() && $peppol->should_send( $order, $documents[ $document_id ]['type'] );
		if ( null === $state && ! $send ) {
			return;
		}

		if ( null === $state ) {
			$text = __( 'Not sent yet', 'woocommerce-superfaktura' );
		} else {
			$text = $peppol->state_label( $state );
			if ( ! empty( $state['sent_at'] ) ) {
				$text .= ', ' . date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['sent_at'] + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
			}
		}

		$html = '<p class="wc-sf-peppol"><strong>' . esc_html__( 'eFaktúra', 'woocommerce-superfaktura' ) . ':</strong> ' . esc_html( $text );
		// The message of a held document is built now: the saved one may name the links as an older version did.
		$message = WC_SF_Peppol::is_total_mismatch( $state ) ? $peppol->total_mismatch_message( $order, $state ) : ( $state['message'] ?? '' );
		if ( '' !== (string) $message ) {
			$html .= '<br><em>' . esc_html( $message ) . '</em>';
		}
		if ( ! empty( $state['response'] ) ) {
			$html .= $this->wc_sf->technical_response_html( $state['response'] );
		}

		// A credit note waits for its invoice. A send scheduled again that did not run for two hours can be repeated.
		$invoice_ready = 'cancel' !== $documents[ $document_id ]['type'] || $peppol->can_follow_invoice( $order ) || null === $peppol->get_state( $order, (int) $order->get_meta( 'wc_sf_internal_regular_id', true ) );
		$stuck_retry   = null !== $state && 'retry' === $state['status'] && (int) ( $state['sent_at'] ?? 0 ) < time() - 2 * HOUR_IN_SECONDS;
		if ( $send && $invoice_ready && ( null === $state || WC_SF_Peppol::is_failed( $state ) || $stuck_retry ) ) {
			// A document held for its total: the first link compares the totals again and sends only when they match.
			// With the check turned off since, the link sends without comparing and keeps its general name.
			$held    = WC_SF_Peppol::is_total_mismatch( $state );
			$recheck = $held && $peppol->checks_total();
			$html .= '<br><a href="' . $this->document_action_url( 'sf_peppol_send', $order->get_id(), false, 0, $document_id ) . '" class="sf-prevent-duplicity">' . ( $recheck ? esc_html__( 'Check again', 'woocommerce-superfaktura' ) : esc_html__( 'Send via Peppol', 'woocommerce-superfaktura' ) ) . '</a>';
			if ( $held ) {
				// On its own line: the two names do not fit beside each other in the box.
				$html .= '<br><a href="' . $this->document_action_url( 'sf_peppol_send', $order->get_id(), false, 0, $document_id, array( 'sf_peppol_anyway' => 1 ) ) . '" class="sf-prevent-duplicity">' . esc_html__( 'Send despite the difference', 'woocommerce-superfaktura' ) . '</a>';
			}
		} elseif ( null !== $state && ! in_array( $state['status'], array( 'error', 'retry' ), true ) && ! WC_SF_Peppol::is_final( $state ) ) {
			$html .= '<br><a href="' . $this->document_action_url( 'sf_peppol_check', $order->get_id(), false, 0, $document_id ) . '">' . esc_html__( 'Check status', 'woocommerce-superfaktura' ) . '</a>';
		}

		echo wp_kses( $html . '</p>', $this->wc_sf->allowed_tags );
	}

	/**
	 * Credit notes of the order's refunds in the SuperFaktura box: a button for each, and a link to create the missing ones.
	 *
	 * Credit notes of deleted refunds stay listed, they exist in SuperFaktura.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $invoice Link to the invoice PDF, empty when the order has no invoice.
	 */
	private function refund_credit_notes_box( $order, $invoice ) {
		foreach ( WC_SF_Invoice::get_refund_credit_notes( $order ) as $refund_id => $credit_note ) {
			$error_html = sprintf( '%s<br><a href="%s">%s</a>', __( 'Credit note could not be found in SuperFaktura.', 'woocommerce-superfaktura' ), $this->document_action_url( 'sf_invoice_cancel_create', $order->get_id(), true, $refund_id ), __( 'Create new credit note', 'woocommerce-superfaktura' ) );
			if ( ! wc_get_order( $refund_id ) ) {
				// The refund was deleted, a new credit note cannot be created for it.
				$error_html = __( 'Credit note could not be found in SuperFaktura.', 'woocommerce-superfaktura' );
			}

			// Translators: %s Credit note number.
			$label = sprintf( __( 'Credit note %s', 'woocommerce-superfaktura' ), $credit_note['number'] );
			echo wp_kses( '<p><a href="' . esc_url( $credit_note['pdf'] ) . '" class="button sf-url-check" data-error="' . htmlentities( $error_html ) . '" target="_blank">' . esc_html( $label ) . '</a></p>', $this->wc_sf->allowed_tags );
			$this->peppol_box( $order, (int) ( $credit_note['id'] ?? 0 ) );
		}

		if ( empty( $invoice ) || ! $this->wc_sf->auto_credit_notes() ) {
			return;
		}

		foreach ( array_reverse( WC_SF_Invoice::get_refunds_without_credit_note( $order ) ) as $refund ) {
			// Translators: %1$d Refund ID, %2$s Refunded amount.
			$label = sprintf( __( 'Create credit note for refund #%1$d (%2$s)', 'woocommerce-superfaktura' ), $refund->get_id(), wp_strip_all_tags( wc_price( $refund->get_amount(), array( 'currency' => $order->get_currency() ) ) ) );
			echo wp_kses( '<p><a href="' . $this->document_action_url( 'sf_invoice_cancel_create', $order->get_id(), false, $refund->get_id() ) . '" class="sf-prevent-duplicity">' . esc_html( $label ) . '</a></p>', $this->wc_sf->allowed_tags );
		}
	}

	/**
	 * Under the billing address, next to the company IDs: whether documents of the order are One Stop Shop (OSS)
	 * sales and why, decided by the same code as when a document is created. Only when OSS is on in the settings.
	 *
	 * @param WC_Order $order Order.
	 */
	public function render_oss_status( $order ) {
		// Only real orders: not subscriptions (same hook) and not a new order before its first save.
		if ( 'yes' !== get_option( 'woocommerce_sf_oss', 'no' ) || ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || 'auto-draft' === $order->get_status() ) {
			return;
		}

		try {
			$generator = $this->wc_sf->invoice_generator;
			$status    = $generator->get_oss_status( $order, $generator->get_client_data( $order, false ) );
		} catch ( Throwable $e ) {
			// Third-party filters must never break the order screen.
			return;
		}

		switch ( $status['reason'] ) {
			case 'vat_id':
				/* translators: %s: customer's VAT ID */
				$reason = sprintf( __( 'Customer has a VAT ID (%s).', 'woocommerce-superfaktura' ), $status['ic_dph'] );
				break;
			case 'no_country':
				$reason = __( 'The order has no tax country.', 'woocommerce-superfaktura' );
				break;
			case 'base_country':
				/* translators: %s: country code */
				$reason = sprintf( __( "The tax country is the shop's country (%s).", 'woocommerce-superfaktura' ), $status['tax_country'] );
				break;
			case 'not_eu':
				/* translators: %s: country code */
				$reason = sprintf( __( 'The tax country (%s) is not in the EU.', 'woocommerce-superfaktura' ), $status['tax_country'] );
				break;
			default:
				/* translators: %s: country code */
				$reason = sprintf( __( 'The tax country (%s) is another EU country and the customer has no VAT ID.', 'woocommerce-superfaktura' ), $status['tax_country'] );
		}
		if ( '' !== $status['tax_country'] && strtoupper( (string) $order->get_billing_country() ) !== $status['tax_country'] ) {
			// The address shown above is not the one the order is taxed by.
			$reason .= ' ' . __( 'WooCommerce sets the tax country by the "Calculate tax based on" setting, for local pickup usually by the shop\'s address.', 'woocommerce-superfaktura' );
		}
		if ( $status['filtered'] ) {
			$reason .= ' ' . __( 'The result was changed by the sf_invoice_oss filter.', 'woocommerce-superfaktura' );
		}

		echo '<p class="wc-sf-oss-status"><strong>' . esc_html__( 'OSS', 'woocommerce-superfaktura' ) . ':</strong><br>'
			. esc_html( ( $status['oss'] ? _x( 'Yes.', 'OSS status', 'woocommerce-superfaktura' ) : _x( 'No.', 'OSS status', 'woocommerce-superfaktura' ) ) . ' ' . $reason )
			. '<br><span class="description">' . esc_html__( 'Applies to documents created now.', 'woocommerce-superfaktura' ) . '</span></p>';
	}

    /**
     * Add custom order status actions button.
     */
    public function add_custom_order_status_actions_button( $actions, $order ) {
		if ( 'yes' === get_option( 'woocommerce_sf_invoice_download_button_actions', false ) ) {
			$action_slug = 'invoice';

			$pdf = $order->get_meta( 'wc_sf_invoice_proforma', true );
			if ( $pdf ) {
				$actions[ $action_slug ] = array(
					'url'    => $pdf,
					'name'   => __( 'Proforma', 'woocommerce-superfaktura' ),
					'action' => $action_slug,
				);
			}
			$pdf = $order->get_meta( 'wc_sf_invoice_regular', true );
			if ( $pdf ) {
				$actions[ $action_slug ] = array(
					'url'    => $pdf,
					'name'   => __( 'Invoice', 'woocommerce-superfaktura' ),
					'action' => $action_slug,
				);
			}
		}

		return $actions;
    }

    /**
     * Add admin CSS.
     */
    public function add_admin_css() {
		echo wp_kses(
			'
				<style>
				.wc-action-button-invoice::after {
					font-family: woocommerce !important;
					content: "\e00a" !important;
				}
				p.description .button {
					font-style: normal;
				}
				.wc-sf-api-test-loading,
				.wc-sf-api-test-ok,
				.wc-sf-api-test-fail {
					display: none;
					vertical-align: middle;
				}
				table.wc-sf-api-log {
					border-spacing: 0;
				}
				table.wc-sf-api-log th,
				table.wc-sf-api-log td {
					margin: 0;
					padding: 6px 12px;
					text-align: left;
				}
				table.wc-sf-api-log tr.odd td {
					background: #fff;
				}
				table.wc-sf-api-log tr.error td {
					color: #f00;
				}
				table.wc-sf-api-log td .description {
					color: #50575e;
				}
				.wc-sf-oss-status .description {
					font-size: 12px;
					font-style: italic;
				}

				#woocommerce_wi_invoice_creation1-description + .form-table tr:nth-child(odd) th,
				#woocommerce_wi_invoice_creation1-description + .form-table tr:nth-child(odd) td,
				#woocommerce_wi_invoice_creation3-description + .form-table tr:nth-child(odd) th,
				#woocommerce_wi_invoice_creation3-description + .form-table tr:nth-child(odd) td {
					padding-bottom: 0;
				}
				#woocommerce_wi_invoice_creation1-description + .form-table tr:nth-child(even) th,
				#woocommerce_wi_invoice_creation1-description + .form-table tr:nth-child(even) td,
				#woocommerce_wi_invoice_creation3-description + .form-table tr:nth-child(even) th,
				#woocommerce_wi_invoice_creation3-description + .form-table tr:nth-child(even) td {
					padding-top: 0;
				}

				.sf-notice-info {
					margin: 24px 0;
					padding: 12px 24px;
					color: #004085;
					background-color: #cce5ff;
					border: 1px solid #b8daff;
				}

				.sf-notice-error {
					margin: 24px 0;
					padding: 12px 24px;
					color: #721c24;
					background-color: #f8d7da;
					border: 1px solid #f5c6cb;
				}

				.wc-sf-url-error,
				.wc-sf-url-error a {
					color: #f00;
				}
				.wc-sf-secret-actions {
					margin-left: 6px;
				}
				.wc-sf-secret-actions .button + .button {
					margin-left: 4px;
				}
				</style>
			',
			$this->wc_sf->allowed_tags
		);
    }

	/**
	 * Create tab in WooCommerce settings.
	 *
	 * @param array $settings WooCommerce settings.
	 */
	public function woocommerce_settings( $settings ) {
		require_once plugin_dir_path( WC_SF_FILE_PATH ) . 'includes/class-wc-sf-settings.php';
		$settings[] = new WC_SF_Settings( $this->wc_sf );
		return $settings;
	}
}
