# Seguimiento sencillo y código opcional

Cambio solicitado el 14 de diciembre de 2026: el enlace privado permite consultar y modificar su solicitud directamente. El envío del código deja de ser obligatorio. Este comportamiento sustituye la exigencia de verificación previa descrita en las primeras versiones de colaboración.

## Experiencia del cliente

- Un encabezado compacto reúne estado, folio y última actualización. Se eliminó la tarjeta gigante y el paso «Abrir propuestas y conversación».
- El mensaje del equipo y hasta tres cambios aparecen directamente; el resto puede desplegarse.
- «Modificar mi carrito» está disponible al abrir el enlace. Si hay una propuesta pendiente, la acción principal pasa a «Estoy de acuerdo con los cambios». «Tengo una duda» abre el mensaje en la misma pantalla.
- Productos, mensajes anteriores y «Verificar mi correo · Opcional» quedan plegados. No se envía ningún código automáticamente.
- Una verificación incorrecta solo muestra un error dentro de esa opción; no bloquea el carrito, el seguimiento ni las respuestas.
- «Copiar enlace privado» ayuda a conservar el acceso. La pantalla explica: «Quien lo tenga podrá consultar y modificar tu solicitud». Si el navegador no permite copiar, indica cómo hacerlo desde la barra de direcciones.
- Estado, referencia y enlace al carrito se renderizan en servidor. La vista no depende de ocultar toda la sección con `x-cloak`; sigue mostrando información y acceso si los scripts no cargan.

## Acceso

El enlace cifrado funciona como credencial limitada a una solicitud. Se valida su representación canónica, integridad, propósito, ID y UUID coincidentes con el registro. Un ID numérico, UUID público o enlace alterado no concede acceso. La consulta, SSE, borrador, cancelación y reenvío usan ese mismo alcance.

La verificación de correo sigue disponible por elección del cliente: código con vencimiento de diez minutos, cinco intentos, un solo uso y ligado a solicitud/sesión. Verificar el correo no convierte el enlace en una modalidad que exija código en visitas posteriores. La caducidad de la marca de correo verificado tampoco invalida un enlace válido. Las solicitudes sin correo pueden modificarse y reenviarse con su enlace.

No se eliminan CSRF, límites de peticiones, permisos del panel, control de versiones, firma de instancia del borrador, restricciones de publicación ni revisiones administrativas. Las solicitudes finalizadas siguen sin admitir cambios. Guardar o reenviar conserva la solicitud original y no genera ventas, pagos ni movimientos definitivos. Los carritos ordinarios/POS permanecen aislados.

## Implementación y archivos

- `CollaborationController.php`: los endpoints de cliente validan el enlace; las rutas de empleados mantienen sus permisos. El código queda como verificación opcional independiente.
- `PublicCatalogController.php`: abre el borrador desde el enlace sin redirigir al código y entrega la vista compacta con el estado real de verificación opcional.
- `RequestCollaboration.php`: validación canónica del token cifrado, conservando la vinculación exacta con la solicitud.
- `request-tracking.blade.php`, `partials/request-conversation.blade.php`, `public-site.css`: jerarquía compacta, acciones contextuales, detalles plegados y contenido inicial renderizado.
- `request-collaboration.js`: acceso por enlace, verificación con errores separados, controles contra envíos repetidos y copia del enlace. `request-revision-cart.js` actualiza los mensajes para no exigir correo.
- `PublicRequestAccessCode.php` y `PublicRequestUpdate.php`: mensajes coherentes con la verificación opcional y la responsabilidad de conservar el enlace.
- Pruebas actualizadas de colaboración, borradores y navegador; nuevo `simple-request-tracking-e2e.mjs`.

No requiere migración ni dependencias nuevas. Publicar PHP/Blade y los assets Vite compilados. No se desplegó en producción ni se enviaron correos reales.

## Verificación ejecutada

- **106 pruebas PHP / 1142 aserciones**: borradores, colaboración, catálogo, resolución POS, precios, cobro mixto y borradores de caja. Incluye acceso sin código, solicitud sin correo, token alterado, permisos del empleado, cierre de solicitudes, código opcional, reenvío y aislamiento.
- **38 pruebas JavaScript**: colaboración, acceso inicial sin enviar código, fallo de código no bloqueante, borrador, carrito ordinario y búsqueda.
- `simple-request-tracking-e2e.mjs`: Chrome, Laravel real y SQLite sintética. Escritorio, iPad, móvil y texto ampliado; acción de modificación visible sin código, detalles cerrados, ausencia de desbordamiento y navegación al carrito/cancelación sin verificación. Verifica código opcional válido/incorrecto y contenido visible al bloquear los scripts.
- `customer-request-revision-e2e.mjs`: propuesta → carrito habitual → recarga → corrección de datos → reenvío de la misma solicitud → conflicto → recuperación de conexión → cancelación → duda/respuesta, sin pedir código. Conserva referencia, carritos ajenos, historial y ausencia de efectos transaccionales.
- Compilación Vite y Blade correctas; `git diff --check` correcto. Continúa la advertencia existente de chunk grande.

Comandos principales:

```sh
php85 -d memory_limit=512M vendor/bin/phpunit --filter='CustomerRequestDraftTest|PublicRequestCollaborationTest|PublicCatalogRequestTest|CashierResolutionTest|PosTypePricesTest|PosMixedCheckoutTest|PosDraftTest'
node --test tests/Browser/request-collaboration.test.mjs tests/Browser/request-revision-cart.test.mjs tests/Browser/public-cart-store.test.mjs tests/Browser/live-search.test.mjs
node tests/Browser/simple-request-tracking-e2e.mjs
node tests/Browser/customer-request-revision-e2e.mjs
npm run build
php85 artisan view:cache
```

Los dos scripts de navegador requieren el servidor/seed sintéticos del repositorio, nunca una base productiva. Pendiente la validación física en Safari/iPad y de permisos del portapapeles en esos dispositivos. La edición completa sigue requiriendo JavaScript; sin los scripts se conserva la información inicial y el enlace, no un editor alternativo.

## Capturas

[Escritorio](seguimiento-sencillo-evidencia/escritorio.png), [móvil](seguimiento-sencillo-evidencia/telefono.png), [iPad](seguimiento-sencillo-evidencia/ipad.png), [texto ampliado](seguimiento-sencillo-evidencia/texto-ampliado.png), [propuesta del equipo](seguimiento-sencillo-evidencia/propuesta.png), [verificación opcional](seguimiento-sencillo-evidencia/verificacion-opcional.png), [sin scripts](seguimiento-sencillo-evidencia/sin-javascript.png). [Resultados UI](seguimiento-sencillo-evidencia/resultados.json) y [flujo completo](seguimiento-sencillo-evidencia/flujo-carrito.json).
