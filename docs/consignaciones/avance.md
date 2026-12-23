# Bitácora — consignaciones híbridas

## H0 — Diagnóstico y decisión (2026-12-20)

Documento completo: REQUERIMIENTOS_MODELO_HIBRIDO.md. Sustituye modalidades por línea; conserva reparto por importes histórico. Maestro de accesos actualizado. H0 completada como diagnóstico; H1–H7 en curso, sin declarar aceptación anticipada.

Reutilizables: commercial_accounts/members/seasons/operations/lines/ledger, InventoryMovementService, Fixed, IdempotencyService, AuditService, PosPriceService, borradores aislados por dispositivo, cajas/turnos de fase 5, selección de cliente y búsqueda del POS, panel comercial y transporte Flutter.

Inconsistencias: cuenta existente mezcla stand/distributor con perfil de operación; abono histórico permite saldo a favor sin regla persona; consignación histórica devenga vendido reportado o al cierre, no el saldo corriente nuevo; cierre anterior permite deuda y no reembolso; falta distinción corte POS/corte consignación. No convertir registros ambiguos ni inventar artículos.

Estrategia: versión optativa explícita en cuenta comercial y tipo de consignación por temporada. Modelo nuevo solo para cuentas nuevas o cuentas vacías expresamente habilitadas. Movimientos nuevos reutilizan el libro y mercancía existentes con marca de origen; los endpoints históricos rechazan escribir sobre cuentas híbridas. No duplicar cuentas por cobrar ni ventas.

Plan: H1 dominio/pruebas; H2 POS; H3 administración; H4 conciliación/cortes/reembolso; H5 inventario/caja junto a cada operación; H6 API y Flutter; H7 regresión y auditoría. Todo local, migraciones aditivas sin ejecutarlas en base habitual, sin commits/publicación.

## Cierre inicial de implementación local — 2026-12-20

Este registro conserva la evidencia inicial. Los pendientes MySQL/Passport se resolvieron en la continuación documentada al final.

| Subfase | Resultado | Verificación y alcance |
|---|---|---|
| H0 | Diagnóstico y actualización de ambos maestros implementados | Componentes reutilizados, contradicciones y compatibilidad histórica documentados. |
| H1 | Dominio implementado | Cuentas/temporadas, deltas y libro únicos, tipos financieros, precios pendientes, permisos y reversiones. Pruebas HTTP y del dominio aprobadas. |
| H2 | POS web y Flutter implementados | Carrito actual, cliente/tarifa conservados, intención persistida, contexto, entregas/resurtidos, abono/devolución y comprobantes. Chrome y PosModel conectado aprobados. |
| H3 | Administración implementada | Resumen, deuda/crédito separados, nombres/tipo/año/estado/saldo/fechas/precios, paginación, detalle e historial; CSV por alcance. |
| H4 | Cortes/liquidación implementados | Fotografía con IDs de operaciones y mercancía declarada, pendientes explícitos, cierre en cero, autorización de reembolso y reapertura. |
| H5 | Integraciones implementadas junto a cada operación | Inventario y custodia reales, caja por medio/operador, pagos pendientes/validados, registro final sin doble salida/cargo, auditoría. |
| H6 | API y Flutter implementados | Contrato compartido, propios/asignados, pantallas responsive, consulta de movimientos/comprobantes, escritura interna sin reglas financieras duplicadas. |
| H7 | Verificación local ejecutada; certificación física/MySQL completa pendiente | Regresión, concurrencia de procesos SQLite, Chrome, Flutter, DDL MySQL aislado, análisis/build. No equivale a dispositivos ni producción. |

**Caso obligatorio aprobado:** 15,000 entregados − 3,000 devueltos − 18,000 abonados = −6,000; reembolso 6,000 devuelve el saldo a cero. Corte parcial no duplica movimientos; liquidación requiere conciliación explícita. Se verifican caja y stock, no solo una fórmula aislada.

**Fuentes implementadas.** Laravel: ConsignmentService/ConsignmentAccess y ConsignmentController, rutas compartidas `routes/consignments.php`, extensión optativa de cuentas/temporadas/líneas/operaciones y borradores, caja y protección de captura histórica. Web: `pos-consignments.js`, `consignment-admin.js`, adaptación del escáner compartido y vistas `panel/cashier/consignments` y `panel/commercial/consignment-*`. Flutter: `consignments_screen.dart`, captura documental, lector de códigos y enlaces a menús/modelo/sincronización existentes. Inventario y libro previos siguen siendo la fuente, sin tablas paralelas ni nuevas dependencias. Listado exacto en evidencia.

**Migración creada:** `2026_12_30_000010_extend_commercial_hybrid_consignments.php`, únicamente aditiva. Ensayada con todas las migraciones en SQLite aislado y el DDL nuevo en MySQL desechable. No ejecutada en base habitual. Rollback destructivo bloqueado para conservar historia; recuperación/activación descritas en README. Las plantillas de roles se amplían solo mediante ejecución explícita sobre versiones conocidas, sin asignar personas reales.

**Normas aplicadas:** AGENTS y estándares centrales core de datos/concurrencia/seguridad/flujo IA, Laravel arquitectura/datos/pruebas y Flutter estado/red/accesibilidad. Skills laravel-expert y flutter-expert; se conservan arquitectura, librerías y convenciones existentes. Cantidades monetarias enteras, transacciones, bloqueos, constraints, reintentos, independencia y proyecciones acotadas.

**Riesgos y pendientes reales.** No se certifica la cadena histórica completa sobre MySQL (antecedente 1055), concurrencia financiera InnoDB ni hardware. Empaques abiertos usan el procedimiento existente; no se convierten silenciosamente en consignaciones cerradas. Ninguna cuenta histórica únicamente monetaria se transforma automáticamente. No se retiran clientes instalados ni convenios anteriores. Los módulos globales del maestro conservan sus pendientes ajenos a esta ampliación.

**Estado de avance:** funciones implementadas y verificadas localmente; estado global EN_VALIDACION por certificación del entorno objetivo, sin decisiones comerciales nuevas pendientes. No se inicia la fase 6 de accesos/clientes por este trabajo. Sin commits, push ni producción. Para retomar: leer esta bitácora, README/API/ACEPTACION y la evidencia; ensayar la cadena MySQL en copia y validar dispositivos antes de cualquier despliegue autorizado.

### Resultados finales y cierre del entorno

- Laravel: **171 pruebas / 1974 aserciones aprobadas** en la regresión de alcance; **23 / 222** en dominio/concurrencia (incluidas en el alcance anterior, no sumar ambos conteos).
- JavaScript: **50 aprobadas**. Flutter: **128 aprobadas** y **una conectada adicional**, cinco casos de pantalla específicos incluidos en las 128. Análisis de diez archivos sin incidencias y APK debug compilado. Vite aprobado, con aviso existente de chunk grande.
- Chrome: POS y administración aprobados con sesión/CSRF normales, capturas 1440/768/390, sin overflow horizontal ni excepciones JS. [Evidencia](evidencia/verificacion.json), [capturas y resultado](evidencia/resultado.json), [archivos por repositorio](evidencia/archivos.json), [matriz de permisos](PERMISOS.md) y [aceptación](ACEPTACION.md).
- MySQL: DDL nuevo aprobado y esquema desechable eliminado. No se afirma cadena completa ni concurrencia InnoDB. Sintaxis PHP, formato pertinente y git diff --check comprobados; HEAD/ramas conservados.
- Servidor de fixtures de 127.0.0.1:8804 detenido al terminar. Quedó resuelta la limpieza que la revisión automática no pudo autorizar en la sesión anterior; la nueva revisión sí permitió el cierre. No se modificó el servidor habitual.
- Aplicación de la migración/semillas en la base habitual y validación física siguen fuera de estas pruebas; instrucciones de activación y recuperación en README. Sin publicación ni cambios productivos.


## Continuación y cierre automático — 2026-12-20

Solicitud: terminar el modelo híbrido pendiente. Se releyeron requerimiento completo, maestro y bitácora y se contrastaron los flujos existentes.

**Implementado:** preflight de catálogo compatible con MySQL estricto sin perder guardia de duplicados; motivo accesible para reabrir cuentas cerradas; descarte de respuestas tardías de cliente/cuenta/proyección; indicadores/listado administrativo actualizados después de confirmar. Se conserva el payload de movimientos pendientes. Flutter conserva su implementación y agrega regresión de reapertura con motivo/UUID.

**Verificado:** 129 pruebas SQLite / 1357 aserciones; MySQL 9.2.0/InnoDB **20 de dominio/Passport + 4 carreras + 1 guardia**, 241 aserciones; Node **70**; Flutter POS **106**, análisis de pantalla/prueba sin incidencias; Chrome con sesiones/CSRF reales y otra identidad para revisar/reabrir. Vite y Pint aprobados. Los conjuntos MySQL vuelven a ejecutar criterios del dominio, no se suman como nuevas funciones. Caso obligatorio aprobado con saldo −6,000 y reembolso final a cero, sin duplicidad financiera/de inventario.

**Pendientes anteriores resueltos:** cadena de migraciones completa y concurrencia financiera InnoDB, antes acreditadas solo mediante DDL/SQLite; autenticación de la API con tokens Passport reales, cuenta ajena y revocación. Esquemas desechables eliminados (0 restantes), claves de prueba eliminadas. Servidor de fixtures detenido al terminar.

**Migraciones:** ninguna nueva; corrección de selección de columnas en la migración histórica bloqueante. No se ejecutaron migraciones ni semillas sobre la base habitual. Ninguna cuenta del negocio fue convertida ni se cambiaron reglas financieras.

**Estado actual:** IMPLEMENTADO_Y_VALIDADO_LOCALMENTE. H0–H6 conservan su implementación y H7 automática queda completada. Aceptación física de dispositivos/periféricos y ensayo de una copia representativa antes de despliegue siguen pendientes; no son funciones omitidas ni se presentan como pruebas realizadas. Fase 6 de accesos/clientes no iniciada. Sin commits, merge, publicación ni producción.

[Decisiones, archivos, reproducción, estándares y límites](cierre-local-2026-12-20.md). [Evidencia de esta continuación](evidencia/cierre-local-2026-12-20/verificacion.json). Los resultados anteriores de esta bitácora se conservan como históricos.
