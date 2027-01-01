<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Chatbot\ChatbotWaController;
use App\Http\Controllers\Panel\ClientTypeController;
use App\Http\Controllers\Panel\DashboardController;
use App\Http\Controllers\Panel\EquipmentController;
use App\Http\Controllers\Panel\EventController;
use App\Http\Controllers\Panel\EventTypeController;
use App\Http\Controllers\Panel\ExperienceLevelController;
use App\Http\Controllers\Panel\InventoryController;
use App\Http\Controllers\Panel\MenuController;
use App\Http\Controllers\Panel\PackageController;
use App\Http\Controllers\Panel\ProductController;
use App\Http\Controllers\Panel\ProductRoleController;
use App\Http\Controllers\Panel\PurchaseController;
use App\Http\Controllers\Panel\SaleController;
use App\Http\Controllers\Panel\SearchController;
use App\Http\Controllers\Panel\UserController;
use App\Presentation\Http\Controllers\Web\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/', [\App\Http\Controllers\Website\WebsitePageController::class, 'index'])->name('website.home');
Route::get('/sitemap.xml', [\App\Http\Controllers\Website\WebsitePageController::class, 'sitemap'])->name('website.sitemap');
Route::get('/robots.txt', [\App\Http\Controllers\Website\WebsitePageController::class, 'robots'])->name('website.robots');
Route::get('/sitio/medios/{content}', [\App\Http\Controllers\Website\PublicWebsiteController::class, 'media'])->whereNumber('content')->name('website.media');

Route::get('/disponibilidad/datos', [\App\Http\Controllers\Website\WebsitePlatformController::class, 'availabilityData'])->middleware('throttle:120,1')->name('website.availability.data');
Route::get('/organiza-tu-evento/resultado/{uuid}',[\App\Http\Controllers\Website\OrganizerController::class,'submissionResult'])->whereUuid('uuid')->middleware('throttle:60,1')->name('organizer.result');
Route::get('/organiza-tu-evento/geografia',[\App\Http\Controllers\Website\OrganizerController::class,'geography'])->middleware('throttle:120,1')->name('organizer.geography');
Route::get('/organiza-tu-evento/opciones',[\App\Http\Controllers\Website\OrganizerController::class,'options'])->middleware('throttle:120,1')->name('organizer.options');
Route::get('/organiza-tu-evento', [\App\Http\Controllers\Website\OrganizerController::class, 'form'])->middleware('throttle:60,1')->name('organizer.form');
Route::post('/organiza-tu-evento/estimacion', [\App\Http\Controllers\Website\OrganizerController::class, 'estimate'])->middleware('throttle:60,1')->name('organizer.estimate');
Route::get('/paquetes/catalogo.pdf',[\App\Http\Controllers\Website\OrganizerController::class,'catalogPdf'])->middleware('throttle:12,1')->name('organizer.packages.pdf');
Route::get('/paquetes', [\App\Http\Controllers\Website\OrganizerController::class, 'packages'])->name('organizer.packages');
Route::get('/paquetes/{profile}/{slug}', [\App\Http\Controllers\Website\OrganizerController::class, 'package'])->whereNumber('profile')->name('organizer.package');
Route::get('/catalogo/comercial/{profile}/{slug}', [\App\Http\Controllers\Website\OrganizerController::class, 'product'])->whereNumber('profile')->name('organizer.product');
Route::get('/galeria/contenido/{content}', [\App\Http\Controllers\Website\PublicWebsiteController::class, 'galleryContent'])->whereNumber('content')->name('website.gallery-content');
Route::get('/galeria', [\App\Http\Controllers\Website\OrganizerController::class, 'gallery'])->name('organizer.gallery');
Route::get('/galeria/video/{media}', [\App\Http\Controllers\Website\OrganizerController::class, 'portfolioVideo'])->whereNumber('media')->name('organizer.portfolio.video');
Route::get('/galeria/{portfolio}/{slug}', [\App\Http\Controllers\Website\OrganizerController::class, 'portfolio'])->whereNumber('portfolio')->name('organizer.portfolio');
Route::get('/portafolio/medios/{media}', [\App\Http\Controllers\Website\OrganizerController::class, 'media'])->whereNumber('media')->name('organizer.media');
Route::get('/propuesta-comercial/{version}', [\App\Http\Controllers\Website\OrganizerController::class, 'quote'])->whereUuid('version')->middleware('throttle:60,1')->name('organizer.quote');
Route::post('/propuesta-comercial/{version}', [\App\Http\Controllers\Website\OrganizerController::class, 'answer'])->whereUuid('version')->middleware('throttle:10,1')->name('organizer.answer');
Route::middleware(['auth:web', 'auth.session'])->prefix('panel/organizador')->name('organizer.admin.')->group(function () {
    $c = \App\Http\Controllers\Website\OrganizerAdminController::class;
    Route::get('/', [$c, 'index'])->name('index');
    Route::get('/contenido/{kind}/{subject}', [$c, 'profile'])->where('kind', 'product|package')->whereNumber('subject')->name('profile');
    Route::post('/contenido/{kind}/{subject}', [$c, 'saveProfile'])->where('kind', 'product|package')->whereNumber('subject')->name('profile.save');
    Route::get('/vista-previa/ficha/{profile}', [$c, 'previewProfile'])->whereNumber('profile')->name('profile.preview');
    Route::get('/portafolio/nuevo', [$c, 'portfolio'])->name('portfolio.create');
    Route::post('/portafolio/nuevo', [$c, 'savePortfolio'])->name('portfolio.store');
    Route::get('/portafolio/{id}', [$c, 'portfolio'])->whereNumber('id')->name('portfolio.edit');
    Route::post('/portafolio/{id}', [$c, 'savePortfolio'])->whereNumber('id')->name('portfolio.update');
    Route::get('/vista-previa/portafolio/{portfolio}', [$c, 'previewPortfolio'])->whereNumber('portfolio')->name('portfolio.preview');
    Route::get('/medios/{media}', [$c, 'media'])->whereNumber('media')->name('media');
    Route::post('/solicitudes/{id}/revision', [$c, 'review'])->whereNumber('id')->name('review');
    Route::post('/solicitudes/{id}/cotizacion', [$c, 'quote'])->whereNumber('id')->name('quote');
    Route::post('/solicitudes/{id}/convertir', [$c, 'convert'])->whereNumber('id')->name('convert');
    Route::get('/cotizacion/{version}', [$c, 'viewQuote'])->whereUuid('version')->name('quote.view');
    Route::post('/configuracion', [$c, 'configuration'])->name('configuration');
    Route::post('/servicios', [$c, 'service'])->name('service');
    Route::post('/tipos', [$c, 'eventType'])->name('event-type');
    Route::post('/video-preview', [$c, 'videoPreview'])->name('video-preview');
});

Route::get('/eventos/solicitar', [\App\Http\Controllers\Website\WebsitePlatformController::class, 'requestForm'])->name('website.event-request');
Route::post('/eventos/solicitar', [\App\Http\Controllers\Website\WebsitePlatformController::class, 'submit'])->middleware('throttle:6,1')->name('website.event-request.submit');
Route::get('/eventos/seguimiento/{token}', [\App\Http\Controllers\Website\WebsitePlatformController::class, 'tracking'])->where('token', '[A-Za-z0-9_-]{80,2048}')->middleware('throttle:60,1')->name('website.event-tracking');
Route::get('/disponibilidad', [\App\Http\Controllers\Website\WebsitePlatformController::class, 'calendar'])->middleware('throttle:60,1')->name('website.availability');
Route::middleware(['auth:web', 'auth.session'])->group(function () {
    Route::get('/mi-cuenta', [\App\Http\Controllers\Website\WebsiteCustomerController::class, 'index'])->middleware('auth.session')->name('website.portal');
    Route::get('/mi-cuenta/solicitudes/{id}', [\App\Http\Controllers\Website\WebsiteCustomerController::class, 'requestDetail'])->whereNumber('id')->name('website.customer.request');
    Route::post('/mi-cuenta/solicitudes/{id}/aceptar', [\App\Http\Controllers\Website\WebsiteCustomerController::class, 'accept'])->whereNumber('id')->middleware('throttle:20,1')->name('website.customer.accept');
    Route::post('/mi-cuenta/acciones/{type}', [\App\Http\Controllers\Website\WebsiteCustomerController::class, 'action'])->middleware('throttle:20,1')->name('website.customer.action');
    Route::get('/mi-cuenta/cuentas/{account}', [\App\Http\Controllers\Website\WebsiteCustomerController::class, 'statement'])->whereNumber('account')->name('website.customer.statement');
    Route::post('/mi-cuenta/perfil', [\App\Http\Controllers\Website\WebsiteCustomerController::class, 'profile'])->name('website.customer.profile');
    Route::post('/mi-cuenta/sesiones', [\App\Http\Controllers\Website\WebsiteCustomerController::class, 'sessions'])->middleware('throttle:5,1')->name('website.customer.sessions');
    Route::post('/mi-cuenta/notificaciones/{id}/leida', [\App\Http\Controllers\Website\WebsiteCustomerController::class, 'readNotification'])->whereUuid('id')->name('website.customer.notification.read');
    Route::get('/mi-cuenta/eventos/{event}', [\App\Http\Controllers\Website\WebsitePlatformController::class, 'event'])->whereNumber('event')->name('website.portal.event');
    Route::get('/mi-cuenta/eventos/{event}/contrato', [\App\Http\Controllers\Website\WebsitePlatformController::class, 'contract'])->whereNumber('event')->name('website.portal.contract');
    Route::get('/panel/website', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'index'])->name('website.platform');
    Route::post('/panel/website/solicitudes/{id}', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'review'])->whereNumber('id')->name('website.platform.review');
    Route::post('/panel/website/clientes', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'customerAccess'])->name('website.platform.customer');
    Route::post('/panel/website/eventos', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'eventAccess'])->name('website.platform.event');
    Route::post('/panel/website/disponibilidad', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'availability'])->name('website.platform.availability');
    Route::post('/panel/website/solicitudes/{id}/cotizacion', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'quotation'])->whereNumber('id')->name('website.platform.quotation');
    Route::post('/panel/website/acciones/{id}', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'reviewAction'])->whereNumber('id')->name('website.platform.action');
    Route::post('/panel/website/comunidad', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'recognition'])->name('website.platform.recognition');
    Route::post('/panel/website/comunidad/{id}/retirar', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'revokeRecognition'])->whereNumber('id')->name('website.platform.recognition.revoke');
    Route::get('/panel/website/fotos-solicitud/{id}', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'media'])->whereNumber('id')->name('website.platform.request-media');
    Route::post('/panel/website/catalogo/{product}', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'catalogPublication'])->whereNumber('product')->name('website.platform.catalog');
    Route::post('/panel/website/configuration', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'configuration'])->name('website.platform.configuration');
    Route::post('/panel/website/corporativo', [\App\Http\Controllers\Website\WebsitePlatformAdminController::class, 'seed'])->name('website.platform.seed');
});

Route::get('/consultar-evento', [\App\Http\Controllers\Website\GuestEventController::class, 'index'])->name('website.guest');
Route::post('/consultar-evento/codigo', [\App\Http\Controllers\Website\GuestEventController::class, 'send'])->middleware('throttle:6,1')->name('website.guest.send');
Route::post('/consultar-evento/verificar', [\App\Http\Controllers\Website\GuestEventController::class, 'verify'])->middleware('throttle:10,1')->name('website.guest.verify');
Route::get('/consultar-evento/mi-solicitud', [\App\Http\Controllers\Website\GuestEventController::class, 'show'])->name('website.guest.show');
Route::get('/consultar-evento/contrato', [\App\Http\Controllers\Website\GuestEventController::class, 'contract'])->middleware('throttle:30,1')->name('website.guest.contract');
Route::post('/consultar-evento/aceptar', [\App\Http\Controllers\Website\GuestEventController::class, 'accept'])->middleware('throttle:10,1')->name('website.guest.accept');
Route::post('/consultar-evento/cerrar', [\App\Http\Controllers\Website\GuestEventController::class, 'logout'])->name('website.guest.logout');
Route::get('/mi-cuenta/registro', [\App\Http\Controllers\Website\WebsiteIdentityController::class, 'registerForm'])->middleware('guest')->name('website.register');
Route::post('/mi-cuenta/registro', [\App\Http\Controllers\Website\WebsiteIdentityController::class, 'register'])->middleware(['guest', 'throttle:5,1'])->name('website.register.submit');
Route::get('/mi-cuenta/recuperar', [\App\Http\Controllers\Website\WebsiteIdentityController::class, 'forgotForm'])->name('website.password.request');
Route::post('/mi-cuenta/recuperar', [\App\Http\Controllers\Website\WebsiteIdentityController::class, 'forgot'])->middleware('throttle:5,1')->name('website.password.email');
Route::get('/mi-cuenta/nueva-contrasena/{token}', [\App\Http\Controllers\Website\WebsiteIdentityController::class, 'resetForm'])->name('website.password.reset');
Route::post('/mi-cuenta/nueva-contrasena', [\App\Http\Controllers\Website\WebsiteIdentityController::class, 'reset'])->middleware('throttle:5,1')->name('website.password.update');
Route::middleware(['auth:web', 'auth.session'])->group(function () {
    Route::get('/mi-cuenta/verificar-correo', [\App\Http\Controllers\Website\WebsiteIdentityController::class, 'verificationForm'])->name('website.email.notice');
    Route::post('/mi-cuenta/verificar-correo', [\App\Http\Controllers\Website\WebsiteIdentityController::class, 'verify'])->middleware('throttle:10,1')->name('website.email.verify');
    Route::post('/mi-cuenta/reenviar-codigo', [\App\Http\Controllers\Website\WebsiteIdentityController::class, 'resend'])->middleware('throttle:5,1')->name('website.email.send');
});

// Auth
Route::get('/login', [AuthController::class, 'login'])->name('login');
Route::get('/acceso/invitacion/{invitation}', [\App\Http\Controllers\Auth\AccessInvitationController::class, 'show'])->whereUuid('invitation')->middleware('throttle:20,1')->name('access.invitation.show');
Route::post('/acceso/invitacion/{invitation}', [\App\Http\Controllers\Auth\AccessInvitationController::class, 'accept'])->whereUuid('invitation')->middleware('throttle:10,1')->name('access.invitation.accept');
Route::post('/login', [AuthController::class, 'loginSubmit'])->name('login.submit');
Route::get('/register', [AuthController::class, 'register'])->name('register');
Route::post('/register', [AuthController::class, 'registerSubmit'])->name('register.submit');

// Older mobile apps open PDF URLs in an external browser without Passport headers.
Route::get('documentos/operacion/revisiones/{document}', [\App\Http\Controllers\EventOperationPdfController::class, 'revision'])->whereNumber('document')->withoutMiddleware(\App\Http\Middleware\AuthorizationBoundary::class)->middleware(['auth', \App\Http\Middleware\EventOperationErrors::class, 'throttle:60,1'])->name('events.operations.revision');
Route::get('documentos/operacion/{token}.pdf', \App\Http\Controllers\EventOperationPdfController::class)->where('token', '[A-Za-z0-9_-]{80,2048}')->withoutMiddleware(\App\Http\Middleware\AuthorizationBoundary::class)->middleware([\App\Http\Middleware\EventOperationErrors::class, 'throttle:60,1'])->name('events.operations.document');
Route::get('documentos/eventos/{token}.pdf', \App\Http\Controllers\MobileEventPdfController::class)
    ->where('token', '[A-Za-z0-9_-]{80,2048}')
    ->withoutMiddleware(\App\Http\Middleware\AuthorizationBoundary::class)
    ->middleware('throttle:60,1')->name('events.pdf.mobile');

// Only possession of a valid, purpose-scoped encrypted token grants the customer PDF.
Route::get('contratos/{token}', \App\Http\Controllers\PublicEventContractController::class)
    ->where('token', '[A-Za-z0-9_-]{80,1024}')
    ->withoutMiddleware(\App\Http\Middleware\AuthorizationBoundary::class)
    ->middleware('throttle:60,1')->name('contracts.public');
// Compatibility with a WhatsApp URL-button base that uses the old path, now with a token.
Route::get('eventDetailsContract/{token}', \App\Http\Controllers\PublicEventContractController::class)
    ->where('token', '[A-Za-z0-9_-]{80,1024}')
    ->withoutMiddleware(\App\Http\Middleware\AuthorizationBoundary::class)
    ->middleware('throttle:60,1');

// Public compatibility for customer links that were already shared with a numeric ID.
Route::get('eventDetailsContract/{id}', [\App\Http\Controllers\PublicEventContractController::class, 'legacy'])
    ->whereNumber('id')
    ->withoutMiddleware(\App\Http\Middleware\AuthorizationBoundary::class)
    ->middleware('throttle:30,1')->name('showContract');

Route::get('eventDetails/{id}', [EventController::class, 'showByWhatsapp'])->middleware('auth')->name('showByWhatsapp');

// Preserve shared links without exposing unreviewed legacy PDFs or operational data.
Route::get('/cashier/solicitudes/{id}/colaborar', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'staffPage'])->middleware('auth')->whereNumber('id');
Route::post('/pedido/{token}/collaboration/read', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'customerRead'])->middleware('throttle:60,1');
Route::get('/pedido/{token}/shipments', [\App\Http\Controllers\PublicCatalog\ShipmentController::class, 'customer'])->middleware('throttle:60,1');
Route::get('/pedido/{token}/events', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'customerEvents'])->middleware('throttle:60,1');
Route::post('/pedido/{token}/challenge', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'challenge'])->middleware('throttle:6,1');
Route::post('/pedido/{token}/verify', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'verify'])->middleware('throttle:12,1');
Route::match(['GET', 'POST'], '/pedido/{token}/collaboration', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'customer'])->middleware('throttle:60,1');
Route::get('/pedido/{token}', [\App\Http\Controllers\Website\PublicCatalogController::class, 'tracking'])->where('token', '[A-Za-z0-9_-]{80,2048}')->middleware('throttle:60,1')->name('public-request.tracking');
Route::get('/pedido/{token}/nota', [\App\Http\Controllers\Website\PublicCatalogController::class, 'receipt'])->where('token', '[A-Za-z0-9_-]{80,2048}')->middleware('throttle:60,1')->name('public-request.receipt');
Route::get('/pedido/{token}/editar', fn (string $token) => redirect('/catalogo?'.http_build_query(['solicitud' => $token]).'#carrito')->header('Cache-Control', 'private, no-store'));
Route::match(['GET', 'POST', 'DELETE'], '/pedido/{token}/borrador', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'draft'])->middleware('throttle:90,1');
Route::get('/catalogo', [\App\Http\Controllers\Website\PublicCatalogController::class, 'index']);
Route::match(['GET', 'POST'], '/catalogo/carrito', [\App\Http\Controllers\Website\PublicCatalogController::class, 'cart'])->middleware(['auth:web', 'auth.session', 'throttle:120,1']);
Route::get('/catalogo/datos', [\App\Http\Controllers\Website\PublicCatalogController::class, 'data'])->middleware('throttle:60,1');
// Isolate order attempts from catalog reads and other public numeric throttles.
Route::post('/catalogo/solicitudes', [\App\Http\Controllers\Website\PublicCatalogController::class, 'store'])->middleware('throttle:6,1,public-catalog-orders:');
Route::get('/catalogo/productos/{product}/imagen', [\App\Http\Controllers\Website\PublicCatalogController::class, 'image'])->whereNumber('product')->middleware('throttle:120,1');

Route::get('legal/privacy_policy', [\App\Http\Controllers\Website\WebsitePageController::class, 'legal'])->defaults('slug', 'privacy_policy')->name('legal.privacy_policy');

Route::get('legal/terms_of_service', [\App\Http\Controllers\Website\WebsitePageController::class, 'legal'])->defaults('slug', 'terms_of_service')->name('legal.terms_of_service');
Route::get('legal/{slug}', [\App\Http\Controllers\Website\WebsitePageController::class, 'legal'])->where('slug', '[a-z0-9_-]+')->name('website.legal');
Route::get('/webhook', [ChatbotWaController::class, 'webhook']);
Route::post('/webhook', [ChatbotWaController::class, 'recibe']);

// Removed obsolete unauthenticated test mutation endpoint.

Route::middleware('auth')->group(function () {
    Route::get('/logout', [AuthController::class, 'logout'])->name('logout');

    // Dashboard
    Route::get('/home', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/panel/search', [SearchController::class, 'index'])->name('search.global');
    Route::get('/panel/users', [UserController::class, 'index'])->name('users.index');
    Route::get('/panel/employees', [UserController::class, 'indexEmployees'])->name('employees.index');
    Route::get('/panel/events/{event}/changes', [\App\Http\Controllers\Panel\EventChangeController::class, 'show'])->whereNumber('event');
    Route::post('/panel/events/{event}/changes/update', [\App\Http\Controllers\Panel\EventChangeController::class, 'update'])->whereNumber('event');
    Route::post('/panel/events/{event}/changes/requests', [\App\Http\Controllers\Panel\EventChangeController::class, 'store'])->whereNumber('event');
    Route::post('/panel/events/{event}/changes/requests/{change}/review', [\App\Http\Controllers\Panel\EventChangeController::class, 'review'])->whereNumber(['event', 'change']);
    Route::get('/panel/events', [EventController::class, 'index'])->name('events.index');
    Route::get('/panel/inventories', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'index'])->name('inventories.index');
    Route::get('/panel/purchases', [PurchaseController::class, 'index'])->name('purchases.index');
    Route::get('/panel/sales', [SaleController::class, 'index'])->name('sales.index');
    Route::get('/panel/sales/products', [SaleController::class, 'products'])->name('sales.products');
    Route::get('/settings', [SettingsController::class, 'indexSettings'])->name('settings.index');
    Route::get('/settings/website/library',[\App\Http\Controllers\Website\WebsiteMediaController::class,'index'])->name('settings.website.library');
    Route::post('/settings/website/library',[\App\Http\Controllers\Website\WebsiteMediaController::class,'store'])->name('settings.website.library.store');
    Route::post('/settings/website/library/discover',[\App\Http\Controllers\Website\WebsiteMediaController::class,'discover'])->name('settings.website.library.discover');
    Route::get('/settings/website/library/{asset}',[\App\Http\Controllers\Website\WebsiteMediaController::class,'show'])->whereUuid('asset')->name('settings.website.library.show');
    Route::get('/settings/website/library/{asset}/file',[\App\Http\Controllers\Website\WebsiteMediaController::class,'file'])->whereUuid('asset')->name('settings.website.library.file');
    Route::post('/settings/website/library/{asset}/archive',[\App\Http\Controllers\Website\WebsiteMediaController::class,'archive'])->whereUuid('asset')->name('settings.website.library.archive');
    Route::post('/settings/website/reorder',[\App\Http\Controllers\Website\WebsiteAdminController::class,'reorder'])->name('settings.website.reorder');
    Route::get('/settings/website/visual-preview',[\App\Http\Controllers\Website\WebsiteAdminController::class,'visualPreview'])->name('settings.website.visual-preview');
    Route::get('/settings/website/products',[\App\Http\Controllers\Website\WebsiteAdminController::class,'products'])->name('settings.website.products');
    Route::get('/settings/website', [\App\Http\Controllers\Website\WebsiteAdminController::class, 'index'])->name('settings.website.index');
    Route::get('/settings/website/{content}/media', [\App\Http\Controllers\Website\WebsiteAdminController::class, 'media'])->whereNumber('content')->name('settings.website.media');
    Route::get('/settings/website/{content}/preview', [\App\Http\Controllers\Website\WebsiteAdminController::class, 'preview'])->whereNumber('content')->name('settings.website.preview');
    Route::post('/settings/website', [\App\Http\Controllers\Website\WebsiteAdminController::class, 'store'])->name('settings.website.store');
    Route::get('/settings/events/{event}/protocol-upgrade', [\App\Http\Controllers\Panel\MobileProtocolUpgradeController::class, 'show'])->whereNumber('event')->name('settings.protocol-upgrade');
    Route::post('/settings/events/{event}/protocol-upgrade', [\App\Http\Controllers\Panel\MobileProtocolUpgradeController::class, 'store'])->whereNumber('event')->name('settings.protocol-upgrade.store');
    Route::get('/settings/setup', [\App\Http\Controllers\Panel\SetupWizardController::class, 'index'])->name('settings.setup');
    Route::post('/settings/setup', [\App\Http\Controllers\Panel\SetupWizardController::class, 'store'])->name('settings.setup.store');
    Route::get('/settings/menu', [MenuController::class, 'index'])->name('settings.menu.index');
    Route::get('/settings/packages', [PackageController::class, 'index'])->name('settings.packages.index');
    Route::get('/settings/product-price-matrix', [\App\Http\Controllers\API\PresentationPriceMatrixController::class, 'page'])->name('settings.products.price-matrix');
    Route::get('/settings/product-price-matrix/import', [\App\Http\Controllers\API\PresentationPriceMatrixController::class, 'workbookPage'])->name('settings.products.price-import');
    Route::get('/settings/products', [\App\Http\Controllers\Panel\InventorySettingsController::class, 'index'])->defaults('section', 'products')->name('settings.products.index');
    Route::get('/settings/products/labels', [\App\Http\Controllers\API\ProductAdminCatalogController::class, 'labels'])->name('products.labels');
    Route::get('/settings/equipments', [equipmentController::class, 'index'])->name('settings.equipments.index');
    Route::get('/settings/client-types', [ClientTypeController::class, 'index'])->name('settings.client-types.index');
    Route::get('/settings/product-roles', [ProductRoleController::class, 'index'])->name('settings.product-roles.index');
    Route::get('/settings/event-types', [EventTypeController::class, 'index'])->name('settings.event_types.index');
    Route::get('/settings/experience-levels', [ExperienceLevelController::class, 'index'])->name('settings.experience-levels.index');

    // Users
    Route::get('panel/users/create', [UserController::class, 'create'])->name('users.create');
    Route::post('panel/users', [UserController::class, 'store'])->name('users.store');
    Route::get('panel/users/{id}/edit', [UserController::class, 'edit'])->name('users.edit');
    Route::put('panel/users/{id}', [UserController::class, 'update'])->name('users.update');
    Route::delete('panel/users/{id}', [UserController::class, 'destroy'])->name('users.destroy');
    Route::get('panel/users/{id}', [UserController::class, 'show'])->name('users.show');

    // Employees
    Route::get('panel/employees/create', [UserController::class, 'createEmployee'])->name('employees.create');
    Route::post('panel/employees', [UserController::class, 'storeEmployee'])->name('employees.store');
    Route::get('panel/employees/{id}/edit', [UserController::class, 'editEmployee'])->name('employees.edit');
    Route::put('panel/employees/{id}', [UserController::class, 'updateEmployee'])->name('employees.update');
    Route::delete('panel/employees/{id}', [UserController::class, 'destroyEmployee'])->name('employees.destroy');
    Route::get('panel/employees/{id}', [UserController::class, 'showEmployee'])->name('employees.show');

    Route::get('/panel/events/preparations/consolidated', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'consolidated'])->name('inventory.preparations.consolidated');
    Route::get('/panel/events/operations', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'index'])->defaults('section', 'event-operations')->name('events.operation-workspace');
    Route::get('/panel/events/preparations', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'index'])->defaults('section', 'events')->name('inventory.preparations');

    // Events
    Route::post('panel/events/confirm-legacy', [EventController::class, 'confirmLegacy'])->name('events.confirm-legacy');
    Route::post('panel/events/requests/{id}/reject', [EventController::class, 'rejectWebsiteRequest'])->whereNumber('id')->name('events.requests.reject');
    Route::get('panel/events/create', [EventController::class, 'create'])->name('events.create');
    Route::get('panel/events/{id}/edit', [EventController::class, 'edit'])->name('events.edit');
    Route::delete('panel/events/{id}', [EventController::class, 'destroy'])->name('events.destroy');
    Route::post('panel/events/{id}/cancel', [EventController::class, 'cancel'])->whereNumber('id')->name('events.cancel');
    Route::get('panel/events/{id}', [EventController::class, 'show'])->name('events.show');

    // Send reminder
    Route::post('panel/events/{id}/reminder', [EventController::class, 'reminder'])->name('events.send-reminder');

    // Inventory
    Route::get('panel/inventory/create', [InventoryController::class, 'create'])->name('inventory.create');
    Route::post('panel/inventory', [InventoryController::class, 'store'])->name('inventory.store');
    Route::get('panel/inventory/{id}/edit', [InventoryController::class, 'edit'])->name('inventory.edit');
    Route::put('panel/inventory/{id}', [InventoryController::class, 'update'])->name('inventory.update');
    Route::delete('panel/inventory/{id}', [InventoryController::class, 'destroy'])->name('inventory.destroy');
    Route::get('panel/inventory/{id}', [InventoryController::class, 'show'])->name('inventory.show');

    // Purchases
    Route::get('panel/purchases/quick-capture', [\App\Http\Controllers\Panel\PurchaseCaptureController::class, 'page'])->name('purchases.quick-capture');
    Route::get('panel/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
    Route::post('panel/purchases', [PurchaseController::class, 'store'])->name('purchases.store');
    Route::get('panel/purchases/{id}/edit', [PurchaseController::class, 'edit'])->name('purchases.edit');
    Route::put('panel/purchases/{id}', [PurchaseController::class, 'update'])->name('purchases.update');
    Route::delete('panel/purchases/{id}', [PurchaseController::class, 'destroy'])->name('purchases.destroy');
    Route::get('panel/purchases/{id}', [PurchaseController::class, 'show'])->name('purchases.show');

    // Sales
    Route::get('panel/sales/create', [SaleController::class, 'create'])->name('sales.create');
    Route::post('panel/sales', [SaleController::class, 'store'])->name('sales.store');
    Route::get('panel/sales/{id}/edit', [SaleController::class, 'edit'])->name('sales.edit');
    Route::put('panel/sales/{id}', [SaleController::class, 'update'])->name('sales.update');
    Route::delete('panel/sales/{id}', [SaleController::class, 'destroy'])->name('sales.destroy');
    Route::get('panel/sales/{id}', [SaleController::class, 'show'])->name('sales.show');

    // Menu
    Route::get('settings/menu/create', [MenuController::class, 'create'])->name('menu.create');
    Route::post('settings/menu', [MenuController::class, 'store'])->name('menu.store');
    Route::get('settings/menu/{id}/edit', [MenuController::class, 'edit'])->name('menu.edit');
    Route::put('settings/menu/{id}', [MenuController::class, 'update'])->name('menu.update');
    Route::delete('settings/menu/{id}', [MenuController::class, 'destroy'])->name('menu.destroy');
    Route::get('settings/menu/{id}', [MenuController::class, 'show'])->name('menu.show');
    // Activate or deactivate menu item
    Route::put('settings/menu/{id}/active', [MenuController::class, 'active'])->name('menu.active');

    // Packages
    Route::get('settings/packages/import-catalog',[\App\Http\Controllers\API\PackageCatalogImportController::class,'page'])->name('packages.import-catalog');
    Route::get('settings/packages/create', [PackageController::class, 'create'])->name('packages.create');
    Route::post('settings/packages', [PackageController::class, 'store'])->name('packages.store');
    Route::get('settings/packages/{id}/edit', [PackageController::class, 'edit'])->name('packages.edit');
    Route::put('settings/packages/{id}', [PackageController::class, 'update'])->name('packages.update');
    Route::delete('settings/packages/{id}', [PackageController::class, 'destroy'])->name('packages.destroy');
    Route::get('settings/packages/{id}', [PackageController::class, 'show'])->name('packages.show');

    // Import products
    Route::get('settings/products/import', [\App\Http\Controllers\API\ProductCsvController::class, 'page'])->name('products.import');
    Route::post('settings/products/import', [\App\Http\Controllers\API\ProductCsvController::class, 'preview'])->name('products.import.submit');
    // Products
    Route::get('settings/products/create', [\App\Http\Controllers\API\ProductAuthoringController::class, 'page'])->name('products.create');
    Route::post('settings/products', [ProductController::class, 'store'])->name('products.store');
    Route::get('settings/products/{id}/edit', [\App\Http\Controllers\API\ProductAuthoringController::class, 'page'])->name('products.edit');
    Route::put('settings/products/{id}', [ProductController::class, 'update'])->name('products.update');
    Route::delete('settings/products/{id}', [ProductController::class, 'destroy'])->name('products.destroy');
    Route::get('settings/products/{id}', [ProductController::class, 'show'])->name('products.show');

    // equipments
    Route::get('settings/equipments/create', [equipmentController::class, 'create'])->name('equipments.create');
    Route::post('settings/equipments', [equipmentController::class, 'store'])->name('equipments.store');
    Route::get('settings/equipments/{id}/edit', [equipmentController::class, 'edit'])->name('equipments.edit');
    Route::put('settings/equipments/{id}', [equipmentController::class, 'update'])->name('equipments.update');
    Route::delete('settings/equipments/{id}', [equipmentController::class, 'destroy'])->name('equipments.destroy');
    Route::get('settings/equipments/{id}', [equipmentController::class, 'show'])->name('equipments.show');

    // ClientTypes
    Route::get('settings/client-types/create', [ClientTypeController::class, 'create'])->name('client-types.create');
    Route::post('settings/client-types', [ClientTypeController::class, 'store'])->name('client-types.store');
    Route::get('settings/client-types/{id}/edit', [ClientTypeController::class, 'edit'])->name('client-types.edit');
    Route::put('settings/client-types/{id}', [ClientTypeController::class, 'update'])->name('client-types.update');
    Route::delete('settings/client-types/{id}', [ClientTypeController::class, 'destroy'])->name('client-types.destroy');
    Route::get('settings/client-types/{id}', [ClientTypeController::class, 'show'])->name('client-types.show');

    // ProductRoles
    Route::get('settings/product-roles/create', [ProductRoleController::class, 'create'])->name('product-roles.create');
    Route::post('settings/product-roles', [ProductRoleController::class, 'store'])->name('product-roles.store');
    Route::get('settings/product-roles/{id}/edit', [ProductRoleController::class, 'edit'])->name('product-roles.edit');
    Route::put('settings/product-roles/{id}', [ProductRoleController::class, 'update'])->name('product-roles.update');
    Route::delete('settings/product-roles/{id}', [ProductRoleController::class, 'destroy'])->name('product-roles.destroy');
    Route::get('settings/product-roles/{id}', [ProductRoleController::class, 'show'])->name('product-roles.show');

    // EventTypes
    Route::get('settings/event_types/create', [EventTypeController::class, 'create'])->name('event_types.create');
    Route::post('settings/event_types', [EventTypeController::class, 'store'])->name('event_types.store');
    Route::get('settings/event_types/{id}/edit', [EventTypeController::class, 'edit'])->name('event_types.edit');
    Route::put('settings/event_types/{id}', [EventTypeController::class, 'update'])->name('event_types.update');
    Route::delete('settings/event_types/{id}', [EventTypeController::class, 'destroy'])->name('event_types.destroy');
    Route::get('settings/event_types/{id}', [EventTypeController::class, 'show'])->name('event_types.show');

    // ExperienceLevels
    Route::get('settings/experience-levels/create', [ExperienceLevelController::class, 'create'])->name('experience-levels.create');
    Route::post('settings/experience-levels', [ExperienceLevelController::class, 'store'])->name('experience-levels.store');
    Route::get('settings/experience-levels/{id}/edit', [ExperienceLevelController::class, 'edit'])->name('experience-levels.edit');
    Route::put('settings/experience-levels/{id}', [ExperienceLevelController::class, 'update'])->name('experience-levels.update');
    Route::delete('settings/experience-levels/{id}', [ExperienceLevelController::class, 'destroy'])->name('experience-levels.destroy');
    Route::get('settings/experience-levels/{id}', [ExperienceLevelController::class, 'show'])->name('experience-levels.show');

});

Route::middleware('auth')->group(function () {
    Route::get('/inventory', fn (\Illuminate\Http\Request $request) => redirect()->route('inventories.index', $request->only(['q', 'inventory_area', 'location_id', 'stock_state', 'page', 'preparation_event', 'preparation_requirement'])))->name('inventory.operations');
    Route::get('/inventory/needs', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'index'])->defaults('section', 'needs')->name('inventory.needs');
    Route::get('/inventory/transfers', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'index'])->defaults('section', 'transfers')->name('inventory.transfers');
    Route::get('/inventory/event-equipment', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'index'])->defaults('section', 'physical-equipment')->name('inventory.event-equipment');
    Route::get('/inventory/kardex', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'index'])->defaults('section', 'kardex')->name('inventory.kardex');
    Route::get('/inventory/purchases', fn () => redirect()->route('purchases.index'))->name('inventory.purchases');
    Route::get('/inventory/catalogs', fn () => redirect()->route('settings.index'))->name('inventory.catalogs');
    Route::get('/inventory/preparations', fn () => redirect()->route('inventory.preparations'));
    Route::get('/inventory/requirements', fn () => redirect()->route('settings.package-requirements'))->name('inventory.requirements');
    Route::get('/events/{event}/technician-sheet', [\App\Http\Controllers\Panel\EventTechnicianSheetController::class, 'show'])->whereNumber('event')->name('events.technician-sheet');
    Route::get('/events/{event}/preparation', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'index'])->name('events.preparation');
    Route::get('/settings/inventory-rules', [\App\Http\Controllers\Panel\InventorySettingsController::class, 'index'])->defaults('section', 'rules')->name('inventory.rules');
    Route::get('/settings/package-requirements', [\App\Http\Controllers\Panel\InventorySettingsController::class, 'index'])->defaults('section', 'requirements')->name('settings.package-requirements');
    Route::get('/settings/packages/{package}/requirements', [\App\Http\Controllers\Panel\InventorySettingsController::class, 'index'])->whereNumber('package')->defaults('section', 'requirements')->name('settings.packages.requirements');
    foreach (['categories', 'attributes', 'effects', 'colors', 'locations', 'profiles'] as $catalog) {
        Route::get('/settings/inventory/'.$catalog, [\App\Http\Controllers\Panel\InventorySettingsController::class, 'index'])->defaults('catalog', $catalog)->defaults('section', 'catalogs')->name('settings.inventory.'.$catalog);
    }
    Route::get('/inventory/audit', [\App\Http\Controllers\Panel\OperationalInventoryPanelController::class, 'index'])->defaults('section', 'audit')->name('inventory.audit');
});
Route::get('/inventory/identify', [\App\Http\Controllers\API\ProductIdentificationController::class, 'page'])->middleware('auth')->name('inventory.identify');
$registerInventoryRoutes = require __DIR__.'/inventory_api.php';
$registerInventoryRoutes('auth', 'inventory/operations');
Route::get('/admin/media/{media}', [\App\Http\Controllers\API\AdminMediaController::class, 'download'])->middleware('signed')->whereUuid('media')->name('admin.media.download');

$registerCaptureRoutes = require __DIR__.'/intelligent_inventory.php';
$registerCaptureRoutes('auth', 'inventory/operations');
Route::get('/inventory/intelligent', function () {
    app(\App\Services\IntelligentInventory\CaptureService::class)->access(auth()->user());

    return view('panel.inventory.intelligent');
})->middleware('auth')->name('inventory.intelligent');

$registerCommercialRoutes = require __DIR__.'/commercial.php';
$registerCommercialRoutes('auth', 'inventory/operations');
Route::get('/commercial/consignments', fn () => view('panel.commercial.consignments'))->middleware('auth');
Route::get('/commercial', fn () => view('panel.commercial.index'))->middleware('auth')->name('commercial.index');

foreach (['authorization', 'adjustment_requests', 'cashier'] as $file) {
    $register = require __DIR__.'/'.$file.'.php';
    $register('auth', 'inventory/operations');
}
Route::middleware('auth')->group(function () {
    Route::get('/authorization', function () {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('users.view') || \Illuminate\Support\Facades\Gate::allows('roles.view'), 403);

        return view('panel.authorization.index');
    });
    Route::post('/workspace/context', [\App\Http\Controllers\API\AuthorizationController::class, 'context']);
    Route::get('/workspace/access', [\App\Http\Controllers\API\AuthorizationController::class, 'me']);
    Route::get('/workspace', fn () => view('panel.authorization.workspace'));
    Route::get('/cashier/solicitudes', [\App\Http\Controllers\API\PublicRequestController::class, 'page'])->name('cashier.public-requests');
    Route::get('/cashier', [\App\Http\Controllers\API\CashierController::class, 'page']);
    Route::get('/inventory/adjustment-requests', function () {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('inventory.adjustments.request') || \Illuminate\Support\Facades\Gate::allows('inventory.adjustments.approve'), 403);

        return view('panel.inventory.adjustment-requests');
    });
});

Route::post('/preferencias-analitica', [\App\Http\Controllers\Website\WebsiteAnalyticsController::class, 'consent'])->middleware('throttle:30,1');

Route::middleware(['auth:web', 'auth.session'])->prefix('technician-payments')->name('technicians.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Technicians\EarningsController::class, 'index'])->name('index');
    Route::post('/compensation/{employee}/{event}', [\App\Http\Controllers\Technicians\EarningsController::class, 'configure'])->whereNumber(['employee', 'event'])->name('configure');
    Route::post('/payments', [\App\Http\Controllers\Technicians\EarningsController::class, 'pay'])->name('pay');
    Route::post('/payments/{payment}/reverse', [\App\Http\Controllers\Technicians\EarningsController::class, 'reverse'])->whereNumber('payment')->name('reverse');
    Route::get('/payments/{payment}/receipt', [\App\Http\Controllers\Technicians\EarningsController::class, 'receipt'])->whereNumber('payment')->name('receipt');
    Route::get('/payments/{payment}/attachment', [\App\Http\Controllers\Technicians\EarningsController::class, 'attachment'])->whereNumber('payment')->name('attachment');
});

Route::get('/documentos/pagos-tecnicos/{kind}/{token}', [\App\Http\Controllers\Technicians\EarningsController::class, 'document'])->where('kind', 'receipt|attachment|review')->middleware('throttle:60,1')->name('technicians.document');

Route::middleware(['auth:web', 'auth.session'])->group(function () {
    Route::post('/technician-payments/bulk', [\App\Http\Controllers\Technicians\EarningsController::class, 'bulk'])->name('technicians.bulk');
    Route::post('/technician-payments/rates/{employee}', [\App\Http\Controllers\Technicians\EarningsController::class, 'defaultRate'])->whereNumber('employee')->name('technicians.rate');
    Route::get('/technician-payments/reconciliations/{review}/attachment', [\App\Http\Controllers\Technicians\EarningsController::class, 'reconciliationEvidence'])->whereNumber('review')->name('technicians.evidence');
});

Route::get('/promociones', [\App\Http\Controllers\Promotions\PublicPromotionController::class, 'index'])->name('promotions.public');
Route::post('/promociones/codigo', [\App\Http\Controllers\Promotions\PublicPromotionController::class, 'send'])->middleware('throttle:5,1');
Route::post('/promociones/verificar', [\App\Http\Controllers\Promotions\PublicPromotionController::class, 'verify'])->middleware('throttle:10,1');
Route::post('/promociones/estimar', [\App\Http\Controllers\Promotions\PublicPromotionController::class, 'estimate'])->middleware('throttle:60,1');
Route::middleware(['auth:web', 'auth.session'])->prefix('panel/promociones')->group(function () {
    Route::get('/', [\App\Http\Controllers\Promotions\PromotionAdminController::class, 'index'])->name('promotions.admin');
    foreach (['guardar' => 'save', 'clasificar' => 'classify', 'segmentos' => 'segment', 'grupos' => 'membership', 'simular' => 'simulate'] as $path => $method) {
        Route::post('/'.$path, [\App\Http\Controllers\Promotions\PromotionAdminController::class, $method]);
    }
});

Route::middleware(['auth:web', 'auth.session'])->prefix('panel/clientes')->group(function () {
    Route::get('/', [\App\Http\Controllers\Panel\CustomerCatalogController::class, 'index'])->name('customers.admin.index');
    Route::post('/', [\App\Http\Controllers\Panel\CustomerCatalogController::class, 'store'])->name('customers.admin.store');
    Route::put('/{id}', [\App\Http\Controllers\Panel\CustomerCatalogController::class, 'update'])->whereNumber('id')->name('customers.admin.update');
});

Route::get('/nota-publica/{reference}', [\App\Http\Controllers\PublicReceiptController::class, 'show'])->where('reference', '[A-Za-z0-9=+\/_-]+')->middleware('throttle:60,1')->name('pos.public-receipt');

Route::get('/cashier/products/{product}/image', [\App\Http\Controllers\API\AdminMediaController::class, 'productImage'])->whereNumber('product')->middleware(['auth', 'throttle:120,1']);

Route::post('/payments/mercadopago/webhook', [\App\Http\Controllers\Website\PublicPaymentController::class, 'webhook'])->middleware('throttle:120,1');
Route::post('/pedido/{token}/pago', [\App\Http\Controllers\Website\PublicPaymentController::class, 'start'])->middleware('throttle:20,1');

Route::get('/cashier/qr-payments/{uuid}/qr', [\App\Http\Controllers\API\PosPaymentController::class, 'qr'])->whereUuid('uuid')->middleware(['auth', 'throttle:120,1'])->name('pos.payments.qr');
Route::get('/cashier/qr-payments/{uuid}/qr.svg', [\App\Http\Controllers\API\PosPaymentController::class, 'qr'])->whereUuid('uuid')->middleware(['auth', 'throttle:120,1']);
Route::get('/pago/{token}', [\App\Http\Controllers\Website\PosPaymentResultController::class, 'show'])->where('token', '[A-Za-z0-9_-]+')->middleware('throttle:60,1');
Route::get('/pago/{token}/estado', [\App\Http\Controllers\Website\PosPaymentResultController::class, 'state'])->where('token', '[A-Za-z0-9_-]+')->middleware('throttle:30,1');

Route::middleware(['auth:web', 'throttle:60,1'])->prefix('settings/integrations/mercadopago')->name('integrations.mercadopago')->controller(\App\Http\Controllers\Panel\PaymentIntegrationController::class)->group(function () {
    Route::get('/', 'index');
    Route::post('/connect', 'connect')->name('.connect');
    Route::get('/callback', 'callback')->name('.callback');
    Route::post('/manual', 'manual')->name('.manual');
    Route::post('/accounts/{id}/activate', 'activate')->whereNumber('id')->name('.activate');
    Route::post('/accounts/{id}/disconnect', 'disconnect')->whereNumber('id')->name('.disconnect');
    Route::delete('/accounts/{id}', 'removeAccount')->whereNumber('id')->name('.remove-account');
    Route::post('/accounts/{id}/synchronize', 'synchronize')->whereNumber('id')->name('.synchronize');
    Route::post('/accounts/{id}/reconcile', 'reconcile')->whereNumber('id')->name('.reconcile');
    Route::put('/terminals/{id}', 'assign')->whereNumber('id')->name('.assign');
    Route::delete('/terminals/{id}', 'removeTerminal')->whereNumber('id')->name('.remove-terminal');
    Route::post('/terminals/{id}/restore', 'restoreTerminal')->whereNumber('id')->name('.restore-terminal');
    Route::post('/terminals/{id}/pdv', 'pdv')->whereNumber('id')->name('.pdv');
});

require __DIR__.'/show_designs.php';

require __DIR__.'/experiences.php';
