# Eficiencia operativa

No hay mediciones cronometradas de operadores. Los valores siguientes son conteos estáticos desde menú abierto; no se presentan como resultados observados en dispositivo.

| Tarea | Antes | Después | Evidencia/límite |
|---|---|---|---|
| Abrir POS | 1 enlace | 1 enlace | Acceso directo conservado |
| Cambiar módulo con teclado | Recorrer navegación | Saltar al contenido con un enlace | Nuevo acceso en layout; comprobar lector de pantalla |
| Cambiar cuenta por navegación circular | summary fuera de controles | summary incluido | Regresión Node |
| Reconocer pestaña | URL/título vacío | Nombre de módulo y empresa | Regresión HTTP |
| URL sin módulo conocido | Módulo anterior seguía seleccionado | Sin selección incorrecta | Regresión Node |
| Consultar ganancias | Inicio /workspace compartido | Igual | No se inventa endpoint web distinto |
| Escanear, recuperar venta, cobrar | No medido | No medido | Ejecutar con fixture POS y permisos por rol |
| Cancelar formulario y conservar filtros | No medido | No medido | Barrido por subpantalla pendiente |

Segunda revisión de la solución: no cambia href, grupos, permisos ni contratos; título depende de los módulos ya filtrados. La búsqueda conserva submit por teclado y ahora su botón móvil tiene nombre accesible. La preferencia de menú y la expansión de grupo actual mantienen sus pruebas existentes.
