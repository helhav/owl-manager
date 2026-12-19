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
		$statuses = array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-checkout-draft' ) );
		$out      = array();
		foreach ( wc_get_orders( array( 'limit' => -1, 'status' => $statuses, 'orderby' => 'date', 'order' => 'ASC' ) ) as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$mine  = 0.0;
			$all   = 0.0;
			$qty   = 0;
			$entry = 0;
			foreach ( $order->get_items() as $line ) {
				$t    = (float) $line->get_total();
				$all += $t;
				if ( (int) $line->get_meta( '_owlm_competition_id' ) === (int) $competition_id ) {
					$mine += $t;
					$qty  += (int) $line->get_quantity();
					$entry = (int) $line->get_meta( '_owlm_entry_id' );
				}
			}
			if ( ! $qty ) {
				continue;
			}
			$share = $all > 0 ? $mine / $all : 1.0;
			$paid  = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
			$club  = isset( $entries[ $entry ] ) ? $entries[ $entry ]->club : trim( $order->get_billing_company() . ' ' . $order->get_formatted_billing_full_name() );
			$out[] = array(
				'number'   => (string) $order->get_order_number(),
				'date'     => $paid ? $paid->date_i18n( 'Y-m-d' ) : '',
				'club'     => (string) $club,
				'entry'    => $entry,
				'qty'      => $qty,
				'amount'   => round( (float) $order->get_total() * $share, 2 ),
				'refunded' => round( (float) $order->get_total_refunded() * $share, 2 ),
				'fee'      => round( (float) $order->get_meta( '_wcpay_transaction_fee' ) * $share, 2 ),
				'method'   => (string) $order->get_payment_method_title(),
				'status'   => function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $order->get_status() ) : $order->get_status(),
			);
		}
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
		$rows[] = array( 'Betalsätt', 'Kort, Apple Pay och Google Pay via WooPayments (Stripe)' );
		$rows[] = array( 'Skapat', $today );
		$rows[] = array();
		$rows[] = array( 'Sammanställning', 'Belopp (kr)' );
		$rows[] = array( 'Intäkt anmälningsavgifter', round( $sum['amount'], 2 ) );
		$rows[] = array( 'Återbetalt', self::neg( $sum['refunded'] ) );
		$rows[] = array( 'Avgift betalväxel (Stripe)', self::neg( $sum['fee'] ) );
		$rows[] = array( 'Netto till bankkontot', round( $net, 2 ) );
		$rows[] = array( 'Antal betalda lyftarplatser', $sum['qty'] );
		$rows[] = array( 'Antal betalningar', count( $orders ) );
		$rows[] = array();
		$rows[] = array( 'Underskrift', '' );
		$bold   = array( 0, 9, 13 );

		$list   = array();
		$list[] = array( 'Datum', 'Order', 'Förening', 'Lyftare', 'Belopp', 'Återbetalt', 'Avgift', 'Netto', 'Betalsätt', 'Status' );
		foreach ( $orders as $o ) {
			$list[] = array( $o['date'], $o['number'], $o['club'], $o['qty'], $o['amount'], self::neg( $o['refunded'] ), self::neg( $o['fee'] ), round( $o['amount'] - $o['refunded'] - $o['fee'], 2 ), $o['method'], $o['status'] );
		}
		$list[] = array( 'Summa', '', '', $sum['qty'], round( $sum['amount'], 2 ), self::neg( $sum['refunded'] ), self::neg( $sum['fee'] ), round( $net, 2 ), '', '' );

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
			array( 'title' => 'Verifikat', 'rows' => $rows, 'bold' => $bold, 'widths' => array( 30, 50 ) ),
			array( 'title' => 'Betalningar', 'rows' => $list, 'bold' => array( 0, count( $list ) - 1 ), 'widths' => array( 12, 9, 28, 9, 10, 11, 9, 10, 30, 12 ) ),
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
		$entries = array();
		foreach ( OWLM_Registrations::entries_for_competition( $id ) as $e ) {
			$entries[ (int) $e->id ] = $e;
		}
		$counts = array();
		foreach ( OWLM_Registrations::lifters_for_competition( $id ) as $l ) {
			$counts[ (int) $l->entry_id ] = ( $counts[ (int) $l->entry_id ] ?? 0 ) + 1;
		}
		$org    = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$sheets = self::sheets( $c, self::orders( $id, $entries ), $entries, $counts, $org, wp_date( 'Y-m-d' ) );
		$tmp    = wp_tempnam( 'owlm' );
		OWLM_Xlsx::write_book( $tmp, $sheets );
		OWLM_Export::send( $tmp, sanitize_file_name( 'Verifikat-' . $c['title'] . '.xlsx' ), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
	}
}
