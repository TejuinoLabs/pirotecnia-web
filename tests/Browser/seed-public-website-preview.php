<?php

// Reproducible media fixture ONLY in this disposable SQLite preview.
// Run after preparing its migrations. Never uses the local operational database.
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => '/private/tmp/psr-public-website-preview.sqlite', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => '/private/tmp/psr-public-website-preview.sqlite', 'filesystems.disks.local.root' => '/private/tmp/psr-public-website-media']);
if (! file_exists('/private/tmp/psr-public-website-preview.sqlite')) {
    touch('/private/tmp/psr-public-website-preview.sqlite');
}
Illuminate\Support\Facades\DB::purge();
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
if (App\Models\WebsiteContent::exists()) {
    throw new RuntimeException('Usa una base de vista previa vacía para no mezclar escenarios.');
}
$role = App\Models\Role::firstOrCreate(['name' => 'admin']);
$user = App\Models\User::factory()->create(['role_id' => $role->id, 'name' => 'Administrador de demostración', 'email' => 'website@example.test', 'phone' => '3120000000']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
$service = app(App\Services\Website\WebsiteContentService::class);
$save = function (array $data, ?string $file = null) use ($service, $user) {
    $content = $service->save($user, $data + ['action' => 'draft', 'revision' => 0, 'publication_evidence' => 'Recurso gráfico sintético de pruebas. No representa un trabajo realizado ni una autorización empresarial real.'], $file ? new Illuminate\Http\UploadedFile($file, basename($file), null, null, true) : null);
    $content = $service->save($user, $content->only(['id', 'section', 'revision', 'title', 'body', 'payload', 'publication_evidence']) + ['action' => 'approve', 'rights_confirmed' => true]);

    return $service->save($user, $content->only(['id', 'section', 'revision', 'title', 'body', 'payload', 'publication_evidence']) + ['action' => 'publish']);
};
$image = getcwd().'/public/images/site-share.png';
$save(['section' => 'hero', 'payload' => ['hero_title' => 'Vista previa de publicación multimedia.', 'hero_subtitle' => 'Escenario de pruebas con recursos gráficos sintéticos. No es contenido del sitio publicado.', 'alt' => 'Gráfico institucional sintético de prueba']], $image);
$save(['section' => 'gallery', 'title' => 'Imagen de prueba', 'body' => 'Recurso sintético para verificar publicación y tamaños.', 'payload' => ['alt' => 'Gráfico de prueba, no fotografía de un espectáculo', 'category' => 'Fotografías de prueba']], $image);
$save(['section' => 'gallery', 'title' => 'Segunda imagen de prueba', 'payload' => ['alt' => 'Segundo gráfico sintético de prueba', 'category' => 'Otros recursos']], $image);
if (! empty($argv[1])) {
    $save(['section' => 'gallery', 'title' => 'Video de prueba sin audio', 'payload' => ['alt' => 'Un segundo de color azul para probar reproducción WebM', 'category' => 'Otros recursos']], $argv[1]);
}
$save(['section' => 'faqs', 'title' => '¿Esta página es una demostración?', 'body' => 'Sí. Estos recursos se generaron únicamente para las pruebas locales.']);
$save(['section' => 'legal', 'title' => 'Documento sintético de prueba', 'body' => 'Documento de pruebas. No es un aviso legal aprobado para la empresa.', 'payload' => ['slug' => 'privacy_policy']]);
$save(['section' => 'events', 'title' => 'Reseña pública de demostración', 'body' => 'Texto sintético, separado de la agenda operativa.', 'payload' => ['date' => '2026-12-10']]);
$service->save($user, ['section' => 'events', 'revision' => 0, 'title' => 'BORRADOR CONFIDENCIAL DE PRUEBA', 'status' => 'draft']);
echo 'Fixture multimedia creado exclusivamente en SQLite temporal.'.PHP_EOL;
