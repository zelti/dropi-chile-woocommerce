<?php
/**
 * Plugin bootstrap.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the modules once WooCommerce is available.
 */
final class Plugin {

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'plugins_loaded', array( __CLASS__, 'load' ) );
	}

	/**
	 * Loads the modules. Without WooCommerce the plugin does nothing.
	 */
	public static function load(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		require_once DROPI_CHILE_DIR . 'includes/class-settings.php';
		require_once DROPI_CHILE_DIR . 'includes/class-logger.php';
		require_once DROPI_CHILE_DIR . 'includes/class-api.php';
		require_once DROPI_CHILE_DIR . 'includes/class-communes.php';
		require_once DROPI_CHILE_DIR . 'includes/class-dropi-map.php';
		require_once DROPI_CHILE_DIR . 'includes/class-pricing.php';
		require_once DROPI_CHILE_DIR . 'includes/class-importer.php';
		require_once DROPI_CHILE_DIR . 'includes/class-publish-guard.php';
		require_once DROPI_CHILE_DIR . 'includes/class-sync.php';
		require_once DROPI_CHILE_DIR . 'includes/class-coverage.php';
		require_once DROPI_CHILE_DIR . 'includes/class-wallet.php';
		require_once DROPI_CHILE_DIR . 'includes/class-orders.php';
		require_once DROPI_CHILE_DIR . 'includes/class-tracking.php';
		require_once DROPI_CHILE_DIR . 'includes/class-order-list.php';
		require_once DROPI_CHILE_DIR . 'includes/class-warehouses.php';
		require_once DROPI_CHILE_DIR . 'includes/class-carriers.php';
		require_once DROPI_CHILE_DIR . 'includes/class-shipping-quote.php';
		require_once DROPI_CHILE_DIR . 'includes/class-shipping-calculator.php';
		require_once DROPI_CHILE_DIR . 'includes/class-shipping-packages.php';

		Communes::init();
		Publish_Guard::init();
		Sync::init();
		Coverage::init();
		Orders::init();
		Tracking::init();
		Order_List::init();
		Warehouses::init();
		Shipping_Quote::init();
		Shipping_Calculator::init();
		Shipping_Packages::init();

		if ( is_admin() ) {
			require_once DROPI_CHILE_DIR . 'includes/class-admin.php';
			require_once DROPI_CHILE_DIR . 'includes/class-settings-screen.php';
			require_once DROPI_CHILE_DIR . 'includes/class-catalog-screen.php';
			require_once DROPI_CHILE_DIR . 'includes/class-imported-screen.php';
			require_once DROPI_CHILE_DIR . 'includes/class-communes-screen.php';
			Admin::init();
		}
	}
}
