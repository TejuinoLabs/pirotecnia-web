# Envío por cuenta y Checkout del catálogo público

Fecha: 2026-12-20. Estado: implementado localmente; conexión externa pendiente.

## Contexto

El usuario solicita cerrar cuentas sin motivo, recuperar fotografías, descargar notas antes del cobro, sumar el envío al total y elegir entrega y pago en el catálogo. Confirma tarifas configurables y cobro automático con Mercado Pago. Se deben conservar los motores actuales de venta e inventario y trabajar localmente.

## Decisión

- Extender el borrador existente con un importe de envío en centavos y conservarlo en la venta y en el recibo. Los descuentos siguen afectando a los productos. El envío se cobra al momento; en una distribución mixta se exige que lo cubra contado.
- Reutilizar `CashierReceiptPdf` para documentos pendientes claramente rotulados. Leer una nota no registra dinero ni movimientos físicos.
- Servir imágenes privadas de productos por una ruta autenticada del POS. Las referencias almacenadas con firmas vencidas se resuelven mediante autorización vigente, sin publicar medios privados.
- Conservar la solicitud pública como pedido revisable y agregarle un único intento durable de Orders/Checkout Pro. Guardar por separado su estado de pago; el estado logístico no constituye confirmación de dinero.
- Confirmar exclusivamente después de consultar al proveedor desde el servidor y validar comercio, referencia, moneda e importe. El retorno del navegador es navegación, no evidencia de pago.
- Una venta de un pedido aprobado usa un medio externo y recibe cero efectivo adicional. El cobro se distingue del cajón de efectivo y no se repite al finalizar la entrega.
- Preservar los documentos financieros anteriores: cancelación/reembolso del intento no elimina su registro. Los cambios de importe quedan bloqueados durante un pago activo. Una nueva order posterior a una cancelación requiere otro pedido en esta iteración.

```mermaid
sequenceDiagram
    actor Cliente
    participant Catálogo
    participant Pedido
    participant MercadoPago
    participant Cola
    participant POS
    Cliente->>Catálogo: Productos, entrega y método de pago
    Catálogo->>Pedido: Resolver importes y persistir solicitud
    alt Mercado Pago configurado
        Pedido->>MercadoPago: Crear order con cuerpo y clave durables
        MercadoPago-->>Cliente: Checkout alojado
        Cliente->>MercadoPago: Pagar
        MercadoPago->>Cola: Webhook validado
        Cola->>MercadoPago: Consultar order vigente
        Cola->>Pedido: Registrar confirmación e importe verificados
    else Efectivo o transferencia
        Pedido-->>Cliente: Solicitud pendiente de revisión y cobro
    end
    POS->>Pedido: Revisar, preparar y recuperar pago
    POS->>POS: Finalizar mediante el motor existente
    Note over POS: Si ya está pagado en línea, no recibir otro cobro
```

## Consecuencias

Se agrega una migración, configuración de secretos en backend y un job de consulta al proveedor. No hay SDK nuevo ni captura de tarjeta en el sitio. Se conservan las comprobaciones logísticas y regulatorias. Se actualizan conciliaciones comerciales para que el envío cobrado no se transforme en devolución de mercancía.

La ausencia de originales de imágenes se reporta como un problema de datos; no se fabrica una recuperación. La activación del proveedor requiere credenciales, webhook HTTPS y worker, seguidos de pruebas externas. No se publicaron cambios.
