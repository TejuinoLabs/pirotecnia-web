# Fase 7. Calidad y operación

## Activación

Se utiliza la arquitectura Laravel/Blade y los servicios existentes. No se incorporan dependencias ni se cambian contratos de la API móvil.

```sh
php artisan migrate --path=database/migrations/2027_01_16_000001_create_event_commercial_organizer.php --no-interaction
php artisan db:seed --class=OrganizerSetupSeeder --no-interaction
php artisan website:organizer-index
npm run build
```

El seeder registra capacidades y agrega tipos faltantes, sin cambiar permisos configurados, denegaciones ni asignaciones de usuarios. Root/admin heredados sin configuración explícita conservan su mecanismo de permisos por defecto; otros roles requieren asignación desde Autorización. No se publica contenido automáticamente. Primero revisa categorías, destinatarios, traslados, servicios, derechos de medios y condiciones comerciales.

La migración agrega tablas y claves opcionales, conserva los registros anteriores y permite cotización sin evento. Su reversión se bloquea cuando existen datos comerciales que se perderían; en ese caso se necesita una migración hacia adelante. Antes de usar estos comandos en otro entorno se requiere su autorización y respaldo por los procedimientos normales del proyecto.

## Validación

Las pruebas de `CommercialOrganizerTest` cubren publicación independiente, medios, URLs, proyecciones privadas, estimaciones con precios del servidor, solicitudes anónimas, UUID, permisos, estados, búsqueda, notas, versiones, PDF, enlaces firmados, respuestas y conversión sin movimientos operativos. `WebsiteCustomerPlatformTest` cubre eventos vigentes, cancelación/rechazo, reprogramación y restricciones manuales del semáforo.

```sh
php -d memory_limit=512M vendor/bin/phpunit --no-progress tests/Feature/Website tests/Feature/Authorization/UnifiedPanelNavigationTest.php tests/Feature/Products/ProductAuthoringTest.php tests/Feature/Packages/PackageBuilderTest.php tests/Feature/Events/WebsiteEventApprovalTest.php
ORGANIZER_BROWSER_MARKUP=1 php -d memory_limit=512M vendor/bin/phpunit --no-progress tests/Feature/Website/CommercialOrganizerTest.php --filter test_browser_wizard_markup_and_catalog_seeder_are_repeatable
node tests/Browser/run-inventory-constraints.mjs ./event-organizer.html 390x844 /private/tmp/organizer-mobile.png
node tests/Browser/run-inventory-constraints.mjs ./event-organizer.html 1440x1000 /private/tmp/organizer-desktop.png
```

La prueba de navegador utiliza HTML real de Blade, datos sintéticos y respuestas simuladas; no crea solicitudes reales ni envía mensajes. Verifica pasos, conservación de campos, presentación de importes, CSRF, escape de contacto, recuperación del mismo envío y ausencia de desbordamiento. El backend se verifica separadamente mediante pruebas de integración.

Se aplican los estándares centrales de TejuinoLabs sobre arquitectura Laravel, seguridad/datos, pruebas/UI, cambios incrementales y migraciones. La migración se probó también con creación y reversión en un esquema MySQL 9.2 aislado, sin registros, antes de aplicarla al entorno local verificado.

## Límites observados

- No se publican fotografías, videos, precios ni testimonios ficticios; los administradores deben cargar y autorizar su contenido.
- Los enlaces de YouTube/Vimeo pueden dejar de reproducirse por restricciones del proveedor. Se ofrecen fotografía alternativa y enlace externo; el servidor no consulta ni descarga el video.
- No se probaron envíos reales por correo, push o WhatsApp. Se reutilizan las colas y notificaciones existentes; WhatsApp se abre para envío manual.
- En la base local había una solicitud histórica con MAC de cifrado inválido. Se conservó sin modificaciones y no pudo indexarse con la clave actual.
- En la suite ampliada se reprodujeron dos fallos anteriores con las clases de `HEAD`: `PanelNavigationTest::test_settings_has_only_support_options_and_preserves_all_routes` (grupo Integraciones ya existente) y `PublicCatalogRequestTest::test_publication_is_required_and_regulated_products_are_information_only` (solicitud de producto regulado). No se alteraron sus reglas como parte de este módulo.
- Vite advierte del tamaño del bundle principal existente. El organizador tiene una entrada separada.

Los cambios pendientes del POS se conservaron separados. No se realizó despliegue ni se generaron commits de esta implementación.

## Resultado verificado en esta implementación

- Suite seleccionada: **122 pruebas y 1,232 comprobaciones correctas**.
- Chrome: **20 comprobaciones en 390×844 y 20 en 1440×1000**, con los estilos compilados actuales.
- Sintaxis PHP: **40 archivos correctos**. Laravel Pint y `git diff --check` correctos.
- `npm run build`: correcto, con la advertencia del bundle principal ya señalada.
- MySQL local: migración aplicada después de probar su creación/reversión aislada; se conservaron los **495 eventos** existentes. Se agregaron cinco tipos faltantes, de 13 a 18, sin cambiar los anteriores.
- Bandeja, portafolio, paquetes, configuración y detalle de solicitud renderizaron con los datos locales existentes.
- La única solicitud histórica local no pudo indexarse por su MAC inválido; quedó intacta y visible mediante un aviso administrativo.
