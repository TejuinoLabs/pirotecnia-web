# Refactor de operación y conciliación de técnicos

Actualización: 13 de diciembre de 2026. Este documento sustituye las reglas de presentación del informe inicial de ganancias y pagos. Se conservan pagos, distribuciones, reversiones y auditorías existentes.

## Problemas encontrados

- La pantalla original mezclaba resumen, todos los acuerdos, edición, anticipos y pagos en una sola página de tarjetas grandes.
- `missing` contaba asignaciones, mientras `events.unpaid` agrupaba eventos e incluía próximos y faltantes. Esos dos contadores no describían la misma cosa.
- Un sueldo del pivote histórico no acredita que ese trabajo siga pendiente. El sueldo general del empleado tampoco acredita un acuerdo individual.
- Las fechas de eventos filtraban las asignaciones; las fechas y método de pago filtraban exclusivamente el historial. El total recibido anterior no era una medida de efectivo entregado en el periodo seleccionado. Un pago de varios eventos podía aparecer completo por coincidir uno de ellos.
- Los controles nativos de fecha vacíos no tenían un periodo visible que explicara el alcance.
- Se verificó en modo lectura la copia MySQL local: **469 asignaciones, 457 eventos asociados y 461 asignaciones históricas sin revisión**. La existencia de cientos de registros antiguos no prueba una deuda.

## Operación nueva

**Por técnico** es la entrada inicial. Ordena primero los saldos confirmados y ofrece ver eventos, pagar, liquidar todos los pendientes y, en Más, asignar remuneraciones, conciliar o abrir el historial. Incluye foto disponible o inicial, confirmado, pagado conocido, saldo y contadores por técnico.

Las otras vistas son **Por evento**, **Sin revisar**, **Próximos eventos** e **Historial de pagos**. Las tablas tienen búsqueda, orden, paginación en español y selección; en teléfono se presentan filas compactas. La remuneración puede editarse dentro de la fila o mediante el diálogo de componentes. Las acciones secundarias se despliegan en Más para mantener compactas las filas. Los pagos históricos liquidados se corrigen desde conciliación.

Los flujos **Registrar pago**, **Anticipo**, **Asignar remuneraciones** y **Conciliar** tienen su propia pantalla. No se despliegan todos los formularios al entrar.

### Métricas y filtros

- Saldo confirmado por pagar: importes conocidos y confirmados; las asignaciones desconocidas se indican aparte como «Por determinar».
- Pagado en el periodo: pagos reales vigentes por fecha de pago. Excluye saldos de apertura históricos y pagos revertidos.
- Completados pendientes y liquidados: eventos únicos, no cantidad de técnicos. Un evento solo está liquidado si todas sus asignaciones aplicables están resueltas.
- Sin revisar: asignaciones históricas que requieren revisión. No se convierten automáticamente en deuda.
- Próximos: estimaciones de planificación independientes del saldo confirmado.

Por defecto el periodo es **Todos**, por lo que no se pierden deudas antiguas conocidas. Hay semana, mes, mes anterior, año y personalizado. Al elegir un periodo rápido se calculan sus fechas; no se inicializan todos los controles a hoy. Las fechas de eventos y de pagos se muestran por separado. Las secundarias y el método están en Más filtros.

El estado filtra los listados y los técnicos con coincidencias, conservando el resumen de todos los estados del periodo para no alterar los saldos. Los filtros se guardan en la sesión por usuario; Limpiar los restablece. El cambio de vista conserva el contexto y reinicia la página. Las operaciones de pago de un técnico pueden abrir todos sus pendientes, sin limitarse al mes.

### Pago rápido

1. Elegir técnico y **Liquidar**, o abrir Registrar pago y seleccionar eventos.
2. Se muestran únicamente obligaciones confirmadas con saldo; no próximos ni históricos desconocidos.
3. Seleccionar uno o todos los elegibles. Se proponen saldos completos.
4. Para un pago parcial del grupo, introducir el total y distribuir de más antiguo a más reciente. Se puede corregir cada importe.
5. Elegir método y revisar la distribución en el diálogo. Confirmar dinero efectivamente entregado.

Fecha, referencia, adjunto y notas son secundarios. El total usa `BigInt` en centavos para la vista previa; el servidor vuelve a validar toda la operación. Continúan activos UUID idempotente, transacción, bloqueo compartido, límite por obligación y reversiones auditadas. Hasta 100 asignaciones por operación; si hay más, se muestran páginas adicionales.

El anticipo es un flujo explícito sobre próximos eventos. No confirma ganancias. Las peticiones existentes sin `kind` mantienen su compatibilidad; las nuevas pantallas envían `settlement` o `advance` y el servidor comprueba su elegibilidad.

### Remuneraciones en lote y tarifa sugerida

Seleccionar técnico, eventos y un importe común; Aplicar a seleccionados, ajustar excepciones por fila y revisar el antes/después. La confirmación es atómica: una fila inválida o un acuerdo modificado cancela todo el lote.

Los acuerdos con movimientos, pagos parciales o liquidación histórica se protegen del cambio en lote. La edición individual conserva el control de versión y el límite que impide bajar del importe pagado, incluyendo la apertura histórica.

La tarifa sugerida es opcional y está separada del sueldo general del empleado. El formulario Livewire de asignación propone la tarifa configurada y permite un importe específico. Al guardar una nueva asignación sugerida se conserva su acuerdo. Cambiar la tarifa no actualiza acuerdos anteriores. Vaciarla elimina la sugerencia, no los acuerdos.

## Conciliación histórica

| Resultado | Tratamiento |
|---|---|
| Sin revisar | Falta revisión. No confirma deuda ni pagos. |
| Pagado históricamente | Registra el hecho de liquidación. Importe y fecha pueden ser desconocidos explícitamente. |
| Pendiente de pago | Requiere acuerdo conocido y confirma una obligación histórica. |
| Pago parcial | Requiere total y abono histórico conocidos y compatibles. La fecha puede desconocerse. |
| Sin remuneración acordada | Saldo por determinar; no se presenta como cero ni como deuda confirmada. |
| Sin remuneración aplicable | No genera obligación ni pago. |

La revisión conserva administrador, fecha de revisión, versión, notas y evidencia opcional. La fecha real del pago se guarda aparte, nullable. El formulario incluye «No conozco la fecha de pago» y la confirmación muestra los desconocidos. No se usan la fecha del evento ni la fecha de revisión como fecha de pago inventada.

Las aperturas históricas viven en `technician_reconciliations`, no en `technician_payments`. No se crean transacciones ficticias. Si un importe completo histórico es desconocido, el hecho de liquidación resuelve el pendiente, pero el importe recibido permanece desconocido y fuera del total recibido conocido. `settled_unknown` permite explicar acuerdos conocidos liquidados con importe de pago desconocido sin inventar efectivo.

Una conciliación no puede duplicar asignaciones con movimientos modernos, ni siquiera movimientos posteriormente revertidos. Las correcciones usan versión y conservan los valores anteriores en auditoría. Un abono moderno solo paga el saldo después de descontar la apertura conocida; revertirlo no elimina la apertura.

Los eventos históricos cuyo estado operativo no confirma realización requieren revisión explícita. Conciliar no modifica el estado operativo, inventario ni la preparación del evento. La falta de remuneración no impide la operación normal.

## Flutter

Mis ganancias conserva los importes del servidor y presenta seis indicadores compactos. **Pendientes**, **Pagados**, **Próximos** e **Historial** reemplazan la lista única. Cada evento muestra nombre, fecha española, acuerdo, recibido y saldo; el desglose es secundario.

Los históricos sin revisar no aparecen como deuda confirmada. Los importes desconocidos usan «Por determinar». El historial separa pagos reales e históricos, con fecha desconocida cuando corresponde. Los enlaces de evidencia se autorizan y caducan igual que los comprobantes. Se mantienen aislamiento de cuenta, descarte de respuestas atrasadas y ausencia de notas administrativas en la respuesta del técnico.

## Persistencia, permisos y compatibilidad

Migración aditiva `2026_12_13_150000_add_technician_reconciliation_and_rates.php`:

- `technician_reconciliations`: una revisión versionada por técnico/evento, apertura conocida nullable, fecha real nullable, responsable, fecha de revisión y evidencia privada.
- `technician_default_rates`: tarifa opcional versionada, sin actualización retroactiva de acuerdos.
- Permiso sensible independiente `technicians.reconcile`, disponible para administradores generales respetando denegaciones. Otros perfiles deben recibirlo explícitamente.

No se cambian ni se rellenan automáticamente los registros financieros anteriores. Se reutilizan `EarningsService`, `InventoryTransaction`, auditorías, notificaciones, modelos de pagos y sus rutas. Las respuestas agregan clasificación histórica, alcance de filtros, salidas del periodo y metadatos; los saldos desconocidos son nullable y las pantallas los presentan explícitamente.

Los adjuntos históricos se validan como PDF/JPG/PNG hasta 5 MB y permanecen privados. Los enlaces vuelven a comprobar la cuenta al descargarse. Eventos y empleados con historial financiero se conservan mediante cancelación/desactivación.

### Rutas añadidas

- `POST /technician-payments/bulk` y `/api/technician-payments/bulk`: `configure` o `reconcile`.
- `POST /technician-payments/rates/{employee}` y equivalente API: tarifa opcional.
- `GET /technician-payments/reconciliations/{review}/attachment`: evidencia administrativa.
- `GET /api/technician/earnings/reconciliations/{review}/link` y `/attachment`: evidencia del técnico propio.

## Diagramas

```mermaid
flowchart LR
  Inicio[Pagos a técnicos] --> Tecnicos[Por técnico]
  Inicio --> Eventos[Por evento]
  Inicio --> Revisar[Sin revisar]
  Inicio --> Proximos[Próximos eventos]
  Inicio --> Historial[Historial de pagos]
  Tecnicos --> Pagar[Registrar / liquidar]
  Tecnicos --> Remunerar[Asignar remuneraciones]
  Revisar --> Conciliar[Conciliación individual o lote]
  Proximos --> Anticipo[Anticipo explícito]
  App[Mis ganancias] --> Pendientes
  App --> Pagados
  App --> Futuros[Próximos]
  App --> Recibos[Historial y comprobantes]
```

```mermaid
flowchart TD
  Tecnico[Elegir técnico] --> Elegibles[Obligaciones confirmadas con saldo]
  Elegibles --> Seleccion[Seleccionar uno o varios]
  Seleccion --> Total[Liquidación o total parcial]
  Total --> Distribucion[Distribución editable en centavos]
  Distribucion --> Revision[Vista previa y método]
  Revision --> Confirmar[Confirmar dinero entregado]
  Confirmar --> Validar[Autorizar, bloquear, comprobar UUID y saldos]
  Validar --> Pago[Un pago y varias distribuciones]
  Validar --> Error[Rechazo sin cambios parciales]
  Pago --> Comprobante[Comprobante / aviso]
```

```mermaid
flowchart TD
  Historico[Asignación histórica] --> SinRevisar[Sin revisar; sin deuda inferida]
  SinRevisar --> Seleccion[Seleccionar técnico y asignaciones]
  Seleccion --> Clasificar[Clasificar lo que se conoce]
  Clasificar --> Pagado[Pagado: importe y fecha conocidos o desconocidos]
  Clasificar --> Parcial[Parcial: total y abono conocidos]
  Clasificar --> Pendiente[Pendiente: acuerdo conocido]
  Clasificar --> SinAcuerdo[Sin acuerdo: por determinar]
  Clasificar --> NoAplica[No aplica: sin obligación]
  Pagado --> Revisar[Revisar antes/después y evidencia]
  Parcial --> Revisar
  Pendiente --> Revisar
  SinAcuerdo --> Revisar
  NoAplica --> Revisar
  Revisar --> Apertura[Guardar apertura, actor y fecha de revisión]
  Apertura --> Auditoria[Auditoría; sin salida de efectivo actual]
```

```mermaid
erDiagram
  EMPLOYEES ||--o{ TECHNICIAN_COMPENSATIONS : acuerda
  EVENTS ||--o{ TECHNICIAN_COMPENSATIONS : corresponde
  EMPLOYEES ||--o| TECHNICIAN_DEFAULT_RATES : sugiere
  EMPLOYEES ||--o{ TECHNICIAN_RECONCILIATIONS : revisa
  EVENTS ||--o{ TECHNICIAN_RECONCILIATIONS : historico
  TECHNICIAN_COMPENSATIONS ||--o{ TECHNICIAN_PAYMENT_ALLOCATIONS : recibe
  TECHNICIAN_PAYMENTS ||--|{ TECHNICIAN_PAYMENT_ALLOCATIONS : distribuye
  EMPLOYEES ||--o{ TECHNICIAN_PAYMENTS : cobra
  TECHNICIAN_PAYMENTS ||--o| TECHNICIAN_PAYMENT_REVERSALS : revierte
  USERS ||--o{ TECHNICIAN_RECONCILIATIONS : responsable
  USERS ||--o{ INVENTORY_AUDITS : registra
```

## Capturas antes y después

Capturas con datos de prueba. La comparación muestra la estructura y la navegación, no importes entre conjuntos de datos distintos.

- [Antes: formulario extenso en iPad](screenshots/antes-ipad.png).
- [Después: resumen por técnico en escritorio](screenshots/despues-escritorio.png).
- [Después: pago de varios eventos en iPad](screenshots/despues-ipad-pago.png).
- [Antes en móvil](screenshots/antes-movil.png).
- [Después: móvil, tema oscuro](screenshots/despues-movil.png).
- [Después: móvil, tema claro](screenshots/despues-movil-claro.png).

## Estrategia segura de despliegue

1. Respaldar el esquema y datos por el procedimiento existente.
2. Aplicar la migración aditiva antes de publicar el código que consulta las tablas nuevas. No ejecutar rollback destructivo después de guardar revisiones; usar migraciones posteriores.
3. Publicar código y activos compilados, actualizar workers y publicar la app Flutter. No es necesario reclasificar históricos automáticamente ni volver a sembrar roles.
4. Verificar el permiso de conciliación y revisar una muestra histórica antes de operaciones en lote.

En la copia **local** se verificaron entorno local y servidor MySQL local antes de consultar la migración; ya figuraba aplicada. No se modificaron pagos ni eventos reales para probar la interfaz. Las pruebas de mutación usan SQLite aislado y datos ficticios. Producción no se desplegó.

## Archivos y verificación

Principales cambios: `EarningsService`, nuevo `ReconciliationService`, `EarningsController`, migración aditiva, permisos, protección de modelos, vistas/partials de técnicos, JavaScript y CSS del módulo, formulario Livewire de eventos, pantalla/modelo Flutter de ganancias y pruebas.

La validación incluye cálculos, contadores únicos frente a asignaciones, filtros y sesión, apertura histórica desconocida, parcial y completa, pagos posteriores y reversiones, protección de lotes, tarifas y excepciones, prevención de duplicación, permisos, aislamiento de evidencias, exportación de desconocidos y contratos web/móvil. También se mantienen las pruebas previas de concurrencia de pagos.

Las pruebas de navegador recorren siete vistas en escritorio, iPad y teléfono, validan selecciones y totales exactos, vista previa, asignación parcial del grupo, protección de confirmaciones y ausencia de desbordamiento del contenedor. Se inspeccionaron las capturas y los temas. Son tamaños de navegador, no una certificación en dispositivos físicos.

Las pruebas Flutter cubren navegación por secciones, texto ampliado, desconocidos y filtros visuales sin recalcular dinero, además de sesión y respuestas atrasadas. El analizador se ejecuta sobre los archivos modificados. No se afirma haber probado entrega Firebase real ni carreras de pagos en MySQL de producción.

### Resultados de ejecución

- **97 pruebas PHP y 1096 aserciones aprobadas**: `php85 -d memory_limit=512M vendor/bin/phpunit --filter 'Earnings|EventEmployeeSalary|EventPageRendering|AuthorizationTest|TechnicianMobileApiTest'`.
- **19 pruebas Flutter aprobadas**: ganancias, autorización y detalle/resumen de eventos.
- **21 combinaciones de vista y tamaño aprobadas**: siete vistas en 1440×1000, 768×1024 y 390×844. Se genera además captura del tema claro.
- `flutter analyze` de ganancias y sus pruebas: sin incidencias.
- `npm run build`, Pint del módulo y `git diff --check`: aprobados.
- MySQL local: consulta real de la proyección y contadores completada en modo lectura. Migración aditiva verificada como aplicada. Las pruebas de escritura, conciliación y carreras usan bases temporales; no se registraron pagos de prueba en la copia del negocio.

Los controles de confirmación de navegador se verificaron con envío capturado en la página de pruebas; los efectos financieros y permisos se verificaron por HTTP contra la aplicación en las pruebas PHP.
