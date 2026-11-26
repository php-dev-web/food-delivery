<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ForwardGeocodeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_slug' => ['required', 'alpha_dash', 'min:2', 'max:80'],
            'query' => ['required', 'string', 'min:2', 'max:180'],
        ]);
        $query = trim($validated['query']);
        if (mb_strlen($query) < 2) {
            return response()->json(['message' => 'Укажите город или адрес кафе.'], 422);
        }

        $tenant = Tenant::query()
            ->with(['branches' => fn ($branches) => $branches
                ->where('is_active', true)
                ->whereNotNull('address')
                ->select(['id', 'tenant_id', 'address'])])
            ->where('slug', $validated['tenant_slug'])
            ->where('is_active', true)
            ->first();

        $matchesPublicAddress = fn (?string $address): bool => $address !== null
            && mb_strtolower(mb_substr(trim($address), 0, 180, 'UTF-8'), 'UTF-8')
                === mb_strtolower($query, 'UTF-8');

        if (!$tenant || (!$matchesPublicAddress($tenant->address)
            && !$tenant->branches->contains(fn ($branch): bool => $matchesPublicAddress($branch->address)))) {
            return response()->json(['message' => 'Не удалось найти адрес кафе на карте.'], 404);
        }

        $geocoderUrl = rtrim((string) config('services.photon.url'), '/');
        $normalizedQuery = mb_strtolower($query, 'UTF-8');
        $cacheKey = 'geocoder:search:v2:'.hash('sha256', $tenant->id."\0".$geocoderUrl."\0".$normalizedQuery);

        try {
            $result = Cache::remember($cacheKey, now()->addDays(7), function () use ($geocoderUrl, $query): array {
                $response = Http::withUserAgent('CafeDeliveryPlatform/1.0')
                    ->withOptions(['proxy' => (string) (config('services.photon.proxy') ?? '')])
                    ->connectTimeout(3)
                    ->timeout(6)
                    ->get($geocoderUrl.'/api', [
                        'q' => $query,
                        'limit' => 1,
                    ]);
                $response->throw();

                $coordinates = $response->json('features.0.geometry.coordinates');
                if (!is_array($coordinates) || !isset($coordinates[0], $coordinates[1]) || !is_numeric($coordinates[0]) || !is_numeric($coordinates[1])) {
                    return ['latitude' => null, 'longitude' => null];
                }

                $longitude = (float) $coordinates[0];
                $latitude = (float) $coordinates[1];
                if (!is_finite($longitude) || !is_finite($latitude) || abs($longitude) > 180 || abs($latitude) > 90) {
                    return ['latitude' => null, 'longitude' => null];
                }

                return [
                    'latitude' => round($latitude, 6),
                    'longitude' => round($longitude, 6),
                ];
            });

            if (!isset($result['latitude'], $result['longitude'])) {
                Cache::forget($cacheKey);

                return response()->json(['message' => 'Не удалось найти адрес кафе на карте.'], 404);
            }

            return response()->json($result);
        } catch (ConnectionException|RequestException $exception) {
            Log::warning('Forward geocoding provider request failed.', [
                'provider_host' => parse_url($geocoderUrl, PHP_URL_HOST),
                'exception_type' => $exception::class,
                'upstream_status' => $exception instanceof RequestException ? $exception->response->status() : null,
            ]);

            return response()->json(['message' => 'Сервис поиска адреса временно недоступен.'], 503);
        } catch (Throwable $exception) {
            Log::warning('Forward geocoding failed unexpectedly.', [
                'exception_type' => $exception::class,
            ]);

            return response()->json(['message' => 'Не удалось найти адрес кафе на карте.'], 503);
        }
    }
}
