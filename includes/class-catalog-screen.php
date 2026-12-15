<?php
/**
 * Tab WooCommerce > Dropi Chile > Catálogo.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * Search in Dropi's catalog and import a product. The list shows the photo, cost, suggested
 * price, stock, supplier and whether the product is already in the store; the product view
 * shows its photos and variations and imports it (or updates the existing one).
 */
final class Catalog_Screen {

	const TAB      = 'catalog';
	const NONCE    = 'dropi_chile_import';
	const PER_PAGE = 20;

	/**
	 * Imports the chosen product, then opens it.
	 */
	public static function handle_post(): void {
		check_admin_referer( self::NONCE );

		$dropi_id = isset( $_POST['dropi_chile_product'] ) ? absint( $_POST['dropi_chile_product'] ) : 0;
		$category = isset( $_POST['dropi_chile_category'] ) ? absint( $_POST['dropi_chile_category'] ) : 0;
		$price    = isset( $_POST['dropi_chile_price'] ) ? absint( $_POST['dropi_chile_price'] ) : 0;

		// The product is read again from Dropi: nothing posted from the page is trusted.
		$raw = Api::product( $dropi_id );
		if ( is_wp_error( $raw ) ) {
			Admin::notice( 'error', $raw->get_error_message() );
			Admin::redirect( self::TAB, array( 'product' => (string) $dropi_id ) );
		}

		$raw        = self::with_supplier_name( $raw );
		$product_id = Importer::import( $raw, $category, $price );
		if ( is_wp_error( $product_id ) ) {
			Admin::notice( 'error', $product_id->get_error_message() );
			Admin::redirect( self::TAB, array( 'product' => (string) $dropi_id ) );
		}

		Admin::notice( 'success', __( 'Producto importado desde Dropi. Revísalo antes de publicarlo.', 'dropi-chile-woocommerce' ) );
		wp_safe_redirect( (string) get_edit_post_link( $product_id, 'raw' ) );
		exit;
	}

	/**
	 * Adds the supplier's name, which products/v2 does not send, from the catalog search.
	 *
	 * @param array<string, mixed> $raw Product from products/v2.
	 * @return array<string, mixed>
	 */
	private static function with_supplier_name( array $raw ): array {
		if ( ! empty( $raw['user']['store_name'] ) || ! empty( $raw['user']['name'] ) ) {
			return $raw;
		}
		$keywords = (string) ( $raw['sku'] ?? '' ) !== '' ? (string) $raw['sku'] : (string) ( $raw['name'] ?? '' );
		$results  = Api::products( $keywords, 1, 20 );
		foreach ( is_wp_error( $results ) ? array() : $results as $item ) {
			if ( (int) ( $item['id'] ?? 0 ) === (int) ( $raw['id'] ?? 0 ) && is_array( $item['user'] ?? null ) ) {
				$raw['user'] = array_merge( (array) ( $raw['user'] ?? array() ), $item['user'] );
				break;
			}
		}
		return $raw;
	}

	/**
	 * The tab: the search, or one product.
	 */
	public static function render(): void {
		if ( '' === Settings::token() ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Para ver el catálogo de Dropi falta el token.', 'dropi-chile-woocommerce' ),
				esc_url( Admin::url( 'settings' ) ),
				esc_html__( 'Agregar el token', 'dropi-chile-woocommerce' )
			);
			return;
		}

		$product = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		if ( $product ) {
			self::render_product( $product );
		} else {
			self::render_search();
		}
	}

	/**
	 * Search form and results.
	 */
	private static function render_search(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only search.
		$keywords = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$in_stock = ! empty( $_GET['stock'] );
		$page     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="dropi-chile-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PAGE ); ?>">
			<input type="hidden" name="tab" value="<?php echo esc_attr( self::TAB ); ?>">
			<label for="dropi-chile-catalog-search"><?php esc_html_e( 'Buscar en Dropi', 'dropi-chile-woocommerce' ); ?></label>
			<input type="search" id="dropi-chile-catalog-search" name="s" value="<?php echo esc_attr( $keywords ); ?>" placeholder="<?php esc_attr_e( 'Nombre o SKU', 'dropi-chile-woocommerce' ); ?>">
			<label><input type="checkbox" name="stock" value="1" <?php checked( $in_stock ); ?>> <?php esc_html_e( 'Solo con stock', 'dropi-chile-woocommerce' ); ?></label>
			<?php submit_button( __( 'Buscar', 'dropi-chile-woocommerce' ), 'secondary', '', false ); ?>
		</form>
		<?php

		$results = Api::products( $keywords, $page, self::PER_PAGE, $in_stock );
		if ( is_wp_error( $results ) ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $results->get_error_message() ) );
			return;
		}

		$products = array_map( array( Importer::class, 'normalize' ), array_filter( $results, 'is_array' ) );
		$imported = Importer::find_many( array_column( $products, 'id' ) );
		?>
		<table class="widefat striped dropi-chile-catalog">
			<thead>
				<tr>
					<th scope="col" class="dropi-chile-catalog__photo"><span class="screen-reader-text"><?php esc_html_e( 'Foto', 'dropi-chile-woocommerce' ); ?></span></th>
					<th scope="col"><?php esc_html_e( 'Producto', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Proveedor', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Costo', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Sugerido por Dropi', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Stock', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'En la tienda', 'dropi-chile-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $products ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'Dropi no devolvió productos para esta búsqueda.', 'dropi-chile-woocommerce' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $products as $item ) : ?>
					<tr>
						<td class="dropi-chile-catalog__photo">
							<?php if ( $item['photos'] ) : ?>
								<img src="<?php echo esc_url( $item['photos'][0]['url'] ); ?>" alt="" width="56" height="56" loading="lazy" referrerpolicy="no-referrer">
							<?php endif; ?>
						</td>
						<td>
							<a href="<?php echo esc_url( Admin::url( self::TAB, array( 'product' => (string) $item['id'] ) ) ); ?>"><strong><?php echo esc_html( $item['name'] ); ?></strong></a>
							<span class="dropi-chile-muted">
								<?php
								/* translators: 1: SKU, 2: Dropi id. */
								echo esc_html( sprintf( __( 'SKU %1$s · id %2$d', 'dropi-chile-woocommerce' ), '' !== $item['sku'] ? $item['sku'] : '—', $item['id'] ) );
								if ( 'variable' === $item['type'] ) {
									/* translators: %d: number of variations. */
									echo ' · ' . esc_html( sprintf( _n( '%d variación', '%d variaciones', count( $item['variations'] ), 'dropi-chile-woocommerce' ), count( $item['variations'] ) ) );
								}
								?>
							</span>
						</td>
						<td><?php echo esc_html( '' !== $item['supplier_name'] ? $item['supplier_name'] : '—' ); ?></td>
						<td class="num"><?php echo wp_kses_post( wc_price( $item['cost'] ) ); ?></td>
						<td class="num"><?php echo wp_kses_post( wc_price( $item['suggested'] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $item['stock'] ) ); ?></td>
						<td>
							<?php if ( isset( $imported[ $item['id'] ] ) ) : ?>
								<a href="<?php echo esc_url( (string) get_edit_post_link( $imported[ $item['id'] ] ) ); ?>"><?php esc_html_e( 'Importado', 'dropi-chile-woocommerce' ); ?></a>
							<?php else : ?>
								<a href="<?php echo esc_url( Admin::url( self::TAB, array( 'product' => (string) $item['id'] ) ) ); ?>"><?php esc_html_e( 'Ver e importar', 'dropi-chile-woocommerce' ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<p class="dropi-chile-pages">
			<?php
			$args = array(
				's'     => $keywords,
				'stock' => $in_stock ? '1' : '',
			);
			if ( $page > 1 ) {
				printf( '<a class="button" href="%s">%s</a> ', esc_url( Admin::url( self::TAB, $args + array( 'paged' => (string) ( $page - 1 ) ) ) ), esc_html__( '← Anteriores', 'dropi-chile-woocommerce' ) );
			}
			if ( count( $products ) >= self::PER_PAGE ) {
				printf( '<a class="button" href="%s">%s</a>', esc_url( Admin::url( self::TAB, $args + array( 'paged' => (string) ( $page + 1 ) ) ) ), esc_html__( 'Siguientes →', 'dropi-chile-woocommerce' ) );
			}
			?>
		</p>
		<?php
	}

	/**
	 * One product, with the import form.
	 *
	 * @param int $dropi_id Dropi product id.
	 */
	private static function render_product( int $dropi_id ): void {
		$raw = Api::product( $dropi_id );
		printf( '<p><a href="%s">%s</a></p>', esc_url( Admin::url( self::TAB ) ), esc_html__( '← Volver al catálogo', 'dropi-chile-woocommerce' ) );
		if ( is_wp_error( $raw ) ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $raw->get_error_message() ) );
			return;
		}

		$item     = Importer::normalize( self::with_supplier_name( $raw ) );
		$existing = Importer::find( $item['id'] );
		$cost     = 'variable' === $item['type'] ? max( array_column( $item['variations'], 'cost' ) ) : $item['cost'];
		$initial  = Pricing::initial_price( $cost );
		$weight   = null === $item['weight'] ? '' : wc_format_weight( wc_get_weight( $item['weight'], (string) get_option( 'woocommerce_weight_unit', 'kg' ), 'kg' ) );
		?>
		<h2><?php echo esc_html( $item['name'] ); ?></h2>

		<?php if ( $item['photos'] ) : ?>
			<ul class="dropi-chile-photos">
				<?php foreach ( $item['photos'] as $photo ) : ?>
					<li><img src="<?php echo esc_url( $photo['url'] ); ?>" alt="" width="96" height="96" loading="lazy" referrerpolicy="no-referrer"></li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p class="dropi-chile-warning"><?php esc_html_e( 'Dropi no trae fotos de este producto: no se podrá publicar sin agregar una.', 'dropi-chile-woocommerce' ); ?></p>
		<?php endif; ?>

		<table class="form-table dropi-chile-facts" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'Proveedor', 'dropi-chile-woocommerce' ); ?></th><td><?php echo esc_html( '' !== $item['supplier_name'] ? $item['supplier_name'] : ( $item['supplier_id'] ? sprintf( /* translators: %d: supplier id. */ __( 'id %d', 'dropi-chile-woocommerce' ), $item['supplier_id'] ) : '—' ) ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'SKU', 'dropi-chile-woocommerce' ); ?></th><td><?php echo esc_html( '' !== $item['sku'] ? $item['sku'] : '—' ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Costo en Dropi', 'dropi-chile-woocommerce' ); ?></th><td><?php echo wp_kses_post( wc_price( $cost ) ); ?><?php echo 'variable' === $item['type'] ? ' ' . esc_html__( '(la variación más cara)', 'dropi-chile-woocommerce' ) : ''; ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Precio sugerido por Dropi', 'dropi-chile-woocommerce' ); ?></th><td><?php echo wp_kses_post( wc_price( $item['suggested'] ) ); ?> <span class="dropi-chile-muted"><?php esc_html_e( 'Solo como referencia.', 'dropi-chile-woocommerce' ); ?></span></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Peso', 'dropi-chile-woocommerce' ); ?></th><td><?php echo '' !== $weight ? esc_html( $weight ) : '<span class="dropi-chile-warning">' . esc_html__( 'Sin peso: habrá que completarlo antes de publicar.', 'dropi-chile-woocommerce' ) . '</span>'; ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Stock', 'dropi-chile-woocommerce' ); ?></th><td><?php echo esc_html( number_format_i18n( $item['stock'] ) ); ?></td></tr>
			<?php if ( $item['categories'] ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Categoría en Dropi', 'dropi-chile-woocommerce' ); ?></th><td><?php echo esc_html( implode( ', ', $item['categories'] ) ); ?></td></tr>
			<?php endif; ?>
		</table>

		<?php if ( 'variable' === $item['type'] ) : ?>
			<h3><?php esc_html_e( 'Variaciones', 'dropi-chile-woocommerce' ); ?></h3>
			<table class="widefat striped">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Variación', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'SKU', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Costo', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Stock', 'dropi-chile-woocommerce' ); ?></th>
				</tr></thead>
				<tbody>
					<?php foreach ( $item['variations'] as $variation ) : ?>
						<tr>
							<td><?php echo esc_html( implode( ' · ', array_map( static fn( $k, $v ) => $k . ': ' . $v, array_keys( $variation['attributes'] ), $variation['attributes'] ) ) ); ?></td>
							<td><?php echo esc_html( '' !== $variation['sku'] ? $variation['sku'] : '—' ); ?></td>
							<td class="num"><?php echo wp_kses_post( wc_price( $variation['cost'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $variation['stock'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( $item['description'] ) : ?>
			<details class="dropi-chile-description">
				<summary><?php esc_html_e( 'Descripción original', 'dropi-chile-woocommerce' ); ?></summary>
				<?php echo wp_kses_post( wpautop( $item['description'] ) ); ?>
			</details>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( Admin::url( self::TAB, array( 'product' => (string) $item['id'] ) ) ); ?>" class="dropi-chile-import">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="dropi_chile_product" value="<?php echo esc_attr( (string) $item['id'] ); ?>">

			<?php if ( $existing ) : ?>
				<h3><?php esc_html_e( 'Ya está en la tienda', 'dropi-chile-woocommerce' ); ?></h3>
				<p>
					<?php esc_html_e( 'Actualizar trae de nuevo el costo, el stock, el peso, el proveedor y las fotos o variaciones que falten. El nombre, la descripción, el precio, la categoría y el estado se quedan como están en la tienda.', 'dropi-chile-woocommerce' ); ?>
					<a href="<?php echo esc_url( (string) get_edit_post_link( $existing ) ); ?>"><?php esc_html_e( 'Abrir el producto', 'dropi-chile-woocommerce' ); ?></a>
				</p>
				<?php if ( 'variable' === $item['type'] ) : ?>
					<p>
						<label for="dropi-chile-price"><?php esc_html_e( 'Precio para variaciones nuevas', 'dropi-chile-woocommerce' ); ?></label>
						$ <input type="number" id="dropi-chile-price" name="dropi_chile_price" value="<?php echo esc_attr( (string) $initial ); ?>" min="1" step="1" class="regular-text">
					</p>
				<?php endif; ?>
				<?php submit_button( __( 'Actualizar desde Dropi', 'dropi-chile-woocommerce' ) ); ?>
			<?php else : ?>
				<h3><?php esc_html_e( 'Importar como borrador', 'dropi-chile-woocommerce' ); ?></h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dropi-chile-category"><?php esc_html_e( 'Categoría de la tienda', 'dropi-chile-woocommerce' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_categories(
								array(
									'taxonomy'          => 'product_cat',
									'name'              => 'dropi_chile_category',
									'id'                => 'dropi-chile-category',
									'hide_empty'        => false,
									'hierarchical'      => true,
									'orderby'           => 'name',
									'exclude'           => array( (int) get_option( 'default_product_cat' ) ),
									'show_option_none'  => __( 'Elige una categoría', 'dropi-chile-woocommerce' ),
									'option_none_value' => '',
									'required'          => true,
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dropi-chile-price"><?php esc_html_e( 'Precio de venta', 'dropi-chile-woocommerce' ); ?></label></th>
						<td>
							$ <input type="number" id="dropi-chile-price" name="dropi_chile_price" value="<?php echo esc_attr( (string) $initial ); ?>" min="1" step="1" required class="regular-text" aria-describedby="dropi-chile-price-help">
							<p class="description" id="dropi-chile-price-help">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: cost, 2: estimated shipping, 3: minimum margin, 4: minimum price. */
										__( 'Costo %1$s + despacho estimado %2$s con margen mínimo de %3$s: precio mínimo %4$s, redondeado a terminar en 990. Precio IVA incluido.', 'dropi-chile-woocommerce' ),
										html_entity_decode( wp_strip_all_tags( wc_price( $cost ) ) ),
										html_entity_decode( wp_strip_all_tags( wc_price( Pricing::shipping() ) ) ),
										Pricing::format_margin( Pricing::min_margin() ),
										html_entity_decode( wp_strip_all_tags( wc_price( Pricing::min_price( $cost ) ) ) )
									)
								);
								if ( 'variable' === $item['type'] ) {
									echo ' ' . esc_html__( 'Se aplica a todas las variaciones; después puedes cambiarlo en cada una.', 'dropi-chile-woocommerce' );
								}
								?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Importar como borrador', 'dropi-chile-woocommerce' ) ); ?>
			<?php endif; ?>
		</form>
		<?php
	}
}
