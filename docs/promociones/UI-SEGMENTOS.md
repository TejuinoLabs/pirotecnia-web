# Mejora de segmentos y grupos

Se conserva el tema oscuro y los componentes del panel. Se separaron la creación de segmentos dinámicos y la organización manual de clientes en dos tarjetas con título, explicación y acción propia. La búsqueda de clientes queda junto a su botón; la selección exige elegir explícitamente un cliente.

El constructor usa una cuadrícula adaptable y controles que respetan el ancho disponible. Los botones para agregar o quitar ya no se estiran ni se enciman. Las condiciones anidadas mantienen su jerarquía, espaciado y foco de teclado después de agregar o retirar un elemento. El período solo aparece para los campos que lo admiten. Los valores tienen controles de número, fecha, rango o tipo de cuenta; «Invitado» y «Registrado» se muestran en español sin cambiar los valores del esquema existente.

Se impide guardar segmentos con grupos vacíos y se conserva la captura tras una validación sin mezclarla con el formulario de otra promoción. No se cambiaron reglas comerciales, autorizaciones ni tablas.

## Verificación

- `DynamicPromotionsTest` y `PanelNavigationTest`: **22 pruebas y 301 aserciones**, correctas.
- `promotion-builder-ui.test.mjs`: Chrome con datos sintéticos, escritorio 1440×1000, iPad 768×1024 y móvil 390×844; **18 capturas**. Comprueba ausencia de superposiciones/desbordamiento, acciones compactas, tipos de valor, reglas anidadas, serialización, bloqueo de segmentos vacíos, baja visión y texto al 150%. No cambian ventas, solicitudes ni inventario.
- Vite, Blade y `git diff --check` correctos. Permanece la advertencia previa del chunk principal grande. Safari físico no se verificó en esta ejecución.

[Segmentos en escritorio](ui-evidencia/escritorio-segmentos.png) · [Grupos](ui-evidencia/escritorio-grupos.png) · [Constructor móvil](ui-evidencia/movil-constructor.png) · [Texto grande en iPad](ui-evidencia/ipad-texto-grande.png) · [Resultados](ui-evidencia/resultados.json).

Archivos: `resources/css/promotions.css`, `resources/js/promotion-builder.js`, `resources/views/panel/promotions/index.blade.php`, `vite.config.js` y las pruebas indicadas. La nueva hoja de estilos se carga únicamente en el módulo de promociones.
