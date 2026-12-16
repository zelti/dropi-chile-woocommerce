<?php
/**
 * Tab WooCommerce > Dropi Chile > Importados.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Product;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * The store's products that came from Dropi: status, supplier, cost, price, margin, stock and
 * the last hourly check, with filters by text, supplier, status and «needs review».
 */
final class Imported_Screen {

	const TAB      = 'imported';
	const PER_PAGE = 20;

	/**
	 * Nothing is sent from this tab.
	 */
	public static function handle_post(): void {}

	/**
	 * The tab.
	 */
	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list.
		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$supplier = isset( $_GET['supplier'] ) ? absint( $_GET['supplier'] ) : 0;
		$status   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$review   = ! empty( $_GET['review'] );
		$page     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$statuses = array(
			'publish' => __( 'Publicado', 'dropi-chile-woocommerce' ),
			'draft'   => __( 'Borrador', 'dropi-chile-woocommerce' ),
			'pending' => __( 'Pendiente', 'dropi-chile-woocommerce' ),
			'private' => __( 'Privado', 'dropi-chile-woocommerce' ),
		);
		if ( ! isset( $statuses[ $status ] ) ) {
			$status = '';
		}

		$meta = array(
			array(
				'key'     => Importer::META_ID,
				'compare' => 'EXISTS',
			),
		);
		if ( $supplier ) {
			$meta[] = array(
				'key'   => Importer::META_SUPPLIER_ID,
				'value' => (string) $supplier,
			);
		}
		if ( $review ) {
			$meta[] = array(
				'key'     => Sync::META_REVIEW,
				'compare' => 'EXISTS',
			);
		}
		$query = new WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => $status ? $status : array_keys( $statuses ),
				'posts_per_page' => self::PER_PAGE,
				'paged'          => $page,
				's'              => $search,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'meta_query'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin list, paged.
			)
		);
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="dropi-chile-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PAGE ); ?>">
			<input type="hidden" name="tab" value="<?php echo esc_attr( self::TAB ); ?>">
			<p class="dropi-chile-filters__row">
				<label for="dropi-chile-imported-search"><?php esc_html_e( 'Buscar', 'dropi-chile-woocommerce' ); ?></label>
				<input type="search" id="dropi-chile-imported-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Nombre o SKU', 'dropi-chile-woocommerce' ); ?>">

				<label for="dropi-chile-imported-supplier"><?php esc_html_e( 'Proveedor', 'dropi-chile-woocommerce' ); ?></label>
				<select id="dropi-chile-imported-supplier" name="supplier">
					<option value=""><?php esc_html_e( 'Todos', 'dropi-chile-woocommerce' ); ?></option>
					<?php foreach ( self::suppliers() as $id => $name ) : ?>
						<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $supplier, $id ); ?>><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</select>

				<label for="dropi-chile-imported-status"><?php esc_html_e( 'Estado', 'dropi-chile-woocommerce' ); ?></label>
				<select id="dropi-chile-imported-status" name="status">
					<option value=""><?php esc_html_e( 'Todos', 'dropi-chile-woocommerce' ); ?></option>
					<?php foreach ( $statuses as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>

				<label><input type="checkbox" name="review" value="1" <?php checked( $review ); ?>> <?php esc_html_e( 'Solo los que hay que revisar', 'dropi-chile-woocommerce' ); ?></label>
				<?php submit_button( __( 'Filtrar', 'dropi-chile-woocommerce' ), 'secondary', '', false ); ?>
				<?php if ( $search || $supplier || $status || $review ) : ?>
					<a href="<?php echo esc_url( Admin::url( self::TAB ) ); ?>"><?php esc_html_e( 'Quitar filtros', 'dropi-chile-woocommerce' ); ?></a>
				<?php endif; ?>
			</p>
		</form>

		<p class="dropi-chile-muted">
			<?php
			/* translators: %d: number of products. */
			echo esc_html( sprintf( _n( '%d producto de Dropi', '%d productos de Dropi', (int) $query->found_posts, 'dropi-chile-woocommerce' ), (int) $query->found_posts ) );
			?>
		</p>

		<table class="widefat striped dropi-chile-catalog">
			<thead>
				<tr>
					<th scope="col" class="dropi-chile-catalog__photo"><span class="screen-reader-text"><?php esc_html_e( 'Foto', 'dropi-chile-woocommerce' ); ?></span></th>
					<th scope="col"><?php esc_html_e( 'Producto', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Proveedor', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Estado', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Costo', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Precio', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Margen', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Stock', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Revisado en Dropi', 'dropi-chile-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $query->posts ) : ?>
					<tr>
						<td colspan="9">
							<?php esc_html_e( 'No hay productos de Dropi con estos filtros.', 'dropi-chile-woocommerce' ); ?>
							<a href="<?php echo esc_url( Admin::url( Catalog_Screen::TAB ) ); ?>"><?php esc_html_e( 'Ir al catálogo', 'dropi-chile-woocommerce' ); ?></a>
						</td>
					</tr>
				<?php endif; ?>
				<?php
				foreach ( $query->posts as $post ) :
					$product = wc_get_product( $post );
					if ( $product instanceof WC_Product ) {
						self::row( $product, $statuses );
					}
				endforeach;
				?>
			</tbody>
		</table>

		<p class="dropi-chile-pages">
			<?php
			$args = array(
				's'        => $search,
				'supplier' => $supplier ? (string) $supplier : '',
				'status'   => $status,
				'review'   => $review ? '1' : '',
			);
			if ( $page > 1 ) {
				printf( '<a class="button" href="%s">%s</a> ', esc_url( Admin::url( self::TAB, $args + array( 'paged' => $page > 2 ? (string) ( $page - 1 ) : '' ) ) ), esc_html__( '← Anteriores', 'dropi-chile-woocommerce' ) );
			}
			if ( $page < (int) $query->max_num_pages ) {
				printf( '<a class="button" href="%s">%s</a>', esc_url( Admin::url( self::TAB, $args + array( 'paged' => (string) ( $page + 1 ) ) ) ), esc_html__( 'Siguientes →', 'dropi-chile-woocommerce' ) );
			}
			?>
		</p>
		<?php
	}

	/**
	 * One product.
	 *
	 * @param WC_Product            $product  Product.
	 * @param array<string, string> $statuses Status labels.
	 */
	private static function row( WC_Product $product, array $statuses ): void {
		$dropi_id = (int) $product->get_meta( Importer::META_ID );
		$supplier = (string) $product->get_meta( Importer::META_SUPPLIER_NAME );
		if ( '' === $supplier ) {
			$supplier_id = (int) $product->get_meta( Importer::META_SUPPLIER_ID );
			/* translators: %d: Dropi supplier id. */
			$supplier = $supplier_id ? sprintf( __( 'id %d', 'dropi-chile-woocommerce' ), $supplier_id ) : '—';
		}
		$summary = Pricing::summary( $product );
		$margin  = $summary['margin'];
		$low     = null === $margin || $margin < Pricing::min_margin();
		$synced  = (int) $product->get_meta( Importer::META_SYNCED );
		$missing = (bool) $product->get_meta( Sync::META_MISSING );
		$edit    = (string) get_edit_post_link( $product->get_id() );
		?>
		<tr>
			<td class="dropi-chile-catalog__photo">
				<?php echo $product->get_image_id() ? wp_get_attachment_image( $product->get_image_id(), array( 56, 56 ) ) : ''; ?>
			</td>
			<td>
				<a href="<?php echo esc_url( $edit ); ?>"><strong><?php echo esc_html( $product->get_name() ); ?></strong></a>
				<?php if ( $product->get_meta( Sync::META_REVIEW ) ) : ?>
					<strong class="dropi-chile-low"><?php esc_html_e( 'Revisar', 'dropi-chile-woocommerce' ); ?></strong>
				<?php endif; ?>
				<span class="dropi-chile-muted">
					<?php
					/* translators: 1: SKU, 2: Dropi id. */
					echo esc_html( sprintf( __( 'SKU %1$s · id %2$d', 'dropi-chile-woocommerce' ), '' !== $product->get_sku() ? $product->get_sku() : '—', $dropi_id ) );
					$supplier_sku = (string) $product->get_meta( Importer::META_SUPPLIER_SKU );
					if ( '' !== $supplier_sku && $supplier_sku !== $product->get_sku() ) {
						/* translators: %s: supplier's SKU. */
						echo esc_html( ' · ' . sprintf( __( 'SKU del proveedor %s', 'dropi-chile-woocommerce' ), $supplier_sku ) );
					}
					?>
					· <a href="<?php echo esc_url( Admin::url( Catalog_Screen::TAB, array( 'product' => (string) $dropi_id ) ) ); ?>"><?php esc_html_e( 'Ver en Dropi', 'dropi-chile-woocommerce' ); ?></a>
				</span>
			</td>
			<td><?php echo esc_html( $supplier ); ?></td>
			<td><?php echo esc_html( $statuses[ $product->get_status() ] ?? $product->get_status() ); ?></td>
			<td class="num"><?php echo null === $summary['cost'] ? '—' : wp_kses_post( wc_price( $summary['cost'] ) ) . ( $summary['varies'] ? '+' : '' ); ?></td>
			<td class="num"><?php echo '' !== $product->get_price() ? wp_kses_post( $product->get_price_html() ) : '—'; ?></td>
			<td class="num"><span class="<?php echo esc_attr( $low ? 'dropi-chile-low' : '' ); ?>"><?php echo esc_html( Pricing::format_margin( $margin ) ); ?></span></td>
			<td class="num">
				<?php
				if ( $missing ) {
					echo '<span class="dropi-chile-low">' . esc_html__( 'Ya no está en Dropi', 'dropi-chile-woocommerce' ) . '</span>';
				} elseif ( $product->managing_stock() || $product->is_type( 'variable' ) ) {
					echo esc_html( $product->is_in_stock() ? number_format_i18n( (int) self::stock( $product ) ) : __( 'Agotado', 'dropi-chile-woocommerce' ) );
				} else {
					echo esc_html( $product->is_in_stock() ? __( 'Hay', 'dropi-chile-woocommerce' ) : __( 'Agotado', 'dropi-chile-woocommerce' ) );
				}
				?>
			</td>
			<td>
				<?php
				echo esc_html(
					$synced
						/* translators: %s: time ago. */
						? sprintf( __( 'hace %s', 'dropi-chile-woocommerce' ), human_time_diff( $synced ) )
						: __( 'Nunca', 'dropi-chile-woocommerce' )
				);
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Units in stock (all variations of a variable product).
	 *
	 * @param WC_Product $product Product.
	 */
	private static function stock( WC_Product $product ): int {
		if ( ! $product->is_type( 'variable' ) ) {
			return (int) $product->get_stock_quantity();
		}
		$total = 0;
		foreach ( $product->get_children() as $child_id ) {
			$child  = wc_get_product( $child_id );
			$total += $child ? (int) $child->get_stock_quantity() : 0;
		}
		return $total;
	}

	/**
	 * Suppliers of the imported products, id => name.
	 *
	 * @return array<int, string>
	 */
	private static function suppliers(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Small admin list.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ids.meta_value AS id, MAX(names.meta_value) AS name FROM {$wpdb->postmeta} ids
				LEFT JOIN {$wpdb->postmeta} names ON names.post_id = ids.post_id AND names.meta_key = %s
				WHERE ids.meta_key = %s AND ids.meta_value <> '' GROUP BY ids.meta_value",
				Importer::META_SUPPLIER_NAME,
				Importer::META_SUPPLIER_ID
			)
		);
		$list = array();
		foreach ( (array) $rows as $row ) {
			$id = absint( $row->id );
			if ( $id ) {
				/* translators: %d: Dropi supplier id. */
				$list[ $id ] = '' !== (string) $row->name ? sanitize_text_field( (string) $row->name ) : sprintf( __( 'id %d', 'dropi-chile-woocommerce' ), $id );
			}
		}
		natcasesort( $list );
		return $list;
	}
}
