# ADR 0004 — Autorización del evento y aprobación de cambios

Estado: aceptado para implementación local de fase 4. No activa usuarios ni producción.

## Contexto

La fase 3 incorporó navegación contextual sin promover permisos acotados a globales. El flujo operativo ya disponía de preparación, hoja digital, entregas, custodia y documentos. Faltaban autorización por recurso en sus puntos de entrada y una revisión durable para cancelar o modificar lo ya preparado. `events.manage` mezclaba varias facultades de coordinación.

## Decisión

Reutilizar el resolvedor de concesiones y añadir `EventAccess` como adaptador de recursos: evento real, almacén derivado y todas las partidas/eventos de un grupo. Mantener facultades, vigencia y límites completos, sin depender del contexto de navegación como permiso. Proyectar respuestas y documentos operativos antes de entregarlos al cliente.

Separar las facultades del evento en `EventPermissions`. Conservar `events.manage` únicamente como compatibilidad del modo legado y para procesos existentes que todavía lo requieran. No modificar silenciosamente una configuración de roles existente.

Persistir solo el sobre de revisión en `event_change_requests`, ligado al evento y a ambas identidades. La solicitud guarda payload, motivo y huella de las fuentes. Otra persona con permiso vigente aprueba; se revalidan solicitante, fuente e idempotencia y se aplican los servicios actuales dentro de la transacción. Una aprobación no evita guardas de evidencia, custodia, stock o regulación.

```mermaid
stateDiagram-v2
    [*] --> Pendiente: Solicitud autorizada y huella
    Pendiente --> Rechazada: Otro revisor autorizado
    Pendiente --> Aplicada: Revalidación y mutación atómica
    Pendiente --> Pendiente: Fuente cambió o falta facultad
    Aplicada --> Aplicada: Reintento confirmado
```

## Consecuencias

Una migración aditiva, sin otro libro de inventario ni duplicación de hojas. App y panel comparten solicitud y aplicación. El dispositivo conserva UUID y espera confirmación del servidor. Los PDF operativos sin saldo usan otra variante de caché para impedir reutilizar una proyección más amplia tras cambiar la responsabilidad.

Los usuarios legados siguen compatibles hasta una migración autorizada; no se pretende que estos cambios eliminen todos los accesos heredados. Los roles personalizados requieren revisión explícita del catálogo nuevo. Se mantiene la apertura de enlaces PDF existentes en navegador externo; su carácter de enlace de capacidad y la revalidación de origen se documentan.

## Alternativas descartadas

Convertir concesiones acotadas en permisos globales para abrir el menú; usar el encabezado de contexto como prueba de autorización; duplicar preparación o inventario; cancelar borrando el evento; aprobar solo con una bandera del cliente; borrar declaraciones de terceros para que coincidan. Ninguna satisface aislamiento, independencia ni conservación de evidencia.

## Verificación

[Bitácora](../accesos/avance.md), [matriz](../accesos/matriz-fase-4.md) y [evidencia](../accesos/evidencia/fase-4-verificacion.json). Aceptación conectada Flutter/Laravel y Chrome con datos sintéticos; suite PHP aislada, análisis/pruebas Flutter, APK y compilación web. No se ensayó producción ni MySQL nativo.
