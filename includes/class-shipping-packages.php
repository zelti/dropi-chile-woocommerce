<?php
/**
 * One shipping package per warehouse.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Splits the cart into one shipping package per warehouse, so the checkout shows each
 * shipment with its own cost («Envío desde Santiago»), and picks the method for each one:
 * a package that Dropi ships only gets «Envío Dropi»; any other package gets the zone's
 * own methods (flat rate, free shipping…), and «Envío Dropi» only when the zone has no other.
 *
 * Each package carries `dropi_chile_key`, `dropi_chile_dropi` (bool) and `dropi_chile_origin`.
 * Turned off with the setting «Un envío por bodega» (then the cart is one package and
 * «Envío Dropi» adds up the warehouses in one rate).
 */
final class Shipping_Packages {

	/**
	 * Bumped when the rates change shape, so carts in progress are priced again.
	 */
	const RATES = 2;

	/**
	 * Hooks.
	 */
	public static function init(): void {
		if ( ! Settings::get( 'split_packages' ) ) {
			return;
		}
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'split' ) );
		add_filter( 'woocommerce_shipping_package_name', array( __CLASS__, 'name' ), 10, 3 );
		add_filter( 'woocommerce_package_rates', array( __CLASS__, 'rates' ), 50, 2 );
	}

	/**
	 * One package per warehouse.
	 *
	 * @param array<int, array<string, mixed>> $packages WooCommerce's packages (one: the cart).
	 * @return array<int, array<string, mixed>>
	 */
	public static function split( $packages ): array {
		$packages = (array) $packages;
		if ( 1 !== count( $packages ) ) {
			return $packages; // Someone else already split the cart.
		}
		$base   = reset( $packages );
		$groups = array();
		foreach ( (array) ( $base['contents'] ?? array() ) as $cart_key => $line ) {
			if ( empty( $line['data'] ) || ! $line['data'] instanceof WC_Product || ! $line['data']->needs_shipping() ) {
				continue;
			}
			$source = Shipping_Quote::source( $line['data'] );
			$key    = $source['key'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array_merge(
					$base,
					array(
						'contents'           => array(),
						'contents_cost'      => 0.0,
						'dropi_chile_key'    => $key,
						'dropi_chile_dropi'  => $source['dropi'],
						'dropi_chile_origin' => $source['origin'],
						// Part of WooCommerce's cache key: rates are worked out again after an update
						// or a change of the carrier settings.
						'dropi_chile_rates'  => self::rates_version(),
					)
				);
			}
			$groups[ $key ]['contents'][ $cart_key ] = $line;
			$groups[ $key ]['contents_cost']        += (float) ( $line['line_total'] ?? 0 );
		}
		if ( ! $groups ) {
			return $packages;
		}
		// Dropi first, the store's own last: a stable order for the checkout.
		uasort( $groups, static fn( $a, $b ) => (int) $b['dropi_chile_dropi'] <=> (int) $a['dropi_chile_dropi'] );
		return array_values( $groups );
	}

	/**
	 * Version of the rates: plugin, shape and carrier settings.
	 */
	public static function rates_version(): string {
		return DROPI_CHILE_VERSION . '.' . self::RATES . '.' . md5(
			(string) wp_json_encode(
				array(
					Settings::get( 'carrier_mode' ),
					Settings::get( 'carrier_cash_card' ),
					Carriers::all(),
				)
			)
		);
	}

	/**
	 * «Envío desde Santiago» for each package.
	 *
	 * @param string               $name    Default name («Envío 2»).
	 * @param int                  $index   Package index.
	 * @param array<string, mixed> $package Package.
	 */
	public static function name( $name, $index, $package ): string {
		$origin = (string) ( $package['dropi_chile_origin'] ?? '' );
		if ( '' === $origin ) {
			return (string) $name;
		}
		/* translators: %s: city the package ships from. */
		return sprintf( __( 'Envío desde %s', 'dropi-chile-woocommerce' ), $origin );
	}

	/**
	 * The methods each package may use.
	 *
	 * @param array<string, \WC_Shipping_Rate> $rates   Rates of the package.
	 * @param array<string, mixed>             $package Package.
	 * @return array<string, \WC_Shipping_Rate>
	 */
	public static function rates( $rates, $package ): array {
		$rates = (array) $rates;
		if ( ! isset( $package['dropi_chile_dropi'] ) ) {
			return $rates;
		}
		$dropi  = array_filter( $rates, static fn( $rate ) => Shipping_Method::ID === $rate->get_method_id() );
		$others = array_diff_key( $rates, $dropi );
		if ( $package['dropi_chile_dropi'] ) {
			return $dropi ? $dropi : $rates;
		}
		return $others ? $others : $rates;
	}
}
