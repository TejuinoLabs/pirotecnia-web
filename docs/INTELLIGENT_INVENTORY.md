# Inventario inteligente: diagnóstico y plan

## Diagnóstico previo a implementación

Repositorios disponibles: panel Laravel y app Flutter hermana. Laravel 12, PHP >=8.5, Livewire 4, Passport 13, Vite 7 y Tailwind 4 según manifiestos. Flutter >=3.44, Dart >=3.12; Provider/Stacked, GetIt, Dio y GoRouter; Hive para recuperación local, image_picker para imágenes. Ambos repositorios contienen cambios previos que se conservarán. No se incorporarán funciones Demo.

El panel ya separa controladores de servicios operativos. `Product`, `Equipment`, `Employee`, `User`, `Event` y sus catálogos son la fuente existente. `InventoryMovementService` registra Kardex y saldos dentro de transacciones y bloquea productos; `InventoryAvailabilityService` contempla reservas/protección. `InventoryAccess` resuelve roles y permisos individuales desde servidor. Passport protege móvil; sesión y CSRF protegen panel. Hay recepción de compras, preparación/picking, entregas, devoluciones parciales, incidencias, series en líneas de despacho, auditoría e idempotencia. No hay registro global de activos ni borradores conversacionales. El parser PDF existente solo admite presupuestos con texto y formato específico: se conservará sin extenderlo artificialmente a OCR.

Archivos privados usan disco local, archivos públicos un disco separado. Existen notificaciones locales/push y colas Laravel (database por defecto), pero no un proveedor IA general reutilizable. Pruebas PHPUnit con SQLite en memoria y Flutter test. SQLite no acredita concurrencia real en MySQL. Los menús y estilos existentes serán reutilizados.

## Arquitectura y plan de entregas

1. Migración aditiva para borradores versionados, evidencias privadas, alias aprobados y activos individuales/custodia. Sin reemplazar catálogo ni Kardex.
2. Intérprete intercambiable mediante contenedor Laravel; adaptador HTTP real con salida estructurada. Resuelve nombres contra catálogo en servidor; ignora IDs y permisos del modelo. Ninguna salida IA ejecuta SQL o herramientas.
3. Borrador recuperable, procesamiento fuera de transacción, control optimista de versión y confirmación transaccional. Una confirmación repetida devuelve el mismo comprobante. Fallos preservan captura y evidencia.
4. Pantalla web y móvil con captura unificada, revisión, correcciones, resolución manual y comprobante. Primero verificar texto; después multimedia.
5. Evidencias con MIME/tamaño/cantidad limitados, SHA-256 y aviso por repetición; acceso por propiedad o permiso de revisión. Audio transcrito y fotografía interpretada usando el mismo contrato. Retención de borradores abandonados configurable, comprobantes conservados.
6. Activos individuales seleccionados explícitamente, responsables activos, entregas/devoluciones parciales con saldo pendiente; vínculo opcional a evento activo. Los flujos de preparación/pase regulados existentes siguen siendo necesarios para eventos pirotécnicos.
7. Pruebas deterministas con proveedor simulado solo en tests; regresión de inventario, compras, móvil y paquetes. Documentar configuración, estado verificado y limitaciones reales.

## Invariantes

Sin saldo antes de confirmar. No se inventan unidades/cantidades/responsables. La falta de unidad exige revisión. Permisos se revisan al confirmar; cambios de borrador requieren versión vigente. Activos y productos se bloquean en orden estable. No se sobrescribe historial confirmado; correcciones definitivas usan el mecanismo compensatorio existente y requieren autorización. Regulados conservan revisión explícita y no obtienen autorización legal de IA. No migrar ni desplegar producción durante implementación.

## Implementación y modelo de datos

La ruta web es `/inventory/intelligent`, enlazada desde Inventario. La app incorpora “Inventario inteligente” en el menú existente de empleados y administradores. Texto, imágenes, PDFs y audios convergen en el mismo borrador. Las correcciones vuelven a interpretar la conversación y el borrador actual; la revisión manual permite resolver artículos, cantidades, unidades, responsable, evento y almacenes. El modelo no recibe el catálogo completo ni herramientas: solo devuelve nombres y datos extraídos; el servidor determina candidatos y verifica las selecciones.

Se reutilizan `products`, `inventory_locations`, `inventory_balances`, `inventory_movements`, `inventory_audits`, `users`, `employees` y `events`. Tablas nuevas:

| Tabla | Función y restricciones |
| --- | --- |
| `inventory_capture_drafts` | Propietario, conversación original, propuesta revisada, interpretación original IA, versión, estado y comprobante. Único `(user_id, request_id)`. |
| `inventory_capture_evidence` | Archivo privado, MIME real, tamaño, SHA-256 y transcripción. Único `(draft_id, sha256)`; hash indexado globalmente para avisos de repetición. |
| `inventory_product_aliases` | Alias normalizado único, artículo existente y usuario que lo aprobó. |
| `inventory_assets` | Código y serie únicos; producto, marca/modelo, condición, ubicación y responsable actuales. El historial se reconstruye con comprobantes, movimientos y auditoría. |
| `inventory_capture_custodies` | Entrega original, producto/activo, responsable, evento opcional y cantidades entregadas/devueltas. No elimina historia. |
| `inventory_capture_corrections` | Una solicitud por captura, motivo, solicitante, autorizador y movimientos compensatorios. |
| `inventory_capture_incidents` | Incidencia de una captura, activo opcional, estado y resolución autorizada. Único `(created_by, request_id)`. Es complementaria a las incidencias del protocolo de eventos, que conservan su flujo. |

Todas las relaciones usan claves foráneas sin borrado en cascada. Los movimientos siguen siendo líneas por artículo del Kardex existente; `source_type=intelligent_capture` y `source_id` relacionan el grupo con el comprobante. La fecha declarada se conserva en la propuesta; Kardex registra la fecha efectiva de registro del servidor, sin retrofechar automáticamente.

`products.tracks_individual_assets` distingue activos individuales. Activarlo/desactivarlo después de movimientos o registro de activos requiere una conciliación explícita: se rechaza el cambio automático. Debe tratarse de un artículo retornable. Registrar un código/serie no crea stock: la primera entrada debe identificar cada unidad. Otros flujos de inventario rechazan mover esos artículos sin identificación de activos. Los artículos existentes mantienen su control por cantidad.

`products.requires_document_review` empieza en `true` para evitar clasificar productos regulados automáticamente. Solo administradores con gestión de catálogo pueden reclasificar. La captura exige permiso específico, referencia, fotografía/PDF y revisión humana explícita. Esto no certifica cumplimiento legal. Una operación regulada ligada a evento debe pasar por preparación, pase, entrega y retorno existentes; no se confirma por el flujo genérico de IA.

### Confirmación y concurrencia

La confirmación bloquea el borrador, el evento cuando corresponde, empleado/responsable, productos en orden estable, saldos y activos/custodias. Cada línea verifica estado activo, unidad exacta, precisión de tres decimales, disponibilidad neta de reservas/protección y trazabilidad de unidades. Toda la operación y su comprobante se guardan en una transacción con reintento de deadlock. Confirmar nuevamente el mismo borrador devuelve su comprobante original aunque la respuesta anterior se haya perdido. Un UUID de creación repetido con texto distinto se rechaza; las revisiones obsoletas devuelven 409.

La detección de evidencia repetida genera una advertencia y exige reconocerla para confirmar otra operación legítima; no deduce duplicidad únicamente de cantidades o textos parecidos. Dos modalidades distintas sin evidencia/hash común pueden representar un duplicado comercial que requiere revisión humana.

Las devoluciones parciales validan la entrega original, responsable, evento, activo y saldo pendiente. Una incidencia con activo lo deja en inspección: puede devolverse, pero no entregarse nuevamente hasta resolver la incidencia con autorización. Resolver no cambia cantidades. Las custodias/incidencias inteligentes vinculadas a eventos impiden su cierre/cancelación; una custodia pendiente impide quitar al responsable del evento o desactivar su empleado.

Una captura confirmada no se edita ni elimina. Se solicita una corrección con motivo. Una persona con `inventory.adjust` puede compensar la captura completa si es la última operación de sus productos y no afecta reservas/protección; se restauran custodia/activos y se agregan movimientos inversos auditados. Después puede crearse una captura correcta. Si hubo operaciones posteriores se exige conciliación: no se ofrece una reversión insegura ni se altera el comprobante original.

### Permisos y acceso

Se reutilizan `InventoryAccess`, roles y concesiones individuales existentes. `root/admin` conservan acceso total. `warehouse` puede capturar, revisar, recibir entradas no reguladas, despachar y devolver; `supervisor` puede revisar y autorizar ajustes según sus permisos actuales. Técnico/empleado puede crear y revisar propuestas, consultar sus entregas y reportar incidencias; no confirma stock sin una concesión explícita.

Permisos nuevos: `inventory.capture`, `inventory.capture.review`, `inventory.capture.receive`, `inventory.capture.regulated`. Los otros permisos (`inventory.dispatch`, `inventory.return`, `inventory.adjust`, `packages.manage`) siguen vigentes. El propietario, el responsable de una captura confirmada y el revisor autorizado pueden acceder al comprobante/evidencia. Otros usuarios reciben 404. El revisor puede completar y confirmar borradores de empleados; se conserva el propietario y se registra quién confirmó.

### IA, evidencias y recuperación

`CaptureInterpreter` y `CaptureTranscriber` aíslan el proveedor. El adaptador implementado usa HTTP real a OpenAI, salidas `json_schema` estrictas, imágenes/PDFs y transcripción; Laravel valida de nuevo el resultado y descarta IDs no autorizados. No crea catálogo/alias, ejecuta SQL ni realiza confirmaciones. Las credenciales solo existen en configuración backend. Las pruebas sustituyen respuestas del proveedor, sin costo ni datos reales.

Documentación de contrato consultada: [salidas estructuradas](https://developers.openai.com/api/docs/guides/structured-outputs?api-mode=chat), [transcripción](https://developers.openai.com/api/docs/guides/speech-to-text), [archivos PDF](https://developers.openai.com/api/docs/guides/file-inputs?api-mode=responses).

El procesamiento MVP se ejecuta dentro de la solicitud HTTP, fuera de la transacción de negocio; no necesita un worker nuevo. Hay estados de carga/procesamiento/error. Un proceso interrumpido puede reintentarse tras cinco minutos y una respuesta tardía no sustituye una versión nueva. Ajustar timeout del servidor/proxy a la duración admitida; la app admite hasta cinco minutos para esta ruta. Un trabajo de cola no registra stock por sí mismo: una futura migración a colas debe conservar la versión y la misma confirmación transaccional.

Evidencias: cinco archivos como máximo, 10 MB por archivo y 20 MB en total. JPG/PNG/WebP, PDF y formatos de audio admitidos por la API. Las imágenes tienen límites de dimensiones/píxeles. Almacenamiento privado, nombres generados, descarga autenticada, `nosniff` y sin caché pública. No se publican enlaces de storage ni tokens en URLs. Una evidencia conservada se reutiliza al reintentar; las transcripciones exitosas se conservan y no se solicitan otra vez.

La app guarda una captura local activa por cuenta, incluidos adjuntos, en Hive cifrado con clave generada almacenada en Keychain/Keystore mediante `flutter_secure_storage`. La inicialización se serializa por cuenta. Reabrir recupera texto, archivos y borrador, sin afirmar que haya movimientos confirmados. Se conserva el UUID al perderse una respuesta, y se consulta el comprobante antes de repetir una confirmación incierta. Cambiar de sesión invalida las respuestas en curso; cerrar sesión elimina el archivo local y su clave. Los adjuntos pendientes se envían solo por acción del usuario. Android deshabilita backup para evitar restaurar archivos sin sus claves. Este módulo omite cuerpos de captura en el interceptor de diagnóstico existente.

`inventory:prune-captures` depura capturas abandonadas/canceladas y sus archivos después del plazo configurado. Conserva metadatos como tombstones y auditoría; no elimina comprobantes/evidencias confirmados. El scheduler existente debe ejecutarse para aplicar la política.

## API y navegación

Todas las rutas siguientes requieren Passport bajo `/api/inventory-captures`; el panel reutiliza los mismos controladores bajo `/inventory/operations/inventory-captures`, sesión y CSRF.

| Método/ruta relativa | Operación |
| --- | --- |
| `GET /` | Historial paginado, borradores propios y entregas asignadas; revisores ven propuestas a revisar. |
| `POST /` | Crear con `request_id` UUID y texto opcional. |
| `GET /context?q=...` | Catálogo filtrable, almacenes activos, responsables/eventos autorizados, activos y custodias pendientes. |
| `GET /{draft}` | Recuperar captura, versión, propuesta, evidencia y comprobante. |
| `POST /{draft}/process` | Interpretar o aplicar `correction`, con `version`. |
| `PUT /{draft}` | Guardar propuesta manual revisada con `version`. |
| `POST /{draft}/evidence` | Multipart `file` y `version`. |
| `GET /evidence/{id}` | Abrir archivo original con autorización. |
| `POST /{draft}/confirm` | Validar y confirmar la versión revisada, o devolver comprobante existente. |
| `POST /{draft}/cancel` | Cancelar un borrador editable. |
| `POST /aliases`, `POST /assets` | Aprobar alias o registrar código/serie; requiere gestión de catálogo. |
| `POST /{draft}/correction`, `POST /{draft}/compensate` | Solicitar y autorizar compensación auditada. |
| `POST /{draft}/incidents` | Reportar con UUID, descripción y activo opcional. |
| `POST /incidents/{id}/resolve` | Resolver con motivo y autorización. |

Ejemplo de creación: `{"request_id":"<UUID>","text":"Llegaron 10 radios"}`. La propuesta de confirmación usa artículos reales `{product_id,quantity,unit,asset_ids,custody_id}`, tipo `entry|issue|return|transfer`, almacén, responsable/evento cuando corresponden, referencia y revisiones explícitas. Guardar la propuesta primero; confirmar con la versión devuelta. No enviar una cantidad nueva solamente en la llamada de confirmación.

El contexto limita catálogos/custodias/activos a 500 filas y eventos a 100; el catálogo de artículos tiene búsqueda por nombre. Para almacenes con más de 500 activos/custodias se requiere ampliar filtros/paginación antes de habilitar el módulo a escala. Historial y borradores sí usan paginación de servidor.

## Configuración e instalación

No se aplicaron migraciones a la base de trabajo ni a producción. Hacer respaldo y probar primero la migración aditiva `2026_12_03_000001_create_intelligent_inventory.php` en una copia de preproducción. No ejecutar `migrate:fresh` ni cargar datos Demo.

Variables backend, sin secretos:

```dotenv
INVENTORY_AI_API_KEY=
INVENTORY_AI_MODEL=gpt-4.1-mini
INVENTORY_AI_TRANSCRIPTION_MODEL=gpt-4o-mini-transcribe
INVENTORY_DRAFT_RETENTION_DAYS=30
```

Configurar una clave válida en el entorno seguro del servidor y verificar que los modelos elegidos estén disponibles para esa cuenta. No poner estas variables en Flutter ni en `VITE_*`. Los modelos son configurables; cambiar a otro proveedor requiere implementar los dos contratos y registrarlos en el contenedor, sin cambiar reglas de negocio.

En el entorno de instalación autorizado:

```sh
php artisan migrate
php artisan config:clear
npm run build
php artisan test --compact
# Scheduler existente (cron): php artisan schedule:run cada minuto.
```

Usar PHP 8.5: el PHP predeterminado local es 8.6 y produjo deprecaciones incompatibles con la versión instalada del framework. Laravel instalado: 12.53.0. El manifiesto frontend declara Vite 7, pero el lockfile y node_modules existentes son Vite 5.4.21, con el cual se verificó el build; esta diferencia preexistente debe conciliarse antes de una instalación limpia. No se actualizó Vite como parte del módulo.

En móvil, con el SDK FVM 3.44.7:

```sh
.fvm/flutter_sdk/bin/flutter pub get
.fvm/flutter_sdk/bin/flutter analyze
.fvm/flutter_sdk/bin/flutter test
```

Dependencias nuevas justificadas: `record` para grabación PCM/WAV, `audioplayers` para escuchar, `file_picker` para adjuntos y `flutter_secure_storage` para proteger la clave local. Se mantuvo `image_picker`, Hive, Dio, navegación y estado existentes. `file_picker` 11.0.3 es compatible con `device_info_plus` actual; la versión 12 generó un conflicto de `win32` y no se adoptó. `pubspec.lock` registra las versiones resueltas y dependencias transitivas. iOS incorpora descripción de uso del micrófono; Android incorpora `RECORD_AUDIO`. Probar tanto permisos concedidos como denegados en dispositivos reales.

La primera habilitación exige clasificar artículos no regulados desde “Administrar alias y activos” (administradores), revisar permisos y preparar almacenes. Para activos con saldo/historial previo se necesita un plan de conciliación; no se inventan series ni se convierte stock histórico a activos automáticamente.

## Estado de aceptación y límites

| Criterio | Estado |
| --- | --- |
| Texto → propuesta → revisión → una confirmación | Implementado; API y flujo web probados con proveedor determinista. |
| Fotografía/PDF → propuesta y evidencia privada | Adaptador real implementado; contrato HTTP, ambigüedad y acceso probados con respuestas simuladas. Lectura real aún requiere validar proveedor configurado. |
| Voz, escucha previa, transcripción y borrador | Implementado en app y navegador; transcripción/reintento probados con HTTP simulado. Micrófono/calidad reales pendientes de dispositivo. |
| Correcciones conversacionales conservando original | Implementado; pruebas de misma captura/versionado sin movimientos adicionales. |
| Entregas y devoluciones parciales | Implementado por cantidad y activos; trazabilidad y exceso de devolución probados. |
| Confirmación duplicada, respuesta perdida, estado obsoleto | Probado en backend, estado móvil y navegador. |
| Error del proveedor sin alterar stock | Probado; evidencia/captura se conservan y hay revisión manual. |
| Cifrado local, recuperación y separación de cuentas | Probado con archivos Hive reales y almacenamiento de claves simulado. Keychain/Keystore en dispositivo pendiente. |
| Permisos, unidades, stock, responsables, auditoría | Pruebas API; bloqueo de producto y transacción reutilizados. |
| Concurrencia MySQL real | Pendiente; Se probaron carreras con procesos y conexiones separados en un archivo SQLite temporal; esto no sustituye una carrera real sobre MySQL en producción. |
| Registro simple en menos de 30 segundos | Objetivo pendiente de pruebas con empleados y proveedor real; no se afirma haberlo logrado. |

MVP adicional: traspasos, incidencias propias de capturas, bloqueo de cierre de eventos con custodia y compensación completa autorizada. Se conservan inventario, compras, ventas, preparación, incidencias y retornos anteriores. Una entrada inteligente no crea una factura ni orden de compra; cuando se requiere recepción financiera se usa Compras existente.

Pendientes de producto posteriores: consultas administrativas conversacionales de solo lectura (usar un conjunto cerrado de operaciones, nunca SQL generado); WhatsApp, QR, reconocimiento directo de objetos, mantenimiento preventivo avanzado y reportes gerenciales. Fotografía por activo individual usa por ahora evidencia de captura y catálogo; no hay álbum propio del activo. El PDF original puede abrirse protegido en el panel; la app permite adjuntarlo y revisar extracción, pero no incluye visor PDF nativo. La conciliación de correcciones con operaciones posteriores requiere intervención autorizada.

No hubo despliegue, mensajes externos, cargas Demo ni uso de datos de producción. Las pruebas automatizadas no certifican cumplimiento legal, exactitud de OCR real, ergonomía de campo ni conectividad de una cuenta IA real.

## Resultados reales de validación

Validación del 3 de diciembre de 2026, sin migraciones ni escrituras en la base de trabajo:

| Comprobación ejecutada | Resultado |
| --- | --- |
| `php85 artisan test --compact` | 184 pruebas aprobadas en la suite completa de Laravel. |
| `CaptureConcurrencyTest` (incluido en la suite) | Dos procesos/conexiones sobre SQLite temporal: confirmación duplicada crea un movimiento; traspasos concurrentes no producen saldo negativo. Dos pruebas, 19 aserciones. |
| `flutter test --no-pub` | 72 pruebas aprobadas en toda la app. Incluye pérdida de red, sesión, recuperación incierta, candidatos relevantes y cifrado real del archivo Hive con claves simuladas. |
| `flutter analyze --no-pub` sobre módulo, integraciones y pruebas modificadas | Sin errores, advertencias ni avisos. No se afirma limpieza de archivos anteriores fuera de este alcance. |
| `npm run build` | Build de producción correcto usando Vite 5.4.21 instalado. |
| Chrome: pantalla inteligente con Blade/Alpine y API simulada | 7 aserciones: captura, almacén, revisión, comprobante y recuperación idempotente. Probada también a 390 px; captura visual revisada. |
| Chrome: editor de restricciones existente | 37 aserciones aprobadas, sin regresión. |
| Estado web con Node | UUID estable al reintentar creación y recuperación de confirmación incierta aprobados. |
| Android `flutter build apk --debug --no-pub` | APK generado en `build/app/outputs/flutter-apk/app-debug.apk`, sin instalar ni publicar. |
| iOS `xcodebuild` para simulador ARM64, sin firma | `BUILD SUCCEEDED`, con plugins nativos nuevos. |
| `git diff --check` en ambos repositorios | Sin errores de espacios. |

El comando universal `flutter build ios --simulator --no-codesign` falló en la herramienta Flutter al interpretar la lista de arquitecturas `arm64 x86_64` como una sola. La compilación equivalente con Xcode y `ARCHS=arm64 ONLY_ACTIVE_ARCH=YES CODE_SIGNING_ALLOWED=NO` sí terminó correctamente. No se modificó el SDK ni se aseguró compatibilidad de simulador x86_64 a partir de esta comprobación.

El build Android agregó automáticamente `android.builtInKotlin=false` y `android.newDsl=false` en `android/gradle.properties` para mantener las convenciones Gradle/Kotlin existentes; no se actualizaron sus versiones. Permanecen advertencias de APIs/dependencias antiguas del proyecto, sin impedir la compilación.

Las pruebas HTTP de IA son simuladas únicamente dentro de tests; el adaptador entregado hace solicitudes reales cuando está configurado. No se ejecutó una solicitud facturable al proveedor ni una prueba de micrófono/cámara en dispositivo. El objetivo de 30 segundos y la calidad de reconocimiento de notas reales permanecen pendientes.

## Archivos del alcance

Se conservaron los cambios previos de paquetes, inventario y app. Esta implementación añadió o modificó los siguientes archivos, además de los artefactos generados de compilación:

### Backend/panel

- `app/Services/IntelligentInventory/CaptureService.php`
- `app/Services/IntelligentInventory/CatalogResolver.php`
- `app/Services/IntelligentInventory/CaptureInterpreter.php`
- `app/Services/IntelligentInventory/CaptureTranscriber.php`
- `app/Services/IntelligentInventory/OpenAiCaptureInterpreter.php`
- `app/Http/Controllers/API/IntelligentInventoryController.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/Inventory/InventoryMovementService.php`
- `app/Services/Inventory/ProductCatalogService.php`
- `app/Services/Admin/AdminEmployeeService.php`
- `app/Services/Admin/AdminEventService.php`
- `app/Services/Mobile/MobileMaterialsService.php`
- `database/migrations/2026_12_03_000001_create_intelligent_inventory.php`
- `config/intelligent_inventory.php`, `config/inventory.php`, `.env.example`
- `routes/intelligent_inventory.php`, `routes/api.php`, `routes/web.php`, `routes/console.php`
- `resources/js/intelligent-inventory.js`, `resources/js/app.js`
- `resources/views/panel/inventory/intelligent.blade.php`, `resources/views/panel/inventory/index.blade.php`
- `resources/views/templates/adminlte.blade.php` (acceso visible en menú)
- `tests/Feature/IntelligentInventory/CaptureTest.php`, `tests/Feature/IntelligentInventory/CaptureConcurrencyTest.php`
- `tests/Browser/intelligent-inventory.html`, `tests/Browser/intelligent-inventory-state.mjs`
- `tests/Browser/run-inventory-constraints.mjs` (selección de fixture, viewport y captura opcional; conserva prueba anterior)
- `README.md`, `docs/INTELLIGENT_INVENTORY.md`

### App Flutter

- `lib/features/intelligent_inventory/data/capture_api.dart`
- `lib/features/intelligent_inventory/data/capture_store.dart`
- `lib/features/intelligent_inventory/presentation/capture_view_model.dart`
- `lib/features/intelligent_inventory/presentation/capture_screen.dart`
- `lib/core/router/app_router.dart`
- `lib/core/common_widgets/drawer/presentation/drawer_menu_view_model.dart`
- `lib/core/constants/app_data_manager.dart`
- `lib/core/network/lib/src/client.dart`, `lib/core/network/lib/src/debug_network_interceptor.dart`
- `android/app/src/main/AndroidManifest.xml`, `android/gradle.properties`
- `ios/Runner/Info.plist`
- `pubspec.yaml`, `pubspec.lock`
- `test/features/intelligent_inventory/capture_view_model_test.dart`, `test/features/intelligent_inventory/encrypted_store_test.dart`
- `test/support/admin_fixtures.dart` (firma compatible con las opciones nuevas del cliente)
- `README.md`, `docs/INTELLIGENT_INVENTORY.md`
