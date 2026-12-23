# Estrategia gradual y reversión — propuesta de Fase0

Este archivo es un plan. No crea migraciones, roles, banderas, invitaciones ni cuentas. La siguiente fase solo puede empezar mediante una solicitud posterior explícita.

## Prioridades antes de tocar accesos

1. Confirmar con el responsable del negocio quién utiliza cada identidad. Clasificar Admin individual, Admin compartido, duplicado acreditado o identidad incierta. La muestra local no resuelve esta clasificación. Conservar la historia atribuida al actor original.
2. Verificar una vía de administración recuperable, con sesión y credencial controladas por una persona real. La muestra tiene un solo Admin y cero usuarios Root; el servicio exige Root para asignar Root. Diseñar y autorizar expresamente un bootstrap técnico recuperable si se necesita; no evadir la protección desde el panel ni crear credenciales por defecto.
3. Inventariar versiones del backend/panel y Flutter instaladas y consumidores v1/v2; el workspace actual no demuestra qué corre en producción. Medir uso de permisos legados sin registrar tokens, contactos o datos personales innecesarios.
4. Tomar respaldo y ensayar futuras migraciones en una copia MySQL equivalente. La Fase0 solo leyó MySQL local con READ ONLY. Las pruebas en SQLite no acreditan locks/DDL/concurrencia del motor productivo.

## Secuencia por fase

| Fase futura | Reutilizar | Entrega incremental y control de salida |
|---|---|---|
| 1 — Compatibilidad y autorización | `AuthorizationService`, catálogos, pivot, grants, denegaciones, servicios de ámbito y pruebas | Agregar origen de concesión y ámbito/vigencia/límite sin otra autenticación. No borrar role_id; adaptarlo por módulo legado. Un grant completo debe autorizar la acción, nunca mezclar roles/ámbitos. Mapear equivalencias de doce roles sin duplicados ni nuevos poderes. Probar último Admin/Root, semillas idempotentes, revocación individual, denegaciones y Carlos |
| 2 — Usuarios, accesos y piloto | `/authorization`, editor, empleados/clientes, auditoría y suspensiones | Vista previa de cambios/origen, invitaciones individuales y piloto ficticio almacén+técnico/caja+coordinación. Un Admin compartido se desdobla en personas, nunca se fusiona con una. Preservar cuentas originales. Preparar diagnóstico de duplicados de pivot/employee antes de constraints |
| 3 — Navegación y sesión | Contrato `authorization`, módulos, revisión, GoRouter, outbox y aislamiento por usuario | Añadir asignaciones/contextos sin romper campos existentes. Migrar token a almacén seguro con prueba de reinicio y fallo parcial. Separar cachés/carritos/colas por usuario+contexto, revalidar en servidor al sincronizar y tras revocación. No activar un selector de rol que suplante identidad |
| 4 — Eventos y almacén | Requerimientos, preparación única, hoja digital/PDF, custodia, kits y ganancias | Repartir acciones precisas sin duplicar módulo. Conservar autor de ambos llenados y bloqueo actual de doble aprobación; agregar validación independiente para actor mixto solo con política explícita. Ayudantes no reciben por responsable; supervisión no altera declaraciones |
| 5 — POS y finanzas | Cajero, borradores por owner/device, presentaciones, promociones, cajas/reportes existentes | Modelar ámbito sucursal/caja/turno, límites de descuento y aprobador real. Probar Carlos por sucursal, carrito mixto, precio de línea vs matriz, propio pago/abono, turno y exportación ajenos. No cambiar convenio ni precios históricos |
| 6 — Cliente | Portal responsive, identidad/OTP/broker, links, catálogo/tarifas y solicitudes | Extender vínculo histórico con invitación de un uso/revocación/vigencia y revisión humana de ambigüedades. Preservar tarifa e historial. No usar correo igual como fusión. Mantener invitado y cliente sin empleo |
| 7 — Distribución | Cuentas, miembros, operaciones, temporadas, libros, recibos y saldos | Separar puesto interno del distribuidor externo. No otorgar membresía por tipo comercial. Validación independiente de abonos sin excepción tácita por otro rol |
| 8A/8B — Organizador/empresa | Solicitudes, agenda pública, documentos, relaciones comerciales | Contratante/final/organizador/pagador independientes; convenio y comisión explícitos. Varias personas/empresas con contexto y membresías. No crear un sexto tipo por organizador ni equiparar membresía de empresa con rol interno |
| 9 — Consolidación | IDs históricos, auditoría, idempotencia y relaciones verificadas | Simular lotes con identificador; conciliar turnos, custodia, pagos y outbox. Transferir solo pendientes autorizados, nunca reescribir autor de movimientos cerrados. Desactivar secundarias/revocar tokens después de comprobar reemplazo. No borrar historia |

El primer piloto familiar solo se considera listo al terminar Fase3 en datos ficticios. No retirar accesos compartidos de almacén/eventos/caja hasta verificar también las políticas de Fases4/5 y su cobertura completa en cuentas personales.

## Compatibilidad de datos y contratos

- Conservar `users.id`, contraseña, `role_id`, `user_role`, `employees.id`, `clients.id`, `client_types.id`, pertenencias, documentos y autor histórico. Un cambio de tipo comercial no actualiza snapshots de pedidos/ventas.
- No introducir otra librería de RBAC por defecto: ya existe resolvedor central. Primero demostrar qué capacidad falta y si la implementación propia puede extenderse sin duplicación.
- Las futuras asignaciones necesitan relación explícita con rol/ámbito y metadatos de otorgante, motivo, vigencia y límites. Grants personales requieren la misma precisión. Una restricción obligatoria siempre prevalece.
- Añadir restricciones de unicidad a pares y vínculos solo después de diagnosticar y resolver colisiones. No deduplicar usuarios por nombre, teléfono o correo. Las relaciones de empresas futuras pueden cambiar cardinalidad del portal; el adaptador legado debe seguir resolviendo su cuenta anterior de manera determinista.
- No ejecutar `RoleSeeder` ni `ClientTypeSeeder` como reparación automática: el primero puede agregar perfiles y el segundo crea tipos; no acreditan una migración humana segura ni equivalencias tarifarias.
- Mantener el contrato móvil actual (`roles`, `permissions`, `modules`, `commercial_accounts`, `revision`) y campos v1/v2 durante transición. Especificar una versión de capacidades/contexto antes de consumirla. Los clientes antiguos siguen sujetos a validación servidor.
- Decidir política de denegación con ámbito y migración de scopes existentes antes de activarla; los scopes planos actuales no expresan origen. Una concesión revocada no puede reaparecer por un fallback legado.
- No hay banderas nuevas implementadas. Si se requiere activación gradual, diseñarlas por módulo con un único resolvedor y prohibición de usar el legado cuando la política nueva ya denegó; no una alternativa permisiva `nuevo || antiguo`.

## Ensayo y evidencia requerida, aún no ejecutados como migración

- Copia anonimizada con recuentos y huellas de ventas, saldos, pagos, existencias, custodia, documentos y autores antes/después; fixtures ficticios para roles mixtos y dos sucursales.
- Simulación de asignaciones propuestas y diferencias de facultades; revisión humana de conflictos de empleado, cliente, empresa y operaciones abiertas.
- Pruebas positivas y negativas por acción: acceso directo fuera del menú, búsqueda, contador, exportación, documento, archivo, notificación y job; propias/ajenas, vigente/vencida, actor inactivo y caché vieja.
- Carlos: venta Matriz/Sucursal2 positiva; autorización administrativa solo Matriz; descuento bajo/igual/sobre límite; no sumar límites ni cruzar la capacidad de una concesión con el ámbito de otra.
- Dos personas en iPad: ninguna hereda token, carrito, caché ni outbox; misma persona con dos funciones conserva una sesión y un actor. Cuenta interna+cliente en portal usa solo el contexto comercial elegido.
- Lote repetido no duplica relaciones/movimientos; fallo parcial conserva reporte y permite recuperar sin acumulación de privilegios.

## Reversión sin pérdida de acceso

**En Fase0:** no hay reversión funcional que ejecutar. Retirar únicamente sus documentos si se decide; no hacer reset del workspace ni revertir cambios anteriores. La base de negocio permanece igual.

**En futuras fases:** conservar esquema aditivo, snapshots y auditoría; poder volver al código compatible sin destruir relaciones o movimientos creados después del corte. Revertir concesiones propuestas de un lote mediante operaciones auditadas y selectivas, no restaurar una lista antigua global ni reactivar cuentas indiscriminadamente. Mantener una vía administrativa comprobada; si una cobertura crítica falla, detener el módulo/piloto afectado sin abrir acceso global. El rollback de DDL no es una estrategia aceptable si elimina historia de autorización, custodia o dinero.

Retirar compatibilidad e IDs fijos solo cuando las versiones activas estén inventariadas, las fases afectadas aceptadas y las cuentas personales sustituyan todos los accesos necesarios. Ningún paso de este plan se ejecutó en esta sesión.
