# Cuentas comerciales y temporadas

Estado: **EN_VALIDACION** en cuenta anual y cierre, 2026-12-06. Temporada YYYY identifica el año calendario; inicio automático cada año, una por cuenta/año, enero a diciembre. La tarea diaria y la comprobación al acceder evitan una apertura manual; el POS muestra la temporada actual y solicita solo el responsable cuando hay varias cuentas. Las identidades históricas sin año no se infieren ni fusionan.

Se integran entregas POS generales por importes, abonos sin comprobante obligatorio ni aplicación por venta, devoluciones y cierre autorizado. Conciliación entregado menos devuelto menos abonado, con saldo o dinero a favor. El cierre verifica pendientes, faltantes administrativos y diferencias del libro; conserva instantánea cifrada, sin inventar cobros.

- [Reglas actuales y flujo implementado](../M01-pos/tareas/POS-08-cierre-general.md)
- [Primer incremento histórico CON-04](tareas/CON-04-cuenta-temporada.md)
- [Evidencia actual](../evidencia/M01-M02-validacion.json)

Sin despliegue. Permisos, documentos y revisiones especiales comerciales siguen vigentes.
