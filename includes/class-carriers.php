<?php
/**
 * Dropi's carriers, as the store configures them.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * The carriers the store uses, in the option `dropi_chile_carriers` (Dropi Chile > Ajustes >
 * Transportadoras), by their id in Dropi (`distribution_companies`, the `distributionCompany`
 * of an order): name, whether it is used, how the customer can pay it on delivery, the most
 * it collects per package, the weight its agreed rate covers and what it charges per kg above
 * it (the store's estimate: Dropi's API does not quote overweight, see PLAN.md).
 *
 * Defaults from Dropi Chile's carriers sheet («Información transportadoras Chile», 2025).
 * Once a week (and with «Sincronizar con Dropi») the list is compared with Dropi's
 * `GET distribution_companies`: new carriers are added switched off, for the store to say how
 * they are paid, and those Dropi hides or deletes are switched off. Dropi does not give the
 * ways to pay, the limit to collect nor the agreed weight: they stay as the store set them.
 * Carriers that Dropi quotes and are not in the list are not offered; they are kept in
 * `dropi_chile_carriers_seen` so the settings screen can show them.
 */
final class Carriers {

	const OPTION = 'dropi_chile_carriers';
	const SEEN   = 'dropi_chile_carriers_seen';
	const SYNCED = 'dropi_chile_carriers_synced';

	/**
	 * Ways to pay on delivery.
	 */
	const PAYMENTS = array( 'cash', 'card', 'transfer' );

	/**
	 * Carriers of Dropi Chile (2026-12-16).
	 *
	 * @return array<int, array{name: string, active: bool, cash: bool, card: bool, transfer: bool, cod_max: int, max_kg: float, per_kg: int}>
	 */
	public static function defaults(): array {
		$carrier = static fn( string $name, bool $card, int $cod_max, float $max_kg ): array => array(
			'name'     => $name,
			'active'   => true,
			'cash'     => true,
			'card'     => $card,
			'transfer' => ! $card,
			'cod_max'  => $cod_max,
			'max_kg'   => $max_kg,
			'per_kg'   => 0,
		);
		return array(
			1 => $carrier( 'Blue Express', true, 150000, 3 ),
			2 => $carrier( 'Veloces', true, 100000, 3 ),
			5 => $carrier( 'Starken', true, 150000, 3 ),
			6 => $carrier( 'Wiilog', false, 150000, 10 ),
		);
	}

	/**
	 * All carriers, by Dropi id.
	 *
	 * @return array<int, array{name: string, active: bool, cash: bool, card: bool, transfer: bool, cod_max: int, max_kg: float, per_kg: int}>
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, null );
		return is_array( $saved ) && $saved ? self::clean( $saved ) : self::defaults();
	}

	/**
	 * One carrier, or null when it is not in the list.
	 *
	 * @param int $id Dropi id.
	 * @return array{name: string, active: bool, cash: bool, card: bool, transfer: bool, cod_max: int, max_kg: float, per_kg: int}|null
	 */
	public static function get( int $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	/**
	 * Whether the store uses a carrier.
	 *
	 * @param int $id Dropi id.
	 */
	public static function active( int $id ): bool {
		return (bool) ( self::get( $id )['active'] ?? false );
	}

	/**
	 * Name, or the id when unknown.
	 *
	 * @param int $id Dropi id.
	 */
	public static function name( int $id ): string {
		$carrier = self::get( $id );
		return $carrier ? $carrier['name'] : (string) $id;
	}

	/**
	 * Takes both cash and cards on delivery.
	 *
	 * @param int $id Dropi id.
	 */
	public static function cash_and_card( int $id ): bool {
		$carrier = self::get( $id );
		return $carrier && $carrier['cash'] && $carrier['card'];
	}

	/**
	 * How the customer can pay on delivery: «efectivo o tarjeta», «efectivo o transferencia».
	 *
	 * @param int $id Dropi id.
	 */
	public static function payments( int $id ): string {
		$carrier = self::get( $id );
		if ( ! $carrier ) {
			return '';
		}
		$names = array_filter(
			array(
				$carrier['cash'] ? __( 'efectivo', 'dropi-chile-woocommerce' ) : '',
				$carrier['card'] ? __( 'tarjeta', 'dropi-chile-woocommerce' ) : '',
				$carrier['transfer'] ? __( 'transferencia', 'dropi-chile-woocommerce' ) : '',
			)
		);
		if ( count( $names ) < 2 ) {
			return implode( '', $names );
		}
		$last = array_pop( $names );
		/* translators: 1: payment methods separated by commas, 2: the last one. */
		return sprintf( __( '%1$s o %2$s', 'dropi-chile-woocommerce' ), implode( ', ', $names ), $last );
	}

	/**
	 * Notes a carrier that Dropi quoted and the list does not have.
	 *
	 * @param int    $id   Dropi id.
	 * @param string $name Dropi's name.
	 */
	public static function seen( int $id, string $name ): void {
		$seen = (array) get_option( self::SEEN, array() );
		if ( isset( $seen[ $id ] ) ) {
			return;
		}
		$seen[ $id ] = sanitize_text_field( $name );
		update_option( self::SEEN, $seen, false );
	}

	/**
	 * Carriers Dropi quoted that are not in the list.
	 *
	 * @return array<int, string>
	 */
	public static function unknown(): array {
		return array_diff_key( (array) get_option( self::SEEN, array() ), self::all() );
	}

	/**
	 * Saves the list from the settings screen: one row per carrier; a row without id or name
	 * is dropped.
	 *
	 * @param array<int|string, mixed> $rows Raw rows (unslashed).
	 */
	public static function save( array $rows ): void {
		$list = self::clean( $rows );
		update_option( self::OPTION, $list ? $list : self::defaults(), false );
	}

	/**
	 * Cleans rows: [{id, name, active, cash, card, transfer, cod_max, max_kg, per_kg}] or id => row.
	 *
	 * @param array<int|string, mixed> $rows Rows.
	 * @return array<int, array{name: string, active: bool, cash: bool, card: bool, transfer: bool, cod_max: int, max_kg: float, per_kg: int}>
	 */
	private static function clean( array $rows ): array {
		$list = array();
		foreach ( $rows as $key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id   = absint( $row['id'] ?? $key );
			$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
			if ( ! $id || '' === $name ) {
				continue;
			}
			$list[ $id ] = array(
				'name'     => $name,
				'active'   => ! empty( $row['active'] ),
				'cash'     => ! empty( $row['cash'] ),
				'card'     => ! empty( $row['card'] ),
				'transfer' => ! empty( $row['transfer'] ),
				'cod_max'  => Settings::amount( $row['cod_max'] ?? 0 ),
				'max_kg'   => max( 0.0, (float) str_replace( ',', '.', (string) ( $row['max_kg'] ?? 0 ) ) ),
				'per_kg'   => Settings::amount( $row['per_kg'] ?? 0 ),
			);
		}
		ksort( $list );
		return $list;
	}

	/**
	 * Compares the list with Dropi's carriers, at most once a week unless forced.
	 *
	 * @param bool $force Run even if it ran this week.
	 * @return array{added: string[], off: string[]}|\WP_Error What changed.
	 */
	public static function sync( bool $force = false ) {
		$last = (array) get_option( self::SYNCED, array() );
		if ( ! $force && (int) ( $last['time'] ?? 0 ) > time() - WEEK_IN_SECONDS ) {
			return array(
				'added' => array(),
				'off'   => array(),
			);
		}
		$response = Api::request( 'GET', 'distribution_companies' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$list    = self::all();
		$in      = array();
		$changes = array(
			'added' => array(),
			'off'   => array(),
		);
		foreach ( (array) ( $response['objects'] ?? array() ) as $company ) {
			$id = is_array( $company ) ? absint( $company['id'] ?? 0 ) : 0;
			if ( ! $id || ! empty( $company['deleted_at'] ) || ( isset( $company['is_visible'] ) && ! $company['is_visible'] ) ) {
				continue;
			}
			$in[ $id ] = true;
			if ( ! isset( $list[ $id ] ) ) {
				$list[ $id ]        = array(
					'name'     => ucwords( strtolower( sanitize_text_field( (string) ( $company['name'] ?? $id ) ) ) ),
					'active'   => false,
					'cash'     => true,
					'card'     => false,
					'transfer' => false,
					'cod_max'  => (int) ( $company['max_cod_amount'] ?? 0 ),
					'max_kg'   => 3.0,
					'per_kg'   => 0,
				);
				$changes['added'][] = $list[ $id ]['name'];
			}
		}
		if ( ! $in ) {
			return new \WP_Error( 'dropi_chile_carriers', __( 'Dropi no devolvió couriers.', 'dropi-chile-woocommerce' ) );
		}
		foreach ( $list as $id => $carrier ) {
			if ( ! isset( $in[ $id ] ) && $carrier['active'] ) {
				$list[ $id ]['active'] = false;
				$changes['off'][]      = $carrier['name'];
			}
		}
		ksort( $list );
		update_option( self::OPTION, $list, false );
		update_option(
			self::SYNCED,
			array(
				'time'  => time(),
				'dropi' => array_keys( $in ),
			),
			false
		);
		if ( $changes['added'] || $changes['off'] ) {
			Logger::info( sprintf( 'Couriers: nuevos «%s»; apagados «%s».', implode( ', ', $changes['added'] ), implode( ', ', $changes['off'] ) ) );
		}
		return $changes;
	}

	/**
	 * Whether Dropi listed a carrier in the last sync (true when it never ran).
	 *
	 * @param int $id Dropi id.
	 */
	public static function in_dropi( int $id ): bool {
		$last = (array) get_option( self::SYNCED, array() );
		return empty( $last['dropi'] ) || in_array( $id, (array) $last['dropi'], true );
	}

	/**
	 * When the list was last compared with Dropi (0: never).
	 */
	public static function synced_at(): int {
		return (int) ( ( (array) get_option( self::SYNCED, array() ) )['time'] ?? 0 );
	}
}
