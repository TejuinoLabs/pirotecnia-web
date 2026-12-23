# Clean Code

Se evaluaron intención, cohesión, errores, efectos, duplicación y nivel de abstracción. No se usó un límite arbitrario de líneas/parámetros para declarar una violación.

| Evidencia | Consecuencia y recomendación proporcional |
|---|---|
| EA-013 | El contrato nullable/colección vacía esconde errores inesperados de persistencia. Separar ausencia de fallo en la frontera y conservar causa segura. |
| EA-007 | `send()` y `is_send_message` no expresan la entrega efectiva. Establecer resultado de transporte y estado pendiente/incierto/enviado. |
| EA-015 | Una acción editorial cambia clasificación comercial. El nombre promete menos efectos que el método realiza. |
| EA-014 | El mismo controlador construye datos de tareas distintas antes de saber cuál mostrar. Cargar por pantalla reduce razones de cambio sin añadir capas. |
| EA-010 | Un método llamado validar agrega cantidades y muta elementos; mejora de nombre y algoritmo, con equivalencia comprobada. |
| EA-016 | La prueba no describe una transición válida. Los nombres deben acompañarse de fixtures que realmente representen su condición. |

Hay métodos largos en EventForm (1,402 líneas la clase) y PackageBuilder (732), pero el tamaño se trató como señal, no como prueba de God Object. Se observaron autorización por boot, validación de estado y persistencia transaccional. Extraer un caso de uso solo si hay una frontera concreta de contrato, asignaciones o side effects que deba probarse aisladamente; no descomponer por número de líneas.

Comentarios útiles: InventoryTransaction explica la diferencia de locking SQLite, la disciplina de flush y la vida del estado; Fixed explica el límite monetario. Comentarios contradictorios: ScannerCartEligibility declara clasificación explícita pero retorna true (EA-006); setPublicationState promete solo visibilidad pero modifica non_regulated_offering (EA-015). No se recomienda borrar comentarios que explican invariantes.

El proyecto tiene DTOs/casos de uso/repositories históricos que solo delegan. Son deuda potencial si obligan a duplicar cambios, no motivo automático para una reescritura. Unificar solo al modificar un flujo con pruebas de compatibilidad. Pint detectó diferencias en 107 archivos: tratarlo como deuda localizada y adoptar formato en cambios pequeños; no mezclar una reformateada global con correcciones monetarias.

No hubo medición de complejidad cognitiva/ciclomática con una herramienta dedicada instalada. La auditoría no inventa esos índices. La complejidad algorítmica observada se documenta por separado. No se hizo eliminación de código comentado o no usado; cualquier candidato legacy requiere confirmar consumidores y rutas antes de retirarlo.
