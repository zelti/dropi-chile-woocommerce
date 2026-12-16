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

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is cleaned in Settings::save().
		$input = isset( $_POST['dropi_chile'] ) ? (array) wp_unslash( $_POST['dropi_chile'] ) : array();

		if ( ! empty( $_POST['dropi_chile_delete_token'] ) ) {
			Settings::delete_token();
			Logger::info( sprintf( 'Token borrado por %s.', wp_get_current_user()->user_login ) );
			Admin::notice( 'success', __( 'Se borró el token guardado.', 'dropi-chile-woocommerce' ) );
			Admin::redirect( 'settings' );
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
			Admin::redirect( 'settings' );
		}

		Settings::save( $input );

		// «Probar conexión» is the form's first button, so Enter lands here too: it also saves.
		if ( ! empty( $_POST['dropi_chile_test'] ) ) {
			$result = Api::test_connection();
			if ( true === $result ) {
				Admin::notice( 'success', __( 'Conexión con Dropi correcta.', 'dropi-chile-woocommerce' ) );
			} else {
				Admin::notice( 'error', $result->get_error_message() );
			}
			Admin::redirect( 'settings' );
		}

		Admin::notice( 'success', __( 'Se guardaron los ajustes.', 'dropi-chile-woocommerce' ) );
		Admin::redirect( 'settings' );
	}

	/**
	 * The tab.
	 */
	public static function render(): void {
		$settings = Settings::all();
		$source   = Settings::token_source();
		?>
		<form method="post" action="<?php echo esc_url( Admin::url( 'settings' ) ); ?>">
			<?php wp_nonce_field( self::NONCE ); ?>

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

			<?php submit_button( __( 'Guardar ajustes', 'dropi-chile-woocommerce' ) ); ?>
		</form>
		<?php
	}
}
