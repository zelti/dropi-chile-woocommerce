<?php
/**
 * Chilean communes: data and the «Comuna» checkout field.
 *
 * @package DropiChile
 */

namespace DropiChile;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use WC_Order;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a «Comuna» select after WooCommerce's own region field, in the block checkout and in
 * the classic one. WooCommerce's regions (CL-RM, CL-VS…) are left as they are.
 *
 * The select's values are CUT codes (Código Único Territorial). On checkout the commune's
 * name is copied to the order's city field (hidden in the form for Chile), so the order reads
 * as usual in the admin and in e-mails, and the CUT code of the delivery address is stored in
 * the order meta `_dropi_chile_commune_cut`.
 *
 * With the field turned off (filter `dropi_chile_commune_field_enabled`, for stores that already
 * have a commune field), the CUT code is still stored, recognised from the city text.
 */
final class Communes {

	const COUNTRY            = 'CL';
	const ORDER_META         = '_dropi_chile_commune_cut';
	const BLOCK_FIELD_PREFIX = 'dropi-chile/commune-';
	const CLASSIC_FIELD      = 'dropi_chile_commune';
	const SCRIPT_HANDLE      = 'dropi-chile-classic-checkout';

	/**
	 * Parsed data file, loaded once per request.
	 *
	 * @var array<string, array{name: string, communes: array<string, string>}>|null
	 */
	private static ?array $regions = null;

	/**
	 * Hooks. The field itself is set up on `woocommerce_init`, when every plugin has had the
	 * chance to turn it off.
	 */
	public static function init(): void {
		add_action( 'woocommerce_init', array( __CLASS__, 'setup_field' ) );

		// The CUT code is stored with or without the field, after any plugin that fills the city.
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'store_cut' ), 20 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'store_cut' ), 20 );
	}

	/**
	 * Whether the plugin adds its own «Comuna» field.
	 */
	public static function field_enabled(): bool {
		/**
		 * Filters whether the «Comuna» field is added to the checkout.
		 *
		 * Return false when the store already has a commune field that writes the commune's
		 * name to the city: the plugin then recognises the commune from that text.
		 *
		 * @param bool $enabled The «Campo Comuna» setting (on by default).
		 */
		return (bool) apply_filters( 'dropi_chile_commune_field_enabled', (bool) Settings::get( 'commune_field' ) );
	}

	/**
	 * Registers the field and its hooks, unless it is turned off.
	 */
	public static function setup_field(): void {
		if ( ! self::field_enabled() ) {
			return;
		}

		add_filter( 'woocommerce_get_country_locale', array( __CLASS__, 'locale' ) );

		// Block checkout.
		self::register_block_fields();
		add_action( 'woocommerce_blocks_validate_location_address_fields', array( __CLASS__, 'validate_block_address' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'update_block_order' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'drop_empty_block_fields' ) );

		// Classic checkout.
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'classic_fields' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'classic_script' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'update_classic_order' ), 10, 2 );
	}

	/*
	 * Data.
	 */

	/**
	 * Regions keyed by WooCommerce state code (CL-RM…), north to south, with their communes
	 * keyed by CUT code.
	 *
	 * @return array<string, array{name: string, communes: array<string, string>}>
	 */
	public static function regions(): array {
		if ( null === self::$regions ) {
			self::$regions = array();
			$json          = file_get_contents( DROPI_CHILE_DIR . 'data/regions-communes.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file shipped with the plugin.
			$data          = json_decode( (string) $json, true );

			foreach ( $data['regions'] ?? array() as $region ) {
				self::$regions[ $region['code'] ] = array(
					'name'     => $region['name'],
					'communes' => array_column( $region['comunas'], 1, 0 ),
				);
			}
		}

		return self::$regions;
	}

	/**
	 * Communes of a region, CUT code => name.
	 *
	 * @param string $state WooCommerce state code, e.g. CL-RM.
	 * @return array<string, string>
	 */
	public static function of_region( string $state ): array {
		return self::regions()[ $state ]['communes'] ?? array();
	}

	/**
	 * Whether a CUT code belongs to a region.
	 *
	 * @param string $state WooCommerce state code.
	 * @param string $cut   CUT code.
	 */
	public static function in_region( string $state, string $cut ): bool {
		return '' !== $cut && isset( self::of_region( $state )[ $cut ] );
	}

	/**
	 * Name of a commune, or '' when the code is not known.
	 *
	 * @param string $cut CUT code.
	 */
	public static function name( string $cut ): string {
		foreach ( self::regions() as $region ) {
			if ( isset( $region['communes'][ $cut ] ) ) {
				return $region['communes'][ $cut ];
			}
		}
		return '';
	}

	/**
	 * State code of the region a commune belongs to, or ''.
	 *
	 * @param string $cut CUT code.
	 */
	public static function region_of( string $cut ): string {
		foreach ( self::regions() as $state => $region ) {
			if ( isset( $region['communes'][ $cut ] ) ) {
				return $state;
			}
		}
		return '';
	}

	/**
	 * A name reduced to capital letters and digits: no accents, spaces, apostrophes or hyphens.
	 * «O'Higgins» and «OHIGGINS», «Llay-Llay» and «LLAY LLAY» give the same result.
	 *
	 * @param string $name Commune name as typed or stored.
	 */
	public static function normalize( string $name ): string {
		return (string) preg_replace( '/[^A-Z0-9]/', '', strtoupper( remove_accents( wp_strip_all_tags( $name ) ) ) );
	}

	/**
	 * CUT code of a commune given by name, or '' when it is not recognised. Both the official
	 * name and the name in Dropi are accepted («La Calera» and «CALERA»).
	 *
	 * @param string $name  Commune name, in any case, with or without accents.
	 * @param string $state WooCommerce state code. When empty or unknown every region is
	 *                      searched, and only a name found once is accepted.
	 */
	public static function cut_from_name( string $name, string $state = '' ): string {
		$key = self::normalize( $name );
		if ( '' === $key ) {
			return '';
		}

		$regions = isset( self::regions()[ $state ] ) ? array( self::regions()[ $state ] ) : self::regions();
		$dropi   = Dropi_Map::communes();
		$found   = array();
		foreach ( $regions as $region ) {
			foreach ( $region['communes'] as $cut => $commune ) {
				$cut = (string) $cut;
				if ( self::normalize( $commune ) === $key || self::normalize( $dropi[ $cut ] ?? '' ) === $key ) {
					$found[] = $cut;
				}
			}
		}

		return 1 === count( $found ) ? $found[0] : '';
	}

	/**
	 * CUT code of an order's delivery commune: the stored one, or else recognised from the
	 * city of the shipping address (the billing one when there is no shipping address).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_cut( WC_Order $order ): string {
		$cut = (string) $order->get_meta( self::ORDER_META );
		if ( '' !== self::name( $cut ) ) {
			return $cut;
		}
		return self::cut_from_address( $order );
	}

	/**
	 * Stores the CUT code of the delivery commune in the order (or removes a stale one).
	 * Runs on both checkouts, with or without the plugin's field.
	 *
	 * @param WC_Order $order Order being placed. Saved by WooCommerce afterwards.
	 */
	public static function store_cut( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$cut = self::cut_from_address( $order );
		if ( '' !== $cut ) {
			$order->update_meta_data( self::ORDER_META, $cut );
		} else {
			$order->delete_meta_data( self::ORDER_META );
		}
	}

	/**
	 * CUT code recognised from the delivery address's city and region.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function cut_from_address( WC_Order $order ): string {
		$group = $order->has_shipping_address() ? 'shipping' : 'billing';
		if ( self::COUNTRY !== $order->{"get_{$group}_country"}() ) {
			return '';
		}
		return self::cut_from_name( (string) $order->{"get_{$group}_city"}(), (string) $order->{"get_{$group}_state"}() );
	}

	/*
	 * Native fields.
	 */

	/**
	 * For Chile the city is hidden (the commune fills it) and the commune goes right after
	 * the region.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $locale Locale by country.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function locale( $locale ) {
		$state_priority = (int) ( $locale[ self::COUNTRY ]['state']['priority'] ?? 80 );

		$locale[ self::COUNTRY ]['city'] = array_merge(
			$locale[ self::COUNTRY ]['city'] ?? array(),
			array(
				'hidden'   => true,
				'required' => false,
			)
		);

		foreach ( array_keys( self::regions() ) as $state ) {
			$locale[ self::COUNTRY ][ self::block_field( $state ) ] = array( 'priority' => $state_priority + 1 );
		}

		return $locale;
	}

	/*
	 * Block checkout.
	 */

	/**
	 * Additional field id of a region's commune select (dropi-chile/commune-rm).
	 *
	 * @param string $state WooCommerce state code, e.g. CL-RM.
	 */
	public static function block_field( string $state ): string {
		return self::BLOCK_FIELD_PREFIX . strtolower( substr( $state, 3 ) );
	}

	/**
	 * Registers one commune select per region. The block checkout has no dependent selects:
	 * each one is shown, and required, only while its region is chosen (JSON Schema rules).
	 */
	private static function register_block_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		foreach ( self::regions() as $state => $region ) {
			$options = array();
			foreach ( $region['communes'] as $cut => $name ) {
				$options[] = array(
					'value' => (string) $cut,
					'label' => $name,
				);
			}

			$is_region = array(
				'type'       => 'object',
				'properties' => array(
					'customer' => array(
						'properties' => array(
							'address' => array(
								'properties' => array(
									'state' => array( 'const' => $state ),
								),
							),
						),
					),
				),
			);

			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => self::block_field( $state ),
					'label'                      => __( 'Comuna', 'dropi-chile-woocommerce' ),
					'location'                   => 'address',
					'type'                       => 'select',
					'options'                    => $options,
					'placeholder'                => __( 'Elige tu comuna', 'dropi-chile-woocommerce' ),
					'required'                   => $is_region,
					'hidden'                     => array( 'not' => $is_region ),
					'show_in_order_confirmation' => false,
					'attributes'                 => array( 'autocomplete' => 'address-level2' ),
				)
			);
		}
	}

	/**
	 * Server-side check: the commune belongs to the chosen region.
	 *
	 * @param WP_Error             $errors Errors to add to.
	 * @param array<string, mixed> $fields Address fields, native and additional.
	 * @param string               $group  shipping or billing.
	 */
	public static function validate_block_address( $errors, $fields, $group ): void {
		$state = (string) ( $fields['state'] ?? '' );
		if ( self::COUNTRY !== ( $fields['country'] ?? '' ) || ! isset( self::regions()[ $state ] ) ) {
			return;
		}

		$cut = (string) ( $fields[ self::block_field( $state ) ] ?? '' );
		if ( '' !== $cut && ! self::in_region( $state, $cut ) ) {
			$errors->add( 'dropi_chile_commune', __( 'La comuna elegida no pertenece a la región.', 'dropi-chile-woocommerce' ) );
		}

		unset( $group );
	}

	/**
	 * Copies the chosen commune's name to the order's city.
	 *
	 * @param WC_Order        $order   Order being placed.
	 * @param WP_REST_Request $request Checkout request.
	 */
	public static function update_block_order( $order, $request ): void {
		foreach ( array( 'shipping', 'billing' ) as $group ) {
			$address = (array) $request->get_param( $group . '_address' );
			$country = (string) ( $address['country'] ?? $order->{"get_{$group}_country"}() );
			$state   = (string) ( $address['state'] ?? $order->{"get_{$group}_state"}() );
			if ( self::COUNTRY !== $country || ! isset( self::regions()[ $state ] ) ) {
				continue;
			}

			$cut = (string) ( $address[ self::block_field( $state ) ] ?? '' );
			if ( '' === $cut ) {
				$cut = (string) self::checkout_fields()->get_field_from_object( self::block_field( $state ), $order, $group );
			}
			if ( self::in_region( $state, $cut ) ) {
				$order->{"set_{$group}_city"}( self::name( $cut ) );
			}
		}
	}

	/**
	 * Keeps only the chosen region's select on the order: the other fifteen were hidden and
	 * saved empty.
	 *
	 * @param WC_Order $order Placed order.
	 */
	public static function drop_empty_block_fields( $order ): void {
		$changed = false;
		foreach ( $order->get_meta_data() as $meta ) {
			if ( str_contains( $meta->key, self::BLOCK_FIELD_PREFIX ) && '' === (string) $meta->value ) {
				$order->delete_meta_data( $meta->key );
				$changed = true;
			}
		}
		if ( $changed ) {
			$order->save();
		}
	}

	/**
	 * The additional checkout fields service.
	 */
	private static function checkout_fields(): CheckoutFields {
		return Package::container()->get( CheckoutFields::class );
	}

	/*
	 * Classic checkout.
	 */

	/**
	 * Adds the commune select after the region, to the billing and shipping addresses. Its
	 * options are the current region's communes; the script refreshes them when the region
	 * changes, and hides the field for other countries.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $fields Checkout fields by fieldset.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function classic_fields( $fields ) {
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			if ( ! isset( $fields[ $group ] ) ) {
				continue;
			}

			$state   = function_exists( 'WC' ) && WC()->checkout() ? (string) WC()->checkout()->get_value( $group . '_state' ) : '';
			$options = array( '' => __( 'Elige tu comuna', 'dropi-chile-woocommerce' ) ) + self::of_region( $state );

			$fields[ $group ][ $group . '_' . self::CLASSIC_FIELD ] = array(
				'type'         => 'select',
				'label'        => __( 'Comuna', 'dropi-chile-woocommerce' ),
				'options'      => $options,
				'required'     => false, // Required for Chile only: checked in validate_classic().
				'class'        => array( 'form-row-wide', 'address-field' ),
				'autocomplete' => 'address-level2',
				'priority'     => (int) ( $fields[ $group ][ $group . '_state' ]['priority'] ?? 80 ) + 1,
			);
		}

		return $fields;
	}

	/**
	 * Script that fills the commune select with the chosen region's communes.
	 */
	public static function classic_script(): void {
		if ( ! is_checkout() || is_wc_endpoint_url() || has_block( 'woocommerce/checkout' ) ) {
			return;
		}

		$communes = array();
		foreach ( self::regions() as $state => $region ) {
			foreach ( $region['communes'] as $cut => $name ) {
				$communes[ $state ][] = array( (string) $cut, $name );
			}
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			DROPI_CHILE_URL . 'assets/js/classic-checkout.js',
			array( 'jquery' ),
			DROPI_CHILE_VERSION,
			array( 'in_footer' => true )
		);
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.dropiChileCommunes = ' . wp_json_encode(
				array(
					'country'     => self::COUNTRY,
					'field'       => self::CLASSIC_FIELD,
					'placeholder' => __( 'Elige tu comuna', 'dropi-chile-woocommerce' ),
					'regions'     => $communes,
				),
				JSON_HEX_TAG | JSON_UNESCAPED_UNICODE
			) . ';',
			'before'
		);
	}

	/**
	 * Groups of the classic checkout that carry the delivery address: billing, plus shipping
	 * when a different shipping address was given (otherwise WooCommerce copies billing).
	 *
	 * @param array<string, mixed> $data Posted checkout data.
	 * @return string[]
	 */
	private static function classic_groups( array $data ): array {
		$groups = array( 'billing' );
		if ( ! empty( $data['ship_to_different_address'] ) && WC()->cart && WC()->cart->needs_shipping_address() ) {
			$groups[] = 'shipping';
		}
		return $groups;
	}

	/**
	 * For Chile the commune is required and must belong to the region.
	 *
	 * @param array<string, mixed> $data   Posted checkout data.
	 * @param WP_Error             $errors Errors to add to.
	 */
	public static function validate_classic( $data, $errors ): void {
		foreach ( self::classic_groups( (array) $data ) as $group ) {
			$state = (string) ( $data[ $group . '_state' ] ?? '' );
			if ( self::COUNTRY !== ( $data[ $group . '_country' ] ?? '' ) || ! isset( self::regions()[ $state ] ) ) {
				continue;
			}

			$key = $group . '_' . self::CLASSIC_FIELD;
			$cut = (string) ( $data[ $key ] ?? '' );
			if ( '' === $cut ) {
				$message = 'shipping' === $group
					? __( 'Elige la comuna de la dirección de envío.', 'dropi-chile-woocommerce' )
					: __( 'Elige tu comuna.', 'dropi-chile-woocommerce' );
				$errors->add( $key . '_required', $message, array( 'id' => $key ) );
			} elseif ( ! self::in_region( $state, $cut ) ) {
				$errors->add( $key . '_validation', __( 'La comuna elegida no pertenece a la región.', 'dropi-chile-woocommerce' ), array( 'id' => $key ) );
			}
		}
	}

	/**
	 * Copies the chosen commune's name to the order's city. The select's own value is not
	 * kept as order meta: the CUT code is stored once, by store_cut().
	 *
	 * @param WC_Order             $order Order being created.
	 * @param array<string, mixed> $data  Posted checkout data.
	 */
	public static function update_classic_order( $order, $data ): void {
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			$key   = $group . '_' . self::CLASSIC_FIELD;
			$state = (string) ( $data[ $group . '_state' ] ?? '' );
			$cut   = (string) ( $data[ $key ] ?? '' );

			if ( self::COUNTRY === ( $data[ $group . '_country' ] ?? '' ) && self::in_region( $state, $cut ) ) {
				$order->{"set_{$group}_city"}( self::name( $cut ) );
			}
			$order->delete_meta_data( '_' . $key );
		}
	}
}
