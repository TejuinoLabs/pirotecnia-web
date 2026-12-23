# Plan maestro de implementación | Pirotecnia San Rafael

> **Instrucciones permanentes para Codex.** Este archivo es la fuente de verdad del backlog, los criterios de aceptación, las dependencias, la documentación y el estado de avance. Debe mantenerse en la raíz del repositorio o en la ubicación canónica definida por el equipo.
>
> Prioridad absoluta de desarrollo: **hacer que el Punto de Venta (POS) funcione en una venta real, incluso cuando el catálogo, los precios o el inventario estén incompletos.** La venta tiene prioridad sobre las validaciones administrativas de datos; nunca sobre los controles legales, de seguridad, autorización o integridad financiera.

- Proyecto: Pirotecnia San Rafael.
- Alcance: panel web Laravel y aplicación móvil Flutter, según corresponda a cada tarea.
- Fecha de elaboración inicial: 2026-12-06.
- Versión: **2.0 — levantamiento de requerimientos, primera ronda confirmada (2026-12-06).**
- Esta revisión reemplaza la versión inicial del plan. No certifica cambios en el código. Las decisiones pendientes se registran en la sección 18; no deben convertirse en reglas definitivas sin aprobación.
- Estado inicial: **POR AUDITAR**. No se había inspeccionado el código al crear el plan. Estado actual: AUD-01 a AUD-05 COMPLETADOS; implementación de módulos PARCIAL; ver `docs/implementacion/00-auditoria.md` y el historial.
- Modo de trabajo: mejoras incrementales, verticales, comprobables y documentadas.

## Ampliación autorizada 2026-12-20 — consignación híbrida

Rige el [documento completo del propietario](consignaciones/REQUERIMIENTOS_MODELO_HIBRIDO.md), con [implementación](consignaciones/README.md), [API](consignaciones/API.md) y [bitácora por subfases](consignaciones/avance.md). No modalidades por línea: POS existente para entrega/resurtido/abono/devolución y sección comercial para supervisión/cortes. Mantener reparto por importes compatible e historia previa. Esta ampliación incorpora ahora caja/conciliación y reportes de mercancía del convenio nuevo, sin construir un POS del distribuidor ni reinterpretar contratos históricos.

Subfases H0 diagnóstico; H1 dominio; H2 POS; H3 administración; H4 cortes/liquidación; H5 integración inventario/caja; H6 API/Flutter; H7 aceptación y auditoría. Estado global: EN_VALIDACION local, no publicación. Los detalles probados y límites físicos/MySQL se registran en la bitácora.

## Reglas de negocio confirmadas (fuente: respuestas del propietario)

Estas reglas prevalecen sobre propuestas de diseño de la versión inicial. No confundir aprobación del requisito con implementación verificada.

| ID | Regla confirmada |
| --- | --- |
| RN-001 | Los tipos de cliente reales se obtienen de `client_types` en la base de datos, conservando sus IDs e historial. Público general, Medios mayoristas, Mayoristas, Distribuidores y Clientes especiales eran ejemplos, no un catálogo obligatorio. Aclaración del propietario: 2026-12-06. La consulta local actual contiene 1 Mayorista, 2 Mayorista Crédito, 3 Medio Mayorista, 4 Público y 5 Organizador; consultar siempre los registros vigentes, no fijarlos en código. |
| RN-002 | No es obligatorio registrar un cliente para una venta ordinaria; respetar los requisitos de identificación obligatorios aplicables. Las condiciones específicas de crédito y consignación están pendientes. |
| RN-003 | Cada cliente pertenece a un único tipo de cliente. |
| RN-004 | Un producto admite múltiples presentaciones con equivalencias de cantidad. |
| RN-005 | Cada combinación presentación/tipo de cliente tiene su propio precio. |
| RN-006 | Precios generales de la empresa, iguales en todos los puestos; no crear listas de precios por puesto. |
| RN-007 | Cobrar conforme a la presentación elegida: comprar 100 piezas individuales se cobra como 100 piezas individuales aunque equivalgan a un paquete de 100. No convertir automáticamente a un precio por paquete. |
| RN-008 | Precio faltante: permitir captura para la venta actual o guardado permanente de la combinación, según permisos diferenciados. |
| RN-009 | El vendedor puede cambiar un precio existente solamente para la venta; no puede alterar el precio del catálogo mediante esta acción. |
| RN-010 | Los clientes especiales suelen negociar el precio al momento de la venta. |
| RN-011 | Descuentos y bonificaciones generales de la venta, autorizados solo por administrador, acumulables hasta 100%, con reparto proporcional exacto. Sustituye el alcance anterior por producto. |
| RN-012 | La modalidad es general de la venta. En una operación mixta se indican importes netos de contado, crédito y consignación; no se divide la cantidad de cada producto. |
| RN-013 | POS ordinario: efectivo y transferencia; no cambiar sus medios por suposición. La ampliación híbrida del 20-12-2026 contempla registro separado de efectivo, transferencia, tarjeta y otros medios; no implementa cobro externo ni pasarela. Crédito/consignación no son fondos recibidos. |
| RN-014 | Se aceptan pagos parciales. |
| RN-015 | Aclaración del propietario 2026-12-06: los abonos se registran a la cuenta de temporada del responsable, no a una venta individual. Conservar cuenta, temporada, responsable, importe, fecha, método y operador; no aplicar automáticamente a cuentas/temporadas ajenas. Reemplaza la regla anterior de aplicación obligatoria por venta. |
| RN-016 | La reventa de los distribuidores queda fuera del alcance. No construir su POS, gestionar su precio de reventa ni calcular su utilidad. El control de entregas, abonos, devoluciones y saldos propios de la empresa permanece en alcance. |
| RN-017 | Apertura y corte de caja fuera del primer MVP. |
| RN-018 | En una fase futura de caja existirá una caja por cada puesto de venta. |
| RN-019 | Crédito sin límite comercial de importe por el momento (propietario, 2026-12-06); conservar controles de identidad, autorización e integridad técnica. |
| RN-021 | Modelo híbrido autorizado 20-12-2026: cuenta por cliente o puesto y temporada; saldo = entregado − devuelto − abonado validado + reembolsado. Puesto admite crédito a favor confirmado; persona rechaza sobrepago ordinario. Devoluciones con precio histórico y recepción física; reembolso explícito; cierre con mercancía conciliada, cero saldo y sin pendientes. No convertir historia por importe ni modalidades por línea. |
| RN-020 | No exigir comprobantes/evidencia adjunta para registrar abonos por el momento. La conciliación de temporada considera mercancía entregada, devuelta y dinero abonado para mostrar saldo o dinero a favor (propietario, 2026-12-06). |

### Delimitación del MVP

| Dentro del MVP | Fuera del MVP o fuera del alcance |
| --- | --- |
| POS web/móvil, iPad, accesibilidad, búsqueda, catálogo, precios, movimientos trazables, modalidades mixtas y pagos parciales. | Apertura, fondo inicial, corte y arqueo de caja: futuro (una caja por puesto). |
| Descuentos/bonificaciones autorizados; núcleo de consignación y crédito de Pirotecnia San Rafael. | POS y ventas propias de los distribuidores, precios de reventa, utilidad de reventa: fuera del alcance. |
| Comprobantes y tickets previstos en el plan, sujetos a confirmación del conjunto documental del MVP. | No incorporar nuevos métodos de pago, CFDI, offline transaccional ni reglas de crédito no confirmadas por suposición. |

Las tareas administrativas de M02/M03/M05/M06 que sean necesarias para operar M01 tienen prioridad P0. Los módulos M07–M11 conservan su prioridad posterior. Las decisiones pendientes no deben impedir las tareas independientes ya definidas.

## 0. Mandato de ejecución

Codex: actúa como ingeniero senior responsable de evolucionar un sistema que ya está en producción. No lo reconstruyas desde cero. Antes de modificar código, lee `AGENTS.md` y las instrucciones locales aplicables, revisa el estado de Git y comprende las decisiones arquitectónicas existentes. Usa el stack, componentes, patrones, convenciones, servicios y pruebas ya presentes siempre que sean adecuados. Evita parches, duplicación de lógica y sobreingeniería.

El problema de negocio que motivó este plan es concreto: durante una venta real, el operador no encontró algunos productos y otros no estaban registrados. Terminó anotando la venta en papel. El sistema debe resolver ese problema antes de dedicar tiempo a funcionalidades secundarias.

### 0.1. Auditoría inicial obligatoria

- [x] AUD-01. Identificar repositorios disponibles, versiones, arquitectura, convenciones, rutas, aplicaciones y puntos de entrada del POS. No asumir que ambos repositorios se encuentran en el mismo directorio.
- [x] AUD-02. **COMPLETADO** — esquema local, 111 tablas de dominio, relaciones/FK y muestras anonimizadas; datos ausentes identificados. Ver `docs/implementacion/AUD-02-dominio-y-datos.md`. Identificar modelos, tablas, migraciones, relaciones y datos reales representativos (anonimizados cuando corresponda): productos, presentaciones, tipos de cliente, precios, familias, alias, inventario, ventas, cobros, clientes, consignaciones, eventos, usuarios y roles. Verificar especialmente los tipos de cliente que ya existen en la base de datos; no crear catálogos paralelos.
- [x] AUD-03. **COMPLETADO** — once módulos clasificados contra código, rutas, permisos, clientes y pruebas; defectos locales y funciones ausentes registrados. Ver `docs/implementacion/AUD-03-funcionalidades.md`. Identificar funcionalidades completas, parciales, defectuosas y ausentes; buscar pruebas, API, pantallas, permisos y documentación existentes. Una pantalla por sí sola no acredita funcionalidad completa.
- [x] AUD-04. Revisar la importación CSV anterior que generó productos repetidos por presentación. Identificar las relaciones históricas que podrían verse afectadas y diseñar una corrección reversible.
- [x] AUD-05. Documentar hallazgos, pruebas de línea base, riesgos, deudas y dependencias en `docs/implementacion/00-auditoria.md`. Actualizar las tablas de estado de este archivo con evidencia.

No dediques toda la implementación a la auditoría. Una vez comprendida la estructura necesaria, ejecuta el primer incremento funcional del POS. Si hay datos, credenciales, dispositivos o repositorios que no están disponibles, identifica el bloqueo real y sigue con las tareas independientes. No simules pruebas de integración ni marques como hecho algo que no pudiste verificar.

### 0.2. Reglas de trabajo por tarea

1. Selecciona la primera tarea de mayor prioridad que no esté bloqueada y revisa sus dependencias.
2. Reproduce el comportamiento existente o registra el escenario faltante; identifica el cambio mínimo completo.
3. Actualiza el estado de la tarea a `EN_CURSO` en este archivo. Conserva el historial de trabajo existente.
4. Implementa persistencia, dominio, API, permisos, UI y pruebas según aplique. No dejes endpoints ficticios, pantallas desconectadas, TODO críticos ni datos de prueba en producción.
5. Ejecuta pruebas automatizadas y verificaciones manuales reproducibles; agrega regresiones para el problema corregido. Usa datos de prueba, nunca una venta real involuntaria.
6. Genera o actualiza la documentación de la tarea y su módulo, incluyendo **diagramas de flujo, de clases y de casos de uso**.
7. Actualiza este archivo: estado real, checklist, archivos de documentación, pruebas, decisiones y bloqueos. Si quedan criterios sin comprobar, usa `PARCIAL` o `EN_VALIDACION`, no `COMPLETADO`.
8. Continúa con la siguiente tarea dentro del alcance de la ejecución. No inicies un rediseño global ni cambios no relacionados sin justificarlo.
9. Consulta RN-001 a RN-020 y la matriz de decisiones pendientes (sección 18). No tomes por tu cuenta una decisión comercial, contable o regulatoria pendiente. Marca únicamente el incremento afectado como `BLOQUEADO` si no existe una solución compatible con la regla vigente verificada; continúa con las tareas independientes. Registra propuesta, impacto, evidencia y pregunta concreta.

No borres ni reviertas cambios del usuario. No ejecutes migraciones destructivas sobre producción, no despliegues, no borres productos duplicados ni corrijas saldos reales masivamente sin un plan de respaldo, simulación, verificación y autorización explícita. No agregues dependencias, servicios externos o costos innecesarios. No expongas secretos, datos personales ni información operativa sensible.

## 1. Backlog maestro y control de avance

### 1.1. Convención de estados

| Estado | Significado |
| --- | --- |
| `POR_AUDITAR` | No se ha comprobado el estado actual en el código. |
| `PENDIENTE` | Se ha confirmado que falta la tarea. |
| `EN_CURSO` | Implementación iniciada. |
| `PARCIAL` | Existe una parte funcional, pero faltan criterios. |
| `EN_VALIDACION` | Cambio implementado; faltan pruebas o verificación de extremo a extremo. |
| `BLOQUEADO` | Existe una dependencia concreta que impide avanzar; documentar causa y siguiente acción. |
| `COMPLETADO` | Todos los criterios aplicables están implementados, verificados y documentados. |
| `DIFERIDO` | Requisito aprobado para una fase posterior, no exigible para el MVP. |
| `FUERA_DE_ALCANCE` | Función excluida explícitamente por el propietario; no implementar. |

Marcar `[x]` solamente cuando una tarea esté `COMPLETADO`. Una tarea previamente implementada también exige verificación y documentación. El estado de un módulo se deriva de sus tareas: no se marca completado mientras quede alguna obligatoria de su alcance vigente sin terminar. Las tareas DIFERIDO y FUERA_DE_ALCANCE no bloquean la finalización del MVP; no se marcan como realizadas. Si se descarta o modifica un requisito, registrar el motivo y la aprobación; no eliminarlo silenciosamente.

### 1.2. Estado general de los 11 módulos

Los identificadores M01-M11 son estables. El orden de la tabla es de prioridad de desarrollo, no implica que todos los módulos deban terminarse secuencialmente.

| ID | Módulo | Prioridad | Estado | Documentación |
| --- | --- | --- | --- | --- |
| M01 | Punto de venta (POS) | P0 | PARCIAL | `docs/implementacion/M01-pos/README.md` |
| M02 | Catálogo, presentaciones, precios, familias y alias | P0 | PARCIAL | `docs/implementacion/M02-catalogo/README.md` |
| M03 | Inventario | P0 | PARCIAL | `docs/implementacion/M03-inventario/README.md` |
| M04 | Accesibilidad | P0 | PARCIAL | `docs/implementacion/M04-accesibilidad/README.md` |
| M05 | Distribuidores, revendedores y puestos | P1 | PARCIAL | `docs/implementacion/M05-comercial/README.md` |
| M06 | Roles y permisos | P0 transversal / P1 completo | PARCIAL | `docs/implementacion/M06-permisos/README.md` |
| M07 | Etiquetas QR y códigos de barras | P2 | PARCIAL | `docs/implementacion/M07-etiquetas/README.md` |
| M08 | Entregas, recepción y checklists de eventos | P2 | PARCIAL | `docs/implementacion/M08-entregas/README.md` |
| M09 | Herramientas y equipos con NFC | P2 | PARCIAL | `docs/implementacion/M09-herramientas/README.md` |
| M10 | IA para inventarios | P2 | PARCIAL | `docs/implementacion/M10-ia-inventario/README.md` |
| M11 | IA para eventos y cotizaciones | P3 | PENDIENTE | `docs/implementacion/M11-ia-eventos/README.md` |

**Auditoría de los once módulos cerrada (2026-12-06):** evidencia actual, capacidades y brechas en `docs/implementacion/AUD-03-funcionalidades.md`; esquema/muestras en `docs/implementacion/AUD-02-dominio-y-datos.md`. Las carpetas objetivo aún inexistentes no acreditan documentación implementada; para esos módulos rige este inventario y la documentación previa enlazada allí. Ningún módulo íntegro se marca completado por cerrar la auditoría.

P0 = indispensable para operar el POS; P1 = operación comercial inmediata; P2 = control, trazabilidad y productividad; P3 = evolución comercial. Las rutas de documentación son las rutas objetivo; no afirman que los archivos existan todavía.

### 1.3. Secuencia de entrega

| Fase | Incremento funcional | Condición de salida |
| --- | --- | --- |
| 0 | Auditoría breve | Se conoce el estado del POS, catálogo, precios, inventario y ventas; se tienen pruebas base. |
| 1A | POS vendible: búsqueda, carrito, alta rápida, precio contextual, venta pagada y stock incompleto. | Se registra una venta pagada de principio a fin sin recurrir al papel por datos administrativos faltantes. |
| 1B | POS completo: crédito, consignación y operaciones mixtas, conciliación, cliente y cobros. | Las tres modalidades producen obligaciones y movimientos coherentes, sin doble contabilización. |
| 1C | POS listo para operación: accesibilidad, iPad, impresión, pruebas de regresión y usuarios. | Las pruebas funcionales y de usabilidad se verifican en los canales disponibles. |
| 2 | Administración de catálogo, precios masivos, importación y corrección de duplicados; inventario y consignación completos; permisos. | El operador puede resolver los pendientes generados por el POS y la administración puede conciliar saldos. |
| 3 | Etiquetas, entregas, recepciones, herramientas. | Trazabilidad y controles operativos comprobados. |
| 4 | IA para captura y cotización. | Sugerencias revisables y confirmación humana; no hay movimientos automáticos ni recomendaciones técnicas peligrosas. |

La apertura y el corte de caja no son dependencias de ninguna fase del MVP; la trazabilidad de pagos y de efectivo sigue siendo obligatoria. No esperar a terminar el catálogo administrativo completo, importar todos los precios o sanear todo el inventario para entregar la fase 1A. Implementar primero las capacidades mínimas transversales de M02, M03, M04 y M06 que el POS necesita. La impresión no debe impedir registrar la venta. Priorizar web o el canal operativo existente para el primer incremento y compartir contratos de API con Flutter; la fase de POS no se considera terminada en ambos canales hasta verificarlos.

```mermaid
flowchart TD
    A[Auditoria del sistema existente] --> B[POS: venta funcional]
    A --> C[Catalogo y precios minimos]
    A --> D[Inventario y permisos minimos]
    C --> B
    D --> B
    B --> E[Credito, consignacion y cobros mixtos]
    B --> F[Accesibilidad y experiencia iPad]
    E --> G[Conciliacion y administracion]
    F --> G
    G --> H[Etiquetas, entregas y herramientas]
    H --> I[IA con revision humana]
```

## 2. M01 - Punto de venta (P0)

**Objetivo principal:** un vendedor autorizado debe poder atender una venta real de manera rápida desde el navegador, la app Flutter o una iPad fija en el puesto de venta. No debería necesitar salir del POS, esperar a que un administrador complete el catálogo ni anotar productos en papel por falta de datos administrativos.

### 2.1. Principio de continuidad de la venta

Distinguir tres tipos de validaciones:

| Situación | Comportamiento requerido |
| --- | --- |
| Producto físicamente disponible pero no registrado | Alta rápida dentro del POS, comprobación de identidad y datos mínimos, agregar al carrito. |
| Producto existente sin la presentación solicitada | Crear la presentación dentro del POS y regresar al carrito. |
| Falta el precio para la combinación presentación/tipo de cliente | Solicitar un precio explícito en contexto, conservar el carrito y permitir continuar. |
| Inventario no registrado, desactualizado, cero o insuficiente | Advertir de la discrepancia; permitir al operador autorizado confirmar la existencia física, registrar la salida y dejar una conciliación pendiente. No inventar entradas ni existencias. |
| Stock reservado para un evento | Informar la reserva y el posible faltante; permitir solo el flujo autorizado de reasignación/conciliación, sin eliminar reservas silenciosamente. |
| No existe producto físico disponible | No confirmar una entrega inexistente. Si el negocio requiere pedidos pendientes, tratarlo como flujo separado, no como venta entregada. |
| Identidad comercial ambigua o datos obligatorios de seguridad/legalidad faltantes | Solicitar resolución autorizada. No asumir que un producto no identificado está autorizado. |
| Operación no autorizada, prohibida, insegura o no cumple requisitos legales aplicables | Bloquear la operación afectada y explicar el motivo. No crear opciones para omitir esos controles. |
| Impresora desconectada | Conservar la venta registrada; permitir reimpresión. |

No introducir restricciones nuevas de datos administrativos que impidan vender. Las restricciones legales, de seguridad, identificación, autorización y consistencia financiera no son excepcionables por la regla de continuidad. Los requisitos aplicables y los permisos del establecimiento deben verificarse con el responsable autorizado; este documento no pretende definir por sí solo la normativa vigente.

### 2.2. Flujo de pantalla y experiencia de usuario

- Buscador accesible desde el primer momento, enfocado cuando proceda. Permitir buscar por nombre, alias, familia, código de barras o QR cuando esté disponible.
- Resultados con nombre, imagen si existe, familias relevantes, presentaciones y precio contextual o indicación de precio pendiente. Evitar duplicar el mismo producto por pertenecer a varias familias.
- Selección explícita de presentación, cantidad y modalidad de venta. Si solo existe una opción válida, agilizar el flujo sin ocultar lo seleccionado.
- Si no hay coincidencias, ofrecer inmediatamente `Agregar producto` en el mismo contexto, prellenando el texto de la búsqueda. Si hay coincidencias parecidas, mostrar posibles duplicados y permitir elegir el existente o continuar con el alta confirmada.
- Mantener carrito, cliente, tipo de cliente, cantidades, modalidades y cambios de precio al cerrar modales, navegar dentro del POS, cambiar orientación o recuperarse de un error recuperable. No perder una venta iniciada.
- Permitir modificar cantidades, eliminar partidas, editar el precio con permiso y cambiar el tipo de cliente. Los cambios deben ser visibles antes de finalizar.
- Diseño adaptativo: en horizontal, priorizar catálogo y carrito simultáneos; en vertical, catálogo y carrito accesible con resumen fijo. No obligar a utilizar una orientación.
- Mostrar total, modalidad, dinero recibido y cambio de forma inequívoca. Evitar modales encadenados innecesarios y mensajes técnicos al vendedor.
- La UI web y móvil comparten las mismas reglas de dominio a través de los contratos existentes. Las reglas de seguridad y consistencia se verifican también en servidor.

### 2.3. Alta rápida de producto y presentación

Cuando no exista el producto en sistema pero sí en físico:

1. Desde el buscador o carrito, abrir un formulario compacto con el nombre buscado y coincidencias potenciales.
2. Capturar el nombre, la presentación, la cantidad y el precio que se usará. Solicitar únicamente otros datos que sean indispensables para identificar, autorizar y registrar correctamente la operación.
3. Si el producto existe, reutilizar su identidad; crear solo la presentación faltante si corresponde. No duplicar productos para representar distintas presentaciones.
4. Registrar la combinación de precio y el modo de aplicación (solo esta venta o guardar como precio configurado, cuando el usuario tenga permiso).
5. Confirmar existencia física cuando falte el registro de stock; conservar evidencia de la confirmación en el flujo correspondiente.
6. Guardar con identificadores persistentes y agregar al carrito sin abandonar el POS. Marcar los datos administrativos pendientes para que puedan completarse después.

Los productos creados rápidamente deben aparecer en el catálogo, en las búsquedas y en una bandeja de revisión cuando sus datos no esenciales estén incompletos. Cancelar un carrito no debe crear movimientos de inventario ni cobros. Si se guardó un alta de catálogo antes de cancelar, conservarla o gestionarla según el flujo existente; no eliminarla si otras operaciones ya la referencian.

### 2.4. Precios por producto, presentación y tipo de cliente

El negocio ya tiene distintos tipos de cliente guardados en la base de datos. Reutilizar sus identificadores y relaciones. **El precio depende de la combinación (presentación, tipo de cliente), no solamente del producto.** Un producto tiene varias presentaciones y cada presentación puede tener diferentes precios para distintos tipos de cliente.

Modelo conceptual (los nombres concretos se adaptan al esquema existente):

- `Product` tiene muchas `ProductPresentation`.
- `CustomerType` clasifica a los clientes. Cada cliente registrado tiene un único tipo. Reutilizar los tipos vigentes de la base de datos, sin fijar nombres ni cantidad (RN-001). El POS admite venta ordinaria sin cliente registrado, conservando el tipo de precio aplicable a la operación; la selección predeterminada para venta anónima y la autorización para cambiar temporalmente de tipo deben validarse con el propietario. No crear clientes ficticios ni asignar deuda a un cliente genérico.
- `PresentationPrice` relaciona una presentación con un tipo de cliente y su importe. Debe existir como máximo un precio activo por combinación a nivel empresa; no depende del puesto de venta. No crear una columna por tipo de cliente. Utilizar la identidad de los registros existentes y validar inconsistencias entre puestos antes de migrar datos.
- `SaleLine` conserva la presentación, cantidad, precio unitario aplicado, tipo de cliente aplicable, modalidad y referencias necesarias. La venta conserva una instantánea histórica; cambios posteriores de catálogo no alteran ventas anteriores.

Ejemplo ficticio de matriz de precios en MXN (A/B/C representan tipos existentes; no son tipos nuevos ni precios reales):

| Presentación | Tipo A | Tipo B | Tipo C |
| --- | ---: | ---: | ---: |
| Unidad | $20.00 | $18.00 | Sin configurar |
| Paquete | $180.00 | Sin configurar | $150.00 |
| Caja | Sin configurar | $800.00 | $700.00 |

**Resolución de precio:**

1. Buscar precio válido de la presentación seleccionada para el tipo de cliente actual, común a todos los puestos. No seleccionar una presentación diferente por volumen ni sustituir automáticamente el precio por el de un paquete equivalente.
2. Si falta, mostrar `Precio pendiente` y abrir captura rápida antes de confirmar el importe de la partida. El operador puede continuar con una captura manual autorizada. No sustituir silenciosamente por el precio de otro tipo de cliente, de otra presentación ni por cero.
3. Si falta el precio, permitir elegir entre uso exclusivo de esta operación y guardar como precio permanente de esa combinación, con permisos distintos. Guardar un precio faltante requiere autorización explícita. Esta opción no autoriza al vendedor a modificar precios ya configurados.
4. El vendedor puede modificar un precio existente solo para la venta actual. Guardar el precio de referencia, el aplicado, el origen (configurado/manual), operador y auditoría. Nunca modificar la matriz de precios a través de esta acción, ni siquiera para clientes especiales. La administración permanente de precios es una acción separada y autorizada. Los clientes especiales suelen negociar el importe en el momento; conservar la instantánea histórica.
5. Si el usuario cambia de cliente en el carrito, recalcular o marcar las partidas afectadas; no heredar excepciones manuales sin revisión. Cambiar temporalmente el tipo de un cliente registrado es una decisión pendiente (DP-03); no habilitarlo por defecto ni modificar su tipo persistente desde una venta.

Distinguir `null`/ausente de un cero explícitamente autorizado. Validar moneda, precisión, importes no negativos y descuentos conforme a las reglas existentes. Usar enteros en unidad monetaria menor o decimal exacto; nunca `float` para los cálculos financieros. Las presentaciones tienen equivalencias de cantidad; reutilizar los factores explícitamente definidos y válidos. La equivalencia física no implica equivalencia de precio: vender 100 piezas individuales con precio unitario P produce un importe de 100 × P antes de descuentos, aunque exista una presentación paquete de 100 con otro precio. Solo aplicar el precio de paquete cuando esa sea la presentación elegida. La unidad de control de stock y el tratamiento de empaques abiertos están pendientes (DP-26); no asumir una conversión automática ni inventar factores.

#### 2.4.1. Descuentos y bonificaciones (RN-011)

La captura de descuentos y bonificaciones es general de la venta, exclusivamente autorizada por administrador. Se permiten porcentajes e importes acumulables en orden, hasta el 100% del importe restante, sin totales negativos. Se conserva importe bruto, descuento, neto y autorizador. El ajuste temporal de precio sigue siendo independiente y no cambia el catálogo.

El reparto interno proporcional entre instantáneas conserva centavos; no es una selección de descuentos por producto. En modalidad mixta el operador captura los importes netos generales, cuya suma debe coincidir con el total después de descuentos. Esta aclaración del propietario sustituye la propuesta anterior por partida. Implementación y pruebas: [cierre general POS](implementacion/M01-pos/tareas/POS-08-cierre-general.md).

### 2.5. Búsqueda tolerante y familias múltiples

Un producto puede pertenecer a **varias familias** y tener **varios alias**. No limitarlo a una relación de familia única ni a un solo nombre alternativo.

- Buscar por nombre canónico, alias, nombre de familia, códigos e identificadores comerciales existentes.
- Normalizar mayúsculas, minúsculas, acentos, espacios y variaciones razonables de escritura. Conservar las etiquetas originales para su visualización.
- Cuando el vendedor escriba el nombre de una familia, devolver todos los productos autorizados pertenecientes a esa familia, no solo los que contienen literalmente esa palabra en el nombre. Por ejemplo, una búsqueda de `cañones` debe devolver todos los miembros de la familia correspondiente aunque sus nombres comerciales sean diferentes. No usar este ejemplo para generar un catálogo de productos.
- Cuando se busque un alias, mostrar el producto canónico. Si un alias corresponde a varios productos, presentar las coincidencias y permitir elegir; no agregar uno arbitrariamente.
- Considerar variantes singular/plural mediante alias de familia o una estrategia de normalización comprobada. Si el esquema lo requiere, permitir alias de familia independientes de los alias de producto.
- Ordenar coincidencias de forma determinista: código exacto, nombre o alias exacto, prefijo/texto relevante y familia, según la búsqueda. Mostrar el motivo de coincidencia cuando sea útil.
- No excluir productos solo porque les falte precio, imagen o stock. Mostrar su estado administrativo y los flujos rápidos aplicables.
- Deduplicar resultados por identificador de producto; paginar e indexar según volumen real. Evitar N+1 y búsquedas lentas. La búsqueda no debe depender de IA.

### 2.6. Modalidad general y reparto por importes

Toda la venta tiene una modalidad: contado, crédito, consignación o dividida por importes. En la última se capturan cuánto queda de contado, crédito y consignación; la suma debe coincidir exactamente con el total neto. No hay selectores por producto ni división de cantidades entre modalidades. Se entrega la mercancía una sola vez.

El contado representa cobro real. El crédito genera obligación de la cuenta identificada, sin límite comercial. La consignación conserva valor por conciliar sin convertir toda entrega en deuda ordinaria al inicio. Crédito, consignación y operación mixta requieren cuenta autorizada, responsable activo y temporada. Se reutilizan los permisos comerciales existentes de entrega, precios y finanzas. El cobro contado de una operación mixta se registra a esa misma cuenta de temporada, sin crear otra salida física.

La temporada es el año calendario: Temporada 2026, Temporada 2025. La temporada actual inicia automáticamente cada año; hay una por cuenta y año, de enero a diciembre. En el POS siempre se usa el año actual sin selector de temporada; solo se elige responsable si hay varias cuentas autorizadas. Una tarea diaria en medianoche del huso de negocio y la comprobación al acceder cubren el cambio de año y servidores apagados. No se reabren temporadas cerradas ni se inventan obligaciones. Las temporadas históricas sin año explícito se conservan sin reclasificación inferida; un solapamiento exige revisión antes de duplicar la temporada. Al cierre autorizado se concilia entregado menos devuelto menos abonado, mostrando saldo pendiente o dinero a favor, sin exigir un POS de reventa.

### 2.7. Cobro, dinero recibido, cambio y abonos

Medios aceptados en el MVP: **efectivo y transferencia**. Contado, crédito y consignación son modalidades de operación. No sumar crédito o consignación como cobros recibidos. No agregar tarjetas. Se permite combinar efectivo y transferencia en el mismo cobro. Registrar la transferencia es suficiente; el comprobante es opcional (DP-35/36 resueltas).

**Pagos parciales y aplicación de abonos (RN-014 y RN-015):** permitir cobros parciales y conservar la trazabilidad de venta, responsable y cuenta de temporada. Cada pago/abono se vincula a la cuenta de temporada del responsable y se registra con fecha, importe, medio y operador; no se exige evidencia adjunta. No aplicar automáticamente a otra cuenta o temporada. Aclaración RN-015/019/020 del propietario del 2026-12-06 reemplaza la vinculación obligatoria a una venta individual. Si una operación combina modalidades, preservar por separado los valores y las obligaciones; los abonos se registran a la cuenta de temporada, sin repartirse automáticamente entre partidas de crédito/consignación ni ventas (RN-015). La liquidación de temporada considera entregas, devoluciones y abonos (RN-020); deben implementarse su cuenta/saldo e historial sin anticipar ingresos ficticios. No considerar toda entrega consignada como deuda ordinaria por defecto. No marcar liquidada una venta cuando aún tenga una obligación exigible; registrar únicamente cobros reales. No crear una venta nueva para representar un abono a la cuenta de temporada; la pantalla de recepción de abonos desde POS es decisión DP-32.

El POS debe mostrar los siguientes importes separados:

- Total comercial de las partidas.
- Subtotal pagado al momento.
- Subtotal a crédito.
- Valor de mercancía consignada.
- Importe a cobrar ahora, incluyendo abonos explícitamente seleccionados si corresponden.
- Importe pagado mediante transferencia, si procede conforme a las reglas confirmadas.
- Efectivo recibido.
- Cambio a devolver y saldo pendiente por cobrar.

Para efectivo: `importe_en_efectivo = total_exigible_ahora - otros_medios_aplicados`; `cambio = max(0, efectivo_recibido - importe_en_efectivo)` y `faltante = max(0, importe_en_efectivo - efectivo_recibido)`. Los importes deben ser válidos y los medios no efectivos no se tratan como efectivo entregado. El dinero recibido no es igual al ingreso si se devuelve cambio. Si existe faltante, permitir el pago parcial confirmado como tal y representar su obligación pendiente según la modalidad autorizada y las condiciones aplicables. Nunca marcar totalmente pagada una venta con saldo exigible ni crear deuda accidental.

Ejemplos ficticios en MXN, sin impuestos o descuentos adicionales para simplificar las pruebas:

| Caso | Cobro ahora | Efectivo recibido | Cambio | Resultado |
| --- | ---: | ---: | ---: | --- |
| Venta pagada | $375 | $500 | $125 | Pagada; cobro aplicado $375. |
| Venta con pago parcial en efectivo | $375 | $300 | $0 | Saldo $75; no finalizar como totalmente pagada; registrar parcial conforme a política autorizada. |
| $200 pagados, $300 a crédito, $400 consignados | $200 | $500 | $300 | Cobro $200; cuenta por cobrar $300; consignación $400. |
| Crédito de $300 con abono de $100 | $100 | $200 | $100 | Abono $100; saldo de crédito $200. |
| Consignación sin abono ni liquidación exigible | $0 | $0 | $0 | Entrega consignada registrada; no inventar ingreso. |

No confundir el total comercial con el importe que debe cobrarse en efectivo. Permitir captura numérica rápida, importe exacto y sugerencias de denominaciones si la UI actual lo soporta. Deshabilitar finalizar mientras falten datos financieros esenciales. Recalcular totales y validar la operación en servidor; no confiar en valores enviados por el cliente. El efectivo ingresado, cambio y pagos aplicados deben quedar guardados para revisión de caja y comprobantes. Los impuestos siguen la configuración real existente; aplicar las reglas confirmadas de descuentos de 2.4.1 y dejar pendientes las políticas no aprobadas. No introducir tasas, obligaciones fiscales ni nuevos métodos de pago por suposición. La apertura/corte de caja no es condición del MVP: registrar pagos y cambios sin exigir una sesión de caja abierta. Una futura caja por puesto podrá reutilizar los registros, sin inventar fondos iniciales ni cortes.

### 2.8. Stock incompleto sin interrumpir la venta

El inventario administrativo puede no reflejar la existencia física. La falta de datos por sí sola no bloquea el POS, pero la salida tiene que ser trazable.

- Distinguir existencia desconocida, cero, insuficiente, disponible y reservada. No convertir `null` en cero sin analizar el esquema.
- Mostrar advertencia y solicitar confirmación explícita del operador autorizado de que cuenta con el producto físico y que puede realizar la operación. Registrar cantidad, presentación, ubicación, referencia de venta y responsable.
- Registrar una sola salida al finalizar. Si el modelo permite saldo negativo y se autoriza esta política, conservar la diferencia como discrepancia visible. Si no, implementar un movimiento pendiente de conciliación o equivalente contable que conserve la salida real sin inventar stock. Auditar el modelo y documentar las opciones; el tratamiento definitivo de saldo negativo frente a discrepancia separada requiere confirmación DP-28. No consolidar ni migrar saldos con una política no aprobada.
- Crear un pendiente de conciliación para inventario. La regularización posterior debe tener motivo, responsable, fecha y evidencia; no duplicar la salida cuando se concilie.
- En consignación, representar transferencia de custodia según el modelo (no tratar toda mercancía entregada como venta pagada). Respetar la ubicación y titularidad definidas.
- Si hay reservas para eventos, mostrar conflicto y registrar reasignación autorizada o faltante a resolver. No liberar reservas automáticamente.

No crear existencias ficticias, ajustar stock sin trazabilidad, ocultar saldos negativos ni omitir controles obligatorios de mercancía. No introducir flujos que faciliten entregas de productos no identificados o no autorizados.

### 2.9. Confirmación, persistencia y comprobante

El cierre de operación debe ser transaccional y resistente a reintentos. Usar una clave de idempotencia o mecanismo equivalente, restricciones de unicidad, transacciones y control de concurrencia adecuados a la base de datos existente. En una misma unidad de consistencia crear venta, partidas, pagos, obligaciones de crédito/consignación, movimientos de inventario o conciliaciones y auditoría. Si algo falla, no dejar una venta parcialmente registrada. Si una operación externa no puede formar parte de una transacción, documentar recuperación y reintento seguro.

La impresión ocurre después de la persistencia. Generar comprobante con folio, fecha, operador/punto de venta, partidas, presentaciones, cantidades, precios, subtotales por modalidad, pagos, efectivo recibido, cambio y saldos cuando corresponda. No mostrar información personal innecesaria. Reimpresión usa el mismo folio y la instantánea guardada, no crea otra venta.

Integrar la impresora térmica compatible con los canales disponibles. Verificar modelo, conectividad, capacidades del navegador, iPad y app antes de afirmar compatibilidad. Ofrecer impresión desde el sistema cuando no exista un puente directo compatible. Fallos de impresión no revierten una operación ya confirmada.

Anulaciones, devoluciones y correcciones posteriores se representan con movimientos compensatorios autorizados, respetando el historial financiero y de inventario. Definir los permisos, tiempos y política de devolución con el propietario (DP-39). El conjunto de documentos del MVP y sus medios de emisión quedan por confirmar (DP-40). No editar o borrar ventas confirmadas silenciosamente.

### 2.10. Tareas y criterios de aceptación del POS

| ID | Tarea verificable | Prioridad | Estado |
| --- | --- | --- | --- |
| POS-01 | Auditar y corregir el flujo completo del POS existente. | P0 | PARCIAL |
| POS-02 | Búsqueda rápida por nombre, familia múltiple, alias y código. | P0 | PARCIAL |
| POS-03 | Carrito persistente durante la atención; selección de presentación y cantidades. | P0 | EN_VALIDACION |
| POS-04 | Alta rápida de producto y presentación; detección de coincidencias. | P0 | PARCIAL |
| POS-04-WEB | Incremento de alta rápida web con catálogo existente; pruebas API y navegador emulado. Ver documento POS-04. | P0 | COMPLETADO |
| POS-05 | Selección de cliente/tipo y resolución de precio; captura faltante en contexto. | P0 | PARCIAL |
| POS-06 | Continuidad con stock incompleto y conciliación trazable. | P0 | EN_VALIDACION |
| POS-07 | Venta pagada, efectivo recibido, cambio y validaciones monetarias. | P0 | EN_VALIDACION |
| POS-08 | Crédito, abonos y cuenta de temporada del responsable. | P0 | EN_VALIDACION |
| POS-09 | Consignación y operación mixta general por importes, con M05; empaques abiertos y mercancía regulada conservan procedimiento específico. | P0 | PARCIAL |
| POS-10 | Finalización atómica, idempotencia, reintentos y auditoría. | P0 | EN_VALIDACION |
| POS-11 | Ticket térmico, reimpresión y manejo de fallos. | P1 | PARCIAL |
| POS-12 | Experiencia web, Flutter e iPad horizontal/vertical; accesibilidad con M04. | P0 | PARCIAL |
| POS-13 | Anulaciones/devoluciones y correcciones autorizadas. | P1 | PARCIAL |
| POS-14 | Pruebas controladas de cobro y validación de extremo a extremo, sin exigir apertura/corte de caja. | P0 | PARCIAL |
| POS-15 | Cliente opcional en contado, maestro con tipo real; corrección de contacto y reimpresión desde Ventas. | P0 | EN_VALIDACION |
| POS-16 | Precio temporal sobre precio existente; precio faltante temporal o permanente con permisos separados. | P0 | EN_VALIDACION |
| POS-17 | Equivalencias de presentaciones sin conversión automática de precio. | P0 | PARCIAL |
| POS-18 | Descuentos generales acumulables hasta 100%, administrador y reparto proporcional exacto. | P0 | EN_VALIDACION |
| POS-19 | Abonos recuperables a cuenta anual, sin aplicación por venta; cierre autorizado entregado menos devuelto menos abonado. | P0 | EN_VALIDACION |
| POS-20 | Efectivo y transferencia combinables, comprobante opcional y cambio exacto. | P0 | EN_VALIDACION |
| POS-21 | Apertura, movimientos y corte de caja por puesto. | Futuro | DIFERIDO |
| POS-22 | POS de reventa propio de distribuidores. | No aplica | FUERA_DE_ALCANCE |
| POS-23 | Redistribución web centrada en catálogo: encabezado/contexto compactos, filtros a demanda, carrito por orientación y tarjetas comerciales. | P0 | EN_VALIDACION |
| POS-24 | Medir espacio y tarjetas visibles; capturas antes/después y regresiones de densidad, teclado, rotación y conservación de venta con M04. | P0 | EN_VALIDACION |
| POS-25 | Tipo público existente predeterminado en nuevas ventas web/Flutter; conservar clientes y borradores recuperados. [Contrato y pruebas](implementacion/M02-catalogo/tareas/CAT-39-vincular-precios-publico.md). | P0 | EN_VALIDACION |
| POS-26 | Consignación con precios nulos, valoración posterior exclusiva de la entrega y estados/reportes parciales; abonos a temporada conservados. [Implementación](implementacion/M01-mejoras-pos-2026-12/IMPLEMENTACION.md). | P0 | EN_VALIDACION |
| POS-27 | Carrito por usuario/dispositivo, cabecera web/Flutter, clave activa única, recuperación explícita del legado y diagnóstico sin escritura. | P0 | EN_VALIDACION |
| POS-28 | Buscar clientes por nombre/contacto/identificador, autocompletar esquema real, evitar teléfonos duplicados y conservar negociaciones al cambiar tipo. | P0 | EN_VALIDACION |
| POS-29 | Precio manual autorizado, cero explícito separado de pendiente, auditoría y cambio de presentación/cantidad desde el carrito. | P0 | EN_VALIDACION |
| POS-30 | Modal de recuperación, suspensión de varias ventas, búsqueda, fechas, vendedor/dispositivo, restauración y descarte confirmado. | P0 | EN_VALIDACION |
| POS-31 | Catálogo público opt-in sobre productos reales y solicitudes revisadas, datos privados cifrados, responsable y conversión idempotente a borrador suspendido. | P1 | EN_VALIDACION |
| POS-32 | Avisos durables y bandeja web/móvil con contador y sonido configurable; actualización cada5 segundos sobre infraestructura existente, sin WebSocket instantáneo. | P1 | PARCIAL |
| POS-33 | Origen privado, radio/carretera revisada, rangos/cobertura/tarifa mínima y snapshot; autorización independiente de entrega y ajustes auditados. | P1 | EN_VALIDACION |
| POS-34 | Publicación provisional automática de productos vendibles del POS, solo precio público; catálogo con experiencia de tienda, sin wizard; icono de carrito, filtros por tipo y nombre popular sobre familias/alias reales, selección persistente y captura de envío separada. [Implementación y capturas](implementacion/M01-catalogo-tienda/README.md). | P1 | EN_VALIDACION |
| POS-35 | Bandeja dedicada de solicitudes desde avisos del POS; detalle por tareas, checklist, acciones contextuales, responsables por nombre, actividad, accesibilidad y diagnóstico UTF-8. [Implementación, diagramas y pruebas](implementacion/M01-solicitudes-ux/README.md). | P1 | IMPLEMENTADO / EN_VALIDACION humana |
| POS-36 | Solicitud vinculada a venta real al confirmar en POS; edición simple de productos, precio público, enlace privado del cliente y guardado de carritos optativo por administrador, apagado por defecto en POS web y catálogo. [Implementación, diagramas y pruebas](implementacion/M01-pedidos-venta-seguimiento/README.md). | P1 | IMPLEMENTADO / EN_VALIDACION humana |
| POS-37 | Edición administrativa de ventas: productos, cantidades, precios, cliente y nuevo total; revisiones cifradas, partidas históricas, inventario trazable e impresión PDF vigente/anterior desde Ventas y acceso POS. [Implementación y pruebas](implementacion/M01-edicion-ventas/README.md). | P1 | IMPLEMENTADO / EN_VALIDACION humana |



**Avance de implementación M01 (2026-12-06):** implementados en web/Flutter el cierre general por importes, descuentos administrativos acumulables, efectivo/transferencia, cliente registrado opcional en contado, corrección de contacto sin alterar comprobante financiero, reimpresión PDF, abonos recuperables y cierre anual de temporada. M02 incorpora matriz administrativa, faltantes, altas rápidas e importación de precios revisada. [Evidencia actual](implementacion/evidencia/M01-M02-validacion.json): 430 pruebas Laravel, 219 Flutter y 25 Node aprobadas. El análisis de las áreas Flutter modificadas pasa; el global conserva 34 avisos previos ajenos a este incremento. M01 y M02 siguen PARCIAL por validación física y alcances pendientes documentados. Aplicaciones históricas de esquema y migración anual local con respaldos verificados. La discrepancia de price_list_items.client_type_id quedó reparada; la verificación local del controlador POS con los cinco tipos reales pasa. Evidencia actual de automatización en implementacion/evidencia/M01-temporada-automatica.json. Sin nuevas operaciones de negocio ni despliegue.

No completar POS-14 sin validar los escenarios aplicables de la sección 13 y documentar los dispositivos y canales efectivamente probados. Los escenarios dependientes de decisiones pendientes deben marcarse BLOQUEADO o EN_VALIDACION según evidencia, nunca declararse aprobados por suposición.

### 2.11. Diagramas de referencia del POS

Estos diagramas expresan el flujo y las entidades objetivo, no una afirmación sobre las clases existentes. Codex debe sustituirlos o complementarlos en la documentación de M01 con los nombres y relaciones que realmente implemente.

#### Flujo principal

```mermaid
flowchart TD
    A[Iniciar venta; cliente opcional cuando corresponda y tipo de precio] --> B[Buscar producto]
    B --> C{Existe el producto?}
    C -- No --> D[Alta rapida e identificacion autorizada]
    C -- Si --> E[Seleccionar producto]
    D --> E
    E --> F{Existe la presentacion?}
    F -- No --> G[Crear presentacion]
    F -- Si --> H[Consultar precio contextual]
    G --> H
    H --> I{Existe precio valido?}
    I -- No --> J[Capturar precio autorizado]
    I -- Si --> K[Definir cantidad y modalidad]
    J --> K
    K --> L{Stock suficiente y registrado?}
    L -- No --> M[Advertir y confirmar existencia fisica]
    M --> N{Entrega y excepcion permitidas?}
    N -- No --> O[Resolver restriccion o retirar partida]
    N -- Si --> P[Preparar conciliacion pendiente]
    L -- Si --> Q[Agregar al carrito]
    P --> Q
    O --> B
    Q --> R{Agregar mas productos?}
    R -- Si --> B
    R -- No --> DD[Aplicar descuentos autorizados]
    DD --> S[Calcular subtotales y cobro exigible]
    S --> T[Registrar efectivo, pagos y cambio]
    T --> U{Validacion final y autorizacion correctas?}
    U -- No --> V[Mostrar motivo y conservar carrito]
    V --> S
    U -- Si --> W[Confirmar operacion atomica e idempotente]
    W --> X[Emitir comprobante]
    X --> Y{Impresion correcta?}
    Y -- Si --> Z[Venta terminada]
    Y -- No --> AA[Venta registrada: permitir reimpresion]
```

#### Clases conceptuales

```mermaid
classDiagram
    class Product
    class ProductPresentation
    class ProductFamily
    class ProductAlias
    class CustomerType
    class Customer
    class PresentationPrice
    class SaleOperation
    class SaleLine {
        quantity
        referencePriceSnapshot
        unitPriceSnapshot
        discountAmount
        modality
    }
    class Payment {
        saleOperationId
        method
        appliedAmount
        cashReceived
        changeAmount
    }
    class SaleDiscount
    class Receivable
    class ConsignmentDelivery
    class InventoryMovement
    class InventoryReconciliation
    Product "1" --> "1..*" ProductPresentation
    Product "*" -- "*" ProductFamily
    Product "1" --> "0..*" ProductAlias
    CustomerType "1" --> "0..*" Customer
    ProductPresentation "1" --> "0..*" PresentationPrice
    CustomerType "1" --> "0..*" PresentationPrice
    SaleOperation "1" --> "1..*" SaleLine
    SaleOperation "1" --> "0..*" Payment
    SaleOperation "1" --> "0..*" SaleDiscount
    SaleOperation "0..*" --> "0..1" Customer : cliente opcional
    SaleLine "*" --> "1" ProductPresentation
    SaleOperation "*" --> "1" CustomerType
    SaleLine "1" --> "0..*" InventoryMovement
    InventoryMovement "1" --> "0..*" InventoryReconciliation
    SaleOperation "1" --> "0..*" Receivable
    SaleOperation "1" --> "0..*" ConsignmentDelivery
```

#### Casos de uso (representación Mermaid)

```mermaid
flowchart LR
    Seller[Vendedor autorizado]
    Admin[Administrador]
    Inventory[Encargado de inventario]
    Distributor[Distribuidor autorizado]
    subgraph POS[Modulo punto de venta]
        UC1([Buscar por nombre, alias o familia])
        UC2([Agregar producto y presentacion])
        UC3([Resolver precio contextual])
        UC4([Registrar venta pagada])
        UC5([Registrar credito])
        UC6([Registrar entrega consignada])
        UC7([Calcular cobro y cambio])
        UC8([Generar comprobante])
        UC9([Conciliar discrepancia de inventario])
        UC10([Configurar precios])
        UC11([Consultar estado de consignacion])
    end
    Seller --> UC1
    Seller --> UC2
    Seller --> UC3
    Seller --> UC4
    Seller --> UC5
    Seller --> UC6
    UC4 -. incluye .-> UC7
    UC4 -. incluye .-> UC8
    UC5 -. incluye .-> UC8
    UC6 -. incluye .-> UC8
    Admin --> UC10
    Inventory --> UC9
    Distributor --> UC11
    Seller --> UC12([Abono de venta identificada: canal pendiente DP-32])
    Seller --> UC13([Aplicar descuento autorizado])
```

Mermaid no tiene un tipo nativo de diagrama UML de casos de uso en su sintaxis usual; se representa con actores, límite de sistema, nodos de casos de uso y relaciones. Se puede emplear PlantUML si el repositorio ya lo usa, pero conservar documentos renderizables y consistentes.

**POS-23/24 y ACC-07 (2026-12-06):** rediseño de distribución web implementado, con servicios/API/reglas existentes conservados. [Componentes, decisiones, diagramas y aceptación](implementacion/M01-pos/tareas/POS-23-distribucion-catalogo.md); [mediciones y pruebas](implementacion/evidencia/M01-M04-distribucion-pos.json); [antes/después](implementacion/evidencia/POS-distribucion/README.md). Cuatro densidades y columnas por ancho real; criterios de ocupación de la vista normal no sustituyen controles obligatorios ni accesibilidad. Sin cambios Flutter, datos de negocio ni despliegue.

## 3. M02 - Catálogo de productos (P0)

**Objetivo:** un producto canónico por identidad comercial, con presentaciones, precios contextuales, familias múltiples y alias reutilizables en todos los módulos.

- [ ] CAT-01 | EN_VALIDACION: verificar y completar productos, alta/baja lógica, edición, unidades y presentaciones; conservar referencias históricas.
- [ ] CAT-02 | EN_VALIDACION: matriz administrativa por presentación y tipo de cliente existente, común a todos los puestos. Edición individual y masiva, visualización de precios faltantes, validación y guardado autorizado. No confundir vacío con cero; el vendedor no modifica precios existentes del catálogo desde el POS.
- [ ] CAT-03 | EN_VALIDACION: relaciones muchos-a-muchos con familias; gestión de alias múltiples de producto y, cuando se justifique, de familia.
- [ ] CAT-04 | PARCIAL: servicio de búsqueda reutilizado por el POS, el catálogo y los flujos que lo requieran, con criterios de 2.5.
- [ ] CAT-05 | PARCIAL: importación CSV idempotente. Identificar la clave real del producto y de la presentación; actualizar combinaciones de precio, no insertar otro producto por cada precio o presentación. Previsualizar altas, actualizaciones, conflictos y errores por fila.
- [ ] CAT-06 | PARCIAL: remediación de productos duplicados por la importación anterior. Generar reporte/dry-run con grupos candidatos, producto canónico, presentaciones, precios, referencias, movimientos e impacto; resolver conflictos manualmente cuando sea ambiguo. Preservar ventas, eventos, inventario, consignación, códigos y trazabilidad; no sumar inventario ni escoger precios arbitrariamente. Ejecutar corrección sobre una copia de prueba y exigir autorización antes de datos productivos.
- [ ] CAT-07 | EN_VALIDACION: bandeja de productos creados rápidamente y precios pendientes; completar datos sin modificar la instantánea de ventas anteriores.
- [ ] CAT-08 | PARCIAL: equivalencias explícitas de cantidad entre presentaciones, sin conversión de precios por volumen; validar tratamiento de inventario con DP-26.

- [ ] CAT-09 | EN_VALIDACION: creación por wizard de cuatro pasos con progreso, validación por sección y retroceso conservando captura.
- [ ] CAT-10 | EN_VALIDACION: edición dedicada de ocho secciones, lateral de escritorio y pestañas adaptativas; acceso directo sin wizard.
- [ ] CAT-11 | EN_VALIDACION: componentes compartidos de presentaciones, precios, familias autocompletadas, chips, atributos, switches y opciones colapsables. Familias existentes agregables con Enter o botón explícito; coincidencias ambiguas e inexistentes muestran orientación y no crean registros automáticamente.
- [ ] CAT-12 | EN_VALIDACION: borradores privados incompletos, recuperación, reintento idempotente y prevención de pérdida/conflictos entre ediciones.
- [ ] CAT-13 | EN_VALIDACION: aplicabilidad explícita de atributos por tipo real, conservación de campos heredados y autorización de reglas.
- [ ] CAT-14 | EN_VALIDACION: fotografía protegida en borradores, estado publicado, cambios pendientes, acciones persistentes e historial por campo. Corregida lectura de la respuesta de subida en la ficha de edición; selección, asociación y consulta posterior verificadas sin cambiar el contrato de medios.
- [ ] CAT-15 | EN_VALIDACION: alta rápida POS independiente que reutiliza servicios de dominio y conserva controles; regresiones sin formularios administrativos en caja.

- [ ] CAT-16 | EN_VALIDACION: tabla administrativa compacta con selección inicial, identidad unificada, nombre visual de dos líneas y acciones horizontales/contextuales.
- [ ] CAT-17 | EN_VALIDACION: columnas visibles y tres densidades con preferencias por usuario en el navegador; diseño responsive y controles accesibles.
- [ ] CAT-18 | EN_VALIDACION: lotes autorizados de familias, grupos de venta y activación/desactivación con versiones, transacción, auditoría e idempotencia.
- [ ] CAT-19 | EN_VALIDACION: exportar reporte de selección y generar etiquetas de barras de códigos existentes sin alterar referencias ni datos importados.
- [ ] CAT-20 | EN_VALIDACION: filtros, orden y paginación en servidor; carga, errores recuperables, vacío y estados cero/desconocido/no aplicable.
- [ ] CAT-21 | EN_VALIDACION: proyección por lote sin N+1, pruebas de regresión, documentación y diagramas de la tabla.

- [ ] CAT-22 | EN_VALIDACION: matriz compartida con filas por tipo real y columnas por presentación, equivalencias explícitas y un guardado canónico por pantalla.
- [ ] CAT-23 | EN_VALIDACION: teclado, contadores, cambios pendientes y selector móvil; captura preservada al cambiar orientación, tamaño o presentación.
- [ ] CAT-24 | EN_VALIDACION: auditoría de tipos reales y referencias; Mayorista Crédito y Organizador conservados sin mapeo a modalidades comerciales.
- [ ] CAT-25 | EN_VALIDACION: paginación por producto completo compatible con contrato anterior, regresiones y evidencia visual en cuatro tamaños.

- [ ] CAT-26 | EN_VALIDACION: Productos, Familias, Términos de búsqueda e Importar y exportar; paneles persistentes sin modal general.
- [ ] CAT-27 | EN_VALIDACION: tabla de familias con conteos y paginación en servidor, filtros, vacío y diálogo compacto con chips.
- [ ] CAT-28 | EN_VALIDACION: asignar y retirar familias desde selección contextual de productos, conteo previo, versiones y conservación de otras relaciones.
- [ ] CAT-29 | EN_VALIDACION: bandeja paginada de términos, un formulario bajo demanda, revisión/descarte auditados sin borrar registros.
- [ ] CAT-30 | EN_VALIDACION: herramientas CSV separadas por alcance, plantilla vacía, exportación existente y previsualización de términos sin escritura.
- [ ] CAT-31 | EN_VALIDACION: auditoría de fragmentos y duplicados, registro explícito de búsquedas, migración aditiva respaldada, pruebas y comparación visual antes/después.

- [ ] CAT-32 | EN_VALIDACION: encabezado compacto compartido, alta primaria a la derecha, pestañas compactas y eliminación de encabezados/contenedores redundantes.
- [ ] CAT-33 | EN_VALIDACION: indicadores globales de productos principales, filtros por estado y coherencia con el listado y resultados filtrados.
- [ ] CAT-34 | EN_VALIDACION: barra unificada con buscador dominante, filtros/columnas contextuales, densidad y chips eliminables.
- [ ] CAT-35 | EN_VALIDACION: anchos por contenido, encabezados fijos, pie único con tamaño de página y aviso horizontal condicionado al desbordamiento.
- [ ] CAT-36 | EN_VALIDACION: controles táctiles, teclado nativo, texto ampliado y conservación de foco, estado y desplazamiento entre secciones.
- [ ] CAT-37 | EN_VALIDACION: medición visual 1280×800, comparación antes/después, pruebas de regresión y documentación de la segunda iteración.

- [ ] CAT-38 | EN_VALIDACION: asignación masiva de grupo de venta con selección, cantidad previa, permisos, versiones e idempotencia; Grupo de venta sustituye a Categoría en tabla/filtros y Familias es la clasificación vigente de la ficha.
- [ ] CAT-39 | EN_VALIDACION: revisión y vinculación de precios originales por presentación a un tipo real, lotes de 200, selección, guardado canónico idempotente, protección frente a sobrescritura y precio original cambiado. [Funcionalidad, auditoría, diagramas y pruebas](implementacion/M02-catalogo/tareas/CAT-39-vincular-precios-publico.md). Sin asignaciones en MySQL real ni migraciones; aceptación administrativa pendiente.
- [ ] CAT-40 | EN_VALIDACION: vista Presentación única con preparación explícita de Unidad (c/u), unidad y SKU/REF originales; campos secundarios colapsables y confirmación restringida de equivalencia 1. Cambiar a múltiples conserva IDs y referencias; principal única derivada del modelo existente.
- [ ] CAT-41 | EN_VALIDACION: tabla sencilla de precios para una presentación y matriz existente para varias; tipos reales, estados pendiente/cero/configurado, acciones para vacíos y precio base heredado separado sin copia automática.
- [ ] CAT-42 | EN_VALIDACION: auditoría de solo lectura de faltantes/duplicados/equivalencias y estrategia reversible con reporte previo. Muestra local: 219 principales, 120 sin presentaciones; sin aplicar regularización masiva.
- [ ] CAT-43 | EN_VALIDACION: escenarios cero/una/múltiples, persistencia, permisos, referencias históricas, borradores, precios y responsive verificados; [documentación y diagramas](implementacion/M02-catalogo/tareas/CAT-40-presentacion-unica.md), [evidencia](implementacion/evidencia/M02-presentacion-unica/README.md). Pendientes aceptación operativa, evidencia física de equivalencias y dispositivos/lector.

- [x] CAT-44 | IMPLEMENTADO: SKU automático en nuevas altas del catálogo, presentaciones y captura rápida POS (web y Flutter). Generación central en servidor, identidad principal compartida con su primera presentación, reintentos idempotentes y referencias históricas conservadas. [Detalle y validación](implementacion/M02-catalogo/tareas/CAT-44-sku-automatico.md).

- [x] CAT-45 | IMPLEMENTADO: filtros del catálogo público en panel derecho (precio público y tipo de producto sobre familias reales), paginación compacta y conservación del carrito; validación de cero/pendiente, combinación de presentaciones y controles de teclado. [Detalle y pruebas](implementacion/plataforma-publica/catalogo-filtros/README.md).

- [x] CAT-46 | IMPLEMENTADO Y PROBADO LOCALMENTE: publicación informativa revisada, descripciones/fotografías autorizadas, vigencias y visibilidad de tipos; bloqueo de adquisición de regulados tanto en servidor como al recuperar carritos. No modifica precios, existencias ni solicitudes históricas. [Implementación vigente](implementacion/plataforma-publica/prompt-completo/IMPLEMENTACION.md).

- [x] CAT-47 | IMPLEMENTADO Y PROBADO LOCALMENTE: selección múltiple agrupada en Clasificar, Estado del producto, Catálogo público y Descargar. Publicación/retiro masivos independientes de activar/desactivar, con permisos, revisión, control de versiones, atomicidad y auditoría; se conservan todas las acciones anteriores. [Uso, arquitectura y pruebas](implementacion/M02-catalogo/seleccion-multiple/README.md).

**Decisión del propietario (2026-12-07):** categoría deja de ser funcional en la interfaz del catálogo y se sustituye por familias. Se conservan campos y contratos legados para evitar pérdida histórica o ruptura de dependencias; no se convierten datos automáticamente. [Grupo de venta masivo y clasificación por familias](implementacion/M02-catalogo/tareas/CAT-38-grupo-venta-masivo.md); [pruebas](implementacion/evidencia/M02-grupo-venta-masivo.json).

**Espacio útil del catálogo M02 (2026-12-06):** [segunda iteración, contratos, diagramas y aceptación](implementacion/M02-catalogo/tareas/CAT-32-espacio-tabla.md); [medidas y resultados](implementacion/evidencia/M02-espacio-tabla.json). Presentación compacta con indicadores basados en el mismo scope canónico de la tabla y capacidades filtradas por permisos existentes. Sin migraciones ni escrituras de negocio; validación humana y dispositivos físicos pendientes.

**Administración de familias y búsqueda M02 (2026-12-06):** [auditoría, funcionalidad, contratos, diagramas y aceptación](implementacion/M02-catalogo/tareas/CAT-26-administracion-catalogo.md); [resultados](implementacion/evidencia/M02-administracion-catalogo.json). Se elimina el modal general, se reutilizan servicios y se conserva estado de Productos. Estados de revisión añadidos a la tabla existente con respaldo y verificación local, sin remediaciones automáticas ni cambios de precios/stock/historial comercial. Sin despliegue; aceptación humana y dispositivos físicos pendientes.

**Matriz editable M02 (2026-12-06):** [funcionalidad, auditoría, arquitectura, diagramas y aceptación](implementacion/M02-catalogo/tareas/CAT-22-matriz-editable.md); [pruebas y evidencia](implementacion/evidencia/M02-matriz-editable.json). Precios y presentaciones canónicos, permisos, validadores e historial conservados. Sin migraciones, remediaciones de tipos ni escrituras MySQL durante auditoría. Emulación visual Chrome; aceptación operativa y dispositivos físicos pendientes.

**Tabla administrativa M02 (2026-12-06):** implementación web sin migraciones ni reescritura histórica. [Funcionalidad, arquitectura, diagramas y aceptación](implementacion/M02-catalogo/tareas/CAT-16-tabla-administrativa.md); [evidencia](implementacion/evidencia/M02-tabla-administrativa.json). Se conservan CSV completo, gestión de búsqueda/familias, ficha de edición, permisos y servicios canónicos. Verificación MySQL local de solo lectura; validación humana e impresión/escáner físicos pendientes. Sin despliegue.

**Rediseño de autoría M02 (2026-12-06):** implementado wizard, página de edición y componentes compartidos sin nuevas fuentes operativas de precios/stock/clasificación. [Auditoría, contratos, diagramas y aceptación](implementacion/M02-catalogo/tareas/CAT-09-autoria-productos.md); [evidencia](implementacion/evidencia/M02-autoria-productos.json). Borradores sin requisitos administrativos opcionales; creación/activación y operación mantienen validaciones y permisos. Migraciones aditivas locales respaldadas, sin reescribir catálogo/historial; despliegue a producción pendiente.

**Aceptación:** varias presentaciones y tipos de cliente de un producto se registran sin duplicar su identidad; el mismo CSV procesado nuevamente no genera duplicados; un alias compartido no fusiona productos diferentes; los cambios de precio no alteran el historial. La administración puede localizar cada combinación sin precio y completarla.

**Dependencias:** entregar CAT-01 a CAT-04 en el alcance mínimo de POS; CAT-05 a CAT-07 pueden ampliarse después de la primera venta funcional.

## 4. M03 - Inventario (P0)

**Objetivo:** registrar existencias, movimientos, reservas y discrepancias sin convertir el inventario administrativo incompleto en una barrera innecesaria para el POS.

- [ ] INV-01 | EN_VALIDACION: altas/bajas lógicas de artículos de inventario y consulta por ubicación/presentación, utilizando el modelo de catálogo existente.
- [ ] INV-02 | EN_VALIDACION: entradas, salidas, transferencias y ajustes manuales autorizados con motivo, referencia, operador, fecha y auditoría. No editar el saldo sin un movimiento trazable.
- [ ] INV-03 | PARCIAL: estados registrado, desconocido, parcial, reservado, disponible y pendientes implementados; un conteo cero conserva evidencia sin movimiento ficticio. Equivalencias físicas abiertas DP-26 pendientes.
- [ ] INV-04 | EN_VALIDACION: flujo de salida/conciliación para ventas con registros incompletos según 2.8, sin movimientos duplicados.
- [ ] INV-05 | EN_VALIDACION: alertas de stock bajo, faltantes y pendientes de conciliación. Umbrales configurables; no equiparar falta de registro con ausencia física.
- [ ] INV-06 | EN_VALIDACION: reserva de inventario al crear o confirmar eventos según su ciclo de vida real; actualizar al editar o cancelar, liberar al corresponder y mostrar faltantes por producto y evento. Separar reserva de salida efectiva.
- [ ] INV-07 | EN_VALIDACION: historial y CSV por producto, ubicación, movimiento, origen y documento de venta/traslado/operación comercial; conserva saldo histórico completo y alcance de almacén.
- [ ] INV-08 | PARCIAL: captura rápida manual y contratos para captura asistida por texto, voz y fotografía (M10). El registro manual siempre queda disponible.
- [ ] INV-09 | EN_VALIDACION: navegación única de Inventario en Existencias, Movimientos y Kardex, Necesidades, Transferencias, Conciliación, Auditoría y Resumen; encabezado compacto y menú Operaciones por capacidades existentes. No crea módulos ni rutas adicionales.
- [ ] INV-10 | EN_VALIDACION: tabla principal con siete columnas, identidad conjunta, cantidades desconocidas/cero/no aplicables diferenciadas, acciones horizontales y desglose completo; barra de búsqueda/área/filtros/densidad, paginación existente, estados de carga/error/reintento y adaptación a texto ampliado sin perder contexto.
- [ ] INV-11 | EN_VALIDACION: pruebas de roles y almacenes, focos/teclado, consultas atrasadas, capturas comparativas y regresiones del catálogo; [funcionalidad, arquitectura y diagramas](implementacion/M03-inventario/tareas/INV-09-interfaz-compacta.md), [evidencia](implementacion/evidencia/M03-interfaz-compacta/README.md). Pendientes aceptación humana, lector de pantalla y dispositivos físicos.
- [ ] INV-12 | EN_VALIDACION: Compras y recepciones con listado compacto, indicadores consistentes con filtros, origen actual/histórico y paginación del servidor; conserva rutas y autorizaciones.
- [ ] INV-13 | EN_VALIDACION: ficha administrativa dedicada de tres secciones y conceptos tabulares, importes desconocidos/cero diferenciados, recepción física independiente y protección de captura/reintentos.
- [ ] INV-14 | EN_VALIDACION: asistente PDF de selección, revisión, inconsistencias y confirmación administrativa; no infiere proveedor ni impuesto desglosado, conserva hash/token y no genera movimientos desde extracción.
- [ ] INV-15 | EN_VALIDACION: auditoría de estados, importes y conceptos históricos sin migrarlos; pruebas funcionales/visuales y [documentación con diagramas](implementacion/M03-inventario/tareas/INV-12-compras-recepciones.md), [capturas](implementacion/evidencia/M03-compras-recepciones/README.md). Pendientes aceptación humana, lector de pantalla y dispositivos físicos.

**Aceptación:** con un producto disponible en físico pero no contabilizado, una venta autorizada queda registrada y aparece una discrepancia; al regularizar no se descuenta dos veces. Una reserva de evento actualizada no produce salidas duplicadas y el sistema informa faltantes. Los ajustes requieren autorización y evidencia.

**Avance M03 (2026-12-06):** núcleo existente de movimientos, conteos, traslados con recepción, reservas y captura revisada auditado y reutilizado. Se implementan registro desconocido/parcial frente a cero verificado, contadores separados, pendientes de ventas/entregas y alertas por transición; Kardex documental y exportación con los mismos filtros en web/Flutter. [Estado y alcance](implementacion/M03-inventario/README.md), [evidencia](implementacion/evidencia/M03-validacion.json): 438 PHP/4441 aserciones, 127 Flutter del alcance, 29 Node y Chrome móvil 22 aserciones aprobadas; análisis y build aprobados. Sin migraciones ni operaciones de negocio en MySQL por este incremento. M03 global permanece PARCIAL: no certifica conteos físicos, concurrencia real MySQL, empaques abiertos ni dispositivos nativos.

**Rediseño de consulta M03 (2026-12-07):** existencias sin tarjetas sobredimensionadas; indicadores y críticos conservados en Resumen explícito, sin su cálculo global en el índice normal. Reutiliza servicios, formularios y controles compactos del catálogo; mantiene ámbitos y permisos del servidor. [Detalle y criterios](implementacion/M03-inventario/tareas/INV-09-interfaz-compacta.md). M03 continúa PARCIAL.

## 5. M04 - Accesibilidad (P0)

**Objetivo:** que una persona con debilidad visual pueda usar el POS sin depender de los iconos pequeños ni de una interfaz visualmente saturada.

- [ ] ACC-01 | PARCIAL: control visible para activar/desactivar el modo de accesibilidad; conservar preferencia según el usuario o dispositivo, sin imponerla a otros operadores.
- [ ] ACC-02 | PARCIAL: iconos, imágenes de productos, etiquetas, controles de cantidad, botones y total con tamaños ampliados y buen contraste. Si no existe imagen, mostrar nombre identificable.
- [ ] ACC-03 | PARCIAL: semántica para lector de pantalla, etiquetas accesibles, foco visible, teclado y controles táctiles; no comunicar estados solo con color.
- [ ] ACC-04 | PARCIAL: diseños horizontal y vertical de tablet/iPad, soporte de escalado de texto y distribución adaptable sin recortes ni solapamientos.
- [ ] ACC-05 | PARCIAL: flujo simplificado de búsqueda, alta rápida, selección, cobro y cambio; conservar todas las capacidades y validaciones.
- [ ] ACC-06 | EN_VALIDACION: pruebas con escalado de texto, lector de pantalla y dispositivos disponibles; registrar hallazgos de usabilidad y pendientes reales.
- [ ] ACC-07 | EN_VALIDACION: redistribución web del POS con cuatro densidades, preferencias, columnas por ancho/texto, barra inferior, adaptación al teclado y verificación de carrito al rotar; [diseño y diagramas](implementacion/M01-pos/tareas/POS-23-distribucion-catalogo.md), [evidencia](implementacion/evidencia/M01-M04-distribucion-pos.json). Validación humana/iPad físico pendiente.

**Aceptación:** se puede realizar una venta completa en modo accesible, incluido el precio faltante y el cambio, sin volver al modo normal. No se pierde información al girar la iPad. La accesibilidad es parte del POS, no un rediseño posterior opcional.

## 6. M05 - Distribuidores, revendedores y puestos (P1; núcleo P0)

**Objetivo:** controlar, desde Pirotecnia San Rafael, mercancía entregada a personas o puestos, devoluciones, abonos y saldos según condiciones acordadas. La mercancía en consignación no debe confundirse con una venta pagada al entregar. Las ventas de reventa de los distribuidores quedan fuera del alcance (RN-016). El posible registro de reportes de mercancía vendida, sin POS del distribuidor, está pendiente DP-31.

- [ ] CON-01 | PARCIAL: identificar distribuidores, revendedores, responsables y puestos existentes, con permisos y ámbito de datos propios. Distinguir un puesto de una persona cuando el negocio lo requiera.
- [ ] CON-02 | PARCIAL: registrar entregas, cantidades, presentaciones, valor acordado y condiciones de liquidación; generar referencias y movimientos de custodia. Integrar con POS-09.
- [ ] CON-03 | PARCIAL: registrar devoluciones, ajustes autorizados y cantidades en custodia. Si el propietario confirma que se requieren reportes de mercancía vendida para liquidación (DP-31), registrarlos únicamente como información de conciliación; no implementar operaciones de reventa, precios propios ni POS del distribuidor. Evitar descontar dos veces la misma salida.
- [ ] CON-04 | PARCIAL: registro de pagos y abonos vinculados a la cuenta de temporada del responsable, con referencia a mercancía/operaciones para trazabilidad sin aplicación automática por venta; historial y comprobantes. Diferenciar valor de mercancía en custodia, monto liquidable, saldo exigible y pagos efectuados. Cuenta de temporada implementada; conciliación informativa entregas menos devoluciones y abonos. No declara deuda exigible de toda consignación ni liquidación definitiva; cierre final pendiente DP-31.
- [ ] CON-05 | PARCIAL: estado de cuenta conciliable por responsable/puesto; filtros, detalle de movimientos y devoluciones; no borrar historial al liquidar.
- [ ] CON-06 | PARCIAL: app Flutter para consultar mercancía recibida, devuelta y en custodia, pagos y adeudos propios. Mostrar mercancía vendida solo si se aprueba el reporte de conciliación DP-31. Eliminar del alcance de desarrollo el registro de ventas propias del distribuidor; conservar funcionalidades existentes sin borrarlas automáticamente.
- [ ] CON-07 | PARCIAL: conciliación administrativa de mercancía, importes, devoluciones y discrepancias; auditoría y autorización de ajustes.

**Aceptación:** una entrega y una devolución autorizada conservan trazabilidad, los pagos no alteran cantidades y no se duplica la transferencia. El saldo exigible y cualquier reporte de mercancía vendida se verifican una vez aprobada DP-31. Un distribuidor no puede consultar ni modificar datos de otro. No se exige una venta de reventa ni una utilidad del distribuidor para completar M05.

### Incremento híbrido M05 (2026-12-20)

- [ ] CON-08 | EN_VALIDACION: cuenta/temporada híbrida optativa, persona/puesto independiente de tarifa, movimientos y libro existentes, sin convertir historia.
- [ ] CON-09 | EN_VALIDACION: POS web/Flutter con selección contextual, intención persistida en borrador, entrega/resurtido y cliente conservado.
- [ ] CON-10 | EN_VALIDACION: abonos, sobrepagos de puestos, recepción/reembolso independientes y caja por medio, sin duplicidad.
- [ ] CON-11 | EN_VALIDACION: devolución cerrada por entrega/precio histórico, reservas concurrentes y lector QR/barras compartido.
- [ ] CON-12 | EN_VALIDACION: precio pendiente separado de cero, asignación posterior, valor provisional y bloqueo de liquidación.
- [ ] CON-13 | EN_VALIDACION: administración, filtros, mercancía, historial, comprobantes, auditoría y reportes con ámbitos reales.
- [ ] CON-14 | EN_VALIDACION: cortes parciales/finales, conciliación explícita, cierre/reapertura y movimientos compensatorios.
- [ ] CON-15 | EN_VALIDACION: pruebas de aceptación y concurrencia local, regresión, compilación y documentación. Dispositivos físicos y cadena completa MySQL pendientes de certificación; resultados en bitácora.

DP-31 queda respondida para el convenio híbrido: cantidades vendidas reportadas son conciliación, no reventa ni inferencia de dinero. Los convenios históricos y demás decisiones no relacionadas conservan su estado anterior.

## 7. M06 - Roles y permisos (transversal P0)

**Objetivo:** los permisos existentes deben controlar de manera coherente las capacidades en Laravel, API y Flutter. No confundir tipo de cliente (precio comercial) con rol de usuario (autorización).

Roles de referencia a contrastar con el sistema actual:

| Rol conceptual | Acceso esperado, sujeto a auditoría |
| --- | --- |
| Administrador general | Configuración, supervisión, reportes y operaciones autorizadas. |
| Encargado de inventario | Entradas, salidas, ajustes y conciliaciones según permiso. |
| Encargado de eventos | Coordinación, reservas y checklists según alcance. |
| Técnico/instalador | Asignaciones y registros operativos propios. |
| Administrador de puesto | Operación y supervisión del puesto asignado. |
| Vendedor | Ventas y altas/precios rápidos según autorización. |
| Distribuidor | Consulta de mercancía asignada, devoluciones, pagos y saldos propios; sin POS ni reventa propia. |
| Cliente | Solicitudes y consultas propias que el sistema permita. |

- [ ] ACL-01 | PARCIAL: inventario de roles, permisos, políticas y asignaciones existentes; detectar duplicaciones o permisos implícitos.
- [ ] ACL-02 | PARCIAL: matriz de permisos por acción y ámbito (puesto, ubicación, cuenta, evento). Incluir venta, alta rápida, precio manual temporal, guardar precio faltante permanente, administración de precios existentes, descuentos y bonificaciones, crédito, consignación, excepciones administrativas de stock, conciliación y anulación. Separar autorización de completar un precio faltante de autorización de editar la lista de precios.
- [ ] ACL-03 | PARCIAL: aplicar autorización del lado servidor; la interfaz oculta o explica acciones no permitidas, pero no sustituye la validación real. Evitar IDOR y fugas entre puestos o responsables.
- [ ] ACL-04 | PARCIAL: asignación y administración de roles sin elevar permisos existentes de forma masiva. Dar a los vendedores autorizados las capacidades ordinarias necesarias para que el POS sea utilizable, con límites claros.
- [ ] ACL-05 | PARCIAL: pruebas positivas y negativas por rol, auditoría de acciones sensibles y documentación de permisos en todos los canales.

### Navegación web por responsabilidades (2026-12-07)

- [x] NAV-01 | COMPLETADO: auditoría de rutas, módulos integrados, permisos efectivos y separación de equipos de catálogo/activos físicos; correspondencia anterior/nueva y matriz por perfiles. [Auditoría y arquitectura](implementacion/M06-permisos/navegacion/README.md).
- [ ] NAV-02 | EN_VALIDACION: menú agrupado por permisos, POS prioritario, grupos vacíos ocultos, ruta/sección activa y expansión automática; modos expandido/compacto/oculto, preferencias por usuario, tooltips, desplazamiento independiente y cuenta fija. Implementado con pruebas HTTP/Chrome; pendiente aceptación humana y lector de pantalla.
- [ ] NAV-03 | EN_VALIDACION: Configuración compacta en General, Comercial, Catálogo, Inventario, Eventos y Personal; elimina duplicación de Productos/Paquetes/Equipos y reutiliza el directorio de Mis módulos. Rutas y reglas intactas; opciones heredadas no funcionales auditadas sin promover enlaces nuevos.
- [ ] NAV-04 | EN_VALIDACION: panel móvil con foco inicial, confinamiento Tab/Shift+Tab, Escape, fondo inerte, restitución de foco, controles 44/52 px y prueba de texto ampliado. Escritorio/iPad emulados/teléfono verificados; dispositivos físicos y lector pendientes.
- [x] NAV-05 | COMPLETADO: documentación funcional/técnica, cuatro diagramas Mermaid, matriz de permisos, pruebas y capturas comparativas; [evidencia](implementacion/evidencia/M06-navegacion/README.md). Suite 478 PHP/4929 aserciones, 51 Node, build y pruebas Chrome aprobadas. M06 global permanece PARCIAL.

**Aceptación:** los permisos legítimos permiten completar la venta sin depender del administrador para datos ordinarios, y un usuario no autorizado no puede modificar precios permanentes, crear deuda, aprobar excepciones, acceder a datos ajenos ni alterar movimientos por llamar directamente a la API. Los nombres reales de los roles y permisos se conservan o se migran explícitamente.

## 8. M07 - Impresión de etiquetas (P2)

**Objetivo:** generar etiquetas de productos identificables para el control de catálogo e inventario y su lectura en las interfaces correspondientes.

- [x] ETQ-01 | IMPLEMENTADO LOCAL: módulo existente refactorizado con búsqueda, selección individual/múltiple y copias por presentación; acceso desde Productos y Catálogo → Etiquetas y códigos de barras.
- [ ] ETQ-02 | PARCIAL: códigos QR y códigos de barras, seleccionables por el usuario; asignación estable, única dentro del alcance y sin colisiones ambiguas.
- [x] ETQ-03 | IMPLEMENTADO LOCAL: PDF vectorial e impresión con geometría compartida, identificación exterior predeterminada/interior/solo código, formatos Carta/A4/personalizado/térmico, medidas mm, paginación y plantillas personales.
- [ ] ETQ-04 | PARCIAL: escaneo y resolución de códigos desde web/app cuando el dispositivo lo permita; seleccionar presentación sin asumir una si el código identifica solamente el producto.
- [ ] ETQ-05 | PENDIENTE: validar impresión, lectura, permisos y tratamiento de códigos desconocidos; no exponer secretos ni datos personales en los códigos.

**Aceptación:** el usuario selecciona varios productos, elige QR o barras, descarga un PDF legible y los códigos escaneados recuperan las referencias correctas. El formato no altera identificadores históricos.

## 9. M08 - Entregas, recepción y checklists de eventos (P2)

**Objetivo:** trazabilidad administrativa de los materiales y equipos asignados a eventos, con responsables y conciliación; no automatizar decisiones técnicas de uso de materiales regulados.

- [ ] ENT-01 | PARCIAL: asociar entregas a un evento, responsable, ubicación y referencia de inventario; registrar cantidades y estado.
- [ ] ENT-02 | PARCIAL: checklist digital de entrega y confirmación de recepción por el responsable autorizado, con fecha y observaciones.
- [ ] ENT-03 | PARCIAL: checklist de devolución; registrar materiales consumidos, sobrantes, devueltos e incidencias como hechos reportados por personal autorizado.
- [ ] ENT-04 | PARCIAL: conciliación de reservas, entregas, devoluciones y ajustes con M03; mantener historial y autorizaciones.
- [ ] ENT-05 | PENDIENTE: trazabilidad por lote u otros identificadores cuando el esquema y los requisitos aplicables lo exijan; no inventar números ni procedencias.
- [ ] ENT-06 | PARCIAL: consulta de entregas, recepciones e incidencias en web y app según el rol; evitar acceso no autorizado a datos sensibles.

**Aceptación:** un evento puede registrar una entrega, confirmación de recepción y devolución, y la diferencia queda conciliada o marcada como pendiente. Una reserva no se descuenta nuevamente como entrega y cada movimiento se atribuye a un responsable.

## 10. M09 - Herramientas y equipos con NFC (P2)

**Objetivo:** controlar activos reutilizables, responsables, ubicaciones y devoluciones, diferenciándolos de los consumibles.

- [ ] NFC-01 | PARCIAL: registro individual de herramientas y equipos, identificador, estado y ubicación.
- [ ] NFC-02 | PENDIENTE: vincular etiqueta NFC a un activo; identificar capacidades y limitaciones de Android/iOS y ofrecer alternativa manual o QR cuando NFC no esté disponible. No asumir que cualquier dispositivo puede escribir/leer todas las etiquetas.
- [ ] NFC-03 | PARCIAL: asignación a responsables, entregas/préstamos y devoluciones; impedir doble préstamo incompatible.
- [ ] NFC-04 | PARCIAL: reportar daños, extravíos, incidencias y cambios de ubicación mediante movimientos auditados.
- [ ] NFC-05 | PARCIAL: historial y consulta de activos por trabajador, evento y ubicación, con permisos correspondientes.

**Aceptación:** se puede identificar un activo, asignarlo, devolverlo y consultar su historial; el escaneo no sustituye autorizaciones. Si no hay dispositivo NFC disponible para probar, documentar la limitación y no afirmar validación de hardware.

## 11. M10 - IA para inventarios (P2)

**Objetivo:** reducir la captura administrativa mediante texto, voz o fotografía, manteniendo una revisión humana antes de persistir movimientos.

- [ ] IAI-01 | PARCIAL: entrada de texto libre y transformación en borrador estructurado de datos administrativos (producto, presentación, cantidad y movimiento solicitado).
- [ ] IAI-02 | PARCIAL: captura de voz, transcripción editable y revisión del borrador; conservar alternativa de texto/manual.
- [ ] IAI-03 | PARCIAL: captura de fotografía y extracción de datos visibles de etiquetas/listados mediante el mecanismo disponible; no inferir composición, identidad regulatoria, autorizaciones ni atributos de seguridad por una imagen.
- [ ] IAI-04 | PARCIAL: vinculación con identificadores existentes, alias y familias; marcar ambigüedades, campos faltantes y coincidencias no confiables. No crear productos, precios o cantidades ficticias.
- [ ] IAI-05 | PARCIAL: previsualización y edición del movimiento, confirmación explícita por usuario autorizado, persistencia mediante los servicios de M03 y protección contra doble envío.
- [ ] IAI-06 | PARCIAL: manejo de errores, privacidad, costos, disponibilidad y pruebas con datos sintéticos. No introducir proveedor nuevo si ya hay uno adecuado; no impedir la captura manual si falla la IA.

**Aceptación:** texto, voz o fotografía producen un borrador revisable. Las coincidencias ambiguas exigen selección humana. Cancelar o fallar no altera el inventario; confirmar produce el mismo movimiento auditado que una captura manual. La IA no sustituye verificación física ni controles regulatorios.

## 12. M11 - IA para eventos y cotizaciones (P3)

**Objetivo:** ayudar a transformar descripciones de celebraciones en propuestas comerciales conceptuales y solicitudes de cotización, con revisión profesional autorizada.

- [ ] IAE-01 | PENDIENTE: capturar tipo de evento, presupuesto, número de invitados, preferencias visuales y contexto comercial mediante lenguaje natural y campos editables.
- [ ] IAE-02 | PENDIENTE: generar tres propuestas conceptuales diferenciadas (estilo, experiencia visual y rango de presupuesto), con supuestos visibles. No automatizar selección de cantidades, especificaciones de materiales explosivos ni instrucciones de montaje, disparo o uso.
- [ ] IAE-03 | PENDIENTE: panel administrativo para revisar, editar, validar factibilidad comercial y enviar a cotización; cualquier definición técnica corresponde a personal autorizado y queda fuera de la decisión automática de la IA.
- [ ] IAE-04 | PENDIENTE: versión pública limitada a conceptos y solicitud de cotización; sin exponer inventario sensible, costos internos ni detalles técnicos. No prometer disponibilidad, autorización o seguridad sin verificación.
- [ ] IAE-05 | PENDIENTE: integrar propuestas con cotizaciones existentes, estados de revisión, responsable y aprobación humana; no reservar, comprometer ni ordenar mercancía a partir de una salida de IA.
- [ ] IAE-06 | PENDIENTE: pruebas de privacidad, datos incompletos, fallos del proveedor, costos y separación de vistas pública/administrativa.

**Aceptación:** tres propuestas conceptuales revisables pueden originar una solicitud de cotización; el personal autorizado valida los requisitos comerciales y técnicos que correspondan antes de emitir una oferta definitiva. La interfaz pública no divulga información operativa sensible.

## 13. Matriz de pruebas de aceptación prioritaria

Convertir los siguientes escenarios en pruebas automatizadas de dominio, API/integración y UI cuando corresponda. Ejecutar también una prueba de atención completa en cada canal disponible. Usar datos ficticios y un entorno de pruebas, no mercancía o ventas reales.

| ID | Escenario | Resultado esperado | Estado |
| --- | --- | --- | --- |
| QA-01 | Producto, presentación y precio configurados; stock suficiente. | Venta pagada y una salida; ticket con folio único. | PARCIAL |
| QA-02 | Producto disponible físicamente pero ausente del catálogo. | Alta rápida autorizada, partida y venta sin salir del POS. | PARCIAL (web automatizada; Flutter/hardware pendientes) |
| QA-03 | Producto registrado; falta la presentación. | Crear solo la presentación y mantener el carrito. | PARCIAL (web automatizada; Flutter/hardware pendientes) |
| QA-04 | Presentación sin precio para tipo de cliente. | Captura manual autorizada y precio aplicado en la venta. | PARCIAL |
| QA-05 | Mismo producto, dos presentaciones y tres tipos de cliente. | Se aplica exclusivamente la combinación correcta. | PENDIENTE |
| QA-06 | Guardar un precio faltante como configuración. | Solo se completa la combinación faltante elegida y requiere permiso; no sobrescribe precios existentes. | PARCIAL |
| QA-07 | Usar precio manual solo en esta venta. | No se modifica la matriz de precios. | PARCIAL |
| QA-08 | Cambiar de cliente con carrito existente. | Recalcular/confirmar partidas y excepciones; no perder carrito. El cambio temporal de tipo depende de DP-03. | PENDIENTE |
| QA-09 | Precio ausente frente a precio cero autorizado. | Se distinguen; no se vende accidentalmente a cero. | PARCIAL |
| QA-10 | Buscar por familia con productos de nombres distintos. | Se recuperan todos los miembros elegibles de la familia. | PARCIAL |
| QA-11 | Producto con dos familias y varios alias. | Aparece por cada búsqueda relevante y una sola vez en resultados. | PARCIAL |
| QA-12 | Alias compartido o coincidencia ambigua. | Se permite elegir; no se agrega ni fusiona arbitrariamente. | PARCIAL |
| QA-13 | Stock desconocido, cero o insuficiente; existencia física confirmada y operación autorizada. | Venta registrada; salida/discrepancia trazable, sin inventar stock. | PARCIAL |
| QA-14 | Producto sin disponibilidad física confirmada. | No registrar una entrega ficticia. | PENDIENTE |
| QA-15 | Existencia reservada para evento. | Advertencia y resolución autorizada; no liberar reserva silenciosamente. | PARCIAL |
| QA-16 | Venta de $375, efectivo recibido $500. | Cambio $125; cobro aplicado $375. | PARCIAL |
| QA-17 | Venta pagada con efectivo insuficiente. | Mostrar faltante; permitir registro parcial autorizado sin marcar totalmente pagada. | PENDIENTE |
| QA-18 | Crédito y abono parcial. | Cuenta por cobrar y saldo correctos; cambio calculado sobre cobro actual. | PENDIENTE |
| QA-19 | Consignación inicial sin cobro. | Custodia y valor registrados; no ingreso ficticio; saldo exigible según DP-31. | PENDIENTE |
| QA-20 | Operación mixta de prueba: $200 contado, $300 crédito, $400 consignación, sin liquidación consignada exigible ahora. | Cobro actual $200, obligaciones y movimientos separados; con $500 en efectivo, cambio $300. El ejemplo no define cuándo nace el adeudo consignado. | PENDIENTE |
| QA-21 | Doble clic/reintento de confirmación. | Una sola operación, sin doble cobro ni salida. | PARCIAL |
| QA-22 | Fallo de base de datos durante cierre. | No quedan movimientos ni obligaciones parciales; carrito recuperable. | PARCIAL |
| QA-23 | Dos operadores modifican o venden al mismo tiempo. | No se pierden actualizaciones ni se ocultan discrepancias; se respetan permisos y reservas. | PARCIAL |
| QA-24 | Impresora no disponible y reimpresión posterior. | Venta conservada; mismo folio al reimprimir. | PARCIAL |
| QA-25 | Cambiar orientación, activar accesibilidad, texto ampliado. | POS usable y carrito conservado. | PARCIAL |
| QA-26 | Usuario sin permiso llama directamente a la API. | Denegación; no modifica precios, saldos ni otros datos restringidos. | PARCIAL |
| QA-27 | Operación con requisito legal/de seguridad obligatorio incumplido. | Se bloquea la operación afectada; no existe bypass por alta rápida o precio manual. | EN_VALIDACION |
| QA-28 | Reimportar el mismo CSV. | Sin duplicados ni cambios históricos indebidos. | PARCIAL |
| QA-29 | Corrección de duplicados con referencias históricas. | Simulación y migración preservan relaciones, saldos y trazabilidad. | PARCIAL |
| QA-30 | Conciliar discrepancia de una venta ya registrada. | No se duplica el descuento ni el movimiento. | PARCIAL |
| QA-31 | Anular/devolver una operación autorizada. | Movimientos compensatorios coherentes; historial intacto; política DP-39. | PARCIAL |
| QA-32 | Venta ordinaria sin cliente registrado, con requisitos aplicables cumplidos. | No exige crear cliente ficticio; tipo de precio explícito. | PARCIAL |
| QA-33 | Cliente registrado tiene un único tipo y se usan los tipos existentes. | Sin tipos paralelos ni múltiples asignaciones. | PENDIENTE |
| QA-34 | Mismo producto, presentación y tipo de cliente en dos puestos. | Mismo precio configurado. | PARCIAL |
| QA-35 | Presentación individual equivalente a un paquete; comprar la cantidad del paquete como piezas. | Precio unitario individual multiplicado por cantidad, sin sustituir por paquete; política de descuentos separada. | PARCIAL |
| QA-36 | Vendedor negocia precio existente para una venta, incluso con cliente especial. | La venta guarda el precio aplicado; el catálogo permanece intacto. | PARCIAL |
| QA-37 | Vendedor sin permiso para guardar precio permanente captura precio faltante. | Puede usarlo temporalmente si está autorizado; no cambia matriz permanente. | PARCIAL |
| QA-38 | Descuento de partida, de total, porcentaje, cantidad o bonificación autorizada. | Importe neto y auditoría correctos conforme a política aprobada; sin cambio de precio de catálogo. DP-34. | PENDIENTE |
| QA-39 | Dos cuentas/temporadas; el responsable abona a una cuenta identificada. | El abono afecta solo esa cuenta de temporada, sin aplicarse automáticamente a ventas u otras temporadas (RN-015). | PENDIENTE |
| QA-40 | Pago parcial de venta autorizada. | Registra cobro real y saldo exacto, sin marcar pagada. | PENDIENTE |
| QA-41 | Pago por transferencia confirmado conforme a política aplicable. | No se trata como efectivo recibido ni genera cambio de efectivo por sí solo. DP-36. | PENDIENTE |
| QA-42 | Venta en puesto sin apertura ni corte de caja implementados. | No se exige sesión de caja; pagos y cambio quedan auditados. | PARCIAL |
| QA-43 | Consulta de consignación por distribuidor. | Solo información propia; no se requiere módulo de reventa ni sus precios. | PARCIAL |
| QA-44 | Operación mixta con abono o descuento global. | Totales y obligaciones separados; abono a cuenta de temporada sin reparto automático entre ventas/modalidades. Distribución de descuentos sigue pendiente DP-34. | PENDIENTE |

Agregar casos de cada módulo no cubierto por esta matriz a su documentación y suite de pruebas. Incluir las condiciones exactas y los resultados observados, no solo una lista de pruebas que se pretende ejecutar.

**Clasificación auditada 2026-12-06:** PARCIAL indica evidencia automatizada o implementación acotada con criterios/canales pendientes; PENDIENTE indica flujo ausente o criterio aún no implementado, no una prueba ejecutada con éxito. QA-27 requiere validar requisitos legales concretos con el responsable. Evidencia y limitaciones: `docs/implementacion/AUD-03-funcionalidades.md`. No se ejecutaron ventas reales ni pruebas de hardware.

### 13.1. Prueba manual de operación antes de declarar el POS terminado

Simular una atención con varias partidas, al menos una búsqueda por familia, otra por alias, un producto ausente, una presentación faltante, un precio faltante y una existencia no registrada. Incluir una operación mixta con cobro y cambio. Verificar en la base de datos de prueba que exista una sola operación, cada partida correcta, obligaciones separadas, los movimientos necesarios y los pendientes de conciliación. Reimprimir el comprobante sin generar otra venta.

Medir tiempo y número de acciones para encontrar productos, agregarlos y cerrar la operación. Comparar con la línea base y registrar las fricciones. Como objetivo inicial de UX propuesto (no SLA contractual), buscar que agregar un producto existente con precio configurado requiera pocos pasos y que un alta rápida pueda resolverse en una sola pantalla. Ajustar el objetivo a las mediciones reales y a las validaciones indispensables. Probar web, app y iPad horizontal/vertical cuando haya dispositivos disponibles; indicar explícitamente los no comprobados.

## 14. Requisitos transversales de arquitectura y calidad

- Una sola fuente de verdad para reglas de precio, cobro, cantidades, permisos y estados. La UI puede calcular una vista preliminar; el servidor valida los importes y la persistencia.
- Mantener la arquitectura existente y separar responsabilidades de dominio, persistencia e interfaz conforme a sus convenciones. No crear microservicios ni abstraer cada operación sin una necesidad demostrada.
- Usar restricciones de base de datos, claves foráneas, índices, unicidad y transacciones donde correspondan. Adaptar migraciones a datos existentes, incluyendo compatibilidad y backfill verificable.
- Evitar modificaciones retroactivas a ventas, pagos o movimientos. Usar instantáneas comerciales e identificadores estables; ajustes posteriores mediante operaciones auditadas.
- Validar ubicación, puesto y ámbito de cada operación. El servidor debe verificar permisos incluso si la UI oculta una acción. Los controles legales y de seguridad existentes no se degradan.
- No almacenar ni imprimir información personal innecesaria; no incluir secretos, tokens, datos reales de clientes ni cantidades sensibles de inventario en los documentos de desarrollo.
- Mantener consistencia entre API y Flutter. Para cambios de contrato, documentar campos, errores, compatibilidad y estrategia de despliegue. Si un repositorio no está accesible, documentar el contrato pendiente sin afirmar que la otra aplicación fue integrada.
- Ejecutar herramientas de formato, análisis estático y pruebas según los scripts del proyecto. En Laravel y Flutter, utilizar las suites disponibles y añadir regresiones; no cambiar dependencias solo para seguir un ejemplo de este plan.
- El fallo de red no debe crear confirmaciones ficticias. Preservar el carrito cuando sea posible, informar que no hay confirmación del servidor y reintentar de forma idempotente. No introducir sincronización offline de operaciones reguladas sin requisitos explícitos y una evaluación de consistencia y seguridad.

## 15. Documentación obligatoria en cada implementación

**Ninguna tarea ni módulo se considera terminado sin documentación y actualización de este Markdown maestro.** Si una tarea solo modifica una parte del módulo, documentar esa parte y actualizar los diagramas consolidados que afecte. No generar diagramas falsos o genéricos desconectados del código.

### 15.1. Estructura propuesta del repositorio

Adaptar a la organización existente y mantener una ubicación canónica. Evitar copiar todo el plan en ambos repositorios; si se trabaja en repositorios separados, conservar referencias cruzadas y estado real de cada canal.

```text
PLAN_MAESTRO_PIROTECNIA_SAN_RAFAEL.md
docs/
  implementacion/
    00-auditoria.md
    M01-pos/
      README.md
      flujo.md
      clases.md
      casos-de-uso.md
      tareas/
        POS-02-busqueda.md
        POS-04-alta-rapida.md
        POS-07-cobro-y-cambio.md
    M02-catalogo/
      README.md
      flujo.md
      clases.md
      casos-de-uso.md
      tareas/
    M03-inventario/
    M04-accesibilidad/
    M05-consignacion/
    M06-permisos/
    M07-etiquetas/
    M08-entregas/
    M09-herramientas/
    M10-ia-inventario/
    M11-ia-eventos/
```

Cada carpeta de módulo debe contener, al terminar su primera tarea, un `README.md` con estado actual, alcance, decisiones, dependencias y enlaces; diagramas consolidados de flujo, clases y casos de uso; y documentos específicos de las tareas ejecutadas. No crear once carpetas vacías como sustituto de implementación. Los documentos se amplían incrementalmente.

### 15.2. Plantilla obligatoria por tarea

Crear `docs/implementacion/<modulo>/tareas/<ID>-<slug>.md` o la ruta equivalente ya existente. Completar con información real.

````markdown
# <ID> - <titulo de la tarea>

- Modulo:
- Estado: EN_CURSO | PARCIAL | EN_VALIDACION | BLOQUEADO | COMPLETADO
- Fecha de actualizacion:
- Repositorio/canales afectados:
- Dependencias:
- Referencia de commit o PR (si existe):

## 1. Problema y comportamiento anterior
Describir el problema reproducido y la evidencia.

## 2. Alcance implementado y fuera de alcance
Indicar que se hizo, que se reutilizo y que queda pendiente.

## 3. Reglas de negocio y criterios de aceptacion
- [ ] Criterio comprobable con resultado observado.

## 4. Cambios tecnicos reales
Archivos, clases, metodos, componentes, endpoints, tablas, migraciones,
relaciones, permisos, contratos y cambios de UI relevantes. Indicar las
rutas y nombres reales; no afirmar cambios no realizados.

## 5. Diagrama de flujo
```mermaid
flowchart TD
    A[Inicio] --> B[Accion implementada]
    B --> C{Validacion}
    C -- Correcta --> D[Resultado]
    C -- Incorrecta --> E[Error recuperable]
```

## 6. Diagrama de clases
```mermaid
classDiagram
    class ClaseRealA
    class ClaseRealB
    ClaseRealA --> ClaseRealB : relacion real
```

## 7. Diagrama de casos de uso
```mermaid
flowchart LR
    Actor[Actor autorizado]
    subgraph Modulo[Limite del modulo]
        UC([Caso de uso implementado])
    end
    Actor --> UC
```

## 8. Pruebas y evidencia
| Prueba | Comando/pasos | Resultado real |
| --- | --- | --- |
| <caso> | <comando o procedimiento reproducible> | <resultado> |

## 9. Migracion, compatibilidad y recuperacion
Plan de migracion y rollback cuando corresponda; restricciones de produccion.

## 10. Decisiones, riesgos y pendientes
Explicar alternativas, supuestos, bloqueos y deuda tecnica. Si no aplica,
indicarlo con una justificacion. No ocultar pruebas no ejecutadas.
````

Las clases de ejemplo y los nodos de flujo son marcadores; deben sustituirse por los elementos reales de la implementación. Si no se agregaron clases, diagramar las clases/componentes existentes afectados y sus relaciones; no inventar clases. Para diagramas de casos de uso, Mermaid `flowchart` es la convención inicial. Mantener la sintaxis renderizable y verificarla con las herramientas del repositorio cuando estén disponibles. Si un documento ya existe, actualizarlo en vez de duplicarlo.

### 15.3. Actualizar el MD principal después de cada tarea

En este mismo archivo, al terminar un incremento:

- Actualizar el estado de la tarea en su sección (y marcar checkbox solo si se completó). En las tablas sin checkbox, el estado tiene el mismo efecto.
- Actualizar el estado del módulo en la tabla 1.2 y, si procede, las fases de entrega. No eliminar tareas pendientes ni cambiar prioridades sin justificarlo.
- Actualizar los escenarios de QA realmente verificados y referenciar su evidencia.
- Agregar una entrada al historial de avances de la sección 16, con fecha, ID, estado, documento, pruebas y pendientes/bloqueos.
- Si se identifica una dependencia no contemplada, crear una tarea con ID estable y vincularla al módulo. No ampliar el alcance sin registrar la razón.
- Mantener los diagramas consolidados del módulo sincronizados con el código; si cambian las relaciones o el flujo, actualizar también el documento de tarea.

### 15.4. Definición de terminado (Definition of Done)

Una tarea es `COMPLETADO` solo si:

- [ ] Los criterios de aceptación se cumplen y el cambio funciona en los canales incluidos en su alcance.
- [ ] No hay bypass de autorización, requisitos legales/de seguridad ni incoherencias de inventario o dinero.
- [ ] Las migraciones y cambios de datos se revisaron sobre un entorno de prueba cuando correspondía.
- [ ] Las pruebas relevantes pasan; los fallos preexistentes o pruebas no ejecutadas están identificados y valorados. Si impiden demostrar el criterio, mantener `EN_VALIDACION` o `PARCIAL`.
- [ ] La UI maneja estados de carga, error, vacío y recuperación cuando corresponda.
- [ ] El documento de tarea y los tres tipos de diagramas requeridos representan la implementación real; el README del módulo se actualizó.
- [ ] El estado de la tarea, módulo, pruebas e historial de este archivo se actualizó.
- [ ] Se describen limitaciones, riesgos y decisiones, sin afirmar despliegue ni pruebas de hardware no realizadas.

## 16. Historial de avances

Agregar filas sin borrar el historial. La fila inicial no representa una implementación realizada.

| Fecha | Tarea | Estado | Evidencia/documento | Pruebas | Pendientes o decisiones |
| --- | --- | --- | --- | --- | --- |
| 2026-12-10 | M01 / POS-26–33 | EN_VALIDACION | [Mejoras de POS web/Flutter, valoración, dispositivos y solicitudes públicas](implementacion/M01-mejoras-pos-2026-12/IMPLEMENTACION.md); [12 diagramas](implementacion/M01-mejoras-pos-2026-12/DIAGRAMAS.md). | Ver [pruebas y evidencia](implementacion/M01-mejoras-pos-2026-12/PRUEBAS.md): regresión seleccionada PHP, Node, Flutter y recorrido HTTP real en Chrome. | Tres migraciones nuevas encontradas ya aplicadas y verificadas en MySQL local; sin datos sintéticos operativos ni despliegue productivo. Avisos por consulta periódica5s; hardware/Safari/MySQL concurrente y habilitación administrativa pendientes. |
| 2026-12-11 | POS-37 / edición de ventas y PDF | IMPLEMENTADO / EN_VALIDACION humana | Administrador corrige cliente, productos, cantidades, precios, descuento/impuestos y total; nota vigente y anterior, revisión/idempotencia e inventario con partidas preservadas. [Detalle](implementacion/M01-edicion-ventas/README.md). | 113 PHP/1239 aserciones, 40 Node; Chrome 4 tamaños, 6 capturas y 2 PDFs de una página renderizados; build/Pint/Blade/sintaxis/diff aprobados. | Migración aditiva solo local: conserva 5 ventas, 25 partidas, 5 recibos y 3 conciliaciones; no altera cobros ni catálogo. Relación con M03 por corrección de inventario. |
| 2026-12-11 | POS-36 / pedidos, venta y carritos | IMPLEMENTADO / EN_VALIDACION humana | Cierre mediante POS con venta confirmada y vínculo único, edición en una captura con auditoría, seguimiento privado sin datos personales. Carritos solo se conservan mediante check de administrador, desactivado por defecto; recuperación de cobros independiente. [Detalle](implementacion/M01-pedidos-venta-seguimiento/README.md). | 122 PHP/1189 aserciones, 37 Node, Chrome flujo nuevo con 10 capturas y regresiones POS/tienda; build/Pint/Blade/sintaxis/diff aprobados. | Migración aditiva de preferencia aplicada solo localmente: 3 registros conservados y 0 activados; sin despliegue ni modificación de importes históricos. |
| 2026-12-10 | POS-35 / atención de solicitudes públicas | IMPLEMENTADO / EN_VALIDACION humana | Modal reemplazado por bandeja y detalle dedicados; búsqueda, filtros, avisos leídos por usuario, responsables con selección por nombre y motivos de reasignación, checklist y acciones desde la máquina existente. [Documentación y capturas](implementacion/M01-solicitudes-ux/README.md). | 114 PHP/1097 aserciones, 35 Node; Chrome 4 tamaños/13 capturas y regresión POS completa; build/Pint/Blade/sintaxis/diff aprobados. | Sin nuevas tablas ni migraciones; 50 campos locales con posible daño de texto pendientes de cotejo; Safari/lectores de pantalla/dispositivos físicos y bloqueo simultáneo MySQL pendientes. |
| 2026-12-10 | POS-34 / publicación provisional | IMPLEMENTADO (verificación local) | Por instrucción del propietario, catálogo automático de productos principales activos y vendibles del POS, sin aprobación por producto; solo precios del tipo público existente, pendientes sin sustitución. Autorización de fotografías independiente. [Detalle](implementacion/M01-catalogo-tienda/README.md). | 20 PHP/221 aserciones, Pint y diff check aprobados; lectura local confirma 219 productos principales y tipo público ID 4. | Sin migraciones ni modificación de precios, inventario o históricos; no despliegue productivo. |
| 2026-12-10 | POS-34 / catálogo público | EN_VALIDACION | Tienda sin pasos numerados, carrito como icono, filtros comerciales por familias y nombres alternativos, carrito editable y formulario de solicitud separado. [Documentación](implementacion/M01-catalogo-tienda/README.md). |16 PHP/184 aserciones; Chrome en cuatro tamaños,15 capturas, filtros, navegación entre vistas y reintento de red con HTTP/CSRF reales; build/Pint/sintaxis aprobados. | Sin migraciones ni cambios históricos; aceptación humana y dispositivos físicos pendientes. |
| 2026-12-08 | PUB-08–11 / segunda iteración del CMS | COMPLETADO (alcance local automatizado) | Validaciones contextualizadas, borrador independiente, aprobación del servidor, historial recuperable y navegación lateral. [Diseño y diagramas](implementacion/sitio-web-publico/CMS_ITERACION_2.md). | 57 pruebas PHP / 696 aserciones; Chrome 15 escenarios en cinco tamaños emulados; build, Pint14 y comprobaciones JS aprobados. Ver PRUEBAS. | Sin despliegue productivo ni aprobación automática de contenidos; conservar publicación anterior. |
| 2026-12-06 | PLAN-INIT | POR_AUDITAR | Creación de plan maestro | No ejecutadas | Auditar repositorios y comenzar POS fase 1A. |
| 2026-12-06 | PLAN-R2 | POR_AUDITAR | Versión 2.0: RN-001–018 confirmadas, alcance MVP y decisiones pendientes. | No ejecutadas | No se modificó código; validar DP y avanzar tareas no bloqueadas. |
| 2026-12-06 | AUD-01/04/05; AUD-02/03 | PARCIAL | `docs/implementacion/00-auditoria.md`; web/app y reparación CSV existentes inspeccionados, consulta de tipos reales solo lectura. | Base: 39 pruebas / 345 aserciones; suite final: 400 pruebas / 3963 aserciones con PHP 512 MB. | Auditoría integral de otros módulos/datos y canales físicos pendiente. |
| 2026-12-06 | POS-04-WEB; POS-04/CAT-01 | COMPLETADO web / PARCIAL global | `docs/implementacion/M01-pos/tareas/POS-04-alta-rapida.md`; alta contextual, candidatos, presentación, permisos e idempotencia. | 6 regresiones PHP, 12 Node; Chrome con HTTP simulado en tableta y móvil; build y Pint aprobados. | Falta alta Flutter, recuperación durable de carrito y bandeja administrativa; no se desplegó. |
| 2026-12-06 | RN-001-ACLARACION | COMPLETADO | Propietario confirma que los cinco nombres eran ejemplos; tipos e IDs reales vienen de `client_types`. Auditoría actualizada. | Consulta local de IDs/nombres, sin modificaciones. | No remapear IDs ni imponer cinco tipos; DP-01 solo consulta gestión dinámica. |
| 2026-12-06 | AUD-02 / AUD-03 | COMPLETADO | `docs/implementacion/AUD-02-dominio-y-datos.md`, `AUD-03-funcionalidades.md` y `evidencia/`: dominio/datos reales anonimizados y once módulos clasificados. | 400 PHP / 3963 aserciones; 209 Flutter; 18 Node; 140 tablas inventariadas, 111 inspeccionadas, 262 FK; 522 rutas pertinentes. | Sin migraciones pendientes al cierre: familias/alias recuperaron lectura entre capturas sin intervención de la auditoría. Borradores aún sin presenter. Matriz cliente/precio, modalidades POS, etiquetas/NFC/IA eventos pendientes. Sin cambios funcionales ni escritura en base real. |
| 2026-12-06 | POS-03/04/05/06/07/10/16; ACL mínimo | EN_VALIDACION / PARCIAL M01 | `docs/implementacion/M01-pos/tareas/POS-03-carrito-persistente.md`, `POS-05-precios-por-tipo.md`, `POS-06-confirmacion-fisica.md`; web/app, borrador/pago recuperables, matriz real, permisos específicos y confirmación física. | Laravel, Flutter, Node y Chrome; resultados consolidados en README M01. | Migraciones 2026_12_13 aplicadas en MySQL local con respaldo cifrado verificado. Faltan modalidades mixtas, cliente registrado, integración de abonos al carrito, transferencias, descuentos y hardware. |
| 2026-12-06 | RN-015/019/020; DP-15A | REQUISITOS CONFIRMADOS | Propietario: crédito sin límite comercial, abonos sin comprobantes a cuenta de temporada del responsable; conciliación al cierre con devoluciones y abonos para saldo/dinero a favor. Sustituye aplicación obligatoria por venta. | Decisiones registradas, no se afirma integración financiera nueva. | Implementar cuenta/temporada y su cierre sin aplicar dinero a otra cuenta ni confundir consignación con cobro. |
| 2026-12-06 | POS-19 / CON-04 | PARCIAL | Cuenta comercial de temporada del responsable, abonos sin evidencia ni reparto por venta, reversión y proyección de dinero a favor en web/Flutter. Ver CON-04-cuenta-temporada.md. | Laravel 414 pruebas, Flutter 216, Node 21; Chrome móvil/tableta y análisis aprobados. Migración local respaldada sin operaciones nuevas. | Falta integrar al carrito mixto y liquidación definitiva; no desplegado a producción. |

| 2026-12-06 | POS-08/09/15/18/19/20; CAT-02/07 | EN_VALIDACION / módulos PARCIAL | Cierre general por importes, descuentos administrativos, contacto/reimpresión, cuenta anual y matriz de precios; documentos y evidencia M01-M02. | 430 PHP / 4349 aserciones; 219 Flutter; 25 Node; Chrome móvil POS 146 y matriz 6 aserciones. | Hardware, empaques abiertos y procedimientos regulados pendientes; sin despliegue. |

| 2026-12-06 | Temporada automática y selección de tipo | EN_VALIDACION | Inicio anual automático, POS sin selector de temporada, responsable separado; reparación aditiva de columna de precios. Evidencia M01-temporada-automatica.json. | Suite PHP 434/4386, regresión final 58/753; Flutter POS/comercial 102, regresión final POS 66; Node 27; MySQL cinco tipos reales aprobado. | Sin despliegue ni operaciones de venta/abono de prueba en base local; hardware pendiente. |

| 2026-12-06 | M03 / INV-01–08 | EN_VALIDACION / módulo PARCIAL | Estados de registro y pendientes, alertas y trazabilidad documental web/app; README M03 y evidencia M03-validacion.json. | 438 PHP/4441 aserciones; 127 Flutter del alcance; 29 Node; Chrome móvil 22 aserciones; build y análisis aprobados. | Sin escrituras de negocio MySQL; equivalencias, revisión especial, hardware y concurrencia MySQL pendientes. |

| 2026-12-06 | M02 / CAT-09–15, CAT-01/02/03/07 | EN_VALIDACION | Wizard y edición dedicada, componentes, borradores privados, concurrencia por sección, fotografías e historial; documento CAT-09 y evidencia M02-autoria-productos.json. | Laravel, Node y Chrome móvil/escritorio aprobados según evidencia; POS e inventario existentes cubiertos por suite completa. | Sin despliegue; validación humana/dispositivos y pendientes globales de M02 permanecen. |

| 2026-12-06 | M02 / CAT-16–21 | EN_VALIDACION | Tabla compacta, preferencias por usuario, accesos a ficha, lotes autorizados y salidas de selección; documento CAT-16 y evidencia M02-tabla-administrativa.json. | PHP, Node, Chrome y lectura MySQL local según evidencia. | Sin migraciones ni despliegue; aceptación humana y prueba física de etiquetas pendientes. |
| 2026-12-06 | M02 / CAT-22–25 | EN_VALIDACION | Matriz compartida, navegación por teclado, selector móvil, guardado único y auditoría de tipos reales. | PHP, Node, Chrome y lectura MySQL local según evidencia M02-matriz-editable.json. | Sin migraciones ni despliegue; aceptación humana y dispositivos físicos pendientes. |
| 2026-12-06 | M02 / CAT-26–31 | EN_VALIDACION | Secciones independientes, familias compactas, selección masiva, revisión auditada y CSV con previsualización. | PHP, Node, Chrome, comparación visual y migración local respaldada según evidencia. | Sin despliegue; aceptación humana pendiente. |
| 2026-12-06 | M02 / CAT-32–37 | EN_VALIDACION | Segunda iteración compacta: encabezado, indicadores canónicos, herramientas contextuales, tabla y pie único. | PHP, Node, Chrome, métricas 1280×800 y MySQL de solo lectura según evidencia. | Sin migraciones ni despliegue; aceptación humana pendiente. |
| 2026-12-07 | M02 / CAT-38 | EN_VALIDACION | Grupo de venta masivo con permisos y concurrencia; familias sustituyen categoría en los controles del catálogo. | PHP, Node y Chrome según evidencia M02-grupo-venta-masivo.json. | Sin migraciones ni remediaciones de datos; aceptación humana pendiente. |

| 2026-12-06 | M01 / POS-23–24; M04 / ACC-07 | EN_VALIDACION web / módulos PARCIAL | Encabezado compacto, contexto operativo, filtros a demanda, carrito por orientación, cuatro densidades y tarjetas sin huecos de foto; documento POS-23 y evidencia M01-M04-distribucion-pos.json. | PHP, Node y Chrome; comparación de espacio y filas, teclado y rotación según evidencia. | Sin cambios de dominio, datos productivos ni Flutter; aceptación humana y hardware pendientes; sin despliegue. |
| 2026-12-07 | NAV-01–05 / M06-M04 | EN_VALIDACION | Menú por permisos efectivos con POS prioritario, tres modos, preferencias y foco móvil; Configuración en seis grupos y directorio compartido. [Arquitectura, rutas, permisos y diagramas](implementacion/M06-permisos/navegacion/README.md); [capturas](implementacion/evidencia/M06-navegacion/README.md). | 478 PHP / 4929 aserciones; 51 Node; build y Pint; Chrome escritorio, iPad vertical/horizontal y teléfono; regresiones de Productos/Inventario. | Sin migraciones ni cambios de permisos/reglas/datos; no se generan módulos ficticios. Pendientes aceptación humana, lector de pantalla y Safari/dispositivos físicos. Restricciones heredadas de Empleados y de controladores de catálogo documentadas. |
| 2026-12-07 | CAT-39 / POS-25 | EN_VALIDACION | Vinculación revisada de precios existentes al tipo elegido; Público predeterminado resuelto desde la base en POS web/Flutter. [Documentación y diagramas](implementacion/M02-catalogo/tareas/CAT-39-vincular-precios-publico.md). | 484 PHP / 4981 aserciones; 53 Node; 90 Flutter POS y análisis; Chrome 34 aserciones matriz y 30 POS; build/Pint aprobados. | Sin migraciones ni copia masiva en la base real: el administrador selecciona y confirma en la herramienta. Aceptación humana y dispositivos físicos pendientes. |
| 2026-12-07 | M03 / INV-09–11 | EN_VALIDACION | Consulta compacta de existencias, siete superficies existentes, desglose y operaciones por permisos; resumen bajo demanda y ubicación efectiva para almacenes restringidos. [Arquitectura y diagramas](implementacion/M03-inventario/tareas/INV-09-interfaz-compacta.md), [capturas](implementacion/evidencia/M03-interfaz-compacta/README.md). | 488 PHP / 5024 aserciones; 55 Node; Chrome en escritorio/tablet/teléfono, roles de lectura/almacén y regresión del catálogo; build y Pint aprobados. | Sin migraciones ni cambios de reglas, saldos, reservas o precios. Aceptación de operadores, lector de pantalla y hardware pendientes. |
| 2026-12-07 | M03 / INV-12–15 | EN_VALIDACION | Compras compactas, ficha dedicada, revisión documental PDF y recepción física explícita; auditoría de históricos sin modificar datos. [Detalle](implementacion/M03-inventario/tareas/INV-12-compras-recepciones.md). | 493 PHP/5106 aserciones y 58 Node; Chrome responsive y teclado; build aprobado. | Aceptación humana, Safari/iPad físico y lector pendientes; M03 sigue PARCIAL. |
| 2026-12-07 | M02 / CAT-40–43 | EN_VALIDACION | Presentación única sobre identidad física original, configuración progresiva, precios adaptativos y diagnóstico previo con estrategia reversible. [Detalle](implementacion/M02-catalogo/tareas/CAT-40-presentacion-unica.md). | 500 PHP/5172 aserciones, 64 Node; Chrome cero/una/múltiples y regresiones de wizard/edición; build y Pint aprobados. | Sin migraciones ni regularización masiva; equivalencias desconocidas, aceptación humana y dispositivos físicos pendientes. |


| 2026-12-07 | PUB-01–07 / sitio público institucional | EN_VALIDACION | Auditoría de landing/legales/catálogo y arquitectura editorial separada; [documentación](implementacion/sitio-web-publico/AUDITORIA_INICIAL.md), [navegación/diagramas](implementacion/sitio-web-publico/ARQUITECTURA_DE_NAVEGACION.md). | 47 pruebas PHP / 585 aserciones aprobadas (CMS 13/78 incluidas), build con Vite instalado5.4.21 aprobado; Chrome público vacío/multimedia en cinco tamaños y editor CMS en dos, WebM/filtros/rotación/teclado/reflow320 aprobados; Pint13, nodecheck2JS y diffcheck aprobados. Alcance automatizado completado; aceptación humana/física pendiente. Ver PRUEBAS.md. | Contacto institucional 3121034666 confirmado; medios se cargarán por panel. Dirección/correo/horarios, derechos, documentos legales y publicación productiva pendientes; sin datos operativos públicos. |

## 17. Instrucción inicial para Codex

Comienza ahora por AUD-01 a AUD-05 y, con lo que encuentres, ejecuta el primer incremento del POS. No te limites a devolver un plan: este archivo ya define el plan. Identifica las funcionalidades existentes y reutilízalas; evita implementar dos veces lo mismo.

El primer objetivo demostrable es que una venta pagada realista de prueba pueda iniciarse, encontrar o crear rápidamente un producto y su presentación, resolver el precio por tipo de cliente, manejar una existencia administrativa incompleta con confirmación autorizada, agregar al carrito, recibir dinero, calcular cambio y confirmar la operación sin doble registro. Deja la documentación de cada tarea y actualiza el estado aquí mismo. Si existe un bloqueo de seguridad, legalidad, infraestructura o datos que no puedas resolver, documenta la causa y continúa por las tareas independientes, sin falsear resultados.

En las siguientes ejecuciones, consulta las reglas confirmadas RN-001–020 y la sección 18. No implementes POS-21 ni POS-22 en el MVP; conserva el alcance de consignación de la empresa. No inventes decisiones faltantes. Lee este Markdown actualizado, retoma la siguiente tarea de mayor prioridad y repite el ciclo de implementación, pruebas y documentación. Al finalizar cada ejecución, resume cambios reales, archivos, pruebas, estado de las tareas, bloqueos y siguiente paso recomendado.

## 18. Registro de decisiones pendientes de negocio y preguntas abiertas

Las respuestas del propietario de la primera ronda están incorporadas en RN-001–018. Las preguntas siguientes no han sido respondidas. No son requisitos aprobados ni una orden de implementar las alternativas. Mantener los IDs estables; cuando el propietario responda, agregar regla confirmada, fecha y efecto en tareas/QA. No confundir el estado de decisión con el estado de implementación. Se puede reutilizar una regla existente comprobada, documentando su procedencia y solicitando validación si contradice o amplía las decisiones confirmadas.

| ID | Pregunta abierta | Impacto | Estado |
| --- | --- | --- | --- |
| DP-01 | ¿Los tipos de cliente pueden crearse dinámicamente desde el panel o basta el catálogo vigente de la base de datos? | M02/M06 | PENDIENTE_RESPUESTA |
| DP-02 | ¿Cuál es el tipo predeterminado para una venta ordinaria sin cliente? ¿Qué datos de identificación exige cada modalidad según las reglas aplicables? | POS-05/15, ACL | PENDIENTE_RESPUESTA |
| DP-03 | ¿Se permite cambiar temporalmente el tipo de precio de un cliente registrado para una venta, sin cambiar su único tipo persistente? | POS-05, QA-08 | PENDIENTE_RESPUESTA |
| DP-26 | ¿Control de existencias en unidad base o por presentación independiente? ¿Cómo contabilizar empaques abiertos y conversiones? La equivalencia de cantidad y el precio por presentación ya están confirmados. | M02/M03, POS-17 | PENDIENTE_RESPUESTA |
| DP-27 | ¿Inventario independiente por puesto/almacén? ¿Cómo se controlan las transferencias autorizadas? | M03/M05 | PENDIENTE_RESPUESTA |
| DP-28 | ¿Saldo negativo temporal, discrepancia separada o ajuste autorizado desde POS? No crear existencias ficticias. | POS-06, INV-04 | PENDIENTE_RESPUESTA |
| DP-29 | ¿Cuáles son los datos e identificación obligatoria para crédito y consignación? No crear obligaciones anónimas. | POS-08/09, M05/M06 | PENDIENTE_RESPUESTA |
| DP-30 | Crédito sin límite comercial confirmado (RN-019, 2026-12-06). Identificación, autorización y condiciones de vencimiento/alertas específicas aún deben definirse o reutilizarse con evidencia del flujo comercial vigente. | POS-08, ACL-02 | PARCIAL_RESPONDIDA |
| DP-31 | Conciliación anual implementada: cierre con permiso finance, sin pendientes ni diferencias financieras; instantánea final y ajuste de liquidación, sin inventar dinero cobrado. | POS-09, M05 | EN_VALIDACION |
| DP-15A | Resuelto por propietario 2026-12-06: abono a cuenta de temporada del responsable, sin aplicación obligatoria por venta ni reparto automático entre modalidades. Sustituye el supuesto anterior de prioridad entre obligaciones. | POS-08/09/19, QA-44 | RESUELTA |
| DP-32 | Abonos integrados al POS y cuenta anual, con recuperación por UUID; sin aplicación por venta. | POS-19 | EN_VALIDACION |
| DP-33 | ¿Límite de precio manual temporal, precio mínimo, venta por debajo del costo y permisos? | POS-16, ACL-02 | PENDIENTE_RESPUESTA |
| DP-34 | Propietario confirma solo administrador, hasta 100%, acumulación y reparto proporcional exacto; captura general de venta. | POS-18, QA-38/44 | RESUELTA |
| DP-35 | Propietario confirma efectivo y transferencia combinados en un cobro. | POS-20 | RESUELTA |
| DP-36 | Transferencia registrada suficiente, comprobante opcional tanto en cobro como abono. | POS-19/20 | RESUELTA |
| DP-37 | ¿Varios carritos abiertos y recuperación de ventas suspendidas? | POS-03 | PENDIENTE_RESPUESTA |
| DP-38 | ¿Solo conservar borrador al perder internet o evaluar una operación offline? No emitir confirmación ficticia sin autorización y consistencia. | POS-10/12 | PENDIENTE_RESPUESTA |
| DP-39 | ¿Quién autoriza cancelaciones/devoluciones, qué plazos y motivos aplican? | POS-13, M03/M05 | PENDIENTE_RESPUESTA |
| DP-40 | ¿Documentos del MVP (ticket, abono, crédito, consignación, estado de cuenta, devolución, cotización, CFDI) y canales (impresión, PDF, envío)? | POS-11, M05 | PENDIENTE_RESPUESTA |
| DP-17A | ¿Otros movimientos de dinero (gastos, retiros, depósitos) en una fase futura de caja? Apertura/corte ya diferidos; no ampliar el MVP sin aprobación. | POS-21 | DIFERIDO |
| DP-24 | ¿Quién autoriza cambios de reservas de eventos y cómo se notifica al encargado? | INV-06, M08 | PENDIENTE_RESPUESTA |
| DP-25 | ¿Qué reportes y métricas administrativas son imprescindibles del MVP? No confundir ventas, cobros, obligaciones y consignaciones. | M01/M03/M05 | PENDIENTE_RESPUESTA |

### 18.1. Decisiones técnicas aún sujetas a auditoría

- La separación de modalidad comercial, método de pago, instantánea del precio y obligaciones es una propuesta de diseño compatible con los requisitos confirmados; adaptar nombres al esquema real sin duplicar catálogos ni crear cuentas ficticias.
- Los modelos de descuentos, abonos y clases Mermaid de referencia son conceptuales; documentar las clases implementadas, no asumir que las tablas ya existen.
- Descuentos generales, pagos mixtos y temporada anual tienen respuesta explícita e implementación. Mantener pendientes las equivalencias de empaques abiertos, autorizaciones especiales y demás decisiones no contestadas; no inferir aprobación.
- Conservar controles legales, de seguridad, trazabilidad y autorización. Eliminar bloqueos administrativos innecesarios no autoriza omitirlos. No asumir que una mercancía no identificada o no verificada puede entregarse.
- Los tickets térmicos, iPad, lector NFC y demás hardware no se han comprobado. Probar y documentar limitaciones.
- Mantener Mermaid y las tres clases de diagramas requeridas por cada tarea; adaptar rutas a las convenciones del repositorio tras auditoría.
- M11 conserva propuestas comerciales conceptuales con revisión humana. No automatizar instrucciones técnicas ni determinaciones de uso de materiales regulados.

### 18.2. Instrucción de seguimiento de requerimientos

Al recibir nuevas respuestas, modificar las reglas de negocio afectadas, resolver los IDs DP correspondientes, revisar criterios de aceptación y dependencias, actualizar las secciones afectadas y agregar una entrada a la sección 16. Las decisiones no aprobadas no se marcan resueltas. La decisión de alcance RN-016 excluye reventa propia de distribuidores; RN-017/018 difieren caja, pero no excluyen registrar pagos y cambios. No reintroducir estas funcionalidades como requisitos obligatorios del MVP sin aprobación explícita.


## 19. Sitio web público institucional — incremento transversal (2026-12-07)

**Encargo explícito del propietario:** auditar y rediseñar el sitio público existente, con administración editorial y sin modificar innecesariamente el ERP ni divulgar información operativa. Este incremento no añade un módulo M12 ni cambia las prioridades/estados globales M01–M11. Reutiliza autenticación, `settings.manage`, auditoría, Blade y Vite. [Auditoría](implementacion/sitio-web-publico/AUDITORIA_INICIAL.md), [arquitectura y diagramas](implementacion/sitio-web-publico/ARQUITECTURA_DE_NAVEGACION.md), [sistema visual](implementacion/sitio-web-publico/DESIGN_SYSTEM_WEB.md), [contenido](implementacion/sitio-web-publico/CONTENIDO_PUBLICO.md), [SEO](implementacion/sitio-web-publico/SEO_Y_RENDIMIENTO.md), [pruebas](implementacion/sitio-web-publico/PRUEBAS.md), [pendientes](implementacion/sitio-web-publico/PENDIENTES.md).

| ID | Tarea verificable | Dependencias | Estado |
| --- | --- | --- | --- |
| PUB-01 | Auditar rutas públicas, Blade/Livewire, legales, paquetes, calendario, catálogo y recursos; contrastar datos provisionales y separación del panel. | Plan/README, fuentes actuales y sitio publicado | COMPLETADO |
| PUB-02 | Rediseñar portada y siete destinos institucionales, navegación compatible, responsive/teclado/movimiento reducido y contenido sin afirmaciones no verificadas. | PUB-01, identidad existente | EN_VALIDACION |
| PUB-03 | CMS editorial separado: ajustes, medios, galería, eventos públicos, testimonios, FAQ, contacto, horarios, legales, redes y SEO; permisos, publicación y auditoría. | PUB-01, settings.manage/AuditService, esquema aditivo | EN_VALIDACION |
| PUB-04 | Medios autorizados con MIME/alt/evidencia, disco privado y entrega pública solo de publicaciones; sin copiar adjuntos/eventos privados. | PUB-03, autorización editorial | EN_VALIDACION |
| PUB-05 | Metadatos/canonical/OG, imagen de compartir, sitemap/robots y legales compatibles; retirar catálogo PDF/mapa/fechas falsas. | PUB-02–04, dominio/contacto confirmado | EN_VALIDACION |
| PUB-06 | Alcance automatizado local: 47 PHP/585 aserciones, build, Pint13, nodecheck2JS, diffcheck; capturas públicas vacío/multimedia en cinco viewports y CMS en dos, WebM/filtros/rotación/teclado/reflow320. No certifica zoom real ni hardware. | PUB-02–05 | COMPLETADO |
| PUB-07 | Completar contenido oficial y aprobación de medios/legales; validar despliegue/dispositivos y rendimiento real. | Respuestas/documentos/derechos del propietario, despliegue autorizado | PENDIENTE |
| PUB-08 | Diagnóstico P0 y validación por sección/campo, resumen enlazado, obligatoriedad consistente y ausencia de errores de otras secciones. | PUB-03; reproducción del mensaje reportado | COMPLETADO |
| PUB-09 | Copia de trabajo/publicación independientes, aprobación servidor, evidencia específica, revisiones inmutables, recuperación y retiro explícitos. | Migración aditiva de versionado; settings.manage/AuditService | COMPLETADO |
| PUB-10 | Navegación interna Contenido/Configuración, acciones persistentes, previsualización y guardado antes de salir, adaptación móvil/rotación. | PUB-08–09; sistema visual existente | COMPLETADO |
| PUB-11 | Pruebas de flujos/seguridad/migración y capturas comparativas; documentación con cinco diagramas. | PUB-08–10; fixtures aislados | COMPLETADO |
| PUB-12 | Auditar plataforma integrada, relaciones heredadas, permisos y fases; no duplicar clientes/eventos/contratos. | Encargo 2026-12-11; confirmaciones del propietario | COMPLETADO |
| PUB-13 | Extender CMS con historia, misión, visión, valores, departamentos, horarios estacionales, establecimientos y afirmaciones verificadas; preparación repetible de borradores. | CMS versionado; datos del propietario; revisión editorial | IMPLEMENTADO / EN_VALIDACION editorial |
| PUB-14 | Solicitudes profesionales cifradas, consentimiento, idempotencia, bandeja paginada, revisión por versión y seguimiento privado; vincular entidades existentes. | events.manage; no crear operaciones automáticamente | COMPLETADO (alcance técnico local) |
| PUB-15 | Calendario público de disponibilidad revisada, sin datos operativos ni reservas automáticas. | Confirmación del propietario; settings.manage y auditoría | COMPLETADO (alcance técnico local) |
| PUB-16 | Portal autenticado, vínculo administrativo cuenta/cliente, concesión y revocación de eventos y PDF canónico con autorización por recurso. | Login existente; concesiones explícitas; cliente activo | COMPLETADO (alcance técnico local) |
| PUB-17 | Estadísticas diarias agregadas sin IP/cookies/PII; filtros de privacidad; panel de últimos 30 días. | Métricas atómicas; settings.manage | COMPLETADO (alcance técnico local) |
| PUB-18 | Regresión de autorización/CMS/catálogo/navegación, pruebas visuales, diagramas y guía de despliegue. | PUB-12–17; base sintética y revisión local del esquema | COMPLETADO (alcance automatizado local) |

**Decisiones de contenido:** el propietario confirmó `3121034666` para contacto institucional; dirección, correo y horarios no confirmados permanecen ocultos. Las fotografías/videos se cargarán desde el panel y no se consideran autorizadas las imágenes actuales por defecto. No inventar historia, años, certificaciones, testimonios, alianzas ni disponibilidad. La consulta de un evento operacional no constituye autorización de publicación.

**Validación actual:** alcance automatizado PUB-06 COMPLETADO; incremento global EN_VALIDACION. La migración aditiva del CMS se aplicó únicamente en MySQL local verificado y la tabla quedó vacía; no se ejecutaron migraciones ni cargas oficiales en producción. PUB-07 continúa PENDIENTE por contenido/aprobación editorial, dispositivos/lector/zoom real, despliegue y medición de rendimiento.

**Aceptación:** el visitante navega sin desbordamientos y solo ve contenido editorial publicado; un borrador/medio archivado no puede consultarse públicamente; gestionar exige permiso efectivo en servidor. Las rutas de contratos por token conservan sus controles y no van al sitemap. No se implementa compra, pago ni reserva pública de mercancía regulada. La migración no importa datos de muestra ni modifica historias/precios/existencias. No marcar terminado el incremento por tener capturas si faltan revisión editorial, pruebas o los canales obligatorios.

**Iteración CMS 2 (2026-12-08):** PUB-08–11 completadas en implementación y verificación automatizada local (57 PHP/696 aserciones y 15 escenarios Chrome/5 tamaños emulados). ver [CMS_ITERACION_2](implementacion/sitio-web-publico/CMS_ITERACION_2.md). Se conserva el contenido público mientras se edita; aprobar y publicar son acciones diferentes. El usuario y fechas se registran en servidor. El historial original no se elimina y la recuperación crea un borrador sin autorización reutilizada. La revisión del esquema local confirmó el versionado ya aplicado y dos revisiones reconstruidas, sin publicación de datos de prueba. El incremento público global continúa EN_VALIDACION/PUB-07 PENDIENTE por aceptación editorial y productiva.


**Plataforma pública y portal (2026-12-11):** [arquitectura, auditoría y diagramas](implementacion/plataforma-publica/ARQUITECTURA.md); [uso, permisos, criterios y despliegue](implementacion/plataforma-publica/USO_Y_PRUEBAS.md); [resultados verificables](implementacion/plataforma-publica/VERIFICACION.json). El propietario confirmó vínculos de clientes por administrador y disponibilidad exclusivamente revisada, sin publicar datos operativos. Las solicitudes profesionales se enlazan a eventos/clientes existentes y no generan contratos, cobros o reservas. Se conserva el catálogo y seguimiento de productos previamente implementados. Historia desde 2007, permiso 2610, dirección, horarios y contactos departamentales suministrados por el propietario se preparan como borradores auditados; no se publican sin revisión. Correo y días habituales permanecen pendientes; Instagram completo confirmado en el archivo raíz: `https://www.instagram.com/pir0tecniasanrafael20225`. El esquema aditivo se encontró ya aplicado en MySQL local, sin cambios históricos. Incremento global EN_VALIDACION editorial/productiva; no se realizó despliegue en producción.


**PUB-19 / usabilidad pública (2026-12-11): COMPLETADO en implementación y verificación local.** Contacto WhatsApp visible en portada y accesos destacados a catálogo, solicitud de eventos, fechas y cuenta; paginación pública independiente de Tailwind administrativo y panel derecho de filtros por precio público/tipo de producto sin etiquetas administrativas. 79 PHP/919 aserciones; Chrome tienda en cuatro tamaños y landing en cinco con reflow320, más paginación real con 27 productos. [Documentación y capturas](implementacion/plataforma-publica/catalogo-filtros/README.md). Sin cambios de datos históricos, nuevas migraciones ni despliegue productivo.


### Sitio público y portal — conciliación del archivo completo (2026-12-11)

El archivo raíz `# Pirotecnia San Rafael — Public Website.md` contiene 764 líneas y 22 apartados. Es la fuente vigente; sustituye las políticas provisionales incompatibles del alcance parcial: la disponibilidad se calcula con Event confirmados y admite excepciones revisadas; el catálogo regulado es informativo y no permite solicitudes de adquisición. Se conserva todo el historial del POS, solicitudes, precios y movimientos existentes.

| ID | Tarea | Estado |
| --- | --- | --- |
| PUB-20 | Auditoría de brechas, versiones y reutilización de entidades canónicas | IMPLEMENTADO; auditoría documentada |
| PUB-21 | CMS completo, 28 borradores, servicios, colaboradores, logotipo oficial, orden y programación/vigencia | IMPLEMENTADO Y PROBADO LOCALMENTE; publicación editorial pendiente |
| PUB-22 | Calendario automático agregado con excepciones y vista previa; solicitud completa y fotos privadas | IMPLEMENTADO Y PROBADO LOCALMENTE |
| PUB-23 | Asignación, historial, vencimiento/reactivación, propuestas existentes y aceptación sin confirmar/cobrar | IMPLEMENTADO Y PROBADO LOCALMENTE |
| PUB-24 | OTP temporal y limitado, registro general, correo verificado, recuperación y vínculos históricos explícitos | IMPLEMENTADO Y PROBADO LOCALMENTE; transporte real pendiente |
| PUB-25 | Once secciones de portal, saldos canónicos de lectura, cambios y clasificaciones sujetos a autorización, evaluaciones | IMPLEMENTADO Y PROBADO LOCALMENTE |
| PUB-26 | Notificaciones persistentes/push existente, recordatorios y Comunidad con aprobación individual y preferencias | IMPLEMENTADO; entrega operativa real pendiente |
| CAT-46 / PUB-27 | Publicación informativa del catálogo: vigencias, tipos ocultos, descripciones/fotos aprobadas y bloqueo de regulados en servidor/carritos | IMPLEMENTADO Y PROBADO LOCALMENTE; revisión de publicaciones reales pendiente |
| PUB-28 | GA4 desactivado por defecto con privacidad/consentimiento, SEO público y exclusión de rutas privadas | IMPLEMENTADO; propiedad y validación productiva pendientes |
| PUB-29 | Regresión general, pruebas responsive, evidencia, permisos, contratos HTTP y nueve diagramas exigidos | Resultados locales documentados; aceptación editorial/productiva EN VALIDACIÓN |

Documentación vigente: [análisis de brechas](implementacion/plataforma-publica/ANALISIS_PROMPT_COMPLETO.md), [implementación funcional y técnica](implementacion/plataforma-publica/prompt-completo/IMPLEMENTACION.md), [diagramas](implementacion/plataforma-publica/prompt-completo/DIAGRAMAS.md), [verificación](implementacion/plataforma-publica/prompt-completo/VERIFICACION.json). Las migraciones 29 y 30 se aplicaron solamente a MySQL local comprobado; no hubo carga de datos de negocio ni publicación automática. La documentación anterior se conserva como antecedente y no demuestra el cumplimiento del prompt completo.

Pendientes de operación: medios y evidencias autorizados, días/correo institucional, decisión sobre anticipo obligatorio, configuración SMTP/colas/Firebase, GA4 y aviso aprobado, prueba con lector de pantalla/dispositivos físicos y despliegue. Se documentó la diferencia heredada de descuentos entre detalle y contrato sin recalcular historia. El incremento global continúa EN VALIDACIÓN editorial/productiva.

**Cierre de validación local PUB-20–29:** suite completa 616 pruebas / 6,318 aserciones, sin fallos; revisión adicional de texto público 7 pruebas / 71 aserciones. Chrome: 60 pantallas del sitio/portal, 21 capturas del flujo de ofertas no reguladas, 4 de paginación y 4 del catálogo regulado informativo (89 capturas). Compilación y Blade correctos. Pendientes editoriales y productivos conservados explícitamente; no se realizó despliegue.

**PUB-30 / navegación pública unificada (2026-12-11): IMPLEMENTADO Y PROBADO LOCALMENTE.** Un componente para portada, catálogo, eventos, cuenta, legales y seguimiento; navegación móvil compartida y carrito contextual. Los enlaces a secciones funcionan desde cualquier página. El historial del catálogo evita recargar al alternar entre productos y carrito. Validación PHP: 97 pruebas / 942 aserciones; navegación y carrito responsive con datos sintéticos. [Diseño, integración y evidencias](implementacion/plataforma-publica/navegacion-unificada/README.md). Sin nuevas rutas, migraciones ni cambios de negocio.

**PUB-31 / logo transparente y calendario público (2026-12-11): IMPLEMENTADO Y PROBADO LOCALMENTE.** Logo sin fondo negro en el encabezado compartido. Disponibilidad mensual de lunes a domingo, navegación, selector de mes, indicador de hoy, leyenda y adaptación móvil conservando siete columnas. Mantiene reglas de disponibilidad, privacidad y solicitud sin reserva automática. Validación: 36 pruebas PHP / 333 aserciones y ocho escenarios visuales Chrome en cuatro tamaños, claro/oscuro. [Documentación y capturas](implementacion/plataforma-publica/logo-calendario/README.md).

**PUB-32 / vista previa con diseño real (2026-12-11): IMPLEMENTADO Y PROBADO LOCALMENTE.** La vista previa reutiliza la landing actual y sustituye solo la sección seleccionada, conservando las demás publicaciones; legales reutiliza su vista pública. Franja privada, medios administrativos autorizados, revisiones históricas y borradores incompletos. No modifica el diseño público ni publica automáticamente. Validación: 71 pruebas / 692 aserciones y ocho comparaciones visuales responsive. [Documentación y capturas](implementacion/plataforma-publica/vista-previa-real/README.md).

**PUB-33 / redirección temporal del catálogo (2026-12-12): IMPLEMENTADO Y PROBADO LOCALMENTE, PENDIENTE DE DESPLIEGUE.** Al deshabilitar el catálogo, el controlador respondía 301 hacia `/#eventos`; esa redirección permanente podía conservarse en el navegador después de habilitarlo. Se sustituye por 302 con `Cache-Control: no-store, private`, sin alterar permisos, publicación de productos ni diseño. Regresión: 36 pruebas / 423 aserciones (PublicCatalogRequestTest y PublicWebsitePageTest), incluyendo deshabilitado seguido de habilitación. La inspección pública de producción respondió 200 sin seguir redirecciones, también con agente Safari; la captura del usuario documenta el 301 anterior. Para clientes que ya conservan el 301, abrir `/catalogo?v=20261212` permite evitar la URL cacheada mientras se elimina esa caché. La corrección no se ha desplegado desde esta sesión.

**PUB-34 / eventos del panel confirmados y solicitudes web por aprobar (2026-12-12): IMPLEMENTADO Y PROBADO LOCALMENTE.** Decisión del propietario: guardar una contratación desde el panel la confirma; una solicitud de la landing requiere aprobación/rechazo explícitos. Las tres vías de captura administrativa reutilizan la transición de confirmación existente. Eventos incorpora bandeja de solicitudes pendientes; aprobar precarga el formulario y al guardar crea/vincula un solo evento confirmado, con bloqueo, revisión y reversión transaccional. Rechazar conserva historial sin crear eventos ni reservas. Confirmaciones repetidas son idempotentes. Se preservan permisos y controles financieros, logísticos y de almacén. Las contrataciones anteriores `pending` pueden regularizarse mediante una acción auditada del rango seleccionado, excluyendo vínculos web; no se alteran datos reales automáticamente. El semáforo mantiene el conteo canónico de confirmados y sus ajustes manuales. Suite completa: 630 pruebas / 6,568 aserciones; ocho escenarios visuales responsive, Vite y Blade correctos. [Flujos, arquitectura, diagramas, aceptación y evidencias](implementacion/plataforma-publica/aprobacion-eventos/README.md). Despliegue y regularización real pendientes de operación.


**ETQ-06 / refactor de impresión (2026-12-12): IMPLEMENTADO Y VERIFICADO LOCALMENTE; aceptación física pendiente.** Se preservan códigos existentes, incluidos ceros iniciales, se bloquean referencias ambiguas/incompatibles y tamaños ilegibles, y se aplica `products.manage` en cada operación. La nueva tabla de plantillas personales está migrada localmente. Validación independiente: 372 lecturas correctas de PDF a 203/300 dpi, interfaz responsive y pruebas de regresión. M02: auditoría de solo lectura señala 41 campos locales que requieren cotejo con fuente original, sin reparaciones automáticas ni cambios históricos. QR y lectura con impresora/lector físicos mantienen M07 parcial. [Informe, arquitectura, flujos, archivos, resultados y checklist](implementacion/M07-etiquetas/README.md).


**PREP-UX-01 / preparación operativa unificada (2026-12-12): IMPLEMENTADO LOCALMENTE.** Se reemplazan las tablas fragmentadas por resumen, siguiente paso y requerimientos con su reserva, almacén y surtido. Candidatos por tarjetas, producto específico exacto/sustituciones permitidas, razones legibles y diagnóstico administrativo colapsado. Sin registro, cero, conciliación, reservado y protegido son condiciones distintas. La finalización y las salidas revalidan surtido físico y cierre de revisión; una preparación antigua inconsistente se reabre explícitamente con auditoría e invalidación existente. Seguimiento técnico independiente. Verificación: 664 pruebas / 7,407 aserciones; ocho escenarios responsive con selector y recorrido de reserva por teclado. Consultas del caso local 544/618 de solo lectura; no se crean saldos ni se modifican registros reales. Sin nuevas tablas ni permisos. [Informe, flujos, estados, arquitectura, permisos, pruebas y evidencias](implementacion/preparacion-eventos/README.md).


**PREP-UX-02 / continuidad y confirmación rápida (2026-12-12): IMPLEMENTADO LOCALMENTE.** El conteo físico autorizado puede guardarse dentro de la preparación sin abandonar el evento; Inventario conserva un regreso al requerimiento de origen, corrigiendo la redirección que descartaba el contexto. Casillas explícitas de productos físicamente preparados y una barra siempre visible permiten reservar la referencia exacta disponible, confirmar el surtido, cerrar su revisión y finalizar cuando no quedan pendientes con una sola operación transaccional e idempotente. Los conteos no confirman preparación por sí solos. Verificación: 674 pruebas / 7,461 aserciones, ocho escenarios visuales y recorrido completo con retorno, conteo y confirmación conjunta. Se mantienen permisos, protección, restricciones y salidas/recepciones separadas. [Flujo, arquitectura, límites y evidencias](implementacion/preparacion-eventos/FLUJO_RAPIDO.md).

### M07 · Validación y configuración de impresión (12-12-2026)

Implementado localmente: validación española por campo, límites compartidos sin ampliación, errores de combinaciones físicas, vista previa identificada como última válida cuando corresponde, bloqueo explicado de salidas, configuración avanzada plegada y actualización explícita de plantillas conservando UUID. Selecciones incompatibles muestran motivo. Suite completa: 681 pruebas / 7,647 aserciones; PDF A4 y lectura exacta a 203/300 dpi. [Informe y evidencia](implementacion/M07-etiquetas/validacion-configuracion/README.md). Pendiente impresora/lector físicos y Safari/iPadOS real; sin despliegue en producción.

### Preparación física independiente del inventario (12-12-2026)

La pantalla web muestra producto y cantidad con **Listo** inmediato. **No hay** deja pendiente y permite registrar **Cambié este por este otro**, conservando el pedido original. Finalización automática cuando todos están listos, sin consultas de saldo, reservas, picking ni movimientos. Registro separado con auditoría, control de versión y permisos. Migración nueva aplicada solo localmente. Suite completa: 689 pruebas / 7,723 aserciones. [Informe](implementacion/preparacion-eventos/preparacion-fisica/README.md).

### POS web · Escáner de cámara (12-12-2026)

Implementado botón Escanear, cámara trasera preferida, selección/linterna, modo continuo, entrada manual y resolución exacta por presentación. ZXing bajo demanda, detector nativo condicionado a Code 39, retención por presencia, consultas seriales y limpieza de cámara. Reutiliza carrito, precios, revisiones y borradores del POS. Suite PHP: 698 pruebas / 7,773 aserciones; Node: 46 pruebas. Verificado con cámara simulada y decodificación Code 39 real; pendientes dispositivos y etiquetas impresas físicos. [Informe, diagramas y evidencia](implementacion/pos-camera/README.md). Sin migraciones ni despliegue en producción.

### 2026-12-20 — Consignaciones híbridas

Decisión del propietario incorporada en RN-021 y M05/CON-08–15, sin alterar los registros previos. Subfases y resultados locales en `docs/consignaciones/avance.md`. Se reutilizan cuentas, temporadas, operaciones, líneas, libro, inventario, cajas, borradores y transporte Flutter. Sin producción, migraciones destructivas, commits ni nuevas dependencias.
