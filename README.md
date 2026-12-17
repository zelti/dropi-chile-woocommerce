# Dropi Chile para WooCommerce

Integración **no oficial** de WooCommerce con [Dropi Chile](https://app.dropi.cl). No está hecha ni respaldada por Dropi.

> **Estado: en desarrollo.** Todavía no se recomienda en una tienda real. Están hechas las fases 1 a 6 (abajo), probadas contra la API de Dropi Chile con un token real. El envío de pedidos y el seguimiento vienen desactivados: el envío se probó con pedidos de prueba cancelados enseguida y el seguimiento con respuestas simuladas, porque todavía no hay un pedido real despachado.

## Qué hace

| Fase | Función |
| --- | --- |
| 1 | Conexión con el token de integración. Catálogo de Dropi con filtros (proveedor, costo, stock, verificados) e importación con todas las fotos, la descripción original y el SKU, como borrador. Pestaña «Importados». |
| 2 | Stock actualizado cada hora y aviso cuando cambia el costo en Dropi. El precio de venta nunca se cambia solo. |
| 3 | Cobertura por comuna: no ofrece despacho donde no hay cobertura ni pago contra entrega donde no se puede cobrar o sobre el máximo por envío. |
| 4 | Envío de pedidos confirmados a Dropi, con o sin recaudo, con el courier elegido, aviso por correo si falla y opción de reintentar. Columna «Dropi» y envío masivo en la lista de pedidos. |
| 5 | Seguimiento cada hora: «En preparación», «En camino», «Completado» (entregado) o «Devuelto», con la guía y un correo al cliente por estado que se puede apagar. Las novedades llegan por correo a la tienda. |
| 6 | Bodegas (de dónde sale cada producto) y método de envío «Envío Dropi»: cotiza con Dropi cada bodega hasta la comuna del cliente, con lo que paga la tienda, envío gratis desde un monto y recargo por kilo. Un envío por bodega en el checkout. Couriers configurables (cómo se pagan al recibir, cuánto recaudan) y sincronizados con Dropi: siempre el más barato o que elija el cliente. Calculadora de envío en la ficha del producto. Al cancelar un pedido en WooCommerce, se cancela en Dropi si sigue por confirmar. |

El detalle de cada fase está en [PLAN.md](PLAN.md).

## Configuración del token

El token se crea en Dropi, en **Mis integraciones**, al registrar la tienda con su dominio. Se carga de una de estas dos formas:

- **En el admin:** WooCommerce > Dropi Chile. Se guarda cifrado con las claves de `wp-config.php` y no se vuelve a mostrar completo.
- **En `wp-config.php`**, para quien administra el servidor (tiene prioridad sobre el admin):

  ```php
  define( 'DROPI_CHILE_TOKEN', 'tu-token' );
  ```

## Requisitos

- WordPress 6.7 o superior, WooCommerce 9.9 o superior (probado hasta 11.3), PHP 8.1 o superior. El campo «Comuna» del checkout por bloques necesita WooCommerce 9.9.
- Compatible con las tablas de pedidos de WooCommerce (HPOS) y con el carrito y checkout por bloques.

## Diferencias con el plugin oficial

El plugin oficial de Dropi (`wc-dropi-integration`) tiene problemas conocidos: importa las fotos vacías, no actualiza el stock, no declara compatibilidad con HPOS, reemplaza las regiones del checkout y llama a la API sin verificar el certificado SSL. Este plugin parte de cero para resolverlos. No conviene tener los dos activos a la vez.

## Licencia

GPL-2.0-or-later. Ver [LICENSE](LICENSE).
