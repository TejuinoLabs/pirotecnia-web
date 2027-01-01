# Validación y aceptación

Fecha: 2026-12-31. Todos los escenarios automatizados utilizan registros sintéticos y bases desechables. Los cambios locales anteriores del catálogo, multimedia, POS y configuración móvil se conservaron.

## Matriz funcional

| Área | Evidencia |
|---|---|
| Paquete, precio e independencia entre eventos | `EventRealPreparationTest`: snapshot y contrato de otro evento conservados; cambio posterior de plantilla no reescribe el original |
| Directos, sustituciones, múltiples y adicionales | API probada con productos físicos distintos, cobertura explícita y motivos; no se invoca selección técnica automática |
| Cantidades y preparación parcial | División con fuente histórica y remanente exacto; piezas enteras y decimales permitidos por unidad; proporciones enteras sin desbordamiento |
| Reserva y edición | Stock libre verificado; edición fallida revierte toda la operación; registro anterior conservado; reintento exacto no duplica |
| Dos usuarios / última existencia | `EventRealPreparationMysqlTest`: procesos concurrentes y eventos distintos sobre InnoDB local desechable; una aceptación y un rechazo por falta de stock |
| No controlados | Aceptación explícita, sin balances ni movimientos ficticios; entrega y consumo administrativo probados |
| Equipos identificados | Selección de unidades y confirmación nativas en el mismo evento que los productos reales; ninguna salida durante preparación |
| Entrega parcial, acuse y devolución | Pruebas API: recepción independiente, salida única, devolución excesiva rechazada, reintegro solo con ingreso validado |
| Conciliación | Bloqueada con pendientes; consumo explícito; cierre logístico sin modificar el contrato |
| Historial y nombres | Asignaciones anteriores retenidas, auditoría con usuario/fecha/motivo, snapshots frente a cambios posteriores del catálogo |
| Permisos y contexto | Acciones por permisos/evento/almacén; 403/404 para operaciones no autorizadas; versiones antiguas 409 |
| Flutter y conexión inestable | Cola durable existente, UUID estable tras reinicio, conflictos visibles, evento distinto sin reutilizar otra copia, bloqueo de duplicados del escáner |
| Presentación | Chrome: 390×844, 820×1180 y 1440×1000, sin desbordamiento horizontal; pruebas Flutter de teléfono y regresiones de operaciones, temas y escalado |

## Recorrido conectado ejecutado

`event-real-preparation-e2e.mjs` creó desde el formulario web una sustitución manual de **3.000 kg** que cubre **2.000 unidades administrativas** de un requerimiento original de muestra. Esa cobertura la declara el operador de prueba; no representa una equivalencia técnica.

`event_real_preparation_connected_test.dart` leyó la asignación desde Flutter, preparó 1.500, verificó cobertura 1.000, editó la asignación restante mediante el contrato compartido con el panel, la preparó, confirmó listo, creó la salida, entregó con recepción por el técnico, emitió pase y liberó. Luego registró recolección e ingreso de 1.000 y consumo explícito de 2.500. Resultado: **3.500 físicos entregados, 1.000 devuelto, 2.500 consumido declarado, evento conciliado**, original preservado. Repetir liberación/recolección/ingreso/consumo con el mismo UUID no duplicó sus efectos.

Prueba API adicional: entrega parcial de un requerimiento todavía incompleto, reserva del remanente conservada y conciliación impedida hasta resolverlo.

## Comandos y resultados

- `vendor/bin/phpunit tests/Feature/Inventory/EventRealPreparationTest.php`: **12 pruebas, 144 aserciones, correctas**, incluidas las verificaciones específicas del reporte y de conservación de partidas canceladas.
- `PSR_RUN_MYSQL_TESTS=1 vendor/bin/phpunit tests/Integration/EventRealPreparationMysqlTest.php`: 1 prueba, 8 aserciones, correcta. El arnés existente crea y elimina exclusivamente un esquema aleatorio de pruebas en loopback.
- `flutter test --no-pub` sobre `event_real_preparation_test.dart`, `event_operations_outbox_test.dart` y `event_operations_widgets_test.dart`: 22 pruebas correctas.
- `flutter analyze --no-pub` dirigido al módulo y sus pruebas: sin incidencias.
- Prueba conectada con `PSR_REAL_FIXTURE_MANIFEST`: correcta, contra SQLite y servidor loopback sintéticos.
- Compilación Vite y comprobación de sintaxis JS: correctas. Pint dirigido y comprobación de whitespace: correctos.
- Suite completa de inventario: **202 pruebas, 2,027 aserciones, correctas**. Una aserción detectó la ausencia de un encabezado accesible en la página compacta ya existente; se agregó un `h1` para lectores de pantalla sin duplicar el encabezado visible, y su prueba pasó.

La migración local se limitó al nuevo archivo de preparación. Guardas: URL `.test`, conexión MySQL loopback sin URL alternativa. Conteos y hashes de columnas originales en 16 tablas antes/después: iguales. No se imprimieron credenciales ni datos de clientes. Se conservaron ventas, precios, inventario y registros históricos.

## Límites de aceptación

- La compilación iOS de la vista previa offline terminó correctamente en Xcode. No se obtuvo captura del simulador: este entorno no dispone de `Simulator.app` y el dispositivo reporta ausencia de puerto de pantalla. No se afirma validación visual nativa.
- Escaneo óptico y permisos de cámara deben probarse en un teléfono físico. Las pruebas automatizadas verifican detección/confirmación, repetición, estados y persistencia; el simulador no sustituye al dispositivo.
- Sin costo histórico en el ledger, el reporte muestra costo/rentabilidad real sin determinar. No se reutiliza un precio actual para simularlos.
- Un evento heredado sin snapshot original conserva la observación disponible con su procedencia explícita. No existe reconstrucción retroactiva.
- Para cambios comerciales de un evento que ya tiene asignaciones reales se exige revisar su preparación. No se recortan automáticamente asignaciones físicas expresadas en otras unidades.
- No hubo commits, push, despliegue ni operaciones sobre producción.

## Checklist previo a una entrega autorizada

- [x] Diagnóstico y plan previos a la implementación.
- [x] Reutilizar entidades, permisos, ledger, outbox y diseño existentes.
- [x] Conservar originales e historia, separar cobertura y unidades físicas.
- [x] Reservas, preparación, entrega parcial, recepción y conciliación probadas.
- [x] Validar mercancía sin control de existencias y equipos identificados.
- [x] Verificar concurrencia real en MySQL aislado.
- [x] Compilar assets y ejecutar análisis/pruebas móviles dirigidos.
- [x] Verificar responsive web y recorrido conectado.
- [x] Migración local aditiva con comparación de registros existentes.
- [ ] Aceptación óptica en teléfono físico del almacén.
- [ ] Revisión de negocio y autorización independiente para producción.
