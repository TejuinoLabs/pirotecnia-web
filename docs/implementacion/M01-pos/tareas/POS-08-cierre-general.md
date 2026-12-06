# POS-08/09/15/18/19/20 — Cierre general y cuenta anual

## 1. Estado

EN_VALIDACION, 2026-12-06. Web y Flutter implementados. M01 permanece PARCIAL por los límites de la sección 10. Este documento sustituye las propuestas anteriores de modalidad y descuento por producto.

## 2. Reglas confirmadas

Modalidad y descuentos generales. La venta dividida recibe importes netos de contado, crédito y consignación, nunca cantidades por producto. Solo administrador autoriza descuentos/bonificaciones acumulables hasta 100%. Efectivo y transferencia combinables; comprobante opcional. Abonos a la cuenta de temporada del responsable. Temporada por año calendario, iniciada automáticamente, con nombre Temporada YYYY. POS usa siempre la actual sin selector; si hay varias cuentas se elige únicamente al responsable.

## 3. Datos y conservación

`pos_drafts.sale_mode/mode_amounts/discounts` conservan la captura general. `pos_checkouts` tiene UUID único e instantánea cifrada. Clientes mantienen identidad y tipo real de la base. `cashier_customer_revisions` conserva contactos antes/después cifrados. `commercial_seasons.year` es único por cuenta: enero a diciembre. Los registros históricos sin año siguen intactos; un solapamiento impide crear otra temporada hasta revisar la identidad. No se remapean tipos ni se generan clientes ficticios.

## 4. Cálculo y contabilización

Dinero en centavos y reparto proporcional exacto. Los descuentos globales se aplican en orden al remanente; su reparto interno en instantáneas no crea controles por producto. El operador reparte el neto general y debe conservar la suma. Una entrega física contiene toda la mercancía. En operación mixta se reconoce contado más crédito y se registra únicamente el cobro real de contado en la misma cuenta anual. Consignación queda por conciliar. Devoluciones reducen el valor exigible proporcional acumulado sin devolver dos veces la mercancía. Cierre: entregado menos devuelto menos abonado, con saldo o dinero a favor; no se inventa efectivo ni reventa.

## 5. Servicios y contratos

`PosDraftService/Presenter` valida y recupera borrador; `PosDiscountService` calcula; `PosCheckoutService` confirma atómicamente; `PosSeasonPaymentService` congela y recupera abono por UUID; `SeasonService` crea/consulta/cierra. `/cashier/customers` usa identidad real, permisos y UUID para alta/edición. `/sales/{id}/customer` permite corregir contacto conservando dinero, partidas y folio; `/sales/{id}/receipt.pdf` reimprime. `/sales/checkouts` y sus PDFs exponen documentos mixtos con permisos comerciales. La tarea `commercial:start-seasons` corre diariamente a medianoche en el huso de negocio; crea una sola temporada actual por cuenta activa/aprobada y responsable activo. Al crear/habilitar cuenta, consultar el módulo comercial o entrar al POS se comprueba también la temporada actual. No requiere permisos de finanzas del cajero para esta inicialización estructural; conserva los permisos financieros de cada operación. El POST manual histórico conserva `year` autorizado, no nombre ni fechas libres. Validación de fechas de operación contra el año elegido.

## 6. Flujo

```mermaid
flowchart TD
    Z[Inicio de año o acceso al sistema] --> Y[Temporada actual automatica por cuenta habilitada]
    Y --> A[Carrito persistente]
    A --> B[Modalidad y descuentos generales]
    B --> C{Credito consignacion o mixta}
    C -->|Si| D[Responsable autorizado y temporada actual implicita]
    C -->|No| E[Contado con cliente opcional]
    D --> F[Importes netos y cobro real]
    E --> F
    F --> G[UUID y confirmacion atomica]
    G --> H[Una salida y comprobante recuperable]
    H --> I[Abonos devoluciones y cierre anual autorizado]
```

## 7. Clases implementadas

```mermaid
classDiagram
    PosDraftService --> PosDraftPresenter
    PosDraftService --> PosCheckoutService
    PosCheckoutService --> PosDiscountService
    PosCheckoutService --> OperationService
    PosCheckoutService --> PosSeasonPaymentService
    SeasonService --> StatementService
    SeasonService --> OperationService
    CashierCustomerService --> AuditService
```

## 8. Casos de uso

```mermaid
flowchart LR
    V[Vendedor] --> A[Elegir modalidad general]
    V --> B[Repartir importes y cobrar]
    V --> C[Recuperar solicitud y comprobante]
    AD[Administrador] --> D[Autorizar descuentos generales]
    F[Finanzas autorizadas] --> E[Registrar abono anual]
    F --> G[Cerrar temporada sin pendientes]
    S[Gestion de ventas] --> H[Corregir contacto y reimprimir PDF]
```

## 9. Validación

[Evidencia consolidada](../../evidencia/M01-M02-validacion.json): 430 pruebas Laravel/4349 aserciones, 219 Flutter y 25 Node aprobadas. Chrome móvil con APIs simuladas: POS 146 aserciones, matriz 6. Pruebas incluyen reparto exacto, permisos, reintentos, devolución, conciliación de faltante, cierre, cliente/PDF y temporada única por año. Análisis Flutter del alcance sin incidencias; global con 34 avisos previos. MySQL local con respaldos cifrados verificados ; sin operaciones de negocio nuevas.

## 10. Límites y pendientes

No desplegado. Impresora, iPad físico, Safari y dispositivos nativos pendientes. La entrega comercial POS admite unidad física explícita compatible; empaques abiertos/equivalencias pendientes de DP-26 conservan su procedimiento. Mercancía regulada conserva documentos y revisión humana comercial: el POS no los da por aprobados automáticamente. No hay apertura/corte de caja ni reventa propia de distribuidores. M01 no se declara completo mientras estos criterios aplicables permanezcan sin validar.

Actualización de verificación local: reparación aditiva `2026_12_18_000001_repair_missing_pos_price_type` registrada y columna/index presentes. Controlador POS comprobado con los cinco tipos reales sin errores ni ventas/abonos de prueba. [Evidencia de temporada automática](../../evidencia/M01-temporada-automatica.json). Las solicitudes de cobro pendientes conservan su temporada original al recuperar; no se redirige dinero por cambio de año.
