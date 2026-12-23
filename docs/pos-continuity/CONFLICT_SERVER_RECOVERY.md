# Corrección: editar después de aceptar la versión del servidor

## Reproducción y causa

Dos sesiones del mismo operador abren una cuenta: A guarda un artículo, B lo recupera; A guarda un descuento y B modifica el precio con una revisión anterior. El servidor rechaza correctamente el guardado de B con conflicto. Al aceptar Servidor desde Recuperar carrito, la implementación cargaba la cuenta pero regresaba antes de completar la recuperación: el diálogo permanecía abierto. Además, la resolución de cuentas no retiraba el indicador global de conflicto, el respaldo inicial usado para recuperación ni el reintento de borrador anterior. Esos estados podían seguir mostrando un conflicto ya resuelto.

Se reprodujo en Chrome con dos contextos independientes, PHP local, SQLite privado y cuentas sintéticas. La regresión falló antes de la corrección porque posRecoveryDialog seguía abierto. La ruta directa de cuentas y la de recuperación no completaban el mismo cierre.

## Solución

Se centralizó el cierre en finishServerCartRecovery, invocado después de aplicar y persistir la versión del servidor. Únicamente para la cuenta activa:

- Retira el respaldo inicial de la sesión como candidato automático; la copia archivada de recuperación se conserva.
- Invalida consultas de recuperación anteriores y limpia el indicador de conflicto residual.
- Retira exclusivamente el reintento del borrador de esa cuenta.
- Cierra el diálogo correspondiente y protege la instantánea reconciliada.

No se desactivan controles de revisión ni permisos. Una modificación concurrente posterior puede producir un conflicto nuevo y legítimo. Se conservan las operaciones de precio de catálogo, pagos pendientes y el aislamiento entre cuentas. No hubo cambios de backend, contratos ni cálculos de descuentos.

Archivos de implementación: resources/js/pos-continuity.js y resources/js/pos-accounts.js.

## Verificación

- Node: 51 pruebas aprobadas entre pos-server-recovery, pos-accounts, pos-price-continuity, pos-sync-queue y pos-http.
- PHPUnit PosAccountsTest: 27 pruebas, 280 aserciones aprobadas, SQLite aislado.
- Chrome: resolución directa y Recuperar carrito tras recargar B. Sin indicadores de conflicto ni diálogos abiertos; B modifica el precio a130.00, lo guarda y una lectura posterior del servidor confirma ese precio y conserva el descuento de A.
- La recuperación posterior usa la revisión reconciliada, sin volver al respaldo inicial obsoleto.
- npm run build y git diff --check correctos. Advertencia existente de tamaño de bundle.

Pruebas: tests/Browser/pos-server-conflict.test.mjs (requiere fixture desechable seed-pos-accounts.php y serve-user-access.php), pos-server-recovery.test.mjs y regresión añadida a pos-accounts.test.mjs. El script Chrome utiliza exclusivamente localhost:8804 y valida que el manifest provenga del directorio privado de pruebas. La compilación del fixture debe apuntar a assets actuales; no reutilizar un build temporal anterior.

Se aplicó BUG_FIX (WF-04-001..003), preservación de datos y verificación proporcional de TejuinoLabs. Corregido localmente; no se desplegó ni se hicieron commits/push.
