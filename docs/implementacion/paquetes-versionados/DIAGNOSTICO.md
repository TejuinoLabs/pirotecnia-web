# Paquetes comerciales versionados: diagnóstico previo

2026-12-31. Trabajo local en Laravel 12.53/PHP 8.5 y Flutter 3.44/Dart 3.12. No autoriza producción ni publicación remota.

## Lo existente

- `PackageBuilder`, listado/detalle y `AdminPackageService` administran paquetes y vínculos heredados. Exigen mercancía o perfiles y guardan precio/configuración vigente; no hay versiones inmutables.
- `package_requirements` admite productos específicos, perfiles, especificaciones y equipo. Exige cantidad y algunos tipos exigen producto. Sus IDs ya son referenciados por eventos: no pueden reemplazarse destruyendo filas.
- `WebsiteCommercialProfile`, `CommercialContent` y el gestor multimedia ya separan la presentación pública y restringen publicación. Se reutilizan; no se creará otro almacenamiento multimedia.
- Los eventos admiten varios paquetes en `event_package`, con precio/cantidad pactados. Hay varios escritores: formulario web, API, repositorio heredado y conversión de solicitud comercial. Deben conservar el contrato antes de consultar plantillas futuras.
- `EventRequirementService` conserva snapshots de requerimientos, pero genera desde las plantillas vigentes cuando no existe copia. No debe atribuir información actual como historia faltante.
- La preparación real, reservas, picking, acuses independientes, custodia, retornos, conciliación, escáner continuo y outbox móvil ya existen. No se sustituyen.
- La cobertura administrativa de la implementación anterior puede satisfacer por cantidad; el nuevo requerimiento genérico necesita validación administrativa independiente. Un producto elegido para un genérico no es por eso una sustitución.
- El ledger carece de costo histórico por movimiento. No es posible prometer rentabilidad real usando precios de venta o costos actuales.

## Diseño e integridad

1. Agregar versiones de configuración y snapshots de contratación, sin backfill de contratos antiguos. Borradores editables y publicaciones inmutables; variantes/complementos pertenecen a la versión, no a copias completas de paquetes.
2. Ampliar los requerimientos existentes con nombre, unidad comercial, presentación y tipo genérico/personalizado. Referencias son información de configuración, nunca reservas. Preservar tipos y vínculos heredados.
3. Capturar la versión elegida, condiciones, selecciones y precio pactado al contratar; guardar requerimientos de esa configuración en el evento. Los eventos antiguos sin evidencia se identifican como tales.
4. Agregar validaciones auditadas por requerimiento, ligadas al conjunto real de asignaciones. Cambiar productos/cantidades invalida la conformidad; dividir preparación o entregar no cambia por sí mismo la selección. No se infieren equivalencias técnicas.
5. Extender las pantallas existentes web y Flutter. Mantener servicios de inventario, equipos, costos, pagos y POS fuera de cambios editoriales.

Los importes nuevos se calculan en centavos. Las unidades físicas mantienen las reglas de inventario. Los campos nuevos se agregan sin reescribir masivamente precios, saldos, asignaciones o documentos.

## Orden de implementación

- Fase 1: persistencia, configuración/versiones y reglas de publicación.
- Fase 2: editor/listado dentro de paquetes, opciones y multimedia existente.
- Fase 3: contratación, snapshots históricos y requerimientos del evento.
- Fase 4: validación independiente y ajuste de preparación web/móvil.
- Fase 5: integración pública/documental, reportes y permisos.
- Fase 6: pruebas aisladas en SQLite/MySQL, Flutter, recorrido conectado y revisión responsive.

## Riesgos controlados

No activar versiones sobre paquetes antiguos mediante una clasificación deducida del nombre. No regenerar requerimientos contratados al editar la plantilla. No asignar automáticamente los productos de referencia. No confundir cobertura comercial con cantidad física. No borrar versiones/requerimientos con historia. Los cambios de contratación posteriores a movimientos siguen los circuitos de autorización existentes y no se ejecutan como correcciones de almacén.
