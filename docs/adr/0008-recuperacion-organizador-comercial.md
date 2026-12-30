# 0008 — Solicitudes comerciales con fecha pendiente y recuperación de envío

Fecha: 2026-12-30. Estado: implementado en el entorno local.

## Contexto

El organizador admite clientes que aún no conocen la fecha. Las respuestas pueden perderse después de persistir una solicitud. Guardar borradores personales en el navegador, asignar una fecha ficticia o iniciar otro envío al recargar produciría datos incorrectos o solicitudes duplicadas.

## Decisión

La versión 2 del organizador permite fecha nula solo con una elección explícita. El contrato anterior mantiene la fecha obligatoria y la creación operativa exige fecha real. La migración bloquea el rollback si existen fechas nulas.

Se conserva la solicitud UUID existente. Se calcula una huella HMAC canónica del envío y su identidad, antes de normalizarlo contra catálogos cambiantes. Un reintento idéntico recupera el registro existente aunque una referencia se haya retirado después; cambios de contenido con el mismo UUID producen conflicto.

El formulario emite una referencia de consulta con firma temporal de dos horas y vinculación a la sesión/identidad emisora. La sesión conserva hasta cincuenta referencias vigentes. Consultar esta referencia no crea un borrador ni un registro comercial. Una recarga puede determinar si el envío se guardó antes de volver a continuar con la misma clave.

## Consecuencias

Los datos personales no se persisten en el almacenamiento del navegador. Si el servidor aún no recibió el envío tras una recarga, el cliente debe volver a confirmar los datos privados. Una referencia vencida o de otra sesión requiere aclarar el resultado antes de iniciar otra solicitud. Las decisiones comerciales históricas permanecen en el detalle cifrado existente. No se introduce una tabla de borradores ni una reserva operativa.
