# Verificación del organizador visual

## Entornos y aislamiento

PHP 8.5.10, Laravel 12, Livewire 4, PHPUnit 13, SQLite en memoria, MySQL local de Herd y Chrome headless. Los renderers verifican SQLite en memoria antes de migrar y guardan archivos en `/private/tmp/psr-flow-after`. Se usan registros y recursos gráficos sintéticos identificados como prueba. No se publicaron esos datos en el sitio real.

La revisión con MySQL comprobó `up/down/up` de la migración en un esquema desechable que solo clonó la estructura de `website_event_requests`. También verificó que el rollback se bloquee ante fechas pendientes. El esquema de prueba se retiró al finalizar. La comprobación de Herd obtuvo HTTP 200 del formulario con el conteo de solicitudes, ventas, eventos y paquetes intacto.

## Resultados

- Regresión HTTP: **150 pruebas, 1,477 aserciones**, satisfactorias. Incluye organizador, experiencias, publicación, CMS, portal, cifrado, aprobación operativa y paquetes.
- Navegador: **30 comprobaciones de etapa/resolución**, cinco etapas en 360, 390, 768, 1024, 1440 y 1920 px, sin desbordamiento horizontal ni errores JavaScript sin capturar, más 14 comprobaciones de interacción de tipos, paquetes, comparación, video, presupuesto, errores, reintentos y recuperación.
- Privacidad analítica: consentimiento, lista permitida de eventos y exclusión de datos personales comprobados con un entorno JS aislado; no se ejecutan scripts externos.
- `npm run build`, sintaxis JS, Pint en los archivos PHP intervenidos y `git diff --check`: satisfactorios. Vite conserva el aviso del bundle general de la aplicación de más de 500 KB, ajeno al nuevo módulo. El módulo del organizador es aproximadamente 10.4 KB gzip, además de sus estilos y módulos compartidos.

Los JSON de opciones/comparación del navegador provienen de los controladores reales sobre SQLite. La estimación y el envío en las interacciones de navegador utilizan respuestas sintéticas; las pruebas HTTP verifican el cálculo y la persistencia en la base de pruebas. Los reproductores externos se interceptan con HTML silencioso de prueba, sin descargar música, videos ni fotografías de terceros.

## Matriz visual solicitada

| Caso | Evidencia/comprobación |
| --- | --- |
| 1. Sin selecciones | Estado inicial sin selección automática, «Por determinar». |
| 2. Boda | Tarjeta semántica, corazón, selección y resumen; `1440-celebration.png`. |
| 3. Otros tipos | Cambio a Aniversarios, iconos por tipo y expansión del catálogo, además del formulario HTTP/seeder y las capturas iniciales. |
| 4. Fecha pendiente | Navegación completa y persistencia con fecha nula. |
| 5. Ubicación sin recinto | Estado y municipio elegidos; recinto/dirección omitidos. |
| 6. Paquete | Carga dentro del flujo, selección, detalle y comparación; capturas `390-package-*`. |
| 7. Personalización | Referencia seleccionada y preferencias; `390-preferences.png`. |
| 8. Recomendación | Modalidad profesional sin presupuesto obligatorio; `390-professional-recommendation.png`. |
| 9. Sin paquetes | Estado vacío con alternativa personalizada; `390-empty-packages.png`. |
| 10. Presupuesto desconocido | Selección «Todavía no lo sé» y resumen por definir. |
| 11. Presupuesto personalizado | Importe decimal 12345.67 conservado y transmitido como texto. |
| 12. Estimación pendiente | «Por determinar», sin sustituir por $0.00. |
| 13. Estimación disponible | Importe preliminar/pendiente de revisión; `390-available-estimate.png`. |
| 14. Contacto | Datos requeridos recién en etapa cuatro; `390-contact.png`. |
| 15. Revisión | Grupos editables y navegación de regreso; `1440-review.png`. |
| 16. Enviada | Confirmación posterior a respuesta exitosa con folio; `390-confirmation.png`, persistencia verificada por HTTP. |
| 17. Error | Conservación del último cálculo y reintento del mismo cuerpo/UUID; `390-estimate-error.png`, `390-submit-error.png`. |
| 18. Móvil completo | Cinco etapas, resumen plegado y confirmación; seis anchos en `resultados.json`. |

Se inspeccionaron las capturas y se corrigieron la ocultación de títulos bajo el encabezado fijo, el tamaño de tarjetas/iconos, el foco tras seleccionar referencias y los textos de estimación desconocida. El indicador se desplaza a una posición visible bajo el encabezado al cambiar de etapa. Las fotografías laterales son opcionales y solo aparecen si hay material publicado autorizado.

## Reproducción

```bash
npm run build
php tests/Browser/render-organizer-flow.php
node tests/Browser/organizer-flow.test.mjs
node tests/Browser/organizer-analytics.test.mjs
php -d memory_limit=512M vendor/bin/phpunit --no-progress \
  tests/Feature/Website/OrganizerFlowTest.php \
  tests/Feature/Website/CommercialOrganizerTest.php \
  tests/Feature/Website/PackageShowcaseTest.php \
  tests/Feature/Website/PublicWebsitePageTest.php \
  tests/Feature/Website/WebsiteManagerTest.php \
  tests/Feature/Website/WebsiteCmsTest.php \
  tests/Feature/Website/WebsiteCustomerPlatformTest.php \
  tests/Feature/Website/WebsitePlatformTest.php \
  tests/Feature/Website/EncryptionIntegrityTest.php \
  tests/Feature/Events/WebsiteEventApprovalTest.php \
  tests/Feature/Packages/PackageListingTest.php \
  tests/Feature/Packages/PackageProfileBuilderTest.php
```

El runner de navegador requiere Chrome y autorización de loopback local; no introduce dependencias. El fixture anterior conserva la plantilla y los assets históricos solo para pruebas; nunca se sirven desde las rutas del producto. La antigua página `tests/Browser/event-organizer.html` remite al runner de cinco etapas.

## Evidencia

[Resultados estructurados](evidencia/resultados.json), [antes en móvil](evidencia/390-before.png), [después en móvil](evidencia/390-celebration.png), [antes en escritorio](evidencia/1440-before.png), [después en escritorio](evidencia/1440-celebration.png), [revisión final](evidencia/1440-review.png).

## Límites

La prueba responsive utiliza emulación de dimensiones en Chrome de escritorio. No sustituye una revisión física en Safari/iOS, Android o con VoiceOver/NVDA. No se verificó disponibilidad de proveedores de video externos ni se realizó una contratación real. El catálogo geográfico es una copia fechada y requiere mantenimiento. No se ejecutó un despliegue ni se hicieron commits para este refactor.
