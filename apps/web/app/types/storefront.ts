import type { ProductModifierGroup, ProductModifierSelection } from '~/types/product-modifier'

export type StorefrontProduct = {
  id: number
  name: string
  description: string | null
  badge?: string | null
  price: number | string
  original_price?: number | string | null
  category: string
  emoji: string | null
  weight_grams?: number | null
  image_url?: string | null
  modifier_groups?: ProductModifierGroup[] | null
}

export type StorefrontCartLine = {
  id: string
  product_id: number
  quantity: number
  modifiers: ProductModifierSelection[]
}
