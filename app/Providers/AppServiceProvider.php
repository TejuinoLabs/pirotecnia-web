<?php

namespace App\Providers;

use App\Core\Data\Repositories\EmployeeRepositoryInterface;
use App\Core\Data\Repositories\EquipmentRepositoryInterface;
use App\Core\Data\Repositories\EventRepositoryInterface;
use App\Core\Data\Repositories\InventoryRepositoryInterface;
use App\Core\Data\Repositories\PackageRepositoryInterface;
use App\Core\Data\Repositories\ProductRepositoryInterface;
use App\Core\Data\Repositories\PurchaseRepositoryInterface;
use App\Core\Domains\Repositories\EloquentEmployeeRepository;
use App\Core\Domains\Repositories\EloquentEquipmentRepository;
use App\Core\Domains\Repositories\EloquentEventRepository;
use App\Core\Domains\Repositories\EloquentInventoryRepository;
use App\Core\Domains\Repositories\EloquentPackageRepository;
use App\Core\Domains\Repositories\EloquentProductRepository;
use App\Core\Domains\Repositories\EloquentPurchaseRepository;
use App\Domain\Employees\Dashboard\Contracts\DashboardRepository;
use App\Domain\Employees\Events\Contracts\EventRepository;
use App\Infraestructure\Persistence\Eloquent\Repositories\EloquentDashboard;
use App\Infraestructure\Persistence\Eloquent\Repositories\EloquentEvents;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Services\Inventory\EventRealPreparation::class);
        $this->app->scoped(\App\Services\Inventory\EventRequirementValidation::class);
        $this->app->scoped(\App\Services\Packages\PackageEditions::class);
        $this->app->scoped(\App\Services\Products\ProductContentService::class);
        $this->app->scoped(\App\Services\Security\EncryptedRecordReader::class);
        $this->app->scoped(\App\Services\Promotions\CustomerIdentityResolver::class);
        $this->app->singleton(\App\Services\Inventory\InventoryTransaction::class);
        $this->app->bind(\App\Services\Commercial\CommercialInterpreter::class, \App\Services\Commercial\OpenAiCommercialInterpreter::class);
        $this->app->bind(\App\Services\IntelligentInventory\CaptureTranscriber::class, \App\Services\IntelligentInventory\OpenAiCaptureInterpreter::class);
        $this->app->bind(\App\Services\IntelligentInventory\CaptureInterpreter::class, \App\Services\IntelligentInventory\OpenAiCaptureInterpreter::class);
        $this->app->bind(EventRepositoryInterface::class, EloquentEventRepository::class);
        $this->app->bind(EmployeeRepositoryInterface::class, EloquentEmployeeRepository::class);
        $this->app->bind(EquipmentRepositoryInterface::class, EloquentEquipmentRepository::class);
        $this->app->bind(InventoryRepositoryInterface::class, EloquentInventoryRepository::class);
        $this->app->bind(PackageRepositoryInterface::class, EloquentPackageRepository::class);
        $this->app->bind(ProductRepositoryInterface::class, EloquentProductRepository::class);
        $this->app->bind(PurchaseRepositoryInterface::class, EloquentPurchaseRepository::class);
        $this->app->bind(DashboardRepository::class, EloquentDashboard::class);
        $this->app->bind(EventRepository::class, EloquentEvents::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\Gate::policy(\App\Models\ShowDesign::class, \App\Policies\ShowDesignPolicy::class);
        \Illuminate\Support\Facades\RateLimiter::for('pos', function (\Illuminate\Http\Request $r) {
            $path = $r->path();
            $method = $r->method();
            $bucket = match (true) {
                str_ends_with($path, '/incidents') => 'diagnostics',
                str_ends_with($path, '/session') || str_ends_with($path, '/recovery/bootstrap') => 'session',
                in_array($method, ['GET', 'HEAD']) => 'read',
                str_ends_with($path, '/activate') => 'read',
                $method === 'PUT' && preg_match('#/(?:drafts|accounts)/[a-f0-9-]{36}$#D', $path) => 'sync',
                (bool) preg_match('#/(?:prices|catalog-capture|stock-requests)$#D', $path) => 'catalog',
                default => 'financial',
            };

            return \Illuminate\Cache\RateLimiting\Limit::perMinute(config('pos.continuity.limits.'.$bucket, 90))->by('pos:'.$bucket.':'.($r->user()?->id ?? $r->ip()));
        });

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event) {
            if ($event->guard === 'web' && request()->hasSession()) {
                request()->session()->put('authorization_session_version', (int) (\Illuminate\Support\Facades\DB::table('users')->where('id', $event->user->id)->first()->session_version ?? 0));
            }
        });
        \Illuminate\Support\Facades\Gate::define('scoped-access', [\App\Policies\ScopedAccessPolicy::class, 'act']);

        foreach (array_keys(\App\Services\Authorization\PermissionCatalog::all()) as $permission) {
            \Illuminate\Support\Facades\Gate::define($permission, fn ($user) => app(\App\Services\Authorization\AuthorizationService::class)->allows($user, $permission));
        }
        \Livewire\Livewire::addPersistentMiddleware([\App\Http\Middleware\AuthorizationBoundary::class]);
        if (config('performance.enabled')) {
            \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) {
                if ($this->app->bound('request')) {
                    $this->app['request']->attributes->get(\App\Services\Performance\RequestMetrics::class)?->record($query);
                }
            });
        }
    }
}
