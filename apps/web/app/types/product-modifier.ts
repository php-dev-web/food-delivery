export type ProductModifierOption = {
  id: string
  name: string
  price: number
  iiko_product_id?: string | null
}

export type ProductModifierGroup = {
  id: string
  name: string
  min_select: number
  max_select: number
  options: ProductModifierOption[]
}

export type ProductModifierSelection = {
  group_id: string
  option_id: string
}

export type ProductModifierSnapshotGroup = {
  group_id: string
  group_name: string
  options: Array<{
    option_id: string
    name: string
    price: number | string
    iiko_product_id?: string | null
  }>
}
