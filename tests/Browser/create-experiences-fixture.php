<?php

// All profiles, photos, prices and names here are synthetic; no business records are read.
ob_start();
require __DIR__.'/create-event-operations-fixture.php';
ob_end_clean();
use App\Models\EventType;
use App\Models\Package;
use App\Services\Website\Organizer\CommercialContent;
use App\Services\Website\Organizer\ExperienceEditorial;
use App\Services\Website\WebsiteMediaLibrary;
use Illuminate\Http\UploadedFile;

Illuminate\Support\Facades\Auth::login($actor);
$types = [];
foreach (['Bodas', 'XV años', 'Cumpleaños', 'Aniversarios', 'Graduaciones', 'Bautizos', 'Ferias y festivales', 'Fiestas patronales', 'Eventos corporativos', 'Categoría oculta QA'] as $name) {
    $types[] = EventType::forceCreate(['name' => $name, 'description' => 'Datos sintéticos']);
}
$image = imagecreatetruecolor(1280, 720);
$bg = imagecolorallocate($image, 37, 56, 127);
imagefill($image, 0, 0, $bg);
foreach ([[350, 300, 228, 13, 129], [950, 250, 244, 162, 3]] as [$x, $y, $r, $g, $b]) {
    $color = imagecolorallocate($image, $r, $g, $b);
    for ($i = 0; $i < 28; $i++) {
        $angle = $i * M_PI * 2 / 28;
        imageline($image, $x + (int) (50 * cos($angle)), $y + (int) (50 * sin($angle)), $x + (int) (200 * cos($angle)), $y + (int) (200 * sin($angle)), $color);
    }
}
imagestring($image, 5, 380, 610, 'IMAGEN ILUSTRATIVA SINTETICA PARA QA', imagecolorallocate($image, 255, 255, 255));
$photoPath = $eventFixtureStorage.'/qa-experiencias.png';
imagepng($image, $photoPath);
imagedestroy($image);
$photo = new UploadedFile($photoPath, 'qa-experiencias.png', 'image/png', null, true);
$asset = app(WebsiteMediaLibrary::class)->save($actor, ['revision' => 0, 'title' => 'Ilustración sintética QA', 'alt' => 'Ilustración geométrica de prueba, no corresponde a un evento real', 'rights_confirmed' => 1, 'rights_evidence' => 'Generada para pruebas locales'], $photo);
$config = collect(app(ExperienceEditorial::class)->read())->except('pdf_path')->all() + ['revision' => 0];
$config['hero_asset_id'] = $asset->id;
$config['fallback_asset_id'] = $asset->id;
$config['categories'] = [];
foreach ($types as $i => $type) {
    $config['categories'][$type->id] = ['name' => $type->name, 'slug' => 'celebracion-'.$i, 'icon' => 'sparkles', 'active' => $i < 9, 'sort_order' => $i];
}
app(ExperienceEditorial::class)->save($actor, $config);
$ids = [];
foreach (['Esencial QA', 'Fiesta QA', 'Titán QA', 'Experiencia a tu medida QA', 'Precio reservado QA'] as $i => $name) {
    $package = Package::forceCreate(['name' => 'Composición interna QA '.$i, 'price' => '300.00', 'status' => 'active']);
    $profile = app(CommercialContent::class)->saveProfile($actor, 'package', $package->id, ['revision' => 0, 'name' => $name, 'summary' => 'Contenido sintético para comprobar la presentación de una celebración.', 'description' => 'Descripción completa de prueba. No es una oferta comercial real.', 'features' => ['Característica de prueba', 'Atención de prueba'], 'price' => $i < 3 ? (string) (4100 + 1000 * $i).'.00' : null, 'price_mode' => ['fixed', 'from', 'fixed', 'quote', 'hidden'][$i], 'show_price' => $i < 3, 'featured' => $i === 0, 'sort_order' => $i, 'status' => 'published', 'event_type_ids' => array_values(array_unique([$types[$i % 3]->id, $types[1]->id])), 'rights_confirmed' => true, 'experience_details' => ['duration' => '30 segundos', 'included' => ['Servicio incluido de prueba'], 'personalization' => 'Personalización capturada para QA.'], 'video_url' => $i === 1 ? 'https://youtu.be/abcdefghijk' : null], $i === 0 ? [$photo] : []);
    $ids[] = ['package' => $package->id, 'profile' => $profile->id, 'slug' => $profile->slug];
}
$videoSource = '/private/tmp/psr-experiences-upload-qa.mp4';
$videoAsset = is_file($videoSource) ? app(WebsiteMediaLibrary::class)->save($actor, ['revision' => 0, 'title' => 'Video silencioso sintético QA', 'alt' => 'Pantalla azul sintética sin audio', 'rights_confirmed' => 1, 'rights_evidence' => 'Generado para QA'], new UploadedFile($videoSource, 'qa.mp4', 'video/mp4', null, true)) : null;
$manifest = json_decode(file_get_contents($eventFixtureManifest), true, flags: JSON_THROW_ON_ERROR);
$manifest['experiences'] = ['items' => $ids, 'types' => array_map(fn ($t) => $t->id, $types), 'asset' => $asset->id, 'video_asset' => $videoAsset?->id];
file_put_contents($eventFixtureManifest, json_encode($manifest, JSON_THROW_ON_ERROR));
echo json_encode(['manifest' => $eventFixtureManifest, 'scenario' => $manifest['experiences']], JSON_THROW_ON_ERROR).PHP_EOL;
