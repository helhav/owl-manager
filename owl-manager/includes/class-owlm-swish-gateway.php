<?php
/**
 * Betalsättet Swish i WooCommerce, via förbundets Stripe-konto.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Swish_Gateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = OWLM_Swish::GATEWAY;
		$this->method_title       = 'Swish (Stripe)';
		$this->method_description = 'Föreningen betalar med Swish på Stripes betalsida och kommer sedan tillbaka till sajten. Använder nyckeln och webhooken under Faktura (Stripe). Slå bara på det när Stripe har öppnat Swish för förbundets konto.';
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );
		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title', 'Swish' );
		$this->description = $this->get_option( 'description' );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => 'Aktivera',
				'type'    => 'checkbox',
				'label'   => 'Visa Swish i kassan',
				'default' => 'no',
			),
			'title'       => array(
				'title'   => 'Namn i kassan',
				'type'    => 'text',
				'default' => 'Swish',
			),
			'description' => array(
				'title'   => 'Text i kassan',
				'type'    => 'textarea',
				'default' => 'Du skickas vidare och godkänner betalningen i Swish-appen. På datorn skannar du en QR-kod.',
			),
		);
	}

	public function is_available() {
		if ( ! parent::is_available() || ! OWLM_Swish::enabled() ) {
			return false;
		}
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! did_action( 'wp_loaded' ) ) {
			return true;
		}
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( $cart && ! $cart->is_empty() ) {
			return OWLM_Swish::amount_ok( $cart->get_total( 'edit' ), get_woocommerce_currency() );
		}
		return true;
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! OWLM_Swish::amount_ok( $order->get_total(), $order->get_currency() ) ) {
			wc_add_notice( 'Swish fungerar för belopp mellan 3 och 150 000 kr. Välj ett annat betalsätt.', 'error' );
			return array( 'result' => 'failure' );
		}
		try {
			$session = OWLM_Swish::create_session( $order );
		} catch ( Exception $e ) {
			$order->add_order_note( 'Swish kunde inte startas: ' . $e->getMessage() );
			wc_add_notice( 'Swish fungerar inte just nu. Försök igen om en stund eller välj ett annat betalsätt.', 'error' );
			return array( 'result' => 'failure' );
		}
		$order->update_status( 'pending', 'Väntar på Swish-betalning.' );
		return array(
			'result'   => 'success',
			'redirect' => $session['url'],
		);
	}

	/**
	 * Återbetalning direkt från ordern. Pengarna går tillbaka till samma Swish-konto.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		$pi    = $order ? (string) $order->get_meta( '_owlm_swish_payment_intent' ) : '';
		if ( '' === $pi ) {
			return new WP_Error( 'owlm_swish', 'Hittar ingen Swish-betalning på ordern.' );
		}
		$body = array( 'payment_intent' => $pi, 'metadata' => array( 'order_id' => $order_id ) );
		if ( null !== $amount ) {
			$body['amount'] = (int) round( (float) $amount * 100 );
		}
		try {
			$refund = OWLM_Invoice::stripe( 'POST', 'refunds', $body, 'owlm-swish-refund-' . $order_id . '-' . md5( (string) $amount . count( $order->get_refunds() ) ) );
		} catch ( Exception $e ) {
			return new WP_Error( 'owlm_swish', $e->getMessage() );
		}
		$order->add_order_note( sprintf( 'Återbetalt %s kr via Swish (Stripe %s).%s', wc_format_localized_price( (string) $amount ), $refund['id'] ?? '', $reason ? ' ' . $reason : '' ) );
		return true;
	}
}
