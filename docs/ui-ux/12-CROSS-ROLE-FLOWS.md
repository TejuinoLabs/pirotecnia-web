# Flujos entre roles

| Proceso | Puntos de interfaz localizados | Estado de revisión |
|---|---|---|
| Coordinador → Almacén → Técnico → Supervisor | Eventos, Preparación, Salidas y mi equipo, hoja técnica | Existente; handoff completo no verificable sin datos operativos aislados |
| Almacén → Técnico → Almacén | Operaciones, captura, devolución | Existente; transición física pendiente |
| Cliente → Cajero → Cliente | Cuenta personal, solicitudes sitio, POS | Existente; revisión pedido pendiente |
| Administrador → Distribuidor → Finanzas | Cuentas comerciales, consignaciones, finanzas | Existente; conciliación pendiente |
| Almacén → Puesto → Finanzas | Inventario, cuenta comercial, consignaciones | Existente; validación por actor pendiente |
| Técnico → Finanzas → Técnico | Ganancias /workspace, pagos a técnicos | Existente; pago no ejecutado |
| Organizador → Coordinador → Organizador | Vínculos externos y eventos | Parcialmente verificable por fuente; tarea completa pendiente |

No se reemplazan estados internos ni se simula éxito. Al cambiar de cuenta se conserva la selección autorizada del servidor; los menús son proyección del contexto. Las pruebas HTTP comprueban que un administrador en contexto personal no accede al panel interno y que una cuenta comercial no obtiene datos de otra.
