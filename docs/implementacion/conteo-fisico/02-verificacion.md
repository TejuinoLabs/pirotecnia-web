# Verificación y evidencias

## Resultados

- **Regresión completa de Inventario:** 190 pruebas ejecutadas, 189 satisfactorias y una falla preexistente en `InventorySupplyTest::test_web_inventory_needs_transfers_and_event_supply_render_with_original_shell`. Espera el texto «Preparación del evento». Se reprodujo aisladamente cargando desde `HEAD` las implementaciones originales del controlador y servicio, sin revertir archivos de trabajo: misma falla, 1 prueba/14 aserciones. No se cambió ese módulo ni su prueba para ocultarla.
- **Regresión dirigida final:** 62 pruebas, 619 aserciones, satisfactorias: conteos, áreas, workspace, inventario operativo, operaciones por lote y comercio/inventario.
- **JavaScript:** 8 pruebas satisfactorias de cantidades, diferencia exacta a milésimas, cero explícito, saldo desconocido y compatibilidad con stock y captura por lote.
- **MySQL local, dos procesos:** en el conflicto hay un guardado y un rechazo `INVENTORY_COUNT_CONFLICT`; en el reintento ambos reciben resultado satisfactorio con un solo movimiento/auditoría por operación. Se prueban locks e idempotencia en el motor real, además de SQLite.
- **Navegador:** 11 comprobaciones estructuradas: siete tamaños y cuatro recorridos adicionales de navegación secuencial, conflicto, resultado incierto e inventario agregado. Registro sin observaciones, Enter, Escape y cancelación sin efectos comprobados. Véase `evidencia/resultados.json`.
- Vite, sintaxis JS, Pint en los PHP intervenidos y `git diff --check`: satisfactorios. Se mantiene el aviso del bundle general de la aplicación de más de 500 KB; no se incorporaron paquetes.

## Matriz visual

| Dispositivo emulado | Dimensiones | Antes | Después |
| --- | --- | --- | --- |
| Escritorio | 1440 × 1000 | [Captura](evidencia/escritorio-antes.png) | [Captura](evidencia/escritorio-despues.png) |
| Laptop | 1280 × 800 | [Captura](evidencia/laptop-antes.png) | [Captura](evidencia/laptop-despues.png) |
| iPad vertical | 768 × 1024 | [Captura](evidencia/ipad-vertical-antes.png) | [Captura](evidencia/ipad-vertical-despues.png) |
| iPad horizontal | 1024 × 768 | [Captura](evidencia/ipad-horizontal-antes.png) | [Captura](evidencia/ipad-horizontal-despues.png) |
| Teléfono | 390 × 844 | [Captura](evidencia/telefono-antes.png) | [Captura](evidencia/telefono-despues.png) |
| Teléfono horizontal | 844 × 390 | [Captura](evidencia/telefono-horizontal-antes.png) | [Captura](evidencia/telefono-horizontal-despues.png) |
| Teléfono compacto | 360 × 740 | [Captura](evidencia/telefono-compacto-antes.png) | [Captura](evidencia/telefono-compacto-despues.png) |

Estados adicionales: [registrado sin observaciones](evidencia/telefono-registrado-sin-observaciones.png), [conflicto](evidencia/telefono-conflicto.png), [conexión incierta](evidencia/telefono-conexion.png).

Se inspeccionaron las capturas y se comprobaron ausencia de desbordamientos, producto/presentación/ubicación visibles, saldo como texto y cantidad como campo principal. Se corrigieron la espera de actualización antes de avanzar y el manejo explícito de Enter/Escape. La diferencia es informativa; los movimientos reales se prueban en el backend.

## Reproducción

```bash
npm run build
php tests/Browser/render-physical-count.php
node tests/Browser/build-physical-count-before.mjs
node tests/Browser/physical-count-ui.test.mjs
node --test tests/Browser/physical-count.test.mjs tests/Browser/inventory-stock.test.mjs tests/Browser/catalog-stock-batch.test.mjs
php -d memory_limit=512M vendor/bin/phpunit --no-progress tests/Feature/Inventory
php -d memory_limit=512M vendor/bin/phpunit --no-progress tests/Feature/Inventory/InventoryCountTest.php tests/Feature/Inventory/InventoryAreasTest.php tests/Feature/Inventory/InventoryWorkspaceTest.php tests/Feature/Inventory/OperationalInventoryTest.php tests/Feature/Inventory/CatalogStockBatchTest.php tests/Feature/Commerce/CommerceInventoryTest.php
PSR_COUNT_MYSQL_PROBE=1 php tests/Integration/physical-count-mysql.php
```

El navegador requiere Chrome y acceso a loopback. El renderer verifica SQLite en memoria y utiliza únicamente productos/saldos sintéticos. Reutiliza la vista Blade de operaciones y los assets del proyecto con un layout de prueba; no reproduce la navegación general autenticada. Los POST del navegador se simulan, incluyendo un commit con respuesta perdida; la persistencia, permisos, conciliación y Kardex se verifican por HTTP y en MySQL aislado.

## Aislamiento de MySQL e incidencia corregida

El primer intento de la prueba MySQL detectó una conexión cuyo nombre conservaba el alias original, a pesar de apuntar al esquema temporal. El ejecutor de migraciones intentó crear `cache` en el esquema local original; la sentencia se rechazó porque ya existía. Se retiró el uso de migraciones en esa prueba y se pasó a clonar exclusivamente estructuras vacías.

Durante el diagnóstico, ese alias también hizo que la fábrica creara un usuario sintético en la base local original. Se verificaron su identidad de prueba, creación reciente, ausencia de referencias por claves foráneas y ausencia de auditorías/movimientos; se retiró únicamente ese usuario. No se registraron conteos, ventas ni movimientos reales. No se intentó restaurar ni renumerar el autoincremento de usuarios.

La prueba final comprueba el nombre de conexión, el esquema SQL real y la conexión de los modelos antes de crear datos. Redirige los aliases MySQL del proceso al esquema temporal, conserva una conexión de limpieza y elimina ese esquema al terminar. No copia filas operativas ni utiliza migraciones para preparar MySQL.

## Límites y pendientes

La falla preexistente de la prueba de encabezado de preparación permanece documentada y fuera del alcance de este refactor. La revisión responsive utiliza Chrome de escritorio con dimensiones emuladas; falta validación física de Safari/iPadOS, teclado virtual y lectores de pantalla. La protección de `visualViewport` se implementó, pero no equivale a haber probado un teclado físico o virtual real. No se realizaron conteos reales en Herd ni se desplegó a producción.
