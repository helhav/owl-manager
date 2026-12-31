<?php
/**
 * Gör Faktura (plusgiro) valbar i WooCommerce blockkassa.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class OWLM_Plusgiro_Block extends AbstractPaymentMethodType {

	protected $name = OWLM_Plusgiro::GATEWAY;

	public function initialize() {
		$this->settings = OWLM_Plusgiro::settings();
	}

	public function is_active() {
		return OWLM_Plusgiro::enabled();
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
			'title'       => $this->settings['title'] ?? 'Faktura',
			'description' => $this->settings['description'] ?? '',
		);
	}
}
