# Hallazgos

La auditoría es de baseline, no de un diff ni una certificación exhaustiva. Las severidades describen impacto; P0–P3 indican fase de remediación, no son equivalencias automáticas. Los tiempos son estimaciones de ingeniería, no mediciones.

| ID | Severidad | Evidencia | Hallazgo | Fase |
|---|---|---|---|---|
| [EA-001](#ea-001) | HIGH | CONFIRMED | La elegibilidad promocional omite clasificación y revisión documental | P0 |
| [EA-002](#ea-002) | HIGH | CONFIRMED | El motor ignora los artículos específicos de cada campaña | P0 |
| [EA-003](#ea-003) | HIGH | CONFIRMED | WhatsApp desactiva la verificación del certificado TLS | P0 |
| [EA-018](#ea-018) | HIGH | CONFIRMED | Recuperar la contraseña no revoca los tokens Passport previos | P0 |
| [EA-004](#ea-004) | MEDIUM | CONFIRMED | El historial promocional suma revisiones antiguas de una venta | P1 |
| [EA-005](#ea-005) | MEDIUM | CONFIRMED | El detalle móvil v2 conserva importes incompatibles con el resumen moderno | P1 |
| [EA-006](#ea-006) | MEDIUM | CONFIRMED | El escáner declara elegible cualquier producto | P1 |
| [EA-007](#ea-007) | MEDIUM | CONFIRMED | El recordatorio se marca enviado aunque el transporte falle | P1 |
| [EA-008](#ea-008) | MEDIUM | CONFIRMED | Los accesos web y API internos no limitan intentos de contraseña | P1 |
| [EA-009](#ea-009) | MEDIUM | CONFIRMED | La publicación de ofertas no revalida productos elegibles | P1 |
| [EA-010](#ea-010) | MEDIUM | CONFIRMED | La agregación de partidas repite búsquedas lineales | P2 |
| [EA-011](#ea-011) | MEDIUM | CONFIRMED | El reporte de remuneraciones carga el historial antes de filtrar | P1 |
| [EA-012](#ea-012) | MEDIUM | POTENTIAL | El tiempo de reserva de cola puede vencer antes del job de reindexación | P1 |
| [EA-013](#ea-013) | MEDIUM | CONFIRMED | Las consultas legacy ocultan excepciones como ausencia de datos | P2 |
| [EA-014](#ea-014) | MEDIUM | CONFIRMED | El editor de promociones consulta reportes que no presenta | P2 |
| [EA-015](#ea-015) | MEDIUM | CONFIRMED | Cambiar visibilidad pública marca el artículo como no regulado | P1 |
| [EA-019](#ea-019) | MEDIUM | CONFIRMED | La importación CSV valida un grafo distinto del que persiste | P1 |
| [EA-016](#ea-016) | LOW | CONFIRMED | Una prueba del escáner cambia el resultado sin cambiar la condición | P2 |
| [EA-017](#ea-017) | LOW | CONFIRMED | La captura inteligente hidrata candidatos antes de quedarse con cinco | P3 |

## EA-001

**La elegibilidad promocional omite clasificación y revisión documental**

- Categoría: Correctitud / reglas de negocio.
- Severidad: **HIGH**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Services/Promotions/PromotionEligibilityService.php:41](../../../app/Services/Promotions/PromotionEligibilityService.php#L41), líneas 41–43.
- Reglas: CORE-CODE-004; CORE-DONE-001.

```php
    public function eligibleProducts(array $ids)
    {
        return Product::query()->whereIn('products.id', $ids)->where('products.active', true)->where('products.is_sellable', true)->select('products.*')->get()->keyBy('id');
```

**Evidencia y escenario:** Un producto activo y vendible pierde su clasificación no regulada o requiere revisión documental. La consulta sigue devolviéndolo como elegible y evaluate() lo incluye en el descuento.

**Consecuencia:** Se concede un beneficio contrario al contrato documentado. No se infiere infracción legal ni autorización de transporte.

**Solución mínima:** Restituir una consulta compartida de elegibilidad que compruebe clasificación explícita, actividad, venta y revisión documental; revisar campañas ya admitidas antes de reconstruir proyecciones.

**Verificación propuesta:** Probar clasificación ausente, regulada, pendiente documental y reclasificación tras publicar. La prueba existente de exclusión falla: recibe 100 centavos cuando espera 0.

**Riesgo de implementación:** Medio: puede retirar beneficios actualmente concedidos; confirmar el contrato con el responsable de negocio. **Esfuerzo estimado:** 0.5–1.5 días. **Prioridad:** P0.

Referencias relacionadas: `docs/promociones/IMPLEMENTACION.md:18,78; tests/Feature/DynamicPromotionsTest.php:138-149; app/Services/Promotions/PromotionEligibilityService.php:115-121`.


## EA-002

**El motor ignora los artículos específicos de cada campaña**

- Categoría: Correctitud / alcance de descuentos.
- Severidad: **HIGH**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Services/Promotions/PromotionEligibilityService.php:113](../../../app/Services/Promotions/PromotionEligibilityService.php#L113), líneas 113–121.
- Reglas: CORE-DATA-001; CORE-CODE-004.

```php
            $eligibleAmountByLine = [];
            $acquisitionCostByLine = [];
            foreach ($lines as $lineIndex => $cartLine) {
                $product = $eligibleProductsById[$cartLine['product_id']] ?? null;
                if (! $product || $remainingAmountByLine[$lineIndex] <= 0) {
                    continue;
                }
                $eligibleAmountByLine[$lineIndex] = $remainingAmountByLine[$lineIndex];
                $acquisitionCostByLine[$lineIndex] = $cartLine['cost_cents'] ?? null;
```

**Evidencia y escenario:** Una campaña persistida contiene product_ids=[A] y el carrito contiene B, activo y vendible. El motor consulta la elegibilidad general del carrito, pero no intersecta con los IDs de la campaña.

**Consecuencia:** B puede recibir descuento y aportar al mínimo de compra sin pertenecer al alcance de la campaña.

**Solución mínima:** Definir explícitamente la semántica de product_ids ausente/vacío y respetar el alcance histórico. Alinear editor, validación y motor; conservar contratos existentes durante la transición.

**Verificación propuesta:** Campaña para A, carrito A+B y carrito solo B; únicamente A aporta al subtotal y descuento. Editar la campaña no amplía su alcance.

**Riesgo de implementación:** Medio/alto: inspeccionar campañas históricas y acordar si se permiten campañas globales. No asumir que campo ausente significa todos. **Esfuerzo estimado:** 1–2 días. **Prioridad:** P0.

Referencias relacionadas: `app/Services/Promotions/PromotionConfiguration.php:23-39,63,78-80; resources/views/panel/promotions/partials/editor.blade.php:44-65; docs/promociones/IMPLEMENTACION.md:20`.


## EA-003

**WhatsApp desactiva la verificación del certificado TLS**

- Categoría: Seguridad / transporte.
- Severidad: **HIGH**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Helper/Whatsapp.php:125](../../../app/Helper/Whatsapp.php#L125), líneas 125–128.
- Reglas: CORE-SEC-003.

```php
        $response = CurlHelper::post($this->baseUrl, $data, [
            "Authorization: Bearer $this->bearerToken",
            'Content-Type: application/json',
        ], false);
```

**Evidencia y escenario:** El envío pasa false como verifySsl y CurlHelper lo asigna a CURLOPT_SSL_VERIFYPEER. Un interceptor con control de red y un certificado no confiable puede recibir la solicitud.

**Consecuencia:** Exposición potencial del bearer del proveedor y datos del evento. El control inseguro está confirmado; no se realizó explotación ni se verificó exposición real.

**Solución mínima:** Conservar validación TLS; corregir CA/configuración del entorno si el certificado falla. Mantener credenciales fuera de logs y errores.

**Verificación propuesta:** Transporte local con certificado inválido: debe fallar sin aceptar el certificado; no usar credenciales reales ni infraestructura externa.

**Riesgo de implementación:** Bajo si las CA están bien configuradas; probar entrega en un entorno de integración antes del despliegue. **Esfuerzo estimado:** 0.25–0.5 días. **Prioridad:** P0.

Referencias relacionadas: `app/Helper/CurlHelper.php:42-56; app/Jobs/SendReminder.php:103-140`.


## EA-018

**Recuperar la contraseña no revoca los tokens Passport previos**

- Categoría: Seguridad / recuperación de identidad.
- Severidad: **HIGH**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Http/Controllers/Website/WebsiteIdentityController.php:91](../../../app/Http/Controllers/Website/WebsiteIdentityController.php#L91), líneas 91–95.
- Reglas: CORE-SEC-001; CORE-SEC-003.

```php
        $data = $request->validate(['token' => ['required', 'string', 'max:255'], 'email' => ['required', 'email:rfc'], 'password' => ['required', 'string', 'min:12', 'max:200', 'confirmed']]);
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        });
```

**Evidencia y escenario:** El propietario recupera una cuenta que ya tiene un bearer API sustraído. El callback de Password::reset cambia la contraseña y borra sesiones web, pero no revoca access tokens ni refresh tokens Passport.

**Consecuencia:** Un bearer anterior puede mantener acceso operativo hasta caducar o revocarse por otra vía. La persistencia está confirmada en el código; no se emitieron tokens reales ni se probó una cuenta de producción.

**Solución mínima:** Compartir la invalidación de credenciales al recuperar contraseña, incluyendo access/refresh tokens y sesiones, con una operación atómica y pruebas del broker.

**Verificación propuesta:** Crear credenciales sintéticas, recuperar contraseña, comprobar rechazo del bearer y refresh anteriores y éxito del nuevo login.

**Riesgo de implementación:** Medio: los dispositivos móviles deben volver a iniciar sesión; coordinar UX y compatibilidad. **Esfuerzo estimado:** 0.5–1 día. **Prioridad:** P0.

Referencias relacionadas: `config/auth.php:43-46,97-103; app/Http/Controllers/API/UserController.php:25-45; routes/web.php:67-70; app/Models/User.php`.


## EA-004

**El historial promocional suma revisiones antiguas de una venta**

- Categoría: Integridad de datos / promociones.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Services/Promotions/PromotionRedemptionService.php:33](../../../app/Services/Promotions/PromotionRedemptionService.php#L33), líneas 33–35.
- Reglas: CORE-DATA-001; CORE-DATA-002.

```php
        $lines = DB::table('operational_sale_items')->where('sale_id', $saleId)->get();
        $eligible = app(PromotionEligibilityService::class)->eligibleProducts($lines->pluck('product_id')->all());
        $total = $lines->whereIn('product_id', $eligible->keys())->sum(fn ($l) => \App\Services\Commercial\Fixed::parse((string) $l->subtotal));
```

**Evidencia y escenario:** Una venta de $100 se corrige a $80 conservando sus partidas anteriores. purchase(), también usado por rebuild(), consulta todas las revisiones de operational_sale_items.

**Consecuencia:** El importe elegible puede quedar en $180. Una revisión antigua también puede mantener una compra elegible cuando los artículos actuales ya no lo son. No duplica el número de ventas por sí mismo.

**Solución mínima:** Consultar únicamente la revisión sales.edit_revision, reutilizando SaleService::items(); refrescar la proyección al corregir y reconstruir después de validar.

**Verificación propuesta:** Corregir dos veces una venta; reconstruir y comprobar importe y elegibilidad de la revisión actual, sin duplicar compras.

**Riesgo de implementación:** Medio: la proyección derivada debe reconstruirse de forma controlada. **Esfuerzo estimado:** 0.5–1 día. **Prioridad:** P1.

Referencias relacionadas: `app/Services/Cashier/SaleCorrectionService.php:100-114; app/Services/Inventory/SaleService.php:98,196-198`.


## EA-005

**El detalle móvil v2 conserva importes incompatibles con el resumen moderno**

- Categoría: Integridad monetaria / compatibilidad API.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Application/Employees/Dashboard/DTO/EventDetailsData.php:22](../../../app/Application/Employees/Dashboard/DTO/EventDetailsData.php#L22), líneas 22–30.
- Reglas: CORE-DATA-001; CORE-API-001; LAR-SEC-001.

```php
        public float $discount,
        public int $advance,
        public int $travelExpenses,
        public int $price,
        public string $notes,
        public string $reminderSendDate,
        public string $reminderSend,
        public int $fullPrice,
        public int $balance,
```

**Evidencia y escenario:** La ruta GET /api/v2/event/{id} serializa price/fullPrice/balance como int a partir de la entidad legacy. Sus cálculos suman precios de catálogo sin reproducir el precio negociado y los snapshots/cantidades modernos.

**Consecuencia:** Se pierden centavos o se devuelven valores distintos de collection_summary en la misma respuesta. El uso concreto de esos campos por cada versión móvil no se verificó.

**Solución mínima:** Compartir una proyección monetaria autorizada, con migración/versionado de los campos legacy y pruebas de compatibilidad. No cambiar tipos de una API consumida sin acordar transición.

**Verificación propuesta:** Evento con centavos, precio negociado, varios paquetes y cambio de catálogo posterior: verificar todos los importes y el contrato móvil acordado.

**Riesgo de implementación:** Alto: existen consumidores móviles potenciales. **Esfuerzo estimado:** 1–3 días más coordinación móvil. **Prioridad:** P1.

Referencias relacionadas: `app/Presentation/Http/Routes/api.php:18; app/Presentation/Http/Controllers/API/EventController.php:12-23; app/Domain/Employees/Dashboard/Entities/Event.php:55-89; app/Services/Events/EventCollectionSummary.php:10-40`.


## EA-006

**El escáner declara elegible cualquier producto**

- Categoría: Correctitud / clasificación.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Services/Inventory/ScannerCartEligibility.php:7](../../../app/Services/Inventory/ScannerCartEligibility.php#L7), líneas 7–13.
- Reglas: CORE-CODE-001; CORE-CODE-004; CORE-DONE-001.

```php
/** Explicit catalog classification. Never infer non-pyrotechnic status from a name or sales group. */
class ScannerCartEligibility
{
    public function allows(Product $product): bool
    {
        $root = $product->catalog_parent_id ? Product::find($product->catalog_parent_id) : $product;
        return true;
```

**Evidencia y escenario:** allows() devuelve true para cualquier producto. ProductIdentificationController usa ese resultado y además devuelve requires_review=false aunque la ficha pueda requerir revisión.

**Consecuencia:** La identificación informa aptitud para carrito sin evaluar la política descrita por el comentario y las pruebas. No demuestra que se omitan todos los controles posteriores de venta o entrega.

**Solución mínima:** Restituir la política explícita de clasificación y proyectar requires_review desde el estado autorizado del catálogo. Confirmar reglas y hacer coherentes las pruebas antes de modificar el comportamiento.

**Verificación propuesta:** Producto inactivo, no vendible, documental y sin clasificación: revisar identificación y carrito. Tres pruebas de identificación y una del escáner fallan en la suite.

**Riesgo de implementación:** Medio: afecta experiencia POS y contratos de identificación. **Esfuerzo estimado:** 0.5–1 día. **Prioridad:** P1.

Referencias relacionadas: `app/Http/Controllers/API/ProductIdentificationController.php:40-46; tests/Feature/Authorization/ProductIdentificationTest.php:45,58,79; tests/Feature/Authorization/PosCameraScannerTest.php:44-52`.


## EA-007

**El recordatorio se marca enviado aunque el transporte falle**

- Categoría: Errores / observabilidad / entrega.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Jobs/SendReminder.php:134](../../../app/Jobs/SendReminder.php#L134), líneas 134–140.
- Reglas: CORE-ERR-002; CORE-API-002; CORE-OBS-001.

```php
                        ->addComponent(WhatsappComponent::buttonComponent()
                            ->setSubType('url')
                            ->setIndex('0')
                            ->addParameter('text', "$event->id", null))
                        ->send();

                    $event->employees()->updateExistingPivot($employee->id, ['is_send_message' => 1]);
```

**Evidencia y escenario:** CurlHelper devuelve curl_error como una respuesta normal y no valida el HTTP status; el job ignora el resultado y actualiza is_send_message=1. Además Whatsapp anuncia JSON, pero CurlHelper codifica el cuerpo con http_build_query().

**Consecuencia:** Un timeout o respuesta 401/429/500 puede suprimir reintentos y dejar un aviso sin entregar; el cuerpo no coincide con el Content-Type declarado. No se probó el proveedor real.

**Solución mínima:** Adaptador con resultado de transporte inequívoco y cuerpo JSON; actualizar estado solo tras éxito confirmado, registrar categoría/ID sin bearer ni payload y definir entrega incierta/reintentos acotados.

**Verificación propuesta:** Simular error de conexión, rechazo HTTP y éxito; verificar cuerpo JSON, estado pendiente en fallo y prevención de duplicados al reintentar.

**Riesgo de implementación:** Medio: un envío remoto aceptado con respuesta perdida requiere política de duplicados. **Esfuerzo estimado:** 1–2 días. **Prioridad:** P1.

Referencias relacionadas: `app/Helper/CurlHelper.php:42-61; app/Helper/Whatsapp.php:125-128`.


## EA-008

**Los accesos web y API internos no limitan intentos de contraseña**

- Categoría: Seguridad / autenticación.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [routes/web.php:77](../../../routes/web.php#L77), líneas 77–81.
- Reglas: CORE-SEC-001; CORE-SEC-003.

```php
// Auth
Route::get('/login', [AuthController::class, 'login'])->name('login');
Route::post('/login', [AuthController::class, 'loginSubmit'])->name('login.submit');
Route::get('/register', [AuthController::class, 'register'])->name('register');
Route::post('/register', [AuthController::class, 'registerSubmit'])->name('register.submit');
```

**Evidencia y escenario:** POST /login, /api/login y /api/v2/login llaman Auth::attempt sin limiter en la ruta ni en el controlador. No se configura un throttle global en bootstrap/app.php.

**Consecuencia:** No hay protección de aplicación observada frente a intentos repetidos por identidad/IP; riesgo de credential stuffing y consumo de CPU. La existencia de WAF o límites externos no se evaluó.

**Solución mínima:** Aplicar un limiter compartido apropiado para identidad normalizada e IP, respuestas uniformes y recuperación. Coordinar compatibilidad de clientes móviles.

**Verificación propuesta:** Serie de credenciales inválidas sobre BD sintética: devuelve 429 al umbral acordado y recupera tras la ventana; no registrar contraseña.

**Riesgo de implementación:** Medio: un umbral mal elegido puede bloquear usuarios legítimos tras NAT. **Esfuerzo estimado:** 0.5–1 día. **Prioridad:** P1.

Referencias relacionadas: `routes/api.php:21; app/Presentation/Http/Routes/api.php:10; app/Http/Controllers/Auth/AuthController.php:23-38; app/Http/Controllers/API/AuthController.php:14-36; bootstrap/app.php:14-23`.


## EA-009

**La publicación de ofertas no revalida productos elegibles**

- Categoría: Correctitud / experiencia pública.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Services/Promotions/PromotionEligibilityService.php:339](../../../app/Services/Promotions/PromotionEligibilityService.php#L339), líneas 339–347.
- Reglas: CORE-DONE-001; CORE-CODE-004.

```php
    public function publicOffers(string $placement): array
    {
        $result = [];
        foreach ($this->active() as $p) {
            $c = json_decode($p->configuration, true);
            if (! in_array($placement, $c['placements'] ?? [], true) ) {
                continue;
            }
            $result[] = ['id' => $p->id, 'title' => $c['title'], 'description' => $c['description'] ?? '', 'image' => $c['image'] ?? null, 'personalized' => isset($c['conditions']) || ! empty($c['segment_ids']) || isset($c['customer_limit']) || ($c['account_requirement'] ?? 'any') !== 'any'];
```

**Evidencia y escenario:** Una oferta activa mantiene su placement y después sus artículos se desactivan o dejan de ser elegibles. publicOffers() solo verifica ubicación sobre las campañas activas.

**Consecuencia:** Se anuncia un beneficio que puede ser imposible de obtener. Contradice la retirada de ofertas descrita en la documentación.

**Solución mínima:** Compartir la condición de publicación apta con la consulta de elegibilidad sin exponer reglas privadas. Acordar la política para campañas sin artículos específicos.

**Verificación propuesta:** Publicar oferta, retirar elegibilidad de todos sus artículos y comprobar su retirada de cada ubicación.

**Riesgo de implementación:** Bajo/medio: coordinar con EA-001 y EA-002. **Esfuerzo estimado:** 0.5–1 día. **Prioridad:** P1.

Referencias relacionadas: `docs/promociones/IMPLEMENTACION.md:32; resources/views/public-site/partials/promotions.blade.php:16-24`.


## EA-010

**La agregación de partidas repite búsquedas lineales**

- Categoría: Algoritmos / rendimiento.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Core/UseCases/Events/AssignProductsToEvent.php:30](../../../app/Core/UseCases/Events/AssignProductsToEvent.php#L30), líneas 30–38.
- Reglas: CORE-ALG-002; CORE-ALG-003.

```php
    private function validateProducts(Collection $products): Collection
    {
        $products = $products->map(function ($product) use ($products) {
            // Add quantity to product duplicates
            $quantity = $products->where('id', $product->id)->sum('quantity');
            $product->quantity = $quantity;

            return $product;
        })->unique('id')->values();
```

**Evidencia y escenario:** Por cada uno de n productos se recorre la colección con where()->sum(). El mapeo legacy de equipos repite el patrón.

**Consecuencia:** Tiempo O(n²) y mutación de los objetos de entrada. Microbenchmark local sin BD: 100 elementos 7.731 ms, 500 elementos 192.438 ms, 1000 elementos 763.597 ms. No equivale a latencia de producción.

**Solución mínima:** Acumular una sola vez por ID en un mapa, conservar orden y semántica de cantidades; crear objetos de salida si la entrada no debe mutar. Medir el cambio antes de prometer una mejora.

**Verificación propuesta:** IDs repetidos, orden estable, cantidades y colección vacía; comparar resultados y tiempos a varios tamaños.

**Riesgo de implementación:** Bajo/medio: conservar la identidad y semántica de snapshots. **Esfuerzo estimado:** 0.5–1 día. **Prioridad:** P2.

Referencias relacionadas: `app/Core/Data/Entities/Event.php:170-183`.


## EA-011

**El reporte de remuneraciones carga el historial antes de filtrar**

- Categoría: Consultas / memoria.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Services/Technicians/EarningsService.php:48](../../../app/Services/Technicians/EarningsService.php#L48), líneas 48–55.
- Reglas: LAR-QUERY-001; CORE-PERF-001.

```php
        $all = $query->orderBy('events.event_date')->get();
        $photos = auth()->id() === $actor->id ? app(\App\Services\Admin\AdminMediaService::class)->presentMany($all->pluck('profile_image')) : [];
        $all->each(function ($record) use ($photos) {
            $record->photo = $photos[$record->profile_image] ?? $record->profile_image ?? $record->photo;
        });
        $paid = DB::table('technician_payment_allocations')->whereIn('compensation_id', $all->pluck('compensation_id')->filter())->whereNotIn('payment_id', DB::table('technician_payment_reversals')->select('payment_id'))->groupBy('compensation_id')->selectRaw('compensation_id, SUM(amount_cents) as total')->pluck('total', 'compensation_id');
        $allRows = $all->map(fn ($r) => $this->project($r, (int) ($paid[$r->compensation_id] ?? 0), $own));
        $scope = $allRows->filter(function ($a) use ($filters) {
```

**Evidencia y escenario:** Un administrador consulta un empleado o período; primero se obtiene el conjunto completo de pares empleado/evento y se proyectan pagos y fotos; luego se filtra con collections.

**Consecuencia:** Trabajo y memoria O(N) respecto al historial accesible aunque la salida K sea pequeña. El impacto operativo depende del volumen y no se midió.

**Solución mínima:** Empujar filtros comunes a SQL y separar los agregados globales requeridos del detalle paginado. Mantener la distinción entre fecha de evento y fecha de pago.

**Verificación propuesta:** Fixtures de varios años, equivalencia de totales/estimaciones/históricos, conteo de filas hidratadas, consultas, memoria y latencia.

**Riesgo de implementación:** Medio: los resúmenes tienen semántica contable propia. **Esfuerzo estimado:** 1–2 días más medición. **Prioridad:** P1.

Referencias relacionadas: `app/Services/Technicians/EarningsService.php:30-68`.


## EA-012

**El tiempo de reserva de cola puede vencer antes del job de reindexación**

- Categoría: Colas / concurrencia.
- Severidad: **MEDIUM**. Evidencia: **POTENTIAL**. Confianza: Media; condicionada al despliegue.
- Ubicación: [app/Jobs/Promotions/ReindexPromotionHistory.php:13](../../../app/Jobs/Promotions/ReindexPromotionHistory.php#L13), líneas 13–19.
- Reglas: LAR-QUEUE-001; CORE-API-002.

```php
    public int $tries = 3;

    public int $backoff = 5;

    public int $timeout = 600;

    public int $uniqueFor = 900;
```

**Evidencia y escenario:** El job admite timeout=600 segundos, mientras las conexiones database/redis usan retry_after=90 por defecto. Si un despliegue conserva esos valores y un trabajo dura más de 90 segundos, otro worker puede volver a reservarlo.

**Consecuencia:** Ejecuciones solapadas y trabajo repetido sobre el historial; no se demostró corrupción ni se verificó la configuración real de workers. ShouldBeUnique no reemplaza la reserva del backend.

**Solución mínima:** Alinear timeout del worker/job y retry_after con margen, revisar uniqueFor y duración medida. Documentar la cola operativa y probar recuperación.

**Verificación propuesta:** Dos workers contra backend de cola desechable con tiempos controlados; verificar exclusión, reintento y resultado final.

**Riesgo de implementación:** Medio: depende del backend y de variables de despliegue no inspeccionadas. **Esfuerzo estimado:** 0.5–1 día más prueba de integración. **Prioridad:** P1.

Referencias relacionadas: `config/queue.php:37-43,66-73`.


## EA-013

**Las consultas legacy ocultan excepciones como ausencia de datos**

- Categoría: Errores / contratos / mantenibilidad.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Core/Data/Services/EventService.php:60](../../../app/Core/Data/Services/EventService.php#L60), líneas 60–69.
- Reglas: CORE-ERR-001; CORE-ERR-002.

```php
    public function find(int $eventId): ?Event
    {
        try {
            $eloquentEvent = ModelsEvent::with(self::RELATIONS)->findOrFail($eventId);
            $event = Event::fromEvent($eloquentEvent);

            return $event;
        } catch (\Exception $e) {
            return null;
        }
```

**Evidencia y escenario:** find() captura cualquier Exception y devuelve null tanto si falta el evento como si falla una consulta o el mapeo. all()/getEventsByEmployee() devuelven colecciones vacías ante fallos.

**Consecuencia:** El llamador no distingue un 404/colección vacía de un fallo de infraestructura. Dificulta diagnóstico y puede inducir una respuesta incorrecta.

**Solución mínima:** Capturar solo ausencia esperada cuando corresponda; propagar/reportar fallos inesperados hacia la frontera que traduce errores. Mantener mensajes públicos seguros.

**Verificación propuesta:** Simular una excepción de persistencia y un registro ausente: el primero debe producir fallo observable seguro; el segundo conservar el contrato de ausencia.

**Riesgo de implementación:** Medio: verificar consumidores antes de cambiar nullable o tratamiento HTTP. **Esfuerzo estimado:** 0.5–1 día. **Prioridad:** P2.

Referencias relacionadas: `app/Core/Data/Services/EventService.php:30-57; app/Http/Controllers/API/EventController.php:46-52`.


## EA-014

**El editor de promociones consulta reportes que no presenta**

- Categoría: SRP / consultas / acoplamiento.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Http/Controllers/Promotions/PromotionAdminController.php:39](../../../app/Http/Controllers/Promotions/PromotionAdminController.php#L39), líneas 39–43.
- Reglas: CORE-CODE-002; LAR-ARCH-002; LAR-QUERY-001.

```php
        $redemptions = DB::table('promotion_redemptions as r')->join('promotions as p', 'p.id', '=', 'r.promotion_id')->orderByDesc('r.id')->select('r.*', 'p.name')->paginate(20, ['*'], 'history_page')->withQueryString();
        $totals = DB::table('promotion_redemptions')->where('status', 'confirmed')->selectRaw('COUNT(*) as uses, COALESCE(SUM(discount_cents),0) as discounts, COALESCE(SUM(CASE WHEN margin_known = 1 THEN estimated_margin_cents ELSE 0 END),0) as margin, SUM(CASE WHEN margin_known = 0 THEN 1 ELSE 0 END) as unknown_margins')->first();
        $audiences = DB::table('promotion_redemptions')->where('status', 'confirmed')->groupBy('account_status', 'first_purchase')->selectRaw('account_status,first_purchase,COUNT(*) as uses')->get();
        $diagnostics = DB::table('promotion_evaluations as e')->join('promotions as p', 'p.id', '=', 'e.promotion_id')->where('e.created_at', '>=', now()->subDays(30))->groupBy('p.name', 'e.stage', 'e.passed', 'e.reason')->selectRaw('p.name,e.stage,e.passed,e.reason,COUNT(*) as evaluations')->orderBy('p.name')->limit(100)->get();
        $versions = $selected ? DB::table('promotion_versions')->where('promotion_id', $selected->id)->orderByDesc('version')->limit(30)->get() : collect();
```

**Evidencia y escenario:** Cada GET carga canjes, totales, audiencias y diagnósticos; la vista elige después si mostrar editor, grupos, segmentos o resultados.

**Consecuencia:** La disponibilidad y costo del editor quedan ligados a tablas de analítica aunque esos datos no se usen en la pantalla. No hay medición de latencia de producción.

**Solución mínima:** Resolver la pantalla antes de consultar y construir solo sus datos. Conservar rutas y plantillas; no introducir repositorios solo para delegar.

**Verificación propuesta:** Presupuesto de queries por pantalla; al abrir editor/grupos no se consultan agregados de métricas. Comparar resultados y permisos.

**Riesgo de implementación:** Bajo/medio por datos compartidos entre pantallas. **Esfuerzo estimado:** 0.5–1.5 días. **Prioridad:** P2.

Referencias relacionadas: `resources/views/panel/promotions/index.blade.php:10-13; app/Http/Controllers/Promotions/PromotionAdminController.php:33-43`.


## EA-015

**Cambiar visibilidad pública marca el artículo como no regulado**

- Categoría: Reglas de negocio / datos.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Services/PublicCatalog/PublicCatalogService.php:93](../../../app/Services/PublicCatalog/PublicCatalogService.php#L93), líneas 93–105.
- Reglas: CORE-CODE-001; CORE-CODE-004; CORE-DATA-001.

```php
            $values = [
                'publication_state' => $data['publication_state'],
                'authorization_reference' => $data['authorization_reference'],
                'approved_by' => $actor->id,
                'non_regulated_offering' => true,
                'updated_at' => now()];
            if ($data['publication_state'] === 'published') {
                $values['active'] = true;
            }
            if ($old) {
                DB::table('public_catalog_entries')->where('product_id', $product)->update($values);
            } else {
                DB::table('public_catalog_entries')->insert($values + ['product_id' => $product, 'active' => false, 'image_approved' => false, 'approved_image_url' => null, 'non_regulated_offering' => true, 'created_at' => now()]);
```

**Evidencia y escenario:** setPublicationState() promete cambiar solo visibilidad, pero escribe non_regulated_offering=true tanto al publicar como al retirar. A diferencia de approveProduct(), no requiere la confirmación específica non_regulated_confirmed.

**Consecuencia:** Una operación editorial altera una clasificación comercial sensible; la prueba de independencia espera false y falla. No acredita por sí sola una infracción legal ni omisión de controles de entrega.

**Solución mínima:** Preservar la clasificación anterior al cambiar visibilidad; obtenerla únicamente en el flujo de revisión explícita. Acordar y documentar cualquier cambio de política, sin inferirlo de publication_confirmed.

**Verificación propuesta:** Publicar y retirar un artículo con clasificación false y comprobar que permanece false; creación inicial sin clasificación no debe inventarla.

**Riesgo de implementación:** Medio: revisar registros ya marcados automáticamente y obtener validación de negocio antes de corregir datos. **Esfuerzo estimado:** 0.5–1 día más revisión de datos. **Prioridad:** P1.

Referencias relacionadas: `app/Services/PublicCatalog/PublicCatalogService.php:60-65,81-85; tests/Feature/Products/ProductAdminCatalogTest.php:278-293`.


## EA-019

**La importación CSV valida un grafo distinto del que persiste**

- Categoría: Integridad de catálogo / algoritmos.
- Severidad: **MEDIUM**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Services/Products/ProductCsvService.php:306](../../../app/Services/Products/ProductCsvService.php#L306), líneas 306–309.
- Reglas: CORE-DATA-001; CORE-CODE-004; CORE-ALG-001.

```php
        foreach ($items as $item) {
            $graph[$item['ref']] = array_column($item['components'], 'ref');
            foreach ($item['components'] as $component) {
                if (! isset($known[$component['ref']]) && ! in_array($component['ref'], $refs, true)) {
```

**Evidencia y escenario:** Existe A→B. Un CSV contiene A con componentes vacíos y B con componente A. recipeErrors sustituye A por [] en el grafo temporal, mientras la persistencia omite la receta vacía y conserva A→B.

**Consecuencia:** La validación acepta B→A sobre un grafo temporal acíclico, pero la persistencia puede crear A→B→A. No se afirma recursión infinita en un consumidor específico.

**Solución mínima:** Usar la misma semántica de vacío en validación y escritura: si significa conservar, conservar también las aristas. Un borrado de receta debe ser una acción explícita y documentada.

**Verificación propuesta:** Fixture A→B; importar A vacía y B→A: rechazar sin escrituras. Una importación válida con vacío debe conservar la receta previa.

**Riesgo de implementación:** Bajo/medio: preservar la semántica actual del CSV y verificar composiciones existentes. **Esfuerzo estimado:** 0.5–1 día. **Prioridad:** P1.

Referencias relacionadas: `app/Services/Products/ProductCsvService.php:199-213,288-333; app/Services/Products/ProductCsvFormat.php:139-143`.


## EA-016

**Una prueba del escáner cambia el resultado sin cambiar la condición**

- Categoría: Testing / determinismo del contrato.
- Severidad: **LOW**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [tests/Feature/Authorization/PosCameraScannerTest.php:44](../../../tests/Feature/Authorization/PosCameraScannerTest.php#L44), líneas 44–51.
- Reglas: CORE-TEST-001; CORE-TEST-003.

```php

    public function test_scanner_cart_lookup_requires_explicit_non_pyrotechnic_classification_and_no_document_review(): void
    {
        $this->scan('QR-EXACTO', ['identification_cart' => 1])->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->product->forceFill([ 'requires_document_review' => false])->save();
        $this->scan('QR-EXACTO', ['identification_cart' => 1])->assertOk()->assertJsonPath('data.status', 'recognized')->assertJsonPath('data.identity.presentation_id', $this->presentation);
        $this->product->forceFill(['requires_document_review' => true])->save();
        $this->scan('QR-EXACTO', ['identification_cart' => 1])->assertOk()->assertJsonPath('data.status', 'blocked')->assertJsonMissingPath('data.product');
```

**Evidencia y escenario:** El fixture ya tiene requires_document_review=false. Se espera blocked, se vuelve a guardar false sin capturar clasificación y luego se espera recognized para el mismo código.

**Consecuencia:** Aun restaurando una regla de clasificación, esas expectativas no describen una transición de negocio válida. El fallo no debe resolverse debilitando assertions.

**Solución mínima:** Restablecer la transición de clasificación explícita en el fixture y separar identificación, revisión documental y permiso; conservar un caso de rechazo real.

**Verificación propuesta:** Mismo estado y petición deben tener el mismo resultado; recognized solo después de la transición autorizada prevista.

**Riesgo de implementación:** Bajo: cambio en prueba, pero primero acordar el contrato correcto. **Esfuerzo estimado:** 0.25–0.5 días. **Prioridad:** P2.

Referencias relacionadas: `tests/Feature/Authorization/PosCameraScannerTest.php:30-33; app/Services/Inventory/ScannerCartEligibility.php:7-13`.


## EA-017

**La captura inteligente hidrata candidatos antes de quedarse con cinco**

- Categoría: Algoritmos / consultas.
- Severidad: **LOW**. Evidencia: **CONFIRMED**. Confianza: Alta.
- Ubicación: [app/Services/IntelligentInventory/CatalogResolver.php:18](../../../app/Services/IntelligentInventory/CatalogResolver.php#L18), líneas 18–24.
- Reglas: CORE-ALG-002; LAR-QUERY-001.

```php
        return app(ProductSearch::class)->apply(Product::where('active', true)->where('tracks_inventory', true), $name, recordMiss: false)
            ->orderBy('id')->get()->map(function ($p) {
                $rank = $p->search_match['rank'];
                // Families and approximate results always require explicit human selection.
                $score = $rank <= 200 ? 100 : ($rank < 600 ? 85 : 70);
                return ['id' => $p->id, 'name' => $p->name, 'unit' => $p->unit, 'score' => $score, 'tracks_individual_assets' => (bool) $p->tracks_individual_assets, 'requires_document_review' => (bool) $p->requires_document_review, 'is_returnable' => (bool) $p->is_returnable];
            })->take(5)->values()->all();
```

**Evidencia y escenario:** Una búsqueda amplia encuentra m candidatos: get()->map() procesa todos y take(5) descarta el resto. ProductSearch ya realiza otra etapa de búsqueda/materialización.

**Consecuencia:** Trabajo adicional O(m) para mostrar cinco resultados; impacto real no medido. Un límite final no vuelve indexada la búsqueda original.

**Solución mínima:** Aplicar límite antes de la hidratación final preservando el ranking y los empates; medir cada etapa antes de modificar la búsqueda completa.

**Verificación propuesta:** Más de cinco coincidencias, empates, relevancia, resultados vacíos; observar filas hidratadas y tiempos.

**Riesgo de implementación:** Bajo/medio: preservar orden y calidad de búsqueda. **Esfuerzo estimado:** 0.25–0.5 días más medición. **Prioridad:** P3.

Referencias relacionadas: `app/Services/Products/ProductSearch.php:65-83`.


No se incluyen como hallazgos confirmados: vulnerabilidades de dependencias no consultadas, un fallo específico de MySQL no reproducido, ni la publicidad web de una oferta POS por sí sola. Publicación y canal de canje pueden ser políticas editoriales independientes.
