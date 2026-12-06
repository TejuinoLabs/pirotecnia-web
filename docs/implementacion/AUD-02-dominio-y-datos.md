# AUD-02 — Dominio, esquema y datos reales

> Auditoría histórica. El esquema posterior de precios, borradores y temporadas se documenta en [M01](M01-pos/README.md) y [M05](M05-comercial/README.md). Sus migraciones se aplicaron en MySQL local con respaldo cifrado verificado; las instantáneas del levantamiento se conservan intactas.


Estado: **COMPLETADO como auditoría**, 2026-12-06. Esto identifica el sistema actual y sus brechas; no certifica que los requisitos del MVP estén implementados.

## Alcance, método y evidencia

Se inspeccionaron los modelos, servicios, migraciones y una instantánea lógica de la base MySQL local configurada por el proyecto. El colector abre una transacción **READ ONLY**, usa consultas de esquema/SELECT y termina con rollback. No ejecuta migraciones, importaciones, ventas, interpretación IA ni ajustes.

- [Colector reproducible](evidencia/auditar-datos.php): desde la raíz, `php docs/implementacion/evidencia/auditar-datos.php > /tmp/AUD-02-datos-locales.json`.
- [Instantánea anonimizada](evidencia/AUD-02-datos-locales.json): inventario final de 140 tablas del esquema del proyecto; columnas, índices, nulabilidad y claves foráneas de 111 tablas pertinentes; tres muestras como máximo por tabla poblada; migraciones pendientes y sondeos de lectura. El [registro de observaciones](evidencia/AUD-02-observaciones.json) conserva el resumen inicial: durante la auditoría se actualizaron las migraciones desde otra ejecución no atribuida por esta tarea; también se amplió el colector a pivotes históricos. La instantánea final es la fuente vigente.
- El esquema se limita explícitamente a la base configurada. `Schema::getTables()` sin esquema puede listar otras bases en esta versión; el colector usa `getTables($db->getDatabaseName())`.
- Las referencias usan tokens `tabla:anon-N` compartidos solo dentro del informe. Se seleccionan exclusivamente identificadores relacionales, estados/flags y números transformados a `null/zero/positive/negative`. No se exportan nombres personales, contactos, fechas de eventos, SKU/códigos, documentos, textos, JSON comercial, precios, importes ni cantidades físicas exactas.
- Los conteos publicados son **filas administrativas**, no existencias o valores monetarios. Las únicas identidades explícitas son los catálogos no personales de tipos de cliente y roles.

## Catálogos reales y autorización

`client_types` contiene estos registros, fuente de verdad confirmada por el propietario:

| ID real | Nombre actual |
| --- | --- |
| 1 | Mayorista |
| 2 | Mayorista Crédito |
| 3 | Medio Mayorista |
| 4 | Público |
| 5 | Organizador |

El seeder histórico contiene cuatro entradas y no representa toda la base actual. No ejecutar seeders ni inventar correspondencias con los ejemplos originales de RN-001. Los nombres y la cantidad de tipos deben consultarse dinámicamente.

`roles`: 1 `root`, 2 `admin`, 3 `user`; todos activos, `permissions_configured=false`. `role_permissions`, `inventory_permissions`, `user_permission_denials`, `user_role` y `authorization_scopes` están vacíos en esta instantánea. Esto **no equivale a ausencia de permisos**: `AuthorizationService::potential` usa `PermissionCatalog::defaults` para roles no configurados, incorpora concesiones y resta denegaciones; `effective` elimina permisos de usuarios inactivos. Hay diez usuarios y ocho empleados, sin publicar sus identidades. Los perfiles conceptuales como cashier/warehouse_manager existen en código y pruebas, pero no son filas instaladas en este catálogo local.

## Mapa de modelos, tablas y relaciones

La persistencia operativa usa tanto Eloquent como Query Builder; no todas las tablas tienen modelo PHP propio.

| Dominio | Modelos/clases reales | Tablas y relaciones verificadas | Migraciones principales |
| --- | --- | --- | --- |
| Productos | `Product`, `ProductRole`, `ProductPresentation`; `ProductCatalogService`, `ProductPresentationCatalog` | `products.product_role_id → product_roles`; categoría opcional; `catalog_parent_id` agrupa raíces/variantes. `product_presentations.product_id → products` es raíz comercial y `inventory_product_id → products` identidad de inventario. ProductPresentation declara ambos belongsTo. | `2024_07_02_000009_create_products_table`, `2025_12_26_195810_create_product_presentations_table`, `2026_10_07_000000_create_operational_inventory`, `2026_12_04_000004_add_product_presentations`, `2026_12_04_000005_consolidate_catalog_presentations` |
| Importación/códigos | `ProductCsvService`, `ProductCatalogGrouping`, `ProductImportRepair` | `product_csv_variants` conserva REF/Handle y relación con presentación; `product_catalog_mappings` conserva identidad histórica; no se eliminan productos usados por inventario/eventos. | `2026_12_04_000001_create_product_csv_imports`, consolidación anterior |
| Familias/alias | `ProductSearch`, `ProductSearchCatalog`; sin modelos específicos | `inventory_product_aliases.product_id → products` ya existe. `product_families`, `product_family_product`, `product_search_misses` y ampliación alias/QR faltaban en la primera lectura; en la captura final ya existen y su migración está aplicada, sin filas de familias/alias. | `2026_12_03_000001_create_intelligent_inventory`; `2026_12_05_000001_extend_product_search_catalog` (aplicada al cierre) |
| Precios | `ClientType`, `ProductPresentationService`, `Fixed` | `client_types.price_list_id`; `price_lists`, `price_list_items.product_presentetion_id` (nombre histórico con errata, sin corregir), `product_presentations.price`, `products.sale_price` y tarifas legadas. El POS no consulta client_type_id ni listas para calcular precio. | `2024_07_02_0000010_create_client_types_table`, `2025_12_26_195827/195828/195853_*`, presentaciones 2026 |
| Clientes | Modelo **`Clients`** (plural), `ClientType`, `User`, `Sale` | `clients` es tabla independiente sin client_type_id y sin relación Eloquent al tipo. `ClientType::sales` es hasMany de ventas, no de clientes. `sales` tiene client_type_id y campos de instantánea; `SaleService::validate` valida client_id contra **users**, no contra clients. No existe pertenencia persistente cliente→tipo implementada conforme RN-003. | `2024_07_23_062914_create_clients_table`, `2024_07_15_054438_create_sales_table`, `2026_10_10_120000_create_operational_sales` |
| Inventario | Servicios `InventoryMovementService`, `InventoryStockService`, `InventoryAvailabilityService`, `InventoryTransferService`; modelo legado `Inventory` | `inventory_balances` por producto/ubicación; `inventory_movements` con origen/destino/actor/fuente; `inventory_locations`; `inventory_reservations` por evento/requerimiento y `requirement_allocations` por producto físico. `pos_open_stock` separa unidades sueltas. | inventario operativo 2026-10-07, áreas 2026-10-10, supply 2026-12-03, presentaciones 2026-12-04 |
| Ventas/cobros | `Sale`, `SaleService`, `CashierService`, `CashierReceiptPdf`, `IdempotencyService` | `sales → operational_sale_items → products/presentations`; `cashier_receipts.sale_id` conserva instantánea y dinero recibido/cambio. `sale_stock_reconciliations` vincula faltante con partida; `sale_cancellation_requests` revisión independiente. `paymentable` es pivote histórico, no registro de cobros implementado para el POS. | ventas operativas; `2026_12_03_000005_create_cashier_receipts`, `2026_12_04_000003_create_sale_stock_reconciliations` |
| Consignación/cuentas | `AccountService`, `OperationService`, `StatementService`, `CommercialAccess`; Query Builder | `commercial_accounts` vincula principal/ubicación y opcional client_id; `commercial_members` autoriza usuarios; `commercial_operations → commercial_lines`, `commercial_ledger`, `commercial_applications`, `commercial_cuts`. Custodia y cobros propios separados del stock de almacén. | `2026_12_03_000002_create_commercial_accounts` |
| Eventos/personal | `Event`, `EventType`, `Employee`, `Package`, `PackageRequirement`; servicios Inventory/Mobile | Event belongsTo Package y EventType; empleados/paquetes/equipos por pivotes `employee_event`, `event_package`, `equipment_event`; productos por `productables`. Operación: `event_requirements → requirement_constraints/requirement_allocations`, preparación/picking/despacho/devolución y protocolos móviles. Employee belongsTo User y ExperienceLevel. | eventos/pivotes 2024; `2025_12_27_190704_create_event_items_table`; inventario/móvil 2026-10-07/10/18 |
| Herramientas/activos | `Equipment`, `AdminEquipmentService`, `EventInventoryAssetService`, `CaptureService` | `equipments` legado; `products.legacy_equipment_id` adapta al catálogo; `inventory_assets` por producto/ubicación/responsable, serial/código/condición; `inventory_capture_custodies/incidents` controlan entregas y daños. Sin tabla/lector de etiquetas NFC. | equipos 2024; inventario operativo/inteligente 2026 |
| Usuarios/roles | `User`, `Role`, `AuthorizationService`, `InventoryAccess` | User belongsTo Role, belongsToMany roles mediante user_role, hasOne Employee. Permisos, denegaciones y ámbitos en `role_permissions`, `inventory_permissions`, `user_permission_denials`, `authorization_scopes`; auditoría `inventory_audits`. | usuarios/roles 2024, `2025_11_21_115638_create_user_role_table`, `2026_12_03_000003_extend_existing_authorization` |

Las columnas/FK/índices exactos están en el JSON; la tabla anterior describe las relaciones de dominio aunque algunas sean validaciones de servicio y no constraints SQL. No se atribuyen modelos inexistentes al sistema.

## Datos representativos observados

| Área | Observación local y muestra anonimizada |
| --- | --- |
| Catálogo | 323 filas products, 203 product_presentations, 203 variantes CSV y 203 mapeos. Las muestras de presentación `anon-1` y `anon-2` comparten raíz `products:anon-3`, pero sus identidades físicas son `products:anon-3` y `products:anon-4`. Precio positivo, inventario `independent`, equivalencia sin verificar. Los primeros productos no importados muestreados tienen precio null: el catálogo no está uniformemente completo. |
| Familias/alias | Cero filas de alias, familias y su pivote; las tablas existen al cierre tras aplicarse su migración durante el intervalo de auditoría. No hay muestras reales de familia que se puedan mostrar ni validar como utilizadas. El comportamiento se verifica con fixtures de pruebas, no se inventa actividad local. |
| Precios/clientes | Cinco tipos reales. `price_lists`, `price_list_items` y `clients` vacíos. No hay matriz poblada ni clientes representativos locales. La estructura evidencia las relaciones faltantes; pruebas sintéticas cubren contratos existentes. |
| Inventario | Ubicaciones activas de tipo commercial y warehouse. Tablas de saldos, movimientos, unidades abiertas y transferencias vacías. Existen requerimientos/reservas/alertas administrativas de eventos; no prueban disponibilidad física, que no se infiere de ellas. |
| Ventas/cobros | sales, operational_sale_items, cashier_receipts, cancelaciones y conciliaciones de venta vacíos. No se puede certificar una venta real previa. La venta/cobro y faltantes se verificaron en SQLite aislado mediante 400 pruebas backend, incluidas regresiones POS. |
| Consignación | Una cuenta tipo stand/modo consignment y un miembro activo autorizado para reportar/recibir; sus referencias anónimas enlazan con users e inventory_locations. Cero operaciones/líneas/libro/aplicaciones/cortes: configuración existente, sin entrega o abono real verificable. |
| Eventos | Existen eventos, relaciones con empleados/paquetes, requerimientos y protocolos/pasos móviles. Las muestras iniciales están pending, logística pending e inventory_automation=false; no hay despachos/devoluciones operativos poblados. No se publican fechas, nombres ni ubicaciones de eventos. |
| Activos/roles | Hay catálogo legado de equipos, pero inventory_assets está vacío: no existen activos individuales reales para validar NFC/custodia física. Usuarios/roles se representan solo por tokens y flags; roles reales descritos arriba. |

Que una tabla esté vacía es evidencia válida del estado del entorno, no una omisión del levantamiento ni una función completa. Las pruebas sintéticas no se presentan como datos productivos.

## Integridad, migraciones y sondeos

- **262 relaciones con FK declarada comprobadas; cero filas huérfanas detectadas**. No cubre relaciones sin constraint, semántica del negocio, saldos financieros ni la existencia física del producto. En tablas vacías el resultado es vacuo, no prueba de operación real.
- **Cierre: cero migraciones pendientes.** En la primera lectura faltaban `2026_12_05_000001_extend_product_search_catalog` y `2026_12_12_000001_create_pos_drafts`; al repetir ambas aparecieron aplicadas. Esta auditoría no las ejecutó ni identificó qué actor las aplicó. Las tablas de borradores están vacías y su servicio sigue sin conectar; aplicar DDL no completa esa funcionalidad.
- Sondeos finales reales y de solo lectura con un actor administrativo existente: **contexto POS, familias y términos responden**. Los errores iniciales 42S02/42S22 quedaron resueltos al actualizarse el esquema entre capturas. Resolver `PosDraftService` todavía falla por `PosDraftPresenter` ausente. Ver `read_only_probes` del JSON final y el registro de observaciones; no se publica identidad del actor.
- La base local contiene solo los tres roles históricos. El fallback de permisos explica el acceso administrativo sin filas role_permissions; no se crearon perfiles ni concesiones.

## Diagramas del sistema inspeccionado

```mermaid
flowchart TD
    A[Modelos y migraciones del repositorio] --> D[Comparar esquema instalado]
    B[MySQL local en READ ONLY] --> D
    D --> E[SELECT de columnas permitidas]
    E --> F[Anonimizar referencias y clasificar números]
    F --> G[JSON y mapa de dominio]
    G --> H[Registrar brechas sin modificar datos]
```

```mermaid
classDiagram
    ProductPresentation --> Product : product e inventoryProduct
    ClientType --> Sale : sales
    User --> Role : role y roles
    User --> Employee : employee
    Employee --> Event : events
    Event --> Package : package y packages
    Event --> EventType : typeEvent
    Product --> Event : productables
    ProductPresentationCatalog --> ProductCatalogService
    CashierService --> SaleService
    AuthorizationService --> PermissionCatalog
```

```mermaid
flowchart LR
    A[Auditor autorizado]
    subgraph Auditoria[Levantamiento de solo lectura]
        B([Identificar modelos y relaciones])
        C([Consultar catálogos reales])
        D([Inspeccionar muestras anonimizadas])
        E([Detectar esquema y datos faltantes])
    end
    A --> B
    A --> C
    A --> D
    A --> E
```

## Cierre

AUD-02 está completo: cada dominio requerido está identificado contra código, esquema y presencia/ausencia de datos reales. No hubo modificaciones en la base. Las brechas pasan a tareas de implementación, con prioridad y dependencias en [AUD-03](AUD-03-funcionalidades.md), sin mantener abierta una auditoría solo porque falten funcionalidades o actividad real.
