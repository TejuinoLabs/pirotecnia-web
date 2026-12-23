# Matriz de integración — Fase 5

Ámbitos de POS: sale_location real; permisos administrativos de catálogo globales explícitos. Una concesión debe cubrir acción, ámbito y todos los límites; las denegaciones prevalecen.

| Área | Permisos independientes | Condición principal |
|---|---|---|
| Operación | sales.record_own, sales.view_own, sales.view, prices.view | Turno propio para cobrar; lectura propia o de sucursal autorizada |
| Cajas | sales.registers.manage, sales.shift.own, sales.shift.validate, sales.shift.reopen, finance.cash.view | Revisión/reapertura distinta del operador |
| Precio | sales.price.override, sales.price.capture, sales.customer_type.change, products.manage | Precio temporal no concede catálogo; cero requiere bonificación |
| Descuento | sales.discounts.request, sales.discounts.apply, sales.discounts.authorize, sales.bonus | Aplicación directa con límite completo; sobre límite solicita a otra identidad |
| Modalidad | sales.credit, sales.consignment, sales.stock.exception | Autorizar únicamente importes usados; sin omitir otras validaciones |
| Cliente | sales.customers.create, customers.manage | Alta rápida pública sin editar clientes existentes ni habilitar tarifa |
| Caja y corrección | sales.payment.record, sales.payment.approve, sales.cancel.request, sales.cancel.approve, sales.return.accept, sales.correct | Revisor independiente; devolución usa turno y recibo real |
| Finanzas | finance.costs.view, finance.profit.view, finance.export, finance.reconcile, finance.allowance.record, finance.amounts.edit, finance.payment.record, finance.payment.approve | Separación de consulta/registro/aprobación, sin custodia física implícita |

Las plantillas canónicas extienden las existentes; no asignan personas ni máximos de descuento. El vendedor solicita; el encargado opera solo sus establecimientos; Finanzas obtiene facultades económicas explícitas. El motor comercial conserva su autorización por cuenta para validar abonos. Las funciones globales anteriores siguen sus reglas en modo 1.

Evidencia: PosScopedAccessTest, PosMixedCheckoutTest, ScopedAuthorizationTest, CanonicalRolePermissionsTest; pos-operations.test.mjs; pos-scoped-connected.test.mjs; Flutter pos_operations_test.dart y pos_scoped_connected_test.dart. Alcance y resultados en [fase 5](fase-5.md).
