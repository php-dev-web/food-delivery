<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReverseGeocodeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $coordinates = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lon' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $latitude = round((float) $coordinates['lat'], 6);
        $longitude = round((float) $coordinates['lon'], 6);
        $geocoderUrl = rtrim((string) config('services.photon.url'), '/');
        $cacheKey = 'geocoder:reverse:v2:'.hash('sha256', $geocoderUrl."\0".sprintf('%.6f,%.6f', $latitude, $longitude));

        try {
            $result = Cache::remember($cacheKey, now()->addDay(), function () use ($geocoderUrl, $latitude, $longitude): array {
                $response = Http::withUserAgent('CafeDeliveryPlatform/1.0')
                    // Ignore inherited proxies by default; deployments can opt in
                    // to a known working outbound proxy through configuration.
                    ->withOptions(['proxy' => (string) (config('services.photon.proxy') ?? '')])
                    ->connectTimeout(3)
                    ->timeout(6)
                    ->get($geocoderUrl.'/reverse', [
                        'lat' => $latitude,
                        'lon' => $longitude,
                        'limit' => 1,
                    ]);
                $response->throw();

                $address = $response->json('features.0.properties', []);
                $city = $address['city'] ?? $address['locality'] ?? $address['district'] ?? $address['county'] ?? $address['state'] ?? null;
                $street = is_string($address['street'] ?? null) ? trim($address['street']) : '';
                if ($street === '') {
                    $isStreetFeature = ($address['type'] ?? null) === 'street'
                        || ($address['osm_key'] ?? null) === 'highway';
                    $featureName = $address['name'] ?? null;
                    $street = $isStreetFeature && is_string($featureName) ? trim($featureName) : '';
                }
                $streetAndHouse = implode(', ', array_filter([
                    $city,
                    trim(implode(' ', array_filter([$street, $address['housenumber'] ?? null]))),
                ]));

                return ['streetAndHouse' => mb_substr($streetAndHouse, 0, 180)];
            });

            if (blank($result['streetAndHouse'] ?? null)) {
                // An unmapped point can become resolvable later; do not keep a
                // temporary miss in cache for a full day.
                Cache::forget($cacheKey);

                return response()->json(['message' => 'Для этой точки адрес не найден. Выберите соседнюю точку или введите адрес вручную.'], 422);
            }

            return response()->json($result);
        } catch (ConnectionException|RequestException $exception) {
            Log::warning('Reverse geocoding provider request failed.', [
                'provider_host' => parse_url($geocoderUrl, PHP_URL_HOST),
                'exception_type' => $exception::class,
                'upstream_status' => $exception instanceof RequestException ? $exception->response->status() : null,
            ]);

            return response()->json(['message' => 'Сервис адресов временно недоступен. Введите адрес вручную.'], 503);
        } catch (Throwable $exception) {
            Log::warning('Reverse geocoding failed unexpectedly.', [
                'exception_type' => $exception::class,
            ]);

            return response()->json(['message' => 'Не удалось определить адрес. Введите его вручную.'], 503);
        }
    }
}
