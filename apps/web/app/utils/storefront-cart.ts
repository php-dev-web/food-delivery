import type { ProductModifierSelection } from '~/types/product-modifier'
import type { StorefrontCartLine, StorefrontProduct } from '~/types/storefront'

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

export function storefrontCartLineId(productId: number, selections: ProductModifierSelection[]): string {
  const normalized = [...selections]
    .sort((left, right) => left.group_id.localeCompare(right.group_id) || left.option_id.localeCompare(right.option_id))
    .map(selection => `${selection.group_id}:${selection.option_id}`)
    .join('|')
  return `${productId}${normalized ? `:${normalized}` : ''}`
}

function normalizeSelections(value: unknown, product: StorefrontProduct): ProductModifierSelection[] | null {
  if (!Array.isArray(value)) return null
  const groups = product.modifier_groups || []
  const selections: ProductModifierSelection[] = []
  const seen = new Set<string>()

  for (const rawSelection of value) {
    if (!isRecord(rawSelection) || typeof rawSelection.group_id !== 'string' || typeof rawSelection.option_id !== 'string') return null
    const key = `${rawSelection.group_id}:${rawSelection.option_id}`
    if (seen.has(key)) return null
    seen.add(key)
    const group = groups.find(item => item.id === rawSelection.group_id)
    if (!group || !group.options.some(option => option.id === rawSelection.option_id)) return null
    selections.push({ group_id: rawSelection.group_id, option_id: rawSelection.option_id })
  }

  for (const group of groups) {
    const count = selections.filter(selection => selection.group_id === group.id).length
    if (count < group.min_select || count > group.max_select) return null
  }
  return selections
}

export function normalizeStorefrontCart(value: unknown, products: StorefrontProduct[]): StorefrontCartLine[] {
  const productsById = new Map(products.map(product => [product.id, product]))
  const candidates: unknown[] = Array.isArray(value)
    ? value
    : isRecord(value)
      ? Object.entries(value).map(([productId, quantity]) => ({ product_id: Number(productId), quantity, modifiers: [] }))
      : []
  const normalized = new Map<string, StorefrontCartLine>()

  for (const candidate of candidates) {
    if (!isRecord(candidate)) continue
    const productId = Number(candidate.product_id)
    const quantity = Number(candidate.quantity)
    if (!Number.isSafeInteger(productId) || productId < 1 || !Number.isSafeInteger(quantity) || quantity < 1) continue
    const product = productsById.get(productId)
    if (!product) continue
    const modifiers = normalizeSelections(candidate.modifiers ?? [], product)
    if (!modifiers) continue
    const id = storefrontCartLineId(productId, modifiers)
    const previous = normalized.get(id)
    normalized.set(id, {
      id,
      product_id: productId,
      quantity: Math.min(50, (previous?.quantity || 0) + quantity),
      modifiers,
    })
  }

  return [...normalized.values()].slice(0, 50)
}

export function storefrontUnitPrice(product: StorefrontProduct, selections: ProductModifierSelection[]): number {
  const baseMinor = Math.round(Number(product.price) * 100)
  const modifierMinor = selections.reduce((sum, selection) => {
    const option = product.modifier_groups?.find(group => group.id === selection.group_id)?.options.find(item => item.id === selection.option_id)
    return sum + Math.round(Number(option?.price || 0) * 100)
  }, 0)
  return (baseMinor + modifierMinor) / 100
}
