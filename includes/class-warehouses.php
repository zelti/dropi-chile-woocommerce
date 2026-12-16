<?php
/**
 * Warehouses: where each product ships from.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Product;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Taxonomy «Bodegas» (Productos > Bodegas). Each product ships from one warehouse, and each
 * warehouse is one package and one shipping charge, whatever its products:
 * - Dropi's are created when a product is imported (name, origin city, Dropi's id), and
 *   their shipping is quoted with Dropi.
 * - The store can add its own (its stock, or another dropshipping supplier), with an origin
 *   and a fixed shipping cost per package.
 * The origin is shown to the customer («Se despacha desde Santiago»).
 */
final class Warehouses {

	const TAXONOMY    = 'dropi_chile_warehouse';
	const META_ORIGIN = 'origin';
	const META_DROPI  = 'dropi_id';
	const META_COST   = 'cost';
	const NONCE       = 'dropi_chile_warehouse';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		if ( ! is_admin() ) {
			return;
		}
		add_action( self::TAXONOMY . '_add_form_fields', array( __CLASS__, 'add_fields' ) );
		add_action( self::TAXONOMY . '_edit_form_fields', array( __CLASS__, 'edit_fields' ) );
		add_action( 'created_' . self::TAXONOMY, array( __CLASS__, 'save_term' ) );
		add_action( 'edited_' . self::TAXONOMY, array( __CLASS__, 'save_term' ) );
		add_filter( 'manage_edit-' . self::TAXONOMY . '_columns', array( __CLASS__, 'term_columns' ) );
		add_filter( 'manage_' . self::TAXONOMY . '_custom_column', array( __CLASS__, 'term_column' ), 10, 3 );
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'meta_box' ) );
		add_action( 'save_post_product', array( __CLASS__, 'save_product' ), 10, 2 );
	}

	/**
	 * The taxonomy: admin only, no archives.
	 */
	public static function register(): void {
		register_taxonomy(
			self::TAXONOMY,
			'product',
			array(
				'labels'            => array(
					'name'          => __( 'Bodegas', 'dropi-chile-woocommerce' ),
					'singular_name' => __( 'Bodega', 'dropi-chile-woocommerce' ),
					'menu_name'     => __( 'Bodegas', 'dropi-chile-woocommerce' ),
					'all_items'     => __( 'Todas las bodegas', 'dropi-chile-woocommerce' ),
					'edit_item'     => __( 'Editar bodega', 'dropi-chile-woocommerce' ),
					'update_item'   => __( 'Actualizar bodega', 'dropi-chile-woocommerce' ),
					'add_new_item'  => __( 'Agregar bodega', 'dropi-chile-woocommerce' ),
					'new_item_name' => __( 'Nombre de la bodega', 'dropi-chile-woocommerce' ),
					'search_items'  => __( 'Buscar bodegas', 'dropi-chile-woocommerce' ),
					'not_found'     => __( 'No hay bodegas.', 'dropi-chile-woocommerce' ),
					'back_to_items' => __( '← Volver a las bodegas', 'dropi-chile-woocommerce' ),
				),
				'public'            => false,
				'show_ui'           => true,
				'show_in_menu'      => true,
				'show_in_nav_menus' => false,
				'show_in_rest'      => false,
				'show_tagcloud'     => false,
				'show_admin_column' => true,
				'hierarchical'      => false,
				'meta_box_cb'       => false, // Our own box: one warehouse per product.
				'rewrite'           => false,
				'capabilities'      => array(
					'manage_terms' => 'manage_product_terms',
					'edit_terms'   => 'edit_product_terms',
					'delete_terms' => 'delete_product_terms',
					'assign_terms' => 'assign_product_terms',
				),
			)
		);
	}

	/*
	 * Reading.
	 */

	/**
	 * The product's warehouse (a variation's is its parent's), or null.
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public static function of( WC_Product $product ): ?WP_Term {
		$id    = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms = get_the_terms( $id, self::TAXONOMY );
		return is_array( $terms ) && $terms ? $terms[0] : null;
	}

	/**
	 * Where a warehouse ships from, for the customer («Santiago»).
	 *
	 * @param WP_Term $term Warehouse.
	 */
	public static function origin( WP_Term $term ): string {
		return (string) get_term_meta( $term->term_id, self::META_ORIGIN, true );
	}

	/**
	 * Dropi's id of the warehouse, 0 for the store's own.
	 *
	 * @param WP_Term $term Warehouse.
	 */
	public static function dropi_id( WP_Term $term ): int {
		return (int) get_term_meta( $term->term_id, self::META_DROPI, true );
	}

	/**
	 * Fixed shipping per package of a store warehouse (not quoted with Dropi).
	 *
	 * @param WP_Term $term Warehouse.
	 */
	public static function cost( WP_Term $term ): int {
		return (int) get_term_meta( $term->term_id, self::META_COST, true );
	}

	/*
	 * Dropi warehouses.
	 */

	/**
	 * Gives the product its Dropi warehouse, creating it the first time. Keeps a warehouse the
	 * store chose by hand that is not from Dropi.
	 *
	 * @param int    $product_id Product id.
	 * @param int    $dropi_id   Dropi warehouse id.
	 * @param string $name       Dropi warehouse name.
	 * @param string $city       Dropi city of the warehouse.
	 */
	public static function assign_dropi( int $product_id, int $dropi_id, string $name, string $city ): void {
		if ( ! $dropi_id ) {
			return;
		}
		$current = get_the_terms( $product_id, self::TAXONOMY );
		if ( is_array( $current ) && $current && ! self::dropi_id( $current[0] ) ) {
			return;
		}
		$term_id = self::dropi_term( $dropi_id, $name, $city );
		if ( $term_id ) {
			wp_set_object_terms( $product_id, array( $term_id ), self::TAXONOMY );
		}
	}

	/**
	 * Term of a Dropi warehouse, created when missing; its origin is filled in when it was empty.
	 *
	 * @param int    $dropi_id Dropi warehouse id.
	 * @param string $name     Name in Dropi.
	 * @param string $city     City in Dropi.
	 */
	private static function dropi_term( int $dropi_id, string $name, string $city ): int {
		$city  = self::nice_city( $city );
		$found = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'number'     => 1,
				'fields'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Few terms.
					array(
						'key'   => self::META_DROPI,
						'value' => (string) $dropi_id,
					),
				),
			)
		);
		if ( is_array( $found ) && $found ) {
			$term_id = (int) $found[0];
			if ( '' !== $city && '' === (string) get_term_meta( $term_id, self::META_ORIGIN, true ) ) {
				update_term_meta( $term_id, self::META_ORIGIN, $city );
			}
			return $term_id;
		}

		$label = '' !== trim( $name ) ? trim( $name ) : sprintf( /* translators: %d: Dropi warehouse id. */ __( 'Bodega %d', 'dropi-chile-woocommerce' ), $dropi_id );
		$label = sprintf( /* translators: %s: warehouse name. */ __( '%s (Dropi)', 'dropi-chile-woocommerce' ), $label );
		$term  = wp_insert_term( $label, self::TAXONOMY, array( 'slug' => 'dropi-' . $dropi_id ) );
		if ( is_wp_error( $term ) ) {
			// Same name as another warehouse: add the id.
			$term = wp_insert_term( $label . ' ' . $dropi_id, self::TAXONOMY, array( 'slug' => 'dropi-' . $dropi_id ) );
		}
		if ( is_wp_error( $term ) ) {
			return 0;
		}
		update_term_meta( (int) $term['term_id'], self::META_DROPI, (string) $dropi_id );
		if ( '' !== $city ) {
			update_term_meta( (int) $term['term_id'], self::META_ORIGIN, $city );
		}
		return (int) $term['term_id'];
	}

	/**
	 * «SANTIAGO» → «Santiago», «VIÑA DEL MAR» → «Viña del Mar».
	 *
	 * @param string $city City in capitals.
	 */
	public static function nice_city( string $city ): string {
		$city = trim( sanitize_text_field( $city ) );
		if ( '' === $city || mb_strtoupper( $city ) !== $city ) {
			return $city;
		}
		$words = explode( ' ', mb_strtolower( $city ) );
		foreach ( $words as $i => $word ) {
			if ( 0 === $i || ! in_array( $word, array( 'de', 'del', 'la', 'las', 'los', 'el', 'y' ), true ) ) {
				$words[ $i ] = mb_strtoupper( mb_substr( $word, 0, 1 ) ) . mb_substr( $word, 1 );
			}
		}
		return implode( ' ', $words );
	}

	/*
	 * Admin: warehouses.
	 */

	/**
	 * Fields of a new warehouse.
	 */
	public static function add_fields(): void {
		wp_nonce_field( self::NONCE, self::NONCE . '_nonce' );
		?>
		<div class="form-field">
			<label for="dropi-chile-origin"><?php esc_html_e( 'Se despacha desde', 'dropi-chile-woocommerce' ); ?></label>
			<input type="text" id="dropi-chile-origin" name="dropi_chile_origin" value="">
			<p><?php esc_html_e( 'Ciudad o comuna de origen. La ve el cliente en la ficha del producto.', 'dropi-chile-woocommerce' ); ?></p>
		</div>
		<div class="form-field">
			<label for="dropi-chile-cost"><?php esc_html_e( 'Costo de envío por paquete', 'dropi-chile-woocommerce' ); ?></label>
			<?php Admin::money_input( 'dropi_chile_cost', 'dropi-chile-cost', 0, array(), true ); ?>
			<p><?php esc_html_e( 'Para bodegas que no son de Dropi (stock propio u otro proveedor): lo que cuesta despachar un paquete desde aquí. Las de Dropi se cotizan con Dropi.', 'dropi-chile-woocommerce' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Fields of an existing warehouse.
	 *
	 * @param WP_Term $term Warehouse.
	 */
	public static function edit_fields( $term ): void {
		$dropi = self::dropi_id( $term );
		wp_nonce_field( self::NONCE, self::NONCE . '_nonce' );
		?>
		<tr class="form-field">
			<th scope="row"><label for="dropi-chile-origin"><?php esc_html_e( 'Se despacha desde', 'dropi-chile-woocommerce' ); ?></label></th>
			<td>
				<input type="text" id="dropi-chile-origin" name="dropi_chile_origin" value="<?php echo esc_attr( self::origin( $term ) ); ?>">
				<p class="description"><?php esc_html_e( 'Ciudad o comuna de origen. La ve el cliente en la ficha del producto.', 'dropi-chile-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php if ( $dropi ) : ?>
			<tr class="form-field">
				<th scope="row"><?php esc_html_e( 'Bodega de Dropi', 'dropi-chile-woocommerce' ); ?></th>
				<td>
					<?php
					/* translators: %d: Dropi warehouse id. */
					echo esc_html( sprintf( __( 'Id %d. El envío de sus paquetes se cotiza con Dropi.', 'dropi-chile-woocommerce' ), $dropi ) );
					?>
				</td>
			</tr>
		<?php else : ?>
			<tr class="form-field">
				<th scope="row"><label for="dropi-chile-cost"><?php esc_html_e( 'Costo de envío por paquete', 'dropi-chile-woocommerce' ); ?></label></th>
				<td>
					<?php Admin::money_input( 'dropi_chile_cost', 'dropi-chile-cost', self::cost( $term ), array(), true ); ?>
					<p class="description"><?php esc_html_e( 'Lo que cuesta despachar un paquete desde esta bodega.', 'dropi-chile-woocommerce' ); ?></p>
				</td>
			</tr>
		<?php endif; ?>
		<?php
	}

	/**
	 * Saves a warehouse's fields.
	 *
	 * @param int $term_id Term id.
	 */
	public static function save_term( $term_id ): void {
		if ( ! isset( $_POST[ self::NONCE . '_nonce' ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE . '_nonce' ] ) ), self::NONCE ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_product_terms' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			return;
		}
		if ( isset( $_POST['dropi_chile_origin'] ) ) {
			update_term_meta( (int) $term_id, self::META_ORIGIN, sanitize_text_field( wp_unslash( $_POST['dropi_chile_origin'] ) ) );
		}
		if ( isset( $_POST['dropi_chile_cost'] ) && ! (int) get_term_meta( (int) $term_id, self::META_DROPI, true ) ) {
			update_term_meta( (int) $term_id, self::META_COST, (string) Settings::amount( wp_unslash( $_POST['dropi_chile_cost'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only its digits are kept.
		}
	}

	/**
	 * Columns of the warehouse list.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function term_columns( $columns ) {
		unset( $columns['description'], $columns['slug'] );
		$posts = $columns['posts'] ?? null;
		unset( $columns['posts'] );
		$columns['dropi_chile_origin'] = __( 'Se despacha desde', 'dropi-chile-woocommerce' );
		$columns['dropi_chile_cost']   = __( 'Envío', 'dropi-chile-woocommerce' );
		if ( null !== $posts ) {
			$columns['posts'] = $posts;
		}
		return $columns;
	}

	/**
	 * A column of the warehouse list.
	 *
	 * @param string $content Content.
	 * @param string $column  Column.
	 * @param int    $term_id Term id.
	 */
	public static function term_column( $content, $column, $term_id ): string {
		$term = get_term( (int) $term_id, self::TAXONOMY );
		if ( ! $term instanceof WP_Term ) {
			return (string) $content;
		}
		if ( 'dropi_chile_origin' === $column ) {
			$origin = self::origin( $term );
			return esc_html( '' !== $origin ? $origin : '—' );
		}
		if ( 'dropi_chile_cost' === $column ) {
			return self::dropi_id( $term )
				? esc_html__( 'Cotizado con Dropi', 'dropi-chile-woocommerce' )
				: wp_kses_post( wc_price( self::cost( $term ) ) );
		}
		return (string) $content;
	}

	/*
	 * Admin: products.
	 */

	/**
	 * «Bodega» box on the product page.
	 */
	public static function meta_box(): void {
		add_meta_box( 'dropi-chile-warehouse', __( 'Bodega', 'dropi-chile-woocommerce' ), array( __CLASS__, 'render_box' ), 'product', 'side' );
	}

	/**
	 * The box: one warehouse, or none.
	 *
	 * @param WP_Post $post Product.
	 */
	public static function render_box( $post ): void {
		$terms   = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
			)
		);
		$current = get_the_terms( $post->ID, self::TAXONOMY );
		$current = is_array( $current ) && $current ? (int) $current[0]->term_id : 0;
		wp_nonce_field( self::NONCE, self::NONCE . '_product_nonce' );
		?>
		<p>
			<label for="dropi-chile-warehouse" class="screen-reader-text"><?php esc_html_e( 'Bodega', 'dropi-chile-woocommerce' ); ?></label>
			<select id="dropi-chile-warehouse" name="dropi_chile_warehouse" style="width:100%">
				<option value="0"><?php esc_html_e( 'Sin bodega', 'dropi-chile-woocommerce' ); ?></option>
				<?php foreach ( is_array( $terms ) ? $terms : array() as $term ) : ?>
					<?php $origin = self::origin( $term ); ?>
					<option value="<?php echo esc_attr( (string) $term->term_id ); ?>" <?php selected( $current, $term->term_id ); ?>><?php echo esc_html( $term->name . ( '' !== $origin ? ' · ' . $origin : '' ) ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p class="description">
			<?php esc_html_e( 'Cada bodega es un paquete y un cobro de envío. Las de Dropi se asignan al importar.', 'dropi-chile-woocommerce' ); ?>
			<a href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=' . self::TAXONOMY . '&post_type=product' ) ); ?>"><?php esc_html_e( 'Bodegas', 'dropi-chile-woocommerce' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Saves the product's warehouse.
	 *
	 * @param int     $post_id Product id.
	 * @param WP_Post $post    Product.
	 */
	public static function save_product( $post_id, $post ): void {
		if ( ! isset( $_POST[ self::NONCE . '_product_nonce' ], $_POST['dropi_chile_warehouse'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE . '_product_nonce' ] ) ), self::NONCE )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| ! $post instanceof WP_Post
			|| ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$term_id = absint( $_POST['dropi_chile_warehouse'] );
		$term    = $term_id ? get_term( $term_id, self::TAXONOMY ) : null;
		wp_set_object_terms( (int) $post_id, $term instanceof WP_Term ? array( $term->term_id ) : array(), self::TAXONOMY );
	}
}
