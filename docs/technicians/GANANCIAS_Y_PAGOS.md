# Ganancias y pagos a técnicos

> Implementación inicial. La operación, filtros y conciliación vigentes se describen en [Refactor de UX](UX_REFACTOR.md). Los históricos sin revisar ya no se presentan como deuda.

Implementación del 13 de diciembre de 2026. Moneda: MXN.

## Problema resuelto

`employee_event.salary` guardaba un importe acordado, sin un libro de pagos. No distinguía compensación faltante, abono, anticipo, liquidación ni reversión. El sueldo general del empleado no demuestra un acuerdo por evento y nunca se toma como sustituto automático.

El módulo conserva ese campo histórico y añade obligaciones independientes con sus componentes, versión y auditoría. Los pagos y sus distribuciones se registran por separado. La aplicación y el panel consultan la misma proyección del servidor.

## Uso

1. Panel → Personal → **Pagos a técnicos**. También se accede desde el detalle del evento.
2. Seleccionar un técnico y revisar sus acuerdos. **Configurar compensación** permite definir base negociada, bonos, viáticos, ajuste autorizado, notas internas y un acuerdo por cancelación opcional.
3. Guardar el acuerdo. Un importe explícito en cero es válido; un importe faltante sigue pendiente de configurar.
4. En **Registrar pago**, marcar uno o varios eventos del mismo técnico. Se propone su saldo disponible; reducirlo registra un abono. **Seleccionar todos** permite liquidar los saldos mostrados.
5. Revisar el total, fecha, método, referencia y comprobante opcional; confirmar. El folio identifica una sola transacción, aunque cubra varios eventos.
6. **Historial** permite descargar comprobante, consultar adjunto y, con permiso independiente, revertir el pago completo indicando un motivo. No se eliminan pagos confirmados.
7. Flutter → Mi espacio / menú → **Mis ganancias**. Desde un evento también se abre su propia compensación. Hay filtros por semana, mes, año, intervalo personalizado, todo el historial y estado.

Las fechas de eventos delimitan el resumen y las asignaciones. Las fechas de pago y el método filtran el historial, sin cambiar retroactivamente los saldos. El filtro de estado afecta el listado de acuerdos. Los pagos de varios eventos se presentan completos en el historial; los saldos se suman por distribución, nunca por el importe completo repetido.

## Reglas financieras

- Importes de entrada como cadenas decimales y cálculo exclusivamente en centavos enteros de 64 bits. Hasta diez dígitos enteros y dos decimales, compatible con el sueldo por evento existente. Solo ajustes autorizados admiten signo negativo; el total no puede ser negativo.
- Base + bonos + viáticos + ajuste = total acordado. Al cancelar, solo el acuerdo explícito por cancelación es pagadero.
- Evento administrativo `closed` o protocolo móvil `closed` confirma ganancias; la cancelación prevalece. No se infiere realización por la fecha del calendario.
- Próximos eventos conservan compensación estimada. Un anticipo se incluye en recibido, pero no confirma ganancias.
- Saldo confirmado = máximo entre cero y confirmado menos pagos vigentes de esa obligación.
- Disponibilidad de pago = acuerdo aplicable menos pagos vigentes. No admite sobrepago.
- Resumen: `paid = confirmed_paid + advance_paid + review_credit`; `confirmed = confirmed_paid + outstanding`.
- Un anticipo previo a una cancelación no desaparece: se muestra como importe por conciliar hasta definir compensación por cancelación o registrar una reversión apropiada.
- El evento global se considera pagado únicamente si todos sus técnicos están pagados. Filtrar un técnico en el panel no convierte por sí solo al evento en liquidado.
- Cada pago conserva su fecha, actor, referencia, componentes distribuidos y versión del acuerdo. Los cambios posteriores del acuerdo conservan las distribuciones anteriores y sus auditorías.
- Una reducción del acuerdo por debajo de lo pagado se rechaza. Una edición desactualizada se rechaza mediante versión.
- Una obligación configurada sobrevive a retirar al técnico del operativo. Los modelos de evento y empleado bloquean su eliminación si tiene acuerdos financieros; usar cancelación o desactivación.
- El campo heredado del formulario de eventos se conserva para asignaciones sin acuerdo. Una vez creado el acuerdo financiero, sus importes se editan en Pagos a técnicos; la vía heredada impide cambios silenciosos del sueldo.

## Persistencia y concurrencia

Migración aditiva `2026_12_13_120000_create_technician_earnings_ledger.php`. No convierte salarios faltantes en cero ni inventa pagos históricos. Las asignaciones históricas con sueldo explícito se muestran, pero deben guardar un acuerdo antes de registrar pagos.

Se reutiliza `InventoryTransaction`: bloqueo global ya compartido con edición/asignación de eventos, bloqueo de empleado, evento y obligación; transacción con reintento. SQLite adquiere primero el bloqueo de escritura existente. MySQL/MariaDB requieren tablas transaccionales InnoDB y la fila de control existente. Las restricciones únicas de empleado/evento, UUID de pago y pago/obligación complementan los bloqueos.

Un reintento con el mismo UUID y contenido devuelve el mismo folio. Reutilizarlo con otro contenido se rechaza. La reversión tiene una restricción única por pago y es idempotente. La prueba con procesos simultáneos usa exclusivamente un archivo SQLite temporal y aislado; no demuestra por sí sola la configuración de aislamiento de producción.

```mermaid
erDiagram
  EVENTS ||--o{ TECHNICIAN_COMPENSATIONS : genera
  EMPLOYEES ||--o{ TECHNICIAN_COMPENSATIONS : acuerda
  EMPLOYEES ||--o{ TECHNICIAN_PAYMENTS : recibe
  TECHNICIAN_COMPENSATIONS ||--o{ TECHNICIAN_PAYMENT_ALLOCATIONS : aplica
  TECHNICIAN_PAYMENTS ||--|{ TECHNICIAN_PAYMENT_ALLOCATIONS : distribuye
  TECHNICIAN_PAYMENTS ||--o| TECHNICIAN_PAYMENT_REVERSALS : revierte
  USERS ||--o{ TECHNICIAN_PAYMENTS : registra
  USERS ||--o{ INVENTORY_AUDITS : audita
```

```mermaid
stateDiagram-v2
  [*] --> SinCompensacion
  SinCompensacion --> Estimada: Guardar acuerdo / evento próximo
  SinCompensacion --> Pendiente: Guardar acuerdo / evento completado
  Estimada --> Parcial: Anticipo
  Estimada --> Pendiente: Completar sin pagos
  Pendiente --> Parcial: Abono
  Parcial --> Pagado: Cubrir importe aplicable
  Pendiente --> Pagado: Pago completo
  Pagado --> Parcial: Revertir uno de varios pagos
  Pagado --> Pendiente: Revertir todos los pagos
  Estimada --> Cancelado: Cancelar sin compensación
  Parcial --> PorConciliar: Cancelar con anticipos
  PorConciliar --> Parcial: Acordar compensación de cancelación
```

```mermaid
sequenceDiagram
  actor Admin as Administración
  participant API as Controlador
  participant Libro as EarningsService
  participant DB as Base de datos
  participant Avisos as Bandeja / cola FCM
  Admin->>API: Técnico, UUID, método, fecha, distribuciones
  API->>API: Autorizar y validar campos / adjunto
  API->>Libro: Registrar pago
  Libro->>DB: Transacción y bloqueos
  Libro->>DB: Comprobar UUID, acuerdos y saldos
  alt UUID ya registrado con los mismos datos
    Libro-->>API: Folio existente
  else Operación nueva y válida
    Libro->>DB: Pago + distribuciones + auditoría + aviso
    DB-->>Libro: Confirmar transacción
    Libro->>Avisos: Encolar push después del commit
    Libro-->>API: Folio nuevo
  end
  API-->>Admin: Confirmación / errores en español
```

## Seguridad y notificaciones

Permisos independientes: `technicians.view`, `technicians.configure`, `technicians.pay`, `technicians.reverse`. Los administradores generales reciben los nuevos permisos, respetando denegaciones explícitas. Otros roles requieren asignación explícita; el perfil de finanzas no los obtiene automáticamente.

La política `TechnicianPaymentPolicy` y los servicios aplican permisos del actor. Los técnicos acceden solo a sus empleados vinculados y activos, usando el permiso ya existente `events.view_assigned`; los parámetros recibidos no amplían ese alcance. No reciben notas administrativas, actores internos ni claves de idempotencia.

Adjuntos privados: PDF/JPG/PNG hasta 5 MB; sin rutas públicas. Los enlaces móviles de comprobantes duran cinco minutos, cifran usuario/folio/caducidad y vuelven a validar cuenta y permisos al abrirlos. Las respuestas de descarga son privadas y no se almacenan en caché pública.

Se reutilizan la bandeja de notificaciones y Firebase existentes. Registro de pago, cambio de compensación y reversión generan aviso. El push se encola después del commit y muestra un texto genérico sin importes; requiere worker y configuración Firebase existentes. La bandeja del servidor conserva el aviso aunque no haya token o entrega push.

Flutter incorpora destino `earnings` a notificaciones; la sección también permite consultar la bandeja del servidor. No persiste información financiera en disco. Descarta respuestas atrasadas o recibidas tras cambiar de sesión.

## Rutas

| Canal | Ruta | Uso |
|---|---|---|
| Panel | `/technician-payments` | Resumen, acuerdos, saldos, historial y exportaciones |
| Panel | `/technician-payments/compensation/{employee}/{event}` POST | Configurar acuerdo |
| Panel | `/technician-payments/payments` POST | Pago individual o de varios eventos |
| Panel | `/technician-payments/payments/{payment}/reverse` POST | Reversión completa |
| Panel | `/technician-payments/payments/{payment}/receipt` GET | PDF del pago |
| Panel | `/technician-payments/payments/{payment}/attachment` GET | Adjunto privado |
| API administración | `/api/technician-payments` GET | Misma proyección y filtros del panel |
| API administración | `/api/technician-payments/compensation/{employee}/{event}` POST | Acuerdo |
| API administración | `/api/technician-payments/payments` POST | Pago |
| API administración | `/api/technician-payments/payments/{payment}/reverse` POST | Reversión |
| API técnico | `/api/technician/earnings` GET | Datos exclusivamente propios |
| API técnico | `/api/technician/earnings/payments/{payment}/link` GET | Enlace temporal a PDF / adjunto |
| API técnico | `/api/technician/earnings/payments/{payment}/receipt` GET | PDF con autenticación |
| API técnico | `/api/technician/earnings/payments/{payment}/attachment` GET | Adjunto con autenticación |

```mermaid
flowchart LR
  Panel --> Personal --> PagosATecnicos[Pagos a técnicos]
  DetalleEvento[Detalle del evento] --> PagosATecnicos
  PagosATecnicos --> Acuerdos
  PagosATecnicos --> Abonos[Pago individual o varios eventos]
  PagosATecnicos --> Historial --> Comprobantes
  PagosATecnicos --> Reportes[CSV / PDF]
```

```mermaid
flowchart LR
  MiEspacio[Mi espacio / menú] --> MisGanancias[Mis ganancias]
  Evento[Detalle de mi evento] --> Compensacion[Mi compensación y pagos]
  Compensacion --> MisGanancias
  MisGanancias --> Periodos[Semana / mes / año / personalizado / todo]
  MisGanancias --> Desglose[Desglose por evento]
  MisGanancias --> Pagos[Historial de pagos]
  Pagos --> Comprobante[Comprobante PDF / adjunto]
  Notificaciones --> MisGanancias
```

## Archivos principales

- Persistencia: migración y modelos `TechnicianCompensation`, `TechnicianPayment`, `TechnicianPaymentAllocation`, `TechnicianPaymentReversal`.
- Dominio: `app/Services/Technicians/EarningsService.php`; auditoría y transacciones existentes.
- Presentación: `EarningsController`, vistas `resources/views/technicians`, rutas, catálogos de permisos/navegación e integración del detalle/formulario de eventos.
- Notificaciones: método `MobileNotificationService::earnings`, `PushEarningsNotification` y destino móvil.
- Flutter: `features/employee/earnings/earnings_model.dart` y `earnings_screen.dart`, router, menú, detalle del evento y notificaciones.
- Pruebas: `tests/Feature/Technicians`, `tests/Browser/technician-payments.test.mjs`, render aislado y `test/features/earnings/earnings_test.dart` en Flutter.

## Aceptación y verificación

- [x] Acuerdos distintos por técnico; faltante diferente de cero; conservación de salarios históricos.
- [x] Componentes exactos, descuentos autorizados, versión optimista y protección de importes ya pagados.
- [x] Abonos, anticipos, pagos completos y de varios eventos; UUID idempotente y saldos transaccionales.
- [x] Reversiones auditadas, historial conservado y cancelaciones conciliables.
- [x] Panel, resumen por evento, filtros, selección múltiple con total y exportación CSV/PDF.
- [x] Flutter con totales del servidor, desglose, filtros, comprobantes y errores recuperables.
- [x] Aislamiento entre técnicos, bloqueo de escritura y comprobantes privados con caducidad.
- [x] Prueba de pagos simultáneos con dos procesos sobre SQLite aislado.
- [x] Pruebas de interfaz móvil con texto ampliado y pruebas del navegador en escritorio/iPad/móvil.

Consultar resultados concretos de ejecución en el informe de entrega. No se ejecutan migraciones sobre la copia local del negocio ni sobre producción durante estas pruebas.

## Despliegue y límites

Desplegar backend y activos compilados, respaldar y ejecutar la migración aditiva en el procedimiento de despliegue autorizado, reiniciar workers y publicar la app Flutter. Actualizar la sesión/permisos de la app para recibir la nueva entrada del menú. No es necesario volver a sembrar roles. Revisar acuerdos históricos antes de pagar.

No ejecutar rollback destructivo de estas tablas una vez que contengan movimientos: conservar datos y corregir mediante migración posterior. La verificación local no sustituye probar aislamiento MySQL/MariaDB de producción, entrega FCM real o dispositivos físicos. Los pagos son registros administrativos del dinero entregado; el sistema no ejecuta transferencias bancarias ni devoluciones automáticamente.

## Informe de pruebas ejecutadas

- Regresiones PHP relacionadas: **77 pruebas, 911 aserciones aprobadas**, incluyendo autorización existente, sueldos por evento y API operativa móvil. Comando: `php85 -d memory_limit=512M vendor/bin/phpunit --filter 'Earnings|EventEmployeeSalary|AuthorizationTest|TechnicianMobileApiTest'`.
- Comprobación final del módulo tras ajustes de privacidad: **14 pruebas, 148 aserciones aprobadas**, incluyendo los dos procesos concurrentes. Comando: `php85 -d memory_limit=512M vendor/bin/phpunit tests/Feature/Technicians`.
- Flutter: **18 pruebas aprobadas** entre ganancias, autorización y resumen del detalle de eventos. El analizador de ganancias, navegación y notificaciones termina sin incidencias. El detalle antiguo conserva una advertencia previa por `_buildPrimaryActionSection` sin utilizar.
- Navegador: selección individual y múltiple, limpieza, disponibilidad de confirmación, importes exactos y ausencia de desbordamiento horizontal en **1280×900**, **768×1024** y **390×844**. Comandos: `php85 tests/Browser/render-technician-payments.php` y `node tests/Browser/technician-payments.test.mjs`.
- `npm run build`, Pint de los archivos nuevos y `git diff --check`: aprobados.
- Comprobante PDF real generado, texto verificado y página renderizada inspeccionada; no expone notas privadas al técnico.

No se afirma que se haya ejecutado nuevamente toda la suite histórica del repositorio. La validación física de iPad/teléfono, MySQL/MariaDB y entrega Firebase permanece como comprobación del despliegue.
