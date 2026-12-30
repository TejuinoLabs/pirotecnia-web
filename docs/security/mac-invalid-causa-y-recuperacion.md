# Incidencia de cifrado: The MAC is invalid

## Alcance y evidencia

Diagnóstico realizado únicamente en MySQL de loopback del entorno local de Laravel Herd, con PHP 8.5.10/Laravel 12. No se accedió a producción ni se modificaron claves, credenciales, cookies, sesiones o registros cifrados. No se ejecutó `key:generate`, limpieza masiva, recifrado ni despliegue.

El stack de 83 frames de `storage/logs/laravel.log`, observado en solicitudes de Herd, sitúa la excepción en:

1. `WebsitePlatformAdminController::index`, al renderizar `panel.website.platform`.
2. La vista accede a `$record->contact['name']` en el listado de solicitudes.
3. Eloquent ejecuta `getAttribute` → `castAttribute` → `fromEncryptedString` para el cast `encrypted:array` de `WebsiteEventRequest.contact`.
4. `Encrypter::decrypt` rechaza la autenticación MAC del valor almacenado.

El stack completo saneado está en `mac-invalid-stack-saneado.txt`. Se omitieron todos los argumentos para evitar reproducir ciphertexts o información privada. La presencia de `EncryptCookies` y `StartSession` en frames posteriores corresponde a la cadena normal de middleware: **no es el punto que lanza esta excepción**.

## Causa técnica confirmada y límite del diagnóstico

El registro local de solicitud también falla al leer `details`. Los valores conservan un sobre de cifrado reconocible, pero no se autentican con ninguna clave actualmente configurada. No es un error de vista, formato de teléfono, conversión JSON ni un problema que se solucione eliminando cookies.

Comprobaciones de configuración, sin imprimir valores secretos:

- Cifrado configurado: AES-256-CBC.
- Clave presente, de longitud válida; coincide con el valor de `.env` y con la instancia de Encrypter utilizada por CLI.
- Cifrado/descifrado de un dato sintético nuevo: correcto.
- Caché de configuración: no existe. No se limpió una caché sana ni se cambió la clave.
- Claves anteriores configuradas: cero.
- Sesiones: base de datos; middleware de cookies cifradas presente. No se invalidaron sesiones.
- El entorno local declara `APP_ENV=Production` y `APP_DEBUG=true`. Esto no causa un MAC inválido, pero puede resultar confuso al usar copias locales. Se recomienda una configuración local explícita y evitar depuración detallada con datos reales; no se cambiaron esos valores.

La prueba adicional encontró 99 campos no vacíos: 5 legibles y 94 con autenticación fallida. Hay datos legibles junto a datos no autenticables, de modo que la instancia actual de cifrado sí funciona. Esto es compatible con una mezcla de registros de distintos entornos, claves históricas o fixtures. **No puede afirmarse cuál fue la clave original ni descartarse una alteración del ciphertext sin disponer de una fuente legítima de comparación.** No se consultó ni copió una clave de producción.

| Columna local | Campos con MAC no verificable |
| --- | ---: |
| `website_event_requests.contact` | 1 |
| `website_event_requests.details` | 1 |
| `website_verifications.delivery` | 7 |
| `public_catalog_requests.customer` | 14 |
| `public_request_payments.provider_request` | 3 |
| `pos_drafts.payment_request` | 63 |
| `pos_receipt_shares.snapshot` | 1 |
| `pos_account_devices.vault_key` | 4 |

Los tokens persistidos revisados de `payment_provider_accounts` y los verificadores OAuth revisados sí se autentican. No se renovaron, reemplazaron ni enviaron a proveedores externos. Los conteos son de campos, no de personas ni necesariamente de registros distintos.

## Inventario de superficies

Los modelos con casts cifrados encontrados son:

- `WebsiteEventRequest`: `contact`, `details`.
- `WebsiteCustomerAction`: `payload`.
- `WebsiteQuotationPublication`: `snapshot`.
- `WebsiteQuotationVersion`: `snapshot`.

Las llamadas explícitas a `Crypt::decryptString`/`decrypt` están inventariadas en `cifrado-inventario-lecturas.md`. Incluyen enlaces, OTP y trabajos de correo, borradores, recibos, solicitudes públicas, colaboración, envíos, pagos y credenciales OAuth. La configuración empresarial del CMS no usa estos casts y no es el origen del stack investigado.

## Corrección implementada

- `EncryptedRecordReader` proporciona una frontera explícita: comprueba los atributos solicitados, devuelve un resultado marcado como ilegible para una presentación administrativa, y no sustituye valores en el modelo ni cambia sus casts. Registra una incidencia con referencia, tabla, identificador y nombres de campos; no registra valores, claves, hashes, tokens ni excepciones con argumentos.
- La pantalla anterior de Sitio y clientes y el Organizador muestran una advertencia referenciada para el registro afectado; los demás registros siguen disponibles. No se presentan datos ficticios como si fueran datos válidos.
- Las operaciones de revisión, cotización, aceptación y conversión que dependen de esa solicitud se bloquean dentro de la transacción, antes de modificar estados o crear operaciones. La preparación de aprobación de eventos también verifica la lectura antes de invocar la creación del evento.
- Una incidencia controlada responde HTTP 409. Las demás `DecryptException` no atendidas en otras fronteras responden HTTP 503 con un mensaje seguro, incluso con depuración habilitada y cuando Blade envuelve la excepción original. Se registra el tipo, referencia, ruta y origen del código, sin reenviar la excepción original ni su stack con argumentos al logger. No se convierten en una respuesta de éxito, en credenciales alternativas ni en una recuperación automática.
- El cifrado, sus verificaciones de integridad y el comportamiento de Laravel para cookies y sesiones permanecen activos.
- El comando `security:encryption-audit [--additional] [--json]` realiza una revisión de solo lectura y termina con código 1 si encuentra datos no autenticables. No imprime identificadores personales, valores, ciphertexts ni material de claves. `--additional` incorpora las columnas conocidas de pagos/credenciales/POS.

## Recuperación pendiente: requiere autorización expresa

No existe una recuperación matemática o por cambio de interfaz que permita leer estos valores sin una clave legítima válida. No se intentó adivinarla ni se generó una nueva.

Procedimiento propuesto, **no ejecutado**:

1. Confirmar la procedencia de la copia local y obtener del responsable autorizado la clave o claves usadas al cifrar esos registros, mediante el gestor seguro de secretos o respaldo autorizado. No pegarlas en chat, tickets, logs ni repositorio.
2. Preservar un respaldo y comprobar un registro identificado, en un proceso local aislado y de solo lectura. Si se autentica con la clave legítima, queda confirmada la incompatibilidad de claves. Si ninguna clave autorizada autentica, comparar el ciphertext con un respaldo confiable y tratarlo como una posible incidencia de integridad; no reemplazarlo por datos vacíos.
3. Con autorización específica para usar esa clave en el entorno local, puede configurarse el mecanismo nativo `APP_PREVIOUS_KEYS`, manteniendo intacta `APP_KEY`. Laravel permite lectura con claves anteriores compatibles con el cifrado configurado y sigue cifrando datos nuevos con la actual. Revisar que importar una clave de producción en local amplía el alcance de acceso a sus datos; esa decisión corresponde al responsable del entorno.
4. Si se confirma una configuración cacheada obsoleta en ese momento, reconstruir únicamente la configuración del entorno autorizado y reiniciar los procesos persistentes de Herd/colas que corresponda. El diagnóstico actual no encontró tal caché.
5. Volver a ejecutar el diagnóstico, sin mostrar contenido, y verificar los flujos afectados. La lectura con una clave anterior no implica recifrado ni publicación.
6. Un eventual recifrado necesita **otra autorización explícita**: selección de registros y columnas, prueba en seco, respaldo verificable, comparación de huella previa bajo bloqueo y posibilidad de recuperación. No se ha implementado ni ejecutado un comando de recifrado masivo.

Para tokens efímeros expirados puede corresponder iniciar una verificación nueva mediante su flujo normal, pero eso no recupera solicitudes o credenciales persistidas y no se utilizó para borrar información existente.

## Verificación

`EncryptionIntegrityTest` reproduce el error nativo con un sobre cifrado bajo una clave de prueba distinta, una alteración de MAC, las respuestas administrativas seguras, el bloqueo de operaciones, la ausencia de escritura, los logs saneados, el diagnóstico sin secretos, el control de acceso y la lectura con claves anteriores en un contenedor de pruebas aislado. Nunca altera `.env` ni datos reales.

## Resultado y estado de recuperación

La regresión final conjunta del CMS, Organizador e integridad pasó **119 pruebas y 1,172 comprobaciones**. La suite específica de integridad pasó **9 pruebas y 52 comprobaciones**, incluida una excepción real envuelta por Blade. El listado se comprobó contra MySQL local: respuesta 200, aviso de integridad visible y registro original sin modificaciones. El usuario autorizó una validación local de una clave anterior legítima, pero después confirmó que no dispone de ninguna clave. Por tanto, no se obtuvo ni probó una clave histórica y no se ejecutó recuperación ni recifrado. La procedencia concreta de los datos no autenticables permanece pendiente de una fuente de origen confiable.
