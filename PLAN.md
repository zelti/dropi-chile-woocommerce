# Plan de desarrollo

Este documento explica cómo se construye el plugin, fase por fase. Cada fase se cierra con un commit, se prueba en una tienda local antes de pasar a la siguiente, y deja el plugin usable aunque las fases siguientes no existan todavía.

Los errores listados salen de probar el plugin oficial de Dropi (`wc-dropi-integration` 4.7.3) contra la API de Chile. Cada uno indica dónde lo resuelve este plugin.

## Principios

- **Nada llega al cliente sin revisión.** Los productos importados quedan en borrador y no se pueden publicar si el precio no cubre el costo.
- **Nada se envía a Dropi si se sabe que va a fallar.** Antes de cada envío se revisa todo lo que se puede revisar.
- **Cada error queda escrito donde se ve.** Se registra en las notas del pedido o del producto, en lenguaje claro, con el mensaje original de Dropi. Ningún intento pisa al anterior.
- **El token nunca se escribe en logs, notas ni pantallas.** Solo se muestran los últimos 4 caracteres.
- **No se tocan las regiones ni los campos del checkout de WooCommerce.** El plugin traduce los datos al formato de Dropi solo al enviar el pedido.

## Estructura

```
dropi-chile-woocommerce.php      Cabecera, constantes, carga
includes/
  class-plugin.php               Arranque y registro de módulos
  class-settings.php             Página WooCommerce > Dropi Chile, token cifrado
  class-api.php                  Cliente HTTP (SSL verificado, reintentos, errores tipados)
  class-logger.php               Log en WooCommerce > Estado > Registros, sin token
  class-importer.php             Catálogo, importación y fotos (fase 1)
  class-publish-guard.php        Revisiones antes de publicar (fase 1)
  class-sync.php                 Stock y costo programados (fase 2)
  class-coverage.php             Cobertura y límites en el checkout (fase 3)
  class-orders.php               Envío, división por proveedor y reintentos (fase 4)
  class-tracking.php             Seguimiento (fase 5)
data/
  coverage.php                   Cobertura por comuna y transportadora (fase 3)
  communes.php                   Nombres de comuna de WooCommerce → nombre en Dropi
```

Datos guardados en cada producto importado (metadatos con prefijo `_dropi_chile_`): id de Dropi, id de variación, id de proveedor, id de bodega, costo, peso, fecha de la última sincronización.

## Ajustes (WooCommerce > Dropi Chile)

| Ajuste | Por defecto | Para qué |
| --- | --- | --- |
| Token | vacío | Se guarda cifrado. La constante `DROPI_CHILE_TOKEN` tiene prioridad. Botón «Probar conexión». |
| Margen mínimo | 30 % | Bajo este margen no se puede publicar un producto. |
| Despacho estimado por proveedor | $6.248 | Lo que cobra Dropi por cada envío. Se usa para calcular la ganancia real. |
| Estado inicial del pedido en Dropi | PENDIENTE | PENDIENTE (el proveedor lo ve de inmediato, todavía se puede editar) o PENDIENTE CONFIRMACION (hay que confirmarlo en Dropi). |
| Cuándo enviar pedidos | Desactivado | Desactivado, solo registro (no envía, solo anota lo que mandaría), manual o automático al pasar a «Procesando». |
| Correo de avisos | correo del admin | Errores de envío y cambios de costo. |

## Fase 1: conexión e importación

**Hace:**
- Guarda el token y prueba la conexión (`categories/`).
- Tiene una pantalla para buscar en el catálogo (`products/index`). Muestra la foto, el costo, el precio sugerido, el stock, el proveedor y si el producto ya está importado.
- Importa un producto (`products/v2/{id}`): nombre, descripción original, SKU, fotos, peso, stock y variaciones. Al importar se eligen la categoría de la tienda y el precio de venta.

**Errores que resuelve:**

| Error del plugin oficial | Solución |
| --- | --- |
| Publica de inmediato | Siempre en borrador. |
| Toma el precio sugerido aunque sea absurdo (un producto llegó a $1) | El precio inicial es costo + despacho estimado + margen mínimo, redondeado a $990. El sugerido de Dropi solo se muestra como referencia. |
| Fotos vacías (CloudFront responde 403 sin User-Agent) | Descarga con User-Agent y verifica que cada imagen sea válida. Si una falla, el producto queda marcado «sin foto» y no se puede publicar. |
| Descripción sin tildes ni ñ | Usa la descripción original, saneada con `wp_kses_post`. |
| No importa el peso | Importa el peso. Sin peso no se puede publicar, porque las transportadoras limitan a 3 kg. |
| Categoría de Dropi o ninguna | Categoría de la tienda elegida al importar. |
| Importar dos veces el mismo producto | Detecta el id de Dropi y ofrece actualizar en vez de duplicar. |

**Revisión antes de publicar (`class-publish-guard.php`).** Si un producto de Dropi pasa a «Publicado» sin cumplir lo siguiente, vuelve a borrador y se muestra el motivo:
- precio de venta ≥ costo + despacho estimado + margen mínimo;
- al menos una foto válida;
- peso informado y de 3 kg o menos;
- categoría distinta de «Sin categorizar».

En la lista de productos hay una columna con el costo en Dropi y el margen real.

## Fase 2: stock y costo

- Una tarea programada (Action Scheduler, cada hora) revisa los productos importados en lotes.
- El stock se actualiza solo. Si llega a 0, el producto queda «Agotado», pero no se oculta ni se borra.
- **El precio de venta nunca cambia solo.** Si sube el costo en Dropi, se guarda el nuevo costo y se avisa por correo y en el admin. Si el margen queda bajo el mínimo, el producto se marca para revisión.
- Si un producto desaparece de Dropi, se marca «Agotado» y se avisa.

## Fase 3: cobertura en el checkout

- `data/coverage.php` trae la planilla de cobertura de Dropi (comuna × transportadora, con y sin recaudo), con la fecha de la planilla.
- `data/communes.php` traduce los nombres de comuna de la tienda al nombre que usa Dropi. Hay 8 casos conocidos: Paihuano → PAIGUANO, La Calera → CALERA, Llay-Llay → LLAILLAY, Marchigüe → MARCHIHUE, Treguaco → TREHUACO, Cholchol → CHOL CHOL, O'Higgins → OHIGGINS, Olivar → OLIVAR ALTO.
- En el checkout:
  - Comuna sin cobertura (Juan Fernández, Tirúa, Antártica): no se puede comprar y se muestra un aviso.
  - Comuna solo sin recaudo (Isla de Pascua): no se ofrece pago contra entrega.
  - Pedido de más de $150.000: no se ofrece pago contra entrega (es el máximo a cobrar por envío).
  - Paquete de un proveedor de más de 3 kg: aviso y bloqueo.
- Con un filtro, cada tienda puede reemplazar la tabla de cobertura o el mapa de comunas sin tocar el plugin.

## Fase 4: pedidos

**Antes de enviar:**
- región en formato Dropi (`CL-RM` → `RM`) y comuna con el nombre de Dropi, en mayúsculas;
- todos los productos del pedido son de Dropi y tienen proveedor;
- ganancia por proveedor > 0 (lo que paga el cliente por esos productos − costo − despacho estimado);
- comuna con cobertura para el tipo de pago;
- teléfono en formato chileno.

Si algo falla, el pedido no se envía, queda la nota «Dropi: no enviado» con el motivo y se envía un correo de aviso.

**Al enviar:**
- **Un pedido de Dropi por proveedor.** El plugin oficial manda todo con el proveedor del primer producto. Dropi cobra un despacho por proveedor.
- Con recaudo si el pago es contra entrega, sin recaudo si ya se pagó.
- Estado inicial según el ajuste (PENDIENTE por defecto).
- No se reenvía si ya hay un id de Dropi para ese proveedor. Reintentar solo envía lo que falta.
- Cada intento deja una nota con fecha, proveedor, tipo, resultado y mensaje de Dropi. El log guarda el detalle, sin el token.

**Errores que no se pueden prevenir:**
- **Saldo de la wallet insuficiente.** El pedido queda en el estado «Dropi: falta saldo», se avisa por correo y se ofrece el botón «Reintentar envío». Si Dropi entrega un endpoint de saldo, se revisará antes de enviar.
- **Cualquier otro rechazo.** Nota con el mensaje de Dropi y botón «Reintentar envío».

**Puesta en marcha:** primero el modo «solo registro» con pedidos reales, comparando lo que se habría enviado. Después un pedido de prueba manual. Recién entonces el modo automático.

## Fase 5: seguimiento

Depende de que Dropi entregue los endpoints. Incluiría el número de guía y la transportadora en el pedido y en el correo al cliente, el estado de entrega, las novedades (con aviso, porque hay 72 horas hábiles para resolverlas) y la cancelación desde WooCommerce.

## Preguntas abiertas para Dropi

1. ¿Hay documentación de la API en Swagger/OpenAPI o una colección de Postman?
2. ¿Hay un endpoint para consultar el saldo de la wallet?
3. ¿Hay endpoints de seguimiento, novedades y cancelación de pedidos?
4. ¿El costo de despacho varía por región? ¿Cuánto cuesta sin recaudo?
5. ¿Cuáles son los códigos de región que acepta la API, además de `RM`?
6. ¿Si se cancela un pedido, se devuelve el saldo descontado de la wallet?
7. ¿Hay webhooks para los cambios de estado o de stock?

## Pruebas

- PHPCS con WordPress Coding Standards (`phpcs.xml.dist`).
- Pruebas unitarias para el mapeo de comunas y regiones, el cálculo de ganancia, la división por proveedor y la revisión antes de publicar.
- Pruebas manuales contra la API con un token de prueba, en una tienda local.
