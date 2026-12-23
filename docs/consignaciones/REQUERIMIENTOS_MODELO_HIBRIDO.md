# Implementación de consignaciones mediante modelo híbrido — Pirotecnia San Rafael

## 1. Objetivo

Actualizar el plan maestro y la implementación actual del sistema de Pirotecnia San Rafael para incorporar un modelo híbrido de consignaciones, utilizando el POS como punto central de operación y una sección administrativa para el seguimiento, supervisión, conciliación y liquidación de cuentas.

Esta decisión sustituye el requerimiento anterior de implementar modalidades por línea como mecanismo para administrar consignaciones.

El objetivo es adaptar el sistema a la operación real del negocio, priorizando la rapidez, facilidad de uso, trazabilidad y reutilización de la infraestructura existente.

## 2. Instrucciones iniciales

Antes de modificar código:

1. Revisa el archivo AGENTS.md y los estándares de ingeniería del proyecto.
2. Revisa el plan maestro y las fases de implementación existentes.
3. Analiza la implementación actual del POS.
4. Analiza los módulos existentes de:
   - Clientes.
   - Tipos de clientes.
   - Productos.
   - Presentaciones.
   - Precios.
   - Inventario.
   - Ventas.
   - Consignaciones.
   - Cuentas por cobrar.
   - Movimientos de caja.
   - Pagos.
   - Usuarios, roles y permisos.
   - API para aplicaciones móviles.
5. Identifica qué funcionalidades pueden reutilizarse.
6. Identifica inconsistencias entre la implementación actual y las
   reglas de negocio descritas en este documento.
7. Actualiza el plan maestro y las fases correspondientes.

Después del diagnóstico, continúa con la implementación progresiva.

No te limites a generar documentación o recomendaciones.

Evita reconstruir funcionalidades que ya existen y funcionan correctamente.

## 3. Decisión sobre modalidades de venta

Conservar el reparto por importes de las ventas mixtas existentes para las operaciones compatibles con dicho modelo.

No implementar modalidades por línea dentro del carrito como solución para las consignaciones.

Las consignaciones deberán manejarse mediante una cuenta corriente independiente, vinculada al cliente o puesto y operada desde el mismo POS.

Las operaciones disponibles deberán contemplar:

- Venta de contado.
- Venta a crédito.
- Venta mixta compatible con el modelo existente.
- Entrega a consignación.
- Resurtido de consignación.
- Abono a consignación.
- Devolución de consignación.
- Liquidación de consignación.

Una entrega a consignación debe identificar exactamente los productos,
presentaciones, cantidades y precios entregados.

No permitir que una consignación nueva quede representada únicamente
por un importe monetario sin detalle de mercancía.

Cuando en una misma visita el cliente solicite mercancía de contado
y mercancía a consignación, permitir registrar ambas operaciones
consecutivamente desde el POS, conservando el cliente seleccionado
y evitando duplicar capturas innecesarias.

Preservar las operaciones históricas y su comportamiento original.

## 4. Modelo de negocio

Una consignación representa una cuenta abierta asociada a una persona
o puesto durante un periodo determinado.

Durante su vigencia pueden existir:

- Múltiples entregas de mercancía.
- Resurtidos.
- Abonos parciales.
- Devoluciones.
- Reembolsos.
- Cortes parciales.
- Liquidaciones definitivas.

Cada operación deberá generar un movimiento independiente dentro del
estado de cuenta.

Los pagos se aplican al saldo general de la consignación.

No es necesario que el usuario indique qué producto está pagando.

La entrega de mercancía a consignación no debe contabilizarse
automáticamente como una venta definitiva ni como dinero recibido.

## 5. Tipos de consignación

Separar el tipo de cliente comercial del tipo de consignación.

### Tipo de cliente comercial

Mantener los tipos existentes:

- Público general.
- Medio mayorista.
- Mayorista.
- Distribuidor.
- Especial.
- Otros tipos configurados actualmente.

El tipo de cliente comercial determina los precios aplicables.

### Tipo de consignación

Implementar los siguientes comportamientos:

- Puesto.
- Persona.

El tipo de consignación determina las reglas de operación financiera,
independientemente del tipo de cliente comercial.

Un distribuidor puede tener una consignación de tipo persona o puesto.

Evitar duplicar clientes para implementar esta funcionalidad.

## 6. Consignación para puestos

Los puestos reciben mercancía durante una temporada y realizan
entregas de dinero conforme van vendiendo.

Pueden solicitar mercancía adicional en múltiples ocasiones.

Al realizar un corte se contabiliza la mercancía devuelta en
presentaciones cerradas y se determina el importe que corresponde
liquidar.

### Reglas

- Permitir entregas múltiples.
- Permitir resurtidos independientemente del saldo actual.
- Permitir abonos parciales.
- Permitir recibir dinero superior al saldo pendiente.
- Permitir saldos a favor del puesto.
- Permitir devoluciones de mercancía cerrada.
- Permitir reembolsar excedentes.
- Permitir cortes parciales.
- Permitir cortes definitivos.
- Mantener el historial completo de movimientos.

### Ejemplo A

Mercancía entregada: $5,000
Mercancía devuelta: $1,000
Dinero recibido: $10,000

Mercancía a cobrar: $4,000
Saldo resultante: -$6,000

El sistema debe indicar:

"Debes devolver $6,000 al puesto."

Al registrar el reembolso de $6,000, el saldo deberá quedar en cero.

### Ejemplo B

Mercancía entregada: $5,000
Mercancía devuelta: $1,000
Dinero recibido: $3,000

Mercancía a cobrar: $4,000
Saldo resultante: $1,000

El sistema debe indicar:

"El puesto debe entregar $1,000."

## 7. Consignación para personas

Las personas reciben mercancía y pueden devolver las presentaciones
cerradas que no hayan vendido.

Posteriormente liquidan el importe correspondiente.

### Reglas

- Permitir entregas múltiples.
- Permitir resurtidos.
- Permitir abonos parciales hasta el saldo disponible.
- No permitir recibir dinero superior al saldo pendiente.
- Registrar las devoluciones antes del pago definitivo.
- Calcular automáticamente el importe a liquidar.
- Evitar generar saldos a favor mediante sobrepagos.

Cuando una devolución posterior a un abono genere un posible saldo
a favor, solicitar autorización de un responsable y resolver el
excedente mediante un procedimiento explícito y auditable.

Nunca eliminar pagos anteriores, modificar importes históricos ni
descartar mercancía devuelta para ocultar una diferencia.

### Ejemplo

Mercancía entregada: $5,000
Mercancía devuelta: $1,000
Total a pagar: $4,000

El sistema deberá impedir registrar un pago ordinario de $5,000.

## 8. Cálculo financiero

Implementar una única fuente de verdad para el cálculo del saldo.

Saldo pendiente =
    Total de mercancía entregada
    - Total de mercancía devuelta
    - Total de abonos recibidos
    + Total de reembolsos realizados

Interpretación:

- Saldo positivo: el cliente debe dinero a San Rafael.
- Saldo negativo: San Rafael debe dinero al cliente.
- Saldo cero: cuenta financieramente equilibrada.

Utilizar importes decimales de precisión fija o centavos enteros,
según los estándares actuales del proyecto.

No utilizar operaciones de punto flotante para cálculos monetarios.

El saldo deberá poder reconstruirse a partir de los movimientos
registrados.

Si se almacena un saldo acumulado por rendimiento, implementar
mecanismos de reconciliación y consistencia.

## 9. Integración con el POS

El POS será la interfaz principal para las operaciones diarias.

No desarrollar un segundo punto de venta dentro del módulo de
consignaciones.

Reutilizar:

- Buscador de productos.
- Búsqueda por familias y alias.
- Escáner QR y códigos de barras.
- Carrito.
- Presentaciones.
- Equivalencias.
- Precios por tipo de cliente.
- Selección de clientes.
- Impresión de comprobantes.
- Métodos de pago.
- Componentes visuales existentes.

### 9.1 Selección del cliente

Cuando se seleccione un cliente, consultar automáticamente si tiene
consignaciones activas.

Si tiene una consignación activa, mostrar una tarjeta contextual
compacta con:

- Nombre del cliente o puesto.
- Tipo de consignación.
- Temporada o periodo.
- Mercancía entregada.
- Mercancía devuelta.
- Dinero recibido.
- Saldo pendiente o saldo a favor.
- Fecha del último movimiento.

Acciones rápidas:

- Resurtir.
- Abonar.
- Devolver.
- Ver movimientos.
- Realizar corte, según permisos.

Si existen varias cuentas activas compatibles, permitir seleccionar
la correspondiente sin mezclar movimientos.

Si no existe una consignación activa, permitir crearla directamente
desde el POS.

La selección de un cliente con consignación activa no deberá obligar
a realizar una operación de consignación.

El cliente podrá seguir realizando compras ordinarias.

### 9.2 Nueva entrega

Flujo esperado:

1. Seleccionar cliente o puesto.
2. Agregar productos al carrito.
3. Seleccionar Entregar a consignación.
4. Seleccionar una cuenta activa o crear una nueva.
5. Mostrar resumen.
6. Confirmar entrega.
7. Actualizar inventario y estado de cuenta.
8. Generar comprobante.
9. Dejar el POS preparado para la siguiente operación.

Mostrar antes de confirmar:

- Saldo anterior.
- Importe de la nueva entrega.
- Nuevo saldo estimado.
- Productos y cantidades.
- Responsable de la operación.

### 9.3 Resurtido

Al seleccionar Resurtir:

- Utilizar el carrito normal del POS.
- Mantener el cliente seleccionado.
- Mantener la consignación seleccionada.
- Aplicar los precios correspondientes.
- Acumular la nueva entrega en la cuenta existente.
- Evitar crear una consignación nueva accidentalmente.

### 9.4 Abonos

Permitir registrar abonos mediante un modal rápido, sin abandonar
el POS ni perder el carrito actual.

Mostrar:

- Cliente.
- Saldo actual.
- Importe recibido.
- Método de pago.
- Referencia, cuando corresponda.
- Saldo resultante.
- Observaciones opcionales.

Para puestos, si el importe supera el saldo, mostrar claramente
el saldo a favor que se generará y solicitar confirmación.

Para personas, impedir el sobrepago ordinario.

Diferenciar el efectivo físicamente recibido, el importe aplicado
y el cambio entregado.

Registrar el movimiento de caja correspondiente una sola vez.

Generar comprobante de abono.

### 9.5 Devoluciones

Permitir registrar devoluciones directamente desde el POS mediante:

- Escaneo QR.
- Código de barras.
- Buscador.
- Selección desde el listado de mercancía entregada.

Mostrar exclusivamente productos asociados a la consignación,
incluyendo las cantidades disponibles para devolución.

Validaciones:

- El producto pertenece a la consignación.
- La cantidad no supera la cantidad susceptible de devolución.
- La presentación es válida.
- La presentación se encuentra cerrada y aceptada por el responsable.
- La mercancía no ha sido devuelta anteriormente.
- Se utiliza el precio histórico de la entrega correspondiente.

Si existen entregas del mismo producto con diferentes precios,
permitir identificar la entrega original.

Cuando no sea posible determinarla automáticamente, solicitar
selección explícita o aplicar una política de asignación previamente
configurada y auditable.

No utilizar automáticamente el precio actual del catálogo.

Mostrar:

- Importe de la devolución.
- Saldo anterior.
- Saldo resultante.

Actualizar el inventario una vez aceptada la devolución física.

Generar comprobante.

### 9.6 Productos sin precio

Conservar la funcionalidad existente que permite entregar productos
sin precio mediante consignación, cuando el usuario esté autorizado.

En estos casos:

- Registrar la cantidad y presentación entregada.
- Identificar el precio como pendiente.
- No confundir un precio pendiente con un precio de $0.
- Mostrar que el saldo monetario es provisional.
- Permitir asignar posteriormente el precio correspondiente.
- Registrar quién asignó el precio y cuándo.
- Recalcular el saldo de manera consistente.
- Impedir la liquidación definitiva mientras existan precios pendientes.

Las cuentas con precios pendientes deberán mostrar una alerta visible.

## 10. Experiencia de usuario y diseño

La velocidad del POS es prioritaria.

La implementación debe funcionar correctamente en:

- Computadora.
- iPad.
- Tablet.
- Teléfono móvil.

Respetar la identidad visual y los componentes del proyecto.

### Reglas de UX

- Evitar saturar la pantalla principal.
- Mostrar controles de consignación de manera contextual.
- Mantener las ventas ordinarias con la misma cantidad de pasos
  que tienen actualmente.
- Utilizar botones grandes y fáciles de identificar.
- Mantener accesibilidad para personas con debilidad visual.
- Evitar depender únicamente de colores para comunicar estados.
- Conservar la búsqueda persistente.
- Mantener compatibilidad con teclado físico.
- Evitar zoom involuntario por pulsaciones rápidas.
- Evitar perder el contenido del carrito.
- Evitar recargas completas innecesarias.
- Mostrar retroalimentación inmediata al confirmar operaciones.
- Evitar confirmaciones repetitivas para acciones rutinarias.

Cuando el POS esté operando en consignación, mostrar un indicador
persistente y claramente visible con:

"CONSIGNACIÓN · Nombre del puesto"

Evitar que el usuario confunda una entrega con una venta ordinaria.

Conservar el aislamiento del carrito por usuario y dispositivo.

## 11. Sección administrativa de consignaciones

Crear o adaptar una sección administrativa de consignaciones.

Integrarla dentro de la navegación existente, preferentemente
agrupada con Ventas o Cuentas por cobrar, evitando agregar
elementos innecesarios al menú principal.

Esta sección debe compartir los mismos servicios y reglas de negocio
que el POS.

### 11.1 Resumen general

Mostrar indicadores:

- Consignaciones activas.
- Total de mercancía entregada.
- Total de mercancía devuelta.
- Total de dinero recibido.
- Total pendiente por cobrar.
- Total a favor de clientes.
- Total reembolsado.
- Consignaciones pendientes de liquidar.
- Consignaciones con precios pendientes.

No compensar silenciosamente los saldos a favor de unos clientes
contra las deudas de otros.

### 11.2 Listado

Columnas sugeridas:

- Cliente o puesto.
- Tipo de consignación.
- Temporada.
- Mercancía entregada.
- Mercancía devuelta.
- Dinero recibido.
- Dinero reembolsado.
- Saldo.
- Último movimiento.
- Estado.
- Acciones.

Filtros:

- Cliente.
- Puesto.
- Persona.
- Temporada.
- Rango de fechas.
- Estado.
- Con deuda.
- Con saldo a favor.
- Sin saldo pendiente.
- Con precios pendientes.

### 11.3 Detalle

Organizar la información mediante pestañas o secciones:

1. Resumen.
2. Mercancía.
3. Movimientos.
4. Abonos.
5. Devoluciones.
6. Cortes.
7. Comprobantes.
8. Auditoría.

Desde esta pantalla permitir iniciar operaciones reutilizando los
componentes del POS cuando corresponda.

## 12. Control de mercancía

Mostrar un consolidado por producto y presentación con:

- SKU.
- Nombre.
- Presentación.
- Cantidad entregada.
- Cantidad devuelta.
- Cantidad vendida reportada, cuando exista.
- Cantidad pendiente de conciliación.
- Precio histórico.
- Importe correspondiente.

Diferenciar claramente los conceptos:

- Mercancía entregada.
- Mercancía físicamente disponible en el puesto.
- Mercancía vendida reportada.
- Mercancía devuelta.
- Mercancía liquidada.

No asumir que toda la mercancía entregada y no devuelta ya fue vendida
mientras la consignación permanezca abierta.

No inferir cantidades vendidas a partir del dinero recibido.

Cuando se realice una liquidación definitiva, registrar explícitamente
la mercancía que se cobra y resolver cualquier diferencia.

Mantener las equivalencias físicas entre presentaciones sin modificar
automáticamente la presentación comercial ni su precio.

## 13. Cortes

Implementar dos tipos de corte.

### 13.1 Corte parcial

Permite realizar una conciliación intermedia sin cerrar la cuenta.

Debe permitir:

- Consultar entregas acumuladas.
- Registrar mercancía devuelta.
- Registrar mercancía cerrada que permanece en el puesto.
- Consultar abonos.
- Consultar reembolsos.
- Registrar pagos.
- Registrar devolución de excedentes autorizada.
- Generar un comprobante de corte.
- Continuar realizando resurtidos posteriormente.

La mercancía que permanece físicamente en el puesto no deberá
registrarse como devuelta.

El corte parcial debe conservar una fotografía histórica de los
movimientos e importes considerados.

Un corte parcial no deberá duplicar cargos, abonos o movimientos
de inventario.

### 13.2 Corte definitivo

Flujo:

1. Revisar todas las entregas.
2. Revisar precios pendientes.
3. Registrar las devoluciones físicas.
4. Conciliar mercancía.
5. Calcular el importe definitivo.
6. Descontar abonos realizados.
7. Considerar reembolsos anteriores.
8. Determinar quién debe dinero a quién.
9. Registrar el pago o reembolso correspondiente.
10. Generar comprobante.
11. Cerrar la consignación.

Si existe una diferencia pendiente, permitir conservar el corte
en estado pendiente de liquidación.

No marcar una consignación como liquidada si:

- Existen precios pendientes.
- Existen diferencias de mercancía sin resolver.
- Existe saldo pendiente de cobro.
- Existe saldo pendiente de reembolso.
- Existen movimientos pendientes de confirmación.

Una consignación cerrada no podrá recibir nuevos movimientos
ordinarios.

Cualquier reapertura deberá requerir autorización, justificación
y registro de auditoría.

## 14. Estados de consignación

Considerar los siguientes estados o sus equivalentes existentes:

- Abierta.
- En conciliación.
- Pendiente de liquidación.
- Liquidada.
- Cancelada.

Separar el estado operativo del estado financiero.

Una cuenta abierta puede tener saldo cero y continuar recibiendo
mercancía.

Una cuenta con saldo cero no debe cerrarse automáticamente.

Permitir administrar consignaciones por temporada, evitando mezclar
las cuentas de diciembre de diferentes años.

## 15. Integración con inventario

Garantizar que cada movimiento tenga su efecto de inventario correcto.

| Operación | Inventario |
|---|---|
| Entrega | Salida a consignación |
| Resurtido | Salida a consignación |
| Abono | Sin movimiento |
| Devolución aceptada | Entrada desde consignación |
| Reembolso | Sin movimiento |
| Corte parcial | Sin movimiento adicional por el corte |
| Liquidación | Sin duplicar salidas anteriores |

Cuando la arquitectura actual lo permita, distinguir la mercancía
disponible en la matriz de la mercancía en poder de terceros.

No descontar nuevamente el inventario cuando una mercancía previamente
entregada se convierta en una venta definitiva.

Respetar las políticas existentes de inventario, incluyendo las
excepciones autorizadas y su trazabilidad.

## 16. Integración con caja y reportes financieros

Diferenciar:

- Entrega de mercancía.
- Venta definitiva.
- Cuenta por cobrar.
- Abono recibido.
- Saldo a favor.
- Reembolso.
- Movimiento de caja.

Una entrega a consignación no representa una entrada de efectivo.

Un abono no representa una nueva venta.

Un reembolso debe generar el egreso correspondiente.

La liquidación no debe duplicar ingresos registrados anteriormente.

Integrar correctamente los movimientos con los cortes de caja
existentes, distinguiendo:

- Efectivo.
- Transferencia.
- Tarjeta.
- Otros métodos disponibles.

Separar el corte de caja del POS del corte de una consignación.

Evitar duplicar cuentas por cobrar cuando la consignación ya
representa el saldo pendiente.

## 17. Aplicación móvil Flutter

Preparar o actualizar la API para que los usuarios autorizados
puedan consultar sus propias consignaciones.

Contemplar:

- Resumen de cuenta.
- Mercancía recogida.
- Mercancía devuelta.
- Mercancía vendida reportada.
- Saldo pendiente.
- Saldo a favor.
- Historial de entregas.
- Historial de abonos.
- Historial de devoluciones.
- Cortes realizados.
- Comprobantes.
- Última actualización.

Un encargado de puesto únicamente podrá consultar la información
de los puestos que tenga asignados.

Una persona únicamente podrá consultar sus propias cuentas.

No exponer información de otros clientes.

Si el repositorio Flutter está disponible dentro del alcance del
proyecto, implementar las vistas correspondientes después de
estabilizar la API.

En caso contrario, documentar los contratos de API necesarios
para su implementación posterior.

## 18. Roles y permisos

Integrar la funcionalidad con el sistema de roles y permisos existente.

Considerar permisos granulares para:

- Consultar consignaciones.
- Crear consignaciones.
- Entregar mercancía.
- Registrar resurtidos.
- Registrar abonos.
- Recibir sobrepagos de puestos.
- Registrar devoluciones.
- Aprobar devoluciones.
- Asignar precios pendientes.
- Realizar cortes parciales.
- Realizar cortes definitivos.
- Autorizar reembolsos.
- Ejecutar reembolsos.
- Revertir movimientos.
- Reabrir consignaciones.
- Consultar reportes.
- Consultar auditoría.

No depender exclusivamente de ocultar botones en la interfaz.

Validar los permisos y el alcance de acceso desde el backend.

Cada movimiento deberá registrar al usuario que realmente realizó
la operación, evitando depender de cuentas administrativas compartidas.

## 19. Arquitectura y calidad de código

Respetar las tecnologías, convenciones y arquitectura del proyecto.

Aplicar:

- Clean Code.
- SOLID.
- Clean Architecture cuando sea compatible con la estructura existente.
- Separación de responsabilidades.
- Inyección de dependencias.
- Reutilización de componentes.
- Nombres descriptivos.
- Código mantenible y comprobable.

Centralizar las reglas de negocio para que puedan consumirse desde:

- POS.
- Panel administrativo.
- API REST.
- Aplicación Flutter.

No duplicar reglas financieras en controladores, componentes Livewire,
Alpine.js o aplicaciones móviles.

Considerar casos de uso equivalentes a:

- CreateConsignment
- RegisterConsignmentDelivery
- RegisterConsignmentPayment
- RegisterConsignmentReturn
- RegisterConsignmentRefund
- AssignConsignmentPrice
- CalculateConsignmentBalance
- CreatePartialConsignmentSettlement
- CreateFinalConsignmentSettlement
- CloseConsignment
- ReverseConsignmentMovement

Adaptar los nombres y estructura a las convenciones existentes.

No introducir abstracciones innecesarias.

## 20. Integridad de datos y concurrencia

Todas las operaciones financieras y de inventario deberán ejecutarse
con garantías de atomicidad.

Implementar:

- Transacciones de base de datos.
- Bloqueos cuando sean necesarios.
- Idempotencia en operaciones críticas.
- Prevención de registros duplicados por doble clic.
- Prevención de duplicados por reintentos de red.
- Validaciones ante operaciones simultáneas.
- Restricciones de integridad referencial.
- Índices apropiados.
- Auditoría de movimientos.

Evitar que dos dispositivos puedan registrar simultáneamente una
devolución superior a la cantidad disponible.

Evitar que un corte definitivo pueda cerrarse mientras se registra
una nueva entrega sin resolver la concurrencia.

Los movimientos financieros confirmados no deben eliminarse
físicamente ni editarse silenciosamente.

Implementar movimientos compensatorios o reversiones autorizadas
con su correspondiente justificación.

## 21. Compatibilidad con producción

El sistema actualmente contiene información histórica y operaciones
existentes.

Por lo tanto:

- No eliminar tablas existentes sin una estrategia de migración.
- No ejecutar migraciones destructivas.
- No utilizar migrate:fresh.
- No eliminar ventas históricas.
- No modificar precios históricos.
- No duplicar movimientos de inventario.
- No duplicar movimientos financieros.
- No convertir automáticamente registros ambiguos.
- No inventar detalles de productos para consignaciones históricas
  registradas únicamente por importe.

Cuando existan registros incompatibles con el nuevo modelo,
identificarlos y generar una estrategia de conciliación.

Preparar migraciones incrementales y una estrategia de reversión.

Realizar la implementación y las pruebas en el entorno local.

No ejecutar cambios directamente en producción.

## 22. Pruebas obligatorias

Implementar pruebas unitarias, de integración y funcionales utilizando
las herramientas existentes en el proyecto.

Validar como mínimo:

1. Creación de consignación para puesto.
2. Creación de consignación para persona.
3. Entregas múltiples.
4. Resurtidos acumulativos.
5. Abonos parciales.
6. Sobrepago permitido para puestos.
7. Sobrepago rechazado para personas.
8. Devolución de mercancía cerrada.
9. Rechazo de devoluciones superiores a lo entregado.
10. Devoluciones con precios históricos.
11. Mismo producto entregado con diferentes precios.
12. Reembolso de saldo a favor.
13. Corte parcial con resurtido posterior.
14. Corte definitivo con saldo pendiente.
15. Liquidación con saldo cero.
16. Cuenta abierta con saldo cero.
17. Rechazo de operaciones en cuentas cerradas.
18. Productos pendientes de precio.
19. Asignación posterior de precios.
20. Prevención de movimientos duplicados.
21. Operaciones concurrentes.
22. Integración con inventario.
23. Integración con caja.
24. Compatibilidad con ventas históricas.
25. Restricciones de acceso por usuario.
26. Restricciones de acceso desde la API.
27. Persistencia del carrito.
28. Ventas ordinarias a clientes con consignación activa.
29. Reversión de movimientos.
30. Ausencia de duplicidad de ingresos y ventas.

### Caso de aceptación obligatorio

Registrar los siguientes movimientos:

- Entrega inicial de $5,000.
- Abono de $3,000.
- Resurtido de $4,000.
- Abono de $5,000.
- Resurtido de $6,000.
- Abono de $10,000.
- Devolución de $3,000.

Resultado esperado:

- Mercancía entregada: $15,000.
- Mercancía devuelta: $3,000.
- Mercancía a cobrar: $12,000.
- Dinero recibido: $18,000.
- Saldo a favor del puesto: $6,000.

Registrar un reembolso de $6,000.

Resultado final:

- Saldo: $0.
- Consignación lista para liquidarse si la mercancía está conciliada.
- Sin movimientos duplicados de caja.
- Sin movimientos duplicados de inventario.

## 23. Fases de implementación

Integrar estas fases dentro del plan maestro existente sin perder
el avance realizado.

### Fase 0 — Diagnóstico y actualización del plan maestro

- Auditoría de implementación actual.
- Identificación de componentes reutilizables.
- Actualización de decisiones de negocio.
- Estrategia de compatibilidad histórica.

### Fase 1 — Dominio de consignaciones

- Modelo de datos.
- Cuentas.
- Movimientos.
- Cálculo de saldos.
- Reglas por tipo de consignación.
- Pruebas de dominio.

### Fase 2 — Integración con POS

- Selección de cliente.
- Tarjeta contextual.
- Nueva entrega.
- Resurtidos.
- Abonos.
- Devoluciones.
- Comprobantes.

### Fase 3 — Administración

- Resumen general.
- Listados.
- Filtros.
- Detalle de cuenta.
- Historial de movimientos.
- Consolidado de mercancía.

### Fase 4 — Cortes y liquidaciones

- Cortes parciales.
- Cortes definitivos.
- Reembolsos.
- Conciliación.
- Cierre de cuentas.

### Fase 5 — Integraciones

- Inventario.
- Caja.
- Reportes.
- Cuentas por cobrar.
- Auditoría.

Las operaciones de inventario y caja necesarias para las fases
anteriores deberán implementarse junto con cada operación, sin
posponer su integridad hasta esta fase.

### Fase 6 — API y aplicación móvil

- Endpoints.
- Autorizaciones.
- Recursos.
- Documentación.
- Integración móvil cuando corresponda.

### Fase 7 — Auditoría final

- Pruebas de regresión.
- Revisión de rendimiento.
- Revisión de seguridad y permisos.
- Revisión de arquitectura.
- Revisión de UI/UX.
- Validación en dispositivos móviles y iPad.
- Actualización de documentación.

## 24. Criterios de aceptación

La implementación se considerará terminada cuando:

- Se pueda gestionar la operación diaria de consignaciones desde el POS.
- No sea necesario abandonar el POS para registrar entregas,
  resurtidos, abonos o devoluciones.
- Las ventas ordinarias mantengan su rapidez.
- Los puestos puedan tener saldos a favor.
- Las personas no puedan realizar sobrepagos ordinarios.
- Se puedan realizar cortes parciales y definitivos.
- Se pueda consultar el historial completo de cada cuenta.
- Los movimientos de inventario sean consistentes.
- Los movimientos financieros sean consistentes.
- Los precios históricos se conserven.
- Los permisos se respeten.
- Las operaciones históricas continúen funcionando.
- Las pruebas correspondientes se ejecuten satisfactoriamente.

Al terminar cada fase, actualizar el plan maestro e informar:

- Funcionalidades implementadas.
- Archivos modificados.
- Migraciones creadas.
- Pruebas ejecutadas y resultados.
- Riesgos identificados.
- Pendientes reales.
- Estado de avance.

Distinguir claramente las funcionalidades implementadas, las probadas
y las que continúan pendientes de verificación.

Continúa de manera autónoma con las fases que no requieran nuevas
decisiones de negocio.

No solicites confirmación para decisiones técnicas rutinarias.

Prioriza una implementación sencilla, rápida, mantenible y adaptada
a la operación diaria de Pirotecnia San Rafael.