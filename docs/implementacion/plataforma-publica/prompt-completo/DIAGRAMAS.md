# Diagramas — sitio, portal y administración

La información operativa permanece en sus entidades existentes. Los enlaces de acceso y las publicaciones revisadas no sustituyen clientes, eventos, precios ni movimientos financieros.

## Navegación pública

```mermaid
flowchart TD
  Inicio[Inicio institucional] --> Nosotros[Historia, misión y valores publicados]
  Inicio --> Servicios[Servicios profesionales]
  Inicio --> Catalogo[Catálogo informativo revisado]
  Inicio --> Fechas[Disponibilidad agregada]
  Inicio --> Galeria[Medios propios autorizados]
  Inicio --> Contacto[Contacto y establecimientos publicados]
  Inicio --> Seguimiento[Consultar mi evento]
  Inicio --> Cuenta[Mi cuenta]
  Servicios --> Solicitar[Solicitud profesional]
  Fechas --> Solicitar
  Contacto --> WhatsApp[WhatsApp del departamento]
  Inicio --> Legales[Documentos revisados]
```

## Navegación del portal

```mermaid
flowchart TD
  Login[Sesión activa] --> Cuenta[Mi cuenta]
  Cuenta --> Inicio[Inicio]
  Cuenta --> Perfil[Perfil y preferencias]
  Cuenta --> Pedidos[Pedidos propios]
  Cuenta --> Eventos[Eventos autorizados]
  Cuenta --> Solicitudes[Solicitudes propias]
  Cuenta --> Cotizaciones[Propuestas revisadas]
  Cuenta --> Contratos[Contratos autorizados]
  Cuenta --> Estado[Estado de cuenta de lectura]
  Cuenta --> Beneficios[Reconocimientos vigentes]
  Cuenta --> Comunidad[Comunidad y novedades aprobadas]
  Cuenta --> Notificaciones[Bandeja propia]
  Eventos --> Cambio[Solicitar cambio autorizado]
  Eventos --> Evaluacion[Evaluar servicio finalizado]
  Cotizaciones --> Aceptar[Aceptación independiente de confirmación]
  Perfil --> Clasificacion[Solicitar revisión de clasificación]
  Estado --> Ledger[Movimientos canónicos propios]
```

## Navegación administrativa

```mermaid
flowchart LR
  Panel[Panel autorizado] --> CMS[Editor del sitio]
  CMS --> Identidad[Identidad y portada]
  CMS --> Institucional[Historia, servicios y colaboradores]
  CMS --> Medios[Galería e indicaciones]
  CMS --> Temporadas[Horarios y establecimientos]
  CMS --> Publicacion[Borrador, revisión, aprobación y publicación]
  Publicacion --> Programar[Programación, vigencia y versiones]
  Panel --> Plataforma[Solicitudes del sitio]
  Plataforma --> Solicitudes[Asignación, cliente y Event existente]
  Plataforma --> Acciones[Cambios, clasificación y evaluaciones]
  Plataforma --> Accesos[Concesiones y revocaciones]
  Plataforma --> Calendario[Excepciones de disponibilidad]
  Plataforma --> Catalogo[Publicaciones de productos]
  Plataforma --> Comunidad[Reconocimientos individuales]
  Plataforma --> Ajustes[Umbrales, anticipo y analítica]
  Plataforma --> Metricas[Estadísticas agregadas]
```

## Ciclo de solicitud profesional

```mermaid
stateDiagram-v2
  [*] --> Recibida: UUID y consentimiento válidos
  Recibida --> Asignada: responsable autorizado
  Asignada --> EnRevision
  EnRevision --> Propuesta: vincular Event existente
  Propuesta --> Enviada: revisión financiera y publicación
  Enviada --> Aceptada: cliente autorizado y huella vigente
  Aceptada --> PendienteConfirmacion
  PendienteConfirmacion --> Confirmada: transición operativa canónica
  Confirmada --> Finalizada: cierre operativo canónico
  Recibida --> Vencida: inactividad y fecha límite
  Asignada --> Vencida
  EnRevision --> Vencida
  Enviada --> Vencida: sin aceptación
  Vencida --> EnRevision: reactivación autorizada elegible
  EnRevision --> Rechazada
  Confirmada --> Cancelada: cancelación canónica
```

Los estados administrativos no crean transiciones operativas. Una aceptación o un Event confirmado impiden el vencimiento automático. Se mantiene el historial de las solicitudes rechazadas/canceladas/vencidas.

## Verificación como invitado

```mermaid
sequenceDiagram
  actor Visitante
  participant Web as Sesión web
  participant OTP as WebsiteVerification
  participant BD as Base privada
  participant Cola as Cola y correo real
  Visitante->>Web: Referencia y correo
  Web->>OTP: Solicitar desafío
  OTP->>BD: Bloquear límite por identidad y validar coincidencia
  OTP->>BD: Guardar HMAC, vigencia y envelope cifrado
  OTP-->>Web: Identificador opaco, respuesta genérica
  OTP->>Cola: ID después del commit, solo si corresponde
  Cola-->>Visitante: Código de seis dígitos
  Cola->>BD: Eliminar envelope tras entrega
  Visitante->>Web: Código
  Web->>OTP: Validar propósito, vigencia, intentos y uso
  OTP->>BD: Consumir una vez bajo bloqueo
  OTP-->>Web: Solicitud verificada
  Web->>Web: Regenerar sesión y limitar acceso a 30 minutos
  Visitante->>Web: Consultar información o contrato
  Web->>BD: Revalidar solicitud, correo y concesión de documento
  Web-->>Visitante: Solo proyección autorizada
```

## Registro y vinculación

```mermaid
flowchart TD
  Registro[Registro general con consentimiento] --> Validar[Validar e impedir campos de privilegios]
  Validar --> Cuenta[User con rol general sin permisos ERP]
  Cuenta --> Correo[OTP de verificación del correo]
  Correo --> Verificado{Código válido}
  Verificado -->|No| Reintento[Límites, vencimiento y reenvío]
  Verificado -->|Sí| Coincide{Cliente histórico coincidente}
  Coincide -->|Sí| Revision[Pendiente de identidad y vínculo administrativo]
  Coincide -->|No| Tipo{Tipo público real configurado}
  Tipo -->|Sí| Nuevo[Crear cliente general canónico]
  Tipo -->|No| Configurar[Pendiente de configuración administrativa]
  Revision --> Concesion[Vínculo explícito y revocable]
  Nuevo --> Concesion
  Concesion --> Portal[Portal con información propia]
  Portal --> Evento[Concesión independiente de eventos]
```

## Cálculo de disponibilidad

```mermaid
flowchart TD
  Fecha[Fecha del calendario] --> Pasada{Anterior al día de México}
  Pasada -->|Sí| Gris[Gris, sin solicitud]
  Pasada -->|No| Manual{Excepción manual vigente}
  Manual -->|Sí| Revisado[Estado revisado prioritario]
  Manual -->|No| Contar[Contar Event confirmados por fecha]
  Contar --> Umbrales[Aplicar umbrales configurados]
  Umbrales --> Estado[Verde, amarillo o rojo]
  Revisado --> Seguro[Publicar solo fecha, color y etiqueta]
  Estado --> Seguro
  Seguro --> Solicitar[Permitir consultar cualquier fecha futura]
  Solicitar --> Revisión[Revisión independiente, sin reserva]
```

## Arquitectura de notificaciones

```mermaid
flowchart LR
  Solicitud[Recepción y revisión de solicitud] --> Avisos[WebsiteNotifications]
  Propuesta[Publicación y aceptación] --> Avisos
  Cambios[Cambio, clasificación y evaluación] --> Avisos
  Event[Event canónico] --> Poll[Detección de transiciones y recordatorios]
  Poll --> Avisos
  CMS[Comunidad aprobada y vigente] --> Preferencias[Consentimiento de novedades]
  Preferencias --> Avisos
  Reconocimiento[Reconocimiento autorizado] --> Avisos
  Avisos --> Inbox[Tabla notifications existente]
  Avisos --> Idempotencia[Clave estable por destinatario y hecho]
  Inbox --> Portal[Lectura de notificaciones propias]
  Idempotencia --> Job[Cola después del commit]
  Job --> Firebase[Firebase existente, payload genérico]
  Firebase --> Movil[Aplicación existente]
```

Los permisos efectivos se evalúan en el servidor. El push no contiene nombres, lugares, teléfonos, importes ni documentos. El canal operativo requiere configuración y prueba real de entrega.

## Clases y relaciones relevantes

```mermaid
classDiagram
  WebsitePlatformController --> WebsitePlatformService
  WebsitePlatformAdminController --> WebsitePlatformService
  WebsitePlatformAdminController --> WebsiteCustomerActions
  WebsitePlatformService --> WebsiteEventRequest
  WebsitePlatformService --> WebsiteRequestLifecycle
  WebsitePlatformService --> WebsiteNotifications
  GuestEventController --> WebsiteVerification
  WebsiteIdentityController --> WebsiteIdentity
  WebsiteIdentityController --> WebsiteVerification
  WebsiteCustomerController --> WebsiteCustomerRead
  WebsiteCustomerController --> WebsiteCustomerActions
  WebsiteCustomerRead --> StatementService
  WebsiteCustomerActions --> AdminEventService
  WebsiteCustomerActions --> PosCustomerService
  WebsiteCustomerActions --> Event
  WebsiteCustomerActions --> WebsiteCustomerAction
  WebsiteContentService --> WebsiteContent
  WebsiteContent --> WebsiteRevision
  WebsiteScheduledPublication --> WebsiteContentService
  PublicWebsiteService --> WebsiteRevision
  PublicAvailability --> Event
  PublicAvailability --> WebsiteSettings
  WebsiteCommunity --> WebsiteSettings
  WebsiteCommunity --> WebsiteNotifications
  WebsiteEventRequest --> User
  WebsiteEventRequest --> Client
  WebsiteEventRequest --> Event
  WebsiteCustomerAction --> Event
  Client --> WebsiteCustomerLink
  WebsiteCustomerLink --> User
  Client --> WebsiteEventAccess
  WebsiteEventAccess --> Event
```

WebsiteCustomerLink y WebsiteEventAccess representan relaciones persistidas; no se agregaron clases de dominio Eloquent duplicadas para ellas. Las publicaciones son proyecciones de Event, no cotizaciones financieras independientes. El estado técnico de notificaciones no gobierna el estado del Event.

## Casos de uso y autorización

```mermaid
flowchart LR
  Visitante((Visitante)) --> Publico[Consultar contenido y disponibilidad]
  Visitante --> Enviar[Solicitar servicio profesional]
  Visitante --> OTP[Verificar consulta temporal]
  Cliente((Cliente autenticado)) --> Propio[Consultar historia, eventos y saldos propios]
  Cliente --> Aceptacion[Aceptar propuesta vigente]
  Cliente --> SolicitarCambio[Solicitar cambio o clasificación]
  Cliente --> Evaluar[Evaluar servicio finalizado]
  Personal((Personal autorizado)) --> Atender[Asignar y revisar solicitudes]
  Personal --> PublicarPropuesta[Publicar propuesta existente revisada]
  Personal --> RevisarCambio[Aplicar cambio mediante servicio canónico]
  Admin((Administrador autorizado)) --> Editorial[Aprobar y publicar contenido]
  Admin --> Conceder[Verificar identidad y conceder acceso]
  Admin --> Configurar[Configurar calendario, catálogo y analítica]
  Admin --> Reconocer[Autorizar reconocimiento de servicios]
  Finanzas((Personal financiero autorizado)) --> Anticipo[Registrar anticipo mediante flujo existente]
```
