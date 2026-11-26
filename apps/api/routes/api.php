<?php

use App\Http\Controllers\Api\StorefrontController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DomainStorefrontController;
use App\Http\Controllers\Api\PlatformTenantController;
use App\Http\Controllers\Api\TenantDomainController;
use App\Http\Controllers\Api\TenantAdminController;
use App\Http\Controllers\Api\TenantTeamController;
use App\Http\Controllers\Api\MobileAppBuildController;
use App\Http\Controllers\Api\InternalTlsAuthorizationController;
use App\Http\Controllers\Api\IikoWebhookController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\PlatformPlanController;
use App\Http\Controllers\Api\PlatformIntegrationStatusController;
use App\Http\Controllers\Api\PlatformMailTestController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\ForwardGeocodeController;
use App\Http\Controllers\Api\ReverseGeocodeController;
use App\Http\Middleware\RequireTenantBillingAdmin;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\RequirePlatformAdmin;
use App\Http\Middleware\RequireTenantAdmin;
use App\Http\Middleware\RequireTenantMember;
use App\Http\Middleware\ResolveTenantFromHost;
use App\Http\Middleware\ResolveTenantForOrderTrackingFromHost;
use Illuminate\Support\Facades\Route;

Route::post('v1/auth/token', [AuthController::class, 'token'])->middleware('throttle:auth-login');
Route::post('v1/auth/register', [AuthController::class, 'register'])->middleware('throttle:5,60');
Route::post('v1/auth/email/verification-notification', [AuthController::class, 'resendVerification'])->middleware('throttle:5,60');
Route::get('v1/auth/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
    ->middleware('throttle:10,1')->name('verification.verify');
Route::post('v1/auth/password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,60');
Route::post('v1/auth/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:5,60');
Route::post('v1/auth/accept-invitation', [TenantTeamController::class, 'accept'])->middleware('throttle:10,1');
Route::get('v1/internal/tls/authorize', InternalTlsAuthorizationController::class)->middleware('throttle:600,1');
Route::post('v1/integrations/iiko/webhook', [IikoWebhookController::class, 'receive'])->middleware('throttle:600,1');
Route::post('v1/integrations/yookassa/webhook', [BillingController::class, 'webhook'])->middleware('throttle:600,1');
Route::get('v1/health/ready', [HealthController::class, 'readiness'])->middleware('throttle:60,1');
Route::get('v1/plans', [PlatformPlanController::class, 'publicIndex'])->middleware('throttle:60,1');
Route::post('v1/geocoding/reverse', ReverseGeocodeController::class)->middleware('throttle:30,1');
Route::post('v1/geocoding/search', ForwardGeocodeController::class)->middleware('throttle:15,1');
Route::middleware(AuthenticateApiToken::class)->group(function (): void {
    Route::delete('v1/auth/token', [AuthController::class, 'revoke']);
    Route::prefix('v1/platform')->middleware(RequirePlatformAdmin::class)->group(function (): void {
        Route::get('/integrations', PlatformIntegrationStatusController::class)->middleware('throttle:3,1');
        Route::post('/integrations/mail/test', PlatformMailTestController::class)->middleware('throttle:3,60');
        Route::get('/companies', [PlatformTenantController::class, 'index']);
        Route::get('/plans', [PlatformPlanController::class, 'index']);
        Route::post('/plans', [PlatformPlanController::class, 'store']);
        Route::patch('/plans/{planId}', [PlatformPlanController::class, 'update'])->whereNumber('planId');
        Route::post('/companies', [PlatformTenantController::class, 'store']);
        Route::patch('/companies/{tenantId}', [PlatformTenantController::class, 'update'])->whereNumber('tenantId');
    });
    Route::prefix('v1/tenant/{tenantSlug}/billing')->middleware(RequireTenantBillingAdmin::class)->group(function (): void {
        Route::get('/', [BillingController::class, 'index']);
        Route::post('/plans/{planId}/checkout', [BillingController::class, 'checkout'])->whereNumber('planId')->middleware('throttle:5,10');
        Route::delete('/auto-renew', [BillingController::class, 'cancelAutoRenew'])->middleware('throttle:10,1');
        Route::get('/payments/{paymentId}', [BillingController::class, 'payment'])->whereNumber('paymentId');
    });
    Route::prefix('v1/tenant/{tenantSlug}/domains')->middleware(RequireTenantAdmin::class)->group(function (): void {
        Route::get('/', [TenantDomainController::class, 'index']);
        Route::post('/', [TenantDomainController::class, 'store']);
        Route::post('/{domainId}/dns-instructions', [TenantDomainController::class, 'renewVerificationInstructions'])->whereNumber('domainId')->middleware('throttle:5,1');
        Route::post('/{domainId}/verify', [TenantDomainController::class, 'verify'])->whereNumber('domainId')->middleware('throttle:10,1');
        Route::delete('/{domainId}', [TenantDomainController::class, 'destroy'])->whereNumber('domainId');
    });
    Route::prefix('v1/tenant/{tenantSlug}')->middleware(RequireTenantAdmin::class)->group(function (): void {
        Route::get('/', [TenantAdminController::class, 'dashboard']);
        Route::get('/settings', [TenantAdminController::class, 'settings']);
        Route::patch('/settings', [TenantAdminController::class, 'updateSettings']);
        Route::delete('/settings/iiko-api-key', [TenantAdminController::class, 'deleteIikoApiKey']);
        Route::get('/mobile/builds', [MobileAppBuildController::class, 'index']);
        Route::post('/mobile/builds', [MobileAppBuildController::class, 'store'])->middleware('throttle:3,60');
        Route::get('/mobile/builds/{buildId}/download', [MobileAppBuildController::class, 'download'])->whereNumber('buildId');
        Route::post('/iiko/test', [TenantAdminController::class, 'testIikoConnection'])->middleware('throttle:10,1');
        Route::post('/iiko/webhook/configure', [IikoWebhookController::class, 'configure'])->middleware('throttle:5,60');
        Route::post('/iiko/menu/sync', [TenantAdminController::class, 'syncIikoMenu'])->middleware('throttle:10,1');
        Route::post('/orders/{orderId}/sync/retry', [TenantAdminController::class, 'retryOrderSync'])->whereNumber('orderId')->middleware('throttle:10,1');
        Route::get('/team', [TenantTeamController::class, 'index']);
        Route::post('/team/invitations', [TenantTeamController::class, 'invite'])->middleware('throttle:10,1');
        Route::delete('/team/invitations/{invitationId}', [TenantTeamController::class, 'revokeInvitation'])->whereNumber('invitationId');
        Route::patch('/team/members/{userId}', [TenantTeamController::class, 'updateMemberRole'])->whereNumber('userId');
        Route::delete('/team/members/{userId}', [TenantTeamController::class, 'removeMember'])->whereNumber('userId');
        Route::get('/branches', [TenantAdminController::class, 'branches']);
        Route::post('/branches', [TenantAdminController::class, 'storeBranch']);
        Route::patch('/branches/{branchId}', [TenantAdminController::class, 'updateBranch'])->whereNumber('branchId');
        Route::delete('/branches/{branchId}', [TenantAdminController::class, 'destroyBranch'])->whereNumber('branchId');
        Route::get('/products', [TenantAdminController::class, 'products']);
        Route::get('/product-categories', [TenantAdminController::class, 'productCategories']);
        Route::get('/products/{productId}', [TenantAdminController::class, 'showProduct'])->whereNumber('productId');
        Route::post('/products', [TenantAdminController::class, 'storeProduct']);
        Route::patch('/products/{productId}', [TenantAdminController::class, 'updateProduct'])->whereNumber('productId');
        Route::post('/products/{productId}/image', [TenantAdminController::class, 'uploadProductImage'])->whereNumber('productId')->middleware('throttle:20,1');
        Route::delete('/products/{productId}', [TenantAdminController::class, 'destroyProduct'])->whereNumber('productId');
    });
    Route::prefix('v1/tenant/{tenantSlug}')->middleware(RequireTenantMember::class)->group(function (): void {
        Route::get('/order-filters', [TenantAdminController::class, 'orderFilters']);
        Route::post('/orders/search', [TenantAdminController::class, 'orders'])->middleware('throttle:120,1');
        Route::post('/orders/export', [TenantAdminController::class, 'exportOrders'])->middleware('throttle:5,1');
        Route::patch('/orders/{orderId}/status', [TenantAdminController::class, 'updateOrderStatus'])->whereNumber('orderId');
    });
});

Route::prefix('v1/storefront/{tenantSlug}')->group(function (): void {
    Route::get('/menu', [StorefrontController::class, 'menu']);
    Route::get('/branches', [StorefrontController::class, 'branches']);
    Route::post('/orders', [StorefrontController::class, 'createOrder'])->middleware('throttle:30,1');
    Route::post('/orders/{publicId}/status', [StorefrontController::class, 'orderStatus'])->middleware('throttle:order-tracking');
});

Route::post('v1/storefront/orders/{publicId}/status', [DomainStorefrontController::class, 'orderStatus'])
    ->middleware([ResolveTenantForOrderTrackingFromHost::class, 'throttle:order-tracking']);

Route::prefix('v1/storefront')->middleware(ResolveTenantFromHost::class)->group(function (): void {
    Route::get('/menu', [DomainStorefrontController::class, 'menu']);
    Route::get('/branches', [DomainStorefrontController::class, 'branches']);
    Route::post('/orders', [DomainStorefrontController::class, 'createOrder'])->middleware('throttle:30,1');
});
