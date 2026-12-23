# Integración HTTP aislada de ganancias

El router `tests/Support/earnings_bridge.php` está fuera de public y solo admite PHP cli-server, cliente/Host localhost, APP_ENV=testing, DB_CONNECTION=sqlite y una base absoluta `/tmp/psr-earnings-*.sqlite`. No carga .env ni config/rutas cacheadas. Rechaza los paths sentinel si existen. Las llamadas salientes Laravel HTTP fallan si no están simuladas; Notification, Mail y Queue se aíslan. No crea respuestas financieras simuladas: las rutas, policies, ledger y SQLite son los reales.

Crear un archivo nuevo (el seed rehúsa sobrescribir una base existente):

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=/tmp/psr-earnings-example.sqlite php tests/Support/earnings_bridge_seed.php
```

Iniciar únicamente en loopback, desde el repositorio Laravel:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=/tmp/psr-earnings-example.sqlite php -S 127.0.0.1:8765 tests/Support/earnings_bridge.php
```

No usar artisan serve ni este router contra un servidor público. El header de prueba `X-Test-Actor: admin|employee-a|employee-b` autentica fixtures exclusivamente dentro de este router. Nunca se añade a las rutas ni middleware de producción.

`GET /__fixture` devuelve event_id, other_event_id, employee_a_id, employee_b_id y admin_id. Requiere el header de actor, igual que las rutas reales. El evento cerrado tiene compensación A150000centavos (120000base+30000viáticos) y B90000centavos. El seed registra la tarifa de A y crea la propuesta, luego confirma el acuerdo por los servicios autorizados existentes.

Flujo HTTP: consultar ganancias como employee-a; registrar como admin un pago500.00 vía POST `/api/technician-payments/payments` con employee_id=A, idempotency_key UUID, method=transfer, paid_on=2026-12-22 y allocations=[{event_id,amount:500.00}] (strings monetarios). Actualizar employee-a: pendiente100000centavos. Registrar otro pago1000.00 con UUID nuevo y actualizar: pagado/saldo0. employee-b conserva90000centavos. Los payloads usan strings monetarios; Flutter nunca recalcula el saldo.

La allowlist permite GET del reporte personal y earnings y payment-history por evento, y POST del registro de pagos. Los demás paths no se sirven, incluidos archivos estáticos. Detener el servidor al terminar. La base está aislada y se puede conservar como evidencia de prueba; no se elimina automáticamente.

Validación inicial del seed: completó las migraciones y servicios, devolvió IDs sin exponer credenciales. Contraprueba APP_ENV=production: rechazada antes de bootstrap. El agente de esta subtarea no inició ningún servidor; la ejecución HTTP completa se coordina con la tarea principal y debe reportarse por separado. SQLite no acredita la semántica de locks de producción MySQL/MariaDB.

El fixture incluye un segundo evento futuro solo de A: propuesta explícita de sueldo500.00 y viáticos0, sin compensación confirmada. Su consulta individual debe conservar subtotal50000 e is_estimated=true antes y después de pagar el evento principal. El saldo reconocido general permanece150000 inicialmente; la estimación separada es50000. No se paga ni confirma automáticamente esta propuesta.

El seed fija únicamente el reloj CarbonImmutable al19dediciembre para ejecutar el snapshot de asignación antes del evento principal del20dediciembre. Comprueba que el pivot real contiene120000centavos de sueldo y30000deviáticos y restaura el reloj antes de confirmar el acuerdo. Así la prueba de prellenado no utiliza tarifas actuales para completar históricos.
