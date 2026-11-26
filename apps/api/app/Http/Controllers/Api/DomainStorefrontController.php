<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DomainStorefrontController extends Controller
{
    public function menu(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');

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
                'id', 'name', 'description', 'badge', 'price', 'original_price', 'category', 'emoji', 'weight_grams', 'image_url',
            ]),
        ]);
    }

    public function branches(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');

        return response()->json(['branches' => $tenant->branches()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'address'])]);
    }

    public function createOrder(Request $request, StorefrontController $storefront): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');

        return $storefront->createOrder($request, $tenant->slug);
    }

    public function orderStatus(Request $request, string $publicId, StorefrontController $storefront): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');

        return $storefront->orderStatus($request, $tenant->slug, $publicId);
    }
}
