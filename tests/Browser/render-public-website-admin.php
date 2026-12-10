<?php

// Render the actual CMS and application shell with a separate in-memory database.
// This helper never reads or writes business data; its only media is a generated test image.
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'session.driver' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);
Illuminate\Support\Facades\DB::purge();
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$role = App\Models\Role::create(['name' => 'admin']);
$user = App\Models\User::factory()->create(['role_id' => $role->id, 'name' => 'Administración de prueba', 'email' => 'website-admin@example.test', 'phone' => '3120000000']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
Illuminate\Support\Facades\Auth::login($user);
$mediaRoot = '/private/tmp/psr-website-admin-fixture';
config(['filesystems.disks.local.root' => $mediaRoot]);
Illuminate\Support\Facades\Storage::forgetDisk('local');
$mediaPath = 'website-media/00000000-0000-4000-8000-000000000001.webp';
Illuminate\Support\Facades\Storage::disk('local')->makeDirectory('website-media');
$image = imagecreatetruecolor(640, 360);
imagefill($image, 0, 0, imagecolorallocate($image, 13, 23, 54));
$white = imagecolorallocate($image, 255, 255, 255);
$magenta = imagecolorallocate($image, 228, 13, 129);
imagefilledrectangle($image, 32, 34, 608, 40, $magenta);
imagestring($image, 5, 32, 145, 'VISTA PREVIA DE PRUEBA', $white);
imagestring($image, 3, 32, 180, 'Sin fotografia ni datos de personas reales.', $white);
imagewebp($image, $mediaRoot.'/'.$mediaPath, 85);
imagedestroy($image);
$content = App\Models\WebsiteContent::create([
    'section' => 'gallery', 'title' => 'Imagen de prueba sin publicar', 'body' => 'Registro ficticio para comprobar la administración y la vista previa de un borrador. No representa un trabajo real.',
    'status' => 'draft', 'payload' => ['category' => 'Prueba administrativa', 'alt' => 'Imagen diagnóstica de prueba. No es un trabajo de San Rafael.'],
    'media_path' => $mediaPath, 'media_mime' => 'image/webp', 'media_width' => 640, 'media_height' => 360, 'revision' => 1, 'updated_by' => $user->id,
]);
$content->versions()->create(['number' => 1, 'action' => 'draft', 'actor_id' => $user->id, 'snapshot' => $content->getAttributes(), 'created_at' => now()]);
App\Models\WebsiteContent::create(['section' => 'gallery', 'title' => 'Segundo borrador de prueba', 'body' => 'Otro registro ficticio sin contenido publicado.', 'status' => 'review', 'payload' => [], 'revision' => 1, 'updated_by' => $user->id]);
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-no-website-admin-hot');
view()->share('errors', new Illuminate\Support\ViewErrorBag);
$scenario = $argv[1] ?? 'gallery';
if ($scenario === 'approved') {
    $content = app(App\Services\Website\WebsiteContentService::class)->save($user, $content->only(['id', 'revision', 'section', 'title', 'body', 'payload']) + ['action' => 'approve', 'publication_evidence' => 'Recurso diagnóstico y derechos ficticios, solo para pruebas locales.', 'rights_confirmed' => true]);
}

$request = Illuminate\Http\Request::create('/settings/website?section='.($scenario === 'errors' ? 'hero' : 'gallery').($scenario === 'errors' ? '' : '&edit='.$content->id));
$request->setUserResolver(fn () => $user);
$request->setLaravelSession(app('session')->driver());
$app->instance('request', $request);
if ($scenario === 'errors') {
    $data = ['section' => 'hero', 'revision' => 0, 'action' => 'approve', 'payload' => []];
    try {
        app(App\Services\Website\WebsiteContentService::class)->save($user, $data);
    } catch (Illuminate\Validation\ValidationException $error) {
        session()->put('_old_input', $data);
        view()->share('errors', (new Illuminate\Support\ViewErrorBag)->put('default', new Illuminate\Support\MessageBag($error->errors())));
    }
}
$html = app(App\Http\Controllers\Website\WebsiteAdminController::class)->index($request)->render();
$html = preg_replace_callback('~(?:https?://[^/"\s]+)?/build/([^"\s]+)~', fn ($m) => 'file://'.getcwd().'/public/build/'.$m[1], $html);
$html = str_replace(route('settings.website.media', $content), 'file://'.$mediaRoot.'/'.$mediaPath, $html);
file_put_contents('/private/tmp/psr-website-admin-'.$scenario.'.html', $html);
echo 'Rendered CMS '.$scenario." with isolated SQLite and diagnostic media.\n";
