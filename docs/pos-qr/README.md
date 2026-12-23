# QR dinámico del POS

Implementación local: 21 de diciembre de 2026. Requisitos completos en [REQUERIMIENTOS.md](REQUERIMIENTOS.md). No se hicieron cobros reales, despliegues, cambios remotos, commits ni push. El proveedor se simuló con bloqueo de peticiones no previstas durante las pruebas; esto **no certifica una integración externa operativa**.

## Diagnóstico y reutilización

Laravel 12.53 / PHP 8.5; Blade, Alpine 3, Livewire 4, Tailwind 4 y Vite 7. Existía Checkout Pro mediante Orders API para solicitudes del catálogo, con cuerpo cifrado, claves idempotentes, verificación de webhook y trabajo en cola. Existían cuentas, revisiones, permisos por sucursal, turnos, confirmación idempotente de ventas, inventario, PDF, notas públicas y lector/generador QR.

Se reutilizan esos procesos. El POS registra sus propias intenciones en lugar de inventar solicitudes del catálogo. El transporte y la validación del recurso remoto son compartidos; el catálogo mantiene sus rutas y tablas. El catálogo público, transferencias, crédito, consignaciones y caja se incluyeron en las regresiones pertinentes.

Las reglas aplicadas provienen de los índices core y Laravel de `~/.codex/engineering-standards/`: arquitectura incremental, autorización en servidor, dinero entero, límites de concurrencia con restricciones SQL, efectos remotos fuera de transacciones, estado durable, pruebas de fallos y privacidad. Se aplicó `laravel-expert`, incluida su guía de integraciones asíncronas.

## Arquitectura

```mermaid
sequenceDiagram
    participant Cajero as POS / cuentas
    participant Laravel
    participant DB as Base de datos
    participant MP as Mercado Pago
    participant Worker as Cola / scheduler
    Cajero->>Laravel: Cuenta + revisión + clave de intento
    Laravel->>DB: Bloquear cuenta; guardar snapshot, cuerpo y clave
    Laravel->>MP: Crear orden con cuerpo y clave persistidos
    MP-->>Laravel: Orden + checkout oficial (o respuesta desconocida)
    Laravel->>DB: Guardar estado; mantener protección de cuenta
    Laravel-->>Cajero: QR local del checkout
    MP->>Laravel: Webhook firmado
    Laravel->>DB: Inbox durable y deduplicación
    Laravel->>Worker: Consultar recurso
    Worker->>MP: GET orden autenticado
    Worker->>DB: Verificar identidad, importe, moneda, fecha; guardar acreditación
    Worker->>Laravel: Finalizar con vendedor y caja originales
    Laravel->>DB: Venta + inventario + nota + aplicación del pago atómicos
    Cajero->>Laravel: Consulta agrupada de estados
    Laravel-->>Cajero: Actualizar cuenta y notificar sin cambiar foco
```

`PosPaymentService` administra intención y cancelación; `PosPaymentSnapshot` congela el estado comercial; `MercadoPagoClient` transporta; `MercadoPagoOrderState` verifica; `PosPaymentSynchronizer` aplica lecturas remotas; `PosPaymentFinalizer` reutiliza la venta; `PosPaymentReconciler` reenvía trabajo persistido; `PosPaymentReport` consulta el registro financiero según sucursal.

Una restricción única sobre `active_draft_id` impide dos cobros activos de una cuenta. La creación remota ocurre después de persistir el cuerpo cifrado y la clave. Una respuesta perdida conserva ambos; los reintentos no recalculan la orden. Desactivar la creación no detiene consultas ni la conciliación.

La venta y la aplicación de la intención se confirman en la misma transacción de venta/inventario. Si la venta falla, se conserva la acreditación independiente y se programa recuperación. El turno original cerrado, vendedor inactivo, permisos revocados o snapshot diferente requieren revisión; nunca se trasladan silenciosamente a otra caja.

## Estados y operación

| Estado | Tratamiento |
|---|---|
| `creating`, `unknown` | Sin resultado definitivo; mantener cuenta protegida y recuperar la misma operación. |
| `created`, `action_required` | Mismo QR compartible mientras esté vigente y no haya cancelación solicitada. |
| `processing` | Esperar verificación; sin cobro alternativo. |
| `failed` | Mostrar rechazo; conservar orden para reintento/consulta. No asumir que ya no puede pagarse. |
| `approved` | Evidencia remota válida; finalizar automáticamente si todo el importe es electrónico. |
| `cancelled`, `expired` | Liberar solo tras lectura confirmada del proveedor sin pago. El reloj local únicamente oculta el enlace. |
| `refunded` | Registrar reversión verificada. No ejecutar por ello una devolución física automática. |
| `partially_refunded`, `charged_back`, `reconciliation_required` | Retener trazabilidad y revisión financiera. |

Cerrar el modal permite seguir atendiendo; no cancela la orden. El botón **Pagos QR** recupera intenciones del servidor, incluso tras recargar el navegador. Las cuentas muestran estado propio y las acreditaciones se anuncian sin seleccionar otra cuenta. El sonido se habilita explícitamente por el cajero; depende de las restricciones de audio del navegador. El historial cargado inicialmente no reproduce avisos antiguos.

En **Cobrar → Tarjeta / QR Mercado Pago**, se genera el código correspondiente a la cuenta. Opcionalmente se indican componentes de efectivo/transferencia. Estos son importes previstos; no se registra dinero físico antes de la confirmación. Después del QR acreditado, el personal captura lo recibido; la referencia bancaria debe coincidir. El cambio corresponde exclusivamente al efectivo. El QR exige modalidad comercial contado: no transforma crédito o consignación.

La superficie de pantalla completa contiene marca, cuenta, referencia, importe y estado. Copiar, WhatsApp y compartir son acciones explícitas; se transmite el checkout oficial, no rutas privadas. El resultado `/pago/{token}` es una capacidad cifrada con propósito y caducidad; solo expone estado e importe, y ofrece nota pública cuando existe venta aplicada. Los parámetros del retorno nunca acreditan fondos.

**Caja → Pagos electrónicos** ofrece rango, sucursal, vendedor, estado, método, referencia, paginación e historial. Las acciones de cobro siguen los permisos de la cuenta; los reportes e historial requieren `finance.cash.view` por sucursal. No existe “marcar como pagado”. El bruto histórico acreditado, efectivo aplicado y transferencias se muestran por componentes, sin duplicar una venta mixta. Reembolsos y contracargos permanecen identificados para conciliación; el bruto histórico no representa depósito neto.

El turno registra el importe electrónico fuera del efectivo esperado. Las notas privadas/PDF/públicas incluyen referencia y desglose, sin checkout ni credenciales. Las comisiones, impuestos, neto y disponibilidad se devuelven como desconocidos cuando la consulta no los informa; no hay porcentajes estimados.

## Migración y configuración

Migración aditiva `2027_01_01_000003_create_pos_payment_intents.php`: `pos_payment_intents`, `pos_payment_events`, `mercadopago_webhook_events`. Claves foráneas restrictivas preservan historial financiero. No modifica precios ni datos previos.

Fue aplicada exclusivamente a SQLite de aceptación y MySQL local, comprobando conservación de cantidades de solicitudes, pagos, ventas y comprobantes. No se ejecutó el scheduler ni un worker contra los datos reales locales. El `.env` local ya contenía `MERCADOPAGO_ENABLED=true` y `MERCADOPAGO_POS_ENABLED=true`; se respetó. Esto no fue utilizado para efectuar peticiones al proveedor real.

| Variable | Valor por defecto / propósito |
|---|---|
| `MERCADOPAGO_ENABLED` | `false`; habilitación existente de creación. |
| `MERCADOPAGO_POS_ENABLED` | `false`; habilitación específica del POS. |
| `MERCADOPAGO_POS_EXPIRATION_MINUTES` | `15`; duración enviada al proveedor; requiere comprobar compatibilidad con la cuenta. |
| `MERCADOPAGO_POS_POLLING_INTERVAL` | `5`, limitado a 5–60 segundos; consulta agrupada del estado local. |
| `MERCADOPAGO_ACCESS_TOKEN` | Credencial existente, exclusivamente servidor. |
| `MERCADOPAGO_WEBHOOK_SECRET` | Firma secreta existente. |
| `MERCADOPAGO_SELLER_ID` | Cuenta receptora que debe coincidir con la orden. |

No se instalaron dependencias. Se reutilizó BaconQrCode para generar SVG con margen de cuatro módulos y ZXing ya instalado para verificar su lectura.

## Límites y extensiones

La fase opcional de segunda pantalla **vinculada con carrito en vivo y limpieza entre clientes** no se implementó; no debe confundirse con ampliar el QR en la misma pantalla. Se mantiene posterior al núcleo según la sección 28 del documento.

Tap to Pay se evaluó como extensión: [Mercado Pago para iOS](https://www.mercadopago.com.mx/herramientas-para-vender/point-tap-ios) anuncia disponibilidad en México para iPhone 11 o posterior compatible; [Apple](https://www.apple.com/mx/newsroom/2026/03/apple-brings-tap-to-pay-on-iphone-to-mexico/) confirma su llegada al país. No se verificó una interfaz pública para controlar ese cobro desde este Laravel; no se simula NFC. La API presencial QR requiere otro contrato e identificadores de sucursal/caja y no se mezcló con este checkout online.

La app Flutter conserva autenticación Passport y arquitectura existente. Los contratos JSON del POS siguen su autorización actual; consumirlos en Flutter requeriría implementar la pantalla y contexto de dispositivo/caja correspondiente. No se modificó Flutter ni se declaró disponible allí un cobro que todavía no tiene UI móvil nativa.

No se automatizan reembolsos remotos, importación de liquidaciones/comisiones ni reasignación de pagos de un turno cerrado. El backend detecta reversiones por webhook y consulta periódica de operaciones aplicadas recientes (90 días); las anteriores dependen del webhook o consulta explícita. Un rechazo no libera por sí solo una orden potencialmente reutilizable: cambiar de método requiere confirmación terminal segura.

Antes de habilitar cobros para este comercio, verificar autorización del adquirente, productos admitidos, condiciones de la cuenta y regulación aplicable. Se envían nombres reales; no se oculta ni reclasifica mercancía para eludir restricciones. No se afirma aquí que Mercado Pago haya autorizado esta actividad.

Ver [OPERACION.md](OPERACION.md), [VALIDACION.md](VALIDACION.md) y [ARCHIVOS.md](ARCHIVOS.md).
