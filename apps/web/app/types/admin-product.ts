import type { ProductModifierGroup } from '~/types/product-modifier'

export type AdminProduct = {
  id: number
  name: string
  category: string
  price: number | string
  is_available: boolean
  image_url: string | null
  emoji: string | null
  description: string | null
  badge: string | null
  original_price: number | string | null
  iiko_product_id: string | null
  iiko_size_id: string | null
  weight_grams: number | null
  modifier_groups?: ProductModifierGroup[] | null
}

export type AdminProductListResponse = { products: AdminProduct[] }
export type AdminProductResponse = { product: AdminProduct }
