<?php
/**
 * Betalning med faktura via förbundets eget Stripe-konto (Stripe Invoicing).
 *
 * Föreningen väljer Faktura i kassan. Ordern sparas som "Väntar" och Stripe skickar
 * fakturan med förbundets logga. När fakturan är betald meddelar Stripe sajten
 * (webhook) och ordern blir klar, så att anmälan får sina betalda platser.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Invoice {

	const GATEWAY     = 'owlm_invoice';
	const API         = 'https://api.stripe.com/v1/';
	const API_VERSION = '2024-06-20';

	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register_block' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'woocommerce_thankyou_' . self::GATEWAY, array( __CLASS__, 'thankyou' ), 4 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email_note' ), 10, 3 );
		add_action( 'admin_post_owlm_invoice_remind', array( __CLASS__, 'remind' ) );
	}

	public static function register_gateway( $gateways ) {
		if ( class_exists( 'WC_Payment_Gateway' ) ) {
			require_once __DIR__ . '/class-owlm-invoice-gateway.php';
			$gateways[] = 'OWLM_Invoice_Gateway';
		}
		return $gateways;
	}

	public static function register_block( $registry ) {
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			require_once __DIR__ . '/class-owlm-invoice-block.php';
			$registry->register( new OWLM_Invoice_Block() );
		}
	}

	/** Gatewayns inställningar. */
	public static function settings() {
		$s = get_option( 'woocommerce_' . self::GATEWAY . '_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	public static function enabled() {
		$s = self::settings();
		return 'yes' === ( $s['enabled'] ?? 'no' ) && '' !== trim( (string) ( $s['secret_key'] ?? '' ) );
	}

	public static function webhook_url() {
		return rest_url( 'owlm/v1/stripe' );
	}

	/* ------------------------------------------------------------------ */
	/* Förfallodag                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Förfallodag: betaltiden från idag, men senast sista anmälningsdag. Aldrig tidigare än i morgon.
	 *
	 * @param int    $days     betaltid i dagar
	 * @param string $deadline Y-m-d eller tom
	 * @param string $today    Y-m-d
	 * @return string Y-m-d
	 */
	public static function due_date( $days, $deadline, $today ) {
		$base = strtotime( $today . ' 12:00:00 UTC' );
		$due  = gmdate( 'Y-m-d', $base + max( 1, (int) $days ) * DAY_IN_SECONDS );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $deadline ) && $deadline < $due ) {
			$due = $deadline;
		}
		$tomorrow = gmdate( 'Y-m-d', $base + DAY_IN_SECONDS );
		return $due < $tomorrow ? $tomorrow : $due;
	}

	/**
	 * Förfallodag för en order. Gäller den flera tävlingar blir det den tidigaste.
	 */
	public static function order_due( $order ) {
		$today = wp_date( 'Y-m-d' );
		$due   = '';
		foreach ( $order->get_items() as $line ) {
			$c = OWLM_Competitions::get( (int) $line->get_meta( '_owlm_competition_id' ) );
			if ( ! $c ) {
				continue;
			}
			$d   = self::due_date( (int) $c['invoice_days'], (string) $c['deadline'], $today );
			$due = '' === $due || $d < $due ? $d : $due;
		}
		return '' === $due ? self::due_date( 10, '', $today ) : $due;
	}

	/* ------------------------------------------------------------------ */
	/* Stripe                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Anropar Stripes API.
	 *
	 * @return array svaret
	 * @throws Exception när Stripe svarar med fel.
	 */
	public static function stripe( $method, $path, array $body = array(), $idempotency = '' ) {
		$key = trim( (string) ( self::settings()['secret_key'] ?? '' ) );
		if ( '' === $key ) {
			throw new Exception( 'Stripe-nyckeln saknas.' );
		}
		$headers = array(
			'Authorization'  => 'Bearer ' . $key,
			'Stripe-Version' => self::API_VERSION,
		);
		if ( '' !== $idempotency && 'POST' === $method ) {
			$headers['Idempotency-Key'] = $idempotency;
		}
		$url  = self::API . ltrim( $path, '/' );
		$args = array( 'method' => $method, 'headers' => $headers, 'timeout' => 30 );
		if ( 'GET' === $method ) {
			$url = $body ? $url . '?' . http_build_query( $body ) : $url;
		} else {
			$args['body'] = http_build_query( $body );
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			throw new Exception( 'Kunde inte nå Stripe: ' . $res->get_error_message() );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 400 || ! is_array( $data ) ) {
			$msg = is_array( $data ) && ! empty( $data['error']['message'] ) ? $data['error']['message'] : 'okänt fel (' . $code . ')';
			throw new Exception( 'Stripe: ' . $msg );
		}
		return $data;
	}

	/**
	 * Raderna på fakturan, i öre. Summan stämmer alltid med orderns total.
	 *
	 * @return array[] array( description, amount )
	 */
	public static function invoice_lines( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $line ) {
			$qty     = (int) $line->get_quantity();
			$lines[] = array(
				sprintf( '%s, %d lyftare', $line->get_name(), $qty ),
				(int) round( (float) $line->get_total() * 100 ),
			);
		}
		foreach ( $order->get_fees() as $fee ) {
			$lines[] = array( $fee->get_name(), (int) round( (float) $fee->get_total() * 100 ) );
		}
		$sum  = array_sum( array_column( $lines, 1 ) );
		$want = (int) round( (float) $order->get_total() * 100 );
		if ( $sum !== $want ) {
			$lines[] = array( 'Övrigt', $want - $sum );
		}
		return array_values( array_filter( $lines, static fn( $l ) => 0 !== $l[1] ) );
	}

	/**
	 * Föreningens namn för fakturan: företagsfältet, annars föreningen på anmälan.
	 */
	public static function customer_name( $order ) {
		$company = trim( (string) $order->get_billing_company() );
		if ( '' !== $company ) {
			return $company;
		}
		foreach ( $order->get_items() as $line ) {
			$entry = OWLM_Registrations::get_entry_by_id( (int) $line->get_meta( '_owlm_entry_id' ) );
			if ( $entry && '' !== $entry->club ) {
				return $entry->club;
			}
		}
		return trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
	}

	/**
	 * Skapar och skickar fakturan i Stripe.
	 *
	 * @throws Exception vid fel.
	 */
	public static function create( $order ) {
		$id    = $order->get_id();
		$key   = 'owlm-' . $id . '-' . substr( md5( $order->get_order_key() . $order->get_total() ), 0, 10 );
		$email = (string) $order->get_billing_email();
		$name  = self::customer_name( $order );
		$due   = self::order_due( $order );

		$found = self::stripe( 'GET', 'customers', array( 'email' => $email, 'limit' => 1 ) );
		if ( ! empty( $found['data'][0]['id'] ) ) {
			$customer = $found['data'][0]['id'];
		} else {
			$customer = self::stripe(
				'POST',
				'customers',
				array(
					'email'             => $email,
					'name'              => $name,
					'preferred_locales' => array( 'sv' ),
					'metadata'          => array( 'kontaktperson' => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ),
				),
				$key . '-cus'
			)['id'];
		}

		$titles = array();
		foreach ( $order->get_items() as $line ) {
			$c = OWLM_Competitions::get( (int) $line->get_meta( '_owlm_competition_id' ) );
			if ( $c ) {
				$titles[] = $c['title'];
			}
		}
		$invoice = self::stripe(
			'POST',
			'invoices',
			array(
				'customer'                       => $customer,
				'collection_method'              => 'send_invoice',
				'due_date'                       => strtotime( $due . ' 23:59:00 ' . wp_timezone_string() ),
				'currency'                       => strtolower( $order->get_currency() ),
				'auto_advance'                   => 'true',
				'pending_invoice_items_behavior' => 'exclude',
				'description'                    => 'Anmälan till ' . implode( ', ', array_unique( $titles ) ) . '. Order ' . $order->get_order_number() . '.',
				'metadata'                       => array( 'order_id' => $id, 'site' => home_url() ),
			),
			$key . '-inv'
		);
		foreach ( self::invoice_lines( $order ) as $i => $l ) {
			self::stripe(
				'POST',
				'invoiceitems',
				array(
					'customer'    => $customer,
					'invoice'     => $invoice['id'],
					'amount'      => $l[1],
					'currency'    => strtolower( $order->get_currency() ),
					'description' => $l[0],
				),
				$key . '-item-' . $i
			);
		}
		$invoice = self::stripe( 'POST', 'invoices/' . $invoice['id'] . '/finalize', array(), $key . '-fin' );
		$invoice = self::stripe( 'POST', 'invoices/' . $invoice['id'] . '/send', array(), $key . '-send' );

		$order->update_meta_data( '_owlm_stripe_invoice', $invoice['id'] );
		$order->update_meta_data( '_owlm_invoice_number', (string) ( $invoice['number'] ?? '' ) );
		$order->update_meta_data( '_owlm_invoice_url', (string) ( $invoice['hosted_invoice_url'] ?? '' ) );
		$order->update_meta_data( '_owlm_invoice_pdf', (string) ( $invoice['invoice_pdf'] ?? '' ) );
		$order->update_meta_data( '_owlm_invoice_due', $due );
		$order->set_transaction_id( $invoice['id'] );
		$order->save();
		return $invoice;
	}

	/* ------------------------------------------------------------------ */
	/* Webhook                                                             */
	/* ------------------------------------------------------------------ */

	public static function routes() {
		register_rest_route(
			'owlm/v1',
			'/stripe',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Kontrollerar Stripes signatur. Händelser äldre än fem minuter avvisas.
	 */
	public static function verify( $payload, $header, $secret, $now = null ) {
		if ( '' === (string) $secret || '' === (string) $header ) {
			return false;
		}
		$t   = 0;
		$sig = array();
		foreach ( explode( ',', (string) $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] ) {
				$t = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$sig[] = $kv[1];
			}
		}
		$now = null === $now ? time() : (int) $now;
		if ( ! $t || abs( $now - $t ) > 300 ) {
			return false;
		}
		$want = hash_hmac( 'sha256', $t . '.' . $payload, (string) $secret );
		foreach ( $sig as $s ) {
			if ( hash_equals( $want, $s ) ) {
				return true;
			}
		}
		return false;
	}

	public static function webhook( WP_REST_Request $request ) {
		$payload = (string) $request->get_body();
		$secret  = trim( (string) ( self::settings()['webhook_secret'] ?? '' ) );
		if ( ! self::verify( $payload, (string) $request->get_header( 'stripe-signature' ), $secret ) ) {
			return new WP_REST_Response( array( 'error' => 'signature' ), 400 );
		}
		$event = json_decode( $payload, true );
		$type  = (string) ( $event['type'] ?? '' );
		if ( 0 === strpos( $type, 'checkout.session.' ) ) {
			// Swish går via Stripes betalsida och delar webhook med fakturorna.
			$done = class_exists( 'OWLM_Swish' ) && OWLM_Swish::webhook_event( $type, (array) ( $event['data']['object'] ?? array() ) );
			return new WP_REST_Response( $done ? array( 'ok' => true ) : array( 'ignored' => true ), 200 );
		}
		$inv   = $event['data']['object'] ?? array();
		$order = ! empty( $inv['metadata']['order_id'] ) && function_exists( 'wc_get_order' ) ? wc_get_order( (int) $inv['metadata']['order_id'] ) : null;
		if ( ! $order || $order->get_meta( '_owlm_stripe_invoice' ) !== ( $inv['id'] ?? '' ) ) {
			// Inte vår faktura, eller från en annan sajt. Svara ok så att Stripe inte försöker igen.
			return new WP_REST_Response( array( 'ignored' => true ), 200 );
		}
		if ( 'invoice.paid' === $type && ! $order->is_paid() ) {
			$fee = self::fee( $inv );
			if ( null !== $fee ) {
				$order->update_meta_data( '_owlm_stripe_fee', $fee );
			}
			$order->add_order_note( 'Fakturan ' . ( $inv['number'] ?? $inv['id'] ) . ' är betald i Stripe.' );
			$order->payment_complete( $inv['id'] );
		} elseif ( in_array( $type, array( 'invoice.voided', 'invoice.marked_uncollectible' ), true ) && ! $order->is_paid() ) {
			$order->update_status( 'cancelled', 'invoice.voided' === $type ? 'Fakturan makulerades i Stripe.' : 'Fakturan markerades som ej indrivningsbar i Stripe.' );
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Stripes avgift för betalningen i kronor, om den gick via kort eller bankbetalning i Stripe.
	 */
	private static function fee( array $inv ) {
		$charge = $inv['charge'] ?? '';
		if ( ! is_string( $charge ) || '' === $charge ) {
			return null;
		}
		try {
			$ch = self::stripe( 'GET', 'charges/' . $charge, array( 'expand' => array( 'balance_transaction' ) ) );
			return isset( $ch['balance_transaction']['fee'] ) ? round( $ch['balance_transaction']['fee'] / 100, 2 ) : null;
		} catch ( Exception $e ) {
			return null;
		}
	}

	/* ------------------------------------------------------------------ */
	/* Visning                                                             */
	/* ------------------------------------------------------------------ */

	public static function thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		echo '<section class="owlm-invoice-thanks">';
		printf( '<p><strong>Fakturan är skickad till %s.</strong> Betala senast %s. Anmälan räknas som betald när pengarna har kommit in.</p>', esc_html( $order->get_billing_email() ), esc_html( (string) $order->get_meta( '_owlm_invoice_due' ) ) );
		$url = (string) $order->get_meta( '_owlm_invoice_url' );
		if ( $url ) {
			printf( '<p><a class="button" href="%s" target="_blank" rel="noopener">Visa och betala fakturan</a></p>', esc_url( $url ) );
		}
		echo '</section>';
	}

	public static function email_note( $order, $sent_to_admin, $plain_text ) {
		if ( ! $order instanceof WC_Order || self::GATEWAY !== $order->get_payment_method() || $order->is_paid() ) {
			return;
		}
		$due = (string) $order->get_meta( '_owlm_invoice_due' );
		$url = (string) $order->get_meta( '_owlm_invoice_url' );
		if ( $plain_text ) {
			echo "Fakturan kommer i ett separat mejl från Stripe. Betala senast {$due}.\n" . ( $url ? $url . "\n\n" : "\n" ); // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			printf( '<p>Fakturan kommer i ett separat mejl från Stripe. Betala senast %s.%s</p>', esc_html( $due ), $url ? ' <a href="' . esc_url( $url ) . '">Visa fakturan</a>' : '' );
		}
	}

	/**
	 * Obetalda fakturor per anmälan i en tävling.
	 *
	 * @return array entry_id => list of array( order, number, due, amount, url, overdue, qty )
	 */
	public static function pending_for_competition( $competition_id ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$out   = array();
		$today = wp_date( 'Y-m-d' );
		$methods = array( self::GATEWAY, 'owlm_plusgiro' );
		foreach ( wc_get_orders( array( 'limit' => 500, 'status' => array( 'on-hold', 'pending' ), 'payment_method' => $methods ) ) as $order ) {
			$pg = (string) $order->get_meta( '_owlm_pg_ref' );
			if ( ! $order->get_meta( '_owlm_stripe_invoice' ) && '' === $pg ) {
				continue;
			}
			foreach ( $order->get_items() as $line ) {
				if ( (int) $line->get_meta( '_owlm_competition_id' ) !== (int) $competition_id ) {
					continue;
				}
				$due = (string) $order->get_meta( '_owlm_invoice_due' );
				$out[ (int) $line->get_meta( '_owlm_entry_id' ) ][] = array(
					'order'   => $order->get_id(),
					'number'  => (string) ( $order->get_meta( '_owlm_invoice_number' ) ?: ( $pg ?: $order->get_order_number() ) ),
					'due'     => $due,
					'amount'  => (float) $order->get_total(),
					'url'     => '' !== $pg && class_exists( 'OWLM_Plusgiro' ) ? OWLM_Plusgiro::invoice_url( $order ) : (string) $order->get_meta( '_owlm_invoice_url' ),
					'overdue' => '' !== $due && $due < $today,
					'qty'     => (int) $line->get_quantity(),
				);
			}
		}
		return $out;
	}

	/**
	 * Antal platser i obetalda fakturor för en anmälan, så att föreningen inte faktureras två gånger.
	 */
	public static function pending_slots( $entry ) {
		$n = 0;
		foreach ( self::pending_for_competition( (int) $entry->competition_id )[ (int) $entry->id ] ?? array() as $p ) {
			$n += $p['qty'];
		}
		return $n;
	}

	/**
	 * Skickar fakturan från Stripe en gång till, som påminnelse.
	 */
	public static function remind() {
		$order_id = absint( $_GET['order'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		check_admin_referer( 'owlm_invoice_remind_' . $order_id );
		$order = wc_get_order( $order_id );
		$back  = wp_get_referer() ? wp_get_referer() : admin_url();
		$msg   = array( 'error', 'Fakturan hittades inte.' );
		if ( $order && $order->get_meta( '_owlm_pg_ref' ) && function_exists( 'WC' ) ) {
			// Plusgirofakturan: skicka orderbekräftelsen med betalningsuppgifterna igen.
			$emails = WC()->mailer()->get_emails();
			if ( isset( $emails['WC_Email_Customer_On_Hold_Order'] ) ) {
				$emails['WC_Email_Customer_On_Hold_Order']->trigger( $order->get_id(), $order );
				$order->add_order_note( 'Påminnelse om plusgirofakturan skickad.' );
				$msg = array( 'success', 'Fakturan är skickad igen till ' . $order->get_billing_email() . '.' );
			}
		} elseif ( $order && $order->get_meta( '_owlm_stripe_invoice' ) ) {
			try {
				self::stripe( 'POST', 'invoices/' . $order->get_meta( '_owlm_stripe_invoice' ) . '/send' );
				$order->add_order_note( 'Påminnelse om fakturan skickad från Stripe.' );
				$msg = array( 'success', 'Fakturan är skickad igen till ' . $order->get_billing_email() . '.' );
			} catch ( Exception $e ) {
				$msg = array( 'error', $e->getMessage() );
			}
		}
		set_transient( 'owlm_admin_notice_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( $back );
		exit;
	}

	public static function remind_url( $order_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=owlm_invoice_remind&order=' . (int) $order_id ), 'owlm_invoice_remind_' . (int) $order_id );
	}
}
