<?php

// All data and files are synthetic in the guarded /private/tmp SQLite fixture.
ob_start();
require __DIR__.'/create-home-fixture.php';
ob_end_clean();

use App\Models\Package;
use App\Models\WebsitePortfolioEvent;
use App\Services\Website\Organizer\ExperienceManager;
use App\Services\Website\Organizer\PackageShowcase;
use App\Services\Website\WebsiteMediaLibrary;
use Illuminate\Http\UploadedFile;

$library = app(WebsiteMediaLibrary::class);
$assets = [];
foreach (['vertical', 'horizontal', 'cuadrado', 'clasico'] as $format) {
    $path = '/private/tmp/psr-media-samples/'.$format.'.mp4';
    if (! is_file($path)) {
        throw new RuntimeException('Generate the synthetic video samples before this fixture.');
    }
    $assets[] = $library->save($actor, ['revision' => 0, 'title' => 'Video '.$format.' QA', 'alt' => 'Patrón geométrico sintético sin audio', 'rights_evidence' => 'Generado localmente para QA', 'rights_confirmed' => true], new UploadedFile($path, $format.'.mp4', 'video/mp4', null, true));
}
$photos = [];
foreach (['vertical' => [300, 600], 'horizontal' => [800, 450], 'cuadrada' => [400, 400]] as $format => [$w, $h]) {
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 27, 43, 85));
    imagerectangle($img, 1, 1, $w - 2, $h - 2, imagecolorallocate($img, 255, 180, 60));
    imagestring($img, 4, 20, 30, $format.' QA '.$w.'x'.$h, imagecolorallocate($img, 255, 255, 255));
    $path = $eventFixtureStorage.'/foto-'.$format.'.png';
    imagepng($img, $path);
    imagedestroy($img);
    $photos[] = $library->save($actor, ['revision' => 0, 'title' => 'Foto '.$format.' QA', 'alt' => 'Fotografía sintética '.$format, 'rights_evidence' => 'Generada para QA', 'rights_confirmed' => true], new UploadedFile($path, 'foto.png', 'image/png', null, true));
}
$p = Package::forceCreate(['name' => 'Experiencia multimedia QA', 'price' => '1000.00', 'status' => 'active']);
$profile = app(ExperienceManager::class)->save($actor, $p->id, ['revision' => 0, 'mode' => 'publish', 'name' => 'Experiencia multimedia QA', 'slug' => 'multimedia-qa', 'summary' => 'Material sintético para comprobar proporciones originales.', 'price' => '1000.00', 'price_mode' => 'fixed', 'featured' => false, 'sort_order' => 0, 'rights_confirmed' => true, 'media_asset_ids' => array_map(fn ($a) => $a->id, $photos), 'video_asset_ids' => array_map(fn ($a) => $a->id, $assets)]);
$profile->media()->create(['title' => 'Video oculto QA', 'alt' => 'No mostrar', 'provider' => 'youtube', 'video_url' => 'https://youtu.be/abcdefghijk', 'is_public' => false, 'sort_order' => 999]);
$portfolio = WebsitePortfolioEvent::where('status', 'published')->firstOrFail();
foreach ($assets as $i => $asset) {
    $portfolio->media()->create(['media_asset_id' => $asset->id, 'provider' => 'library', 'title' => $asset->title, 'alt' => $asset->alt, 'sort_order' => 60 + $i, 'is_public' => true]);
}
$dto = app(PackageShowcase::class)->project($profile->fresh());
$productProfile = app(\App\Services\Website\Organizer\CommercialContent::class)->saveProfile($actor, 'product', $product->id, ['revision' => 0, 'name' => 'Producto multimedia QA', 'summary' => 'Fotografías y video sintéticos', 'description' => 'Prueba del visor compartido', 'price' => '10.00', 'price_mode' => 'fixed', 'show_price' => true, 'featured' => false, 'sort_order' => 0, 'status' => 'published', 'rights_confirmed' => true, 'media_asset_ids' => array_map(fn ($a) => $a->id, $photos), 'video_url' => 'https://vimeo.com/12345678']);
$catalog = app(\App\Services\PublicCatalog\PublicCatalogService::class);
$catalog->configure($actor, ['revision' => 0, 'enabled' => true, 'delivery_enabled' => false, 'distance_method' => 'radius', 'minimum_fee' => '0.00', 'ranges' => []]);
$catalog->approveProduct($actor, $product->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Autorización sintética de prueba']);
$manifest = json_decode(file_get_contents($eventFixtureManifest), true, flags: JSON_THROW_ON_ERROR);
$manifest['media_viewer'] = ['product' => $product->id, 'product_detail' => '/catalogo/comercial/'.$productProfile->id.'/'.$productProfile->slug, 'package' => $p->id, 'profile' => $profile->id, 'detail' => '/paquetes/'.$profile->id.'/'.$profile->slug, 'items' => $dto['media'], 'assets' => array_map(fn ($a) => $a->id, $assets), 'portfolio' => $portfolio->id];
file_put_contents($eventFixtureManifest, json_encode($manifest, JSON_THROW_ON_ERROR));
echo json_encode(['manifest' => $eventFixtureManifest, 'scenario' => $manifest['media_viewer']], JSON_THROW_ON_ERROR).PHP_EOL;
