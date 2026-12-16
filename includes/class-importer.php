<?php
/**
 * Import of Dropi products as drafts.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Data_Exception;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a WooCommerce product from a Dropi product, always as a draft, with the original
 * description, SKU, photos, weight, stock and variations, in the store category chosen.
 * Importing the same Dropi product again updates it: Dropi's data (cost, stock, weight,
 * supplier, missing photos and variations) is refreshed and the store's own (name,
 * description, price, category, status) is kept.
 *
 * Field names of Dropi's products are read only in normalize(); checked against the API on
 * 2026-12-15. Dropi's integration API does not send the weight: the store enters it.
 */
final class Importer {

	const META_ID            = '_dropi_chile_id';
	const META_VARIATION_ID  = '_dropi_chile_variation_id';
	const META_SUPPLIER_ID   = '_dropi_chile_supplier_id';
	const META_SUPPLIER_NAME = '_dropi_chile_supplier_name';
	const META_SUPPLIER_SKU  = '_dropi_chile_supplier_sku';
	const META_WAREHOUSE_ID  = '_dropi_chile_warehouse_id';
	const META_COST          = '_dropi_chile_cost';
	const META_SUGGESTED     = '_dropi_chile_suggested_price';
	const META_WEIGHT        = '_dropi_chile_weight';
	const META_SYNCED        = '_dropi_chile_synced';
	const META_PHOTO_ERRORS  = '_dropi_chile_photo_errors';
	const META_LOG           = '_dropi_chile_log';
	const META_PHOTO_URL     = '_dropi_chile_photo_url';

	const IMAGE_BASE  = 'https://d39ru7awumhhs2.cloudfront.net/';
	const FILES_BASE  = 'https://api.dropi.cl/';
	const LOG_ENTRIES = 30;

	/*
	 * Dropi data.
	 */

	/**
	 * A Dropi product (from products/index or products/v2) in the plugin's own shape.
	 *
	 * @param array<string, mixed> $raw Product as Dropi sends it.
	 * @return array{id: int, name: string, description: string, sku: string, type: string, cost: int, suggested: int, stock: int, weight: float|null, supplier_id: int, supplier_name: string, warehouse_id: int, warehouse_name: string, warehouse_city: string, photos: array<int, array{id: string, url: string, main: bool, variation: int}>, categories: string[], variations: array<int, array{id: int, sku: string, cost: int, suggested: int, stock: int, attributes: array<string, string>}>}
	 */
	public static function normalize( array $raw ): array {
		$warehouses = is_array( $raw['warehouse_product'] ?? null ) ? $raw['warehouse_product'] : array();
		$user       = is_array( $raw['user'] ?? null ) ? $raw['user'] : array();

		$variations = array();
		foreach ( (array) ( $raw['variations'] ?? array() ) as $variation ) {
			if ( ! is_array( $variation ) || empty( $variation['id'] ) ) {
				continue;
			}
			$attributes = array();
			foreach ( (array) ( $variation['attribute_values'] ?? array() ) as $attribute ) {
				$name = sanitize_text_field( (string) ( $attribute['attribute']['description'] ?? $attribute['attribute_name'] ?? $attribute['name'] ?? '' ) );
				if ( '' !== $name ) {
					$attributes[ $name ] = sanitize_text_field( (string) ( $attribute['value'] ?? '' ) );
				}
			}
			$variations[] = array(
				'id'         => (int) $variation['id'],
				'sku'        => sanitize_text_field( (string) ( $variation['sku'] ?? '' ) ),
				'cost'       => (int) round( (float) ( $variation['sale_price'] ?? $raw['sale_price'] ?? 0 ) ),
				'suggested'  => (int) round( (float) ( $variation['suggested_price'] ?? $raw['suggested_price'] ?? 0 ) ),
				'stock'      => self::stock( $variation, 'warehouse_product_variation' ),
				'attributes' => $attributes,
			);
		}

		$photos = array();
		foreach ( (array) ( $raw['photos'] ?? $raw['gallery'] ?? array() ) as $photo ) {
			$url = self::photo_url( is_array( $photo ) ? $photo : array() );
			if ( '' !== $url ) {
				$photos[] = array(
					'id'        => (string) ( $photo['id'] ?? md5( $url ) ),
					'url'       => $url,
					'main'      => ! empty( $photo['main'] ),
					'variation' => (int) ( $photo['variation_id'] ?? 0 ),
				);
			}
		}
		// The main photo first: it becomes the product image.
		usort( $photos, static fn( $a, $b ) => (int) $b['main'] <=> (int) $a['main'] );

		$weight = $raw['weight'] ?? null;
		$cost   = (int) round( (float) ( $raw['sale_price'] ?? 0 ) );
		if ( $variations && $cost <= 0 ) {
			$cost = max( array_column( $variations, 'cost' ) ); // Variable products carry the cost in each variation.
		}

		return array(
			'id'             => (int) ( $raw['id'] ?? 0 ),
			'name'           => sanitize_text_field( (string) ( $raw['name'] ?? '' ) ),
			'description'    => wp_kses_post( (string) ( $raw['description'] ?? '' ) ),
			'sku'            => sanitize_text_field( (string) ( $raw['sku'] ?? '' ) ),
			'type'           => ( 'VARIABLE' === strtoupper( (string) ( $raw['type'] ?? '' ) ) && $variations ) ? 'variable' : 'simple',
			'cost'           => $cost,
			'suggested'      => (int) round( (float) ( $raw['suggested_price'] ?? 0 ) ),
			'stock'          => self::stock( $raw, 'warehouse_product' ),
			'weight'         => is_numeric( $weight ) && (float) $weight > 0 ? (float) $weight : null,
			'supplier_id'    => (int) ( $user['id'] ?? $raw['user_id'] ?? 0 ),
			'supplier_name'  => sanitize_text_field( (string) ( $user['store_name'] ?? $user['name'] ?? '' ) ),
			'warehouse_id'   => (int) ( $warehouses[0]['warehouse_id'] ?? $warehouses[0]['warehouse']['id'] ?? $raw['warehouse_id'] ?? 0 ),
			// products/index sends the warehouse with its city; products/v2 only its name.
			'warehouse_name' => sanitize_text_field( (string) ( $warehouses[0]['warehouse']['name'] ?? $raw['warehouses'][0]['name'] ?? '' ) ),
			'warehouse_city' => sanitize_text_field( (string) ( $warehouses[0]['warehouse']['city']['name'] ?? '' ) ),
			'photos'         => $photos,
			'categories'     => array_values( array_filter( array_map( static fn( $c ) => sanitize_text_field( (string) ( is_array( $c ) ? ( $c['name'] ?? '' ) : $c ) ), (array) ( $raw['categories'] ?? array() ) ) ) ),
			'variations'     => $variations,
		);
	}

	/**
	 * Stock: the sum of the warehouses when Dropi lists them, else the `stock` field.
	 *
	 * @param array<string, mixed> $item Product or variation.
	 * @param string               $key  Key of the per-warehouse list.
	 */
	private static function stock( array $item, string $key ): int {
		if ( ! empty( $item[ $key ] ) && is_array( $item[ $key ] ) ) {
			return (int) array_sum( array_map( static fn( $w ) => (int) ( is_array( $w ) ? ( $w['stock'] ?? 0 ) : 0 ), $item[ $key ] ) );
		}
		return max( 0, (int) ( $item['stock'] ?? 0 ) );
	}

	/**
	 * Full URL of a Dropi photo.
	 *
	 * @param array<string, mixed> $photo Photo as Dropi sends it.
	 */
	private static function photo_url( array $photo ): string {
		$path = (string) ( $photo['urlS3'] ?? '' );
		$base = self::IMAGE_BASE;
		if ( '' === $path ) {
			$path = (string) ( $photo['url'] ?? '' );
			$base = self::FILES_BASE;
		}
		if ( '' === $path ) {
			return '';
		}
		$url = preg_match( '#^https://#i', $path ) ? $path : $base . ltrim( $path, '/' );
		return (string) esc_url_raw( $url, array( 'https' ) );
	}

	/*
	 * Store data.
	 */

	/**
	 * WooCommerce product imported from a Dropi product, or 0.
	 *
	 * @param int $dropi_id Dropi product id.
	 */
	public static function find( int $dropi_id ): int {
		if ( $dropi_id <= 0 ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One lookup per import.
				'meta_value'     => (string) $dropi_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Dropi ids already imported, Dropi id => product id, among the given ones.
	 *
	 * @param int[] $dropi_ids Dropi product ids.
	 * @return array<int, int>
	 */
	public static function find_many( array $dropi_ids ): array {
		$dropi_ids = array_values( array_filter( array_map( 'intval', $dropi_ids ) ) );
		if ( ! $dropi_ids ) {
			return array();
		}
		$ids   = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'posts_per_page' => count( $dropi_ids ),
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One query per catalog page.
					array(
						'key'     => self::META_ID,
						'value'   => array_map( 'strval', $dropi_ids ),
						'compare' => 'IN',
					),
				),
			)
		);
		$found = array();
		foreach ( $ids as $id ) {
			$found[ (int) get_post_meta( $id, self::META_ID, true ) ] = (int) $id;
		}
		return $found;
	}

	/**
	 * Adds an entry to a product's Dropi log (shown in its «Dropi Chile» box) and to the
	 * WooCommerce log.
	 *
	 * @param int    $product_id Product id.
	 * @param string $level      info, warning or error.
	 * @param string $message    Message.
	 */
	public static function product_log( int $product_id, string $level, string $message ): void {
		$log   = (array) get_post_meta( $product_id, self::META_LOG, true );
		$log[] = array(
			'time'    => time(),
			'level'   => $level,
			'message' => Logger::redact( $message ),
		);
		update_post_meta( $product_id, self::META_LOG, array_slice( array_filter( $log ), -self::LOG_ENTRIES ) );
		Logger::log( $level, sprintf( 'Producto %d: %s', $product_id, $message ) );
	}

	/*
	 * Import.
	 */

	/**
	 * Imports or updates a product.
	 *
	 * @param array<string, mixed> $raw         Product from products/v2/{id}.
	 * @param int                  $category_id Store category (new products).
	 * @param int                  $price       Sale price (new products and new variations).
	 * @return int|WP_Error Product id.
	 */
	public static function import( array $raw, int $category_id, int $price ) {
		$data = self::normalize( $raw );
		if ( $data['id'] <= 0 || '' === $data['name'] ) {
			return new WP_Error( 'dropi_chile_import', __( 'El producto de Dropi no trae id o nombre.', 'dropi-chile-woocommerce' ) );
		}

		$existing = self::find( $data['id'] );
		$product  = $existing ? wc_get_product( $existing ) : null;

		if ( $product && ( 'variable' === $data['type'] ) !== $product->is_type( 'variable' ) ) {
			return new WP_Error( 'dropi_chile_import', __( 'El producto cambió de tipo en Dropi (simple o con variaciones). Bórralo de la tienda y vuelve a importarlo.', 'dropi-chile-woocommerce' ) );
		}

		if ( ! $product ) {
			if ( $price <= 0 ) {
				return new WP_Error( 'dropi_chile_import', __( 'Falta el precio de venta.', 'dropi-chile-woocommerce' ) );
			}
			$term = get_term( $category_id, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) || (int) get_option( 'default_product_cat' ) === $category_id ) {
				return new WP_Error( 'dropi_chile_import', __( 'Elige una categoría de la tienda (no «Sin categorizar»).', 'dropi-chile-woocommerce' ) );
			}

			$product = 'variable' === $data['type'] ? new WC_Product_Variable() : new WC_Product_Simple();
			$product->set_name( $data['name'] );
			$product->set_description( $data['description'] );
			$product->set_status( 'draft' );
			$product->set_category_ids( array( $category_id ) );
			if ( 'simple' === $data['type'] ) {
				$product->set_regular_price( (string) $price );
			}
		}

		$is_new = ! $product->get_id();
		$notes  = array();

		$product->update_meta_data( self::META_SUPPLIER_SKU, $data['sku'] );
		$sku = self::sku( $data['sku'], $data['id'] );
		if ( '' !== $sku && '' === $product->get_sku() ) {
			try {
				$product->set_sku( $sku );
			} catch ( WC_Data_Exception $e ) {
				/* translators: %s: SKU. */
				$notes[] = sprintf( __( 'El SKU %s ya lo usa otro producto: quedó sin SKU.', 'dropi-chile-woocommerce' ), $sku );
			}
		}

		if ( 'simple' === $data['type'] ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( $data['stock'] );
		}
		if ( null !== $data['weight'] ) {
			$product->set_weight( (string) wc_get_weight( $data['weight'], (string) get_option( 'woocommerce_weight_unit', 'kg' ), 'kg' ) );
		} else {
			$notes[] = __( 'Dropi no informa el peso: complétalo antes de publicar.', 'dropi-chile-woocommerce' );
		}

		$product->update_meta_data( self::META_ID, (string) $data['id'] );
		$product->update_meta_data( self::META_SUPPLIER_ID, (string) $data['supplier_id'] );
		if ( '' !== $data['supplier_name'] ) { // products/v2 only sends the supplier's id.
			$product->update_meta_data( self::META_SUPPLIER_NAME, $data['supplier_name'] );
		}
		$product->update_meta_data( self::META_WAREHOUSE_ID, (string) $data['warehouse_id'] );
		$product->update_meta_data( self::META_COST, (string) $data['cost'] );
		$product->update_meta_data( self::META_SUGGESTED, (string) $data['suggested'] );
		$product->update_meta_data( self::META_WEIGHT, null === $data['weight'] ? '' : (string) $data['weight'] );
		$product->update_meta_data( self::META_SYNCED, (string) time() );

		if ( 'variable' === $data['type'] ) {
			$product->set_attributes( self::attributes( $data['variations'], $product ) );
		}

		$product_id = $product->save();
		if ( class_exists( Warehouses::class ) ) {
			Warehouses::assign_dropi( $product_id, $data['warehouse_id'], $data['warehouse_name'], $data['warehouse_city'] );
		}

		if ( 'variable' === $data['type'] ) {
			self::save_variations( $product_id, $data['id'], $data['variations'], $price );
			WC_Product_Variable::sync( $product_id );
		}

		$photos = self::save_photos( $product_id, $data['photos'] );
		if ( 'variable' === $data['type'] ) {
			self::set_variation_photos( $product_id, $data['photos'], $photos['by_url'] );
		}
		if ( $photos['failed'] ) {
			/* translators: 1: photos that failed, 2: photos in Dropi. */
			$notes[] = sprintf( __( 'No se pudieron descargar %1$d de %2$d fotos.', 'dropi-chile-woocommerce' ), $photos['failed'], count( $data['photos'] ) );
		}

		self::product_log(
			$product_id,
			'info',
			sprintf(
				$is_new
					/* translators: 1: Dropi id, 2: cost. */
					? __( 'Importado desde Dropi (id %1$d) como borrador. Costo $%2$s.', 'dropi-chile-woocommerce' )
					/* translators: 1: Dropi id, 2: cost. */
					: __( 'Actualizado desde Dropi (id %1$d). Costo $%2$s.', 'dropi-chile-woocommerce' ),
				$data['id'],
				number_format_i18n( $data['cost'] )
			)
		);
		foreach ( $notes as $note ) {
			self::product_log( $product_id, 'warning', $note );
		}

		return $product_id;
	}

	/**
	 * Custom attributes of a variable product, from its variations (the store's own values
	 * for attributes it already has are kept and extended).
	 *
	 * @param array<int, array<string, mixed>> $variations Normalized variations.
	 * @param WC_Product                       $product    Product.
	 * @return WC_Product_Attribute[]
	 */
	private static function attributes( array $variations, WC_Product $product ): array {
		$values = array();
		foreach ( $variations as $variation ) {
			foreach ( $variation['attributes'] as $name => $value ) {
				$values[ $name ][ $value ] = true;
			}
		}

		$attributes = $product->get_attributes();
		$position   = count( $attributes );
		foreach ( $values as $name => $options ) {
			$key = sanitize_title( $name );
			// A copy: WooCommerce only saves attributes when it sees a different object.
			$attribute = isset( $attributes[ $key ] ) && $attributes[ $key ] instanceof WC_Product_Attribute ? clone $attributes[ $key ] : null;
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				$attribute = new WC_Product_Attribute();
				$attribute->set_id( 0 );
				$attribute->set_name( $name );
				$attribute->set_position( $position++ );
				$attribute->set_visible( true );
				$attribute->set_variation( true );
			}
			$attribute->set_options( array_values( array_unique( array_merge( $attribute->get_options(), array_keys( $options ) ) ) ) );
			$attributes[ $key ] = $attribute;
		}

		return $attributes;
	}

	/**
	 * SKU for the store: with a prefix in the settings, the prefix and the Dropi id (and the
	 * variation's, «CC-210559-88»), which never clash; without one, the supplier's SKU.
	 *
	 * @param string $supplier_sku Supplier's SKU.
	 * @param int    $dropi_id     Dropi product id.
	 * @param int    $variation_id Dropi variation id, 0 for the product.
	 */
	public static function sku( string $supplier_sku, int $dropi_id, int $variation_id = 0 ): string {
		$prefix = (string) Settings::get( 'sku_prefix' );
		if ( '' === $prefix || ! $dropi_id ) {
			return $supplier_sku;
		}
		return $prefix . $dropi_id . ( $variation_id ? '-' . $variation_id : '' );
	}

	/**
	 * Creates or updates the variations, matched by their Dropi id.
	 *
	 * @param int                              $product_id Parent product.
	 * @param int                              $dropi_id   Dropi product id.
	 * @param array<int, array<string, mixed>> $variations Normalized variations.
	 * @param int                              $price      Price for new variations.
	 */
	private static function save_variations( int $product_id, int $dropi_id, array $variations, int $price ): void {
		$existing = array();
		foreach ( wc_get_products(
			array(
				'parent' => $product_id,
				'type'   => 'variation',
				'limit'  => -1,
				'status' => array( 'private', 'publish', 'draft' ),
			)
		) as $variation ) {
			$existing[ (int) $variation->get_meta( self::META_VARIATION_ID ) ] = $variation;
		}

		foreach ( $variations as $data ) {
			$variation = $existing[ $data['id'] ] ?? null;
			if ( ! $variation instanceof WC_Product_Variation ) {
				$variation = new WC_Product_Variation();
				$variation->set_parent_id( $product_id );
				$variation->set_regular_price( (string) $price );
				$variation->set_status( 'publish' );
			}

			$attributes = array();
			foreach ( $data['attributes'] as $name => $value ) {
				$attributes[ sanitize_title( $name ) ] = $value;
			}
			$variation->set_attributes( $attributes );

			$variation->update_meta_data( self::META_SUPPLIER_SKU, $data['sku'] );
			$sku = self::sku( $data['sku'], $dropi_id, $data['id'] );
			if ( '' !== $sku && '' === $variation->get_sku() ) {
				try {
					$variation->set_sku( $sku );
				} catch ( WC_Data_Exception $e ) {
					unset( $e ); // Leaves the variation without SKU.
				}
			}
			$variation->set_manage_stock( true );
			$variation->set_stock_quantity( $data['stock'] );
			$variation->update_meta_data( self::META_VARIATION_ID, (string) $data['id'] );
			$variation->update_meta_data( self::META_COST, (string) $data['cost'] );
			$variation->update_meta_data( self::META_SUGGESTED, (string) $data['suggested'] );
			$variation->save();
		}
	}

	/*
	 * Photos.
	 */

	/**
	 * Downloads the photos the product does not have yet and sets the image and gallery.
	 *
	 * @param int                              $product_id Product id.
	 * @param array<int, array<string, mixed>> $photos     Normalized photos.
	 * @return array{saved: int, failed: int, by_url: array<string, int>}
	 */
	private static function save_photos( int $product_id, array $photos ): array {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return array(
				'saved'  => 0,
				'failed' => count( $photos ),
				'by_url' => array(),
			);
		}

		$ids    = array_filter( array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', $product->get_gallery_image_ids() ) ) );
		$known  = array();
		$failed = 0;
		foreach ( $ids as $id ) {
			$known[ (string) get_post_meta( $id, self::META_PHOTO_URL, true ) ] = $id;
		}

		foreach ( $photos as $photo ) {
			if ( isset( $known[ $photo['url'] ] ) ) {
				continue;
			}
			$attachment = self::download_photo( $photo['url'], $product_id, $photo['id'] );
			if ( is_wp_error( $attachment ) ) {
				++$failed;
				self::product_log( $product_id, 'warning', sprintf( 'Foto %s: %s', $photo['url'], $attachment->get_error_message() ) );
				continue;
			}
			$ids[]                  = $attachment;
			$known[ $photo['url'] ] = $attachment;
		}

		$ids = array_values( array_unique( $ids ) );
		if ( $ids ) {
			$product->set_image_id( $ids[0] );
			$product->set_gallery_image_ids( array_slice( $ids, 1 ) );
		}
		$product->update_meta_data( self::META_PHOTO_ERRORS, (string) $failed );
		$product->save();

		return array(
			'saved'  => count( $ids ),
			'failed' => $failed,
			'by_url' => $known,
		);
	}

	/**
	 * Gives each variation the photo Dropi marks as its own, unless it already has one.
	 *
	 * @param int                              $product_id Parent product.
	 * @param array<int, array<string, mixed>> $photos     Normalized photos.
	 * @param array<string, int>               $by_url     Attachment id of each downloaded photo URL.
	 */
	private static function set_variation_photos( int $product_id, array $photos, array $by_url ): void {
		$images = array();
		foreach ( $photos as $photo ) {
			if ( $photo['variation'] && isset( $by_url[ $photo['url'] ] ) && ! isset( $images[ $photo['variation'] ] ) ) {
				$images[ $photo['variation'] ] = $by_url[ $photo['url'] ];
			}
		}
		if ( ! $images ) {
			return;
		}
		foreach ( wc_get_products(
			array(
				'parent' => $product_id,
				'type'   => 'variation',
				'limit'  => -1,
			)
		) as $variation ) {
			$dropi_id = (int) $variation->get_meta( self::META_VARIATION_ID );
			if ( isset( $images[ $dropi_id ] ) && ! $variation->get_image_id() ) {
				$variation->set_image_id( $images[ $dropi_id ] );
				$variation->save();
			}
		}
	}

	/**
	 * Downloads one photo (with a User-Agent: Dropi's CDN answers 403 without one) and adds
	 * it to the media library only when it is a real image.
	 *
	 * @param string $url        Photo URL.
	 * @param int    $product_id Product the photo belongs to.
	 * @param string $photo_id   Dropi photo id, for the file name.
	 * @return int|WP_Error Attachment id.
	 */
	public static function download_photo( string $url, int $product_id, string $photo_id ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = wp_tempnam( 'dropi-chile-photo' );
		if ( ! $tmp ) {
			return new WP_Error( 'dropi_chile_photo', __( 'No se pudo crear un archivo temporal.', 'dropi-chile-woocommerce' ) );
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 30,
				'sslverify'           => true,
				'user-agent'          => Api::user_agent(),
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => 15 * MB_IN_BYTES,
			)
		);

		$fail = static function ( string $message ) use ( $tmp ): WP_Error {
			wp_delete_file( $tmp );
			return new WP_Error( 'dropi_chile_photo', $message );
		};

		if ( is_wp_error( $response ) ) {
			return $fail( $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			/* translators: %d: HTTP status. */
			return $fail( sprintf( __( 'respuesta %d.', 'dropi-chile-woocommerce' ), $status ) );
		}

		$mime       = (string) wp_get_image_mime( $tmp );
		$extensions = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
			'image/gif'  => 'gif',
		);
		if ( ! isset( $extensions[ $mime ] ) || ! @getimagesize( $tmp ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An invalid image is an expected failure.
			return $fail( __( 'el archivo no es una imagen válida (vacío o dañado).', 'dropi-chile-woocommerce' ) );
		}

		$file = array(
			'name'     => sanitize_file_name( sprintf( 'dropi-%d-%s.%s', $product_id, $photo_id, $extensions[ $mime ] ) ),
			'tmp_name' => $tmp,
		);
		$id   = media_handle_sideload( $file, $product_id, get_the_title( $product_id ) );
		if ( is_wp_error( $id ) ) {
			return $fail( $id->get_error_message() );
		}

		update_post_meta( (int) $id, self::META_PHOTO_URL, $url );
		return (int) $id;
	}
}
