# Refactorización integral de UI/UX del punto de venta

## Contexto

Estás trabajando en el sistema de Pirotecnia San Rafael,
desarrollado con Laravel, Blade, Alpine.js, Livewire y Tailwind CSS,
según las tecnologías disponibles en el repositorio.

El punto de venta actualmente permite gestionar múltiples cuentas
simultáneas, seleccionar productos, cambiar presentaciones,
administrar clientes, aplicar descuentos y realizar cobros.

La implementación actual presenta problemas importantes de
distribución visual, aprovechamiento del espacio disponible,
jerarquía de información y facilidad de operación.

El POS se utiliza principalmente desde:

- iPad con teclado físico.
- iPad mediante controles táctiles.
- Computadoras de escritorio.
- Laptops.
- Teléfonos móviles.

Analiza la captura de pantalla proporcionada como referencia
del estado actual.

Antes de implementar, inspecciona los componentes, estilos,
comportamientos responsive y estructura del POS existente.

Consulta los archivos AGENTS.md y los estándares de ingeniería
de TejuinoLabs disponibles.

## 1. Objetivo principal

Rediseñar la interfaz del POS para convertirla en una herramienta
de operación rápida, compacta, intuitiva, profesional y accesible.

El vendedor debe poder concentrarse principalmente en:

1. Identificar la cuenta activa.
2. Cambiar entre clientes.
3. Buscar productos.
4. Seleccionar presentaciones.
5. Agregar productos.
6. Consultar el carrito.
7. Modificar cantidades.
8. Cobrar.

El resto de las funcionalidades deben continuar disponibles
mediante acciones secundarias, menús contextuales,
secciones desplegables y controles bajo demanda.

Reducir el ruido visual y aprovechar al máximo la pantalla.

---

# 2. Restricciones obligatorias

Esta tarea es exclusivamente una refactorización de UI/UX.

NO modificar:

- Reglas de negocio.
- Estructura de base de datos.
- Migraciones.
- Contratos de API.
- Endpoints existentes.
- Cálculos financieros.
- Cálculos de precios.
- Equivalencias entre presentaciones.
- Lógica de inventario.
- Lógica de descuentos.
- Lógica de promociones.
- Lógica de consignaciones.
- Lógica de cobros.
- Permisos y autorizaciones.
- Persistencia de carritos.
- Sincronización de cuentas.
- Idempotencia.
- Validaciones comerciales.
- Control de concurrencia.
- Mecanismos de recuperación.

Preservar las modificaciones locales existentes.

Reutilizar los métodos, propiedades, eventos, referencias,
bindings y componentes existentes.

Permitir modificaciones de JavaScript únicamente cuando sean
necesarias para comportamientos de presentación, navegación,
interacción, accesibilidad y distribución visual.

No eliminar funcionalidades para simplificar la interfaz.

No crear una segunda implementación del POS.

No agregar frameworks de frontend innecesarios.

No realizar commits, push ni despliegues remotos.

---

# 3. Problemas visuales actuales

Corregir específicamente los siguientes problemas:

1. La cabecera ocupa demasiado espacio vertical.

2. La barra de cuentas abiertas es demasiado alta.

3. Existe demasiado espacio desperdiciado entre la barra
   de cuentas y el buscador.

4. Los selectores de punto de venta y tipo de cliente
   ocupan todo el ancho disponible.

5. El botón de caja y autorizaciones ocupa una fila completa.

6. El indicador de guardado ocupa espacio innecesario.

7. Las tarjetas de productos son demasiado altas.

8. Se muestra repetidamente el texto "Sin fotografía".

9. Se muestra repetidamente el texto "Sin control de stock".

10. Las presentaciones dividen los importes monetarios
    en múltiples líneas.

11. Las tarjetas muestran diferentes distribuciones visuales
    según la cantidad de presentaciones.

12. El carrito tiene demasiadas configuraciones visibles.

13. Las partidas del carrito ocupan demasiado espacio vertical.

14. El vendedor apenas puede visualizar los productos
    que ha agregado.

15. El código promocional permanece visible incluso
    cuando no se utiliza.

16. El botón de cobro se superpone al total de la venta.

17. Algunas cantidades muestran decimales innecesarios.

18. Existen controles excesivamente grandes en acciones
    de baja frecuencia.

19. La información importante compite visualmente
    con configuraciones secundarias.

20. El espacio disponible en iPad no se aprovecha correctamente.

---

# 4. Nueva arquitectura visual

Organizar la pantalla en cuatro regiones principales:

A. Cabecera operativa compacta.

B. Barra de cuentas simultáneas.

C. Área principal de trabajo.

D. Resumen y cobro del carrito.

En escritorio y tablet horizontal, utilizar una distribución
de dos columnas dentro del área principal.

Columna izquierda:

- Buscador.
- Escáner.
- Filtros.
- Catálogo de productos.

Columna derecha:

- Identificación de cuenta.
- Cliente.
- Productos agregados.
- Resumen.
- Cobro.

Utilizar CSS Grid y Flexbox según corresponda.

La aplicación debe adaptarse a la altura real disponible
del viewport.

Evitar que toda la página necesite desplazamiento vertical
para acceder a las acciones principales.

El catálogo y el listado de artículos del carrito deben
tener desplazamiento independiente.

La cabecera, buscador y acciones principales deben permanecer
accesibles durante la operación.

---

# 5. Cabecera operativa compacta

Reducir considerablemente la altura de la cabecera.

Altura objetivo en escritorio:

48 a 56 px.

Distribución propuesta:

Izquierda:

- Isotipo de San Rafael.
- Nombre corto del POS.
- Punto de venta seleccionado.

Centro:

- Estado de conexión.
- Estado de sincronización.

Derecha:

- Caja y autorizaciones.
- Solicitudes.
- Accesibilidad.
- Menú de opciones.

Utilizar iconos consistentes con la librería actual.

Mostrar textos completos cuando exista espacio suficiente.

En resoluciones reducidas utilizar iconos acompañados
de nombres accesibles y ayudas contextuales.

Integrar los indicadores:

- En línea.
- Sin conexión.
- Guardado.
- Guardando.
- Cambios pendientes.
- Error de sincronización.

Evitar que estos indicadores consuman filas independientes.

Los errores que requieran intervención deben permanecer
claramente visibles y accesibles.

Eliminar espacios vacíos y márgenes excesivos.

---

# 6. Rediseño de cuentas simultáneas

La barra de cuentas debe funcionar como un sistema
de pestañas comerciales compactas.

Cada cuenta debe ocupar aproximadamente entre 140 y 190 px
de ancho y entre 54 y 68 px de alto en modo normal.

Adaptar estas dimensiones según el dispositivo
y el modo de accesibilidad.

Mostrar únicamente:

Primera línea:

- Indicador de color.
- Número de cuenta.
- Alias, cuando exista.

Segunda línea:

- Cantidad de artículos.
- Total actual.

Ejemplos:

07 · Sergio
2 uds · $380.00

06
2 uds · $450.00

05
2 uds · $450.00

04
3 uds · $580.00

Eliminar de la vista predeterminada:

- "Sin identificar".
- "En selección", cuando sea el estado normal.
- Decimales innecesarios en cantidades.
- Información administrativa secundaria.

Mostrar estados especiales mediante indicadores compactos:

- Lista para cobrar.
- En proceso de cobro.
- Pendiente de sincronización.
- Error.
- Precios pendientes.

La cuenta activa debe distinguirse mediante:

- Fondo destacado.
- Borde.
- Indicador de selección.
- Tipografía diferenciada.
- Color identificador.

No depender exclusivamente del color.

Mantener el botón "+ Nueva cuenta" permanentemente accesible.

Mantener el selector de todas las cuentas disponible.

Cuando existan demasiadas cuentas:

- Permitir desplazamiento horizontal.
- Evitar incrementar la altura de la barra.
- Mantener visible la cuenta activa.
- Permitir desplazamiento táctil.
- No cambiar arbitrariamente el orden de las cuentas
  mientras el vendedor interactúa con ellas.

Evitar saltos visuales cuando cambia el total de una cuenta.

El cambio de cuenta debe continuar realizándose
mediante una sola interacción.

---

# 7. Configuración compacta de venta

Eliminar la sección extensa que actualmente contiene:

- Caja y autorizaciones.
- Punto de venta.
- Tipo de cliente.
- Modalidad general de venta.

Redistribuir estos elementos.

El punto de venta puede formar parte de la cabecera.

El tipo de cliente y la modalidad de venta deben estar
asociados visualmente con la cuenta activa.

Utilizar controles compactos similares a:

[ Contenedor ▾ ] [ Público general ▾ ] [ Contado ▾ ]

Mostrar estos controles en una misma fila cuando exista
espacio suficiente.

Permitir modificar directamente cada configuración
respetando el comportamiento actual.

En dispositivos reducidos utilizar una sección compacta
de configuración de venta.

Evitar selectores que ocupen todo el ancho de la pantalla
sin una necesidad funcional.

No ocultar condiciones comerciales importantes como
crédito, consignación o precios especiales.

---

# 8. Buscador de productos

El buscador es uno de los elementos principales del POS.

Debe permanecer visible durante toda la operación.

Distribución:

[ Buscar producto, SKU o alias... ] [ Escanear ] [ Filtros ]

Requisitos:

- Altura aproximada de 48 a 54 px.
- Campo de búsqueda amplio.
- Botón para limpiar búsqueda.
- Icono de búsqueda.
- Acceso rápido al escáner.
- Acceso a filtros.
- Indicador de filtros activos.
- Compatibilidad con teclado físico.
- Preservar el foco cuando corresponda.
- Evitar movimientos innecesarios del viewport.
- Mantener resultados visibles al agregar productos.
- Evitar que la apertura del teclado virtual oculte
  completamente los resultados.

No modificar la lógica de búsqueda existente.

No generar nuevas consultas innecesarias por cambios
exclusivamente visuales.

---

# 9. Rediseño de tarjetas de productos

El catálogo debe mostrar la mayor cantidad razonable
de productos sin sacrificar legibilidad ni facilidad táctil.

Actualmente las tarjetas ocupan demasiado espacio.

Rediseñar las tarjetas con una estructura compacta
y consistente.

Cada tarjeta debe contener:

1. Nombre del producto.
2. Presentaciones y precios.
3. Control de cantidad.
4. Acciones adicionales bajo demanda.
5. Advertencias relevantes cuando corresponda.

Altura objetivo en modo compacto:

160 a 210 px para productos habituales.

Permitir crecimiento natural cuando el contenido
realmente lo requiera.

Evitar alturas rígidas que provoquen recortes.

## 9.1 Nombre del producto

- Tipografía clara y destacada.
- Máximo dos líneas visibles en productos habituales.
- Permitir consultar el nombre completo.
- Evitar espacios reservados innecesariamente.

Si el producto no tiene fotografía:

- No mostrar repetidamente "Sin fotografía".
- No reservar un contenedor vacío para una imagen.
- Aprovechar ese espacio para el nombre y las presentaciones.

Si existe fotografía:

- Mostrar miniatura optimizada cuando el espacio lo permita.
- Mantener compatibilidad con el modo visual existente.

## 9.2 Presentaciones y precios

Este apartado es crítico.

Actualmente precios como $25.00 aparecen visualmente
divididos de la siguiente manera:

$25.
00

Esto debe eliminarse completamente.

Los importes monetarios nunca deben dividirse entre líneas.

Utilizar cuando corresponda:

- white-space: nowrap.
- font-variant-numeric: tabular-nums.
- min-width basado en el contenido.
- Grid adaptable.
- Tamaños tipográficos responsivos.
- Distribución mediante auto-fit o mecanismos equivalentes.
- Container queries si son compatibles con el proyecto.

Ejemplo de producto:

Bola de humo

[ c/10       ] [ c/100      ] [ c/u        ]
[ $25.00     ] [ $200.00    ] [ $3.00      ]

Cuando no exista espacio para mostrar tres presentaciones,
distribuirlas en dos filas o utilizar un selector compacto
de presentaciones adicionales.

Nunca reducir el tamaño de la fuente hasta volver
ilegible un precio.

Nunca truncar un importe monetario.

Nunca ocultar los centavos mediante overflow.

Probar importes desde $0.50 hasta $100,000.00.

La presentación seleccionada debe distinguirse claramente
mediante fondo, borde y estado accesible.

Mantener las reglas actuales de selección y agregado.

## 9.3 Cantidades

Utilizar controles compactos:

[ − ] [ 2 ] [ + ]

Requisitos:

- Botones táctiles de mínimo 44 x 44 px.
- Cantidad centrada.
- Campo editable.
- Soporte de teclado numérico.
- Incrementos rápidos.
- Prevención de zoom accidental por toques repetidos.
- Sin bloquear el zoom de accesibilidad.
- Mantener el comportamiento actual del producto
  y la presentación seleccionada.

Eliminar decimales innecesarios únicamente en la presentación.

Ejemplos:

2.000 → 2
3.000 → 3
2.500 → 2.5

No modificar los valores almacenados ni su precisión interna.

## 9.4 Inventario

Reducir la repetición de información secundaria.

Actualmente muchas tarjetas muestran:

"Sin control de stock"

Esta información puede representarse mediante un indicador
compacto y accesible cuando no requiera intervención.

Mantener visibles las advertencias relevantes:

- Existencias insuficientes.
- Inventario pendiente de revisión.
- Precio pendiente.
- Restricciones comerciales.
- Producto no disponible.
- Cualquier advertencia obligatoria existente.

No ocultar advertencias que afecten la decisión del vendedor.

## 9.5 Acciones adicionales

Sustituir el texto repetitivo "Más opciones" por un botón
contextual accesible cuando sea adecuado.

Utilizar un icono de tres puntos.

Conservar todas las acciones existentes.

No depender de hover para acceder a funcionalidades.

---

# 10. Rediseño completo del carrito

El carrito es una de las principales prioridades de esta tarea.

Actualmente existe demasiado espacio ocupado por configuraciones
y muy poco espacio para visualizar los artículos agregados.

Organizar el carrito en tres regiones:

1. Encabezado compacto.
2. Lista de artículos con desplazamiento independiente.
3. Resumen y cobro permanentemente visibles.

La lista de artículos debe recibir todo el espacio flexible
disponible.

## 10.1 Encabezado del carrito

Mostrar:

Cuenta 06 · Sergio                [ Cliente ] [ ⋯ ]
2 partidas · 2 unidades
Público general · Contado

Si no existe alias, mostrar únicamente el número de cuenta.

Integrar en el menú contextual:

- Opciones de esta cuenta.
- Editar alias.
- Cambiar cliente.
- Cambiar modalidad.
- Mover productos.
- Fusionar cuenta.
- Dividir cuenta.
- Transferir cuenta.
- Cancelar cuenta.
- Otras acciones existentes.

Mostrar exclusivamente las acciones realmente implementadas
y autorizadas.

Evitar botones administrativos que ocupen una fila completa.

## 10.2 Partidas compactas

Rediseñar cada partida para mostrar la información esencial
sin necesidad de expandirla.

Ejemplo:

Abejorrin · c/12                         $200.00
$200.00 c/u          [ − ] [ 1 ] [ + ]   [ ⋯ ]

Abejorro · c/12                          $250.00
$250.00 c/u          [ − ] [ 1 ] [ + ]   [ ⋯ ]

Cada partida debe mostrar:

- Nombre.
- Presentación.
- Precio unitario.
- Cantidad.
- Importe de la línea.
- Controles de cantidad.
- Acceso a acciones adicionales.

Altura objetivo para una partida habitual:

76 a 100 px.

Permitir crecimiento cuando existan nombres extensos,
advertencias o condiciones comerciales especiales.

Evitar repetir la presentación innecesariamente.

Eliminar espacios verticales excesivos.

No mostrar permanentemente todos los botones de edición.

## 10.3 Edición de artículos

Al seleccionar una partida o su botón de opciones,
mostrar las acciones disponibles:

- Cambiar presentación.
- Editar precio.
- Modificar cantidad.
- Aplicar descuento.
- Mover a otra cuenta.
- Consultar información.
- Eliminar producto.
- Otras acciones existentes.

Utilizar un menú contextual, Popover, Bottom Sheet
o sección desplegable según el dispositivo.

Conservar los flujos y validaciones existentes.

No abrir automáticamente todas las opciones de todas
las partidas.

Destacar temporalmente el último artículo agregado.

Permitir localizar rápidamente el producto recién agregado.

No desplazar arbitrariamente al vendedor cuando esté
editando otra partida.

## 10.4 Alertas por partida

Representar mediante etiquetas compactas:

- Precio pendiente.
- Precio manual.
- Descuento.
- Bonificación.
- Inventario pendiente.
- Otras condiciones existentes.

Mantener advertencias críticas visibles sin necesidad
de abrir menús adicionales.

---

# 11. Promociones y descuentos

Actualmente la sección de código promocional ocupa
demasiado espacio incluso cuando no se utiliza.

Reemplazar el formulario permanentemente visible por
acciones compactas:

[ + Promoción ] [ + Descuento ]

Al pulsar, mostrar el formulario correspondiente.

Cuando exista una promoción aplicada, mostrar una etiqueta:

PROMO10 · −$45.00   [ × ]

Cuando exista un descuento activo:

Descuento 5% · −$22.50

Las promociones activas deben permanecer identificables.

Conservar todos los permisos y procesos de autorización.

No modificar cálculos ni condiciones comerciales.

---

# 12. Resumen de venta y botón de cobro

Corregir inmediatamente la superposición existente
entre el total y el botón Cobrar.

El resumen debe ocupar su propia región dentro
de la estructura del carrito.

Distribución propuesta:

[ + Promoción ] [ + Descuento ]

Subtotal                         $450.00
Descuento                          $0.00

TOTAL                            $450.00

[            COBRAR $450.00            ]

El total y el botón de cobro deben permanecer visibles
simultáneamente.

Utilizar una estructura de layout que reserve físicamente
el espacio necesario para ambos elementos.

Evitar posicionar el botón mediante position:absolute
o position:fixed sobre el contenido del resumen.

Priorizar:

- CSS Grid.
- grid-template-rows: auto minmax(0, 1fr) auto.
- Flexbox.
- min-height: 0.
- overflow-y: auto.
- Altura dinámica del viewport.

El botón principal debe:

- Tener alto contraste.
- Mostrar el importe completo.
- Tener un área táctil suficientemente grande.
- Respetar los estados de bloqueo existentes.
- Mostrar la acción correspondiente a la modalidad.
- Evitar pulsaciones accidentales repetidas.

Respetar etiquetas existentes como:

- Cobrar.
- Confirmar crédito.
- Confirmar consignación.
- Recuperar operación.
- Otras acciones comerciales existentes.

No sustituir indiscriminadamente todas las modalidades
por la palabra Cobrar.

---

# 13. Distribución responsive

## Escritorio grande

Referencia: 1920 x 1080.

- Catálogo entre 68% y 72% del ancho.
- Carrito entre 28% y 32%.
- Entre 4 y 6 columnas de productos según espacio real.
- Cabecera compacta.
- Cuentas en una sola fila.

## Laptop

Referencia: 1366 x 768.

- Catálogo entre 64% y 68%.
- Carrito entre 32% y 36%.
- Entre 3 y 4 columnas de productos.
- Priorizar visibilidad del carrito.
- Reducir márgenes secundarios.

## iPad horizontal

Referencias:

- 1024 x 768.
- 1080 x 810.
- 1180 x 820.
- 1194 x 834.
- 1366 x 1024.

Requisitos:

- Distribución de dos columnas cuando sea viable.
- Catálogo y carrito visibles simultáneamente.
- Buscador siempre accesible.
- Cuentas compactas.
- Botones táctiles.
- Total siempre visible.
- Desplazamientos independientes.
- Compatibilidad con teclado físico.

No asumir que todas las iPad tienen el mismo viewport.

## iPad vertical

- Barra compacta de cuentas.
- Buscador accesible.
- Catálogo adaptable.
- Carrito lateral o inferior según espacio disponible.
- Acceso al carrito mediante un solo toque.
- Mantener visible el importe de la cuenta activa.

## Teléfono móvil

Referencias:

- 360 x 800.
- 390 x 844.
- 430 x 932.

Mostrar:

- Cabecera compacta.
- Selector de cuenta.
- Nueva cuenta.
- Buscador.
- Catálogo adaptable.
- Barra inferior permanente de carrito.

Ejemplo:

[ 7 artículos · $1,344.00    Ver carrito ↑ ]

Al pulsar, abrir el carrito mediante un Bottom Sheet
ampliable o pantalla de carrito optimizada.

El carrito debe permitir consultar todos los artículos,
modificar cantidades, editar partidas y acceder al cobro.

Respetar:

- 100dvh cuando corresponda.
- Safe areas.
- Teclado virtual.
- Barra de navegación de Safari.
- Orientación horizontal y vertical.

No permitir desplazamiento horizontal accidental
de toda la página.

---

# 14. Modos de densidad visual

Aprovechar el módulo de accesibilidad existente para
ofrecer distintos niveles de densidad visual.

## Modo compacto

Pensado para vendedores experimentados.

- Mayor cantidad de productos visibles.
- Menor espacio entre elementos.
- Partidas compactas.
- Información secundaria bajo demanda.

## Modo normal

Pensado para operación cotidiana.

- Equilibrio entre velocidad y legibilidad.
- Controles táctiles cómodos.
- Información comercial clara.

## Modo accesible

Pensado para personas con debilidad visual.

- Tipografía grande.
- Precios destacados.
- Controles táctiles ampliados.
- Contraste elevado.
- Mayor separación entre elementos.
- Iconos fácilmente reconocibles.
- Menor cantidad de productos por fila.

Reutilizar las preferencias existentes.

No crear sistemas duplicados de accesibilidad.

Persistir la preferencia utilizando el mecanismo
actual de preferencias visuales.

---

# 15. Identidad visual

Mantener la identidad visual de Pirotecnia San Rafael.

Conservar la paleta y variables de diseño existentes.

Utilizar consistentemente:

- Azul institucional para superficies.
- Azul oscuro para fondos.
- Magenta institucional para acciones primarias.
- Blanco para información destacada.
- Verde para confirmaciones.
- Ámbar para advertencias.
- Rojo para errores o acciones destructivas.

Evitar:

- Exceso de bordes.
- Exceso de tarjetas anidadas.
- Sombras innecesarias.
- Gradientes decorativos.
- Demasiados colores compitiendo por atención.
- Textos secundarios repetitivos.
- Botones grandes para acciones poco frecuentes.

Mantener una estética profesional de software comercial.

La interfaz debe sentirse como un POS especializado,
rápido y diseñado para jornadas prolongadas de trabajo.

---

# 16. Rendimiento de la interfaz

Preservar o mejorar el rendimiento actual.

Evitar:

- Renderizados completos innecesarios.
- Reconstrucción de todas las tarjetas al cambiar cantidades.
- Cálculos repetidos durante el renderizado.
- Pérdida de foco del buscador.
- Saltos de scroll.
- Reinicialización innecesaria de componentes.
- Nuevas solicitudes HTTP por cambios visuales.
- Animaciones largas.
- Desplazamientos involuntarios del layout.

Utilizar identificadores estables en los componentes
renderizados dinámicamente.

Mantener las animaciones entre 100 y 200 ms cuando
aporten claridad a la interacción.

Respetar prefers-reduced-motion.

---

# 17. Archivos que deben inspeccionarse

Localizar y revisar especialmente:

- resources/views/panel/cashier/index.blade.php
- resources/js/cashier-pos.js
- resources/js/pos-accounts.js
- resources/js/pos-mobile-ui.js
- resources/js/pos-layout.js
- resources/js/pos-viewport.js
- resources/js/pos-preferences.js
- resources/js/pos-commercial.js
- Componentes Blade relacionados.
- Hojas de estilos del POS.
- Estilos responsive.
- Estilos de accesibilidad.

Identificar las dependencias reales antes de modificar.

Evitar estilos globales que afecten otros módulos.

Encapsular los cambios visuales dentro del POS.

Eliminar reglas CSS obsoletas o contradictorias únicamente
cuando se haya comprobado que pueden retirarse.

Evitar resolver problemas de distribución agregando
indiscriminadamente !important o z-index elevados.

---

# 18. Validación visual obligatoria

Utilizar las herramientas de navegador y pruebas visuales
disponibles en el proyecto.

Generar capturas antes y después de la refactorización
cuando el entorno lo permita.

Validar los siguientes escenarios:

1. Carrito vacío.
2. Carrito con un producto.
3. Carrito con cinco productos.
4. Carrito con veinte productos.
5. Cuatro cuentas abiertas.
6. Diez cuentas abiertas.
7. Veinte cuentas abiertas.
8. Productos con nombres extensos.
9. Productos sin fotografías.
10. Productos con fotografías.
11. Productos con una presentación.
12. Productos con tres presentaciones.
13. Productos con cinco o más presentaciones.
14. Precios superiores a $10,000.
15. Productos con precios pendientes.
16. Descuentos activos.
17. Promociones activas.
18. Venta a crédito.
19. Venta a consignación.
20. Error de sincronización.
21. Modo accesible.
22. Teclado virtual abierto.
23. Cambio de orientación.
24. Cambio rápido entre cuentas.
25. Zoom del navegador y texto ampliado.

Comprobar visualmente que:

- Ningún importe se divide entre líneas.
- Ningún botón se superpone a información.
- Ningún control queda fuera del viewport.
- El total siempre es legible.
- El botón de cobro no cubre las partidas.
- Las cuentas son fácilmente identificables.
- Las cantidades se muestran correctamente.
- Los menús contextuales permanecen accesibles.
- El catálogo y carrito pueden desplazarse independientemente.

Ejecutar las pruebas existentes relacionadas con el POS.

No declarar validado un dispositivo físico si únicamente
se utilizó emulación de navegador.

---

# 19. Metas de aprovechamiento del espacio

Tomar como objetivos de diseño para la vista de escritorio
de referencia, utilizando densidad normal o compacta:

- Cabecera y cuentas por debajo del 18% de la altura.
- Al menos 8 productos completos visibles
  cuando su contenido sea de tamaño habitual.
- Entre 5 y 8 partidas habituales visibles en el carrito
  cuando la resolución disponible lo permita.
- Buscador permanentemente accesible.
- Total y botón de cobro visibles simultáneamente.
- Cambio de cuenta mediante un toque.
- Agregado de producto mediante una interacción.
- Acceso a opciones avanzadas mediante uno o dos toques.

No alcanzar estas metas sacrificando accesibilidad,
legibilidad o información comercial crítica.

Medir los resultados reales y documentarlos.

---

# 20. Criterios de aceptación

La tarea se considera completa cuando:

- [ ] Se redujo la altura de la cabecera.
- [ ] Se compactaron las cuentas abiertas.
- [ ] Se eliminó información visual redundante.
- [ ] Se aprovechó el espacio superior desperdiciado.
- [ ] Los importes monetarios aparecen completos.
- [ ] Las presentaciones son fácilmente seleccionables.
- [ ] El catálogo muestra más productos simultáneamente.
- [ ] El carrito permite visualizar varias partidas.
- [ ] Las partidas cuentan con controles compactos.
- [ ] El total nunca queda cubierto por el botón de cobro.
- [ ] Los descuentos son accesibles bajo demanda.
- [ ] Las promociones son accesibles bajo demanda.
- [ ] Las advertencias importantes permanecen visibles.
- [ ] El buscador permanece accesible.
- [ ] El carrito y catálogo tienen scroll independiente.
- [ ] Se conserva la funcionalidad de cuentas simultáneas.
- [ ] Se conserva el funcionamiento del escáner.
- [ ] Se conserva el modo de accesibilidad.
- [ ] La interfaz funciona en escritorio.
- [ ] La interfaz funciona en tablet.
- [ ] La interfaz funciona en móvil.
- [ ] No existen regresiones funcionales detectadas.
- [ ] No se modificaron reglas de negocio.

---

# 21. Entregables

Al finalizar, proporcionar:

1. Diagnóstico visual inicial.
2. Problemas de distribución identificados.
3. Decisiones de diseño implementadas.
4. Archivos modificados.
5. Componentes reorganizados.
6. Capturas comparativas antes y después.
7. Resultados por resolución.
8. Cantidad de productos visibles antes y después.
9. Cantidad de partidas visibles antes y después.
10. Pruebas realizadas.
11. Limitaciones pendientes.

Procede directamente con la implementación.

No te limites a generar una propuesta de diseño.

No solicites confirmación entre cada cambio visual.

Mantén funcional el POS durante toda la refactorización.

El resultado debe estar preparado para una operación comercial
intensiva, con múltiples clientes simultáneos y vendedores
que necesitan trabajar rápidamente durante jornadas completas.