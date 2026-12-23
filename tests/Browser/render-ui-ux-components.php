<?php

// Render production Blade components against an empty, isolated runtime.
putenv('APP_ENV=testing');
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=:memory:');
putenv('SESSION_DRIVER=array');
putenv('CACHE_STORE=array');
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$paginator = new \Illuminate\Pagination\LengthAwarePaginator([], 100, 10, 2, ['path' => '/fixture']);
echo \Illuminate\Support\Facades\Blade::render('<x-panel.pagination :paginator="$paginator" />', compact('paginator'));
