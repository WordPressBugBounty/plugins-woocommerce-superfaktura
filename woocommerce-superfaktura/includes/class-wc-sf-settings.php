<?php
/**
 * SuperFaktúra WooCommerce.
 *
 * @package   SuperFaktúra WooCommerce
 * @author    2day.sk <superfaktura@2day.sk>
 * @copyright 2022 2day.sk s.r.o., Webikon s.r.o.
 * @license   GPL-2.0+
 * @link      https://www.superfaktura.sk/integracia/
 */

/**
 * WC_Settings_SuperFaktura.
 *
 * @package SuperFaktúra WooCommerce
 * @author  2day.sk <superfaktura@2day.sk>
 */
class WC_SF_Settings extends WC_Settings_Page {

    /**
     * Instance of WC_SuperFaktura.
     *
     * @var WC_SuperFaktura
     */
    private $wc_sf;

	/**
	 * A notice to show on the settings screen
	 *
	 * @var string
	 */
	protected $notice;

	/**
	 * Titles of the settings whose saved ID is not in the lists of the SuperFaktúra company.
	 *
	 * @var string[]
	 */
	protected $missing_ids = array();

	/**
	 * Why the posted Secret Key was not saved and the current key was kept: 'empty' or 'invalid'.
	 *
	 * @var string|false
	 */
	protected $secret_key_kept = false;

	/**
	 * Entries on one page of the API log.
	 */
	const API_LOG_PER_PAGE = 100;

	/**
	 * Whether the settings screen is being rendered. The lists of the SuperFaktúra company are loaded only then, so
	 * saving the settings or any other use of the settings fields never calls the API.
	 *
	 * @var bool
	 */
	protected $rendering = false;

	/**
	 * Allowed tags in HTML output.
	 *
	 * @var array
	 */
	protected $allowed_tags;

	/**
	 * Initialize the class and set its properties.
	 */
	public function __construct( $wc_sf ) {
		$this->wc_sf = $wc_sf;

		$this->id    = 'superfaktura';
		$this->label = __( 'SuperFaktúra', 'woocommerce-superfaktura' );

		add_filter( 'woocommerce_settings_tabs_array', array( $this, 'add_settings_page' ), 20 );
		add_action( 'woocommerce_settings_' . $this->id, array( $this, 'output' ) );
		add_action( 'woocommerce_settings_save_' . $this->id, array( $this, 'save' ) );
		add_action( 'woocommerce_sections_' . $this->id, array( $this, 'output_sections' ) );
		add_filter( 'woocommerce_settings-' . $this->id, array( $this, 'filter_settings_for_rest_api' ), 100 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_woocommerce_sf_sync_secret_key', array( $this, 'keep_secret_key' ) );
		add_action( 'admin_footer', array( $this, 'api_log_filter_form' ) );
		add_action( 'woocommerce_admin_field_wc_sf_api_log', array( $this, 'output_api_log' ) );

		$this->notice = null;
		$this->allowed_tags = wp_kses_allowed_html( 'post' );
		$this->allowed_tags['style'] = array( 'type' );
	}



	/**
	 * Get or create default secret key.
	 */
	private function get_or_create_default_secret_key() {
		$secret_key = get_option( 'woocommerce_sf_sync_secret_key', false );
		if ( false === $secret_key ) {
			$secret_key = $this->create_default_secret_key();
			update_option( 'woocommerce_sf_sync_secret_key', $secret_key );
		}

		return $secret_key;
	}



	/**
	 * Create default secret key.
	 */
	private function create_default_secret_key() {
		return WC_SF_Helper::generate_secret_key();
	}



	/**
	 * Check whether the current request targets the WooCommerce settings REST API.
	 *
	 * @return bool
	 */
	private function is_settings_rest_api_request() {
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return false;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';

		return 1 === preg_match( '#/wc/v\d+/settings(?:/|$)#', $request_uri );
	}



	/**
	 * Remove sensitive settings from WooCommerce settings REST API responses.
	 *
	 * @param array $settings Settings array.
	 * @return array
	 */
	public function filter_settings_for_rest_api( $settings ) {
		if ( ! $this->is_settings_rest_api_request() ) {
			return $settings;
		}

		$sensitive_setting_ids = array(
			'woocommerce_sf_apikey',
			'woocommerce_sf_sync_secret_key',
		);

		return array_values(
			array_filter(
				$settings,
				function( $setting ) use ( $sensitive_setting_ids ) {
					return ! isset( $setting['id'] ) || ! in_array( $setting['id'], $sensitive_setting_ids, true );
				}
			)
		);
	}



	/**
	 * Get data from SuperFaktura.
	 *
	 * @param string $error_message Custom error message to use if the API call fails.
	 * @return mixed|null Response data or null on failure.
	 */
	private function get_sf_data($error_message = null) {
		try {
			$api = $this->wc_sf->sf_api();
			$response = $api->get( '/dashboard/full_data' );

			if ( empty( $response ) ) {
				$error = $api->getLastError();
				throw new Exception( (string) ( $error['message'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped when shown.
			}

			return $response;
		} catch ( Exception $e ) {
			if ($error_message === null) {
				$error_message = __( 'Data could not be loaded from SuperFaktura.', 'woocommerce-superfaktura' );
			}
			$this->notice = esc_html( $error_message ) . $this->wc_sf->technical_response_html( $e->getMessage() );
			return null;
		}
	}


	/**
	 * Get list of payment methods from SuperFaktura.
	 */
	private function get_sf_payment_methods() {
		$payment_methods = array(
			'0' => __( 'Don\'t use', 'woocommerce-superfaktura' ),
		);

		$error_message = __( 'Payment methods could not be loaded from SuperFaktura.', 'woocommerce-superfaktura' );
		$response = $this->get_sf_data($error_message);

		if ( $response ) {
			foreach ( $response->company->custom_options->invoice->payment as $payment ) {
				if ( 1 != $payment->active || 'custom' === $payment->key ) {
					continue;
				}
				$payment_methods[$payment->key] = $payment->name;
			}
		} else {
			// Fallback to default payment methods.
			$payment_methods = array_merge( $payment_methods, array(
				'cash'          => __( 'Cash', 'woocommerce-superfaktura' ),
				'cod'           => __( 'Cash on delivery', 'woocommerce-superfaktura' ),
				'transfer'      => __( 'Transfer', 'woocommerce-superfaktura' ),
				'card'          => __( 'Card', 'woocommerce-superfaktura' ),
				'credit'        => __( 'Credit card', 'woocommerce-superfaktura' ),
				'debit'         => __( 'Debit card', 'woocommerce-superfaktura' ),
				'barion'        => __( 'Barion', 'woocommerce-superfaktura' ),
				'besteron'      => __( 'Besteron', 'woocommerce-superfaktura' ),
				'gopay'         => __( 'GoPay', 'woocommerce-superfaktura' ),
				'paypal'        => __( 'Paypal', 'woocommerce-superfaktura' ),
				'trustpay'      => __( 'Trustpay', 'woocommerce-superfaktura' ),
				'viamo'         => __( 'Viamo', 'woocommerce-superfaktura' ),
				'inkaso'        => __( 'Encashment', 'woocommerce-superfaktura' ),
				'postal_order'  => __( 'Postal money order', 'woocommerce-superfaktura' ),
				'accreditation' => __( 'Mutual credit', 'woocommerce-superfaktura' ),
			) );
		}

		$payment_methods['other'] = __( 'Other', 'woocommerce-superfaktura' );

		return $payment_methods;
	}

	/**
	 * Get list of shipping methods from SuperFaktura.
	 */
	private function get_sf_shipping_methods() {
		$shipping_methods = array(
			'0' => __( 'Don\'t use', 'woocommerce-superfaktura' ),
		);

		$error_message = __( 'Shipping methods could not be loaded from SuperFaktura.', 'woocommerce-superfaktura' );
		$response = $this->get_sf_data($error_message);

		if ( $response ) {
			foreach ( $response->company->custom_options->invoice->delivery as $delivery ) {
				if ( 1 != $delivery->active || 'custom' === $delivery->key ) {
					continue;
				}
				$shipping_methods[$delivery->key] = $delivery->name;
			}
		} else {
			// Fallback to default shipping methods.
			$shipping_methods = array_merge( $shipping_methods, array(
				'mail'         => __( 'By mail', 'woocommerce-superfaktura' ),
				'courier'      => __( 'By courier', 'woocommerce-superfaktura' ),
				'personal'     => __( 'Personal pickup', 'woocommerce-superfaktura' ),
				'haulage'      => __( 'Freight', 'woocommerce-superfaktura' ),
				'pickup_point' => __( 'Pickup point', 'woocommerce-superfaktura' ),
			) );
		}

		return $shipping_methods;
	}



	/**
	 * Create sections.
	 */
	public function get_sections() {

		$sections = array(
			''                 => __( 'Authorization', 'woocommerce-superfaktura' ),
			'invoice'          => __( 'Invoice', 'woocommerce-superfaktura' ),
			'invoice_creation' => __( 'Invoice Creation', 'woocommerce-superfaktura' ),
			'efaktura'         => __( 'eFaktúra', 'woocommerce-superfaktura' ),
			'integration'      => __( 'Integration', 'woocommerce-superfaktura' ),
			'payment'          => __( 'Payment', 'woocommerce-superfaktura' ),
			'shipping'         => __( 'Shipping', 'woocommerce-superfaktura' ),
			'accounting'       => __( 'Accounting', 'woocommerce-superfaktura' ),
			'api_log'          => __( 'API log', 'woocommerce-superfaktura' ),
			'tools'            => __( 'Tools', 'woocommerce-superfaktura' ),
			'help'             => __( 'Help', 'woocommerce-superfaktura' ),
		);

		// eFaktúra via Peppol is sent by SuperFaktúra SK only.
		if ( 'sk' !== get_option( 'woocommerce_sf_lang', 'sk' ) ) {
			unset( $sections['efaktura'] );
		}

		return apply_filters( 'woocommerce_get_sections_' . $this->id, $sections );
	}



	/**
	 * Get gateway title, handling WooPayments and other gateways.
	 *
	 * @param object $gateway Payment gateway object.
	 * @return string Gateway title.
	 */
	private function get_gateway_title( $gateway ) {
		// WooPayments gateways
		if ( ! empty( $gateway->method_title ) && $gateway->method_title === 'WooPayments' ) {
			if ( $gateway->id === 'woocommerce_payments' ) {
				// Main WooPayments gateway is for credit cards
				return 'WooPayments - Credit Card';
			} else {
				return 'WooPayments - ' . ucfirst( str_replace( array( 'woocommerce_payments_', '_' ), array( '', ' ' ), $gateway->id ) );
			}
		}

		// Use title if available for non-WooPayments gateways
		if ( ! empty( $gateway->title ) ) {
			return $gateway->title;
		}

		// Fallback to method_title
		return $gateway->method_title;
	}



	/**
	 * Create settings.
	 *
	 * @param string $current_section Optional. Defaults to empty string.
	 */
	public function get_settings( $current_section = '' ) {
		$wc_gateways = WC()->payment_gateways();
		$gateways    = $wc_gateways->payment_gateways;

		$settings = array();
		switch ( $current_section ) {

			case 'invoice':
				$settings = array(
					array(
						'title' => __( 'Invoice Options', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title2',
					),
					array(
						'title' => __( 'Proforma Invoice Sequence ID', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_proforma_invoice_sequence_id',
						'desc'  => '',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Invoice Sequence ID', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_invoice_sequence_id',
						'desc'  => '',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Credit Note Sequence ID', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_cancel_sequence_id',
						'desc'  => '',
						'type'  => 'text',
					),
					array(
						'title'   => __( 'Custom invoice numbering', 'woocommerce-superfaktura' ),
						'desc'    => __( 'Use custom invoice numbering (this is a deprecated option, please use sequence IDs above instead)', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_invoice_custom_num',
						'default' => 'no',
						'type'    => 'checkbox',
					),
					array(
						'title'   => __( 'Proforma Invoice Nr.', 'woocommerce-superfaktura' ),
						// Translators: %s Available tags.
						'desc'    => sprintf( __( 'Available Tags: %s', 'woocommerce-superfaktura' ), '[YEAR], [YEAR_SHORT], [MONTH], [DAY], [COUNT], [ORDER_NUMBER]' ),
						'id'      => 'woocommerce_sf_invoice_proforma_id',
						'default' => 'ZAL[YEAR][MONTH][COUNT]',
						'type'    => 'text',
						'class'   => 'custom-invoice-numbering-item',
					),
					array(
						'title'   => __( 'Invoice Nr.', 'woocommerce-superfaktura' ),
						// Translators: %s Available tags.
						'desc'    => sprintf( __( 'Available Tags: %s', 'woocommerce-superfaktura' ), '[YEAR], [YEAR_SHORT], [MONTH], [DAY], [COUNT], [ORDER_NUMBER]' ),
						'id'      => 'woocommerce_sf_invoice_regular_id',
						'default' => '[YEAR][MONTH][COUNT]',
						'type'    => 'text',
						'class'   => 'custom-invoice-numbering-item',
					),
					array(
						'title'   => __( 'Credit Note Nr.', 'woocommerce-superfaktura' ),
						// Translators: %s Available tags.
						'desc'    => sprintf( __( 'Available Tags: %s', 'woocommerce-superfaktura' ), '[YEAR], [YEAR_SHORT], [MONTH], [DAY], [COUNT], [ORDER_NUMBER]' ),
						'id'      => 'woocommerce_sf_invoice_cancel_id',
						'default' => '[YEAR][MONTH][COUNT]',
						'type'    => 'text',
						'class'   => 'custom-invoice-numbering-item',
					),
					array(
						'title'             => __( 'Current Proforma Invoice Number for [COUNT]', 'woocommerce-superfaktura' ),
						'id'                => 'woocommerce_sf_invoice_proforma_count',
						'default'           => '1',
						'type'              => 'number',
						'custom_attributes' => array(
							'min'  => 1,
							'step' => 1,
						),
						'class'             => 'custom-invoice-numbering-item',
					),
					array(
						'title'             => __( 'Current Invoice Number for [COUNT]', 'woocommerce-superfaktura' ),
						'id'                => 'woocommerce_sf_invoice_regular_count',
						'default'           => '1',
						'type'              => 'number',
						'custom_attributes' => array(
							'min'  => 1,
							'step' => 1,
						),
						'class'             => 'custom-invoice-numbering-item',
					),
					array(
						'title'             => __( 'Current Credit Note Number for [COUNT]', 'woocommerce-superfaktura' ),
						'id'                => 'woocommerce_sf_invoice_cancel_count',
						'default'           => '1',
						'type'              => 'number',
						'custom_attributes' => array(
							'min'  => 1,
							'step' => 1,
						),
						'class'             => 'custom-invoice-numbering-item',
					),
					array(
						'title'             => __( 'Number of digits for [COUNT]', 'woocommerce-superfaktura' ),
						'id'                => 'woocommerce_sf_invoice_count_decimals',
						'default'           => '4',
						'type'              => 'number',
						'custom_attributes' => array(
							'min'  => 1,
							'step' => 1,
						),
						'class'             => 'custom-invoice-numbering-item',
					),
					array(
						'title'   => __( 'Delivery name', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_invoice_delivery_name',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Use format <em>CompanyName - FirstName LastName</em>', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Invoice language', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_invoice_language',
						'default' => 'endpoint',
						'type'    => 'select',
						'class'   => 'wc-enhanced-select',
						'options' => array(
							'endpoint' => __( 'Default endpoint language', 'woocommerce-superfaktura' ),
							'locale'   => __( 'Site locale (fallback to endpoint)', 'woocommerce-superfaktura' ),
							'wpml'     => __( 'WPML', 'woocommerce-superfaktura' ),
							'country'  => __( 'Customer country', 'woocommerce-superfaktura' ),
							'slo'      => __( 'Slovak', 'woocommerce-superfaktura' ),
							'cze'      => __( 'Czech', 'woocommerce-superfaktura' ),
							'eng'      => __( 'English', 'woocommerce-superfaktura' ),
							'deu'      => __( 'German', 'woocommerce-superfaktura' ),
							'nld'      => __( 'Dutch', 'woocommerce-superfaktura' ),
							'hrv'      => __( 'Croatian', 'woocommerce-superfaktura' ),
							'hun'      => __( 'Hungarian', 'woocommerce-superfaktura' ),
							'pol'      => __( 'Polish', 'woocommerce-superfaktura' ),
							'rom'      => __( 'Romanian', 'woocommerce-superfaktura' ),
							'rus'      => __( 'Russian', 'woocommerce-superfaktura' ),
							'slv'      => __( 'Slovenian', 'woocommerce-superfaktura' ),
							'spa'      => __( 'Spanish', 'woocommerce-superfaktura' ),
							'ita'      => __( 'Italian', 'woocommerce-superfaktura' ),
							'ukr'      => __( 'Ukrainian', 'woocommerce-superfaktura' ),
						),
					),
					array(
						'title'   => __( 'Fallback invoice language', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_invoice_language_fallback',
						'default' => 'endpoint',
						'type'    => 'select',
						'class'   => 'wc-enhanced-select',
						'desc'    => __( 'Used with the customer country option when SuperFaktúra does not support the language of the customer\'s country.', 'woocommerce-superfaktura' ),
						'options' => array(
							'endpoint' => __( 'Default endpoint language', 'woocommerce-superfaktura' ),
							'eng'      => __( 'English', 'woocommerce-superfaktura' ),
							'slo'      => __( 'Slovak', 'woocommerce-superfaktura' ),
							'cze'      => __( 'Czech', 'woocommerce-superfaktura' ),
							'deu'      => __( 'German', 'woocommerce-superfaktura' ),
							'nld'      => __( 'Dutch', 'woocommerce-superfaktura' ),
							'hrv'      => __( 'Croatian', 'woocommerce-superfaktura' ),
							'hun'      => __( 'Hungarian', 'woocommerce-superfaktura' ),
							'pol'      => __( 'Polish', 'woocommerce-superfaktura' ),
							'rom'      => __( 'Romanian', 'woocommerce-superfaktura' ),
							'rus'      => __( 'Russian', 'woocommerce-superfaktura' ),
							'slv'      => __( 'Slovenian', 'woocommerce-superfaktura' ),
							'spa'      => __( 'Spanish', 'woocommerce-superfaktura' ),
							'ita'      => __( 'Italian', 'woocommerce-superfaktura' ),
							'ukr'      => __( 'Ukrainian', 'woocommerce-superfaktura' ),
						),
					),
					array(
						'title'   => __( 'VAT rounding', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_rounding',
						'type'    => 'select',
						// Rounds VAT like WooCommerce: per line for prices without VAT (since 1.65.0), retail for prices with VAT.
						'default' => ( wc_prices_include_tax() ) ? 'item_ext' : 'item',
						'options' => array(
							'document' => __( 'Whole document', 'woocommerce-superfaktura' ),
							'item'     => __( 'Per item', 'woocommerce-superfaktura' ),
							'item_ext' => __( 'Retail (for prices with VAT)', 'woocommerce-superfaktura' ),
						),
						'desc'    => __( 'If you enter prices with VAT, choose "Retail". If you enter prices without VAT, choose "Per item". The invoice total then matches the order total.', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Rounding for cash on delivery orders', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_cod_add_rounding_item',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Add rounding to the document (to 5 cents for EUR and to the whole number for CZK)', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Free products', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_skip_free_products',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Do not add free products to the invoice', 'woocommerce-superfaktura' ),
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_wi_invoice_title2',
					),
					array(
						'title' => __( 'Invoice Comments', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title8',
					),
					array(
						'title'   => __( 'Allow custom comments', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_comments',
						'default' => 'yes',
						'type'    => 'checkbox',
						'desc'    => __( 'Override default comments options in SuperFaktúra. Adds custom comment, order comment and tax liability if needed.', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Proforma invoice payment', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_comment_add_proforma_payment',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Add information about proforma invoice payment to comment.', 'woocommerce-superfaktura' ),
						'class'   => 'custom-comment-item',
					),
					array(
						'title'   => __( 'Tax Liability', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_tax_liability',
						'class'   => 'input-text wide-input custom-comment-item',
						'default' => 'Dodanie tovaru je oslobodené od dane. Dodanie služby podlieha preneseniu daňovej povinnosti.',
						'type'    => 'textarea',
					),
					array(
						'title' => __( 'Comment', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_comment',
						'class' => 'input-text wide-input custom-comment-item',
						'css'   => 'width:100%; height: 75px;',
						'type'  => 'textarea',
					),
					array(
						'title'   => __( 'Order note', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_comment_add_order_note',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Add order note from customer to comment.', 'woocommerce-superfaktura' ),
						'class'   => 'custom-comment-item',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_wi_invoice_title8',
					),
					array(
						'title' => __( 'Additional Invoice Fields', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_wi_invoice_title3',
					),
					array(
						'title'   => __( 'Variable symbol', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_variable_symbol',
						'type'    => 'radio',
						'default' => 'invoice_nr',
						'options' => array(
							'invoice_nr' => __( 'Use invoice number', 'woocommerce-superfaktura' ),
							'invoice_nr_match' => __( 'Use invoice number (if there is a proforma invoice, use the variable symbol from the proforma invoice)', 'woocommerce-superfaktura' ),
							'order_nr'   => __( 'Use order number', 'woocommerce-superfaktura' ),
						),
					),
					array(
						'title'   => __( 'PAY by square', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_bysquare',
						'type'    => 'checkbox',
						'desc'    => __( 'Display a QR code', 'woocommerce-superfaktura' ),
						'default' => 'yes',
					),
					array(
						'title' => __( 'Issued by', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_issued_by',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Issued by Phone', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_issued_phone',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Issued by Web', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_issued_web',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Issued by Email', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_issued_email',
						'type'  => 'text',
					),
					array(
						'title'   => __( 'Created Date', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_created_date_as_order',
						'type'    => 'checkbox',
						'desc'    => __( 'Use order date instead of current date', 'woocommerce-superfaktura' ),
						'default' => 'no',
					),
					array(
						'title'   => __( 'Delivery Date', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_delivery_date_value',
						'type'    => 'select',
						'desc'    => __( 'Select date to be used as delivery date', 'woocommerce-superfaktura' ),
						'default' => 'invoice_created',
						'options' => array(
							'invoice_created' => __( 'Invoice creation date', 'woocommerce-superfaktura' ),
							'order_paid'      => __( 'Order payment date', 'woocommerce-superfaktura' ),
							'order_created'   => __( 'Order creation date', 'woocommerce-superfaktura' ),
							'none'            => __( 'Do not display', 'woocommerce-superfaktura' ),
						),
					),
					array(
						'title'   => __( 'Product Description', 'woocommerce-superfaktura' ),
						'desc'    =>
							// Translators: %s Available tags.
							sprintf( __( 'Available Tags: %s', 'woocommerce-superfaktura' ), '[SKU], [SHORT_DESCR], [VARIATION], [ATTRIBUTES], [NON_VARIATIONS_ATTRIBUTES], [ATTRIBUTE:name], [CATEGORY], [WEIGHT]' )
							. '<br><em><small>' . __( '[ATTRIBUTE:name] tag outputs single product attribute. Use the name of the attribute, for example [ATTRIBUTE:Shirt size]', 'woocommerce-superfaktura' ) . '</small></em>',
						'id'      => 'woocommerce_sf_product_description',
						'css'     => 'width:50%; height: 75px;',
						'default' => '[ATTRIBUTES]' . ( 'yes' === get_option( 'woocommerce_sf_product_description_visibility', 'yes' ) ? "\n[SHORT_DESCR]" : '' ),
						'type'    => 'textarea',
					),
					array(
						'title'   => __( 'Discount', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_product_description_show_discount',
						'type'    => 'checkbox',
						'desc'    => __( 'Show product discount in description', 'woocommerce-superfaktura' ),
						'default' => 'yes',
					),
					array(
						'title'   => __( 'Coupon Invoice Items', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_coupon_invoice_items',
						'type'    => 'radio',
						'desc'    => '',
						'default' => 'total',
						'options' => array(
							'total'    => __( 'Total', 'woocommerce-superfaktura' ),
							'per_item' => __( 'Per Item', 'woocommerce-superfaktura' ),
						),
					),
					array(
						'title'   => __( 'Coupon Description', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_product_description_show_coupon_code',
						'type'    => 'checkbox',
						'desc'    => __( 'Show coupon code in description', 'woocommerce-superfaktura' ),
						'default' => 'yes',
					),
					array(
						'title'   => __( 'Discount Name', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_discount_name',
						'default' => 'Zľava',
						'desc'    => '',
						'type'    => 'text',
					),
					array(
						'title'   => __( 'Shipping Item Name', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_shipping_item_name',
						'default' => 'Poštovné',
						'desc'    => '',
						'type'    => 'text',
					),
					array(
						'title'   => __( 'Free Shipping Name', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_free_shipping_name',
						'default' => '',
						'desc'    => '<br>' . __( 'By default, in case of free shipping, the invoice does not contain shipping item; to force the item to appear, fill in its name in this field', 'woocommerce-superfaktura' ),
						'type'    => 'text',
					),
					array(
						'title'   => __( 'Refunded items', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_product_subtract_refunded_qty',
						'type'    => 'checkbox',
						'desc'    => __( 'Subtract refunded items quantity on invoice', 'woocommerce-superfaktura' ),
						'default' => 'no',
					),
					array(
						'title'   => __( 'Tag', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_invoice_tag',
						'default' => '',
						'desc'    => '',
						'type'    => 'text',
					),
					array(
						'title'   => __( 'OSS', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_oss',
						'type'    => 'checkbox',
						'desc'    => __( 'Create invoices under the One Stop Shop scheme', 'woocommerce-superfaktura' ),
						'default' => 'no',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_wi_invoice_title3',
					),
				);

				/**
				 * Filters the settings fields of the Invoice section of the plugin settings.
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_invoice_settings', $settings );
				break;

			case 'invoice_creation':
				$wc_get_order_statuses = $this->get_order_statuses();

				$shop_order_status = array( '0' => __( 'Don\'t generate', 'woocommerce-superfaktura' ) );
				$shop_order_status = array_merge( $shop_order_status, $wc_get_order_statuses );

				$settings[] = array(
					'title' => __( 'Invoice Creation', 'woocommerce-superfaktura' ),
					'type'  => 'title',
					'desc'  => __( 'Select when you would like to create an invoice for each payment gateway.', 'woocommerce-superfaktura' ),
					'id'    => 'woocommerce_wi_invoice_creation1',
				);

				foreach ( $gateways as $gateway ) {
					$settings[] = array(
						'title'   => $this->get_gateway_title( $gateway ),
						'id'      => 'woocommerce_sf_invoice_regular_' . $gateway->id,
						'default' => 0,
						'type'    => 'select',
						'class'   => 'wc-enhanced-select',
						'options' => $shop_order_status,
					);

					$settings[] = array(
						'title'   => '',
						'id'      => 'woocommerce_sf_invoice_regular_' . $gateway->id . '_set_as_paid',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Create as paid', 'woocommerce-superfaktura' ),
					);
				}

				$settings[] = array(
					'type' => 'sectionend',
					'id'   => 'woocommerce_wi_invoice_creation1',
				);

				$settings[] = array(
					'type' => 'title',
					'id'   => 'woocommerce_wi_invoice_creation2',
				);

				$settings[] = array(
					'title'   => __( 'Zero value invoices', 'woocommerce-superfaktura' ),
					// The fake payment ID makes it look like one of the payment gateways above.
					'id'      => 'woocommerce_sf_invoice_regular_' . WC_SuperFaktura::$zero_value_order_fake_payment_method_id,
					'default' => '',
					'type'    => 'select',
					'class'   => 'wc-enhanced-select',
					'options' => $shop_order_status,
					'desc'    => __( 'Allow zero value invoices to be generated when order changes to the selected status.', 'woocommerce-superfaktura' ),
				);

				$settings[] = array(
					'title'   => __( 'Invoice for orders without processing', 'woocommerce-superfaktura' ),
					'id'      => 'woocommerce_sf_invoice_regular_processing_skipped_fix',
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => sprintf(
						// Translators: %1$s Order status, %2$s Order status.
						__( 'Allow invoice creation in the "%1$s" state for orders that do not need processing. Only applies if the invoice was supposed to be created in "%2$s" state.', 'woocommerce-superfaktura' ),
						$wc_get_order_statuses['completed'],
						$wc_get_order_statuses['processing']
					),
				);

				$settings[] = array(
					'title'   => __( 'Manual Invoice Creation', 'woocommerce-superfaktura' ),
					'id'      => 'woocommerce_sf_invoice_regular_manual',
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => __( 'Allow manual invoice creation', 'woocommerce-superfaktura' ),
				);

				$settings[] = array(
					'title'    => __( 'Credit notes', 'woocommerce-superfaktura' ),
					'id'       => 'woocommerce_sf_cancel_auto',
					'default'  => 'no',
					'type'     => 'checkbox',
					'desc'     => __( 'Create a credit note automatically for every refund and when an order with an invoice is cancelled', 'woocommerce-superfaktura' ),
					'desc_tip' => __( 'Each refund gets its own credit note with the date and reason of the refund. The customer finds it in the WooCommerce refund e-mail instead of the invoice. A cancelled order without a refund gets a credit note for the whole invoice. Issued credit notes are never changed, not even by regeneration.', 'woocommerce-superfaktura' ),
				);

				$settings[] = array(
					'title'   => __( 'Client Data', 'woocommerce-superfaktura' ),
					'id'      => 'woocommerce_sf_invoice_update_addressbook',
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => __( 'Update client data in SuperFaktura', 'woocommerce-superfaktura' ),
				);

				// Set default values.
				$default_options = array( 'completed' );
				// Backward compatibility with previous options woocommerce_sf_invoice_regular_processing_set_as_paid and woocommerce_sf_invoice_regular_dont_set_as_paid.
				if ( 'yes' === get_option( 'woocommerce_sf_invoice_regular_processing_set_as_paid', 'no' ) ) {
					$default_options[] = 'processing';
				}
				if ( 'yes' === get_option( 'woocommerce_sf_invoice_regular_dont_set_as_paid', 'no' ) ) {
					// Remove 'completed'.
					array_shift( $default_options );
				}

				$settings[] = array(
					'title'   => __( 'Set invoice as paid in these order statuses', 'woocommerce-superfaktura' ),
					'id'      => 'woocommerce_sf_invoice_set_as_paid_statuses',
					'default' => $default_options,
					'type'    => 'multiselect',
					'class'   => 'wc-enhanced-select',
					'options' => $wc_get_order_statuses,
				);

				$settings[] = array(
					'type' => 'sectionend',
					'id'   => 'woocommerce_wi_invoice_creation2',
				);

				$settings[] = array(
					'title' => __( 'Proforma Invoice Creation', 'woocommerce-superfaktura' ),
					'type'  => 'title',
					'desc'  => __( 'Select when you would like to create a proforma invoice for each payment gateway.', 'woocommerce-superfaktura' ),
					'id'    => 'woocommerce_wi_invoice_creation3',
				);

				foreach ( $gateways as $gateway ) {
					$settings[] = array(
						'title'   => $this->get_gateway_title( $gateway ),
						'id'      => 'woocommerce_sf_invoice_proforma_' . $gateway->id,
						'default' => 0,
						'type'    => 'select',
						'class'   => 'wc-enhanced-select',
						'options' => $shop_order_status,
					);

					$settings[] = array(
						'title'   => '',
						'id'      => 'woocommerce_sf_invoice_proforma_' . $gateway->id . '_set_as_paid',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Create as paid', 'woocommerce-superfaktura' ),
					);
				}

				$settings[] = array(
					'type' => 'sectionend',
					'id'   => 'woocommerce_wi_invoice_creation3',
				);

				$settings[] = array(
					'type' => 'title',
					'id'   => 'woocommerce_wi_invoice_creation4',
				);

				$settings[] = array(
					'title'   => __( 'Manual Proforma Invoice Creation', 'woocommerce-superfaktura' ),
					'id'      => 'woocommerce_sf_invoice_proforma_manual',
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => __( 'Allow manual proforma invoice creation', 'woocommerce-superfaktura' ),
				);

				$settings[] = array(
					'type' => 'sectionend',
					'id'   => 'woocommerce_wi_invoice_creation4',
				);

				$settings[] = array(
					'title' => __( 'Experimental functions', 'woocommerce-superfaktura' ),
					'type'  => 'title',
					'desc'  => __( 'These features are either experimental or incomplete, enable them at your own risk!', 'woocommerce-superfaktura' ),
					'id'    => 'woocommerce_wi_invoice_creation5',
				);

				$settings[] = array(
					'title'   => __( 'Prevent document duplicity', 'woocommerce-superfaktura' ),
					'id'      => 'woocommerce_sf_prevent_concurrency',
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => __( 'Prevent document duplicity caused by concurrent callbacks and/or return URLs from some payment plugins (such as GoPay)', 'woocommerce-superfaktura' ),
				);

				$settings[] = array(
					'title'   => __( 'Retry failed API calls to create a document', 'woocommerce-superfaktura' ),
					'id'      => 'woocommerce_sf_retry_failed_api_calls',
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => __( 'If the API call to create a document fails due to a SuperFaktura server error or timeout, try again in 5 minutes, 30 minutes and 1 hour. If all attempts fail, the plugin will display an admin notification and add the information to the order notes.', 'woocommerce-superfaktura' ),
				);

				$settings[] = array(
					'type' => 'sectionend',
					'id'   => 'woocommerce_wi_invoice_creation5',
				);

				/**
				 * Filters the settings fields of the Invoice Creation section of the plugin settings.
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_invoice_creation_settings', $settings );
				break;

			case 'efaktura':
				$settings = array(
					array(
						'title' => __( 'eFaktúra', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => sprintf(
							// Translators: %s Link to the eFaktúra page of SuperFaktura.
							__( 'Invoices and credit notes for companies from Slovakia go via Peppol, other customers get them as before. A company is recognised by its DIČ, or by its IČ DPH, which contains the DIČ. eFaktúra must be activated for the company in SuperFaktúra first: %s.', 'woocommerce-superfaktura' ),
							'<a href="https://www.superfaktura.sk/efaktura/" target="_blank">' . esc_html__( 'eFaktúra in SuperFaktúra', 'woocommerce-superfaktura' ) . '</a>'
						),
						'id'    => 'woocommerce_sf_efaktura_title',
					),
					array(
						'title'   => __( 'Sending via Peppol', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_peppol',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Send invoices and credit notes to companies from Slovakia via Peppol', 'woocommerce-superfaktura' ),
					),
					array(
						'title'    => __( 'When to send eFaktúra', 'woocommerce-superfaktura' ),
						'id'       => 'woocommerce_sf_peppol_status',
						'default'  => 'completed',
						'type'     => 'select',
						'class'    => 'wc-enhanced-select wc-sf-peppol-item',
						'options'  => WC_SF_Peppol::send_options( $this->get_order_statuses(), get_option( 'woocommerce_sf_peppol_status', 'completed' ) ),
						'desc_tip' => __( 'With "When the invoice is created", the invoice is sent as soon as the plugin creates it, you create it manually or you regenerate it. An invoice created in a cancelled, refunded or failed order is not sent at once. Invoices created before switching to this choice that were not sent yet are sent when the order is completed. With an order status, the invoice is sent when the order reaches that status, so it must be created by then. A sent invoice is never changed, not even by regeneration. It is corrected by a credit note. Credit notes are sent when they are created, an invoice not sent yet goes first.', 'woocommerce-superfaktura' ),
					),
					array(
						'title'    => __( 'Check the total', 'woocommerce-superfaktura' ),
						'id'       => 'woocommerce_sf_peppol_check_total',
						'default'  => 'yes',
						'type'     => 'checkbox',
						'class'    => 'wc-sf-peppol-item',
						'desc'     => __( 'Send an invoice or credit note only when its total in SuperFaktura matches the order total', 'woocommerce-superfaktura' ),
						'desc_tip' => __( 'A document sent via Peppol can no longer be changed. When the totals differ, for example by a cent from rounding or because the order changed after the document was created, the plugin does not send the document and adds a note to the order. You send a document that differs only by rounding with the "Send despite the difference" link in the order. With prices without VAT, the totals match when you choose the VAT rounding "Per item".', 'woocommerce-superfaktura' ),
					),
					array(
						'title'    => __( 'PDF in e-mails', 'woocommerce-superfaktura' ),
						'id'       => 'woocommerce_sf_peppol_email_pdf',
						'default'  => 'yes',
						'type'     => 'checkbox',
						'class'    => 'wc-sf-peppol-item',
						'desc'     => __( 'Attach the PDF of documents sent via Peppol to order e-mails', 'woocommerce-superfaktura' ),
						'desc_tip' => __( 'The customer gets the document via Peppol. With the PDF in the e-mail as well, they might book it twice. The link to download the document stays in the e-mail either way.', 'woocommerce-superfaktura' ),
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_sf_efaktura_title',
					),
				);

				/**
				 * Filters the settings fields of the eFaktúra section of the plugin settings.
				 *
				 * @since 1.61.0
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_efaktura_settings', $settings );
				break;

			case 'integration':
				// On hold is always offered, it is the default and saving this page must keep it selected.
				$sync_order_statuses = array_diff_key( $this->get_order_statuses(), array_flip( $this->wc_sf->get_sync_excluded_order_statuses() ) );
				if ( ! isset( $sync_order_statuses['on-hold'] ) ) {
					$sync_order_statuses = array( 'on-hold' => wc_get_order_status_name( 'on-hold' ) ) + $sync_order_statuses;
				}

				$settings = array(
					array(
						'title' => __( 'Checkout', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title12',
					),
					array(
						'title'   => __( 'Billing fields', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_add_company_billing_fields',
						'default' => 'yes',
						'type'    => 'checkbox',
						'desc'    => __( 'Add company billing fields to checkout', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Company name', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_add_company_billing_fields_name',
						'type'    => 'select',
						'options' => array(
							'optional' => __( 'Optional', 'woocommerce-superfaktura' ),
							'required' => __( 'Required', 'woocommerce-superfaktura' ),
						),
						'default' => 'optional',
						'desc'    => '',
						'class'   => 'company-billing-fields-item',
					),
					array(
						'title'   => __( 'Add field ID #', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_add_company_billing_fields_id',
						'type'    => 'select',
						'options' => array(
							'optional' => __( 'Optional', 'woocommerce-superfaktura' ),
							'required' => __( 'Required', 'woocommerce-superfaktura' ),
							'no'       => __( 'No', 'woocommerce-superfaktura' ),
						),
						'default' => 'optional',
						'desc'    => '',
						'class'   => 'company-billing-fields-item',
					),
					array(
						'title'   => __( 'Add field VAT #', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_add_company_billing_fields_vat',
						'type'    => 'select',
						'options' => array(
							'optional' => __( 'Optional', 'woocommerce-superfaktura' ),
							'required' => __( 'Required', 'woocommerce-superfaktura' ),
							'no'       => __( 'No', 'woocommerce-superfaktura' ),
						),
						'default' => 'optional',
						'desc'    => '',
						'class'   => 'company-billing-fields-item',
					),
					array(
						'title'   => __( 'Validate VAT #', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_validate_eu_vat_number',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Validate VAT # in EU countries', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'When VAT # cannot be validated', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_validate_eu_vat_number_behavior',
						'type'    => 'select',
						'options' => array(
							'allow' => __( 'Allow checkout (do not block)', 'woocommerce-superfaktura' ),
							'block' => __( 'Block checkout', 'woocommerce-superfaktura' ),
						),
						'default' => 'allow',
						'desc'    => __( 'Behavior when the EU VIES service is unreachable and the VAT # cannot be verified. A confirmed invalid VAT # always blocks checkout.', 'woocommerce-superfaktura' ),
					),
					array(
						'title'    => __( 'Remove VAT for EU businesses with a valid VAT #', 'woocommerce-superfaktura' ),
						'id'       => 'woocommerce_sf_exempt_vat_on_valid_vat_number',
						'default'  => 'no',
						'type'     => 'checkbox',
						'desc'     => __( 'Apply reverse charge for EU businesses with a valid VAT #', 'woocommerce-superfaktura' ),
						'desc_tip' => __( 'When enabled, VAT is removed from the order if a business customer enters a VIES-verified VAT # and has a billing address in an EU country other than your shop. This changes order tax totals, so make sure your WooCommerce tax setup is correct before enabling.', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Add field TAX ID #', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_add_company_billing_fields_tax',
						'type'    => 'select',
						'options' => array(
							'optional' => __( 'Optional', 'woocommerce-superfaktura' ),
							'required' => __( 'Required', 'woocommerce-superfaktura' ),
							'no'       => __( 'No', 'woocommerce-superfaktura' ),
						),
						'default' => 'optional',
						'desc'    => '',
						'class'   => 'company-billing-fields-item',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_wi_invoice_title12',
					),
					array(
						'title' => __( 'Order received', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title11',
					),
					array(
						'title'   => __( 'Invoice link', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_order_received_invoice_link',
						'default' => 'yes',
						'type'    => 'checkbox',
						'desc'    => __( 'Add invoice link to order received screen', 'woocommerce-superfaktura' ),
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_wi_invoice_title11',
					),
					array(
						'title' => __( 'Emails', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title10',
					),
					array(
						'title'   => __( 'Billing details', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_email_billing_details',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Add customer billing details (ID #, VAT #, TAX ID #) to WooCommerce emails', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Online payment link', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_email_payment_link',
						'default' => 'yes',
						'type'    => 'checkbox',
						'desc'    => __( 'Add online payment link to WooCommerce emails', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Invoice link', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_email_invoice_link',
						'default' => 'yes',
						'type'    => 'checkbox',
						'desc'    => __( 'Add invoice link to WooCommerce emails', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Invoice PDF attachment', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_invoice_pdf_attachment',
						'type'    => 'select',
						'options' => array(
							'customer' => __( 'Customer only', 'woocommerce-superfaktura' ),
							'yes'      => __( 'Yes', 'woocommerce-superfaktura' ),
							'no'       => __( 'No', 'woocommerce-superfaktura' ),
						),
						'default' => 'no',
						'desc'    => __( 'Attach invoice PDF to WooCommerce emails', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Completed orders', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_completed_email_skip_invoice',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Don\'t add invoice to WooCommerce emails for completed orders', 'woocommerce-superfaktura' ),
					),
					array(
						'title'   => __( 'Cash on delivery orders', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_cod_email_skip_invoice',
						'default' => 'no',
						'type'    => 'checkbox',
						'desc'    => __( 'Don\'t add invoice to WooCommerce emails for cash on delivery orders', 'woocommerce-superfaktura' ),
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_wi_invoice_title10',
					),
					array(
						'title' => __( 'Admin', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title13',
					),
					array(
						'title'   => __( 'Order list', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_invoice_download_button_actions',
						'type'    => 'checkbox',
						'desc'    => __( 'Show invoice action button in order list', 'woocommerce-superfaktura' ),
						'default' => 'no',
					),
					array(
						'title'   => __( 'Announcements', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_remote_messages',
						'type'    => 'checkbox',
						'desc'    => __( 'Download announcements about SuperFaktura and this plugin once a day. No data about your shop or customers is sent.', 'woocommerce-superfaktura' ),
						'default' => 'yes',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_sf_invoice_title13',
					),
					array(
						'title' => __( 'Automatic pairing', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '
							<p><strong>' . __( 'Default', 'woocommerce-superfaktura' ) . '</strong>:
							' . sprintf(
								// Translators: %1$s SuperFaktura edit profile URL, %2$s Callback URL.
								__( 'To automatically update order status when payment is paired to an invoice in SuperFaktura, fill in callback URL and Secret Key in <a target="_blank" href="%1$s">SuperFaktura settings</a>.<br>Callback URL: <strong>%2$s</strong>', 'woocommerce-superfaktura' ),
								( 'cz' === get_option( 'woocommerce_sf_lang', 'sk' ) ) ? 'https://moje.superfaktura.cz/users/edit_profile/settings#tab-bmails' : 'https://moja.superfaktura.sk/users/edit_profile/settings#tab-bmails',
								site_url( '/' ) . '?callback=wc_sf_order_paid'
							) . '</p>
							<p><strong>' . __( 'Multiple eshops per single company', 'woocommerce-superfaktura' ) . '</strong>:
							' . __( 'Plugin will send Callback URL to SuperFaktura automatically for each document issued.', 'woocommerce-superfaktura' ) . '</p>
						',
						'id'    => 'woocommerce_sf_invoice_title9',
					),
					array(
						'title'   => __( 'Automatic pairing type', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_sync_type',
						'type'    => 'radio',
						'default' => 'single',
						'options' => array(
							'single' => __( 'Default', 'woocommerce-superfaktura' ),
							'multi'  => __( 'Multiple eshops per single company', 'woocommerce-superfaktura' ),
						),
					),
					array(
						'title'   => __( 'Secret Key', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_sync_secret_key',
						'desc'    => '<button id="createSecretKey" type="button" class="button">' . __( 'Regenerate', 'woocommerce-superfaktura' ) . '</button>',
						'class'   => 'input-text regular-input',
						'type'    => 'password',
						'default' => $this->get_or_create_default_secret_key(),
					),
					array(
						'title'   => __( 'Order statuses for automatic pairing', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_sync_order_statuses',
						'desc'    => __( 'When a payment is paired to an invoice in SuperFaktura, orders in these statuses are marked as paid. If no status is selected, paired payments do not change any order.', 'woocommerce-superfaktura' ),
						'default' => array( 'on-hold' ),
						'type'    => 'multiselect',
						'class'   => 'wc-enhanced-select',
						'options' => $sync_order_statuses,
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_sf_invoice_title9',
					),
				);

				/**
				 * Filters the settings fields of the Integration section of the plugin settings.
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_integration_settings', $settings );
				break;

			case 'payment':
				$settings[] = array(
					'title' => __( 'Payment Methods', 'woocommerce-superfaktura' ),
					'type'  => 'title',
					'desc'  => __( 'Map Woocommerce payment methods to ones in SuperFaktura', 'woocommerce-superfaktura' ),
					'id'    => 'woocommerce_wi_invoice_title6',
				);

				/**
				 * Filters the SuperFaktura payment types offered for mapping the shop's payment methods.
				 *
				 * @since 1.9.12
				 *
				 * @param array $gateway_mapping Payment types loaded from SuperFaktura, key => label, with '0' for not used.
				 */
				$gateway_mapping = apply_filters( 'sf_gateway_mapping', $this->get_sf_payment_methods() );

				foreach ( $gateways as $gateway ) {
					$settings[] = array(
						'title'   => $this->get_gateway_title( $gateway ),
						'id'      => 'woocommerce_sf_gateway_' . $gateway->id,
						'default' => 0,
						'type'    => 'select',
						'class'   => 'wc-enhanced-select',
						'options' => $gateway_mapping,
					);
				}

				$settings[] = array(
					'type' => 'sectionend',
					'id'   => 'woocommerce_wi_invoice_title6',
				);

				$settings[] = array(
					'title' => __( 'Cash Registers', 'woocommerce-superfaktura' ),
					'type'  => 'title',
					'desc'  => __( 'Map Woocommerce payment methods to cash registers in SuperFaktura', 'woocommerce-superfaktura' ),
					'id'    => 'woocommerce_wi_invoice_title7',
				);

				foreach ( $gateways as $gateway ) {
					$settings[] = array(
						'title' => $this->get_gateway_title( $gateway ),
						'id'    => 'woocommerce_sf_cash_register_' . $gateway->id,
						'desc'  => 'Cash register ID',
						'type'  => 'text',
					);
				}

				$settings[] = array(
					'type' => 'sectionend',
					'id'   => 'woocommerce_wi_invoice_title7',
				);

				/**
				 * Filters the settings fields of the Payment section of the plugin settings.
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_payment_settings', $settings );
				break;

			case 'shipping':
				/**
				 * Filters the SuperFaktura delivery types offered for mapping the shop's shipping methods.
				 *
				 * @param array $shipping_mapping Delivery types loaded from SuperFaktura, key => label, with '0' for not used.
				 */
				$shipping_mapping = apply_filters( 'sf_shipping_mapping', $this->get_sf_shipping_methods() );

				if ( class_exists( 'WC_Shipping_Zones' ) ) {
					$zones = WC_Shipping_Zones::get_zones();

					// "Rest of the world" zone.
					$rest                                = new WC_Shipping_Zone( 0 );
					$zones[0]                            = $rest->get_data();
					$zones[0]['formatted_zone_location'] = $rest->get_formatted_location();
					$zones[0]['shipping_methods']        = $rest->get_shipping_methods();

					foreach ( $zones as $id => $zone ) {
						$settings[] = array(
							'title' => __( 'Shipping Methods', 'woocommerce-superfaktura' ) . ': ' . $zone['formatted_zone_location'],
							'type'  => 'title',
							'id'    => 'woocommerce_wi_invoice_title_zone_' . $id,
						);

						foreach ( $zone['shipping_methods'] as $method ) {
							if ( 'no' === $method->enabled ) {
								continue;
							}
							$legacy     = get_option( 'woocommerce_sf_shipping_' . $method->id );
							$settings[] = array(
								'title'   => $method->title,
								'id'      => 'woocommerce_sf_shipping_' . $method->id . ':' . $method->instance_id,
								'default' => empty( $legacy ) ? 0 : $legacy,
								'type'    => 'select',
								'class'   => 'wc-enhanced-select',
								'options' => $shipping_mapping,
							);
						}

						$settings[] = array(
							'type' => 'sectionend',
							'id'   => 'woocommerce_wi_invoice_title_zone_' . $id,
						);
					}
				} else {
					$wc_shipping = WC()->shipping();
					$shippings   = $wc_shipping->get_shipping_methods();

					if ( $shippings ) {
						$settings[] = array(
							'title' => __( 'Shipping Methods', 'woocommerce-superfaktura' ),
							'type'  => 'title',
							'desc'  => 'Map Woocommerce shipping methods to ones in SuperFaktúra.sk',
							'id'    => 'woocommerce_wi_invoice_title7',
						);

						foreach ( $shippings as $shipping ) {
							if ( 'no' === $shipping->enabled ) {
								continue;
							}

							$settings[] = array(
								'title'   => $shipping->title,
								'id'      => 'woocommerce_sf_shipping_' . $shipping->id,
								'default' => 0,
								'type'    => 'select',
								'class'   => 'wc-enhanced-select',
								'options' => $shipping_mapping,
							);
						}

						$settings[] = array(
							'type' => 'sectionend',
							'id'   => 'woocommerce_wi_invoice_title7',
						);
					}
				}

				/**
				 * Filters the settings fields of the Shipping section of the plugin settings.
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_shipping_settings', $settings );
				break;

			case 'accounting':
				$item_type_options = array(
					'0'       => __( 'Don\'t use', 'woocommerce-superfaktura' ),
					'item'    => __( 'Item', 'woocommerce-superfaktura' ),
					'service' => __( 'Service', 'woocommerce-superfaktura' ),
				);

				$settings = array(
					array(
						'title' => __( 'Product', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title21',
					),
					array(
						'title'   => __( 'Item Type', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_item_type_product',
						'default' => 0,
						'type'    => 'select',
						'class'   => 'wc-enhanced-select',
						'options' => $item_type_options,
					),
					array(
						'title' => __( 'Analytics Account', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_analytics_account_product',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Synthetic Account', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_synthetic_account_product',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Preconfidence', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_preconfidence_product',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_sf_invoice_title21',
					),

					array(
						'title' => __( 'Fees', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title22',
					),
					array(
						'title'   => __( 'Item Type', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_item_type_fees',
						'default' => 0,
						'type'    => 'select',
						'class'   => 'wc-enhanced-select',
						'options' => $item_type_options,
					),
					array(
						'title' => __( 'Analytics Account', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_analytics_account_fees',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Synthetic Account', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_synthetic_account_fees',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Preconfidence', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_preconfidence_fees',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_sf_invoice_title22',
					),

					array(
						'title' => __( 'Shipping', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title23',
					),
					array(
						'title'   => __( 'Item Type', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_item_type_shipping',
						'default' => 0,
						'type'    => 'select',
						'class'   => 'wc-enhanced-select',
						'options' => $item_type_options,
					),
					array(
						'title' => __( 'Analytics Account', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_analytics_account_shipping',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Synthetic Account', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_synthetic_account_shipping',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Preconfidence', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_preconfidence_shipping',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_sf_invoice_title23',
					),

					array(
						'title' => __( 'Discount', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title24',
					),
					array(
						'title'   => __( 'Item Type', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_item_type_discount',
						'default' => 0,
						'type'    => 'select',
						'class'   => 'wc-enhanced-select',
						'options' => $item_type_options,
					),
					array(
						'title' => __( 'Analytics Account', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_analytics_account_discount',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Synthetic Account', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_synthetic_account_discount',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Preconfidence', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_preconfidence_discount',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_sf_invoice_title24',
					),
				);

				/**
				 * Filters the settings fields of the Accounting section of the plugin settings.
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_accounting_settings', $settings );
				break;

			case 'api_log':
				$log     = $this->api_log_rows();
				$results = $log['rows'];

				$content = '';

				$api_usage = get_option( 'woocommerce_sf_api_usage', [] );
				if ( $api_usage ) {
					if ( time() < strtotime( $api_usage['dailyreset'] ) ) {
						$content .= '<div class="sf-notice-' . (( 0 >= $api_usage['dailyremaining'] ) ? 'error' : 'info') . '">';
						$content .= sprintf( wp_kses( '<big>%s: %d/%d (' . __( '%d remaining', 'woocommerce-superfaktura' ) . ')</big>', $this->allowed_tags ),
							__( 'Daily API usage', 'woocommerce-superfaktura' ),
							min( $api_usage['dailylimit'], $api_usage['dailylimit'] - $api_usage['dailyremaining'] ),
							$api_usage['dailylimit'],
							max( 0, $api_usage['dailyremaining'] )
						);

						if ( 0 >= $api_usage['dailyremaining'] ) {
							$content .= '<p>' . __( 'You have exceeded the allowed number of API requests / day. If you issue a large number of invoices, you can increase this number.', 'woocommerce-superfaktura' ) . '</p>';
							$content .= '<a class="button button-primary button-hero" href="https://moja.superfaktura.sk/shoppings/index/api_limit_increase/recommended_increase:' . ( ceil ( ( abs( $api_usage['dailyremaining'] ) + 100 ) / 1000 ) * 1000 ) . '/recommended_duration:8">' . __( 'Increase the number of API requests', 'woocommerce-superfaktura' ) . '</a>';
						}

						$content .= '</div>';
					}
					else {
						$content .= '<div class="sf-notice-info">';
						$content .= sprintf( '<big>%s: %d/%d (%d remaining)</big>',
							__( 'Daily API usage', 'woocommerce-superfaktura' ),
							0,
							$api_usage['dailylimit'],
							$api_usage['dailylimit']
						);
						$content .= '</div>';
					}
				}

				$content .= $this->api_log_filters_html( $log );

				$content .= '
					<table class="wc-sf-api-log">
						<thead>
							<tr>
								<th>' . esc_html__( 'Order ID', 'woocommerce-superfaktura' ) . '</th>
								<th>' . esc_html__( 'Document type', 'woocommerce-superfaktura' ) . '</th>
								<th>' . esc_html__( 'Request type', 'woocommerce-superfaktura' ) . '</th>
								<th>' . esc_html__( 'Response status', 'woocommerce-superfaktura' ) . '</th>
								<th>' . esc_html__( 'Response message', 'woocommerce-superfaktura' ) . '</th>
								<th>' . esc_html__( 'Time', 'woocommerce-superfaktura' ) . '</th>
							</tr>
						</thead>
						<tbody>
				';

				if ( $results ) {
					foreach ( $results as $index => $row ) {
						$explanation = $this->wc_sf->get_log_explanation( $row );
						if ( $explanation ) {
							$explanation = '<br><span class="description">' . wp_kses( $explanation, array( 'a' => array( 'href' => array() ) ) ) . '</span>';
						}

						$content .= '
							<tr class="' . ( ( 0 === $index % 2 ) ? 'odd' : '' ) . ' ' . ( ( $row['response_status'] ) ? ' error' : '' ) . '">
								<td>' . esc_html( $row['order_id'] ) . '</td>
								<td>' . esc_html( $row['document_type'] ) . '</td>
								<td>' . esc_html( $row['request_type'] ) . '</td>
								<td>' . esc_html( $row['response_status'] ) . '</td>
								<td>' . esc_html( $row['response_message'] ) . $explanation . '</td>
								<td>' . esc_html( $row['time'] ) . '</td>
							</tr>
						';
					}
				}

				$content .= '
						</tbody>
					</table>
				';

				$content .= $this->api_log_pagination_html( $log );

				// A field of its own: the description of a title is filtered with wp_kses_post(), which removes the
				// fields of the filter.
				$settings = array(
					array(
						'title' => __( 'API log', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '',
						'id'    => 'woocommerce_sf_invoice_title98',
					),
					array(
						'type'      => 'wc_sf_api_log',
						'id'        => 'wc_sf_api_log',
						'is_option' => false,
						'content'   => $content,
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_sf_invoice_title98',
					),
				);

				/**
				 * Filters the settings fields of the API log section of the plugin settings.
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_api_log_settings', $settings );
				break;

			case 'tools':
				$settings = $this->wc_sf->tools->get_settings();
				break;

			case 'help':
				$site  = 'https://superfaktura.2day.sk/';
				$pages = array(
					'funkcie/'       => __( 'Features', 'woocommerce-superfaktura' ),
					'podpora/'       => __( 'Support and frequently asked questions', 'woocommerce-superfaktura' ),
					'novinky/'       => __( 'News about new versions', 'woocommerce-superfaktura' ),
					'zoznam-zmien/'  => __( 'Changelog', 'woocommerce-superfaktura' ),
					'pre-vyvojarov/' => __( 'For developers: filters and actions', 'woocommerce-superfaktura' ),
				);
				$links = '';
				foreach ( $pages as $path => $label ) {
					$links .= '<li><a href="' . esc_url( $site . $path ) . '" target="_blank">' . esc_html( $label ) . '</a></li>';
				}

				$settings = array(
					array(
						'title' => __( 'Help', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => '
							<p>' . esc_html__( 'Features, answers to frequently asked questions and news about the plugin are on its website.', 'woocommerce-superfaktura' ) . '</p>
							<ul style="padding-left: 1em; list-style-type: disc;">' . $links . '</ul>

							<h3>' . esc_html__( 'When something does not work', 'woocommerce-superfaktura' ) . '</h3>
							<ul style="padding-left: 1em; list-style-type: disc;">
								<li>' . wp_kses(
									sprintf(
										// Translators: %s URL of the API log.
										__( 'When a document is not created, the cause is in the <a href="%s">API log</a>.', 'woocommerce-superfaktura' ),
										esc_url( admin_url( 'admin.php?page=wc-settings&tab=superfaktura&section=api_log' ) )
									),
									array( 'a' => array( 'href' => array() ) )
								) . '</li>
								<li>' . sprintf(
									// Translators: %s Link to the setup wizard.
									esc_html__( 'To go through the settings step by step: %s.', 'woocommerce-superfaktura' ),
									'<a href="' . esc_url( WC_SF_Setup_Wizard::get_url() ) . '">' . esc_html__( 'Start the setup wizard', 'woocommerce-superfaktura' ) . '</a>'
								) . '</li>
								<li>' . sprintf(
									// Translators: %s E-mail address of the support.
									esc_html__( 'If that does not help, write to %s and paste the information for support from below.', 'woocommerce-superfaktura' ),
									'<a href="mailto:superfaktura@2day.sk">superfaktura@2day.sk</a>'
								) . '</li>
							</ul>
						',
						'id'    => 'woocommerce_sf_invoice_title99',
					),
					array(
						'type' => 'wc_sf_support_info',
						'id'   => 'woocommerce_sf_support_info',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_sf_invoice_title99',
					),
				);

				/**
				 * Filters the settings fields of the Help section of the plugin settings.
				 *
				 * @since 1.9.56
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_help_settings', $settings );
				break;

			case '':
			default:
				$settings = array(
					array(
						'title' => __( 'Authorization', 'woocommerce-superfaktura' ),
						'type'  => 'title',
						'desc'  => __( 'You can find your API access credentials in your SuperFaktura account at <a href="https://moja.superfaktura.sk/api_access">Tools &gt; API</a>', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_invoice_title1',
					),
					array(
						'title'   => __( 'Version', 'woocommerce-superfaktura' ),
						'id'      => 'woocommerce_sf_lang',
						'type'    => 'radio',
						'desc'    => '',
						'default' => 'sk',
						'options' => array(
							'sk' => 'SuperFaktura.sk',
							'cz' => 'SuperFaktura.cz',
							'at' => 'SuperFaktura.at',
						),
					),
					array(
						'title'   => __( 'Sandbox', 'woocommerce-superfaktura' ),
						'desc'    => __( 'Use sandbox', 'woocommerce-superfaktura' ) . '<br><small>' . __( 'Note: To use sandbox create a test account at sandbox.superfaktura.sk or sandbox.superfaktura.cz', 'woocommerce-superfaktura' ) . '</small>',
						'id'      => 'woocommerce_sf_sandbox',
						'default' => 'no',
						'type'    => 'checkbox',
					),
					array(
						'title' => __( 'API Email', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_email',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'text',
					),
					array(
						'title' => __( 'API Key', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_apikey',
						'desc'  => '',
						'class' => 'input-text regular-input',
						'type'  => 'password',
					),
					array(
						'title' => __( 'Company ID', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_company_id',
						'desc'  => '
							<a class="button wc-sf-api-test" href="">' . __( 'Test API connection', 'woocommerce-superfaktura' ) . '</a>
							<span class="wc-sf-api-test-loading"><img src="' . plugins_url( 'assets/images/rolling.gif', WC_SF_FILE_PATH ) . '" width="25" height="25" alt=""></span>
							<span class="wc-sf-api-test-ok"><img src="' . plugins_url( 'assets/images/ok.png', WC_SF_FILE_PATH ) . '" width="32" height="32" alt=""></span>
							<span class="wc-sf-api-test-fail"><img src="' . plugins_url( 'assets/images/fail.png', WC_SF_FILE_PATH ) . '" width="32" height="32" alt=""></span>
							<span class="wc-sf-api-test-fail-message" style="color: #e15b64;"></span>
						',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Logo ID', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_logo_id',
						'desc'  => '',
						'type'  => 'text',
					),
					array(
						'title' => __( 'Bank Account ID', 'woocommerce-superfaktura' ),
						'id'    => 'woocommerce_sf_bank_account_id',
						'desc'  => '',
						'type'  => 'text',
					),
					array(
						'type' => 'sectionend',
						'id'   => 'woocommerce_wi_invoice_title1',
					),
				);

				/**
				 * Filters the settings fields of the Authorization section of the plugin settings.
				 *
				 * @param array $settings Settings fields in the WooCommerce settings API format.
				 */
				$settings = apply_filters( 'superfaktura_authorization_settings', $settings );
				break;
		}

		$settings = $this->add_company_lists( $settings );

		$settings = apply_filters( 'woocommerce_get_settings_' . $this->id, $settings, $current_section );

		return $this->filter_settings_for_rest_api( $settings );

	}

	/**
	 * Get order statuses array
	 */
	private function get_order_statuses() {
		if ( function_exists( 'wc_order_status_manager_get_order_status_posts' ) ) {
			$wc_order_statuses = array_reduce(
				wc_order_status_manager_get_order_status_posts(),
				function( $result, $item ) {
					$result[ $item->post_name ] = $item->post_title;
					return $result;
				},
				array()
			);

			return $wc_order_statuses;
		}

		if ( function_exists( 'wc_get_order_statuses' ) ) {
			$wc_get_order_statuses = wc_get_order_statuses();

			return $this->alter_wc_statuses( $wc_get_order_statuses );
		}

		$order_status_terms = get_terms( array( 'taxonomy' => 'shop_order_status', 'hide_empty' => false ) );

		$shop_order_statuses = array();
		if ( ! is_wp_error( $order_status_terms ) ) {
			foreach ( $order_status_terms as $term ) {
				$shop_order_statuses[ $term->slug ] = $term->name;
			}
		}

		return $shop_order_statuses;
	}

	/**
	 * Modify order statuses array
	 *
	 * @param array $array Array or order statuses.
	 */
	private function alter_wc_statuses( $array ) {
		$new_array = array();
		foreach ( $array as $key => $value ) {
			$new_array[ substr( $key, 3 ) ] = $value;
		}

		return $new_array;
	}



	/**
	 * Output the settings.
	 */
	public function output() {
		global $current_section;
		$this->rendering = true;
		$settings        = $this->get_settings( $current_section );

		if ( 'yes' === get_option( 'woocommerce_sf_sandbox', 'no' ) ) {
			echo wp_kses( '<div class="sf-notice-info">' . __( 'Plugin SuperFaktura WooCommerce is in sandbox mode.', 'woocommerce-superfaktura' ) . '</div>', $this->allowed_tags );
		}

		if ($this->notice) {
			echo wp_kses( '<div class="sf-notice-error">' . $this->notice . '</div>', $this->allowed_tags );
		}

		if ( $this->missing_ids ) {
			echo wp_kses(
				'<div class="sf-notice-error">' . sprintf(
					/* translators: %s: list of setting titles */
					esc_html__( 'These settings contain an ID that is not in your SuperFaktúra company: %s. Choose an item from the list. For a number sequence, SuperFaktúra numbers the document by its default sequence.', 'woocommerce-superfaktura' ),
					'<strong>' . implode( '</strong>, <strong>', array_map( 'esc_html', array_unique( $this->missing_ids ) ) ) . '</strong>'
				) . '</div>',
				$this->allowed_tags
			);
		}

		if ( 'integration' === $current_section && $this->secret_key_kept ) {
			$kept_text = 'empty' === $this->secret_key_kept ? __( 'The Secret Key cannot be empty, so the current key was kept.', 'woocommerce-superfaktura' ) : __( 'The Secret Key must have 16 to 64 letters and digits, so the current key was kept.', 'woocommerce-superfaktura' );
			echo wp_kses( '<div class="sf-notice-error">' . esc_html( $kept_text ) . '</div>', $this->allowed_tags );
		} elseif ( 'integration' === $current_section && '' === (string) get_option( 'woocommerce_sf_sync_secret_key', '' ) ) {
			echo wp_kses(
				'<div class="sf-notice-error">' . sprintf(
					// Translators: %s Button label.
					esc_html__( 'The Secret Key for automatic pairing is empty, so the shop cannot check that a payment notification came from SuperFaktúra. Click %s below and save the settings. If you entered the Callback URL and Secret Key in the company settings in SuperFaktúra, enter the new key there too. Payments of orders created before the change are still paired for 60 days.', 'woocommerce-superfaktura' ),
					'<strong>' . esc_html__( 'Regenerate', 'woocommerce-superfaktura' ) . '</strong>'
				) . '</div>',
				$this->allowed_tags
			);
		}

		if ( 'integration' === $current_section && $this->vat_validation_warning_needed() ) {
			echo wp_kses(
				'<div class="sf-notice-info">' . sprintf(
					// Translators: %s Setting name.
					esc_html__( 'VAT # validation in VIES is off. When a business from another EU country enters a VAT # at checkout, the plugin marks reverse charge on its invoice even if the number is not valid, for example the tax ID of a business that is not registered for VAT. Turn on %s below.', 'woocommerce-superfaktura' ),
					'<strong>' . esc_html__( 'Validate VAT #', 'woocommerce-superfaktura' ) . '</strong>'
				) . '</div>',
				$this->allowed_tags
			);
		}

		if ( '' === $current_section && $this->wc_sf->setup_wizard ) {
			echo wp_kses( $this->wc_sf->setup_wizard->get_settings_notice(), $this->allowed_tags );
		}

		// The Help and API log sections have nothing to save.
		if ( 'help' === $current_section || 'api_log' === $current_section ) {
			$GLOBALS['hide_save_button'] = true;
		}

		if ( 'tools' === $current_section ) {
			$GLOBALS['hide_save_button'] = true;
			echo wp_kses( $this->wc_sf->tools->get_result_notice(), $this->allowed_tags );
		}

		WC_Admin_Settings::output_fields( $settings );

		if ( 'invoice' === $current_section ) {
			$this->get_country_specific_settings();
		}

		$this->rendering = false;

		?>
		<script>
		function wc_sf_generate_secret_key() {
			<?php $nonce = wp_create_nonce( 'wc_sf' ); ?>
			jQuery.ajax({
				type: "post",
				url: "admin-ajax.php",
				data: {
					action: 'wc_sf_generate_secret_key',
					_ajax_nonce: '<?php echo esc_js( $nonce ); ?>'
				},
				success: function(response) {
					if (response) {
						document.getElementById('woocommerce_sf_sync_secret_key').value = response;
					}
				}
			});
		}

		var createSecretKey = document.getElementById('createSecretKey');
		if (createSecretKey) {
			createSecretKey.addEventListener('click', wc_sf_generate_secret_key);
		}
		</script>
		<?php
	}



	/**
	 * Save settings.
	 */
	public function save() {
		global $current_section;

		if ( 'tools' === $current_section ) {
			$this->wc_sf->tools->handle_request();
			return;
		}

		// The ID fields are text fields while saving, so the posted ID is saved as it is.
		$settings = $this->get_settings( $current_section );
		WC_Admin_Settings::save_fields( $settings );

		// Load the lists again when the page is shown after saving, so items just added in SuperFaktúra can be chosen.
		if ( in_array( $current_section, array( '', 'invoice' ), true ) ) {
			WC_SF_Company_Lists::forget();
		}

		if ( isset( $_POST['woocommerce_sf_country_settings'] ) ) {
			update_option( 'woocommerce_sf_country_settings', sanitize_text_field( wp_unslash( $_POST['woocommerce_sf_country_settings'] ) ) );
		}
	}



	/**
	 * Country specific settings.
	 */
	private function get_country_specific_settings() {
		$countries       = new WC_Countries();
		$country_options = array_merge( [ '*' => __('ALL', 'woocommerce-superfaktura') ], $countries->__get( 'countries' ) );
		$default_country = get_option( 'woocommerce_default_country' );

		$country_settings    = array( 'template' );
		$country_settings_db = json_decode( get_option( 'woocommerce_sf_country_settings', false ), true );
		if ( is_array( $country_settings_db ) ) {
			$country_settings = array_merge( array( 'template' ), $country_settings_db );
		}

		$lists = $this->company_lists();
		?>

		<h2><?php esc_html_e( 'Countries', 'woocommerce-superfaktura' ); ?></h2>
		<div id="woocommerce_sf_invoice_title9-description"><p><?php esc_html_e( 'Override invoice settings for specific countries based on customer billing address.', 'woocommerce-superfaktura' ); ?></p></div>

		<input type="hidden" name="woocommerce_sf_country_settings">

		<table class="wc_input_table widefat">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Country', 'woocommerce-superfaktura' ); ?></th>
					<th><?php esc_html_e( 'VAT #', 'woocommerce-superfaktura' ); ?></th>
					<th><?php esc_html_e( 'Use VAT # only for final consumer', 'woocommerce-superfaktura' ); ?></th>
					<th><?php esc_html_e( 'TAX ID #', 'woocommerce-superfaktura' ); ?></th>
					<th><?php echo esc_html( $lists && null !== $lists['banks'] ? $this->company_list_title( 'woocommerce_sf_bank_account_id' ) : __( 'Bank Account ID', 'woocommerce-superfaktura' ) ); ?></th>
					<th><?php echo esc_html( $lists && isset( $lists['sequences']['proforma'] ) ? $this->company_list_title( 'woocommerce_sf_proforma_invoice_sequence_id' ) : __( 'Proforma Invoice Sequence ID', 'woocommerce-superfaktura' ) ); ?></th>
					<th><?php echo esc_html( $lists && isset( $lists['sequences']['regular'] ) ? $this->company_list_title( 'woocommerce_sf_invoice_sequence_id' ) : __( 'Invoice Sequence ID', 'woocommerce-superfaktura' ) ); ?></th>
					<th><?php echo esc_html( $lists && isset( $lists['sequences']['cancel'] ) ? $this->company_list_title( 'woocommerce_sf_cancel_sequence_id' ) : __( 'Credit Note Sequence ID', 'woocommerce-superfaktura' ) ); ?></th>
					<th></th>
				</tr>
			</thead>

			<tfoot>
				<tr>
					<th colspan="9">
						<a href="#" class="button sf-add-country-settings"><?php esc_html_e( 'Add country', 'woocommerce-superfaktura' ); ?></a>
					</th>
				</tr>
			</tfoot>

			<tbody id="sf-countries">

				<?php foreach ( $country_settings as $country ) : ?>

					<tr <?php echo ( 'template' === $country ) ? 'data-name="template" style="display: none;"' : ''; ?>>
						<td style="padding: 5px 10px;">
							<select name="_country_country" class="_wc-enhanced-select">
								<?php foreach ( $country_options as $value => $text ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php echo ( ( 'template' === $country && $default_country === $value ) || ( 'template' !== $country && $country['country'] === $value ) ) ? 'selected="selected"' : ''; ?>><?php echo esc_html( $text ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>

						<td><input type="text" name="_country_vat" placeholder="<?php esc_html_e( 'VAT #', 'woocommerce-superfaktura' ); ?>" value="<?php echo ( 'template' !== $country ) ? esc_attr( $country['vat_id'] ) : ''; ?>" style="padding: 12px 10px !important;"></td>
						<td style="text-align: center; vertical-align: middle;"><input type="checkbox" name="_country_vat_id_only_final_consumer" <?php echo ( 'template' !== $country && ! empty( $country['vat_id_only_final_consumer'] ) ) ? 'checked="checked"' : ''; ?>></td>
						<td><input type="text" name="_country_tax" placeholder="<?php esc_html_e( 'TAX ID #', 'woocommerce-superfaktura' ); ?>" value="<?php echo ( 'template' !== $country ) ? esc_attr( $country['tax_id'] ) : ''; ?>" style="padding: 12px 10px !important;"></td>
						<td><?php $this->country_id_field( '_country_bank_account_id', __( 'Bank Account ID', 'woocommerce-superfaktura' ), $lists ? $lists['banks'] : null, ( 'template' !== $country ) ? $country['bank_account_id'] : '' ); ?></td>
						<td><?php $this->country_id_field( '_country_proforma_invoice_sequence_id', __( 'Proforma Invoice Sequence ID', 'woocommerce-superfaktura' ), $lists && $lists['sequences'] ? $lists['sequences']['proforma'] : null, ( 'template' !== $country ) ? $country['proforma_sequence_id'] : '' ); ?></td>
						<td><?php $this->country_id_field( '_country_invoice_sequence_id', __( 'Invoice Sequence ID', 'woocommerce-superfaktura' ), $lists && $lists['sequences'] ? $lists['sequences']['regular'] : null, ( 'template' !== $country ) ? $country['invoice_sequence_id'] : '' ); ?></td>
						<td><?php $this->country_id_field( '_country_cancel_sequence_id', __( 'Credit Note Sequence ID', 'woocommerce-superfaktura' ), $lists && $lists['sequences'] ? $lists['sequences']['cancel'] : null, ( 'template' !== $country ) ? $country['cancel_sequence_id'] : '' ); ?></td>
						<td><a href="#" class="sf-delete-country-settings" style="display: block; padding: 12px 10px; white-space: nowrap;"><span class="dashicons dashicons-dismiss"></span><?php esc_html_e( 'Delete', 'woocommerce-superfaktura' ); ?></a></td>
					</tr>

				<?php endforeach; ?>

			</tbody>
		</table>

		<?php
	}


	/**
	 * Lists of the SuperFaktúra company for the ID fields.
	 *
	 * @return array|null Lists, or null when they are not available (the screen is not being rendered, no API
	 *                    credentials, or nothing could be loaded). A list that could not be loaded is null.
	 */
	private function company_lists() {
		if ( ! $this->rendering || $this->is_settings_rest_api_request() ) {
			return null;
		}

		$lists = WC_SF_Company_Lists::load( $this->wc_sf );
		$error = is_wp_error( $lists ) ? ( 'api_error' === $lists->get_error_code() ? $lists->get_error_message() : null ) : ( $lists['error'] ?? null );

		if ( null !== $error && ! $this->notice ) {
			$this->notice = esc_html__( 'Number sequences, logos and bank accounts could not be loaded from SuperFaktúra, so enter their IDs.', 'woocommerce-superfaktura' ) . $this->wc_sf->technical_response_html( $error );
		}

		return is_wp_error( $lists ) ? null : $lists;
	}

	/**
	 * Turn the ID fields of number sequences, logo and bank account into selects with the items of the SuperFaktúra
	 * company.
	 *
	 * A field stays a text field when its list is not available. A saved ID the list does not contain stays among the
	 * options and is reported in a notice.
	 *
	 * @param array $settings Settings fields.
	 * @return array
	 */
	private function add_company_lists( $settings ) {
		$this->missing_ids = array();

		$fields = array(
			'woocommerce_sf_proforma_invoice_sequence_id' => array( 'sequences', 'proforma' ),
			'woocommerce_sf_invoice_sequence_id'          => array( 'sequences', 'regular' ),
			'woocommerce_sf_cancel_sequence_id'           => array( 'sequences', 'cancel' ),
			'woocommerce_sf_logo_id'                      => array( 'logos', null ),
			'woocommerce_sf_bank_account_id'              => array( 'banks', null ),
		);

		$present = array_filter(
			$settings,
			function( $setting ) use ( $fields ) {
				return isset( $setting['id'], $fields[ $setting['id'] ] ) && 'text' === ( $setting['type'] ?? '' );
			}
		);

		if ( ! $present ) {
			return $settings;
		}

		$lists = $this->company_lists();
		if ( ! $lists ) {
			return $settings;
		}

		foreach ( $settings as $key => $setting ) {
			if ( ! isset( $present[ $key ] ) ) {
				continue;
			}

			list( $list, $type ) = $fields[ $setting['id'] ];
			$items               = null === $type ? $lists[ $list ] : ( $lists[ $list ][ $type ] ?? null );
			if ( null === $items ) {
				continue;
			}

			$current = (string) get_option( $setting['id'], '' );

			$settings[ $key ]['type']    = 'select';
			$settings[ $key ]['options'] = WC_SF_Company_Lists::options( $items, $current );
			$settings[ $key ]['title']   = $this->company_list_title( $setting['id'] );

			if ( WC_SF_Company_Lists::is_missing( $items, $current ) ) {
				$this->missing_ids[] = $settings[ $key ]['title'];
			}
		}

		// The Countries table under the invoice settings uses the same lists.
		if ( in_array( 'woocommerce_sf_invoice_sequence_id', wp_list_pluck( $present, 'id' ), true ) ) {
			$this->check_country_ids( $lists );
		}

		return $settings;
	}

	/**
	 * Rows of the API log for the current filter and page.
	 *
	 * @return array Array with 'rows', 'total', 'page', 'per_page', 'filters' and 'types'.
	 */
	private function api_log_rows() {
		global $wpdb;

		$table   = $wpdb->prefix . 'wc_sf_log';
		$filters = $this->api_log_filters();
		$where   = array( '1=1' );
		$args    = array();

		if ( $filters['order'] ) {
			$where[] = 'order_id = %d';
			$args[]  = $filters['order'];
		}
		if ( '' !== $filters['type'] ) {
			$where[] = 'request_type = %s';
			$args[]  = $filters['type'];
		}
		if ( '' !== $filters['date'] ) {
			$where[] = 'time >= %s AND time < %s';
			$args[]  = $filters['date'] . ' 00:00:00';
			$args[]  = gmdate( 'Y-m-d', strtotime( $filters['date'] . ' +1 day' ) ) . ' 00:00:00';
		}
		if ( $filters['errors'] ) {
			$where[] = 'response_status > 0';
		}

		$where_sql = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_sql holds only placeholders.
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $args ? $wpdb->prepare( $count_sql, $args ) : $count_sql );

		$per_page = self::API_LOG_PER_PAGE;
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( $filters['page'], $pages );

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY time DESC, id DESC LIMIT %d OFFSET %d", array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) ) ),
			ARRAY_A
		);
		$types = $wpdb->get_col( "SELECT DISTINCT request_type FROM {$table} WHERE request_type <> '' ORDER BY request_type" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array(
			'rows'     => $rows ? $rows : array(),
			'total'    => $total,
			'page'     => $page,
			'pages'    => $pages,
			'per_page' => $per_page,
			'filters'  => $filters,
			'types'    => $types ? $types : array(),
		);
	}

	/**
	 * Filter of the API log from the request.
	 *
	 * @return array Array with 'order', 'type', 'date', 'errors' and 'page'.
	 */
	private function api_log_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter of a list.
		$date = isset( $_GET['sf_log_date'] ) ? sanitize_text_field( wp_unslash( $_GET['sf_log_date'] ) ) : '';

		$filters = array(
			'order'  => isset( $_GET['sf_log_order'] ) ? absint( $_GET['sf_log_order'] ) : 0,
			'type'   => isset( $_GET['sf_log_type'] ) ? sanitize_key( wp_unslash( $_GET['sf_log_type'] ) ) : '',
			'date'   => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '',
			'errors' => ! empty( $_GET['sf_log_errors'] ),
			'page'   => isset( $_GET['sf_log_page'] ) ? max( 1, (int) $_GET['sf_log_page'] ) : 1,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return $filters;
	}

	/**
	 * URL of the API log with a filter.
	 *
	 * @param array $filters Filter.
	 * @param int   $page    Page.
	 * @return string
	 */
	private function api_log_url( $filters, $page ) {
		$args = array(
			'page'          => 'wc-settings',
			'tab'           => $this->id,
			'section'       => 'api_log',
			'sf_log_order'  => $filters['order'] ? $filters['order'] : null,
			'sf_log_type'   => '' !== $filters['type'] ? $filters['type'] : null,
			'sf_log_date'   => '' !== $filters['date'] ? $filters['date'] : null,
			'sf_log_errors' => $filters['errors'] ? 1 : null,
			'sf_log_page'   => 1 < $page ? $page : null,
		);

		return add_query_arg( array_filter( $args, 'is_scalar' ), admin_url( 'admin.php' ) );
	}

	/**
	 * Filter fields of the API log. They belong to a form printed outside the settings form.
	 *
	 * @param array $log Result of api_log_rows().
	 * @return string
	 */
	private function api_log_filters_html( $log ) {
		$filters = $log['filters'];

		$types = '<option value="">' . esc_html__( 'All request types', 'woocommerce-superfaktura' ) . '</option>';
		foreach ( $log['types'] as $type ) {
			$types .= '<option value="' . esc_attr( $type ) . '"' . selected( $filters['type'], $type, false ) . '>' . esc_html( $type ) . '</option>';
		}

		// The class keeps WooCommerce from asking about unsaved settings when the filter changes.
		$html  = '<p class="wc-sf-api-log-filter wc-settings-prevent-change-event">';
		$html .= '<label>' . esc_html__( 'Order ID', 'woocommerce-superfaktura' ) . ' <input type="number" min="1" name="sf_log_order" form="wc-sf-api-log-filter" value="' . esc_attr( $filters['order'] ? $filters['order'] : '' ) . '" style="width: 8em;"></label> ';
		$html .= '<label>' . esc_html__( 'Date', 'woocommerce-superfaktura' ) . ' <input type="date" name="sf_log_date" form="wc-sf-api-log-filter" value="' . esc_attr( $filters['date'] ) . '"></label> ';
		$html .= '<select name="sf_log_type" form="wc-sf-api-log-filter" aria-label="' . esc_attr__( 'Request type', 'woocommerce-superfaktura' ) . '">' . $types . '</select> ';
		$html .= '<label><input type="checkbox" name="sf_log_errors" value="1" form="wc-sf-api-log-filter"' . checked( $filters['errors'], true, false ) . '> ' . esc_html__( 'Only errors', 'woocommerce-superfaktura' ) . '</label> ';
		$html .= '<button type="submit" class="button" form="wc-sf-api-log-filter">' . esc_html__( 'Filter', 'woocommerce-superfaktura' ) . '</button> ';
		if ( $filters['order'] || '' !== $filters['type'] || '' !== $filters['date'] || $filters['errors'] ) {
			$html .= '<a href="' . esc_url( $this->api_log_url( array( 'order' => 0, 'type' => '', 'date' => '', 'errors' => false ), 1 ) ) . '">' . esc_html__( 'Clear filter', 'woocommerce-superfaktura' ) . '</a>';
		}
		$html .= '</p>';

		return $html;
	}

	/**
	 * Page links of the API log.
	 *
	 * @param array $log Result of api_log_rows().
	 * @return string
	 */
	private function api_log_pagination_html( $log ) {
		if ( ! $log['total'] ) {
			$filtered = $log['filters']['order'] || '' !== $log['filters']['type'] || '' !== $log['filters']['date'] || $log['filters']['errors'];
			return '<p>' . ( $filtered ? esc_html__( 'No entries match the filter.', 'woocommerce-superfaktura' ) : esc_html__( 'The API log is empty.', 'woocommerce-superfaktura' ) ) . '</p>';
		}

		$first = ( $log['page'] - 1 ) * $log['per_page'] + 1;
		$last  = min( $log['total'], $log['page'] * $log['per_page'] );

		$html = '<p class="wc-sf-api-log-pages">' . esc_html(
			sprintf(
				// Translators: 1: first entry, 2: last entry, 3: number of entries.
				__( 'Entries %1$d to %2$d of %3$d', 'woocommerce-superfaktura' ),
				$first,
				$last,
				$log['total']
			)
		);

		if ( 1 < $log['page'] ) {
			$html .= ' <a class="button" href="' . esc_url( $this->api_log_url( $log['filters'], $log['page'] - 1 ) ) . '">' . esc_html__( 'Newer', 'woocommerce-superfaktura' ) . '</a>';
		}
		if ( $log['page'] < $log['pages'] ) {
			$html .= ' <a class="button" href="' . esc_url( $this->api_log_url( $log['filters'], $log['page'] + 1 ) ) . '">' . esc_html__( 'Older', 'woocommerce-superfaktura' ) . '</a>';
		}

		return $html . '</p>';
	}

	/**
	 * Output the API log. Its parts are escaped where they are built.
	 *
	 * @param array $value Field with 'content'.
	 */
	public function output_api_log( $value ) {
		echo '<tr valign="top"><td colspan="2" style="padding: 0;">' . $value['content'] . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in api_log_filters_html(), the table rows and api_log_pagination_html().
	}

	/**
	 * The form of the API log filter, outside the settings form so it can use GET.
	 */
	public function api_log_filter_form() {
		global $current_section;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides where the form is printed.
		if ( 'api_log' !== $current_section || ! isset( $_GET['page'], $_GET['tab'] ) || 'wc-settings' !== $_GET['page'] || $this->id !== $_GET['tab'] ) {
			return;
		}

		printf(
			'<form id="wc-sf-api-log-filter" method="get" action="%s"><input type="hidden" name="page" value="wc-settings"><input type="hidden" name="tab" value="%s"><input type="hidden" name="section" value="api_log"></form>',
			esc_url( admin_url( 'admin.php' ) ),
			esc_attr( $this->id )
		);
		// Older WooCommerce versions ask about unsaved settings for any changed field.
		echo "<script>document.getElementById('wc-sf-api-log-filter').addEventListener('submit',function(){window.onbeforeunload=null;});document.querySelectorAll('.wc-sf-api-log-pages a,.wc-sf-api-log-filter a').forEach(function(a){a.addEventListener('click',function(){window.onbeforeunload=null;});});</script>";
	}

	/**
	 * Keep the current Secret Key when an empty one is posted.
	 *
	 * @param mixed $value Posted value.
	 * @return mixed
	 */
	public function keep_secret_key( $value ) {
		$current = (string) get_option( 'woocommerce_sf_sync_secret_key', '' );
		$value   = trim( (string) $value );

		if ( $value === $current ) {
			return $value;
		}

		// Letters and digits only: the key goes into the address SuperFaktura calls.
		if ( '' === $value || ! preg_match( '/^[A-Za-z0-9]{16,64}$/', $value ) ) {
			$this->secret_key_kept = '' === $value ? 'empty' : 'invalid';
			return $current;
		}

		return $value;
	}

	/**
	 * Whether to warn that VAT numbers are not validated although customers from other EU countries can enter one.
	 *
	 * @return bool
	 */
	private function vat_validation_warning_needed() {
		if ( 'yes' !== get_option( 'woocommerce_sf_add_company_billing_fields', 'yes' ) || 'no' === get_option( 'woocommerce_sf_add_company_billing_fields_vat', 'optional' ) || ! $this->wc_sf->vat_number_hint_needed() ) {
			return false;
		}

		$base      = WC()->countries->get_base_country();
		$countries = array_keys( WC()->countries->get_allowed_countries() );

		return (bool) array_diff( array_intersect( $countries, $this->wc_sf->eu_countries ), array( $base ) );
	}



	/**
	 * Title of an ID setting shown as a select of the SuperFaktúra company, the same as in the setup wizard.
	 *
	 * @param string $id Setting ID.
	 * @return string
	 */
	private function company_list_title( $id ) {
		switch ( $id ) {
			case 'woocommerce_sf_proforma_invoice_sequence_id':
				return __( 'Proforma invoice number sequence', 'woocommerce-superfaktura' );
			case 'woocommerce_sf_invoice_sequence_id':
				return __( 'Invoice number sequence', 'woocommerce-superfaktura' );
			case 'woocommerce_sf_cancel_sequence_id':
				return __( 'Credit note number sequence', 'woocommerce-superfaktura' );
			case 'woocommerce_sf_logo_id':
				return __( 'Logo', 'woocommerce-superfaktura' );
			case 'woocommerce_sf_bank_account_id':
				return __( 'Bank account on invoices', 'woocommerce-superfaktura' );
		}

		return $id;
	}

	/**
	 * Report IDs in the Countries table that are not in the lists of the SuperFaktúra company.
	 *
	 * @param array $lists Lists of the SuperFaktúra company.
	 */
	private function check_country_ids( $lists ) {
		$countries = json_decode( (string) get_option( 'woocommerce_sf_country_settings', '' ), true );
		if ( ! is_array( $countries ) ) {
			return;
		}

		$columns = array(
			'bank_account_id'      => array( $lists['banks'], $this->company_list_title( 'woocommerce_sf_bank_account_id' ) ),
			'proforma_sequence_id' => array( $lists['sequences']['proforma'] ?? null, $this->company_list_title( 'woocommerce_sf_proforma_invoice_sequence_id' ) ),
			'invoice_sequence_id'  => array( $lists['sequences']['regular'] ?? null, $this->company_list_title( 'woocommerce_sf_invoice_sequence_id' ) ),
			'cancel_sequence_id'   => array( $lists['sequences']['cancel'] ?? null, $this->company_list_title( 'woocommerce_sf_cancel_sequence_id' ) ),
		);

		foreach ( $countries as $country ) {
			foreach ( $columns as $column => $info ) {
				if ( null !== $info[0] && WC_SF_Company_Lists::is_missing( $info[0], $country[ $column ] ?? '' ) ) {
					/* translators: 1: column title, 2: country code */
					$this->missing_ids[] = sprintf( __( '%1$s (Countries, %2$s)', 'woocommerce-superfaktura' ), $info[1], $country['country'] ?? '' );
				}
			}
		}
	}

	/**
	 * Output an ID field of the Countries table: a select when the list is available, otherwise a text field.
	 *
	 * @param string     $name        Field name.
	 * @param string     $placeholder Placeholder of the text field.
	 * @param array|null $items       Items of the list, or null.
	 * @param string     $current     Saved ID.
	 */
	private function country_id_field( $name, $placeholder, $items, $current ) {
		$current = (string) $current;

		if ( null === $items ) {
			printf(
				'<input type="text" name="%s" placeholder="%s" value="%s" style="padding: 12px 10px !important;">',
				esc_attr( $name ),
				esc_attr( $placeholder ),
				esc_attr( $current )
			);
			return;
		}

		printf( '<select name="%s" style="max-width: 14em; margin: 6px 0;">', esc_attr( $name ) );
		foreach ( WC_SF_Company_Lists::options( $items, $current ) as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( (string) $value, $current, false ), esc_html( $label ) );
		}
		echo '</select>';
	}
}
