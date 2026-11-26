<script setup lang="ts">
import type { ProductModifierSelection } from '~/types/product-modifier'
import type { StorefrontCartLine, StorefrontProduct } from '~/types/storefront'
import { normalizeStorefrontCart, storefrontCartLineId, storefrontUnitPrice } from '~/utils/storefront-cart'

type Tenant = {
  name?: string
  slug?: string
  storefront_name?: string | null
  phone?: string | null
  address?: string | null
  primary_color?: string | null
  accent_color?: string | null
  hero_description?: string | null
}
type MenuResponse = { tenant: Tenant; products: StorefrontProduct[] }

definePageMeta({ key: route => String(route.params.productId) })

const config = useRuntimeConfig()
const route = useRoute()
const requestUrl = useRequestURL()
const router = useRouter()
const platformHost = String(config.public.platformHost || '').trim().toLowerCase()
const hostname = requestUrl.hostname.toLowerCase()
const configuredApiBase = String(config.public.apiBase)
const apiBase = import.meta.server && import.meta.env.PROD && configuredApiBase.startsWith('/')
  ? new URL(configuredApiBase, requestUrl.origin).toString().replace(/\/$/, '')
  : configuredApiBase
const hostTenantSlug = platformHost && hostname.endsWith(`.${platformHost}`)
  ? hostname.slice(0, -(platformHost.length + 1)).split('.').at(-1) || ''
  : ''
const tenantSlug = hostTenantSlug || String(config.public.tenantSlug || '').trim()
const storefrontBase = `${apiBase.replace(/\/$/, '')}/storefront${tenantSlug ? `/${encodeURIComponent(tenantSlug)}` : ''}`
const storefrontKey = `${requestUrl.host}:${tenantSlug || 'host'}`
const { data: menuResponse, error: menuError, status: menuStatus, refresh } = await useFetch<MenuResponse>(`${storefrontBase}/menu`, {
  key: `storefront-menu-${storefrontKey}`,
  default: () => ({ tenant: {}, products: [] }),
})

const tenant = computed(() => menuResponse.value?.tenant ?? {})
const products = computed(() => menuResponse.value?.products ?? [])
const productId = computed(() => Number(route.params.productId))
const product = computed(() => Number.isSafeInteger(productId.value) && productId.value > 0
  ? products.value.find(item => item.id === productId.value) || null
  : null)
const productBadgeLabels = new Set(['Острое', 'Понравится детям', 'Хит', 'Классика'])
const productBadge = computed(() => {
  const explicitBadge = product.value?.badge?.trim()
  if (explicitBadge) return explicitBadge
  const legacyBadge = product.value?.description?.trim() || ''
  return productBadgeLabels.has(legacyBadge) ? legacyBadge : ''
})
const productDescription = computed(() => {
  const description = product.value?.description?.trim() || ''
  return description && description !== productBadge.value ? description : ''
})
const selectedOptions = reactive<Record<string, string[]>>({})
watch(product, item => {
  for (const groupId of Object.keys(selectedOptions)) delete selectedOptions[groupId]
  for (const group of item?.modifier_groups || []) selectedOptions[group.id] = []
}, { immediate: true })
const selectedModifiers = computed<ProductModifierSelection[]>(() => Object.entries(selectedOptions).flatMap(([groupId, optionIds]) => optionIds.map(optionId => ({ group_id: groupId, option_id: optionId }))))
const modifierSelectionError = computed(() => {
  for (const group of product.value?.modifier_groups || []) {
    const selectedCount = selectedOptions[group.id]?.length || 0
    if (selectedCount < group.min_select) return `Выберите минимум ${group.min_select} ${group.name.toLocaleLowerCase('ru-RU')}.`
    if (selectedCount > group.max_select) return `Выберите не больше ${group.max_select} вариантов в группе «${group.name}».`
  }
  return ''
})
const configuredUnitPrice = computed(() => product.value ? storefrontUnitPrice(product.value, selectedModifiers.value) : 0)
const recommendations = computed(() => {
  if (!product.value) return []
  return products.value
    .filter(item => item.id !== product.value?.id)
    .sort((left, right) => Number(right.category === product.value?.category) - Number(left.category === product.value?.category))
    .slice(0, 4)
})
const pageTitle = computed(() => product.value ? `${product.value.name} — ${tenant.value.storefront_name || tenant.value.name || 'Меню'}` : 'Блюдо не найдено')
const pageDescription = computed(() => productDescription.value || `${product.value?.name || 'Блюдо'}${product.value?.weight_grams ? `, ${product.value.weight_grams} г` : ''} — меню ${tenant.value.storefront_name || tenant.value.name || 'кафе'}.`)
const canonicalUrl = computed(() => new URL(route.path, requestUrl.origin).toString())
useHead(() => ({
  title: pageTitle.value,
  link: [{ rel: 'canonical', href: canonicalUrl.value }],
  meta: [
    { name: 'description', content: pageDescription.value },
    { property: 'og:type', content: 'product' },
    { property: 'og:title', content: pageTitle.value },
    { property: 'og:description', content: pageDescription.value },
    { property: 'og:url', content: canonicalUrl.value },
    { property: 'og:image', content: product.value?.image_url || '' },
  ],
}))

const moneyFormat = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 })
const money = (amount: number | string) => `${moneyFormat.format(Number(amount) || 0)} ₽`
const accentTextColor = computed(() => {
  const match = /^#([\da-f]{6})$/i.exec(tenant.value.accent_color || '')
  if (!match) return '#fff'
  const channels = [0, 2, 4].map(index => Number.parseInt(match[1]!.slice(index, index + 2), 16) / 255) as [number, number, number]
  const linear = (channel: number) => channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4
  const luminance = 0.2126 * linear(channels[0]!) + 0.7152 * linear(channels[1]!) + 0.0722 * linear(channels[2]!)
  return luminance > 0.179 ? '#000' : '#fff'
})
const themeStyle = computed(() => ({
  '--cafe-primary': tenant.value.primary_color || '#fff0df',
  '--orange': tenant.value.accent_color || '#f08300',
  '--cafe-accent-foreground': accentTextColor.value,
}))
const imageFailed = ref(false)
const failedRecommendationImages = ref<Record<number, boolean>>({})
const cart = ref<StorefrontCartLine[]>([])
const cartReady = ref(false)
const cartStorageAvailable = ref(true)
const cartStorageKey = computed(() => `eda.storefront.cart.v1:${tenant.value.slug || tenantSlug || hostname}`)
const selectedLineId = computed(() => product.value ? storefrontCartLineId(product.value.id, selectedModifiers.value) : '')
const selectedLine = computed(() => cart.value.find(line => line.id === selectedLineId.value))
const quantity = computed(() => selectedLine.value?.quantity || 0)
const cartCount = computed(() => cart.value.reduce((sum, line) => sum + line.quantity, 0))
const cartTotal = computed(() => cart.value.reduce((sum, line) => {
  const item = products.value.find(candidate => candidate.id === line.product_id)
  return sum + (item ? storefrontUnitPrice(item, line.modifiers) * line.quantity : 0)
}, 0))
const cartLink = computed(() => ({ path: '/', query: { open_cart: '1' } }))
const cartMessage = ref('')
const maxOrderLines = 50
const maxProductQuantity = 50

function setModifierSelection(groupId: string, optionId: string, checked: boolean) {
  const group = product.value?.modifier_groups?.find(item => item.id === groupId)
  if (!group) return
  const selected = selectedOptions[groupId] || []
  if (group.max_select === 1) {
    selectedOptions[groupId] = checked ? [optionId] : []
    return
  }
  if (checked) {
    if (selected.length >= group.max_select) {
      cartMessage.value = `В группе «${group.name}» можно выбрать не больше ${group.max_select} вариантов.`
      return
    }
    selectedOptions[groupId] = [...selected, optionId]
  } else {
    selectedOptions[groupId] = selected.filter(id => id !== optionId)
  }
  cartMessage.value = ''
}

function quantityForDefaultProduct(productId: number): number {
  const id = storefrontCartLineId(productId, [])
  return cart.value.find(line => line.id === id)?.quantity || 0
}

function changeDefaultProductQuantity(productId: number, delta: number) {
  const item = products.value.find(candidate => candidate.id === productId)
  if (!item) return
  if (delta > 0 && item.modifier_groups?.length) {
    void navigateTo(`/product/${item.id}`)
    return
  }
  const lineId = storefrontCartLineId(productId, [])
  const existing = cart.value.find(line => line.id === lineId)
  const next = (existing?.quantity || 0) + delta
  if (delta > 0 && next > maxProductQuantity) return
  if (delta > 0 && !existing && cart.value.length >= maxOrderLines) return
  if (next <= 0) cart.value = cart.value.filter(line => line.id !== lineId)
  else if (existing) cart.value = cart.value.map(line => line.id === lineId ? { ...line, quantity: next } : line)
  else cart.value = [...cart.value, { id: lineId, product_id: productId, quantity: next, modifiers: [] }]
}

function changeQuantity(delta: number) {
  if (!product.value) return
  cartMessage.value = ''
  if (delta > 0 && modifierSelectionError.value) {
    cartMessage.value = modifierSelectionError.value
    return
  }
  const lineId = selectedLineId.value
  const current = selectedLine.value?.quantity || 0
  const next = current + delta
  if (delta > 0 && current >= maxProductQuantity) {
    cartMessage.value = `Можно добавить не больше ${maxProductQuantity} порций одного блюда.`
    return
  }
  if (delta > 0 && current === 0 && cart.value.length >= maxOrderLines) {
    cartMessage.value = `В заказ можно добавить не больше ${maxOrderLines} разных блюд.`
    return
  }
  if (next <= 0) cart.value = cart.value.filter(line => line.id !== lineId)
  else if (current > 0) {
    cart.value = cart.value.map(line => line.id === lineId ? { ...line, quantity: next } : line)
  } else if (product.value) {
    const line: StorefrontCartLine = { id: lineId, product_id: product.value.id, quantity: next, modifiers: selectedModifiers.value }
    cart.value = [...cart.value, line]
  }
  if (delta > 0 && product.value) cartMessage.value = `«${product.value.name}» добавлено в корзину.`
}

onMounted(() => {
  try {
    const savedCart = window.localStorage.getItem(cartStorageKey.value)
    cart.value = savedCart ? normalizeStorefrontCart(JSON.parse(savedCart), products.value) : []
  } catch {
    cartStorageAvailable.value = false
    cart.value = []
  }
  cartReady.value = true
})
watch(cart, value => {
  if (!cartReady.value) return
  try {
    if (value.length) window.localStorage.setItem(cartStorageKey.value, JSON.stringify(value))
    else window.localStorage.removeItem(cartStorageKey.value)
    cartStorageAvailable.value = true
  } catch {
    cartStorageAvailable.value = false
  }
}, { deep: true, flush: 'sync' })
</script>

<template>
  <main class="page-shell product-page" :style="themeStyle">
    <header class="cafe-site-header">
      <NuxtLink class="cafe-brand" to="/">{{ tenant.storefront_name || tenant.name || 'Меню кафе' }}</NuxtLink>
      <div class="cafe-header-meta">
        <a v-if="tenant.phone" :href="`tel:${tenant.phone.replace(/[^+\d]/g, '')}`"><span class="cafe-meta-icon" aria-hidden="true">☎</span><span><small>Телефон</small><strong>{{ tenant.phone }}</strong></span></a>
      </div>
      <NuxtLink class="cafe-mobile-cart product-page-cart" :to="cartLink" :aria-label="cartCount ? `Открыть корзину: ${cartCount} блюд на ${money(cartTotal)}` : 'Открыть корзину'">
        Корзина<span v-if="cartCount"> · {{ cartCount }} · {{ money(cartTotal) }}</span><span v-else aria-hidden="true"> ↗</span>
      </NuxtLink>
    </header>

    <div class="product-page-content">
      <nav class="product-page-breadcrumb" aria-label="Навигация"><NuxtLink to="/">Меню</NuxtLink><span aria-hidden="true">/</span><span>{{ product?.name || 'Блюдо' }}</span></nav>
      <div v-if="menuStatus === 'pending'" class="storefront-state-card" role="status" aria-live="polite"><span class="storefront-state-spinner" aria-hidden="true" /><p>Загружаем блюдо…</p></div>
      <section v-else-if="menuError" class="storefront-state-card" role="alert"><h1>Не удалось загрузить блюдо</h1><p>Проверьте соединение и попробуйте ещё раз.</p><button class="primary-button" type="button" @click="refresh()">Повторить</button><NuxtLink to="/">Вернуться в меню</NuxtLink></section>
      <section v-else-if="!product" class="storefront-state-card" role="status"><h1>Блюдо не найдено</h1><p>Возможно, его убрали из меню.</p><NuxtLink class="primary-button" to="/">Вернуться в меню</NuxtLink></section>
      <template v-else>
        <section class="product-page-detail" :aria-labelledby="`product-title-${product.id}`">
          <div class="product-detail-art">
            <img v-if="product.image_url && !imageFailed" :src="product.image_url" :alt="product.name" fetchpriority="high" @error="imageFailed = true" />
            <FoodIllustration v-else :category="product.category" />
            <span v-if="productBadge" class="cafe-product-badge">{{ productBadge }}</span>
          </div>
          <div class="product-detail-copy">
            <span class="product-detail-category">{{ product.category }}</span>
            <h1 :id="`product-title-${product.id}`">{{ product.name }}</h1>
            <p v-if="productDescription" class="product-detail-description">{{ productDescription }}</p>
            <p v-else class="product-detail-description is-empty">Описание этого блюда пока не добавлено.</p>
            <p v-if="product.weight_grams" class="product-detail-weight">Вес: {{ product.weight_grams }} г</p>
            <section v-if="product.modifier_groups?.length" class="product-modifier-groups" aria-label="Настройте состав блюда">
              <fieldset v-for="group in product.modifier_groups" :key="group.id" class="product-modifier-group">
                <legend>{{ group.name }}<small>{{ group.min_select > 0 ? `Выберите ${group.min_select}${group.max_select > group.min_select ? `–${group.max_select}` : ''}` : `По желанию · не больше ${group.max_select}` }}</small></legend>
                <label v-for="option in group.options" :key="option.id" class="product-modifier-option" :class="{ 'is-selected': selectedOptions[group.id]?.includes(option.id) }">
                  <input :type="group.min_select === 1 && group.max_select === 1 ? 'radio' : 'checkbox'" :name="`modifier-${product.id}-${group.id}`" :checked="selectedOptions[group.id]?.includes(option.id)" @change="setModifierSelection(group.id, option.id, ($event.target as HTMLInputElement).checked)" />
                  <span>{{ option.name }}</span><strong>{{ Number(option.price) > 0 ? `+ ${money(option.price)}` : 'Включено' }}</strong>
                </label>
              </fieldset>
            </section>
            <div class="product-detail-footer">
              <span class="product-detail-prices"><strong>{{ money(configuredUnitPrice) }}</strong><del v-if="product.original_price && Number(product.original_price) > Number(product.price)">{{ money(product.original_price) }}</del><small v-if="selectedModifiers.length">Цена с добавками</small></span>
              <div v-if="quantity" class="cafe-product-quantity product-detail-quantity" role="group" :aria-label="`Количество ${product.name} в корзине: ${quantity}`"><button type="button" :aria-label="`Убрать ${product.name}`" @click="changeQuantity(-1)">−</button><span aria-live="polite" aria-atomic="true">{{ quantity }}</span><button type="button" :disabled="quantity >= maxProductQuantity" :aria-label="`Добавить ${product.name}`" @click="changeQuantity(1)">+</button></div>
              <button v-else type="button" class="product-detail-add" @click="changeQuantity(1)">Добавить в корзину</button>
            </div>
            <p v-if="modifierSelectionError" class="product-modifier-required" role="status">{{ modifierSelectionError }}</p>
            <p v-if="cartMessage" class="product-page-message" role="status" aria-live="polite">{{ cartMessage }}</p>
          </div>
        </section>

        <section v-if="recommendations.length" class="product-recommendations" aria-labelledby="product-recommendations-title">
          <div class="product-recommendations-heading"><div><span class="eyebrow">Дополните заказ</span><h2 id="product-recommendations-title">С этим берут</h2></div><NuxtLink :to="cartLink">Корзина<span v-if="cartCount"> · {{ cartCount }}</span> →</NuxtLink></div>
          <div class="product-recommendations-grid">
            <article v-for="item in recommendations" :key="item.id" class="product-suggestion">
              <NuxtLink class="product-suggestion-image" :to="`/product/${item.id}`" :aria-label="`Открыть страницу блюда ${item.name}`"><img v-if="item.image_url && !failedRecommendationImages[item.id]" :src="item.image_url" :alt="item.name" loading="lazy" @error="failedRecommendationImages[item.id] = true" /><FoodIllustration v-else :category="item.category" /></NuxtLink>
              <div class="product-suggestion-copy"><NuxtLink :to="`/product/${item.id}`">{{ item.name }}</NuxtLink><span v-if="item.weight_grams">{{ item.weight_grams }} г</span><strong>{{ money(item.price) }}</strong></div>
              <NuxtLink v-if="item.modifier_groups?.length" class="product-suggestion-configure" :to="`/product/${item.id}`">Настроить</NuxtLink>
              <div v-else-if="quantityForDefaultProduct(item.id)" class="cafe-product-quantity product-suggestion-quantity" role="group" :aria-label="`Количество ${item.name} в корзине: ${quantityForDefaultProduct(item.id)}`"><button type="button" :aria-label="`Убрать ${item.name}`" @click="changeDefaultProductQuantity(item.id, -1)">−</button><span>{{ quantityForDefaultProduct(item.id) }}</span><button type="button" :disabled="quantityForDefaultProduct(item.id) >= maxProductQuantity" :aria-label="`Добавить ${item.name}`" @click="changeDefaultProductQuantity(item.id, 1)">+</button></div>
              <button v-else class="product-suggestion-add" type="button" :aria-label="`Добавить ${item.name} в корзину`" @click="changeDefaultProductQuantity(item.id, 1)">+</button>
            </article>
          </div>
        </section>
      </template>
      <p v-if="!cartStorageAvailable" class="product-page-storage-warning" role="status">Браузер не смог сохранить корзину. Перед уходом со страницы перейдите к оформлению заказа.</p>
    </div>
  </main>
</template>
