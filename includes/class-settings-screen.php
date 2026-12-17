<?php
/**
 * Tab WooCommerce > Dropi Chile > Ajustes.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * Token (shown only by its last four characters), «Probar conexión» and the settings.
 */
final class Settings_Screen {

	const NONCE = 'dropi_chile_settings';

	/**
	 * Saves the settings, the token, or tests the connection.
	 */
	public static function handle_post(): void {
		check_admin_referer( self::NONCE );
		$section = isset( $_POST['dropi_chile_section'] ) ? sanitize_key( wp_unslash( $_POST['dropi_chile_section'] ) ) : '';
		$section = isset( self::SECTION_KEYS[ $section ] ) ? $section : 'general';
		$back    = array( 'section' => $section );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is cleaned in Settings::save().
		$input = isset( $_POST['dropi_chile'] ) ? (array) wp_unslash( $_POST['dropi_chile'] ) : array();

		if ( ! empty( $_POST['dropi_chile_delete_token'] ) ) {
			Settings::delete_token();
			Logger::info( sprintf( 'Token borrado por %s.', wp_get_current_user()->user_login ) );
			Admin::notice( 'success', __( 'Se borró el token guardado.', 'dropi-chile-woocommerce' ) );
			Admin::redirect( 'settings', $back );
		}

		// A token is never cleaned with sanitize_text_field() (it could alter it): only trimmed.
		$token = isset( $_POST['dropi_chile_token'] ) ? trim( (string) wp_unslash( $_POST['dropi_chile_token'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Stored encrypted, never printed.
		if ( '' !== $token ) {
			if ( preg_match( '/\s/', $token ) || strlen( $token ) > 2048 ) {
				Admin::notice( 'error', __( 'El token no puede tener espacios. No se guardó.', 'dropi-chile-woocommerce' ) );
			} else {
				Settings::save_token( $token );
				Logger::info( sprintf( 'Token guardado por %s (termina en %s).', wp_get_current_user()->user_login, Settings::token_hint() ) );
				Admin::notice( 'success', __( 'Se guardó el token.', 'dropi-chile-woocommerce' ) );
			}
		}

		if ( ! empty( $_POST['dropi_chile_sync'] ) ) {
			Sync::run_now();
			Admin::notice( 'success', __( 'Se puso en cola la revisión de stock y costo. Termina en unos minutos; los cambios quedan en cada producto y en el correo de avisos.', 'dropi-chile-woocommerce' ) );
			Admin::redirect( 'settings', $back );
		}

		Settings::save( $input, self::SECTION_KEYS[ $section ] );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is cleaned in Carriers::save().
		$rows = isset( $_POST['dropi_chile_carriers'] ) ? (array) wp_unslash( $_POST['dropi_chile_carriers'] ) : null;
		if ( null !== $rows ) {
			Carriers::save( $rows );
		}

		if ( ! empty( $_POST['dropi_chile_carriers_sync'] ) ) {
			$result = Carriers::sync( true );
			if ( is_wp_error( $result ) ) {
				Admin::notice( 'error', $result->get_error_message() );
			} elseif ( $result['added'] || $result['off'] ) {
				$text = array();
				if ( $result['added'] ) {
					/* translators: %s: carriers. */
					$text[] = sprintf( __( 'Nuevos (apagados hasta que los revises): %s.', 'dropi-chile-woocommerce' ), implode( ', ', $result['added'] ) );
				}
				if ( $result['off'] ) {
					/* translators: %s: carriers. */
					$text[] = sprintf( __( 'Ya no están en Dropi y se apagaron: %s.', 'dropi-chile-woocommerce' ), implode( ', ', $result['off'] ) );
				}
				Admin::notice( 'success', implode( ' ', $text ) );
			} else {
				Admin::notice( 'success', __( 'Los couriers están al día con Dropi.', 'dropi-chile-woocommerce' ) );
			}
			Admin::redirect( 'settings', $back );
		}

		// «Probar conexión» is the form's first button, so Enter lands here too: it also saves.
		if ( ! empty( $_POST['dropi_chile_test'] ) ) {
			$result = Api::test_connection();
			if ( true === $result ) {
				Admin::notice( 'success', __( 'Conexión con Dropi correcta.', 'dropi-chile-woocommerce' ) );
			} else {
				Admin::notice( 'error', $result->get_error_message() );
			}
			Admin::redirect( 'settings', $back );
		}

		Admin::notice( 'success', __( 'Se guardaron los ajustes.', 'dropi-chile-woocommerce' ) );
		Admin::redirect( 'settings', $back );
	}

	/**
	 * The tab.
	 */
	public static function render(): void {
		$settings = Settings::all();
		$source   = Settings::token_source();
		$section  = self::section();
		?>
		<ul class="subsubsub dropi-chile-sections">
			<?php
			$last = array_key_last( self::sections() );
			foreach ( self::sections() as $slug => $label ) :
				?>
				<li><a href="<?php echo esc_url( Admin::url( 'settings', array( 'section' => $slug ) ) ); ?>"<?php echo $slug === $section ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a><?php echo $slug === $last ? '' : ' |'; ?></li>
			<?php endforeach; ?>
		</ul>
		<br class="clear">
		<form method="post" action="<?php echo esc_url( Admin::url( 'settings', array( 'section' => $section ) ) ); ?>">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="dropi_chile_section" value="<?php echo esc_attr( $section ); ?>">

			<?php if ( 'general' === $section ) : ?>
			<h2><?php esc_html_e( 'Conexión', 'dropi-chile-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="dropi-chile-token"><?php esc_html_e( 'Token de integración', 'dropi-chile-woocommerce' ); ?></label></th>
					<td>
						<?php if ( 'constant' === $source ) : ?>
							<p>
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: last characters of the token. */
										__( 'Definido en wp-config.php con la constante DROPI_CHILE_TOKEN (termina en %s). Tiene prioridad sobre el token guardado aquí.', 'dropi-chile-woocommerce' ),
										Settings::token_hint()
									)
								);
								?>
							</p>
						<?php else : ?>
							<input type="password" class="regular-text code" id="dropi-chile-token" name="dropi_chile_token" value="" autocomplete="new-password" spellcheck="false" aria-describedby="dropi-chile-token-help">
							<p class="description" id="dropi-chile-token-help">
								<?php
								if ( 'option' === $source ) {
									echo esc_html(
										sprintf(
											/* translators: %s: last characters of the token. */
											__( 'Hay un token guardado (termina en %s). Escribe otro solo para reemplazarlo.', 'dropi-chile-woocommerce' ),
											Settings::token_hint()
										)
									);
								} elseif ( Settings::token_unreadable() ) {
									esc_html_e( 'Hay un token guardado que ya no se puede leer (cambiaron las claves de wp-config.php). Vuelve a escribirlo.', 'dropi-chile-woocommerce' );
								} else {
									esc_html_e( 'Se crea en Dropi, en Mis integraciones. Se guarda cifrado y no se vuelve a mostrar.', 'dropi-chile-woocommerce' );
								}
								?>
							</p>
							<?php if ( 'option' === $source || Settings::token_unreadable() ) : ?>
								<p><label><input type="checkbox" name="dropi_chile_delete_token" value="1"> <?php esc_html_e( 'Borrar el token guardado', 'dropi-chile-woocommerce' ); ?></label></p>
							<?php endif; ?>
						<?php endif; ?>
						<p>
							<button type="submit" class="button" name="dropi_chile_test" value="1"><?php esc_html_e( 'Guardar y probar conexión', 'dropi-chile-woocommerce' ); ?></button>
						</p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Stock y costo', 'dropi-chile-woocommerce' ); ?></h2>
			<p>
				<?php esc_html_e( 'Cada hora se revisan en Dropi el stock y el costo de los productos importados. El stock se actualiza solo; el precio de venta nunca cambia solo: si sube el costo, llega un aviso.', 'dropi-chile-woocommerce' ); ?>
				<?php
				$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Sync::HOOK, array(), Sync::GROUP ) : false;
				if ( is_int( $next ) ) {
					/* translators: %s: date and time. */
					echo esc_html( sprintf( __( 'Próxima revisión: %s.', 'dropi-chile-woocommerce' ), wp_date( get_option( 'date_format' ) . ' H:i', $next ) ) );
				}
				?>
			</p>
			<p><button type="submit" class="button" name="dropi_chile_sync" value="1"><?php esc_html_e( 'Revisar ahora', 'dropi-chile-woocommerce' ); ?></button></p>

			<?php elseif ( 'products' === $section ) : ?>
			<h2><?php esc_html_e( 'Precios', 'dropi-chile-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="dropi-chile-margin"><?php esc_html_e( 'Margen mínimo', 'dropi-chile-woocommerce' ); ?></label></th>
					<td>
						<input type="number" class="small-text" id="dropi-chile-margin" name="dropi_chile[min_margin]" value="<?php echo esc_attr( (string) $settings['min_margin'] ); ?>" min="0" max="90" step="1" aria-describedby="dropi-chile-margin-help"> %
						<p class="description" id="dropi-chile-margin-help"><?php esc_html_e( 'Ganancia mínima sobre el precio de venta, después de pagar el costo y el despacho estimado. Un producto de Dropi bajo este margen no se puede publicar.', 'dropi-chile-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dropi-chile-shipping"><?php esc_html_e( 'Despacho estimado por proveedor', 'dropi-chile-woocommerce' ); ?></label></th>
					<td>
						<?php Admin::money_input( 'dropi_chile[shipping_estimate]', 'dropi-chile-shipping', (int) $settings['shipping_estimate'], array( 'aria-describedby' => 'dropi-chile-shipping-help' ) ); ?>
						<p class="description" id="dropi-chile-shipping-help"><?php esc_html_e( 'Lo que cobra Dropi por cada envío. Se usa para calcular la ganancia real; no cambia lo que paga el cliente.', 'dropi-chile-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Productos', 'dropi-chile-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="dropi-chile-sku-prefix"><?php esc_html_e( 'Prefijo del SKU', 'dropi-chile-woocommerce' ); ?></label></th>
					<td>
						<input type="text" class="small-text" id="dropi-chile-sku-prefix" name="dropi_chile[sku_prefix]" value="<?php echo esc_attr( (string) $settings['sku_prefix'] ); ?>" maxlength="20" pattern="[A-Za-z0-9._\-]*" placeholder="CC-" aria-describedby="dropi-chile-sku-help">
						<p class="description" id="dropi-chile-sku-help"><?php esc_html_e( 'Con un prefijo, el SKU de cada producto importado es el prefijo más el id de Dropi (por ejemplo «CC-210559»; las variaciones suman su id: «CC-210559-88»). Vacío, se usa el SKU del proveedor, que puede repetirse entre proveedores. Solo cambia los productos que se importen sin SKU; el del proveedor queda guardado igual.', 'dropi-chile-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>

			<?php elseif ( 'shipping' === $section ) : ?>
			<h2><?php esc_html_e( 'Envío', 'dropi-chile-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Envío por bodega', 'dropi-chile-woocommerce' ); ?></th>
					<td>
						<label><input type="checkbox" name="dropi_chile[split_packages]" value="1" <?php checked( (bool) $settings['split_packages'] ); ?> aria-describedby="dropi-chile-split-help"> <?php esc_html_e( 'Un envío por bodega en el checkout', 'dropi-chile-woocommerce' ); ?></label>
						<p class="description" id="dropi-chile-split-help">
							<?php esc_html_e( 'El carrito se separa en un envío por bodega («Envío desde Santiago»), cada uno con su costo. Los productos de Dropi usan solo «Envío Dropi»; los demás, los otros métodos de la zona (tarifa fija, envío gratis). Desactivado: un solo envío que suma las bodegas.', 'dropi-chile-woocommerce' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Calculadora de envío', 'dropi-chile-woocommerce' ); ?></th>
					<td>
						<label><input type="checkbox" name="dropi_chile[calculator]" value="1" <?php checked( (bool) $settings['calculator'] ); ?> aria-describedby="dropi-chile-calc-help"> <?php esc_html_e( 'Mostrar en la ficha del producto', 'dropi-chile-woocommerce' ); ?></label>
						<p class="description" id="dropi-chile-calc-help">
							<?php esc_html_e( 'El cliente ve desde dónde se despacha y, al elegir región y comuna, cuánto cuesta el envío, con las reglas del método «Envío Dropi» de su zona. Va después del botón de compra; para ponerlo en otro lugar usa el shortcode [dropi_chile_calculadora_envio].', 'dropi-chile-woocommerce' ); ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ); ?>"><?php esc_html_e( 'Zonas de envío', 'dropi-chile-woocommerce' ); ?></a>
						</p>
					</td>
				</tr>
			</table>

				<?php self::carriers_section( $settings ); ?>

			<h2><?php esc_html_e( 'Checkout', 'dropi-chile-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Campo «Comuna»', 'dropi-chile-woocommerce' ); ?></th>
					<td>
						<label><input type="checkbox" name="dropi_chile[commune_field]" value="1" <?php checked( $settings['commune_field'] ); ?> aria-describedby="dropi-chile-commune-help"> <?php esc_html_e( 'Agregar la lista de comunas de la región en el checkout', 'dropi-chile-woocommerce' ); ?></label>
						<p class="description" id="dropi-chile-commune-help">
							<?php esc_html_e( 'Desactívalo si la tienda ya usa otro campo de comuna que la escribe en «Ciudad»: el plugin la reconoce desde ahí.', 'dropi-chile-woocommerce' ); ?>
							<?php if ( $settings['commune_field'] && ! Communes::field_enabled() ) : ?>
								<strong><?php esc_html_e( 'Ahora está apagado por otro plugin de la tienda (filtro dropi_chile_commune_field_enabled).', 'dropi-chile-woocommerce' ); ?></strong>
							<?php endif; ?>
						</p>
					</td>
				</tr>
			</table>

			<?php else : ?>
			<h2><?php esc_html_e( 'Pedidos', 'dropi-chile-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="dropi-chile-mode"><?php esc_html_e( 'Cuándo enviar pedidos', 'dropi-chile-woocommerce' ); ?></label></th>
					<td>
						<select id="dropi-chile-mode" name="dropi_chile[order_mode]" aria-describedby="dropi-chile-mode-help">
							<?php
							$modes = array(
								'off'    => __( 'Desactivado', 'dropi-chile-woocommerce' ),
								'log'    => __( 'Solo registro (no envía, anota lo que mandaría)', 'dropi-chile-woocommerce' ),
								'manual' => __( 'Manual, desde cada pedido', 'dropi-chile-woocommerce' ),
								'auto'   => __( 'Automático al pasar a «Procesando»', 'dropi-chile-woocommerce' ),
							);
							foreach ( $modes as $value => $label ) :
								?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['order_mode'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description" id="dropi-chile-mode-help"><?php esc_html_e( 'Un pedido de Dropi por proveedor, solo con los productos de Dropi. Empieza con «Solo registro» y compara las notas de los pedidos con lo que esperas; después prueba un envío manual y recién entonces el automático.', 'dropi-chile-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dropi-chile-status"><?php esc_html_e( 'Estado inicial en Dropi', 'dropi-chile-woocommerce' ); ?></label></th>
					<td>
						<select id="dropi-chile-status" name="dropi_chile[initial_status]" aria-describedby="dropi-chile-status-help">
							<option value="PENDIENTE" <?php selected( $settings['initial_status'], 'PENDIENTE' ); ?>><?php esc_html_e( 'PENDIENTE: el proveedor lo ve de inmediato', 'dropi-chile-woocommerce' ); ?></option>
							<option value="PENDIENTE CONFIRMACION" <?php selected( $settings['initial_status'], 'PENDIENTE CONFIRMACION' ); ?>><?php esc_html_e( 'PENDIENTE CONFIRMACION: hay que confirmarlo en Dropi', 'dropi-chile-woocommerce' ); ?></option>
						</select>
						<p class="description" id="dropi-chile-status-help"><?php esc_html_e( 'Con PENDIENTE el pedido todavía se puede editar en Dropi.', 'dropi-chile-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dropi-chile-email"><?php esc_html_e( 'Correo de avisos', 'dropi-chile-woocommerce' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="dropi-chile-email" name="dropi_chile[notify_email]" value="<?php echo esc_attr( $settings['notify_email'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>" aria-describedby="dropi-chile-email-help">
						<p class="description" id="dropi-chile-email-help"><?php esc_html_e( 'Errores de envío, cambios de costo y pedidos con problemas en Dropi. Vacío: el correo del administrador.', 'dropi-chile-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dropi-chile-low-balance"><?php esc_html_e( 'Aviso de saldo bajo', 'dropi-chile-woocommerce' ); ?></label></th>
					<td>
						<?php Admin::money_input( 'dropi_chile[low_balance]', 'dropi-chile-low-balance', (int) $settings['low_balance'], array( 'aria-describedby' => 'dropi-chile-low-balance-help' ) ); ?>
						<p class="description" id="dropi-chile-low-balance-help">
							<?php esc_html_e( 'Dropi descuenta el despacho de la wallet al crear cada pedido y responde con el saldo que queda. Si queda bajo este monto, te llega un correo para recargar. 0: sin aviso.', 'dropi-chile-woocommerce' ); ?>
							<?php
							$wallet = Wallet::last();
							if ( isset( $wallet['amount'], $wallet['time'] ) ) {
								echo '<br>' . esc_html(
									sprintf(
										/* translators: 1: balance, 2: date. */
										__( 'Saldo después del último pedido: %1$s (%2$s). Las recargas se ven recién en el siguiente pedido.', 'dropi-chile-woocommerce' ),
										Wallet::money( (float) $wallet['amount'] ),
										wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $wallet['time'] )
									)
								);
							} else {
								echo '<br>' . esc_html__( 'Todavía no hay saldo conocido: se sabe al enviar el primer pedido.', 'dropi-chile-woocommerce' );
							}
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Seguimiento', 'dropi-chile-woocommerce' ); ?></th>
					<td>
						<label><input type="checkbox" name="dropi_chile[tracking]" value="1" <?php checked( $settings['tracking'] ); ?> aria-describedby="dropi-chile-tracking-help"> <?php esc_html_e( 'Consultar cada hora los pedidos enviados a Dropi y actualizar su estado', 'dropi-chile-woocommerce' ); ?></label>
						<p class="description" id="dropi-chile-tracking-help">
							<?php esc_html_e( '«Procesando» → «En preparación» → «En camino» → «Completado» (entregado), o «Devuelto». Solo avanza, y no toca un pedido que cambiaste a mano a otro estado. Las novedades, cancelaciones y devoluciones te llegan por correo.', 'dropi-chile-woocommerce' ); ?>
							<?php
							printf(
								/* translators: %s: link to the e-mail settings. */
								esc_html__( 'Los correos al cliente de cada estado se activan o desactivan en %s.', 'dropi-chile-woocommerce' ),
								'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email' ) ) . '">' . esc_html__( 'WooCommerce > Ajustes > Correos electrónicos', 'dropi-chile-woocommerce' ) . '</a>'
							);
							?>
						</p>
					</td>
				</tr>
			</table>

			<?php endif; ?>

			<?php submit_button( __( 'Guardar ajustes', 'dropi-chile-woocommerce' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Sub-tabs of «Ajustes», slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function sections(): array {
		return array(
			'general'  => __( 'General', 'dropi-chile-woocommerce' ),
			'products' => __( 'Productos', 'dropi-chile-woocommerce' ),
			'shipping' => __( 'Envíos', 'dropi-chile-woocommerce' ),
			'orders'   => __( 'Pedidos', 'dropi-chile-woocommerce' ),
		);
	}

	/**
	 * Settings each sub-tab saves (the others keep their value).
	 */
	const SECTION_KEYS = array(
		'general'  => array(),
		'products' => array( 'min_margin', 'shipping_estimate', 'sku_prefix' ),
		'shipping' => array( 'split_packages', 'calculator', 'carrier_mode', 'carrier_cash_card', 'commune_field' ),
		'orders'   => array( 'order_mode', 'initial_status', 'notify_email', 'tracking', 'low_balance' ),
	);

	/**
	 * Current sub-tab.
	 */
	public static function section(): string {
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		return isset( self::sections()[ $section ] ) ? $section : 'general';
	}

	/**
	 * «Transportadoras»: how the carrier is picked and the list.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private static function carriers_section( array $settings ): void {
		$rows   = Carriers::all();
		$blank  = array(
			'name'     => '',
			'active'   => true,
			'cash'     => true,
			'card'     => true,
			'transfer' => false,
			'cod_max'  => 150000,
			'max_kg'   => 3,
			'per_kg'   => 0,
		);
		$rows  += array(
			'new' => $blank,
		);
		$synced = Carriers::synced_at();
		?>
		<h2 id="dropi-chile-carriers"><?php esc_html_e( 'Couriers', 'dropi-chile-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'En el checkout', 'dropi-chile-woocommerce' ); ?></th>
				<td>
					<fieldset aria-describedby="dropi-chile-carrier-mode-help">
						<legend class="screen-reader-text"><?php esc_html_e( 'En el checkout', 'dropi-chile-woocommerce' ); ?></legend>
						<label><input type="radio" name="dropi_chile[carrier_mode]" value="cheapest" <?php checked( $settings['carrier_mode'], 'cheapest' ); ?>> <?php esc_html_e( 'Siempre el más barato (se muestra su nombre)', 'dropi-chile-woocommerce' ); ?></label><br>
						<label><input type="radio" name="dropi_chile[carrier_mode]" value="choose" <?php checked( $settings['carrier_mode'], 'choose' ); ?>> <?php esc_html_e( 'El cliente elige entre los que llegan a su comuna', 'dropi-chile-woocommerce' ); ?></label>
					</fieldset>
					<p class="description" id="dropi-chile-carrier-mode-help"><?php esc_html_e( 'Cada envío de Dropi muestra el courier y cómo se le paga al recibir. El elegido se manda a Dropi con el pedido; sin él Dropi usa Blue Express. Necesita «Envío por bodega».', 'dropi-chile-woocommerce' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Pago al recibir', 'dropi-chile-woocommerce' ); ?></th>
				<td>
					<label><input type="checkbox" name="dropi_chile[carrier_cash_card]" value="1" <?php checked( (bool) $settings['carrier_cash_card'] ); ?> aria-describedby="dropi-chile-cash-card-help"> <?php esc_html_e( 'Preferir los que aceptan efectivo y tarjeta', 'dropi-chile-woocommerce' ); ?></label>
					<p class="description" id="dropi-chile-cash-card-help"><?php esc_html_e( 'Si el más barato no acepta los dos, se usa (o viene marcado) el siguiente más barato que sí. Si ninguno los acepta, el más barato. Solo cuando la zona cotiza con pago al recibir.', 'dropi-chile-woocommerce' ); ?></p>
				</td>
			</tr>
		</table>

		<table class="widefat striped dropi-chile-carriers">
			<caption class="screen-reader-text"><?php esc_html_e( 'Couriers de Dropi', 'dropi-chile-woocommerce' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Usar', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Id en Dropi', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Nombre', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Efectivo', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Tarjeta', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Transferencia', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Recauda hasta', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Peso convenio (kg)', 'dropi-chile-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Por kg extra', 'dropi-chile-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				$payment_names = array(
					'cash'     => __( 'Efectivo', 'dropi-chile-woocommerce' ),
					'card'     => __( 'Tarjeta', 'dropi-chile-woocommerce' ),
					'transfer' => __( 'Transferencia', 'dropi-chile-woocommerce' ),
				);
				foreach ( $rows as $id => $row ) :
					$field = 'dropi_chile_carriers[' . $id . ']';
					$label = 'new' === $id ? __( 'Nuevo courier', 'dropi-chile-woocommerce' ) : $row['name'];
					/* translators: %s: carrier. */
					$use_label = sprintf( __( 'Usar %s', 'dropi-chile-woocommerce' ), $label );
					/* translators: %s: carrier. */
					$id_label = sprintf( __( 'Id en Dropi de %s', 'dropi-chile-woocommerce' ), $label );
					/* translators: %s: carrier. */
					$name_label = sprintf( __( 'Nombre de %s', 'dropi-chile-woocommerce' ), $label );
					/* translators: %s: carrier. */
					$cod_label = sprintf( __( 'Monto máximo que recauda %s', 'dropi-chile-woocommerce' ), $label );
					/* translators: %s: carrier. */
					$kg_label = sprintf( __( 'Peso de convenio de %s', 'dropi-chile-woocommerce' ), $label );
					/* translators: %s: courier. */
					$per_kg_label = sprintf( __( 'Recargo por kg sobre el convenio de %s', 'dropi-chile-woocommerce' ), $label );
					?>
					<tr>
						<td><input type="checkbox" name="<?php echo esc_attr( $field ); ?>[active]" value="1" <?php checked( $row['active'] ); ?> aria-label="<?php echo esc_attr( $use_label ); ?>"></td>
						<td>
							<input type="number" class="small-text" min="1" step="1" name="<?php echo esc_attr( $field ); ?>[id]" value="<?php echo esc_attr( 'new' === $id ? '' : (string) $id ); ?>" aria-label="<?php echo esc_attr( $id_label ); ?>">
							<?php if ( 'new' !== $id && ! Carriers::in_dropi( (int) $id ) ) : ?>
								<br><small><?php esc_html_e( 'No está en Dropi', 'dropi-chile-woocommerce' ); ?></small>
							<?php endif; ?>
						</td>
						<td><input type="text" class="dropi-chile-carriers__name" name="<?php echo esc_attr( $field ); ?>[name]" value="<?php echo esc_attr( $row['name'] ); ?>" aria-label="<?php echo esc_attr( $name_label ); ?>"></td>
						<?php
						foreach ( Carriers::PAYMENTS as $payment ) :
							/* translators: 1: way to pay, 2: carrier. */
							$payment_label = sprintf( __( '%1$s con %2$s', 'dropi-chile-woocommerce' ), $payment_names[ $payment ], $label );
							?>
							<td><input type="checkbox" name="<?php echo esc_attr( $field . '[' . $payment . ']' ); ?>" value="1" <?php checked( $row[ $payment ] ); ?> aria-label="<?php echo esc_attr( $payment_label ); ?>"></td>
						<?php endforeach; ?>
						<td><?php Admin::money_input( $field . '[cod_max]', 'dropi-chile-carrier-cod-' . $id, (int) $row['cod_max'], array( 'aria-label' => $cod_label ) ); ?></td>
						<td><input type="number" class="small-text" min="0" step="0.5" name="<?php echo esc_attr( $field ); ?>[max_kg]" value="<?php echo esc_attr( (string) $row['max_kg'] ); ?>" aria-label="<?php echo esc_attr( $kg_label ); ?>"></td>
						<td><?php Admin::money_input( $field . '[per_kg]', 'dropi-chile-carrier-kg-' . $id, (int) ( $row['per_kg'] ?? 0 ), array( 'aria-label' => $per_kg_label ), true ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description">
			<?php esc_html_e( 'Efectivo, tarjeta y transferencia: cómo se le puede pagar al courier al recibir. Para agregar uno, completa la última fila; para quitarla, borra su nombre. Los valores iniciales son de la hoja de couriers de Dropi Chile (2025). «Por kg extra»: lo que suma el courier por cada kilo sobre el peso de convenio. La API de Dropi no lo cotiza: estímalo simulando en el panel de Dropi un pedido pesado (sin crearlo) y restando el precio normal; vacío usa el recargo por kilo de la zona.', 'dropi-chile-woocommerce' ); ?>
		</p>
		<?php
		$unknown = Carriers::unknown();
		if ( $unknown ) :
			?>
			<p class="description"><strong>
				<?php
				/* translators: %s: carriers with their id. */
				echo esc_html( sprintf( __( 'Dropi cotizó couriers que no están en la lista (no se ofrecen): %s.', 'dropi-chile-woocommerce' ), implode( ', ', array_map( static fn( $id, $name ) => $name . ' (' . $id . ')', array_keys( $unknown ), $unknown ) ) ) );
				?>
			</strong></p>
		<?php endif; ?>
		<p>
			<button type="submit" class="button" name="dropi_chile_carriers_sync" value="1"><?php esc_html_e( 'Sincronizar con Dropi', 'dropi-chile-woocommerce' ); ?></button>
			<span class="description">
				<?php
				echo esc_html(
					$synced
						/* translators: %s: date and time. */
						? sprintf( __( 'Se compara con la lista de Dropi una vez a la semana. Última vez: %s.', 'dropi-chile-woocommerce' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $synced ) )
						: __( 'Se compara con la lista de Dropi una vez a la semana: agrega los nuevos apagados y apaga los que Dropi quite.', 'dropi-chile-woocommerce' )
				);
				?>
			</span>
		</p>
		<?php
	}
}
