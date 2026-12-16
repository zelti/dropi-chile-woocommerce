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

	const TAB       = 'catalog';
	const NONCE     = 'dropi_chile_import';
	const PER_PAGE  = 20;
	const SUPPLIERS = 'dropi_chile_suppliers';
	const SCAN      = 'dropi_chile_suppliers_scan';
	const SCAN_MAX  = 10;

	/**
	 * Imports the chosen product, then opens it.
	 */
	public static function handle_post(): void {
		check_admin_referer( self::NONCE );

		if ( isset( $_POST['dropi_chile_scan_suppliers'] ) ) {
			self::scan_suppliers();
		}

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
	 * Adds the supplier's name and the warehouse's city, which products/v2 does not send, from
	 * the catalog search.
	 *
	 * @param array<string, mixed> $raw Product from products/v2.
	 * @return array<string, mixed>
	 */
	private static function with_supplier_name( array $raw ): array {
		if ( ( ! empty( $raw['user']['store_name'] ) || ! empty( $raw['user']['name'] ) ) && ! empty( $raw['warehouse_product'][0]['warehouse']['city'] ) ) {
			return $raw;
		}
		$keywords = (string) ( $raw['sku'] ?? '' ) !== '' ? (string) $raw['sku'] : (string) ( $raw['name'] ?? '' );
		$results  = Api::products( $keywords, 1, 20 );
		foreach ( is_wp_error( $results ) ? array() : $results as $item ) {
			if ( (int) ( $item['id'] ?? 0 ) === (int) ( $raw['id'] ?? 0 ) ) {
				if ( is_array( $item['user'] ?? null ) ) {
					$raw['user'] = array_merge( (array) ( $raw['user'] ?? array() ), $item['user'] );
				}
				// The search sends each warehouse with its name and city; products/v2 does not.
				if ( ! empty( $item['warehouse_product'][0]['warehouse'] ) ) {
					$raw['warehouse_product'] = $item['warehouse_product'];
				}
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
		$filters = array(
			'keywords' => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'in_stock' => ! empty( $_GET['stock'] ),
			'verified' => ! empty( $_GET['verified'] ),
			'supplier' => 0,
			'min'      => isset( $_GET['min'] ) ? Settings::amount( wp_unslash( $_GET['min'] ) ) : 0, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only its digits are kept.
			'max'      => isset( $_GET['max'] ) ? Settings::amount( wp_unslash( $_GET['max'] ) ) : 0, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only its digits are kept.
		);
		$start   = isset( $_GET['start'] ) ? absint( $_GET['start'] ) : 0;
		$typed   = isset( $_GET['supplier'] ) ? sanitize_text_field( wp_unslash( $_GET['supplier'] ) ) : '';
		// phpcs:enable
		$filters['supplier'] = self::supplier_id( $typed );
		if ( $filters['min'] && $filters['max'] && $filters['min'] > $filters['max'] ) {
			[ $filters['min'], $filters['max'] ] = array( $filters['max'], $filters['min'] );
		}

		// Search first: the suppliers of these results join the filter's list.
		$found     = self::find( $filters, $start );
		$suppliers = self::suppliers();
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="dropi-chile-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PAGE ); ?>">
			<input type="hidden" name="tab" value="<?php echo esc_attr( self::TAB ); ?>">
			<p class="dropi-chile-filters__row">
				<label for="dropi-chile-catalog-search"><?php esc_html_e( 'Buscar en Dropi', 'dropi-chile-woocommerce' ); ?></label>
				<input type="search" id="dropi-chile-catalog-search" name="s" value="<?php echo esc_attr( $filters['keywords'] ); ?>" placeholder="<?php esc_attr_e( 'Nombre o SKU', 'dropi-chile-woocommerce' ); ?>">

				<label for="dropi-chile-catalog-supplier"><?php esc_html_e( 'Proveedor', 'dropi-chile-woocommerce' ); ?></label>
				<input type="text" id="dropi-chile-catalog-supplier" name="supplier" list="dropi-chile-supplier-list" autocomplete="off" class="dropi-chile-supplier" value="<?php echo esc_attr( $filters['supplier'] ? self::supplier_label( $filters['supplier'], $suppliers ) : $typed ); ?>" placeholder="<?php echo esc_attr( sprintf( /* translators: %d: number of known suppliers. */ _n( 'Todos (%d conocido)', 'Todos (%d conocidos)', count( $suppliers ), 'dropi-chile-woocommerce' ), count( $suppliers ) ) ); ?>">
				<datalist id="dropi-chile-supplier-list">
					<?php foreach ( $suppliers as $id => $name ) : ?>
						<option value="<?php echo esc_attr( self::supplier_label( $id, $suppliers ) ); ?>"></option>
					<?php endforeach; ?>
				</datalist>

			</p>
			<p class="dropi-chile-filters__row">
				<span id="dropi-chile-catalog-cost"><?php esc_html_e( 'Costo', 'dropi-chile-woocommerce' ); ?></span>
				<label for="dropi-chile-catalog-min" class="screen-reader-text"><?php esc_html_e( 'Costo desde', 'dropi-chile-woocommerce' ); ?></label>
				<?php Admin::money_input( 'min', 'dropi-chile-catalog-min', $filters['min'], array( 'placeholder' => __( 'desde', 'dropi-chile-woocommerce' ) ), true ); ?>
				<label for="dropi-chile-catalog-max" class="screen-reader-text"><?php esc_html_e( 'Costo hasta', 'dropi-chile-woocommerce' ); ?></label>
				<?php Admin::money_input( 'max', 'dropi-chile-catalog-max', $filters['max'], array( 'placeholder' => __( 'hasta', 'dropi-chile-woocommerce' ) ), true ); ?>
				<label><input type="checkbox" name="stock" value="1" <?php checked( $filters['in_stock'] ); ?>> <?php esc_html_e( 'Solo con stock', 'dropi-chile-woocommerce' ); ?></label>
				<label><input type="checkbox" name="verified" value="1" <?php checked( $filters['verified'] ); ?>> <?php esc_html_e( 'Solo proveedores verificados', 'dropi-chile-woocommerce' ); ?></label>
				<?php submit_button( __( 'Buscar', 'dropi-chile-woocommerce' ), 'secondary', '', false ); ?>
				<?php if ( array_filter( $filters ) || '' !== $typed ) : ?>
					<a href="<?php echo esc_url( Admin::url( self::TAB ) ); ?>"><?php esc_html_e( 'Quitar filtros', 'dropi-chile-woocommerce' ); ?></a>
				<?php endif; ?>
			</p>
			<?php if ( '' !== $typed && ! $filters['supplier'] ) : ?>
				<p class="dropi-chile-low"><?php esc_html_e( 'No encontré ese proveedor en la lista: se muestran todos. Elige uno de las sugerencias o actualiza la lista.', 'dropi-chile-woocommerce' ); ?></p>
			<?php endif; ?>
		</form>
		<form method="post" action="<?php echo esc_url( Admin::url( self::TAB ) ); ?>" class="dropi-chile-filters__row">
			<?php wp_nonce_field( self::NONCE ); ?>
			<span class="description"><?php esc_html_e( 'Dropi no entrega una lista de proveedores: la del filtro se arma con los que aparecen en las búsquedas. El costo es lo que cobra el proveedor, sin despacho.', 'dropi-chile-woocommerce' ); ?></span>
			<?php submit_button( __( 'Buscar más proveedores', 'dropi-chile-woocommerce' ), 'secondary small', 'dropi_chile_scan_suppliers', false ); ?>
		</form>
		<?php

		if ( is_wp_error( $found ) ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $found->get_error_message() ) );
			return;
		}
		$results = $found['items'];

		$products = array_map( array( Importer::class, 'normalize' ), array_filter( $results, 'is_array' ) );
		$imported = Importer::find_many( array_column( $products, 'id' ) );
		$shown    = count( $results );
		if ( $shown ) {
			$last = $start + $shown;
			if ( null === $found['next'] && 0 === $start ) {
				/* translators: %d: number of products. */
				$range = sprintf( _n( '%d producto.', '%d productos.', $shown, 'dropi-chile-woocommerce' ), $shown );
			} elseif ( null === $found['next'] ) {
				$range = sprintf(
					/* translators: 1: first row, 2: last row, 3: total. */
					__( 'Productos %1$d–%2$d de %3$d.', 'dropi-chile-woocommerce' ),
					$start + 1,
					$last,
					$last
				);
			} else {
				$range = sprintf(
					/* translators: 1: first row, 2: last row. */
					__( 'Productos %1$d–%2$d; hay más. Dropi no informa el total de una búsqueda.', 'dropi-chile-woocommerce' ),
					$start + 1,
					$last
				);
			}
			printf( '<p class="dropi-chile-muted">%s</p>', esc_html( $range ) );
		}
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
			$args = array_filter(
				array(
					's'        => $filters['keywords'],
					'stock'    => $filters['in_stock'] ? '1' : '',
					'verified' => $filters['verified'] ? '1' : '',
					'supplier' => $filters['supplier'] ? (string) $filters['supplier'] : '',
					'min'      => $filters['min'] ? (string) $filters['min'] : '',
					'max'      => $filters['max'] ? (string) $filters['max'] : '',
				)
			);
			if ( $start > 0 ) {
				$previous = max( 0, $start - self::PER_PAGE );
				printf(
					'<a class="button" href="%s">%s</a> ',
					esc_url( Admin::url( self::TAB, $args + ( $previous ? array( 'start' => (string) $previous ) : array() ) ) ),
					esc_html__( '← Anteriores', 'dropi-chile-woocommerce' )
				);
			}
			if ( null !== $found['next'] ) {
				printf( '<a class="button" href="%s">%s</a>', esc_url( Admin::url( self::TAB, $args + array( 'start' => (string) $found['next'] ) ) ), esc_html__( 'Siguientes →', 'dropi-chile-woocommerce' ) );
			}
			?>
		</p>
		<?php
	}

	/**
	 * One page of results, filtered by Dropi (text, supplier, cost and stock). Dropi's category
	 * filter does not work (always empty), so the catalog has none.
	 *
	 * @param array<string, mixed> $filters Filters for Api::search().
	 * @param int                  $start   First Dropi row.
	 * @return array{items: array<int, array<string, mixed>>, next: int|null}|\WP_Error
	 */
	private static function find( array $filters, int $start ) {
		$items = Api::search( $filters, $start, self::PER_PAGE );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		self::remember_suppliers( $items );
		return array(
			'items' => $items,
			'next'  => count( $items ) >= self::PER_PAGE ? $start + self::PER_PAGE : null,
		);
	}

	/**
	 * Suppliers seen in searches, id => name. Dropi has no list of suppliers, so the filter
	 * offers the ones the store has already come across.
	 *
	 * @return array<int, string>
	 */
	private static function suppliers(): array {
		$list = (array) get_option( self::SUPPLIERS, array() );
		natcasesort( $list );
		return $list;
	}

	/**
	 * Supplier id from the filter field: an id (page links), «Name · id» (a suggestion) or a
	 * name, exact or the only one that contains the text. 0 when it is none of them.
	 *
	 * @param string $typed Field value.
	 */
	private static function supplier_id( string $typed ): int {
		$typed = trim( $typed );
		if ( '' === $typed ) {
			return 0;
		}
		if ( ctype_digit( $typed ) ) {
			return absint( $typed );
		}
		if ( preg_match( '/·\s*(\d+)$/u', $typed, $match ) ) {
			return absint( $match[1] );
		}
		$found = array();
		foreach ( self::suppliers() as $id => $name ) {
			if ( 0 === strcasecmp( $name, $typed ) ) {
				return (int) $id;
			}
			if ( false !== mb_stripos( $name, $typed ) ) {
				$found[] = (int) $id;
			}
		}
		return 1 === count( $found ) ? $found[0] : 0;
	}

	/**
	 * «Name · id», as the filter shows a supplier.
	 *
	 * @param int                $id        Supplier id.
	 * @param array<int, string> $suppliers Known suppliers.
	 */
	private static function supplier_label( int $id, array $suppliers ): string {
		return isset( $suppliers[ $id ] ) ? $suppliers[ $id ] . ' · ' . $id : (string) $id;
	}

	/**
	 * Reads the next pages of the catalog only to learn suppliers. Each press continues where
	 * the last one stopped (option SCAN) and starts over after the end.
	 */
	private static function scan_suppliers(): void {
		$before = count( self::suppliers() );
		$start  = absint( get_option( self::SCAN, 0 ) );
		$pages  = 0;
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Up to 10 Dropi requests of ~3 s.
		}
		while ( $pages < self::SCAN_MAX ) {
			$items = Api::search( array(), $start, Api::PAGE_MAX );
			if ( is_wp_error( $items ) ) {
				Admin::notice( 'error', $items->get_error_message() );
				break;
			}
			self::remember_suppliers( $items );
			++$pages;
			$start = count( $items ) < Api::PAGE_MAX ? 0 : $start + Api::PAGE_MAX;
			if ( 0 === $start ) {
				break;
			}
		}
		update_option( self::SCAN, $start, false );
		$added = count( self::suppliers() ) - $before;
		Admin::notice(
			'success',
			sprintf(
				/* translators: 1: products read, 2: new suppliers, 3: total suppliers. */
				__( 'Revisé %1$d productos de Dropi: %2$d proveedores nuevos, %3$d en total. Vuelve a presionar para seguir con los siguientes.', 'dropi-chile-woocommerce' ),
				$pages * Api::PAGE_MAX,
				$added,
				count( self::suppliers() )
			)
		);
		Admin::redirect( self::TAB );
	}

	/**
	 * Adds the suppliers of some results to the filter's list.
	 *
	 * @param array<int, mixed> $items Products from products/index.
	 */
	private static function remember_suppliers( array $items ): void {
		$list = (array) get_option( self::SUPPLIERS, array() );
		$new  = $list;
		foreach ( $items as $item ) {
			$user = is_array( $item ) && is_array( $item['user'] ?? null ) ? $item['user'] : array();
			$id   = (int) ( $user['id'] ?? 0 );
			$name = sanitize_text_field( (string) ( $user['store_name'] ?? $user['name'] ?? '' ) );
			if ( $id && '' !== $name ) {
				$new[ $id ] = $name;
			}
		}
		if ( $new !== $list ) {
			update_option( self::SUPPLIERS, array_slice( $new, -500, null, true ), false );
		}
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
