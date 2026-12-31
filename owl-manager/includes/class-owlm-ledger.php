<?php
/**
 * Verifikat för bokföringen: alla betalningar för en tävling, med avgift och netto,
 * och en avstämning per förening mellan anmälda lyftare och betalda platser.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Ledger {

	public static function init() {
		add_action( 'admin_post_owlm_export_ledger', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_owlm_mail_ledger', array( __CLASS__, 'mail' ) );
	}

	const RECIPIENTS = 'owlm_ledger_recipients';

	/** Sparade adresser att skicka verifikat till, t.ex. kassören. */
	public static function recipients() {
		return array_values( array_filter( array_map( 'sanitize_email', (array) get_option( self::RECIPIENTS, array() ) ) ) );
	}

	/** Litet formulär för att mejla verifikatet, visas under Anmälda. */
	public static function mail_form( array $c ) {
		$saved = self::recipients();
		echo '<details class="owlm-ledger-mail" style="display:inline-block;vertical-align:top"><summary class="button">Mejla verifikat</summary>';
		printf( '<form method="post" action="%s" style="margin-top:8px;padding:12px;background:#fff;border:1px solid #c3c4c7;border-radius:4px;max-width:520px">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'owlm_export_' . $c['id'] );
		printf( '<input type="hidden" name="action" value="owlm_mail_ledger"><input type="hidden" name="competition" value="%d">', (int) $c['id'] );
		if ( $saved ) {
			echo '<p style="margin-top:0"><strong>Skicka till</strong></p>';
			foreach ( $saved as $i => $mail ) {
				printf( '<label style="display:block;margin:4px 0"><input type="checkbox" name="to[]" value="%1$s"%2$s> %1$s</label>', esc_attr( $mail ), 0 === $i ? ' checked' : '' );
			}
			echo '<p class="description" style="margin:4px 0 8px">Ta bort en sparad adress genom att kryssa i den och välja Glöm markerade.</p>';
		}
		echo '<p><label>Annan adress<br><input type="email" name="new" class="regular-text" placeholder="namn@exempel.se"></label><br><label><input type="checkbox" name="save" value="1" checked> Spara adressen till nästa gång</label></p>';
		echo '<p style="margin-bottom:0"><button type="submit" class="button button-primary" name="do" value="send">Skicka verifikatet</button>';
		if ( $saved ) {
			echo ' <button type="submit" class="button-link" name="do" value="forget" style="margin-left:8px">Glöm markerade</button>';
		}
		echo '</p></form></details>';
	}

	public static function mail() {
		$id = absint( $_POST['competition'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		check_admin_referer( 'owlm_export_' . $id );
		$c     = OWLM_Competitions::get( $id );
		$back  = OWLM_Entries_Admin::url( $id, 'foreningar' );
		$saved = self::recipients();
		$picked = array_values( array_intersect( array_map( 'sanitize_email', (array) wp_unslash( $_POST['to'] ?? array() ) ), $saved ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$new    = sanitize_email( wp_unslash( $_POST['new'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$notice = static function ( $type, $msg ) {
			set_transient( 'owlm_admin_notice_' . get_current_user_id(), array( $type, $msg ), 60 );
		};
		if ( 'forget' === sanitize_key( $_POST['do'] ?? '' ) ) {
			update_option( self::RECIPIENTS, array_values( array_diff( $saved, $picked ) ), false );
			$notice( 'success', 'De markerade adresserna är borttagna.' );
			wp_safe_redirect( $back );
			exit;
		}
		if ( '' !== trim( (string) wp_unslash( $_POST['new'] ?? '' ) ) && ! is_email( $new ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$notice( 'error', 'Adressen ser inte ut som en e-postadress. Inget är skickat.' );
			wp_safe_redirect( $back );
			exit;
		}
		if ( $new && ! empty( $_POST['save'] ) && ! in_array( $new, $saved, true ) ) {
			$saved[] = $new;
			update_option( self::RECIPIENTS, $saved, false );
		}
		$to = array_values( array_unique( array_filter( array_merge( $picked, array( $new ) ) ) ) );
		if ( ! $c || ! $to ) {
			$notice( 'error', 'Välj eller skriv minst en e-postadress.' );
			wp_safe_redirect( $back );
			exit;
		}
		list( $path, $sheets, $orders ) = self::build( $c );
		$rows = $sheets[0]['rows'];
		$per  = array();
		foreach ( self::by_account( $orders ) as $name => $a ) {
			$per[] = sprintf( '%s: %s kr in, %s kr avgift, %s kr netto', $name, number_format_i18n( $a['amount'] - $a['refunded'], 2 ), number_format_i18n( $a['fee'], 2 ), number_format_i18n( $a['net'], 2 ) );
		}
		$body = sprintf(
			"Hej!\n\nHär kommer verifikatet för %s.\n\nIntäkt: %s kr\nAvgift till Stripe: %s kr\nNetto: %s kr\nBetalda lyftarplatser: %s\n\nPer konto:\n%s\n\nAlla betalningar och avstämningen per förening finns i bifogad Excel-fil.\n\nHälsningar\n%s",
			$c['title'],
			number_format_i18n( (float) $rows[10][1], 2 ),
			number_format_i18n( abs( (float) $rows[12][1] ), 2 ),
			number_format_i18n( (float) $rows[13][1], 2 ),
			(int) $rows[14][1],
			$per ? implode( "\n", $per ) : 'Inga betalningar',
			wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES )
		);
		$reply = sanitize_email( (string) get_option( 'admin_email' ) );
		$ok    = wp_mail( $to, 'Verifikat: ' . $c['title'], $body, $reply ? array( 'Reply-To: ' . $reply ) : array(), array( $path ) );
		wp_delete_file( $path );
		@rmdir( dirname( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		$notice( $ok ? 'success' : 'error', $ok ? 'Verifikatet är skickat till ' . implode( ', ', $to ) . '.' : 'Det gick inte att skicka verifikatet.' );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Skapar verifikatet som fil med ett läsbart namn.
	 *
	 * @return array array( sökväg, blad )
	 */
	public static function build( array $c ) {
		$id      = (int) $c['id'];
		$entries = array();
		foreach ( OWLM_Registrations::entries_for_competition( $id ) as $e ) {
			$entries[ (int) $e->id ] = $e;
		}
		$counts = array();
		foreach ( OWLM_Registrations::lifters_for_competition( $id ) as $l ) {
			$counts[ (int) $l->entry_id ] = ( $counts[ (int) $l->entry_id ] ?? 0 ) + 1;
		}
		$org    = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$orders = self::orders( $id, $entries );
		$sheets = self::sheets( $c, $orders, $entries, $counts, $org, wp_date( 'Y-m-d' ) );
		$dir    = trailingslashit( get_temp_dir() ) . 'owlm-' . wp_generate_password( 12, false );
		wp_mkdir_p( $dir );
		$path = $dir . '/' . sanitize_file_name( 'Verifikat-' . $c['title'] . '.xlsx' );
		OWLM_Xlsx::write_book( $path, $sheets );
		return array( $path, $sheets, $orders );
	}

	public static function url( $competition_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=owlm_export_ledger&competition=' . (int) $competition_id ), 'owlm_export_' . (int) $competition_id );
	}

	/**
	 * Betalda ordrar som gäller tävlingen. En order som också gäller andra tävlingar
	 * delas i proportion till radernas belopp.
	 *
	 * @return array[] array( number, date, club, qty, amount, refunded, fee, method, status )
	 */
	public static function orders( $competition_id, array $entries ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$statuses = array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-pending', 'wc-on-hold', 'wc-failed', 'wc-cancelled', 'wc-checkout-draft' ) );
		$out      = array();
		foreach ( wc_get_orders( array( 'limit' => 5000, 'status' => $statuses, 'orderby' => 'date', 'order' => 'ASC' ) ) as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$mine  = 0.0;
			$all   = 0.0;
			$qty   = 0;
			$any   = false;
			$entry = 0;
			// Platser som tagits bort efter återbetalning (se OWLM_WooCommerce::sync_slots).
			$removed = (array) $order->get_meta( '_owlm_slots_removed' );
			$full    = in_array( $order->get_status(), array( 'refunded', 'cancelled' ), true );
			foreach ( $order->get_items() as $line_id => $line ) {
				$t    = (float) $line->get_total();
				$all += $t;
				if ( (int) $line->get_meta( '_owlm_competition_id' ) === (int) $competition_id ) {
					$mine += $t;
					$sold  = (int) $line->get_quantity();
					$qty  += $full ? 0 : max( 0, $sold - (int) ( $removed[ $line_id ] ?? 0 ) );
					$any   = true;
					$entry = (int) $line->get_meta( '_owlm_entry_id' );
				}
			}
			if ( ! $any ) {
				continue;
			}
			$share    = $all > 0 ? $mine / $all : 1.0;
			$invoiced = (float) $order->get_total();
			$received = '' !== (string) $order->get_meta( '_owlm_pg_paid_amount' ) ? (float) $order->get_meta( '_owlm_pg_paid_amount' ) : $invoiced;
			$paid  = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
			$club  = isset( $entries[ $entry ] ) ? $entries[ $entry ]->club : trim( $order->get_billing_company() . ' ' . $order->get_formatted_billing_full_name() );
			$out[] = array(
				'number'   => (string) $order->get_order_number(),
				'date'     => $paid ? $paid->date_i18n( 'Y-m-d' ) : '',
				'club'     => (string) $club,
				'entry'    => $entry,
				'qty'      => $qty,
				'amount'   => round( $received * $share, 2 ),
				'invoiced' => round( $invoiced * $share, 2 ),
				'refunded' => round( (float) $order->get_total_refunded() * $share, 2 ),
				'fee'      => round( (float) ( $order->get_meta( '_wcpay_transaction_fee' ) ?: ( $order->get_meta( '_stripe_fee' ) ?: $order->get_meta( '_owlm_stripe_fee' ) ) ) * $share, 2 ),
				'method'   => self::method( $order->get_payment_method(), (string) $order->get_payment_method_title() ),
				'account'  => self::account( $order->get_payment_method() ),
				'status'   => function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $order->get_status() ) : $order->get_status(),
			);
		}
		return $out;
	}

	/** Vilket konto pengarna hamnar på, så att Erling kan stämma av varje konto för sig. */
	public static function account( $gateway ) {
		$gateway = (string) $gateway;
		if ( 'owlm_plusgiro' === $gateway ) {
			return 'Plusgiro (Nordea)';
		}
		if ( 0 === strpos( $gateway, 'woocommerce_payments' ) ) {
			return 'WooPayments (Stripe)';
		}
		if ( 0 === strpos( $gateway, 'stripe' ) || 0 === strpos( $gateway, 'owlm_invoice' ) || 0 === strpos( $gateway, 'owlm_swish' ) ) {
			return 'Stripe (förbundets konto)';
		}
		return '' === $gateway ? 'Okänt' : $gateway;
	}

	/** Betalsättet i klartext. */
	public static function method( $gateway, $title ) {
		$map = array(
			'owlm_plusgiro' => 'Faktura, plusgiro',
			'owlm_invoice'  => 'Faktura via Stripe',
			'owlm_swish'    => 'Swish via Stripe',
		);
		if ( isset( $map[ $gateway ] ) ) {
			return $map[ $gateway ];
		}
		return '' !== trim( (string) $title ) ? (string) $title : (string) $gateway;
	}

	/**
	 * Summor per konto.
	 *
	 * @return array konto => array( amount, refunded, fee, net, count )
	 */
	public static function by_account( array $orders ) {
		$out = array();
		foreach ( $orders as $o ) {
			$k = $o['account'] ?? 'Okänt';
			if ( ! isset( $out[ $k ] ) ) {
				$out[ $k ] = array( 'amount' => 0.0, 'refunded' => 0.0, 'fee' => 0.0, 'net' => 0.0, 'count' => 0 );
			}
			$out[ $k ]['amount']   += $o['amount'];
			$out[ $k ]['refunded'] += $o['refunded'];
			$out[ $k ]['fee']      += $o['fee'];
			$out[ $k ]['net']      += $o['amount'] - $o['refunded'] - $o['fee'];
			++$out[ $k ]['count'];
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Bladen i verifikatet. Publik och utan WordPress-anrop så att den kan testas.
	 *
	 * @param array    $c        Tävlingen.
	 * @param array[]  $orders   Från orders().
	 * @param object[] $entries  Anmälningar, med id => anmälan.
	 * @param int[]    $counts   Antal anmälda lyftare per anmälan.
	 * @param string   $org      Föreningens eller förbundets namn.
	 * @param string   $today    Datum då verifikatet skapas.
	 */
	public static function sheets( array $c, array $orders, array $entries, array $counts, $org, $today ) {
		$sum = array( 'qty' => 0, 'amount' => 0.0, 'refunded' => 0.0, 'fee' => 0.0 );
		foreach ( $orders as $o ) {
			$sum['qty']      += $o['qty'];
			$sum['amount']   += $o['amount'];
			$sum['refunded'] += $o['refunded'];
			$sum['fee']      += $o['fee'];
		}
		$net   = $sum['amount'] - $sum['refunded'] - $sum['fee'];
		$first = $orders ? $orders[0]['date'] : '';
		$last  = $orders ? $orders[ count( $orders ) - 1 ]['date'] : '';

		$rows   = array();
		$rows[] = array( 'Verifikat: anmälningsavgifter' );
		$rows[] = array( 'Organisation', $org );
		$rows[] = array( 'Tävling', $c['title'] );
		$rows[] = array( 'Tävlingsdatum', $c['date'] );
		$rows[] = array( 'Period', $first ? $first . ' – ' . $last : 'Inga betalningar' );
		$rows[] = array( 'Pris per lyftare', (float) $c['price'] );
		$accounts = self::by_account( $orders );
		$rows[]   = array( 'Konton', $accounts ? implode( ', ', array_keys( $accounts ) ) : 'Inga betalningar' );
		$rows[] = array( 'Skapat', $today );
		$rows[] = array();
		$rows[] = array( 'Sammanställning', 'Belopp (kr)' );
		$rows[] = array( 'Intäkt anmälningsavgifter (inbetalt)', round( $sum['amount'], 2 ) );
		$rows[] = array( 'Återbetalt', self::neg( $sum['refunded'] ) );
		$rows[] = array( 'Avgift betalväxel (Stripe)', self::neg( $sum['fee'] ) );
		$rows[] = array( 'Netto totalt', round( $net, 2 ) );
		$rows[] = array( 'Antal betalda lyftarplatser', $sum['qty'] );
		$rows[] = array( 'Antal betalningar', count( $orders ) );
		$rows[] = array();
		$bold   = array( 0, 9, 13 );
		$bold[] = count( $rows );
		$rows[] = array( 'Per konto', 'Intäkt', 'Återbetalt', 'Avgift', 'Netto', 'Betalningar' );
		foreach ( $accounts as $name => $a ) {
			$rows[] = array( $name, round( $a['amount'], 2 ), self::neg( $a['refunded'] ), self::neg( $a['fee'] ), round( $a['net'], 2 ), $a['count'] );
		}
		$diff = array_filter( $orders, static fn( $o ) => isset( $o['invoiced'] ) && abs( $o['invoiced'] - $o['amount'] ) >= 0.005 );
		if ( $diff ) {
			$rows[] = array();
			$rows[] = array( 'OBS', sprintf( '%d %s inte samma belopp som fakturan. Se kolumnen Fakturerat på bladet Betalningar.', count( $diff ), 1 === count( $diff ) ? 'betalning har' : 'betalningar har' ) );
		}
		$rows[] = array();
		$rows[] = array( 'Underskrift', '' );

		$list   = array();
		$list[] = array( 'Datum', 'Order', 'Förening', 'Lyftare', 'Inbetalt', 'Återbetalt', 'Avgift', 'Netto', 'Betalsätt', 'Status', 'Konto', 'Fakturerat' );
		$inv    = 0.0;
		foreach ( $orders as $o ) {
			$billed = (float) ( $o['invoiced'] ?? $o['amount'] );
			$inv   += $billed;
			$list[] = array( $o['date'], $o['number'], $o['club'], $o['qty'], $o['amount'], self::neg( $o['refunded'] ), self::neg( $o['fee'] ), round( $o['amount'] - $o['refunded'] - $o['fee'], 2 ), $o['method'], $o['status'], (string) ( $o['account'] ?? '' ), $billed );
		}
		$list[] = array( 'Summa', '', '', $sum['qty'], round( $sum['amount'], 2 ), self::neg( $sum['refunded'] ), self::neg( $sum['fee'] ), round( $net, 2 ), '', '', '', round( $inv, 2 ) );

		$paid_by_entry = array();
		foreach ( $orders as $o ) {
			$k                   = (int) $o['entry'];
			$paid_by_entry[ $k ] = ( $paid_by_entry[ $k ] ?? 0.0 ) + $o['amount'] - $o['refunded'];
		}
		$clubs   = array();
		$clubs[] = array( 'Förening', 'Kontaktperson', 'Anmälda lyftare', 'Betalda platser', 'Obetalda', 'Betalt (kr)', 'Tävlade' );
		$tot     = array( 0, 0, 0, 0.0 );
		foreach ( $entries as $e ) {
			$n       = (int) ( $counts[ (int) $e->id ] ?? 0 );
			$p       = (int) $e->paid_slots;
			$u       = max( 0, $n - $p );
			$kr      = round( $paid_by_entry[ (int) $e->id ] ?? 0.0, 2 );
			$clubs[] = array( $e->club, (string) $e->contact_name, $n, $p, $u, $kr, '' );
			$tot[0] += $n;
			$tot[1] += $p;
			$tot[2] += $u;
			$tot[3] += $kr;
		}
		// Betalningar vars anmälan har tagits bort, så att summan stämmer med betalningarna.
		$names = array();
		foreach ( $orders as $o ) {
			$names[ (int) $o['entry'] ] = $o['club'];
		}
		foreach ( $paid_by_entry as $eid => $kr ) {
			if ( ! isset( $entries[ $eid ] ) ) {
				$clubs[] = array( 'Borttagen anmälan: ' . ( $names[ $eid ] ?? '' ), '', 0, 0, 0, round( $kr, 2 ), '' );
				$tot[3] += round( $kr, 2 );
			}
		}
		$clubs[] = array( 'Summa', '', $tot[0], $tot[1], $tot[2], round( $tot[3], 2 ), '' );

		return array(
			array( 'title' => 'Verifikat', 'rows' => $rows, 'bold' => $bold, 'widths' => array( 36, 14, 12, 10, 12, 12 ) ),
			array( 'title' => 'Betalningar', 'rows' => $list, 'bold' => array( 0, count( $list ) - 1 ), 'widths' => array( 12, 9, 28, 9, 10, 11, 9, 10, 30, 12, 26, 11 ) ),
			array( 'title' => 'Per förening', 'rows' => $clubs, 'bold' => array( 0, count( $clubs ) - 1 ), 'widths' => array( 28, 24, 15, 15, 10, 12, 10 ) ),
		);
	}

	/** Ett avdrag som negativt tal, utan "-0". */
	private static function neg( $value ) {
		$value = round( (float) $value, 2 );
		return $value > 0 ? -$value : 0.0;
	}

	public static function download() {
		$id = absint( $_GET['competition'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		check_admin_referer( 'owlm_export_' . $id );
		$c = OWLM_Competitions::get( $id );
		if ( ! $c ) {
			wp_die( 'Tävlingen finns inte.', 404 );
		}
		list( $path ) = self::build( $c );
		OWLM_Export::send( $path, basename( $path ), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
	}
}
