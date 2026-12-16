<?php
/**
 * Checks before a Dropi product is published.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Product;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A Dropi product that becomes «Publicado» without meeting the checks goes back to draft, and
 * the reasons are shown on its page:
 * - sale price ≥ cost + estimated shipping with the minimum margin (each variation);
 * - at least one photo;
 * - weight given (heavier than the carriers' agreed rate is only a warning, see warnings());
 * - a category other than the default one («Sin categorizar»).
 *
 * The check runs after WooCommerce has saved the product's data (price, weight…), not at the
 * moment the status changes, so a price fixed and published in the same save counts.
 */
final class Publish_Guard {

	const META_PROBLEMS = '_dropi_chile_problems';
	const RESTRICTED    = array( 'explosiv', 'cilindro de gas', 'gas comprimido', 'inflamable', 'toxico', 'radiactiv', 'corrosiv', 'plaguicida', 'insecticida', 'perecible', 'cuchillo', 'navaja', 'cortopunzante', 'machete', 'estupefaciente', 'fuegos artificiales', 'pirotecni', 'municion', 'arma de fuego', 'bateria', 'motor', 'planta viva', 'semilla' );

	/**
	 * Products that just became published, to check once their data is saved.
	 *
	 * @var array<int, true>
	 */
	private static array $pending = array();

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'transition_post_status', array( __CLASS__, 'watch' ), 10, 3 );
		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'check_saved' ) );
		add_action( 'shutdown', array( __CLASS__, 'check_pending' ) );

		if ( is_admin() ) {
			add_action( 'add_meta_boxes_product', array( __CLASS__, 'meta_box' ) );
			add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
			add_filter( 'manage_edit-product_columns', array( __CLASS__, 'columns' ), 20 );
			add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'list_styles' ) );
		}
	}

	/*
	 * Checks.
	 */

	/**
	 * Reasons why a Dropi product cannot be published (empty when it can, or when it is not
	 * from Dropi).
	 *
	 * @param WC_Product $product Product.
	 * @return string[]
	 */
	public static function problems( WC_Product $product ): array {
		if ( '' === (string) $product->get_meta( Importer::META_ID ) ) {
			return array();
		}

		$problems = self::price_problems( $product );

		if ( ! $product->get_image_id() && ! $product->get_gallery_image_ids() ) {
			$problems[] = __( 'No tiene fotos.', 'dropi-chile-woocommerce' );
		}

		if ( null === self::weight_kg( $product ) ) {
			$problems[] = __( 'No tiene peso.', 'dropi-chile-woocommerce' );
		}

		$categories = array_diff( $product->get_category_ids(), array( (int) get_option( 'default_product_cat' ) ) );
		if ( ! $categories ) {
			$problems[] = __( 'Le falta una categoría de la tienda (no sirve «Sin categorizar»).', 'dropi-chile-woocommerce' );
		}

		return $problems;
	}

	/**
	 * Things to look at that do not stop publishing: a weight above the carriers' agreed rate
	 * (they bill the excess to the store) and words of the carriers' restricted goods.
	 *
	 * @param WC_Product $product Product.
	 * @return string[]
	 */
	public static function warnings( WC_Product $product ): array {
		if ( '' === (string) $product->get_meta( Importer::META_ID ) ) {
			return array();
		}
		$warnings = array();

		$weight = self::weight_kg( $product );
		if ( null !== $weight && $weight > Coverage::DEFAULT_MAX_KG ) {
			$warnings[] = sprintf(
				/* translators: 1: weight in kg, 2: agreed weight in kg. */
				__( 'Pesa %1$s kg. La tarifa de las transportadoras cubre hasta %2$s kg (10 kg con Wiilog, solo en Santiago): el exceso lo cobran aparte a la tienda. Revisa que el margen lo cubra.', 'dropi-chile-woocommerce' ),
				number_format_i18n( $weight, 2 ),
				number_format_i18n( Coverage::DEFAULT_MAX_KG )
			);
		}

		$found = self::restricted_words( $product );
		if ( $found ) {
			$warnings[] = sprintf(
				/* translators: %s: words found. */
				__( 'Menciona %s: las transportadoras no llevan mercancía peligrosa, perecible, cortopunzante ni baterías o motores sin identificación. Revisa que se pueda despachar.', 'dropi-chile-woocommerce' ),
				'«' . implode( '», «', $found ) . '»'
			);
		}

		return $warnings;
	}

	/**
	 * Words of the carriers' restricted goods in the product's name or description.
	 *
	 * @param WC_Product $product Product.
	 * @return string[]
	 */
	private static function restricted_words( WC_Product $product ): array {
		$text = ' ' . strtolower( remove_accents( wp_strip_all_tags( $product->get_name() . ' ' . $product->get_description() ) ) ) . ' ';
		/**
		 * Words (lowercase, without accents) of goods the carriers do not take. A match is
		 * a warning on the product, not a block.
		 *
		 * @param string[]   $words   Words.
		 * @param WC_Product $product Product.
		 */
		$words = (array) apply_filters( 'dropi_chile_restricted_words', self::RESTRICTED, $product );
		$found = array();
		foreach ( $words as $word ) {
			$word = (string) $word;
			if ( '' !== $word && preg_match( '/\b' . preg_quote( $word, '/' ) . '/u', $text ) ) {
				$found[] = $word;
			}
		}
		return $found;
	}

	/**
	 * Price problems only: a price missing or below the minimum (per variation).
	 *
	 * @param WC_Product $product Product.
	 * @return string[]
	 */
	public static function price_problems( WC_Product $product ): array {
		$problems = array();
		$items    = $product->is_type( 'variable' )
			? array_filter( array_map( 'wc_get_product', $product->get_children() ) )
			: array( $product );
		foreach ( $items as $item ) {
			$cost  = (int) $item->get_meta( Importer::META_COST );
			$price = (float) $item->get_price();
			$label = $item->is_type( 'variation' ) ? wc_get_formatted_variation( $item, true, true ) : '';
			if ( $price <= 0 ) {
				/* translators: %s: variation, or empty. */
				$problems[] = trim( sprintf( __( 'No tiene precio de venta. %s', 'dropi-chile-woocommerce' ), $label ) );
			} elseif ( $price < Pricing::min_price( $cost ) ) {
				$problems[] = trim(
					sprintf(
						/* translators: 1: price, 2: minimum price, 3: margin, 4: minimum margin, 5: variation or empty. */
						__( 'El precio %1$s no alcanza el mínimo %2$s (margen %3$s, mínimo %4$s). %5$s', 'dropi-chile-woocommerce' ),
						html_entity_decode( wp_strip_all_tags( wc_price( $price ) ) ),
						html_entity_decode( wp_strip_all_tags( wc_price( Pricing::min_price( $cost ) ) ) ),
						Pricing::format_margin( Pricing::margin( $price, $cost ) ),
						Pricing::format_margin( Pricing::min_margin() ),
						$label
					)
				);
			}
		}

		return $problems;
	}

	/**
	 * Heaviest weight of the product or its variations, in kg; null when any is missing.
	 *
	 * @param WC_Product $product Product.
	 */
	private static function weight_kg( WC_Product $product ): ?float {
		$unit    = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		$parent  = (float) $product->get_weight();
		$weights = array( $parent );
		if ( $product->is_type( 'variable' ) ) {
			$weights = array();
			foreach ( array_filter( array_map( 'wc_get_product', $product->get_children() ) ) as $variation ) {
				$weights[] = (float) $variation->get_weight() > 0 ? (float) $variation->get_weight() : $parent;
			}
		}
		if ( ! $weights || min( $weights ) <= 0 ) {
			return null;
		}
		return (float) wc_get_weight( max( $weights ), 'kg', $unit );
	}

	/*
	 * Status changes.
	 */

	/**
	 * Remembers a Dropi product that becomes published.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Previous status.
	 * @param WP_Post $post       Post.
	 */
	public static function watch( $new_status, $old_status, $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status && $post instanceof WP_Post && 'product' === $post->post_type
			&& '' !== (string) get_post_meta( $post->ID, Importer::META_ID, true ) ) {
			self::$pending[ $post->ID ] = true;
		}
	}

	/**
	 * Checks a pending product once WooCommerce has saved it.
	 *
	 * @param WC_Product $product Saved product.
	 */
	public static function check_saved( $product ): void {
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		if ( isset( self::$pending[ $product->get_id() ] ) ) {
			self::check( $product->get_id() );
		} elseif ( $product->get_meta( self::META_PROBLEMS ) ) {
			self::refresh( $product );
		}
	}

	/**
	 * Brings the saved reasons up to date (a weight or a price fixed while still in draft),
	 * without touching the status. Removes them when nothing is left.
	 *
	 * @param WC_Product $product Product.
	 * @return string[] Reasons left.
	 */
	private static function refresh( WC_Product $product ): array {
		$problems = self::problems( $product );
		if ( array_values( (array) $product->get_meta( self::META_PROBLEMS ) ) === $problems ) {
			return $problems;
		}
		if ( $problems ) {
			$product->update_meta_data( self::META_PROBLEMS, $problems );
		} else {
			$product->delete_meta_data( self::META_PROBLEMS );
		}
		$product->save_meta_data();
		return $problems;
	}

	/**
	 * Checks what is left at the end of the request (products published without a product
	 * save, such as a scheduled publication).
	 */
	public static function check_pending(): void {
		foreach ( array_keys( self::$pending ) as $id ) {
			self::check( $id );
		}
	}

	/**
	 * Back to draft when the checks fail; the reasons stay on the product until they are fixed.
	 *
	 * @param int $product_id Product id.
	 */
	private static function check( int $product_id ): void {
		unset( self::$pending[ $product_id ] );
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}

		$problems = self::problems( $product );
		if ( ! $problems ) {
			$product->delete_meta_data( self::META_PROBLEMS );
			$product->save_meta_data();
			return;
		}

		$product->set_status( 'draft' );
		$product->update_meta_data( self::META_PROBLEMS, $problems );
		$product->save();

		Importer::product_log( $product_id, 'warning', __( 'No se publicó: ', 'dropi-chile-woocommerce' ) . implode( ' ', $problems ) );
	}

	/*
	 * Admin.
	 */

	/**
	 * Notices on the product page: the reasons it was not published, and the import
	 * messages queued by the catalog.
	 */
	public static function notices(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}

		Admin::print_notices();

		$product_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product || ! $product->get_meta( self::META_PROBLEMS ) ) {
			return;
		}
		// Checked again now: what was fixed since the product went back to draft is not shown.
		$problems = self::refresh( $product );
		if ( ! $problems ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Este producto de Dropi volvió a borrador. Para publicarlo, corrige:', 'dropi-chile-woocommerce' ) . '</strong></p><ul class="ul-disc">';
		foreach ( $problems as $problem ) {
			echo '<li>' . esc_html( (string) $problem ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Adds the «Dropi Chile» box to Dropi products.
	 *
	 * @param WP_Post $post Product being edited.
	 */
	public static function meta_box( $post ): void {
		if ( '' === (string) get_post_meta( $post->ID, Importer::META_ID, true ) ) {
			return;
		}
		add_meta_box( 'dropi-chile', __( 'Dropi Chile', 'dropi-chile-woocommerce' ), array( __CLASS__, 'render_meta_box' ), 'product', 'side' );
	}

	/**
	 * The «Dropi Chile» box.
	 *
	 * @param WP_Post $post Product being edited.
	 */
	public static function render_meta_box( $post ): void {
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return;
		}
		$dropi_id = (int) $product->get_meta( Importer::META_ID );
		$cost     = (int) $product->get_meta( Importer::META_COST );
		$synced   = (int) $product->get_meta( Importer::META_SYNCED );
		$problems = self::problems( $product );
		$log      = array_reverse( array_filter( (array) $product->get_meta( Importer::META_LOG ) ) );
		?>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: Dropi id, 2: supplier. */
					__( 'Id en Dropi %1$d · proveedor %2$s', 'dropi-chile-woocommerce' ),
					$dropi_id,
					'' !== (string) $product->get_meta( Importer::META_SUPPLIER_NAME ) ? (string) $product->get_meta( Importer::META_SUPPLIER_NAME ) : (string) $product->get_meta( Importer::META_SUPPLIER_ID )
				)
			);
			?>
		</p>
		<?php if ( ! $product->is_type( 'variable' ) ) : ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: cost, 2: minimum price, 3: real margin. */
						__( 'Costo %1$s · precio mínimo %2$s · margen %3$s', 'dropi-chile-woocommerce' ),
						html_entity_decode( wp_strip_all_tags( wc_price( $cost ) ) ),
						html_entity_decode( wp_strip_all_tags( wc_price( Pricing::min_price( $cost ) ) ) ),
						Pricing::format_margin( Pricing::margin( (float) $product->get_price(), $cost ) )
					)
				);
				?>
			</p>
		<?php endif; ?>
		<?php if ( $synced ) : ?>
			<p class="description">
				<?php
				/* translators: %s: date. */
				echo esc_html( sprintf( __( 'Datos de Dropi del %s.', 'dropi-chile-woocommerce' ), wp_date( get_option( 'date_format' ) . ' H:i', $synced ) ) );
				?>
			</p>
		<?php endif; ?>

		<?php if ( $problems ) : ?>
			<p><strong><?php esc_html_e( 'Antes de publicar:', 'dropi-chile-woocommerce' ); ?></strong></p>
			<ul class="ul-disc">
				<?php foreach ( $problems as $problem ) : ?>
					<li><?php echo esc_html( $problem ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p><?php esc_html_e( 'Cumple las revisiones para publicar.', 'dropi-chile-woocommerce' ); ?></p>
		<?php endif; ?>

		<?php $warnings = self::warnings( $product ); ?>
		<?php if ( $warnings ) : ?>
			<p><strong><?php esc_html_e( 'Para revisar (no impide publicar):', 'dropi-chile-woocommerce' ); ?></strong></p>
			<ul class="ul-disc">
				<?php foreach ( $warnings as $warning ) : ?>
					<li><?php echo esc_html( $warning ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<p><a href="<?php echo esc_url( Admin::url( 'catalog', array( 'product' => (string) $dropi_id ) ) ); ?>"><?php esc_html_e( 'Actualizar desde Dropi', 'dropi-chile-woocommerce' ); ?></a></p>

		<?php if ( $log ) : ?>
			<details>
				<summary><?php esc_html_e( 'Registro', 'dropi-chile-woocommerce' ); ?></summary>
				<ul>
					<?php foreach ( array_slice( $log, 0, 10 ) as $entry ) : ?>
						<li><span class="description"><?php echo esc_html( wp_date( 'd-m-Y H:i', (int) ( $entry['time'] ?? 0 ) ) ); ?></span> <?php echo esc_html( (string) ( $entry['message'] ?? '' ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>
		<?php
	}

	/**
	 * Width of the «Dropi» column in the products list.
	 */
	public static function list_styles(): void {
		$screen = get_current_screen();
		if ( $screen && 'edit-product' === $screen->id ) {
			wp_enqueue_style( 'dropi-chile-admin', DROPI_CHILE_URL . 'assets/css/admin.css', array(), DROPI_CHILE_VERSION . '.' . filemtime( DROPI_CHILE_DIR . 'assets/css/admin.css' ) );
		}
	}

	/**
	 * Adds the «Dropi» column after the price.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( $columns ) {
		$result = array();
		foreach ( $columns as $key => $label ) {
			$result[ $key ] = $label;
			if ( 'price' === $key ) {
				$result['dropi_chile'] = __( 'Dropi', 'dropi-chile-woocommerce' );
			}
		}
		if ( ! isset( $result['dropi_chile'] ) ) {
			$result['dropi_chile'] = __( 'Dropi', 'dropi-chile-woocommerce' );
		}
		return $result;
	}

	/**
	 * Cost in Dropi and real margin (the lowest one among variations).
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Product id.
	 */
	public static function column( $column, $post_id ): void {
		if ( 'dropi_chile' !== $column ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product || '' === (string) $product->get_meta( Importer::META_ID ) ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}

		$summary = Pricing::summary( $product );
		if ( null === $summary['cost'] ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}

		if ( $product->get_meta( Sync::META_REVIEW ) ) {
			echo '<strong class="dropi-chile-low">' . esc_html__( 'Revisar', 'dropi-chile-woocommerce' ) . '</strong><br>';
		}

		$margin = $summary['margin'];
		$low    = null === $margin || $margin < Pricing::min_margin();
		printf(
			'%1$s<br><span class="%2$s">%3$s</span>',
			esc_html(
				sprintf(
					/* translators: %s: cost. */
					__( 'Costo %s', 'dropi-chile-woocommerce' ),
					html_entity_decode( wp_strip_all_tags( wc_price( $summary['cost'] ) ) ) . ( $summary['varies'] ? '+' : '' )
				)
			),
			esc_attr( $low ? 'dropi-chile-low' : '' ),
			esc_html(
				sprintf(
					/* translators: %s: margin. */
					__( 'Margen %s', 'dropi-chile-woocommerce' ),
					Pricing::format_margin( $margin )
				)
			)
		);
	}
}
