# ADR 0005: Un panel interno y filtros dentro de los módulos

- Estado: aceptado por el usuario; implementado localmente.
- Fecha: 2026-12-18.
- Complementa: ADR 0003 y ADR 0004.

## Contexto

La navegación por espacios y contextos técnicos repetía funciones para usuarios multirrol y obligaba a elegir un almacén o evento antes de entrar al módulo. El usuario solicitó simplificarla.

## Decisión

Mostrar un panel interno con la unión de funciones autorizadas. Mantener cuenta personal de cliente y cuentas empresariales solo con relación válida. Seleccionar recursos en los módulos. Reutilizar `global`, los contextos de persistencia y la autorización existente; añadir `workspaces` al contrato sin eliminar campos anteriores.

## Consecuencias

Se simplifica el menú sin globalizar concesiones por recurso. Las APIs mantienen la validación por ámbito. Los clientes antiguos siguen recibiendo sus contextos; los nuevos distinguen experiencias y filtros. El almacenamiento pendiente no se reasigna automáticamente. Flutter debe desmontar la pantalla previa antes de cambiar de contexto para evitar escrituras con otra partición. La fase 5 permanece pendiente.

Detalle y aceptación: [panel interno unificado](../accesos/panel-interno-unificado.md).
