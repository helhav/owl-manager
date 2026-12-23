<?php
/**
 * Gör Swish valbart i WooCommerce blockkassa.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class OWLM_Swish_Block extends AbstractPaymentMethodType {

	protected $name = OWLM_Swish::GATEWAY;

	public function initialize() {
		$this->settings = OWLM_Swish::settings();
	}

	public function is_active() {
		return OWLM_Swish::enabled();
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'owlm-payment-blocks',
			OWLM_URL . 'assets/owlm-invoice-block.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			OWLM_VERSION,
			true
		);
		return array( 'owlm-payment-blocks' );
	}

	public function get_payment_method_data() {
		return array(
			'title'       => $this->settings['title'] ?? 'Swish',
			'description' => $this->settings['description'] ?? '',
		);
	}
}
