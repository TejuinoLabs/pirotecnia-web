# Presentación única · evidencia 2026-12-07

Implementado y **EN_VALIDACION**. [Funcionalidad, arquitectura, diagramas, estrategia reversible y criterios](../../M02-catalogo/tareas/CAT-40-presentacion-unica.md). [Auditoría local resumida sin datos identificativos](auditoria-resumen.json).

Las capturas usan fragmentos Blade reales, Alpine y CSS compilado con API simulada y productos ficticios. Las escrituras y relaciones reales se comprueban por PHPUnit en SQLite aislado. No se alteraron registros de negocio locales.

| Escenario | Escritorio | Teléfono |
| --- | --- | --- |
| Sin presentaciones / preparación explícita | [Preparar Unidad (c/u)](preparacion-unidad-1280x800.png) | [Estado vacío con acción](sin-presentaciones-390x844.png) |
| Una presentación | [Tabla sencilla](precios-unica-1280x800.png) | [Tabla de dos columnas](precios-unica-390x844.png) |
| Varias presentaciones | [Matriz existente](precios-multiples-1280x800.png) | [Selector de presentación](precios-multiples-390x844.png) |

Chrome emulado: 14 aserciones del flujo sin presentación, 13 con una y 12 con varias, en 1280×800 y 390×844; incluye texto al 200%, contención de página, precio cero/pendiente, captura al navegar y cambio de vista sin eliminar referencias. Captura adicional del vacío inicial: 9 aserciones. Regresiones de wizard: 16; edición/fotografía: 20. No certifica dispositivos físicos, Safari ni lector de pantalla.

Preflight local: 219 principales, 120 sin presentaciones, 14 con una y 85 con varias; 203 equivalencias sin verificar y precios base heredados, ningún nombre duplicado dentro del mismo producto ni vínculo físico faltante. Las cifras no implican que todos los 120 productos deban convertirse en unidades. Existen 22 referencias de venta por presentación, 200 filas de precio y tres vínculos heredados de compra con producto; se conservan. El informe íntegro se prepara fuera del repositorio en `/private/tmp/psr-presentation-audit.json`, restringido al usuario.

La regularización masiva no se ejecutó. La estrategia prevé respaldo y revisión por registro, asociación explícita sin precios ni existencias ficticias y reversión aditiva mediante desactivación, preservando toda referencia utilizada.

Validación final: **500 pruebas PHP / 5,172 aserciones**, alcance de autoría **19 / 154**, **64 Node**, Pint y build aprobados. [Resultado estructurado](resultados.json).
