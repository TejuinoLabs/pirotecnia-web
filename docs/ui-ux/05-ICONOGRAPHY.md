# Catálogo semántico de iconografía

La aplicación utiliza Material Symbols (`material-symbols-outlined`) y componentes Blade existentes. Este catálogo documenta las equivalencias para nuevas correcciones sin introducir dependencias ni reemplazos globales no verificados.

| Acción | Símbolo Material |
|---|---|
| Crear | add |
| Editar | edit |
| Eliminar | delete |
| Ver | visibility |
| Regresar | arrow_back |
| Cerrar | close |
| Guardar | save |
| Confirmar | check |
| Buscar | search |
| Filtrar | filter_list |
| Configuración | settings |
| Descargar | download |
| Compartir | share |
| Imprimir | print |
| Historial | history |
| Duplicar | content_copy |
| Escanear | qr_code_scanner |
| Inventario | inventory_2 |
| Almacén | warehouse |
| Productos | package_2 |
| Clientes | groups |
| POS | shopping_cart |
| Ventas | receipt_long |
| Eventos | calendar_month |
| Reportes | bar_chart |
| Pagos | account_balance_wallet |
| Importar / exportar | file_upload / file_download |
| Advertencia / información | warning / info |
| Más acciones | more_vert |

En botones con texto, el icono debe ser decorativo (`aria-hidden=true`). En acciones con solo icono, el botón debe tener nombre accesible específico y objetivo táctil suficiente; el tooltip es complementario. Corrección implementada en el cierre de `components/modal.blade.php`: etiqueta «Cerrar diálogo», icono `close` decorativo y objetivo de 48px. No se afirma haber revisado visualmente cada icono existente.

## Registro por uso (segunda pasada)

Se registraron 276 spans Material Symbols en 41 archivos Blade mediante extracción estática, incluidos símbolos multilínea y expresiones dinámicas. El registro completo con archivo, línea y clasificación está en [evidence/icon-usage.tsv](evidence/icon-usage.tsv). No incluye iconos SVG inline, emojis, iconos generados por JS ni Flutter; no equivale a validación visual exhaustiva.

| Categoría | Usos observados | Revisión |
|---|---|---|
| CRUD | add, add_circle, edit, delete, visibility, save | Acciones con significado habitual; revisar instancia/contexto y etiquetas antes de reemplazar. |
| Navegación | arrow_back, arrow_forward, arrow_outward, chevron_right | Distinguir regreso, avance y vínculo; auditoría de shell separada. |
| Inventario y catálogo | inventory, inventory_2, construction, table_view | Mantener contexto visible de producto, herramienta y tabla; no cambiar permisos. |
| Personas y dinero | groups, badge, payments | Mantener etiquetas específicas, especialmente cobros y pagos. |
| Estado | warning, info, restart_alt | Advertencias y recuperación deben incluir texto. |
| Decoración comercial | celebration, bolt, schedule | No presentar como controles sin acción. |
| Dinámicos | expresiones Blade y contenido vacío/incrustado | Requieren contrastar estado resuelto y nombre accesible en ejecución. |

`package-card` contiene contenido comercial fijo y un botón Seleccionar sin handler; no se encontraron pruebas de uso en esta revisión. No se eliminó ni se conectó a una operación inventada: verificar consumidores antes de cambiarlo.
