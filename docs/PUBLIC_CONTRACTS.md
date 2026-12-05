# Contratos públicos de clientes

Actualización local del 5 de diciembre de 2026.

El contrato se compartía con `/eventDetailsContract/{id}`, dentro del grupo autenticado y con permiso `events.view`. El cliente recibía una solicitud de login y el identificador numérico aparecía en la URL.

## Comportamiento actual

En el detalle del evento, los usuarios autorizados para consultar contratos ven **Contrato público del cliente** y **Copiar enlace para el cliente**. Ambas acciones utilizan el mismo enlace:

```text
https://pirotecniasanrafael.com/contratos/{token-cifrado}
```

El cliente abre únicamente el PDF del contrato, sin cuenta ni inicio de sesión. La ruta no contiene el ID del evento ni parámetros identificadores. El archivo se presenta como `contrato.pdf`. Si el navegador no permite usar el portapapeles, el panel muestra el enlace seleccionado para copiarlo manualmente.

Por solicitud del negocio, los enlaces anteriores `/eventDetailsContract/{id}` también funcionan sin sesión: validan que el evento exista y redirigen con HTTP 302 al nuevo enlace cifrado. La redirección no se almacena en caché y no modifica el evento. Un ID inexistente o inválido devuelve 404. Las vistas internas y las hojas de encargados conservan su autenticación.

## Implementación

- `app/Services/Events/PublicContractLink.php`: token cifrado con Laravel Crypt y autenticación de integridad, formato seguro para URL y propósito exclusivo `customer-contract:v1`. Un token de otro propósito, alterado o inválido devuelve 404. No caduca automáticamente; depende de conservar la clave de cifrado y de que el evento exista.
- `app/Http/Controllers/PublicEventContractController.php`: valida el token y entrega solo el contrato correspondiente.
- `routes/web.php`: ruta pública fuera del grupo de login. Solo estas rutas omiten `AuthorizationBoundary`; las rutas administrativas conservan sus permisos. Límite de 60 solicitudes por minuto. La base anterior `/eventDetailsContract/{token}` admite también tokens, redirigiendo los IDs numéricos al enlace público.
- `app/Http/Controllers/Panel/EventController.php`: reutiliza la generación existente del contrato, sin cambiar su plantilla ni cálculos. Respuesta sin caché compartida, sin indexación y sin referencia de navegación.
- `resources/views/panel/events/show.blade.php`: enlace y botón para copiar, visibles únicamente con `events.view`.
- `app/Http/Controllers/API/EventController.php`: `contract_url` en creación y consulta autorizada del evento. Los PDF operativos internos siguen siendo privados.
- `app/Services/AuthorizationScopes/EventResourceAccess.php`: elimina `contract_url` y `contractUrl` de las proyecciones operativas para técnicos.
- `tests/Feature/Events/PublicContractTest.php`: acceso anónimo, token inválido/alterado/de propósito diferente, evento inexistente, compatibilidad de URLs anteriores con ID, enlace del panel y proyección autorizada de API.

No se publican archivos en `storage/public` ni se abren las vistas internas del evento. El enlace funciona como una credencial de acceso al contrato: cualquier persona que lo reciba puede abrir ese contrato.

## Validación y despliegue

La suite completa pasó con 386 pruebas y 3841 aserciones. Las seis pruebas de contratos verifican el acceso HTTP y los permisos usando el generador PDF simulado; no modifican datos reales ni envían mensajes a clientes. La generación y plantilla del PDF se conservan.

No se necesita una migración ni una dependencia nueva para este ajuste. Desplegar PHP, rutas y Blade; limpiar las rutas y vistas compiladas del entorno según el proceso habitual:

```sh
php artisan route:clear
php artisan view:clear
php artisan view:cache
```

Conservar la misma `APP_KEY` entre despliegues para que sigan funcionando los enlaces compartidos. Esta tarea no cambió claves ni configuración de producción. Después del despliegue, copiar un enlace desde el panel y abrirlo en una ventana sin sesión para comprobar el recorrido del cliente.
