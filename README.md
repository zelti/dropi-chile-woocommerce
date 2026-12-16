# Dropi Chile para WooCommerce

Integración **no oficial** de WooCommerce con [Dropi Chile](https://app.dropi.cl). No está hecha ni respaldada por Dropi.

> **Estado: en desarrollo.** Todavía no se puede usar en una tienda real. Ya están el campo «Comuna», el traductor a Dropi, la pantalla de comunas, los ajustes con el token cifrado, el catálogo, la importación como borrador y la revisión antes de publicar (fase 1), el stock y el costo cada hora (fase 2) y la cobertura en el checkout (fase 3). Probado contra la API de Dropi Chile con un token real. El envío de pedidos (fase 4) y el seguimiento (fase 5) están hechos y vienen desactivados: el envío se probó contra Dropi hasta el control de saldo de la wallet y el seguimiento con respuestas simuladas, porque todavía no hay un pedido real en Dropi.

## Qué hará

| Fase | Función |
| --- | --- |
| 1 | Conexión con el token de integración. Búsqueda en el catálogo de Dropi e importación con todas las fotos, la descripción original y el SKU, como borrador y en la categoría que elijas. |
| 2 | Stock actualizado cada hora y aviso cuando cambia el costo en Dropi. El precio de venta nunca se cambia solo. |
| 3 | Cobertura por comuna: no ofrece despacho donde no hay cobertura ni pago contra entrega donde no se puede cobrar o sobre el máximo por envío. |
| 4 | Envío de pedidos confirmados a Dropi, con o sin recaudo, con aviso por correo si falla y opción de reintentar. |
| 5 | Seguimiento cada hora: «En preparación», «En camino», «Completado» (entregado) o «Devuelto», con la guía y un correo al cliente por estado que se puede apagar. Las novedades llegan por correo a la tienda. |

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
