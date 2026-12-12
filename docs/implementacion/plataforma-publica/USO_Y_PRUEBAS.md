# Sitio público y portal — uso, integración y validación

> Antecedente del alcance parcial. La especificación vigente, su implementación y sus límites están en [prompt completo](prompt-completo/IMPLEMENTACION.md) y [diagramas actualizados](prompt-completo/DIAGRAMAS.md).
Fecha: 2026-12-11. Alcance técnico implementado. Publicación institucional y aceptación operativa pendientes del administrador.

## Uso

- **Inicio:** conserva portada, galería, catálogo, preguntas, legales y medios del CMS. La historia, misión, visión, valores, cobertura y horarios se muestran solamente desde revisiones publicadas.
- **Solicitar evento:** `/eventos/solicitar`. Nombre, teléfono, fecha, municipio, ocasión y consentimiento. Correo y notas opcionales. No se crea un cliente, evento, presupuesto, contrato, cobro ni reserva al recibir la solicitud.
- **Seguimiento:** el envío entrega un enlace privado de propósito exclusivo para la solicitud. Muestra referencia, fecha y estado; cuando existe un evento vinculado también muestra su estado canónico. No divulga nombre, teléfono, correo, ubicación, notas, equipo ni documentos.
- **Fechas:** `/disponibilidad`. Solo publica estados revisados por un administrador. Fechas sin revisión: «Por consultar». No consulta el calendario operativo ni reserva fechas.
- **Mi cuenta:** `/mi-cuenta`, mediante el login existente. Muestra solicitudes de la cuenta o del cliente vinculado y eventos expresamente autorizados a ese cliente. Las cuentas sin permisos del ERP llegan al portal después del login. No se habilita registro público ni se otorgan permisos operativos nuevos.
- **Evento y contrato:** `/mi-cuenta/eventos/{id}`. Se consultan fecha, ubicación y estado del evento autorizado. El PDF usa la generación existente, vuelve a comprobar la titularidad y no está disponible para propuestas/borradores. No se duplican contratos ni se modifican sus importes.

## Administración

En Eventos → Solicitudes del sitio, o `/panel/website`:

1. **Solicitudes:** bandeja paginada, filtro de estado y revisión individual. Buscar clientes/eventos existentes y vincularlos expresamente. El guardado verifica la revisión y rechaza sobrescrituras desactualizadas. La vinculación de una solicitud no concede acceso al contrato.
2. **Disponibilidad:** fecha, estado y confirmación administrativa. Se registra quién revisó y cuándo; se puede retirar una fecha.
3. **Accesos:** verificar identidad; vincular una cuenta existente al cliente existente. Autorizar por separado los eventos que corresponden a ese cliente. Se puede revocar cada vínculo; el cambio se aplica en la siguiente consulta. Los nombres/teléfonos similares no establecen titularidad.
4. **Estadísticas:** conteos agregados de los últimos 30 días de inicio, catálogo, formulario, calendario y solicitudes recibidas. Son vistas, no visitantes únicos. No se guardan IP, cookies, identificadores de usuarios, consultas de búsqueda ni URL con parámetros. Las vistas respetan DNT/GPC y omiten agentes automatizados. Se desactivan con `public-website.analytics_enabled`.

El editor del CMS conserva borradores, versiones, aprobación, publicación, retiro, medios privados, evidencias y auditoría. Añade Departamentos, Horarios, Establecimientos y Permisos/reconocimientos. La confirmación de permisos exige verificar vigencia y documentación en esa revisión. No existen afirmaciones de actividad libre de riesgo.

**Preparar datos corporativos verificados** carga los doce registros del adjunto como borradores. Conserva datos editados y versiones publicadas; únicamente completa campos nuevos ausentes. Alternativa CLI: `php85 artisan website:seed-corporate --actor=ID`, con una cuenta realmente autorizada para registrar la operación. Repetir no duplica registros. No se ejecuta bajo una identidad administrativa elegida arbitrariamente.

Incluye historia desde 2007, misión, visión, valores, matriz y estacionamiento, contactos Eventos 3121034666, Mayoreos 3123094127 y Juguetería 3121769109; horarios habitual y diciembre; Facebook y el enlace Instagram suministrado; permiso general 2610 y técnicos certificados. El número de permiso y las certificaciones permanecen como afirmaciones pendientes de verificación administrativa. Los días de atención y el correo no se inventan: los horarios no pueden publicarse sin días; no se carga un correo ficticio. El enlace Instagram `/pir0` queda sujeto a confirmación del propietario y revisión antes de publicarse.

Horarios: las fechas especiales vigentes prevalecen por día de la semana sobre el mes estacional; el mes estacional prevalece sobre el horario habitual. No se alteran los registros al proyectar el horario actual. Establecimientos fuera de su vigencia no aparecen. Los puntos temporales reales se configuran desde el CMS; no se inventan domicilios de temporada.

## Matriz de autorización

| Superficie | Autorización del servidor |
| --- | --- |
| Sitio, calendario y envío | Público; validación, CSRF y límites de frecuencia |
| Seguimiento de solicitud | Token cifrado y limitado a este propósito; sin PII |
| Portal | Sesión activa; solicitudes propias o cliente expresamente vinculado |
| Evento/PDF del portal | Cliente activo vinculado y concesión explícita al evento existente |
| Revisar solicitudes | `events.manage` |
| Editar CMS, cargar borradores, disponibilidad y estadísticas | `settings.manage` |
| Vincular cuenta a cliente | `settings.manage` + `users.update` |
| Autorizar evento a cliente | `settings.manage` + `events.manage` |
| Pantalla conjunta de accesos | Las tres capacidades anteriores |

La visibilidad de enlaces se filtra por permisos. Los servicios y consultas vuelven a autorizar; conocer un ID no concede acceso. La cuenta desactivada queda bloqueada por el límite existente de autorización. El portal no cambia la vigencia de enlaces de contratos ya emitidos con el mecanismo anterior.

## Persistencia y arquitectura

- `website_event_requests`: recepción idempotente, contacto/detalles cifrados, referencias opcionales a `users`, `clients` y `events`, estado y revisión. UUID único, hash de la operación y transacción con reintentos ante contención; reenviar no duplica ni modifica la solicitud original.
- `website_customer_links` y `website_event_access`: concesiones de acceso a entidades existentes. No son clientes/eventos alternativos. Se registran cambios y revocaciones en `inventory_audits`.
- `website_availability`: proyección editorial independiente de la programación operativa. Una fecha revisada no promete capacidad ni confirma contratación.
- `website_daily_metrics`: fecha del negocio, métrica y contador; índice único y actualización atómica.
- Los nuevos campos corporativos permanecen en el payload versionado de `website_contents`; se mantiene una sola fuente editorial.

Zona de negocio explícita: `America/Mexico_City`. Contenido en español de México. Las fechas heredadas de eventos se interpretan conforme a `mobile.event_timezone`, como el contrato existente; no se desplazan seis horas suponiendo UTC.

## Migración y despliegue

`2026_12_28_000001_create_website_platform.php` agrega cinco tablas con referencias e índices; no actualiza clientes, eventos, contratos, ventas, precios o existencias históricas. La auditoría de MySQL **local** encontró la migración ya aplicada con las columnas previstas. Conteos observados: 486 eventos, cinco ventas, cero clientes y un contenido editorial; no se publicaron los fixtures en esa base.

En otro ambiente: respaldo y revisión habitual, aplicar las migraciones con el procedimiento autorizado, compilar assets con `npm run build` y entrar como administrador a preparar/revisar contenido y vínculos reales. No se realizó despliegue ni carga oficial en producción. No revertir tablas con solicitudes/concesiones reales sin exportarlas y revisar dependencias: el rollback elimina únicamente las tablas del incremento.

## Criterios de aceptación

- Reenvío idéntico: una solicitud y un conteo; cambio del cuerpo con el mismo UUID: conflicto.
- Datos del contacto cifrados; seguimiento anónimo sin PII; consentimiento obligatorio, fechas válidas, honeypot y límite de frecuencia.
- Cliente ajeno, cuenta inactiva, vínculo revocado o contrato no autorizado: acceso denegado.
- Eventos y contratos canónicos; no se generan reservas, ventas o clientes artificiales.
- Revisión administrativa desactualizada: conflicto; búsqueda no elimina opciones ya vinculadas.
- Borradores corporativos y afirmaciones sin aprobación: no visibles públicamente.
- Días desconocidos: horario conservado como borrador, sin publicación.
- Tabla/calendario/formularios sin desbordamiento de página en los tamaños emulados; controles etiquetados y navegación por teclado.

## Pruebas reproducibles

```bash
php85 artisan test --compact tests/Feature/Website tests/Feature/Authorization/PanelNavigationTest.php tests/Feature/Authorization/PublicCatalogRequestTest.php
php85 vendor/bin/pint --dirty
npm run build
php85 artisan view:cache
php85 tests/Browser/seed-website-platform.php
php85 -S 127.0.0.1:8798 -t public tests/Browser/serve-website-platform.php
node tests/Browser/website-platform.visual.mjs
```

Los helpers de Browser solo utilizan `/private/tmp/psr-website-platform.sqlite` y cuentas sintéticas. El router visual no se carga desde `public/index.php`; la selección `fixture_role` únicamente pertenece al servidor aislado de pruebas. No se añade autenticación de prueba a rutas productivas.

Las capturas y medidas se guardan en `evidencia/`. Ver `VERIFICACION.json` para resultados finales. Se verifican escritorio 1280×800, iPad vertical/horizontal y teléfono; son emulaciones Chrome, no pruebas en hardware físico ni sustituto de la aprobación editorial.
