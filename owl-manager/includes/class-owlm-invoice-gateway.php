<?php
/**
 * Betalsättet Faktura i WooCommerce. Fakturan skapas och skickas av Stripe.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Invoice_Gateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = OWLM_Invoice::GATEWAY;
		$this->method_title       = 'Faktura (Stripe)';
		$this->method_description = 'Föreningen får en faktura från förbundets Stripe-konto med er logga. Anmälan räknas som betald automatiskt när fakturan är betald. Betalsättet visas bara för tävlingsanmälningar.';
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
			'enabled'        => array(
				'title'   => 'Aktivera',
				'type'    => 'checkbox',
				'label'   => 'Låt föreningar betala med faktura',
				'default' => 'no',
			),
			'title'          => array(
				'title'   => 'Namn i kassan',
				'type'    => 'text',
				'default' => 'Faktura',
			),
			'description'    => array(
				'title'   => 'Text i kassan',
				'type'    => 'textarea',
				'default' => 'Fakturan skickas till e-postadressen ovan. Föreningen betalar med kort via länken i fakturan.',
			),
			'secret_key'     => array(
				'title'       => 'Hemlig nyckel från Stripe',
				'type'        => 'password',
				'description' => 'Börjar med rk_live_ eller sk_live_ (rk_test_ eller sk_test_ för att prova). Skapas i Stripe under Utvecklare > API-nycklar.',
				'default'     => '',
			),
			'webhook_secret' => array(
				'title'       => 'Signeringsnyckel för webhook',
				'type'        => 'password',
				'description' => 'Börjar med whsec_. Skapa en webhook i Stripe till adressen <code>' . esc_html( OWLM_Invoice::webhook_url() ) . '</code> med händelserna invoice.paid, invoice.voided, invoice.marked_uncollectible och, för Swish, checkout.session.completed.',
				'default'     => '',
			),
		);
	}

	/**
	 * Visas bara när nyckeln finns och varukorgen bara innehåller tävlingsanmälningar.
	 */
	public function is_available() {
		if ( ! parent::is_available() || '' === trim( (string) $this->get_option( 'secret_key' ) ) ) {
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
		try {
			$invoice = OWLM_Invoice::create( $order );
		} catch ( Exception $e ) {
			$order->add_order_note( 'Fakturan kunde inte skapas: ' . $e->getMessage() );
			wc_add_notice( 'Fakturan kunde inte skapas just nu. Försök igen om en stund eller betala med kort.', 'error' );
			return array( 'result' => 'failure' );
		}
		$order->update_status(
			'on-hold',
			sprintf( 'Faktura %s skickad, förfaller %s.', $invoice['number'] ?? $invoice['id'], $order->get_meta( '_owlm_invoice_due' ) )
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
