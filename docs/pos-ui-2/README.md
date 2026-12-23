# Segunda iteración del POS

Implementación local del [documento completo](REQUERIMIENTOS.md). Se conserva la distribución del POS, las fotografías y los procesos comerciales existentes. Sin commits, publicación, migraciones ni cambios en producción.

## Diagnóstico y solución

| Hallazgo | Cambio |
| --- | --- |
| Una sola presentación visible y botones adicionales ambiguos | Hasta cuatro opciones directas, en orden comercial; menú «Ver N presentaciones más» con todas las opciones, nombre del artículo, precio, cantidad y selección |
| Cantidad tomada de la primera partida de la opción seleccionada | Índice derivado del carrito real por cuenta, producto, presentación y tarifa; sumas informativas sin fusionar partidas |
| Producto sin destacar si tenía otra presentación agregada | Borde y marca ✓ cuando cualquier presentación está en el carrito |
| Indicación de guardado basada en una bandera general | Estado por cuenta que contrasta la instantánea vigente con la confirmada y considera solicitudes, operaciones, conflictos y errores |
| Conexión confundida con confirmación | «En línea» y «Sin conexión» separados del estado de guardado |
| Símbolo infinito poco claro | Botón accesible con contexto «Sin seguimiento de inventario», disponible también al tocarlo |
| Foco perdido al elegir una presentación adicional | Regreso a la opción visible seleccionada o al disparador del menú |

Las opciones de una, dos y tres presentaciones permanecen visibles. Las tarjetas usan dos o tres columnas según su ancho real; los importes largos pueden pasar la distribución a una columna. Los precios mantienen una sola línea completa. El menú adicional solo se crea cuando existen más de cuatro presentaciones. La selección adicional permanece identificada sin reordenar opciones.

## Cantidades y compatibilidad

`buildPresentationIndex` recorre las partidas una vez y conserva sus referencias originales. Las lecturas de cantidad consultan mapas; no ejecutan búsquedas completas del carrito por cada tarjeta. El observador visual existente actualiza el índice y la confirmación cuando cambia el formulario, y se vuelve a derivar al cambiar de cuenta. Los controles de cantidad vuelven a leer la fuente antes de delegar una modificación, para tolerar pulsaciones consecutivas.

Los identificadores reales separan las presentaciones. Las diferentes tarifas de una presentación con identificador explícito se suman informativamente. Los precios manuales y notas permanecen en cada partida. Si la cantidad representa varias partidas, se abre un selector y después el editor de cantidad existente. Las referencias antiguas sin identificador de presentación solo se usan como equivalencia cuando el catálogo no presenta una ambigüedad conocida; no se adivina una equivalencia mediante nombres ni precios.

La prueba conectada registra 5 piezas a $3, 2 paquetes a $25 y 1 paquete a $200: cantidades **5/2/1** y total **$265**. La equivalencia física de 125 piezas se comprueba aritméticamente en la prueba unitaria; esta iteración no cambia ni vuelve a implementar los movimientos físicos de inventario. Cien piezas individuales siguen siendo cien piezas individuales.

No se amplía la capacidad del backend para aceptar partidas duplicadas que sus validaciones actuales rechacen. La agregación visual de partidas con distintas condiciones no cambia esas reglas.

## Confirmación y recuperación

La proyección lee los marcos existentes de las cuentas y el serializador de borradores existente. «Guardado» exige que la conservación esté habilitada, exista una cuenta creada, la instantánea coincida con la confirmada y no haya solicitudes u operaciones pendientes, conflictos o errores.

Se distinguen «Guardando…», «Cambios pendientes», «Sin conexión», «Error al guardar», «Revisar cambios» y «Confirmación pendiente». Las cuentas inactivas sin un marco local comprobable muestran un estado neutral; no se inventa una confirmación. Los problemas se identifican en su pestaña mediante icono y nombre accesible.

Un temporizador visual de 500 ms permite actualizar la duración de una solicitud y observar las confirmaciones de otras cuentas. A los 5 segundos aparece «El guardado está tardando» y a los 15, «Esperando confirmación». Este temporizador no hace solicitudes HTTP, no reintenta operaciones, no cancela peticiones y no modifica la cola ni sus plazos. Los umbrales tienen una resolución visual aproximada de medio segundo.

`posProtectionSnapshot` es una lectura del respaldo cuya escritura ya terminó y de la última confirmación conocida por UUID. Distingue una copia anterior de una copia que coincide con el formulario actual. El panel conserva las acciones existentes de recuperación y reintento. Una fecha inexistente se indica como no disponible; la referencia global de soporte se identifica como «Última referencia del dispositivo».

## Verificación

Todas las pruebas conectadas usan Chrome headless, sesiones reales de Laravel y una base SQLite sintética en `/private/tmp`. El arnés no modifica la base local habitual ni servicios de producción.

| Comprobación | Resultado y evidencia |
| --- | --- |
| JavaScript unitario y regresión | 288 pruebas aprobadas; [salida](evidencia/pruebas-js.txt) |
| Laravel: cuentas, continuidad, permisos, borradores, precios, captura, recibos, cobro y consignaciones | 125 pruebas y 1,255 aserciones aprobadas; [salida](evidencia/pruebas-php.txt) |
| Compilación | `npm run build` aprobado; continúa el aviso de Vite sobre el tamaño del bundle principal |
| Formato y diferencias | Prettier en JavaScript nuevo/modificado, Pint en el seed sintético y `git diff --check` |
| Cantidades, total y aislamiento | Prueba conectada 5/2/1, $265, cambio de cuenta y restauración; [resultado](evidencia/funcional.json) |
| Solicitud lenta | Respuesta real retenida 17 segundos por el arnés: estados de inicio, 5 y 15 segundos y confirmación final, sin errores JavaScript |
| Estados de error | Pruebas unitarias de desconexión, error, conflicto, resultado desconocido, campos pendientes y ausencia de confirmación; regresión existente del transporte y cola |
| Regresión de interacción | Carritos 0/1/5/20, promociones con motor real, descuentos, cuatro modalidades, edición de cantidad, cambio de cuenta, precios pendientes, diálogos y controles conservados; [resultado](evidencia/estados/estados.json) |
| Adaptación y accesibilidad | 14 resoluciones, catálogo/carrito, sin desbordamiento horizontal ni importes partidos; modo accesible, texto aumentado, orientación y viewport de teclado simulado |
| Fotografías | Conservadas a 120 px en modo normal, `object-fit: contain`, sin hueco para fotografía inexistente; [resultado](evidencia/fotos/fotos.json) |
| Casos extremos | 1/2/3/5 presentaciones, importes de cinco/seis dígitos, nombres extensos, menú completo, foco y contexto de inventario; [resultado](evidencia/extremos/edges.json) |

Las resoluciones son 1920×1080, 1440×900, 1366×768, 1024×768, 1080×810, 1180×820, 1194×834, 1366×1024, 768×1024, 810×1080, 834×1194, 360×800, 390×844 y 430×932. En escritorio se conservan catálogo y carrito contiguos; en móvil y orientación vertical se mantiene la navegación existente entre ambos paneles.

## Rendimiento medido

El [microbenchmark reproducible](../../tests/Browser/pos-ui2-benchmark.mjs) compara exclusivamente el cálculo anterior con `.find` y las consultas del índice para tres presentaciones, veinte cuentas y cincuenta partidas por cuenta. Usa mediana de siete ejecuciones después de dos calentamientos, con el mismo resultado numérico:

| Productos | Búsqueda anterior | Índice derivado |
| --- | ---: | ---: |
| 100 | 3.26 ms | 0.74 ms |
| 500 | 2.66 ms | 0.79 ms |
| 1,000 | 5.11 ms | 1.36 ms |

[Datos del cálculo](evidencia/calculo-cantidades.json). Esto **no demuestra una reducción equivalente del tiempo total del POS**.

La prueba adicional fuerza tarjetas simultáneas en el DOM real, cincuenta partidas y al menos veinte cuentas cargadas (24 en la ejecución registrada). Deshabilita la persistencia únicamente dentro de su página sintética. Midió aproximadamente **1.06 s / 4.92 s / 12.33 s** para **100 / 500 / 1,000** tarjetas, con incrementos aproximados del heap de **60 / 329 / 487 MB**, sujetos a GC y carga del equipo. [Datos de estrés](evidencia/render-estres.json).

Estos tiempos son un límite observado al forzar un DOM grande, no una medición comparativa de antes/después ni del catálogo paginado habitual. No se añadió virtualización ni se cambió la paginación en esta iteración. No se recomienda interpretar el índice de cantidades como solución al coste de renderizar mil tarjetas simultáneas.

## Comparación visual

- [Antes, 1024×768](evidencia/antes/1024x768-catalog.png): captura existente de la primera iteración, reutilizada y rotulada como referencia histórica. No es una comparación controlada de rendimiento.
- [Después, 1024×768](evidencia/despues/1024x768-catalog.png).
- [Después, 390×844](evidencia/despues/390x844-catalog.png).
- [Menú y presentación adicional](evidencia/estados/presentacion-adicional.png).
- [Modo accesible](evidencia/estados/accesible.png).
- [Fotografía conservada](evidencia/fotos/1024-fotos.png).

La carpeta `evidencia/despues` contiene ambas vistas en las catorce resoluciones. Las capturas contienen únicamente datos sintéticos.

## Archivos de esta iteración

- `resources/js/pos-catalog-ui.js`: proyecciones de cantidades y confirmación, controles delegados y etiquetas.
- `resources/js/pos-mobile-ui.js`: integración del índice y el estado visual, pluralización, presentación adicional y foco.
- `resources/js/pos-continuity.js`: exportación de una lectura sin efectos sobre respaldos ya completados.
- `resources/views/panel/cashier/index.blade.php`: tarjetas, conexión, cantidades, menú de presentaciones, selección de partida e información de inventario.
- `resources/views/panel/cashier/partials/accounts.blade.php`: señales accesibles por cuenta y textos.
- `resources/views/panel/cashier/partials/continuity.blade.php`: estado real, contexto y recuperación existente.
- `resources/css/cashier-pos.css`: distribución de presentaciones, precios completos, marcas e iconos táctiles.
- Pruebas: `pos-catalog-ui.test.mjs`, `pos-ui-presentation.test.mjs`, `pos-ui-states.test.mjs`, `pos-ui2-{connected,layout,edges,performance-connected}.test.mjs`, `pos-ui2-benchmark.mjs`, `seed-pos-ui2.php` y esta documentación.

Los demás cambios anteriores del árbol de trabajo se conservaron. No se modificaron controladores, servicios PHP comerciales, APIs, esquemas, migraciones, paquetes ni Flutter en esta iteración.

## Estándares y límites

Se aplicaron las instrucciones del proyecto y los estándares centrales TejuinoLabs de principios de ingeniería, flujo de trabajo, accesibilidad, Laravel UI/pruebas y checklists de funcionalidad/rendimiento. Se usó el procedimiento `laravel-ui-auditor`, con cambios incrementales sobre Blade y Alpine existentes, sin nuevas dependencias.

No se verificó Safari en iPad físico, VoiceOver, un teclado físico ni la cámara física. Las resoluciones de iPad y el teclado en pantalla se emulan en Chrome. Los fallos de red/conflictos se cubren con pruebas unitarias y de regresión del transporte; la nueva prueba conectada de esta iteración simula específicamente la respuesta lenta, no reproduce todos esos fallos contra un servidor remoto. La prueba física en los dispositivos de operación sigue pendiente.
