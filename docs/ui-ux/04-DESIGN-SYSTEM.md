# Componentes compartidos y criterios de interacción

## Inventario estático

Componentes Blade encontrados: `modal`, `actions/button`, `card`, `small-box`, `product-card`, `package-card`, `product-field`, `product-switch`, `editable-price-grid`, `request-attention`, `request-collaboration`, `menu`, cabecera/logotipo/favicon públicos, tarjetas de resumen/calendario/gráficas, tarjetas KPI/lista de eventos y familia `panel/*`: page-header, table-toolbar, data-table, pagination, empty-state, status-indicator, form-wizard, action-menu, metric-strip, navigation-directory y componentes de configuración/paquetes.

La presencia en este inventario no acredita verificación visual de todas sus instancias. Se conservaron los componentes y tokens existentes. Stack declarado: Laravel ^12.53, Livewire ^4.2, Alpine ^3.15.6, Tailwind ^4.2.1 y Vite ^7.3.1.

## Corrección aplicada: diálogo compartido de eventos

Usado en fecha pasada, alta rápida de paquete y encargado (`event-form.blade.php`). Antes: `role=dialog` sin nombre, cierre de 40 px sin etiqueta accesible; el cierre desaparecía al proporcionar cabecera personalizada; sin foco inicial, contención o restauración; cuerpo de 75vh más encabezado/pie podía superar el alto disponible.

Después: `aria-labelledby`, `aria-modal`, cierre siempre disponible con etiqueta y objetivo de 48 px, icono decorativo excluido del árbol accesible, contenedor flex limitado a `100dvh - 2rem` y cuerpo desplazable. `modal-accessibility.js` observa el estado `aria-hidden` que ya controla Livewire, contiene Tab/Shift+Tab/foco programático y restaura el foco al cerrar. Escape solicita el cierre existente únicamente del diálogo superior. No modifica acciones de guardado ni validaciones.

## Criterios compartidos

- Reutilizar tokens semánticos `primary`, `secondary`, `on-primary`, `warning`, `error`; no agregar librerías.
- Etiqueta visible y asociación accesible en campos. Preservar validación y captura ante errores.
- Acciones ambiguas con texto. Cierre accesible incluso con cabecera personalizada.
- Controles de 44–48 px según plataforma; tablas desplazables con región nombrada.
- Verificar texto al 200%, teclado, viewport estrecho y recuperación de errores antes de declarar conformidad.

## Límites

No se declara conformidad WCAG de toda la aplicación. Contraste calculado, lector de pantalla real, teclado virtual y todas las instancias de modales requieren ejecución adicional. Ver cobertura y registro general para resultados efectivamente ejecutados.

## Verificación ejecutada

- PHP 8.5.10 de Herd: `vendor/bin/phpunit tests/Feature/UiUx/ModalAccessibilityTest.php`: **1 prueba, 7 aserciones, correcta**. Render real Blade confirma identificador único, nombre accesible, semántica modal y cierre con cabecera personalizada.
- Chrome headless: `node tests/Browser/ui-ux-modal.test.mjs`: **correcta**. Fixture DOM aislada con el controlador de producción: foco inicial, Tab, Shift+Tab, protección del foco externo, Escape y restauración. No representa recorrido autenticado de eventos ni verificación visual de todo el componente.
- `node --check resources/js/modal-accessibility.js`: correcto.
- Primer intento con PHP 8.6 bloqueado por incompatibilidad del runtime con dependencias; resuelto ejecutando la prueba con PHP 8.5 de Herd, sin modificar dependencias.

## Segunda pasada: formularios y estados reutilizables

Se inspeccionaron `PackageForm.php`, su vista real (alta en evento y constructor), `product-field`, `product-switch`, `empty-state`, `status-indicator`, `metric-strip`, `data-table`, `table-toolbar`, `action-menu` y `pagination`, además de los usos de empty-state/paginación en compras, catálogo, inventario, eventos y solicitudes.

Correcciones adicionales:

1. Formulario de paquete: errores de validación sin asociación al control ni anuncio; ahora `aria-invalid`, `aria-describedby` condicional e identificadores/`role=alert` en los seis mensajes. Precio conserva tipo/formato y agrega `inputmode=decimal`. Guardar deshabilita y comunica estado durante `save`. No cambia parser, reglas, permisos ni persistencia. Regresión renderiza el markup real previo a `@script`, con bolsa de errores: **1 test, 9 aserciones correctas**, PHP 8.5 de Herd.
2. Paginación compartida: acciones internas no envolvían al ampliar el texto, y altura táctil dependía de fuente/padding. Ahora permite wrap y mínimo 48px. Chrome renderiza el componente Blade real en runtime SQLite vacío a 320×568 y texto 200%: **sin overflow**, objetivos ≥44px, captura [evidence/after/pagination-320-text-200.png](evidence/after/pagination-320-text-200.png). Links y URLs provienen del mismo paginador.
3. Instalador de accesibilidad modal idempotente por documento para evitar registrar listeners duplicados.

Estados ya existentes: empty-state usa `role=status` y permite slot de acción; product-field envuelve input en label y asocia error Alpine; product-switch conserva checkbox nativo con rol switch; data-table ofrece región nombrada y enfocada. Esto confirma atributos del código, no acredita toda instancia con datos/carga/errores reales.

Pendientes explícitos: foco automático en primer error del formulario Livewire, anuncio de éxito independiente de SweetAlert, pruebas de teclado virtual iOS y todas las variantes vacías/errores de servidor. La conversión monetaria existente en PackageForm se conserva sin cambios.
