# Inventario operativo por lote: primeras dos fases

Implementación local del 21-12-2026. Prioridad: selección, activación, captura, revisión y confirmación desde el catálogo. Se reutilizan la selección entre páginas (máximo 200 productos principales), las referencias físicas de sus presentaciones, permisos, movimientos, conteos, auditoría, conciliaciones e idempotencia existentes. Sin paquetes nuevos, compras ficticias ni rediseño de módulos ajenos.

## Uso inmediato

1. En **Catálogo**, busca y marca los productos recibidos. La selección se conserva entre páginas.
2. En la barra de seleccionados abre **Inventario**.
3. Elige **Recibir mercancía**, **Conteo físico** o **Activar control de inventario** sin captura.
4. Selecciona almacén/punto de venta y pulsa **Cargar productos**.
5. Revisa producto, SKU, presentación y unidad. Marca las referencias que corresponden; las distintas presentaciones no se convierten automáticamente en piezas. Puedes marcar todas las aptas. Al capturar una cantidad, se marca esa referencia.
6. Captura cantidades y pulsa **Revisar cantidades**. La tabla muestra el efecto por referencia.
7. Pulsa **Confirmar operación**. Se activa el control y se registra la operación de forma atómica para las referencias incluidas. No necesitas abrir fichas ni completar atributos ajenos.
8. Las cantidades quedan disponibles para los procesos existentes, incluido el POS. El listado se actualiza al terminar.

**Activar control** no crea saldos cero ni movimientos y conserva nombres, precios, familias y demás atributos. Se puede usar por separado o dejar que la recepción/conteo lo active al confirmar.

## Reglas de cantidades

| Operación | Resultado |
|---|---|
| Recepción sobre saldo conocido 10, recibidos 3 | Saldo 13. |
| Recepción sin saldo inicial conocido, recibidos 3 | Entrada conocida 3; **saldo inicial por conciliar**. No se afirma que antes había cero. |
| Nueva recepción 2 sobre ese saldo provisional 3 | Saldo conocido 5, aún pendiente el inicial. |
| Conteo físico total 7 sobre saldo registrado 10 | Diferencia -3; saldo 7. |
| Primer conteo completo de 7 sin registro previo | Primer saldo físico verificado de 7. |
| Conteo físico de cero | Saldo cero conocido; sin movimiento ficticio si no hay diferencia. |

Un conteo completo resuelve el indicador de saldo inicial, además de las conciliaciones que ya atendía el conteo existente. Una recepción solo suma lo recibido; no resuelve por sí sola el saldo inicial. El mismo criterio se aplica a nuevas recepciones de compras que aún no tenían saldo en esa ubicación.

El indicador persistente `inventory_balances.initial_balance_pending` diferencia una entrada conocida de un saldo total confirmado. El catálogo muestra **Saldo inicial por conciliar**, Inventario muestra **Saldo inicial pendiente**, y las cantidades conocidas continúan disponibles para venta respetando reservas y protección. Vender desde el POS descuenta esa existencia sin borrar el pendiente inicial.

## Seguridad y consistencia

Los endpoints `POST products/admin-table/stock/preview` y `POST products/admin-table/stock/confirm` funcionan bajo las rutas web/API autenticadas existentes. Exigen administración de productos, consulta de inventario, ubicación autorizada y la facultad de entrada o cambio de cantidades según corresponda. No agregan permisos a los roles.

La vista previa resuelve referencias de inventario reales y deduplica las compartidas. Cada fila tiene una versión de producto/saldo. Si una venta u otro movimiento cambia una de las existencias antes de confirmar, se rechaza todo el lote con el producto afectado y se solicita revisar nuevamente: no sobrescribe ventas ni aplica parcialmente otras filas.

La confirmación reutiliza `IdempotencyService` e `InventoryTransaction`, con la misma clave/cuerpo al recuperar respuestas perdidas. Mientras el resultado sea incierto, se bloquean cantidades y cierre del modal; un fallo al refrescar la pantalla después de confirmar no autoriza repetir la entrada. No fuerces el cierre del navegador durante una operación incierta: usa **Reintentar misma operación** y, si fuera necesario, consulta el historial antes de capturar otra entrada.

Artículos inactivos, con identificación individual o seguimiento híbrido de activos requieren su flujo especializado y se señalan como no aptos. No se inventan series ni se mezclan unidades. Las cantidades son de la unidad de inventario mostrada (por ejemplo paquetes c/12, no doce piezas por cada unidad introducida).

## Migración y compatibilidad

Migración aditiva `2026_12_21_000003_track_pending_initial_inventory_balances.php`: agrega `initial_balance_pending` con valor predeterminado falso. Debe aplicarse antes de publicar el código actualizado. Los saldos anteriores conservan cantidades y clasificación previa; no se reinterpreta automáticamente su historia.

Se aplicó exclusivamente esa migración en MySQL local, verificando un fingerprint de todos los saldos y conservación de movimientos/productos. No se activaron productos ni se registraron entradas reales del negocio como parte de la validación. El rollback operativo no debe borrar indicadores pendientes sin conciliarlos; no ejecutar `down()` sobre información que se deba conservar.

## Verificación

- Pruebas PHP de lote: activación múltiple sin cambios ajenos, recepción aditiva, saldo inicial pendiente, conteo/diferencias/cero, venta posterior desde POS, cambio de cantidades concurrente con rollback de todo el lote, referencias de presentación, permisos, ubicación contextual, activos no aptos e idempotencia.
- Regresión relacionada de inventario, conteos, compras, POS y abastecimiento: 114 pruebas / 1,023 aserciones en la corrida amplia; verificación puntual posterior: 12 pruebas / 100 aserciones, incluyendo el indicador en el endpoint del catálogo.
- Otros 20 casos del catálogo administrativo aprobados.
- Pruebas Node de revisión, cantidades y rótulos del catálogo: 13 aprobadas.
- Navegador con APIs simuladas: revisión por presentación, respuesta perdida, bloqueo, reintento exacto y revisión invalidada al editar cantidades; tamaños 1024×768 y 390×844. Regresión del catálogo anterior: 40 comprobaciones aprobadas. Esto no sustituye Safari/iPad físico.
- Pint y build Vite. Persiste la advertencia previa del tamaño del chunk principal.

Se identificaron dos aserciones ajenas a este cambio que no se declararon aprobadas: el texto esperado de preparación en `InventorySupplyTest::test_web_inventory_needs_transfers_and_event_supply_render_with_original_shell` (ya documentado anteriormente), y `ProductAdminCatalogTest::test_bulk_publication_is_independent_from_product_activation_and_is_idempotent`, que espera `non_regulated_offering=false` aunque se obtiene true. Esta última se reprodujo cargando la clase de catálogo anterior al cambio. No se alteraron publicación comercial ni pantallas de eventos para hacer pasar esas aserciones.

Reproducción con base SQLite y almacenamiento de pruebas desechables:

```sh
php vendor/bin/phpunit tests/Feature/Inventory/CatalogStockBatchTest.php tests/Feature/Inventory/InventoryCountTest.php
node --test tests/Browser/catalog-stock-batch.test.mjs tests/Browser/product-catalog-table.test.mjs tests/Browser/inventory-stock.test.mjs
node tests/Browser/run-inventory-constraints.mjs file:///ruta/al/repositorio/tests/Browser/catalog-stock-batch.html 1024x768 /private/tmp/recepcion-lote.png
npm run build
```

Evidencias de ejecución en `evidencia/`.

Estándares aplicados: TejuinoLabs Laravel (acceso a datos y seguridad), transacciones, autorización por ubicación y pruebas de regresión de operaciones críticas.

No se ejecutaron cobros, despliegues, commits ni cambios remotos en esta implementación.
