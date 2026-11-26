<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedPlatformAdmin();

        if (app()->isProduction()) {
            return;
        }

        $this->call(ReferenceDemoSeeder::class);

        $tenant = Tenant::query()->firstOrCreate(['slug' => 'demo'], ['name' => 'Демо кафе', 'is_active' => true]);
        $tenant->fill([
            'name' => 'Демо кафе',
            'mobile_app_id' => $tenant->mobile_app_id ?: 'com.eda.company'.$tenant->id,
            'mobile_app_name' => 'Тарелка',
            'storefront_name' => 'Тарелка',
            'tagline' => 'Демо-меню',
            'hero_title' => 'Любимые блюда рядом',
            'hero_description' => 'Выберите блюда из меню и оформите заказ онлайн.',
            'phone' => null,
            'address' => null,
            'primary_color' => '#ffffff',
            'accent_color' => '#ed7800',
            'accepts_delivery' => true,
            'accepts_pickup' => true,
            'delivery_min_minutes' => $tenant->delivery_min_minutes ?: 35,
            'delivery_max_minutes' => $tenant->delivery_max_minutes ?: 55,
            'free_delivery_minimum' => $tenant->free_delivery_minimum ?: 1500,
            'opening_hours' => $tenant->opening_hours ?: 'Ежедневно, 11:00–23:00',
            'about_title' => 'О демо-кафе',
            'about_text' => 'Демонстрационная витрина с вымышленным меню и контактами.',
        ])->save();
        $tenant->subscription()->firstOrCreate([], [
            'plan_name' => 'Пилот',
            'status' => 'active',
            'starts_on' => today()->toDateString(),
        ]);
        $branch = $tenant->branches()->orderBy('id')->first();
        if ($branch) {
            $branch->update(['name' => 'Тестовая точка', 'address' => 'Санкт-Петербург, демонстрационный адрес', 'is_active' => true]);
        } else {
            $tenant->branches()->create(['name' => 'Тестовая точка', 'address' => 'Санкт-Петербург, демонстрационный адрес', 'is_active' => true]);
        }
        $this->seedDemoOwner($tenant);
        $products = ReferenceDemoSeeder::products();
        $demoImageByName = [
            'Рамен с курицей' => '/demo-food/ramen-chicken.webp',
            'Рамен с грибами' => '/demo-food/ramen-mushroom.webp',
            'Поке с лососем' => '/demo-food/poke-salmon.webp',
            'Поке с тофу' => '/demo-food/poke-tofu.webp',
            'Ролл на выбор' => '/demo-food/roll-cucumber.webp',
            'Ролл с лососем' => '/demo-food/roll-salmon.webp',
            'Гёдза с курицей' => '/demo-food/gyoza-chicken.webp',
            'Овощная темпура' => '/demo-food/vegetable-tempura.webp',
            'Чизкейк ванильный' => '/demo-food/vanilla-cheesecake.webp',
            'Моти с манго' => '/demo-food/mango-mochi.webp',
            'Матча-латте' => '/demo-food/matcha-latte.webp',
            'Лимонад цитрусовый' => '/demo-food/citrus-lemonade.webp',
        ];
        foreach ($products as &$product) {
            $product['image_url'] = $demoImageByName[$product['name']] ?? null;
        }
        unset($product);
        $productNames = array_column($products, 'name');
        $tenant->products()->whereNotIn('name', $productNames)->get()->each(static function ($product): void {
            $product->update([
                'name' => 'Архивная позиция '.$product->id,
                'description' => null,
                'badge' => null,
                'image_url' => null,
                'is_available' => false,
            ]);
        });

        foreach ($products as $product) {
            $tenant->products()->updateOrCreate(
                ['name' => $product['name'], 'category' => $product['category']],
                $product + ['is_available' => true],
            );
        }
    }

    private function seedDemoOwner(Tenant $tenant): void
    {
        $email = mb_strtolower(trim((string) config('services.demo.owner_email')));
        $password = config('services.demo.owner_password');
        if ($email === '' && blank($password)) return;
        if ($email === '' || !is_string($password) || strlen($password) < 12 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Set both DEMO_OWNER_EMAIL and DEMO_OWNER_PASSWORD; use a valid email and a password of at least 12 characters.');
        }

        $owner = User::query()->where('email', $email)->first();
        if ($owner && ($owner->is_platform_admin || !$tenant->users()->whereKey($owner->id)->exists())) {
            throw new RuntimeException('DEMO_OWNER_EMAIL is already assigned to another account. Use the existing demo owner email or a new email.');
        }
        if (!$owner) {
            $owner = User::query()->create([
                'name' => 'Владелец демо-кафе',
                'email' => $email,
                'password' => $password,
                'email_verification_required' => false,
            ]);
        }

        $owner->forceFill([
            'name' => 'Владелец демо-кафе',
            'password' => $password,
            'email_verification_required' => false,
            'email_verified_at' => $owner->email_verified_at ?? now(),
        ])->save();
        $tenant->users()->syncWithoutDetaching([$owner->id => ['role' => 'owner']]);
    }

    private function seedPlatformAdmin(): void
    {
        $email = mb_strtolower(trim((string) config('services.platform_admin_email')));
        $password = config('services.platform_admin_password');
        if ($email === '' && blank($password)) return;
        if ($email === '' || !is_string($password) || strlen($password) < 12 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Set both PLATFORM_ADMIN_EMAIL and PLATFORM_ADMIN_PASSWORD; use a valid email and a password of at least 12 characters.');
        }

        $admin = User::query()->where('email', $email)->first();
        if ($admin && !$admin->is_platform_admin) {
            throw new RuntimeException('PLATFORM_ADMIN_EMAIL is already assigned to a non-platform account. Choose a dedicated platform admin email.');
        }

        $admin ??= new User(['email' => $email]);
        $admin->forceFill([
            'name' => 'Platform Admin',
            'password' => $password,
            'is_platform_admin' => true,
            'email_verification_required' => false,
            'email_verified_at' => $admin->email_verified_at ?? now(),
        ])->save();
    }
}
