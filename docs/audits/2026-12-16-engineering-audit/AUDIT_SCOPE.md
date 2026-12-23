# Alcance y discovery

2026-12-16 · Pirotecnia San Rafael · rama `sergio/new-design` · HEAD `fdda323fbd0ddfb284e59d4f812da741449ba522`

## Unidad auditada

Baseline del árbol de trabajo del repositorio web actual, no un PR ni comparación de ramas. Se recibió una solicitud inicial truncada y una segunda completa; la segunda define estos 15 entregables. No se auditó la app Flutter vecina ni código Swift, por lo que sus estándares y herramientas no son aplicables a esta unidad. Se revisan contratos móviles del servidor; no su consumo en dispositivos.

Cambios previos preservados: `tests/Feature/DynamicPromotionsTest.php` modificado y `AGENTS.md` sin seguimiento. El snapshot de 1071 archivos se tomó antes de las verificaciones. La rama `sergio/transparencia-microcommits` no está incorporada en la rama actual y no se mezcla su contenido con este diagnóstico.

## Fuentes e instrucciones

Se leyeron `~/.codex/AGENTS.md`, `AGENTS.md` del proyecto y los índices core/Laravel de `~/.codex/engineering-standards/`. No aparecieron instrucciones AGENTS adicionales dentro de las áreas inventariadas. Se aplicaron ENGINEERING_PRINCIPLES, AI_WORKFLOW, CLEAN_CODE, CLEAN_ARCHITECTURE, ALGORITHMS, SECURITY, DATA_AND_CONCURRENCY, ERROR_HANDLING, OPERATIONS, TESTING y CODE_REVIEW; los tres documentos del stack Laravel; workflows CODE_REVIEW/ARCHITECTURE_REVIEW; checklists CODE_REVIEW, SECURITY, DATABASE y PERFORMANCE.

Skill coordinadora: `laravel-code-review`; pasadas especializadas `laravel-eloquent-expert`, `laravel-expert`, `laravel-ui-auditor`, `laravel-logging-expert` y `laravel-test-expert`. Hubo revisión delegada de seguridad/logging, datos/concurrencia y arquitectura/UI; el revisor principal volvió a inspeccionar las ubicaciones de los HIGH y ejecutó herramientas.

La bibliografía se usa mediante la síntesis TejuinoLabs y su documento `references/BIBLIOGRAPHY.md`: Clean Code para intención/cohesión/errores; Clean Architecture para SOLID y fronteras; CTCI para Big O y grafos. No se atribuyen literalmente a los libros reglas de seguridad, Laravel o CI ni se inventan páginas/citas.

`docs/PROJECT_CONTEXT.md`, `docs/ARCHITECTURE.md`, `docs/BUSINESS_RULES.md`, `docs/DATA_MODEL.md`, `docs/API_CONTRACTS.md` y `docs/adr/` no existen con esos nombres. Se consultaron por secciones README y documentación temática de autorización, inventario, comercial, promociones e inventario inteligente. Su ausencia no se interpreta como un requisito funcional incumplido.

## Superficie y puntos de entrada

- HTTP web/API: `public/index.php` → `bootstrap/app.php` → `routes/web.php`, `routes/api.php` y rutas incluidas (cashier, inventory, commercial, authorization, mobile, admin, intelligent inventory, adjustment requests).
- API v2 también se declara en `app/Presentation/Http/Routes/api.php`; contratos legacy coexisten con `app/Http/Controllers/API`.
- Livewire: ocho clases bajo `app/Livewire`, incluidas EventForm y PackageBuilder; frontend Blade, Alpine y módulos ES por feature.
- Consola: `artisan`, `routes/console.php`, `app/Console/Commands`; jobs y scheduler; no se arrancó scheduler ni worker contra servicios reales.
- Dominios: caja/ventas, catálogo/presentaciones/precios, inventario y eventos, compras, comercial/consignación, remuneraciones, autorización, móvil, promociones, sitio/portal y solicitudes públicas, captura inteligente y rendimiento.
- Dependencias: Eloquent/DB/Cache, Passport, correo/WhatsApp/Firebase, proveedor IA, PDF y búsqueda. Integraciones de red se inspeccionaron sin enviar datos de negocio.

## Inventario y significado de cobertura

[FILE_INVENTORY.csv](FILE_INVENTORY.csv) conserva ruta, área, líneas, bytes, estado manual, revisores, alcance, checks y SHA-256. Contiene **1087 rutas**: 55 leídas completas en alguna pasada, 86 inspeccionadas por secciones, 944 pendientes y 2 generadas excluidas. Una fila con sintaxis correcta o incluida en PHPUnit **no** equivale a revisión manual completa.

El corpus inicial se distribuye en app 464, rutas 11, configuración 23, database 125, resources 281, tests 161, bootstrap 4 y lang 2. Además se inventarían manifiestos, instrucciones y documentos efectivamente consultados. La lectura de una clase no certifica todo su módulo; los comentarios de scope conservan salidas parciales/truncadas.

Grupos excluidos de revisión manual: `.git/`, `vendor/`, `node_modules/`, `public/adminlte/` y demás terceros vendorizados, `public/build/`, caches y logs, binarios/capturas/PDF/PPTX y salidas generadas. Excepción justificada: se leyó el mecanismo de storagePath del framework para aislar pruebas y se copió una plantilla PDF estática a /private/tmp para reproducir un test; no se evaluaron manualmente las dependencias como código propio.

## Pendientes sustantivos

La revisión manual sigue parcial en parser PDF, formato/exportación CSV completos, transferencias/asignación, checkout completo, informes y consultas del dashboard restantes, helpers de EventForm/PackageBuilder, todos los modelos/migraciones, endpoints y vistas no incluidos en la muestra, uploads no revisados, y flujos públicos completos CustomerRequestDraft/RequestCatalogAccess. El inventario enumera cada archivo pendiente dentro del corpus; no se supone que esos archivos estén defectuosos.

Pendiente además: MySQL/MariaDB y EXPLAIN con volumen representativo; restauración/migración con datos previos; dos workers reales y backend de cola de prueba; UI por teclado, foco/lector de pantalla, iPad/Safari; clientes móviles; secretos históricos y retención completa; WAF/CDN/headers/configuración de despliegue; advisories externos. No se declara exhaustiva ni terminada la cobertura manual de esos ámbitos.

No se presupone multitenancy SaaS: existen alcances por usuario, evento, almacén y cuenta comercial. Deben probarse esos límites reales, sin inventar un tenant_id que el producto no usa.
