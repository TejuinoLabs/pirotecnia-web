# Matriz de experiencia por rol

Equivalencias contrastadas con `CanonicalRoles::definitions`, `PermissionCatalog`, `NavigationContext` y configuración del menú. Clasificación de estas tareas: existente; ejecución interactiva de cada tarea completa no verificada. Pasos son accesos desde menú desplegado, no tiempos medidos ni transacciones ejecutadas.

| Rol lógico / identificador existente | Tarea | Pantalla inicial | Pasos antes | Pasos después | Problema | Corrección | Verificación |
|---|---|---|---|---|---|---|---|
| Root / root | Diagnóstico | /workspace → /inventory/audit | 1–2 | 1–2 | Título de pestaña ausente | Título contextual | HTTP shell; flujo completo pendiente |
| Administrador / general_admin | Visión general | /home | 1–2 | 1–2 | Igual | Igual | Menú HTTP; métricas pendientes |
| Coordinador / operations_manager | Consultar agenda | /panel/events | 1–2 | 1–2 | Igual | Igual | HTTP; tarea pendiente |
| Almacén / warehouse_manager | Preparar | /panel/events/preparations | 1–2 | 1–2 | Igual | Igual | HTTP; operación pendiente |
| Técnico / technician | Eventos y ganancias | /workspace | 1–2 | 1–2 | Igual | Igual | Contextos HTTP; hoja pendiente |
| Supervisor / operations_supervisor | Revisar | /panel/events/operations | 1–2 | 1–2 | Igual | Igual | Definición estática; tarea pendiente |
| Cajero / cashier | Abrir POS | /cashier | 1 | 1 | Búsqueda móvil global sin nombre | aria-label Buscar | HTTP shell; cobro pendiente |
| Encargado / branch_manager | Puesto y saldo | /workspace y /commercial según vínculo | No medido | No medido | Contexto exige membresía | Sin concesiones nuevas | Aislamiento HTTP; tarea pendiente |
| Finanzas / finance_manager | Consultar pagos | /technician-payments | 1–2 | 1–2 | Título ausente | Título contextual | Menú HTTP; conciliación pendiente |
| Cliente / website_customer | Pedidos propios | /workspace personal | No medido | No medido | Cambio cuenta fuera del circuito teclado | Incluir summary | JS + aislamiento HTTP |
| Distribuidor / commercial_partner | Estado de cuenta | /commercial según membresía | No medido | No medido | Igual | Igual | Membresía y revocación HTTP |
| Organizador / event_organizer | Eventos vinculados | Según vínculos | No medido | No medido | Dashboard propio no verificado | Sin inventar métricas | Pendiente |
| Visitante | Catálogo e información | Sitio público | No medido | No medido | Fuera de shell autenticado | Ver auditoría pública | Pendiente en esta matriz |

Roles heredados root, admin y user permanecen intactos. `admin` tiene privilegios más amplios que `general_admin`; no se consideran equivalentes. Roles adicionales: maintenance_manager, compliance_manager y aliases en config/inventory.php. Su menú usa las mismas proyecciones por permisos.

Prueba adicional `Tests/Feature/UiUx/MultiroleNavigationTest.php`: diez combinaciones de roles solicitadas, 10 pruebas y 126 assertions exitosas. Cobertura HTTP de menú, destinos GET y denegación users.view; no transacciones ni proceso físico completo.
