<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PlatformTrialConfiguration;
use App\Support\TenantSlug;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformTenantController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:160'],
            'access' => ['sometimes', 'in:all,active,inactive'],
        ]);
        $today = today()->toDateString();
        $query = Tenant::query()->with('subscription')->withCount(['users', 'domains', 'orders', 'products', 'branches']);
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->where('name', 'like', '%'.$search.'%')
                    ->orWhere('slug', 'like', '%'.$search.'%');
            });
        }
        if (($filters['access'] ?? 'all') === 'active') {
            $query->where('is_active', true)->whereHas('subscription', function ($builder) use ($today): void {
                $builder->whereIn('status', ['trialing', 'active'])
                    ->where(function ($dates) use ($today): void {
                        $dates->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today);
                    })
                    ->where(function ($dates) use ($today): void {
                        $dates->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today);
                    });
            });
        } elseif (($filters['access'] ?? 'all') === 'inactive') {
            $query->where(function ($builder) use ($today): void {
                $builder->where('is_active', false)
                    ->orWhereDoesntHave('subscription')
                    ->orWhereHas('subscription', function ($subscription) use ($today): void {
                        $subscription->whereNotIn('status', ['trialing', 'active'])
                            ->orWhere(function ($dates) use ($today): void {
                                $dates->whereNotNull('starts_on')->whereDate('starts_on', '>', $today);
                            })
                            ->orWhere(function ($dates) use ($today): void {
                                $dates->whereNotNull('ends_on')->whereDate('ends_on', '<', $today);
                            });
                    });
            });
        }

        $companies = $query->orderBy('name')->paginate(
            $filters['per_page'] ?? 50,
            ['id', 'name', 'slug', 'is_active', 'created_at'],
            'page',
            $filters['page'] ?? 1,
        );

        return response()->json([
            'companies' => $companies->items(),
            'pagination' => [
                'current_page' => $companies->currentPage(),
                'last_page' => $companies->lastPage(),
                'per_page' => $companies->perPage(),
                'total' => $companies->total(),
                'as_of_date' => $today,
            ],
        ]);
    }

    public function store(Request $request, PlatformTrialConfiguration $trialConfiguration): JsonResponse
    {
        $slug = $request->input('slug');
        if (is_string($slug)) {
            $request->merge(['slug' => TenantSlug::normalize($slug)]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['required', 'string', 'min:2', 'max:63', Rule::regex(TenantSlug::PATTERN), 'unique:tenants,slug', Rule::notIn(TenantSlug::RESERVED)],
            'admin.name' => ['nullable', 'string', 'max:160'],
            'admin.email' => ['required', 'email', 'max:255'],
            'admin.password' => ['nullable', 'string', 'min:12', 'max:255'],
        ], ['slug.not_in' => 'Этот адрес зарезервирован платформой. Выберите другой.']);

        $trialSubscription = $trialConfiguration->subscriptionAttributes();
        [$tenant, $ownerAccountCreated, $ownerEmailVerificationRequired] = DB::transaction(function () use ($data, $trialSubscription): array {
            $user = User::query()->firstOrNew(['email' => mb_strtolower($data['admin']['email'])]);
            $ownerAccountCreated = !$user->exists;
            if ($ownerAccountCreated) {
                $errors = [];
                if (blank($data['admin']['name'] ?? null)) {
                    $errors['admin.name'] = 'Укажите имя для нового аккаунта владельца.';
                }
                if (blank($data['admin']['password'] ?? null)) {
                    $errors['admin.password'] = 'Укажите пароль для нового аккаунта владельца.';
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
            }

            $tenant = Tenant::query()->create([
                'name' => $data['name'],
                'slug' => $data['slug'],
                'is_active' => true,
                'storefront_name' => $data['name'],
                'tagline' => 'Свежая еда с доставкой',
                'hero_title' => 'Закажите любимые блюда',
                'hero_description' => 'Выберите блюда из меню и оформите заказ онлайн.',
                'delivery_min_minutes' => 35,
                'delivery_max_minutes' => 55,
                'free_delivery_minimum' => 1500,
                'opening_hours' => 'Ежедневно, 11:00–23:00',
                'about_title' => 'Еда, которая собирает вместе',
                'about_text' => 'Расскажите гостям о вашей кухне, команде и том, что делает вашу доставку особенной.',
            ]);

            $tenant->update([
                'mobile_app_id' => 'com.eda.company'.$tenant->id,
                'mobile_app_name' => mb_substr($data['name'], 0, 80),
            ]);
            $tenant->subscription()->create($trialSubscription);

            if ($ownerAccountCreated) {
                $user->fill([
                    'name' => $data['admin']['name'],
                    'password' => $data['admin']['password'],
                ])->save();
            }

            $tenant->users()->syncWithoutDetaching([$user->id => ['role' => 'owner']]);
            $ownerEmailVerificationRequired = $user->email_verification_required && !$user->hasVerifiedEmail();

            return [$tenant, $ownerAccountCreated, $ownerEmailVerificationRequired];
        });

        return response()->json([
            'company' => $tenant->loadCount('users'),
            'owner_account_created' => $ownerAccountCreated,
            'owner_email_verification_required' => $ownerEmailVerificationRequired,
            'trial_ends_on' => $trialSubscription['ends_on'],
        ], 201);
    }

    public function update(Request $request, string $tenantId): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'subscription' => ['sometimes', 'array'],
            'subscription.plan_name' => ['sometimes', 'required', 'string', 'max:80'],
            'subscription.status' => ['sometimes', 'required', 'in:trialing,active,suspended,cancelled'],
            'subscription.starts_on' => ['sometimes', 'nullable', 'date'],
            'subscription.ends_on' => ['sometimes', 'nullable', 'date'],
            'subscription.max_products' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'subscription.max_branches' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'subscription.max_domains' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
        ]);
        $tenant = DB::transaction(function () use ($tenantId, $data): Tenant {
            $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $tenant->update(Arr::except($data, ['subscription']));

            if (array_key_exists('subscription', $data)) {
                $subscription = $tenant->subscription()->lockForUpdate()->first();
                $changes = $data['subscription'];
                if (!$subscription) {
                    $missingFields = [];
                    foreach (['plan_name', 'status'] as $requiredField) {
                        if (!array_key_exists($requiredField, $changes)) {
                            $missingFields['subscription.'.$requiredField] = 'Укажите название и статус тарифа при создании записи тарифа.';
                        }
                    }
                    if ($missingFields !== []) {
                        throw ValidationException::withMessages($missingFields);
                    }
                }
                $dates = [
                    'starts_on' => array_key_exists('starts_on', $changes)
                        ? $changes['starts_on']
                        : $subscription?->starts_on?->toDateString(),
                    'ends_on' => array_key_exists('ends_on', $changes)
                        ? $changes['ends_on']
                        : $subscription?->ends_on?->toDateString(),
                ];
                Validator::make(['subscription' => $dates], [
                    'subscription.starts_on' => ['nullable', 'required_with:subscription.ends_on', 'date'],
                    'subscription.ends_on' => ['nullable', 'date', 'after_or_equal:subscription.starts_on'],
                ])->validate();

                $tenant->subscription()->updateOrCreate([], $changes);
            }

            return $tenant->refresh();
        });

        return response()->json(['company' => $tenant->load('subscription')->loadCount(['users', 'domains', 'orders'])]);
    }
}
