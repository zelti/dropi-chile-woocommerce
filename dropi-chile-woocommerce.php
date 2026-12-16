<?php
/**
 * Plugin Name:          Dropi Chile para WooCommerce
 * Plugin URI:           https://github.com/zelti/dropi-chile-woocommerce
 * Description:          Integración no oficial con Dropi Chile: importa productos con sus fotos, mantiene el stock y envía los pedidos con cobertura por comuna.
 * Version:              0.1.0-dev
 * Requires at least:    6.7
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 9.9
 * WC tested up to:      11.3
 * Author:               Casa Copihue
 * Author URI:           https://casacopihue.cl
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          dropi-chile-woocommerce
 * Domain Path:          /languages
 *
 * @package DropiChile
 */

defined( 'ABSPATH' ) || exit;

define( 'DROPI_CHILE_VERSION', '0.1.0-dev' );
define( 'DROPI_CHILE_FILE', __FILE__ );
define( 'DROPI_CHILE_DIR', plugin_dir_path( __FILE__ ) );
define( 'DROPI_CHILE_URL', plugin_dir_url( __FILE__ ) );

// Compatible with WooCommerce's order tables (HPOS) and the block cart and checkout.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DROPI_CHILE_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DROPI_CHILE_FILE, true );
		}
	}
);

require_once DROPI_CHILE_DIR . 'includes/class-plugin.php';

// Scheduled stock and cost checks stop with the plugin.
register_deactivation_hook(
	__FILE__,
	static function (): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'dropi_chile_sync', array(), 'dropi-chile' );
			as_unschedule_all_actions( 'dropi_chile_sync_batch', null, 'dropi-chile' );
			as_unschedule_all_actions( 'dropi_chile_sync_report', array(), 'dropi-chile' );
			as_unschedule_all_actions( 'dropi_chile_track', array(), 'dropi-chile' );
		}
	}
);

DropiChile\Plugin::init();
