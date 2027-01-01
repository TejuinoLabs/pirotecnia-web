<?php

namespace App\Http\Middleware;

use App\Services\Authorization\AuthorizationService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Outer boundary for legacy routes; resource/domain services still check individual objects. */
class AuthorizationBoundary
{
    public function handle(Request $r, Closure $next)
    {
        $r->attributes->set('authorization_request_id', (string) Str::uuid());
        $class = $r->route()?->getControllerClass();
        $action = $r->route()?->getActionMethod();
        // Public receipts validate their own temporary signature and do not depend on a visitor's session/context.
        if ($class === \App\Http\Controllers\PublicReceiptController::class && $r->isMethod('GET')) {
            return $next($r);
        }
        if ($class === \App\Http\Controllers\Website\PosPaymentResultController::class && $r->isMethod('GET')) {
            return $next($r);
        }
        // Public payment capabilities are validated by tracking access or provider signature.
        if ($class === \App\Http\Controllers\Website\PublicPaymentController::class && $r->isMethod('POST') && in_array($action, ['start', 'webhook'], true)) {
            return $next($r);
        }
        $credentialRoute = $class && str_contains($class, '\\Auth\\');
        $user = $r->user();
        if ($user) {
            $identity = DB::table('users')->where('id', $user->id)->first();
            $active = $identity && $identity->status === 'active';
            $invalidSession = $r->hasSession() && (! $active || (int) $r->session()->get('authorization_session_version', 0) !== (int) ($identity->session_version ?? 0));
            if ($invalidSession) {
                \Illuminate\Support\Facades\Auth::guard('web')->logout();
                $r->session()->invalidate();
                $r->session()->regenerateToken();
                $user = null;
                if (! $credentialRoute) {
                    abort($active ? 401 : 403, 'Tu sesión fue revocada o la cuenta está desactivada. Inicia sesión nuevamente.');
                }
            } else {
                abort_unless($active, 403, 'La cuenta está desactivada.');
            }
        }
        if ($user && ! $credentialRoute) {
            app(\App\Services\Authorization\NavigationContext::class)->guard($user, $r);
        }
        if (! $class || ! str_starts_with($class, 'App\\')) {
            return $next($r);
        }
        $short = class_basename($class);
        $read = in_array($action, ['index', 'show', 'create', 'edit', 'catalogo', 'getEventsByEmployee', 'profile']);
        if ($user && ! $r->isMethod('GET') && $r->has('advance') && ! (($short ?? class_basename($class ?? '')) === 'EventChangeController' || (in_array($short ?? class_basename($class ?? ''), ['AdminIntegrationController', 'EventController']) && in_array($action, ['update', 'updateEvent']))) && ! app(AuthorizationService::class)->allows($user, 'events.financial.manage')) {
            $id = $r->route('id') ?? $r->route('event');
            $old = $id ? DB::table('events')->where('id', $id)->value('advance') : 0;
            abort_unless((string) ($r->input('advance') ?: 0) === (string) ($old ?: 0), 403, 'El anticipo requiere autorización financiera independiente.');
        }
        if ($short === 'StallController' || ($short === 'InventoryController')) {
            abort(410, 'Usa el módulo operativo autorizado; esta ruta heredada fue retirada.');
        }
        if ($short === 'ProductAdminCatalogController' && in_array($action, ['labels', 'labelSearch', 'labelPreview', 'labelPdf', 'labelPrint', 'labelTemplates', 'saveLabelTemplate', 'deleteLabelTemplate'])) {
            abort_unless($user && app(AuthorizationService::class)->allows($user, 'products.manage'), 403);

            return $next($r);
        }
        if ($short === 'ProductSearchController' && $action === 'options') {
            // Read-only catalog projection; the action checks its supported consumer permissions.
            return $next($r);
        }
        // These surfaces enforce action+resource scopes in their services.
        if (in_array($short, ['ExperienceAdminController', 'ShowDesignController', 'EffectBuilderController', 'EffectExportController', 'PaymentIntegrationController', 'PosPaymentController', 'PosContinuityController', 'PublicReceiptController', 'PosAccountController', 'PosAccountTokenController', 'ConsignmentController', 'EventChangeController', 'EventTechnicianSheetController', 'EventOperationEvidenceController', 'EventOperationDocumentController', 'EventOperationControlController', 'EventEquipmentController', 'EventCustodyController', 'EventDepartureController', 'CollaborationController', 'ShipmentController', 'PurchaseCaptureController', 'ProductIdentificationController', 'EarningsController', 'ProductPresentationController', 'ProductCsvController', 'InventoryOperationsController', 'CommercialController', 'IntelligentInventoryController', 'OperationalInventoryController', 'EventPackageContractController', 'InventoryCatalogController', 'DeparturePassController', 'TechnicianMobileController', 'MobileEventController', 'MobileController', 'CashierController', 'PublicRequestController', 'AdjustmentRequestController', 'AuthorizationController'])) {
            return $next($r);
        }
        if (str_contains($class, '\\Auth\\') || $short === 'AuthController') {
            return $next($r);
        }
        if (in_array($short, ['NotificationController', 'UserController']) && str_contains($class, '\\API\\')) {
            return $next($r);
        }
        if (in_array($short, ['WebsiteMediaController', 'OrganizerController', 'OrganizerAdminController', 'PublicPromotionController', 'PromotionAdminController', 'WebsitePageController', 'PublicWebsiteController', 'PublicCatalogController', 'WebsitePlatformController', 'WebsitePlatformAdminController', 'WebsiteIdentityController', 'GuestEventController', 'WebsiteCustomerController', 'WebsiteAnalyticsController'])) {
            // These controllers project explicitly reviewed website content only.
            return $next($r);
        }
        if ($short === 'WebsiteAdminController' && $action === 'products') {
            $permission = 'website.products.manage';
        } elseif (in_array($short, ['WebsiteAdminController', 'CustomerCatalogController'])) {
            $permission = 'settings.manage';
        } elseif ($short === 'PerformanceController') {
            $permission = 'platform.admin';
        } elseif ($short === 'DashboardController' && $r->is('home')) {
            return $next($r);
        } elseif ($short === 'DashboardController') {
            $permission = str_contains($class, 'Presentation') ? 'events.view_assigned' : 'dashboard.view';
        } elseif ($short === 'EventController') {
            if (in_array($action, ['update', 'updateEvent']) && str_contains($class, '\\API\\')) {
                app(\App\Services\Admin\AdminEventService::class)->authorizeUpdate((int) ($r->route('id') ?? $r->route('event')), $r->all(), $user->id);

                return $next($r);
            }
            if (in_array($action, ['show', 'eventDetails'])) {
                abort_unless($user && (app(\App\Services\Authorization\EventAccess::class)->any($user, 'events.view') || app(\App\Services\Authorization\EventAccess::class)->any($user, 'events.view_assigned') || app(\App\Services\Authorization\EventAccess::class)->any($user, 'events.preparation.view')), 403);

                return $next($r);
            }
            $permission = $action === 'getEventsByEmployee' ? 'events.view_assigned' : (in_array($action, ['index', 'showByWhatsapp', 'showContract', 'pdf']) ? 'events.view' : 'events.manage');
        } elseif ($short === 'UserController') {
            $permission = str_contains(strtolower($action), 'employee') ? ($read ? 'employees.view' : 'employees.manage') : ($read ? 'users.view' : 'users.update');
        } elseif ($short === 'EmployeeController') {
            $permission = $read ? 'employees.view' : 'employees.manage';
        } elseif ($short === 'ProductController') {
            if ($action === 'catalogo') {
                return $next($r);
            }$permission = $read ? 'products.view' : 'products.manage';
        } elseif ($short === 'EquipmentController') {
            $permission = $read ? 'equipment.view' : 'equipment.manage';
        } elseif (in_array($short, ['PackageEditionController','PackageCatalogImportController'])) {
            $permission = 'packages.manage';
        } elseif ($short === 'PackageController') {
            $permission = $read ? 'packages.view' : 'packages.manage';
        } elseif ($short === 'PurchaseController') {
            $permission = $read ? 'purchases.view' : 'purchases.create';
        } elseif ($short === 'SaleController') {
            $permission = $read ? 'sales.view' : 'sales.manage';
        } elseif ($short === 'AdminIntegrationController') {
            if ($action === 'updateEvent') {
                app(\App\Services\Admin\AdminEventService::class)->authorizeUpdate((int) $r->route('id'), $r->all(), $user->id);

                return $next($r);
            }
            $permission = $action === 'savePackage' ? 'packages.manage' : ($action === 'employees' ? 'events.assign_staff' : 'events.manage');
        } elseif ($short === 'AdminCatalogController') {
            $permission = $read ? 'events.view' : 'settings.manage';
        } elseif ($short === 'AdminMediaController') {
            $permission = in_array($action, ['download', 'productImage'], true) ? null : 'events.manage';
        } elseif ($short === 'OperationalInventoryPanelController') {
            $permission = $r->route('section') === 'event-operations' ? null : ($r->route('section') === 'audit' ? 'audit.view' : (($action === 'consolidated' || in_array($r->route('section'), ['events', 'preparation'], true) || $r->route('event')) ? 'events.prepare' : 'inventory.view'));
        } elseif ($short === 'InventorySettingsController') {
            $permission = 'products.view';
        } elseif (in_array($short, ['SettingsController', 'SetupWizardController', 'MenuController', 'ProductRoleController', 'EventTypeController', 'ExperienceLevelController', 'ClientTypeController', 'MobileProtocolUpgradeController'])) {
            $permission = 'settings.manage';
        } elseif ($short === 'ProductAuthoringController') {
            // Content files have their own read policy; all authoring writes require product management.
            $permission = in_array($action, ['contentMedia', 'contentPrimary'], true) ? null : 'products.manage';
        } elseif ($short === 'SearchController') {
            $permission = 'platform.admin';
        } elseif ($short === 'ChatbotWaController') {
            return $next($r);
        } else {
            $permission = 'platform.admin';
        }
        if ($permission !== null) {
            abort_unless($user, 401);
            if (in_array($permission, ['events.view', 'events.view_assigned']) && in_array($short, ['EventController'])) {
                abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($user, $permission), 403);
            } elseif ($short === 'OperationalInventoryPanelController' && in_array($r->route('section'), ['events', 'preparation', 'event-operations'])) {
                abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($user, 'events.preparation.view'), 403);
            } else {
                app(\App\Services\Inventory\InventoryAccess::class)->authorize($user, $permission);
            }
        }

        return $next($r);
    }
}
