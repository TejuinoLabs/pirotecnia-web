<?php
// Render actual Blade components against an isolated in-memory database, never local business data.
foreach (['APP_ENV'=>'testing','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:','SESSION_DRIVER'=>'array','CACHE_STORE'=>'array','QUEUE_CONNECTION'=>'sync','MAIL_MAILER'=>'array'] as $key=>$value) { $_ENV[$key]=$value; $_SERVER[$key]=$value; putenv($key.'='.$value); }
require getcwd().'/vendor/autoload.php';
$app=require getcwd().'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','session.driver'=>'array','queue.default'=>'sync','mail.default'=>'array']);
Illuminate\Support\Facades\DB::purge();Illuminate\Support\Facades\Artisan::call('migrate',['--force'=>true]);
$role=App\Models\Role::create(['name'=>'admin']);$user=App\Models\User::factory()->create(['role_id'=>$role->id,'name'=>'Prueba aislada','email'=>'preview@example.test','phone'=>'3120000000']);Illuminate\Support\Facades\Auth::login($user);
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-authoring-no-hot');view()->share('errors',new Illuminate\Support\ViewErrorBag);
foreach ([null,1] as $id) {
    $sections=view('panel.products.authoring',['productId'=>$id])->renderSections();
    file_put_contents('/private/tmp/psr-product-authoring-'.($id?'edit':'create').'.html',$sections['content']);
}
$matrix=view('panel.products.price-matrix')->renderSections();
file_put_contents('/private/tmp/psr-price-matrix.html',$matrix['content']);
echo "Rendered authoring and price-matrix Blade fragments in isolated SQLite.\n";
