# Importar una lista de costos y tarifas Excel

Desde **Catálogo → Presentaciones y precios → Importar lista de precios Excel**, se puede cargar el formato de Lista de Precios y Existencias, revisar sus coincidencias y confirmar la actualización. No es necesario convertirlo a CSV.

## Columnas

| Columna | Contenido del Excel | Destino |
| --- | --- | --- |
| A | Nombre del artículo | Vinculación con una presentación existente o nombre de un artículo nuevo |
| C | PRECIO POR PIEZA / precio nosotros | Costo de compra de la referencia física |
| E | Precio Mayorista | Tarifa del tipo elegido para Mayoreo |
| F | Precio Mayoreo Crédito | Tarifa del tipo elegido para Mayoreo crédito |
| G | Precio Medio Mayoreo | Tarifa del tipo elegido para Medio mayoreo |
| H | Precio público | Tarifa del tipo elegido para Público |

El costo se guarda en `products.purchase_cost` y se sincroniza con `product_presentations.cost` mediante el servicio existente. Las cuatro tarifas se guardan en `price_list_items` por presentación y tipo de cliente. El importador no crea tipos de cliente y no interpreta el crédito como modalidad de pago. Puede crear artículos nuevos únicamente cuando el administrador los prepara y revisa como altas. La columna de existencias, duración y totales del Excel no modifica inventario ni atributos.

## Flujo

1. Cargar un `.xlsx` de hasta 2 MB con los encabezados en la primera fila de la primera hoja. Se admiten hasta 500 artículos y 2,000 filas físicas, incluyendo encabezados y espacios.
2. Asignar cuatro tipos de cliente existentes, distintos entre sí. Revisar las sugerencias únicas por nombre y elegir manualmente las presentaciones ambiguas. Se puede omitir una fila desmarcándola. Usar el campo único **Buscar y vincular presentación**: escribe un nombre, presentación o SKU y elige un resultado en la misma lista. Para nombres que contienen “CAKE”, se prepara la palabra siguiente, por ejemplo “PACHANGA”; aparecen tanto Pachanga como Pachanga Plus para elegir explícitamente. No se aplican precios de una pieza a todas las presentaciones del producto.
3. Para artículos ausentes, marcar **Crear como artículo nuevo** o usar **Preparar como nuevos los artículos sin coincidencia**. Este último conserva sin alterar las coincidencias ambiguas y las filas omitidas. Elegir el tipo de artículo y la unidad predeterminados, con cambios opcionales por fila. Las altas se crean inactivas por defecto; **Crear activos para operaciones** permite una activación explícita. Todas mantienen revisión documental y una referencia generada; no se publican automáticamente. Los nombres ya existentes, incluso inactivos, necesitan vinculación o un nombre nuevo explícito. Las presentaciones inactivas también pueden recibir costos y tarifas: se identifican como tales y conservan su estado.
4. Revisar los costos y tarifas anteriores y nuevos, así como las altas, su tipo, unidad y estado. Las filas vacías o de continuación no heredan un producto; los encabezados de sección sin importes se omiten. Corregir en el archivo los errores informados y volver a cargarlo.
5. Confirmar la importación. Todas las filas seleccionadas y las altas se guardan en una sola transacción, incluso cuando se requieren varios lotes internos de la matriz. Los importes de ventas anteriores y las existencias permanecen intactos.

Los importes deben ser positivos, sin símbolos de moneda y con hasta dos decimales. Una tarifa vacía conserva la existente. Un cero exige revisión y bloquea esa fila. Para las tarifas se admiten valores y fórmulas de la forma `=C2*1.7`, usando el costo de la misma fila; se calculan con enteros y redondeo a centavos. Otras fórmulas se convierten a valores antes de importar. No se ejecuta el motor de fórmulas de Excel ni se utilizan resultados almacenados potencialmente desactualizados.

## Permisos, concurrencia y recuperación

Se requieren `products.manage` y `prices.view`. El administrador debe confirmar la vista previa antes de escribir. Los archivos revisados y los planes se cifran y están vinculados al administrador. Las vinculaciones no vencen al cumplirse una hora; la confirmación financiera sí requiere un plan generado durante la última hora. **Actualizar revisión** obtiene los valores actuales sin volver a subir el Excel. El servidor verifica otra vez permisos, tipos de cliente, presentación, unidad, estado de activación, costos y tarifas. Cualquier conflicto revierte todos los cambios.

Si se pierde la respuesta después de confirmar, **Recuperar mismo guardado** reutiliza el plan y UUID originales, para evitar duplicados. Una operación ya confirmada puede recuperar su resultado aunque haya pasado una hora. Una operación todavía no aplicada requiere una revisión vigente. No cerrar la página hasta recuperar el resultado. Si la revisión venció antes de aplicarse o se cambió de cuenta, se debe repetir la revisión.

Se registran las actualizaciones de costos, tarifas y el resumen de la importación. No se guarda el archivo subido ni se crean archivos de trabajo permanentes. Requiere la migración `2027_01_08_000001_create_price_workbook_drafts_table.php`; no agrega dependencias y usa PhpSpreadsheet ya instalado. No se publica automáticamente el producto ni se habilitan tarifas privadas a visitantes.

## Verificación

`PriceWorkbookImportTest` cubre lectura, redondeo, rechazo de fórmulas no admitidas, coincidencias ambiguas, costos y tarifas, altas revisadas, permisos, revisión cifrada, vencimiento, idempotencia y reversión completa de artículos nuevos y archivos de más de 200 tarifas. `price-workbook.test.mjs` cubre selección, búsqueda, paginación y recuperación de guardados inciertos. El archivo suministrado se utiliza únicamente para una lectura de compatibilidad, sin incorporarlo al repositorio ni aplicar sus importes a la base de negocio.

## Búsqueda y coincidencias

La vinculación automática usa primero una coincidencia única del nombre completo. Cuando no existe, busca la palabra después de “CAKE” (o todas las palabras del nombre para otros artículos) y vincula únicamente si encuentra una presentación. Si hay varias coincidencias, el administrador elige. Los artículos sin vincular aparecen antes de los vinculados, manteniendo el orden de fila dentro de cada grupo. Los resultados se actualizan al escribir y toleran mayúsculas, acentos y puntuación.

Se puede navegar con flechas, seleccionar con Enter y cerrar con Escape. Modificar el texto retira el identificador previamente elegido hasta seleccionar otra coincidencia. Si no hay resultados, **Agregar como artículo nuevo** prepara el alta para revisión, sin escribir todavía en el catálogo. La preparación masiva de altas omite las filas que tienen coincidencias de búsqueda, para evitar altas accidentales.

## Guardar y retomar el avance

**Guardar avance** conserva en el servidor las vinculaciones, omisiones, búsquedas, opciones de altas, cuatro tipos de cliente y página actual. También hay guardado automático después de 1.5 segundos sin cambios. Este guardado no modifica costos, tarifas, productos ni inventario. Los errores se muestran junto al botón y una respuesta incierta se recupera antes de guardar nuevas modificaciones.

Al volver a subir el archivo con la misma cuenta se restaura el avance. La clave considera las filas y nombres del Excel; corregir únicamente costos o precios conserva las vinculaciones, pero los valores se leen del archivo recién cargado. Cambiar nombres, orden o agregar filas produce otro borrador. Los enlaces guardados se validan contra la identidad vigente de las presentaciones; una referencia modificada o desaparecida vuelve a pendiente con explicación. Las altas ya importadas quedan vinculadas a su presentación, incluso si su nombre revisado difiere del Excel.

La tabla `price_workbook_drafts` tiene unicidad por cuenta y huella del archivo. No almacena el Excel ni precios de origen. Una revisión optimista evita sobrescribir avances más recientes de otra pestaña; **Recuperar avance guardado** vuelve a cargar ese estado. Si cambia el avance después de revisar precios, se exige otra revisión antes de confirmar. El guardado financiero y sus controles de concurrencia siguen siendo atómicos.

`POST /inventory/operations/products/price-matrix/workbook-progress` (y su equivalente API) recibe token de origen, revisión y estado parcial; devuelve revisión y fecha de guardado. La vista previa devuelve el borrador vigente. La autorización se revalida al cargar, guardar, revisar y confirmar. La migración se aplicó únicamente en MySQL local; producción requiere incluirla en el despliegue.

## Conflictos de vinculación visibles

Si varias filas seleccionadas eligen la misma presentación, el resumen superior identifica cada producto, su fila del Excel y la presentación/SKU repetida. **Corregir** abre su página y enfoca el buscador. Las filas con conflicto pasan antes de los pendientes y vinculados, y muestran su mensaje junto al artículo. Se pueden cambiar las presentaciones u omitir una fila; las altas nuevas y filas omitidas no cuentan como duplicados.

La revisión bloquea duplicados antes de enviar la solicitud y el servidor conserva su validación independiente. Los errores de campos devueltos por el servidor se relacionan con los números originales de fila, incluso si la vista está ordenada o hay filas omitidas. La navegación entre páginas conserva esos mensajes; editar la selección descarta los errores de una revisión anterior.
