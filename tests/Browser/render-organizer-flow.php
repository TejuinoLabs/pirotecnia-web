<?php

// Actual views and synthetic data, isolated from operational databases.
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
    throw new RuntimeException('Isolated SQLite required.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$output = $argv[1] ?? '/private/tmp/psr-flow-after';
if (! str_starts_with($output, '/private/tmp/psr-')) {
    throw new RuntimeException('Temporary output required.');
}@mkdir($output, 0700, true);
$base = $argv[2] ?? 'http://127.0.0.1:18478';
Illuminate\Support\Facades\URL::forceRootUrl($base);
Illuminate\Support\Facades\URL::forceScheme('http');
config(['filesystems.disks.local.root' => $output.'/media']);
Illuminate\Support\Facades\Storage::forgetDisk('local');
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-experiences-no-hot');
view()->share('errors', new Illuminate\Support\ViewErrorBag);
$role = App\Models\Role::create(['name' => 'admin']);
$user = App\Models\User::factory()->create(['role_id' => $role->id, 'name' => 'Editor de prueba', 'phone' => '3120000000']);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
$types = [];
foreach (['Bodas', 'XV años', 'Cumpleaños', 'Fiestas patronales', 'Eventos empresariales', 'Graduaciones', 'Aniversarios', 'Otros eventos'] as $name) {
    $types[] = App\Models\EventType::forceCreate(['name' => $name, 'description' => 'Catálogo sintético']);
}
$user->refresh();
Illuminate\Support\Facades\Auth::guard('web')->setUser($user);
$profiles = [];
foreach (['Celebración de luz', 'Una noche inolvidable', 'Destellos para compartir', 'Encuentro extraordinario'] as $i => $name) {
    $package = App\Models\Package::create(['name' => 'Operativo privado '.$i, 'price' => '9876.54']);
    $path = $output.'/synthetic-'.$i.'.jpg';
    $im = imagecreatetruecolor(960, 640);
    imagefill($im, 0, 0, imagecolorallocate($im, 22 + $i * 8, 35, 80 + $i * 12));
    $pink = imagecolorallocate($im, 228, 13, 129);
    $gold = imagecolorallocate($im, 244, 162, 3);
    $white = imagecolorallocate($im, 255, 255, 255);
    for ($j = 0; $j < 11; $j++) {
        imageline($im, 480, 300, 80 + $j * 80, 70 + abs($j - 5) * 25, $j % 2 ? $pink : $gold);
    }imagestring($im, 5, 80, 500, 'RECURSO SINTETICO PARA PRUEBAS', $white);
    imagestring($im, 4, 80, 530, 'No representa un evento o una fotografia real.', $white);
    imagejpeg($im, $path, 85);
    imagedestroy($im);
    $file = new Illuminate\Http\UploadedFile($path, 'synthetic.jpg', 'image/jpeg', null, true);
    $profiles[] = app(App\Services\Website\Organizer\CommercialContent::class)->saveProfile($user, 'package', $package->id, ['revision' => 0, 'name' => $name, 'summary' => 'Una experiencia sintética para comprobar la presentación, el texto y la navegación.', 'description' => 'Descripción comercial de prueba. Las condiciones se revisan con el equipo profesional.', 'features' => ['Acompañamiento del equipo', 'Preferencias de color', 'Propuesta personalizada'], 'price' => $i === 2 ? null : (string) (2500 + $i * 1700), 'show_price' => $i !== 2, 'featured' => $i === 0, 'sort_order' => $i * 10, 'status' => 'published', 'rights_confirmed' => true, 'event_type_ids' => [$types[$i % 3]->id], 'video_url' => $i === 0 ? 'https://youtu.be/abcdefghijk' : null], [$file]);
}
$first = $profiles[0];
$profiles[0] = app(App\Services\Website\Organizer\CommercialContent::class)->saveProfile($user, 'package', $first->package_id, $first->only(['revision', 'name', 'summary', 'description', 'features', 'show_price', 'featured', 'sort_order', 'status']) + ['price' => '2500.00', 'rights_confirmed' => true, 'event_type_ids' => [$types[0]->id], 'video_url' => 'https://youtu.be/abcdefghijk'], [new Illuminate\Http\UploadedFile($output.'/synthetic-0.jpg', 'gallery.jpg', 'image/jpeg', null, true)]);
$photos = Illuminate\Support\Facades\DB::table('website_commercial_media')->whereNotNull('admin_media_id')->get();
$media = [];
foreach ($photos as $photo) {
    $f = Illuminate\Support\Facades\DB::table('admin_media')->find($photo->admin_media_id);
    $media[$photo->id] = $output.'/media/'.$f->path;
}

$controller = app(App\Http\Controllers\Website\OrganizerController::class);
$configuration = app(App\Services\Website\Organizer\OrganizerConfiguration::class)->read();
$configuration['palette'] = [['name' => 'Dorado', 'hex' => '#D5AF46'], ['name' => 'Blanco', 'hex' => '#FFFFFF'], ['name' => 'Rosa', 'hex' => '#ED86AF']];
$configuration['styles'] = ['Elegante', 'Multicolor', 'Romántico', 'Tradicional'];
$configuration['moment_options'] = ['Entrada', 'Primer baile', 'Cierre'];
$configuration['budget_bands'] = [['id' => 'medio', 'label' => '$10,000 a $20,000', 'min_cents' => 1000000, 'max_cents' => 2000000]];
$configuration['revision'] = (int) Illuminate\Support\Facades\DB::table('website_platform_settings')->value('revision');
app(App\Services\Website\Organizer\OrganizerConfiguration::class)->save($user, $configuration);
$ref = App\Models\WebsitePortfolioEvent::forceCreate(['title' => 'Dorado elegante', 'slug' => 'dorado', 'description' => 'Referencia visual sintética para pruebas.', 'status' => 'published', 'category' => 'Elegante', 'public_location' => 'Colima', 'event_type_id' => $types[0]->id, 'updated_by' => $user->id]);
$photo = App\Models\WebsiteCommercialMedia::whereNotNull('admin_media_id')->first();
$copy = $photo->replicate();
$copy->profile_id = null;
$copy->portfolio_id = $ref->id;
$copy->save();
$media[$copy->id] = $media[$photo->id];
foreach (['form', 'prefill', 'similar', 'empty'] as $scenario) {
    App\Models\WebsiteCommercialProfile::query()->update(['status' => $scenario === 'empty' ? 'draft' : 'published']);
    $query = $scenario === 'prefill' ? '?package='.$profiles[0]->package_id : ($scenario === 'similar' ? '?similar='.$ref->id : '');
    $request = Illuminate\Http\Request::create($base.'/organiza-tu-evento'.$query);
    $request->setLaravelSession(app('session')->driver());
    $app->instance('request', $request);
    file_put_contents($output.'/'.$scenario.'.html', $controller->form($request)->getContent());
}
App\Models\WebsiteCommercialProfile::query()->update(['status' => 'published']);
foreach (['packages', 'references', 'products'] as $kind) {
    $request = Illuminate\Http\Request::create($base.'/organiza-tu-evento/opciones?kind='.$kind);
    $app->instance('request', $request);
    file_put_contents($output.'/'.$kind.'.json', $controller->options($request)->getContent());
}
$request = Illuminate\Http\Request::create($base.'/paquetes?'.http_build_query(['compare' => [$profiles[0]->id, $profiles[1]->id]]));
$request->headers->set('Accept', 'application/json');
$app->instance('request', $request);
file_put_contents($output.'/comparison.json', $controller->packages($request)->getContent());
file_put_contents($output.'/fixture.json', json_encode(['media' => $media, 'type' => $types[0]->id, 'package' => $profiles[0]->package_id, 'reference' => $ref->id], JSON_THROW_ON_ERROR));
echo "Rendered organizer with isolated SQLite, synthetic test content only.\n";

// Render the captured legacy template with the original compiled wizard, never current JS.
if (is_file(__DIR__.'/fixtures/organizer-before/static/organizer.js')) {
    $request = Illuminate\Http\Request::create($base.'/organiza-tu-evento');
    $request->setLaravelSession(app('session')->driver());
    $app->instance('request', $request);
    $data = $controller->form($request)->original->getData();
    $data['eventTypes'] = App\Models\EventType::orderBy('name')->get();
    $data['packages'] = App\Models\WebsiteCommercialProfile::where('status', 'published')->with(['media', 'eventTypes'])->get()->map(fn ($p) => app(App\Services\Website\Organizer\CommercialContent::class)->publicProfile($p));
    view()->getFinder()->prependLocation(__DIR__.'/fixtures/organizer-before');
    view()->getFinder()->flush();
    file_put_contents($output.'/before.html', view('public-site.organizer.form', $data)->render());
}
