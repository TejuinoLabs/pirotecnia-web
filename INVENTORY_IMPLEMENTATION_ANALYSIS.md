# Inventario y logística: análisis de implementación

Fuente funcional: `PIROTECNIA_INVENTARIO_PANEL_API.md`. Alcance inicial: fases 1–7. Por solicitud posterior del usuario se incorporaron ventas directas y CRUD de compras; los puestos temporales siguen pendientes. Las instrucciones dirigidas a Codex dentro del documento se consideran orientación técnica del entregable.

## Arquitectura actual

Laravel 12, PHP 8.5, Passport, Livewire 4 y Blade/Tailwind. Conviven controllers en `Http`, `Presentation`, servicios y repositorios de `Core`, y una capa `Application/Domain/Infraestructure`. El panel de eventos utiliza `Livewire/Panel/Events/EventForm`. Las rutas actuales de API usan nombres singulares para escrituras y Passport (`auth:api`); se conservarán.

## Modelos, tablas y relaciones

- `Product/products`: `product_role_id`, nombre, descripción, unidad, duración, tiros, calibre y forma. Los roles diferencian productos, materiales y productos de paquete. No existen categorías operativas, atributos flexibles, colores, efectos ni SKU a nivel de producto.
- `Package/packages`: precio, duración, experiencia, vigencia y estado. Sus materiales/productos usan `productables`; equipo usa `equipment_package`.
- Productos genéricos: relación polimórfica de Product a Product mediante `productables`; no corresponde todavía a restricciones abstractas.
- `Event/events`: fecha comercial y operativa, cliente, tipo, anticipos y precio. `event_package` conserva cantidades/precios; `productables` conserva productos/precios y checks de almacén/técnico; `equipment_event` conserva equipo y checks; `employee_event` asigna empleados.
- `Inventory/inventories`: nombre y ubicación; cantidades/precios se almacenan en `productables`. La operación habitual utiliza el registro 1. `inventory_product` existe pero referencia presentaciones y mínimos/máximos, no cantidades físicas.
- `Purchase/purchases`: usuario, fecha, proveedor textual, estado (`draft/confirmed`), referencia, pago y opciones fiscales. Productos en `productables`, equipos en `equipment_purchase`. No hay catálogo de proveedores.
- `purchase_items` y `event_items` existen con `product_presentation_id` obligatorio y columna `quantiy`. No son los pivotes utilizados por los servicios actuales.
- `Equipment/equipments` está separado de Product. `User/users` usa `role_id`, además de `user_role`; los roles iniciales son root/admin/user. Empleados enlazan usuarios.

## Comportamiento y código reutilizable

La captura de eventos conserva fotografías comerciales y no descuenta existencias al guardar, pero puede bloquear por falta de stock; tiene una opción para continuar. `Inventory::updateQuantityProducts` y `UpdateInventory` son un mecanismo antiguo de salida sin Kardex que debe quedar separado del flujo nuevo. `PurchaseService::create` aumenta inventario cuando se confirma, sin recepción ni movimiento. Reutilizables: modelos, autenticación, plantilla del panel, paquetes/eventos existentes y relaciones comerciales.

## Riesgos y transformación de datos

1. No convertir automáticamente compras confirmadas en entradas: duplicaría existencias ya capturadas.
2. No inferir proveedores, colores, categorías ni cantidades físicas de equipo a partir de nombres.
3. La adopción del Kardex debe importar saldos existentes como ajustes de apertura, con actor y causa; no recalcular toda la historia inexistente.
4. Los pivotes legacy y balances nuevos no deben servir simultáneamente como fuentes independientes. La activación se hace explícitamente por ubicación, importando saldos y sincronizando el adaptador legacy.
5. Compras/items tienen esquemas incompatibles con la propuesta. Se agregan líneas operativas en una tabla separada, conservando presentaciones y `quantiy` originales.
6. Fotografías de eventos antiguos requieren importación explícita; no se deben reconstruir automáticamente después de cambiar un paquete.
7. Históricos de inventario y auditoría deben impedir borrados; operaciones críticas requieren transacción, bloqueos y permisos.

## Migraciones incrementales

1. Catálogos de categorías, atributos, colores, efectos, ubicaciones; campos adicionales de productos y estado logístico del evento.
2. Kardex, balances, auditoría, permisos y claves de idempotencia; conservar todas las tablas anteriores.
3. Campos de compras, líneas operativas, recepciones y sus líneas; adaptador para compras antiguas.
4. Perfiles, requerimientos/restricciones, snapshots, reservas, reglas, overrides y alertas.
5. Asignaciones, sustituciones, preparación, picking y sus líneas.
6. Salidas/checklists, recepción técnica y devoluciones/conciliación.

## Plan de implementación y validación

Fase 1: servicio transaccional de movimientos y recepción parcial, ajustes, importación de apertura y Kardex.
Fase 2: requerimientos específicos/abstractos/perfiles con restricciones y snapshot al evento; adaptador de productos anteriores.
Fase 3: cobertura y demanda futura; creación del evento sin salida física.
Fase 4: matching por atributos/valor, reglas almacenadas, scoring y protección con permiso/motivo.
Fase 5: preparación, asignación dividida entre SKU, reemplazos auditados y picking.
Fase 6: confirmar salida una sola vez, mover existencias y publicar exactamente las líneas despachadas.
Fase 7: recepción técnica con idempotencia, incidencias y conciliación de retornos/consumo/daños/pérdidas.

Pruebas con SQLite en memoria, sin migrar la base de trabajo: entradas parciales, stock insuficiente/rollback, snapshots inmutables, compatibilidad dinámica, protección, reservas, dispatch único, recepción idempotente y devoluciones reconciliadas. Verificar regresión del panel existente. La ampliación de ventas directas incorpora pruebas de salida, edición transaccional, cancelación y permisos. Los puestos temporales/caja siguen fuera del alcance.
