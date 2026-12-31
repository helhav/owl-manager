<?php
/**
 * Faktura med betalning till förbundets plusgiro, och avprickning från bankens fil.
 *
 * Föreningen väljer Faktura i kassan och får en faktura med plusgironummer och ett
 * fakturanummer (ANM-839) att skriva som meddelande. Ordern väntar tills pengarna
 * har kommit. Arrangören laddar ner kontohändelserna från Nordea som CSV och laddar
 * upp filen här. Sajten letar upp fakturanumret och beloppet och visar vad som
 * stämmer. Säkra träffar prickas av direkt, resten godkänner arrangören.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Plusgiro {

	const GATEWAY = 'owlm_plusgiro';
	const PREFIX  = 'ANM';
	const DONE    = 'owlm_pg_done';
	const SLUG    = 'owlm-plusgiro';
	const REMIND  = 'owlm_pg_reminder';
	const CRON    = 'owlm_pg_reminder_run';

	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register_block' ) );
		add_action( 'woocommerce_thankyou_' . self::GATEWAY, array( __CLASS__, 'thankyou' ), 4 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email_note' ), 10, 3 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_print' ), 4 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_owlm_pg_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_owlm_pg_approve', array( __CLASS__, 'handle_approve' ) );
		add_action( 'admin_post_owlm_pg_manual', array( __CLASS__, 'handle_manual' ) );
		add_action( 'admin_post_owlm_pg_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( self::CRON, array( __CLASS__, 'run_reminder' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function register_gateway( $gateways ) {
		if ( class_exists( 'WC_Payment_Gateway' ) ) {
			require_once __DIR__ . '/class-owlm-plusgiro-gateway.php';
			$gateways[] = 'OWLM_Plusgiro_Gateway';
		}
		return $gateways;
	}

	public static function register_block( $registry ) {
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			require_once __DIR__ . '/class-owlm-plusgiro-block.php';
			$registry->register( new OWLM_Plusgiro_Block() );
		}
	}

	public static function settings() {
		$s = get_option( 'woocommerce_' . self::GATEWAY . '_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	public static function enabled() {
		$s = self::settings();
		return 'yes' === ( $s['enabled'] ?? 'no' ) && '' !== trim( (string) ( $s['account'] ?? '' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Fakturanummer och filen från banken                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Fakturanumret som föreningen skriver som meddelande, t.ex. ANM-839.
	 * Prefixet skiljer sajtens fakturor från kassörens egna nummerserie.
	 */
	public static function reference( $order_number ) {
		return self::PREFIX . '-' . preg_replace( '/\D/', '', (string) $order_number );
	}

	/**
	 * Letar upp sajtens fakturanummer i ett meddelande, även med text runt om
	 * ("Faktura anm 839", "ANM839", "ANM - 839").
	 *
	 * @return string ordernumret, eller tom sträng
	 */
	public static function find_reference( $text ) {
		return preg_match( '/(?<![A-Za-zÅÄÖåäö])' . self::PREFIX . '\s*[-–:.]?\s*(\d{1,10})(?!\d)/iu', (string) $text, $m ) ? ltrim( $m[1], '0' ) : '';
	}

	/** Alla fakturanummer i ett meddelande, i ordning och utan dubbletter. */
	public static function find_references( $text, $strict = false ) {
		preg_match_all( '/(?<![A-Za-zÅÄÖåäö])' . self::PREFIX . '\s*[-–:.]?\s*(\d{1,10})(?!\d)/iu', (string) $text, $m );
		$refs = array_values( array_unique( array_map( static fn( $n ) => ltrim( $n, '0' ), $m[1] ) ) );
		// "ANM-12 och 13", "ANM-12, 13": tal direkt efter ett fakturanummer räknas också.
		if ( ! $strict && $refs && preg_match( '/' . self::PREFIX . '\s*[-–:.]?\s*\d{1,10}((?:\s*(?:,|och|&|\+|\/)\s*\d{1,10})+)/iu', (string) $text, $more ) ) {
			preg_match_all( '/\d{1,10}/', $more[1], $n );
			$refs = array_values( array_unique( array_merge( $refs, array_map( static fn( $x ) => ltrim( $x, '0' ), $n[0] ) ) ) );
		}
		return $refs;
	}

	/**
	 * Fördelar en inbetalning på flera fakturor: varje faktura får sitt belopp i tur
	 * och ordning, den sista får det som blir kvar.
	 *
	 * @param float   $amount Inbetalt.
	 * @param float[] $totals ordernummer => fakturabelopp.
	 * @return float[] ordernummer => fördelat belopp
	 */
	public static function allocate( $amount, array $totals ) {
		$out  = array();
		$left = round( (float) $amount, 2 );
		$keys = array_keys( $totals );
		foreach ( $keys as $i => $k ) {
			$share     = count( $keys ) - 1 === $i ? $left : min( (float) $totals[ $k ], max( 0.0, $left ) );
			$out[ $k ] = round( $share, 2 );
			$left      = round( $left - $share, 2 );
		}
		return $out;
	}

	/** Alla fristående tal i ett meddelande, för förslag när prefixet saknas. */
	public static function numbers_in( $text ) {
		preg_match_all( '/(?<!\d)(\d{1,10})(?!\d)/', (string) $text, $m );
		return array_values( array_unique( array_map( static fn( $n ) => ltrim( $n, '0' ), $m[1] ) ) );
	}

	/** "1 600,00", "1600.5", "-45,00" blir ett tal. */
	public static function parse_amount( $s ) {
		$s = str_replace( array( ' ', "\xC2\xA0", "\xE2\x80\xAF", 'kr', 'SEK' ), '', trim( (string) $s ) );
		if ( false !== strpos( $s, ',' ) ) {
			$s = str_replace( array( '.', ',' ), array( '', '.' ), $s );
		}
		return is_numeric( $s ) ? round( (float) $s, 2 ) : null;
	}

	/** 2025/12/29, 2025-12-29 eller 29.12.2025 blir 2025-12-29. */
	public static function parse_date( $s ) {
		$s = trim( (string) $s );
		if ( preg_match( '#^(\d{4})[/.-](\d{1,2})[/.-](\d{1,2})#', $s, $m ) ) {
			return sprintf( '%04d-%02d-%02d', $m[1], $m[2], $m[3] );
		}
		if ( preg_match( '#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})#', $s, $m ) ) {
			return sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] );
		}
		return '';
	}

	/**
	 * Läser kontohändelserna som Nordea Business exporterar (CSV med semikolon).
	 * Kolumnerna hittas på namn, så ordningen spelar ingen roll.
	 *
	 * @return array[] array( key, date, amount, payer, message )
	 * @throws Exception om filen inte ser ut som en kontolista.
	 */
	public static function parse_csv( $raw ) {
		$raw = (string) $raw;
		if ( 0 === strpos( $raw, "\xEF\xBB\xBF" ) ) {
			$raw = substr( $raw, 3 );
		}
		if ( ! preg_match( '//u', $raw ) ) {
			$raw = mb_convert_encoding( $raw, 'UTF-8', 'Windows-1252' );
		}
		$lines = preg_split( '/\r\n|\r|\n/', $raw );
		$head  = array_shift( $lines );
		$sep   = substr_count( (string) $head, ';' ) >= substr_count( (string) $head, ',' ) ? ';' : ',';
		$cols  = array();
		foreach ( str_getcsv( (string) $head, $sep, '"', '' ) as $i => $name ) {
			$cols[ mb_strtolower( trim( $name ) ) ] = $i;
		}
		foreach ( array( 'datum', 'belopp' ) as $need ) {
			if ( ! isset( $cols[ $need ] ) ) {
				throw new Exception( 'Filen saknar kolumnen "' . ucfirst( $need ) . '". Ladda ner kontohändelserna som CSV från Nordea Business.' );
			}
		}
		$get  = static function ( array $row, $name ) use ( $cols ) {
			return isset( $cols[ $name ], $row[ $cols[ $name ] ] ) ? trim( (string) $row[ $cols[ $name ] ] ) : '';
		};
		$rows = array();
		$seen = array();
		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$r      = str_getcsv( $line, $sep, '"', '' );
			$date   = self::parse_date( $get( $r, 'datum' ) );
			$amount = self::parse_amount( $get( $r, 'belopp' ) );
			if ( '' === $date || null === $amount ) {
				continue;
			}
			$payer   = $get( $r, 'ytterligare detaljer' );
			$payer   = '' !== $payer ? $payer : $get( $r, 'namn' );
			$message = $get( $r, 'meddelande' );
			// Samma händelse ska få samma nyckel i nästa fil, så att inget räknas två gånger.
			// Två helt lika händelser samma dag skiljs åt med ett löpnummer.
			$base          = $date . '|' . number_format( $amount, 2, '.', '' ) . '|' . mb_strtolower( $payer ) . '|' . mb_strtolower( $message );
			$seen[ $base ] = ( $seen[ $base ] ?? 0 ) + 1;
			$rows[]        = array(
				'key'     => substr( sha1( $base . '|' . $seen[ $base ] ), 0, 20 ),
				'date'    => $date,
				'amount'  => $amount,
				'payer'   => $payer,
				'message' => $message,
			);
		}
		return $rows;
	}

	/**
	 * Avgör vad som ska hända med varje rad. Ren funktion, så att den går att testa.
	 *
	 * @param array[] $rows   från parse_csv
	 * @param array   $orders ordernummer => array( id, total, paid )  (plusgirofakturor)
	 * @param array   $done   radnyckel => order-id (0 = markerad som hanterad utan order)
	 * @return array[] raderna med state, order, select och note
	 *   state: match | amount | guess | paid | unknown | none | done | removed | out
	 */
	public static function classify( array $rows, array $orders, array $done ) {
		$out = array();
		foreach ( $rows as $r ) {
			$r['order']  = '';
			$r['select'] = false;
			$r['note']   = '';
			if ( isset( $done[ $r['key'] ] ) && ! $done[ $r['key'] ] ) {
				$r['state'] = 'removed';
				$r['note']  = 'Borttagen från listan';
			} elseif ( isset( $done[ $r['key'] ] ) ) {
				$r['state'] = 'done';
				$r['note']  = 'Markerad som betald via filen';
			} elseif ( $r['amount'] <= 0 ) {
				$r['state'] = 'out';
				$r['note']  = 'Utbetalning';
			} else {
				// Nummer med ANM framför räknas alltid. Tal efter ett ANM-nummer ("ANM-12 och 13")
				// räknas bara om fakturan finns, så att "ANM-27, 2 lyftare" inte blir två fakturor.
				$strict = self::find_references( $r['message'], true );
				$refs   = array_values( array_unique( array_merge( $strict, array_filter( self::find_references( $r['message'] ), static fn( $x ) => isset( $orders[ $x ] ) ) ) ) );
				$ref    = $refs ? $refs[0] : '';
				// Stämmer beloppet med första fakturan räcker den.
				if ( count( $refs ) > 1 && isset( $orders[ $ref ] ) && ! $orders[ $ref ]['paid'] && abs( $orders[ $ref ]['total'] - $r['amount'] ) < 0.005 ) {
					$refs = array( $ref );
				}
				if ( count( $refs ) > 1 ) {
					$r['order']  = $ref;
					$r['orders'] = $refs;
					$sum         = 0.0;
					$problem     = '';
					foreach ( $refs as $x ) {
						if ( ! isset( $orders[ $x ] ) ) {
							$problem = 'Fakturan ' . self::reference( $x ) . ' finns inte';
						} elseif ( $orders[ $x ]['paid'] ) {
							$problem = 'Fakturan ' . self::reference( $x ) . ' är redan betald eller makulerad';
						} else {
							$sum += $orders[ $x ]['total'];
						}
					}
					$list   = implode( ', ', array_map( array( __CLASS__, 'reference' ), $refs ) );
					$closed = array_filter( $refs, static fn( $x ) => isset( $orders[ $x ] ) && $orders[ $x ]['paid'] );
					$void   = array_filter( $refs, static fn( $x ) => isset( $orders[ $x ] ) && ! empty( $orders[ $x ]['void'] ) );
					if ( count( $closed ) === count( $refs ) ) {
						// Alla fakturorna är redan betalda eller makulerade: pengarna ska tillbaka.
						$r['state'] = count( $void ) === count( $refs ) ? 'void' : 'paid';
						$r['note']  = sprintf( '%s är redan %s. Betala tillbaka %s kr till betalaren.', $list, 'void' === $r['state'] ? 'makulerade' : 'betalda, dubbel betalning', self::kr( $r['amount'] ) );
					} elseif ( '' === $problem && abs( $sum - $r['amount'] ) < 0.005 ) {
						$r['state']  = 'multi';
						$r['select'] = true;
						$r['note']   = 'Betalar ' . count( $refs ) . ' fakturor: ' . $list;
					} else {
						$r['state'] = 'amount';
						$r['note']  = 'Gäller ' . $list . '. ' . ( '' !== $problem ? $problem . '.' : sprintf( 'Fakturorna är på %s kr tillsammans.', self::kr( $sum ) ) );
					}
				} elseif ( '' !== $ref ) {
					$r['order'] = $ref;
					if ( ! isset( $orders[ $ref ] ) ) {
						$r['state'] = 'unknown';
						$r['note']  = 'Fakturan ' . self::reference( $ref ) . ' finns inte';
					} elseif ( ! empty( $orders[ $ref ]['void'] ) ) {
						$r['state'] = 'void';
						$r['note']  = sprintf( 'Fakturan är makulerad. Betala tillbaka %s kr till betalaren.', self::kr( $r['amount'] ) );
					} elseif ( $orders[ $ref ]['paid'] ) {
						$r['state'] = 'paid';
						$r['note']  = sprintf( 'Fakturan är redan betald. Dubbel betalning, betala tillbaka %s kr.', self::kr( $r['amount'] ) );
					} elseif ( abs( $orders[ $ref ]['total'] - $r['amount'] ) < 0.005 ) {
						$r['state']  = 'match';
						$r['select'] = true;
						$r['note']   = 'Stämmer';
					} else {
						$r['state'] = 'amount';
						$r['note']  = sprintf( 'Fakturan är på %s kr', self::kr( $orders[ $ref ]['total'] ) );
						if ( $r['amount'] > $orders[ $ref ]['total'] ) {
							$r['note'] .= sprintf( '. %s kr för mycket, ska betalas tillbaka.', self::kr( $r['amount'] - $orders[ $ref ]['total'] ) );
						}
					}
				} else {
					$r['state'] = 'none';
					$r['note']  = 'Inget fakturanummer';
					foreach ( self::numbers_in( $r['message'] ) as $n ) {
						if ( isset( $orders[ $n ] ) && ! $orders[ $n ]['paid'] && abs( $orders[ $n ]['total'] - $r['amount'] ) < 0.005 ) {
							$r['state'] = 'guess';
							$r['order'] = $n;
							$r['note']  = 'Rätt belopp, men ' . self::PREFIX . ' saknas. Kontrollera betalaren.';
							break;
						}
					}
				}
			}
			$out[] = $r;
		}
		return $out;
	}

	/**
	 * Föreslår vilken obetald faktura en inbetalning utan rätt nummer gäller:
	 * samma belopp, och helst en förening vars namn liknar betalarens.
	 *
	 * @param array $cands ordernummer => array( total, name, paid )
	 * @return string ordernummer eller tom sträng
	 */
	public static function suggest( $payer, $amount, array $cands ) {
		$norm  = static fn( $t ) => preg_replace( '/[^a-z0-9åäö]+/u', ' ', mb_strtolower( (string) $t ) );
		$words = static fn( $t ) => array_filter( explode( ' ', $norm( $t ) ), static fn( $w ) => mb_strlen( $w ) > 2 && ! in_array( $w, array( 'och', 'the', 'tyngdlyftningsklubb', 'tyngdlyftningsklubben', 'atletklubb', 'idrottsförening', 'förening' ), true ) );
		$best  = '';
		$score = -1;
		foreach ( $cands as $n => $c ) {
			if ( ! empty( $c['paid'] ) || abs( (float) $c['total'] - (float) $amount ) >= 0.005 ) {
				continue;
			}
			$common = count( array_intersect( $words( $payer ), $words( $c['name'] ?? '' ) ) );
			similar_text( $norm( $payer ), $norm( $c['name'] ?? '' ), $pct );
			$sc = $common * 100 + $pct;
			if ( $sc > $score ) {
				$score = $sc;
				$best  = (string) $n;
			}
		}
		return $best;
	}

	/**
	 * Som suggest(), men hittar också två fakturor från samma förening som
	 * tillsammans blir det inbetalda beloppet.
	 *
	 * @return string[] ordernummer
	 */
	public static function suggest_set( $payer, $amount, array $cands ) {
		$one = self::suggest( $payer, $amount, $cands );
		if ( '' !== $one ) {
			return array( $one );
		}
		$open  = array_filter( $cands, static fn( $c ) => empty( $c['paid'] ) );
		$keys  = array_keys( $open );
		$best  = array();
		$score = -1;
		foreach ( $keys as $i => $a ) {
			foreach ( array_slice( $keys, $i + 1 ) as $b ) {
				if ( abs( $open[ $a ]['total'] + $open[ $b ]['total'] - (float) $amount ) >= 0.005 || mb_strtolower( (string) ( $open[ $a ]['name'] ?? '' ) ) !== mb_strtolower( (string) ( $open[ $b ]['name'] ?? '' ) ) ) {
					continue;
				}
				similar_text( mb_strtolower( (string) $payer ), mb_strtolower( (string) $open[ $a ]['name'] ), $pct );
				if ( $pct > $score ) {
					$score = $pct;
					$best  = array( (string) $a, (string) $b );
				}
			}
		}
		return $best;
	}

	public static function kr( $n ) {
		return number_format( (float) $n, ( floor( $n ) == $n ? 0 : 2 ), ',', ' ' ); // phpcs:ignore Universal.Operators.StrictComparisons
	}

	/* ------------------------------------------------------------------ */
	/* Ordrar                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Plusgirofakturor per ordernummer, för matchningen.
	 *
	 * @return array ordernummer => array( id, total, paid )
	 */
	public static function invoice_orders() {
		$out = array();
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $out;
		}
		foreach ( wc_get_orders( array( 'limit' => 2000, 'payment_method' => self::GATEWAY, 'status' => array_keys( wc_get_order_statuses() ) ) ) as $o ) {
			if ( ! $o instanceof WC_Order || ! $o->get_meta( '_owlm_pg_ref' ) ) {
				continue;
			}
			$n         = preg_replace( '/\D/', '', (string) $o->get_order_number() );
			$out[ $n ] = array(
				'id'    => $o->get_id(),
				'total' => (float) $o->get_total(),
				'paid'  => $o->is_paid() || in_array( $o->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ),
				'void'  => in_array( $o->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ),
			);
		}
		return $out;
	}

	/**
	 * Svenska bankfria dagar under ett år (utöver lördag och söndag).
	 *
	 * @return string[] Y-m-d
	 */
	public static function bank_holidays( $year ) {
		$y = (int) $year;
		// Påskdagen (gregoriansk beräkning).
		$a     = $y % 19;
		$b     = intdiv( $y, 100 );
		$c     = $y % 100;
		$h     = ( 19 * $a + $b - intdiv( $b, 4 ) - intdiv( 8 * $b + 13, 25 ) + 15 ) % 30;
		$l     = ( 32 + 2 * ( $b % 4 ) + 2 * intdiv( $c, 4 ) - $h - ( $c % 4 ) ) % 7;
		$m     = intdiv( $a + 11 * $h + 22 * $l, 451 );
		$month = intdiv( $h + $l - 7 * $m + 114, 31 );
		$day   = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;
		$easter = gmmktime( 12, 0, 0, $month, $day, $y );
		$rel    = static fn( $d ) => gmdate( 'Y-m-d', $easter + $d * DAY_IN_SECONDS );
		$midsummer = '';
		for ( $d = 19; $d <= 25; $d++ ) {
			if ( 5 === (int) gmdate( 'N', gmmktime( 12, 0, 0, 6, $d, $y ) ) ) {
				$midsummer = sprintf( '%04d-06-%02d', $y, $d );
			}
		}
		return array(
			"$y-01-01", "$y-01-06", $rel( -2 ), $rel( 1 ), "$y-05-01", $rel( 39 ), "$y-06-06",
			$midsummer, "$y-12-24", "$y-12-25", "$y-12-26", "$y-12-31",
		);
	}

	/** Första bankdagen efter $today (Y-m-d). */
	public static function next_bank_day( $today ) {
		$t = strtotime( $today . ' 12:00:00 UTC' );
		for ( $i = 1; $i < 15; $i++ ) {
			$d = gmdate( 'Y-m-d', $t + $i * DAY_IN_SECONDS );
			if ( (int) gmdate( 'N', $t + $i * DAY_IN_SECONDS ) < 6 && ! in_array( $d, self::bank_holidays( (int) substr( $d, 0, 4 ) ), true ) ) {
				return $d;
			}
		}
		return gmdate( 'Y-m-d', $t + DAY_IN_SECONDS );
	}

	/** Sätter fakturanummer och förfallodag på en ny order. Fakturan ska betalas nästa bankdag. */
	public static function prepare( $order ) {
		$order->update_meta_data( '_owlm_pg_ref', self::reference( $order->get_order_number() ) );
		$order->update_meta_data( '_owlm_invoice_due', self::next_bank_day( wp_date( 'Y-m-d' ) ) );
		$order->save();
	}

	public static function invoice_url( $order ) {
		return add_query_arg(
			array(
				'owlm_faktura' => $order->get_id(),
				'key'          => $order->get_order_key(),
			),
			home_url( '/' )
		);
	}

	/* ------------------------------------------------------------------ */
	/* Fakturan                                                            */
	/* ------------------------------------------------------------------ */

	/** Utskriftsvänlig faktura på ?owlm_faktura=ID&key=orderkey. */
	public static function maybe_print() {
		if ( empty( $_GET['owlm_faktura'] ) || ! function_exists( 'wc_get_order' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$order = wc_get_order( absint( $_GET['owlm_faktura'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key   = sanitize_text_field( wp_unslash( $_GET['key'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ok    = $order && self::GATEWAY === $order->get_payment_method()
			&& ( hash_equals( $order->get_order_key(), $key ) || current_user_can( OWLM_Export::capability() ) );
		if ( ! $ok ) {
			wp_die( 'Fakturan hittades inte.', 'Faktura', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::invoice_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function invoice_html( $order ) {
		$s       = self::settings();
		$payee   = trim( (string) ( $s['payee'] ?? '' ) ) ?: get_bloginfo( 'name' );
		$account = trim( (string) ( $s['account'] ?? '' ) );
		$orgnr   = trim( (string) ( $s['orgnr'] ?? '' ) );
		$ref     = (string) $order->get_meta( '_owlm_pg_ref' );
		$due     = (string) $order->get_meta( '_owlm_invoice_due' );
		$created = $order->get_date_created() ? $order->get_date_created()->date_i18n( 'Y-m-d' ) : '';
		$logo    = '';
		$logo_id = (int) get_theme_mod( 'custom_logo' );
		if ( $logo_id ) {
			$logo = (string) wp_get_attachment_image_url( $logo_id, 'medium' );
		}
		if ( ! $logo ) {
			$logo = (string) get_site_icon_url( 192 );
		}
		$rows = '';
		foreach ( $order->get_items() as $line ) {
			$rows .= sprintf(
				'<tr><td>%s</td><td class="n">%d</td><td class="n">%s kr</td></tr>',
				esc_html( $line->get_name() ),
				(int) $line->get_quantity(),
				esc_html( self::kr( (float) $line->get_total() ) )
			);
		}
		foreach ( $order->get_fees() as $fee ) {
			$rows .= sprintf( '<tr><td>%s</td><td></td><td class="n">%s kr</td></tr>', esc_html( $fee->get_name() ), esc_html( self::kr( (float) $fee->get_total() ) ) );
		}
		$paid  = $order->is_paid();
		$club  = OWLM_Invoice::customer_name( $order );
		$who   = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$email = (string) $order->get_billing_email();
		$admin = (string) get_option( 'admin_email' );

		ob_start();
		?>
<!DOCTYPE html>
<html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Faktura <?php echo esc_html( $ref ); ?> – <?php echo esc_html( $payee ); ?></title>
<style>
body{font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;color:#1d2327;background:#f3f4f6;margin:0;padding:24px}
.sheet{max-width:760px;margin:0 auto;background:#fff;padding:40px;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
.top{display:flex;justify-content:space-between;align-items:flex-start;gap:24px;margin-bottom:32px}
.top img{max-height:84px;max-width:200px}
h1{font-size:28px;margin:0 0 4px}
.meta{display:grid;grid-template-columns:auto auto;gap:2px 16px;font-size:14px}
.meta b{font-weight:600}
.parties{display:flex;gap:48px;margin-bottom:28px;font-size:14px}
.parties h2{font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:#646970;margin:0 0 4px}
table{width:100%;border-collapse:collapse;margin-bottom:24px}
th,td{text-align:left;padding:10px 8px;border-bottom:1px solid #e5e7eb}
th{font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:#646970}
.n{text-align:right;white-space:nowrap}
tfoot td{font-weight:700;font-size:17px;border-bottom:none}
.pay{background:#f0f6fc;border-radius:8px;padding:20px 24px;display:grid;grid-template-columns:auto 1fr;gap:6px 24px;font-size:15px}
.pay .big{font-size:20px;font-weight:700}
.paid{background:#edfaef;color:#00631c;padding:12px 16px;border-radius:8px;margin-bottom:24px;font-weight:600}
.foot{margin-top:28px;font-size:13px;color:#646970}
.print{display:block;margin:16px auto 0;max-width:760px;text-align:right}
.print button{font:inherit;padding:8px 16px;border-radius:6px;border:1px solid #2271b1;background:#2271b1;color:#fff;cursor:pointer}
@media (max-width:600px){.sheet{padding:20px}.top,.parties{flex-direction:column;gap:16px}}
@media print{body{background:#fff;padding:0}.sheet{box-shadow:none;padding:0}.print{display:none}}
</style></head><body>
<div class="sheet">
	<div class="top">
		<div><?php if ( $logo ) : ?><img src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $payee ); ?>"><?php else : ?><strong><?php echo esc_html( $payee ); ?></strong><?php endif; ?></div>
		<div>
			<h1>Faktura</h1>
			<div class="meta">
				<span>Fakturanummer</span><b><?php echo esc_html( $ref ); ?></b>
				<span>Fakturadatum</span><b><?php echo esc_html( $created ); ?></b>
				<span>Förfallodag</span><b><?php echo esc_html( $due ); ?></b>
				<span>Order</span><b><?php echo esc_html( $order->get_order_number() ); ?></b>
			</div>
		</div>
	</div>
	<?php if ( $paid ) : ?><div class="paid">Betald. Tack!</div><?php endif; ?>
	<div class="parties">
		<div><h2>Från</h2><?php echo esc_html( $payee ); ?><?php echo $orgnr ? '<br>Org.nr ' . esc_html( $orgnr ) : ''; ?><br><?php echo esc_html( $admin ); ?></div>
		<div><h2>Till</h2><?php echo esc_html( $club ); ?><?php echo $who && $who !== $club ? '<br>' . esc_html( $who ) : ''; ?><br><?php echo esc_html( $email ); ?></div>
	</div>
	<table>
		<thead><tr><th>Beskrivning</th><th class="n">Antal</th><th class="n">Belopp</th></tr></thead>
		<tbody><?php echo $rows; // phpcs:ignore WordPress.Security.EscapeOutput ?></tbody>
		<tfoot><tr><td colspan="2">Att betala</td><td class="n"><?php echo esc_html( self::kr( (float) $order->get_total() ) ); ?> kr</td></tr></tfoot>
	</table>
	<div class="pay">
		<span>Plusgiro</span><span class="big"><?php echo esc_html( $account ); ?></span>
		<span>Meddelande</span><span class="big"><?php echo esc_html( $ref ); ?></span>
		<span>Belopp</span><span><?php echo esc_html( self::kr( (float) $order->get_total() ) ); ?> kr</span>
		<span>Senast</span><span><?php echo esc_html( $due ); ?></span>
	</div>
	<p class="foot">Skriv <strong><?php echo esc_html( $ref ); ?></strong> som meddelande när ni betalar, så registreras betalningen på rätt anmälan.</p>
</div>
<div class="print"><button type="button" onclick="window.print()">Skriv ut eller spara som PDF</button></div>
</body></html>
		<?php
		return (string) ob_get_clean();
	}

	/* ------------------------------------------------------------------ */
	/* Tack-sidan och mejlet                                               */
	/* ------------------------------------------------------------------ */

	private static function pay_text( $order, $html ) {
		$s       = self::settings();
		$account = trim( (string) ( $s['account'] ?? '' ) );
		$ref     = (string) $order->get_meta( '_owlm_pg_ref' );
		$due     = (string) $order->get_meta( '_owlm_invoice_due' );
		$sum     = self::kr( (float) $order->get_total() );
		if ( ! $html ) {
			return "Betala {$sum} kr till plusgiro {$account} senast {$due}. Skriv {$ref} som meddelande.\nFakturan: " . self::invoice_url( $order ) . "\n\n";
		}
		return sprintf(
			'<p>Betala <strong>%s kr</strong> till plusgiro <strong>%s</strong> senast %s. Skriv <strong>%s</strong> som meddelande, så registreras betalningen på rätt anmälan.</p><p><a href="%s">Visa fakturan</a></p>',
			esc_html( $sum ),
			esc_html( $account ),
			esc_html( $due ),
			esc_html( $ref ),
			esc_url( self::invoice_url( $order ) )
		);
	}

	public static function thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() ) {
			return;
		}
		$s       = self::settings();
		$account = trim( (string) ( $s['account'] ?? '' ) );
		echo '<section class="owlm-invoice-thanks">';
		printf(
			'<p><strong>Fakturan är skickad till %s.</strong> Anmälan räknas som betald när pengarna har kommit in på plusgirot.</p>',
			esc_html( $order->get_billing_email() )
		);
		printf(
			'<p>Plusgiro <strong>%s</strong>, meddelande <strong>%s</strong>, %s kr, senast %s.</p>',
			esc_html( $account ),
			esc_html( (string) $order->get_meta( '_owlm_pg_ref' ) ),
			esc_html( self::kr( (float) $order->get_total() ) ),
			esc_html( (string) $order->get_meta( '_owlm_invoice_due' ) )
		);
		printf( '<p><a class="button" href="%s" target="_blank" rel="noopener">Visa fakturan</a></p>', esc_url( self::invoice_url( $order ) ) );
		echo '</section>';
	}

	public static function email_note( $order, $sent_to_admin, $plain_text ) {
		if ( ! $order instanceof WC_Order || self::GATEWAY !== $order->get_payment_method() || $order->is_paid() || ! $order->get_meta( '_owlm_pg_ref' ) ) {
			return;
		}
		echo self::pay_text( $order, ! $plain_text ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/* ------------------------------------------------------------------ */
	/* Adminsidan: ladda upp filen och godkänn                             */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE, 'Plusgiro', 'Plusgiro', OWLM_Export::capability(), self::SLUG, array( __CLASS__, 'page' ) );
	}

	private static function rows_key() {
		return 'owlm_pg_rows_' . get_current_user_id();
	}

	private static function done() {
		$d = get_option( self::DONE, array() );
		return is_array( $d ) ? $d : array();
	}

	private static function back( $type, $message ) {
		set_transient( 'owlm_admin_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=' . self::SLUG ) );
		exit;
	}

	public static function handle_upload() {
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		check_admin_referer( 'owlm_pg_upload' );
		$file = $_FILES['owlm_pg_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $file || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::back( 'error', 'Välj filen med kontohändelser från Nordea.' );
		}
		if ( $file['size'] > 5 * MB_IN_BYTES ) {
			self::back( 'error', 'Filen är för stor.' );
		}
		try {
			$rows = self::parse_csv( (string) file_get_contents( $file['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		} catch ( Exception $e ) {
			self::back( 'error', $e->getMessage() );
		}
		if ( ! $rows ) {
			self::back( 'error', 'Hittade inga kontohändelser i filen.' );
		}
		set_transient( self::rows_key(), $rows, DAY_IN_SECONDS );
		$dates = array_column( $rows, 'date' );
		$auto  = self::auto_settle( $rows );
		$left  = count( array_filter( self::classify( $rows, self::invoice_orders(), self::done() ), static fn( $r ) => in_array( $r['state'], array( 'amount', 'guess', 'unknown', 'none', 'paid', 'void' ), true ) ) );
		$back  = count( array_filter( self::classify( $rows, self::invoice_orders(), self::done() ), static fn( $r ) => in_array( $r['state'], array( 'paid', 'void' ), true ) ) );
		self::back(
			'success',
			sprintf(
				'Filen är inläst: %d händelser från %s till %s. %s %s',
				count( $rows ),
				min( $dates ),
				max( $dates ),
				0 === $auto ? 'Inga fakturor kunde prickas av automatiskt.' : ( 1 === $auto ? 'En faktura stämde och är markerad som betald.' : $auto . ' fakturor stämde och är markerade som betalda.' ),
				( $left ? ( 1 === $left ? 'En rad behöver granskas.' : $left . ' rader behöver granskas.' ) : 'Inget mer att granska.' ) . ( $back ? ( 1 === $back ? ' OBS: en betalning ska betalas tillbaka.' : sprintf( ' OBS: %d betalningar ska betalas tillbaka.', $back ) ) : '' )
			)
		);
	}

	/** Markerar ordern som betald med uppgifterna från bankfilen. */
	private static function settle( $order, array $r, $how, $share = null, $others = '' ) {
		$paid = null === $share ? $r['amount'] : (float) $share;
		$note = sprintf( 'Betald till plusgiro %s, %s kr från %s, meddelande "%s". %s av %s.', $r['date'], self::kr( $r['amount'] ), $r['payer'], $r['message'], $how, wp_get_current_user()->display_name );
		if ( '' !== $others ) {
			$note .= sprintf( ' Inbetalningen gäller också %s, %s kr räknas på den här fakturan.', $others, self::kr( $paid ) );
		}
		if ( abs( (float) $order->get_total() - $paid ) >= 0.005 ) {
			$note .= sprintf( ' OBS: fakturan är på %s kr.', self::kr( (float) $order->get_total() ) );
		}
		$order->update_meta_data( '_owlm_pg_paid_amount', $paid );
		$order->set_date_paid( strtotime( $r['date'] . ' 12:00:00 ' . wp_timezone_string() ) );
		$order->add_order_note( $note );
		$order->payment_complete( 'PG ' . $r['date'] . ' ' . substr( $r['key'], 0, 6 ) );
	}

	/**
	 * Prickar av en inbetalning mot en eller flera fakturor.
	 *
	 * @param string[] $nums Ordernummer.
	 * @return int[] order-id för de fakturor som blev betalda
	 */
	private static function settle_set( array $r, array $nums, array &$orders, $how ) {
		$totals = array();
		foreach ( $nums as $n ) {
			if ( ! empty( $orders[ $n ] ) && ! $orders[ $n ]['paid'] ) {
				$totals[ $n ] = $orders[ $n ]['total'];
			}
		}
		$ids   = array();
		$split = self::allocate( $r['amount'], $totals );
		foreach ( $split as $n => $share ) {
			$order = wc_get_order( $orders[ $n ]['id'] );
			if ( ! $order || $order->is_paid() ) {
				continue;
			}
			$others = count( $split ) > 1 ? implode( ', ', array_map( array( __CLASS__, 'reference' ), array_diff( array_keys( $split ), array( $n ) ) ) ) : '';
			self::settle( $order, $r, $how, count( $split ) > 1 ? $share : null, $others );
			$orders[ $n ]['paid'] = true;
			$ids[]                = $order->get_id();
		}
		return $ids;
	}

	/**
	 * Säkra träffar, där både fakturanummer och belopp stämmer, prickas av direkt
	 * när filen läses in (Helena 2026-12-23). Resten väntar på granskning.
	 *
	 * @return int antal avprickade
	 */
	private static function auto_settle( array $rows ) {
		$done   = self::done();
		$orders = self::invoice_orders();
		$count  = 0;
		foreach ( self::classify( $rows, $orders, $done ) as $r ) {
			if ( ! in_array( $r['state'], array( 'match', 'multi' ), true ) ) {
				continue;
			}
			$ids = self::settle_set( $r, $r['orders'] ?? array( $r['order'] ), $orders, 'Avprickad automatiskt vid inläsning (nummer och belopp stämmer), inläst' );
			if ( $ids ) {
				$done[ $r['key'] ] = $ids[0];
				$count            += count( $ids );
			}
		}
		update_option( self::DONE, $done, false );
		return $count;
	}

	public static function handle_approve() {
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		check_admin_referer( 'owlm_pg_approve' );
		$rows   = get_transient( self::rows_key() );
		$keys   = array_map( 'sanitize_key', (array) wp_unslash( $_POST['rows'] ?? array() ) );
		$links  = array();
		foreach ( (array) wp_unslash( $_POST['link'] ?? array() ) as $k => $v ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$links[ sanitize_key( $k ) ] = array_values( array_filter( array_map( static fn( $x ) => preg_replace( '/\D/', '', (string) $x ), (array) $v ) ) );
		}
		$ignore  = ! empty( $_POST['ignore'] );
		$restore = ! empty( $_POST['restore'] );
		if ( ! empty( $_POST['clear'] ) ) {
			delete_transient( self::rows_key() );
			self::back( 'success', 'Listan är tömd. Det du har godkänt och tagit bort är sparat.' );
		}
		if ( ! is_array( $rows ) || ! $keys ) {
			self::back( 'error', 'Kryssa i minst en rad.' );
		}
		$done   = self::done();
		$orders = self::invoice_orders();
		$count  = 0;
		foreach ( self::classify( $rows, $orders, $done ) as $r ) {
			if ( ! in_array( $r['key'], $keys, true ) ) {
				continue;
			}
			if ( $restore ) {
				if ( 'removed' === $r['state'] ) {
					unset( $done[ $r['key'] ] );
					++$count;
				}
				continue;
			}
			if ( in_array( $r['state'], array( 'done', 'removed', 'out' ), true ) ) {
				continue;
			}
			if ( $ignore ) {
				$done[ $r['key'] ] = 0;
				++$count;
				continue;
			}
			$picks = $links[ $r['key'] ] ?? array();
			$auto  = $r['orders'] ?? ( '' !== $r['order'] ? array( $r['order'] ) : array() );
			$hand  = $picks && $picks !== $auto;
			if ( $hand ) {
				$nums = $picks;
			} elseif ( in_array( $r['state'], array( 'match', 'amount', 'guess', 'multi' ), true ) ) {
				$nums = $auto;
			} else {
				continue;
			}
			$ids = self::settle_set( $r, $nums, $orders, $hand ? 'Kopplad till fakturan för hand' : 'Godkänd' );
			if ( ! $ids ) {
				continue;
			}
			$done[ $r['key'] ] = $ids[0];
			$count            += count( $ids );
		}
		update_option( self::DONE, $done, false );
		if ( $restore ) {
			self::back( 'success', 1 === $count ? 'En rad är tillbaka i listan.' : sprintf( '%d rader är tillbaka i listan.', $count ) );
		}
		if ( $ignore ) {
			self::back( 'success', 1 === $count ? 'En rad är borttagen. Den visas inte igen, inte heller i nästa fil.' : sprintf( '%d rader är borttagna. De visas inte igen, inte heller i nästa fil.', $count ) );
		}
		self::back( 'success', 1 === $count ? 'En faktura markerad som betald.' : sprintf( '%d fakturor markerade som betalda.', $count ) );
	}

	/** Rullgardin för att koppla en rad till en annan obetald faktura. */
	private static function link_select( array $r, array $cands ) {
		if ( ! in_array( $r['state'], array( 'amount', 'guess', 'none', 'unknown', 'paid', 'void' ), true ) || ! $cands ) {
			return '';
		}
		if ( 'guess' === $r['state'] ) {
			$suggest = array( $r['order'] );
		} elseif ( in_array( $r['state'], array( 'none', 'unknown', 'paid', 'void' ), true ) ) {
			$suggest = self::suggest_set( $r['payer'], $r['amount'], $cands );
		} else {
			$suggest = array();
		}
		$opts = '';
		foreach ( $cands as $n => $c ) {
			$is    = in_array( (string) $n, $suggest, true );
			$opts .= sprintf(
				'<option value="%s"%s>%s, %s, %s kr%s</option>',
				esc_attr( $n ),
				$is ? ' selected' : '',
				esc_html( self::reference( $n ) ),
				esc_html( $c['name'] ),
				esc_html( self::kr( $c['total'] ) ),
				$is ? ' (förslag)' : ''
			);
		}
		$hint = 'amount' === $r['state'] ? 'Inget valt = ' . implode( ', ', array_map( array( __CLASS__, 'reference' ), $r['orders'] ?? array( $r['order'] ) ) ) . '. ' : '';
		return sprintf( '<br><select multiple name="link[%s][]" size="%d" style="max-width:22em;margin-top:4px" aria-label="Koppla till fakturor">%s</select><br><small>%sVälj en eller flera fakturor (Ctrl eller Cmd för flera).</small>', esc_attr( $r['key'] ), min( 4, max( 2, count( $cands ) ) ), $opts, esc_html( $hint ) );
	}

	public static function page() {
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			return;
		}
		$rows   = get_transient( self::rows_key() );
		$orders = self::invoice_orders();
		$labels = array(
			'match'   => array( 'Stämmer', '#00a32a' ),
			'multi'   => array( 'Flera fakturor', '#00a32a' ),
			'amount'  => array( 'Fel belopp', '#dba617' ),
			'guess'   => array( 'Förslag', '#dba617' ),
			'paid'    => array( 'Betald två gånger', '#d63638' ),
			'void'    => array( 'Makulerad faktura', '#d63638' ),
			'unknown' => array( 'Okänt nummer', '#d63638' ),
			'none'    => array( 'Ingen faktura', '#646970' ),
			'done'    => array( 'Betald', '#00a32a' ),
			'removed' => array( 'Borttagen', '#646970' ),
			'out'     => array( 'Utbetalning', '#646970' ),
		);
		echo '<div class="wrap"><h1>Plusgiro</h1>';
		if ( ! self::enabled() ) {
			printf( '<div class="notice notice-warning"><p>Betalsättet är inte påslaget. Fyll i plusgironumret och aktivera det under <a href="%s">WooCommerce › Betalningar › Faktura (plusgiro)</a>.</p></div>', esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . self::GATEWAY ) ) );
		}
		echo '<p>Ladda ner kontohändelserna från Nordea Business som CSV-fil och ladda upp den här. Sajten letar efter fakturanumret (' . esc_html( self::reference( 123 ) ) . ') och beloppet. Rader där både fakturanummer och belopp stämmer prickas av direkt. Resten granskar du och godkänner själv. Samma fil eller överlappande perioder kan laddas upp igen, det som redan är hanterat räknas inte två gånger.</p>';
		printf( '<form method="post" enctype="multipart/form-data" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'owlm_pg_upload' );
		echo '<input type="hidden" name="action" value="owlm_pg_upload"><input type="file" name="owlm_pg_file" accept=".csv,text/csv" required> ';
		submit_button( 'Läs in filen', 'primary', 'submit', false );
		echo '</form>';

		if ( is_array( $rows ) && $rows ) {
			$list = self::classify( $rows, $orders, self::done() );
			$all    = ! empty( $_GET['alla'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$hidden = array( 'done', 'removed', 'out' );
			$in     = $all ? $list : array_filter( $list, static fn( $r ) => ! in_array( $r['state'], $hidden, true ) );
			$nhide  = count( $list ) - count( $in );
			usort( $in, static fn( $a, $b ) => array_search( $a['state'], array_keys( $labels ), true ) <=> array_search( $b['state'], array_keys( $labels ), true ) ?: strcmp( $b['date'], $a['date'] ) );
			$base = admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=' . self::SLUG );
			echo '<h2>Inbetalningar i filen</h2>';
			if ( $all ) {
				printf( '<p><a href="%s">Dölj betalda, borttagna och utbetalningar</a></p>', esc_url( $base ) );
			} elseif ( $nhide ) {
				printf( '<p>%d rader är dolda (betalda, borttagna och utbetalningar). <a href="%s">Visa alla</a></p>', (int) $nhide, esc_url( add_query_arg( 'alla', 1, $base ) ) );
			}
			printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
			wp_nonce_field( 'owlm_pg_approve' );
			echo '<input type="hidden" name="action" value="owlm_pg_approve">';
			echo '<table class="widefat striped"><thead><tr><td class="check-column"></td><th>Datum</th><th>Belopp</th><th>Betalare</th><th>Meddelande</th><th>Faktura</th><th>Läge</th></tr></thead><tbody>';
			$cands = array();
			foreach ( $orders as $n => $o ) {
				if ( ! $o['paid'] && function_exists( 'wc_get_order' ) ) {
					$wo          = wc_get_order( $o['id'] );
					$cands[ $n ] = array( 'total' => $o['total'], 'paid' => false, 'name' => $wo ? OWLM_Invoice::customer_name( $wo ) : '' );
				}
			}
			foreach ( $in as $r ) {
				$can  = ! in_array( $r['state'], array( 'done', 'out' ), true );
				$link = '';
				if ( '' !== $r['order'] && isset( $orders[ $r['order'] ] ) && function_exists( 'wc_get_order' ) ) {
					$o    = wc_get_order( $orders[ $r['order'] ]['id'] );
					$link = $o ? sprintf( '<a href="%s">%s</a><br><small>%s</small>', esc_url( $o->get_edit_order_url() ), esc_html( self::reference( $r['order'] ) ), esc_html( OWLM_Invoice::customer_name( $o ) ) ) : '';
				}
				printf(
					'<tr><th class="check-column">%s</th><td>%s</td><td style="text-align:right;white-space:nowrap">%s kr</td><td>%s</td><td>%s</td><td>%s</td><td><span style="color:%s;font-weight:600">%s</span><br><small>%s</small></td></tr>',
					$can ? '<input type="checkbox" name="rows[]" value="' . esc_attr( $r['key'] ) . '"' . checked( $r['select'], true, false ) . '>' : '',
					esc_html( $r['date'] ),
					esc_html( self::kr( $r['amount'] ) ),
					esc_html( $r['payer'] ),
					esc_html( $r['message'] ),
					( $link ? $link : esc_html( '' !== $r['order'] ? self::reference( $r['order'] ) : '' ) ) . self::link_select( $r, $cands ), // phpcs:ignore WordPress.Security.EscapeOutput
					esc_attr( $labels[ $r['state'] ][1] ),
					esc_html( $labels[ $r['state'] ][0] ),
					esc_html( $r['note'] )
				);
			}
			echo '</tbody></table><p>';
			submit_button( 'Markera ikryssade som betalda', 'primary', 'submit', false );
			echo ' ';
			submit_button( 'Ta bort ikryssade från listan', 'secondary', 'ignore', false );
			if ( $all ) {
				echo ' ';
				submit_button( 'Ta tillbaka ikryssade', 'secondary', 'restore', false );
			}
			echo ' ';
			submit_button( 'Töm listan', 'link', 'clear', false, array( 'onclick' => "return confirm('Tömma listan? Det du har godkänt och tagit bort är sparat.')" ) );
			echo '</p><p class="description">Har föreningen skrivit fel eller inget fakturanummer väljer du rätt faktura i rullgardinen och kryssar i raden. Ett förslag med samma belopp och liknande föreningsnamn är förvalt, men aldrig förkryssat. Rader som inte gäller anmälningar, till exempel bidrag, tar du bort. De visas inte igen, inte heller när du laddar upp en ny fil. Ångra under Visa alla.</p><p class="description"><strong>Betald två gånger</strong> och <strong>Makulerad faktura</strong> är pengar som ska tillbaka till betalaren. Gör återbetalningen i banken och ta sedan bort raden från listan.</p></form>';
		}

		$open = array();
		foreach ( $orders as $n => $o ) {
			if ( ! $o['paid'] && function_exists( 'wc_get_order' ) ) {
				$open[ $n ] = wc_get_order( $o['id'] );
			}
		}
		echo '<h2>Obetalda plusgirofakturor</h2>';
		$today = wp_date( 'Y-m-d' );
		if ( ! array_filter( $open ) ) {
			echo '<p>Inga.</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>Faktura</th><th>Förening</th><th>Belopp</th><th>Förfaller</th><th></th><th>Betald utan fil</th></tr></thead><tbody>';
			foreach ( $open as $n => $o ) {
				if ( ! $o ) {
					continue;
				}
				$due = (string) $o->get_meta( '_owlm_invoice_due' );
				printf(
					'<tr><td><a href="%s">%s</a></td><td>%s</td><td>%s kr</td><td%s>%s</td><td><a href="%s" target="_blank">Visa fakturan</a></td><td>%s</td></tr>',
					esc_url( $o->get_edit_order_url() ),
					esc_html( self::reference( $n ) ),
					esc_html( OWLM_Invoice::customer_name( $o ) ),
					esc_html( self::kr( (float) $o->get_total() ) ),
					$due && $due < $today ? ' style="color:#d63638;font-weight:600"' : '',
					esc_html( $due . ( $due && $due < $today ? ' (förfallen)' : '' ) ),
					esc_url( self::invoice_url( $o ) ),
					self::manual_form( $o ) // phpcs:ignore WordPress.Security.EscapeOutput
				);
			}
			echo '</tbody></table>';
		}
		self::paid_history();
		self::reminder_form();
		echo '</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Markera betald för hand                                             */
	/* ------------------------------------------------------------------ */

	private static function manual_form( $order ) {
		return sprintf(
			'<form method="post" action="%s" style="display:flex;gap:4px;align-items:center;flex-wrap:wrap">%s<input type="hidden" name="action" value="owlm_pg_manual"><input type="hidden" name="order" value="%d"><input type="date" name="date" value="%s" max="%s" required style="width:9em"><input type="text" name="amount" value="%s" size="6" inputmode="decimal" aria-label="Inbetalt belopp"> kr <button type="submit" class="button button-small" onclick="return confirm(\'Markera %s som betald?\')">Markera betald</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'owlm_pg_manual_' . $order->get_id(), '_wpnonce', true, false ),
			(int) $order->get_id(),
			esc_attr( wp_date( 'Y-m-d' ) ),
			esc_attr( wp_date( 'Y-m-d' ) ),
			esc_attr( str_replace( '.', ',', (string) (float) $order->get_total() ) ),
			esc_attr( (string) $order->get_meta( '_owlm_pg_ref' ) )
		);
	}

	public static function handle_manual() {
		$id = absint( $_POST['order'] ?? 0 );
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		check_admin_referer( 'owlm_pg_manual_' . $id );
		$order  = wc_get_order( $id );
		$date   = self::parse_date( sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) ) );
		$amount = self::parse_amount( sanitize_text_field( wp_unslash( $_POST['amount'] ?? '' ) ) );
		if ( ! $order || self::GATEWAY !== $order->get_payment_method() || $order->is_paid() ) {
			self::back( 'error', 'Fakturan hittades inte eller är redan betald.' );
		}
		if ( '' === $date || null === $amount || $amount <= 0 ) {
			self::back( 'error', 'Fyll i datum och belopp.' );
		}
		$note = sprintf( 'Betald till plusgiro %s, %s kr. Markerad som betald för hand av %s.', $date, self::kr( $amount ), wp_get_current_user()->display_name );
		if ( abs( $amount - (float) $order->get_total() ) >= 0.005 ) {
			$note .= sprintf( ' OBS: fakturan är på %s kr.', self::kr( (float) $order->get_total() ) );
		}
		$order->update_meta_data( '_owlm_pg_paid_amount', $amount );
		$order->update_meta_data( '_owlm_pg_manual', 1 );
		$order->set_date_paid( strtotime( $date . ' 12:00:00 ' . wp_timezone_string() ) );
		$order->add_order_note( $note );
		$order->payment_complete( 'PG ' . $date . ' manuell' );
		self::back( 'success', 'Fakturan ' . $order->get_meta( '_owlm_pg_ref' ) . ' är markerad som betald.' );
	}

	/* ------------------------------------------------------------------ */
	/* Påminnelse om att läsa in filen från Nordea                         */
	/* ------------------------------------------------------------------ */

	public static function reminder_settings() {
		$s = get_option( self::REMIND, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'to'   => (string) ( $s['to'] ?? '' ),
			'freq' => in_array( $s['freq'] ?? '', array( 'daily', 'weekly' ), true ) ? $s['freq'] : 'daily',
			'last' => (string) ( $s['last'] ?? '' ),
		);
	}

	/**
	 * Ska påminnelsen gå i dag? Bara bankdagar, och vid veckovis bara första bankdagen i veckan.
	 * Ren funktion, för testerna.
	 */
	public static function reminder_due( $today, $freq, $last, $overdue_count ) {
		if ( $overdue_count < 1 || $last === $today ) {
			return false;
		}
		$t = strtotime( $today . ' 12:00:00 UTC' );
		if ( (int) gmdate( 'N', $t ) > 5 || in_array( $today, self::bank_holidays( (int) substr( $today, 0, 4 ) ), true ) ) {
			return false;
		}
		if ( 'weekly' === $freq ) {
			// Första bankdagen i veckan: ingen tidigare bankdag samma vecka.
			for ( $i = 1; $i < (int) gmdate( 'N', $t ); $i++ ) {
				$d = gmdate( 'Y-m-d', $t - $i * DAY_IN_SECONDS );
				if ( ! in_array( $d, self::bank_holidays( (int) substr( $d, 0, 4 ) ), true ) ) {
					return false;
				}
			}
		}
		return true;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			$first = strtotime( wp_date( 'Y-m-d' ) . ' 07:30:00 ' . wp_timezone_string() );
			wp_schedule_event( $first < time() ? $first + DAY_IN_SECONDS : $first, 'daily', self::CRON );
		}
	}

	/** Obetalda plusgirofakturor som WC_Order. */
	private static function open_orders() {
		$out = array();
		foreach ( self::invoice_orders() as $o ) {
			if ( ! $o['paid'] ) {
				$order = wc_get_order( $o['id'] );
				if ( $order ) {
					$out[] = $order;
				}
			}
		}
		return $out;
	}

	public static function run_reminder() {
		$s = self::reminder_settings();
		$to = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $s['to'] ) ) ) );
		if ( ! $to || ! self::enabled() ) {
			return;
		}
		$open    = self::open_orders();
		$today   = wp_date( 'Y-m-d' );
		$overdue = count( array_filter( $open, static fn( $o ) => (string) $o->get_meta( '_owlm_invoice_due' ) < $today && '' !== (string) $o->get_meta( '_owlm_invoice_due' ) ) );
		if ( ! self::reminder_due( $today, $s['freq'], $s['last'], $overdue ) ) {
			return;
		}
		$sum   = 0.0;
		$late  = 0;
		$lines = array();
		foreach ( $open as $o ) {
			$due   = (string) $o->get_meta( '_owlm_invoice_due' );
			$sum  += (float) $o->get_total();
			$late += ( $due && $due < $today ) ? 1 : 0;
			$lines[] = sprintf( '- %s, %s, %s kr, förfaller %s%s', $o->get_meta( '_owlm_pg_ref' ), OWLM_Invoice::customer_name( $o ), self::kr( (float) $o->get_total() ), $due, $due && $due < $today ? ' (förfallen)' : '' );
		}
		$page = admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=' . self::SLUG );
		$body = sprintf( "Hej!\n\nDet finns %d obetalda plusgirofakturor på %s kr%s.\n\n%s\n\nSå prickar du av dem:\n1. Logga in i Nordea Business och ladda ner kontohändelserna för plusgirot som CSV: https://corporate.nordea.se/\n2. Läs in filen här: %s\n3. Kontrollera och godkänn.\n\nHar en förening betalat på annat sätt kan du markera fakturan som betald för hand på samma sida.\n", count( $open ), self::kr( $sum ), $late ? sprintf( ', varav %d %s', $late, 1 === $late ? 'har förfallit' : 'har förfallit' ) : '', implode( "\n", $lines ), $page );
		wp_mail( $to, 1 === $late ? 'Påminnelse: en plusgirofaktura har förfallit' : sprintf( 'Påminnelse: %d plusgirofakturor har förfallit', $late ), $body );
		$s['last'] = $today;
		update_option( self::REMIND, $s, false );
	}

	public static function handle_settings() {
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		check_admin_referer( 'owlm_pg_settings' );
		$s    = self::reminder_settings();
		$raw  = array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) ) ) );
		$good = array_filter( array_map( 'sanitize_email', $raw ) );
		$s['to']   = implode( ', ', $good );
		$s['freq'] = 'weekly' === ( $_POST['freq'] ?? '' ) ? 'weekly' : 'daily';
		update_option( self::REMIND, $s, false );
		self::back( 'success', $good ? 'Påminnelsen är sparad och går till ' . $s['to'] . '.' : 'Påminnelsen är avstängd.' );
	}

	private static function reminder_form() {
		$s = self::reminder_settings();
		echo '<h2>Påminnelse om att läsa in filen</h2>';
		echo '<p>Ett mejl klockan halv åtta på bankdagar när någon plusgirofaktura har förfallit utan att vara avprickad. Mejlet listar alla obetalda fakturor och länkar hit. Inget förfallet, inget mejl.</p>';
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'owlm_pg_settings' );
		echo '<input type="hidden" name="action" value="owlm_pg_settings"><table class="form-table"><tr><th><label for="owlm-pg-to">Skicka till</label></th><td>';
		printf( '<input type="text" id="owlm-pg-to" name="to" value="%s" class="regular-text" placeholder="namn@exempel.se"><p class="description">Flera adresser skiljs med komma. Tomt = ingen påminnelse.</p></td></tr>', esc_attr( $s['to'] ) );
		echo '<tr><th>Hur ofta</th><td>';
		printf( '<label><input type="radio" name="freq" value="daily"%s> Varje bankdag</label><br>', checked( 'daily', $s['freq'], false ) );
		printf( '<label><input type="radio" name="freq" value="weekly"%s> En gång i veckan (första bankdagen)</label>', checked( 'weekly', $s['freq'], false ) );
		echo '</td></tr></table>';
		submit_button( 'Spara påminnelsen', 'secondary', 'submit', false );
		if ( $s['last'] ) {
			printf( ' <span class="description">Senast skickad %s.</span>', esc_html( $s['last'] ) );
		}
		echo '</form>';
	}

	/** Betalda plusgirofakturor, senast betalda först. */
	private static function paid_history() {
		echo '<h2>Betalda plusgirofakturor</h2>';
		$paid = array();
		foreach ( self::invoice_orders() as $o ) {
			if ( ! $o['paid'] ) {
				continue;
			}
			$order = wc_get_order( $o['id'] );
			if ( $order && $order->is_paid() || ( $order && 'refunded' === $order->get_status() ) ) {
				$paid[] = $order;
			}
		}
		if ( ! $paid ) {
			echo '<p>Inga än.</p>';
			return;
		}
		usort( $paid, static fn( $a, $b ) => ( $b->get_date_paid() ? $b->get_date_paid()->getTimestamp() : 0 ) <=> ( $a->get_date_paid() ? $a->get_date_paid()->getTimestamp() : 0 ) );
		$sum = 0.0;
		echo '<table class="widefat striped"><thead><tr><th>Betald</th><th>Faktura</th><th>Förening</th><th style="text-align:right">Fakturerat</th><th style="text-align:right">Inbetalt</th><th>Status</th><th></th></tr></thead><tbody>';
		foreach ( $paid as $order ) {
			$got  = $order->get_meta( '_owlm_pg_paid_amount' );
			$got  = '' === $got ? (float) $order->get_total() : (float) $got;
			$sum += $got;
			$diff = abs( $got - (float) $order->get_total() ) >= 0.005;
			printf(
				'<tr><td>%s</td><td><a href="%s">%s</a></td><td>%s</td><td style="text-align:right">%s kr</td><td style="text-align:right%s">%s kr</td><td>%s</td><td><a href="%s" target="_blank">Visa fakturan</a></td></tr>',
				esc_html( $order->get_date_paid() ? $order->get_date_paid()->date_i18n( 'Y-m-d' ) : '' ),
				esc_url( $order->get_edit_order_url() ),
				esc_html( (string) $order->get_meta( '_owlm_pg_ref' ) ),
				esc_html( OWLM_Invoice::customer_name( $order ) ),
				esc_html( self::kr( (float) $order->get_total() ) ),
				$diff ? ';color:#b32d2e;font-weight:600' : '',
				esc_html( self::kr( $got ) ),
				esc_html( wc_get_order_status_name( $order->get_status() ) ),
				esc_url( self::invoice_url( $order ) )
			);
		}
		printf( '</tbody><tfoot><tr><th colspan="4">Totalt %s</th><th style="text-align:right">%s kr</th><th colspan="2"></th></tr></tfoot></table>', esc_html( 1 === count( $paid ) ? '1 faktura' : count( $paid ) . ' fakturor' ), esc_html( self::kr( $sum ) ) );
	}
}
