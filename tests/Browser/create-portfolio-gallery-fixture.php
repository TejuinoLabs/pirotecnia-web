<?php

// Synthetic portfolio only; base helper creates and guards a new database under /private/tmp.
ob_start();
require __DIR__.'/create-event-operations-fixture.php';
ob_end_clean();

use App\Models\EventType;
use App\Models\WebsiteMediaAsset;
use App\Models\WebsitePortfolioEvent;
use App\Services\Admin\AdminMediaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

Illuminate\Support\Facades\Auth::login($actor);
$types = [];
foreach (['Bodas', 'XV años', 'Eventos sociales', 'Festividades'] as $name) {
    $types[] = EventType::forceCreate(['name' => $name, 'description' => 'Contenido sintético QA']);
}
$image = imagecreatetruecolor(1280, 720);
imagefill($image, 0, 0, imagecolorallocate($image, 13, 23, 54));
foreach ([[350, 250, 244, 162, 3], [940, 220, 228, 13, 129]] as [$x, $y, $r, $g, $b]) {
    $color = imagecolorallocate($image, $r, $g, $b);
    for ($i = 0; $i < 40; $i++) {
        $angle = $i * M_PI / 20;
        imageline($image, $x + (int) (45 * cos($angle)), $y + (int) (45 * sin($angle)), $x + (int) (210 * cos($angle)), $y + (int) (210 * sin($angle)), $color);
    }
}
imagestring($image, 5, 280, 620, 'ESCENA SINTETICA PARA QA - NO ES UN EVENTO REAL', imagecolorallocate($image, 255, 255, 255));
$imagePath = $eventFixtureStorage.'/qa-gallery.png';
imagepng($image, $imagePath);
imagedestroy($image);
$photo = app(AdminMediaService::class)->upload(new UploadedFile($imagePath, 'qa-gallery.png', 'image/png', null, true), 'image', $actor->id);
$videoPath = '/private/tmp/psr-gallery-silent-qa.mp4';
if (! is_file($videoPath)) {
    throw new RuntimeException('Generate the silent synthetic QA video before creating this fixture.');
}
Storage::disk('local')->put('website-media/qa-gallery.mp4', file_get_contents($videoPath));
$asset = WebsiteMediaAsset::forceCreate(['id' => (string) Str::uuid(), 'origin_hash' => hash('sha256', 'gallery-qa'), 'title' => 'Video silencioso sintético QA', 'path' => 'website-media/qa-gallery.mp4', 'mime' => 'video/mp4', 'rights_confirmed_at' => now(), 'rights_evidence' => 'Video sintético de QA', 'created_by' => $actor->id]);
$ids = [];
for ($i = 0; $i < 16; $i++) {
    $post = WebsitePortfolioEvent::forceCreate(['title' => 'Celebración de luz QA '.($i + 1), 'slug' => 'celebracion-qa-'.($i + 1), 'description' => 'Fotografías y videos sintéticos para comprobar la galería. Sin datos de clientes reales.', 'event_type_id' => $types[$i % 4]->id, 'category' => $i % 2 ? 'Color' : 'Dorado', 'performed_on' => $i % 2 ? '2025-12-10' : '2024-11-20', 'featured' => $i < 2, 'status' => 'published', 'updated_by' => $actor->id]);
    $post->media()->create(['admin_media_id' => $photo['id'], 'alt' => 'Ilustración sintética de prueba', 'is_cover' => true, 'is_public' => true]);
    if ($i % 2 === 0) {
        $post->media()->create(['media_asset_id' => $asset->id, 'alt' => 'Video de prueba sin audio', 'is_public' => true]);
    }
    $ids[] = $post->id;
}
$private = WebsitePortfolioEvent::forceCreate(['title' => 'BORRADOR PRIVADO QA', 'slug' => 'privado', 'status' => 'draft', 'updated_by' => $actor->id]);
$manifest = json_decode(file_get_contents($eventFixtureManifest), true, flags: JSON_THROW_ON_ERROR);
$manifest['gallery'] = ['ids' => $ids, 'types' => array_map(fn ($t) => $t->id, $types), 'private' => $private->id];
file_put_contents($eventFixtureManifest, json_encode($manifest, JSON_THROW_ON_ERROR));
echo json_encode(['manifest' => $eventFixtureManifest, 'scenario' => $manifest['gallery']], JSON_THROW_ON_ERROR).PHP_EOL;
