<?php

namespace App\Services\Pos;

use App\Models\Order;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\Subscription\TenantPlanLimits;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class IikoCloudAdapter implements PosAdapter
{
    public function testConnection(Tenant $tenant, ?string $apiKey = null, ?string $organizationId = null): array
    {
        $apiKey ??= $tenant->iiko_api_key;
        $organizationsResponse = $this->post($tenant, $apiKey, '/api/1/organizations', []);
        $organizations = collect($organizationsResponse['organizations'] ?? [])
            ->map(fn (array $organization): array => [
                'id' => $organization['id'] ?? '',
                'name' => $organization['name'] ?? '',
            ])
            ->filter(fn (array $organization): bool => $organization['id'] !== '')
            ->values();

        if ($organizations->isEmpty()) {
            throw new RuntimeException('iikoCloud не вернул доступные организации. Проверьте API-ключ ресторана.');
        }

        $terminalResponse = $this->post($tenant, $apiKey, '/api/1/terminal_groups', [
            'organizationIds' => $organizations->pluck('id')->all(),
        ]);
        $terminalGroups = collect($terminalResponse['terminalGroups'] ?? [])
            ->map(fn (array $group): array => [
                'id' => $group['id'] ?? '',
                'name' => $group['name'] ?? '',
                'organization_id' => $group['organizationId'] ?? '',
                'is_active' => (bool) ($group['isActive'] ?? true),
            ])
            ->filter(fn (array $group): bool => $group['id'] !== '' && $group['organization_id'] !== '')
            ->values();
        if ($organizationId && !$organizations->contains(fn (array $organization): bool => $organization['id'] === $organizationId)) {
            throw new RuntimeException('Выбранная организация недоступна этому iiko API-ключу.');
        }
        $menuOrganizationIds = $organizationId ? [$organizationId] : $organizations->pluck('id')->all();
        $menusResponse = $this->post($tenant, $apiKey, '/api/2/menu', ['organizationIds' => $menuOrganizationIds]);
        $defaultOrganizationId = $organizationId ?: ($organizations->count() === 1 ? $organizations->first()['id'] : '');
        $rootPriceCategories = $menusResponse['priceCategories'] ?? [];
        $externalMenus = collect($menusResponse['externalMenus'] ?? [])
            ->map(function (array $menu) use ($rootPriceCategories, $defaultOrganizationId): array {
                $priceCategories = collect($menu['priceCategories'] ?? $rootPriceCategories)->map(fn (array $category): array => [
                    'id' => $category['id'] ?? '',
                    'name' => $category['name'] ?? '',
                ])->filter(fn (array $category): bool => $category['id'] !== '')->values();

                return [
                    'id' => $menu['externalMenuId'] ?? $menu['id'] ?? '',
                    'name' => $menu['name'] ?? '',
                    'organization_id' => $menu['organizationId'] ?? $defaultOrganizationId,
                    'price_categories' => $priceCategories,
                ];
            })
            ->filter(fn (array $menu): bool => $menu['id'] !== '')
            ->values();

        return [
            'connected' => true,
            'organizations' => $organizations,
            'terminal_groups' => $terminalGroups,
            'external_menus' => $externalMenus,
        ];
    }

    public function configureWebhooks(Tenant $tenant, string $webhookUrl, string $authToken): void
    {
        if (!$tenant->iiko_organization_id) {
            throw new RuntimeException('Для webhook iiko не выбрана организация.');
        }

        $this->post($tenant, $tenant->iiko_api_key, '/api/1/webhooks/update_settings', [
            'organizationId' => $tenant->iiko_organization_id,
            'webHooksUri' => $webhookUrl,
            'authToken' => $authToken,
        ]);
    }

    public function syncExternalMenu(Tenant $tenant, TenantPlanLimits $planLimits): array
    {
        if (!$tenant->iiko_organization_id || !$tenant->iiko_external_menu_id) {
            throw new RuntimeException('Сначала выберите организацию и external menu iikoCloud в настройках компании.');
        }

        $availableMenusResponse = $this->post($tenant, $tenant->iiko_api_key, '/api/2/menu', [
            'organizationIds' => [$tenant->iiko_organization_id],
        ]);
        $availableMenus = collect($availableMenusResponse['externalMenus'] ?? []);
        $selectedMenu = $availableMenus->first(fn (array $menu): bool => (string) ($menu['externalMenuId'] ?? $menu['id'] ?? '') === (string) $tenant->iiko_external_menu_id);
        if (!$selectedMenu) {
            throw new RuntimeException('Выбранное external menu не найдено у организации iiko. Повторно загрузите меню в настройках.');
        }
        $availablePriceCategories = $selectedMenu['priceCategories'] ?? $availableMenusResponse['priceCategories'] ?? [];
        if ($tenant->iiko_price_category_id && $availablePriceCategories && !collect($availablePriceCategories)->contains(fn (array $category): bool => (string) ($category['id'] ?? '') === (string) $tenant->iiko_price_category_id)) {
            throw new RuntimeException('Выбранная категория цен отсутствует в external menu iiko.');
        }

        $payload = [
            'externalMenuId' => $tenant->iiko_external_menu_id,
            'organizationId' => $tenant->iiko_organization_id,
        ];
        if ($tenant->iiko_price_category_id) {
            $payload['priceCategoryId'] = $tenant->iiko_price_category_id;
        }

        $menu = $this->post($tenant, $tenant->iiko_api_key, '/api/menu/v3/by_id', $payload);
        $groups = $menu['itemsGroups'] ?? $menu['itemGroups'] ?? [];
        $imports = [];
        $ignored = 0;

        foreach ($groups as $group) {
            foreach ($group['items'] ?? [] as $item) {
                $variants = $item['sizePrices'] ?? [];
                if (!$variants) {
                    $variants = [[
                        'sizeId' => $item['sizeId'] ?? null,
                        'sizeName' => null,
                        'price' => data_get($item, 'price.currentPrice') ?? $item['price'] ?? null,
                    ]];
                }

                foreach ($variants as $index => $variant) {
                    $productId = $item['productId'] ?? null;
                    $price = data_get($variant, 'price.currentPrice') ?? $variant['price'] ?? null;
                    if (!$productId || !is_numeric($price)) {
                        $ignored++;
                        continue;
                    }

                    $name = trim((string) ($item['name'] ?? ''));
                    $sizeName = trim((string) ($variant['sizeName'] ?? $variant['name'] ?? ''));
                    if ($sizeName !== '') {
                        $name .= ' — '.$sizeName;
                    } elseif (count($variants) > 1) {
                        $name .= ' — вариант '.($index + 1);
                    }

                    $imports[] = [
                        'iiko_product_id' => (string) $productId,
                        'iiko_size_id' => isset($variant['sizeId']) ? (string) $variant['sizeId'] : null,
                        'name' => $name,
                        'description' => $item['description'] ?? null,
                        'category' => (string) ($group['name'] ?? 'Меню'),
                        'price' => number_format((float) $price, 2, '.', ''),
                        'image_url' => $item['buttonImageUrl'] ?? $item['imageUrl'] ?? null,
                        'is_available' => (bool) ($item['isAvailable'] ?? true) && !(bool) ($item['isHidden'] ?? false),
                    ];
                }
            }
        }

        if (!$imports) {
            throw new RuntimeException('В выбранном external menu нет блюд с ценой и ID, которые можно импортировать.');
        }

        $activeKeys = [];
        DB::transaction(function () use ($tenant, $imports, &$activeKeys, $planLimits): void {
            $lockedTenant = Tenant::query()->with('subscription')->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
            $existingProducts = $lockedTenant->products()->get(['iiko_product_id', 'iiko_size_id']);
            $existingKeys = $existingProducts->filter(fn (Product $product): bool => filled($product->iiko_product_id))
                ->mapWithKeys(fn (Product $product): array => [$product->iiko_product_id.'|'.($product->iiko_size_id ?? '') => true]);
            $incoming = collect($imports)->unique(fn (array $item): string => $item['iiko_product_id'].'|'.($item['iiko_size_id'] ?? ''));
            $newProducts = $incoming->filter(fn (array $item): bool => !$existingKeys->has($item['iiko_product_id'].'|'.($item['iiko_size_id'] ?? '')))->count();
            $planLimits->ensureCanAdd($lockedTenant, 'max_products', $existingProducts->count(), $newProducts);

            foreach ($incoming as $item) {
                $identity = $item['iiko_product_id'].'|'.($item['iiko_size_id'] ?? '');
                $activeKeys[$identity] = true;
                $lockedTenant->products()->updateOrCreate(
                    ['iiko_product_id' => $item['iiko_product_id'], 'iiko_size_id' => $item['iiko_size_id']],
                    [
                        'name' => $item['name'],
                        'description' => $item['description'],
                        'category' => $item['category'],
                        'price' => $item['price'],
                        'original_price' => null,
                        'image_url' => $item['image_url'],
                        'is_available' => $item['is_available'],
                    ],
                );
            }

            $lockedTenant->products()->whereNotNull('iiko_product_id')->get()->each(function (Product $product) use ($activeKeys): void {
                $identity = $product->iiko_product_id.'|'.($product->iiko_size_id ?? '');
                if (!isset($activeKeys[$identity]) && $product->is_available) {
                    $product->update(['is_available' => false]);
                }
            });
        });

        return ['imported' => count($imports), 'ignored' => $ignored];
    }

    /** @return array{state: string, error: ?string} */
    public function commandStatus(Tenant $tenant, string $correlationId): array
    {
        if (!$tenant->iiko_organization_id) {
            throw new RuntimeException('Для проверки команды iiko не выбрана организация.');
        }

        $response = $this->post($tenant, $tenant->iiko_api_key, '/api/1/commands/status', [
            'organizationId' => $tenant->iiko_organization_id,
            'correlationId' => $correlationId,
        ]);

        return [
            'state' => (string) ($response['state'] ?? ''),
            'error' => IikoErrorMessage::from($response),
        ];
    }

    /** @return array<string, string> iiko order ID => iiko delivery status */
    public function deliveryStatuses(Tenant $tenant, array $orderIds): array
    {
        if (!$tenant->iiko_organization_id || !$orderIds) {
            return [];
        }

        $response = $this->post($tenant, $tenant->iiko_api_key, '/api/1/deliveries/by_id', [
            'organizationId' => $tenant->iiko_organization_id,
            'orderIds' => array_values(array_unique($orderIds)),
        ]);
        $deliveries = $response['orders'] ?? $response['deliveries'] ?? [];
        $statuses = [];

        foreach ($deliveries as $delivery) {
            $orderId = data_get($delivery, 'id')
                ?? data_get($delivery, 'orderInfo.id')
                ?? data_get($delivery, 'order.id');
            $status = data_get($delivery, 'deliveryStatus')
                ?? data_get($delivery, 'order.deliveryStatus');

            if (is_string($orderId) && is_string($status) && $orderId !== '' && $status !== '') {
                $statuses[$orderId] = $status;
            }
        }

        return $statuses;
    }

    public function submitOrder(Order $order): array
    {
        $order->loadMissing(['tenant', 'branch', 'items']);
        $tenant = $order->tenant;

        $terminalGroupId = $order->branch?->iiko_terminal_group_id ?: $tenant?->iiko_terminal_group_id;
        if (!$tenant?->iiko_organization_id || !$terminalGroupId) {
            throw new RuntimeException('Для компании или выбранного филиала не выбрана терминальная группа iikoCloud.');
        }

        $items = $order->items->map(function ($item): array {
            $productId = $item->iiko_product_id;
            if (!$productId) {
                throw new RuntimeException("Для блюда «{$item->name_snapshot}» не задан ID товара iiko.");
            }

            $modifiers = collect($item->modifiers_snapshot ?? [])
                ->flatMap(fn (array $group): array => collect($group['options'] ?? [])
                    ->map(fn (array $option): array => [
                        'productId' => $option['iiko_product_id'] ?? '',
                        'amount' => 1,
                    ])
                    ->all())
                ->values()
                ->all();

            return array_filter([
                'type' => 'Product',
                'productId' => $productId,
                'sizeId' => $item->iiko_size_id,
                'amount' => (int) $item->quantity,
                'modifiers' => $modifiers ?: null,
            ], fn ($value) => $value !== null);
        })->all();

        if (!$items) {
            throw new RuntimeException('В заказе нет строк для передачи в iikoCloud.');
        }

        $digits = PhoneNumber::digits($order->customer_phone);
        if ($digits === '') {
            throw new RuntimeException('Для заказа не указан корректный телефон покупателя.');
        }
        $phone = '+'.$digits;

        $iikoOrder = [
            'id' => $order->iiko_submission_key ?: $order->public_id,
            'phone' => $phone,
            'customer' => ['type' => 'one-time', 'name' => 'Покупатель сайта'],
            'orderServiceType' => $order->fulfillment_type === 'pickup' ? 'DeliveryByClient' : 'DeliveryByCourier',
            'items' => $items,
            'sourceKey' => 'eda.food-delivery',
        ];
        if ($order->fulfillment_type !== 'pickup') {
            $iikoOrder['deliveryPoint'] = [
                'address' => ['type' => 'city', 'line1' => mb_substr((string) $order->address, 0, 250)],
            ];
            if ($order->delivery_latitude !== null && $order->delivery_longitude !== null) {
                $iikoOrder['deliveryPoint']['coordinates'] = [
                    'latitude' => (float) $order->delivery_latitude,
                    'longitude' => (float) $order->delivery_longitude,
                ];
            }
        }

        $response = $this->post($tenant, $tenant->iiko_api_key, '/api/1/deliveries/create', [
            'organizationId' => $tenant->iiko_organization_id,
            'terminalGroupId' => $terminalGroupId,
            'order' => $iikoOrder,
        ]);

        $externalId = data_get($response, 'orderInfo.id')
            ?? data_get($response, 'order.id')
            ?? data_get($response, 'id');
        $correlationId = data_get($response, 'correlationId');

        if (!$externalId && !$correlationId) {
            throw new RuntimeException('iikoCloud не подтвердил создание заказа. Повторная отправка использует тот же ключ заказа.');
        }

        return [
            'accepted' => !$correlationId,
            'processing' => (bool) $correlationId,
            'correlation_id' => $correlationId,
            'external_id' => $externalId ? (string) $externalId : null,
        ];
    }

    private function post(Tenant $tenant, ?string $apiKey, string $path, array $payload): array
    {
        $apiKey = trim((string) $apiKey);
        $appId = trim((string) config('services.iiko.app_id'));
        $clientSecret = trim((string) config('services.iiko.client_secret'));

        if ($apiKey === '' || $appId === '' || $clientSecret === '') {
            throw new RuntimeException('Настройте iiko API key компании и IIKO_APP_ID / IIKO_CLIENT_SECRET на сервере.');
        }

        $response = $this->send($path, $payload, $this->token($tenant, $apiKey));
        if ($response->status() === 401) {
            Cache::forget($this->tokenCacheKey($tenant, $apiKey));
            $response = $this->send($path, $payload, $this->token($tenant, $apiKey));
        }

        if (!$response->successful()) {
            $status = $response->status();
            $errorCode = $response->json('error') ?: $response->json('code') ?: $response->json('errorCode');
            $errorCode = is_string($errorCode) ? mb_substr(trim($errorCode), 0, 120) : null;
            $correlationId = $response->json('correlationId');
            if (in_array($status, [400, 402, 403, 404, 422, 423], true)) {
                throw new IikoRequestRejected(
                    $status,
                    is_string($correlationId) ? $correlationId : null,
                    is_string($errorCode) ? $errorCode : null,
                    IikoErrorMessage::from($response->json() ?? []),
                );
            }

            throw new IikoApiError(
                $status,
                $errorCode,
                is_string($correlationId) ? $correlationId : null,
                IikoErrorMessage::from($response->json() ?? []),
            );
        }

        return $response->json() ?? [];
    }

    private function send(string $path, array $payload, string $token): Response
    {
        return Http::baseUrl(rtrim((string) config('services.iiko.base_url'), '/'))
            ->acceptJson()
            ->asJson()
            ->withToken($token)
            ->connectTimeout(5)
            ->timeout(20)
            ->post($path, $payload);
    }

    private function token(Tenant $tenant, string $apiKey): string
    {
        $cacheKey = $this->tokenCacheKey($tenant, $apiKey);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($apiKey): string {
            $response = Http::baseUrl(rtrim((string) config('services.iiko.base_url'), '/'))
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post('/api/v2/access_token', [
                    'appId' => config('services.iiko.app_id'),
                    'clientSecret' => config('services.iiko.client_secret'),
                    'apiKey' => $apiKey,
                ]);

            if (!$response->successful() || !is_string($response->json('token'))) {
                $correlationId = $response->json('correlationId');
                $errorCode = $response->json('error') ?: $response->json('code') ?: $response->json('errorCode');
                throw new IikoApiError(
                    $response->status(),
                    is_string($errorCode) ? mb_substr(trim($errorCode), 0, 120) : null,
                    is_string($correlationId) ? $correlationId : null,
                    'iikoCloud не выдал токен. Проверьте интеграционные ключи.',
                );
            }

            return $response->json('token');
        });
    }

    private function tokenCacheKey(Tenant $tenant, string $apiKey): string
    {
        return 'iiko-token:'.$tenant->getKey().':'.hash('sha256', $apiKey);
    }
}
