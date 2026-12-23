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
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'apply_order' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'apply_order' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'thankyou_link' ), 5 );
		add_filter( 'woocommerce_order_item_needs_processing', array( __CLASS__, 'no_processing' ), 10, 3 );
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
			$n = min( (int) $item['quantity'], OWLM_Registrations::judge_discounts_available( $entry ) );
			if ( $n > 0 ) {
				$amount = min( $c['judge_discount'], $c['price'] ) * $n;
				$cart->add_fee( sprintf( 'Domarrabatt, %d st', $n ), -$amount, false );
				WC()->session->set( 'owlm_judge_discounts_' . $entry->id, $n );
			}
		}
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
