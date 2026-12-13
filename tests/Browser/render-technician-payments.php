<?php
// Disposable in-memory database; never uses the local business database.
foreach(['APP_ENV'=>'testing','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:','SESSION_DRIVER'=>'array','CACHE_STORE'=>'array','QUEUE_CONNECTION'=>'sync','MAIL_MAILER'=>'array'] as $key=>$value) { $_ENV[$key]=$value;$_SERVER[$key]=$value;putenv($key.'='.$value); }
require getcwd().'/vendor/autoload.php';$app=require getcwd().'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','session.driver'=>'array','queue.default'=>'sync','mail.default'=>'array']);Illuminate\Support\Facades\DB::purge();Illuminate\Support\Facades\Artisan::call('migrate',['--force'=>true]);
$role=App\Models\Role::create(['name'=>'admin']);$user=App\Models\User::factory()->create(['role_id'=>$role->id,'name'=>'Validación de interfaz','email'=>'admin@example.test','phone'=>'3120000000']);Illuminate\Support\Facades\Artisan::call('db:seed',['--class'=>Database\Seeders\AuthorizationSeeder::class,'--force'=>true]);Illuminate\Support\Facades\Auth::login($user);
$employee=App\Services\Inventory\InventoryData::insert('employees',['name'=>'Ana Martínez','salary'=>'0','email'=>'tech@example.test','phone'=>'3121110000']);
$other=App\Services\Inventory\InventoryData::insert('employees',['name'=>'Luis Hernández','salary'=>'0','email'=>'tech2@example.test','phone'=>'3121110001']);
$ledger=app(App\Services\Technicians\EarningsService::class);
for($i=0;$i<24;$i++) {
 $event=App\Models\Event::create(['date'=>now()->toDateString(),'event_date'=>now()->subDays(30+$i),'client_name'=>'Celebración familiar '.($i+1),'phone'=>'3122220000','event_address'=>'Salón']);$event->forceFill(['status'=>'closed'])->save();$event->employees()->attach($employee);
 if($i<3) $ledger->configure($user,$employee,$event->id,['base'=>'1000.25','version'=>0]);
 if($i===0) $ledger->pay($user,['employee_id'=>$employee,'idempotency_key'=>(string)Illuminate\Support\Str::uuid(),'method'=>'transfer','paid_on'=>now()->toDateString(),'allocations'=>[['event_id'=>$event->id,'amount'=>'200.10']]]);
 if($i===1) { $event->employees()->attach($other);$ledger->configure($user,$other,$event->id,['base'=>'700','version'=>0]); }
}
$future=App\Models\Event::create(['date'=>now()->toDateString(),'event_date'=>now()->addDays(15),'client_name'=>'Fiesta de fin de año','phone'=>'3122220000','event_address'=>'Salón']);$future->forceFill(['status'=>'confirmed'])->save();$future->employees()->attach($employee);$ledger->configure($user,$employee,$future->id,['base'=>'800','version'=>0]);
app(App\Services\Technicians\ReconciliationService::class)->rate($user,$employee,['base'=>'650','version'=>0]);
app(Illuminate\Foundation\Vite::class)->useHotFile('/private/tmp/psr-no-earnings-hot');view()->share('errors',new Illuminate\Support\ViewErrorBag);
foreach(['technicians','events','unreviewed','upcoming','history','payment','advance','configure','reconcile'] as $view) {
 $request=Illuminate\Http\Request::create('/technician-payments?view='.$view.(in_array($view,['payment','advance','configure','reconcile','history'],true)?'&employee_id='.$employee:''));$request->setUserResolver(fn()=>$user);$request->setLaravelSession(app('session')->driver());$app->instance('request',$request);
 $html=app(App\Http\Controllers\Technicians\EarningsController::class)->index($request)->render();
 $html=preg_replace_callback('~(?:https?://[^/"\s]+)?/build/([^"\s]+)~',fn($m)=>'file://'.getcwd().'/public/build/'.$m[1],$html);
 $html=str_replace('</head>', '<script>HTMLFormElement.prototype.submit=function(){window.financialSubmission={action:this.action,fields:[...new FormData(this)]};};</script></head>',$html);
 file_put_contents('/private/tmp/psr-technician-'.$view.'.html',$html);
}
echo "Rendered 9 financial views using isolated data.\n";
