# Activar y desactivar el control de inventario

Regla autorizada el 23 de diciembre de 2026: quien tiene permiso para editar el
producto puede desactivar su control de inventario aunque existan ventas con
stock pendiente de conciliación. No se exige conteo físico ni autorización
adicional por esos pendientes. Aplica a la edición del producto y su presentación
mediante el servicio compartido del catálogo.

El cambio queda auditado con el valor anterior y el nuevo. Las conciliaciones
históricas conservan su estado, las ventas y notas mantienen sus importes y los
saldos y movimientos registrados permanecen intactos. Desactivar el control no
equivale a conciliar ventas anteriores.

Las ventas posteriores del producto sin control de inventario no generan nuevas
conciliaciones de stock. Si se vuelve a activar el control, los pendientes previos
siguen disponibles para el procedimiento de conteo existente.

Se mantienen los permisos de edición y las reglas independientes de custodia,
identificación individual y validación de importaciones. No requiere migración
ni actualización masiva de productos.

Regresiones en `AuthorizationTest.php`: desactivación con ventas pendientes,
conservación de historial y auditoría, permisos de edición, ventas posteriores,
reactivación con conteo voluntario y edición de la presentación.
