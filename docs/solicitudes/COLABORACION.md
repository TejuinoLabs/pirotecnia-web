# Solicitudes del catálogo y colaboración con el POS

> Comportamiento actual: el enlace privado permite consultar y modificar sin código obligatorio. La verificación por correo es opcional; esta decisión sustituye los requisitos anteriores de correo verificado. Ver [seguimiento sencillo](SEGUIMIENTO_SENCILLO.md).

Implementado el 14 de diciembre de 2026. Conserva el diseño del panel y del catálogo. No sustituye el carrito privado, las ventas suspendidas ni la revisión administrativa.

## Uso

El cliente envía una solicitud o pulsa **Solicitar ayuda con este borrador**. La segunda acción comparte exclusivamente esa solicitud y exige correo; aún falta enviarla a revisión final. En el enlace de seguimiento, **Enviar código al correo registrado** permite abrir propuestas y conversación. El código vence en diez minutos, admite cinco intentos y solo sirve en la sesión que lo pidió. El acceso verificado dura ocho horas y corresponde a una sola solicitud.

Desde **Solicitudes → Propuestas y conversación**, el empleado puede comentar, solicitar información y proponer presentaciones/cantidades con un motivo. El cliente compara original y propuesta, acepta esa versión o solicita cambios. Revisar la dirección/tarifa desde el editor administrativo también crea una propuesta. La aceptación no confirma la venta, ni registra pagos, inventario o entrega. Cambiar productos o tarifa invalida la aceptación y la autorización previa de entrega.

Los contadores distinguen avisos sin leer, solicitudes sin responsable, en revisión, esperando respuesta y vencidas por espera. Marcar un aviso leído no cierra su solicitud. El centro existente conserva filtros, responsable e historial administrativo; la conversación agrega historial de versiones, con carga de actividad anterior en páginas de cien registros. En el POS se usa el indicador de la cabecera para no tapar el cobro; en las demás pantallas hay un indicador desplegable persistente.

## Arquitectura y contratos

- `RequestCollaboration`: originales cifrados, propuestas, aceptación exacta, historial, control de versión e idempotencia. Las operaciones comparten una transacción y bloquean solicitud y colaboración en ese orden. Misma UUID y mismo contenido devuelven el estado; UUID reutilizada con otro contenido o versión obsoleta devuelve 409. Nunca ejecuta checkout.
- `RequestAttention`: notificaciones persistentes, resumen agregado sin descifrar toda la bandeja, recordatorios deduplicados por solicitud, usuario y período.
- `CollaborationController`: autorización del empleado, código de identidad, acceso temporal y canales privados. Una URL cifrada de seguimiento sola no permite consultar información personal, modificar ni suscribirse.
- `request-collaboration.js`: estado independiente, propuesta local, operación pendiente con UUID estable, protección ante respuestas atrasadas y comparación explícita de conflictos. No lee ni escribe almacenamiento de carritos POS. Una respuesta perdida se reintenta con la misma operación. No se descarta una operación incierta automáticamente. La captura se conserva en memoria y se advierte al salir; no hay edición fuera de línea persistente.
- `request-attention.js`: resumen cada cinco segundos, avisos visuales y opciones explícitas de audio/notificación. Web Locks y almacenamiento por usuario evitan repetir una alerta entre pestañas. Sin Web Locks se mantienen los avisos visuales. Una pestaña oculta no consume la alerta de otra visible. No abre modales ni mueve el foco.

No había Reverb ni infraestructura de broadcasting configurada. Se eligió SSE privado de respuestas breves con cursor `Last-Event-ID` y reconexión de 2,5 segundos para liberar trabajadores PHP; no hay conexión PHP bloqueada esperando eventos ni dependencia nueva. El evento `revision` solo transporta una versión compuesta, nunca datos personales. Tras recibirlo se consulta el estado autorizado. Sin EventSource o al fallar la conexión, consulta cada cuatro segundos y vuelve a intentar SSE. Esto da actualización periódica cercana al tiempo real, no WebSocket de latencia garantizada. Cada reconexión vuelve a validar sesión y permisos. No existen canales públicos ni suscripciones por ID predecible sin autorización.

| Ruta | Acceso y efecto |
| --- | --- |
| `GET /cashier/solicitudes/{id}/colaborar` | Página del empleado, `sales.record_own` |
| `GET/POST /inventory/operations/cashier/public-requests/{id}/collaboration` | Estado / operación versionada, sesión y CSRF |
| `GET /inventory/operations/cashier/public-requests/{id}/collaboration/events` | SSE autorizado del empleado |
| `GET /inventory/operations/cashier/request-attention` | Contadores y últimos 25 avisos del usuario |
| `POST /inventory/operations/cashier/request-attention/{uuid}/read` | Leer solo un aviso propio |
| `POST /pedido/{token}/challenge` y `/verify` | Código al correo original, con límites por sesión, solicitud e IP |
| `GET/POST /pedido/{token}/collaboration` | Estado / operación de cliente verificado |
| `GET /pedido/{token}/events` | SSE de cliente verificado, limitado a su solicitud |
| `POST /pedido/{token}/collaboration/read` | Lectura monotónica, sin modificar aceptación ni ciclo de solicitud |

Las rutas cashier también están disponibles bajo `/api/cashier` mediante el grupo existente. GET de colaboración acepta `before_revision` positivo para historial. POST recibe `revision`, `operation_id` UUID, `action`, `message`; `propose` requiere `items` y `accept` requiere `proposal_revision`. Respuestas privadas usan `Cache-Control: private, no-store`. Las propuestas solo resuelven presentaciones publicadas elegibles mediante el servicio de catálogo existente. No cambian identificadores ni eliminan controles de publicación/revisión.

El permiso `sales.record_own` permite leer. Escribir requiere que la solicitud esté sin asignar o asignada al empleado; las reasignaciones conservan el flujo administrativo existente. Confirmación, entrega y conversión mantienen sus permisos y revisiones independientes. El cliente no puede aprobarse una propuesta propia ni enviar acciones de empleado. La creación de un borrador POS o un estado terminal bloquean cambios colaborativos.

## Datos y despliegue

Migración aditiva `2027_01_02_000001_create_public_request_collaboration.php`: tablas `public_request_collaborations`, `public_request_activities`, `public_request_access_challenges` e índice de atención por estado/responsable/fecha. Originales y contenido de actividad se cifran con la `APP_KEY` existente; no cambiarla. Las solicitudes históricas se inicializan al abrirlas: recuperan productos y tarifa originales de las auditorías disponibles; si no existen, la UI identifica la captura histórica disponible y no inventa un original. Las propuestas de envío exponen únicamente estado y tarifa, nunca coordenadas del negocio ni configuración privada.

1. Desplegar código y ejecutar la migración aditiva; compilar con `npm run build` y publicar los assets de Vite.
2. `PUBLIC_REQUEST_COLLABORATION_ENABLED=true` activa colaboración si la tabla existe. Con `false` las solicitudes normales siguen funcionando y se oculta/rechaza la asistencia nueva. Las propuestas pendientes conservan su bloqueo de aceptación incluso con el flag apagado; para resolverlas se debe reactivar la colaboración. No borrar tablas ni historial para revertir código; `down` rechaza borrar colaboraciones existentes.
3. Configurar correo real y un worker de cola del proyecto para actualizaciones. El código de acceso se envía directamente; las actualizaciones se encolan después del commit. `MAIL_MAILER=log` no entrega correo al cliente. No se envió correo real en las pruebas.
4. Ejecutar el scheduler Laravel. `public-requests:remind` se programa cada minuto sin solapamiento. `PUBLIC_REQUEST_REMINDER_MINUTES=15` controla espera y repetición (mínimo efectivo cinco minutos). El aviso no reasigna ni cierra solicitudes.
5. Mantener HTTPS y cookies seguras. El proxy debe conservar `text/event-stream`, no almacenar respuestas privadas ni bufferizar SSE. El fallback funciona si SSE no está disponible. No se agregaron servicios de broadcasting ni dependencias.

Las notificaciones del sistema requieren permiso explícito y la página abierta; no son Web Push con navegador cerrado. El audio depende del gesto y de las restricciones del navegador. Las solicitudes antiguas sin correo conservan seguimiento básico, pero no adquieren acceso colaborativo automáticamente: necesitan un proceso humano de verificación. No se asocian cuentas por coincidencia de correo/teléfono.

## Rendimiento: diagnóstico y resultados

Muestra local representativa: 326 productos, 221 raíces y 207 presentaciones. Siete ejecuciones por escenario antes/después usando el mismo usuario autorizado y servicios completos de catálogo/caja/precios, más serialización JSON. Consultas de solo lectura; cualquier escritura incidental de medios se revirtió. Mediciones en `evidencia/rendimiento.json`, sin datos de clientes ni parámetros SQL.

| Servicio + serialización | p50 antes → después (ms) | p95 antes → después (ms) | Consultas antes → después | JSON (bytes) |
| --- | --- | --- | --- | --- |
| Sin filtro | 126,67 → 107,70 | 164,85 → 109,86 | 113 → 78 | 308242 |
| Nombre | 105,30 → 79,03 | 127,86 → 80,15 | 97 → 62 | 3984 |
| SKU | 99,11 → 81,96 | 101,63 → 87,72 | 97 → 62 | 7418 |

Causas: consultas repetidas de permisos dentro de una misma construcción de respuesta, normalización reiterada de texto, columnas completas en relaciones de búsqueda y sondeo del inbox completo del POS. Se reutiliza el conjunto efectivo de permisos únicamente durante esa respuesta; no hay caché persistente de autorización ni precios por usuario. Se seleccionan columnas necesarias y se reutiliza normalización por operación. El camino ASCII evita transliteración innecesaria; tildes siguen el normalizador existente. La coincidencia conserva alias, familias, presentaciones, términos múltiples y ceros iniciales.

EXPLAIN de búsqueda exacta SKU: índice existente `product_presentations_ref_unique`, acceso `const`, una fila, `Using index`. No se añadió otro índice SKU redundante ni un motor externo para este tamaño. La búsqueda textual conserva su ranking y resultados acotados; el costo de construir candidatos puede volver a crecer con catálogos mayores. El único índice nuevo corresponde a la bandeja de solicitudes.

En el navegador la búsqueda POS usa estado JavaScript, debounce configurable de 150 ms, AbortController y descarte de respuestas atrasadas; no depende de hidratación Livewire por tecla, no desmonta el componente ni reemplaza el input. El resumen ligero reemplaza el sondeo repetido de la bandeja completa y se comparte en memoria dentro de la misma página. No se cachean resultados sensibles entre usuarios.

Estas cifras **no son p95 HTTP de producción**: excluyen red, proxy, TLS, carga concurrente y DOM. Siete muestras no sustituyen una prueba de carga. El p95 del servicio cumple <200 ms local; las búsquedas de nombre/SKU quedaron <100 ms, la carga sin filtro no. El payload sin filtro de 308 KB continúa siendo un costo de arranque. Foco/caret y respuestas obsoletas están probados; no se instrumentó la meta de 50 ms de feedback en dispositivos físicos. No se hicieron reemplazos masivos de caracteres ni cambios destructivos de datos.

## Verificación

- PHPUnit: 110 pruebas y 1112 aserciones, incluyendo catálogo, propuestas, aislamiento, permisos, códigos, concurrencia, idempotencia, recordatorios, historial paginado, feature flag, búsqueda y regresiones POS/carritos/precios/cobro mixto. Comando: `php85 -d memory_limit=512M vendor/bin/phpunit --filter='PublicRequestCollaborationTest|PublicCatalogRequestTest|ProductSearchTest|CashierResolutionTest|PosTypePricesTest|PosMixedCheckoutTest|PosDraftTest'`. Se utilizó 512 MB porque el conjunto PDF existente excede 128 MB en Dompdf; no se cambió configuración productiva.
- JavaScript: 17 pruebas de colaboración, carreras, reconexión/reintento lógico, captura local, deduplicación entre pestañas, permisos de notificación y búsquedas cancelables. `node --test tests/Browser/request-collaboration.test.mjs tests/Browser/live-search.test.mjs`.
- Chrome E2E: código de correo real en transporte de prueba, dos pestañas cliente/administrador, aislamiento entre solicitudes, SSE, propuesta/aceptación/invalidation, conflicto con conservación de foco/caret, lectura sin resolución y ningún cambio adicional en ventas/inventario. Base SQLite nueva exclusivamente sintética; no se usó producción. Script `tests/Browser/request-collaboration-e2e.mjs`, seed y router de prueba contiguos, nunca desplegarlos como rutas productivas.
- Escritorio 1440×1000, iPad emulado 768×1024 y móvil 390×844 sin desbordamiento horizontal. Capturas y resultados en `evidencia/`. Se conserva tamaño de fuente heredado, foco visible y controles de 48 px.
- Vite compila; conserva advertencia de chunk >500 KB. Pint y `git diff --check` aplicados.

Pendiente de validación física: Safari/iPhone/iPad/PWA con restricciones de audio, correo real, vencimiento de sesión con varias pestañas, proxy SSE productivo, permisos de notificación, teclado y modo baja visión real, latencia/carga de red y concurrencia MySQL de producción. Las pruebas SQLite y Chrome no acreditan estos escenarios. La página debe permanecer abierta para conservar captura local; no se agregó un editor offline ni se modificó Flutter.

## Archivos modificados

Backend: `app/Http/Controllers/PublicCatalog/CollaborationController.php`, `Website/PublicCatalogController.php`, middleware `AuthorizationBoundary.php`, servicios `PublicCatalog/{PublicCatalogService,RequestCollaboration,RequestAttention}.php`, `Products/{ProductSearch,ProductPresentationCatalog}.php`, mailables `PublicRequestAccessCode`/`PublicRequestUpdate`, configuración `public_requests.php`, `.env.example`, migración y rutas web/cashier/console.

Interfaz: `resources/js/{app,cashier-pos,live-search,pos-commercial,public-catalog,public-request-workspace,request-collaboration,request-customer,request-attention}.js`; `resources/css/request-collaboration.css`; Blade de catálogo/seguimiento, caja, centro de solicitudes, página de colaboración, layout admin y componentes `request-collaboration`/`request-attention`; entradas Vite. Pruebas: `PublicRequestCollaborationTest`, adaptación de `Authorization/PublicCatalogRequestTest`, pruebas JS y los tres archivos E2E de colaboración. Diagramas en [DIAGRAMAS.md](DIAGRAMAS.md).

## Corrección del aviso superpuesto

El indicador fijo de la esquina inferior podía cubrir acciones, incluido «Revisar requisitos». Ahora el control ocupa espacio en la cabecera, reemplazando el icono de notificaciones sin acción; muestra un contador compacto y conserva el detalle bajo interacción explícita. El desplegable queda limitado al ancho y alto disponibles, se cierra al pulsar fuera o Escape y devuelve el foco al control. En POS continúa el indicador propio de caja.

Cambios: componente `request-attention`, ubicación en el layout `adminlte` y CSS de colaboración. Verificado con `node tests/Browser/request-attention-layout.mjs`: escritorio, iPad, móvil y texto ampliado al 150 %, control dentro de la cabecera sin superposición sobre acciones, desplegable dentro de pantalla y cierre/foco correctos. Evidencia en [avisos-cabecera](evidencia/avisos-cabecera/). Comprobación en Chrome emulado; no acredita Safari físico. Vite y Blade compilan; publicar el CSS y los templates actualizados no requiere otra migración.

## Edición del cliente mediante el catálogo habitual

El editor de propuestas técnico queda reservado al equipo. La experiencia del cliente se simplificó y reutiliza el catálogo/carrito públicos con un borrador privado y reenvío de la misma solicitud: [flujo, seguridad, migración, pruebas y capturas](REVISION_DESDE_CARRITO.md). La sesión de seguimiento verificada se recupera sin repetir el código mientras siga vigente.

### Cancelación administrativa

En **Comercial → Solicitudes → Abrir solicitud**, el administrador dispone del botón **Cancelar solicitud** en la barra de acciones, sin desplegar opciones administrativas. La acción pide confirmación, conserva el responsable original y registra quién canceló en el historial. Puede cancelar solicitudes abiertas atendidas por otro empleado sin reasignarlas; los empleados conservan las restricciones de asignación existentes.

La revisión enviada debe coincidir con la actual: una captura desactualizada exige recargar. La solicitud cancelada pasa al historial y el enlace del cliente queda en consulta; sus borradores no pueden confirmarse como ventas. Una solicitud completada o con una venta confirmada no puede cancelarse por esta vía; la venta se gestiona desde el POS. La cancelación de la solicitud no revierte pagos ni movimientos de inventario.
