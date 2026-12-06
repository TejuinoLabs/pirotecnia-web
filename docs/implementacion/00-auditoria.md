# Auditoría inicial — 2026-12-06

> Avance posterior de M01: las brechas de borrador/presentador, matriz de precios y permisos ordinarios de vendedor descritas en esta auditoría histórica se atendieron en código; ver [estado vigente M01](M01-pos/README.md). Las instantáneas de datos y pruebas del levantamiento se conservan sin reinterpretarlas. El código nuevo requiere las migraciones documentadas y no implica despliegue ni cierre de las modalidades mixtas.


Estado: **COMPLETADO como auditoría inicial (AUD-01 a AUD-05)**, actualizado 2026-12-06. La primera ejecución auditó el camino del incremento POS; esta ampliación cierra AUD-02 y AUD-03 para los once módulos. Los módulos siguen PARCIALES o PENDIENTES y no se certifica operación física ni cumplimiento regulatorio.

- [AUD-02: dominio, relaciones y datos reales anonimizados](AUD-02-dominio-y-datos.md).
- [AUD-03: matriz funcional de los once módulos, permisos, pruebas y brechas](AUD-03-funcionalidades.md).
- [Evidencia de datos](evidencia/AUD-02-datos-locales.json), [rutas registradas](evidencia/AUD-03-rutas.json) y [resultados de pruebas](evidencia/AUD-03-pruebas.json).

## Repositorios, versiones y entradas (AUD-01)

- Web: este repositorio, Laravel instalado 12.53.0, PHP CLI 8.5.10, Livewire 4, PHPUnit 13. `npm run build` usa Vite instalado 5.4.21; `package.json` solicita 7.3.1. No se actualizó ninguna dependencia.
- App: `../pirotecnia_san_rafael_app`, Flutter (pubspec mínimo 3.44 / Dart 3.12), Provider/ChangeNotifier, Dio, Stacked y CaptureStore. Árbol Git limpio al iniciar. Se inspeccionaron POS, inventario, cuentas comerciales, captura, eventos/materiales y autorización; en el cierre AUD-03 se ejecutó toda la suite Flutter: 209 pruebas aprobadas, sin modificar el código móvil.
- Web: `/cashier`, `resources/views/panel/cashier/index.blade.php`, `cashier-pos.js`, `CashierController`, `CashierService`. Rutas comunes en `routes/cashier.php`, bajo sesión `/inventory/operations/cashier` y API autenticada `/api/cashier`.
- No se encontró `AGENTS.md` en las rutas ancestras ni en los árboles inspeccionados. Se aplicó la skill Laravel Expert.
- Al inicio ya existían sin seguimiento `PosDraftService.php`, `PosQuickCaptureService.php`, la migración `2026_12_12_000001_create_pos_drafts.php`, el plan, `.claude/` y `CLAUDE.md`. Se conservaron; los servicios de borrador referencian `PosDraftPresenter`, ausente, y no están conectados a rutas. No se ejecutó esa migración en el primer incremento; en el cierre de esta auditoría aparece aplicada entre capturas, sin que esta tarea la haya ejecutado.

## Dominio y datos (AUD-02, COMPLETADO)

| Área | Evidencia y situación |
| --- | --- |
| Catálogo | `Product`, `products`, `product_roles`, `product_presentations`, `product_csv_variants`; catálogo principal mediante `catalog_parent_id`, inventario por ID de presentación física. `ProductCatalogService` / `ProductPresentationCatalog`. |
| Búsqueda | `ProductSearch`, alias `inventory_product_aliases`, familias `product_families` / `product_family_product`, categorías y códigos de presentación. |
| Tipos/clientes | `ClientType`, `Clients`, `client_types`, `clients`. Consulta local solo lectura de IDs/nombres: **1 Mayorista, 2 Mayorista Crédito, 3 Medio Mayorista, 4 Público, 5 Organizador**. El seeder contiene cuatro y no representa el estado actual. El propietario aclaró durante esta ejecución que los nombres anteriores eran ejemplos: **la base de datos es la fuente de verdad**. RN-001 corregida; no se requieren correspondencias ni renombramientos. |
| Precios | Precio base y tarifas legadas `unit/package/wholesale_package/distributor`, precios de `product_presentations`; no equivalen a una matriz integrada por tipo de cliente. Existen `price_lists` / tablas históricas; no se creó un catálogo alterno. |
| Inventario | `inventory_balances`, `inventory_movements`, `pos_open_stock`, reservas `requirement_allocations`, `sale_stock_reconciliations`. La política actual descuenta solo stock libre y registra discrepancias separadas; no genera entradas ficticias. DP-26/28 siguen pendientes. |
| Venta/cobro | `sales`, `operational_sale_items`, `cashier_receipts`, `sale_cancellation_requests`, `inventory_idempotency_keys`, `inventory_audits`. `CashierService` → `SaleService`; dinero calculado con `Fixed`. POS cobra efectivo; no implementa mezcla comercial ni transferencia. |
| Consignaciones/eventos | Servicios comerciales existentes y `commercial_ledger`, custodia comercial, eventos/requerimientos/reservas. Ver `docs/COMMERCIAL_ACCOUNTS.md` y `docs/inventory/`. No se extrapoló su política a ventas mixtas del POS. |
| Autorización | `InventoryAccess`, `AuthorizationService`, `AuthorizationSeeder`, permisos/denegaciones y `authorization_scopes` por ubicación; no se agregaron roles ni se otorgaron permisos. |

Se verificaron el esquema local y muestras reales anonimizadas de todas las áreas pobladas. Las áreas sin actividad se identifican explícitamente: clientes, listas de precio, ventas/cobros, movimientos/saldos y operaciones comerciales están vacíos; no se inventaron muestras. La evidencia técnica cubre columnas, índices, FK, registros por tabla y referencias anónimas. No se publican datos personales, importes ni cantidades físicas exactas. Los tipos reales provienen de la base de datos; el modelo es `Clients` (plural), sin vínculo persistente a tipo. Ver el documento completo AUD-02.

## Funcionalidad observada (AUD-03, COMPLETADO)

- Existían búsqueda, selección de presentación/tarifa, carrito en memoria, precio faltante, modificación autorizada, conciliación, efectivo/cambio, idempotencia, PDF y cancelación revisada. La existencia de servicios/pantallas no certifica el cumplimiento de todas las RN.
- Faltaba crear producto/presentación desde el POS. Se implementó el incremento [POS-04-WEB](M01-pos/tareas/POS-04-alta-rapida.md), reutilizando catálogo e inventario existentes.
- Carrito web no sobrevive recarga/cierre: POS-03 pendiente en esa parte. App tiene recuperación cifrada de cobros ambiguos; no se certifica persistencia de todo el carrito.
- Se confirmó que precios por tipo, crédito/consignación mixta, abonos y descuentos no están integrados en POS; sus estados y decisiones DP quedan registrados en AUD-03. No se implementaron caja/corte ni reventa de distribuidores. El código comercial legado más amplio se señala como diferencia de alcance, sin borrarlo.
- Los once módulos se rastrearon desde interfaz/API a permisos/persistencia y pruebas. Familias/alias administrativos fallaron inicialmente y recuperaron lectura al actualizarse el esquema durante la auditoría; etiquetas PDF, NFC e IA de propuestas de eventos están ausentes. Hardware, Safari/iPad real, ticket térmico y accesibilidad integral pendientes. Navegador de escritorio con viewport emulado no sustituye esos dispositivos.

## CSV y reparación reversible (AUD-04)

La causa y reparación ya están implementadas: `ProductCsvService` conserva REF por identidad física; `ProductCatalogGrouping` y reparación agrupan por Handle, preservando IDs y referencias históricas. Leer `docs/product-catalog/AUDIT.md`, `REPAIR.md`, `VALIDATION.md`, `docs/PRODUCT_CSV.md` y `tests/Feature/Products/ProductCatalogRepairTest.php`.

La evidencia previa documenta aplicación local autorizada; no se volvió a ejecutar ni a borrar duplicados. El mecanismo contempla dry-run, respaldo, comprobación de huellas, mapeo y reversión de metadatos. No sumar stock ni deducir equivalencias de nombres. Revalidar el plan y los respaldos antes de cualquier nueva reparación real.

## Línea base y riesgos (AUD-05)

- Antes del cambio: `php artisan test --compact --filter='Cashier|ProductSearch|ProductPresentation'`: **39 pruebas, 345 aserciones**, aprobadas.
- Nuevas regresiones `PosCatalogCaptureTest`: **6 pruebas, 52 aserciones**, aprobadas. Venta sintética con falta de stock, efectivo/cambio, reintento sin doble producto/cobro; autorización, identidad, SKU, coincidencias, presentación y ubicación revocada.
- Pruebas Node del formulario: **6 aprobadas**; viewport: **6 aprobadas**. Build aprobado, sin cambiar dependencias.
- Primer intento de suite global agotó 128 MB en el parser de PDF. La repetición con `php -d memory_limit=512M vendor/bin/phpunit --colors=never` aprobó **400 pruebas / 3963 aserciones**, 44.57 s, 161.50 MB; sin modificar configuración de aplicación.
- Los controles documentales vigentes se conservan: el alta nueva deja `requires_document_review=true`; no determina cumplimiento legal. Requisitos concretos aplicables deben validarse con el responsable.
- El permiso `products.manage` sigue siendo necesario para altas y cambios permanentes. Alta por vendedor sin ese permiso y permiso dedicado de precio temporal siguen pendientes, sin otorgamientos automáticos.
- El alta es permanente y el carrito aún es memoria: recargar durante un alta ambigua puede perder su solicitud local; SKU único evita crear otra referencia idéntica. Recuperación durable del borrador es el siguiente incremento P0.

## Cierre AUD-02 / AUD-03 — evidencia actualizada

La auditoría identificó las brechas AUD-F01–10. Inicialmente había dos migraciones locales pendientes y fallos de familias (42S02) y términos/alias (42S22). En la captura final ambas aparecen aplicadas y sus lecturas funcionan; esta auditoría no ejecutó esas migraciones ni identifica al actor del cambio. Permanece el fallo de resolución de borradores sin PosDraftPresenter. El contexto POS sí responde. Las 262 FK comprobadas no tienen huérfanos; esa comprobación no incluye relaciones sin FK ni certifica saldos/stock físico.

Esta ejecución aprobó 400 pruebas PHP / 3963 aserciones con 512 MB, 209 pruebas Flutter y 18 Node. No modificó código funcional, no aplicó migraciones ni escribió operaciones en MySQL. Los documentos detallados explican muestras, vacíos, pruebas, capacidades acotadas completas y pendientes por módulo; el plan refleja esos estados sin marcar implementadas funciones ausentes.
