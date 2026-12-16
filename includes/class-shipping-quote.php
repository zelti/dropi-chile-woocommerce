<?php
/**
 * Shipping prices: Dropi's quote per warehouse and the store's rules.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Product;
use WP_Error;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * What a customer pays for shipping, shared by the shipping method (checkout) and the
 * calculator on the product page.
 *
 * - Products are grouped by warehouse (Warehouses): each warehouse is one package and one
 *   charge, however many products come from it.
 * - Dropi packages are quoted with `orders/cotizaEnvioTransportadoraV2` (integration API,
 *   2026-12-16): Dropi finds the origin from the products and quotes each carrier that
 *   reaches the commune; the cheapest is used, as Dropi picks it when the order is created.
 *   The destination is Dropi's city id, from `trajectory/bycity` per region. The quote does
 *   not change with weight (excess is billed later), only with the commune, the value
 *   (Starken) and payment on delivery (about $1.700 more).
 * - The store's own warehouses cost their fixed price per package.
 * - Then the store's rules: what it pays of each package, free shipping from an amount and
 *   a charge per kg above the carriers' agreed weight.
 *
 * Quotes are kept 12 hours (transients), errors 10 minutes.
 */
final class Shipping_Quote {

	const CITIES     = 'dropi_chile_city_ids';
	const CITIES_TTL = 30 * DAY_IN_SECONDS;
	const TTL        = 12 * HOUR_IN_SECONDS;
	const ERROR_TTL  = 10 * MINUTE_IN_SECONDS;
	const TIMEOUT    = 8;

	/**
	 * Dropi's region ids (`department`), by WooCommerce state code.
	 */
	const DEPARTMENTS = array(
		'CL-AP' => 2,
		'CL-TA' => 3,
		'CL-AN' => 4,
		'CL-AT' => 5,
		'CL-CO' => 6,
		'CL-VS' => 7,
		'CL-RM' => 8,
		'CL-LI' => 9,
		'CL-ML' => 10,
		'CL-NB' => 11,
		'CL-BI' => 12,
		'CL-AR' => 13,
		'CL-LR' => 14,
		'CL-LL' => 15,
		'CL-AI' => 16,
		'CL-MA' => 17,
	);

	/**
	 * Hooks: the shipping method.
	 */
	public static function init(): void {
		add_action(
			'woocommerce_shipping_init',
			static function (): void {
				require_once DROPI_CHILE_DIR . 'includes/class-shipping-method.php';
			}
		);
		add_filter( 'woocommerce_shipping_methods', array( __CLASS__, 'methods' ) );
	}

	/**
	 * Adds «Envío Dropi» to WooCommerce's shipping methods.
	 *
	 * @param array<string, string> $methods Methods.
	 * @return array<string, string>
	 */
	public static function methods( $methods ) {
		$methods['dropi_chile'] = Shipping_Method::class;
		return $methods;
	}

	/*
	 * Store rules.
	 */

	/**
	 * Rules with their defaults.
	 *
	 * @param array<string, mixed> $rules Rules given.
	 * @return array{subsidy: int, free_from: int, per_kg: int, fallback: int, store_cost: int, cod: bool}
	 */
	public static function rules( array $rules = array() ): array {
		return array(
			'subsidy'    => max( 0, (int) ( $rules['subsidy'] ?? 0 ) ),
			'free_from'  => max( 0, (int) ( $rules['free_from'] ?? 0 ) ),
			'per_kg'     => max( 0, (int) ( $rules['per_kg'] ?? 0 ) ),
			'fallback'   => max( 0, (int) ( $rules['fallback'] ?? Settings::get( 'shipping_estimate' ) ) ),
			'store_cost' => max( 0, (int) ( $rules['store_cost'] ?? 0 ) ),
			'cod'        => (bool) ( $rules['cod'] ?? true ),
		);
	}

	/*
	 * Prices.
	 */

	/**
	 * Price of shipping some products to a commune.
	 *
	 * @param array<int, array{product: WC_Product, qty: int, value: float}> $items    Products, units and their value (with taxes).
	 * @param string                                                         $cut      CUT code of the commune.
	 * @param array<string, mixed>                                           $rules    Store rules (see rules()).
	 * @param float                                                          $subtotal Order value, for free shipping.
	 * @return array{total: int, free: bool, estimated: bool, packages: array<int, array{origin: string, cost: int, paid: int, estimated: bool}>}
	 */
	public static function price( array $items, string $cut, array $rules, float $subtotal ): array {
		$rules  = self::rules( $rules );
		$free   = $rules['free_from'] > 0 && $subtotal >= $rules['free_from'];
		$max_kg = Coverage::max_kg( $cut );
		$result = array(
			'total'     => 0,
			'free'      => $free,
			'estimated' => false,
			'packages'  => array(),
		);

		foreach ( self::group( $items ) as $package ) {
			$estimated = false;
			if ( $package['dropi'] ) {
				$cost = self::dropi( $package['lines'], $cut, $rules['cod'], $package['kg'], $package['value'] );
				if ( is_wp_error( $cost ) ) {
					$cost      = $rules['fallback'];
					$estimated = true;
				}
			} else {
				$cost = null !== $package['cost'] ? $package['cost'] : $rules['store_cost'];
			}
			if ( $rules['per_kg'] && $package['kg'] > $max_kg ) {
				$cost += (int) ceil( $package['kg'] - $max_kg ) * $rules['per_kg'];
			}
			$paid = $free ? 0 : max( 0, (int) $cost - $rules['subsidy'] );

			$result['total']     += $paid;
			$result['estimated']  = $result['estimated'] || $estimated;
			$result['packages'][] = array(
				'origin'    => $package['origin'],
				'cost'      => (int) $cost,
				'paid'      => $paid,
				'estimated' => $estimated,
			);
		}

		return $result;
	}

	/**
	 * Where a product ships from: its package key (warehouse term, or «dropi» / «store» when it
	 * has none), whether Dropi ships it and the origin city.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array{key: string, dropi: bool, origin: string, warehouse: WP_Term|null}
	 */
	public static function source( WC_Product $product ): array {
		$parent    = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
		$dropi_id  = $parent instanceof WC_Product ? (int) $parent->get_meta( Importer::META_ID ) : 0;
		$warehouse = Warehouses::of( $product );
		$is_dropi  = $dropi_id > 0 && ( ! $warehouse || Warehouses::dropi_id( $warehouse ) );
		if ( $warehouse instanceof WP_Term ) {
			$key = 'w' . $warehouse->term_id;
		} else {
			$key = $is_dropi ? 'dropi' : 'store';
		}
		return array(
			'key'       => $key,
			'dropi'     => $is_dropi,
			'origin'    => $warehouse instanceof WP_Term ? Warehouses::origin( $warehouse ) : '',
			'warehouse' => $warehouse instanceof WP_Term ? $warehouse : null,
		);
	}

	/**
	 * Products grouped by warehouse. Dropi products without a warehouse go together: Dropi
	 * finds their origin. Other products without one are the store's package.
	 *
	 * @param array<int, array{product: WC_Product, qty: int, value: float}> $items Products.
	 * @return array<string, array{origin: string, dropi: bool, cost: int|null, kg: float, value: float, lines: array<int, array{id: int, variation_id: int|null, quantity: int, type: string}>}>
	 */
	public static function group( array $items ): array {
		$unit     = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		$packages = array();
		foreach ( $items as $item ) {
			$product = $item['product'];
			$parent  = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
			if ( ! $parent instanceof WC_Product ) {
				continue;
			}
			$dropi_id  = (int) $parent->get_meta( Importer::META_ID );
			$warehouse = Warehouses::of( $product );
			$source    = self::source( $product );
			$is_dropi  = $source['dropi'];
			$key       = $source['key'];
			if ( ! isset( $packages[ $key ] ) ) {
				$packages[ $key ] = array(
					'origin' => $warehouse ? Warehouses::origin( $warehouse ) : '',
					'dropi'  => $is_dropi,
					'cost'   => $warehouse && ! $is_dropi ? Warehouses::cost( $warehouse ) : null,
					'kg'     => 0.0,
					'value'  => 0.0,
					'lines'  => array(),
				);
			}

			$qty    = max( 1, (int) $item['qty'] );
			$weight = (float) $product->get_weight();
			if ( $weight <= 0 && $product !== $parent ) {
				$weight = (float) $parent->get_weight();
			}
			$packages[ $key ]['kg']    += $weight > 0 ? (float) wc_get_weight( $weight, 'kg', $unit ) * $qty : 0.0;
			$packages[ $key ]['value'] += (float) $item['value'];
			if ( $is_dropi ) {
				$variation                   = $product->is_type( 'variation' ) ? (int) $product->get_meta( Importer::META_VARIATION_ID ) : 0;
				$packages[ $key ]['lines'][] = array(
					'id'           => $dropi_id,
					'variation_id' => $variation ? $variation : null,
					'quantity'     => $qty,
					'type'         => $parent->is_type( 'variable' ) ? 'VARIABLE' : 'SIMPLE',
				);
			}
		}
		return $packages;
	}

	/*
	 * Dropi.
	 */

	/**
	 * Dropi's cheapest price for one package, from its products' warehouse to the commune.
	 *
	 * @param array<int, array<string, mixed>> $lines Products in Dropi's format.
	 * @param string                           $cut   CUT code of the commune.
	 * @param bool                             $cod   Payment on delivery.
	 * @param float                            $kg    Weight in kg.
	 * @param float                            $value Value of the package (CLP).
	 * @return int|WP_Error
	 */
	public static function dropi( array $lines, string $cut, bool $cod, float $kg, float $value ) {
		$city = self::city_id( $cut );
		if ( ! $city ) {
			return new WP_Error( 'dropi_chile_quote_city', __( 'Dropi no tiene esta comuna para cotizar.', 'dropi-chile-woocommerce' ) );
		}
		if ( ! $lines ) {
			return new WP_Error( 'dropi_chile_quote_empty', __( 'No hay productos de Dropi que cotizar.', 'dropi-chile-woocommerce' ) );
		}
		usort( $lines, static fn( $a, $b ) => array( $a['id'], (int) $a['variation_id'] ) <=> array( $b['id'], (int) $b['variation_id'] ) );
		// The value only moves Starken's price a little: steps of $10.000 keep the cache useful.
		$value = (int) ( ceil( max( 1.0, $value ) / 10000 ) * 10000 );
		$body  = array(
			'products'       => $lines,
			'ciudad_destino' => array( 'id' => $city ),
			'peso'           => max( 1, (int) ceil( $kg ) ),
			'EnvioConCobro'  => $cod,
			'valorDeclarado' => $value,
			'amount'         => $value,
		);
		$key   = 'dropi_chile_q_' . md5( (string) wp_json_encode( $body ) );
		$saved = get_transient( $key );
		if ( is_array( $saved ) ) {
			return isset( $saved['price'] ) ? (int) $saved['price'] : new WP_Error( 'dropi_chile_quote', (string) ( $saved['error'] ?? '' ) );
		}

		$response = Api::request( 'POST', 'orders/cotizaEnvioTransportadoraV2', $body, false, self::TIMEOUT );
		$price    = is_wp_error( $response ) ? $response : self::cheapest( $response );
		if ( is_wp_error( $price ) ) {
			set_transient( $key, array( 'error' => $price->get_error_message() ), self::ERROR_TTL );
			return $price;
		}
		set_transient( $key, array( 'price' => $price ), self::TTL );
		return $price;
	}

	/**
	 * Cheapest carrier of a quote.
	 *
	 * @param array<string, mixed> $response Decoded quote.
	 * @return int|WP_Error
	 */
	private static function cheapest( array $response ) {
		$prices = array();
		foreach ( (array) ( $response['objects'] ?? array() ) as $carrier ) {
			$price = is_array( $carrier ) && is_array( $carrier['objects'] ?? null ) ? ( $carrier['objects']['precioEnvio'] ?? null ) : null;
			if ( is_numeric( $price ) && (float) $price > 0 ) {
				$prices[] = (int) ceil( (float) $price );
			}
		}
		return $prices
			? min( $prices )
			: new WP_Error( 'dropi_chile_quote_none', __( 'Ninguna transportadora de Dropi cotizó este envío.', 'dropi-chile-woocommerce' ) );
	}

	/**
	 * Dropi's city id of a commune (0 when unknown). Each region's cities are asked once a month.
	 *
	 * @param string $cut CUT code.
	 */
	public static function city_id( string $cut ): int {
		$state      = Communes::region_of( $cut );
		$department = (int) ( self::DEPARTMENTS[ $state ] ?? 0 );
		$name       = Dropi_Map::to_dropi_case( Dropi_Map::commune( $cut ) );
		if ( ! $department || '' === $name ) {
			return 0;
		}

		$all   = (array) get_option( self::CITIES, array() );
		$cache = (array) ( $all[ $state ] ?? array() );
		if ( empty( $cache['time'] ) || (int) $cache['time'] < time() - self::CITIES_TTL ) {
			$response = Api::request(
				'POST',
				'trajectory/bycity',
				array(
					'department_id' => $department,
					'rate_type'     => 'CON RECAUDO',
				),
				true,
				self::TIMEOUT
			);
			if ( is_wp_error( $response ) ) {
				return (int) ( $cache['cities'][ $name ] ?? 0 );
			}
			$cities = array();
			$list   = $response['objects']['cities'] ?? $response['objects'][0]['cities'] ?? array();
			foreach ( (array) $list as $city ) {
				if ( is_array( $city ) && ! empty( $city['id'] ) && isset( $city['name'] ) ) {
					$cities[ Dropi_Map::to_dropi_case( (string) $city['name'] ) ] = (int) $city['id'];
				}
			}
			$cache         = array(
				'time'   => time(),
				'cities' => $cities,
			);
			$all[ $state ] = $cache;
			update_option( self::CITIES, $all, false );
		}
		return (int) ( $cache['cities'][ $name ] ?? 0 );
	}
}
