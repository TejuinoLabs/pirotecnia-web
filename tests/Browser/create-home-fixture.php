<?php

// Synthetic Home only; inherited fixture helpers create a new guarded SQLite database.
ob_start();
require __DIR__.'/create-portfolio-gallery-fixture.php';
ob_end_clean();

use App\Models\WebsitePortfolioEvent;
use App\Services\Website\WebsiteContentService;
use Illuminate\Http\UploadedFile;

WebsitePortfolioEvent::whereNotIn('id', array_slice($ids, 0, 2))->where('status', 'published')->update(['status' => 'hidden']);
$publishHomeContent = function (string $section, string $title, string $body, array $payload, bool $image = false) use ($actor, $imagePath) {
    $service = app(WebsiteContentService::class);
    $record = $service->save($actor, ['section' => $section, 'revision' => 0, 'title' => $title, 'body' => $body, 'payload' => $payload, 'action' => 'draft', 'publication_evidence' => 'Autorización sintética de pruebas'], $image ? new UploadedFile($imagePath, 'home-qa.png', 'image/png', null, true) : null);
    foreach (['approve', 'publish'] as $action) {
        $record = $service->save($actor, $record->only(['id', 'section', 'revision', 'title', 'body', 'payload', 'publication_evidence']) + ['action' => $action, 'rights_confirmed' => true]);
    }

    return $record;
};
$publishHomeContent('hero', '', '', ['hero_title' => 'Celebraciones que se convierten en recuerdos', 'hero_subtitle' => 'Texto sintético para revisar el diseño. No representa una oferta comercial real.', 'alt' => 'Imagen panorámica sintética QA'], true);
$publishHomeContent('general', '', '', ['about_title' => 'Tu historia merece su propia luz.', 'about_body' => 'Descripción institucional sintética.', 'history' => 'Historia sintética para comprobar el Home sin utilizar registros de negocio.', 'mission' => 'Misión sintética de prueba.', 'coverage' => 'Cobertura sintética, no comercial.', 'alt' => 'Fotografía institucional sintética QA'], true);
foreach (['Bodas QA', 'XV años QA', 'Festividades QA'] as $name) {
    $publishHomeContent('services', $name, 'Descripción sintética de un servicio de prueba, sujeta a revisión.', ['alt' => 'Recurso sintético QA'], true);
}
$cmsGallery = $publishHomeContent('gallery', 'Publicación CMS QA', 'Medio autorizado sintético del editor existente.', ['category' => 'Celebración QA', 'alt' => 'Fotografía sintética del CMS'], true);
$publishHomeContent('faqs', '¿Cómo inicio una solicitud?', 'Comparte la ocasión, fecha y lugar. Esta respuesta es sintética para QA.', []);
$publishHomeContent('contact', '', '', ['contact_phone' => '+523120009111', 'contact_email' => 'qa@example.test', 'contact_address' => 'Dirección sintética de QA', 'contact_hours' => 'Horario sintético de pruebas']);
$publishHomeContent('legal', 'Política sintética de pruebas', 'Texto legal sintético, no es una política real.', ['slug' => 'privacy_policy']);
// Valid public offer, deliberately configured in both former Home placements.
$product = App\Models\Product::forceCreate(['name' => 'Decoración QA', 'description' => 'Mercancía no regulada sintética', 'sku' => 'HOME-QA-1', 'product_role_id' => 1, 'unit' => 'pz', 'active' => true, 'is_sellable' => true, 'requires_document_review' => false, 'purchase_cost' => '1.00', 'sale_price' => '10.00']);
Illuminate\Support\Facades\DB::table('promotion_items')->insert(['product_id' => $product->id, 'classification' => 'nonregulated_merchandise', 'reason' => 'Clasificación sintética QA', 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
Illuminate\Support\Facades\DB::table('promotion_runtime')->updateOrInsert(['key' => 'history_ready'], ['value' => '1']);
app(App\Services\Promotions\PromotionConfiguration::class)->save($actor, ['name' => 'Beneficio sintético', 'version' => 0, 'publication_state' => 'active', 'priority' => 1, 'configuration' => ['title' => 'Beneficio vigente QA', 'description' => 'Beneficio sintético para pruebas, no es una oferta real.', 'channels' => ['online', 'pos'], 'product_ids' => [$product->id], 'account_requirement' => 'any', 'discount_type' => 'percent', 'discount_value' => 1000, 'minimum_subtotal_cents' => 0, 'minimum_margin_bps' => 0, 'stacking' => 'exclusive', 'automatic' => true, 'with_manual_discount' => false, 'placements' => ['banner', 'section']]]);
$manifest = json_decode(file_get_contents($eventFixtureManifest), true, flags: JSON_THROW_ON_ERROR);
$manifest['home'] = ['cms_gallery' => 'contenido-'.$cmsGallery->id, 'date' => now(config('public-website.timezone'))->addDays(10)->toDateString()];
file_put_contents($eventFixtureManifest, json_encode($manifest, JSON_THROW_ON_ERROR));
echo json_encode(['manifest' => $eventFixtureManifest, 'scenario' => $manifest['home']], JSON_THROW_ON_ERROR).PHP_EOL;
