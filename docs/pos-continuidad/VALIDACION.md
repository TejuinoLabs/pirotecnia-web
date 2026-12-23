# Validación local del P0

2026-12-20. Todos los datos comerciales de estas pruebas son sintéticos. Se usaron bases SQLite temporales y MySQL local con esquemas aleatorios desechables protegidos por `DisposableMysqlDatabase`. No se ejecutaron migraciones en la base habitual ni producción.

## Resultados

- Node: 132 pruebas de regresión aprobadas, incluidas consultas de recuperación fuera de orden.
- Laravel/PHP 8.5: 37 pruebas / 322 aserciones de continuidad, cuentas y autorización; 88 pruebas / 933 aserciones adicionales de borradores, precios, catálogo, cobros mixtos, notas y consignaciones: todas pasaron.
- MySQL/InnoDB: 9 pruebas / 54 aserciones. Incluye CSRF real, claves de recuperación, cupos independientes, idempotencia de precio, consulta financiera y carrera de dos procesos/dispositivos que confirma una sola venta.
- Chrome real con Blade/Alpine y sesión/CSRF ordinarios: matriz de 11 escenarios agrupados, recuperación legacy, estrés y dos pestañas; sin excepciones JS en sus ejecuciones aprobadas.
- Vite: compilación de producción en directorio temporal. Advertencia de bundle principal superior a 500 kB; no se añadieron dependencias. No se publicaron assets.
- Pint sobre PHP nuevo y sintaxis JavaScript/PHP: verificación acotada a los cambios. El ejecutable por defecto de Pint emitió deprecaciones de su runtime PHP más reciente; las pruebas de aplicación se ejecutaron expresamente con Herd PHP 8.5.

Se corrigieron durante la verificación los fallos reales de proxies, temporizadores e inicialización concurrente del nuevo mecanismo; los resultados fallidos iniciales no se contabilizan como aprobaciones. Un lanzamiento accidental del script conectado de promociones dentro de `node --test` no pudo abrir Chrome bajo sandbox; se separó de la suite unitaria y no se declara validado por ese intento. Las pruebas de negocio de precios/promociones aplicables a borradores sí forman parte de las suites PHP y Node indicadas.

## Evidencia de navegador

- [Reproducción HTTP y respuesta tardía](evidencia/reproduccion.json): conserva las siete líneas originales / $1,344; simulación de 419, 500, 502 HTML, 503, 504, 429, 422 y 409; espera real de 15 segundos con cambio de cuenta; pérdida de acuse después de guardar realmente; falla de IndexedDB; recarga.
- [Legacy](evidencia/legacy.json): recupera siete líneas aun con retención ordinaria desactivada, continúa tras autoguardado fallido, llega a diez unidades después de desconexión, conserva sesión/contexto; recuperación medida 591 ms en esa ejecución.
- [Estrés](evidencia/estres.json): diez cuentas de trabajo, cien incorporaciones, cuarenta cambios de cantidad, un cambio real de presentación pza a caja, 140 unidades verificadas en el servidor, tres fallos deliberados, cero pérdidas/duplicados y cero excepciones JS. Duración 36.7 s; 252 solicitudes observadas, tasa normalizada 438.3/min (no significa 438 solicitudes observadas durante un minuto completo). PUT de borradores 103; activaciones 110; contexto 20; listados/lecturas restantes 19. No hubo rechazo por cupo en esa ejecución. Los escenarios de 429 tienen pruebas específicas.
- Guardados explícitos en el estrés: promedio 438.3 ms, máximo 1146 ms, mínimo 4 ms (incluye no-op y rechazo simulado). Recuperación 778 ms. Heap después de GC: 16.57 MB antes y 10.21 MB después. Esta muestra corta no demuestra ausencia de fugas en una jornada completa.
- [Dos pestañas reales](evidencia/pestanas.json): una guarda tres unidades; la otra conserva sus dos unidades y recibe conflicto 409. Respaldos de página distintos y servidor sin sobrescritura silenciosa.
- Diseño [320 px](evidencia/p0-320.png), [390 px](evidencia/p0-390.png), [768 px](evidencia/p0-768.png). La lista del carrito conserva 95, 359 y 469 px respectivamente; sin desbordamiento horizontal. También se probaron 1024 y 1366 px. Se compactó la barra porque la primera versión dejaba solo 11 px a 320×568.

Los siete productos de importe inicial, el producto faltante de cinco unidades y el precio $10 son equivalentes sintéticos; no se modificó ni se consultó el SKU real 10175.

## Matriz de los 25 escenarios

| # | Reproducción / verificación |
|---|---|
| 1–8 | `pos-http`, `pos-price-continuity`, Chrome connected: 419/500/502 HTML/503/504/429/422/409; alternativas disponibles y carrito original intacto. CSRF middleware real prueba rechazo inicial y mismo cuerpo con token vigente. |
| 9 | Chrome legacy con red offline antes de capturar; Node distingue no enviado de confirmación desconocida. |
| 10 | Chrome ejecuta el POST real, descarta la respuesta y reintenta la misma clave; una sola línea. PHP comprueba un único cambio de tarifa/auditoría y cero movimientos de inventario. |
| 11 | Chrome espera 15 s reales, cierra modal y cambia de cuenta; no agrega en la nueva cuenta. |
| 12 | Node fuerza dos acuses de precio y consultas de recuperación fuera de orden; se conserva el origen. Estrés agrega latencia variable a solicitudes concurrentes. |
| 13 | Chrome cambia de cuenta mientras guarda precio; Node cubre confirmaciones tardías y cierre/reapertura. |
| 14–15 | Estrés y legacy editan durante autoguardado, inyectan fallos y siguen agregando. Verificación final contra servidor, no solo contra DOM. |
| 16 | Node prueba cerrar, usar precio existente, temporal o pendiente después de fallo; Chrome cierra durante petición lenta. |
| 17 | Chrome despacha pagehide/pageshow/visibilitychange y reconexión. **Pendiente suspensión física de Safari/iPad**; no equivale a emular iOS suspendido. |
| 18 | Chrome recarga tras respaldo local legacy y después de guardar cuentas; mismas líneas y cantidades. |
| 19 | Chrome simula sesión 401 con carrito; conserva pantalla y productos y vuelve a comprobar identidad. Prueba PHP mantiene CSRF y Node limita reintento a uno. No se esperaron 120 minutos reales. |
| 20 | Chrome abre dos pestañas reales: respaldo independiente y edición obsoleta rechazada; Node prueba inicialización y claves concurrentes. |
| 21 | Carrera nativa MySQL confirma una sola venta entre dos procesos; pruebas de recuperación impiden reabrir una cuenta finalizada. No se usaron dos dispositivos físicos. |
| 22 | Node evita agregado duplicado y conserva cuerpo; PHP repite request_id y comprueba una sola escritura comercial. |
| 23 | Chrome fuerza QuotaExceededError real desde IDBObjectStore.put; mantiene líneas y muestra ausencia de respaldo confirmado. |
| 24 | PHP aplica cupos pequeños y obtiene 429/Retry-After, separando catálogo/finanzas/lecturas; Chrome y Node prueban alternativas y espera. No se provocó saturación en producción. |
| 25 | Chrome cierra revisión pendiente, cambia de cuenta y vuelve tras acuse perdido; legacy recupera cambios pendientes después de recarga. Node prueba archivo previo a elegir servidor, conflicto y cuentas payment_pending/finalizadas. |

El estrés de navegador usa siete referencias y cambia una línea de pza a una presentación caja real. Tarifas por tipo de cliente, precios pendientes, manuales y permanentes se verifican además en las regresiones de borrador/precios y los escenarios de revisión; no se afirma que la misma corrida de estrés mezclara todas esas variantes. No se ejecutó una jornada completa de varias horas.

## Reejecución

PHP: usar entorno testing, SQLite `:memory:`, cache/session array y storage temporal. Ejecutar `tests/Feature/Authorization/PosContinuityTest.php`, `PosAccountsTest.php`, `PosScopedAccessTest.php` y las suites de regresión citadas. Para MySQL: `PSR_RUN_MYSQL_TESTS=1`, `tests/Integration/PosContinuityMysqlTest.php` y `PosAccountsMysqlConcurrencyTest.php --filter 'PosContinuityMysqlTest|test_two_devices_confirm_only_one_sale'`. El helper rechaza conexiones no locales y solo elimina su esquema aleatorio propio.

Navegador: `php tests/Browser/seed-pos-continuity.php` crea el manifest privado. Compilar con `npm run build -- --outDir /private/tmp/psr-p0-build`; iniciar `tests/Browser/serve-user-access.php` en 127.0.0.1:8804 con `PSR_ACCESS_FIXTURE_MANIFEST` apuntando exclusivamente al manifest temporal. Ejecutar los scripts `pos-continuity-connected`, `pos-continuity-stress` y `pos-continuity-tabs` con la ruta del manifest. Para `pos-continuity-legacy`, reiniciar el mismo servidor con `POS_MULTI_ACCOUNTS_ENABLED=false` y `POS_ACCOUNT_TOKENS_ENABLED=false`. Para los otros scripts usar true. Las identidades/passwords sintéticas del manifest no deben publicarse. Los scripts escriben evidencia sanitizada en `/private/tmp/psr-p0-ui`.

## Pendientes reales y criterio de entrega

Las cuatro etapas tienen implementación local y pruebas disponibles. Quedan fuera de la evidencia: Safari físico/iPad, expiración real prolongada, desalojo de almacenamiento por iOS, un turno completo y diagnóstico del proxy/red de producción. No se declara eliminado todo origen posible del incidente intermitente. El hotfix de precio/transporte es independiente de activar cuentas múltiples; no exige esperar una refactorización completa. Antes de una eventual publicación, realizar aceptación en la iPad real y revisar el despliegue conjunto de assets/API/migración aditiva; esa publicación no está autorizada ni realizada aquí.
