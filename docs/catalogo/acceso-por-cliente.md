# Familias del catálogo por cliente

## Uso

1. En **Solicitudes del catálogo**, abre una solicitud editable.
2. En **Catálogo para este cliente**, pulsa **Configurar familias**.
3. Selecciona las familias y pulsa **Guardar familias**.
4. El cliente entra desde su enlace privado de seguimiento y elige modificar sus productos. También puede iniciar sesión con el mismo correo, verificado, y abrir **Catálogos habilitados para ti** desde Mi cuenta o la invitación en el catálogo.

El catálogo privado continúa la solicitud existente y su borrador. No mezcla sus productos con el carrito general ni crea otra solicitud. Las habilitaciones se guardan por solicitud: otra solicitud del mismo cliente no hereda automáticamente sus familias.

Para revocar, quita las selecciones y guarda. Las solicitudes cerradas o convertidas dejan de otorgar acceso adicional; su historial permanece.

## Identidad y alcance

- El enlace privado conserva el acceso existente, sin exigir código por correo.
- La cuenta necesita estar activa y tener el correo verificado. La vinculación se guarda con un HMAC del correo registrado en la solicitud al guardar las familias.
- Cambiar después el correo de contacto no transfiere el acceso a otra cuenta. El administrador debe guardar las familias de nuevo para vincular el nuevo correo.
- Sin correo válido, funciona el enlace privado; la interfaz indica que el acceso por cuenta no está disponible.
- Se exige `settings.manage` para configurar familias. El cambio usa revisión y bloqueo de la solicitud y registra auditoría.
- Se mantienen los requisitos de producto y presentación activos, vendibles y sin seguimiento de activos individuales. Se valida cada presentación; una variante autorizada no habilita variantes vecinas.
- Una familia expresamente habilitada puede estar oculta al público general. Otras familias ocultas siguen bloqueadas.
- Se usan los precios públicos existentes. Los importes desconocidos siguen pendientes de confirmación. Las imágenes privadas sin aprobación pública conservan el marcador existente.
- No se modifican las banderas de publicación general, existencias, ventas, pagos o identificadores.
- La selección y el reenvío se revalidan en el servidor; revocar una familia elimina sus productos del borrador recuperado y bloquea reenvíos manipulados. El historial enviado no se borra.

## Archivos principales

- `app/Services/PublicCatalog/RequestCatalogAccess.php`: permisos, familias, vinculación por correo y alcance de presentaciones.
- `app/Services/PublicCatalog/PublicCatalogService.php`: visibilidad y cotización autorizadas.
- `app/Http/Controllers/Website/PublicCatalogController.php`: resolución de enlace privado o cuenta.
- `app/Services/PublicCatalog/CustomerRequestDraft.php`, `PublicCartService.php` y `RequestCollaboration.php`: recuperación y reenvío con el alcance de la solicitud.
- `resources/views/panel/public-requests/index.blade.php`, `resources/js/public-request-workspace.js` y `resources/css/app.css`: selector administrativo.
- `resources/views/public-site/catalog.blade.php`, `customer-dashboard.blade.php` y `resources/js/public-catalog.js`: accesos del cliente y beneficios con contexto privado.
- `database/migrations/2027_01_06_000001_create_public_request_family_access.php`: tabla nueva, sin cambios en las tablas operativas existentes.

## Instalación

La migración se instaló en la base local. En producción debe desplegarse y ejecutarse esta migración antes de usar el selector:

```sh
php artisan migrate --path=database/migrations/2027_01_06_000001_create_public_request_family_access.php --force
npm run build
```

Mientras falte la tabla, se conserva el catálogo general y no se ofrece el selector. No se desplegaron cambios a producción durante esta implementación.

## Verificación

- PHPUnit: **91 pruebas, 1035 aserciones**, todas correctas. Incluye `RequestCatalogAccessTest`, `CustomerRequestDraftTest`, `PublicCatalogRequestTest`, `PublicRequestCollaborationTest` y `WebsiteCustomerPlatformTest`.
- Node: **28 pruebas** correctas en los módulos de bandeja, carrito público y revisión de solicitud.
- Vite: compilación correcta; permanece el aviso de tamaño de algunos paquetes.
- Chrome aislado, con SQLite sintético: selección y guardado reales; catálogo general aislado; acceso por cuenta y enlace; agregar producto privado y conservarlo al recargar; escritorio de 1440 px, iPad de 768 px y móvil de 390 px sin desbordamiento horizontal. Evidencia operativa antes/después sin cambios en inventario, ventas o número de solicitudes.

Reproducir la prueba de navegador con un archivo SQLite nuevo bajo `/private/tmp`, el router de loopback y Chrome instalado:

```sh
PSR_FIXTURE_DB=/private/tmp/psr-family-new.sqlite php85 tests/Browser/seed-request-catalog-access.php
PSR_FIXTURE_DB=/private/tmp/psr-family-new.sqlite php85 -S 127.0.0.1:8797 -t public tests/Browser/serve-pos-improvements.php
PSR_FIXTURE_DB=/private/tmp/psr-family-new.sqlite node tests/Browser/request-catalog-access-ui.test.mjs
```

La revisión responsive usa emulación de Chrome; no sustituye una comprobación física en Safari/iPad. La suite global de promociones conserva fallos conocidos previos, ajenos al alcance de familias; no se modificaron sus reglas.
