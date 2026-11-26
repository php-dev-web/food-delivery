<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SubmitOrderToPos;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\DeliveryZoneGeometry;
use App\Support\PhoneNumber;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StorefrontController extends Controller
{
    public function menu(string $tenantSlug): JsonResponse
    {
        $tenant = $this->activeTenant($tenantSlug);

        return response()->json([
            'tenant' => [
                'name' => $tenant->storefront_name ?: $tenant->name,
                'slug' => $tenant->slug,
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
                'delivery_zones' => $tenant->delivery_zones ?? ['type' => 'FeatureCollection', 'features' => []],
                'opening_hours' => $tenant->opening_hours,
                'about_title' => $tenant->about_title,
                'about_text' => $tenant->about_text,
            ],
            'products' => $tenant->products()->where('is_available', true)->orderByRaw('sort_order IS NULL')->orderBy('sort_order')->orderBy('id')->get([
                'id', 'name', 'description', 'badge', 'price', 'original_price', 'category', 'emoji', 'weight_grams', 'image_url', 'modifier_groups',
            ]),
        ]);
    }

    public function branches(string $tenantSlug): JsonResponse
    {
        $tenant = $this->activeTenant($tenantSlug);

        return response()->json([
            'branches' => $tenant->branches()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'address']),
        ]);
    }

    public function createOrder(Request $request, string $tenantSlug): JsonResponse
    {
        $tenant = $this->activeTenant($tenantSlug);
        $request->merge([
            'fulfillment_type' => $request->input('fulfillment_type', 'delivery'),
            'idempotency_key' => $request->header('Idempotency-Key'),
        ]);
        $data = $request->validate([
            'customer_phone' => ['required', 'string', 'max:40'],
            'fulfillment_type' => ['required', Rule::in(['delivery', 'pickup'])],
            'address' => ['required_if:fulfillment_type,delivery', 'nullable', 'string', 'max:500'],
            'delivery_latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'delivery_longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'branch_id' => ['nullable', 'integer'],
            'idempotency_key' => ['nullable', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'items.*.unit_price' => ['sometimes', 'numeric', 'min:0'],
            'items.*.modifiers' => ['sometimes', 'array', 'max:80'],
            'items.*.modifiers.*.group_id' => ['required', 'string', 'max:64'],
            'items.*.modifiers.*.option_id' => ['required', 'string', 'max:64'],
        ]);
        if ($data['fulfillment_type'] === 'delivery' && !$this->hasDeliveryHouseNumber($data['address'] ?? '')) {
            throw ValidationException::withMessages([
                'address' => 'Укажите улицу и номер дома.',
            ]);
        }
        $customerPhoneDigits = PhoneNumber::digits($data['customer_phone']);
        if (strlen($customerPhoneDigits) < 7 || strlen($customerPhoneDigits) > 15) {
            throw ValidationException::withMessages(['customer_phone' => 'Введите корректный номер телефона: от 7 до 15 цифр.']);
        }
        $hasLatitude = isset($data['delivery_latitude']);
        $hasLongitude = isset($data['delivery_longitude']);
        if ($hasLatitude !== $hasLongitude) {
            throw ValidationException::withMessages(['address' => 'Не удалось проверить координаты адреса. Выберите точку на карте ещё раз.']);
        }
        if ($data['fulfillment_type'] === 'pickup' && ($hasLatitude || $hasLongitude)) {
            throw ValidationException::withMessages(['fulfillment_type' => 'Координаты доставки нельзя передавать для самовывоза.']);
        }
        $idempotencyKey = $data['idempotency_key'] ?? null;
        $requestFingerprint = $idempotencyKey ? $this->orderRequestFingerprint($data) : null;
        if ($idempotencyKey) {
            $existingOrder = $tenant->orders()->where('request_key', $idempotencyKey)->first();
            if ($existingOrder) {
                return hash_equals((string) $existingOrder->request_fingerprint, (string) $requestFingerprint)
                    ? $this->createdOrderResponse($existingOrder)
                    : $this->idempotencyConflictResponse();
            }
        }
        $requested = collect($data['items'])->values();
        $requestedProductIds = $requested->pluck('product_id')->unique()->values();
        try {
            $order = DB::transaction(function () use ($tenant, $data, $requested, $requestedProductIds, $idempotencyKey, $requestFingerprint): Order {
                $lockedTenant = Tenant::query()->with('subscription')->whereKey($tenant->id)->sharedLock()->firstOrFail();
                if (!$lockedTenant->hasPlatformAccess()) {
                    abort(402, 'Доступ компании по тарифу не активен. Обратитесь к администратору платформы.');
                }
                if ($data['fulfillment_type'] === 'delivery' && !$lockedTenant->accepts_delivery) {
                    throw ValidationException::withMessages(['fulfillment_type' => 'Доставка для этой компании недоступна.']);
                }
                if ($data['fulfillment_type'] === 'delivery') {
                    $tenantZones = $lockedTenant->delivery_zones;
                    $deliveryFeatures = is_array($tenantZones) && is_array($tenantZones['features'] ?? null)
                        ? $tenantZones['features']
                        : [];
                    if (count($deliveryFeatures) > 0) {
                        if (!isset($data['delivery_latitude'], $data['delivery_longitude'])) {
                            throw ValidationException::withMessages(['address' => 'Выберите точку внутри зоны доставки на карте.']);
                        }
                        $deliveryZone = $this->deliveryZoneAtPoint((float) $data['delivery_longitude'], (float) $data['delivery_latitude'], $deliveryFeatures);
                        if (!$deliveryZone) {
                            throw ValidationException::withMessages(['address' => 'По этому адресу доставки нет. Выберите точку внутри отмеченной зоны.']);
                        }
                        $deliveryEstimate = $this->deliveryEstimateSnapshot($deliveryZone);
                    } else {
                        $deliveryEstimate = null;
                    }
                } else {
                    $deliveryEstimate = null;
                }
                if ($data['fulfillment_type'] === 'pickup' && !$lockedTenant->accepts_pickup) {
                    throw ValidationException::withMessages(['fulfillment_type' => 'Самовывоз для этой компании недоступен.']);
                }

                $products = $lockedTenant->products()
                    ->where('is_available', true)
                    ->whereIn('id', $requestedProductIds)
                    ->sharedLock()
                    ->get()
                    ->keyBy('id');
                if ($products->count() !== $requestedProductIds->count()) {
                    throw ValidationException::withMessages(['items' => 'Одно или несколько блюд недоступны. Обновите меню.']);
                }
                $preparedLines = [];
                $subtotalMinor = 0;
                foreach ($requested as $line) {
                    $product = $products->get((int) $line['product_id']);
                    $modifiers = $this->selectedProductModifiers($product, $line['modifiers'] ?? []);
                    $unitPriceMinor = $this->toMinorUnits((string) $product->price) + $modifiers['price_minor'];
                    if (array_key_exists('unit_price', $line)
                        && $this->toMinorUnits((string) $line['unit_price']) !== $unitPriceMinor) {
                        throw ValidationException::withMessages(['items' => 'Цена блюда изменилась. Обновите меню и проверьте сумму заказа.']);
                    }
                    if ($lockedTenant->pos_adapter === 'iiko') {
                        foreach ($modifiers['snapshot'] as $group) {
                            foreach ($group['options'] as $option) {
                                if (blank($option['iiko_product_id'] ?? null)) {
                                    abort(503, 'Для выбранной добавки не настроен товар iiko. Свяжитесь с рестораном.');
                                }
                            }
                        }
                    }
                    $quantity = (int) $line['quantity'];
                    $subtotalMinor += $unitPriceMinor * $quantity;
                    $preparedLines[] = [
                        'product' => $product,
                        'quantity' => $quantity,
                        'unit_price_minor' => $unitPriceMinor,
                        'modifiers_snapshot' => $modifiers['snapshot'],
                    ];
                }

                if ($subtotalMinor > 9_999_999_999) {
                    throw ValidationException::withMessages(['items' => 'Сумма заказа превышает допустимый максимум.']);
                }

                if ($data['fulfillment_type'] === 'delivery' && $lockedTenant->minimum_delivery_order_amount !== null) {
                    $minimumMinor = $this->toMinorUnits((string) $lockedTenant->minimum_delivery_order_amount);
                    if ($subtotalMinor < $minimumMinor) {
                        $minimum = number_format($minimumMinor / 100, 2, ',', ' ');
                        throw ValidationException::withMessages(['items' => "Минимальная сумма заказа для доставки — {$minimum} ₽."]);
                    }
                }

                if ($lockedTenant->pos_adapter === 'iiko') {
                    if (blank($lockedTenant->iiko_api_key) || blank($lockedTenant->iiko_organization_id) || blank(config('services.iiko.app_id')) || blank(config('services.iiko.client_secret'))) {
                        abort(503, 'Приём заказов временно недоступен. Свяжитесь с рестораном.');
                    }
                    if ($products->contains(fn ($product): bool => blank($product->iiko_product_id))) {
                        abort(503, 'Приём заказов временно недоступен. Свяжитесь с рестораном.');
                    }
                }

                $branchId = $data['branch_id'] ?? null;
                if ($branchId === null) {
                    $activeBranches = $lockedTenant->branches()->where('is_active', true);
                    if ($data['fulfillment_type'] === 'pickup') {
                        $activeBranches->whereNotNull('address')->where('address', '<>', '');
                    }
                    $activeBranchIds = $activeBranches->orderBy('id')->sharedLock()->pluck('id');
                    if ($activeBranchIds->count() === 1) {
                        $branchId = $activeBranchIds->first();
                    } elseif ($activeBranchIds->count() > 1) {
                        $message = $data['fulfillment_type'] === 'pickup'
                            ? 'Для самовывоза выберите филиал.'
                            : 'Для доставки выберите филиал.';
                        throw ValidationException::withMessages(['branch_id' => $message]);
                    } elseif ($data['fulfillment_type'] === 'pickup') {
                        throw ValidationException::withMessages(['branch_id' => 'Самовывоз временно недоступен. Свяжитесь с кафе.']);
                    }
                }
                $branch = $branchId === null ? null : $lockedTenant->branches()->whereKey($branchId)->where('is_active', true)->sharedLock()->first();
                if ($branchId !== null && !$branch) {
                    throw ValidationException::withMessages(['branch_id' => 'Выбранный филиал недоступен.']);
                }
                if ($data['fulfillment_type'] === 'pickup' && (!$branch || blank($branch->address))) {
                    throw ValidationException::withMessages(['branch_id' => 'Самовывоз доступен только из филиала с указанным адресом.']);
                }
                if ($lockedTenant->pos_adapter === 'iiko' && blank($branch?->iiko_terminal_group_id ?: $lockedTenant->iiko_terminal_group_id)) {
                    abort(503, 'Приём заказов временно недоступен. Свяжитесь с рестораном.');
                }

                $publicId = (string) Str::uuid();
                $order = Order::query()->create([
                    'tenant_id' => $lockedTenant->id,
                    'pos_adapter' => $lockedTenant->pos_adapter ?: 'fake',
                    'branch_id' => $branchId,
                    'branch_name_snapshot' => $branch?->name,
                    'branch_address_snapshot' => $branch?->address,
                    'public_id' => $publicId,
                    'iiko_submission_key' => $publicId,
                    'request_key' => $idempotencyKey,
                    'request_fingerprint' => $requestFingerprint,
                    'customer_phone' => $data['customer_phone'],
                    'fulfillment_type' => $data['fulfillment_type'],
                    'address' => $data['address'] ?? null,
                    'delivery_latitude' => $data['fulfillment_type'] === 'delivery' ? ($data['delivery_latitude'] ?? null) : null,
                    'delivery_longitude' => $data['fulfillment_type'] === 'delivery' ? ($data['delivery_longitude'] ?? null) : null,
                    'delivery_estimate' => $deliveryEstimate,
                    'status' => 'new',
                    'sync_status' => 'pending',
                    'subtotal' => 0,
                    'total' => 0,
                ]);

                foreach ($preparedLines as $line) {
                    /** @var \App\Models\Product $product */
                    $product = $line['product'];
                    $unitPrice = $line['unit_price_minor'];
                    $lineTotal = $unitPrice * $line['quantity'];
                    $order->items()->create([
                        'product_id' => $product->id,
                        'name_snapshot' => $product->name,
                        'unit_price' => number_format($unitPrice / 100, 2, '.', ''),
                        'quantity' => $line['quantity'],
                        'line_total' => number_format($lineTotal / 100, 2, '.', ''),
                        'iiko_product_id' => $product->iiko_product_id,
                        'iiko_size_id' => $product->iiko_size_id,
                        'modifiers_snapshot' => $line['modifiers_snapshot'] ?: null,
                    ]);
                }

                $formatted = number_format($subtotalMinor / 100, 2, '.', '');
                $order->update(['subtotal' => $formatted, 'total' => $formatted]);

                return $order;
            });
            $created = true;
        } catch (QueryException $exception) {
            if (!$idempotencyKey) {
                throw $exception;
            }
            $order = $tenant->orders()->where('request_key', $idempotencyKey)->first();
            if (!$order) {
                throw $exception;
            }
            $created = false;
        }
        if ($idempotencyKey && !hash_equals((string) $order->request_fingerprint, (string) $requestFingerprint)) {
            return $this->idempotencyConflictResponse();
        }
        if ($created) {
            SubmitOrderToPos::dispatch($order->id)->afterCommit();
        }
        $order->refresh();

        return $this->createdOrderResponse($order);
    }

    private function hasDeliveryHouseNumber(string $address): bool
    {
        $addressLine = preg_split('/,\s*(?:корп(?:ус)?\.?|под(?:ъезд)?\.?|домофон|этаж|эт\.?|квартира|кв\.?|частный\s+дом|примечание:)/iu', $address, 2)[0] ?? $address;

        return preg_match('/(?:^|\s)(?:д(?:ом)?\.?\s*)?\d+[а-яёa-z]?(?:[-\/]\d+[а-яёa-z]?)?(?:\s+(?:к|корп(?:ус)?\.?|стр(?:оение)?\.?|с|лит(?:ера)?\.?)\s*\d+[а-яёa-z]?)?(?:\s+(?:лит(?:ера)?\.?)\s*[а-яё])?$/iu', trim($addressLine)) === 1;
    }

    private function createdOrderResponse(Order $order): JsonResponse
    {
        return response()->json([
            'order' => [
                'id' => $order->public_id,
                'status' => $order->status,
                'fulfillment_type' => $order->fulfillment_type,
                'sync_status' => $order->sync_status,
                'pos_adapter' => $this->orderPosAdapter($order),
                'total' => $order->total,
            ],
            'message' => $this->createdOrderMessage($order),
        ], 202);
    }

    private function createdOrderMessage(Order $order): string
    {
        $isFakeAdapter = $this->orderPosAdapter($order) === 'fake';

        return match ($order->status) {
            'accepted' => $isFakeAdapter ? 'Заказ успешно сохранён в кабинете кафе. Тестовый режим: заказ не отправлялся в кассу.' : 'Ресторан принял заказ.',
            'cooking' => 'Ваш заказ готовится.',
            'ready' => 'Ваш заказ готов.',
            'delivering' => 'Заказ передан курьеру.',
            'completed' => 'Заказ доставлен.',
            'cancelled' => 'Заказ отменён.',
            default => match ($order->sync_status) {
                'accepted' => $isFakeAdapter ? 'Заказ успешно сохранён в кабинете кафе. Тестовый режим: заказ не отправлялся в кассу.' : 'Ресторан получил заказ.',
                'failed' => $isFakeAdapter ? 'Не удалось сохранить заказ в кабинете кафе. Свяжитесь с кафе.' : 'Заказ создан, но ресторан не подтвердил его получение. Свяжитесь с рестораном, чтобы уточнить статус.',
                'cancelled' => 'Заказ отменён до передачи ресторану.',
                'sending' => $isFakeAdapter ? 'Сохраняем заказ в кабинете кафе.' : 'Заказ принят и отправляется в ресторан.',
                default => $isFakeAdapter ? 'Заказ принят и сохраняется в кабинете кафе.' : 'Заказ принят и отправляется в ресторан.',
            },
        };
    }

    private function orderPosAdapter(Order $order): string
    {
        $order->loadMissing('tenant');

        return $order->resolvedPosAdapter($order->tenant?->pos_adapter);
    }

    private function idempotencyConflictResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'Данные заказа изменились. Повторите отправку.',
            'code' => 'idempotency_key_conflict',
        ], 409);
    }

    /** @param array<int, array<string, string>> $submitted
     *  @return array{price_minor: int, snapshot: array<int, array<string, mixed>>}
     */
    private function selectedProductModifiers(\App\Models\Product $product, array $submitted): array
    {
        $groups = is_array($product->modifier_groups) ? $product->modifier_groups : [];
        $selectedByGroup = [];
        $seen = [];
        $priceMinor = 0;

        foreach ($submitted as $selection) {
            $groupId = (string) ($selection['group_id'] ?? '');
            $optionId = (string) ($selection['option_id'] ?? '');
            $selectionKey = $groupId.':'.$optionId;
            if (isset($seen[$selectionKey])) {
                throw ValidationException::withMessages(['items' => 'Один и тот же вариант добавки выбран несколько раз.']);
            }
            $seen[$selectionKey] = true;
            $group = collect($groups)->firstWhere('id', $groupId);
            $option = collect($group['options'] ?? [])->firstWhere('id', $optionId);
            if (!$group || !$option) {
                throw ValidationException::withMessages(['items' => 'Состав одного из блюд изменился. Обновите меню и выберите добавки заново.']);
            }
            $selectedByGroup[$groupId][] = $option;
        }

        $snapshot = [];
        foreach ($groups as $group) {
            $selectedOptions = $selectedByGroup[$group['id']] ?? [];
            $count = count($selectedOptions);
            if ($count < (int) ($group['min_select'] ?? 0) || $count > (int) ($group['max_select'] ?? 0)) {
                $required = (int) ($group['min_select'] ?? 0);
                $maximum = (int) ($group['max_select'] ?? 0);
                $message = $required > 0
                    ? "Выберите от {$required} до {$maximum} вариантов в группе «{$group['name']}»."
                    : "Выберите не больше {$maximum} вариантов в группе «{$group['name']}».";
                throw ValidationException::withMessages(['items' => $message]);
            }
            if (!$selectedOptions) {
                continue;
            }

            $options = [];
            foreach ($selectedOptions as $option) {
                $optionPrice = $this->toMinorUnits((string) ($option['price'] ?? 0));
                $priceMinor += $optionPrice;
                $options[] = [
                    'option_id' => (string) $option['id'],
                    'name' => (string) $option['name'],
                    'price' => number_format($optionPrice / 100, 2, '.', ''),
                    'iiko_product_id' => filled($option['iiko_product_id'] ?? null) ? (string) $option['iiko_product_id'] : null,
                ];
            }
            $snapshot[] = [
                'group_id' => (string) $group['id'],
                'group_name' => (string) $group['name'],
                'options' => $options,
            ];
        }

        return ['price_minor' => $priceMinor, 'snapshot' => $snapshot];
    }

    private function orderRequestFingerprint(array $data): string
    {
        $items = collect($data['items'])
            ->map(function (array $item): array {
                $modifiers = collect($item['modifiers'] ?? [])
                    ->map(fn (array $modifier): array => ['group_id' => (string) $modifier['group_id'], 'option_id' => (string) $modifier['option_id']])
                    ->sortBy(fn (array $modifier): string => $modifier['group_id'].':'.$modifier['option_id'])
                    ->values()
                    ->all();

                return [
                    'product_id' => (int) $item['product_id'],
                    'quantity' => (int) $item['quantity'],
                    'unit_price' => isset($item['unit_price']) ? $this->toMinorUnits((string) $item['unit_price']) : null,
                    'modifiers' => $modifiers,
                ];
            })
            ->sortBy(fn (array $item): string => sprintf('%012d', $item['product_id']).':'.json_encode($item['modifiers'], JSON_THROW_ON_ERROR))
            ->values()
            ->all();

        return hash('sha256', json_encode([
            'customer_phone' => PhoneNumber::digits($data['customer_phone']),
            'fulfillment_type' => $data['fulfillment_type'],
            'address' => trim((string) ($data['address'] ?? '')),
            'delivery_latitude' => isset($data['delivery_latitude']) ? round((float) $data['delivery_latitude'], 7) : null,
            'delivery_longitude' => isset($data['delivery_longitude']) ? round((float) $data['delivery_longitude'], 7) : null,
            'branch_id' => isset($data['branch_id']) ? (int) $data['branch_id'] : null,
            'items' => $items,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @param array<int, array<string, mixed>> $features
     *  @return array<string, mixed>|null
     */
    private function deliveryZoneAtPoint(float $longitude, float $latitude, array $features): ?array
    {
        foreach ($features as $feature) {
            if (!is_array($feature)) {
                continue;
            }
            $geometry = $feature['geometry'] ?? null;
            if (!is_array($geometry) || ($geometry['type'] ?? null) !== 'Polygon') {
                continue;
            }
            $rings = $geometry['coordinates'] ?? null;
            if (DeliveryZoneGeometry::containsPoint($longitude, $latitude, $rings)) {
                return $feature;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $feature @return array<string, mixed> */
    private function deliveryEstimateSnapshot(array $feature): array
    {
        $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
        $readRange = static function (string $minimumKey, string $maximumKey, bool $integer = false) use ($properties): array {
            $minimum = $properties[$minimumKey] ?? null;
            $maximum = $properties[$maximumKey] ?? null;
            if (!is_numeric($minimum) || !is_numeric($maximum)) {
                return [null, null];
            }

            $minimum = (float) $minimum;
            $maximum = (float) $maximum;
            if (!is_finite($minimum) || !is_finite($maximum) || $minimum < 0 || $maximum < $minimum) {
                return [null, null];
            }

            return $integer
                ? [(int) $minimum, (int) $maximum]
                : [number_format($minimum, 2, '.', ''), number_format($maximum, 2, '.', '')];
        };
        [$priceMinimum, $priceMaximum] = $readRange('delivery_price_min', 'delivery_price_max');
        [$timeMinimum, $timeMaximum] = $readRange('delivery_time_min', 'delivery_time_max', true);
        $name = is_string($properties['name'] ?? null) ? trim($properties['name']) : '';
        $color = $properties['color'] ?? null;

        return [
            'name' => mb_substr($name !== '' ? $name : 'Зона доставки', 0, 80),
            'color' => is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtoupper($color) : null,
            'delivery_price_min' => $priceMinimum,
            'delivery_price_max' => $priceMaximum,
            'delivery_time_min' => $timeMinimum,
            'delivery_time_max' => $timeMaximum,
        ];
    }

    public function orderStatus(Request $request, string $tenantSlug, string $publicId): JsonResponse
    {
        $data = $request->validate([
            'customer_phone' => ['required', 'string', 'max:40'],
        ]);
        // Customers can keep tracking orders that were accepted before the
        // company's subscription expired.
        $tenant = Tenant::query()->where('slug', $tenantSlug)->where('is_active', true)->firstOrFail();
        $order = $tenant->orders()
            ->where('public_id', $publicId)
            ->firstOrFail();
        abort_if(blank($order->customer_phone), 404);
        $storedPhone = PhoneNumber::digits($order->customer_phone);
        $providedPhone = PhoneNumber::digits($data['customer_phone']);
        abort_if($providedPhone === '' || !hash_equals($storedPhone, $providedPhone), 404);

        return response()->json([
            'order' => [
                'id' => $order->public_id,
                'status' => $order->status,
                'fulfillment_type' => $order->fulfillment_type,
                'sync_status' => $order->sync_status,
                'pos_adapter' => $this->orderPosAdapter($order),
                'total' => $order->total,
                'created_at' => $order->created_at?->toISOString(),
            ],
        ]);
    }

    private function toMinorUnits(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function activeTenant(string $tenantSlug): Tenant
    {
        $tenant = Tenant::query()->with('subscription')->where('slug', $tenantSlug)->firstOrFail();
        abort_unless($tenant->hasPlatformAccess(), 404, 'Витрина компании недоступна.');

        return $tenant;
    }
}
