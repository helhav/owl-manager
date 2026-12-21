<?php
/**
 * Gör Faktura valbart i WooCommerce blockkassa.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class OWLM_Invoice_Block extends AbstractPaymentMethodType {

	protected $name = OWLM_Invoice::GATEWAY;

	public function initialize() {
		$this->settings = OWLM_Invoice::settings();
	}

	public function is_active() {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $gateways[ $this->name ] ) && $gateways[ $this->name ]->is_available();
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'owlm-invoice-block',
			OWLM_URL . 'assets/owlm-invoice-block.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			OWLM_VERSION,
			true
		);
		return array( 'owlm-invoice-block' );
	}

	public function get_payment_method_data() {
		return array(
			'title'       => $this->settings['title'] ?? 'Faktura',
			'description' => $this->settings['description'] ?? '',
		);
	}
}
