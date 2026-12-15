# Revisar una solicitud desde el carrito habitual

> Comportamiento actual: el enlace privado permite consultar y modificar sin código obligatorio. La verificación por correo es opcional; esta decisión sustituye los requisitos anteriores de correo verificado. Ver [seguimiento sencillo](SEGUIMIENTO_SENCILLO.md).

Implementado el 14 de diciembre de 2026. Sustituye el editor técnico del cliente por el catálogo y carrito públicos existentes. El editor administrativo se conserva.

## Recorrido

1. El seguimiento muestra el mensaje del equipo y un resumen de cantidades, precios o envío que cambiaron. Las acciones son **Estoy de acuerdo con los cambios**, **Modificar mi carrito** y **Tengo una duda**, según corresponda. La conformidad se refiere a la propuesta vigente; la historia anterior queda plegada. No se muestran números de versión ni controles administrativos al cliente.
2. **Modificar mi carrito** recupera la propuesta más reciente —o el borrador no enviado si ya existía— dentro de `/catalogo`, abriendo el carrito. Un aviso identifica la referencia original. Se reutilizan navegación, búsqueda, filtros, presentaciones elegibles, controles de cantidad, resumen y formulario de contacto del catálogo.
3. Los datos conocidos se restauran. Desde el carrito se puede reenviar directamente sin repetir el formulario; **Revisar o actualizar mis datos** permite corregirlos. El formulario conserva su validación y consentimiento previo, y solo exige dirección cuando se solicita envío.
4. **Volver a enviar solicitud** crea una actividad/revisión en la misma solicitud, invalida la conformidad anterior y devuelve su estado a revisión administrativa. No crea otra solicitud ni modifica carritos privados. Regresa al seguimiento con la verificación todavía vigente.
5. **Cancelar modificaciones** descarta únicamente el borrador no enviado y su copia local. No borra la solicitud, la propuesta administrativa ni el historial. Una duda se envía como comentario independiente y la respuesta más reciente del equipo aparece en el seguimiento.

```mermaid
flowchart LR
 A[Actualización del equipo] --> B[Seguimiento sencillo]
 B -->|De acuerdo| C[Conformidad exacta]
 B -->|Modificar mi carrito| D[Carrito público existente]
 B -->|Tengo una duda| Q[Conversación]
 D --> E[Borrador privado guardado]
 E -->|Volver a enviar| F[Misma solicitud: nueva revisión]
 E -->|Cancelar| B
 F --> G[Administrador recibe aviso]
 G --> B
 C --> H[Revisión administrativa independiente]
```

## Persistencia y concurrencia

`public_request_customer_drafts` mantiene un borrador cifrado por solicitud, con versión propia, actualización de partida y última operación de guardado. Guardar productos o datos intermedios no cambia la revisión publicada ni notifica al administrador.

La copia de recuperación del navegador se cifra con AES-GCM y un IV aleatorio. Su clave está limitada a la solicitud y se proporciona solo después de verificar el acceso; no se almacena en `localStorage`. Así se recuperan productos y correcciones de contacto tras recarga o fallos temporales sin guardar nombres/teléfonos en texto abierto. El navegador advierte si se intenta salir durante una escritura local pendiente. El estado «Borrador guardado» se muestra después de confirmar el guardado. Las claves de los carritos ordinarios por cuenta/dispositivo, visitantes y POS no se leen ni escriben desde este adaptador.

El catálogo conserva el contexto privado al buscar, filtrar, paginar o cambiar de etapa. El borrador se guarda tras una breve pausa de 350 ms y consulta actualizaciones al recuperar foco/conexión y cada diez segundos mediante el ciclo existente del catálogo. El seguimiento mantiene su SSE privado existente. No se agregó infraestructura ni un editor alternativo.

Si otro dispositivo modifica el borrador o el equipo publica cambios, se conserva la captura y se pide una decisión explícita: conservar el carrito tras revisar la actualización o usar la selección actualizada. La actualización de partida solo avanza mediante esa decisión; el backend vuelve a verificarla antes del reenvío. Los reintentos conservan su UUID y contenido. Una respuesta perdida al reenviar no genera otra revisión ni otra solicitud. Una firma de instancia del borrador impide que una pestaña antigua sobrescriba o descarte un borrador nuevo tras una cancelación, aunque coincidan sus contadores. El guardado usa bloqueo por solicitud, firma de instancia y versión del borrador; el reenvío reutiliza la transacción e idempotencia de colaboración.

Una selección reenviada por el propio cliente no exige que él acepte nuevamente su propia selección. El administrador puede revisarla por el flujo habitual; las propuestas posteriores del equipo sí requieren la conformidad exacta del cliente. Ninguna de estas acciones autoriza automáticamente venta, pago, inventario o entrega.

## Datos, restricciones y privacidad

- Se reutilizan la validación de la solicitud y la resolución de productos del catálogo. El servidor vuelve a comprobar cantidades, presentaciones, publicación, elegibilidad y precios públicos. No acepta precios del navegador.
- Se conserva la tarifa revisada y su configuración cuando la dirección y coordenadas no cambiaron; un cambio de ubicación vuelve a cotizar con la configuración aplicable. La autorización de entrega se invalida al reenviar. Los controles administrativos y regulatorios posteriores se mantienen.
- La referencia, UUID original y solicitud permanecen. Las instantáneas y actividades anteriores no se reemplazan. Se agrega captura de contacto original antes de permitir su modificación en solicitudes históricas que aún no la tenían.
- Se permite corregir datos de contacto/entrega, pero cambiar el correo de contacto no transfiere la identidad. El código de acceso y las actualizaciones siguen llegando al correo originalmente verificado. No se vinculan cuentas por teléfono o correo coincidentes.
- El acceso al borrador requiere el token cifrado de seguimiento y la verificación vigente de esa solicitud. Tener sesión de usuario o conocer un ID no lo concede. Al vencer el acceso se vuelve al proceso de verificación; una sesión todavía autorizada se recupera sin pedir otro código.
- Respuestas privadas usan `Cache-Control: private, no-store` y `Referrer-Policy: no-referrer`. El token de contexto no se manda a analítica; los identificadores técnicos permanecen fuera de la interfaz.

## Avisos administrativos

Solo el reenvío explícito produce **El cliente actualizó su solicitud**, con referencia original, nombre, fecha de reenvío, resumen y enlace a revisión. Si existe responsable se dirige a ese empleado autorizado; si no, se usa la bandeja de empleados autorizados existente. La UUID de actividad evita duplicar avisos al reintentar. Los guardados intermedios no generan avisos. Las dudas y sus respuestas conservan las notificaciones de conversación existentes y el estado de lectura independiente.

## API y migración

- `GET /pedido/{token}/editar`: abre el catálogo existente con contexto privado y etapa de carrito.
- `GET /catalogo?solicitud={token}`: verifica acceso y crea/recupera el borrador. Sin autorización vigente redirige al seguimiento para verificar.
- `GET /pedido/{token}/borrador`: recupera el borrador verificado.
- `POST /pedido/{token}/borrador`: guarda `draft_token`, `version`, `base_revision`, UUID y selección/datos. `rebase_revision` solo se usa tras revisión explícita de conflictos.
- `DELETE /pedido/{token}/borrador`: descarta el borrador, comprobando su firma de instancia y versión; no modifica historial.
- `POST /pedido/{token}/collaboration`, acción `resubmit`: recibe UUID, revisión de partida, firma/versión de borrador y selección. Reutiliza colaboración para validar, registrar autor/fecha/cambios, actualizar la misma solicitud y notificar.

Migración aditiva `2027_01_04_000001_create_customer_request_drafts.php`. Aplicada únicamente en la base local; no se alteraron solicitudes de producción. Para desplegar, aplicar esta migración, publicar el código y compilar/publicar assets con `npm run build`. Usa el flag existente `PUBLIC_REQUEST_COLLABORATION_ENABLED` y los canales de correo/cola de colaboración ya configurados. No hay dependencias nuevas. No retirar la tabla mediante rollback si conserva borradores; `down` rechaza esa pérdida de datos. Conservar `APP_KEY`.

## Archivos de esta implementación

| Área | Archivos |
| --- | --- |
| Dominio | `CustomerRequestDraft.php`, `RequestCollaboration.php`, `RequestAttention.php`, extracción de validación en `PublicCatalogService.php` y restauración en `PublicCartService.php` |
| HTTP | `PublicCatalogController.php`, `CollaborationController.php`, `routes/web.php` |
| Persistencia | Migración `2027_01_04_000001_create_customer_request_drafts.php` |
| Interfaz | `public-catalog.js`, `request-revision-cart.js`, `request-collaboration.js`, `public-site.css`; Blade de catálogo, seguimiento, conversación sencilla y componentes de colaboración/avisos |
| Pruebas | `CustomerRequestDraftTest.php`, `request-revision-cart.test.mjs`, `customer-request-revision-e2e.mjs` |

## Pruebas ejecutadas

- **104 pruebas PHP / 1126 aserciones**, incluyendo borrador, colaboración, catálogo, permisos, resolución de caja, precios, cobro mixto y borradores POS. Comando: `php85 -d memory_limit=512M vendor/bin/phpunit --filter='CustomerRequestDraftTest|PublicRequestCollaborationTest|PublicCatalogRequestTest|CashierResolutionTest|PosTypePricesTest|PosMixedCheckoutTest|PosDraftTest'`.
- Después de afinar mensajes de validación: **8 pruebas / 114 aserciones** de `CustomerRequestDraftTest`. Cubren restauración de la propuesta, datos originales, guardado idempotente sin avisos, cancelación, misma referencia, contacto corregido sin transferir identidad, aviso al responsable, reenvío repetido, actualización obsoleta, conciliación explícita, autorización, elegibilidad e invalidación de una conformidad anterior.
- **36 pruebas JavaScript**: `node --test tests/Browser/request-revision-cart.test.mjs tests/Browser/request-collaboration.test.mjs tests/Browser/public-cart-store.test.mjs tests/Browser/live-search.test.mjs`. Incluyen cifrado, recuperación, respuestas perdidas, captura nueva durante reintento, conflictos, cancelación, reenvío idempotente, aislamiento y regresiones del carrito/búsqueda.
- **Chrome E2E real con SQLite sintética**, sesión, verificación por correo de prueba y CSRF: propuesta del administrador → resumen → carrito habitual → recarga → corrección de datos → navegación/filtrado → mismo seguimiento tras reenviar → conflicto administrativo → conciliación → fallo de red/recuperación cifrada → cancelación → duda y respuesta. Comprueba que solicitudes, ventas, inventario y carritos ajenos no cambian por duplicación. Escritorio, iPad y móvil emulados sin desbordamiento horizontal. Script: `node tests/Browser/customer-request-revision-e2e.mjs` con el seed/router sintéticos existentes; nunca desplegar los endpoints `__fixture`.
- La regresión existente `public-catalog-shop.test.mjs` pasó con cuatro tamaños, tres etapas y 21 capturas: búsqueda/filtros, carrito ordinario, recuperación de datos, fallo de red y envío de una solicitud nueva. [Resultado](revision-carrito-evidencia/regresion-catalogo.json).
- Vite y Blade compilan; `git diff --check` correcto. Persiste la advertencia previa de chunk grande.

## Capturas

[Resumen del seguimiento](revision-carrito-evidencia/01-seguimiento.png), [carrito restaurado](revision-carrito-evidencia/02-carrito-restaurado.png), [datos recuperados](revision-carrito-evidencia/03-datos-recuperados.png), [solicitud reenviada](revision-carrito-evidencia/04-solicitud-reenviada.png), [conflicto](revision-carrito-evidencia/05-conflicto.png), [escritorio](revision-carrito-evidencia/06-desktop.png), [iPad](revision-carrito-evidencia/06-ipad.png), [móvil](revision-carrito-evidencia/06-phone.png), [duda y respuesta](revision-carrito-evidencia/07-duda-y-respuesta.png). [Resultados de navegador](revision-carrito-evidencia/resultados.json).

## Límites pendientes

No se validó en Safari/iPad físicos ni en una PWA instalada. AES-GCM requiere Web Crypto en contexto seguro (HTTPS o localhost). El catálogo no se convirtió en aplicación offline: sin red no puede abrirse una página nueva ni renovar la verificación; la captura cifrada se conserva para la siguiente visita autorizada con conexión. Si se borra el almacenamiento del navegador o se cierra abruptamente antes de terminar una escritura, una corrección aún no guardada puede perderse; el guardado confirmado en servidor se conserva. Las solicitudes antiguas sin correo requieren el proceso de acceso verificado existente. Los tests SQLite no acreditan la contención MySQL de producción. No se enviaron correos reales ni se desplegó a producción.
