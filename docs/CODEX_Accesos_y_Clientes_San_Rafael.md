# Pirotecnia San Rafael | Cuentas, roles, permisos y clientes

Prompt maestro de implementación gradual para Codex · Laravel, API y Flutter

## Cómo ejecutar este documento

Lee todo el documento para entender las dependencias. Ejecuta únicamente la fase solicitada. Si no se indica fase, ejecuta **Fase 0**. Al terminar, reporta evidencia y detente. No adelantes funcionalidades ni migraciones de fases futuras.

Ejemplos de instrucciones para cada sesión

- «Ejecuta la fase 0. Documenta el estado de Root, Admin y User y el plan de compatibilidad».
- «Implementa la fase 1. Prueba que una persona pueda tener varios roles sin perder su acceso actual».
- «Retoma la fase en curso según la bitácora. Verifica el código antes de continuar y detente al completar esa fase».
- «Implementa la fase 5 únicamente para POS. Valida el aislamiento entre sucursales y cajas».

Trabaja en los repositorios reales. Lee AGENTS.md y las convenciones de TejuinoLabs disponibles. Respeta cambios locales, versiones, autenticación, diseño, nomenclatura y arquitectura. Usa primero lo existente. Desarrolla en local y prueba con datos ficticios aislados. No despliegues ni modifiques cuentas o datos de producción. Evita reescribir módulos comerciales para introducir permisos.

Desde la fase 1 implementa código, pruebas y documentación de la fase, además del diagnóstico. Si una dependencia falta, identifica la brecha concreta y avanza con las partes independientes. No simules integración verificada con un repositorio ausente.

## Resultado esperado

Una persona usa la misma identidad y contraseña para todas sus funciones. Un hermano puede preparar eventos, trabajar como técnico y vender con una misma sesión. El menú reúne las acciones que le corresponden. Cuando también es cliente, su espacio personal muestra únicamente su relación comercial. Cada movimiento registra a la persona que actuó y el contexto autorizado.

| Fase | Entrega comprobable | Dependencia |
|---|---|---|
| 0 | Diagnóstico de usuarios, accesos y riesgos | Ninguna |
| 1 | Roles múltiples y autorización compatible en Laravel | 0 |
| 2 | Usuarios y accesos, cuentas individuales y piloto familiar | 1 |
| 3 | Navegación y permisos reales en Laravel y Flutter | 2 |
| 4 | Eventos, almacén, técnicos y supervisión | 3 |
| 5 | POS, sucursales, caja y finanzas | 3 |
| 6 | Registro, vinculación y portal del cliente | 3 |
| 7 | Distribuidores y consignaciones | 5 y 6 |
| 8 | Organizadores y cuentas empresariales | 4 y 6 |
| 9 | Consolidación final y retiro de accesos heredados | Fases previas activas y verificadas |

**Primer objetivo familiar.** Al terminar la fase 3, prueba con una cuenta individual que tenga dos funciones en un entorno de prueba. Habilita en operación solo módulos cuyas políticas ya estén verificadas. Completa las fases 4 y 5 antes de sustituir los accesos compartidos que hoy se necesitan para almacén, eventos y caja.

## Reglas permanentes de negocio

### Identidad y relaciones

1. Una persona tiene una identidad de acceso. Admite múltiples roles simultáneos con distintos alcances. Nunca solicites otra contraseña para cambiar de función. Conserva las comprobaciones adicionales para operaciones sensibles que ya tenga el sistema.
2. Separa usuario, empleado, cliente, organización, perfil de distribuidor y perfil de organizador. Un empleado o cliente puede existir sin cuenta. Un cliente externo no necesita expediente laboral. Un usuario puede ser empleado y cliente. Una empresa puede autorizar a varias personas con credenciales propias.
3. Un cliente comercial tiene exactamente un tipo vigente. Si una persona representa varias empresas, cada cuenta comercial conserva su propio tipo. El tipo pertenece al cliente que compra. Nunca elijas automáticamente la tarifa más favorable entre cuentas vinculadas.
4. Técnico responsable y ayudante son asignaciones por evento. Un único responsable por evento para la salida. El mismo empleado puede ser ayudante en otro. No crees roles por evento, caja, sucursal, turno o tarifa.
5. El visitante sin registro conserva las funciones públicas existentes. No exijas crear una cuenta para solicitar información, cotizar o realizar una venta ordinaria de mostrador.
6. Registra actor autenticado, acción, recurso, ámbito, fecha, resultado, motivo y autorizador cuando proceda. Conserva valores antes y después en cambios sensibles, excluyendo contraseñas, tokens y datos innecesarios. Nunca reescribas el autor histórico de una operación.

### Catálogo inicial de roles

Estos son identificadores lógicos. Mapea las equivalencias existentes antes de crear registros. La tabla fija el acceso inicial de cada rol por separado. Las acciones adicionales requieren otra concesión válida.

| Identificador | Nombre | Alcance y facultades iniciales | Límites principales |
|---|---|---|---|
| root | Root | Administración técnica global, configuración avanzada, integraciones, diagnóstico, auditoría y gestión de privilegios reservados | Uso excepcional. Conserva trazabilidad y separación entre actores |
| general_admin | Administrador general | Dirección, operación, clientes, empleados, eventos, inventario, compras, ventas, finanzas, reportes, configuración comercial y usuarios operativos de la empresa | Sin otorgar Root, borrar auditoría ni cambiar parámetros técnicos reservados |
| event_coordinator | Coordinador de eventos | Agenda, clientes, cotizaciones, paquetes aplicados al evento, contratos, anticipos autorizados, técnico, horarios, equipo adicional, seguimiento, recordatorios y solicitudes de cancelación | Consulta disponibilidad y avances. Sin alterar existencias, tarifas globales, nómina o recepción del técnico |
| warehouse_manager | Encargado de almacén | Almacenes asignados, conteos, entradas autorizadas, preparación, kits, etiquetas, entregas, recolecciones, ingresos y diferencias | Sin precios generales, sueldos, utilidades ni confirmación en nombre del receptor |
| technician | Técnico instalador | Eventos asignados según su participación, hoja digital, recepción propia, checklist, custodia, evidencias, cobro asignado, devoluciones, viáticos y ganancias propias | Sin eventos ajenos, inventario global ni edición de pagos o declaración de almacén |
| operations_supervisor | Supervisor operativo | Seguimiento, checklists, inspecciones, evidencias, incidencias, acciones correctivas y validaciones asignadas | Sin alterar cantidades declaradas por terceros, ventas, precios, sueldos ni accesos |
| cashier | Vendedor / Cajero | POS de caja y sucursal autorizadas, turno, clientes necesarios, pedidos, promociones vigentes, cobros, tickets y corte propio | Sin costos, márgenes, inventario directo, crédito, consignación ni excepciones por defecto |
| branch_manager | Encargado de sucursal o puesto | Personal, inventario, recepciones, reposiciones, pedidos, ventas, cortes, devoluciones, cartera y reportes de sucursales asignadas | Autorizaciones limitadas. Para vender también requiere cashier. Sin datos de otros establecimientos |
| finance_manager | Finanzas | Ingresos, egresos, proveedores, compras, cobros, abonos, conciliaciones, anticipos, cortes, pagos a técnicos, costos, rentabilidad y exportaciones autorizadas | Sin cambiar preparación física, recepciones, permisos técnicos ni aprobar pagos propios |
| customer | Cliente | Perfil, pedidos, historial, cotizaciones, contratos, eventos, comprobantes, saldos, promociones y soporte de cuentas autorizadas | Sin panel interno, costos, datos laborales ni información de otros clientes |
| distributor | Distribuidor | Mercancía asignada, recepción, existencias propias, ventas habilitadas, liquidaciones, abonos, solicitudes de reposición, devoluciones y estado de cuenta | Sin aprobar abonos propios, modificar tarifas de liquidación o consultar almacén general |
| event_organizer | Organizador de eventos | Cotizaciones y eventos vinculados, clientes finales autorizados, agenda disponible, documentos, saldos y comisiones acordadas | Sin agenda privada, datos internos, tarifas o comisiones de terceros |

Los perfiles externos pueden combinarse con customer y con funciones internas. El distribuidor externo y el encargado de puesto de la empresa conservan responsabilidades independientes.

### Tipos comerciales

| Tipo existente | Tratamiento |
|---|---|
| Público general | Tarifa inicial de registros externos aprobados como clientes nuevos |
| Medio mayorista | Tarifa intermedia asignada por personal autorizado |
| Mayorista | Tarifa de mayoreo |
| Distribuidor | Tarifa comercial de distribución |
| Especial | Condición negociada o precio personalizado autorizado |

Reutiliza los IDs y la matriz de precios vigentes por presentación y tipo. Un mayorista puede ser únicamente customer. El tipo Distribuidor no otorga acceso a consignaciones. El rol distributor tampoco cambia la tarifa. Un organizador puede tener cualquiera de los cinco tipos. No agregues un sexto tipo por ser organizador.

Conserva la presentación elegida aun cuando exista equivalencia física. Mantén las reglas de precios faltantes y negociados del POS. Distingue editar el precio de una línea, autorizar una excepción y cambiar la matriz general. No modifiques pedidos históricos al cambiar un tipo comercial.

### Cómo resolver un permiso efectivo

- Evalúa cuenta activa, contexto, acción exacta, recurso real, ámbito, relación vigente, límites y estado de la operación. Obtén el ámbito desde los registros autorizados en servidor. Rechaza por defecto si falta una concesión aplicable.
- Una asignación reúne rol, ámbito, vigencia y límites. Los permisos adicionales por persona también tienen ámbito, motivo, otorgante y vigencia cuando corresponda. Un permiso debe autorizar la acción completa en el recurso solicitado. Nunca mezcles la facultad de un rol con las sucursales de otro.
- Ejemplo obligatorio. Carlos administra Matriz y vende en Matriz y Sucursal 2. Puede vender en ambas, autorizar un descuento dentro de su límite en Matriz y carece de autorización administrativa en Sucursal 2.
- Si concurren varios límites, exige que una concesión válida cubra la acción completa. No sumes porcentajes. Aplica siempre las restricciones obligatorias del negocio. Si existen denegaciones explícitas, documenta su precedencia y prueba que otra asignación no las anule indebidamente.
- Aplica en Laravel a listados, detalle, búsqueda, contadores, modificaciones, acciones masivas, exportaciones, documentos, archivos privados, notificaciones y trabajos diferidos. Reutiliza las políticas desde web y API. Filtra también campos sensibles. Ver un evento no concede acceso a costos, contrato completo o nómina.
- Ocultar un botón y cambiar de espacio son decisiones visuales. El servidor valida cada operación. Una cuenta sin roles internos nunca accede al panel administrativo. Una cuenta mixta en el portal personal conserva exclusivamente el alcance comercial seleccionado.
- Dos roles en una persona siguen representando un único actor. Puede preparar su propio evento. Si entrega y recibe coinciden, solicita una validación independiente identificable antes de cerrar la doble revisión. No permitas aprobar el ajuste que uno mismo reportó, validar un abono propio ni autorizar el pago a uno mismo. Una excepción registra motivo, evidencia y aprobación de otra persona autorizada. No inventes una segunda firma.

## Plan de implementación por fases

### Fase 0. Auditoría y plan de transición

Localiza Laravel y Flutter. Inspecciona esquema y relaciones, autenticación, guards, sesiones, tokens, roles actuales, políticas, rutas, middleware, menús, controladores, acciones Livewire y modelos móviles. Busca comparaciones directas de Root, Admin, User, IDs fijos y relaciones de un solo rol. Identifica las rutas que hoy dependen de la cuenta compartida.

Entrega un mapa de módulo, acción, archivo real, permiso actual, permiso futuro, alcance y prueba. Diferencia Admin individual, Admin compartido, cuentas duplicadas de una persona y cuentas de identidad incierta. Usa conteos anonimizados y ejemplos ficticios cuando falten datos. Documenta pruebas base, riesgos y estrategia de reversión. En esta fase solo escribe documentación y bitácora. No cambies autenticación, cuentas ni esquema.

**Aceptación.** Se sabe qué existe, qué se reutilizará, qué debe migrarse y cómo evitar pérdida de acceso administrativo. No deduzcas responsabilidades reales de un nombre de usuario.

### Fase 1. Autorización compatible

Extiende el mecanismo existente para roles múltiples, permisos por acción y asignaciones con alcance. Evalúa una librería adicional solo si falta una capacidad real y es compatible. No instales un sistema paralelo. Diseña migraciones aditivas, restricciones e índices según el motor real. Registra los 12 roles sin duplicar equivalentes y sin conceder nuevos poderes a usuarios existentes.

Introduce una resolución central de acceso y pruebas de políticas. Mantén compatibilidad de los contratos móviles existentes durante la transición. Si existe un rol principal legado, úsalo solo como compatibilidad de presentación. Aísla la autorización heredada por módulo pendiente de migrar. No uses un permiso legado como alternativa cuando una política nueva ya denegó la acción.

**Aceptación.** Reejecutar semillas no duplica ni borra asignaciones. Un usuario puede ejercer dos roles. Revocar uno conserva el otro. Una función no habilitada sigue denegada. La última vía válida de administración técnica se conserva.

### Fase 2. Usuarios y accesos y piloto familiar

Crea una entrada compacta dentro de Configuración. Reutiliza empleados y clientes existentes. Incluye listado con búsqueda, estado, roles resumidos, ámbitos y último acceso si está disponible. En edición permite vincular empleado, seleccionar varios roles, asignar ámbitos por rol, permisos adicionales y límites. Prellena datos existentes. Presenta cambios antes de guardar y permite ver permisos efectivos, origen y alcance.

Implementa invitaciones, suspensión, reactivación, revocación de sesiones y auditoría. Quien administra usuarios solo puede delegar lo autorizado. Impide elevarse a sí mismo o asignar privilegios reservados mediante permisos adicionales. Protege también la edición de las definiciones de roles.

Prepara una vista previa de consolidación para dos cuentas de una sola persona. Muestra conflictos de empleado, cliente, turnos, custodia, saldos, documentos y operaciones pendientes. La cuenta compartida requiere cuentas personales independientes para cada familiar. Nunca la fusiones con una persona. En esta fase prueba con datos ficticios y conserva las cuentas originales.

**Aceptación.** Simula a un hermano de almacén y técnico y a otro de caja y coordinación. Cada uno inicia sesión una vez. La vista previa explica lo que pueden hacer y dónde. Ninguna cuenta se migra por coincidencia automática.

### Fase 3. Navegación Laravel y Flutter

Extiende el recurso de sesión o perfil actual con roles, capacidades por contexto, ámbitos permitidos y versión de accesos. No envíes permisos de otras cuentas. Conserva compatibilidad con clientes instalados. Deriva menús, rutas, accesos rápidos y pendientes desde las capacidades reales, sin repetir módulos ni obligar a seleccionar rol cada vez.

Ofrece Vista general, Operación, Mis eventos, Ventas y Mi cuenta personal según correspondan. Permite cambiar de empresa, sucursal o espacio sin cerrar sesión. Muestra claramente el contexto activo. Separa datos locales, carritos y colas por usuario y contexto. Al revocar accesos invalida cachés, actualiza la navegación y revalida en servidor las operaciones pendientes de sincronizar. No envíes borradores de una cuenta como si pertenecieran a otra.

**Aceptación.** Una misma sesión pasa de eventos a almacén. Al quitar un rol desaparece el acceso correspondiente y falla el intento directo. En el iPad compartido una segunda persona no hereda el carrito o datos privados de la primera.

### Fase 4. Eventos y almacén

Integra permisos en el flujo existente de Laravel y Flutter. Evita rediseñar inventario o duplicar hojas. Distingue consultar evento, asignar técnico, modificar paquete del evento, registrar anticipo, solicitar o autorizar cancelación, reprogramar, cambiar precios, editar contratos, consultar rentabilidad y autorizar cambios posteriores a la preparación.

- Coordinación puede asignar responsable, horario y equipo adicional. Almacén puede agregar material con motivo, preparar desde la app y completar el primer llenado. Guarda una sola captura compartida entre web, hoja digital y PDF.
- El técnico revisa independientemente lo entregado, registra recepción, diferencias y evidencias. El ayudante conserva el acceso asignado sin confirmar por el responsable. Solo se muestran sus propios pagos y viáticos y los cobros encargados.
- Separa registrar entrega, confirmar recepción, autorizar salida, transferir custodia, recoger equipo e ingresarlo físicamente. Preserva órdenes con varios eventos, kits compartidos y devoluciones parciales. Una recolección confirmada cambia custodio. Solo el ingreso utilizable reincorpora disponibilidad.
- Distingue registrar entradas, solicitar y aprobar ajustes, bajas, cambios de cantidad, transferencias, kits, etiquetas QR/NFC, importaciones y resolución de incidencias. Supervisión revisa sin cambiar declaraciones. Conserva las políticas de inventario vigentes.

**Aceptación.** Dos usuarios distintos completan el flujo desde Flutter y el panel refleja ambas capturas. El técnico no abre un PDF ajeno. Un hermano con almacén y técnico puede preparar su evento pero no generar ambas aprobaciones. Cobrar un evento no cierra automáticamente una devolución.

### Fase 5. POS, sucursales, caja y finanzas

Integra los permisos en el POS existente, incluyendo iPad y móvil. Configura por separado sucursal, caja, turno y operador. El vendedor abre y cierra su turno, busca productos, escanea, consulta existencias locales, crea clientes, arma carritos, revisa pedidos públicos, aplica promociones vigentes, cobra, calcula cambio y emite tickets. Reimprimir y consultar ventas requiere alcance autorizado.

Define permisos granulares para estas excepciones y reutiliza las validaciones actuales.

| Grupo | Acciones independientes |
|---|---|
| Precios | Editar línea de venta, capturar precio faltante, modificar matriz, cambiar tipo comercial, ver costos, ver utilidad |
| Descuentos | Solicitar, aplicar dentro del máximo configurado, autorizar sobre el límite, otorgar bonificación |
| Venta | Crédito, consignación, excepción por existencia digital, alta rápida de producto |
| Caja | Registrar abono, aprobar abono, cancelar, aceptar devolución, validar corte, reabrir cierre |
| Finanzas | Conciliar, consultar costos, consultar rentabilidad, registrar viáticos, editar importes, registrar pago, autorizar pago, exportar |

Decisión actualizada 2026-12-20: conserva el reparto por importes y las presentaciones del POS para ventas mixtas compatibles. No implementar modalidades por línea para consignaciones. Las nuevas consignaciones usan cuentas corrientes con detalle de mercancía, operadas desde el POS y supervisadas en Administración. Ver [requisitos y fases del modelo híbrido](consignaciones/REQUERIMIENTOS_MODELO_HIBRIDO.md). Valida cada artículo y la operación completa antes de confirmar. Una excepción por existencia digital no anula otras validaciones. Un permiso de precio por venta no permite cambiar el catálogo. Si falta autorización, conserva el carrito y deriva a un autorizador con su identidad, alcance y motivo. Si cambia el contenido sujeto a aprobación, vuelve a validar la autorización.

El encargado controla los establecimientos asignados. Finanzas consulta operaciones económicas sin adquirir custodia física. Conserva los reportes de caja, compras, proveedores, cuentas por cobrar y pagar y pagos de empleados.

**Aceptación.** Prueba el ejemplo de Carlos en dos sucursales, límites por debajo, iguales y superiores al máximo, carrito mixto, intento de autorización propia, turno ajeno, exportación sin permiso y acceso a costos desde las respuestas API.

### Fase 6. Cliente, registro y vinculación

Implementa primero un portal responsive en Laravel reutilizando la identidad, catálogo, carritos, pedidos, cotizaciones y documentos. Conserva el recorrido público sin registro obligatorio donde ya existe. Ofrece iniciar sesión, crear cuenta y aceptar invitación. Si la persona ya tiene acceso interno, permite vincular su perfil comercial a esa misma identidad.

- Solicita los datos mínimos del alta existente, contacto verificable y perfil solicitado. Distingue verificación de identidad, estado de acceso y aprobación comercial. Una solicitud de empresa, organizador o distribuidor no otorga el rol solicitado.
- Para un cliente realmente nuevo habilita customer y Público general tras la verificación. Para uno existente preserva su tarifa e historial. Usa coincidencias de teléfono o correo como candidatas. Exige acreditar el vínculo, mediante invitación verificada al contacto registrado o revisión administrativa ante ambigüedad. No expongas posibles coincidencias ni historiales ajenos. Las invitaciones son de un uso, revocables y con vigencia.
- Muestra perfil, pedidos, historial, cotizaciones, eventos contratados, contratos autorizados, anticipos, saldos, comprobantes, promociones y soporte. Reutiliza revisión de pedidos y notificaciones si existen. Excluye hojas internas, notas de operación, datos laborales y tarifas ajenas.
- Mantén asignación de tipos preferenciales bajo permiso administrativo. Audita el antes y después. Una suspensión de membresía comercial no debe eliminar indebidamente el empleo u otras relaciones vigentes.

**Aceptación.** Comprueba alta nueva, invitación de mayorista existente, duplicidad de contactos, solicitud pendiente, invitación vencida, cambio de cuenta comercial y acceso por ID a un documento ajeno. Un técnico con customer ve sus compras en su espacio personal sin capacidades internas.

### Fase 7. Distribuidores y consignaciones

Ampliación autorizada 2026-12-20: ejecutar las subfases H0–H7 del [modelo híbrido](consignaciones/REQUERIMIENTOS_MODELO_HIBRIDO.md), con seguimiento en `docs/consignaciones/avance.md`. El convenio nuevo calcula entregado − devuelto − abonado + reembolsado; puesto permite saldo a favor, persona rechaza sobrepago ordinario. Separar tipo comercial y tipo de consignación, preservar convenios históricos y sus fórmulas.

Estado local de la ampliación (20-12-2026): H0–H6 implementadas y H7 automática completada, incluida cadena completa y concurrencia MySQL/InnoDB, autenticación Passport real y reapertura web/Flutter. Ver [cierre del modelo híbrido](consignaciones/cierre-local-2026-12-20.md). Dispositivos físicos y ensayo con datos representativos siguen como requisitos previos al despliegue; no se inicia la fase 6 de accesos/clientes por esta continuación.

Vincula distributor con cuentas de consignación concretas y aprobadas. Reutiliza las entregas, devoluciones, venta reportada y libro de abonos existente. Habilita resumen, recepción propia, inventario asignado, precios autorizados, ventas cuando estén habilitadas, solicitud de reposición, abonos, comprobantes y estado de cuenta. Integra en Flutter si ya existe el flujo del distribuidor y comparte la misma API con el portal.

Distingue valor de mercancía recibida, mercancía restante, ventas reportadas, abonos declarados, abonos validados y saldo exigible. Respeta el convenio de liquidación. En un convenio que liquida únicamente lo vendido, con 15,000 recibidos, 8,000 vendidos y 5,000 abonados y validados, sin otros movimientos y a igual base de valoración, deben resultar 7,000 en mercancía y 3,000 por liquidar. No generalices esa fórmula a todos los contratos.

**Aceptación.** El distribuidor A no consulta al B ni aprueba su propio abono. Un cliente con tarifa Distribuidor sin rol de consignatario no ve liquidaciones. Un encargado de puesto interno no recibe automáticamente una cuenta externa.

### Fase 8. Organizadores y cuentas empresariales

Separa dos entregas que pueden solicitarse individualmente.

**8A. Organizador.** Distingue contratante, cliente final, organizador, responsable del pago y contacto del evento. Permite coincidencias sin duplicar personas. Habilita múltiples eventos vinculados, disponibilidad de fechas sin exponer agenda privada, cotizaciones, documentos permitidos, anticipos, saldos y solicitudes de modificación. Configura acuerdos de comisión, precio preferencial o referencia sin comisión. Registra condiciones y vigencia del acuerdo aplicado. No inventes porcentajes, bases ni fechas de devengo. Si faltan, indica que el acuerdo requiere configuración. Evita comisiones duplicadas y conserva el historial de correcciones.

**8B. Empresa.** Vincula varias identidades individuales a una cuenta comercial. Ofrece plantillas locales de propietario, coordinación y contabilidad como permisos de membresía. No conviertas esas plantillas en roles internos de San Rafael. El propietario administra miembros de su propia organización dentro de lo delegable. Coordinación gestiona solicitudes y eventos. Contabilidad accede a pagos, facturas y estados de cuenta autorizados. Invitar a un miembro no le permite otorgarse roles de la empresa San Rafael.

**Aceptación.** Un organizador mayorista conserva su tarifa y solo ve sus eventos. Un cliente final no recibe la comisión privada del organizador. Una persona vinculada a dos empresas cambia de contexto sin mezclar precios, documentos, carritos o saldos. Retirar una membresía conserva la otra.

### Fase 9. Consolidación y retiro de accesos heredados

Implementa una herramienta de simulación y ejecución por lotes con trazabilidad e identificador de operación. Prueba en ambiente aislado. Documenta el procedimiento de producción para una ejecución posterior autorizada.

| Situación | Tratamiento |
|---|---|
| Root activo | Conservar acceso técnico verificado. Nunca dejar el sistema sin administración recuperable |
| Admin individual | Revisar funciones reales. Otorgar administración general solo si corresponde |
| Admin compartido | Crear identidades personales, probar cobertura y transferir pendientes autorizados. Mantener el autor histórico compartido |
| User | Clasificar por empleado, relación comercial y tareas verificadas. No asumir que todos son técnicos o clientes |
| Dos cuentas de la misma persona | Confirmar identidad, elegir cuenta principal, resolver conflictos y revisar permisos requeridos sin acumulación automática |
| Identidad dudosa | Mantener pendiente de revisión sin fusionar ni exponer información |

Antes de transferir revisa turnos abiertos, cobros, carritos, órdenes, custodias, operaciones offline, invitaciones y pagos. No dupliques saldos ni reasignes operaciones cerradas. Transfiere pendientes con trazabilidad o concílialos antes del corte. Conserva un vínculo auditable entre cuentas. Revoca sesiones y tokens secundarios y desactiva la cuenta anterior solo después de comprobar el acceso sustituto. Nunca borres cuentas con historia.

Reejecutar el mismo lote no duplica relaciones ni movimientos. Simula un fallo parcial y prueba recuperación. Retira comparaciones antiguas y compatibilidad solo después de comprobar que las versiones activas del panel y Flutter funcionan con los nuevos permisos. Documenta reversión sin perder movimientos posteriores ni reactivar accesos indiscriminadamente.

**Aceptación.** Antes y después coinciden saldos, ventas, pagos, inventario e historial. No quedan autorizaciones dependientes de la cuenta compartida. Los conflictos sin resolver quedan identificados y fuera del lote.

## Entrega necesaria al finalizar cada fase

Mantén una bitácora en la documentación existente del proyecto o en `docs/accesos/avance.md`. No guardes datos personales, secretos ni credenciales. No marques como completado lo que no probaste.

1. Indica fase, objetivo, archivos reales modificados por repositorio y componentes reutilizados.
2. Actualiza la matriz de permisos con acción, rol, ámbito, condición, campo sensible, prueba positiva y prueba denegada. Registra decisiones sin confirmar y su efecto.
3. Ejecuta pruebas relevantes de Laravel, integraciones API, compilación web, análisis y pruebas Flutter cuando corresponda. Incluye una comprobación de acceso directo fuera del menú y otra con usuario multirrol. Reporta comandos, resultados y limitaciones.
4. Documenta migraciones, banderas si existen, compatibilidad móvil, datos de prueba ficticios, pasos manuales de verificación y reversión de la fase.
5. Resume qué puede hacer ahora el usuario, qué permanece igual, riesgos abiertos y siguiente fase habilitada. Termina con una instrucción breve para retomar en una nueva sesión. Detente sin iniciar otra fase.

