<?php
/**
 * The gateway on the block-based checkout.
 *
 * @package NanoPaymentsWC
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers the Nano method with the Cart and Checkout blocks. Payment itself happens after the order is placed,
 * as on the classic checkout.
 */
final class WC_Gateway_Nano_Blocks extends AbstractPaymentMethodType {
	/**
	 * Method name, the gateway id.
	 *
	 * @var string
	 */
	protected $name = 'nano';

	/**
	 * Load settings.
	 *
	 * @return void
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_nano_settings', array() );
	}

	/**
	 * Active when the classic gateway is available.
	 *
	 * @return bool
	 */
	public function is_active() {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();

		return isset( $gateways['nano'] ) && $gateways['nano']->is_available();
	}

	/**
	 * Script handles.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'nano-payments-blocks',
			plugins_url( 'assets/js/blocks.js', NANO_PAYMENTS_WC_FILE ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			NANO_PAYMENTS_WC_VERSION,
			true
		);

		return array( 'nano-payments-blocks' );
	}

	/**
	 * Data for the script.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => $this->get_setting( 'title' ),
			'description' => $this->get_setting( 'description' ),
			'supports'    => array( 'products' ),
		);
	}
}
