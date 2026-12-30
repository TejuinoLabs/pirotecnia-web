<?php

// Real Blade with an isolated in-memory database. No operational data is loaded.
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'session.driver' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);
Illuminate\Support\Facades\DB::purge();
if (Illuminate\Support\Facades\DB::connection()->getDriverName() !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Isolated SQLite is required.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$role = App\Models\Role::create(['name' => 'admin']);
$user = App\Models\User::factory()->create(['role_id' => $role->id, 'name' => 'Administración de prueba', 'email' => 'cms@example.test', 'phone' => '3120000000']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
Illuminate\Support\Facades\Auth::login($user);
$output = $argv[1] ?? '/private/tmp/psr-website-manager';
if (! str_starts_with($output, '/private/tmp/psr-')) {
    throw new RuntimeException('Temporary fixture directory required.');
}
@mkdir($output, 0700, true);
config(['filesystems.disks.local.root' => $output.'/media']);
Illuminate\Support\Facades\Storage::forgetDisk('local');
$base = $argv[2] ?? 'http://127.0.0.1:18476';
Illuminate\Support\Facades\URL::forceRootUrl($base);
Illuminate\Support\Facades\URL::forceScheme('http');
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-no-manager-hot');
view()->share('errors', new Illuminate\Support\ViewErrorBag);
$service = app(App\Services\Website\WebsiteContentService::class);
$content = [];
foreach (['hero' => ['hero_title' => 'Iluminamos tu celebración', 'hero_subtitle' => 'Contenido sintético para revisar la portada.'], 'general' => ['about_title' => 'Una historia de celebración', 'about_body' => 'Esta es una presentación sintética para comprobar el editor.', 'mission' => 'Crear celebraciones memorables.', 'vision' => 'Compartir experiencias responsables.', 'values' => "Responsabilidad\nCreatividad"], 'services' => ['proposal_kind' => 'personalizada'], 'gallery' => ['category' => 'Celebraciones', 'alt' => 'Imagen sintética sin personas'], 'faqs' => [], 'hours' => ['days' => '1,2,3,4,5', 'opens' => '09:00', 'closes' => '18:00']] as $section => $payload) {
    $content[$section] = $service->save($user, ['section' => $section, 'revision' => 0, 'action' => 'draft', 'title' => ['services' => 'Espectáculo para celebraciones', 'gallery' => 'Una noche especial', 'faqs' => '¿Cómo solicito una propuesta?', 'hours' => 'Atención habitual'][$section] ?? null, 'body' => in_array($section, ['services', 'gallery', 'faqs']) ? 'Contenido ficticio utilizado únicamente para verificar esta interfaz.' : null, 'payload' => $payload]);
}
$asset = app(App\Services\Website\WebsiteMediaLibrary::class)->save($user, ['revision' => 0, 'title' => 'Fotografía de prueba', 'alt' => 'Imagen sintética sin personas', 'rights_evidence' => 'Recurso sintético de verificación', 'rights_confirmed' => true], Illuminate\Http\UploadedFile::fake()->image('prueba.jpg', 640, 360));
$gallery = $content['gallery'];
$content['gallery'] = $service->save($user, $gallery->only(['id', 'revision', 'section', 'title', 'body', 'payload']) + ['action' => 'draft', 'media_asset_id' => $asset->id]);
foreach (['overview', 'hero', 'general', 'services', 'gallery', 'library', 'hours', 'hours-editor', 'approved'] as $scenario) {
    $section = match ($scenario) {
        'overview' => null,'hours-editor' => 'hours','approved' => 'gallery',default => $scenario
    };
    if ($scenario === 'approved') {
        $g = $content['gallery'];
        $g = $service->save($user, $g->only(['id', 'revision', 'section', 'title', 'body', 'payload']) + ['action' => 'approve', 'rights_confirmed' => true, 'publication_evidence' => 'Recurso sintético de verificación']);
    }
    $query = $section ? '?section='.$section : '';
    if (in_array($scenario, ['hero', 'general'])) {
        $query .= '&edit='.$content[$section]->id;
    }
    if ($scenario === 'hours-editor') {
        $query .= '&new=1';
    }if ($scenario === 'approved') {
        $query .= '&edit='.$g->id;
    }
    $r = Illuminate\Http\Request::create($base.'/settings/website'.$query);
    $r->setUserResolver(fn () => $user);
    $r->setLaravelSession(app('session')->driver());
    $app->instance('request', $r);
    $html = $scenario === 'library' ? app(App\Http\Controllers\Website\WebsiteMediaController::class)->index($r, app(App\Services\Website\WebsiteMediaLibrary::class))->getContent() : app(App\Http\Controllers\Website\WebsiteAdminController::class)->index($r)->render();
    file_put_contents($output.'/'.$scenario.'.html', $html);
}
foreach (['hero', 'general'] as $section) {
    $r = Illuminate\Http\Request::create($base.'/settings/website/visual-preview?section='.$section.'&id='.$content[$section]->id);
    $r->setUserResolver(fn () => $user);
    $app->instance('request', $r);
    $html = app(App\Http\Controllers\Website\WebsiteAdminController::class)->visualPreview($r, app(App\Services\Website\PublicWebsiteService::class))->getContent();
    file_put_contents($output.'/preview-'.$section.'.html', $html);
}
file_put_contents($output.'/fixture.json', json_encode(['asset' => app(App\Services\Website\WebsiteMediaLibrary::class)->project($asset), 'image' => $output.'/media/'.$asset->path], JSON_THROW_ON_ERROR));
echo "Rendered nine real CMS views and two landing previews with isolated SQLite.\n";
