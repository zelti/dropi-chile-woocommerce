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
 *   reaches the commune. The cheapest is the default; the customer may choose another
 *   (Shipping_Method), and the order tells Dropi which (`distributionCompany`): without it
 *   Dropi would use Blue Express, whatever was quoted.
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
	 * Rate and shipping line meta: package key => Dropi carrier id (JSON).
	 */
	const META_CARRIERS = '_dropi_chile_carriers';

	/**
	 * Shipping line meta: what each warehouse's shipment was quoted to cost the store
	 * (JSON package key => CLP, with the per-kg estimate), to compare with what Dropi charges.
	 */
	const META_QUOTED = '_dropi_chile_quoted';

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
	 * Dropi packages carry every carrier that can take them (`options`, cheapest first) and
	 * the cheapest as `carrier`: the total uses it, the shipping method can offer the others.
	 *
	 * @param array<int, array{product: WC_Product, qty: int, value: float}> $items    Products, units and their value (with taxes).
	 * @param string                                                         $cut      CUT code of the commune.
	 * @param array<string, mixed>                                           $rules    Store rules (see rules()).
	 * @param float                                                          $subtotal Order value, for free shipping.
	 * @return array{total: int, free: bool, estimated: bool, packages: array<int, array{key: string, origin: string, dropi: bool, cost: int, paid: int, estimated: bool, carrier: int, options: array<int, array{name: string, cost: int, paid: int}>}>}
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
		// Above the agreed weight: the courier's charge per kg, else the zone's.
		$charge = static function ( int $cost, float $kg, float $limit, int $per_kg = 0 ) use ( $rules, $free ): array {
			$per_kg = $per_kg > 0 ? $per_kg : $rules['per_kg'];
			if ( $per_kg && $limit > 0 && $kg > $limit ) {
				$cost += (int) ceil( $kg - $limit ) * $per_kg;
			}
			return array( $cost, $free ? 0 : max( 0, $cost - $rules['subsidy'] ) );
		};

		foreach ( self::group( $items ) as $key => $package ) {
			$estimated = false;
			$options   = array();
			$carrier   = 0;
			if ( $package['dropi'] ) {
				$quoted = self::dropi_options( $package['lines'], $cut, $rules['cod'], $package['kg'], $package['value'] );
				if ( is_wp_error( $quoted ) ) {
					list( $cost, $paid ) = $charge( $rules['fallback'], $package['kg'], $max_kg );
					$estimated           = true;
				} else {
					foreach ( $quoted as $id => $option ) {
						list( $option_cost, $option_paid ) = $charge( $option['price'], $package['kg'], $option['max_kg'] > 0 ? $option['max_kg'] : $max_kg, $option['per_kg'] );
						$options[ $id ]                    = array(
							'name' => $option['name'],
							'cost' => $option_cost,
							'paid' => $option_paid,
						);
					}
					uasort( $options, static fn( $a, $b ) => $a['cost'] <=> $b['cost'] );
					$carrier = self::preferred( array_keys( $options ), $rules['cod'] );
					$options = array( $carrier => $options[ $carrier ] ) + $options; // The default goes first.
					$cost    = $options[ $carrier ]['cost'];
					$paid    = $options[ $carrier ]['paid'];
				}
			} else {
				list( $cost, $paid ) = $charge( null !== $package['cost'] ? $package['cost'] : $rules['store_cost'], $package['kg'], $max_kg );
			}

			$result['total']     += $paid;
			$result['estimated']  = $result['estimated'] || $estimated;
			$result['packages'][] = array(
				'key'       => (string) $key,
				'origin'    => $package['origin'],
				'dropi'     => $package['dropi'],
				'cost'      => (int) $cost,
				'paid'      => (int) $paid,
				'estimated' => $estimated,
				'carrier'   => $carrier,
				'options'   => $options,
			);
		}

		return $result;
	}

	/**
	 * The carrier a package goes with unless the customer picks another: the cheapest, or with
	 * «Preferir efectivo y tarjeta» and payment on delivery, the cheapest that takes both.
	 *
	 * @param int[] $ids Carriers, cheapest first.
	 * @param bool  $cod Quoted as payment on delivery.
	 */
	public static function preferred( array $ids, bool $cod ): int {
		if ( $cod && Settings::get( 'carrier_cash_card' ) ) {
			foreach ( $ids as $id ) {
				if ( Carriers::cash_and_card( (int) $id ) ) {
					return (int) $id;
				}
			}
		}
		return (int) reset( $ids );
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
		$options = self::dropi_options( $lines, $cut, $cod, $kg, $value );
		return is_wp_error( $options ) ? $options : min( array_column( $options, 'price' ) );
	}

	/**
	 * Every carrier that can take one package, by Dropi id: name, price and agreed weight.
	 *
	 * Dropi quotes each carrier (`transportadora_id`, the `distributionCompany` of the order).
	 * Left out: carriers that do not deliver to the commune that way in Dropi's coverage table
	 * (Coverage), and with payment on delivery those whose limit to collect is below what the
	 * customer pays. The value is exact: Starken's price follows it.
	 *
	 * @param array<int, array<string, mixed>> $lines Products in Dropi's format.
	 * @param string                           $cut   CUT code of the commune.
	 * @param bool                             $cod   Payment on delivery.
	 * @param float                            $kg    Weight in kg.
	 * @param float                            $value Value of the package (CLP).
	 * @return array<int, array{name: string, price: int, max_kg: float, per_kg: int}>|WP_Error
	 */
	public static function dropi_options( array $lines, string $cut, bool $cod, float $kg, float $value ) {
		$city = self::city_id( $cut );
		if ( ! $city ) {
			return new WP_Error( 'dropi_chile_quote_city', __( 'Dropi no tiene esta comuna para cotizar.', 'dropi-chile-woocommerce' ) );
		}
		if ( ! $lines ) {
			return new WP_Error( 'dropi_chile_quote_empty', __( 'No hay productos de Dropi que cotizar.', 'dropi-chile-woocommerce' ) );
		}
		usort( $lines, static fn( $a, $b ) => array( $a['id'], (int) $a['variation_id'] ) <=> array( $b['id'], (int) $b['variation_id'] ) );
		$value = (int) ceil( max( 1.0, $value ) );
		$body  = array(
			'products'       => $lines,
			'ciudad_destino' => array( 'id' => $city ),
			'peso'           => max( 1, (int) ceil( $kg ) ),
			'EnvioConCobro'  => $cod,
			'valorDeclarado' => $value,
			'amount'         => $value,
		);
		$key   = 'dropi_chile_q2_' . md5( (string) wp_json_encode( $body ) );
		$saved = get_transient( $key );
		if ( is_array( $saved ) && isset( $saved['carriers'] ) ) {
			$quoted = (array) $saved['carriers'];
		} elseif ( is_array( $saved ) ) {
			return new WP_Error( 'dropi_chile_quote', (string) ( $saved['error'] ?? '' ) );
		} else {
			$response = Api::request( 'POST', 'orders/cotizaEnvioTransportadoraV2', $body, false, self::TIMEOUT );
			$quoted   = is_wp_error( $response ) ? $response : self::carriers_of( $response );
			if ( is_wp_error( $quoted ) ) {
				set_transient( $key, array( 'error' => $quoted->get_error_message() ), self::ERROR_TTL );
				return $quoted;
			}
			set_transient( $key, array( 'carriers' => $quoted ), self::TTL );
		}

		$serving = Coverage::carriers( $cut, $cod );
		$table   = Coverage::table_ids();
		$known   = isset( Coverage::data()['communes'][ $cut ] );
		$options = array();
		foreach ( $quoted as $id => $carrier ) {
			$id  = (int) $id;
			$own = Carriers::get( $id );
			if ( ! $own ) {
				Carriers::seen( $id, (string) $carrier['name'] );
				continue; // Not in the store's list.
			}
			if ( ! $own['active'] ) {
				continue;
			}
			if ( $known && in_array( $id, $table, true ) && ! isset( $serving[ $id ] ) ) {
				continue; // The spreadsheet says it does not deliver there that way.
			}
			$limit = array_filter( array( (int) $own['cod_max'], (int) $carrier['cod_max'] ) );
			if ( $cod && $limit && $value + (int) $carrier['price'] > min( $limit ) ) {
				continue; // It cannot collect that much.
			}
			$options[ $id ] = array(
				'name'   => $own['name'],
				'price'  => (int) $carrier['price'],
				'max_kg' => (float) $own['max_kg'],
				'per_kg' => (int) $own['per_kg'],
			);
		}
		if ( ! $options ) {
			return new WP_Error( 'dropi_chile_quote_none', __( 'Ningún courier de Dropi puede llevar este envío.', 'dropi-chile-woocommerce' ) );
		}
		uasort( $options, static fn( $a, $b ) => $a['price'] <=> $b['price'] );
		return $options;
	}

	/**
	 * Carriers of a quote, by Dropi id.
	 *
	 * @param array<string, mixed> $response Decoded quote.
	 * @return array<int, array{name: string, price: int, cod_max: int}>|WP_Error
	 */
	private static function carriers_of( array $response ) {
		$carriers = array();
		foreach ( (array) ( $response['objects'] ?? array() ) as $carrier ) {
			if ( ! is_array( $carrier ) ) {
				continue;
			}
			$price = is_array( $carrier['objects'] ?? null ) ? ( $carrier['objects']['precioEnvio'] ?? null ) : null;
			$id    = (int) ( $carrier['transportadora_id'] ?? ( $carrier['distributionCompany']['id'] ?? 0 ) );
			if ( $id <= 0 || ! is_numeric( $price ) || (float) $price <= 0 ) {
				continue;
			}
			$carriers[ $id ] = array(
				'name'    => ucwords( strtolower( (string) ( $carrier['transportadora'] ?? $id ) ) ),
				'price'   => (int) ceil( (float) $price ),
				'cod_max' => (int) ( $carrier['distributionCompany']['max_cod_amount'] ?? 0 ),
			);
		}
		return $carriers
			? $carriers
			: new WP_Error( 'dropi_chile_quote_none', __( 'Ningún courier de Dropi cotizó este envío.', 'dropi-chile-woocommerce' ) );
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
