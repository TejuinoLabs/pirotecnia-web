# Preparación de eventos · Refactor operativo

> Actualización: la preparación web ahora usa [Listo por producto y sustituciones físicas](preparacion-fisica/README.md). El flujo de reservas descrito más abajo se conserva como antecedente técnico.

12 de diciembre de 2026. Implementación local sobre el módulo existente. No hay migraciones nuevas, cambios automáticos de datos históricos ni despliegue en producción.

**Actualización vigente:** [Preparación rápida, conteo sin salir y regreso desde Inventario](FLUJO_RAPIDO.md). El flujo habitual ahora registra las etapas internas con una sola confirmación física; las acciones manuales descritas abajo quedan como revisión avanzada.

## Resultado y navegación

Eventos → Preparación → Preparar evento (`/events/{event}/preparation`). La pantalla reúne cliente, fecha, estado logístico guardado, responsable, recuentos, incidencias, avance verificado y siguiente paso. Una lista une requerimiento, producto, cantidad, reserva, almacén, información de inventario y confirmación de surtido. Las revisiones de almacén ya no requieren consultar tablas independientes de asignaciones.

La acción principal depende del estado: incorporar requerimientos, iniciar preparación, revisar faltantes, abrir revisión de surtido o finalizar. Cantidades, cambios de almacén y altas operativas permanecen en acciones contextuales con sus permisos originales. El seguimiento técnico está en un bloque independiente; no incrementa el avance de inventario. Entregas, devoluciones y pases se consultan al expandir su sección, evitando cargar detalles secundarios durante la revisión inicial.

| Antes | Después |
| --- | --- |
| Barra con iniciar, crear picking, finalizar y otras operaciones simultáneas | Siguiente paso visible y acciones secundarias agrupadas |
| Tablas separadas de requerimientos, abastecimiento, asignaciones y picking | Cada requerimiento muestra su reserva y confirmación de surtido |
| Productos específicos mezclados con todo el catálogo | Referencia exacta primero; otras referencias solo si la sustitución está permitida y son compatibles |
| Tabla de candidatos de once columnas con desplazamiento horizontal | Tarjetas adaptables, búsqueda y filtros, estados y explicación legible |
| Score y arreglos de razones como información operativa | Explicación localizada; diagnóstico colapsado solo para administradores autorizados |
| Ausencia de saldo interpretada visualmente como cero | Sin registro, cero confirmado y conciliación pendiente diferenciados |
| Porcentaje de asignaciones interpretado como preparación terminada | Avance verificado basado en surtido revisado; reserva y seguimiento técnico separados |
| «Faltan asignaciones» | Recuento de pendientes y mensajes con ID, producto y acción de revisión |
| Paginación aunque solo existe una página | En el listado de preparación solo se muestra si hay varias páginas |

## Investigación del caso 544 / 618

Los registros existen en la base local. La consulta fue exclusivamente de lectura, antes y después del trabajo:

- Evento 544: estado administrativo `pending`, logística `preparing`, sin automatización ni almacén explícito.
- Requerimiento 618: `specific_product`, producto 110, cantidad 1, asignado 0, sin sustituciones.
- No tiene asignaciones ni filas en `inventory_balances` para ese producto.

La proyección nueva devuelve un requerimiento pendiente, avance verificado 0%, condición `unknown`, físico/disponible sin verificar y finalización bloqueada. [Resultado de lectura de la proyección](evidencia/proyeccion-local-544-618.json).

Esto significa **sin registro de existencias**, no «cero confirmado» ni «disponible». La interfaz anterior no lo distinguía y mostraba candidatos ajenos como filas incompatibles. Se conserva el registro real sin modificarlo; el caso se reproduce además en una base sintética aislada. [Campos mínimos consultados](evidencia/caso-local-544-618.json). No se consultaron ni modificaron registros de producción.

## Decisiones de arquitectura

Se mantienen rutas, controlador, tablas y servicios de requisitos, reservas, surtido, entregas y devoluciones. No hay un módulo paralelo.

`EventPreparationOverview` es una proyección de lectura para la pantalla y sus candidatos. Agrupa consultas de reservas, productos, almacenes y revisiones; reutiliza `InventoryAvailabilityService`, `ProductMatcherService` y `WarehouseScope`. Calcula los requisitos de finalización que usa también `EventPreparationService`, de forma que la pantalla y el servidor no mantengan reglas distintas de disponibilidad o avance.

`EventPreparationService::show()` agrega `overview` y `verified_percent_completed`. Conserva los campos anteriores para integraciones. En particular, `percent_completed` conserva el significado histórico de porcentaje asignado; **la nueva interfaz utiliza exclusivamente el porcentaje verificado de `overview`**. La cobertura proyectada existente se conserva como dato de integración, sin guardar alertas durante esta lectura.

`resources/js/event-preparation.js` dibuja la pantalla y los candidatos, integrándose con los formularios, CSRF, errores y transporte existentes de `inventory-panel.js`. Blade contiene estructura y enlaces, sin cálculos de inventario ni decisiones de autorización. La hoja de estilos usa las variables existentes y soporta preferencia de color claro/oscuro; el resto del panel conserva su apariencia. No hay nuevas dependencias.

```mermaid
flowchart LR
  A[Eventos] --> B[Preparación de eventos]
  B --> C[Panel unificado del evento]
  C --> D[Revisar requerimiento]
  D --> E[Elegir producto y almacén]
  D --> F[Existencias: revisión autorizada]
  C --> G[Seguimiento técnico independiente]
  C --> H[Entregas, devoluciones y pases]
```

```mermaid
flowchart TD
  R[Requerimiento] --> I{¿Inventario verificado?}
  I -->|Sin registro o pendiente| V[Revisar existencias o conciliación]
  I -->|Sí| C[Revisar compatibilidad y reservas]
  C --> P{¿Protegido o restringido?}
  P -->|Regla obligatoria| A[Solicitar revisión autorizada]
  P -->|Uso protegido permitido| M[Exigir permiso y motivo cuando corresponda]
  P -->|Disponible| S[Reservar sin descontar físicamente]
  M --> S
  S --> K[Abrir revisión de surtido del almacén]
  K --> Q[Confirmar cada cantidad física]
  Q --> T[Cerrar revisión de surtido]
  T --> L[Finalizar preparación con revalidación]
```

```mermaid
stateDiagram-v2
  [*] --> pending
  pending --> preparing: iniciar preparación
  reserved --> preparing: iniciar o asignar
  preparing --> preparing: reservar y verificar surtido
  preparing --> ready: requisitos y revisiones completos
  ready --> preparing: reapertura explícita con pendientes
  ready --> dispatched: salida física autorizada
  dispatched --> in_operation: seguimiento existente
  in_operation --> awaiting_return: devolución pendiente
  awaiting_return --> closed: conciliación existente
```

El diagrama muestra estados logísticos **existentes**. No se crean nuevos valores persistidos. «Pendiente de revisión», «Reservado; falta revisar surtido» y «Surtido confirmado» son etiquetas de presentación, no estados nuevos de base de datos. Las etapas posteriores al despacho conservan sus transiciones y controles originales.

```mermaid
flowchart TD
  UI[inventory-panel.js / event-preparation.js] --> HTTP[OperationalInventoryController]
  HTTP --> PREP[EventPreparationService]
  PREP --> VIEW[EventPreparationOverview]
  VIEW --> STOCK[InventoryAvailabilityService]
  VIEW --> MATCH[ProductMatcherService]
  HTTP --> RES[RequirementAllocationService]
  HTTP --> PICK[EventPickingService]
  HTTP --> DIS[EventDispatchService]
  DIS --> PREP
  RES --> TX[InventoryTransaction]
  PICK --> TX
  PREP --> TX
  TX --> AUD[Auditoría y relaciones existentes]
```

## Inventario y reglas de validación

| Condición | Representación / consecuencia |
| --- | --- |
| Inventario registrado y suficiente | Disponibilidad verificada; la reserva se revalida al guardar |
| Insuficiente | Se indica el faltante; nunca se promete inventario esperado |
| Fila registrada con cantidad cero | Existencia cero confirmada |
| Sin fila de saldo | Sin registro; físico y disponible se presentan sin verificar |
| Registro parcial | Pendiente de verificar; no es disponibilidad confirmada |
| Conciliación de ventas/comercial pendiente | Pendiente de conciliación; no habilita reservas nuevas |
| Reservas existentes | Se muestran separadas del físico y del disponible |
| Stock protegido | Permiso y motivo cuando se supera la disponibilidad libre |
| Regla de exclusión obligatoria | No elegible; no se ofrece una aprobación automática |
| Almacén fuera del alcance del usuario | Lectura del candidato rechazada; no se exponen nuevos saldos de ese almacén |

La selección exacta no cambia la compatibilidad del dominio. Las características, reglas, tolerancias, restricciones y autorizaciones se siguen comprobando en `ProductMatcherService` y `RequirementAllocationService`. Una sustitución usa el mismo selector y conserva el motivo obligatorio; no se permite si el surtido ya comenzó. El candidato se recalcula ignorando únicamente su propia reserva cuando se revisa una sustitución autorizada.

La reserva válida necesita saldo registrado, sin conciliación pendiente, artículo vigente y saldo suficiente para las reservas que lo comprometen. El servidor no crea un saldo para ocultar una ausencia ni registra movimientos al consultar. Las cantidades de compra esperadas no cuentan como surtido verificado.

Avance por requerimiento: `min(cantidad requerida, surtido confirmado con revisión cerrada + entregas confirmadas) / cantidad requerida`. El avance global es la media de estos avances individuales, evitando sumar cantidades de unidades distintas como si fueran intercambiables. Cada requerimiento completo incrementa el recuento confirmado. Cancelados y cerrados quedan fuera de los pendientes activos; su historia se conserva.

Para finalizar se requieren requerimientos activos, cantidades verificadas completas y todas las revisiones de surtido no canceladas cerradas. Un contador `quantity_allocated` aislado no sustituye reservas reales ni revisión física. Las salidas nuevas y su confirmación vuelven a comprobar estos requisitos: un estado antiguo `ready` no basta.

Los estados inconsistentes se muestran sin corregir registros durante una lectura. Cuando un evento `ready` tiene pendientes, **Reabrir preparación para revisión** utiliza la invalidación existente del dominio: conserva el historial, cancela revisiones/salidas aún no confirmadas según las reglas vigentes, invalida pases afectados y retorna a `preparing`. Las entregas confirmadas no se borran. La acción queda auditada. Una preparación válida y lista no se reinicia por esta vía.

`InventoryTransaction` conserva el bloqueo global y los bloqueos de evento, requerimiento y productos. Asignación y sustitución incorporan el contrato persistido de idempotencia existente, usando la misma clave para reintentos de una operación. Los reintentos de inicio/finalización conservan responsable y fecha original y no duplican su auditoría. Fallos de validación revierten la transacción. Las excepciones técnicas siguen en el registro de Laravel; la pantalla no muestra el mensaje interno de errores 500.

## Permisos

| Operación | Permiso / alcance |
| --- | --- |
| Consultar preparación, candidatos, iniciar, confirmar surtido, finalizar | `events.prepare`, alcance de evento/almacén vigente |
| Reservar o sustituir una referencia | `events.prepare`, compatibilidad y almacén autorizado |
| Cambiar cantidades, agregar producto o sincronizar almacén | `events.manage` y validaciones existentes |
| Revisar existencias | `inventory.view`, almacenes autorizados |
| Usar unidades protegidas | `inventory.override_protected` y motivo, además de las restricciones obligatorias |
| Diagnóstico interno de candidatos | `platform.admin`; cerrado por defecto |
| Revisar actualización del seguimiento técnico | `mobile.protocol.manage` |
| Crear/confirmar entrega | `inventory.dispatch`; preparación vigente, técnico asignado y controles existentes |
| Conciliación y devoluciones | `inventory.return` y alcance de almacén |
| Emitir/revocar pase | `inventory.departure.issue` / `inventory.departure.revoke`; recepción, firmas, identidad e incidencias vigentes |

No se amplían permisos para simplificar la pantalla. Se comprueban tanto en servidor como al presentar acciones. Consultar una preparación no concede acceso a saldos de almacenes ajenos.

## Archivos modificados o creados

- `app/Services/Inventory/EventPreparationOverview.php`: proyección unificada, candidatos legibles y semántica de inventario.
- `app/Services/Inventory/EventPreparationService.php`: resumen, avance verificado, finalización, reapertura y reintentos seguros.
- `app/Services/Inventory/RequirementAllocationService.php`: verificación de inventario y errores contextuales.
- `app/Services/Inventory/EventDispatchService.php`: revalidación de preparación antes de salidas.
- `app/Http/Controllers/API/OperationalInventoryController.php`: candidatos y contexto de sustitución, idempotencia de reservas/sustituciones.
- `resources/js/event-preparation.js`, `resources/css/event-preparation.css`: panel, tarjetas, accesibilidad y tema.
- `resources/js/inventory-panel.js`, `resources/views/panel/inventory/operations.blade.php`: integración en el módulo existente y carga contextual de operaciones secundarias.
- `tests/Feature/Inventory/EventPreparationUxTest.php`, `tests/Browser/seed-event-preparation.php`, `tests/Browser/event-preparation.test.mjs`: regresión y evidencias sintéticas.
- Este informe y `docs/PLAN_MAESTRO_PIROTECNIA_SAN_RAFAEL.md`.

Se preservan los cambios previos no confirmados de etiquetas y aprobación de eventos.

## Pruebas y evidencias

Suite completa: **664 pruebas / 7,407 aserciones correctas**. Pruebas nuevas: **16 casos / 83 aserciones**, incluidos producto específico, sin registro/cero, errores accionables, reserva versus surtido, contador falso, finalización y reintentos, estado listo inconsistente, reapertura auditada, idempotencia, permisos y almacenes ajenos, diagnósticos y estados cerrados/cotización. Las pruebas existentes de inventario y abastecimiento también pasan. La suite incluye las carreras reales con conexiones independientes de `InventoryConcurrencyTest` para reserva frente a venta; conserva el bloqueo existente que impide comprometer más inventario del físico.

Navegador Chrome: escritorio 1440 px, iPad vertical 768, iPad horizontal 1024 y teléfono 390, con preferencias reales de color claro y oscuro. Ocho escenarios revisan pantalla y selector sin desbordamiento horizontal; un recorrido adicional selecciona con teclado y guarda una reserva sin incrementar el avance verificado. Se comprueban diagnósticos cerrados y ausencia de acción para productos sin inventario verificado. Se preservan controles de al menos 44 px y preferencia accesible de la aplicación.

Evidencias: [escritorio](evidencia/escritorio-oscuro.png), [selector en iPad claro](evidencia/ipad-vertical-claro-productos.png), [teléfono](evidencia/telefono-oscuro.png), [resultados de navegador](evidencia/navegador.json). Las capturas contienen solo datos sintéticos.

Comandos de verificación:

```text
php85 vendor/bin/phpunit tests/Feature/Inventory/EventPreparationUxTest.php --no-progress
php85 -d memory_limit=768M vendor/bin/phpunit --no-progress
npm run build
php85 artisan view:cache
node --check resources/js/event-preparation.js
node --check resources/js/inventory-panel.js
git diff --check
```

Para reproducir navegador, pasar `PSR_FIXTURE_DB` a `tests/Browser/seed-event-preparation.php` con un archivo SQLite nuevo dentro de `/private/tmp`; se rechazan archivos existentes. Iniciar `serve-pos-improvements.php` en loopback 8797 con la misma variable y ejecutar `node tests/Browser/event-preparation.test.mjs`. El router autentica un usuario sintético y no debe desplegarse. El recorrido guarda una reserva en esa base temporal: usar una base nueva al repetir el recorrido completo.

## Limitaciones y aceptación operativa

No se inventan existencias para el producto del caso real 618. Requiere revisión autorizada y, si procede, registro de conteo o recepción en el módulo de inventario existente. La preparación seguirá mostrando el pendiente hasta resolver sus datos reales.

Las tarjetas no conceden sustituciones ni permiten omitir confirmaciones de cantidades, cierre de revisión, firmas o recepción. Las restricciones que dependen de inventario pueden cambiar entre consulta y guardado: el servidor vuelve a validarlas. No se añade sincronización en tiempo real entre navegadores; tras cambios ajenos hay que actualizar la pantalla.

Validación de operación recomendada: revisar el caso 544/618 sin cambiar datos, verificar con un usuario de almacén limitado, realizar un evento de prueba con reserva parcial → surtido → cierre → listo, y comprobar la integración de entrega/recepción/pase con las reglas vigentes antes de desplegar. La disponibilidad física se confirma por personal autorizado; una prueba de software no certifica el conteo real.
