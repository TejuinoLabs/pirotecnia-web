# Consolidación del catálogo importado

Estado local: **reparación aplicada el 4 de diciembre de 2026 con autorización explícita del propietario**. Ambas migraciones ya estaban aplicadas cuando se ejecutó. También autorizó marcar las 203 referencias como revisadas. La verificación final confirma 99 tarjetas del catálogo importado, 203 presentaciones sin bloqueos y una reimportación válida, con cero altas y 203 actualizaciones propuestas. Producción requiere su propia autorización y procedimiento.

## Resultado esperado y arquitectura

El archivo original tiene 203 REF y 99 Handle. La reparación reutiliza 99 registros como principales y archiva 104 entradas comerciales mediante `catalog_parent_id` y `catalog_archived_at`. Los 120 productos ajenos a esa importación no se agrupan por similitud de nombres. El catálogo principal local pasó de 323 a 219 entradas (99 importadas y 120 restantes).

`product_presentations`, ya existente, contiene una presentación por REF, con precio y costo propios. `inventory_product_id` mantiene la identidad física original para el motor de inventario. Por ello `products` conserva sus 323 filas: contar esa tabla no equivale a contar productos comerciales. No se borran IDs, no se desactiva mercancía operativa y no se reescriben ventas, reservas, compras ni obligaciones comerciales. Los mapeos permanentes permiten relacionar cada ID anterior con su principal y presentación.

El POS web y Flutter consultan una tarjeta por principal y mandan el ID físico y el ID de presentación seleccionada. Precio y disponibilidad pertenecen a esa REF. La búsqueda admite nombre, REF/SKU y código de barras. Las tarifas adicionales Unidad/Paquete/Mayoreo/Distribuidor siguen disponibles cuando están configuradas. Los precios vacíos o cero permiten solicitar precio para esa venta, conservando el catálogo. Cantidad y accesibilidad opcional se mantienen.

Administración web: Inventario → Productos → Administrar presentaciones. Flutter: Productos → menú del producto → Presentaciones. Se pueden crear, editar, activar/desactivar y consultar historial sin registrar otro producto principal. Las altas nuevas conservan la revisión documental predeterminada. La clasificación debe autorizarla el permiso correspondiente.

## Diagnóstico local del 4 de diciembre de 2026

- CSV SHA-256: `244b28fa769e21506b58c106bff43de7a29ec9e8514fff20cd9910c4e25192e9`.
- 203 referencias exactas localizadas; 99 grupos pendientes; 104 entradas comerciales por archivar; sin conflictos detectados.
- Los productos importados no tenían balances, movimientos, ventas, reservas ni relaciones comerciales en la consulta inicial. El reporte completo incluye cada ID, destino, precio, costo, código de barras, saldos por ubicación y conteo de relaciones.
- Reporte privado: `/tmp/product-import-repair-dry-run.json`. No incorporarlo a Git ni publicarlo. Los archivos de `/tmp` son temporales: guardar una copia privada duradera antes de aplicar.
- El diagnóstico no escribe registros. Su hash incorpora el archivo, los productos, metadatos, presentaciones y huellas del historial operativo/financiero. Una venta, reserva, edición o ajuste posterior obliga a generar otro plan y respaldo.

## Preparación y respaldo

1. Revisar `AUDIT.md`, reporte completo, conflictos y saldos por REF/ubicación. Cuando varias REF tengan existencias, confirmar administrativamente si son independientes o representan la misma mercancía. La herramienta siempre conserva cada saldo por separado; nunca suma ni convierte c/12, c/25, millares o bolsas.
2. Ensayar en una copia privada del mismo motor y versión de producción. Las pruebas automatizadas usan SQLite aislado y una importación histórica incorrecta con operaciones previas; no sustituyen ese ensayo MySQL.
3. Antes de migrar, obtener además un respaldo nativo del proveedor/MySQL con esquema, datos, rutinas y archivos de medios. Verificar su restauración en una instancia separada y conservar de forma segura la configuración necesaria. El comando incluido a continuación es una instantánea lógica JSON comprimida de todas las filas y columnas, **no un volcado SQL ni un restaurador completo del servidor**. Su manifiesto HMAC depende de la clave de esta instalación.
4. Aplicar exclusivamente las migraciones pendientes después de la autorización. Las migraciones necesarias son `2026_12_04_000004_add_product_presentations.php` y `2026_12_04_000005_consolidate_catalog_presentations.php`; ambas ya estaban aplicadas en la base local al ejecutar la reparación autorizada. Comprobar `migrate:status` en cada entorno antes. La segunda amplía tablas existentes y crea los diarios/mapeos. Rechaza REF heredadas duplicadas antes de empezar DDL. MySQL no revierte automáticamente DDL: conservar respaldo y ventana de mantenimiento.

Comandos desde la raíz Laravel, usando PHP 8.5 (en este equipo, `'/Users/sergiolopez/Library/Application Support/Herd/bin/php85'` en lugar de `php`):

```bash
# Lectura; disponible antes de migrar.
php artisan inventory:repair-import --file='/Users/sergiolopez/Downloads/export_items-3.csv' --dry-run --report=/ruta/privada/antes.json
php artisan inventory:catalog-backup --file='/Users/sergiolopez/Downloads/export_items-3.csv' --output=/ruta/privada/antes-migracion.json.gz
php artisan inventory:catalog-backup --verify=/ruta/privada/antes-migracion.json.gz.manifest.json

# Solo después de autorización explícita y respaldo nativo restaurado en pruebas.
php artisan migrate --path=database/migrations/2026_12_04_000004_add_product_presentations.php --force
php artisan migrate --path=database/migrations/2026_12_04_000005_consolidate_catalog_presentations.php --force

# El esquema cambió: generar de nuevo plan y respaldo; no reutilizar el hash anterior.
php artisan inventory:repair-import --file='/Users/sergiolopez/Downloads/export_items-3.csv' --dry-run --report=/ruta/privada/plan.json
php artisan inventory:catalog-backup --file='/Users/sergiolopez/Downloads/export_items-3.csv' --output=/ruta/privada/antes-reparacion.json.gz
php artisan inventory:catalog-backup --verify=/ruta/privada/antes-reparacion.json.gz.manifest.json
```

En producción sustituir la ruta del CSV por su copia verificada. Los destinos deben existir como directorios privados y los archivos de respaldo deben ser nuevos. La herramienta crea archivos con modo 0600. No poner respaldo ni manifiesto en `public/`.

## Aplicación autorizada

Revisar el nuevo `expected_hash` y usar el ID real de un administrador con `products.manage` y `system.setup`. Los siguientes valores en mayúsculas son parámetros deliberados, no credenciales ni valores inventados:

```bash
php artisan inventory:repair-import --file='/Users/sergiolopez/Downloads/export_items-3.csv' --apply --actor=ID_ADMIN --expected-hash=HASH_DEL_PLAN --backup-manifest=/ruta/privada/antes-reparacion.json.gz.manifest.json --reason='Consolidación revisada y autorizada' --report=/ruta/privada/resultado.json
php artisan inventory:repair-import --file='/Users/sergiolopez/Downloads/export_items-3.csv' --dry-run --report=/ruta/privada/despues.json
```

Sin `--apply` el comando solo diagnostica. Aplicar requiere motivo, actor, hash y respaldo firmado coincidente. Obtiene el bloqueo global del motor y bloquea identidades en orden antes de leer el plan; una transacción protege los metadatos. Un error revierte la transacción. El resultado registra el UUID, mapeo, archivo y huellas anterior/posterior. `operations_unchanged=true` exige igualdad de las huellas operativas. La repetición devuelve el resultado previo o un estado ya consolidado sin recrear filas. Un conflicto o un hash desactualizado detiene el proceso: revisar, no forzar.

Validar 99 principales importados, 203 presentaciones, REF únicas, cero grupos pendientes, cero conflictos y los 120 productos externos intactos. Comparar todas las huellas de `state.operations`, balances por ubicación/unidad, importes de ventas, reservas y saldos comerciales. Comprobar POS web y Flutter con al menos dos REF del mismo producto, búsqueda por código, cobro, eventos y entregas. Archivar plan, respaldo, manifiesto y resultado privados juntos.

## Recuperación

Si falla dentro de la transacción, no hay una consolidación parcial. Corregir la causa y volver a diagnosticar; no borrar el diario ni recrear el catálogo.

La reversión normal restaura exclusivamente los vínculos comerciales anteriores, conservando IDs y operaciones. Solo es automática si no hubo cambios desde el resultado aplicado:

```bash
php artisan inventory:revert-import-repair UUID_DEL_RESULTADO --file='/Users/sergiolopez/Downloads/export_items-3.csv' --apply --actor=ID_ADMIN --expected-hash=AFTER_HASH_DEL_RESULTADO --reason='Reversión revisada y autorizada'
```

Las presentaciones creadas y mapeos quedan como registros inactivos de trazabilidad; no se eliminan físicamente. El catálogo original vuelve a estar disponible y puede repararse nuevamente conservando los IDs. No ejecutar `migrate:rollback` para quitar estos campos: la migración impide perder las referencias.

Si hubo operaciones posteriores o falló el esquema, detener escrituras y revisar manualmente. Restaurar el respaldo nativo en una instancia separada, validar saldos y operaciones posteriores y preparar la recuperación con el administrador de base de datos. No sobrescribir la base activa con una copia antigua ni usar `migrate:fresh`, truncados o restricciones desactivadas. La instantánea JSON verifica integridad y permite comparación/recuperación selectiva; no hay restauración destructiva automática de esa instantánea.

## Límites y decisiones

- Inventarios de REF distintas permanecen independientes. No hay editor de equivalencias compartidas entre REF en esta entrega. El control autorizado de paquetes abiertos dentro de una referencia usa el servicio existente; no se infieren equivalencias del texto importado.
- El esquema heredado de listas de precios y sus referencias se conserva sin reinterpretar sus importes. No se migran ni recalculan precios históricos.
- Una REF renombrada desde administración conserva su mapeo histórico; reimportar la REF vieja se bloquea para revisión, evitando recrearla como producto nuevo.
- La instantánea lógica carga la base en memoria; en instalaciones grandes se necesita respaldo nativo y capacidad suficiente. Los medios se respaldan aparte.
- La reparación y revisión autorizadas se aplicaron únicamente a la base local. No se ha aplicado a producción ni se ha probado una restauración nativa MySQL. Esas acciones requieren su propio procedimiento y autorización.
- La revisión documental posterior es un cambio legítimo del catálogo. Por ello el hash actual ya no coincide con el `after_hash` de la consolidación y la reversión automática de ese diario se detendría para revisión manual; no forzar ni borrar el control de cambios.


## Evidencia de la aplicación local autorizada

Diario de reparación: `c7236954-8fc0-4884-8e0c-dac07179a5f1`. Los 203 registros se marcaron como revisados mediante el servicio de catálogo existente, con permiso de clasificación, transacción y auditoría individual; no se desactivó la regla general para productos futuros.

Respaldos antes de consolidar y antes de marcar la revisión, copia del esquema, CSV original, diagnóstico y resultados están en `storage/app/private/product-catalog-repairs/20261204-c7236954-8fc0-4884-8e0c-dac07179a5f1/`, excluido de Git. Los dos manifiestos se verificaron también en esa ubicación permanente. No exponer ese directorio públicamente.

La verificación de reimportación se hizo con `apply_stock=false` dentro de una transacción revertida; no dejó una importación pendiente, no confirmó el CSV ni sobrescribió precios o saldos. El archivo puede volver a cargarse normalmente desde la pantalla de productos.
