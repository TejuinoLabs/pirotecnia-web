# Evidencia de validación — 4 de diciembre de 2026

La reparación local y revisión documental se aplicaron después de la autorización explícita del propietario. La siguiente evidencia distingue la aplicación local autorizada, los ensayos aislados y el diagnóstico inicial.

## Datos reales: solo lectura

`inventory:repair-import --dry-run --report=/tmp/product-import-repair-dry-run.json` encontró 99 grupos, 203 presentaciones y 104 entradas comerciales por archivar, sin conflictos. Hash del plan: `1186fd373e6e4fb5fcea64e8833d304c60d3567005b304aa7edca950f4975221`.

Se creó y verificó `/tmp/pirotecnia-before-catalog-repair-20261204.json.gz`, con manifiesto en la misma ruta más `.manifest.json`. Contiene 132 tablas / 8599 filas, SHA-256 `b8aabdc38e64a5c5334dea9ad47f85edab97878e3585bc6d1c812f82c5d610e8`. El manifiesto coincide con el plan. El comando de verificación comprueba archivo, firma HMAC y conteo/huella de cada tabla. Es una instantánea de datos, no un respaldo nativo SQL restaurado en MySQL; ver `REPAIR.md`.

La prueba inicial detectó que Laravel enumera tablas de varios esquemas si no se especifica el esquema actual. Se corrigieron tanto respaldo como diagnóstico y se añadió una prueba con una base SQLite adjunta ajena, que debe quedar excluida. El intento fallido fue de lectura y no generó respaldo parcial ni escrituras de registros.

## CSV completo en base aislada

Importación nueva y exportación/reimportación con las 203 filas del archivo original, en SQLite `:memory:`:

| Comprobación | Resultado |
|---|---:|
| Principales | 99 |
| Presentaciones | 203 |
| Identidades físicas conservadas | 203 |
| Movimientos generados | 0 |
| Campos normalizados conservados al exportar/reimportar | Todos |

Segundo ensayo: reproducción explícita de la importación incorrecta completa, con 203 productos separados y metadatos por REF, seguida de diagnóstico, respaldo verificado y aplicación en memoria:

| Reconciliación | Resultado |
|---|---:|
| Principales después | 99 |
| Presentaciones después | 203 |
| Entradas comerciales archivadas | 104 |
| IDs físicos originales conservados | 203 |
| Mapeos permanentes | 203 |
| Grupos pendientes después | 0 |
| Conflictos después | 0 |
| Filas exportadas después | 203 |
| Huellas operativas iguales | Sí |

Resultado privado del ensayo: `/tmp/full-csv-repair-result.json`. El archivo fuente no se modifica.

## Pruebas automatizadas y compilaciones

- Suite Laravel completa: **327 pruebas / 3301 aserciones aprobadas** (`/tmp/catalog-laravel-final.log`).
- Reparación: **25 pruebas / 109 aserciones**, con importación errónea no vacía, saldos/movimientos, ventas y comprobantes, eventos/reservas, entregas y libro comercial, conflictos, dry-run sin escrituras, fallo inyectado con rollback, plan invalidado por una venta posterior, archivo cambiado, repetición y dos ciclos de reversión/reparación, respaldo corrupto, aislamiento de esquema, alta/edición/desactivación/historial de presentación y REF renombrada.
- CSV: 18 pruebas previas conservadas dentro de la suite completa, incluyendo formato, campos vacíos, BOM, identidad exacta, composición, stock y reimportación.
- Flutter: **191 pruebas aprobadas**, incluyendo selección de dos REF bajo una tarjeta con IDs/precios independientes, cantidades, precio manual, recuperación del cobro y accesibilidad.
- Chrome real: **61 aserciones en móvil y otras 61 en escritorio**, con selector de presentaciones, IDs físicos y de presentación, precio, cantidades, modal de precio, accesibilidad y reintentos inmutables. Capturas privadas: `/tmp/catalog-pos-mobile.png` y `/tmp/catalog-pos-desktop.png`, inspección visual del escritorio realizada.
- Vite: `npm run build` aprobado. JavaScript: `node --check` aprobado. Blade: `artisan view:cache` aprobado. PHP: Pint sobre archivos de esta implementación. `git diff --check` aprobado en ambos repositorios.
- Android: `flutter build apk --debug` aprobado; APK en `build/app/outputs/flutter-apk/app-debug.apk` del repositorio Flutter.
- iOS: compilación de simulador arm64 aprobada con `xcodebuild`, sin firma. No constituye una compilación firmada para distribución/App Store.
- Análisis Flutter de los seis archivos de aplicación modificados: **sin observaciones** (`/tmp/catalog-flutter-analyze-scoped.log`). El análisis global informa 37 observaciones de estilo/deprecaciones; no se afirma que el análisis global esté limpio.

No se realizaron pruebas de restauración nativa MySQL ni cambios en producción. La reparación local autorizada sí se ejecutó sobre MySQL. Las pruebas SQLite y las compilaciones no sustituyen el ensayo operativo previo a producción descrito en `REPAIR.md`.

## Archivos principales de esta implementación

Laravel: migración `2026_12_04_000005_consolidate_catalog_presentations.php`; modelo `ProductPresentation`; servicios `ProductCatalogGrouping`, `ProductImportRepair`, `ProductCatalogBackup`, `ProductPresentationCatalog`, `ProductCsvService`, `ProductCsvFormat`, `ProductCsvExport`; controlador `ProductPresentationController`; integración en `ProductCatalogService`, `CashierService`, `SaleService`, frontera de autorización y rutas API/Artisan; POS Blade/JS/CSS; administración de inventario JS; pruebas de productos y fixture de navegador.

Flutter: `lib/features/products_csv/product_presentations_screen.dart`, `lib/features/pos/pos_model.dart`, `lib/features/pos/pos_screen.dart`, módulo/listado/repositorio administrativo, prueba POS y fixtures administrativos. No se incorporaron funciones Demo.


## Desbloqueo y aplicación local autorizada

El 4 de diciembre de 2026 el propietario autorizó consolidar las 203 referencias y confirmó que su revisión documental había concluido. Se verificó que ambas migraciones ya existían; se creó un respaldo nuevo y una copia del esquema antes de aplicar.

Resultado final verificado mediante los servicios reales del POS y del importador:

- 99 principales importados, 203 presentaciones, 104 entradas comerciales redundantes archivadas y cero grupos pendientes/conflictos.
- 203 referencias revisadas y cero presentaciones bloqueadas en el POS.
- Reimportación: válida, cero errores, cero nuevas referencias y 203 actualizaciones propuestas. La prueba de vista previa se revirtió para no dejar registros pendientes.
- Las huellas de existencias e historial operativo/financiero coinciden exactamente con el diagnóstico anterior a la reparación.
- 80 pruebas / 601 aserciones de productos y autorización aprobadas tras los ajustes, incluyendo revisión por presentación que no se pierde al reimportar.
- Chrome: 26 aserciones del CSV y 65 del POS, incluyendo aviso único de consolidación y enlace a la presentación exacta bloqueada. Vite y `node --check` aprobados.

El archivo `product-import-repair-final-verification.json`, los respaldos y sus manifiestos verificados se conservaron en el archivo privado permanente indicado en `REPAIR.md`. El diagnóstico inicial no se presenta como estado actual.
