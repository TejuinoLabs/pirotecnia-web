# Verificación de la auditoría

Fecha local: **2026-12-16**, America/Mexico_City. Baseline `sergio/new-design`, HEAD `fdda323fbd0ddfb284e59d4f812da741449ba522`. Resultados estructurados: [VERIFICATION_RESULTS.json](VERIFICATION_RESULTS.json).

## Comandos y resultados reales

Se usó el binario `/Users/sergiolopez/Library/Application Support/Herd/bin/php85` explícitamente, sin instalar dependencias.

1. **Discovery:** `git status --short`, `git branch --show-current`, `git log -1`, `rg --files`, lecturas de instrucciones/manifiestos/lockfiles/metadatos instalados; inventario SHA-256 de 1,071 archivos antes de la verificación. No se imprimió `.env` ni se leyó BD de trabajo.
2. **Sintaxis:** script de solo lectura que ejecuta `php85 -l <archivo>` en app/routes/config/database/bootstrap/tests excluyendo cache; **727 archivos, 0 errores**. `node --check <archivo>` para **64 módulos, 0 errores**.
3. **Formato:** `php85 vendor/bin/pint --test --format=json`; **exit 1, 107 archivos con diferencias**. No se usó modo de corrección. No había análisis PHPStan/Larastan instalado.
4. **Build:** `npm run build -- --outDir /private/tmp/psr-engineering-audit/build --emptyOutDir`; **exit 0, 2.46 s**, output temporal. Advertencia: app 578.99 kB minificado, 187.78 kB gzip, supera 500 kB. No se reconstruyó public/build.
5. **JS:** `node --test tests/Browser/public-request-workspace-unit.test.mjs tests/Browser/pos-scanner-cart.test.mjs`; **16 pruebas correctas**, 0 fallos. No abren un navegador ni un servidor real.
6. **PHPUnit global:** comando de abajo, **821 pruebas, 9,911 aserciones, 8 fallos, 0 errores y 0 omitidas**, memoria reportada 247.50 MB. El tiempo del JUnit es 98.856 s; el resumen de consola redondea 01:39.006. No se considera verde.
7. **Rerun fixture PDF:** mismo entorno con una copia de `storage/app/templates/plantilla_contrato_original.pdf` en storage temporal; filtro `test_contract_reuses_existing_pdf_and_explicit_event_revocation_blocks_it`: **1 prueba, 4 aserciones, correcta**. No se copiaron PDFs de eventos ni claves de negocio. Los otros siete fallos siguen abiertos.
8. **Complejidad:** reflexión sobre agregador puro con colecciones sintéticas, sin boot/DB; tiempos registrados en ALGORITHMS_AUDIT. No se implementó ni midió una corrección.
9. **Advisories:** Composer audit intentado con PHP 8.5 y Composer disponible 2.8.9; falla DNS curl 6 y avisos de obsolescencia del ejecutable. npm audit también falla DNS ENOTFOUND. La escalación de Composer fue rechazada por revisión automática por posible divulgación de nombres/versiones a servicio público. Se pidió autorización; no se reintentó por otra vía ni se declaró “sin vulnerabilidades”.
10. **Integridad de revisión:** comparación de hashes al cierre y `git diff --check`; resultados y preservación de cambios previos registrados. No commits, push, migraciones reales ni cambios de infraestructura.

## Entorno aislado de PHPUnit

```sh
APP_ENV=testing APP_DEBUG=false DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array OPENAI_API_KEY='' LARAVEL_STORAGE_PATH=/private/tmp/psr-engineering-audit/storage APP_CONFIG_CACHE=/private/tmp/psr-engineering-audit/no-config-cache.php php85 -d memory_limit=768M vendor/bin/phpunit --colors=never   --cache-directory /private/tmp/psr-engineering-audit/phpunit-cache   --log-junit /private/tmp/psr-engineering-audit/phpunit-with-fixture-keys.xml
```

En esta ejecución `php85` representa el binario absoluto anterior. Se crearon directorios de storage y claves RSA Passport **sintéticas y desechables** bajo /private/tmp, con permisos 600, para satisfacer el guard API sin usar claves de la instalación. Los tests de concurrencia crean SQLite en directorios temporales. Cache/sesión/correo son de memoria y no se arrancó un worker operativo. La plantilla PDF estática se copió solo para reejecutar el caso dependiente.

Intentos previos, no ocultados: el primero agotó el límite CLI de 128 MB y no completó JUnit; el segundo, con más memoria y sin claves Passport en el storage temporal, registró 566 LogicException de clave inválida y 8 fallos. Se resolvió el fixture de claves antes de la ejecución de referencia; no son 566 defectos de la aplicación. El resultado de referencia sigue teniendo ocho fallos, con uno de plantilla explicado y verificado aparte.

Los logs completos permanecen en /private/tmp y pueden contener HTML muy extenso de fixtures; el informe incorpora únicamente resúmenes y trazas necesarias sin valores de secretos ni datos reales.

## Checklist con evidencia

| Control | Evidencia / estado |
|---|---|
| Alcance y cambios previos preservados | AUDIT_SCOPE, inventario/hash y estado Git inicial/final. |
| Hallazgos verificables | 19 IDs en FINDINGS, archivo/rango/snippet, regla, escenario, certeza, remedio, esfuerzo y riesgo. |
| Proporcionalidad | Sin corrección automática, dependencias nuevas, reescritura ni migración de framework. |
| Autorización/seguridad | Pasada específica y verificación principal de HIGH; pruebas dinámicas completas pendientes. |
| Constraints/atomicidad | Lectura por muestra y tests SQLite; MySQL/rollback real pendientes. |
| Rendimiento | Microbenchmark explícito; EXPLAIN, p95 y volúmenes reales pendientes. |
| UI y accesibilidad | Lectura parcial de estado/errores; no navegador/teclado/lector de pantalla, pendiente. |
| Suministro | Lockfiles inspeccionados; advisories externos bloqueados, pendiente. |

No se afirma auditoría completa. La verificación automatizada es amplia y la lectura manual está inventariada por archivo/sección. Lo no evaluado queda pendiente, no aprobado.
