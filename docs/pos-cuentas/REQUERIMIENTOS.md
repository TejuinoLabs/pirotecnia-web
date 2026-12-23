# Implementación de múltiples cuentas abiertas y ventas simultáneas en el POS

## 1. Contexto del proyecto

Estás trabajando sobre el sistema de gestión y punto de venta de
Pirotecnia San Rafael, actualmente en producción.

El sistema cuenta con funcionalidades existentes de:

- Punto de venta (POS).
- Catálogo de productos.
- Presentaciones de productos.
- Equivalencias entre presentaciones.
- Tipos de clientes.
- Precios diferenciados.
- Precios personalizados por venta.
- Promociones y descuentos.
- Inventario.
- Consignaciones.
- Ventas a crédito y contado.
- Escáner de códigos QR y códigos de barras.
- Persistencia del carrito.
- Catálogo público y recepción de pedidos.
- Gestión de usuarios y permisos.

Verifica cuáles de estas funcionalidades están implementadas,
cuáles están parcialmente desarrolladas y cómo se relacionan
actualmente antes de realizar modificaciones.

El proyecto utiliza Laravel, Livewire, Alpine.js y Tailwind CSS.
Respeta las versiones, arquitectura y convenciones existentes.

Consulta los archivos AGENTS.md y los estándares de ingeniería
de TejuinoLabs disponibles en el repositorio.

## 2. Objetivo principal

Implementar la capacidad de gestionar múltiples ventas simultáneas
desde una misma pantalla del punto de venta mediante cuentas
abiertas con carritos completamente independientes.

Actualmente pueden llegar cuatro o más clientes al mismo tiempo
y comenzar a seleccionar productos de manera simultánea.

El vendedor necesita poder agregar productos a cualquiera de las
cuentas sin finalizar las demás ventas, perder información,
reiniciar el carrito o abandonar la pantalla del POS.

La funcionalidad debe estar integrada directamente en el POS actual.

No crear un módulo independiente para gestionar las cuentas abiertas.

La prioridad principal es la velocidad de atención, facilidad de uso,
integridad de la información y prevención de errores operativos.

---

## 3. Análisis obligatorio antes de implementar

Inspecciona el código existente e identifica:

- Cómo se administra actualmente el carrito.
- Dónde se almacena su estado.
- Cómo se persiste por usuario y dispositivo.
- Cómo se calculan los precios.
- Cómo se calculan los descuentos.
- Cómo funcionan las promociones.
- Cómo se seleccionan los clientes.
- Cómo se procesan las ventas.
- Cómo se realizan los movimientos de inventario.
- Cómo funciona el escáner.
- Cómo se procesan las consignaciones.
- Cómo se reciben los pedidos del catálogo público.
- Cómo se manejan los permisos.
- Cómo se evita la duplicación de ventas.
- Qué componentes de Livewire y Alpine.js intervienen.
- Qué pruebas automatizadas existen.

Identifica todas las dependencias que actualmente asumen
que solamente puede existir un carrito activo.

Presenta un diagnóstico breve y posteriormente procede
con la implementación.

No te limites a entregar recomendaciones o un plan.

Implementa la funcionalidad completa respetando el código existente.

---

# 4. Conceptos de negocio

## 4.1 Cuenta abierta

Una cuenta abierta representa una intención de compra en proceso.

Debe poder contener productos, cantidades, precios, descuentos,
cliente y demás información necesaria para finalizar una venta.

Una cuenta abierta:

- No representa todavía una venta finalizada.
- No genera ingresos.
- No genera movimientos definitivos de caja.
- No genera movimientos definitivos de inventario.
- No genera adeudos.
- No genera consignaciones definitivas.
- No aparece como venta en los reportes financieros.
- Puede permanecer abierta mientras se atienden otros clientes.
- Puede recuperarse posteriormente.

## 4.2 Cuenta activa

Es la cuenta que el vendedor está visualizando y modificando
en ese momento desde un dispositivo determinado.

Un usuario puede tener múltiples cuentas abiertas, pero solamente
una cuenta activa por sesión de trabajo del POS.

La selección de cuenta activa debe ser independiente por
usuario, dispositivo y pestaña cuando corresponda.

Cambiar la cuenta activa en un dispositivo no debe cambiar
automáticamente la cuenta que otro dispositivo está visualizando.

## 4.3 Venta finalizada

Cuando se complete correctamente el proceso de cobro o cierre
según la modalidad de venta correspondiente, la cuenta abierta
se convertirá en una venta definitiva utilizando el flujo existente.

Debe conservarse la relación entre la cuenta original y la venta.

Una cuenta finalizada no puede generar otra venta.

---

# 5. Creación rápida de cuentas

Agregar un botón permanentemente accesible:

[ + Nueva cuenta ]

Al presionarlo, el sistema debe:

1. Crear una nueva cuenta.
2. Asignar un identificador único interno.
3. Asignar un número consecutivo visible.
4. Asignar un color distintivo.
5. Registrar la fecha y hora de apertura.
6. Registrar al vendedor responsable.
7. Registrar la sucursal correspondiente, si aplica.
8. Registrar el dispositivo de origen.
9. Asignar público general como tipo de cliente predeterminado,
   respetando la configuración existente.
10. Establecer la nueva cuenta como activa.
11. Mostrar un carrito vacío.
12. Permitir comenzar a agregar productos inmediatamente.

La creación debe realizarse en una sola interacción.

No mostrar formularios obligatorios.
No solicitar confirmación.
No exigir registrar un cliente.
No exigir capturar un nombre.

La cuenta anterior debe permanecer almacenada y sin modificaciones.

Evitar la generación accidental de cuentas duplicadas por
doble toque, latencia o reintentos de red.

No establecer un límite funcional arbitrario de cuatro cuentas.

El sistema debe poder gestionar decenas de cuentas abiertas
sin degradar significativamente la experiencia del usuario.

---

# 6. Identificación de cuentas

Cada cuenta debe contar con:

- Número visible.
- Color distintivo.
- Alias opcional.
- Cliente registrado opcional.
- Vendedor responsable.
- Cantidad de artículos.
- Importe actual.
- Hora de apertura.
- Hora de última modificación.
- Estado.

Ejemplos:

Cuenta 01 - Camisa roja
Cuenta 02 - Juan Pérez
Cuenta 03 - Familia García
Cuenta 04 - Gorra negra
Cuenta 05 - Sin identificar

Permitir editar el alias directamente desde el POS.

El alias debe ser independiente del registro formal de clientes.

Capturar un alias no debe crear automáticamente un cliente
en la base de datos.

El número visible debe evitar colisiones entre cuentas abiertas
de la misma sucursal.

La identidad interna debe permanecer única aunque posteriormente
se reutilice un número visible.

---

# 7. Independencia completa de carritos

Refactorizar el manejo del carrito para que cada cuenta
mantenga su propio estado.

Cada cuenta debe conservar independientemente:

- Productos.
- Identificadores de productos.
- Presentaciones.
- SKU.
- Cantidades.
- Equivalencias físicas.
- Tipo de cliente.
- Cliente registrado.
- Alias.
- Precios de lista.
- Precios personalizados.
- Precios asignados manualmente.
- Productos pendientes de precio.
- Descuentos por producto.
- Descuentos generales.
- Promociones.
- Bonificaciones comerciales.
- Subtotal.
- Total.
- Impuestos, si aplican.
- Notas.
- Modalidad comercial.
- Información de consignación, cuando corresponda.
- Configuración de entrega.
- Costos adicionales existentes.
- Información necesaria para el proceso de cobro.

La modificación de una cuenta nunca debe afectar a otra.

No utilizar variables globales compartidas para almacenar
información comercial específica de una cuenta.

Todos los cálculos y acciones deben ejecutarse utilizando
explícitamente el identificador de la cuenta correspondiente.

---

# 8. Diseño UI/UX del punto de venta

## 8.1 Barra superior de cuentas

Integrar una barra horizontal de cuentas abiertas en la parte
superior del POS, respetando el diseño existente.

Cada cuenta debe representarse mediante una tarjeta compacta.

Ejemplo de contenido:

● Cuenta 01
Camisa roja
8 artículos
$850.00

● Cuenta 02
Juan Pérez
12 artículos
$1,250.00

● Cuenta 03
Familia García
5 artículos
$450.00

Seguido del botón:

[ + Nueva cuenta ]

La barra debe permitir:

- Desplazamiento horizontal.
- Selección mediante un toque.
- Identificación inmediata de la cuenta activa.
- Acceso rápido a cuentas fuera del área visible.
- Visualización del número total de cuentas abiertas.
- Acceso a un listado completo de cuentas.
- Creación de cuentas sin abandonar el POS.

El botón de nueva cuenta debe permanecer fácilmente accesible
aunque existan muchas cuentas abiertas.

No permitir que el crecimiento de la barra reduzca
excesivamente el espacio del catálogo.

No utilizar una tabla administrativa como interfaz principal
para cambiar entre cuentas.

## 8.2 Cuenta seleccionada

La cuenta activa debe distinguirse mediante:

- Fondo diferenciado.
- Borde destacado.
- Indicador visual de selección.
- Número grande y legible.
- Alias visible.
- Color correspondiente.
- Encabezado del carrito con la misma identificación.

No depender únicamente del color para identificar una cuenta.

Mantener contraste adecuado y compatibilidad con el modo
de accesibilidad para personas con debilidad visual.

## 8.3 Encabezado del carrito

Mostrar permanentemente la cuenta que se está modificando.

Ejemplo:

CUENTA 03 · FAMILIA GARCÍA
Público general
5 artículos

Agregar acciones secundarias mediante un menú contextual:

- Cambiar nombre.
- Asociar cliente.
- Cambiar tipo de cliente.
- Mover productos.
- Dividir cuenta.
- Fusionar cuenta.
- Transferir a otro vendedor.
- Marcar lista para cobrar.
- Cancelar cuenta.

Evitar saturar visualmente el carrito con botones.

## 8.4 Confirmación de producto agregado

Cada vez que se agregue un producto, mostrar una confirmación
visual breve que indique a qué cuenta fue agregado.

Ejemplo:

✓ Producto agregado a Cuenta 03 · Familia García

Esta confirmación:

- No requiere interacción.
- No bloquea la pantalla.
- No interrumpe la búsqueda.
- No roba el foco del teclado.
- No obliga al usuario a cerrar mensajes.
- Debe funcionar con entradas rápidas consecutivas.

---

# 9. Experiencia específica para iPad

La iPad es uno de los dispositivos principales de operación.

Optimizar el diseño para orientación horizontal y vertical.

En orientación horizontal:

- Barra de cuentas en la parte superior.
- Buscador de productos persistentemente accesible.
- Catálogo de productos a la izquierda.
- Carrito activo a la derecha.
- Total y botón de cobro permanentemente visibles.

En orientación vertical:

- Barra compacta de cuentas.
- Catálogo adaptable.
- Carrito accesible sin perder el contexto.
- Acciones principales siempre visibles.

Requisitos:

- Objetivos táctiles de al menos 44 x 44 puntos CSS.
- Evitar zoom accidental por toques repetidos en controles.
- Mantener el zoom de accesibilidad disponible.
- Permitir agregar cantidades rápidamente.
- Evitar desplazamientos involuntarios.
- Evitar renderizados completos innecesarios.
- Mantener el foco del buscador cuando sea conveniente.
- Evitar que el teclado virtual aparezca innecesariamente.
- Compatibilidad con teclado físico.
- Compatibilidad con Safari en iPadOS.

Cambiar de cuenta debe requerir una sola interacción.

---

# 10. Experiencia específica para teléfonos móviles

En dispositivos móviles, utilizar una interfaz compacta.

Mostrar en la parte superior:

- Cuenta activa.
- Alias.
- Número de cuentas abiertas.
- Botón para cambiar de cuenta.
- Botón para crear una cuenta.

Mantener una barra inferior fija que muestre:

- Cantidad de artículos.
- Total de la cuenta activa.
- Botón Ver carrito.

Al pulsar el selector de cuentas, abrir un Bottom Sheet
o interfaz equivalente con:

- Listado de cuentas abiertas.
- Buscador de cuentas.
- Número.
- Alias.
- Cliente.
- Total.
- Estado.
- Última actividad.
- Botón para crear una nueva cuenta.

Permitir cambiar de cuenta sin navegar a otra página.

El usuario debe poder consultar, editar y eliminar artículos
del carrito activo fácilmente desde el celular.

No perder la posición del catálogo innecesariamente.

Respetar las áreas seguras de iOS y Android.

---

# 11. Persistencia y recuperación automática

Las cuentas deben persistirse de manera segura.

Utilizar el servidor como fuente de verdad para las cuentas
compartidas y los procesos comerciales definitivos.

Implementar una estrategia de persistencia local cuando sea
necesaria para mejorar la velocidad y recuperación.

Evaluar la arquitectura actual antes de seleccionar
IndexedDB, almacenamiento local u otra alternativa.

Las cuentas deben poder recuperarse ante:

- Recarga de página.
- Cierre accidental de Safari.
- Cierre de pestaña.
- Reinicio del dispositivo.
- Pérdida temporal de conexión.
- Expiración de sesión.
- Error temporal del servidor.

Guardar automáticamente los cambios relevantes.

No depender exclusivamente de la sesión de Laravel.

No depender exclusivamente del estado de Livewire.

No depender exclusivamente de localStorage.

Identificar claramente los estados de sincronización:

- Guardado.
- Guardando.
- Pendiente de sincronizar.
- Sin conexión.
- Error de sincronización.
- Conflicto de actualización.

No mostrar una operación como guardada si todavía no existe
confirmación del servidor.

No borrar cambios pendientes ante errores de sincronización.

No eliminar automáticamente cuentas por inactividad.

Al recuperar la sesión, restaurar la última cuenta activa
del usuario y dispositivo cuando siga disponible.

Si la cuenta ya fue finalizada desde otro dispositivo,
informarlo y seleccionar una cuenta disponible.

Proteger los datos locales para evitar que un usuario pueda
consultar los carritos de otro usuario sin autorización.

---

# 12. Estados de las cuentas

Implementar estados explícitos mediante enums o el mecanismo
equivalente utilizado por el proyecto.

Estados mínimos:

- OPEN
- READY_FOR_CHECKOUT
- CHECKOUT_IN_PROGRESS
- COMPLETED
- CANCELLED
- MERGED

Representación visual:

OPEN
En selección.

READY_FOR_CHECKOUT
Lista para cobrar.

CHECKOUT_IN_PROGRESS
En proceso de cobro.

COMPLETED
Venta finalizada.

CANCELLED
Cuenta cancelada.

MERGED
Cuenta fusionada con otra.

Validar las transiciones de estado desde el backend.

Una cuenta finalizada, cancelada o fusionada no puede
seguir recibiendo productos.

Una cuenta en proceso de cobro no puede ser modificada
simultáneamente por otro vendedor sin una resolución explícita.

Permitir regresar una cuenta lista para cobrar al estado
de selección si el cliente desea agregar más productos.

Implementar recuperación segura de procesos de cobro
interrumpidos, verificando previamente si existe algún pago
o venta confirmada.

---

# 13. Transferir productos entre cuentas

Agregar una acción por producto denominada:

Mover a otra cuenta.

Flujo:

1. Seleccionar el producto.
2. Seleccionar la cantidad a transferir.
3. Mostrar las cuentas disponibles.
4. Seleccionar la cuenta destino.
5. Mostrar los cambios de precio si corresponden.
6. Confirmar la transferencia.
7. Actualizar ambas cuentas.

Ejemplo:

Cuenta 01:
Producto A x10

Cuenta 02:
Producto A x2

Se transfieren 4 unidades de Cuenta 01 a Cuenta 02.

Resultado:

Cuenta 01:
Producto A x6

Cuenta 02:
Producto A x6

Reglas:

- Permitir transferencias parciales.
- Evitar cantidades negativas.
- Respetar las presentaciones.
- Respetar las equivalencias físicas.
- Recalcular promociones de ambas cuentas.
- Recalcular descuentos según sus condiciones.
- Aplicar el tipo de cliente de la cuenta destino.
- No propagar precios manuales sin autorización.
- Mostrar diferencias comerciales antes de confirmar.
- No generar movimientos definitivos de inventario.
- Registrar el movimiento en auditoría.

La transferencia debe ser atómica.

Si falla una parte, ninguna de las dos cuentas debe quedar
modificada parcialmente.

---

# 14. Fusionar cuentas

Permitir seleccionar dos o más cuentas abiertas para
concentrarlas en una sola.

Ejemplo:

Cuenta 01:
$850.00

Cuenta 02:
$1,250.00

Resultado antes de recalcular promociones:
$2,100.00

Flujo:

1. Seleccionar cuenta principal.
2. Seleccionar cuentas adicionales.
3. Mostrar resumen de productos.
4. Identificar diferencias de clientes y precios.
5. Mostrar promociones afectadas.
6. Mostrar descuentos afectados.
7. Mostrar total resultante.
8. Confirmar fusión.

Reglas:

- Conservar la cuenta principal.
- Marcar las cuentas de origen como MERGED.
- Mantener trazabilidad de las cuentas originales.
- No eliminar información histórica.
- No duplicar cantidades.
- No convertir presentaciones automáticamente.
- No perder modificaciones autorizadas de precio.
- Resolver explícitamente conflictos comerciales.
- No fusionar cuentas en proceso de cobro.
- No fusionar cuentas finalizadas.
- No fusionar cuentas con pagos iniciados sin resolverlos previamente.

La operación completa debe ser transaccional.

---

# 15. Dividir cuentas

Permitir dividir una cuenta en dos o más cuentas.

El vendedor debe poder seleccionar:

- Productos completos.
- Cantidades parciales.
- Cuenta destino existente.
- Creación de una nueva cuenta.

Ejemplo:

Cuenta 01:

Producto A x10
Producto B x5
Producto C x2

El cliente solicita separar:

Producto A x4
Producto C x1

Resultado:

Cuenta 01:

Producto A x6
Producto B x5
Producto C x1

Cuenta 02:

Producto A x4
Producto C x1

Recalcular precios, descuentos y promociones de las cuentas
resultantes según las reglas de negocio existentes.

Mostrar una vista previa de los importes resultantes.

Registrar la relación entre las cuentas involucradas.

---

# 16. Cola de cuentas pendientes de cobro

Agregar la acción:

[ Lista para cobrar ]

Esta acción permite que el vendedor termine la selección
de productos y deje la cuenta disponible para caja.

Agregar filtros rápidos:

- Mis cuentas.
- Todas las cuentas autorizadas.
- En selección.
- Por cobrar.

Mostrar un indicador con la cantidad de cuentas pendientes.

Las cuentas listas para cobrar deben mostrar:

- Número.
- Alias.
- Cliente.
- Total.
- Cantidad de artículos.
- Vendedor responsable.
- Tiempo de espera.

Ordenar inicialmente por antigüedad en la cola.

El cajero debe poder abrir una cuenta y continuar
con el proceso de cobro existente.

El vendedor también debe poder cobrar directamente una
cuenta abierta si tiene los permisos correspondientes,
sin tener que pasar obligatoriamente por la cola.

---

# 17. Operación entre múltiples dispositivos

El sistema debe soportar el siguiente escenario:

- Vendedor A utilizando un celular.
- Vendedor B utilizando otro celular.
- Cajero utilizando una iPad.
- Administrador utilizando una computadora.

Cada vendedor puede abrir y gestionar sus propias cuentas.

El cajero puede consultar las cuentas disponibles para cobro
según sus permisos.

El administrador puede supervisar las cuentas de la sucursal.

Implementar sincronización entre dispositivos utilizando
la infraestructura existente.

Evaluar:

- Laravel Broadcasting.
- Laravel Reverb.
- WebSockets existentes.
- Eventos privados.
- Polling optimizado como alternativa.

No introducir infraestructura innecesaria si el proyecto
ya dispone de mecanismos suficientes.

La sincronización debe actualizar los resúmenes de las cuentas
sin cambiar automáticamente la cuenta activa del usuario.

Evitar descargar los carritos completos de todas las cuentas
cuando solamente se necesitan sus resúmenes.

---

# 18. Control de concurrencia

Este punto es crítico.

Implementar mecanismos para evitar:

- Modificaciones perdidas.
- Duplicación de productos por reintentos.
- Doble cobro.
- Duplicación de ventas.
- Duplicación de movimientos de inventario.
- Sobrescritura de cambios realizados desde otro dispositivo.
- Transferencias simultáneas incompatibles.
- Modificaciones posteriores al cierre.

Utilizar según corresponda:

- Transacciones de base de datos.
- Bloqueos de registros.
- Versionado de cuentas.
- Control de concurrencia optimista.
- Claves de idempotencia.
- Restricciones únicas.
- Validaciones de estado.

Cuando dos dispositivos intenten modificar la misma cuenta,
detectar los conflictos y resolverlos de manera explícita.

Nunca sobrescribir silenciosamente información más reciente.

## Caso crítico de cambio rápido de cuenta

El vendedor realiza las siguientes acciones:

1. Selecciona Cuenta 01.
2. Agrega Producto A.
3. Antes de terminar la petición cambia a Cuenta 02.
4. Agrega Producto B.
5. La respuesta de Cuenta 01 llega tarde.

Resultado obligatorio:

- Producto A pertenece exclusivamente a Cuenta 01.
- Producto B pertenece exclusivamente a Cuenta 02.
- La respuesta tardía no modifica el carrito visible de Cuenta 02.
- No se pierde ninguna operación.
- La cuenta activa continúa siendo Cuenta 02.

Cada operación debe capturar el identificador de la cuenta
en el momento exacto en que se origina.

Nunca determinar la cuenta destino utilizando únicamente
el estado activo existente al recibir una respuesta asíncrona.

---

# 19. Integración con el escáner existente

El escáner debe identificar siempre la cuenta activa.

Mostrar permanentemente dentro de la interfaz del escáner:

- Número de cuenta.
- Alias.
- Color.
- Cantidad de artículos.
- Total actual.

Mantener las funcionalidades existentes de:

- Lectura continua.
- Prevención de duplicados.
- Identificación de productos.
- Selección de presentaciones.
- Historial de lecturas.
- Validaciones existentes.

Cuando se inicia una lectura, asociarla a una cuenta específica.

Si se cambia de cuenta mientras existe una lectura pendiente,
evitar que el resultado termine agregado a la cuenta equivocada.

Separar el historial de lecturas por cuenta cuando corresponda.

No reiniciar innecesariamente la cámara por cambios de interfaz.

Respetar los permisos y restricciones actuales del escáner.

---

# 20. Integración con precios y tipos de cliente

Cada cuenta debe permitir seleccionar independientemente
su tipo de cliente:

- Público general.
- Medio mayorista.
- Mayorista.
- Distribuidor.
- Especial.
- Otros tipos configurados en el sistema.

Ejemplo:

Cuenta 01:
Público general.

Cuenta 02:
Mayorista.

Cuenta 03:
Distribuidor.

El mismo producto puede tener diferentes precios en cada cuenta.

El catálogo debe mostrar los precios correspondientes
a la cuenta activa.

Cuando se cambie de cuenta:

- Actualizar precios visibles.
- Actualizar promociones aplicables.
- Actualizar información del cliente.
- Restaurar precios personalizados.
- Restaurar descuentos.
- Restaurar condiciones comerciales.

Cambiar el tipo de cliente de una cuenta no debe modificar
otras cuentas.

Respetar las siguientes reglas existentes:

- Un cliente pertenece a un tipo de cliente.
- Los precios manuales aplican únicamente a la operación.
- Los precios manuales no modifican el catálogo.
- Las presentaciones se cobran según la presentación seleccionada.
- Las equivalencias físicas no implican conversiones comerciales.
- Los productos sin precio conservan las reglas actuales.
- Las promociones deben evaluarse individualmente por cuenta.

---

# 21. Integración con consignaciones y créditos

Reutilizar la implementación existente de consignaciones,
cuentas por cobrar y modalidades comerciales.

Cada cuenta debe conservar su propia configuración comercial.

Debe ser posible tener simultáneamente:

- Una cuenta de venta de contado.
- Una cuenta de consignación para un puesto.
- Una cuenta de consignación para una persona.
- Una cuenta de venta a crédito.
- Otras operaciones admitidas por el POS.

No modificar las reglas anteriores de consignación.

Respetar la diferencia entre puestos y personas,
abonos, devoluciones, cortes y saldos.

No generar adeudos, entregas definitivas o movimientos
financieros mientras la cuenta permanezca abierta.

No inventar nuevas reglas de distribución de pagos.

---

# 22. Integración con inventario

Agregar visibilidad sobre los productos que se encuentran
en cuentas abiertas.

Distinguir entre:

- Existencia física registrada.
- Cantidad comprometida en cuentas abiertas.
- Existencia disponible estimada.
- Reservas existentes para eventos.
- Movimientos definitivos.

Ejemplo:

Existencia física: 100 unidades.

Cuenta 01: 20 unidades.
Cuenta 02: 30 unidades.
Cuenta 03: 10 unidades.

Total en cuentas abiertas: 60 unidades.

Disponible estimado antes de otras reservas: 40 unidades.

Las cantidades comprometidas deben calcularse utilizando
las equivalencias físicas de las presentaciones.

No descontar definitivamente el inventario al agregar
productos a una cuenta abierta.

Al finalizar una venta:

- Registrar el movimiento definitivo una sola vez.
- Liberar el compromiso correspondiente.
- Evitar contabilizar dos veces la misma mercancía.

Al cancelar una cuenta:

- Liberar sus cantidades comprometidas.
- No generar movimientos ficticios de entrada.

Mantener la regla existente que permite vender productos
cuando existe mercancía físicamente disponible aunque
el inventario registrado sea insuficiente, respetando
los permisos y advertencias actuales.

No introducir bloqueos comerciales adicionales.

Evitar duplicar reservas que ya estén contabilizadas
por otros módulos del sistema.

---

# 23. Cancelación de cuentas

Permitir cancelar una cuenta desde su menú contextual.

Si la cuenta está vacía, permitir cerrarla rápidamente.

Si contiene productos, solicitar confirmación mostrando:

- Número de cuenta.
- Alias.
- Cantidad de artículos.
- Total.
- Motivo de cancelación cuando corresponda.

Registrar:

- Usuario que cancela.
- Fecha y hora.
- Estado previo.
- Productos asociados.
- Motivo, cuando exista.

No borrar físicamente información comercial necesaria
para auditoría.

No permitir cancelar silenciosamente una cuenta
con un pago confirmado.

Después de cancelar, seleccionar otra cuenta disponible
o preparar una nueva operación.

Evitar dejar la interfaz en un estado inconsistente.

---

# 24. Fichas físicas reutilizables con QR

Implementar esta funcionalidad como una opción configurable
y desactivable, sin convertirla en requisito para usar el POS.

Crear administración de fichas físicas reutilizables.

Ejemplos:

Ficha 01
Ficha 02
Ficha 03
...
Ficha 50

Cada ficha debe contar con:

- Identificador interno.
- Número visible.
- Código QR único.
- Sucursal.
- Estado.
- Cuenta actualmente asociada.
- Historial de asignaciones.

Estados:

- Disponible.
- Asignada.
- Deshabilitada.

Flujo:

1. El vendedor escanea una ficha disponible.
2. El sistema crea una cuenta o permite asociarla
   a una cuenta existente.
3. La ficha queda vinculada a esa cuenta.
4. Si se escanea nuevamente, se abre la cuenta asociada.
5. Al finalizar o cancelar la cuenta, se libera la ficha.
6. La ficha puede reutilizarse con otro cliente.

Garantizar que una ficha no pueda estar asociada
simultáneamente a dos cuentas abiertas.

Diferenciar claramente los códigos QR de fichas
de los códigos QR de productos.

Escanear una ficha nunca debe agregar un producto.

Escanear un producto nunca debe cambiar de cuenta.

Los códigos QR deben contener identificadores opacos,
sin datos personales, precios ni información de pago.

Escanear una ficha no debe sustituir la autenticación
ni las validaciones de autorización.

Agregar una opción para generar un PDF imprimible
de las fichas con:

- Número grande.
- Código QR.
- Identidad visual de Pirotecnia San Rafael.
- Diseño de alto contraste.
- Márgenes adecuados para recortar y plastificar.

Permitir generar rangos de fichas e imprimir nuevamente
fichas individuales.

---

# 25. Atajos de teclado

Implementar atajos configurables compatibles con
teclado físico y navegadores utilizados por el proyecto.

Propuesta inicial:

Alt + N        Nueva cuenta
Alt + 1..9     Seleccionar cuenta
Alt + Derecha  Cuenta siguiente
Alt + Izquierda Cuenta anterior
Alt + B        Enfocar buscador
Alt + C        Abrir proceso de cobro
Alt + M        Mover producto
Alt + L        Listado de cuentas
Escape         Cerrar diálogo

Verificar conflictos con Safari, iPadOS, macOS y Windows.

No interceptar combinaciones que afecten la escritura
normal del usuario.

No ejecutar cobros definitivos mediante una combinación
accidental de teclado.

Mostrar una ayuda accesible con los atajos disponibles.

---

# 26. Arquitectura y base de datos

Antes de crear nuevas tablas, analizar las entidades existentes.

Reutilizar las estructuras actuales cuando sean compatibles
con el dominio y no generen duplicidad de responsabilidades.

Como referencia conceptual, evaluar las siguientes entidades:

- PosAccount
- PosAccountItem
- PosAccountActivity
- PosAccountTransfer
- PosAccountToken
- PosAccountTokenAssignment

No utilizar obligatoriamente estos nombres si existen
convenciones diferentes en el proyecto.

La cuenta debe contemplar conceptualmente campos como:

- id
- public_identifier
- display_number
- alias
- color
- branch_id
- created_by
- assigned_to
- customer_id
- customer_type_id
- device_identifier
- status
- version
- opened_at
- last_activity_at
- ready_for_checkout_at
- checkout_started_at
- completed_at
- cancelled_at
- merged_into_id
- sale_id
- created_at
- updated_at

Agregar índices, relaciones y restricciones necesarias.

Utilizar almacenamiento monetario de precisión exacta.
No utilizar float para importes financieros.

Evitar almacenar toda la lógica comercial en JSON cuando
requiera integridad referencial, consultas o cálculos.

Separar responsabilidades mediante acciones, servicios
o casos de uso equivalentes a:

- CreatePosAccount
- UpdatePosAccount
- AddItemToPosAccount
- UpdatePosAccountItem
- RemovePosAccountItem
- MovePosAccountItems
- MergePosAccounts
- SplitPosAccount
- AssignCustomerToPosAccount
- MarkPosAccountReady
- StartPosAccountCheckout
- CompletePosAccount
- CancelPosAccount
- AssignPosAccountToken
- ReleasePosAccountToken

Adaptar la estructura a la arquitectura real del proyecto.

No crear un componente Livewire monolítico.

No duplicar motores de precios, promociones,
inventario, consignación o cobro.

El backend debe ser la autoridad definitiva para
validar y calcular los importes comerciales.

---

# 27. Permisos

Integrar las nuevas acciones con el sistema actual
de roles y permisos.

Evaluar permisos específicos para:

- Crear cuentas.
- Consultar cuentas propias.
- Consultar cuentas de la sucursal.
- Modificar cuentas propias.
- Modificar cuentas de otros vendedores.
- Transferir cuentas.
- Mover productos.
- Fusionar cuentas.
- Dividir cuentas.
- Cancelar cuentas.
- Cobrar cuentas.
- Administrar fichas.
- Consultar auditoría.

Reutilizar los roles existentes.

No crear roles redundantes.

Aplicar las autorizaciones en el backend.

Respetar el aislamiento entre sucursales y organizaciones
cuando corresponda.

---

# 28. Rendimiento

La velocidad del POS es prioritaria.

Evitar:

- Recargar toda la página al cambiar de cuenta.
- Recargar todo el catálogo innecesariamente.
- Consultas N+1.
- Solicitudes duplicadas.
- Recalcular promociones de cuentas no modificadas.
- Descargar todos los productos de todas las cuentas.
- Renderizar nuevamente componentes que no cambiaron.
- Bloquear la interfaz mientras se guarda un cambio.
- Reiniciar el buscador en cada operación.

Utilizar actualizaciones optimistas cuando sean seguras,
con recuperación ante errores y reconciliación con el servidor.

Mantener en memoria los resúmenes de las cuentas disponibles.

Cargar detalles completos bajo demanda o mediante
una estrategia de caché controlada.

Objetivos de rendimiento:

- Respuesta visual al toque inferior a 100 ms.
- Cambio visual entre cuentas en caché inferior a 150 ms.
- Apertura visual de nueva cuenta inferior a 200 ms.
- Interfaz fluida con 20 cuentas abiertas.
- Funcionamiento estable con 50 cuentas abiertas.
- Sin pérdida de operaciones durante entradas rápidas.

Estos valores son objetivos de rendimiento que deben
medirse y documentarse.

No afirmar que se cumplen sin realizar mediciones.

---

# 29. Migración y compatibilidad con producción

El sistema actualmente se encuentra en producción.

La implementación debe ser incremental y compatible
con los datos existentes.

Antes de modificar la persistencia actual:

- Identificar carritos guardados.
- Identificar ventas en proceso.
- Identificar estructuras de almacenamiento local.
- Identificar sesiones activas relevantes.

Implementar una estrategia para convertir los carritos
existentes en cuentas abiertas sin perder productos,
cantidades, precios ni descuentos.

La migración debe ser idempotente.

No borrar la información anterior hasta confirmar
que se migró correctamente.

No utilizar:

- migrate:fresh
- migrate:refresh
- Eliminación masiva de registros.
- Truncado de tablas.
- Reinicio completo del almacenamiento local.
- Cambios destructivos innecesarios.

Implementar una opción de activación progresiva mediante
feature flag si es compatible con el proyecto.

No modificar producción ni ejecutar despliegues remotos.

---

# 30. Auditoría

Registrar las operaciones relevantes:

- Creación de cuenta.
- Cambio de alias.
- Asociación de cliente.
- Cambio de tipo de cliente.
- Cambio de vendedor.
- Agregar producto.
- Retirar producto.
- Modificar cantidad.
- Modificar precio.
- Aplicar descuento.
- Mover productos.
- Fusionar cuentas.
- Dividir cuentas.
- Marcar lista para cobrar.
- Iniciar cobro.
- Finalizar cuenta.
- Cancelar cuenta.
- Asignar ficha.
- Liberar ficha.

Cada registro debe identificar, cuando corresponda:

- Usuario.
- Cuenta.
- Fecha y hora.
- Dispositivo.
- Valor anterior.
- Valor nuevo.
- Cuenta relacionada.
- Motivo de modificación.

No registrar datos sensibles innecesarios.

---

# 31. Pruebas automatizadas obligatorias

Implementar pruebas unitarias, de integración, de componentes
y de navegador según la infraestructura disponible.

## Escenario 1. Cuatro cuentas simultáneas

Crear cuatro cuentas.

Cuenta 01:
Producto A x2 a $100.

Cuenta 02:
Producto B x3 a $200.

Cuenta 03:
Producto C x5 a $50.

Cuenta 04:
Producto D x1 a $500.

Verificar:

Cuenta 01 = $200.
Cuenta 02 = $600.
Cuenta 03 = $250.
Cuenta 04 = $500.

Cambiar repetidamente entre las cuatro cuentas.

Comprobar que ninguna pierde ni mezcla información.

## Escenario 2. Cobro independiente

Cobrar Cuenta 02.

Verificar:

- Se genera exactamente una venta de $600.
- Cuenta 02 queda finalizada.
- Las otras tres cuentas permanecen abiertas.
- Sus productos e importes siguen intactos.
- Solamente se registra el movimiento de inventario
  correspondiente a Cuenta 02.

## Escenario 3. Recuperación

Crear varias cuentas.

Recargar la página.

Cerrar y abrir nuevamente el navegador.

Verificar la recuperación de cuentas, productos,
cantidades, precios y cuenta activa.

## Escenario 4. Diferentes precios

Agregar el mismo producto a tres cuentas con
diferentes tipos de cliente.

Verificar que cada cuenta conserva su precio.

Modificar manualmente el precio de una cuenta.

Verificar que las demás permanecen intactas.

## Escenario 5. Cambio rápido

Agregar productos mientras se cambia rápidamente de cuenta.

Simular respuestas de red fuera de orden.

Verificar que cada producto termina exclusivamente
en la cuenta correspondiente.

## Escenario 6. Transferencias

Mover cantidades parciales.

Comprobar conservación de cantidades físicas,
recalculo de precios e integridad transaccional.

## Escenario 7. Fusión y división

Fusionar cuentas con diferentes descuentos.

Dividir una cuenta con cantidades parciales.

Verificar importes, promociones y trazabilidad.

## Escenario 8. Doble cobro

Intentar cobrar la misma cuenta desde dos dispositivos
simultáneamente.

Verificar que solamente se genera una venta,
un cobro y los movimientos correspondientes.

## Escenario 9. Pérdida de conexión

Simular desconexión temporal durante una modificación.

Verificar que no se pierden cambios y que los reintentos
no duplican operaciones.

## Escenario 10. Fichas QR

Asignar una ficha.

Escanearla desde otro dispositivo autorizado.

Finalizar la cuenta.

Reutilizar la ficha con una nueva cuenta.

Verificar que nunca se recupera información comercial
de la cuenta anterior por error.

## Escenario 11. Consignaciones

Mantener simultáneamente una cuenta de contado
y una cuenta de consignación.

Finalizar cada una.

Verificar que los movimientos comerciales, financieros
y de inventario corresponden exclusivamente a cada operación.

## Escenario 12. Regresión

Ejecutar las pruebas existentes del POS, precios,
inventario, promociones, clientes y consignaciones.

Comprobar que la nueva implementación no rompe
funcionalidades anteriores.

---

# 32. Fases de implementación

Ejecutar las fases en el siguiente orden.

## Fase 1. Núcleo de ventas simultáneas — CRÍTICA

- Modelo de cuentas abiertas.
- Independencia de carritos.
- Creación rápida.
- Cambio rápido.
- Barra visual de cuentas.
- Identificación mediante alias y colores.
- Persistencia.
- Recuperación automática.
- Cobro independiente.
- Integración con precios.
- Integración con inventario.
- Prevención de peticiones cruzadas.
- Prevención de cobros duplicados.
- Migración de carritos existentes.
- Diseño responsive.
- Pruebas automatizadas.

## Fase 2. Gestión avanzada

- Transferencias de productos.
- Fusión de cuentas.
- División de cuentas.
- Cancelaciones.
- Historial de operaciones.
- Atajos de teclado.

## Fase 3. Operación colaborativa

- Cola de cuentas por cobrar.
- Transferencia entre vendedores.
- Sincronización entre dispositivos.
- Permisos.
- Resolución de conflictos.
- Supervisión de cuentas.

## Fase 4. Fichas físicas

- Administración de fichas.
- Generación de QR.
- Impresión de fichas.
- Asignación y liberación.
- Integración con el escáner.

## Fase 5. Optimización y validación

- Perfilado de rendimiento.
- Pruebas de concurrencia.
- Pruebas responsive.
- Pruebas de recuperación.
- Pruebas de regresión.
- Revisión de accesibilidad.
- Ajustes finales de UX.

Completar y verificar cada fase antes de continuar
con la siguiente.

Mantener el sistema funcional durante toda
la implementación.

---

# 33. Criterios de aceptación

La implementación se considera terminada cuando:

- [ ] Se pueden gestionar cuatro o más ventas simultáneas.
- [ ] Una cuenta se crea con un solo toque.
- [ ] Cambiar de cuenta requiere un solo toque en iPad.
- [ ] Cada cuenta conserva información independiente.
- [ ] El carrito activo se identifica claramente.
- [ ] Los precios corresponden al cliente correcto.
- [ ] Los descuentos permanecen independientes.
- [ ] Las promociones se calculan por cuenta.
- [ ] El escáner respeta la cuenta activa.
- [ ] Las respuestas tardías no mezclan productos.
- [ ] Recargar la página no elimina las cuentas.
- [ ] Se pueden recuperar los cambios guardados.
- [ ] Se pueden mover productos entre cuentas.
- [ ] Se pueden fusionar cuentas.
- [ ] Se pueden dividir cuentas.
- [ ] Se pueden cancelar cuentas.
- [ ] Se puede cobrar una cuenta sin afectar las demás.
- [ ] No se generan ventas duplicadas.
- [ ] No se generan movimientos duplicados de inventario.
- [ ] Las consignaciones existentes siguen funcionando.
- [ ] Los dispositivos autorizados comparten cuentas.
- [ ] Las fichas QR son reutilizables.
- [ ] La interfaz funciona correctamente en celulares.
- [ ] La interfaz funciona correctamente en iPad.
- [ ] La interfaz funciona correctamente en escritorio.
- [ ] Se conserva la accesibilidad.
- [ ] Las pruebas automatizadas pasan.
- [ ] Se documentaron las mediciones de rendimiento.
- [ ] No se perdieron carritos existentes.

---

# 34. Entregables finales

Al terminar, entregar un informe con:

1. Diagnóstico de la implementación anterior.
2. Arquitectura implementada.
3. Archivos creados.
4. Archivos modificados.
5. Migraciones creadas.
6. Cambios en la base de datos.
7. Componentes reutilizados.
8. Reglas de negocio preservadas.
9. Nuevas funcionalidades.
10. Pruebas ejecutadas y sus resultados.
11. Mediciones de rendimiento.
12. Instrucciones de instalación y activación.
13. Estrategia de migración de carritos existentes.
14. Estrategia de rollback.
15. Dependencias adicionales, si fueron necesarias.
16. Limitaciones y pendientes reales.

Crear documentación técnica dentro del repositorio
siguiendo su estructura actual.

No declarar como funcional una característica que
no haya sido implementada o verificada.

No realizar commits, push ni despliegues remotos
sin autorización expresa.

---

# Principio fundamental de diseño

El vendedor debe poder atender a múltiples personas
como si cada una tuviera su propio carrito físico.

El sistema debe adaptarse al ritmo del vendedor.

Abrir cuenta: un toque.
Cambiar de cuenta: un toque.
Agregar producto: una interacción.
Consultar carrito: acceso inmediato.
Cobrar: utilizar el flujo existente.
Continuar atendiendo: sin perder contexto.

Priorizar siempre la velocidad, claridad visual,
integridad de la información y facilidad de operación.