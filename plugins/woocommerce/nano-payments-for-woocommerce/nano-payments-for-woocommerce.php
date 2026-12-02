<?php
/**
 * Plugin Name:          Nano Payments for WooCommerce
 * Description:          Accept Nano (XNO) at checkout. Each order is bound to its own amount, every payment is checked on a Nano node you choose, and a block pays one order only.
 * Version:              0.1.0
 * Requires at least:    6.4
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.5
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          nano-payments-for-woocommerce
 *
 * @package NanoPaymentsWC
 */

defined( 'ABSPATH' ) || exit;

define( 'NANO_PAYMENTS_WC_FILE', __FILE__ );
define( 'NANO_PAYMENTS_WC_VERSION', '0.1.0' );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'NanoPaymentsWC\\';
		if ( 0 === strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
			$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $path ) ) {
				require $path;
			}
		}
	}
);

require_once __DIR__ . '/includes/class-nano-claim-table.php';

register_activation_hook( __FILE__, array( 'Nano_Claim_Table', 'install' ) );

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', NANO_PAYMENTS_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', NANO_PAYMENTS_WC_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}
		Nano_Claim_Table::maybe_upgrade();
		require_once __DIR__ . '/includes/class-wc-gateway-nano.php';

		add_filter(
			'woocommerce_payment_gateways',
			static function ( array $gateways ): array {
				$gateways[] = 'WC_Gateway_Nano';
				return $gateways;
			}
		);
	}
);

add_action(
	'woocommerce_blocks_payment_method_type_registration',
	static function ( $registry ): void {
		require_once __DIR__ . '/includes/class-wc-gateway-nano-blocks.php';
		$registry->register( new WC_Gateway_Nano_Blocks() );
	}
);
