<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SubmitOrderToPos;
use App\Models\Branch;
use App\Models\IikoWebhookSubscription;
use App\Models\Tenant;
use App\Services\Pos\IikoCloudAdapter;
use App\Services\Pos\IikoAdminMessage;
use App\Services\Subscription\TenantPlanLimits;
use App\Support\DeliveryZoneGeometry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use RuntimeException;

class TenantAdminController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $data = $request->validate(['timezone' => ['sometimes', 'string', 'timezone']]);
        $tenant = $request->attributes->get('currentTenant');
        $filterTimezone = $data['timezone'] ?? config('app.timezone', 'UTC');
        $databaseTimezone = config('app.timezone', 'UTC');
        $localDayStart = CarbonImmutable::now($filterTimezone)->startOfDay();
        $dayStart = $localDayStart->setTimezone($databaseTimezone)->format('Y-m-d H:i:s');
        $dayEnd = $localDayStart->addDay()->setTimezone($databaseTimezone)->format('Y-m-d H:i:s');
        $todayOrders = $tenant->orders()
            ->where('created_at', '>=', $dayStart)
            ->where('created_at', '<', $dayEnd);

        return response()->json([
            'access_as_of_date' => today()->toDateString(),
            'company' => ['id' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug],
            'subscription' => [
                'plan_name' => $tenant->subscription?->plan_name,
                'status' => $tenant->subscription?->status,
                'starts_on' => $tenant->subscription?->starts_on?->toDateString(),
                'ends_on' => $tenant->subscription?->ends_on?->toDateString(),
                'max_products' => $tenant->subscription?->max_products,
                'max_branches' => $tenant->subscription?->max_branches,
                'max_domains' => $tenant->subscription?->max_domains,
                'usage' => [
                    'products' => $tenant->products()->count(),
                    'branches' => $tenant->branches()->count(),
                    'domains' => $tenant->domains()->count(),
                ],
            ],
            'stats' => [
                'new_orders' => $tenant->orders()->whereIn('status', ['new', 'accepted', 'cooking', 'ready', 'delivering'])->count(),
                'orders_today' => (clone $todayOrders)->count(),
                'sales_today' => (clone $todayOrders)->whereIn('status', ['completed'])->sum('total'),
                'active_products' => $tenant->products()->where('is_available', true)->count(),
                'active_branches' => $tenant->branches()->where('is_active', true)->count(),
                'total_domains' => $tenant->domains()->count(),
                'active_domains' => $tenant->domains()->where('status', 'active')->count(),
            ],
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');

        return response()->json(['settings' => $this->publicSettings($tenant)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $data = $request->validate([
            'storefront_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'mobile_app_id' => ['sometimes', 'nullable', 'regex:/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/', Rule::unique('tenants', 'mobile_app_id')->ignore($tenant->id)],
            'mobile_app_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:160'],
            'hero_title' => ['sometimes', 'nullable', 'string', 'max:160'],
            'hero_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'accepts_delivery' => ['sometimes', 'required', 'boolean'],
            'accepts_pickup' => ['sometimes', 'required', 'boolean'],
            'primary_color' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'accent_color' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'delivery_min_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
            'delivery_max_minutes' => ['sometimes', 'nullable', 'integer', 'max:1440'],
            'free_delivery_minimum' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'minimum_delivery_order_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'delivery_zones_json' => ['sometimes', 'nullable', 'string', 'max:50000', 'json'],
            'opening_hours' => ['sometimes', 'nullable', 'string', 'max:120'],
            'about_title' => ['sometimes', 'nullable', 'string', 'max:160'],
            'about_text' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'pos_adapter' => ['sometimes', 'required', Rule::in(['fake', 'iiko'])],
            'iiko_api_key' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'iiko_organization_id' => ['sometimes', 'nullable', 'string', 'max:80', Rule::unique('tenants', 'iiko_organization_id')->ignore($tenant->id)],
            'iiko_terminal_group_id' => ['sometimes', 'nullable', 'string', 'max:80'],
            'iiko_external_menu_id' => ['sometimes', 'nullable', 'string', 'max:80'],
            'iiko_price_category_id' => ['sometimes', 'nullable', 'string', 'max:80'],
        ], [
            'iiko_organization_id.unique' => 'Эта организация iiko уже подключена к другой компании.',
        ]);
        if (array_key_exists('iiko_api_key', $data) && blank($data['iiko_api_key'])) {
            unset($data['iiko_api_key']);
        }
        if (array_key_exists('delivery_zones_json', $data)) {
            $zones = json_decode($data['delivery_zones_json'] ?: '[]', true);
            if (!is_array($zones) || ($zones['type'] ?? null) !== 'FeatureCollection' || !is_array($zones['features'] ?? null) || !array_is_list($zones['features']) || count($zones['features']) > 20) {
                throw ValidationException::withMessages(['delivery_zones_json' => 'Укажите не более 20 зон в формате GeoJSON FeatureCollection.']);
            }
            foreach ($zones['features'] as $index => &$zone) {
                if (!is_array($zone) || ($zone['type'] ?? null) !== 'Feature' || ($zone['geometry']['type'] ?? null) !== 'Polygon') {
                    throw ValidationException::withMessages(['delivery_zones_json' => 'Каждая зона должна быть GeoJSON Feature с геометрией Polygon.']);
                }
                $properties = $zone['properties'] ?? [];
                if ($properties === null) {
                    $properties = [];
                }
                if (!is_array($properties)) {
                    throw ValidationException::withMessages(['delivery_zones_json' => 'Параметры каждой зоны должны быть объектом GeoJSON.']);
                }
                if (isset($properties['color']) && (!is_string($properties['color']) || !preg_match('/^#[0-9a-fA-F]{6}$/', $properties['color']))) {
                    throw ValidationException::withMessages(['delivery_zones_json' => 'Укажите для зоны цвет в формате #RRGGBB.']);
                }
                $this->normalizeDeliveryZoneRange($properties, 'delivery_price_min', 'delivery_price_max', 0, 99999999.99, false, $index);
                $this->normalizeDeliveryZoneRange($properties, 'delivery_time_min', 'delivery_time_max', 1, 1440, true, $index);
                $zone['properties'] = $properties;
                $rings = $zone['geometry']['coordinates'] ?? null;
                if (!is_array($rings) || $rings === []) {
                    throw ValidationException::withMessages(['delivery_zones_json' => 'У каждой зоны должен быть внешний контур.']);
                }
                if (count($rings) > DeliveryZoneGeometry::MAX_RINGS) {
                    throw ValidationException::withMessages(['delivery_zones_json' => 'Одна зона может содержать не более '.(DeliveryZoneGeometry::MAX_RINGS - 1).' внутренних контуров.']);
                }
                $totalVertices = 0;
                foreach ($rings as $ring) {
                    if (is_array($ring) && count($ring) > DeliveryZoneGeometry::MAX_VERTICES_PER_RING + 1) {
                        throw ValidationException::withMessages(['delivery_zones_json' => 'Каждый контур может содержать не более '.DeliveryZoneGeometry::MAX_VERTICES_PER_RING.' вершин.']);
                    }
                    if (!DeliveryZoneGeometry::isValidRing($ring)) {
                        throw ValidationException::withMessages(['delivery_zones_json' => 'Каждый контур должен быть замкнутым, иметь площадь, не пересекать сам себя и использовать координаты [долгота, широта].']);
                    }
                    $totalVertices += count($ring) - 1;
                }
                if ($totalVertices > DeliveryZoneGeometry::MAX_TOTAL_VERTICES) {
                    throw ValidationException::withMessages(['delivery_zones_json' => 'Все контуры одной зоны вместе могут содержать не более '.DeliveryZoneGeometry::MAX_TOTAL_VERTICES.' вершин.']);
                }
                if (!DeliveryZoneGeometry::hasValidTopology($rings)) {
                    throw ValidationException::withMessages(['delivery_zones_json' => 'Внутренние контуры должны находиться внутри внешнего и не пересекаться между собой или с его границей.']);
                }
            }
            unset($zone);
            $data['delivery_zones'] = $zones;
            unset($data['delivery_zones_json']);
        }
        $tenant = DB::transaction(function () use ($tenant, $data): Tenant {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('delivery_min_minutes', $data) || array_key_exists('delivery_max_minutes', $data)) {
                $deliveryMin = array_key_exists('delivery_min_minutes', $data)
                    ? $data['delivery_min_minutes']
                    : $lockedTenant->delivery_min_minutes;
                $deliveryMax = array_key_exists('delivery_max_minutes', $data)
                    ? $data['delivery_max_minutes']
                    : $lockedTenant->delivery_max_minutes;

                if ($deliveryMin !== null && $deliveryMax !== null && (int) $deliveryMax < (int) $deliveryMin) {
                    throw ValidationException::withMessages([
                        'delivery_max_minutes' => 'Верхняя граница срока доставки должна быть не меньше нижней.',
                    ]);
                }
            }

            if ($this->posIntegrationChanged($lockedTenant, $data)) {
                $this->ensurePosConfigurationCanChange($lockedTenant);
            }

            $acceptsDelivery = (bool) ($data['accepts_delivery'] ?? $lockedTenant->accepts_delivery);
            $acceptsPickup = (bool) ($data['accepts_pickup'] ?? $lockedTenant->accepts_pickup);
            if (!$acceptsDelivery && !$acceptsPickup) {
                throw ValidationException::withMessages(['accepts_delivery' => 'Включите доставку или самовывоз, чтобы принимать заказы.']);
            }
            if ($acceptsPickup && !$this->hasActivePickupBranch($lockedTenant)) {
                throw ValidationException::withMessages(['accepts_pickup' => 'Добавьте активный филиал с адресом, прежде чем включать самовывоз.']);
            }

            $lockedTenant->update($data);

            return $lockedTenant->refresh();
        });

        return response()->json(['settings' => $this->publicSettings($tenant)]);
    }

    public function deleteIikoApiKey(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $tenant = DB::transaction(function () use ($tenant): Tenant {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $hasApiKey = filled($lockedTenant->iiko_api_key);
            $hasWebhook = filled($lockedTenant->iiko_organization_id)
                && IikoWebhookSubscription::query()->where('organization_id', $lockedTenant->iiko_organization_id)->exists();

            if ($hasApiKey || $hasWebhook) {
                $this->ensurePosConfigurationCanChange($lockedTenant);
            }
            if ($hasApiKey) {
                $lockedTenant->iiko_api_key = null;
                $lockedTenant->save();
            }
            if ($hasWebhook) {
                IikoWebhookSubscription::query()->where('organization_id', $lockedTenant->iiko_organization_id)->delete();
            }

            return $lockedTenant->refresh();
        });

        return response()->json([
            'message' => 'Ключ iiko и локальный токен webhook удалены.',
            'settings' => $this->publicSettings($tenant),
        ]);
    }

    private function ensurePosConfigurationCanChange(Tenant $tenant): void
    {
        if ($tenant->orders()
                ->where(function ($orders) use ($tenant): void {
                    $orders->whereIn('sync_status', ['pending', 'sending'])
                        ->orWhere(function ($failedOrders) use ($tenant): void {
                            $failedOrders->where('sync_status', 'failed')
                                ->where(function ($adapterOrders) use ($tenant): void {
                                    $adapterOrders->where('pos_adapter', 'iiko');
                                    $adapterOrders->orWhere(function ($legacyOrders) use ($tenant): void {
                                        $legacyOrders->whereNull('pos_adapter')
                                            ->where(function ($externalId) use ($tenant): void {
                                                $externalId->where(function ($knownIikoId): void {
                                                    $knownIikoId->whereNotNull('iiko_order_id')
                                                        ->where('iiko_order_id', 'not like', 'DEMO-%');
                                                });
                                                if ($tenant->pos_adapter === 'iiko') {
                                                    $externalId->orWhereNull('iiko_order_id');
                                                }
                                            });
                                    });
                                });
                        })
                        ->orWhere(function ($acceptedOrders): void {
                            $acceptedOrders->where('sync_status', 'accepted')
                                ->whereNotIn('status', ['completed', 'cancelled']);
                        });
                })
                ->exists()) {
            throw ValidationException::withMessages([
                'pos_adapter' => 'Завершите или повторите незавершённые заказы в текущей POS-системе, прежде чем менять её настройки.',
            ]);
        }
    }

    private function hasActivePickupBranch(Tenant $tenant, ?int $exceptBranchId = null): bool
    {
        return $tenant->branches()
            ->where('is_active', true)
            ->whereNotNull('address')
            ->where('address', '<>', '')
            ->when($exceptBranchId, fn ($branches) => $branches->where('id', '<>', $exceptBranchId))
            ->exists();
    }

    private function ensureBranchHasNoPendingIikoOrders(Tenant $tenant, int $branchId): void
    {
        $pendingIikoOrders = $tenant->orders()
            ->where('branch_id', $branchId)
            ->whereIn('sync_status', ['pending', 'sending', 'failed'])
            ->where(function ($orders) use ($tenant): void {
                $orders->where('pos_adapter', 'iiko');
                $orders->orWhere(function ($legacyOrders) use ($tenant): void {
                    $legacyOrders->whereNull('pos_adapter')
                        ->where(function ($externalId) use ($tenant): void {
                            $externalId->where(function ($knownIikoId): void {
                                $knownIikoId->whereNotNull('iiko_order_id')
                                    ->where('iiko_order_id', 'not like', 'DEMO-%');
                            });
                            if ($tenant->pos_adapter === 'iiko') {
                                $externalId->orWhereNull('iiko_order_id');
                            }
                        });
                });
            })
            ->exists();

        if ($pendingIikoOrders) {
            throw ValidationException::withMessages([
                'branch' => 'Кассовую привязку филиала нельзя изменить или удалить, пока его заказы ожидают отправки или повтора в iiko. Сначала завершите синхронизацию заказов.',
            ]);
        }
    }

    private function snapshotLegacyBranchOrders(Tenant $tenant, Branch $branch): void
    {
        $tenant->orders()
            ->where('branch_id', $branch->id)
            ->whereNull('branch_name_snapshot')
            ->update([
                'branch_name_snapshot' => $branch->name,
                'branch_address_snapshot' => $branch->address,
            ]);
    }

    private function posIntegrationChanged(Tenant $tenant, array $data): bool
    {
        foreach ([
            'pos_adapter',
            'iiko_api_key',
            'iiko_organization_id',
            'iiko_terminal_group_id',
            'iiko_external_menu_id',
            'iiko_price_category_id',
        ] as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            $currentValue = $tenant->getAttribute($field);
            $newValue = $data[$field];
            if ($field !== 'pos_adapter') {
                $currentValue = filled($currentValue) ? (string) $currentValue : null;
                $newValue = filled($newValue) ? (string) $newValue : null;
            }

            if ($currentValue !== $newValue) {
                return true;
            }
        }

        return false;
    }

    private function publicSettings(\App\Models\Tenant $tenant): array
    {
        return [
            'name' => $tenant->storefront_name ?: $tenant->name,
            'storefront_name' => $tenant->storefront_name,
            'tagline' => $tenant->tagline,
            'hero_title' => $tenant->hero_title,
            'hero_description' => $tenant->hero_description,
            'phone' => $tenant->phone,
            'address' => $tenant->address,
            'accepts_delivery' => $tenant->accepts_delivery,
            'accepts_pickup' => $tenant->accepts_pickup,
            'primary_color' => $tenant->primary_color,
            'accent_color' => $tenant->accent_color,
            'delivery_min_minutes' => $tenant->delivery_min_minutes,
            'delivery_max_minutes' => $tenant->delivery_max_minutes,
            'free_delivery_minimum' => $tenant->free_delivery_minimum,
            'minimum_delivery_order_amount' => $tenant->minimum_delivery_order_amount,
            'delivery_zones_json' => json_encode($tenant->delivery_zones ?? ['type' => 'FeatureCollection', 'features' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'opening_hours' => $tenant->opening_hours,
            'about_title' => $tenant->about_title,
            'about_text' => $tenant->about_text,
            'mobile_app_id' => $tenant->mobile_app_id,
            'mobile_app_name' => $tenant->mobile_app_name,
            'pos_adapter' => $tenant->pos_adapter ?: 'fake',
            'iiko_api_key_configured' => filled($tenant->iiko_api_key),
            'iiko_server_credentials_configured' => filled(config('services.iiko.app_id')) && filled(config('services.iiko.client_secret')),
            'iiko_organization_id' => $tenant->iiko_organization_id,
            'iiko_terminal_group_id' => $tenant->iiko_terminal_group_id,
            'iiko_external_menu_id' => $tenant->iiko_external_menu_id,
            'iiko_price_category_id' => $tenant->iiko_price_category_id,
            'iiko_webhook_configured' => $tenant->iiko_organization_id && \App\Models\IikoWebhookSubscription::query()->where('organization_id', $tenant->iiko_organization_id)->exists(),
            'iiko_webhook_endpoint_available' => filled(config('services.iiko.webhook_url')),
        ];
    }

    public function testIikoConnection(Request $request, IikoCloudAdapter $iiko): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $data = $request->validate([
            'iiko_api_key' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'iiko_organization_id' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);
        $apiKey = filled($data['iiko_api_key'] ?? null) ? $data['iiko_api_key'] : $tenant->iiko_api_key;

        try {
            return response()->json($iiko->testConnection($tenant, $apiKey, $data['iiko_organization_id'] ?? null));
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['iiko' => $exception instanceof IikoAdminMessage ? $exception->adminMessage() : $exception->getMessage()]);
        }
    }

    public function syncIikoMenu(Request $request, IikoCloudAdapter $iiko, TenantPlanLimits $planLimits): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        if (!filled($tenant->iiko_api_key)) {
            throw ValidationException::withMessages(['iiko' => 'Сначала укажите и сохраните API-ключ iiko.']);
        }
        if (!filled($tenant->iiko_organization_id)) {
            throw ValidationException::withMessages(['iiko' => 'Сначала выберите и сохраните организацию iiko.']);
        }
        if (!filled($tenant->iiko_external_menu_id)) {
            throw ValidationException::withMessages(['iiko' => 'Сначала выберите и сохраните External menu iiko.']);
        }

        try {
            return response()->json($iiko->syncExternalMenu($tenant, $planLimits));
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['iiko' => $exception instanceof IikoAdminMessage ? $exception->adminMessage() : $exception->getMessage()]);
        }
    }

    public function products(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');

        return response()->json(['products' => $tenant->products()->orderBy('category')->orderBy('name')->get()]);
    }

    public function productCategories(Request $request): JsonResponse
    {
        $categories = $request->attributes->get('currentTenant')->products()
            ->whereNotNull('category')
            ->where('category', '<>', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        return response()->json(['categories' => $categories]);
    }

    public function showProduct(Request $request, string $tenantSlug, string $productId): JsonResponse
    {
        $product = $request->attributes->get('currentTenant')->products()->whereKey($productId)->firstOrFail();

        return response()->json(['product' => $product]);
    }

    public function branches(Request $request): JsonResponse
    {
        return response()->json(['branches' => $request->attributes->get('currentTenant')->branches()->orderBy('name')->get()]);
    }

    public function storeBranch(Request $request, TenantPlanLimits $planLimits): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'iiko_terminal_group_id' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);
        $tenant = $request->attributes->get('currentTenant');
        if (array_key_exists('address', $data)) {
            $data['address'] = filled($data['address']) ? trim($data['address']) : null;
        }
        $branch = DB::transaction(function () use ($tenant, $data, $planLimits) {
            $lockedTenant = Tenant::query()->with('subscription')->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            if ($lockedTenant->accepts_pickup && ($data['is_active'] ?? true) && blank($data['address'] ?? null)
                && !$this->hasActivePickupBranch($lockedTenant)) {
                throw ValidationException::withMessages(['address' => 'Для активного филиала самовывоза укажите адрес.']);
            }
            $planLimits->ensureCanAdd($lockedTenant, 'max_branches', $lockedTenant->branches()->count());

            return $lockedTenant->branches()->create($data);
        });

        return response()->json(['branch' => $branch], 201);
    }

    public function updateBranch(Request $request, string $tenantSlug, string $branchId): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'iiko_terminal_group_id' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);
        $tenant = $request->attributes->get('currentTenant');
        if (array_key_exists('address', $data)) {
            $data['address'] = filled($data['address']) ? trim($data['address']) : null;
        }
        $branch = DB::transaction(function () use ($tenant, $branchId, $data) {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $branch = $lockedTenant->branches()->whereKey($branchId)->lockForUpdate()->firstOrFail();
            if (array_key_exists('iiko_terminal_group_id', $data)
                && (filled($data['iiko_terminal_group_id']) ? (string) $data['iiko_terminal_group_id'] : null)
                    !== (filled($branch->iiko_terminal_group_id) ? (string) $branch->iiko_terminal_group_id : null)) {
                $this->ensureBranchHasNoPendingIikoOrders($lockedTenant, (int) $branch->id);
            }
            $branchWillBeActive = (bool) ($data['is_active'] ?? $branch->is_active);
            $branchAddress = array_key_exists('address', $data) ? $data['address'] : $branch->address;
            $branchWillBePickupLocation = $branchWillBeActive && filled($branchAddress);
            if ($lockedTenant->accepts_pickup && !$branchWillBePickupLocation && $branch->is_active && filled($branch->address)
                && !$this->hasActivePickupBranch($lockedTenant, (int) $branch->id)) {
                throw ValidationException::withMessages(['address' => 'Самовывоз должен оставаться привязанным хотя бы к одному активному филиалу с адресом.']);
            }
            $this->snapshotLegacyBranchOrders($lockedTenant, $branch);
            $branch->update($data);

            return $branch->refresh();
        });

        return response()->json(['branch' => $branch]);
    }

    public function destroyBranch(Request $request, string $tenantSlug, string $branchId): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        DB::transaction(function () use ($tenant, $branchId): void {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $branch = $lockedTenant->branches()->whereKey($branchId)->lockForUpdate()->firstOrFail();
            $this->ensureBranchHasNoPendingIikoOrders($lockedTenant, (int) $branch->id);
            if ($lockedTenant->accepts_pickup && $branch->is_active && filled($branch->address)
                && !$this->hasActivePickupBranch($lockedTenant, (int) $branch->id)) {
                throw ValidationException::withMessages(['branch' => 'Сначала отключите самовывоз или добавьте другой активный филиал с адресом.']);
            }
            $this->snapshotLegacyBranchOrders($lockedTenant, $branch);
            $branch->delete();
        });

        return response()->json([], 204);
    }

    public function storeProduct(Request $request, TenantPlanLimits $planLimits): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'badge' => ['nullable', 'string', 'max:80'],
            'category' => ['required', 'string', 'max:80'],
            'price' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],
            'original_price' => ['nullable', 'numeric', 'min:0.01', 'max:99999999.99'],
            'emoji' => ['nullable', 'string', 'max:16'],
            'weight_grams' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'is_available' => ['sometimes', 'boolean'],
            'iiko_product_id' => ['nullable', 'string', 'max:120'],
            'iiko_size_id' => ['nullable', 'string', 'max:80'],
            'image_url' => ['nullable', Rule::url()->protocols($this->productImageUrlProtocols()), 'max:2048'],
            'modifier_groups' => ['sometimes', 'array', 'max:12'],
            'modifier_groups.*.id' => ['required', 'string', 'alpha_dash', 'distinct', 'max:64'],
            'modifier_groups.*.name' => ['required', 'string', 'max:80'],
            'modifier_groups.*.min_select' => ['required', 'integer', 'min:0', 'max:20'],
            'modifier_groups.*.max_select' => ['required', 'integer', 'min:1', 'max:20'],
            'modifier_groups.*.options' => ['required', 'array', 'min:1', 'max:20'],
            'modifier_groups.*.options.*.id' => ['required', 'string', 'alpha_dash', 'distinct', 'max:64'],
            'modifier_groups.*.options.*.name' => ['required', 'string', 'max:100'],
            'modifier_groups.*.options.*.price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'modifier_groups.*.options.*.iiko_product_id' => ['nullable', 'string', 'max:120'],
        ]);
        $this->validateModifierGroups($data['modifier_groups'] ?? []);
        $this->validateProductPricing($data['original_price'] ?? null, $data['price']);
        $tenant = $request->attributes->get('currentTenant');
        $product = DB::transaction(function () use ($tenant, $data, $planLimits) {
            $lockedTenant = Tenant::query()->with('subscription')->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $planLimits->ensureCanAdd($lockedTenant, 'max_products', $lockedTenant->products()->count());

            return $lockedTenant->products()->create($data);
        });

        return response()->json(['product' => $product], 201);
    }

    public function updateProduct(Request $request, string $tenantSlug, string $productId): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'badge' => ['sometimes', 'nullable', 'string', 'max:80'],
            'category' => ['sometimes', 'required', 'string', 'max:80'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0.01', 'max:99999999.99'],
            'original_price' => ['sometimes', 'nullable', 'numeric', 'min:0.01', 'max:99999999.99'],
            'emoji' => ['sometimes', 'nullable', 'string', 'max:16'],
            'weight_grams' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'is_available' => ['sometimes', 'boolean'],
            'iiko_product_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'iiko_size_id' => ['sometimes', 'nullable', 'string', 'max:80'],
            'image_url' => ['sometimes', 'nullable', Rule::url()->protocols($this->productImageUrlProtocols()), 'max:2048'],
            'modifier_groups' => ['sometimes', 'array', 'max:12'],
            'modifier_groups.*.id' => ['required', 'string', 'alpha_dash', 'distinct', 'max:64'],
            'modifier_groups.*.name' => ['required', 'string', 'max:80'],
            'modifier_groups.*.min_select' => ['required', 'integer', 'min:0', 'max:20'],
            'modifier_groups.*.max_select' => ['required', 'integer', 'min:1', 'max:20'],
            'modifier_groups.*.options' => ['required', 'array', 'min:1', 'max:20'],
            'modifier_groups.*.options.*.id' => ['required', 'string', 'alpha_dash', 'distinct', 'max:64'],
            'modifier_groups.*.options.*.name' => ['required', 'string', 'max:100'],
            'modifier_groups.*.options.*.price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'modifier_groups.*.options.*.iiko_product_id' => ['nullable', 'string', 'max:120'],
        ]);
        if (array_key_exists('modifier_groups', $data)) {
            $this->validateModifierGroups($data['modifier_groups']);
        }
        [$product, $previousImageUrl] = DB::transaction(function () use ($tenant, $productId, $data) {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $product = $lockedTenant->products()->whereKey($productId)->lockForUpdate()->firstOrFail();
            $previousImageUrl = $product->image_url;
            $this->validateProductPricing(
                array_key_exists('original_price', $data) ? $data['original_price'] : $product->original_price,
                $data['price'] ?? $product->price,
            );
            $product->update($data);

            return [$product->refresh(), $previousImageUrl];
        });
        $this->deleteManagedProductImage($tenant, $previousImageUrl, $product->image_url);

        return response()->json(['product' => $product]);
    }

    public function uploadProductImage(Request $request, string $tenantSlug, string $productId): JsonResponse
    {
        $data = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
        ]);
        $tenant = $request->attributes->get('currentTenant');
        $path = $data['image']->storePublicly("tenants/{$tenant->id}/products", 'public');

        if (! $path) {
            throw new RuntimeException('Не удалось сохранить фотографию. Проверьте настройки хранилища.');
        }

        try {
            $product = DB::transaction(function () use ($tenant, $productId, $path) {
                $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
                $product = $lockedTenant->products()->whereKey($productId)->lockForUpdate()->firstOrFail();
                $previousImageUrl = $product->image_url;
                $product->update(['image_url' => Storage::disk('public')->url($path)]);

                return [$product->refresh(), $previousImageUrl];
            });
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($path);
            throw $exception;
        }

        [$product, $previousImageUrl] = $product;
        $this->deleteManagedProductImage($tenant, $previousImageUrl, $product->image_url);

        return response()->json(['product' => $product]);
    }

    private function deleteManagedProductImage(Tenant $tenant, ?string $imageUrl, ?string $currentImageUrl = null): void
    {
        if (! $imageUrl) {
            return;
        }

        $disk = Storage::disk('public');
        $diskBasePath = rtrim((string) parse_url($disk->url(''), PHP_URL_PATH), '/');
        $tenantProductPrefix = $diskBasePath.'/tenants/'.$tenant->id.'/products/';
        $managedPath = static function (?string $url) use ($diskBasePath, $tenantProductPrefix): ?string {
            if (! $url) {
                return null;
            }

            $imagePath = (string) parse_url($url, PHP_URL_PATH);
            if (! str_starts_with($imagePath, $tenantProductPrefix)) {
                return null;
            }

            $relativeFilename = rawurldecode(substr($imagePath, strlen($tenantProductPrefix)));
            if ($relativeFilename === ''
                || $relativeFilename === '.'
                || $relativeFilename === '..'
                || str_contains($relativeFilename, '/')
                || str_contains($relativeFilename, '\\')
                || preg_match('/[\x00-\x1F]/', $relativeFilename) === 1) {
                return null;
            }

            return ltrim(substr($imagePath, strlen($diskBasePath)), '/');
        };
        $imageDiskPath = $managedPath($imageUrl);
        if ($imageDiskPath !== null && $imageDiskPath !== $managedPath($currentImageUrl)) {
            $disk->delete($imageDiskPath);
        }
    }

    private function validateProductPricing(mixed $originalPrice, mixed $price): void
    {
        if ($originalPrice !== null && (int) round((float) $originalPrice * 100) <= (int) round((float) $price * 100)) {
            throw ValidationException::withMessages([
                'original_price' => 'Цена до скидки должна быть выше текущей цены.',
            ]);
        }
    }

    /** @param array<int, array<string, mixed>> $groups */
    private function validateModifierGroups(array $groups): void
    {
        foreach ($groups as $index => $group) {
            $minimum = (int) ($group['min_select'] ?? 0);
            $maximum = (int) ($group['max_select'] ?? 0);
            $optionCount = count($group['options'] ?? []);
            if ($minimum > $maximum || $maximum > $optionCount) {
                throw ValidationException::withMessages([
                    "modifier_groups.{$index}.max_select" => 'Максимум выбора должен быть не меньше минимума и не больше числа вариантов.',
                ]);
            }
        }
    }

    private function productImageUrlProtocols(): array
    {
        return app()->isProduction() ? ['https'] : ['http', 'https'];
    }

    public function destroyProduct(Request $request, string $tenantSlug, string $productId): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $imageUrl = DB::transaction(function () use ($tenant, $productId): ?string {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $product = $lockedTenant->products()->whereKey($productId)->lockForUpdate()->firstOrFail();
            $imageUrl = $product->image_url;
            $product->delete();

            return $imageUrl;
        });
        $this->deleteManagedProductImage($tenant, $imageUrl);

        return response()->json([], 204);
    }

    public function orders(Request $request): JsonResponse
    {
        $data = $this->validatedOrderFilters($request, withPagination: true);
        $tenant = $request->attributes->get('currentTenant');
        $perPage = $data['per_page'] ?? 25;
        $page = $data['page'] ?? 1;
        $orders = $this->filteredOrders($tenant, $data)->paginate($perPage, ['*'], 'page', $page);
        if ($orders->currentPage() > $orders->lastPage()) {
            $orders = $this->filteredOrders($tenant, $data)->paginate($perPage, ['*'], 'page', $orders->lastPage());
        }
        $orders->getCollection()->each(function ($order) use ($tenant): void {
            $order->setAttribute('branch_name_snapshot', $order->branch_name_snapshot ?: $order->branch?->name);
            $order->setAttribute('branch_address_snapshot', $order->branch_address_snapshot ?: $order->branch?->address);
            $adapter = $order->resolvedPosAdapter($tenant->pos_adapter);
            $order->setAttribute('pos_adapter', $adapter);
            $order->setAttribute(
                'can_cancel_locally',
                $adapter !== 'iiko' || $order->sync_status === 'pending',
            );
            $order->setAttribute(
                'can_advance_status_locally',
                $adapter !== 'iiko' || $order->sync_status === 'failed',
            );
            $order->setAttribute(
                'requires_retry_confirmation',
                ($adapter === 'iiko' && $order->sync_status === 'failed')
                    || (bool) $order->iiko_retry_requires_new_key
                    || filled($order->iiko_correlation_id),
            );
        });

        return response()->json($orders);
    }

    public function orderFilters(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');

        return response()->json([
            'branches' => $tenant->branches()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function exportOrders(Request $request)
    {
        $data = $this->validatedOrderFilters($request);
        $tenant = $request->attributes->get('currentTenant');

        return response()->streamDownload(function () use ($tenant, $data): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Номер', 'Дата', 'Телефон', 'Получение', 'Адрес', 'Зона доставки', 'Доставка от', 'Доставка до', 'Время от, минут', 'Время до, минут', 'Филиал', 'Состав', 'Подытог', 'Итого', 'Статус'], ';', '"', '\\');

            $statusLabels = [
                'new' => 'Новый', 'accepted' => 'Принят', 'cooking' => 'Готовится',
                'ready' => 'Готов', 'delivering' => 'В доставке', 'completed' => 'Завершён', 'cancelled' => 'Отменён',
            ];

            $lastOrderId = $tenant->orders()->max('id');
            if ($lastOrderId === null) {
                fclose($output);

                return;
            }

            $this->filteredOrders($tenant, $data)
                ->where('orders.id', '<=', $lastOrderId)
                ->with(['items', 'branch'])
                ->lazyByIdDesc(250, 'id', 'id')
                ->each(function ($order) use ($output, $statusLabels): void {
                    $items = $order->items->map(function ($item): string {
                        $modifierNames = collect($item->modifiers_snapshot ?? [])
                            ->flatMap(fn (array $group) => collect($group['options'] ?? [])->pluck('name'))
                            ->filter(fn ($name) => is_string($name) && $name !== '')
                            ->implode(', ');

                        return $item->name_snapshot.($modifierNames !== '' ? ' ('.$modifierNames.')' : '').' × '.$item->quantity;
                    })->implode(', ');
                    $deliveryEstimate = is_array($order->delivery_estimate) ? $order->delivery_estimate : [];
                    $values = [
                        $order->id,
                        $order->created_at?->format('Y-m-d H:i:s'),
                        $order->customer_phone,
                        $order->fulfillment_type === 'pickup' ? 'Самовывоз' : 'Доставка',
                        $order->address,
                        $deliveryEstimate['name'] ?? null,
                        $deliveryEstimate['delivery_price_min'] ?? null,
                        $deliveryEstimate['delivery_price_max'] ?? null,
                        $deliveryEstimate['delivery_time_min'] ?? null,
                        $deliveryEstimate['delivery_time_max'] ?? null,
                        $order->branch_name_snapshot ?: $order->branch?->name,
                        $items,
                        $order->subtotal,
                        $order->total,
                        $statusLabels[$order->status] ?? $order->status,
                    ];
                    $values = array_map(fn ($value) => is_string($value) ? $this->safeCsvText($value) : $value, $values);
                    fputcsv($output, $values, ';', '"', '\\');
                });

            fclose($output);
        }, 'orders-'.$tenant->slug.'-'.now()->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function validatedOrderFilters(Request $request, bool $withPagination = false): array
    {
        $data = $request->validate($this->orderFilterRules($withPagination));
        if (isset($data['from_date'], $data['to_date']) && $data['to_date'] < $data['from_date']) {
            throw ValidationException::withMessages(['to_date' => 'Конечная дата должна быть не раньше начальной.']);
        }

        return $data;
    }

    private function orderFilterRules(bool $withPagination = false): array
    {
        $rules = [
            'status' => ['sometimes', 'string', Rule::in(['new', 'accepted', 'cooking', 'ready', 'delivering', 'completed', 'cancelled'])],
            'search' => ['sometimes', 'string', 'max:120'],
            'branch_id' => ['sometimes', 'integer', 'min:1'],
            'from_date' => ['sometimes', 'date_format:Y-m-d'],
            'to_date' => ['sometimes', 'date_format:Y-m-d'],
            'timezone' => ['sometimes', 'string', 'timezone'],
        ];
        if ($withPagination) {
            $rules['page'] = ['sometimes', 'integer', 'min:1', 'max:1000000'];
            $rules['per_page'] = ['sometimes', 'integer', 'min:1', 'max:100'];
        }

        return $rules;
    }

    private function filteredOrders(Tenant $tenant, array $data)
    {
        $query = $tenant->orders()->with(['items', 'branch'])->latest('id');
        if (!empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (!empty($data['branch_id'])) {
            $query->where('branch_id', $data['branch_id']);
        }
        $filterTimezone = $data['timezone'] ?? config('app.timezone', 'UTC');
        $databaseTimezone = config('app.timezone', 'UTC');
        if (!empty($data['from_date'])) {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $data['from_date'], $filterTimezone)
                ->setTimezone($databaseTimezone);
            $query->where('created_at', '>=', $from->format('Y-m-d H:i:s'));
        }
        if (!empty($data['to_date'])) {
            $until = CarbonImmutable::createFromFormat('!Y-m-d', $data['to_date'], $filterTimezone)
                ->addDay()
                ->setTimezone($databaseTimezone);
            $query->where('created_at', '<', $until->format('Y-m-d H:i:s'));
        }
        if (!empty($data['search'])) {
            $search = trim($data['search']);
            $query->where(function ($orders) use ($search): void {
                $orders->where('customer_phone', 'like', '%'.$search.'%')
                    ->orWhere('address', 'like', '%'.$search.'%')
                    ->orWhere('branch_name_snapshot', 'like', '%'.$search.'%')
                    ->orWhere('branch_address_snapshot', 'like', '%'.$search.'%')
                    ->orWhereHas('branch', fn ($branch) => $branch->where('name', 'like', '%'.$search.'%')->orWhere('address', 'like', '%'.$search.'%'))
                    ->orWhereHas('items', fn ($items) => $items->where('name_snapshot', 'like', '%'.$search.'%'));

                if (ctype_digit($search)) {
                    $orders->orWhere('id', (int) $search);
                }
            });
        }

        return $query;
    }

    private function safeCsvText(string $value): string
    {
        return preg_match('/^[\s\x00-\x1F]*[=+\-@]/u', $value) === 1 ? "'".$value : $value;
    }

    public function updateOrderStatus(Request $request, string $tenantSlug, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(['accepted', 'cooking', 'ready', 'delivering', 'completed', 'cancelled'])],
        ]);
        $transitions = [
            'new' => ['accepted', 'cancelled'],
            'accepted' => ['cooking', 'cancelled'],
            'cooking' => ['ready', 'cancelled'],
            'ready' => ['delivering', 'completed', 'cancelled'],
            'delivering' => ['completed', 'cancelled'],
            'completed' => [],
            'cancelled' => [],
        ];
        $tenant = $request->attributes->get('currentTenant');
        $order = DB::transaction(function () use ($tenant, $orderId, $data, $transitions) {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $order = $lockedTenant->orders()->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $adapter = $order->resolvedPosAdapter($lockedTenant->pos_adapter);
            if ($adapter === 'iiko' && in_array($order->sync_status, ['sending', 'accepted'], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Статус этого заказа обновляется из iiko. Измените его в кассе и дождитесь синхронизации.',
                ]);
            }
            if ($adapter === 'iiko' && $order->sync_status === 'pending' && $data['status'] !== 'cancelled') {
                throw ValidationException::withMessages([
                    'status' => 'Заказ ещё ожидает отправки в iiko. Дождитесь ответа кассы перед изменением статуса.',
                ]);
            }
            if ($data['status'] === 'cancelled' && $adapter === 'iiko' && $order->sync_status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Заказ уже передаётся в iiko или принят ею. Отмените его в iiko, чтобы статус синхронизировался обратно.']);
            }
            if ($data['status'] === 'delivering' && $order->fulfillment_type !== 'delivery') {
                throw ValidationException::withMessages(['status' => 'Статус «В доставке» доступен только для заказов с доставкой.']);
            }
            if (!in_array($data['status'], $transitions[$order->status] ?? [], true)) {
                throw ValidationException::withMessages(['status' => 'Недопустимый переход статуса заказа.']);
            }

            $order->update(['status' => $data['status']]);

            return $order->refresh();
        });

        return response()->json(['order' => $order]);
    }

    public function retryOrderSync(Request $request, string $tenantSlug, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'confirm_duplicate_risk' => ['sometimes', 'boolean'],
        ]);
        $tenant = $request->attributes->get('currentTenant');
        $order = DB::transaction(function () use ($tenant, $orderId, $data) {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $order = $lockedTenant->orders()->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $adapter = $order->resolvedPosAdapter($lockedTenant->pos_adapter);
            if ($adapter !== 'iiko') {
                throw ValidationException::withMessages(['sync_status' => 'Повторная отправка доступна только для заказов, подключённых к iiko.']);
            }
            if ($order->status === 'cancelled') {
                throw ValidationException::withMessages(['sync_status' => 'Отменённый заказ нельзя повторно отправить в POS.']);
            }
            if ($order->sync_status !== 'failed') {
                throw ValidationException::withMessages(['sync_status' => 'Повторно отправить можно только заказ с ошибкой синхронизации.']);
            }
            if ($order->status !== 'new') {
                throw ValidationException::withMessages([
                    'sync_status' => 'Нельзя повторно отправить заказ, который уже обрабатывается или завершён. Сверьте его статус с рестораном.',
                ]);
            }
            $requiresNewKey = $adapter === 'iiko'
                || $order->iiko_retry_requires_new_key
                || filled($order->iiko_correlation_id);
            if ($requiresNewKey && !($data['confirm_duplicate_risk'] ?? false)) {
                throw ValidationException::withMessages([
                    'confirm_duplicate_risk' => 'iiko могла уже принять этот заказ. Проверьте кассу и подтвердите повторную отправку отдельно.',
                ]);
            }

            $retry = [
                'sync_status' => 'pending',
                'iiko_sync_error' => null,
                'iiko_correlation_id' => null,
                'iiko_order_id' => null,
                'iiko_retry_requires_new_key' => false,
            ];
            if ($requiresNewKey) {
                $retry['iiko_submission_key'] = (string) Str::uuid();
            }
            $order->update($retry);

            return $order->refresh();
        });
        SubmitOrderToPos::dispatch($order->id)->afterCommit();

        return response()->json(['order' => $order], 202);
    }

    /** Normalize optional per-zone delivery price or time bounds. */
    private function normalizeDeliveryZoneRange(array &$properties, string $minimumKey, string $maximumKey, float $minimum, float $maximum, bool $integer, int $zoneIndex): void
    {
        $min = $properties[$minimumKey] ?? null;
        $max = $properties[$maximumKey] ?? null;
        $hasMin = $min !== null && $min !== '';
        $hasMax = $max !== null && $max !== '';
        $label = str_starts_with($minimumKey, 'delivery_price') ? 'стоимости' : 'времени доставки';
        $field = "delivery_zones_json.features.{$zoneIndex}.properties.{$minimumKey}";
        if ($hasMin !== $hasMax) {
            throw ValidationException::withMessages([$field => "Укажите обе границы диапазона {$label} или оставьте их пустыми."]);
        }
        if (!$hasMin) {
            $properties[$minimumKey] = null;
            $properties[$maximumKey] = null;

            return;
        }
        if (!is_numeric($min) || !is_numeric($max)) {
            throw ValidationException::withMessages([$field => 'Границы диапазона должны быть числами.']);
        }
        $minValue = (float) $min;
        $maxValue = (float) $max;
        $hasExcessPricePrecision = !$integer
            && (abs(round($minValue, 2) - $minValue) > 1e-9 || abs(round($maxValue, 2) - $maxValue) > 1e-9);
        if ($hasExcessPricePrecision) {
            throw ValidationException::withMessages([$field => 'Стоимость доставки укажите с точностью до копеек (не более двух знаков после запятой).']);
        }
        if (!is_finite($minValue) || !is_finite($maxValue) || $minValue < $minimum || $maxValue > $maximum || $maxValue < $minValue
            || ($integer && (floor($minValue) !== $minValue || floor($maxValue) !== $maxValue))) {
            throw ValidationException::withMessages([$field => "Проверьте диапазон {$label}: верхняя граница должна быть не меньше нижней."]);
        }
        $properties[$minimumKey] = $integer ? (int) $minValue : round($minValue, 2);
        $properties[$maximumKey] = $integer ? (int) $maxValue : round($maxValue, 2);
    }
}
