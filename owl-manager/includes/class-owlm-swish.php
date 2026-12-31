<?php
/**
 * Swish via förbundets eget Stripe-konto (Stripe Checkout).
 *
 * Föreningen väljer Swish i kassan och skickas till Stripes betalsida. På mobilen öppnas
 * Swish-appen, på datorn visas en QR-kod. När betalningen är klar kommer föreningen
 * tillbaka till sajten och ordern blir betald. Webhooken gör samma sak om föreningen
 * stänger sidan innan den kommer tillbaka.
 *
 * Använder samma nyckel och webhook som Faktura (Stripe).
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Swish {

	const GATEWAY = 'owlm_swish';
	const MIN_ORE = 300;
	const MAX_ORE = 15000000;

	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register_block' ) );
		add_action( 'template_redirect', array( __CLASS__, 'on_return' ), 5 );
		add_action( 'woocommerce_thankyou_' . self::GATEWAY, array( __CLASS__, 'thankyou' ), 4 );
	}

	public static function register_gateway( $gateways ) {
		if ( class_exists( 'WC_Payment_Gateway' ) ) {
			require_once __DIR__ . '/class-owlm-swish-gateway.php';
			$gateways[] = 'OWLM_Swish_Gateway';
		}
		return $gateways;
	}

	public static function register_block( $registry ) {
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			require_once __DIR__ . '/class-owlm-swish-block.php';
			$registry->register( new OWLM_Swish_Block() );
		}
	}

	public static function settings() {
		$s = get_option( 'woocommerce_' . self::GATEWAY . '_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	/** Påslaget här och nyckeln finns under Faktura (Stripe). */
	public static function enabled() {
		return 'yes' === ( self::settings()['enabled'] ?? 'no' )
			&& '' !== trim( (string) ( OWLM_Invoice::settings()['secret_key'] ?? '' ) );
	}

	/**
	 * Swish tar bara svenska kronor, minst 3 kr och högst 150 000 kr.
	 */
	public static function amount_ok( $total, $currency ) {
		$ore = (int) round( (float) $total * 100 );
		return 'SEK' === strtoupper( (string) $currency ) && $ore >= self::MIN_ORE && $ore <= self::MAX_ORE;
	}

	/**
	 * Raden på Stripes betalsida. Hela ordern som en rad, eftersom rabatter
	 * (t.ex. domarrabatten) inte kan vara egna rader där.
	 */
	public static function line_name( array $titles, $order_number ) {
		$titles = array_values( array_unique( array_filter( array_map( 'trim', $titles ) ) ) );
		$what   = $titles ? 'Anmälan till ' . implode( ', ', $titles ) : 'Anmälan';
		return mb_substr( $what . ', order ' . $order_number, 0, 250 );
	}

	/**
	 * Referensen som syns i Swish-appen: 1–35 tecken, bokstäver, siffror och bindestreck.
	 */
	public static function reference( $order_number ) {
		$ref = preg_replace( '/[^A-Za-z0-9-]/', '', 'Order-' . $order_number );
		return substr( $ref, 0, 35 );
	}

	/**
	 * Skapar Stripes betalsida för ordern.
	 *
	 * @return array Checkout Session
	 * @throws Exception vid fel.
	 */
	public static function create_session( $order ) {
		$titles = array();
		foreach ( $order->get_items() as $line ) {
			$c = class_exists( 'OWLM_Competitions' ) ? OWLM_Competitions::get( (int) $line->get_meta( '_owlm_competition_id' ) ) : null;
			$titles[] = $c ? $c['title'] : $line->get_name();
		}
		$id      = $order->get_id();
		$return  = add_query_arg( 'owlm_swish', '{CHECKOUT_SESSION_ID}', $order->get_checkout_order_received_url() );
		// add_query_arg kodar klamrarna, Stripe vill ha dem som de är.
		$return  = str_replace( array( '%7B', '%7D' ), array( '{', '}' ), $return );
		$session = OWLM_Invoice::stripe(
			'POST',
			'checkout/sessions',
			array(
				'mode'                   => 'payment',
				'payment_method_types'   => array( 'swish' ),
				'locale'                 => 'sv',
				'customer_email'         => (string) $order->get_billing_email(),
				'client_reference_id'    => (string) $id,
				'line_items'             => array(
					array(
						'quantity'   => 1,
						'price_data' => array(
							'currency'     => strtolower( $order->get_currency() ),
							'unit_amount'  => (int) round( (float) $order->get_total() * 100 ),
							'product_data' => array( 'name' => self::line_name( $titles, $order->get_order_number() ) ),
						),
					),
				),
				'payment_method_options' => array( 'swish' => array( 'reference' => self::reference( $order->get_order_number() ) ) ),
				'payment_intent_data'    => array(
					'description' => self::line_name( $titles, $order->get_order_number() ),
					'metadata'    => array( 'order_id' => $id, 'site' => home_url() ),
				),
				'metadata'               => array( 'order_id' => $id, 'site' => home_url() ),
				'success_url'            => $return,
				'cancel_url'             => $order->get_checkout_payment_url(),
			),
			'owlm-swish-' . $id . '-' . substr( md5( $order->get_order_key() . $order->get_total() . time() ), 0, 10 )
		);
		$order->update_meta_data( '_owlm_swish_session', $session['id'] );
		$order->save();
		return $session;
	}

	/**
	 * Markerar ordern betald om betalsidan är betald. Anropas både när föreningen
	 * kommer tillbaka och från webhooken, och gör inget två gånger.
	 */
	public static function settle( $order, array $session ) {
		if ( $order->is_paid() || ( $session['id'] ?? '' ) !== $order->get_meta( '_owlm_swish_session' ) ) {
			return false;
		}
		if ( 'paid' !== ( $session['payment_status'] ?? '' ) ) {
			return false;
		}
		$pi = $session['payment_intent'] ?? '';
		$pi = is_array( $pi ) ? (string) ( $pi['id'] ?? '' ) : (string) $pi;
		$fee = self::fee( $pi );
		if ( null !== $fee ) {
			$order->update_meta_data( '_owlm_stripe_fee', $fee );
		}
		$order->update_meta_data( '_owlm_swish_payment_intent', $pi );
		$order->add_order_note( 'Betald med Swish via Stripe.' );
		$order->payment_complete( $pi );
		return true;
	}

	/** Stripes avgift i kronor. */
	private static function fee( $payment_intent ) {
		if ( '' === $payment_intent ) {
			return null;
		}
		try {
			$pi = OWLM_Invoice::stripe( 'GET', 'payment_intents/' . $payment_intent, array( 'expand' => array( 'latest_charge.balance_transaction' ) ) );
			$bt = $pi['latest_charge']['balance_transaction'] ?? null;
			return is_array( $bt ) && isset( $bt['fee'] ) ? round( $bt['fee'] / 100, 2 ) : null;
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Föreningen är tillbaka från Stripe: kontrollera betalningen direkt, så att
	 * tacksidan visar rätt även om webhooken inte hunnit fram.
	 */
	public static function on_return() {
		$sid = isset( $_GET['owlm_swish'] ) ? sanitize_text_field( wp_unslash( $_GET['owlm_swish'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $sid || ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}
		$order_id = absint( get_query_var( 'order-received' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $order || ! hash_equals( $order->get_order_key(), $key ) || $sid !== $order->get_meta( '_owlm_swish_session' ) ) {
			return;
		}
		try {
			self::settle( $order, OWLM_Invoice::stripe( 'GET', 'checkout/sessions/' . $sid ) );
		} catch ( Exception $e ) {
			$order->add_order_note( 'Kunde inte kontrollera Swish-betalningen: ' . $e->getMessage() );
		}
	}

	/**
	 * Webhook från Stripe (samma adress som fakturorna).
	 */
	public static function webhook_event( $type, array $session ) {
		if ( ! in_array( $type, array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded' ), true ) ) {
			return false;
		}
		$order = ! empty( $session['metadata']['order_id'] ) && function_exists( 'wc_get_order' ) ? wc_get_order( (int) $session['metadata']['order_id'] ) : null;
		return $order ? self::settle( $order, $session ) : false;
	}

	public static function thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() ) {
			return;
		}
		printf(
			'<section class="owlm-invoice-thanks"><p><strong>Swish-betalningen är inte klar.</strong> <a href="%s">Försök igen</a> eller välj ett annat betalsätt.</p></section>',
			esc_url( $order->get_checkout_payment_url() )
		);
	}
}
