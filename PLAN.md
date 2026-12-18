# Plan de desarrollo

Este documento explica cómo se construye el plugin, fase por fase. Cada fase se cierra con un commit, se prueba en una tienda local antes de pasar a la siguiente, y deja el plugin usable aunque las fases siguientes no existan todavía.

Los errores listados salen de probar el plugin oficial de Dropi (`wc-dropi-integration` 4.7.3) contra la API de Chile. Cada uno indica dónde lo resuelve este plugin.

## Principios

- **Nada llega al cliente sin revisión.** Los productos importados quedan en borrador y no se pueden publicar si el precio no cubre el costo.
- **Nada se envía a Dropi si se sabe que va a fallar.** Antes de cada envío se revisa todo lo que se puede revisar.
- **Cada error queda escrito donde se ve.** Se registra en las notas del pedido o del producto, en lenguaje claro, con el mensaje original de Dropi. Ningún intento pisa al anterior.
- **El token nunca se escribe en logs, notas ni pantallas.** Solo se muestran los últimos 4 caracteres.
- **No se reemplazan las regiones de WooCommerce.** El plugin solo agrega el campo «Comuna» y traduce los datos al formato de Dropi al enviar el pedido.
- **La comuna se identifica por su código CUT, no por el nombre.** El código evita errores de tildes, mayúsculas y nombres distintos; los nombres se traducen al de Dropi en un solo lugar.

## Estructura

```
dropi-chile-woocommerce.php      Cabecera, constantes, carga
includes/
  class-plugin.php               Arranque y registro de módulos
  class-admin.php                Página WooCommerce > Dropi Chile, pestañas y avisos
  class-settings.php             Ajustes y token cifrado
  class-settings-screen.php      Pestaña Ajustes
  class-pricing.php              Precio mínimo, precio inicial y margen
  class-catalog-screen.php       Pestaña Catálogo
  class-api.php                  Cliente HTTP (SSL verificado, reintentos, errores tipados)
  class-logger.php               Log en WooCommerce > Estado > Registros, sin token
  class-communes.php             Campo «Comuna» en el checkout (fase 1)
  class-dropi-map.php            Traductor región/comuna → formato Dropi (fase 1)
  class-communes-screen.php      Pantalla WooCommerce > Dropi Chile > Comunas (fases 1 y 3)
  class-importer.php             Catálogo, importación y fotos (fase 1)
  class-publish-guard.php        Revisiones antes de publicar (fase 1)
  class-sync.php                 Stock y costo programados (fase 2)
  class-coverage.php             Cobertura y límites en el checkout (fase 3)
  class-orders.php               Envío, división por proveedor y reintentos (fase 4)
  class-tracking.php             Seguimiento (fase 5)
  class-imported-screen.php      Pestaña Importados
  class-order-list.php           Columna «Dropi» y envío masivo en la lista de pedidos
  class-warehouses.php           Bodegas (fase 6)
  class-carriers.php             Couriers configurables y sincronizados (fase 6)
  class-shipping-quote.php       Cotización por bodega y reglas de la tienda (fase 6)
  class-shipping-method.php      Método de envío «Envío Dropi» (fase 6)
  class-shipping-packages.php    Un envío por bodega en el checkout (fase 6)
  class-shipping-calculator.php  Calculadora de envío en la ficha (fase 6)
data/
  regions-communes.json          16 regiones y 346 comunas con código CUT (SUBDERE/INE)
  dropi-map.php                  Región WooCommerce → código Dropi; CUT → nombre en Dropi
  coverage.php                   Cobertura por CUT y transportadora (fase 3), generada por tools/build-coverage.php
tools/
  check-data.php                 Compara data/ con la tabla CUT y la planilla de Dropi (solo desarrollo)
  build-coverage.php             Genera data/coverage.php desde la planilla de Dropi (solo desarrollo)
  xlsx.php                       Lector mínimo de .xlsx para las herramientas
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
| Correo de avisos | correo del admin | Errores de envío, cambios de costo y pedidos con problemas en Dropi. |
| Aviso de saldo bajo | $20.000 | Correo para recargar la wallet cuando el saldo que Dropi devuelve al crear un pedido queda bajo este monto (0: sin aviso). |
| Seguimiento | Desactivado | Consulta cada hora los pedidos enviados y actualiza su estado (fase 5). |
| Campo «Comuna» | Activado | Lista de comunas por región en el checkout. Se desactiva si la tienda ya usa otro plugin de comunas. |
| Prefijo del SKU | vacío | SKU de los importados: prefijo más id de Dropi («CC-210559»). Vacío: el del proveedor. |
| Envío por bodega | Activado | Un envío por bodega en el checkout; los de Dropi solo con «Envío Dropi». |
| Calculadora de envío | Activado | En la ficha del producto (o shortcode `[dropi_chile_calculadora_envio]`). |
| Couriers | El más barato | Siempre el más barato (con su nombre) o que elija el cliente; preferir los que aceptan efectivo y tarjeta; lista de couriers (pestaña Envíos). |

Los ajustes están en pestañas: General, Productos, Envíos y Pedidos. Las reglas de precio del envío (lo que paga la tienda, gratis desde, recargo por kilo) van en cada zona de envío, en el método «Envío Dropi».

## Fase 1: conexión, comunas e importación

Las comunas van en esta fase porque la cobertura y el envío de pedidos dependen de ellas.

### Campo «Comuna» (`class-communes.php`)

- Lista de comunas de la región elegida, en el checkout por bloques (API de campos adicionales) y en el clásico.
- Guarda el código CUT en el pedido (`_dropi_chile_commune_cut`) y copia el nombre a «Ciudad», para que el pedido se lea normal en el admin y en los correos.
- No reemplaza las regiones de WooCommerce. El plugin oficial sí lo hace, con códigos propios.
- Si se desactiva en los ajustes (o si otro plugin ya agrega un campo de comuna, detectado con un filtro), el traductor reconoce la comuna desde el texto de «Ciudad»: mayúsculas, sin tildes, sin apóstrofos ni guiones, comparado con los nombres oficiales y los de Dropi.
- Fuente de la lista: Código Único Territorial (CUT) de SUBDERE/INE, con la fecha de consulta en el archivo.
- La lista no se actualiza sola. Las comunas cambian muy pocas veces y por ley (la última vez en 2018, con la región de Ñuble), y una comuna nueva también necesita su nombre en Dropi y su cobertura, que ninguna fuente pública trae. `tools/check-data.php` compara `data/` con la tabla CUT vigente y con la planilla de cobertura de Dropi y lista las diferencias. Se corre antes de cada versión del plugin y cuando Dropi entrega una planilla nueva; los cambios llegan a las tiendas con la actualización del plugin. Si un código CUT cambia, los pedidos antiguos se leen con una tabla de equivalencias.

### Traductor a Dropi (`class-dropi-map.php`)

- **Región:** código de WooCommerce → código de Dropi (`CL-RM` → `RM`): el código de WooCommerce sin «CL-», como lo manda el plugin oficial para las 16 regiones. Solo `RM` está probado; los demás se confirman con Dropi (pregunta 5).
- **Comuna:** código CUT → nombre en Dropi, en mayúsculas (`13123` → `PROVIDENCIA`). Variantes conocidas: Paihuano → PAIGUANO, La Calera → CALERA, Llay-Llay → LLAILLAY, Marchigüe → MARCHIHUE, Treguaco → TREHUACO, Cholchol → CHOL CHOL, O'Higgins → OHIGGINS. Olivar (`06111`) aparece en la planilla de Dropi dividida en «OLIVAR - ALTO» y «OLIVAR - BAJO», que son localidades de esa comuna, y las dos figuran sin cobertura: se trata como comuna sin cobertura hasta que Dropi diga otra cosa.
- Los nombres salen de la planilla de cobertura de Dropi (`COLINA`), no de la lista de localidades del plugin oficial (`COLINA - SANTIAGO`): Dropi revisa y corrige la dirección antes de despachar.
- El nombre en Dropi de cada comuna se ve y se corrige en la pantalla **Comunas** (abajo). El filtro `dropi_chile_commune_map` queda para quien prefiera hacerlo por código.
- Si una comuna no se puede traducir, el pedido no se envía y queda la nota «Dropi: comuna no reconocida».

### Pantalla «Comunas» (WooCommerce > Dropi Chile > Comunas)

Una tabla con las 346 comunas, con buscador y filtro por región. En la fase 1 trae las columnas Comuna, Región y **Nombre en Dropi** (editable). La fase 3 agrega las columnas de cobertura, Despacho y Pago al recibir.

| Comuna | Región | Nombre en Dropi | Cobertura Dropi | Despacho | Pago al recibir |
| --- | --- | --- | --- | --- | --- |
| Providencia | Metropolitana | `PROVIDENCIA` | 2 de 4 con recaudo | Activo | Activo |
| Olivar | O'Higgins | `OLIVAR - ALTO` | Sin cobertura | Desactivado (sin cobertura) | — |

- Los valores del plugin viven en `data/`. Los cambios de la tienda se guardan aparte, en la opción `dropi_chile_communes`, y solo para las filas modificadas, así que una actualización del plugin no los pisa.
- Las filas cambiadas quedan marcadas «Modificada» y tienen el botón «Restaurar».
- Si una actualización trae datos nuevos de Dropi que contradicen un cambio de la tienda, la fila muestra un aviso.
- Formulario con nonce y permiso `manage_woocommerce`. Cada cambio queda en el log con el usuario y la fecha.

### Conexión e importación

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
| No importa el peso | La API no lo entrega: la tienda lo completa y sin peso no se puede publicar. |
| Categoría de Dropi o ninguna | Categoría de la tienda elegida al importar. |
| Importar dos veces el mismo producto | Detecta el id de Dropi y ofrece actualizar en vez de duplicar. |

**Margen.** Es la ganancia sobre el precio de venta: (precio − costo − despacho estimado) / precio, sin considerar el IVA. Con 30 % y un costo de $5.000, el precio mínimo es $16.069 y el inicial $16.990.

**Campos de Dropi (revisados contra la API el 2026-12-15).** `sale_price` es el costo (en productos con variaciones va en cada variación), `suggested_price` es el sugerido (llega $1 o vacío), `photos` (ficha) o `gallery` (listado) con `urlS3` y `main`, `variations` con `attribute_values[].attribute.description` y `warehouse_product_variation`, `warehouse_product` con el stock por bodega. La ficha `products/v2` trae solo el id del proveedor; el nombre viene en el listado. Solo se leen en `Importer::normalize()`.

**Peso.** La API de integraciones no entrega el peso (ni en el listado ni en `products/v2`; `products/{id}` responde «No tiene permisos para ver este producto»). Se importa sin peso, queda anotado en el producto y la revisión no deja publicarlo hasta que la tienda lo complete. Pregunta 8 para Dropi.

**Revisión antes de publicar (`class-publish-guard.php`).** Si un producto de Dropi pasa a «Publicado» sin cumplir lo siguiente, vuelve a borrador y se muestra el motivo:
- precio de venta ≥ costo + despacho estimado + margen mínimo;
- al menos una foto válida;
- peso informado (sobre 3 kg es solo un aviso: ver «Transportadoras»);
- categoría distinta de «Sin categorizar».

En la lista de productos hay una columna con el costo en Dropi y el margen real.

## Fase 2: stock y costo

- Una tarea programada (Action Scheduler, cada hora) revisa los productos importados en lotes.
- El stock se actualiza solo. Si llega a 0, el producto queda «Agotado», pero no se oculta ni se borra.
- **El precio de venta nunca cambia solo.** Si sube el costo en Dropi, se guarda el nuevo costo y se avisa por correo y en el admin. Si el margen queda bajo el mínimo, el producto se marca para revisión.
- Si un producto desaparece de Dropi, se marca «Agotado» y se avisa.
- Hecho: el aviso por correo junta los cambios de una revisión (un correo por hora como máximo). Los productos marcados salen en un aviso del admin, con el filtro `?dropi_chile_review=1` y la marca «Revisar» en la columna Dropi; la marca se quita sola cuando el precio vuelve a cubrir el costo. Botón «Revisar ahora» en Ajustes. Los errores de red no cambian nada: reintenta la hora siguiente.

## Fase 3: cobertura en el checkout

- `data/coverage.php` trae la planilla de cobertura de Dropi (transportadora, con y sin recaudo), por código CUT y con la fecha de la planilla. La comuna se obtiene del campo de la fase 1.
- En el checkout:
  - Comuna sin cobertura (Juan Fernández, Tirúa, Antártica, Olivar): no se puede comprar y se muestra un aviso.
  - Comuna solo sin recaudo (Isla de Pascua): no se ofrece pago contra entrega.
  - Pedido de más de $150.000: no se ofrece pago contra entrega (es el máximo a cobrar por envío).
  - El peso no bloquea: ver «Transportadoras».
- En la pantalla **Comunas** se agregan tres columnas:
  - **Cobertura Dropi**: solo lectura, sale de la planilla e indica su fecha.
  - **Despacho** (Activo / Desactivado): la tienda puede desactivar el despacho a una comuna aunque Dropi llegue, por ejemplo por costo. Si Dropi no llega, queda desactivado y no se puede activar.
  - **Pago al recibir** (Activo / Desactivado): quita solo el pago contra entrega en esa comuna. Se desactiva solo si Dropi no cobra al recibir ahí.
- La comuna con despacho desactivado sigue en la lista del checkout, con el aviso «Por ahora no despachamos a esta comuna», para que el cliente no crea que falta su comuna.
- La cobertura de Dropi solo se aplica cuando el carrito tiene productos de Dropi. «Despacho» se aplica a toda la tienda.
- El precio del despacho sigue en las zonas de envío de WooCommerce. Este plugin no lo cambia.
- Con el filtro `dropi_chile_coverage`, cada tienda puede reemplazar la tabla de cobertura sin tocar el plugin.

**Cómo quedó.** `tools/build-coverage.php dropi=<planilla.xlsx> date=<AAAA-MM-DD>` genera `data/coverage.php` desde la planilla (dos dígitos por transportadora: con recaudo y sin recaudo). La planilla no nombra las transportadoras: van numeradas, con el máximo a recaudar por paquete (100.000 o 150.000) y el peso máximo de la hoja de transportadoras. Resultado con la planilla actual: 342 comunas con cobertura; sin cobertura Juan Fernández, Tirúa, Antártica y Olivar; Isla de Pascua solo sin recaudo.

- El pago contra entrega (pasarela `cod`, filtro `dropi_chile_cod_gateways`) se quita con `woocommerce_available_payment_gateways`; vale para el checkout por bloques (la Store API lo valida también al pagar) y el clásico.
- Los bloqueos son errores del carrito (`woocommerce_store_api_cart_errors`; clásico: `woocommerce_after_checkout_validation`): el checkout por bloques los muestra en cuanto el cliente elige la comuna.
- El monto que se compara con el máximo a recaudar es el de cada proveedor más el despacho completo (cota alta). El peso incluido en la tarifa es el mayor de las transportadoras de la comuna (`Coverage::max_kg()`, filtro `dropi_chile_max_package_kg`); un producto sin peso cuenta 0.
- Transportadoras de la planilla, en orden de columnas (nombres confirmados por el dueño de Casa Copihue el 2026-12-16, de la hoja de transportadoras de Dropi; van en `data/coverage.php`): 1 **Blue Express** y 2 **Starken**, a todo Chile hasta 3 kg; 3 **Veloces**, 35 comunas de Santiago hasta 3 kg (recauda hasta $100.000); 4 **Wiilog**, 38 comunas de Santiago hasta 10 kg. 
- **Transportadoras** (hoja «Información transportadoras Chile» de Dropi, 2025, que entregó el dueño el 2026-12-16):
  - «Peso máximo convenio» 3 kg (Wiilog 10 kg) y **«Permite refacturación si se supera el peso: SÍ»** en las cuatro: un paquete más pesado se despacha y el exceso se cobra después a la tienda. Por eso el peso no bloquea ni al publicar ni en el checkout. Sobre el límite: aviso en el producto (no impide publicar), aviso en la caja Dropi del pedido y una nota al pasar a Procesando (`Orders::heavy_packages()`).
  - Mercancía restringida (peligrosa, perecible, cortopunzante, baterías o motores sin identificación, armas, plantas y animales…): no se puede detectar con seguridad, así que palabras del nombre o la descripción dan un aviso en el producto (`Publish_Guard::warnings()`, filtro `dropi_chile_restricted_words`).
  - Novedades: 72 horas hábiles para ingresar una solución en Dropi; si no, vuelve al proveedor. Va en el correo de avisos del seguimiento.
  - Intentos de entrega: Blue Express 2, las demás 3. Wiilog cobra al recibir solo en efectivo o transferencia (las demás aceptan tarjeta). Mínimo de bultos para pedir retiro y plazos de indemnización: cosa del proveedor, no del plugin.
- La comuna sale del campo del plugin, del filtro `dropi_chile_customer_commune` (otro plugin de comunas; Casa Copihue lo usa) o de «Ciudad».

## Fase 4: pedidos

**Antes de enviar:**
- región y comuna traducidas con `class-dropi-map.php` (fase 1);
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

**Cómo quedó (`class-orders.php`).**
- Disparador: «Procesando» (contra entrega: después de confirmar por WhatsApp), en segundo plano con Action Scheduler, en los modos «solo registro» y «automático». En «manual» y como reintento: acción «Dropi» en «Acciones del pedido». Una caja «Dropi» en el pedido muestra el estado y el id de Dropi por proveedor.
- Datos enviados a `orders/myorders` (mismos campos que el plugin oficial): nombre, dirección, `state` (código de región), `city` (nombre en Dropi), teléfono de 9 dígitos, correo, `rate_type` CON/SIN RECAUDO, estado inicial, `products` con `id`, `variation_id`, cantidad y precio unitario (lo que paga el cliente, con IVA y su parte del despacho), `supplier_id`, `shop_order_id`. Las notas del cliente van en `notes` (filtro `dropi_chile_order_notes` para otro campo de notas) y todo el pedido pasa por el filtro `dropi_chile_order_payload`.
- Crear un pedido nunca se repite solo: si se corta la conexión o Dropi responde 5xx, queda «No se sabe si se creó: revisa en Dropi». Un candado por pedido evita dos envíos simultáneos. Cada id de Dropi se guarda apenas llega.
- El log guarda el pedido sin datos del cliente (`[cliente]`) y nunca el token.
- **Prueba real (2026-12-15):** un pedido de prueba (PENDIENTE CONFIRMACION, contra entrega) fue rechazado con «No posee saldo suficiente en la wallet, monto mínimo requerido: 6247.5». Dropi exige saldo para el despacho también en pedidos con recaudo. El plugin lo marcó «Dropi: falta saldo» y avisó por correo. Falta repetir la prueba con saldo para confirmar que el resto de los campos se aceptan.

## Fase 5: seguimiento

**Cómo quedó (`class-tracking.php`, ajuste «Seguimiento», apagado por defecto).**
- Cada hora (Action Scheduler) lee `GET orders/myorders/{id}` de cada pedido enviado que siga en «Procesando», «En preparación» o «En camino», hasta 100 por corrida, los menos revisados primero. Acción «Dropi: consultar el estado ahora» en el pedido.
- Estados propios del plugin: «En preparación» (`dropi-preparando`), «En camino» (`dropi-en-camino`) y «Devuelto» (`dropi-devuelto`). Entregado es «Completado». Elegidos por el dueño junto con «Confirmado», que es «Procesando» (lo que dispara el envío a Dropi).
- El estado de Dropi se clasifica por palabras, porque Dropi y cada transportadora usan nombres propios: PENDIENTE (espera), GUIA_GENERADA o PREPARADO… (preparación), ENTREGADO A TRANSPORTADORA, EN TRANSITO, EN REPARTO… (en camino), ENTREGADO (entregado), DEVOLUCION… (devuelto), NOVEDAD, SINIESTRO… (problema), CANCELADO, RECHAZADO, ANULADA (cancelado). Filtro `dropi_chile_tracking_stage` para corregir uno.
- Con varios proveedores el pedido avanza hasta donde llegó el más lento; «Devuelto» solo si volvieron todos. Solo avanza, y no toca un pedido que la tienda cambió a mano a otro estado.
- Novedades, cancelaciones, devoluciones y estados desconocidos dejan nota y mandan un correo a la tienda; no cambian el pedido.
- Número de guía y transportadora (si Dropi los da) en el pedido, en «Mi cuenta» y en los correos.
- Correos al cliente «Pedido en preparación (Dropi)» y «Pedido en camino (Dropi)», que se activan o desactivan en WooCommerce > Ajustes > Correos electrónicos. Entregado usa el correo «Pedido completado» de WooCommerce.
- Campos de la respuesta según la documentación de Dropi (copias en Scribd que trajo el dueño, Dropi Colombia, 2021–2024): `objects.status`, `objects.shipping_guide`, `objects.shipping_company` y `objects.history[].novedad_servientrega` (el texto de la novedad va en el correo a la tienda). `objects.state` es la región, no el estado. Si no trae estado, el log anota las claves de la respuesta (sin valores); filtro `dropi_chile_tracking_data`.
- Transportadoras de Dropi Chile (`GET distribution_companies`, 2026-12-15): Blue, Veloces, Starken y Wiilog. Los nombres de estado vienen de guías de Dropi Colombia; los de Blue, Starken y Wiilog pueden ser otros y caer en «desconocido» (aviso por correo, sin cambiar el pedido). Se confirman con el primer pedido real.
- Probado con respuestas simuladas (sin red): 22 estados clasificados, el avance con dos proveedores, una novedad, un pedido cambiado a mano y una devolución, y los correos en Mailpit.
- Falta: cancelar en Dropi desde WooCommerce (no hay endpoint conocido).

## Documentación de Dropi (copias no oficiales)

El dueño encontró en Scribd dos documentos de Dropi Colombia («Integrations: Core Dropi» y «Documentación de Dropi»). Lo que sirve para Chile, comprobado contra `api.dropi.cl/integrations` el 2026-12-15:
- `GET orders/myorders/{id}` (pedido por id) y `GET orders/myorderbyguide/{guía}` (por número de guía) responden. `GET orders/myorders` acepta filtros `result_number`, `start`, `status`, `from`, `until`, `filter_by` (GUIA, ORDEN ID, CELULAR) y `value_filter_by`.
- `GET distribution_companies`: transportadoras.
- El saldo de la wallet no se puede consultar con el token de integración: `historywallet` y unas 20 variantes dan 404 en integraciones, y la ruta del panel (`api/historywallet`) pide la sesión del usuario (401). `integrations/users/{id}` responde, pero sin saldo. Crear un pedido sí devuelve `wallets[].amount`: `class-wallet.php` lo guarda, lo muestra en Ajustes y manda un correo (una vez por bajada) cuando queda bajo «Aviso de saldo bajo». Forzar pedidos fallidos para leer el saldo no sirve: un error de datos responde antes de mirar la wallet y el de saldo solo dice el mínimo requerido.
- No hay endpoint de cancelación ni webhooks. `PUT orders/myorders/{id}` con `GUIA_GENERADA` genera la guía (lo hace el proveedor; el plugin no lo usa).
- Campos de producto: el pedido trae `weight`, `length`, `width` y `height` de cada producto en `orderdetails[].product`, pero el catálogo de integraciones no los da.

## Catálogo e importados (después de la fase 5)

- Filtros del catálogo que Dropi sí aplica (no documentados, comprobados el 2026-12-15): `userVerified` (proveedores verificados, como el plugin oficial), `supplier_id`, `minPrice` y `maxPrice` (sobre el costo, `sale_price`) y `stockmayor`. `products/index` devuelve como mucho 40 productos por consulta, aunque se pidan más (`Api::PAGE_MAX`), y no da el total: `count` es siempre 0, también con `no_count: false`. El catálogo muestra «Productos 1–20; hay más» y el total exacto solo en la última página.
- Sin filtro de categoría: el filtro `category` de la documentación no funciona (en lista siempre 0 resultados, como número lo ignora) y probar otros nombres da error. Filtrar en el plugin leyendo páginas tardaba unos 3 s por consulta; el dueño pidió no forzarlo.
- Sin lista de proveedores ni de bodegas en la API (404 o «sin permiso»; `warehouse_id` filtra por bodega, pero `warehouses/` da 404 en Chile): el filtro ofrece los proveedores que aparecieron en búsquedas (opción `dropi_chile_suppliers`). Es un campo con sugerencias (`datalist`): acepta «Nombre · id», el nombre o parte de él si es único. «Buscar más proveedores» lee 10 páginas de 40 (unos 30 s) solo para sumar proveedores y la siguiente vez sigue donde quedó (`dropi_chile_suppliers_scan`).
- Pestaña «Importados»: productos de la tienda que vienen de Dropi, con proveedor, estado, costo, precio, margen, stock y última revisión; filtros por texto, proveedor, estado y «hay que revisar».
- SKU: con «Prefijo del SKU» en Ajustes, los productos importados toman prefijo + id de Dropi (`CC-210559`, variaciones `CC-210559-88`): único y fácil de cruzar con Dropi. Sin prefijo, el SKU del proveedor (puede repetirse). El del proveedor queda en `_dropi_chile_supplier_sku`. Los pedidos a Dropi van por id, no por SKU.
- Lista de pedidos (`Order_List`, HPOS y pedidos como entradas): columna «Dropi» con el estado del envío, el número de cada pedido en Dropi y el seguimiento; acción masiva «Enviar a Dropi lo que falta» (o «anotar» en modo registro; oculta si el envío está desactivado). Pone cada pedido en cola de Action Scheduler (`dropi_chile_send_order_now`) para no cortar la página. Solo pedidos en Procesando (o en camino con un proveedor pendiente), nunca los «Revisar en Dropi» (podrían duplicarse) ni los ya enviados. Hasta 200 por vez.
- Montos en pesos de los Ajustes y del catálogo con «$» y separador de miles (`Admin::money_input`, `assets/js/admin-money.js`); se guardan solo los dígitos (`Settings::amount`).

## Fase 6: bodegas y envío cotizado con Dropi

**Por qué.** El despacho fijo ($6.248) no refleja el costo real: Dropi cobra según la comuna (de ~$5.700 en Santiago a ~$10.000 en Magallanes), unos $1.700 más con pago al recibir y un envío por bodega. El dueño quiere que el cliente lo vea y que la tienda absorba una parte.

**Qué encontramos en la API de integraciones (2026-12-16, solo lectura):**
- `POST orders/cotizaEnvioTransportadoraV2` cotiza con el token del plugin. Cuerpo: `products` ([{id, quantity, type SIMPLE|VARIABLE, variation_id}]; con eso Dropi deduce la bodega y la ciudad de origen), `ciudad_destino` {id}, `peso`, `EnvioConCobro`, `valorDeclarado`, `amount`. Devuelve una entrada por transportadora (`objects.precioEnvio`). El peso no cambia el precio (el exceso se refactura después); el valor solo mueve a Starken.
- `POST trajectory/bycity` {department_id, rate_type} da las ciudades de una región con su id (destino de la cotización). `GET department` da las 16 regiones.
- `products/index` trae la bodega de cada producto con nombre y ciudad (`warehouse_product[].warehouse`); `products/v2` solo el nombre.
- El panel usa `api/orders/getOriginCityForCalculateShipping` (sesión del usuario): no se usa.
- Al crear la orden el plugin no elige transportadora: Dropi toma la más barata. La cotización usa también la más barata.

**Cómo quedó:**
- `Warehouses`: taxonomía «Bodegas» (Productos > Bodegas), una por producto. Las de Dropi se crean al importar (o en la sincronización) con nombre, ciudad e id; la tienda agrega las suyas con origen y costo fijo por paquete (stock propio u otro proveedor). Cada bodega es un paquete y un cobro.
- `Shipping_Quote`: agrupa por bodega, cotiza cada paquete de Dropi (transients 12 h; errores 10 min; ids de ciudad por región en la opción `dropi_chile_city_ids`, 30 días) y aplica las reglas: lo que paga la tienda de cada paquete, envío gratis desde un monto, recargo por kilo sobre el convenio de la comuna, costo de respaldo si Dropi no responde y costo de los productos sin bodega.
- `Shipping_Method` («Envío Dropi»): método de envío por zona con esas reglas; una tarifa que suma los paquetes, sin IVA, con el origen en sus datos. Se cotiza como pago al recibir (o pagado en línea, ajuste de la zona): el checkout calcula el envío antes de elegir cómo pagar.
- `Shipping_Calculator`: en la ficha, una línea «Se despacha desde … · Calcular envío» que abre un `<dialog>` (región y comuna) con las reglas de la zona; después la línea muestra el precio y «Cambiar». Recuerda la comuna (localStorage) y calcula solo en la próxima visita. El dueño pidió el modal porque el formulario abierto ocupaba mucho espacio. Va después de `woocommerce/add-to-cart-with-options` o `add-to-cart-form` (temas clásicos: `woocommerce_single_product_summary`); shortcode `[dropi_chile_calculadora_envio]`; ajuste «Calculadora de envío». Endpoint público `GET /wp-json/dropi-chile/v1/shipping`.
- `Shipping_Packages` (ajuste «Envío por bodega», activo por defecto): el carrito se separa en un envío por bodega, cada uno con su costo y su nombre («Envío desde Santiago»). Un paquete de Dropi solo puede usar «Envío Dropi»; los demás usan los otros métodos de la zona (tarifa fija, envío gratis) y «Envío Dropi» solo si la zona no tiene otro. El «gratis desde» mira el carrito completo, no cada paquete. Probado: kit solo $3.712; producto propio solo, tarifa fija $3.990; los dos juntos ($65.980) gratis.
- Casa Copihue: activar «Envío Dropi» en su zona (y quitar las tarifas fijas) es configuración de la tienda: migración de casa-copihue-core.

**Prueba con saldo (2026-12-16, autorizada por el dueño, un pedido):** pedido Dropi 9149833, Providencia, con recaudo, PENDIENTE CONFIRMACION, con `distribution_company_id: 2`, `distributionCompany`, `distribution_company` y `transportadora_id` apuntando a Veloces.
- Se creó con `distribution_company_id = 2`, `shipping_company = VELOCES`, `shipping_amount = 5712`.
- La wallet se descuenta **al crear el pedido**: `history_wallet` SALIDA $5.712 (de $15.000 a $9.288), aun en PENDIENTE CONFIRMACION.
- `dropshipper_amount_to_win` = $11.514,1 (precio $40.990 − proveedor $22.000 − envío $5.712 − ~$1.764 que Dropi descuenta aparte).
- No prueba que el campo mande: Veloces es también la más barata. El error de saldo de la prueba anterior pedía el precio de Blue, que puede ser un mínimo y no la elegida. Para confirmarlo, un pedido apuntando a Starken.
- El dueño lo canceló en el panel: estado CANCELADO y `history_wallet` ENTRADA $5.712 («ENTRADA POR CAMBIO DE ESTATUS: CANCELADO»). **Cancelar devuelve el saldo**, así que una prueba cuesta solo tenerlo descontado mientras dura.
- Segunda prueba (pedido 9149880, mismo pedido, solo `distribution_company_id: 5`, Starken): Dropi lo creó con **BLUE**, `distribution_company_id = 1`, $6.247,5. Sin transportadora válida Dropi usa Blue (también la primera prueba sin saldo pedía el precio de Blue), **no la más barata**. Entonces en la primera prueba Veloces salió por uno de los otros tres campos (`distributionCompany`, `distribution_company` o `transportadora_id`), o `distribution_company_id` funciona y Starken no se acepta en esa ruta. Siguiente prueba: un campo a la vez apuntando a Veloces.
- **Tercera prueba (pedido 9149996):** solo `distributionCompany: {"id": 2}` → **VELOCES** $5.712. **Ese es el campo que elige la transportadora** (sin él Dropi usa Blue). La nota del pedido («PEDIDO DE PRUEBA DE INTEGRACION… se cancela automaticamente») llega a Dropi; el pedido se canceló por la API al instante.
- **Cuarta prueba (pedidos 9150000 y 9150001, cancelados por la API con el saldo devuelto):** `distributionCompany` 6 → **WIILOG** $6.426; 5 → **STARKEN** $6.590,1. Las cuatro transportadoras se eligen con ese campo (1 Blue es la que usa Dropi sin él). Starken cotizó $6.578 con valor declarado $40.000 y cobró $6.590 con el pedido de $40.990: su precio depende del valor, así que la cotización debe usar el total real del paquete.
- **Cancelar por la API funciona:** `PUT orders/myorders/{id}` con `{"status": "CANCELADO"}` respondió «La orden se ha actualizado con exito!»; el pedido 9149880 quedó CANCELADO y la wallet recibió la ENTRADA de $6.247,5. El plugin oficial no lo usa. Sirve para pruebas (crear, leer, cancelar) y para una función futura: cancelar en Dropi cuando se cancela el pedido en WooCommerce, mientras Dropi no lo haya despachado.

**Ajustes en pestañas (2026-12-16).** Ajustes se divide en General (conexión, stock y costo), Productos (margen, despacho estimado, SKU), Envíos (envío por bodega, calculadora, couriers, campo comuna) y Pedidos. Cada pestaña guarda solo sus ajustes (`Settings_Screen::SECTION_KEYS`).

**Vocabulario.** En la interfaz se dice **courier** («el courier», «los couriers»), no «transportadora»: es el término de Dropi, en Chile se usa courier (pedido del dueño). En el código y en este plan sigue «carrier»/«transportadora» donde viene de la API de Dropi (`transportadora_id`, estados como «ENTREGADO A TRANSPORTADORA»).

**Transportadoras (hecho, 2026-12-16).**
- Lista configurable en Dropi Chile > Ajustes > Transportadoras (`Carriers`, opción `dropi_chile_carriers`): id en Dropi, nombre, si se usa, cómo se le paga al recibir (efectivo, tarjeta, transferencia), cuánto recauda y peso de convenio. Valores iniciales de la hoja de Dropi: Blue, Veloces y Starken efectivo o tarjeta (crédito, débito, prepago); Wiilog efectivo o transferencia. Se agregan en la última fila y se quitan borrando el nombre.
- Sincronización con `GET distribution_companies` (una vez a la semana, con la sincronización de stock, y botón «Sincronizar con Dropi»): las nuevas entran apagadas para revisar cómo se pagan; las que Dropi oculta o borra se apagan. Dropi no da medios de pago, límite de recaudo ni peso. Las que Dropi cotiza y no están en la lista no se ofrecen y se muestran en Ajustes.
- Modo (Ajustes): «Siempre la más barata» (por defecto; el envío muestra su nombre) o «El cliente elige». Cada opción dice cómo se paga al recibir: «Blue Express · al recibir: efectivo o tarjeta».
- «Preferir las que aceptan efectivo y tarjeta» (por defecto): con pago al recibir, si la más barata no acepta los dos se usa la siguiente más barata que sí (con «El cliente elige», esa viene marcada y primero).
- La cotización guarda todas las transportadoras (`transportadora_id`). Se descartan las apagadas, las que la planilla dice que no llegan a la comuna de esa forma (`Coverage::carriers()`; `data/coverage.php` trae el id de Dropi de cada columna; nombre, límites y si se usa vienen de la lista) y, con pago al recibir, las que no pueden recaudar el paquete más el envío (límite de la lista y `max_cod_amount` de Dropi). Valor declarado exacto (Starken cambia con él). Recargo por kilo con el peso de convenio de cada una.
- La tarifa guarda `_dropi_chile_carriers` (bodega → id) y «Transportadora» visible en el pedido; `Orders::build()` manda `distributionCompany: {id}`. Sin él Dropi usaría Blue.
- La calculadora de la ficha no nombra la transportadora (lo pidió el dueño): en la línea «Envío a Maipú: aprox. $3.712.» y en el modal, además, «El monto final lo ves al pagar y puede variar según la transportadora y lo que lleves en el carrito.»
- Las tarifas en curso se recalculan tras una actualización o un cambio de estos ajustes (`dropi_chile_rates` en el paquete: versión y hash de los ajustes).

**Cancelar en Dropi (hecho).** Al pasar un pedido a «Cancelado», cada pedido de Dropi que siga en PENDIENTE CONFIRMACION se cancela allá (`Api::cancel_order`) y el envío vuelve a la wallet. En cualquier otro estado solo queda una nota para revisarlo en el panel: qué hacer con los que ya se confirmaron está por decidir.

**Pendiente:** descuento al pagar en línea (el checkout por bloques no recalcula el envío al cambiar el medio de pago); tarifa real de refacturación por kilo (preguntar a Dropi); usar la cotización en el margen en vez del despacho fijo.

**Sobrepeso (2026-12-17).** Como la API no cotiza el sobrepeso, el plugin lo estima y aprende del cobro real:

- Columna «Por kg extra» en la lista de couriers (Ajustes > Envíos): por cada kilo (redondeado hacia arriba) sobre el peso de convenio del courier se suma ese monto a su cotización. Vacío: se usa el «Recargo por kilo extra» de la zona. El peso del paquete es el que la tienda pone en cada producto (la API no lo da). Los valores se calibran simulando en el panel de Dropi un pedido pesado (por ejemplo 5 y 10 kg) sin crearlo: (precio simulado − precio normal) ÷ kilos extra.
- Al crear un pedido en Dropi se guarda lo que cobró por el envío (`shipping_amount`, de la respuesta o leyendo el pedido) junto a lo cotizado en el checkout (meta oculta `_dropi_chile_quoted` de la línea de envío), en `_dropi_chile_orders` (`shipping`, `quoted`). Nota en el pedido con el monto; si costó más que lo cotizado, con la diferencia y el peso del paquete, para ajustar «Por kg extra».

**Idea sin decidir: peso volumétrico.** Los couriers suelen cobrar por el mayor entre el peso real y el volumétrico; Blue Express publica alto × largo × ancho (cm) ÷ 4.000 (blue.cl, preguntas frecuentes). El plugin hoy solo usa el peso. Se podría calcular el volumétrico con las medidas del producto en WooCommerce y usar el mayor para «Por kg extra». El dueño no sabe si lo usará (2026-12-18): no hacerlo sin que lo pida; si las notas de pedidos reales muestran cobros de más en productos livianos y grandes, proponerlo.

## Preguntas abiertas para Dropi

1. ¿Hay documentación de la API en Swagger/OpenAPI o una colección de Postman?
2. ¿Hay un endpoint para consultar el saldo de la wallet?
3. ¿Hay endpoints de seguimiento, novedades y cancelación de pedidos? (Cancelar: `PUT orders/myorders/{id}` con estado CANCELADO, probado el 2026-12-16.)
4. ¿El costo de despacho varía por región? ¿Cuánto cuesta sin recaudo?
5. ¿Cuáles son los códigos de región que acepta la API, además de `RM`? ¿Olivar (OLIVAR - ALTO y OLIVAR - BAJO en la planilla) tiene cobertura?
6. ~~¿Si se cancela un pedido, se devuelve el saldo descontado de la wallet?~~ Sí (ver la prueba del 2026-12-16).
7. ¿Hay webhooks para los cambios de estado o de stock?
8. ¿Cómo se obtiene el peso (y las medidas) de un producto por la API de integraciones?
9. ~~¿En qué momento se descuenta el envío de la wallet? ¿Se devuelve al cancelar?~~ Respondida con la prueba del 2026-12-16: al crear el pedido; cancelar lo devuelve.
10. ¿Qué transportadora elige Dropi cuando el pedido no indica una? En la prueba (Providencia, con recaudo) pidió $6.247,5, el precio de Blue Express, no el de Veloces ($5.712), el más barato.
11. ~~¿Qué campo de `orders/myorders` indica la transportadora?~~ `distributionCompany: {id}` (prueba del 2026-12-16).
12. ~~¿Cuánto cobra cada transportadora por kilo sobre el peso del convenio (refacturación)?~~ Respuesta de Dropi (2026-12-17): el cobro es al crear la orden; cancelar devuelve el saldo mientras no se haya generado la guía; sobre 3 kg el envío sube según el peso y cada courier lo calcula internamente, sin tarifa publicada; se puede ver simulando una orden en el panel sin crearla. El sobrepeso lo paga la tienda (sale de la wallet). La API de integraciones no lo cotiza: `cotizaEnvioTransportadoraV2` da el mismo precio con `peso`/`weight` de 1 a 20 kg y cantidades de 1 a 5 (`overload_was_applied` siempre falso; solo Starken sube, por el valor declarado). Ver «Sobrepeso» en la fase 6.

## Casa Copihue

Resumen para agentes en [AGENTS.md](AGENTS.md).

Casa Copihue tiene hoy su propio campo de comuna en `casa-copihue-core`. Mientras esté activo, el plugin no agrega un segundo campo (filtro `dropi_chile_commune_field_enabled`) y lee la comuna desde «Ciudad». Cuando el plugin esté en producción, se desactiva el campo de `casa-copihue-core` y queda el del plugin. Los pedidos antiguos siguen funcionando, porque ambos guardan el nombre en «Ciudad». Los cambios de la pantalla «Comunas» se llevan a producción con una migración de `casa-copihue-core`, porque la base local no sube.

## Pruebas

- PHPCS con WordPress Coding Standards (`phpcs.xml.dist`).
- Pruebas unitarias para el traductor de regiones y comunas (las 346 comunas deben tener nombre en Dropi o estar marcadas sin cobertura), el cálculo de ganancia, la división por proveedor y la revisión antes de publicar.
- Pruebas manuales contra la API con un token de prueba, en una tienda local.
