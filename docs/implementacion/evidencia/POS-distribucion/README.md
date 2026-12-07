# POS — comparativas de distribución

2026-12-06. Chrome con viewport emulado y APIs simuladas; no corresponde a hardware iPad/Safari. Catálogo de 24 artículos ficticios sin fotografía y operación configurada. Las capturas no incluyen información de clientes ni ventas reales.

| Vista | Antes del primer producto | Altura de catálogo | Tarjetas completas | Filas completas | Capturas |
| --- | --- | --- | --- | --- | --- |
| iPad vertical (820×1180) | 45.5% → 16.4% | 55.2% → 79.2% | 3 → 9 | 1 → 3 | [Antes](antes-ipad-vertical.png) · [Después](despues-ipad-vertical.png) |
| iPad horizontal (1180×820) | 45.9% → 23.7% | 55.2% → 77.1% | 3 → 6 | 1 → 2 | [Antes](antes-ipad-horizontal.png) · [Después](despues-ipad-horizontal.png) |
| Computadora (1440×1000) | 37.7% → 19.4% | 63.3% → 81.2% | 4 → 12 | 1 → 3 | [Antes](antes-escritorio.png) · [Después](despues-escritorio.png) |
| Teléfono (390×844) | 65.3% → 23% | 35.6% → 68.1% | 0 → 2 | 0 → 2 | [Antes](antes-movil.png) · [Después](despues-movil.png) |
| Accesible vertical (820×1180) | 57.5% → 22.1% | 43.2% → 71.9% | 0 → 4 | 0 → 2 | [Antes](antes-accesible.png) · [Después](despues-accesible.png) |

Las tarjetas completas están enteramente dentro de la región desplazable. El porcentaje superior y la altura de catálogo se miden sobre el shell visible; padding y barra inferior explican que no sumen exactamente 100%. Las metas de 25%/70% se aplican a tablet normal configurada, sin ocultar errores ni advertencias obligatorias. En móvil normal la región alcanza 68.1%; se preservan controles legibles en lugar de imponer el 70%.

Otras densidades: [Compacta](despues-compacta.png), [Lista](despues-lista.png). Las cuatro densidades se verifican conservando carrito y preferencias.

[Funcionalidad, componentes, diagramas y criterios](../../M01-pos/tareas/POS-23-distribucion-catalogo.md) · [Evidencia de pruebas](../M01-M04-distribucion-pos.json).
