<?php
/**
 * Translator of regions and communes to Dropi's format.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce region (CL-RM) → Dropi region (RM); CUT code (13123) → Dropi commune name
 * (PROVIDENCIA). The plugin's values are in data/dropi-map.php. Stores change commune names
 * in the «Comunas» screen (kept apart, in the option `dropi_chile_communes`) or with the
 * filter `dropi_chile_commune_map`; region codes with `dropi_chile_region_map`.
 */
final class Dropi_Map {

	/**
	 * Option with the store's changes, only for the rows it changed:
	 * CUT code => array{dropi: string, base: string, user: int, date: string}, where base is
	 * the plugin's name when the change was made (to notice later updates of the plugin).
	 */
	const OPTION = 'dropi_chile_communes';

	/**
	 * Contents of data/dropi-map.php, loaded once per request.
	 *
	 * @var array{source: string, regions: array<string, string>, tested_regions: string[], communes: array<string, string>}|null
	 */
	private static ?array $data = null;

	/**
	 * Default commune names, CUT code => name in Dropi, built once per request.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $defaults = null;

	/**
	 * The data file.
	 *
	 * @return array{source: string, regions: array<string, string>, tested_regions: string[], communes: array<string, string>}
	 */
	private static function data(): array {
		if ( null === self::$data ) {
			self::$data = require DROPI_CHILE_DIR . 'data/dropi-map.php';
		}
		return self::$data;
	}

	/**
	 * Where the commune names come from, with the date they were checked.
	 */
	public static function source(): string {
		return self::data()['source'];
	}

	/*
	 * Regions.
	 */

	/**
	 * Region codes, WooCommerce state code => Dropi code.
	 *
	 * @return array<string, string>
	 */
	public static function regions(): array {
		/**
		 * Filters the region codes sent to Dropi.
		 *
		 * @param array<string, string> $regions WooCommerce state code (CL-RM) => Dropi code (RM).
		 */
		return (array) apply_filters( 'dropi_chile_region_map', self::data()['regions'] );
	}

	/**
	 * Dropi code of a region, or '' when it has none.
	 *
	 * @param string $state WooCommerce state code, e.g. CL-RM.
	 */
	public static function region( string $state ): string {
		return (string) ( self::regions()[ $state ] ?? '' );
	}

	/**
	 * Whether the region code has been confirmed against the Dropi API.
	 *
	 * @param string $state WooCommerce state code.
	 */
	public static function region_tested( string $state ): bool {
		return in_array( $state, self::data()['tested_regions'], true );
	}

	/*
	 * Communes.
	 */

	/**
	 * A name in capitals without accents, as Dropi writes most communes (Ñuñoa → NUNOA).
	 *
	 * @param string $name Official name.
	 */
	public static function to_dropi_case( string $name ): string {
		return strtoupper( remove_accents( $name ) );
	}

	/**
	 * The plugin's name in Dropi for every commune, CUT code => name ('' when the commune
	 * has no name in Dropi). Store changes are not included.
	 *
	 * @return array<string, string>
	 */
	public static function defaults(): array {
		if ( null === self::$defaults ) {
			self::$defaults = array();
			$exceptions     = self::data()['communes'];
			foreach ( Communes::regions() as $region ) {
				foreach ( $region['communes'] as $cut => $name ) {
					$cut                    = (string) $cut;
					self::$defaults[ $cut ] = $exceptions[ $cut ] ?? self::to_dropi_case( $name );
				}
			}
		}
		return self::$defaults;
	}

	/**
	 * The store's changes (see OPTION), keyed by CUT code.
	 *
	 * @return array<string, array{dropi?: string, base?: string, user?: int, date?: string}>
	 */
	public static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Name in Dropi of every commune, CUT code => name, as the store uses it: the plugin's
	 * names with the store's changes from the «Comunas» screen.
	 *
	 * @return array<string, string>
	 */
	public static function communes(): array {
		$communes = self::defaults();
		foreach ( self::stored() as $cut => $change ) {
			if ( isset( $communes[ (string) $cut ], $change['dropi'] ) ) {
				$communes[ (string) $cut ] = (string) $change['dropi'];
			}
		}

		/**
		 * Filters the commune names sent to Dropi.
		 *
		 * @param array<string, string> $communes CUT code => name in Dropi ('' = cannot be sent).
		 */
		return (array) apply_filters( 'dropi_chile_commune_map', $communes );
	}

	/**
	 * Name in Dropi of a commune, or '' when it cannot be translated (unknown code, or a
	 * commune without a name in Dropi).
	 *
	 * @param string $cut CUT code.
	 */
	public static function commune( string $cut ): string {
		return (string) ( self::communes()[ $cut ] ?? '' );
	}

	/*
	 * Orders.
	 */

	/**
	 * Region and commune of an order's delivery address, in Dropi's format.
	 *
	 * @param WC_Order $order Order.
	 * @return array{state: string, city: string, cut: string}|WP_Error Error codes:
	 *         dropi_chile_commune_unknown, dropi_chile_commune_unmapped, dropi_chile_region_unmapped.
	 */
	public static function order_destination( WC_Order $order ) {
		$cut = Communes::order_cut( $order );
		if ( '' === $cut ) {
			return new WP_Error( 'dropi_chile_commune_unknown', __( 'Dropi: comuna no reconocida.', 'dropi-chile-woocommerce' ) );
		}

		$city = self::commune( $cut );
		if ( '' === $city ) {
			return new WP_Error(
				'dropi_chile_commune_unmapped',
				/* translators: %s: commune name. */
				sprintf( __( 'Dropi: la comuna %s no tiene nombre en Dropi.', 'dropi-chile-woocommerce' ), Communes::name( $cut ) )
			);
		}

		$state = Communes::region_of( $cut );
		$code  = self::region( $state );
		if ( '' === $code ) {
			return new WP_Error(
				'dropi_chile_region_unmapped',
				/* translators: %s: region name. */
				sprintf( __( 'Dropi: la región %s no tiene código en Dropi.', 'dropi-chile-woocommerce' ), Communes::regions()[ $state ]['name'] ?? $state )
			);
		}

		return array(
			'state' => $code,
			'city'  => $city,
			'cut'   => $cut,
		);
	}
}
