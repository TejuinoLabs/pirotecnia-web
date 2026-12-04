# Inventario central: implementación y operación

Entrega local: 4 de diciembre de 2026. Diagnóstico previo: [AUDIT.md](AUDIT.md). El trabajo conserva el diseño azul/rosa y las estructuras existentes del panel. No incorpora funciones Demo, datos operativos de ejemplo, compras automáticas ni comunicaciones externas.

## Fuente de verdad y reglas

- `inventory_movements` conserva entradas, salidas y compensaciones; `inventory_balances` representa el saldo por producto y ubicación. Un contrato, una cotización o un trabajo antiguo en cola nunca constituye una salida física.
- Las reservas reales son `requirement_allocations` en estado `reserved` o `picked`. Los registros antiguos de `inventory_reservations` son demanda, no unidades físicamente apartadas.
- La base disponible es `max(0, físico − reservado)`. Las reglas explícitas de protección existentes restringen adicionalmente lo utilizable en una venta ordinaria. Se expone también `uncommitted_stock` para distinguir ambas cifras.
- La consulta central sin ubicación suma almacenes de matriz y sucursales; los puestos se consultan por ubicación o área. Las reservas de un puesto no descuentan el disponible de matriz. Tránsito y consignaciones se muestran por separado.
- Compras ordenadas y mercancía en tránsito no aumentan el disponible. Solo una recepción física confirmada incorpora mercancía al destino.
- Los eventos operativos nuevos reservan únicamente unidades reales. Se permiten cantidades parcialmente abastecidas o sin stock. Borradores y cotizaciones no reservan. Los eventos históricos requieren adopción explícita.
- El abastecimiento pendiente usa, inicialmente, fecha del evento, antigüedad de registro e ID como desempate. La alternativa configura antigüedad antes de fecha. La política y los cambios de mínimo dejan auditoría; cambiar prioridades no quita reservas válidas.
- Editar requerimientos libera o solicita la diferencia. Cancelar antes del despacho libera reservas sin movimientos. Reducir o retirar un artículo ya entregado conserva su cantidad entregada hasta una devolución real.
- Preparar o surtir conserva la mercancía en almacén. Confirmar despacho consume la reserva propia y genera una sola salida. Confirmar devolución incorpora exclusivamente las unidades realmente recibidas; consumo, daño y pérdida quedan diferenciados.
- Un conteo autorizado puede bajar del stock reservado: calcula el ajuste, libera las reservas que ya no tienen respaldo empezando por menor prioridad, invalida surtidos/pases afectados y devuelve los eventos afectados. Cuando hay un fondo compartido, intenta cubrirlos desde otros almacenes elegibles.
- Los surtidos cancelados se conservan. Para volver a surtir se renueva la identidad de la reserva; no se reutiliza ni destruye la línea histórica.
- Activos individuales exigen serie o código registrado, una unidad por línea. Despacho, devolución y traslado actualizan el registro del activo, su ubicación, condición y responsable junto con el Kardex. Las entradas identificadas y revisiones documentales siguen la captura especializada existente.
- Las entregas en consignación conservan el circuito comercial: la entrega mueve la mercancía una vez; ventas posteriores salen de su ubicación comercial y los pagos solo afectan la cuenta corriente.

## Servicios y consistencia

`InventoryAvailabilityService` calcula existencias compartidas; `InventorySupplyService` calcula y administra reservas y abastecimiento real; `InventoryNeedsService` consolida demanda y reconciliación; `InventoryLedgerService` produce Kardex y exportaciones. Compras, ventas, POS, operaciones comerciales, captura y logística reutilizan esos servicios.

`InventoryTransaction`, compartido durante la solicitud, coordina las escrituras mediante una fila de control en la base de datos, antes de bloquear usuarios, productos, cuentas o eventos. En SQLite adquiere un bloqueo de escritura porque `FOR UPDATE` no tiene efecto. Los cambios de stock se reabastecen antes del commit; las alertas se calculan al final para evitar avisos de faltantes transitorios. Una excepción revierte stock, reservas, activos, auditoría y notificaciones de esa operación.

La coordinación global favorece integridad entre productos y prioridades; limita el paralelismo de escrituras. Se debe medir su capacidad con el volumen y motor reales en staging. Las pruebas locales no acreditan rendimiento ni bloqueos de MySQL en producción.

Las claves de idempotencia conservan la solicitud y respuesta de movimientos y transiciones. Flutter persiste la operación exacta, antes de enviarla, en el almacén cifrado existente separado por cuenta y ámbito `inventory:operation`. Recuperar un borrador no lo envía automáticamente. Desconexión, 401, 403, 404 y conflictos ambiguos conservan la identidad; una validación definitiva permite corregir. `INVENTORY_COUNT_CONFLICT` se distingue expresamente para consultar el saldo nuevo y repetir el conteo con otra identidad. La web congela cuerpo y clave mientras recupera una operación y avisa antes de abandonar la página.

## Interfaces

| Superficie | Flujo conectado |
|---|---|
| Web `/panel/inventories` | Indicadores enlazados, búsqueda, filtros por área/ubicación/estado, foto, físico/reservado/disponible/faltante/mínimo/tránsito/consignado, entradas, salidas y conteo |
| Web `/inventory/needs` | Horizontes 7/15/30/60/90 días o fechas, demanda pendiente, faltantes, mínimo, sugerencia, eventos relacionados y CSV; política y anticipación según permiso |
| Web `/inventory/transfers` | Borrador, envío a tránsito, recepción física y cancelación exclusiva de borradores |
| Web `/inventory/kardex` | Filtros, responsable, referencia, saldos anteriores/posteriores y exportación completa |
| Eventos web | Semáforo real independiente del estado comercial/técnico, requerido/reservado/entregado/faltante, cambio de requerimientos y almacén, surtido, series, despacho, recepción de devoluciones y pases |
| Flutter `/inventory` | Resumen, existencias, necesidades, apartados, transferencias, solicitudes de ajuste y Kardex contra las mismas APIs; fotos y acciones grandes, rango, filtros y guardado nativo de CSV |
| Flutter eventos/materiales | Abastecimiento real en detalle administrativo y control técnico; preparación, identificación, entrega, devolución y pases desde inventario según permisos |
| POS web y Flutter | Catálogo por punto asignado y disponible real; cambiar ubicación requiere vaciar el borrador; precio y disponibilidad se validan de nuevo al cobrar |
| Captura texto/voz/foto | Interpretación propuesta y revisión humana existentes. Confirmar un traslado crea el envío en tránsito y muestra su referencia; requiere recepción independiente. Una salida para evento se canaliza por preparación/despacho para consumir su reserva |

El catálogo visual del POS procede de `products`: artículo activo, inventariable, vendible, con precio positivo y clasificado para venta ordinaria. La imagen procede del medio registrado y firmado por el backend. El contexto filtra el stock autorizado de `inventory_balances`/reservas de la ubicación elegida. El POS no utiliza una colección de productos inventada ni determina existencias en JavaScript o Dart.

Las ampliaciones de un evento ya despachado abren preparación únicamente para las unidades adicionales, conservando los movimientos anteriores. Las ediciones de contratos con evidencia técnica siguen requiriendo conciliación; el formulario web y la API aplican la validación compartida.

Los requerimientos genéricos pendientes permanecen identificados por evento y especificación; no se inventa un SKU para producir una recomendación de compra. La sugerencia específica es `max(0, faltante + mínimo − disponible)`; las unidades reservadas no se vuelven a sumar. No genera órdenes a proveedores.

## API y permisos

Las rutas nuevas se exponen bajo `/api` para móvil y `/inventory/operations` con sesión/CSRF para web. Se mantienen los endpoints operativos previos.

| Método/ruta relativa | Uso y autorización |
|---|---|
| `GET inventory`, `inventory/options`, `inventory/overview` | Stock, ubicaciones autorizadas y resumen; `inventory.view` |
| `GET inventory/needs`, `inventory/needs/export` | Planeación y CSV; `inventory.view` y alcance de almacén |
| `GET inventory/events` | Listado paginado de abastecimiento; `inventory.view` + `events.view` |
| `GET inventory/movements`, `inventory/movements/export` | Kardex filtrado/CSV; `inventory.view` |
| `GET inventory/health` | Reconciliación de lectura; `inventory.view` |
| `GET/PUT inventory/supply-policy` | Consulta / configuración; escritura `rules.manage` |
| `PUT inventory/minimums` | Mínimo por producto/ubicación; `products.manage` |
| `POST inventory/quick-movements` | Entrada: `inventory.capture.receive` o `inventory.adjust`; salida: `inventory.dispatch`; daño/pérdida/merma además `inventory.adjust`; UUID obligatorio |
| `POST inventory/counts` | Conteo real con saldo esperado, motivo y ajuste calculado; `inventory.adjust` |
| `GET inventory/transfer-destinations` | Nombres de destinos de almacenamiento; `inventory.dispatch` |
| `GET/POST inventory/transfers` | Consultar / crear traslado; `inventory.view` / `inventory.dispatch` |
| `GET inventory/transfers/{id}` | Detalle de traslado visible |
| `POST inventory/transfers/{id}/{send,receive,cancel}` | Enviar/cancelar borrador: `inventory.dispatch`, recepción: `inventory.return`; autorización de origen o destino según acción |
| `GET events/{id}/inventory-supply` | Abastecimiento; acceso global autorizado o asignación técnica y alcance aplicable |
| `GET events/{id}/inventory-team` | Técnicos asignados para entrega/pase; permiso de despacho o emisión de pase |
| `POST events/{id}/inventory-sync` | Reservar/cambiar almacén; `events.manage` |
| `POST/PATCH events/{id}/inventory-requirements[/{req}]` | Agregar/cambiar cantidad; `events.manage` y UUID; comprueba pertenencia |

Los endpoints existentes de preparación, picking, identificación, despacho, devoluciones, pases y solicitudes de ajuste conservan permisos de acción, revisiones independientes y pertenencia. Los encargados de almacén quedan limitados a su ámbito. Los distribuidores usan sus cuentas y mercancía propias; no obtienen acceso al inventario general. La unión de roles permite al cajero trabajar en un punto de venta explícitamente asignado sin conceder acceso general al almacén.

Costos y datos financieros no se añaden al DTO operativo de stock. Las interfaces ocultan acciones sin permiso; el backend vuelve a validar cada operación. El CSV escapa prefijos que podrían ejecutarse como fórmulas y exporta todos los registros filtrados, no solo la página actual.

## Migración y despliegue

Migración nueva: `2026_12_03_000006_extend_inventory_supply.php`. Añade control de prioridad/alertas, indicadores de adopción y origen en eventos, mínimos por ubicación, estados de alerta, traslados con activos identificados e índices. Es reanudable y no borra historia, inventa saldos ni adopta automáticamente los eventos antiguos. El rollback destructivo se rechaza si ya existe historia operativa nueva.

No se ejecutó una migración ni un despliegue sobre la base de negocio. Los comandos de pruebas migraron únicamente SQLite de memoria o archivos temporales aislados.

1. Respaldar la base y documentos; verificar la restauración en staging. Revisar también las migraciones previas de comercio, autorización, ajustes y caja que estén pendientes en el entorno.
2. Preparar la versión compatible de Laravel y los clientes, instalar dependencias desde sus lockfiles y compilar assets. Detener escrituras/colas de inventario durante la migración coordinada.
3. En staging, ejecutar `php artisan migrate --force`. Repetir los flujos de la matriz sobre el motor real, con dos sesiones de venta y reserva, reintentos y volumen representativo.
4. Ejecutar `php artisan inventory:reconcile --actor=ID` —o `--location=ID`—. Es solo lectura. Investigar cada diferencia; nunca reemplazar saldos o borrar movimientos para hacerla desaparecer.
5. Revisar saldos heredados y su adopción por ubicación con el flujo operativo existente. Si falta un registro de apertura, conciliarlo mediante una entrada/conteo autorizado documentado; no introducir datos de prueba.
6. Ejecutar `php artisan inventory:adopt-events --actor=ID` para revisar eventos futuros históricos. Después de revisión operativa, `--apply` habilita sus reservas reales; no vuelve a descontar entregas antiguas ni inventa existencias. Los eventos con evidencia de salidas heredadas requieren conciliación previa.
7. Confirmar permisos, alcances de almacenes y puntos de venta, clasificación de productos ordinarios, activos/documentos y mínimos. El catálogo del POS solo muestra productos efectivamente elegibles.
8. Activar el scheduler Laravel existente. `inventory:alerts` está programado cada hora sin superposición; usa una cuenta administrativa activa o `--actor=ID` explícito. Guarda avisos deduplicados en la bandeja existente, sin enviar correo/SMS.
9. Desplegar los clientes compatibles, habilitar escrituras y vigilar conflictos, tiempos de espera, alertas y reconciliación. Si se requiere volver atrás, conservar la migración e historia y usar código compatible; no ejecutar rollback destructivo.

## Validación y límites reales

Resultados y correspondencia de los 25 escenarios: [VALIDATION.md](VALIDATION.md). Las pruebas automatizadas acreditan comportamientos del código y flujos conectados. No se validaron dispositivos físicos, permisos reales de almacenamiento/voz/cámara, firmas del personal ni infraestructura de producción. Las compilaciones nativas verifican Android debug e iOS Simulator sin firma; no equivalen a un binario de distribución aprobado.

La persistencia web de una operación ambigua vive en el formulario de la pestaña y advierte antes de abandonarla. En Flutter sobrevive al reinicio en almacenamiento cifrado. Después de cerrar por fuerza una pestaña o perder su estado, se debe consultar el Kardex antes de registrar otra entrada; no se promete recuperación persistente web entre reinicios.

Los totales mezclan las unidades propias de cada artículo para indicadores de cantidad; no convierten cajas a piezas ni constituyen una medida física homogénea. Los requerimientos genéricos exigen selección compatible antes de recomendar un SKU. Los artículos identificados/documentales se incorporan mediante su captura especializada; el conteo rápido no crea identidades de activos.
