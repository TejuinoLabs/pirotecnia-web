# Continuidad del POS — P0

Fecha: 2026-12-20. Trabajo local, sin despliegue ni commits. Requisitos originales: [REQUERIMIENTOS.md](REQUERIMIENTOS.md). Se conserva el trabajo previo de cuentas múltiples, consignaciones, permisos y notas públicas. Flutter no participa en este incidente del POS web y no se modifica.

## Evidencia y alcance

Causa reproducida: el error de catálogo conservaba `priceDraft.request` para idempotencia, mientras Blade deshabilitaba las alternativas usando esa misma presencia. Una operación recuperable terminaba impidiendo salir del flujo de precio. La petición debe conservarse; las alternativas deben depender de sus propias reglas, no de que exista esa petición.

Otras causas reproducidas durante esta implementación:

- El cliente anterior confundía HTML, sesión/CSRF, infraestructura y confirmaciones desconocidas con un único error de comunicación y no imponía un plazo real a todas las lecturas.
- Un resultado tardío podía aplicar sus efectos sobre el estado visible después de cambiar de cuenta. Precio y alta de catálogo ahora conservan origen y resultado independientemente del modal.
- El respaldo de emergencia necesitaba funcionar aun sin habilitar cuentas múltiples o la retención ordinaria del borrador.
- Respaldos de dos pestañas para una cuenta requerían claves distintas por instancia de página. No se descarta ninguna versión al resolver el conflicto.
- El arranque y pageshow podían inicializar recuperación simultáneamente y duplicar claves de filas en Alpine. La apertura ahora comparte una promesa y evita repetir claves.
- La recuperación de un respaldo con contacto omitido debe hidratar esos campos desde la proyección autorizada del servidor. Se verifica que abrir un respaldo limpio no genere un guardado con contacto vacío ni cambie su estado a pendiente.
- Chrome detectó que `structuredClone` rechaza proxies de Alpine y que los temporizadores nativos no deben invocarse como métodos de la cola. Se corrigieron ambos problemas en la nueva cola antes de cerrar la validación.

No está demostrada la causa única del incidente de producción. Siguen pendientes de evidencia real: expiración efectiva de Safari/iPad, suspensión del proceso por iOS, cambio de WiFi, respuesta del proxy y saturación del límite anterior. No se consultaron cookies, configuración efectiva ni registros de producción. `config/session.php` tiene 120 minutos y SameSite=lax por defecto, ambos configurables; no se alteraron para prolongar sesiones.

## Auditoría de estados

| Estado | Responsable / liberación | Tratamiento al fallar |
|---|---|---|
| `busy` | `run` y operaciones financieras; `finally` | Se conserva para operaciones que necesitan exclusión; transporte acotado. No se usa para el guardado independiente de precios. |
| `locked` | Getter del POS | Conserva cobro pendiente, recuperación, permisos y cuenta no editable. Catálogo cargando, promoción aplicándose y solicitud de cliente pendiente ya no bloquean toda la captura. El cobro sí valida esas dependencias. |
| `pending` | Confirmación financiera del servidor / reconciliación explícita | Nunca reintento automático de cobro. Cerrar el modal no borra la intención. |
| `priceSaving` | Revisión de precio en vuelo / `finally` o cierre | Solo afecta guardar esa revisión; puede cerrar, usar temporal, pendiente o existente cuando corresponda. |
| `priceDraft` | Apertura/cierre del modal | Cierre conserva revisión separada en `priceReviews`. |
| `priceDraft.request` | Primer intento; se mantiene si resultado desconocido | Mismo UUID y cuerpo al reintentar. Rechazo definitivo permite corregir; 429 conserva petición. Catálogo y línea se confirman por separado. |
| `draftRequest` | Instantánea inmutable por cuenta | Primero reconcilia esa instantánea, después guarda los cambios más nuevos. 422 libera el cuerpo rechazado; 409 exige comparación. |
| `draftSaving`, `draftSavePromise` | Borrador legacy / `finally` | No impiden agregar productos; no quedan esperando una petición ilimitada. |
| `draftReady`, `draftClosed` | Inicialización / estado autorizado del servidor | No se fuerza ready antes de cargar ni se reabre una cuenta finalizada. |
| `recoveryRequired` | Recuperación ordinaria del borrador | Se mantiene la decisión explícita, con comparación y respaldo. |
| `accountLoading` | Selección / `finally` | Solo se aplica una respuesta a su cuenta. Se preservan frames independientes. |
| `accountEditable` | Permisos y estado de cuenta del servidor | No se eluden permisos ni se editan cuentas cobradas/listas para cobro. |
| `accountError` | Mensaje de la operación | No es un bloqueo global. |
| `catalogLoading` | Controlador de búsqueda y secuencia | No vacía carrito ni impide capturar desde datos ya cargados. |
| `customerRequest` | Registro explícito de cliente | Conserva idempotencia y bloquea cobro hasta resolver identidad; permite capturar productos independientes. |
| `captureRequest` | Alta de catálogo y origen inmutable | Puede cerrar/reabrir mientras está pendiente; confirmación tardía no agrega en otra cuenta. No reintenta automáticamente altas. |
| `promotionApplying` | Aplicación y `finally` | No borra ni inmoviliza líneas; el cobro exige promoción consistente con la instantánea actual. |

## Diseño implementado

`pos-http.js` concentra clasificación de los códigos solicitados, HTML/login, red, timeout y cancelación. El plazo por defecto es 20 s y alcanza la lectura del cuerpo aunque fetch ignore el abort. Se conserva HTTP y el estado confirmado/rechazado/desconocido/no enviado. Correlación UUID por petición. Un 419 consulta sesión con límite de 12 s y realiza como máximo un reintento con el mismo cuerpo y contexto CSRF vigente. La identidad autenticada debe coincidir; no se desactiva CSRF ni se rota el token desde un GET.

`pos-price-review.js` separa revisión, petición de catálogo, resultado y agregado. La respuesta actualiza ofertas del contexto correspondiente y no reescribe precios ya capturados. El agregado verifica cuenta, sucursal, tarifa, revisión original y cantidad, y solo se ejecuta una vez. Cerrar conserva los datos para revisar después. Las operaciones confirmadas automáticamente no agregan líneas automáticamente.

`pos-continuity.js` reutiliza `pos-account-vault.js` (IndexedDB cifrado) y la misma clave por usuario/dispositivo del servidor. Guarda por página y cuenta: líneas, modalidad, descuentos, precios, promociones, revisión, petición de borrador pendiente y revisiones de catálogo. Omite contacto innecesario y referencias de pago; una petición comercial no financiera congelada conserva sus datos exactos mientras necesita reconciliarse. No guarda credenciales ni tokens de sesión. Sin IndexedDB muestra estado rojo y no borra el carrito en memoria. No hay limpieza indiscriminada de almacenamiento.

Los eventos visibilitychange/pagehide/pageshow/online/offline protegen y revalidan sin recargar. Un cambio de accesos cancela la redirección automática del POS; ofrece autenticación en otra pestaña y comprueba la misma identidad al volver. La persistencia no depende de cerrar la página.

La recuperación compara versión, líneas y servidor. Conserva copia antes de elegir servidor, bloquea sincronización ante conflicto y requiere consultar el estado remoto antes de reemplazar el carrito con un respaldo. No reabre estados confirmed/cancelled/merged/consigned. Los respaldos de otras pestañas permanecen accesibles. Las cuentas administradas reutilizan el diálogo de conflicto existente para guardar una versión local después de comparar.

`pos-sync-queue.js` permite solo `draft` y `price`, con carriles por cuenta, hasta cinco reintentos automáticos, espera progresiva y jitter, y respeto de Retry-After. Errores de permisos/validación/conflicto detienen la cola. Las intenciones quedan respaldadas; al recargar se reconstruyen las revisiones seguras. Cobros, ventas y consignaciones financieras exigen acción explícita y reconciliación. El endpoint de resultados consulta la clave de idempotencia existente del mismo usuario y sucursal; ausencia significa UNKNOWN y no autoriza repetir un cobro con nueva clave.

## API, migración y límites

Nuevas rutas bajo ambos prefijos existentes `/api/cashier` y `/inventory/operations/cashier`:

- `GET /session`: identidad, CSRF de sesión actual, revisión de autorización y versión backend; respuesta privada sin caché.
- `GET /recovery/bootstrap`: clave del vault solo para el usuario/dispositivo autenticado. Si falta tabla, available=false y advertencia explícita.
- `GET /recovery/requests/{uuid}?location_id=...`: resultado financiero propio y autorizado, CONFIRMED o UNKNOWN; sin mutación.
- `POST /incidents`: máximo 30 eventos con esquema restringido, sin cuerpos comerciales ni mensajes arbitrarios.

Migración aditiva `2026_12_20_235900_enable_pos_emergency_recovery`: crea `pos_account_devices` solo si no existe; comparte tabla con la migración previa de cuentas y la vuelve compatible con ambos órdenes. No modifica borradores, ventas ni existencias. El hotfix HTTP/modal funciona sin migración; el respaldo cifrado necesita la tabla y lo informa cuando falta. No se ejecutó en la base habitual ni en producción.

Se sustituye el único cupo de 90/min del POS por cupos por usuario y clase: lectura 360, borradores 240, catálogo 60, finanzas 90, sesión 30 y diagnóstico 12. Se mantiene autenticación/autorización/CSRF y el límite financiero; no se elimina throttle. Configuración en `config/pos.php`. Las rutas ajenas no cambian de cupo. Las mediciones sintéticas no prueban que producción haya alcanzado el cupo anterior.

## Soporte y retención

Referencia visible `POS-` + 12 dígitos hexadecimales, copiable. `X-POS-Correlation-ID` correlaciona peticiones y backend. Ring local de 30 acciones sanitizadas, retención de 24 horas, hasta tres envíos automáticos por página y envío manual. Al volver la conexión se puede enviar el diagnóstico retenido. No incluye carrito, clientes completos, contraseñas, cookies, tokens ni referencias bancarias.

Canal Laravel `pos_incidents`, archivos diarios `storage/logs/pos-incidents-YYYY-MM-DD.log`, retención 14 días. Buscar la referencia visible o el UUID de correlación con `rg 'POS-ABCDEF123456' storage/logs/pos-incidents-*.log`. Registra `pos_client_incident` y fallos HTTP `pos_http_failure`; el logger no debe hacer fallar la operación comercial. Las pruebas usan storage temporal, no el de producción.

El vault conserva los respaldos para recuperación explícita y no los purga silenciosamente. Su crecimiento depende de cuentas/pestañas utilizadas; ante cuota agotada avisa que no hay respaldo confirmado. El plazo de 24 h es de diagnóstico, no una promesa de conservación del navegador para carritos: el sistema operativo puede desalojar almacenamiento local.

## Rollback

Revertir exclusivamente los cambios P0 de código y assets como una entrega conjunta revisada, preservando el trabajo previo no relacionado. No usar reset/clean masivos. No ejecutar down de la migración de claves: se protege deliberadamente para no inutilizar carritos cifrados. Conservar `pos_account_devices`, borradores e IndexedDB; volver al código previo puede ocultar la recuperación nueva, pero no debe borrar sus registros. No revocar la clave de aplicación. Desactivar cuentas múltiples no desactiva la protección de emergencia legacy.

## Estándares aplicados

TejuinoLabs core: errores explícitos y contratos, idempotencia y reintentos acotados (CORE-ERR-001/002 y CORE-API-001/002), concurrencia, privacidad y pruebas. Stack Laravel: servicio de aplicación delgado, validación/autorización por recurso, migración compatible y pruebas de límites. Se reutilizan el vault, idempotencia, transacciones, borradores, permisos y proyecciones existentes, sin dependencias nuevas ni un segundo motor financiero.

Resultados y límites de aceptación: [VALIDACION.md](VALIDACION.md). Lista de archivos P0: [ARCHIVOS.md](ARCHIVOS.md).
