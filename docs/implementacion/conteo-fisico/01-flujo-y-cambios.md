# Conteo físico contextual

Implementación local del 30 de diciembre de 2026. Se aplican los estándares TejuinoLabs de arquitectura Laravel, datos/concurrencia, seguridad, accesibilidad, pruebas y refactorización incremental, con los skills `laravel-expert`, `laravel-ui-auditor`, `laravel-eloquent-expert` y `laravel-test-expert`.

## Diagnóstico

El listado de existencias mostraba cantidades sin una acción directa. Para contar había que abrir «Más → Actualizar existencia» y utilizar el formulario genérico de movimientos, con producto y ubicación seleccionables otra vez, saldo registrado representado por un input, motivo, cantidad, sueltos y observaciones. Después de guardar se recargaba la página. La justificación era obligatoria en el endpoint y el registro de movimientos.

La operación real ya cuenta con permisos, delimitación de almacén, transacciones, bloqueo de producto/saldos, idempotencia, comparación del saldo esperado, registro de diferencias en Kardex, auditoría y conciliación de ventas previas. Se reutilizan esos mecanismos.

No se recibieron capturas nuevas de este flujo de inventario con la especificación. La comparación utiliza la implementación anterior capturada desde el propio proyecto y datos sintéticos aislados.

## Nuevo flujo

1. Seleccionar la celda **Físico**, que ahora tiene un indicador de edición y es accesible con teclado. Se conserva el acceso existente desde «Más» y Operaciones.
2. El editor muestra producto, presentación, área y ubicación del contexto. Solo solicita producto o ubicación cuando realmente faltan; un saldo agregado de varias ubicaciones nunca se interpreta como un almacén específico.
3. La existencia registrada se muestra como texto de solo lectura. El campo protagonista queda enfocado y seleccionado para capturar el total físico; acepta cero y hasta tres decimales conforme al contrato existente.
4. La diferencia es preliminar. El servidor vuelve a calcularla dentro de la transacción.
5. Las observaciones son **opcionales**, dentro de una sección desplegable. No se generan notas o justificaciones ficticias.
6. Las unidades sueltas aparecen solo para productos configurados con paquetes abiertos y se envían únicamente si el operador elige contarlas. No se convierten automáticamente cajas, paquetes o piezas.
7. «Registrar conteo» confirma la operación del servidor y actualiza el listado conservando filtros. Después se puede **Revisar siguiente producto** de la página actual sin cerrar el editor ni volver a elegir ubicación. Cada nuevo conteo queda vacío y requiere una acción explícita.

La modificación de la obligatoriedad de la justificación fue autorizada expresamente por el usuario durante la implementación: «la justificación no debe de ser obligatoria». Las entradas, salidas, transferencias, correcciones y solicitudes de autorización conservan sus validaciones independientes.

## Estados e interacción

Se distinguen consulta, sin cambios, cambios pendientes, validación, guardado, registrado, error de validación, error de consulta/conexión y conflicto. No se anuncia éxito antes de recibir un resultado del servidor para el producto y ubicación correspondientes.

Enter en la cantidad inicia el registro; Escape cancela una captura que aún no se ha enviado. Una captura modificada requiere confirmar que se descarta. Tab mantiene la navegación nativa y el foco es visible. Un resultado incierto bloquea la edición y el cierre para recuperar exactamente el mismo cuerpo y clave de idempotencia. Un conflicto conserva cantidad y observaciones, bloquea el registro y requiere consultar el saldo actualizado antes de volver a confirmar.

En móvil se utiliza un panel inferior. En escritorio/iPad se mantiene un diálogo compacto. Los campos tienen tamaño de fuente de al menos 16 px, controles de 44 px, límites basados en viewport dinámico, áreas seguras y ajuste a `visualViewport` para el teclado. Los dispositivos físicos y lectores de pantalla siguen siendo una comprobación manual adicional.

Los activos con identificación individual mantienen su flujo de activos; no se convierten a un conteo genérico. Las solicitudes que requieren revisión/otra autorización siguen en sus interfaces existentes. Un conteo directo confirmado no se presenta falsamente como «pendiente de revisión».

## Backend e integridad

Se amplía de forma aditiva `GET inventory/balances/{product}` con contexto público para el operador autorizado: nombre/unidad, presentaciones vinculadas a esa referencia física, ubicación, sueltos, estado inicial y versión. No altera saldos.

`POST inventory/counts` mantiene su endpoint, autorización por operación/almacén, servicio y contrato anterior. Admite `expected_version` opcional. El nuevo editor siempre lo envía. Se compara dentro del bloqueo/transacción existente, antes de escribir unidades sueltas o saldos. La versión considera saldo, unidades, paquetes, movimientos y auditorías de conteo; detecta también cambios que vuelven al mismo saldo. El historial de conteo se considera de manera conservadora por producto: otra revisión del mismo producto puede requerir refrescar el contexto.

Las observaciones ausentes se normalizan a cadena vacía. El servicio permite notas vacías únicamente en movimientos cuyo origen es el conteo físico; no añade texto para eludir validaciones. Usuario, fecha/hora, referencia, ubicación, saldo anterior, conteo y diferencia siguen en auditoría. El saldo cero sin diferencia conserva evidencia sin crear un movimiento ficticio.

La idempotencia se resuelve antes de ejecutar otra vez el conteo: reintentar un resultado incierto con la misma clave devuelve la operación original aunque la versión ya haya cambiado por ese mismo guardado. Una actualización de tabla fallida después de una respuesta exitosa no transforma el guardado confirmado en una operación para reenviar.

No hay tablas, columnas, migraciones ni dependencias nuevas. No se modifican contratos obligatorios de clientes anteriores, registros históricos ni composición operativa. No se desplegó a producción ni se hicieron commits.

## Archivos principales

| Archivo | Responsabilidad |
| --- | --- |
| `resources/js/inventory-workspace.js` | Celda contextual, referencia y cola de productos visibles. |
| `resources/js/inventory-panel.js` | Integración con el endpoint y modal existentes, actualización sin recarga. Mantiene los formularios específicos de otros módulos. |
| `resources/js/physical-count.js` | Editor, diferencia preliminar, foco, estados, recuperación y navegación secuencial. |
| `resources/css/physical-count.css`, `resources/css/app.css` | Estilos acotados al conteo, tamaños táctiles y panel móvil. |
| `app/Services/Inventory/PhysicalCountContext.php` | Proyección de contexto y versión de la referencia física. |
| `app/Http/Controllers/API/OperationalInventoryController.php` | Metadatos aditivos, versión opcional y observaciones opcionales. |
| `app/Services/Inventory/InventoryMovementService.php` | Comprobación de versión y ausencia permitida de notas solo para conteos. |
| `tests/Feature/Inventory/InventoryCountTest.php` | Contexto, cero, notas opcionales, conflicto, sueltos, autorización y Kardex. |
| `tests/Browser/physical-count*.mjs` | Pruebas de cantidades e interacción visual. |
| `tests/Browser/render-physical-count.php`, `build-physical-count-before.mjs`, `fixtures/physical-count-*` | Comparación reproducible con Blade real y datos aislados. |
| `tests/Integration/physical-count-mysql.php` | Dos procesos, conflicto e idempotencia en esquema MySQL desechable. |
