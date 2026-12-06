# POS-06 / POS-07 — Existencia física y venta pagada

- Estado: PARCIAL global, núcleo de contado probado. Fecha: 2026-12-06.
- Canales: backend, web y Flutter. Dependencias: SaleService, conciliación existente, draft confirmado y permisos de punto de venta.
- Sin commit, despliegue ni venta real. No redefine DP-26/27/28 ni el procedimiento regulatorio del establecimiento.

## 1. Problema anterior

CashierService permitía faltantes administrativos mediante sale_stock_reconciliations, pero no registraba una confirmación física explícita del operador. El inventario incompleto no debe bloquear una entrega real, ni convertirse en una confirmación ficticia de mercancía inexistente.

## 2. Alcance

El cobro web/móvil incorpora physical_stock_confirmed. Si al cerrar aparecen conciliaciones pendientes por faltante, el servidor exige true dentro de la misma transacción; de otro modo revierte venta, recibo, movimientos y auditoría financiera. Se conserva el motor que descuenta solo inventario libre real y registra el resto como discrepancia: no se inventan entradas, saldo negativo ni liberación silenciosa de reservas.

La confirmación es una declaración del operador autorizado, no una medición automática ni certificación legal. Si el inventario registrado alcanza, el contrato legado no exige el indicador para conservar compatibilidad. La UI lo presenta al cobrar. La impresora/PDF ocurre después del commit; un fallo no repite cobro.

## 3. Criterios

- [x] Falta de confirmación con discrepancia no deja operación parcial.
- [x] Confirmación deja actor, UUID, punto, venta y registro auditado pos_physical_stock_confirmed.
- [x] Efectivo insuficiente se rechaza sin considerar pagada la venta.
- [x] Dinero recibido y cambio se conservan en recibo inmutable y reintento.
- [x] Precio, tipo, total y disponibilidad se revisan en servidor antes del commit.
- [ ] Modalidades mixtas, parcialidades y abonos por temporada siguen pendientes de integrar.
- [ ] Verificación física real, impresión térmica y validación de requisitos legales concretos siguen pendientes.

## 4. Código y contrato

CashierService::create admite physical_stock_confirmed boolean; si hay faltantes y no es true responde 422 PHYSICAL_STOCK_CONFIRMATION_REQUIRED. El recibo conserva el indicador y el audit incluye ubicación y UUID. No recibe permiso desde el cuerpo del cliente: InventoryAccess y ubicaciones autorizadas siguen obligatorios.

PosDraftService congela la confirmación junto al efectivo/total antes del cobro. Web muestra el control en paymentDialog; Flutter en charge. POS usa Fixed para importes y cambio. No modifica el catálogo por un override temporal y no altera dinero por guardar un borrador.

## 5. Flujo

```mermaid
flowchart TD
    A[Confirmar cobro de contado] --> B[Validar cotizacion y efectivo]
    B --> C[Registrar mediante SaleService en transaccion]
    C --> D{Hay discrepancia administrativa}
    D -- No --> E[Guardar recibo y commit]
    D -- Si --> F{Existencia fisica confirmada}
    F -- Si --> G[Auditar declaracion y conservar conciliacion]
    G --> E
    F -- No --> H[Rollback completo y mensaje recuperable]
    E --> I[Descargar o reimprimir sin repetir venta]
```

## 6. Clases

```mermaid
classDiagram
    PosDraftService --> CashierService
    CashierService --> SaleService
    CashierService --> AuditService
    SaleService --> ProductPresentationService
    SaleService --> InventoryMovementService
    CashierService --> IdempotencyService
    CashierReceiptPdf --> CashierService
```

## 7. Casos de uso

```mermaid
flowchart LR
    A[Operador autorizado] --> B([Confirmar mercancía física])
    A --> C([Cobrar y calcular cambio])
    A --> D([Recuperar mismo recibo])
    R[Revisor de inventario] --> E([Conciliar faltante mediante conteo existente])
```

## 8. Evidencia

PosDraftTest::test_insufficient_cash_and_unconfirmed_physical_stock_leave_no_partial_sale prueba el rechazo con reversión. CashierResolutionTest cubre falta de saldo, precio manual, efectivo/cambio e idempotencia; pruebas existentes de reservas y consignaciones siguen pasando. PosTypePricesTest añade precio específico del tipo y snapshot. Chrome usa Blade/Alpine reales con HTTP simulado; Flutter incluye pruebas del flujo de cobro y recuperación, no hardware.

## 9. Compatibilidad y recuperación

Clientes antiguos que vendan con faltante sin indicador reciben 422 y deben actualizarse o registrar una confirmación revisada; no se completa una entrega ficticia por compatibilidad. Reintentos de operaciones ya registradas conservan su cuerpo/UUID. Cambios de borradores y precios requieren migraciones descritas en POS-03/POS-05; se aplicaron en MySQL local con respaldo cifrado verificado; no hubo despliegue a producción.

## 10. Pendientes de M01

El efectivo de contado está integrado. Crédito sin límite comercial, abonos sin adjuntos a cuenta de temporada y liquidación al final de temporada son reglas confirmadas, **no funcionalidades nuevas que este incremento afirme integradas al cierre POS**. Restan su operación comercial atómica, responsable/temporada, devoluciones y saldo/dinero a favor, transferencia y descuentos conforme a política. Apertura/corte y reventa de distribuidores continúan excluidos/diferidos.
