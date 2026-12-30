# Organizador visual de eventos

## Alcance y estándares

Se refactoriza el organizador público existente, sin crear un segundo flujo de solicitudes. Se aplican las instrucciones del proyecto, los estándares TejuinoLabs de arquitectura Laravel, seguridad y datos, UI y pruebas, y el procedimiento de refactorización incremental. Se utilizaron los skills `laravel-expert`, `laravel-ui-auditor` y `laravel-test-expert`.

Las seis capturas proporcionadas orientan la jerarquía y las interacciones: tarjetas con iconos, selección azul con borde magenta y marca, alternativas con fotografía lateral, referencias visuales, presupuesto mediante opciones y resumen claro. Sus fotografías y precios ilustrativos no se publican ni se copian al catálogo.

## Fases implementadas

| Fase | Resultado |
| --- | --- |
| 0. Auditoría | Reutilización de solicitudes cifradas, UUID, contenido comercial, medios autorizados, cotizaciones y permisos existentes. Snapshot del formulario anterior para comparación. |
| 1. Estructura | Cinco etapas, retroceso y edición, avance validado, resumen lateral en escritorio y desplegable en móvil, foco y errores anunciados. |
| 2. Celebración | Tipos reales configurables con iconos, fecha tentativa o pendiente, horario opcional, estado y municipio con búsqueda, recinto y dirección opcionales. |
| 3. Experiencias | Tres modalidades; paquetes publicados consultados de seis en seis, búsqueda, detalles, comparación y video dentro del flujo. Contexto desde paquete o portafolio. |
| 4. Personalización | Referencias publicadas, colores, estilo, intensidad comercial, momentos, menor impacto sonoro, video de referencia, servicios publicados, presupuesto desconocido, por rango o decimal y flexible. |
| 5. Contacto y propuesta | Contacto en la cuarta etapa, cuenta opcional, datos propios prellenados, privacidad explícita, revisión editable y confirmación con folio persistido. |
| 6. Administración | Configuración existente ampliada para visibilidad, orden e iconos de tipos, paleta, estilos, momentos y rangos. Registro de preferencias e importes históricos. Fecha pendiente confirmable por personal autorizado. |
| 7. Calidad | Pruebas HTTP y navegador, seis anchos, fallas y reintentos, evidencia anterior/posterior y comprobación local de la migración. |

Las cinco etapas permanecen reconocibles; los bloques dentro de ellas se adaptan a la modalidad y a la disponibilidad real de contenido. No se exige responder preferencias opcionales para continuar. No se selecciona tipo o modalidad a visitantes nuevos. Cuando no hay contenido publicado se ofrece una propuesta personalizada.

## Contratos e integración

- `GET /organiza-tu-evento`: formulario privado sin caché; emite UUID y referencia de recuperación firmada para la sesión.
- `GET /organiza-tu-evento/geografia?state=06`: catálogo local mínimo de municipios. Sin parámetro devuelve estados.
- `GET /organiza-tu-evento/opciones?kind=packages|references`: solo contenido publicado, seis resultados por página. Admite filtros comerciales; `ids[]` recupera hasta doce referencias actualmente publicadas.
- `POST /organiza-tu-evento/estimacion`: calcula en el servidor. El frontend cancela solicitudes anteriores, descarta respuestas atrasadas y conserva el último cálculo válido marcado como pendiente si hay una falla.
- `POST /eventos/solicitar`: conserva el contrato anterior; la extensión `organizer.flow_version=2` valida claves geográficas, modalidad y referencias. Solo esta versión permite fecha nula con `date_pending=true` explícito.
- `GET /organiza-tu-evento/resultado/{uuid}`: firma temporal, sesión emisora, identidad y caducidad obligatorias. Devuelve 202 si aún no existe el registro y 200 con el folio real si ya se guardó; no crea solicitudes.

El frontend no calcula precios comerciales ni transmite una cotización definitiva. Si no hay un importe positivo conocido, muestra **Por determinar**. Si hay conceptos pendientes, identifica el importe como parcial/sujeto a revisión. Un presupuesto del cliente no se convierte en precio de venta ni la flexibilidad autoriza aumentos automáticos.

El detalle cifrado conserva `original_estimate` y `selection_snapshot` con nombre y precio público del paquete, títulos de referencias y rango de presupuesto seleccionado. Retirar o editar publicaciones después no modifica lo solicitado históricamente.

## Geografía

`resources/data/mexico-geography.json` contiene únicamente claves y nombres: 32 entidades y 2,478 municipios/demarcaciones, consultados el 30 de diciembre de 2026 del [Catálogo Único de INEGI](https://www.inegi.org.mx/servicios/catalogounico/) mediante `https://gaia.inegi.org.mx/wscatgeo/v2/mgee` y `mgem/{clave}`. No se consulta al proveedor durante las visitas. Los cambios territoriales futuros requieren actualizar y revisar este archivo; no se inventan coincidencias ni se admiten pares de estado/municipio incompatibles.

## Fecha y operación

`2027_01_19_000001_allow_pending_organizer_date.php` permite `requested_date=NULL`. Mantiene los registros existentes y sus índices. El rollback se detiene si hay fechas pendientes, evitando asignar fechas ficticias o perder registros. Los consumidores muestran «Fecha por definir» y las cotizaciones conservan ese estado explícito. El seguimiento utiliza el lector de integridad existente: si un registro histórico no puede descifrarse, conserva el folio y estado, informa que sus detalles requieren revisión y no sobrescribe el dato cifrado.

La confirmación de fecha administrativa exige permisos, revisión vigente y auditoría. No permite cambiar por este mecanismo una fecha ya registrada. La preparación/conversión operativa exige una fecha real antes de crear clientes o eventos. No se reservan inventario, personal, equipo ni disponibilidad por explorar o enviar una solicitud. Se conserva la regla previa del semáforo sobre eventos operativos.

## Privacidad y recuperación

Se guarda en `sessionStorage` solo una selección mínima de preferencias públicas durante 24 horas y, si el resultado es incierto, UUID/enlace firmado durante dos horas. No se guardan nombre, teléfono, correo, fecha, ubicación, presupuesto, dirección ni comentarios. El cuerpo de un envío incierto permanece únicamente en memoria para reintentar exactamente el mismo UUID y datos.

Al recargar se consulta primero el resultado del envío anterior. No se genera un duplicado automáticamente. La firma no basta sin la sesión/identidad emisora. Un UUID ya utilizado con otros datos devuelve conflicto. Una respuesta incierta nunca presenta una confirmación de éxito.

Los eventos analíticos respetan el consentimiento y las señales de privacidad existentes. Solo admiten nombres y etapas enumerados; no incluyen datos de contacto, preferencias libres, importes ni URLs privadas.

No se agregaron dependencias. No se cambió `APP_KEY`, no se recifraron datos y no se desplegó a producción.
