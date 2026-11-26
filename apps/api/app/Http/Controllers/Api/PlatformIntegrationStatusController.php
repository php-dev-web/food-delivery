<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Mobile\MobileBuildSigningConfiguration;
use App\Services\PlatformIntegrationConfiguration;
use App\Services\PlatformRuntimeConfiguration;
use App\Services\PlatformRuntimeReadiness;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class PlatformIntegrationStatusController extends Controller
{
    public function __invoke(
        PlatformIntegrationConfiguration $configuration,
        PlatformRuntimeConfiguration $runtimeConfiguration,
        MobileBuildSigningConfiguration $mobileSigning,
        PlatformRuntimeReadiness $readiness,
        Request $request,
    ): JsonResponse {
        return response()->json([
            'integrations' => [
                'reverse_geocoding' => $configuration->reverseGeocoderIsConfigured(),
                'mail' => $configuration->mailIsConfigured(),
                'platform_domain' => $configuration->platformDomainTargetIsConfigured(),
                'yookassa' => $configuration->yookassaIsConfigured(),
                'iiko' => $configuration->iikoIsConfigured(),
                'android_signing' => $mobileSigning->androidReleaseConfigurationIsPresent(),
                'ios_signing' => $mobileSigning->iosReleaseAvailable(),
            ],
            'mail_setup_issues' => $configuration->mailConfigurationIssues(),
            'production_checks' => $runtimeConfiguration->productionChecks($configuration),
            'runtime' => $readiness->inspect($request->boolean('refresh')),
        ]);
    }
}
