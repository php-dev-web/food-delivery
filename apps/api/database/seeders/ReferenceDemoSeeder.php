<?php

namespace Database\Seeders;

use App\Models\Tenant;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Optional local fixture for reviewing the storefront layout with synthetic data.
 */
class ReferenceDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The visual demo seeder is disabled in production.');
        }

        $tenant = Tenant::query()->updateOrCreate(
            ['slug' => 'reference-demo'],
            [
                'name' => 'Демо кафе',
                'is_active' => true,
                'storefront_name' => 'Тарелка',
                'tagline' => 'Демо-меню',
                'hero_title' => 'Любимые блюда рядом',
                'hero_description' => 'Выберите блюда из меню и оформите заказ онлайн.',
                'phone' => null,
                'address' => null,
                'accepts_delivery' => true,
                'accepts_pickup' => true,
                'primary_color' => '#ffffff',
                'accent_color' => '#ed7800',
                'opening_hours' => 'Ежедневно, 10:00–22:00',
                'about_title' => 'О демо-кафе',
                'about_text' => 'Демонстрационная витрина с вымышленным меню и контактами.',
            ],
        );

        $tenant->subscription()->updateOrCreate([], [
            'plan_name' => 'Демо',
            'status' => 'active',
            'starts_on' => today()->toDateString(),
        ]);
        $tenant->branches()->updateOrCreate(
            ['name' => 'Тестовая точка'],
            ['address' => 'Санкт-Петербург, демонстрационный адрес', 'is_active' => true],
        );

        $products = self::products();
        $productNames = array_column($products, 'name');

        // Clear old fixture-only product copy and image URLs without deleting
        // rows that historical demo orders may still reference.
        $tenant->products()
            ->whereNotIn('name', $productNames)
            ->get()
            ->each(static function ($product): void {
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

    /** @return list<array{name: string, description: string, badge: ?string, category: string, price: float, original_price: ?float, emoji: string, weight_grams: int, image_url: ?string, sort_order: int}> */
    public static function products(): array
    {
        return [
            ['name' => 'Рамен с курицей', 'description' => 'Курица, лапша, яйцо и насыщенный бульон.', 'badge' => 'Хит', 'category' => 'Рамен', 'price' => 590, 'original_price' => null, 'emoji' => '🍜', 'weight_grams' => 420, 'image_url' => null, 'sort_order' => 0, 'modifier_groups' => [
                ['id' => 'toppings', 'name' => 'Топпинги', 'min_select' => 0, 'max_select' => 3, 'options' => [
                    ['id' => 'extra-egg', 'name' => 'Дополнительное яйцо', 'price' => 70, 'iiko_product_id' => null],
                    ['id' => 'nori', 'name' => 'Нори', 'price' => 45, 'iiko_product_id' => null],
                    ['id' => 'corn', 'name' => 'Кукуруза', 'price' => 50, 'iiko_product_id' => null],
                    ['id' => 'extra-chicken', 'name' => 'Дополнительная курица', 'price' => 130, 'iiko_product_id' => null],
                ]],
            ]],
            ['name' => 'Рамен с грибами', 'description' => 'Пшеничная лапша, шампиньоны и зелёный лук.', 'badge' => null, 'category' => 'Рамен', 'price' => 540, 'original_price' => null, 'emoji' => '🍜', 'weight_grams' => 400, 'image_url' => null, 'sort_order' => 1, 'modifier_groups' => [
                ['id' => 'toppings', 'name' => 'Топпинги', 'min_select' => 0, 'max_select' => 3, 'options' => [
                    ['id' => 'extra-egg', 'name' => 'Дополнительное яйцо', 'price' => 70, 'iiko_product_id' => null],
                    ['id' => 'nori', 'name' => 'Нори', 'price' => 45, 'iiko_product_id' => null],
                    ['id' => 'corn', 'name' => 'Кукуруза', 'price' => 50, 'iiko_product_id' => null],
                    ['id' => 'extra-mushrooms', 'name' => 'Дополнительные грибы', 'price' => 90, 'iiko_product_id' => null],
                ]],
            ]],
            ['name' => 'Поке с лососем', 'description' => 'Рис, лосось, авокадо, огурец и кунжут.', 'badge' => 'Новинка', 'category' => 'Поке', 'price' => 720, 'original_price' => null, 'emoji' => '🍣', 'weight_grams' => 340, 'image_url' => null, 'sort_order' => 2, 'modifier_groups' => [
                ['id' => 'additions', 'name' => 'Дополнительные ингредиенты', 'min_select' => 0, 'max_select' => 2, 'options' => [
                    ['id' => 'avocado', 'name' => 'Авокадо', 'price' => 100, 'iiko_product_id' => null],
                    ['id' => 'edamame', 'name' => 'Эдамаме', 'price' => 80, 'iiko_product_id' => null],
                    ['id' => 'mango', 'name' => 'Манго', 'price' => 70, 'iiko_product_id' => null],
                ]],
            ]],
            ['name' => 'Поке с тофу', 'description' => 'Рис, тофу, авокадо, огурец и соус.', 'badge' => 'Вегетарианское', 'category' => 'Поке', 'price' => 590, 'original_price' => null, 'emoji' => '🥗', 'weight_grams' => 330, 'image_url' => null, 'sort_order' => 3, 'modifier_groups' => [
                ['id' => 'additions', 'name' => 'Дополнительные ингредиенты', 'min_select' => 0, 'max_select' => 2, 'options' => [
                    ['id' => 'avocado', 'name' => 'Авокадо', 'price' => 100, 'iiko_product_id' => null],
                    ['id' => 'edamame', 'name' => 'Эдамаме', 'price' => 80, 'iiko_product_id' => null],
                    ['id' => 'mango', 'name' => 'Манго', 'price' => 70, 'iiko_product_id' => null],
                ]],
            ]],
            ['name' => 'Ролл на выбор', 'description' => 'Рис и нори. Выберите начинку для ролла.', 'badge' => null, 'category' => 'Роллы', 'price' => 290, 'original_price' => null, 'emoji' => '🍙', 'weight_grams' => 180, 'image_url' => null, 'sort_order' => 4, 'modifier_groups' => [
                ['id' => 'filling', 'name' => 'Начинка', 'min_select' => 1, 'max_select' => 1, 'options' => [
                    ['id' => 'cucumber', 'name' => 'Огурец', 'price' => 0, 'iiko_product_id' => null],
                    ['id' => 'salmon', 'name' => 'Лосось', 'price' => 150, 'iiko_product_id' => null],
                    ['id' => 'avocado', 'name' => 'Авокадо', 'price' => 80, 'iiko_product_id' => null],
                ]],
            ]],
            ['name' => 'Ролл с лососем', 'description' => 'Лосось, рис, нори и сливочный сыр.', 'badge' => 'Хит', 'category' => 'Роллы', 'price' => 490, 'original_price' => null, 'emoji' => '🍣', 'weight_grams' => 210, 'image_url' => null, 'sort_order' => 5],
            ['name' => 'Гёдза с курицей', 'description' => 'Пельмени с курицей, обжаренные до золотистой корочки.', 'badge' => null, 'category' => 'Закуски', 'price' => 420, 'original_price' => null, 'emoji' => '🥟', 'weight_grams' => 220, 'image_url' => null, 'sort_order' => 6, 'modifier_groups' => [
                ['id' => 'sauce', 'name' => 'Соус', 'min_select' => 1, 'max_select' => 1, 'options' => [
                    ['id' => 'soy-sauce', 'name' => 'Соевый', 'price' => 0, 'iiko_product_id' => null],
                    ['id' => 'spicy-sauce', 'name' => 'Острый', 'price' => 30, 'iiko_product_id' => null],
                    ['id' => 'sesame-sauce', 'name' => 'Кунжутный', 'price' => 35, 'iiko_product_id' => null],
                ]],
            ]],
            ['name' => 'Овощная темпура', 'description' => 'Хрустящие сезонные овощи в лёгком кляре.', 'badge' => null, 'category' => 'Закуски', 'price' => 360, 'original_price' => null, 'emoji' => '🥦', 'weight_grams' => 190, 'image_url' => null, 'sort_order' => 7],
            ['name' => 'Чизкейк ванильный', 'description' => 'Нежный сливочный десерт с ванилью.', 'badge' => null, 'category' => 'Десерты', 'price' => 320, 'original_price' => null, 'emoji' => '🍰', 'weight_grams' => 140, 'image_url' => null, 'sort_order' => 8],
            ['name' => 'Моти с манго', 'description' => 'Рисовое тесто и начинка из спелого манго.', 'badge' => 'Новинка', 'category' => 'Десерты', 'price' => 250, 'original_price' => null, 'emoji' => '🥭', 'weight_grams' => 90, 'image_url' => null, 'sort_order' => 9],
            ['name' => 'Матча-латте', 'description' => 'Японский чай матча и нежное молоко.', 'badge' => null, 'category' => 'Напитки', 'price' => 290, 'original_price' => null, 'emoji' => '🍵', 'weight_grams' => 300, 'image_url' => null, 'sort_order' => 10],
            ['name' => 'Лимонад цитрусовый', 'description' => 'Освежающий напиток с лимоном и апельсином.', 'badge' => null, 'category' => 'Напитки', 'price' => 260, 'original_price' => null, 'emoji' => '🍋', 'weight_grams' => 330, 'image_url' => null, 'sort_order' => 11],
        ];
    }
}
