# Preparación rápida y regreso desde Inventario

> Actualización: la preparación web ahora usa [Listo por producto y sustituciones físicas](preparacion-fisica/README.md). El flujo de reservas descrito más abajo se conserva como antecedente técnico.

12 de diciembre de 2026. Implementado y verificado localmente. Sin migraciones ni cambios de registros reales o de producción.

## Operación actual

1. Si el producto está físicamente pero falta su registro, pulsar **Actualizar existencia** en el propio evento. El formulario tiene producto y almacén preseleccionados; se captura la cantidad real y el motivo del conteo.
2. Pulsar **Guardar existencia y continuar preparando**. Se permanece en el evento y se vuelve al requerimiento actualizado. El conteo no marca mercancía como preparada.
3. Marcar **Ya preparé…** en los productos que se verificaron físicamente, o **Ya preparé todos** si se prepararon todos los disponibles.
4. Pulsar **Confirmar y dejar listo** cuando se hayan marcado todos los pendientes. Una sola operación registra reservas necesarias, confirmaciones y cierre de revisión, y deja el evento listo si no hay pendientes.

La barra de confirmación permanece visible al desplazarse. Si solo se preparó parte, se guardan exclusivamente esos requerimientos y se mantiene el evento en preparación, con avance de los requisitos verificados. Los restantes pueden confirmarse después sin repetir lo ya registrado.

Cuando se usa **Revisar existencias** para abrir el listado de inventario aparte, aparece **Volver a preparación del evento #…**. El enlace restaura también el requerimiento y consulta los datos actualizados.

## Problema corregido

La ruta `/inventory` redirigía a `/panel/inventories` y descartaba todos los filtros y el contexto de origen. El nuevo comportamiento conserva únicamente los parámetros de filtros y los identificadores de evento/requerimiento admitidos. El destino de regreso se construye con una ruta interna; no acepta destinos arbitrarios. Se valida que el requerimiento pertenezca al evento y que el usuario tenga acceso a ese evento y almacén.

El flujo anterior exigía elegir producto, reservar, abrir revisión de almacén, confirmar cada cantidad, cerrar la revisión y finalizar en acciones separadas. Estas operaciones siguen existiendo para revisiones avanzadas, pero la operación habitual las coordina en una sola confirmación física explícita.

## Reglas preservadas

- Actualizar inventario requiere `inventory.adjust`, almacén autorizado, cantidad real, motivo e inventario esperado para detectar conflictos. El formulario no supone una cantidad real: el campo se deja vacío para que el responsable capture su conteo.
- Confirmar preparados requiere `events.prepare`, alcance de evento/almacén y declaración explícita de preparación física. Las casillas se muestran desmarcadas, incluso después de actualizar existencias.
- Solo se reservan automáticamente las unidades pendientes del **producto exacto** ya contratado y en el almacén indicado, si existe saldo verificado, compatibilidad y disponibilidad libre suficiente.
- Un requerimiento por especificación necesita que el usuario elija primero una referencia compatible. No se elige una sustitución automáticamente ni se autorizan unidades protegidas mediante el flujo rápido.
- El conteo registra un ajuste real mediante el servicio existente. La confirmación de preparación solo reserva y verifica; no registra una salida física ni una entrega al técnico.
- Cada petición revalida una huella de cantidades, reservas y existencias. Si cambiaron, exige actualizar y revisar las casillas.
- Una transacción conserva los bloqueos de inventario y revierte todo el lote si falla un requisito. No deja una confirmación parcial silenciosa.
- Los reintentos usan la misma clave de idempotencia. No duplican reservas, revisiones ni auditorías.
- La revisión rápida nueva agrupa únicamente las reservas de los requerimientos seleccionados, por almacén. No confirma líneas no seleccionadas. Las revisiones anteriores se conservan con sus relaciones y reglas.
- No se omiten recepción del técnico, firmas, identidad, incidencias ni autorización del pase de salida.

## Arquitectura y archivos

`EventPreparationConfirmation` coordina los servicios existentes dentro de `InventoryTransaction`: inicio de preparación, asignación exacta, actualización de reservas, revisión física, cierre de revisión y finalización. La auditoría registra los requerimientos que el usuario reconoció como preparados. La lectura de preparación agrega las opciones del flujo rápido y una huella de revisión, sin modificar registros.

`EventPickingService::create()` admite una selección opcional de reservas derivada por el servidor. El flujo manual sin esa selección conserva su comportamiento original. Esto permite que una confirmación parcial cierre su propia revisión y avance sin crear líneas pendientes para productos no elegidos.

`inventoryCount()` se reutiliza dentro de la preparación, conservando validaciones y conflictos de conteo. La pantalla se actualiza al guardar, sin abandonar el evento. Los enlaces al inventario añaden evento y requerimiento; `InventoryPanelView` valida esos identificadores antes de presentar el regreso.

| Área | Archivos |
| --- | --- |
| Coordinación | `app/Services/Inventory/EventPreparationConfirmation.php`, `EventPreparationService.php`, `EventPickingService.php` |
| HTTP y contexto | `app/Http/Controllers/API/OperationalInventoryController.php`, `app/Services/Panel/InventoryPanelView.php`, `routes/inventory_api.php`, `routes/web.php` |
| Interfaz | `resources/js/event-preparation.js`, `resources/js/inventory-panel.js`, `resources/css/event-preparation.css`, `resources/views/panel/inventory/operations.blade.php` |
| Verificación | `tests/Feature/Inventory/EventPreparationUxTest.php`, `tests/Browser/event-preparation-fast.test.mjs`, actualización de `event-preparation.test.mjs` |

```mermaid
flowchart LR
  E[Preparación del evento] --> C[Actualizar existencia aquí]
  C --> G[Guardar conteo autorizado]
  G --> E
  E --> I[Inventario aparte con contexto]
  I --> V[Volver al evento y requerimiento]
  V --> E
  E --> M[Marcar productos físicamente preparados]
  M --> F[Confirmar una vez]
  F --> P{¿Quedan pendientes?}
  P -->|Sí| E
  P -->|No| L[Preparación lista]
```

```mermaid
sequenceDiagram
  actor U as Responsable
  participant UI as Preparación
  participant C as Confirmación rápida
  participant TX as Transacción de inventario
  participant S as Servicios existentes
  U->>UI: Marca productos preparados físicamente
  UI->>C: IDs + huella + reconocimiento + clave de reintento
  C->>TX: Bloquear evento e inventario
  TX->>C: Validar huella y acceso
  C->>S: Reservar producto exacto si falta
  C->>S: Revisar únicamente reservas seleccionadas
  C->>S: Confirmar cantidades y cerrar revisiones completas
  C->>S: Finalizar solo si todos los requisitos están verificados
  C->>TX: Auditar y confirmar transacción
  C-->>UI: Estado actualizado
  UI-->>U: Listo o pendientes concretos
```

## Validación

**Suite completa: 674 pruebas / 7,461 aserciones correctas.** Pruebas enfocadas de preparación e inventario: 57 pruebas / 440 aserciones. Vite, Blade, formato PHP y revisión de sintaxis JavaScript correctos. Vite conserva la advertencia informativa existente de tamaño de paquetes.

Las pruebas cubren conteo seguido de confirmación conjunta, reconocimiento físico obligatorio, datos obsoletos, inventario desconocido, confirmación parcial con avance real, reversión completa ante insuficiencia compartida, ausencia de sustituciones automáticas, protección de stock, permisos de conteo y preparación, idempotencia y regreso interno autorizado al requerimiento.

El recorrido de navegador usa datos sintéticos nuevos: abre Inventario desde el evento, regresa al requerimiento, actualiza dos productos sin abandonar la preparación, comprueba que las casillas no se marcan al contar, y confirma cuatro productos en una acción. Comprueba estado persistido `ready`, avance 100% y ausencia de despachos creados. También verifica ocho combinaciones de pantalla/tema (escritorio, iPad vertical/horizontal y teléfono), barra visible sin desbordamiento, selección por teclado y controles accesibles.

Ver [resultados de navegador](flujo-rapido/navegador.json), [escritorio](flujo-rapido/escritorio-dark.png), [teléfono](flujo-rapido/telefono-light.png). Las capturas son exclusivamente de prueba; no incluyen información real de clientes.

Para reproducir, crear una base nueva con `PSR_FIXTURE_DB=/private/tmp/<archivo-nuevo>.sqlite php85 tests/Browser/seed-event-preparation.php`. Iniciar el router de pruebas `serve-pos-improvements.php` en loopback 8797 con esa misma variable y ejecutar `node tests/Browser/event-preparation-fast.test.mjs`. El recorrido modifica solo la base sintética. No desplegar este router.

## Límites

No se estima ni inventa una existencia porque el operador diga que el producto está: el responsable autorizado registra el conteo. Los productos restringidos, requerimientos sin referencia elegida, faltantes reales y conflictos se mantienen pendientes con explicación. Una revisión manual anterior que incluya otras líneas pendientes debe completarse con sus confirmaciones reales; el flujo rápido no borra ni divide su historial.

No se desplegó en producción ni se modificó el caso real 544/618. Los cambios previos del repositorio permanecen conservados.
