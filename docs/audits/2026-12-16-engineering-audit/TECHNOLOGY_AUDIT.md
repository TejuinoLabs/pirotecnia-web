# Auditoría tecnológica

## Versiones verificadas

Se contrastaron manifiestos, lockfiles y metadatos instalados, sin actualizar paquetes.

| Tecnología | Declarado / fijado | Instalado o ejecución observada |
|---|---|---|
| PHP | composer: ^8.5 | PHP 8.5.10 usado; README documenta que el PHP global 8.6 es incompatible con este entorno |
| Laravel | ^12.53 | 12.53.0 |
| Livewire | ^4.2 | 4.2.1 |
| Passport / Sanctum | ^13 / ^4.0 | 13.5.0 / 4.3.1 |
| PHPUnit | ^13.0 | 13.0.5 |
| Pint | ^1.13 | 1.27.1 |
| Node | sin engines en package.json | 22.22.2 |
| Vite | ^7.3.1 | 7.3.8 |
| Tailwind / Alpine | ^4.2.1 / ^3.15.6 | 4.2.2 / 3.15.11 |
| Axios / Tiptap core / zxing-wasm | rangos en package.json | 1.14.0 / 3.35.2 / 3.1.9 |
| Guzzle / firebase/php-jwt | lockfile | 7.10.0 / 7.0.3; no advisories obtenidos |
| MySQL/MariaDB | stack del proyecto | versión y configuración de despliegue no consultadas |
| SQLite | phpunit.xml | BD sintética en memoria y archivos temporales de tests concurrentes; no equivalencia de locks con MySQL |

Herramientas presentes: PHP lint, Pint, PHPUnit y Node/Vite. No se encontraron ejecutables/configuración de PHPStan/Larastan/Pest ni workflow CI versionado en `.github` en esta revisión. No se instaló ninguna herramienta. Ausencia de CI aquí no prueba ausencia de un pipeline externo.

## Contraste con estándares Laravel

- **Autorización:** boundary central, accesos por objeto y boot de Livewire observados. Persistencia de credenciales tras reset EA-018 y rate limiting EA-008 requieren corrección/verificación.
- **Datos y dinero:** Fixed usa enteros y comprueba límites; InventoryTransaction controla cambios atómicos y anidamiento; IdempotencyService compara payload/clave. EA-004, EA-005, EA-015 y EA-019 muestran fronteras de datos que requieren coherencia.
- **Compras:** PurchaseReceiptService:36,42,162-164 usa multiplicaciones/round sobre float. Desviación confirmada de CORE-DATA-001/LAR-SEC-001, pero no se reprodujo un importe incorrecto concreto. Verificar límites/rounding y migrar al patrón Fixed al modificar ese flujo; no afirmar pérdida financiera demostrada ni cambiar cantidades físicas por estilo.
- **Migraciones:** hay FKs restrictivas y unicidad en ledger, idempotencia, picking/dispatch y devoluciones revisadas. No se ensayaron todas las migraciones ni rollback en el motor objetivo. No se concluye que todas las invariantes estén protegidas.
- **Eloquent/consultas:** paginación/eager loading presentes en lecturas modernas; EA-011, EA-014, EA-017 son oportunidades concretas. No se obtuvieron planes EXPLAIN ni índices de la BD real.
- **Queues:** afterCommit presente en verificación/notificaciones modernas; EA-012 requiere alinear reserva/timeout y medir. No se arrancaron workers reales.
- **Blade/Livewire/Alpine:** no se confirmó un XSS en la muestra; esto no certifica todas las salidas raw. Las acciones revisadas tienen autorización de servidor; faltan recorridos completos de teclado/errores/foco.
- **Cache:** campañas activas usan TTL de 30 segundos, invalidación y revalidación temporal. Se revisaron mecanismos, no un despliegue multiworker ni consistencia de todos los caches.
- **Networking:** EA-003/EA-007. El cliente Firebase crea Guzzle sin límites explícitos observados; posible demora remota, pendiente prueba controlada y configuración externa. No se hizo una llamada real.

La compilación Vite pasó con un chunk de app de 578.99 kB minificado (187.78 kB gzip). Es un aviso de build, no una medición de carga en iPad; medir rutas antes de fragmentar bundles. Se mantuvo el output fuera del repositorio.

No son aplicables SwiftLint/Xcodebuild/Dart Analyzer a esta unidad Laravel. La app Flutter vecina y su compatibilidad visual/funcional requieren auditoría propia, manteniendo estos contratos del backend.
