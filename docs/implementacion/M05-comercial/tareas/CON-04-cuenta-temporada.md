# CON-04 / POS-19 — Cuenta de temporada del responsable

> Documento histórico del primer incremento. Contrato vigente: [cierre general y temporada anual](../../M01-pos/tareas/POS-08-cierre-general.md). Ahora la temporada recibe year (año actual inicial), su nombre/fechas son canónicos y existe cierre autorizado con instantánea final. El carrito mixto está integrado. Las limitaciones descritas debajo corresponden al estado previo.

Estado: **PARCIAL** del plan; implementados registro comercial, abonos y consulta de conciliación web/Flutter. Fecha: 2026-12-06. Reglas: RN-015, RN-019 y RN-020 confirmadas por el propietario. No implica cierre mixto del carrito POS.

## 1. Problema anterior

La cuenta comercial existía, pero cada movimiento carecía de temporada identificada. Confirmar un pago no afectaba el libro hasta una aplicación posterior; podía asociarse a un cargo. Un pago bancario necesitaba referencia o evidencia. Las etiquetas de temporada de los cortes solo filtraban fechas; no identificaban la cuenta de cada abono.

## 2. Alcance

Se reutilizan cuentas, responsables, permisos, operaciones y recibos comerciales. Una temporada identifica cuenta, responsable y nombre conservado, nombre de temporada y fechas inclusivas. Cada operación nueva de este flujo lleva season_id inmutable desde su creación, incluido en la idempotencia. No se asignan movimientos históricos automáticamente a una temporada por fechas ni por coincidencia de nombre.

Las pantallas comercial web y Flutter exigen elegir temporada antes de crear una captura nueva. La API mantiene el contrato sin temporada para recuperar clientes y movimientos anteriores. El historial anterior conserva sus aplicaciones; no se convierte ni duplica dinero. Los responsables consultan únicamente las cuentas autorizadas por CommercialAccess; no obtienen permisos financieros nuevos.

El abono de temporada se registra con importe positivo en centavos MXN, fecha, método, operador, cuenta y temporada. Se confirma con la autorización financiera vigente; el miembro de la cuenta conserva revisión independiente. No requiere evidencia ni referencia bancaria, tampoco para abonos del contrato legado. La evidencia voluntaria mantiene control de duplicados y revisión. Esto no habilita transferencias como medio del cobro ordinario POS.

La cuenta no impone un límite comercial al crédito; siguen los límites técnicos de representación exacta y controles existentes de identidad/autorización. Se probó una entrega a crédito de 9,999,999.00 MXN sin límite comercial configurado.

## 3. Criterios verificables

- [x] Crear temporada por personal con commercial.finance, cuenta aprobada y responsable activo.
- [x] Nombre único por cuenta; repetir nombre/periodo recupera la misma temporada; otro periodo se rechaza.
- [x] Un pago confirmado reduce una vez la cuenta, sin aplicaciones a ventas ni artículos.
- [x] Reversión autorizada resta el pago del acumulado; mismo abono conserva temporada y recibo original.
- [x] Rechazar cuenta/temporada ajena, fecha fuera del periodo y devolución de otra temporada.
- [x] No sumar pagos pendientes, históricos sin temporada o de otra temporada.
- [x] Mostrar dinero a favor cuando entregas menos devoluciones y abonos es negativo.
- [x] Recuperación móvil conserva temporada y UUID ante respuesta perdida.
- [ ] Integrar abonos y modalidades por partida al carrito mixto POS.
- [ ] Liquidación final con snapshot autorizado, bloqueo/reapertura y documento definitivo; esta consulta es una proyección y devuelve is_final=false.

## 4. Modelo y contrato

`commercial_seasons`: FK a cuenta, responsable y creador; principal_name conservado, name, from_date, to_date e índice único (account_id, name). `commercial_operations.season_id`: FK nullable con borrado restringido. Historial existente conserva null. No se añaden tipos de cliente ficticios ni se alteran presentaciones/inventario por registrar dinero.

| Ruta relativa a /api/commercial/accounts (misma sesión web) | Contrato |
| --- | --- |
| POST /{account}/seasons | name, from_date, to_date. Permiso finance; responsable tomado de la cuenta real, no de un ID enviado por el cliente. |
| GET /{account} | Añade seasons, conservando respuesta previa. |
| GET /{account}/seasons/{season} | season, currency, delivered_cents, returned_cents, paid_cents, settlement_cents, remaining_cents, credit_cents, pending_count, is_final y operaciones identificadas. |
| POST /{account}/operations | Añade season_id opcional e inmutable a request_id/text. Mismo UUID con otra temporada: 422. |
| PUT /{account}/operations/{operation} | Conserva contrato de propuesta/revisión. Valida fechas y referencias contra temporada inmutable del servidor. |
| POST .../confirm | Abono de temporada confirmado crea entrada negativa season-payment una vez y recibo con season_id. |
| POST .../apply | Abono de temporada: 422 SEASON_PAYMENT_ALREADY_POSTED. Tampoco permite aplicar pago legado a un cargo de temporada. |
| POST .../reverse | Movimiento compensatorio conserva season_id; no borra recibo original ni aplicaciones históricas. |

Cálculo de conciliación: `entregado - devuelto - abonado neto`. Abonado neto incluye pagos confirmados menos sus reversiones confirmadas. Valor vendido no se resta otra vez: la mercancía salió por entrega. No se inventa una reventa ni se declara deuda exigible de toda consignación al entregarse. La consulta muestra el valor por conciliar al cierre y dinero a favor; no modifica custodia, inventario ni cierre contable.

## 5. Flujo

```mermaid
flowchart TD
    A[Cuenta autorizada y responsable real] --> B[Seleccionar temporada explicita]
    B --> C[Crear captura con UUID y temporada inmutable]
    C --> D[Revisar importe fecha metodo y referencias]
    D --> E[Enviar a validacion autorizada]
    E --> F{Tipo}
    F -- Abono --> G[Libro negativo una vez y recibo]
    F -- Entrega o devolucion --> H[Flujo fisico comercial existente]
    G --> I[Conciliar entregado menos devuelto menos abonado]
    H --> I
    I --> J[Mostrar valor restante o dinero a favor]
```

## 6. Clases

```mermaid
classDiagram
    CommercialController --> SeasonService
    CommercialController --> OperationService
    SeasonService --> CommercialAccess
    SeasonService --> InventoryTransaction
    OperationService --> SeasonService
    OperationService --> StatementService
    OperationService --> AuditService
    CommercialViewModel --> HttpCommercialApi
    CommercialScreen --> CommercialViewModel
```

## 7. Casos de uso

```mermaid
flowchart LR
    F[Personal financiero] --> A([Crear temporada del responsable])
    R[Responsable autorizado] --> B([Reportar abono sin adjunto])
    F --> C([Confirmar abono y consultar recibo])
    F --> D([Revertir importe incorrecto con motivo])
    R --> E([Consultar entregas devoluciones y dinero a favor])
    F --> E
```

## 8. Integridad y pruebas

InventoryTransaction y bloqueo de cuenta serializan movimientos y consulta de temporada. El índice único protege creación concurrente; la captura existente incluye temporada en su identidad de reintento. Confirmación conserva sus validaciones/versiones y no se convierte en operación privilegiada del responsable. Pruebas SQLite comprueban reglas y atomicidad; no certifican por sí solas carreras MySQL. Se conserva historial de pagos revertidos para sumar original menos reversión.

CommercialTest verifica 1,000 entregados - 400 devueltos - 800 abonados = 200 a favor; confirmación repetida sin otra entrada, prohibición de aplicar otra vez, reversión, dos temporadas, aislamiento de cuenta, autorización, fechas, origen de mercancía, UUID alterado y crédito sin límite comercial. Flutter verifica cuerpo/temporada/UUID tras respuesta perdida y la presentación del saldo a favor en 390/900 px. Chrome verifica el formulario real Blade/Alpine con API simulada y ausencia de aplicación por venta para abonos de temporada.

Resultados consolidados en [evidencia M01](../../evidencia/M01-validacion.json). No se registraron pagos ni entregas reales para comprobarlo.

## 9. Migración y despliegue

2026_12_14_000001_add_commercial_seasons aplicada en MySQL **local** con comprobación de entorno, respaldo cifrado verificado y recuentos idénticos antes/después: una cuenta existente y cero operaciones/libro/aplicaciones/cortes. No se crearon temporadas ni operaciones de negocio. La reversión destructiva requiere restauración revisada; no existe down que borre trazabilidad financiera. Ningún despliegue a producción.

## 10. Pendientes

POS-19 sigue PARCIAL porque falta integrar el registro desde el carrito POS y el cierre mixto por partida. El cierre definitivo de temporada requiere diseño de snapshot/documento, autorización de ajustes y correcciones posteriores; no se simula un cierre con esta proyección. La política de transferencias para ventas ordinarias y descuentos sigue independiente. No se certifican dispositivos físicos, impresora ni cumplimiento legal del establecimiento.
