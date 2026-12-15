<?php
/**
 * Screen WooCommerce > Dropi Chile > Comunas.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * Table of the 346 communes with their name in Dropi, which the store can change, Dropi's
 * coverage, and the store's «Despacho» and «Pago al recibir» per commune. Changes are kept
 * apart from the plugin's data, in the option `dropi_chile_communes`, and only for the rows
 * changed, so an update of the plugin does not overwrite them. Changed names are marked
 * «Modificada» and can be restored. When the plugin's own value changed after the store's
 * change, the row shows a warning.
 */
final class Communes_Screen {

	const TAB        = 'communes';
	const NONCE      = 'dropi_chile_communes';
	const MAX_LENGTH = 60;

	// The «Restaurar» buttons belong to their own form (HTML form attribute), so that Enter in
	// a name field submits «Guardar cambios» and not the first «Restaurar» of the table.
	const RESTORE_FORM  = 'dropi-chile-restore';
	const RESTORE_NONCE = '_dropi_chile_restore_nonce';

	/**
	 * URL of the tab, keeping the given filters.
	 *
	 * @param array<string, string> $args Extra query arguments.
	 */
	private static function url( array $args = array() ): string {
		return Admin::url( self::TAB, $args );
	}

	/**
	 * Current filters: search text and region.
	 *
	 * @return array{s: string, region: string}
	 */
	private static function filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters of the table.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$region = isset( $_GET['region'] ) ? sanitize_text_field( wp_unslash( $_GET['region'] ) ) : '';
		// phpcs:enable

		return array(
			's'      => $search,
			'region' => isset( Communes::regions()[ $region ] ) ? $region : '',
		);
	}

	/**
	 * A name as Dropi writes it: capitals without accents, letters, digits, spaces, hyphens
	 * and apostrophes only.
	 *
	 * @param string $name Name typed in the screen.
	 */
	public static function sanitize_name( string $name ): string {
		$name = str_replace( array( '–', '—', '’' ), array( '-', '-', "'" ), sanitize_text_field( $name ) );
		$name = Dropi_Map::to_dropi_case( $name );
		$name = (string) preg_replace( "/[^A-Z0-9 '\\-]/", '', $name );
		$name = trim( (string) preg_replace( '/\s+/', ' ', $name ) );
		return substr( $name, 0, self::MAX_LENGTH );
	}

	/**
	 * Saves the edited names and restores a row, then goes back to the screen.
	 */
	public static function handle_post(): void {
		check_admin_referer( self::NONCE, isset( $_POST['dropi_chile_restore'] ) ? self::RESTORE_NONCE : '_wpnonce' );

		$names    = isset( $_POST['dropi_chile_names'] ) ? (array) wp_unslash( $_POST['dropi_chile_names'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each name is sanitized below.
		$shown    = isset( $_POST['dropi_chile_rows'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['dropi_chile_rows'] ) ) : array();
		$shipping = isset( $_POST['dropi_chile_shipping'] ) ? array_map( 'sanitize_text_field', array_keys( (array) wp_unslash( $_POST['dropi_chile_shipping'] ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the keys are used, sanitized.
		$cod      = isset( $_POST['dropi_chile_cod'] ) ? array_map( 'sanitize_text_field', array_keys( (array) wp_unslash( $_POST['dropi_chile_cod'] ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only the keys are used, sanitized.
		$restore  = isset( $_POST['dropi_chile_restore'] ) ? sanitize_text_field( wp_unslash( $_POST['dropi_chile_restore'] ) ) : '';
		$defaults = Dropi_Map::defaults();
		$current  = Dropi_Map::communes();
		$stored   = Dropi_Map::stored();
		$user     = wp_get_current_user();
		$changed  = 0;

		foreach ( $names as $cut => $name ) {
			$cut = (string) $cut;
			if ( ! isset( $defaults[ $cut ] ) ) {
				continue;
			}

			$name = self::sanitize_name( (string) $name );
			if ( $name === $current[ $cut ] ) {
				continue;
			}

			if ( $name === $defaults[ $cut ] ) {
				unset( $stored[ $cut ]['dropi'], $stored[ $cut ]['base'] );
			} else {
				$stored[ $cut ]['dropi'] = $name;
				$stored[ $cut ]['base']  = $defaults[ $cut ];
			}
			$stored[ $cut ]['user'] = $user->ID;
			$stored[ $cut ]['date'] = current_time( 'mysql' );
			self::log( $cut, $current[ $cut ], $name, $user->user_login );
			++$changed;
		}

		// Checkboxes: only the rows shown (the table may be filtered) and only when they change.
		foreach ( $shown as $cut ) {
			if ( ! isset( $defaults[ $cut ] ) ) {
				continue;
			}
			$rules  = Coverage::store_rules( $cut );
			$dropi  = Coverage::dropi( $cut );
			$wanted = array(
				'shipping' => in_array( $cut, $shipping, true ) || ( ! $dropi['carriers'] && $rules['shipping'] ), // Disabled boxes are not sent.
				'cod'      => in_array( $cut, $cod, true ) || ( ! $dropi['cod_carriers'] && $rules['cod'] ),
			);
			foreach ( $wanted as $key => $value ) {
				if ( $value === $rules[ $key ] ) {
					continue;
				}
				if ( $value ) {
					unset( $stored[ $cut ][ $key ] );
				} else {
					$stored[ $cut ][ $key ] = false;
				}
				$stored[ $cut ]['user'] = $user->ID;
				$stored[ $cut ]['date'] = current_time( 'mysql' );
				Logger::info(
					sprintf(
						'Comuna %1$s (%2$s): %3$s %4$s, por %5$s.',
						Communes::name( $cut ),
						$cut,
						'shipping' === $key ? 'despacho' : 'pago al recibir',
						$value ? 'activado' : 'desactivado',
						$user->user_login
					)
				);
				++$changed;
			}
		}

		if ( isset( $defaults[ $restore ] ) && isset( $stored[ $restore ]['dropi'] ) ) {
			self::log( $restore, $current[ $restore ], $defaults[ $restore ], $user->user_login );
			unset( $stored[ $restore ]['dropi'], $stored[ $restore ]['base'] );
			++$changed;
		}

		// Keep only rows that still change something.
		$stored = array_filter( $stored, static fn( $row ) => isset( $row['dropi'] ) || isset( $row['shipping'] ) || isset( $row['cod'] ) );
		update_option( Dropi_Map::OPTION, $stored, false );

		Admin::notice(
			'success',
			0 === $changed
				? __( 'No había cambios que guardar.', 'dropi-chile-woocommerce' )
				/* translators: %d: number of communes changed. */
				: sprintf( _n( 'Se guardó %d cambio.', 'Se guardaron %d cambios.', $changed, 'dropi-chile-woocommerce' ), $changed )
		);
		Admin::redirect( self::TAB, self::filters() );
	}

	/**
	 * Writes a change to WooCommerce > Estado > Registros, source dropi-chile.
	 *
	 * @param string $cut   CUT code.
	 * @param string $old   Previous name in Dropi.
	 * @param string $name  New name in Dropi.
	 * @param string $login User who made the change.
	 */
	private static function log( string $cut, string $old, string $name, string $login ): void {
		Logger::info(
			sprintf(
				'Comuna %1$s (%2$s): nombre en Dropi «%3$s» → «%4$s», por %5$s.',
				Communes::name( $cut ),
				$cut,
				'' === $old ? '(sin nombre)' : $old,
				'' === $name ? '(sin nombre)' : $name,
				$login
			)
		);
	}

	/**
	 * Rows to show: CUT code => array{name, state, region, dropi, default, change}.
	 *
	 * @param array{s: string, region: string} $filters Current filters.
	 * @return array<string, array<string, mixed>>
	 */
	private static function rows( array $filters ): array {
		$search   = Communes::normalize( $filters['s'] );
		$defaults = Dropi_Map::defaults();
		$current  = Dropi_Map::communes();
		$stored   = Dropi_Map::stored();
		$rows     = array();

		foreach ( Communes::regions() as $state => $region ) {
			if ( '' !== $filters['region'] && $state !== $filters['region'] ) {
				continue;
			}
			foreach ( $region['communes'] as $cut => $name ) {
				$cut = (string) $cut;
				if ( '' !== $search
					&& ! str_contains( Communes::normalize( $name ), $search )
					&& ! str_contains( Communes::normalize( $current[ $cut ] ?? '' ), $search )
					&& ! str_starts_with( $cut, $search ) ) {
					continue;
				}
				$rows[ $cut ] = array(
					'name'    => $name,
					'region'  => $region['name'],
					'dropi'   => $current[ $cut ] ?? '',
					'default' => $defaults[ $cut ] ?? '',
					'change'  => isset( $stored[ $cut ]['dropi'] ) ? $stored[ $cut ] : null,
				);
			}
		}

		return $rows;
	}

	/**
	 * The tab.
	 */
	public static function render(): void {
		$filters  = self::filters();
		$rows     = self::rows( $filters );
		$modified = count( array_filter( Dropi_Map::stored(), static fn( $row ) => isset( $row['dropi'] ) ) );
		?>
		<div class="dropi-chile-communes">
			<p>
				<?php esc_html_e( 'Nombre con que se envía cada comuna a Dropi. Puedes corregirlo: tus cambios se guardan aparte y una actualización del plugin no los pisa. Una comuna sin nombre no se puede enviar.', 'dropi-chile-woocommerce' ); ?>
			</p>
			<p>
				<?php esc_html_e( '«Despacho» apaga una comuna para toda la tienda; donde Dropi no llega, los productos de Dropi no se pueden comprar. «Pago al recibir» quita el pago contra entrega en esa comuna; Dropi lo quita solo donde ninguna transportadora cobra al recibir. En el checkout la comuna sigue en la lista, con el aviso «Por ahora no despachamos a …».', 'dropi-chile-woocommerce' ); ?>
			</p>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: data source, 2: coverage source, 3: coverage date, 4: number of names changed by the store. */
						__( 'Nombres: %1$s. Cobertura: %2$s del %3$s. Nombres modificados por la tienda: %4$d.', 'dropi-chile-woocommerce' ),
						Dropi_Map::source(),
						Coverage::data()['source'],
						Coverage::data()['date'] ? mysql2date( get_option( 'date_format' ), Coverage::data()['date'] ) : '—',
						$modified
					)
				);
				?>
			</p>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="dropi-chile-communes__filters">
				<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PAGE ); ?>">
				<input type="hidden" name="tab" value="<?php echo esc_attr( self::TAB ); ?>">

				<label for="dropi-chile-region"><?php esc_html_e( 'Región', 'dropi-chile-woocommerce' ); ?></label>
				<select id="dropi-chile-region" name="region">
					<option value=""><?php esc_html_e( 'Todas', 'dropi-chile-woocommerce' ); ?></option>
					<?php foreach ( Communes::regions() as $state => $region ) : ?>
						<option value="<?php echo esc_attr( $state ); ?>" <?php selected( $filters['region'], $state ); ?>><?php echo esc_html( $region['name'] ); ?></option>
					<?php endforeach; ?>
				</select>

				<label for="dropi-chile-search"><?php esc_html_e( 'Buscar', 'dropi-chile-woocommerce' ); ?></label>
				<input type="search" id="dropi-chile-search" name="s" value="<?php echo esc_attr( $filters['s'] ); ?>" placeholder="<?php esc_attr_e( 'Comuna, nombre en Dropi o código', 'dropi-chile-woocommerce' ); ?>">

				<?php submit_button( __( 'Filtrar', 'dropi-chile-woocommerce' ), 'secondary', '', false ); ?>
				<?php if ( '' !== $filters['s'] || '' !== $filters['region'] ) : ?>
					<a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Ver todas', 'dropi-chile-woocommerce' ); ?></a>
				<?php endif; ?>
			</form>

			<form method="post" action="<?php echo esc_url( self::url( $filters ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>

				<table class="widefat striped dropi-chile-communes__table">
					<caption class="screen-reader-text">
						<?php
						echo esc_html(
							/* translators: %d: number of communes shown. */
							sprintf( _n( '%d comuna', '%d comunas', count( $rows ), 'dropi-chile-woocommerce' ), count( $rows ) )
						);
						?>
					</caption>
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Comuna', 'dropi-chile-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Región', 'dropi-chile-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Nombre en Dropi', 'dropi-chile-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Estado', 'dropi-chile-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Cobertura Dropi', 'dropi-chile-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Despacho', 'dropi-chile-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Pago al recibir', 'dropi-chile-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! $rows ) : ?>
							<tr><td colspan="7"><?php esc_html_e( 'Ninguna comuna coincide con el filtro.', 'dropi-chile-woocommerce' ); ?></td></tr>
						<?php endif; ?>
						<?php foreach ( $rows as $cut => $row ) : ?>
							<?php $input_id = 'dropi-chile-name-' . $cut; ?>
							<tr<?php echo $row['change'] ? ' class="is-modified"' : ''; ?>>
								<th scope="row">
									<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $row['name'] ); ?></label>
									<span class="dropi-chile-communes__cut"><?php echo esc_html( $cut ); ?></span>
								</th>
								<td><?php echo esc_html( $row['region'] ); ?></td>
								<td>
									<input type="text" class="regular-text code" id="<?php echo esc_attr( $input_id ); ?>" name="dropi_chile_names[<?php echo esc_attr( $cut ); ?>]" value="<?php echo esc_attr( $row['dropi'] ); ?>" maxlength="<?php echo esc_attr( (string) self::MAX_LENGTH ); ?>" autocomplete="off" spellcheck="false">
								</td>
								<td>
									<?php self::status( (string) $cut, $row ); ?>
								</td>
								<?php self::coverage_cells( (string) $cut, $row['name'] ); ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php if ( $rows ) : ?>
					<?php submit_button( __( 'Guardar cambios', 'dropi-chile-woocommerce' ) ); ?>
				<?php endif; ?>
			</form>

			<form method="post" action="<?php echo esc_url( self::url( $filters ) ); ?>" id="<?php echo esc_attr( self::RESTORE_FORM ); ?>">
				<?php wp_nonce_field( self::NONCE, self::RESTORE_NONCE, false ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Cells «Cobertura Dropi», «Despacho» and «Pago al recibir». A box Dropi's coverage turns
	 * off is shown off and disabled.
	 *
	 * @param string $cut  CUT code.
	 * @param string $name Commune name.
	 */
	private static function coverage_cells( string $cut, string $name ): void {
		$dropi = Coverage::dropi( $cut );
		$rules = Coverage::store_rules( $cut );
		echo '<td>' . esc_html( Coverage::dropi_label( $cut ) ) . '<input type="hidden" name="dropi_chile_rows[]" value="' . esc_attr( $cut ) . '"></td>';

		$boxes = array(
			'shipping' => array(
				'on'     => $rules['shipping'] && $dropi['carriers'] > 0,
				'locked' => 0 === $dropi['carriers'],
				'why'    => __( 'Dropi no llega', 'dropi-chile-woocommerce' ),
				/* translators: %s: commune name. */
				'label'  => __( 'Despacho a %s', 'dropi-chile-woocommerce' ),
			),
			'cod'      => array(
				'on'     => $rules['cod'] && $dropi['cod_carriers'] > 0,
				'locked' => 0 === $dropi['cod_carriers'],
				'why'    => __( 'Dropi no cobra al recibir', 'dropi-chile-woocommerce' ),
				/* translators: %s: commune name. */
				'label'  => __( 'Pago al recibir en %s', 'dropi-chile-woocommerce' ),
			),
		);
		foreach ( $boxes as $key => $box ) {
			printf(
				'<td><label><input type="checkbox" name="dropi_chile_%1$s[%2$s]" value="1" aria-label="%3$s" %4$s %5$s> %6$s</label></td>',
				esc_attr( $key ),
				esc_attr( $cut ),
				esc_attr( sprintf( $box['label'], $name ) ),
				checked( $box['on'], true, false ),
				disabled( $box['locked'], true, false ),
				esc_html(
					$box['locked']
						/* translators: %s: reason. */
						? sprintf( __( 'Desactivado (%s)', 'dropi-chile-woocommerce' ), $box['why'] )
						: ( $box['on'] ? __( 'Activo', 'dropi-chile-woocommerce' ) : __( 'Desactivado', 'dropi-chile-woocommerce' ) )
				)
			);
		}
	}

	/**
	 * «Estado» cell: modified, plugin value, warnings and the «Restaurar» button.
	 *
	 * @param string               $cut CUT code.
	 * @param array<string, mixed> $row Row from rows().
	 */
	private static function status( string $cut, array $row ): void {
		if ( '' === $row['dropi'] ) {
			echo '<p class="dropi-chile-communes__warning">' . esc_html__( 'Sin nombre: no se puede enviar a Dropi.', 'dropi-chile-woocommerce' ) . '</p>';
		}

		if ( ! $row['change'] ) {
			if ( '' !== $row['dropi'] ) {
				echo '<span class="dropi-chile-communes__plain">' . esc_html__( 'Del plugin', 'dropi-chile-woocommerce' ) . '</span>';
			}
			return;
		}

		$change = $row['change'];
		echo '<strong class="dropi-chile-communes__badge">' . esc_html__( 'Modificada', 'dropi-chile-woocommerce' ) . '</strong> ';

		$user = isset( $change['user'] ) ? get_userdata( (int) $change['user'] ) : false;
		echo '<span class="dropi-chile-communes__meta">' . esc_html(
			sprintf(
				/* translators: 1: plugin's name in Dropi, 2: user, 3: date. */
				__( 'El plugin trae «%1$s». Cambio de %2$s, %3$s.', 'dropi-chile-woocommerce' ),
				'' === $row['default'] ? __( 'sin nombre', 'dropi-chile-woocommerce' ) : $row['default'],
				$user ? $user->display_name : __( 'un usuario eliminado', 'dropi-chile-woocommerce' ),
				isset( $change['date'] ) ? mysql2date( get_option( 'date_format' ), (string) $change['date'] ) : '—'
			)
		) . '</span>';

		if ( isset( $change['base'] ) && $change['base'] !== $row['default'] ) {
			echo '<p class="dropi-chile-communes__warning">' . esc_html(
				sprintf(
					/* translators: 1: plugin's name when the store changed it, 2: plugin's current name. */
					__( 'El plugin cambió su valor de «%1$s» a «%2$s» después de tu cambio. Revisa cuál corresponde.', 'dropi-chile-woocommerce' ),
					'' === $change['base'] ? __( 'sin nombre', 'dropi-chile-woocommerce' ) : $change['base'],
					'' === $row['default'] ? __( 'sin nombre', 'dropi-chile-woocommerce' ) : $row['default']
				)
			) . '</p>';
		}

		printf(
			' <button type="submit" class="button button-small" form="%4$s" name="dropi_chile_restore" value="%1$s" aria-label="%2$s">%3$s</button>',
			esc_attr( $cut ),
			/* translators: %s: commune name. */
			esc_attr( sprintf( __( 'Restaurar el nombre del plugin para %s', 'dropi-chile-woocommerce' ), $row['name'] ) ),
			esc_html__( 'Restaurar', 'dropi-chile-woocommerce' ),
			esc_attr( self::RESTORE_FORM )
		);
	}
}
