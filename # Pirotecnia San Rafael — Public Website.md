# Pirotecnia San Rafael — Public Website and Customer Portal

## 1. Objective

Redesign and extend the existing Pirotecnia San Rafael Laravel application into a fully integrated digital platform composed of:

- Public website.
- Corporate information website.
- Informational product catalog.
- Professional event service request platform.
- Public availability calendar.
- Event tracking portal.
- Authenticated customer portal.
- Administrative content management system (CMS).
- Website analytics dashboard.

The public website must become an extension of the existing business management system rather than an independent application with duplicated business entities.

## 2. Mandatory engineering instructions

Before writing or modifying code:

1. Read all applicable AGENTS.md files.
2. Discover and use relevant engineering skills available in `~/.agents`.
3. Follow `tejuinolabs-engineering-standards` if available.
4. Inspect the existing application architecture, database schema, routes, models, services, policies, authentication, frontend components, API endpoints and tests.
5. Identify reusable functionality and existing domain entities.
6. Document architectural decisions and implementation phases.
7. Identify potential regressions and migration risks.

Follow Clean Architecture, Clean Code, SOLID, separation of concerns, YAGNI and DRY principles.

Do not introduce unnecessary architectural abstractions.

Do not rewrite working modules without a justified technical reason.

Do not duplicate existing customers, products, quotations, events, contracts, payments or commercial operations.

Use the existing Laravel, Livewire, Alpine.js and Tailwind architecture where applicable. Verify the actual installed versions before implementation.

All user-facing content must use Mexican Spanish (`es-MX`).

Use the `America/Mexico_City` business timezone.

## 3. Corporate information

Seed the CMS with the following verified business information supplied by the business owner.

- Business name: Pirotecnia San Rafael.
- Founded: 2007.
- Business type: Family-owned business.
- Coverage: State of Colima, Mexico.
- General permit number: 2610.
- Activities: Manufacturing, commercialization and professional fireworks displays.
- Address: Autopista Guadalajara-Colima, km 137+600, Cuauhtémoc, Colima.
- Visitor parking: Available.
- Main establishment: Matriz.
- Temporary establishments: Seasonal semi-fixed locations.

### Business history

La historia de Pirotecnia San Rafael comenzó en 2007, con la ilusión de unos niños que, movidos por la curiosidad y las ganas de emprender, decidieron iniciar su propio negocio vendiendo dulces.

Con la llegada de la temporada decembrina, surgió una nueva idea: incorporar los tradicionales cuetitos, aquellos que durante generaciones han acompañado las celebraciones mexicanas.

Lo que comenzó como una pequeña aventura fue creciendo gracias al esfuerzo, la dedicación y el compromiso de la familia.

Con el paso de los años, aquella iniciativa se transformó en una empresa familiar colimense que ha incorporado nuevas tecnologías, profesionalizado sus servicios y fortalecido sus procesos de seguridad.

Actualmente, Pirotecnia San Rafael conserva la misma esencia con la que comenzó su historia: las ganas de crecer, el trabajo en familia y la ilusión de acompañar los grandes momentos de las personas.

Lo que comenzó como el sueño de unos niños, hoy es una empresa familiar que ilumina grandes momentos.

### Corporate differentiators

- Family-owned business established in 2007.
- Commitment to regulatory compliance.
- General permit number 2610.
- Certified technicians.
- Continuous professional training.
- Continuous technological improvement.
- Commitment to safety and professional service.

Require administrative verification before publishing regulatory claims, permits, certificates and recognitions.

Do not claim that any professional activity is completely risk-free.

### Mission

Crear experiencias memorables mediante espectáculos pirotécnicos profesionales, trabajando con responsabilidad, calidad, personal capacitado y un compromiso permanente con la seguridad y el cumplimiento normativo.

### Vision

Consolidarnos como una empresa referente en el estado de Colima por la calidad de nuestros servicios, la innovación tecnológica, la profesionalización de nuestro equipo y la confianza de nuestros clientes.

### Corporate values

- Seguridad.
- Familia.
- Innovación.
- Calidad.
- Confianza.
- Profesionalismo.

### Business hours

Regular schedule:

- 10:00 to 14:00.
- 16:00 to 19:00.

December schedule:

- 10:00 to 19:00.

Support configurable business days, seasonal schedules, special opening hours and temporary locations.

Official email addresses and regular operating days remain pending. Do not invent them or publish placeholders.

### Contact departments

- Eventos: 312 103 4666.
- Mayoreos: 312 309 4127.
- Juguetería: 312 176 9109.

### Social media

- Facebook: https://www.facebook.com/pirotecniasanrafae
- Instagram: https://www.instagram.com/pir0tecniasanrafael20225
- TikTok: https://www.tiktok.com/@pirosanrafael

Verify links before publishing.

### Brand identity

Use the existing official logo and design assets.

Known brand colors:

- #25387F
- #E40D81
- #F4A203

Validate additional brand colors against existing assets.

Do not replace the official logo with generated branding.

## 4. Public website

Create a modern, responsive, mobile-first public website.

Main navigation:

- Inicio.
- Nosotros.
- Servicios.
- Catálogo.
- Disponibilidad.
- Galería.
- Contacto.
- Consultar mi evento.
- Mi cuenta.

Homepage sections:

1. Hero section using authentic business photography or drone footage.
2. Corporate introduction.
3. Professional event services.
4. Availability calendar preview.
5. Company history.
6. Permits and professional qualifications.
7. Event gallery.
8. Authorized testimonials.
9. Collaborating institutions.
10. Frequently asked questions.
11. Establishment information.
12. Business hours and contact information.
13. Footer with legal and privacy information.

Support real photographs and videos instead of invented testimonials, fake recognitions or misleading stock imagery.

Include configurable navigation instructions, entrance photographs and a video explaining how to reach the establishment correctly.

Do not rely exclusively on third-party navigation directions.

## 5. Professional event services

Support the following event categories:

- Bodas.
- XV años.
- Bautizos.
- Graduaciones.
- Cumpleaños.
- Fiestas patronales.
- Eventos religiosos.
- Ferias.
- Eventos gubernamentales.
- Eventos empresariales.
- Conciertos y festividades.
- Eventos deportivos.
- Celebraciones privadas.

Support pre-established and personalized professional service proposals.

Do not advertise technical implementation details or provide instructions for handling regulated materials.

Communicate that event requests may be evaluated with three to four days of anticipation, but customers should request their preferred date as early as possible.

Do not guarantee availability based solely on anticipation.

## 6. Public availability calendar

Implement a public company-wide calendar displaying only an approximate availability status.

States:

- GREEN: Abierto a solicitudes.
- YELLOW: Disponibilidad limitada.
- RED: Consultar disponibilidad.
- GRAY: Fecha pasada.

Business rules:

- Calculate the automatic status using the number of confirmed events per date.
- Make thresholds configurable by administrators.
- Exclude cancelled events and pending requests from the initial calculation.
- Allow administrators to override any future date manually.
- Manual overrides take precedence.
- Allow restoring automatic calculation.
- Support unlimited future month navigation.
- Allow requests for every future date, including red dates.
- Allow selecting an alternative event date.
- Do not treat the selection of a date as a reservation.

Never expose internal event records, customer information, exact occupancy, event counts, employee availability or operational capacity through public endpoints.

Use a dedicated public availability response model.

Include accessible status labels; never rely on color alone.

## 7. Event requests

Allow guests and authenticated customers to submit professional event service requests.

Required fields:

- Full name.
- Phone number.
- Email address.
- Event type.
- Preferred date.
- State.
- Municipality.

Optional fields:

- Alternative date.
- Estimated time.
- Venue name.
- Number of guests.
- Approximate budget.
- Additional comments.
- Venue photographs.

Allow submissions even when the exact venue is unknown.

Authenticated customers must be able to reuse their existing contact information.

Generate a unique tracking reference.

Notify administrators through the administrative panel and existing mobile applications.

Do not automatically create a prospect or confirmed event.

Administrators manually assign requests to authorized staff.

Suggested lifecycle:

- Received.
- Pending assignment.
- Assigned.
- Under review.
- Quotation in progress.
- Quotation sent.
- Quotation accepted.
- Pending confirmation.
- Converted to event.
- Confirmed.
- Completed.
- Cancelled.
- Rejected.
- Expired.

Adapt this lifecycle to existing domain statuses rather than introducing conflicting enums.

Implement configurable request expiration.

Suggested initial expiration policy: seven days without activity, without exceeding the requested event date.

Preserve all expired requests and their history.

Do not automatically expire accepted quotations or confirmed events through the request-expiration process.

Allow authorized administrators to reactivate eligible expired requests.

## 8. Quotations and event confirmation

Reuse existing quotation, event, contract and payment modules.

Allow customers to:

- View their professional service quotations.
- Accept an eligible quotation.
- Review the event status.
- Request date, schedule or venue changes.
- Access authorized contracts.
- Evaluate completed services.

Acceptance of a quotation must not automatically confirm an event.

The standard event deposit is 30%.

Record the deposit through the existing event management workflow when creating the event.

Do not duplicate financial records or automatically mark payments as received.

Keep the rule requiring a received deposit before confirmation configurable or pending business approval.

## 9. Guest event tracking

Create a public tracking page.

Authentication flow:

1. Enter event tracking reference.
2. Enter the registered email address.
3. Request a temporary verification code.
4. Verify the code.
5. Establish a restricted temporary session.

Suggested OTP configuration:

- Six digits.
- Ten-minute expiration.
- Single use.
- Limited verification attempts.
- Resend cooldown.
- Rate limiting.

Store verification secrets securely.

Prevent account and event enumeration.

Never expose private event information or contracts using only a tracking reference.

A verified guest must only access the specific request or event associated with the temporary session.

Use protected document delivery with authorization checks.

## 10. Customer authentication

Support email and password authentication.

Allow public registration for general customers.

Commercial customer accounts with different classifications must be provisioned and authorized by administrators.

Reuse existing customer records.

Prevent customer duplication.

Implement secure identity verification before linking historical business records.

Never associate records solely because an unverified email address or phone number matches.

Support:

- Email verification.
- Password recovery.
- Session management.
- Profile management.
- Customer classification change requests.

Customers cannot modify their own classification.

Defer multi-user commercial accounts until their business rules are explicitly approved.

## 11. Customer portal

Implement a responsive authenticated dashboard.

Sections:

- Inicio.
- Mi perfil.
- Mis pedidos.
- Mis eventos.
- Mis solicitudes.
- Mis cotizaciones.
- Mis contratos.
- Estado de cuenta.
- Beneficios.
- Comunidad San Rafael.
- Notificaciones.

Customers may consult their own completed and active historical operations across existing establishments.

Exclude cancelled commercial operations.

Do not implement ticket or receipt downloads.

Do not implement commercial transaction clarification requests.

Support authorized access to the customer's existing:

- Account balances.
- Recorded payments.
- Installments.
- Historical financial movements.
- Credit and consignment records.

Provide read-only access to historical financial information.

Do not expose internal accounting information belonging to other customers.

Support past and future events, event change requests, quotation acceptance and contract downloads.

Do not implement private event photo or video galleries.

Allow customers to evaluate completed professional services.

## 12. Informational catalog

Reuse existing product entities and taxonomy when appropriate.

The catalog must support:

- Administrative publication controls.
- Product and category visibility.
- Approved descriptions and photographs.
- Seasonal activation.
- Permanent activation when enabled.
- Draft and published states.
- Publication audit history.

Do not create duplicate inventory records.

Do not expose internal costs, stock levels, supplier information or operational details.

Keep regulated-product content informational and subject to administrative and compliance review.

Do not introduce direct purchasing, checkout, acquisition workflows or targeted purchase incentives for regulated pyrotechnic products.

Keep customer classification and access permissions reusable for authorized existing business records and eligible non-regulated offerings.

## 13. Customer benefits and loyalty

Implement a configurable loyalty framework named "Comunidad San Rafael".

Proposed recognition levels:

- Miembro.
- Distinguido.
- Embajador.

Base recognition on customer relationship history, eligible professional services and customer engagement.

Keep loyalty levels independent from commercial customer classifications.

Support:

- Configurable recognition criteria.
- Administrative approval.
- Individual customer recognition.
- Eligible service-related benefits.
- Start and expiration dates.
- Notification preferences.
- Audit history.

Do not create incentives for acquiring regulated pyrotechnic products.

Avoid hardcoded thresholds or irreversible loyalty rules.

## 14. Notifications

Implement persistent in-app notifications.

Customer notification types:

- New quotation available.
- Contract available.
- Event status changed.
- Upcoming event reminder.
- Event change request updated.
- Authorized benefit available.
- General announcement.

Administrative notification types:

- New event request.
- Quotation accepted.
- Event modification requested.
- Customer classification change requested.
- Customer evaluation received.

Reuse existing mobile push notification infrastructure when available.

Support read/unread status and links to authorized resources.

Do not send private data through notification payloads.

Keep transactional verification and password recovery emails separate from regular in-app notifications.

## 15. Administrative website CMS

Create an administrative module named "Sitio web".

Only authorized administrators may publish or modify public content.

Sections:

- Identidad corporativa.
- Página principal.
- Historia, misión, visión y valores.
- Servicios.
- Catálogo informativo.
- Temporadas y horarios.
- Disponibilidad.
- Galería.
- Testimonios.
- Permisos y certificaciones.
- Colaboradores.
- Establecimientos.
- Redes sociales y contactos.
- Preguntas frecuentes.
- SEO.
- Analytics.
- Auditoría.

Support draft, published and unpublished content where appropriate.

Support scheduled publication, expiration dates, ordering, previews and media management.

Record who created, modified, approved and published each content item.

Allow publishing the following collaborating institutions after authorization:

- Municipio de Comala.
- Municipio de Cuauhtémoc.

Do not imply government endorsement.

Do not use institutional logos without appropriate authorization.

## 16. Analytics

Prepare Google Analytics 4 integration.

The business does not currently have a GA4 property.

Make the measurement ID configurable.

Analytics must remain disabled until valid configuration and applicable privacy requirements are satisfied.

Track appropriate anonymous website interactions:

- Page views.
- Availability calendar views.
- Professional service request starts.
- Professional service request submissions.
- Registration completion.
- Service information views.
- Contact interactions.

Provide internal administrative metrics for:

- Event requests received.
- Request-to-quotation conversion.
- Quotation acceptance.
- Confirmed events originating from the website.
- Customer registrations.
- Customer satisfaction.
- Traffic trends when analytics data is available.

Never send customer emails, phone numbers, names, tracking references, contracts, payment information or other personally identifiable information to Google Analytics.

Do not generate fake analytics data in production.

## 17. UX and UI

Design a consistent public website and customer portal using the official brand identity.

Requirements:

- Mobile-first.
- Responsive desktop, tablet and mobile layouts.
- Accessible typography.
- WCAG 2.2 AA as a design target.
- Keyboard navigation.
- Visible focus states.
- Accessible form validation.
- Appropriate loading states.
- Skeleton screens where useful.
- Empty states.
- Error recovery.
- Optimized image and video delivery.
- Progressive enhancement.
- Consistent reusable components.

Keep the event request experience simple.

Avoid unnecessary registration steps.

Avoid excessive animations, visual clutter and oversized navigation.

## 18. SEO

Implement:

- Configurable page titles and descriptions.
- Canonical URLs.
- Open Graph metadata.
- XML sitemap.
- Robots directives.
- Accurate structured business information.
- Semantic HTML.
- Descriptive URLs.
- Image alternative text.

Prevent indexing of customer dashboards, verification pages, private documents and administrative routes.

## 19. Security and privacy

Enforce authorization on every private resource.

Review potential IDOR vulnerabilities.

Use explicit authorization policies, server-side validation, rate limiting and CSRF protection.

Validate uploaded files and protect private storage.

Do not expose internal database entities directly through public endpoints.

Protect financial records, contracts and personal information.

Use audit logs for important administrative actions.

Prevent duplicated operations caused by retries or concurrent requests.

Require idempotency where applicable.

Implement privacy notices and consent management as required.

Avoid logging verification codes, passwords or sensitive customer information.

## 20. Automated testing

Implement relevant unit, feature, integration and browser tests.

Cover at minimum:

- Public website rendering.
- Content publication permissions.
- Seasonal catalog visibility.
- Automatic availability calculation.
- Manual availability overrides.
- Cancellation affecting availability.
- Requests for red dates.
- Alternative dates.
- Request expiration.
- Event request assignment.
- Duplicate submission prevention.
- OTP verification and expiration.
- Unauthorized contract access.
- Customer registration.
- Existing customer account linking.
- Customer data isolation.
- Quotation acceptance.
- Deposit recording without duplication.
- Event change requests.
- Notification delivery.
- Analytics disabled without configuration.
- Responsive layouts.
- Existing module regression tests.

Do not mark a feature complete unless its acceptance criteria are satisfied and the relevant tests have passed.

## 21. Documentation

Create or update documentation following the existing repository conventions.

Include:

- Functional requirements.
- Use cases.
- Business rules.
- Architectural decisions.
- Database changes.
- Permissions matrix.
- API contracts.
- Deployment requirements.
- Test results.
- Known limitations.

Generate Mermaid diagrams for:

- Public website navigation.
- Customer portal navigation.
- Administrative CMS navigation.
- Event request lifecycle.
- Guest verification sequence.
- Customer registration and account linking.
- Availability calculation.
- Notification architecture.
- Relevant entity relationships.

## 22. Implementation phases

Phase 0: Repository audit, requirements reconciliation, architecture review and implementation plan.

Phase 1: CMS foundation, corporate information and public website redesign.

Phase 2: Public availability calendar and event requests.

Phase 3: Administrative request processing, quotations and event integration.

Phase 4: Secure guest tracking and document access.

Phase 5: Customer authentication, identity verification and account linking.

Phase 6: Customer dashboard and historical business information.

Phase 7: Notification center and customer recognition framework.

Phase 8: Informational catalog publication management.

Phase 9: Analytics, SEO, accessibility and performance optimization.

Phase 10: Security review, regression testing and final documentation.

Implement incrementally.

Keep the application functional after each phase.

Use backward-compatible migrations whenever possible.

Do not delete existing business data.

For unresolved business decisions, use documented configurable defaults or leave the feature explicitly pending approval.

Begin by auditing the repository and producing a gap analysis. Then proceed with the implementation in dependency order, reusing existing functionality whenever possible.

The final implementation report must clearly distinguish:

- Existing functionality reused.
- New functionality implemented.
- Existing functionality modified.
- Tests executed and results.
- Pending business decisions.
- Deployment and configuration requirements.
- Known limitations.

Do not merely generate mockups or documentation. Deliver working, integrated, tested functionality within the existing application.
