# Validación y configuración de etiquetas Code 39

12 de diciembre de 2026. Implementado y verificado localmente. No se desplegó en producción.

## Causas encontradas

La aplicación utiliza `es`, pero no existía el catálogo de traducciones de validación. Laravel devolvía claves como `validation.between.numeric`. La interfaz agrupaba los errores en un mensaje genérico y no los asociaba con sus campos. Algunos límites HTML diferían de los del servidor: el ancho permitía 8 mm en pantalla y requería 10 mm en servidor.

El SVG utilizaba dimensiones físicas correctas, pero el navegador lo escalaba al ancho disponible. Al introducir valores inválidos, conservaba la hoja anterior sin advertir que estaba desactualizada. Esto daba la impresión de que las medidas nuevas se ignoraban. También se podía sobrescribir una plantilla seleccionada mediante la acción habitual de guardar.

## Cambios implementados

- Traducciones españolas para las reglas utilizadas por el módulo y atributos específicos. Los mensajes indican campo, opciones o límites; la interfaz incorpora una alternativa en español para impedir que una clave cruda llegue al usuario.
- Rangos compartidos desde el servidor hacia el formulario y la validación inmediata. No se ampliaron límites. Los valores inválidos se distinguen de combinaciones que no caben en papel, márgenes, barras o identificación.
- Errores debajo del campo, resaltado, `aria-invalid`, descripciones accesibles y resumen con enlaces. Se limpian al corregir. La sección avanzada se abre cuando contiene errores.
- Configuración básica separada de la avanzada, inicialmente cerrada. Restaurar valores de la plantilla es explícito y solo cambia el formulario. Guardar crea una plantilla nueva; actualizar una existente requiere una acción distinta y confirmar la sustitución. Se conservan UUID, propiedad y control de revisión.
- La vista previa usa exclusivamente la respuesta válida del servidor, incluidas las medidas del resumen. Conserva la última vista válida con aviso y contorno distintivo mientras se corrigen errores. Las respuestas obsoletas se cancelan o descartan. Impresión y PDF permanecen bloqueados hasta validar la selección y configuración actuales, con motivo y orientación junto a las acciones.
- Vista ampliada en un diálogo de pantalla completa con cierre por botón o Escape. La escala visual no modifica milímetros, comandos vectoriales ni tamaños de impresión.
- Las presentaciones sin identificador, con código incompatible o duplicado se muestran como no disponibles con una explicación. Nunca se generan, normalizan ni reemplazan identificadores. La validación del servidor se repite para selección inicial, impresión y PDF.
- Se conservan plantillas, modos existentes, identificación de producto/presentación, zonas silenciosas y el aviso de que estas etiquetas internas no sustituyen la identificación obligatoria ni el etiquetado de seguridad. El modo de baja visión mantiene tipografía ampliada, foco visible y controles de al menos 52 px.

## Archivos modificados en este ajuste

| Archivo | Responsabilidad |
| --- | --- |
| `lang/es/validation.php`, `lang/es.json` | Mensajes españoles y resumen de Laravel |
| `app/Services/Products/ProductLabelLayout.php` | Rangos, nombres de campos y combinaciones físicas |
| `app/Services/Products/ProductLabelService.php` | Disponibilidad por identificador y errores de ajuste categorizados |
| `app/Http/Controllers/API/ProductAdminCatalogController.php` | Esquema compartido con la interfaz |
| `resources/views/panel/products/labels.blade.php` | Configuración, mensajes, plantillas y diálogo ampliado |
| `resources/js/product-labels.js` | Validación inmediata, estado de vista previa y salidas |
| `resources/css/product-labels.css` | Errores, foco, baja visión y vista ampliada adaptable |
| `tests/Feature/Products/ProductLabelPrintingTest.php` | Regresiones de reglas, persistencia, selección y salidas |
| `tests/Browser/product-label-configuration.test.mjs` | Escenarios de interfaz y evidencia de PDF |
| `tests/Browser/product-labels.test.mjs` | Regresión existente adaptada a selección no disponible |

El generador Code 39 y el renderizador vectorial no requirieron cambios en este ajuste.

## Verificación

- `php85 vendor/bin/phpunit tests/Feature/Products/ProductLabelPrintingTest.php tests/Feature/Products/ProductAdminCatalogTest.php --no-progress`: **44 pruebas, 1,120 aserciones**.
- `php85 -d memory_limit=768M vendor/bin/phpunit --no-progress`: **681 pruebas, 7,647 aserciones**.
- `npm run build`, `node --check resources/js/product-labels.js`, formateo Pint y `git diff --check`.
- `node tests/Browser/product-label-configuration.test.mjs` y `node tests/Browser/product-labels.test.mjs http://127.0.0.1:8797`: ambos completados correctamente.
- Navegador Chrome con servidor local y SQLite desechable: traducciones, errores individuales y de combinación, limpieza, bloqueo de ambas salidas, última vista válida, restauración, guardado como nueva, actualización explícita conservando UUID, e identificación inválida no seleccionable.
- Escritorio 1440 × 1000, iPad vertical 768 × 1024, iPad horizontal 1024 × 768 y teléfono 390 × 844: sin desbordamiento horizontal, diálogo ampliado y cierre por Escape. Inspección visual de capturas normal, error y pantalla completa. Son tamaños emulados, no dispositivos físicos.
- PDF A4 horizontal **297 × 210 mm**, etiquetas **55 × 20 mm** y SVG con el mismo `viewBox`. Decodificación exacta de `00002`, `00003` y `00004` a **203 y 300 dpi**, preservando los ceros iniciales. Las pruebas existentes verifican comandos compartidos entre SVG/PDF, identificación y geometría.

La evidencia reproducible está en [evidencia](evidencia/): capturas, PDF, SVG y resultados JSON. Los datos son sintéticos. Las dependencias Python de verificación se instalaron en un entorno temporal; no se añadieron dependencias de ejecución a la aplicación.

## Límites pendientes

Se requiere aceptación con impresora, consumible y lector físicos, impresión al 100% y tamaño de papel configurado en su controlador. Safari/iPadOS real no se probó; los tamaños de iPad se verificaron en Chrome. Vite conserva una advertencia preexistente por el tamaño del paquete general `app`, ajeno a este módulo. No se modificaron datos de producción ni se ejecutaron migraciones allí.
