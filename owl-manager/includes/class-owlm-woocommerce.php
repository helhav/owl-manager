<?php
/**
 * Betalning via WooCommerce. Kortbetalning sköts av den betalmetod som är aktiv i
 * WooCommerce, t.ex. WooPayments (Stripe).
 *
 * En dold, virtuell produkt "Tävlingsanmälan" läggs i varukorgen med antal = antal platser.
 * Priset hämtas alltid från tävlingen på servern. När ordern är betald får anmälan sina platser.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_WooCommerce {

	const OPTION_PRODUCT = 'owlm_product_id';

	public static function init() {
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'set_prices' ), 20 );
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'judge_discount' ) );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'item_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( __CLASS__, 'fixed_quantity' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'line_item_meta' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'order_meta' ) );
		// Blockkassan (Store API) kör inte woocommerce_checkout_create_order.
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'order_meta' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'apply_order' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'apply_order' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'thankyou_link' ), 5 );
		add_filter( 'woocommerce_order_item_needs_processing', array( __CLASS__, 'no_processing' ), 10, 3 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'sync_slots' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'sync_slots' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'sync_slots' ) );
		add_action( 'owlm_entry_deleted', array( __CLASS__, 'entry_deleted' ) );
	}

	/**
	 * Hur många platser en orderrad ska tappa efter återbetalning.
	 * Hel återbetalning eller makulering tar alla, annars räknas återbetalade
	 * antal eller återbetalt belopp om till hela platser.
	 */
	public static function slots_to_remove( $qty, $full, $qty_refunded, $amount_refunded, $unit_price ) {
		$qty = (int) $qty;
		if ( $full ) {
			return $qty;
		}
		$by_amount = $unit_price > 0 ? (int) floor( (float) $amount_refunded / (float) $unit_price + 0.001 ) : 0;
		return min( $qty, max( abs( (int) $qty_refunded ), $by_amount ) );
	}

	/**
	 * Tar bort betalda platser från anmälan när en betald order återbetalas eller makuleras.
	 * Kommer ihåg vad som redan är borttaget, så att den tål att köras flera gånger.
	 */
	public static function sync_slots( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_meta( '_owlm_applied' ) ) {
			return;
		}
		$removed = (array) $order->get_meta( '_owlm_slots_removed' );
		$full    = in_array( $order->get_status(), array( 'refunded', 'cancelled' ), true );
		// Återbetalt antal och belopp per orderrad. Hämtas här i stället för med
		// get_qty_refunded_for_item(), som bygger på en sökning med limit -1.
		$r_qty = array();
		$r_sum = array();
		foreach ( wc_get_orders( array( 'type' => 'shop_order_refund', 'parent' => $order->get_id(), 'limit' => 500 ) ) as $refund ) {
			foreach ( $refund->get_items() as $ri ) {
				$orig           = (int) $ri->get_meta( '_refunded_item_id' );
				$r_qty[ $orig ] = ( $r_qty[ $orig ] ?? 0 ) + abs( (int) $ri->get_quantity() );
				$r_sum[ $orig ] = ( $r_sum[ $orig ] ?? 0 ) + abs( (float) $ri->get_total() );
			}
		}
		$notes   = array();
		foreach ( $order->get_items() as $line_id => $line ) {
			$entry_id = (int) $line->get_meta( '_owlm_entry_id' );
			if ( ! $entry_id ) {
				continue;
			}
			$qty  = (int) $line->get_quantity();
			$unit = $qty > 0 ? (float) $line->get_subtotal() / $qty : 0.0;
			$want = self::slots_to_remove( $qty, $full, $r_qty[ $line_id ] ?? 0, $r_sum[ $line_id ] ?? 0, $unit );
			$have = (int) ( $removed[ $line_id ] ?? 0 );
			if ( $want === $have ) {
				continue;
			}
			OWLM_Registrations::add_paid_slots( $entry_id, $have - $want );
			$removed[ $line_id ] = $want;
			$n                   = abs( $want - $have );
			$notes[]             = sprintf( '%d %s %s', $n, 1 === $n ? 'betald plats' : 'betalda platser', $want > $have ? ( 1 === $n ? 'borttagen' : 'borttagna' ) . ' från anmälan efter återbetalning' : 'tillbaka på anmälan' );
		}
		if ( $full && ! $order->get_meta( '_owlm_discounts_returned' ) ) {
			foreach ( (array) $order->get_meta( '_owlm_judge_discounts' ) as $entry_id => $n ) {
				if ( (int) $n > 0 ) {
					OWLM_Registrations::add_judge_discounts_used( (int) $entry_id, -(int) $n );
					$notes[] = sprintf( '%d domarrabatt%s tillbaka', (int) $n, 1 === (int) $n ? '' : 'er' );
				}
			}
			$order->update_meta_data( '_owlm_discounts_returned', 1 );
			$order->save();
		}
		if ( $notes ) {
			$order->update_meta_data( '_owlm_slots_removed', $removed );
			$order->add_order_note( 'Owl Manager: ' . implode( ', ', $notes ) . '.' );
			$order->save();
		}
	}

	/**
	 * När en anmälan tas bort makuleras obetalda ordrar och fakturor för den,
	 * så att de inte ligger kvar som obetalda och utlöser påminnelser.
	 */
	public static function entry_deleted( $entry ) {
		if ( ! self::active() || ! $entry ) {
			return;
		}
		foreach ( wc_get_orders( array( 'limit' => 2000, 'status' => array( 'pending', 'on-hold' ) ) ) as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$mine   = false;
			$others = false;
			foreach ( $order->get_items() as $line ) {
				$eid = (int) $line->get_meta( '_owlm_entry_id' );
				if ( $eid === (int) $entry->id ) {
					$mine = true;
				} elseif ( $eid && OWLM_Registrations::get_entry_by_id( $eid ) ) {
					$others = true;
				}
			}
			if ( ! $mine ) {
				continue;
			}
			if ( $others ) {
				$order->add_order_note( sprintf( 'Owl Manager: anmälan från %s är borttagen. Ordern gäller också andra anmälningar och är inte makulerad.', $entry->club ) );
				continue;
			}
			$order->update_status( 'cancelled', sprintf( 'Owl Manager: anmälan från %s är borttagen, så den obetalda ordern är makulerad.', $entry->club ) );
		}
	}

	public static function active() {
		return class_exists( 'WooCommerce' ) && function_exists( 'WC' );
	}

	/**
	 * Hämtar (eller skapar) den dolda anmälningsprodukten.
	 */
	public static function product_id() {
		$id = (int) get_option( self::OPTION_PRODUCT );
		if ( $id && 'product' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
			return $id;
		}
		$product = new WC_Product_Simple();
		$product->set_name( 'Tävlingsanmälan' );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'hidden' );
		$product->set_virtual( true );
		$product->set_regular_price( '0' );
		$product->set_tax_status( 'none' );
		$product->set_sold_individually( false );
		$product->set_description( 'Anmälningsavgift per lyftare. Skapas automatiskt av Owl Manager, ta inte bort.' );
		// Sajtens logga som produktbild, annars visar kassan WooCommerce tomma platshållare.
		$logo = (int) get_theme_mod( 'custom_logo' ) ?: (int) get_option( 'site_logo' ) ?: (int) get_option( 'site_icon' );
		if ( $logo ) {
			$product->set_image_id( $logo );
		}
		$id = $product->save();
		update_option( self::OPTION_PRODUCT, $id, false );
		return $id;
	}

	/**
	 * Lägger platser i varukorgen och returnerar länken till kassan.
	 */
	public static function checkout_for( $entry, array $competition, $qty ) {
		if ( ! self::active() || $qty < 1 ) {
			return '';
		}
		if ( null === WC()->cart ) {
			wc_load_cart();
		}
		$cart = WC()->cart;
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( isset( $item['owlm_entry'] ) && (int) $item['owlm_entry'] === (int) $entry->id ) {
				$cart->remove_cart_item( $key );
			}
		}
		$added = $cart->add_to_cart(
			self::product_id(),
			(int) $qty,
			0,
			array(),
			array(
				'owlm_entry'       => (int) $entry->id,
				'owlm_competition' => (int) $competition['id'],
			)
		);
		return $added ? wc_get_checkout_url() : '';
	}

	public static function set_prices( $cart ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['owlm_competition'] ) ) {
				continue;
			}
			$c = OWLM_Competitions::get( $item['owlm_competition'] );
			if ( $c ) {
				$item['data']->set_price( $c['price'] );
				$item['data']->set_name( 'Anmälan: ' . $c['title'] );
			}
		}
	}

	public static function judge_discount( $cart ) {
		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['owlm_entry'] ) ) {
				continue;
			}
			$c     = OWLM_Competitions::get( $item['owlm_competition'] );
			$entry = OWLM_Registrations::get_entry_by_id( $item['owlm_entry'] );
			if ( ! $c || ! $entry || $c['judge_discount'] <= 0 ) {
				continue;
			}
			// Rabatter som redan ligger på en obetald faktura räknas som använda.
			$left = max( 0, OWLM_Registrations::judge_discounts_available( $entry ) - self::pending_judge_discounts( $entry ) );
			$n    = min( (int) $item['quantity'], $left );
			WC()->session->set( 'owlm_judge_discounts_' . $entry->id, $n );
			if ( $n > 0 ) {
				$amount = min( $c['judge_discount'], $c['price'] ) * $n;
				$cart->add_fee( sprintf( 'Domarrabatt, %d st', $n ), -$amount, false );
			}
		}
	}

	/**
	 * Domarrabatter på obetalda fakturor för anmälan. De räknas som använda först
	 * när fakturan betalas, men får inte ges en gång till under tiden.
	 */
	public static function pending_judge_discounts( $entry ) {
		if ( ! class_exists( 'OWLM_Invoice' ) ) {
			return 0;
		}
		$n    = 0;
		$seen = array();
		foreach ( OWLM_Invoice::pending_for_competition( (int) $entry->competition_id )[ (int) $entry->id ] ?? array() as $p ) {
			if ( isset( $seen[ $p['order'] ] ) ) {
				continue;
			}
			$seen[ $p['order'] ] = true;
			$order               = wc_get_order( $p['order'] );
			$d                   = $order ? (array) $order->get_meta( '_owlm_judge_discounts' ) : array();
			$n                  += (int) ( $d[ (int) $entry->id ] ?? 0 );
		}
		return $n;
	}

	public static function item_data( $data, $item ) {
		if ( ! empty( $item['owlm_competition'] ) ) {
			$c = OWLM_Competitions::get( $item['owlm_competition'] );
			if ( $c ) {
				$data[] = array( 'name' => 'Tävling', 'value' => $c['title'] );
				$data[] = array( 'name' => 'Avser', 'value' => 'Platser för lyftare' );
			}
		}
		return $data;
	}

	public static function fixed_quantity( $html, $key, $item ) {
		return empty( $item['owlm_entry'] ) ? $html : (string) (int) $item['quantity'];
	}

	public static function line_item_meta( $line, $key, $values ) {
		if ( empty( $values['owlm_entry'] ) ) {
			return;
		}
		$line->add_meta_data( '_owlm_entry_id', (int) $values['owlm_entry'], true );
		$line->add_meta_data( '_owlm_competition_id', (int) $values['owlm_competition'], true );
		$c = OWLM_Competitions::get( $values['owlm_competition'] );
		if ( $c ) {
			$line->add_meta_data( 'Tävling', $c['title'], true );
		}
	}

	public static function order_meta( $order ) {
		$discounts = array();
		if ( ! WC()->cart || ! WC()->session ) {
			return;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['owlm_entry'] ) ) {
				$n = (int) WC()->session->get( 'owlm_judge_discounts_' . $item['owlm_entry'], 0 );
				if ( $n ) {
					$discounts[ (int) $item['owlm_entry'] ] = $n;
				}
			}
		}
		if ( $discounts ) {
			$order->update_meta_data( '_owlm_judge_discounts', $discounts );
		} else {
			// Ett återanvänt utkast ska inte behålla en gammal rabatt.
			$order->delete_meta_data( '_owlm_judge_discounts' );
		}
	}

	/**
	 * Ger anmälan dess platser när ordern är betald. Körs bara en gång per order.
	 */
	public static function apply_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_owlm_applied' ) ) {
			return;
		}
		$found = false;
		foreach ( $order->get_items() as $line ) {
			$entry_id = (int) $line->get_meta( '_owlm_entry_id' );
			if ( $entry_id ) {
				OWLM_Registrations::add_paid_slots( $entry_id, (int) $line->get_quantity() );
				$found = true;
			}
		}
		$discounts = (array) $order->get_meta( '_owlm_judge_discounts' );
		foreach ( $discounts as $entry_id => $n ) {
			OWLM_Registrations::add_judge_discounts_used( (int) $entry_id, (int) $n );
		}
		if ( $found ) {
			$order->update_meta_data( '_owlm_applied', 1 );
			$order->add_order_note( 'Owl Manager: platserna är registrerade på anmälan.' );
			$order->save();
		}
	}

	/**
	 * Virtuella anmälningar behöver ingen hantering, så ordern blir klar direkt.
	 */
	public static function no_processing( $needs, $product, $order_id ) {
		return (int) $product->get_id() === (int) get_option( self::OPTION_PRODUCT ) ? false : $needs;
	}

	public static function thankyou_link( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		foreach ( $order->get_items() as $line ) {
			$competition = (int) $line->get_meta( '_owlm_competition_id' );
			if ( $competition ) {
				printf(
					'<p class="owlm-thanks"><a class="button" href="%s">Tillbaka till anmälan</a></p>',
					esc_url( add_query_arg( 'owlm_betald', 1, OWLM_Frontend::form_url( $competition ) ) )
				);
				return;
			}
		}
	}
}
