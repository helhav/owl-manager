<?php
/**
 * Betalsättet Faktura med betalning till förbundets plusgiro.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Plusgiro_Gateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = OWLM_Plusgiro::GATEWAY;
		$this->method_title       = 'Faktura (plusgiro)';
		$this->method_description = 'Föreningen får en faktura att betala till förbundets plusgiro, med ett fakturanummer som meddelande. Pricka av betalningarna under Tävlingsanmälan › Plusgiro genom att ladda upp kontohändelserna från Nordea. Betalsättet visas bara för tävlingsanmälningar.';
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title', 'Faktura' );
		$this->description = $this->get_option( 'description' );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => 'Aktivera',
				'type'    => 'checkbox',
				'label'   => 'Låt föreningar betala med faktura till plusgiro',
				'default' => 'no',
			),
			'title'       => array(
				'title'   => 'Namn i kassan',
				'type'    => 'text',
				'default' => 'Faktura',
			),
			'description' => array(
				'title'   => 'Text i kassan',
				'type'    => 'textarea',
				'default' => 'Fakturan skickas till e-postadressen ovan. Föreningen betalar till förbundets plusgiro.',
			),
			'account'     => array(
				'title'       => 'Plusgironummer',
				'type'        => 'text',
				'description' => 'Visas på fakturan, t.ex. 12 34 56-7.',
				'default'     => '',
			),
			'payee'       => array(
				'title'       => 'Mottagare',
				'type'        => 'text',
				'description' => 'Namnet på fakturan. Tomt = sajtens namn.',
				'default'     => '',
			),
			'orgnr'       => array(
				'title'       => 'Organisationsnummer',
				'type'        => 'text',
				'description' => 'Visas på fakturan under avsändaren, t.ex. 802000-0000.',
				'default'     => '',
			),
		);
	}

	/**
	 * Visas bara när plusgironumret finns och varukorgen bara innehåller tävlingsanmälningar.
	 */
	public function is_available() {
		if ( ! parent::is_available() || '' === trim( (string) $this->get_option( 'account' ) ) ) {
			return false;
		}
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! did_action( 'wp_loaded' ) ) {
			return true;
		}
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $cart || $cart->is_empty() ) {
			return true;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['owlm_entry'] ) ) {
				return false;
			}
		}
		return true;
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		OWLM_Plusgiro::prepare( $order );
		$order->update_status(
			'on-hold',
			sprintf( 'Faktura %s, betalas till plusgiro senast %s.', $order->get_meta( '_owlm_pg_ref' ), $order->get_meta( '_owlm_invoice_due' ) )
		);
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
