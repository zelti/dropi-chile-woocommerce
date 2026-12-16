<?php
/**
 * Prices and margins.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * Margin is profit over the sale price: (price − cost − estimated shipping) / price. Prices
 * are whole pesos with VAT included; VAT is not taken into account in the margin.
 */
final class Pricing {

	/**
	 * Minimum margin, as a fraction (0.30).
	 */
	public static function min_margin(): float {
		return min( 0.9, max( 0, (int) Settings::get( 'min_margin' ) / 100 ) );
	}

	/**
	 * Estimated shipping that Dropi charges per supplier.
	 */
	public static function shipping(): int {
		return (int) Settings::get( 'shipping_estimate' );
	}

	/**
	 * Lowest price that keeps the minimum margin.
	 *
	 * @param int $cost Dropi cost.
	 */
	public static function min_price( int $cost ): int {
		return (int) ceil( ( $cost + self::shipping() ) / ( 1 - self::min_margin() ) );
	}

	/**
	 * Price suggested on import: the minimum price rounded up to end in 990.
	 *
	 * @param int $cost Dropi cost.
	 */
	public static function initial_price( int $cost ): int {
		return self::round_990( self::min_price( $cost ) );
	}

	/**
	 * Smallest price ending in 990 that is not below the given one (12.345 → 12.990).
	 *
	 * @param int $price Price.
	 */
	public static function round_990( int $price ): int {
		return max( 990, (int) ceil( ( $price + 10 ) / 1000 ) * 1000 - 10 );
	}

	/**
	 * Real margin of a price, as a fraction, or null without a price.
	 *
	 * @param float $price Sale price.
	 * @param int   $cost  Dropi cost.
	 */
	public static function margin( float $price, int $cost ): ?float {
		if ( $price <= 0 ) {
			return null;
		}
		return ( $price - $cost - self::shipping() ) / $price;
	}

	/**
	 * A margin as «32 %».
	 *
	 * @param float|null $margin Fraction.
	 */
	public static function format_margin( ?float $margin ): string {
		return null === $margin ? '—' : number_format_i18n( $margin * 100, 0 ) . ' %';
	}

	/**
	 * Lowest Dropi cost and margin of an imported product (all its variations).
	 *
	 * @param \WC_Product $product Product.
	 * @return array{cost: int|null, varies: bool, margin: float|null}
	 */
	public static function summary( \WC_Product $product ): array {
		$items   = $product->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $product->get_children() ) ) : array( $product );
		$costs   = array();
		$margins = array();
		foreach ( $items as $item ) {
			$cost    = (int) $item->get_meta( Importer::META_COST );
			$costs[] = $cost;
			$margin  = self::margin( (float) $item->get_price(), $cost );
			if ( null !== $margin ) {
				$margins[] = $margin;
			}
		}
		return array(
			'cost'   => $costs ? min( $costs ) : null,
			'varies' => count( array_unique( $costs ) ) > 1,
			'margin' => $margins ? min( $margins ) : null,
		);
	}
}
