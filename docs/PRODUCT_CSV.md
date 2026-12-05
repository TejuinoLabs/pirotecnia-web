# Importación y exportación de productos CSV

Disponible en Configuración → Productos → Importar / exportar CSV (`/settings/products/import`) y en el catálogo de productos de Flutter. Conserva el diseño actual del panel.

## Contrato

Compatible con las 21 columnas, nombres y orden de `export_items-3.csv`, incluida la tienda `Pirotecnia San Rafael`. UTF-8 con o sin BOM; entrada separada por comas, punto y coma o tabulaciones. Exportación con coma, BOM UTF-8 y terminadores CRLF. Se admiten comillas y descripciones con saltos de línea. Máximo de entrada: 5 MB y 10,000 filas.

- `REF` identifica cada variante y actualiza el SKU existente. Es texto: conserva ceros iniciales. No se emparejan productos por nombre. Los productos sin SKU reciben una identidad de exportación estable en una tabla auxiliar; exportar no modifica su SKU.
- `Handle` agrupa presentaciones. Las filas vacías de nombre, categoría, descripción, opciones compartidas y banderas heredan los datos del grupo. Las opciones producen nombres como `Abejita · c/25`; cada REF es un artículo independiente, sin conversiones automáticas entre cajas y piezas.
- Se conservan hasta tres opciones, coste, precio, código de barras, venta por peso y banderas Y/N. La categoría inexistente se crea con código interno estable. El tipo de producto se selecciona para los artículos nuevos; los existentes conservan su tipo y restricciones individuales/documentales.
- `REF del componente` y `Cantidad del componente` corresponden a la composición del catálogo. Se admiten varias filas de componentes por REF, referencias hacia filas posteriores y artículos existentes. Se rechazan ciclos, componentes desconocidos y duplicados contradictorios. No altera las instantáneas históricas de paquetes/eventos.
- Los decimales usan punto, sin separador de miles: dos cifras para dinero, tres para cantidades; no se admiten negativos. Costes/precios vacíos conservan los valores anteriores.
- Las existencias vacías y los mínimos vacíos conservan los valores anteriores. La importación de existencias está desactivada inicialmente: exige seleccionar un almacén autorizado y activar el conteo físico. El saldo importado es **absoluto**, pasa por el servicio central de conteo, registra el ajuste en Kardex y recalcula reservas, faltantes y alertas. Los eventos afectados se muestran al confirmar. Los mínimos no vacíos requieren ubicación.
- `Seguir el Inventario = N` se conserva; no crea saldos. No se permite desactivar el control de un artículo que tiene existencias o reservas. Los productos nuevos conservan la marca documental para operaciones especiales; el CSV no concede esa clasificación. Esa marca no bloquea el POS: una presentación activa y vendible queda disponible sin revisión manual.

La exportación incluye todo el catálogo, sin la paginación de la pantalla. Solo incluye saldos físicos y mínimos cuando se selecciona ubicación; no confunde disponibilidad con inventario físico. Se protegen las celdas de texto que comienzan con indicadores de fórmula anteponiendo apóstrofo; este prefijo se conserva como texto al reimportarlo.

## Revisión y recuperación

Cargar un archivo solo crea una vista previa privada, válida por 24 horas; muestra hasta 50 referencias y errores por fila. No modifica productos ni existencias. Confirmar aplica todo el archivo en una transacción. Cambios de catálogo, saldo físico o mínimo desde la revisión obligan a revisar otra vez.

La confirmación usa un UUID persistido en servidor: repetirla devuelve el resultado anterior y no vuelve a aplicar movimientos. La recuperación consulta el estado y espera el bloqueo de una confirmación en curso. El navegador conserva únicamente ese UUID por usuario/pestaña; Flutter lo guarda cifrado y separado por cuenta. Una respuesta perdida mantiene la referencia y bloquea cargar otro archivo hasta recuperar la operación. No hay confirmación automática al abrir la pantalla.

Permiso `products.manage` para importar y exportar (incluye costes); `inventory.adjust` adicional para conteos; acceso actual al almacén para operaciones ubicadas. El propietario y los permisos se verifican en servidor. Las rutas web usan sesión/CSRF; la API móvil usa la autenticación existente. No se guarda el archivo en almacenamiento público. El payload de revisión se elimina al confirmar; las revisiones vencidas no se pueden confirmar.

## API compartida

Prefijos `/inventory/operations/products/csv` y `/api/products/csv`:

- `GET /options`: columnas, tipos y almacenes autorizados.
- `POST /preview`: multipart `file`, `product_role_id`, `location_id` opcional, `apply_stock` booleano.
- `GET /imports/{uuid}`: recuperar revisión/resultado del propietario.
- `POST /imports/{uuid}/confirm`: confirmación idempotente.
- `GET /export?location_id=...`: descargar `export_items.csv`.

## Instalación y evidencia

Migración aditiva: `2026_12_04_000001_create_product_csv_imports.php`, con identidades/variantes y revisiones/resultados. Requiere las migraciones previas del inventario. **No se ejecutó sobre la base de trabajo, no se importó el archivo al negocio y no se desplegó.** El rollback se niega a eliminar identidades que ya tengan datos.

El archivo proporcionado se validó en SQLite **en memoria**: 203 filas, 203 referencias y 99 grupos; importación, exportación y comparación de todos los campos normalizados iguales; segunda importación actualiza 203 referencias sin duplicados ni movimientos. Archivo de origen sin cambios. No se copió el catálogo privado a fixtures del repositorio.

Verificación: suite Laravel 288 pruebas / 3056 aserciones; Flutter 185 pruebas (incluye recuperación, multipart, doble toque, exportación y tamaños móvil/tablet con texto 1×/3.2×); análisis del módulo sin avisos; Vite y Blade; navegador con solicitudes simuladas, móvil/escritorio y texto 200 %. Las 36 observaciones del análisis global de Flutter son de archivos anteriores al módulo CSV.

Pruebas principales: `tests/Feature/Products/ProductCsvTest.php`, `tests/Browser/product-csv.html` y `test/product_csv_test.dart` en Flutter. Los comandos nativos y su resultado final se documentan en la integración móvil.

Compilaciones finales de integración: APK Android de depuración generado y `xcodebuild` Debug para iOS Simulator arm64 finalizado con `BUILD SUCCEEDED`. No son pruebas en dispositivos físicos ni compilaciones de distribución.
