# Distribuidores, puestos, consignación y cuentas por cobrar

## Diagnóstico previo a implementación

Ambos repositorios están disponibles y limpios tras los microcommits anteriores. Backend: Laravel 12.53, PHP 8.5, Passport 13, servicios de dominio, InventoryAccess, Kardex transaccional y saldos existentes. Flutter: SDK FVM 3.44.7, Provider/ChangeNotifier/Stacked, Dio, GoRouter, Hive cifrado, image_picker, record, audioplayers y file_picker. No se requieren dependencias nuevas.

Inventario inteligente está implementado, con migración, servicios, interfaces, pruebas y commits; no es solo una propuesta. Reutilizables: borradores versionados, evidencias privadas con hash, intérprete estructurado y transcripción, captura multimedia móvil, almacenamiento cifrado y diagnósticos sin cuerpos sensibles. La confirmación física reutiliza InventoryMovementService e InventoryAvailabilityService, sin un nuevo inventario.

Ventas directas existen, pero SaleService procesa una salida desde almacén y usa cálculos monetarios decimales con float. No sirve para facturar otra vez mercancía ya entregada: un reporte de reventa tiene una responsabilidad distinta y no invocará esa salida. No existe un libro de cuentas por cobrar ni aplicaciones de abonos verificables. Clientes y usuarios existen; un puesto no puede ser modelado como usuario. StallController tiene métodos vacíos: no es un módulo operativo reutilizable. Las notificaciones existentes tienen historial local y UUID; se extenderán para avisos comerciales genéricos, sin enviar importes a personas externas.

Roles móviles actuales son root/admin/employee; la nueva experiencia se habilitará por pertenencia/capacidades entregadas por servidor, sin asumir IDs nuevos de roles. El backend verificará pertenencia en cada ruta y descarga, incluso si el cliente cambia el ID de cuenta. Los permisos de empleado no se convertirán en acceso financiero global.

## Plan y decisiones previas al código

1. Cuentas comerciales independientes, miembros autorizados y una ubicación de custodia del inventario existente por cuenta. Referencia opcional al cliente existente; no duplicar personas ni artículos.
2. Operaciones administrativas con borrador de captura existente y líneas históricas por entrega. Consignación como modalidad inicial; crédito explícito genera cargo al entregar y no vuelve a cargar por reventa.
3. Libro financiero inmutable en centavos enteros MXN, cantidades en milésimas enteras, operaciones idempotentes y bloqueo de cuenta para serializar aplicaciones, ventas y devoluciones. Nunca usar float monetario.
4. Entregas y devoluciones confirman un único movimiento del Kardex o vinculan uno previamente verificado; referencias únicas impiden contabilizarlo dos veces. Las ventas consumen custodia de la cuenta, nunca descuentan nuevamente el almacén de origen. No modificar movimientos históricos.
5. Pagos reportados no cambian saldos. Confirmarlos reconoce dinero recibido; aplicarlos a la cuenta es una acción explícita y auditable, con destino general o cargo concreto. Sin FIFO ni política automática. Se permite saldo a favor y se separa dinero sin aplicar. Reversiones agregan contrapartidas.
6. Revisión web y experiencia móvil común: texto/voz/fotos/PDF → borrador → revisión → reporte pendiente → validación de personal autorizado. La IA no recibe herramientas ni autorizaciones y no decide saldos. Reutilizar transporte multimodal y evidencias; aislar las capturas comerciales de las rutas de inventario.
7. Recepción del distribuidor se registra separada de la confirmación de entrega; diferencias crean incidencias. Estado de cuenta por fechas, conciliación física/financiera y cortes manuales con snapshot. Cerrar un periodo no reinicia historia y bloquea nuevas contabilizaciones retroactivas hasta ese corte.
8. Validación de los diez casos de aceptación, permisos, pertenencia, documentos, importes históricos, pagos sin venta, reintentos, fallos de IA, concurrencia y regresión. Solo bases temporales/de pruebas; sin migraciones en la base de trabajo ni despliegue.

La mercancía regulada requiere documentación, referencia, revisión humana y permisos específicos. El software no valida por sí mismo su distribución legal. Los activos individuales requieren la identificación existente y no se incorporarán como mercancía de reventa en el MVP; se rechazarán explícitamente en este flujo.

## Arquitectura implementada

`CommercialController` expone los mismos servicios a Passport y al panel con sesión/CSRF. `CommercialAccess` aplica pertenencia en cada cuenta, operación, catálogo y descarga. `AccountService` administra cuentas/miembros; `OperationService` concentra estados, precios, autorizaciones, Kardex, pagos y aplicaciones; `StatementService` calcula custodia, libro, conciliación y cortes. `CommercialCaptureService` interpreta fuera de la transacción financiera y guarda por versión; `CommercialNotifications` reutiliza las notificaciones locales.

El transporte OpenAI y las políticas de adjuntos se extrajeron a `StructuredCaptureClient` y `CaptureMedia`, usados también por inventario. El panel y Flutter comparten sus componentes de grabación/captura con inventario. No se agregó un SDK, paquete, catálogo de personas ni saldo de inventario paralelo. No se agregó funcionalidad Demo.

### Modelo de datos

| Tabla | Responsabilidad y referencias |
| --- | --- |
| commercial_accounts | Entidad comercial, principal existente, cliente opcional, modalidad, autorización, ubicación existente única |
| commercial_members | Relación cuenta/usuario única; activo, reportar y recibir independientes |
| commercial_operations | Folio, tipo, estado, fecha comercial, creador/confirmador, recibo inmutable, incidencia, captura única y referencia original |
| commercial_lines | Producto/unidad/precio histórico, cantidad en milésimas, importe en centavos, entrega original, Kardex único |
| commercial_applications | Importe, pago confirmado, cargo opcional, usuario y UUID único por usuario |
| commercial_ledger | Apuntes firmados por operación/aplicación, fecha y clave única; sin actualización directa de saldos |
| commercial_cuts | Periodo único, temporada, snapshot completo del libro y referencias a operaciones, autor |

La migración `2026_12_03_000002_create_commercial_accounts.php` agrega estas tablas y el contexto/relación de cuenta a los borradores existentes. No altera importes históricos de ventas ni borra tablas. No se ejecutó sobre la base de trabajo.

### Reglas financieras verificadas

- Frontera API: importes y cantidades como cadenas decimales sin separadores, por ejemplo `"3000.00"`; MXN. Los floats se rechazan. Persistencia/cálculos monetarios en enteros. Cantidades hasta tres decimales y unidad exacta del catálogo; no hay conversiones automáticas.
- Precio acordado y venta al consumidor se conservan separados. Ventas/devoluciones derivan el precio de la entrega original; nunca del catálogo actual. Descuentos/correcciones financieras se documentan como ajuste firmado con razón y permiso financiero.
- Consignación: entrega mueve custodia; venta confirmada genera cargo; devolución no vendida reduce custodia y no acredita ventas realizadas.
- Crédito: entrega genera cargo; reventa solo reduce custodia; devolución no vendida genera crédito con autorización financiera. Cambiar la modalidad de la cuenta no cambia la modalidad de entregas previas.
- Valor de una línea: redondeo entero a centavo por mitad hacia arriba. En consumos fraccionados se asigna la diferencia del valor acumulado: evita que varias ventas/devoluciones de fracciones multipliquen centavos.
- Pago reportado → pendiente → validación financiera → dinero confirmado sin aplicar. **Aplicar** es otra acción explícita: abono general o cargo concreto, hasta el disponible. No hay aplicación automática/FIFO. Dos pagos de $3,000 y $2,000 sobre $10,000 dejan $5,000 después de sus aplicaciones explícitas.
- Un pago sin venta permanece sin aplicar; una aplicación general puede generar saldo a favor sin crear artículos vendidos. Reversión conserva pago/recibo/aplicaciones originales y agrega una contrapartida de lo aplicado en la fecha abierta actual.
- Repetir confirmación devuelve el recibo existente. Repetir aplicación con mismo UUID/contenido devuelve la aplicación; cambiar el contenido con el mismo UUID se rechaza.
- Bloqueo de cuenta antes de lecturas de permisos, seguido de operación, captura, productos y originales. Lecturas actuales con bloqueo para consumos/aplicaciones; transacciones con reintento de bloqueo. Se probaron procesos competidores en SQLite desechable; MySQL sigue pendiente de ejecución real.
- Conciliación física compara cantidades esperadas por producto/unidad con `inventory_balances`. Conciliación financiera deriva el saldo desde condiciones de entregas/ventas/devoluciones/ajustes/aplicaciones y lo compara contra el libro.
- El estado financiero respeta fecha final e incluye saldo inicial anterior a la fecha inicial. Sus filtros no recalculan un saldo parcial falso. Los indicadores de mercancía/pagos son acumulados hasta la fecha final; pendientes e incidencias son actuales. La conciliación física indica explícitamente su fecha actual. Temporada selecciona el intervalo de cortes etiquetados con ese nombre.
- Cortes manuales guardan el historial financiero completo del periodo y las referencias de operaciones; no reinician saldos. Bloquean contabilizaciones retroactivas hasta la fecha del último cierre. Requieren ausencia de reportes pendientes del periodo, diferencias e incidencias abiertas.

### Flujo y permisos

Estados: `draft → pending → confirmed`; revisión puede rechazar (`rejected`), devolver a borrador o cancelar antes de confirmar. Un pago confirmado se revierte (`reverted`) con una nueva operación. Las incidencias se resuelven con responsable/razón sin cambiar stock o dinero. Recepción del miembro es una operación separada de la entrega y solo existe una confirmación por entrega; diferencias quedan abiertas hasta resolución.

`commercial.view_all`, `manage`, `report`, `receive`, `deliver`, `prices`, `review`, `finance` se resuelven mediante `InventoryAccess`/permisos existentes. Root/admin conservan acceso administrativo. Finance tiene lectura global, reporte y finanzas. Warehouse tiene lectura global, reporte/revisión/entrega, pero necesita el permiso independiente de precios para confirmar entregas. Miembros solo ven sus cuentas: `can_report` permite reportar, `can_receive` permite documentar/confirmar recepción. Ningún miembro adquiere validación de pagos o ajustes por pertenencia. Revocar pertenencia protege también comprobantes.

Para mercancía regulada se requieren permiso existente `inventory.capture.regulated`, referencia, evidencia documental y casilla de revisión humana. Para movimientos físicos aplican también `inventory.dispatch`/`inventory.return`. Se comprueba almacén y disponibilidad con reservas/protección existentes. Vincular un Kardex ya confirmado exige igualdad exacta de producto, cantidad, origen y destino, ausencia de reversión y de otro vínculo. No se permite revertir directamente un Kardex vinculado eludiendo la conciliación comercial.

### API y navegación

Base móvil: `/api/commercial/accounts`, middleware `auth:api`. Base web equivalente: `/inventory/operations/commercial/accounts`, sesión y CSRF. Peticiones limitadas a 90/minuto; interpretación adicionalmente a 10/minuto.

| Método y ruta relativa | Acción |
| --- | --- |
| GET /, /context | Cuentas autorizadas/indicadores; capacidades y usuarios existentes para administradores |
| POST /; PUT /{account} | Crear/actualizar entidad comercial |
| POST /{account}/members | Vincular, modificar o revocar miembro |
| GET /{account}, /{account}/catalog | Estado, operaciones paginadas, miembros/cortes; custodia, productos y almacenes |
| POST /{account}/operations | Crear borrador idempotente (`request_id`, `text`) |
| GET, PUT /{account}/operations/{id} | Consultar; guardar revisión con `version` y `proposal` |
| POST …/{id}/upload, /process | Adjuntar evidencia versionada; interpretar/corregir borrador |
| POST …/{id}/submit, /confirm | Enviar reporte; validar con permiso correspondiente |
| POST …/{id}/cancel, /reject, /revise, /resolve | Decisión con razón auditada |
| POST …/{id}/apply | `request_id`, `amount`, `charge_id` opcional |
| POST …/{id}/reverse | `request_id`, `reason`; contrapartida del pago |
| GET /{account}/evidence/{evidence} | Archivo privado, sin caché ni URL pública |
| POST /{account}/cuts | `from`, `to`, `season` opcional |

Filtros de detalle: `from`, `to`, `season`, `type`, `status`, `folio`, `page`. Catálogo y cuentas admiten búsqueda/paginación. Respuestas `data`; errores de estado/importe son 422, permisos 403, referencia ajena 404 y versiones incompatibles se rechazan. El servidor deriva identidad, importes históricos y movimientos; nunca acepta saldos calculados por el cliente.

Panel: menú **Distribuidores y Puestos**, `/commercial`. Contiene indicadores, cuentas, miembros, custodia, captura unificada/manual, revisión, comprobantes, aplicaciones/reversiones, historial, estado y cortes. Antes de validar se ve el detalle enviado con artículos/importes y responsables.

Flutter: `/commercial-accounts` en la aplicación existente; accesos en los menús y entrada directa por capacidades comerciales del login. Las capacidades determinan la experiencia sin IDs nuevos de rol del backend; el rol comercial del cliente es un marcador interno. La API comprueba permisos en cada llamada. Borradores/adjuntos y solicitudes financieras pendientes se cifran por usuario con claves en almacenamiento seguro; cada cuenta tiene un ámbito separado. Al salir se eliminan todos los ámbitos del usuario. Recuperar una cuenta exige autorización en línea antes de abrir su borrador. Los reintentos financieros conservan UUID, cuenta, operación e importe.

### IA y evidencias

Se reutilizan `INVENTORY_AI_API_KEY`, `INVENTORY_AI_MODEL` e `INVENTORY_AI_TRANSCRIPTION_MODEL` y los modelos/timeouts configurados para inventario; la clave permanece en backend. Texto, imagen y PDF se envían al proveedor estructurado; audio usa la transcripción existente, conservada para no retranscribir en cada corrección. Hasta cinco archivos, 10 MB por archivo y 20 MB totales, MIME verificado e imágenes acotadas. Evidencias en disco privado `local`, con hash y detección de posible repetición dentro de la cuenta. No hay envío a WhatsApp ni confirmación bancaria automática.

La IA recibe un esquema sin herramientas, no genera autorizaciones/IDs y no confirma operaciones. Los IDs de su salida se descartan; candidatos se resuelven contra catálogo/custodia autorizados. Datos ausentes permanecen pendientes de aclaración. Un fallo conserva captura, evidencia y alternativa manual; no genera asientos. Capturas comerciales no se exponen en las rutas del inventario y quedan fuera de su purga automática. Los cuerpos comerciales están excluidos del interceptor de logs móvil. Las notificaciones locales llevan referencias y mensajes genéricos sin importes.

## Validación real y aceptación

Pruebas ejecutadas el 3 de diciembre de 2026; exclusivamente SQLite temporal/en memoria y servicios HTTP simulados. Las imágenes/documentos ficticios viven solo en pruebas.

| Comprobación | Resultado |
| --- | --- |
| Suite Laravel completa | 213 pruebas / 2,456 aserciones pasadas |
| Dominio comercial | 29 pruebas / 352 aserciones pasadas; incluye dos carreras entre procesos |
| Suite Flutter completa | 85 pruebas pasadas, incluidas interfaz a 390/900 px y aislamiento cifrado |
| Análisis Flutter de comercial, captura compartida, inventario y router | Sin incidencias |
| npm run build | Correcto |
| Navegador comercial móvil | 8 aserciones, resumen, captura manual, revisión, comprobante y reintento |
| Navegador comercial escritorio | 8 aserciones pasadas |
| Regresión de captura de inventario en navegador móvil | 7 aserciones pasadas |
| Estado de captura de inventario en Node | Reintento y recuperación correctos |
| Android debug | APK compilado |
| iOS simulador ARM64, sin firma | BUILD SUCCEEDED |

Checklist de los diez casos solicitados:

- [x] Cuenta vinculada y aislamiento por pertenencia, navegación móvil por capacidades.
- [x] Puesto con múltiples miembros y un único saldo compartido.
- [x] Abonos de $3,000/$2,000: comprobantes independientes y $5,000 pendiente después de aplicación explícita.
- [x] Foto de pago pendiente no cambia saldo; validación y aplicación autorizadas/idempotentes.
- [x] $30,000/$18,000/$12,000/$2,000: custodia $10,000 y deuda $6,000; conciliación física/financiera correcta.
- [x] Pago sin venta no inventa artículos ni ventas; dinero sin aplicar separado.
- [x] Confirmación/aplicación repetida, UUID distinto o cambiado y concurrencia real controlados.
- [x] Cuenta/operación/entrega/documento ajeno inaccesible y revocación efectiva.
- [x] Precios y modalidad histórica conservados al cambiar catálogo/cuenta; centavos fraccionados conservados.
- [x] Fallos de interpretación/transcripción conservan borrador/evidencia y permiten captura manual sin contabilizar.

También se probaron crédito sin doble cargo, devolución autorizada, reversión y estado de cuenta anterior estable, miembro que solo recibe, permisos documentales, exceso de custodia/aplicación, cierre con diferencias, temporada y vínculo de Kardex sin duplicación. Las pruebas de proveedor verifican contratos de texto, voz, PDF e imagen con HTTP simulado, no una llamada real al servicio.

## Instalación y límites pendientes

Para un entorno de pruebas/staging: aplicar primero las migraciones aditivas con el PHP compatible del proyecto, configurar el proveedor existente, compilar recursos, crear cuentas reales con principal activo, vincular miembros y conceder permisos explícitos. Verificar respaldo, migración y concurrencia en el motor real antes de producción. No se ejecutaron migraciones en la base de trabajo, no se desplegó ni se crearon registros comerciales ficticios en ella.

Pendiente de validación externa: MySQL/MariaDB con conexiones reales, proveedor IA real con sus credenciales/cuotas, dispositivos físicos (cámara/micrófono/permisos), usuarios finales y objetivo de captura menor a 30 segundos. Los permisos de distribución documental necesitan revisión humana del negocio. Las advertencias preexistentes de herramientas nativas no motivaron cambios de dependencias.

Límites deliberados del MVP: lectura móvil de imágenes/audio y carga de PDF; el PDF se consulta en el panel protegido, sin exportación/compartición pública. No hay modo de consulta financiera sin conexión ni recuperación de una cuenta sin autorizarla en línea. La recepción es por entrega completa, con diferencia documentada como incidencia. Activos individuales se rechazan; ajustes físicos/correcciones de ventas confirmadas requieren el procedimiento administrativo de inventario y conciliación, sin edición directa ni reversión comercial automática de mercancía. Ajustes monetarios firmados cubren descuentos/correcciones autorizados, sin motor de promociones. La retención/purga de documentos comerciales requiere definir una política del negocio; no se borran automáticamente pruebas de operaciones reportadas/confirmadas. El listado administrativo calcula resúmenes por cuenta y debe optimizarse si el volumen de cuentas crece sustancialmente.

Fuera de alcance conforme a la solicitud: conciliación bancaria automática, contabilidad externa, WhatsApp, reportes/consultas conversacionales avanzados y cortes automáticos.

## Archivos modificados o agregados en esta entrega

- `README.md`
- `app/Http/Controllers/API/AuthController.php`
- `app/Http/Controllers/API/CommercialController.php`
- `app/Http/Controllers/API/IntelligentInventoryController.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/Commercial/AccountService.php`
- `app/Services/Commercial/CommercialAccess.php`
- `app/Services/Commercial/CommercialCaptureService.php`
- `app/Services/Commercial/CommercialInterpreter.php`
- `app/Services/Commercial/CommercialNotifications.php`
- `app/Services/Commercial/Fixed.php`
- `app/Services/Commercial/OpenAiCommercialInterpreter.php`
- `app/Services/Commercial/OperationService.php`
- `app/Services/Commercial/StatementService.php`
- `app/Services/IntelligentInventory/CaptureMedia.php`
- `app/Services/IntelligentInventory/CaptureService.php`
- `app/Services/IntelligentInventory/OpenAiCaptureInterpreter.php`
- `app/Services/IntelligentInventory/StructuredCaptureClient.php`
- `app/Services/Inventory/InventoryMovementService.php`
- `app/Services/Mobile/MobileNotificationService.php`
- `config/inventory.php`
- `database/migrations/2026_12_03_000002_create_commercial_accounts.php`
- `docs/COMMERCIAL_ACCOUNTS.md`
- `resources/js/app.js`
- `resources/js/capture-voice.js`
- `resources/js/commercial-panel.js`
- `resources/js/intelligent-inventory.js`
- `resources/views/panel/commercial/index.blade.php`
- `resources/views/templates/adminlte.blade.php`
- `routes/api.php`
- `routes/commercial.php`
- `routes/console.php`
- `routes/web.php`
- `tests/Browser/commercial.html`
- `tests/Browser/run-inventory-constraints.mjs`
- `tests/Feature/Commercial/CommercialConcurrencyTest.php`
- `tests/Feature/Commercial/CommercialTest.php`
