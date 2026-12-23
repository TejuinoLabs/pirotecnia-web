# Consignaciones: operación híbrida

Decisión del propietario del 20-12-2026: [documento completo](REQUERIMIENTOS_MODELO_HIBRIDO.md). Sustituye modalidades por línea para consignaciones. La venta mixta existente conserva su reparto por importes. Las cuentas híbridas se operan mediante entregas independientes con detalle y se supervisan en la sección comercial; no hay otro POS.

**Estado actual:** implementación y verificación automática local completadas; consultar el [cierre posterior](cierre-local-2026-12-20.md). La cadena completa y la concurrencia InnoDB ya pasaron; permanecen aceptación física y ensayo de datos representativos antes de publicar.

## Diagnóstico y límites de reutilización

Se reutilizan `commercial_accounts`, `commercial_members`, `commercial_seasons`, `commercial_operations`, `commercial_lines`, `commercial_ledger` y los comprobantes/capturas. La nueva cuenta lleva `consignment_model=hybrid`; cada temporada indica `consignment_kind=stand|person` y estado operativo. No se infiere que una cuenta histórica sea de un tipo nuevo ni se inventan productos para importes antiguos. Las cuentas históricas mantienen sus contratos, presentaciones, precios y reglas previas.

`ConsignmentService` concentra saldo, reserva de devoluciones/abonos, documentos, valoración diferida, revisión, reembolso y liquidación. `ConsignmentAccess` adapta las concesiones existentes a sucursal real o cuenta comercial real. Se reutilizan `Fixed`, `IdempotencyService`, `InventoryTransaction`, `InventoryMovementService`, `AuditService`, `CaptureMedia`, `PosPriceService` y `ProductIdentifierLookup`. No hay dependencias nuevas, otro ledger, autenticación ni catálogo duplicados.

El tipo de cliente sigue saliendo de `clients.client_type_id` y determina la matriz de precios. Persona/puesto es un comportamiento financiero de la temporada, no una tarifa ni un rol. El responsable interno inicial no se convierte en cliente ni recibe otra identidad; el cliente existente queda vinculado por ID. Un cliente con vínculo verificado o miembro activo consulta únicamente sus cuentas; el vínculo no concede escrituras internas.

## Uso desde el POS web y Flutter

1. Seleccionar sucursal y cliente registrado usando los controles existentes. El POS consulta automáticamente las consignaciones del cliente. Una cuenta activa no fuerza a vender en consignación.
2. Abrir **Consignaciones del cliente** (web) o **Consignaciones** en el menú del POS Flutter. Elegir cuenta/temporada o crearla para ese cliente. Varias temporadas no mezclan mercancía ni dinero.
3. Armar el carrito habitual con búsqueda, familias/alias, presentaciones y los mecanismos de identificación existentes. Elegir resurtir/entregar. El servidor vincula el borrador guardado a esa cuenta y revalida propietario, dispositivo, revisión, cliente y sucursal. La marca sobrevive a una recarga; el cobro ordinario del borrador marcado queda rechazado. Para cambiar de intención hay una acción explícita de volver a venta ordinaria.
4. Revisar saldo anterior, valor conocido, saldo estimado, presentaciones y cantidades. Confirmar la entrega. No registra dinero ni venta definitiva. Tras la respuesta, vaciar únicamente el carrito entregado y conservar cliente/tarifa para la siguiente operación. Un fallo conserva el carrito y el identificador; un reintento no agrega otra entrega.
5. Abonar o devolver sin tocar el carrito actual. El servidor permite consultar el saldo resultante antes de registrar; la web actualiza la proyección al capturar. Los abonos reportados necesitan otra identidad para validarse. El corte de caja refleja el dinero físicamente recibido una vez, aun mientras está en revisión; el saldo financiero cambia al validarlo. Rechazar un abono no elimina dinero: requiere conciliación/reversión explícita.
6. Para devolver, seleccionar la entrega original con precio histórico. Buscar por nombre/SKU o identificar QR/barras (cámara o lector/entrada de código); la identificación no registra devoluciones ni agrega artículos al carrito. Solo se ofrecen entregas de esa cuenta con cantidad susceptible de devolución. Si hay precios diferentes, el usuario elige el origen. Se capturan presentaciones cerradas y otra identidad acepta físicamente.

La pantalla administrativa está en `/commercial/consignments`, enlazada desde la sección comercial existente. Tiene indicadores separados de deuda y crédito, filtros por cliente/tipo/año/estado/saldo/precios/fechas, paginación, mercancía, movimientos, abonos, devoluciones, cortes, comprobantes y auditoría autorizada. Entregas/resurtidos redirigen al mismo POS y no reemplazan un carrito ocupado. CSV exige consultar reportes y exportar en la cuenta/sucursal real. Se protegen cadenas que podrían ejecutarse como fórmulas de hoja de cálculo.

## Reglas verificables

El único saldo híbrido es `entregado − devuelto − abonado validado + reembolsado ejecutado`, reconstruido de los movimientos confirmados y contrastado con el libro existente. Las valorizaciones posteriores y reversiones aportan deltas identificados. No hay saldo acumulado editable. Dinero en centavos; cantidades comerciales y físicas en milésimas enteras. Solo la frontera del motor de inventario existente recibe cantidad física decimal.

- **Puesto:** permite resurtir con deuda o crédito; sobrepago exige facultad y confirmación explícita. Se conserva el saldo a favor hasta ejecutar el reembolso.
- **Persona:** impide sobrepago ordinario, considerando también los pagos pendientes para impedir reservas dobles. Una devolución posterior a un abono que genere crédito exige `return.credit`, otra identidad y luego reembolso explícito. No se alteran pagos anteriores.
- Cada entrega registra producto, presentación, cantidad comercial, equivalencia física y precio histórico. Se acepta precio pendiente con permiso propio, distinto de cero; el saldo se marca provisional y no se permite liquidar. Asignar un precio genera un documento y auditoría propios, sin modificar matriz ni recibo original. La reversión de una entrega compensa también su valoración posterior.
- Se conservan equivalencias de presentaciones cerradas. Si la presentación abre un empaque de inventario, se exige usar el procedimiento de apertura/regularización existente; no se redondean salidas ni se cambia la presentación comercial.
- Un faltante digital necesita autorización y confirmación física; se mueve únicamente el stock registrado disponible y se crea la conciliación existente por el resto. No se admite liquidar ni devolver/revertir físicamente esa partida hasta conciliar el faltante. No se ignoran reservas ni protección de inventario.
- Mercancía regulada conserva permiso, referencia, revisión humana y documento real PDF/imagen privado. Una casilla sola no lo sustituye. Los abonos no requieren archivos adjuntos.
- Transferir a consignación mueve de sucursal a custodia de la cuenta. Devolver aceptado hace el movimiento inverso. Abonos y reembolsos no mueven mercancía. La liquidación retira de custodia de terceros la mercancía explícitamente conciliada como vendida; no vuelve a descontar la matriz ni genera otro cargo por la entrega. El documento comercial de venta definitiva reconoce ese valor, sin duplicar entradas de dinero ni una venta ordinaria.
- El corte parcial guarda una fotografía de importes, movimientos y mercancía declarada; lo cerrado que permanece no se devuelve. Permite resurtido posterior. Se muestra vendido reportado y existencia declarada **a la fecha del corte**, sin inferirlos del dinero ni presentarlos como conteo actual.
- El corte definitivo queda pendiente si hay deuda/crédito, precio pendiente, mercancía sin conciliar, operaciones por revisar o stock administrativo pendiente. Solo con todo resuelto se liquida. Cero saldo no cierra una cuenta automáticamente. Una cuenta liquidada rechaza movimientos ordinarios; reapertura exige otra identidad autorizada, motivo y auditoría.
- Reembolsos: solicitud, autorización independiente vigente y ejecución por otra identidad. El importe no puede superar el crédito libre; la salida de caja ocurre una vez al ejecutar. Las reversiones son documentos compensatorios independientes; no borran el original. Primero se resuelven dependencias (devoluciones/ventas o inventario pendiente) para revertir una entrega.

## Caja, permisos y compatibilidad

Las operaciones monetarias nuevas requieren turno propio en la sucursal de la cuenta, también para un operador de autorización legado. Esta condición es exclusiva de las nuevas consignaciones; no altera el comportamiento financiero histórico. `pos_shift_documents` enlaza cada operación una vez y separa efectivo, transferencia, tarjeta y otros. Tarjeta/otros son registros de medios de las cuentas híbridas según el nuevo documento, sin integración con pasarela ni cobro externo; el POS ordinario conserva sus medios anteriores. La cifra de efectivo es neta del cambio. El corte del POS y el de consignación son documentos diferentes.

Permisos `consignments.*`: view, create, deliver, restock, payment, payment.approve, overpay, return, return.approve, return.credit, price, price.pending, cut.partial, cut.final, refund.authorize, refund.execute, reverse, reopen, reports y audit. Se verifican en servidor y por recurso; no se mezclan dos concesiones incompletas. Consulta propia por vínculo comercial no concede ninguna de estas escrituras. Vendedor captura y solicita; encargado revisa dentro de su ámbito; Finanzas consulta/revisa sin recibir custodia. Una persona multirrol no cuenta como dos firmas. Las plantillas no asignan usuarios reales.

`RolePermissionsSeeder` solo amplía plantillas anteriores conocidas, sin sobrescribir personalizaciones/denegaciones ni activar cuentas. No se ejecutó en la base habitual. Las superficies históricas de captura y precios rechazan escribir una cuenta híbrida; lectores de cuenta/portal reciben una proyección explícita del modelo nuevo. Los filtros históricos incompatibles piden usar la nueva vista por temporada en vez de devolver cálculos incorrectos.

## Migración y recuperación

Migración aditiva: `2026_12_30_000010_extend_commercial_hybrid_consignments.php`. Agrega modelo/sucursal a cuentas, tipo/estado a temporadas, origen/reversión única a operaciones, cantidades/equivalencia comercial a líneas, destino de consignación a borradores y tarjeta/otros a enlaces de caja. FK restrictivas e índices; no toca datos históricos ni asigna temporadas por inferencia. Cuentas antiguas quedan `legacy`.

Antes de publicar: respaldo y ensayo de la cadena completa en una copia MySQL, revisar bloqueos/índices y desplegar migración antes del código dependiente, aplicar plantillas explícitamente, revisar ámbitos de personas y cajas, validar dispositivos y permisos de cámara. El DDL nuevo se ensayó en MySQL desechable. En la continuación se corrigió el error 1055 del preflight de `2026_12_04_000005`, manteniendo la guardia de duplicados y el modo estricto. La cadena completa, veinte casos de dominio/Passport y cuatro carreras de procesos pasaron en MySQL 9.2.0/InnoDB desechable. Ver [cierre y reproducción](cierre-local-2026-12-20.md). Esto no sustituye el ensayo previo al despliegue con una copia de datos representativa.

No hay reversión destructiva automática del esquema con historia. Para detener la adopción, dejar de crear cuentas nuevas, conservar lecturas/datos y terminar o conciliar borradores/abonos. Nunca quitar columnas o restaurar una copia vieja sobre movimientos posteriores. Registros antiguos únicamente por importe permanecen identificados como históricos; su conciliación necesita revisión humana, sin fabricar mercancía ni migrarlos masivamente.

## Diagramas

```mermaid
flowchart TD
    A[Cliente y sucursal en POS existente] --> B{Operación}
    B --> C[Venta ordinaria o mixta compatible]
    B --> D[Cuenta y temporada de consignación]
    D --> E[Entrega o resurtido con detalle]
    D --> F[Abono o devolución reportados]
    F --> G[Revisión independiente]
    D --> H[Corte parcial o definitivo]
    H --> I{Mercancía, precios y saldo resueltos}
    I -->|No| J[Pendiente de liquidación]
    I -->|Sí| K[Venta comercial definitiva y cierre]
    G --> L[Libro y custodia existentes]
    E --> L
    J --> D
```

```mermaid
classDiagram
    class ConsignmentService
    class ConsignmentAccess
    class InventoryMovementService
    class IdempotencyService
    class PosShiftService
    class CommercialOperations
    class PosDraft
    ConsignmentService --> ConsignmentAccess
    ConsignmentService --> InventoryMovementService
    ConsignmentService --> IdempotencyService
    ConsignmentService --> PosShiftService
    ConsignmentService --> CommercialOperations
    ConsignmentService --> PosDraft
```

```mermaid
flowchart LR
    V[Vendedor] --> E([Entregar y resurtir con carrito existente])
    V --> A([Reportar abono y devolución])
    R[Responsable independiente] --> B([Validar recepción, abono y reembolso])
    F[Finanzas] --> C([Consultar y conciliar cuentas autorizadas])
    P[Persona o encargado asignado] --> D([Consultar exclusivamente sus cuentas y comprobantes])
```

Ver [API](API.md), [aceptación](ACEPTACION.md) y [bitácora](avance.md) para resultados ejecutados y límites reales.
