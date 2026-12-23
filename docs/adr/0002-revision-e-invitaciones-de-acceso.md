# ADR 0002 — Revisiones de acceso e invitaciones sobre la misma identidad

Fecha: 2026-12-18. Estado: implementada y ensayada localmente en fase 2; sin activación de cuentas reales.

## Contexto

La fase 1 ya tiene catálogo, resolvedor, concesiones y auditoría. El editor anterior usa listas planas que no describen el origen del ámbito. Un formulario puede quedar desactualizado mientras otro administrador modifica derechos. La revocación de sesiones DB no alcanza otros drivers ni invalida necesariamente refresh tokens de access tokens previamente revocados.

## Decisión

Extender el módulo `/authorization`; no crear un segundo módulo o sistema de autenticación. Ejecutar la vista previa con los mismos escritores en una transacción revertida, sin correo ni efectos externos. Ligar la confirmación al estado/actor/destinatario/intención con un sobre cifrado y huellas HMAC. Reautorizar al confirmar; usar locks existentes y la confirmación auditada como recibo de un nonce para reintentos. Las secuencias MySQL pueden avanzar en una revisión y no se restauran.

Mantener concesiones explícitas y su activación separada del rol principal. Proteger también escritores de empleados, vínculos de portal y definiciones de rol. La compatibilidad no puede restaurar un derecho denegado por el nuevo ciclo.

Usar notificaciones Laravel después del commit para invitar al contacto guardado; guardar solo hash del token, vínculo al correo, vigencia y consumo/revocación. No exponer enlaces o credenciales desde la API. Autorizar la reactivación expresamente y revalidar al otorgante. Un error de entrega posterior al commit se recupera emitiendo una invitación nueva que revoca la anterior.

Agregar un epoch por usuario para invalidar sesiones web de cualquier driver; mantener revocación de todos los tokens/refresh de Passport y rotación de recordar. Capturar la versión al iniciar sesión y no serializarla. Los cambios de estado/credenciales desde administración invalidan sesiones anteriores. Las rutas de credenciales pueden limpiar una sesión inválida y continuar como anónimo, sin recuperar privilegios.

La consolidación es exclusivamente un diagnóstico de referencias y conflictos. Una declaración de identidad no autoriza ejecutar traslados. Las cuentas compartidas requieren identidades personales independientes; no se fusionan con una persona. La ejecución pertenece a fase 9.

## Alternativas descartadas

- Simular permisos solo en JavaScript: puede diferir de las reglas efectivas y no detecta concurrencia.
- Guardar sin revisión o sobrescribir el estado actual: pierde cambios ajenos y puede ampliar ámbitos.
- Mandar una contraseña temporal o devolver tokens de invitación en el panel: distribuye credenciales fuera del canal del destinatario.
- Borrar solo la tabla de sesiones: deja otros drivers y refresh tokens activos.
- Fusionar cuentas por correo/teléfono o sumar sus derechos/saldos: no demuestra identidad y altera historia.

## Consecuencias

El ciclo nuevo requiere revisión vigente y conserva el formulario ante un conflicto. No elimina los endpoints anteriores ni inicia navegación contextual Flutter. El esquema es aditivo; recuperar requiere código que respete modo 2 y el epoch, sin bajar contadores ni restaurar tokens. No se ensayó correo externo, volumen productivo ni restauración de datos reales. Detalle y evidencia en [fase-2.md](../accesos/fase-2.md).
