# Segunda iteración de UI/UX del punto de venta — Pirotecnia San Rafael

## 1. Contexto

El POS recientemente recibió una refactorización visual que mejoró
considerablemente el aprovechamiento del espacio, la distribución
del carrito, la cabecera y las cuentas simultáneas.

Sin embargo, todavía existen problemas de usabilidad relacionados
con las tarjetas de productos, la selección de presentaciones,
la identificación de productos agregados y los indicadores
de sincronización.

El sistema se encuentra en producción y se utiliza principalmente
desde una iPad, tanto mediante controles táctiles como teclado físico.

Analiza la captura de pantalla proporcionada y la implementación
actual antes de realizar modificaciones.

Consulta AGENTS.md y los estándares de ingeniería de TejuinoLabs
disponibles en el repositorio.

## 2. Objetivo

Optimizar exclusivamente los siguientes elementos:

1. Tarjetas de productos.
2. Visualización de presentaciones.
3. Selección rápida de presentaciones.
4. Cantidades agregadas por presentación.
5. Identificación de productos presentes en el carrito.
6. Indicadores de inventario.
7. Indicadores de sincronización y conectividad.
8. Correcciones visuales menores.

Conservar la distribución general conseguida en la última
refactorización.

No realizar un rediseño completo del POS.

El objetivo es reducir la cantidad de interacciones necesarias
para atender a un cliente y permitir que el vendedor identifique
inmediatamente qué productos y presentaciones lleva cada cuenta.

---

# 3. Restricciones obligatorias

Preservar completamente:

- Arquitectura actual del POS.
- Cuentas simultáneas.
- Carritos independientes.
- Persistencia de borradores.
- Sincronización entre dispositivos.
- Idempotencia.
- Control de concurrencia.
- Reglas de inventario.
- Equivalencias físicas entre presentaciones.
- Precios por tipo de cliente.
- Precios personalizados.
- Descuentos.
- Promociones.
- Consignaciones.
- Créditos.
- Escáner.
- Métodos de cobro.
- Permisos.
- Validaciones comerciales.
- Mecanismos de recuperación ante errores.

No modificar contratos de API, migraciones ni estructura
de base de datos para resolver problemas exclusivamente visuales.

Reutilizar los métodos de negocio existentes.

No duplicar información del carrito en estructuras independientes
que puedan quedar desactualizadas.

No introducir frameworks adicionales.

No ejecutar despliegues, commits ni push.

Respetar todos los cambios locales existentes.

---

# 4. Rediseño de tarjetas de productos

## 4.1 Problema actual

Actualmente cada tarjeta muestra una presentación principal
y un botón con textos como:

+1
+2
+3

Este comportamiento presenta dos problemas:

- El vendedor puede interpretar que el botón agrega unidades.
- Es necesario realizar interacciones adicionales para conocer
  las demás presentaciones y sus precios.

También existe espacio vertical desaprovechado dentro
de algunas tarjetas.

La nueva distribución debe aprovechar ese espacio para
mostrar información comercial útil.

## 4.2 Estructura de cada tarjeta

Cada tarjeta debe organizarse en cuatro secciones:

A. Encabezado del producto.
B. Presentaciones y precios disponibles.
C. Información contextual o advertencias.
D. Controles de cantidad.

Ejemplo conceptual:

BOLA DE HUMO                         [ ⋯ ]

[ c/u       ] [ c/10      ] [ c/100     ]
[ $3.00     ] [ $25.00    ] [ $200.00   ]

[ − ]          [ 0 ]          [ + ]

La interfaz debe ser compacta, legible y consistente.

Evitar contenedores vacíos, espacios reservados y márgenes
que no aporten información.

## 4.3 Encabezado del producto

Mostrar:

- Nombre del producto.
- Indicador de producto agregado cuando corresponda.
- Advertencias relevantes.
- Menú contextual de acciones adicionales.

Alinear consistentemente todos los nombres de productos.

Preferentemente utilizar alineación izquierda para facilitar
la lectura rápida de nombres extensos.

Permitir hasta dos líneas para el nombre cuando sea necesario.

Si el nombre excede el espacio disponible, proporcionar
una forma accesible de consultarlo completo.

No mostrar repetidamente:

- Sin fotografía.
- Sin imagen.
- Imagen no disponible.

Cuando exista fotografía y el modo visual actual lo permita,
mantener su funcionamiento.

No reservar espacio para fotografías inexistentes.

---

# 5. Visualización inteligente de presentaciones

## 5.1 Producto con una presentación

Mostrar la presentación utilizando todo el ancho disponible.

Ejemplo:

Producto A

[ c/12                         ]
[ $250.00                      ]

[ − ]        [ 0 ]        [ + ]

Evitar botones adicionales para consultar presentaciones
cuando solamente exista una.

## 5.2 Producto con dos presentaciones

Mostrar ambas presentaciones simultáneamente.

Ejemplo:

Abejorrin

[ c/12            ] [ c/u             ]
[ $200.00         ] [ $20.00          ]

[ − ]        [ 0 ]        [ + ]

Ambas presentaciones deben ser seleccionables directamente.

## 5.3 Producto con tres presentaciones

Mostrar las tres presentaciones simultáneamente siempre
que el ancho real de la tarjeta permita mantener legibilidad.

Ejemplo:

Bola de humo

[ c/u      ] [ c/10     ] [ c/100    ]
[ $3.00    ] [ $25.00   ] [ $200.00  ]

[ − ]        [ 0 ]        [ + ]

No esconder automáticamente la segunda o tercera presentación
cuando existe espacio suficiente.

Si tres columnas no caben correctamente:

- Utilizar dos columnas y una fila adicional.
- Evaluar la redistribución del ancho de la tarjeta.
- Mantener todos los precios completos.

No sacrificar legibilidad para mantener tres columnas.

## 5.4 Productos con cuatro o más presentaciones

Mostrar directamente las presentaciones más relevantes
según el orden comercial existente.

Cuando exista espacio, mostrar hasta cuatro presentaciones
mediante una distribución de dos columnas y dos filas.

Para presentaciones adicionales utilizar un botón descriptivo:

[ Ver 2 presentaciones más ▾ ]

Alternativas válidas:

[ Otras presentaciones ]
[ Ver todas (5) ]

Eliminar los botones ambiguos:

+1
+2
+3

Al pulsar el botón adicional, abrir un panel, Popover,
Bottom Sheet o menú contextual con:

- Nombre del producto.
- Todas las presentaciones disponibles.
- Precio correspondiente.
- Cantidad agregada de cada presentación.
- Presentación seleccionada.
- Advertencias de precio cuando correspondan.

La selección debe requerir el mínimo de interacciones.

Mantener visible la presentación seleccionada aunque
originalmente se encontrara dentro de las adicionales.

No reordenar arbitrariamente las presentaciones mientras
el usuario está interactuando con la tarjeta.

---

# 6. Precios y legibilidad

Todos los importes monetarios deben mostrarse completos.

Nunca dividir importes entre líneas.

Incorrecto:

$200.
00

Correcto:

$200.00

Aplicar estrategias compatibles con el proyecto:

- white-space: nowrap.
- font-variant-numeric: tabular-nums.
- CSS Grid.
- Container queries.
- Tamaños de fuente adaptables.
- Distribuciones basadas en el ancho disponible.
- min-width basado en el contenido.

No utilizar overflow:hidden para ocultar partes del importe.

No truncar precios mediante puntos suspensivos.

No reducir excesivamente el tamaño de la fuente.

Si una presentación necesita mayor espacio, redistribuir
las columnas o utilizar una fila adicional.

Validar visualmente importes como:

$0.50
$3.00
$25.00
$200.00
$1,250.00
$12,500.00
$100,000.00

Mantener los formatos monetarios existentes del proyecto.

---

# 7. Selección de presentaciones

La presentación seleccionada debe identificarse
inmediatamente mediante:

- Fondo contrastante.
- Borde destacado.
- Indicador visual de selección.
- Estado accesible.
- Tipografía diferenciada.

Mantener la identidad visual actual.

Propuesta:

Presentación seleccionada:

- Fondo blanco.
- Texto azul oscuro.
- Borde destacado.

Presentación no seleccionada:

- Fondo azul institucional.
- Texto blanco.
- Borde de contraste moderado.

Presentación agregada al carrito:

- Indicador compacto de cantidad.
- Marca visual adicional.

La selección de una presentación debe actualizar
inmediatamente los controles de cantidad correspondientes.

No modificar la conducta comercial actual de selección
y agregado sin comprobar cómo funciona actualmente.

Separar conceptualmente:

- Seleccionar una presentación.
- Agregar una unidad.
- Modificar la cantidad.
- Consultar una presentación.

Evitar que seleccionar accidentalmente una presentación
modifique el carrito si el comportamiento existente
requiere una confirmación adicional.

---

# 8. Cantidades independientes por presentación

Esta funcionalidad es prioritaria.

El vendedor debe poder identificar desde el catálogo
cuántas unidades de cada presentación contiene
la cuenta activa.

Ejemplo:

Producto: Bola de humo.

La cuenta contiene:

- 5 piezas individuales.
- 2 paquetes de 10.
- 0 paquetes de 100.

La tarjeta debe representar:

[ c/u       ] [ c/10      ] [ c/100     ]
[ $3.00     ] [ $25.00    ] [ $200.00   ]
[ ✓ 5       ] [ ✓ 2       ] [           ]

Si la presentación seleccionada es c/10:

[ − ]         [ 2 ]         [ + ]

Si el vendedor selecciona c/u:

[ − ]         [ 5 ]         [ + ]

Si selecciona c/100:

[ − ]         [ 0 ]         [ + ]

El cambio entre presentaciones debe conservar las cantidades
de todas las demás.

Las cantidades deben derivarse del carrito real de la cuenta activa.

No almacenar contadores independientes que puedan quedar
desincronizados.

## Reglas obligatorias

Identificar las presentaciones utilizando sus identificadores
reales y la estructura existente del carrito.

No identificar una presentación únicamente por:

- Nombre.
- Texto visible.
- Precio.
- Posición dentro del arreglo.

Considerar las líneas del mismo producto y presentación
que tengan precios personalizados o condiciones diferentes.

Cuando existan varias líneas comerciales de una misma presentación,
mostrar la cantidad agregada total de manera informativa.

No fusionar automáticamente líneas comerciales diferentes.

Cuando una modificación de cantidad sea ambigua, utilizar
el flujo de edición existente para seleccionar la línea
correspondiente.

No eliminar accidentalmente descuentos o precios manuales.

---

# 9. Equivalencias físicas y comerciales

Preservar estrictamente las equivalencias actuales.

Ejemplo:

1 paquete de 100 piezas equivale físicamente a 100 piezas.

Sin embargo:

- 100 piezas individuales siguen siendo 100 piezas individuales.
- No deben convertirse automáticamente en un paquete.
- No deben cambiar automáticamente al precio de paquete.
- Un paquete no debe aparecer como 100 unidades individuales
  agregadas en la tarjeta.

Las cantidades mostradas en cada presentación representan
la cantidad comercial seleccionada.

Los cálculos físicos de inventario deben permanecer
en los mecanismos existentes.

---

# 10. Identificación de productos agregados al carrito

Cuando un producto tenga al menos una presentación agregada
a la cuenta activa, destacar discretamente su tarjeta.

Utilizar:

- Borde diferenciado.
- Indicador de selección comercial.
- Cantidad por presentación.
- Marca visual reconocible.

Ejemplo:

✓ Bola de humo                       [ ⋯ ]

[ c/u       ] [ c/10      ] [ c/100     ]
[ $3.00     ] [ $25.00    ] [ $200.00   ]
[ ✓ 5       ] [ ✓ 2       ] [           ]

El vendedor debe poder recorrer visualmente el catálogo
y distinguir los productos que ya agregó.

Cuando se elimine completamente un producto del carrito,
restaurar su apariencia normal.

No utilizar exclusivamente el color para representar
el estado agregado.

Aplicar una animación visual discreta al modificar la cantidad
cuando corresponda.

Duración sugerida:

100 a 180 ms.

Respetar prefers-reduced-motion.

No generar alertas emergentes que deban cerrarse manualmente
cada vez que se agrega un producto.

---

# 11. Integración con cuentas simultáneas

Todos los indicadores de productos y cantidades deben
corresponder exclusivamente a la cuenta activa.

Ejemplo:

Cuenta 01:

- Bola de humo c/u x5.
- Bola de humo c/10 x2.

Cuenta 02:

- Bola de humo c/u x1.
- Bola de humo c/100 x3.

Cuenta 03:

- No contiene este producto.

Al cambiar entre cuentas, la tarjeta debe mostrar
inmediatamente las cantidades correspondientes.

Cuenta 01:

c/u = 5
c/10 = 2
c/100 = 0

Cuenta 02:

c/u = 1
c/10 = 0
c/100 = 3

Cuenta 03:

c/u = 0
c/10 = 0
c/100 = 0

Nunca mostrar durante la transición cantidades pertenecientes
a otra cuenta como si fueran datos confirmados de la actual.

Actualizar los indicadores cuando ocurra cualquiera
de las siguientes acciones:

- Agregar producto desde el catálogo.
- Agregar producto desde el escáner.
- Modificar cantidad desde el carrito.
- Cambiar presentación desde el carrito.
- Eliminar producto.
- Recuperar borrador.
- Cambiar de cuenta.
- Mover productos.
- Fusionar cuentas.
- Dividir cuentas.
- Finalizar venta.
- Cancelar cuenta.
- Recibir una actualización válida desde otro dispositivo.

No realizar nuevas solicitudes HTTP únicamente para calcular
los indicadores visuales si la información ya existe localmente.

---

# 12. Controles de cantidad

Mantener los controles:

[ − ]         [ Cantidad ]         [ + ]

Mejorar los siguientes aspectos:

- Área táctil mínima de 44 x 44 px.
- Cantidad centrada.
- Botones claramente diferenciados.
- Campo numérico editable.
- Compatibilidad con teclado físico.
- Compatibilidad con teclado numérico móvil.
- Respuesta visual inmediata.
- Prevención de zoom accidental por pulsaciones rápidas.
- Protección contra modificaciones duplicadas por un mismo evento.

Permitir pulsaciones rápidas intencionales.

No implementar un debounce que provoque que el vendedor
pulse cinco veces y solamente se registren dos unidades.

Respetar los mecanismos actuales para eliminar una partida
cuando su cantidad llegue a cero.

Evitar decimales innecesarios en la representación visual.

Ejemplos:

0.000 → 0
1.000 → 1
2.000 → 2
2.500 → 2.5

No modificar la precisión interna de las cantidades.

---

# 13. Optimización del espacio vertical

Actualmente existen tarjetas con espacios vacíos importantes
debido a las advertencias de otros productos de la misma fila.

Revisar:

- min-height.
- height.
- grid-auto-rows.
- align-items.
- justify-content.
- flex-grow.
- Contenedores reservados para advertencias.
- Márgenes y padding.
- Elementos ocultos que continúan ocupando espacio.

Aprovechar el espacio para mostrar presentaciones adicionales
antes de aumentar la altura de las tarjetas.

Mantener la alineación de controles cuando sea posible.

Evitar cambios bruscos de tamaño cuando se agregan cantidades
o aparecen indicadores.

Objetivos aproximados en densidad normal:

- Tarjetas habituales de 160 a 210 px CSS.
- Espaciado entre tarjetas de 8 a 12 px.
- Encabezados compactos.
- Precios destacados.
- Controles táctiles suficientemente grandes.

Permitir alturas adicionales cuando el contenido,
las advertencias o la accesibilidad lo necesiten.

No imponer alturas rígidas que recorten información.

---

# 14. Indicadores de inventario

Actualmente algunas tarjetas muestran el símbolo infinito:

∞

Este símbolo puede interpretarse como inventario ilimitado,
cuando realmente representa un producto sin control de stock.

Eliminar esta ambigüedad.

Utilizar la biblioteca de iconos existente para representar
los diferentes estados.

Estados visuales sugeridos:

- Inventario registrado.
- Existencia baja.
- Existencia insuficiente.
- Inventario no registrado.
- Sin seguimiento de inventario.
- Inventario pendiente de verificación.

Para productos sin seguimiento utilizar un icono contextual
con descripción accesible:

"Sin seguimiento de inventario"

Evitar repetir textos extensos en todas las tarjetas
cuando no exista una advertencia que requiera intervención.

Cuando el usuario toque el indicador, mostrar la información
disponible mediante un Popover o panel contextual.

No depender exclusivamente de hover.

Mantener visibles las advertencias obligatorias existentes.

No representar existencias desconocidas como existencias
ilimitadas o confirmadas.

No modificar reglas de inventario.

---

# 15. Rediseño de indicadores de sincronización

## 15.1 Problema actual

La cabecera actualmente muestra simultáneamente:

- Un punto verde.
- Un indicador amarillo.
- La palabra "Pendiente".

Esta combinación es ambigua.

El vendedor necesita conocer exactamente:

- Si existe conexión.
- Si su carrito está guardado.
- Si existen cambios pendientes.
- Si puede cerrar la pantalla.
- Si existe algún error que requiera atención.

Diferenciar conectividad y sincronización.

Estar conectado a internet no significa necesariamente
que el carrito está guardado.

## 15.2 Estados de sincronización

Representar los estados reales disponibles en el sistema.

### Guardado

Color verde.

Icono de confirmación.

Texto:

"Guardado"

Mostrar únicamente cuando todos los cambios correspondientes
se encuentren confirmados por el servidor.

### Guardando

Color azul.

Indicador de progreso discreto.

Texto:

"Guardando…"

Mostrar cuando existe una solicitud de persistencia activa.

### Cambios pendientes

Color ámbar.

Icono de reloj.

Texto:

"Cambios pendientes"

Mostrar cuando el carrito tiene modificaciones todavía
no confirmadas.

### Sin conexión

Color ámbar o rojo según el estado de protección local.

Icono de conexión interrumpida.

Texto:

"Sin conexión"

Informar si existe un respaldo local confirmado.

### Error de sincronización

Color rojo.

Icono de advertencia.

Texto:

"Error al guardar"

Permitir consultar el detalle y las acciones de recuperación
existentes.

### Conflicto de actualización

Color ámbar o rojo.

Texto:

"Revisar cambios"

Informar cuando exista una versión diferente del servidor
que requiera intervención del vendedor.

### Confirmación desconocida

Mostrar cuando exista una operación enviada cuyo resultado
todavía no se haya podido determinar.

Texto:

"Confirmación pendiente"

No confundir este estado con una operación rechazada
o un simple error de validación.

## 15.3 Fuentes de información

Inspeccionar las propiedades existentes relacionadas con:

- draftSaving
- draftError
- draftUnsaved
- draftRequest
- draftReady
- recoveryRequired
- accountError
- accountLoading
- pending
- Estados de sincronización por cuenta.
- Estados de conectividad.
- Operaciones pendientes de confirmación.

Construir un estado visual derivado de estas propiedades.

No simular estados exitosos utilizando temporizadores.

No mostrar "Guardado" únicamente porque terminó una petición.

No mostrar "Guardado" si existen modificaciones posteriores
a la última versión confirmada.

No asumir que navigator.onLine garantiza comunicación
con el servidor.

Si la arquitectura actual no permite conocer algún estado
de manera confiable, documentarlo y utilizar una representación
neutral en lugar de inventar información.

---

# 16. Panel de detalle de sincronización

Al pulsar el indicador de sincronización de la cabecera,
mostrar un Popover o panel compacto.

Ejemplo con información disponible:

Estado de sincronización

Cuenta 11
Conexión: En línea
Último guardado: 19:54:32
Cambios pendientes: 2
Estado: Guardando

[ Reintentar guardado ]

Cuando exista un error:

No se pudieron confirmar los últimos cambios.

Cuenta 11
Último guardado confirmado: 19:53:20
Referencia: POS-XXXXXX

[ Reintentar ]
[ Revisar cambios ]
[ Ver detalles ]

Mostrar únicamente datos reales disponibles.

No inventar referencias de incidentes, cantidades pendientes
ni fechas de guardado.

Reutilizar los mecanismos existentes de recuperación.

No implementar acciones destructivas dentro de este panel
sin las confirmaciones correspondientes.

No exponer excepciones internas, tokens, credenciales,
trazas técnicas ni información sensible al vendedor.

---

# 17. Sincronización independiente por cuenta

Cada cuenta abierta debe poder mostrar su propio indicador
de sincronización cuando tenga algún problema.

Ejemplo:

Cuenta 07 · Sergio
2 uds · $380.00

Cuenta 06
2 uds · $450.00
Cambios pendientes

Cuenta 05
2 uds · $450.00
Error al guardar

Cuenta 04
3 uds · $580.00

Utilizar indicadores compactos para evitar incrementar
innecesariamente la altura de la barra.

Mostrar indicadores adicionales principalmente cuando exista:

- Error de guardado.
- Conflicto.
- Cambios pendientes prolongados.
- Confirmación desconocida.

La cuenta activa debe mostrar su estado detallado
en la cabecera.

Si una cuenta diferente tiene un error, el vendedor
debe poder identificarla sin tener que abrir todas
las cuentas individualmente.

No presentar el estado de una cuenta como estado global
de todas las cuentas.

No permitir que el cambio de cuenta oculte permanentemente
una advertencia importante.

---

# 18. Cambios pendientes prolongados

Evitar que una operación permanezca visualmente en estado
"Pendiente" sin proporcionar contexto.

Si una operación tarda más del tiempo habitual, mostrar
progresivamente información adicional.

Propuesta visual:

Durante los primeros segundos:

"Guardando…"

Después de 5 segundos:

"El guardado está tardando"

Después de 15 segundos:

"Esperando confirmación"

Mostrar acceso al detalle de sincronización.

Estos tiempos son exclusivamente de presentación.

No cancelar solicitudes, modificar su resultado, generar
nuevas operaciones ni eliminar mecanismos de idempotencia
por el simple transcurso del tiempo.

Reutilizar los mecanismos de timeout y recuperación existentes.

---

# 19. Correcciones menores de interfaz

Corregir pluralización, acentos y consistencia de textos.

Ejemplos:

1 cuentas → 1 cuenta
2 cuentas → 2 cuentas

1 unidades → 1 unidad
2 unidades → 2 unidades

1 partidas → 1 partida
2 partidas → 2 partidas

Publico General → Público general

Mantener consistencia en:

- Uso de mayúsculas.
- Formatos monetarios.
- Cantidades.
- Espaciados.
- Alineación.
- Tamaños de iconos.
- Estados activos y deshabilitados.

Reducir ligeramente el tamaño visual del botón
"+ Nueva cuenta" si existe espacio desperdiciado.

Preservar su facilidad de acceso táctil.

---

# 20. Rendimiento

El catálogo puede contener cientos de productos y múltiples
presentaciones por producto.

Evitar que la implementación de indicadores visuales
produzca degradaciones de rendimiento.

No recorrer todo el carrito repetidamente por cada presentación
de cada producto durante cada renderizado.

Evaluar una estructura derivada e indexada por:

- Cuenta.
- Producto.
- Presentación.

Por ejemplo, un Map calculado a partir del estado real
de las partidas.

El índice debe invalidarse o actualizarse correctamente
cuando cambie el carrito.

No crear una segunda fuente de verdad.

Evitar:

- Consultas N+1.
- Solicitudes HTTP adicionales.
- Observadores redundantes.
- Renderizados completos del catálogo.
- Reconstrucciones innecesarias del DOM.
- Pérdida de foco.
- Saltos de scroll.
- Cambios de tamaño repetitivos.

Mantener una respuesta visual inmediata al agregar productos
y cambiar de cuenta.

Medir el comportamiento antes y después con:

- 100 productos.
- 500 productos.
- 1,000 productos cuando el entorno lo permita.
- 20 cuentas abiertas.
- Carritos con 50 partidas.

No afirmar mejoras de rendimiento sin mediciones.

---

# 21. Compatibilidad responsive

Validar la interfaz en:

Escritorio:

- 1920 x 1080.
- 1440 x 900.
- 1366 x 768.

iPad horizontal:

- 1024 x 768.
- 1080 x 810.
- 1180 x 820.
- 1194 x 834.
- 1366 x 1024.

iPad vertical:

- 768 x 1024.
- 810 x 1080.
- 834 x 1194.

Celulares:

- 360 x 800.
- 390 x 844.
- 430 x 932.

La cantidad de presentaciones visibles debe depender
del ancho real de la tarjeta y del espacio disponible.

Evitar utilizar únicamente el ancho general de la pantalla
para determinar cuántas presentaciones caben.

Respetar los modos de densidad visual y accesibilidad
existentes.

---

# 22. Archivos que deben revisarse

Inspeccionar especialmente:

- resources/views/panel/cashier/index.blade.php
- resources/js/cashier-pos.js
- resources/js/pos-accounts.js
- resources/js/pos-draft.js
- resources/js/pos-commercial.js
- resources/js/pos-catalog-capture.js
- resources/js/pos-mobile-ui.js
- resources/js/pos-layout.js
- resources/js/pos-viewport.js
- resources/js/pos-preferences.js
- resources/js/pos-scanner.js
- Estilos CSS relacionados con el POS.
- Componentes Blade asociados al catálogo.
- Componentes de indicadores y sincronización.

Localizar las implementaciones reales si los archivos
han cambiado de ubicación.

Encapsular los estilos dentro del POS.

No modificar estilos globales que afecten otros módulos.

---

# 23. Pruebas funcionales y visuales obligatorias

## Escenario 1. Presentaciones visibles

Producto con tres presentaciones:

- Individual $3.00.
- Paquete de 10 $25.00.
- Paquete de 100 $200.00.

Verificar que las tres presentaciones son identificables,
seleccionables y legibles.

## Escenario 2. Cantidades independientes

Agregar:

- 5 individuales.
- 2 paquetes de 10.
- 1 paquete de 100.

Verificar que cada presentación muestra su cantidad correcta.

Total comercial esperado:

5 × $3.00 = $15.00
2 × $25.00 = $50.00
1 × $200.00 = $200.00

Total = $265.00

Equivalencia física = 125 piezas.

No convertir automáticamente las presentaciones.

## Escenario 3. Cambio entre cuentas

Crear cuatro cuentas con diferentes cantidades del mismo
producto en diferentes presentaciones.

Cambiar rápidamente entre las cuatro.

Verificar que los indicadores nunca mezclan información.

## Escenario 4. Modificación desde carrito

Modificar cantidades desde el carrito lateral.

Verificar que las tarjetas del catálogo se actualizan
inmediatamente.

Eliminar una presentación.

Verificar que desaparece su indicador sin afectar las demás.

## Escenario 5. Precios personalizados

Agregar una misma presentación con diferentes condiciones
comerciales admitidas por el sistema.

Verificar que los indicadores muestran las cantidades
correctas sin fusionar ni modificar precios.

## Escenario 6. Productos sin precio

Verificar:

- Precio pendiente.
- Precio manual.
- Precio guardado en catálogo.
- Presentaciones parcialmente configuradas.

Mantener las acciones y validaciones existentes.

## Escenario 7. Sincronización

Simular:

- Guardado exitoso.
- Guardado lento.
- Pérdida de conexión.
- Error de servidor.
- Conflicto de versión.
- Confirmación desconocida.
- Recuperación de conexión.
- Cambio de cuenta durante una solicitud.

Verificar que los indicadores corresponden al estado real.

## Escenario 8. Pruebas visuales

Validar:

- Productos con nombres largos.
- Productos con una presentación.
- Productos con dos presentaciones.
- Productos con tres presentaciones.
- Productos con cinco o más presentaciones.
- Precios de cinco y seis dígitos.
- Cantidades superiores a 999.
- Modo accesible.
- Modo compacto.
- Pantallas táctiles.
- Teclado físico.

Generar capturas comparativas antes y después cuando
las herramientas disponibles lo permitan.

---

# 24. Criterios de aceptación

- [ ] Se eliminaron los botones ambiguos +1, +2 y +3
      utilizados para representar presentaciones adicionales.
- [ ] Las presentaciones habituales son visibles directamente.
- [ ] Los precios nunca se fragmentan.
- [ ] Cada presentación muestra su cantidad correspondiente.
- [ ] El catálogo identifica productos agregados al carrito.
- [ ] Las cantidades se actualizan al modificar el carrito.
- [ ] Las cantidades son independientes por cuenta.
- [ ] Los precios personalizados se conservan.
- [ ] No se convierten presentaciones automáticamente.
- [ ] Se aprovechó el espacio vertical de las tarjetas.
- [ ] El símbolo infinito fue sustituido por información clara.
- [ ] Los estados de sincronización son comprensibles.
- [ ] Se distingue conexión de guardado.
- [ ] Las cuentas con errores pueden identificarse.
- [ ] El indicador de sincronización muestra información real.
- [ ] No se muestran confirmaciones falsas de guardado.
- [ ] Se corrigieron pluralizaciones y textos.
- [ ] Se conserva la distribución general del POS.
- [ ] Se conserva la accesibilidad.
- [ ] No se introdujeron consultas HTTP innecesarias.
- [ ] Las pruebas existentes continúan pasando.
- [ ] No se modificaron reglas de negocio.

---

# 25. Entregables

Al finalizar proporcionar:

1. Diagnóstico de los problemas encontrados.
2. Resumen de las modificaciones implementadas.
3. Archivos modificados.
4. Capturas comparativas antes y después.
5. Comportamiento por dispositivo.
6. Estrategia utilizada para calcular cantidades por presentación.
7. Estrategia utilizada para representar la sincronización.
8. Resultados de las pruebas.
9. Mediciones de rendimiento.
10. Limitaciones pendientes.

Procede directamente con la implementación.

No detenerte después del análisis.

No realizar otra refactorización general del POS.

Priorizar que el vendedor pueda identificar productos,
presentaciones, precios y cantidades desde una sola pantalla
con el mínimo de interacciones posibles.