# Paquetes versionados y validación comercial independiente

Fecha: 2026-12-31. Estado: implementado localmente, sin autorización de producción.

## Contexto

Un servicio comercial no equivale necesariamente a un SKU ni su cantidad comercial a una cantidad física. Las plantillas editables y la consulta del nombre/precio actual del paquete podían reinterpretar contratos anteriores. Reservas, preparación, entregas, equipos, devoluciones y outbox ya tienen circuitos propios.

## Decisión

- Reutilizar `packages`, `package_requirements`, `event_package`, `event_requirements` y el ledger existente. Agregar `package_versions` y `event_requirement_validations`.
- Guardar opciones, variantes y referencias como configuración JSON de una versión, con claves UUID estables, validación de forma y pertenencia. Sus requerimientos publicados siguen siendo filas relacionadas. No crear un inventario, editor multimedia o módulo operativo paralelo.
- Borradores con revisión optimista; publicación bajo bloqueo del paquete, con número único. Las versiones publicadas son inmutables. Un perfil comercial publicado también produce una nueva versión; guardar un perfil en borrador no cambia la versión contratatable.
- Fijar condiciones, precio y opciones en el pivot existente al contratar; crear los requerimientos históricos sin reservas. Proteger el pivot frente a actualizaciones y retiros mediante los escritores existentes.
- No convertir referencias en asignaciones. Los genéricos y unidades comerciales diferentes requieren validación explícita vinculada a una huella de productos, presentaciones, almacenes y cantidades. Dividir el picking no invalida la aceptación; cambiar esa selección sí.
- Usar los servicios centrales de inventario y entrega. Distinguir asignación normal, sustitución real y adicional. No introducir equivalencias técnicas ni recomendaciones nuevas.
- Publicar únicamente campos comerciales mediante listas permitidas. Trabajar con centavos y cantidades decimales; no calcular rentabilidad con precios de venta ni costos actuales.

## Historia y compatibilidad

La migración no clasifica por nombres, no genera contratos retroactivos y no reescribe registros. Adoptar un paquete antiguo es una operación manual. Si existen vínculos sin snapshot, publicar exige aceptar una **observación previa al versionado**, identificada como tal, conservando importes y cantidades. No se presenta como documento original. Los vínculos antiguos duplicados requieren regularización previa.

Las cotizaciones nuevas incluyen la selección comercial conocida. La conversión conserva esa versión aceptada; una cotización sin versión fiable no adopta automáticamente requerimientos del catálogo actual. Requiere regularización explícita.

## Consecuencias

Más almacenamiento histórico y nuevas restricciones en editores antiguos. Las modificaciones posteriores de servicios contratados requieren el circuito comercial autorizado; el almacén no puede sobrescribirlos. El editor multimedia sigue siendo el existente. La administración móvil consulta configuración e historial y abre el editor web para la edición completa. La preparación móvil conserva el escáner y el outbox existentes.

El costo histórico real por movimiento no está disponible en este ledger: estimación, costo real y rentabilidad permanecen sin calcular. La cámara física requiere aceptación en un dispositivo de almacén.
