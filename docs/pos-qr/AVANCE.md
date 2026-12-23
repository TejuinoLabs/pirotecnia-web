# Bitácora de implementación QR

21-12-2026, exclusivamente local.

| Etapa | Resultado |
|---|---|
| Diagnóstico | Reutilizados cuentas, venta, inventario, notas, permisos, integración Orders del catálogo y generación QR existentes. |
| Fase 1: núcleo | Intenciones durables, claves/cuerpo estables, snapshot, webhook/inbox, consulta verificada, finalización atómica y recuperación. Verificado mediante pruebas automatizadas con proveedor simulado. |
| Fase 2: operación | QR por cuenta, protección comercial, estados/avisos, sonido optativo, compartir, ampliación y retorno público. Verificado con navegador local y viewports de escritorio/tablet/teléfono. |
| Fase 3: finanzas | Mixtos, turno original, separación de efectivo, referencia en notas, reporte e historial con permisos, seguimiento de reversiones. Datos no informados de comisiones permanecen desconocidos. |
| Fase 4: opcional posterior | No implementada la vinculación de segunda pantalla con carrito en vivo. La ampliación del QR no se presenta como sustituto de esa funcionalidad. |
| Fase 5: evaluación | Documentadas compatibilidad/limitaciones de Tap to Pay, QR presencial, futuras terminales y consumo desde Flutter. No se añadió cobro NFC ni UI nativa inexistente. |
| Validación externa | Pendiente prueba oficial con cuentas/credenciales de prueba reales, autorización comercial y validación física de Safari/iPad. No hubo cobros reales. |

La migración nueva se aplicó a SQLite desechable y MySQL local preservando datos existentes. Se mantuvieron los cambios anteriores del usuario y su configuración local. No se instaló infraestructura ni se inició conciliación contra las credenciales reales locales.

Consultar [validación](VALIDACION.md), [operación](OPERACION.md) y [arquitectura](README.md). No hay commits ni push de esta tarea.
