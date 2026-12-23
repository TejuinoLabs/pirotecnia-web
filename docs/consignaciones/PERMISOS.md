# Matriz del modelo híbrido

Concesión completa por `sale_location` real de la cuenta o `commercial_account` real. Global solo si es explícitamente global; contexto personal/comercial no adquiere escrituras internas. Una denegación expresa de consulta prevalece también sobre la relación de miembro/cliente. Las plantillas se actualizan mediante seeder explícito, nunca asignando personas automáticamente.

| Acción | Plantillas internas ordinarias | Condición / campo protegido | Prueba positiva y denegada |
|---|---|---|---|
| view | Cajero, encargado, Finanzas | Cuenta/sucursal; clientes y miembros ven únicamente lo propio por relación, sin escrituras ni auditoría implícita | Vínculo propio, usuario ajeno y denegación expresa |
| create | Cajero | Cliente existente, sucursal real y tipo financiero explícito | Creación persona/puesto, sucursal ajena |
| deliver / restock | Cajero | Detalle real, tarifa del cliente, equivalencia y stock; intención del borrador/dispositivo | Entregas múltiples, carrito incompatible/cobro ordinario rechazado |
| price.pending | Cajero | Permite null provisional, nunca lo interpreta como cero | Precio pendiente y cierre bloqueado |
| price | Encargado | Solo asignación pendiente; no modifica matriz ni precios ya definitivos | Valoración, conservación del recibo y compensación |
| payment | Cajero | Turno propio, importe/aplicación/cambio; persona sin sobrepago incluyendo pendientes | Parciales y dos pagos simultáneos |
| overpay | Encargado | Solo puesto y confirmación explícita del saldo a favor | Caso obligatorio y restricción de persona |
| payment.approve | Encargado, Finanzas | Otra identidad; mismo documento, validación sin nuevo ingreso de caja | Abono propio rechazado y repetición sin duplicado |
| return | Cajero | Entrega original, cantidad comercial disponible y presentación cerrada | Origen/precio histórico, exceso y reservas dobles |
| return.approve | Encargado | Otra identidad; recepción física; permiso regulado cuando corresponda | Stock vuelve una vez, intento propio no aceptado |
| return.credit | Encargado | Autoriza el crédito de persona por devolución posterior a abono | Sin facultad 403, con facultad crédito explícito |
| refund.execute | Cajero | Solicita reembolso y lo ejecuta solo tras autorización vigente ajena; turno propio | Reserva de crédito, caja y saldo final cero |
| refund.authorize | Encargado, Finanzas | Otra identidad autoriza el importe; no recibe custodia ni ejecuta por este permiso | Revisión y ejecución separadas |
| cut.partial / cut.final | Encargado, Finanzas | Fotografía y conciliación explícitas; cierre sin deuda/crédito/precios/pendientes | Parcial/resurtido, definitivo pendiente/cerrado y carrera contra entrega |
| reverse | Finanzas | Otra identidad y documento compensatorio; revertir dinero requiere además ejecución/caja, no custodia por el rol financiero solo | Original conservado, reversión única, dependencias y valoración posterior |
| reopen | Encargado | Motivo y persona distinta del cierre; conserva fotos anteriores | Intento propio y revisión independiente |
| reports | Encargado, Finanzas | Reporte de cuentas autorizadas; CSV también requiere finance.export en sucursal real | Exportación autorizada y cliente externo denegado |
| audit | Encargado, Finanzas | Únicamente trazas de cuentas visibles; no se incluyen por defecto en consulta propia | Proyección condicionada del servicio |

Root y administrador general conservan sus plantillas de ámbito amplio; continúan sujetos a independencia, estados, revisión, límites y trazabilidad. Varios roles en una persona no son varias firmas. El rol externo por sí solo no concede facultades internas ni acceso a otras cuentas. Administrar membresías se reutiliza mediante el mecanismo comercial existente y sus permisos; este incremento no duplica usuarios ni administración de identidades.
