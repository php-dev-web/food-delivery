<script setup lang="ts">
import type { DeliveryZoneCollection, DeliveryZoneEstimate } from '../types/delivery-zone'
import type { ProductModifierSelection } from '~/types/product-modifier'
import type { StorefrontCartLine, StorefrontProduct } from '~/types/storefront'
import { hasDeliveryHouseNumber } from '../utils/delivery-address'
import { normalizeStorefrontCart, storefrontCartLineId, storefrontUnitPrice } from '~/utils/storefront-cart'

type Product = StorefrontProduct
type Branch = { id: number; name: string; address?: string | null }
type PublicPlan = { id: number; name: string; amount: number | string; currency: string; duration_days: number; max_products: number | null; max_branches: number | null; max_domains: number | null }
type StorefrontTenant = { name?: string; slug?: string; storefront_name?: string | null; tagline?: string | null; hero_title?: string | null; hero_description?: string | null; phone?: string | null; address?: string | null; primary_color?: string | null; accent_color?: string | null; accepts_delivery?: boolean; accepts_pickup?: boolean; delivery_min_minutes?: number | null; delivery_max_minutes?: number | null; free_delivery_minimum?: number | string | null; minimum_delivery_order_amount?: number | string | null; delivery_zones?: DeliveryZoneCollection | null; opening_hours?: string | null; about_title?: string | null; about_text?: string | null }
type FulfillmentType = 'delivery' | 'pickup'
type DeliveryCoordinates = { latitude: number; longitude: number }
type MenuResponse = { tenant: StorefrontTenant; products: Product[] }
type BranchesResponse = { branches: Branch[] }
type FetchErrorShape = { message?: string; statusCode?: number; data?: { message?: string; code?: string; errors?: Record<string, string | string[]> } }
type CreatedOrderResponse = { order: { id: string; status: string; sync_status: string; pos_adapter: 'fake' | 'iiko'; total: number | string }; message: string }

function formatPlanAmount(amount: number | string, currency: string): string {
  const value = Number(amount)
  if (!Number.isFinite(value) || value < 0) return '—'

  return new Intl.NumberFormat('ru-RU', {
    style: 'currency',
    currency,
    minimumFractionDigits: Number.isInteger(value) ? 0 : 2,
    maximumFractionDigits: 2
  }).format(value)
}

const config = useRuntimeConfig()
const requestUrl = useRequestURL()
const route = useRoute()
const router = useRouter()
const platformHost = String(config.public.platformHost || '').trim().toLowerCase()
const currentHostname = requestUrl.hostname.toLowerCase()
// Local loopback origins are reserved for the platform homepage in every mode.
// Tenant storefronts use subdomains such as demo.localhost.
const isPlatformHost = ['localhost', '127.0.0.1', '::1', '[::1]'].includes(currentHostname)
  || (Boolean(platformHost) && currentHostname === platformHost)
const configuredApiBase = String(config.public.apiBase)
// In production, let the public reverse proxy send SSR API calls straight to
// Laravel. Relative useFetch URLs are handled by Nitro itself and bypass the
// proxy; the incoming origin keeps Laravel's tenant lookup tied to this host.
const apiBase = import.meta.server && import.meta.env.PROD && configuredApiBase.startsWith('/')
  ? new URL(configuredApiBase, requestUrl.origin).toString().replace(/\/$/, '')
  : configuredApiBase
const hostTenantSlug = platformHost && currentHostname.endsWith(`.${platformHost}`)
  ? currentHostname.slice(0, -(platformHost.length + 1)).split('.').at(-1) || ''
  : ''
const tenantSlug = hostTenantSlug || String(config.public.tenantSlug || '').trim()
const storefrontBase = `${apiBase.replace(/\/$/, '')}/storefront${tenantSlug ? `/${tenantSlug}` : ''}`
const storefrontKey = `${requestUrl.host}:${tenantSlug || 'host'}`
const menuRequest = useFetch<MenuResponse>(`${storefrontBase}/menu`, {
  key: `storefront-menu-${storefrontKey}`,
  immediate: !isPlatformHost,
  default: () => ({ tenant: {}, products: [] })
})
const branchesRequest = useFetch<BranchesResponse>(`${storefrontBase}/branches`, {
  key: `storefront-branches-${storefrontKey}`,
  immediate: !isPlatformHost,
  default: () => ({ branches: [] })
})
const plansRequest = useFetch<{ plans: PublicPlan[] }>(`${apiBase.replace(/\/$/, '')}/plans`, {
  key: `platform-public-plans-${platformHost}`,
  immediate: isPlatformHost,
  default: () => ({ plans: [] })
})
const [menuResult, branchesResult, plansResult] = await Promise.all([menuRequest, branchesRequest, plansRequest])
const menuResponse = menuResult.data
const menuError = menuResult.error
const menuStatus = menuResult.status
const refreshMenu = menuResult.refresh
const branchesStatus = branchesResult.status
const refreshBranches = branchesResult.refresh
const tenant = computed(() => menuResponse.value?.tenant ?? {})
const phoneHref = computed(() => tenant.value.phone ? `tel:${tenant.value.phone.replace(/[^+\d]/g, '')}` : '')
const pageTitle = computed(() => isPlatformHost
  ? 'Платформа доставки еды для кафе и ресторанов'
  : tenant.value.name ? `${tenant.value.name} — доставка` : 'Витрина компании')
const pageDescription = computed(() => isPlatformHost
  ? 'Свой сайт доставки для кафе и ресторанов: меню, заказы, филиалы и управление в одном кабинете.'
  : tenant.value.hero_description?.trim() || `Меню и заказ онлайн${tenant.value.name ? ` в кафе «${tenant.value.name}»` : ' в кафе'}.`)
const canonicalUrl = computed(() => new URL(requestUrl.pathname || '/', requestUrl.origin).toString())
useHead(() => ({
  title: pageTitle.value,
  link: [
    { rel: 'canonical', href: canonicalUrl.value }
  ],
  meta: [
    { name: 'description', content: pageDescription.value },
    { property: 'og:type', content: 'website' },
    { property: 'og:locale', content: 'ru_RU' },
    { property: 'og:title', content: pageTitle.value },
    { property: 'og:description', content: pageDescription.value },
    { property: 'og:url', content: canonicalUrl.value },
    { name: 'twitter:card', content: 'summary' }
  ]
}))
const products = computed(() => menuResponse.value?.products ?? [])
const branches = computed(() => branchesResult.data.value?.branches ?? [])
const branchesUnavailable = computed(() => branchesStatus.value === 'pending' || branchesStatus.value === 'error')
const publicPlans = computed(() => plansResult.data.value?.plans ?? [])
const pickupBranches = computed(() => branches.value.filter(branch => Boolean(branch.address?.trim())))
const availableFulfillmentTypes = computed<FulfillmentType[]>(() => [
  ...(tenant.value.accepts_delivery !== false ? ['delivery' as const] : []),
  ...(tenant.value.accepts_pickup === true && pickupBranches.value.length ? ['pickup' as const] : [])
])
const fulfillmentType = ref<FulfillmentType>('delivery')
watch(availableFulfillmentTypes, types => {
  if (!types.includes(fulfillmentType.value)) fulfillmentType.value = types[0] || 'delivery'
}, { immediate: true })
const selectedBranchId = ref<number | null>(null)
const branchOptions = computed(() => fulfillmentType.value === 'pickup' ? pickupBranches.value : branches.value)
const selectedBranch = computed(() => branchOptions.value.find(branch => branch.id === selectedBranchId.value) || null)
watch(branchOptions, options => {
  if (!options.some(branch => branch.id === selectedBranchId.value)) {
    selectedBranchId.value = options.length === 1 ? options[0]!.id : null
  }
}, { immediate: true })
const failedImageUrls = ref<Record<number, boolean>>({})
const isReferenceDemo = computed(() => tenant.value.slug === 'reference-demo')
const productImageUrl = (product?: Product) => {
  if (!product?.image_url || isReferenceDemo.value) return ''
  return product.image_url
}
const productBadgeLabels = new Set(['Острое', 'Понравится детям', 'Хит', 'Классика'])
const productBadge = (product: Pick<Product, 'badge' | 'description'>) => {
  const badge = product.badge?.trim()
  if (badge) return badge
  const legacyBadge = product.description?.trim() || ''
  return productBadgeLabels.has(legacyBadge) ? legacyBadge : ''
}
const productDescription = (product: Pick<Product, 'badge' | 'description'>) => {
  const description = product.description?.trim() || ''
  return description && description !== productBadge(product) ? description : ''
}
const accentTextColor = (color?: string | null) => {
  const match = /^#([\da-f]{6})$/i.exec(color || '')
  if (!match) return '#000'
  const [red, green, blue] = [0, 2, 4].map(index => Number.parseInt(match[1]!.slice(index, index + 2), 16) / 255) as [number, number, number]
  const linearize = (channel: number) => channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4
  const luminance = 0.2126 * linearize(red) + 0.7152 * linearize(green) + 0.0722 * linearize(blue)
  return luminance > 0.179 ? '#000' : '#fff'
}
const readableAccentColor = (color?: string | null) => {
  const match = /^#([\da-f]{6})$/i.exec(color || '#f08300')
  const source = match ? [0, 2, 4].map(index => Number.parseInt(match[1]!.slice(index, index + 2), 16)) : [240, 131, 0]
  const luminance = (channels: number[]) => {
    const [red, green, blue] = channels.map(channel => channel / 255).map(channel => channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4) as [number, number, number]
    return 0.2126 * red + 0.7152 * green + 0.0722 * blue
  }
  for (let percent = 100; percent >= 0; percent -= 1) {
    const channels = source.map(channel => Math.round(channel * percent / 100))
    if (1.05 / (luminance(channels) + 0.05) >= 5) return `#${channels.map(channel => channel.toString(16).padStart(2, '0')).join('')}`
  }
  return '#6b665f'
}
const lastOrder = ref<{ id: string; status: string; sync_status: string; pos_adapter: 'fake' | 'iiko' | 'unknown'; total: number | string } | null>(null)
const checkingOrder = ref(false)
const orderStatusRefreshError = ref(false)
let orderStatusInterval: number | undefined
let orderStatusTimeout: number | undefined
const orderStatuses: Record<string, string> = { new: 'Получен', accepted: 'Принят рестораном', cooking: 'Готовится', ready: 'Готов', delivering: 'Курьер в пути', completed: 'Доставлен', cancelled: 'Отменён' }
const orderSyncStatuses: Record<string, string> = { pending: 'Заказ принят, ожидает обработки', sending: 'Заказ обрабатывается', accepted: 'Ресторан подтвердил заказ', failed: 'Не удалось обработать заказ', cancelled: 'Заказ отменён до обработки' }
function orderSyncStatusLabel(order: NonNullable<typeof lastOrder.value>): string {
  if (order.pos_adapter === 'fake') {
    return ({ pending: 'Заказ принят, ожидает обработки в кабинете кафе', sending: 'Сохраняем заказ в кабинете кафе', accepted: 'Заказ сохранён в кабинете кафе · тестовый режим, без отправки в кассу', failed: 'Не удалось сохранить заказ в кабинете кафе', cancelled: 'Заказ отменён до обработки' } as Record<string, string>)[order.sync_status] || order.sync_status
  }
  if (order.pos_adapter === 'iiko' && order.sync_status === 'failed') {
    return 'Ресторан не подтвердил получение заказа. Позвоните в кафе и уточните статус, прежде чем оформлять его повторно.'
  }
  return orderSyncStatuses[order.sync_status] || order.sync_status
}
const searchQuery = ref('')
const searchInput = ref<HTMLInputElement | null>(null)
const expandedCategories = ref<string[]>([])
const activeCategory = ref('category-0')
let categoryObserver: IntersectionObserver | undefined
const cart = ref<StorefrontCartLine[]>([])
const cartReady = ref(false)
const cartStorageAvailable = ref(true)
const cartStorageKey = computed(() => `eda.storefront.cart.v1:${tenant.value.slug || tenantSlug || requestUrl.hostname.toLowerCase()}`)
const fulfillmentPreferenceStorageKey = computed(() => `eda.storefront.fulfillment.v1:${tenant.value.slug || tenantSlug || requestUrl.hostname.toLowerCase()}`)
const deliveryAddressStorageKey = computed(() => `eda.storefront.delivery-address.v1:${tenant.value.slug || tenantSlug || requestUrl.hostname.toLowerCase()}`)
const deliveryAddressDetailsStorageKey = computed(() => `${deliveryAddressStorageKey.value}:details`)
const checkoutKeyStorageKey = computed(() => `eda.storefront.checkout-key.v1:${tenant.value.slug || tenantSlug || requestUrl.hostname.toLowerCase()}`)
const checkoutKeyPattern = /^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i
const checkoutIdempotencyKey = ref('')
const lastOrderStorageKey = computed(() => `eda.storefront.last-order.v1:${tenant.value.slug || tenantSlug || requestUrl.hostname.toLowerCase()}`)
const showCart = ref(false)
const cartPanel = ref<HTMLElement | null>(null)
const cartReturnFocus = ref<HTMLElement | null>(null)
function openCart(event: MouseEvent) {
  cartReturnFocus.value = event.currentTarget instanceof HTMLElement
    ? event.currentTarget
    : document.activeElement instanceof HTMLElement ? document.activeElement : null
  showCart.value = true
}
function closeCart() {
  if (submitting.value) return
  showCart.value = false
}
const closeCartOnEscape = (event: KeyboardEvent) => {
  if (event.key !== 'Escape') return
  if (showCart.value) closeCart()
}
function keepFocusInCart(event: KeyboardEvent) {
  if (event.key !== 'Tab' || !cartPanel.value) return
  const focusable = Array.from(cartPanel.value.querySelectorAll<HTMLElement>(
    'a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])'
  )).filter(element => element.getAttribute('aria-hidden') !== 'true' && element.getClientRects().length > 0)
  const first = focusable[0]
  const last = focusable[focusable.length - 1]
  if (!first || !last) {
    event.preventDefault()
    cartPanel.value.focus()
  } else if (event.shiftKey && (document.activeElement === first || !cartPanel.value.contains(document.activeElement))) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && (document.activeElement === last || !cartPanel.value.contains(document.activeElement))) {
    event.preventDefault()
    first.focus()
  }
}
const notice = ref('')
const toastVersion = ref(0)
let toastTimeout: ReturnType<typeof setTimeout> | undefined
function scheduleStorefrontToastDismissal() {
  if (toastTimeout !== undefined) clearTimeout(toastTimeout)
  toastTimeout = setTimeout(() => {
    toastTimeout = undefined
    notice.value = ''
  }, 4500)
}
watch(notice, message => {
  if (toastTimeout !== undefined) clearTimeout(toastTimeout)
  if (!message) return
  toastVersion.value += 1
  scheduleStorefrontToastDismissal()
})
function showStorefrontToast(message: string) {
  if (notice.value === message) {
    // Reset both the entrance and progress bar when the same warning is
    // triggered again while its previous toast is still visible.
    toastVersion.value += 1
    scheduleStorefrontToastDismissal()
    return
  }
  notice.value = message
}
function dismissStorefrontToast() {
  if (toastTimeout !== undefined) {
    clearTimeout(toastTimeout)
    toastTimeout = undefined
  }
  notice.value = ''
}
const phone = ref('')
const checkoutPhoneInput = ref<HTMLInputElement | null>(null)
const phoneDigitCount = computed(() => phone.value.replace(/\D/g, '').length)
const phoneIsValid = computed(() => phoneDigitCount.value >= 7 && phoneDigitCount.value <= 15)
const address = ref('')
const deliveryCoordinates = ref<DeliveryCoordinates | null>(null)
const deliveryZoneEstimate = ref<DeliveryZoneEstimate>(null)
const addressPickerOpenRequest = ref(0)
const pickupAvailable = computed(() => availableFulfillmentTypes.value.includes('pickup'))
const deliveryAvailable = computed(() => availableFulfillmentTypes.value.includes('delivery'))
const submitting = ref(false)
const idempotencyConflict = ref(false)
const loading = computed(() => !isPlatformHost && menuStatus.value === 'pending')
const storefrontError = computed(() => {
  if (isPlatformHost || !menuError.value) return ''
  const error = menuError.value as FetchErrorShape
  if (error.statusCode === 404) return 'Витрина не найдена или пока не опубликована.'
  if (error.statusCode && error.statusCode >= 500) return 'Меню кафе временно недоступно. Попробуйте ещё раз чуть позже.'
  if (/fetch failed|failed to fetch|networkerror|load failed/i.test(error.message || '')) {
    return 'Не удалось подключиться к меню кафе. Проверьте соединение и попробуйте ещё раз.'
  }
  return error.data?.message || 'Не удалось загрузить меню кафе. Попробуйте ещё раз.'
})
const cartItems = computed(() => cart.value.flatMap(line => {
  const product = products.value.find(item => item.id === line.product_id)
  if (!product) return []
  const modifierNames = line.modifiers.flatMap(selection => {
    const group = product.modifier_groups?.find(item => item.id === selection.group_id)
    const option = group?.options.find(item => item.id === selection.option_id)
    return option ? [option.name] : []
  })
  return [{
    ...product,
    cart_line_id: line.id,
    product_id: line.product_id,
    quantity: line.quantity,
    modifiers: line.modifiers,
    modifier_names: modifierNames,
    unit_price: storefrontUnitPrice(product, line.modifiers),
  }]
}))
const totalCount = computed(() => cartItems.value.reduce((sum, item) => sum + item.quantity, 0))
const total = computed(() => cartItems.value.reduce((sum, item) => sum + item.unit_price * item.quantity, 0))
const minimumDeliveryOrderAmount = computed(() => Number(tenant.value.minimum_delivery_order_amount || 0))
const deliveryMinimumRemaining = computed(() => Math.max(0, Math.round(minimumDeliveryOrderAmount.value * 100) - Math.round(total.value * 100)) / 100)
const deliveryMinimumReached = computed(() => fulfillmentType.value !== 'delivery' || minimumDeliveryOrderAmount.value <= 0 || deliveryMinimumRemaining.value === 0)
const maxOrderLines = 50
const maxProductQuantity = 50
function createIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID()

  const bytes = new Uint8Array(16)
  if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
    crypto.getRandomValues(bytes)
  } else {
    for (let index = 0; index < bytes.length; index++) bytes[index] = Math.floor(Math.random() * 256)
  }
  bytes[6] = ((bytes[6] ?? 0) & 0x0f) | 0x40
  bytes[8] = ((bytes[8] ?? 0) & 0x3f) | 0x80
  const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}
function persistCheckoutKey(key: string) {
  checkoutIdempotencyKey.value = key
  try {
    window.localStorage.setItem(checkoutKeyStorageKey.value, key)
    try { window.sessionStorage.removeItem(checkoutKeyStorageKey.value) } catch { /* Ignore a stale legacy key. */ }
  } catch {
    try { window.sessionStorage.setItem(checkoutKeyStorageKey.value, key) } catch { /* In-memory key protects retries in this visit. */ }
  }
}
function restoreCheckoutKey() {
  let savedKey = ''
  try { savedKey = window.localStorage.getItem(checkoutKeyStorageKey.value) || '' } catch { /* Fall back to the legacy session key if available. */ }
  if (!checkoutKeyPattern.test(savedKey)) {
    try { savedKey = window.sessionStorage.getItem(checkoutKeyStorageKey.value) || '' } catch { /* Checkout can still create an in-memory key. */ }
  }
  if (!checkoutKeyPattern.test(savedKey)) return

  persistCheckoutKey(savedKey)
}
function clearCheckoutKey() {
  checkoutIdempotencyKey.value = ''
  try { window.localStorage.removeItem(checkoutKeyStorageKey.value) } catch { /* Ignore unavailable local storage. */ }
  try { window.sessionStorage.removeItem(checkoutKeyStorageKey.value) } catch { /* Ignore unavailable session storage. */ }
}
function syncCartFromStorage(event: StorageEvent) {
  if (!cartReady.value || event.key !== cartStorageKey.value) return
  try {
    // Read the current value instead of the event snapshot, which may be stale
    // if several tabs update the cart before this event is delivered.
    const saved = window.localStorage.getItem(cartStorageKey.value)
    const parsed = saved ? normalizeStorefrontCart(JSON.parse(saved), products.value) : []
    if (JSON.stringify(parsed) !== JSON.stringify(cart.value)) cart.value = parsed
    reconcileCartWithMenu()
  } catch { /* Ignore malformed values written by another tab; keep the current cart. */ }
}
function reconcileCartWithMenu() {
  if (!cartReady.value || menuStatus.value !== 'success') return
  const normalized = normalizeStorefrontCart(cart.value, products.value)
  if (JSON.stringify(normalized) === JSON.stringify(cart.value)) return
  cart.value = normalized
  void showStorefrontToast('Некоторые блюда из сохранённой корзины больше недоступны и были удалены.')
}
function normalizeLastOrder(value: unknown): NonNullable<typeof lastOrder.value> | null {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return null
  const order = value as Record<string, unknown>
  if (typeof order.id !== 'string' || !/^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i.test(order.id)) return null
  const total = Number(order.total)
  return {
    id: order.id,
    status: typeof order.status === 'string' && Object.prototype.hasOwnProperty.call(orderStatuses, order.status) ? order.status : 'new',
    sync_status: typeof order.sync_status === 'string' && Object.prototype.hasOwnProperty.call(orderSyncStatuses, order.sync_status) ? order.sync_status : 'pending',
    pos_adapter: order.pos_adapter === 'fake' || order.pos_adapter === 'iiko' ? order.pos_adapter : 'unknown',
    total: Number.isFinite(total) && total >= 0 ? total : 0
  }
}
function persistLastOrder() {
  try {
    if (lastOrder.value) window.localStorage.setItem(lastOrderStorageKey.value, JSON.stringify(lastOrder.value))
    else window.localStorage.removeItem(lastOrderStorageKey.value)
  } catch { /* The status card remains available for the current visit if storage is unavailable. */ }
}
onMounted(async () => {
  window.addEventListener('keydown', closeCartOnEscape)
  restoreCheckoutKey()
  let savedCart: string | null = null
  try {
    savedCart = window.localStorage.getItem(cartStorageKey.value)
  } catch {
    cartStorageAvailable.value = false
  }
  try {
    const parsed = savedCart ? normalizeStorefrontCart(JSON.parse(savedCart), products.value) : []
    cart.value = parsed
  } catch {
    cart.value = []
  }
  let savedFulfillmentType: FulfillmentType | null = null
  let savedBranchId: number | null = null
  try { address.value = window.localStorage.getItem(deliveryAddressStorageKey.value) || '' } catch { /* Address remains available during this visit if storage is unavailable. */ }
  try {
    const savedPreference = window.localStorage.getItem(fulfillmentPreferenceStorageKey.value)
    const parsedPreference: unknown = savedPreference ? JSON.parse(savedPreference) : null
    if (parsedPreference && typeof parsedPreference === 'object' && !Array.isArray(parsedPreference)) {
      const preference = parsedPreference as { fulfillmentType?: unknown; branchId?: unknown }
      if (preference.fulfillmentType === 'delivery' || preference.fulfillmentType === 'pickup') savedFulfillmentType = preference.fulfillmentType
      if (Number.isSafeInteger(preference.branchId) && Number(preference.branchId) > 0) savedBranchId = Number(preference.branchId)
    }
  } catch { /* Checkout can continue without saved preferences. */ }
  if (savedFulfillmentType && availableFulfillmentTypes.value.includes(savedFulfillmentType)) {
    fulfillmentType.value = savedFulfillmentType
    await nextTick()
  }
  if (savedBranchId !== null && branchOptions.value.some(branch => branch.id === savedBranchId)) selectedBranchId.value = savedBranchId
  try {
    const savedOrder = window.localStorage.getItem(lastOrderStorageKey.value)
    lastOrder.value = savedOrder ? normalizeLastOrder(JSON.parse(savedOrder)) : null
  } catch {
    lastOrder.value = null
  }
  cartReady.value = true
  reconcileCartWithMenu()
  if (route.query.open_cart === '1') {
    showCart.value = true
    const query = { ...route.query }
    delete query.open_cart
    void router.replace({ path: route.path, query })
  }
  window.addEventListener('storage', syncCartFromStorage)
  nextTick(updateCategoryObserver)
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
watch([fulfillmentType, selectedBranchId], ([type, branchId]) => {
  if (!cartReady.value) return
  try {
    window.localStorage.setItem(fulfillmentPreferenceStorageKey.value, JSON.stringify({ fulfillmentType: type, branchId }))
  } catch { /* The selected method remains available for this visit if storage is unavailable. */ }
}, { flush: 'sync' })
watch(address, value => {
  if (!cartReady.value) return
  try {
    if (value.trim()) window.localStorage.setItem(deliveryAddressStorageKey.value, value)
    else window.localStorage.removeItem(deliveryAddressStorageKey.value)
  } catch { /* The address remains available during this visit if storage is unavailable. */ }
}, { flush: 'sync' })
watch(menuStatus, status => {
  if (!cartReady.value || status !== 'success') return
  reconcileCartWithMenu()
}, { flush: 'sync' })
watch(showCart, async open => {
  if (!import.meta.client) return
  document.body.style.overflow = open ? 'hidden' : ''
  if (open) {
    await nextTick()
    cartPanel.value?.querySelector<HTMLElement>('.close-button')?.focus()
    return
  }

  await nextTick()
  await new Promise<void>(resolve => requestAnimationFrame(() => resolve()))
  const originalTarget = cartReturnFocus.value
  if (originalTarget?.isConnected && originalTarget !== document.body && originalTarget !== document.documentElement && originalTarget.getClientRects().length > 0) {
    originalTarget.focus()
  } else {
    const fallback = [
      document.querySelector<HTMLElement>('.mobile-cart'),
      document.querySelector<HTMLElement>('.cafe-mobile-cart'),
      document.querySelector<HTMLElement>('.cafe-checkout-button'),
      document.querySelector<HTMLElement>('.cafe-fulfillment-picker input:checked'),
      document.querySelector<HTMLElement>('.cafe-footer-order button')
    ].find(element => element?.isConnected && element.getClientRects().length > 0)
    fallback?.focus()
  }
  cartReturnFocus.value = null
})
onBeforeUnmount(() => {
  stopOrderStatusPolling()
  categoryObserver?.disconnect()
  if (toastTimeout !== undefined) clearTimeout(toastTimeout)
  if (import.meta.client) {
    window.removeEventListener('keydown', closeCartOnEscape)
    window.removeEventListener('storage', syncCartFromStorage)
    document.body.style.overflow = ''
  }
})
const visibleProducts = computed(() => products.value.filter(item => {
  const query = searchQuery.value.trim().toLocaleLowerCase('ru-RU')
  const matchesSearch = !query || `${item.name} ${item.description ?? ''} ${item.badge ?? ''} ${item.category}`.toLocaleLowerCase('ru-RU').includes(query)
  return matchesSearch
}))
const russianProductPlural = new Intl.PluralRules('ru-RU')
const searchResultStatus = computed(() => {
  if (!searchQuery.value.trim()) return ''
  const count = visibleProducts.value.length
  const word = ({ one: 'блюдо', two: 'блюда', few: 'блюда', many: 'блюд', zero: 'блюд', other: 'блюда' } as Record<Intl.LDMLPluralRule, string>)[russianProductPlural.select(count)]
  return `Найдено ${count} ${word}`
})
const categories = computed(() => {
  const menuCategories = [...new Set(products.value.map(product => product.category).filter(Boolean))]
  if (!isReferenceDemo.value) return ['Все', ...menuCategories]
  const demoOrder = ['Рамен', 'Поке', 'Роллы', 'Закуски', 'Десерты', 'Напитки']
  return ['Все', ...demoOrder.filter(category => menuCategories.includes(category)), ...menuCategories.filter(category => !demoOrder.includes(category))]
})
const categoryNavigationSections = computed(() => {
  const sections = categories.value.slice(1).map((category, index) => ({ category, index }))
  if (!searchQuery.value.trim()) return sections

  const matchingCategories = new Set(visibleProducts.value.map(product => product.category))

  return sections.filter(section => matchingCategories.has(section.category))
})
const categoryDisplayLimit = computed(() => isReferenceDemo.value ? 9 : 8)
const categorySections = computed(() => categories.value.slice(1).map((category, index) => {
  const items = visibleProducts.value.filter(product => product.category === category)
  const expanded = Boolean(searchQuery.value.trim()) || expandedCategories.value.includes(category)
  return { category, index, items, expanded, shown: expanded ? items : items.slice(0, categoryDisplayLimit.value) }
}).filter(section => section.items.length))
function updateCategoryObserver() {
  if (!import.meta.client) return
  const sections = Array.from(document.querySelectorAll<HTMLElement>('.cafe-category-section, #delivery, #about'))
  if (!sections.length) {
    activeCategory.value = ''
    categoryObserver?.disconnect()
    return
  }
  if (searchQuery.value.trim()) {
    activeCategory.value = sections.find(section => section.classList.contains('cafe-category-section'))?.id || ''
  } else if (!sections.some(section => section.id === activeCategory.value)) {
    activeCategory.value = sections[0]!.id
  }
  if (!('IntersectionObserver' in window)) return
  categoryObserver?.disconnect()
  categoryObserver = new IntersectionObserver((entries) => {
    const current = entries
      .filter(entry => entry.isIntersecting)
      .sort((left, right) => left.boundingClientRect.top - right.boundingClientRect.top)[0]
    if (current?.target instanceof HTMLElement) activeCategory.value = current.target.id
  }, { rootMargin: '-135px 0px -62% 0px', threshold: 0 })
  sections.forEach(section => categoryObserver?.observe(section))
}
watch(categorySections, async () => {
  await nextTick()
  updateCategoryObserver()
}, { flush: 'post' })
watch(activeCategory, async id => {
  if (!import.meta.client || !id) return
  await nextTick()
  const strip = document.querySelector<HTMLElement>('.cafe-category-strip')
  const activeLink = strip?.querySelector<HTMLElement>(`a[href="#${id}"]`)
  if (!strip || !activeLink) return

  const stripBounds = strip.getBoundingClientRect()
  const linkBounds = activeLink.getBoundingClientRect()
  if (linkBounds.left >= stripBounds.left && linkBounds.right <= stripBounds.right) return

  strip.scrollTo({
    left: Math.max(0, activeLink.offsetLeft - (strip.clientWidth - activeLink.offsetWidth) / 2),
    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'
  })
}, { flush: 'post' })
const deliveryEstimate = computed(() => {
  const min = tenant.value.delivery_min_minutes
  const max = tenant.value.delivery_max_minutes
  if (min && max) return `${min}–${max} минут`
  if (min) return `от ${min} минут`
  if (max) return `до ${max} минут`
  return ''
})
const moneyInteger = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 })
const moneyWithKopecks = new Intl.NumberFormat('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const money = (value: number | string) => {
  const amount = Number(value)
  const hasKopecks = Math.round(amount * 100) % 100 !== 0
  return (hasKopecks ? moneyWithKopecks : moneyInteger).format(amount) + ' ₽'
}
const checkoutDeliveryEstimate = computed(() => {
  if (fulfillmentType.value !== 'delivery') return ''
  const estimate = deliveryZoneEstimate.value
  if (!estimate) return deliveryEstimate.value
  const details: string[] = []
  if (estimate.deliveryPriceMin !== null && estimate.deliveryPriceMax !== null) {
    details.push(`доставка примерно ${money(estimate.deliveryPriceMin)}–${money(estimate.deliveryPriceMax)}`)
  }
  const time = estimate.deliveryTimeMin !== null && estimate.deliveryTimeMax !== null
    ? `${estimate.deliveryTimeMin}–${estimate.deliveryTimeMax} минут`
    : deliveryEstimate.value
  if (time) details.push(`время ${time}`)
  return details.length ? `${estimate.name}: ${details.join(' · ')}` : deliveryEstimate.value
})
const checkoutDeliveryPriceEstimate = computed(() => {
  const estimate = deliveryZoneEstimate.value
  return fulfillmentType.value === 'delivery'
    && Boolean(estimate && estimate.deliveryPriceMin !== null && estimate.deliveryPriceMax !== null)
})
const hasOriginalPrice = (product: Product) => product.original_price !== null && product.original_price !== undefined && Number(product.original_price) > Number(product.price)

function add(id: number) {
  if (submitting.value) return
  const product = products.value.find(item => item.id === id)
  if (!product) return
  if (product.modifier_groups?.length) {
    void navigateTo(`/product/${product.id}`)
    return
  }
  const lineId = storefrontCartLineId(id, [])
  const existing = cart.value.find(line => line.id === lineId)
  if ((existing?.quantity || 0) >= maxProductQuantity) {
    notice.value = `Не больше ${maxProductQuantity} штук одного блюда в заказе.`
    return
  }
  if (!existing && cart.value.length >= maxOrderLines) {
    notice.value = `В одном заказе можно выбрать не больше ${maxOrderLines} разных блюд.`
    return
  }
  if (existing) changeCartLine(lineId, 1)
  else cart.value = [...cart.value, { id: lineId, product_id: id, quantity: 1, modifiers: [] }]
}
function change(id: number, delta: number) {
  if (submitting.value) return
  if (delta > 0) {
    add(id)
    return
  }
  const line = [...cart.value].reverse().find(item => item.product_id === id)
  if (line) changeCartLine(line.id, delta)
}
function changeCartLine(lineId: string, delta: number) {
  if (submitting.value) return
  const current = cart.value.find(line => line.id === lineId)
  if (!current) return
  const next = current.quantity + delta
  if (next <= 0) cart.value = cart.value.filter(line => line.id !== lineId)
  else if (next <= maxProductQuantity) cart.value = cart.value.map(line => line.id === lineId ? { ...line, quantity: next } : line)
}
function productQuantity(productId: number): number {
  return cart.value.filter(line => line.product_id === productId).reduce((sum, line) => sum + line.quantity, 0)
}
function toggleCategory(category: string) {
  expandedCategories.value = expandedCategories.value.includes(category)
    ? expandedCategories.value.filter(item => item !== category)
    : [...expandedCategories.value, category]
}
function scrollCategory(index: number, direction: -1 | 1) {
  document.getElementById(`category-products-${index}`)?.scrollBy({
    left: direction * 250,
    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'
  })
}

async function navigateToCategory(index: number) {
  if (searchQuery.value.trim()) {
    searchQuery.value = ''
    await nextTick()
  }
  const id = `category-${index}`
  const section = document.getElementById(id)
  if (!section) return
  activeCategory.value = id
  section.scrollIntoView({
    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
    block: 'start'
  })
  window.history.replaceState(window.history.state, '', `#${id}`)
}

async function submitOrder() {
  if (submitting.value || branchesUnavailable.value || idempotencyConflict.value) return
  if (!phoneIsValid.value) {
    notice.value = ''
    checkoutPhoneInput.value?.focus()
    return
  }
  if (fulfillmentType.value === 'delivery' && !address.value.trim()) {
    addressPickerOpenRequest.value += 1
    return
  }
  if (fulfillmentType.value === 'delivery' && !hasDeliveryHouseNumber(address.value)) {
    notice.value = 'Укажите номер дома в адресе доставки.'
    addressPickerOpenRequest.value += 1
    return
  }
  if (fulfillmentType.value === 'delivery' && (tenant.value.delivery_zones?.features?.length ?? 0) > 0 && !deliveryCoordinates.value) {
    notice.value = 'Чтобы проверить доставку по зоне, выберите точку на карте.'
    addressPickerOpenRequest.value += 1
    return
  }
  if (!availableFulfillmentTypes.value.includes(fulfillmentType.value) || !deliveryMinimumReached.value || !cartItems.value.length || cartItems.value.length > maxOrderLines || cartItems.value.some(item => item.quantity > maxProductQuantity) || (branchOptions.value.length > 1 && selectedBranchId.value === null) || (fulfillmentType.value === 'pickup' && !selectedBranchId.value)) return
  const submittedFulfillmentType = fulfillmentType.value
  const submittedBranchId = selectedBranchId.value
  const submittedPhone = phone.value.trim()
  const submittedAddress = submittedFulfillmentType === 'delivery' ? address.value.trim() : null
  const submittedItems = cartItems.value.map(item => ({ line_id: item.cart_line_id, id: item.product_id, quantity: item.quantity, unit_price: item.unit_price, modifiers: item.modifiers }))
  submitting.value = true
  const payload = {
    customer_phone: submittedPhone,
    fulfillment_type: submittedFulfillmentType,
    address: submittedAddress,
    ...(submittedFulfillmentType === 'delivery' && deliveryCoordinates.value ? {
      delivery_latitude: deliveryCoordinates.value.latitude,
      delivery_longitude: deliveryCoordinates.value.longitude
    } : {}),
    ...(submittedBranchId !== null ? { branch_id: submittedBranchId } : {}),
    items: submittedItems.map(item => ({ product_id: item.id, quantity: item.quantity, unit_price: item.unit_price, modifiers: item.modifiers }))
  }
  const getIdempotencyKey = () => {
    if (checkoutIdempotencyKey.value) return checkoutIdempotencyKey.value
    try {
      const savedKey = window.localStorage.getItem(checkoutKeyStorageKey.value) || ''
      if (checkoutKeyPattern.test(savedKey)) {
        checkoutIdempotencyKey.value = savedKey
        return savedKey
      }
    } catch { /* Fall back to an existing session key or create a new one. */ }
    try {
      const legacyKey = window.sessionStorage.getItem(checkoutKeyStorageKey.value) || ''
      if (checkoutKeyPattern.test(legacyKey)) {
        persistCheckoutKey(legacyKey)
        return legacyKey
      }
    } catch { /* Create an in-memory key when storage is unavailable. */ }
    const key = createIdempotencyKey()
    persistCheckoutKey(key)
    return key
  }
  const submit = (idempotencyKey: string) => $fetch<CreatedOrderResponse>(`${storefrontBase}/orders`, {
    method: 'POST',
    headers: { 'Idempotency-Key': idempotencyKey },
    body: payload
  })
  try {
    const result = await submit(getIdempotencyKey())
    lastOrder.value = result.order
    orderStatusRefreshError.value = false
    persistLastOrder()
    startOrderStatusPolling()
    let latestCart = cart.value
    try {
      const saved = window.localStorage.getItem(cartStorageKey.value)
      latestCart = saved ? normalizeStorefrontCart(JSON.parse(saved), products.value) : []
    } catch { /* Reconcile against the in-memory cart if storage is unavailable. */ }
    const submittedByLine = new Map(submittedItems.map(item => [item.line_id, item.quantity]))
    cart.value = latestCart.flatMap(line => {
      const remaining = line.quantity - (submittedByLine.get(line.id) || 0)
      return remaining > 0 ? [{ ...line, quantity: remaining }] : []
    })
    clearCheckoutKey()
    idempotencyConflict.value = false
    showCart.value = false
    notice.value = `${result.message} №${result.order.id.slice(0, 8)} · ${submittedFulfillmentType === 'pickup' ? 'самовывоз' : 'доставка'}.`
  } catch (cause: unknown) {
    const error = typeof cause === 'object' && cause !== null ? cause as FetchErrorShape : null
    if (error?.statusCode === 409 && error.data?.code === 'idempotency_key_conflict') {
      idempotencyConflict.value = true
      return
    }
    const validationMessage = Object.values(error?.data?.errors || {}).flatMap(value => Array.isArray(value) ? value : [value])[0]
    const branchValidationFailed = Boolean(error?.data?.errors?.branch_id)
    const serverMessage = error?.data?.message
    if (error?.statusCode === 429) {
      notice.value = 'Слишком много попыток. Подождите минуту и повторите отправку.'
    } else if (error?.statusCode === 422) {
      clearCheckoutKey()
      const validationDetail = validationMessage || serverMessage
      if (branchValidationFailed) {
        try {
          await refreshBranches()
          notice.value = 'Заказ не создан: список филиалов изменился. Проверьте выбранную точку и повторите отправку.'
        } catch {
          notice.value = `Заказ не создан. ${validationDetail || 'Филиал недоступен.'} Не удалось обновить список филиалов; проверьте соединение и обновите раздел.`
        }
      } else {
        notice.value = validationDetail ? `Заказ не создан. ${validationDetail}` : 'Заказ не создан. Проверьте данные и повторите отправку.'
      }
    } else if (validationMessage || serverMessage) {
      notice.value = validationMessage || serverMessage || ''
    } else if (!error?.statusCode || error.statusCode >= 500) {
      notice.value = 'Не удалось получить подтверждение заказа. Свяжитесь с кафе, чтобы уточнить статус перед повторной отправкой.'
    } else {
      notice.value = 'Не удалось отправить заказ. Проверьте телефон, адрес и способ получения.'
    }
  } finally { submitting.value = false }
}

function submitAsNewOrderAttempt() {
  if (!idempotencyConflict.value || submitting.value || branchesUnavailable.value) return
  const key = createIdempotencyKey()
  persistCheckoutKey(key)
  idempotencyConflict.value = false
  void submitOrder()
}

function stopOrderStatusPolling() {
  if (orderStatusInterval !== undefined) window.clearInterval(orderStatusInterval)
  if (orderStatusTimeout !== undefined) window.clearTimeout(orderStatusTimeout)
  orderStatusInterval = undefined
  orderStatusTimeout = undefined
}
function startOrderStatusPolling() {
  stopOrderStatusPolling()
  if (!lastOrder.value || !phone.value.trim()) return
  orderStatusInterval = window.setInterval(() => {
    if (document.visibilityState === 'visible' && !checkingOrder.value) void refreshOrderStatus(true)
  }, 20_000)
  orderStatusTimeout = window.setTimeout(stopOrderStatusPolling, 10 * 60_000)
}
async function refreshOrderStatus(silent = false) {
  if (!lastOrder.value || !phone.value.trim()) return
  if (checkingOrder.value) return
  checkingOrder.value = true
  try {
    const result = await $fetch<{ order: typeof lastOrder.value }>(`${storefrontBase}/orders/${lastOrder.value.id}/status`, {
      method: 'POST',
      body: { customer_phone: phone.value }
    })
    lastOrder.value = result.order
    orderStatusRefreshError.value = false
    persistLastOrder()
    if (result.order.status === 'completed' || result.order.status === 'cancelled') {
      stopOrderStatusPolling()
    } else if (!silent && orderStatusInterval === undefined) {
      startOrderStatusPolling()
    }
  } catch (cause: unknown) {
    orderStatusRefreshError.value = true
    const error = typeof cause === 'object' && cause !== null ? cause as FetchErrorShape : null
    if (!silent) notice.value = error?.statusCode === 404
      ? 'Заказ не найден для этого номера. Проверьте телефон и повторите попытку.'
      : error?.data?.message || 'Не удалось обновить статус заказа.'
  } finally { checkingOrder.value = false }
}
</script>

<template>
  <main v-if="isPlatformHost" class="page-shell platform-home">
    <header class="topbar platform-topbar">
      <a class="brand" href="#top"><span class="brand-mark">Е</span><span>еда</span></a>
      <nav class="desktop-nav"><a href="#features">Возможности</a><a href="#how">Как работает</a><a href="#plans">Тарифы</a></nav>
      <NuxtLink class="platform-login" to="/admin/login">Войти в кабинет <span>↗</span></NuxtLink>
    </header>

    <section id="top" class="platform-hero">
      <div class="platform-hero-copy">
        <span class="eyebrow"><i /> Платформа для ресторанов и кафе</span>
        <h1>Ваше кафе.<br><em>Ваш сайт заказов.</em></h1>
        <p>Запустите собственную витрину доставки на отдельном домене. Меню, филиалы и заказы — в одном кабинете.</p>
        <div class="platform-hero-actions"><NuxtLink class="primary-button" to="/admin/register">Создать кабинет <span>↗</span></NuxtLink><a class="platform-text-link" href="#plans">Посмотреть тарифы</a><NuxtLink class="platform-text-link" to="/admin/login">У меня уже есть кабинет</NuxtLink></div>
        <div class="platform-proof"><span>✓</span> Свой домен <span>✓</span> Свои данные <span>✓</span> Интеграция с iikoCloud</div>
      </div>
      <div class="platform-preview" aria-label="Пример сайта ресторана">
        <div class="platform-browser-bar"><span /><span /><span /><b>kafe.example.ru</b></div>
        <div class="platform-preview-body">
          <div class="platform-preview-nav"><strong><i>К</i> кафе</strong><span>Меню　 Доставка</span><b>Корзина · 0</b></div>
          <div class="platform-preview-hero"><div><small>СВЕЖЕЕ КАЖДЫЙ ДЕНЬ</small><h2>Вкусно.<br>Рядом.</h2><span>Открыть меню　↘</span></div><div class="platform-food-art"><FoodIllustration category="Рамен" /></div></div>
          <div class="platform-preview-menu"><div><small>ПОПУЛЯРНОЕ</small><strong>Выберите любимое</strong></div><FoodIllustration category="Роллы" /><FoodIllustration category="Салаты" /><FoodIllustration category="Десерты" /></div>
        </div>
      </div>
    </section>

    <section id="features" class="platform-section">
      <div class="platform-section-heading"><span class="eyebrow">Всё для своего канала продаж</span><h2>Ваш бренд —<br>ваши правила</h2></div>
      <div class="platform-feature-grid">
        <article><b>01</b><span class="platform-feature-icon">⌂</span><h3>Отдельный сайт ресторана</h3><p>Клиенты заходят прямо на ваш домен — например, kafe.test.local. Без чужих каталогов и комиссий агрегатора.</p></article>
        <article><b>02</b><span class="platform-feature-icon">▤</span><h3>Управление из кабинета</h3><p>Редактируйте меню, цены, филиалы и оформление. Информация о вашем кафе хранится отдельно в базе.</p></article>
        <article><b>03</b><span class="platform-feature-icon">↗</span><h3>Заказы в одном потоке</h3><p>Принимайте заказы на сайте и подключайте iikoCloud, когда будете готовы.</p></article>
      </div>
    </section>

    <section id="how" class="platform-how">
      <div><span class="eyebrow">Простой запуск</span><h2>От кафе до сайта<br>в несколько шагов</h2><p>Подключаем компанию, настраиваем домен и загружаем меню. После этого гости могут оформлять заказы на вашем сайте.</p></div>
      <ol><li><b>01</b><span><strong>Создаём кабинет</strong><small>Компания и доступы для команды</small></span></li><li><b>02</b><span><strong>Подключаем домен</strong><small>Ваш адрес и защищённое соединение</small></span></li><li><b>03</b><span><strong>Запускаем витрину</strong><small>Меню, филиалы и приём заказов</small></span></li></ol>
    </section>

    <section id="plans" class="platform-pricing">
      <div class="platform-section-heading"><span class="eyebrow">Прозрачные условия</span><h2>Тарифы</h2><p>Стоимость и лимиты настраиваются для платформы.</p></div>
      <div v-if="publicPlans.length" class="platform-plan-grid">
        <article v-for="plan in publicPlans" :key="plan.id" class="platform-plan-card"><span class="eyebrow">Для вашего кафе</span><h3>{{ plan.name }}</h3><p class="platform-plan-price">{{ formatPlanAmount(plan.amount, plan.currency) }}</p><p class="platform-plan-period">за {{ plan.duration_days }} дней</p><ul><li>Блюд: {{ plan.max_products ?? 'без ограничений' }}</li><li>Филиалов: {{ plan.max_branches ?? 'без ограничений' }}</li><li>Доменов: {{ plan.max_domains ?? 'без ограничений' }}</li></ul><NuxtLink class="platform-plan-button" to="/admin/register">Создать кабинет <span>→</span></NuxtLink></article>
      </div>
      <p v-else class="platform-plans-empty">Тарифы пока не опубликованы. Условия подключения можно уточнить у администратора платформы.</p>
    </section>

    <footer class="platform-footer"><a class="brand" href="#top"><span class="brand-mark">Е</span><span>еда</span></a><span>Сайты доставки под брендом кафе</span><NuxtLink to="/admin/login">Кабинет платформы ↗</NuxtLink></footer>
  </main>
  <main v-else-if="loading" class="page-shell storefront-state" aria-busy="true"><div class="storefront-state-card" role="status" aria-live="polite"><span class="storefront-state-spinner" aria-hidden="true"></span><p>Загружаем меню кафе…</p></div></main>
  <main v-else-if="storefrontError" class="page-shell storefront-state"><div class="storefront-state-card" role="alert"><span class="storefront-state-icon" aria-hidden="true">!</span><h1>Не удалось открыть меню</h1><p>{{ storefrontError }}</p><button class="primary-button" @click="refreshMenu()">Повторить загрузку</button></div></main>
  <main v-else class="page-shell" :style="{ '--green': tenant.primary_color || undefined, '--cafe-primary': tenant.primary_color || '#fff0df', '--orange': tenant.accent_color || undefined, '--cafe-accent-foreground': accentTextColor(tenant.accent_color), '--cafe-accent-strong': readableAccentColor(tenant.accent_color) }">
    <header class="cafe-site-header">
      <a class="cafe-brand" href="#top">{{ tenant.storefront_name || tenant.name }}</a>
      <div class="cafe-header-meta">
        <div v-if="tenant.opening_hours"><span class="cafe-meta-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3.2 2"/></svg></span><span><small>Время работы</small><strong>{{ tenant.opening_hours }}</strong></span></div>
        <a v-if="tenant.phone" :href="phoneHref" :aria-label="`Позвонить: ${tenant.phone}`"><span class="cafe-meta-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M7.2 3.8 4.5 5.2c-.8.4-1.1 1.4-.8 2.3 2.1 5.8 6.8 10.4 12.6 12.6.9.3 1.9 0 2.3-.8l1.4-2.7-4.2-2.2-1.7 2c-2.8-1.2-4.8-3.2-6-6l2-1.7-2.2-4.2Z"/></svg></span><span><small>Телефон</small><strong>{{ tenant.phone }}</strong></span></a>
        <div v-if="tenant.address"><span class="cafe-meta-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M19 10.2c0 5-7 10.1-7 10.1S5 15.2 5 10.2a7 7 0 1 1 14 0Z"/><circle cx="12" cy="10" r="2.2"/></svg></span><span><small>Адрес</small><strong>{{ tenant.address }}</strong></span></div>
      </div>
      <button v-if="!totalCount" class="cafe-mobile-cart" aria-label="Открыть пустую корзину" @click="openCart">Корзина <span aria-hidden="true">↗</span></button>
    </header>

    <nav class="cafe-category-strip" aria-label="Разделы сайта"><a v-if="!isReferenceDemo" href="#menu">Меню</a><a v-for="section in categoryNavigationSections" :key="section.category" :href="`#category-${section.index}`" :class="{ 'is-active': activeCategory === `category-${section.index}` }" :aria-current="activeCategory === `category-${section.index}` ? 'location' : undefined" @click.prevent="navigateToCategory(section.index)">{{ section.category }}</a><a v-if="!isReferenceDemo" href="#delivery" :class="{ 'is-active': activeCategory === 'delivery' }" :aria-current="activeCategory === 'delivery' ? 'location' : undefined">Доставка и оплата</a><a v-if="!isReferenceDemo && (tenant.about_title || tenant.about_text)" href="#about" :class="{ 'is-active': activeCategory === 'about' }" :aria-current="activeCategory === 'about' ? 'location' : undefined">О кафе</a></nav>

    <div class="cafe-store-layout">
      <aside class="cafe-sidebar-nav"><nav aria-label="Разделы сайта"><a v-for="section in categoryNavigationSections" :key="section.category" :href="`#category-${section.index}`" :class="{ 'is-active': activeCategory === `category-${section.index}` }" :aria-current="activeCategory === `category-${section.index}` ? 'location' : undefined" @click.prevent="navigateToCategory(section.index)">{{ section.category }}</a><a href="#delivery" :class="{ 'is-active': activeCategory === 'delivery' }" :aria-current="activeCategory === 'delivery' ? 'location' : undefined">Доставка и оплата</a><a v-if="tenant.about_title || tenant.about_text" href="#about" :class="{ 'is-active': activeCategory === 'about' }" :aria-current="activeCategory === 'about' ? 'location' : undefined">О кафе</a></nav></aside>

      <div class="cafe-main-column">
        <section id="top" class="cafe-promotions" aria-label="Предложения кафе">
          <a class="cafe-promo-main" href="#menu">
            <div class="cafe-promo-copy"><span v-if="tenant.tagline" class="cafe-banner-tagline">{{ tenant.tagline }}</span><h1>{{ tenant.hero_title || tenant.storefront_name || tenant.name }}</h1><p v-if="tenant.hero_description">{{ tenant.hero_description }}</p><span class="cafe-promo-action">Открыть меню <b>↓</b></span></div><div class="cafe-promo-image"><img v-if="productImageUrl(products[0]) && !failedImageUrls[products[0]!.id]" :src="productImageUrl(products[0])" :alt="products[0]!.name" fetchpriority="high" @error="failedImageUrls[products[0]!.id] = true" /><FoodIllustration v-else :category="products[0]?.category" /></div>
          </a>
          <a class="cafe-promo-delivery" href="#menu">
            <div class="cafe-promo-delivery-copy"><span class="cafe-promo-kicker">Для вашего заказа</span><strong>{{ pickupAvailable && !deliveryAvailable ? 'Самовывоз из филиала' : deliveryEstimate || 'Доставка еды' }}</strong><span v-if="deliveryAvailable && tenant.free_delivery_minimum !== null && tenant.free_delivery_minimum !== undefined">Бесплатно от {{ money(tenant.free_delivery_minimum) }}</span><span v-else>Выберите любимые блюда</span><b>Подробнее <i>↗</i></b></div><div class="cafe-promo-delivery-image"><img v-if="productImageUrl(products[1]) && !failedImageUrls[products[1]!.id]" :src="productImageUrl(products[1])" :alt="products[1]!.name" loading="lazy" @error="failedImageUrls[products[1]!.id] = true" /><FoodIllustration v-else :category="products[1]?.category" /></div>
          </a>
        </section>
        <section v-if="lastOrder" class="cafe-order-status">
          <div class="cafe-order-summary">
            <span>Заказ · {{ lastOrder.id.slice(0, 8) }} · {{ money(lastOrder.total) }}</span>
            <strong>{{ orderStatuses[lastOrder.status] || lastOrder.status }}</strong>
            <small :class="{ 'is-error': lastOrder.sync_status === 'failed' }">{{ orderSyncStatusLabel(lastOrder) }}</small>
            <small v-if="orderStatusRefreshError" class="is-error" role="status">Не удалось обновить статус заказа. Повторите попытку.</small>
          </div>
          <div class="cafe-order-actions">
            <label class="cafe-order-phone">Телефон для проверки<input v-model="phone" type="tel" autocomplete="tel" maxlength="40" placeholder="+7 900 000-00-00" :disabled="checkingOrder" :aria-invalid="phone.trim().length > 0 && !phoneIsValid" :aria-describedby="phone.trim().length > 0 && !phoneIsValid ? 'order-phone-error' : undefined" @input="orderStatusRefreshError = false" /><small v-if="phone.trim().length > 0 && !phoneIsValid" id="order-phone-error" class="checkout-field-error">Введите номер с 7–15 цифрами.</small></label>
            <a v-if="lastOrder.sync_status === 'failed' && phoneHref" :href="phoneHref">Позвонить</a>
            <button :disabled="checkingOrder || !phoneIsValid" @click="() => refreshOrderStatus()">{{ checkingOrder ? 'Проверяем…' : orderStatusRefreshError ? 'Повторить проверку' : 'Обновить статус' }}</button>
          </div>
        </section>

        <section id="menu" class="cafe-menu-section" :class="{ 'is-searching': Boolean(searchQuery.trim()) }">
          <div class="cafe-search cafe-search-wide" role="search" aria-label="Поиск по меню"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4.5 4.5"/></svg></span><input ref="searchInput" v-model="searchQuery" type="text" inputmode="search" enterkeyhint="search" autocomplete="off" aria-label="Поиск по меню" placeholder="Поиск по меню" @keydown.esc.prevent="searchQuery = ''"><button v-if="searchQuery" type="button" aria-label="Очистить поиск" @click="searchQuery = ''; searchInput?.focus()">×</button></div>
          <p v-if="searchResultStatus" class="cafe-search-status" role="status" aria-live="polite">{{ searchResultStatus }}</p>
          <section v-for="section in categorySections" :id="`category-${section.index}`" :key="section.category" class="cafe-category-section">
            <div class="cafe-category-heading"><h2>{{ section.category }}</h2><button v-if="!searchQuery.trim() && section.items.length > categoryDisplayLimit" :aria-expanded="section.expanded" :aria-controls="`category-products-${section.index}`" @click="toggleCategory(section.category)">{{ section.expanded ? 'Свернуть' : 'Показать всё' }}</button></div>
            <div class="cafe-category-carousel" :class="{ 'is-expanded': section.expanded }">
              <button v-if="!section.expanded && section.shown.length > 2" class="cafe-carousel-arrow previous" :aria-label="`Назад: ${section.category}`" @click="scrollCategory(section.index, -1)">‹</button>
              <div :id="`category-products-${section.index}`" class="cafe-product-track">
                <article v-for="product in section.shown" :key="product.id" class="cafe-product-card">
                  <NuxtLink class="cafe-product-art" :to="`/product/${product.id}`" :aria-label="`Открыть страницу блюда ${product.name}`">
                    <span v-if="productBadge(product)" class="cafe-product-badge" :class="{ 'is-spicy': productBadge(product) === 'Острое!!!', 'is-kids': productBadge(product) === 'Понравится детям!', 'is-bestseller': productBadge(product) === 'Бестселлер', 'is-classic': productBadge(product) === 'Неповторимая классика' }">{{ productBadge(product) }}</span>
                    <img v-if="productImageUrl(product) && !failedImageUrls[product.id]" :src="productImageUrl(product)" :alt="product.name" loading="lazy" @error="failedImageUrls[product.id] = true" />
                    <FoodIllustration v-else :category="product.category" />
                  </NuxtLink>
                  <div class="cafe-product-info" :class="{ 'has-description': productDescription(product) }"><h3><NuxtLink class="cafe-product-title" :to="`/product/${product.id}`">{{ product.name }}</NuxtLink></h3><p v-if="product.weight_grams">{{ product.weight_grams }} г</p><span v-if="productDescription(product)" class="cafe-product-description">{{ productDescription(product) }}</span><div class="cafe-product-price"><span class="cafe-product-prices"><strong>{{ money(product.price) }}</strong><del v-if="hasOriginalPrice(product)">{{ money(Number(product.original_price)) }}</del></span><div v-if="cart[product.id]" class="cafe-product-quantity" role="group" :aria-label="`Количество ${product.name} в корзине: ${cart[product.id] ?? 0}`"><button type="button" :aria-label="`Убрать ${product.name}`" @click="change(product.id, -1)">−</button><span aria-live="polite" aria-atomic="true">{{ cart[product.id] ?? 0 }}</span><button type="button" :disabled="(cart[product.id] ?? 0) >= maxProductQuantity" :aria-label="`Добавить ${product.name}`" @click="add(product.id)">+</button></div><button v-else type="button" :aria-label="`Добавить ${product.name} в корзину`" @click="add(product.id)">+</button></div></div>
                </article>
              </div>
              <button v-if="!section.expanded && section.shown.length > 2" class="cafe-carousel-arrow next" :aria-label="`Вперёд: ${section.category}`" @click="scrollCategory(section.index, 1)">›</button>
            </div>
          </section>
          <p v-if="products.length && !visibleProducts.length" class="empty-menu">Ничего не найдено. Попробуйте изменить запрос.</p>
          <p v-if="!products.length" class="empty-menu">Меню пока не заполнено.</p>
        </section>

        <section v-if="!isReferenceDemo" id="delivery" class="cafe-delivery-details"><h2>{{ deliveryAvailable && pickupAvailable ? 'Доставка и самовывоз' : pickupAvailable ? 'Самовывоз' : 'Доставка' }}</h2><p v-if="deliveryAvailable && deliveryEstimate">Ориентировочное время: {{ deliveryEstimate }}</p><p v-if="deliveryAvailable && minimumDeliveryOrderAmount > 0">Минимальная сумма заказа с доставкой: {{ money(minimumDeliveryOrderAmount) }}</p><p v-if="deliveryAvailable && tenant.free_delivery_minimum !== null && tenant.free_delivery_minimum !== undefined">Бесплатная доставка от {{ money(tenant.free_delivery_minimum) }}</p><p v-if="pickupAvailable">Самовывоз из выбранного филиала.</p><p v-if="tenant.opening_hours">Принимаем заказы: {{ tenant.opening_hours }}</p></section>
        <section v-if="!isReferenceDemo && (tenant.about_title || tenant.about_text)" id="about" class="cafe-about-details"><h2>{{ tenant.about_title }}</h2><p>{{ tenant.about_text }}</p></section>
      </div>

      <aside class="cafe-order-sidebar">
        <section class="cafe-cart-widget">
          <h2>Корзина</h2>
          <fieldset v-if="availableFulfillmentTypes.length > 1" class="cafe-fulfillment-picker" :data-options="availableFulfillmentTypes.length">
            <legend>Получение заказа</legend>
            <div class="cafe-fulfillment-options">
              <label v-for="method in availableFulfillmentTypes" :key="method" :class="{ 'is-selected': fulfillmentType === method }">
                <input v-model="fulfillmentType" type="radio" name="sidebar-fulfillment-type" :value="method" :disabled="submitting">
                <span>{{ method === 'pickup' ? 'Самовывоз' : 'Доставка' }}</span>
              </label>
            </div>
          </fieldset>
          <div class="cafe-fulfillment-note">
            <p v-if="fulfillmentType === 'delivery' && checkoutDeliveryEstimate">{{ checkoutDeliveryEstimate }}</p>
            <p v-if="checkoutDeliveryPriceEstimate" class="cafe-delivery-estimate-note">Ориентировочная стоимость доставки не включена в сумму заказа; кафе подтвердит её.</p>
            <p v-if="fulfillmentType === 'delivery' && minimumDeliveryOrderAmount > 0">Минимальный заказ от {{ money(minimumDeliveryOrderAmount) }}</p>
            <p v-if="fulfillmentType === 'delivery' && tenant.free_delivery_minimum !== null && tenant.free_delivery_minimum !== undefined">Бесплатная доставка от {{ money(tenant.free_delivery_minimum) }}</p>
            <p v-if="fulfillmentType === 'pickup' && selectedBranch" class="cafe-pickup-location"><strong>{{ selectedBranch.name }}</strong><span v-if="selectedBranch.address">{{ selectedBranch.address }}</span></p>
            <p v-else-if="fulfillmentType === 'pickup'">Выберите пункт самовывоза при оформлении</p>
          </div>
          <p v-if="!cartItems.length" class="cafe-cart-empty">Здесь пока пусто</p>
          <div v-else class="cafe-cart-widget-items">
            <div v-for="item in cartItems" :key="item.cart_line_id" class="cafe-cart-widget-item">
              <span>{{ item.name }}<small v-if="item.modifier_names.length">{{ item.modifier_names.join(' · ') }}</small></span>
              <div role="group" :aria-label="`Количество ${item.name} в корзине: ${item.quantity}`">
                <button type="button" :disabled="submitting" :aria-label="`Убрать ${item.name}`" @click="changeCartLine(item.cart_line_id, -1)">−</button>
                <b aria-live="polite" aria-atomic="true">{{ item.quantity }}</b>
                <button type="button" :disabled="submitting || item.quantity >= maxProductQuantity" :aria-label="`Добавить ${item.name}`" @click="changeCartLine(item.cart_line_id, 1)">+</button>
              </div>
              <strong>{{ money(item.unit_price * item.quantity) }}</strong>
            </div>
          </div>
          <button class="cafe-checkout-button" type="button" :disabled="submitting || !totalCount" @click="openCart">
            <span class="cafe-checkout-label">Перейти к оформлению</span>
            <span class="cafe-checkout-total">{{ money(total) }}</span>
          </button>
        </section>
      </aside>
    </div>

    <footer class="cafe-site-footer" :class="{ 'is-reference': isReferenceDemo }">
      <template v-if="isReferenceDemo">
        <section class="cafe-footer-order">
          <strong>Способ получения</strong>
          <div v-if="availableFulfillmentTypes.length > 1" class="cafe-footer-fulfillment" role="group" aria-label="Способ получения заказа">
            <button v-for="method in availableFulfillmentTypes" :key="method" type="button" :disabled="submitting" :class="{ 'is-selected': fulfillmentType === method }" :aria-pressed="fulfillmentType === method" @click="fulfillmentType = method">{{ method === 'pickup' ? 'Самовывоз' : 'Доставка' }}</button>
          </div>
          <span v-else-if="availableFulfillmentTypes.length === 1">{{ availableFulfillmentTypes[0] === 'pickup' ? 'Самовывоз' : 'Доставка' }}</span>
          <span v-else>Заказы временно недоступны</span>
          <button v-if="totalCount" type="button" :disabled="submitting || !availableFulfillmentTypes.length" @click="openCart">Указать адрес <b>›</b></button>
          <a v-else href="#menu">Указать адрес <b>›</b></a>
        </section>
        <nav class="cafe-footer-menu" aria-label="Меню в подвале"><strong>Меню</strong><div><a v-for="(category, index) in categories.slice(1)" :key="category" :href="`#category-${index}`">{{ category }}</a></div></nav>
        <section class="cafe-footer-contact"><strong v-if="tenant.address">Адрес</strong><span v-if="tenant.address">{{ tenant.address }}</span><strong v-if="tenant.phone">Телефон</strong><a v-if="tenant.phone" :href="phoneHref">{{ tenant.phone }}</a></section>
        <div class="cafe-footer-bottom"><span>© {{ new Date().getFullYear() }} {{ tenant.storefront_name || tenant.name }}</span></div>
      </template>
      <template v-else><a href="#top">{{ tenant.storefront_name || tenant.name }}</a><span v-if="tenant.address">{{ tenant.address }}</span><a v-if="tenant.phone" :href="phoneHref">{{ tenant.phone }}</a><span>© {{ new Date().getFullYear() }}</span></template>
    </footer>

    <div v-if="showCart" class="modal-backdrop" @click.self="closeCart"><section ref="cartPanel" class="cart-panel" role="dialog" aria-modal="true" aria-labelledby="cart-title" tabindex="-1" @keydown="keepFocusInCart"><div class="cart-head"><div><span class="eyebrow">Ваш выбор</span><h2 id="cart-title">Корзина</h2></div><button class="close-button" aria-label="Закрыть корзину" :disabled="submitting" @click="closeCart">×</button></div><p v-if="cartItems.length && !cartStorageAvailable" class="cart-storage-warning" role="status">Браузер не смог сохранить корзину. Оформите заказ до закрытия страницы, иначе выбранные блюда могут пропасть.</p><template v-if="cartItems.length"><fieldset v-if="availableFulfillmentTypes.length > 1" class="cafe-fulfillment-picker cafe-cart-modal-fulfillment" :data-options="availableFulfillmentTypes.length"><legend>Как получить заказ</legend><div class="cafe-fulfillment-options"><label v-for="method in availableFulfillmentTypes" :key="method" :class="{ 'is-selected': fulfillmentType === method }"><input v-model="fulfillmentType" type="radio" name="modal-fulfillment-type" :value="method" :disabled="submitting"><span>{{ method === 'pickup' ? 'Самовывоз' : 'Доставка' }}</span></label></div></fieldset><div class="cafe-fulfillment-note cafe-cart-modal-note"><p v-if="fulfillmentType === 'delivery' && checkoutDeliveryEstimate">{{ checkoutDeliveryEstimate }}</p><p v-if="checkoutDeliveryPriceEstimate" class="cafe-delivery-estimate-note">Ориентировочная стоимость доставки не включена в сумму заказа; кафе подтвердит её.</p><p v-if="fulfillmentType === 'delivery' && minimumDeliveryOrderAmount > 0">Минимальный заказ от {{ money(minimumDeliveryOrderAmount) }}</p><p v-if="fulfillmentType === 'delivery' && tenant.free_delivery_minimum !== null && tenant.free_delivery_minimum !== undefined">Бесплатная доставка от {{ money(tenant.free_delivery_minimum) }}</p><p v-if="fulfillmentType === 'pickup' && selectedBranch" class="cafe-pickup-location"><strong>{{ selectedBranch.name }}</strong><span v-if="selectedBranch.address">{{ selectedBranch.address }}</span></p><p v-else-if="fulfillmentType === 'pickup'">Выберите пункт самовывоза при оформлении</p></div></template><div v-if="!cartItems.length" class="empty-cart">Пока пусто. Добавьте что-нибудь вкусное из меню.</div><div v-else class="cart-lines"><div v-for="item in cartItems" :key="item.cart_line_id" class="cart-line"><img v-if="productImageUrl(item) && !failedImageUrls[item.id]" class="line-product-image" :src="productImageUrl(item)" :alt="item.name" loading="lazy" @error="failedImageUrls[item.id] = true" /><FoodIllustration v-else class="line-food-artwork" :category="item.category" /><div class="line-name"><strong>{{ item.name }}</strong><small v-if="item.modifier_names.length" class="cart-line-modifiers">{{ item.modifier_names.join(' · ') }}</small><span>{{ money(item.unit_price * item.quantity) }}<del v-if="hasOriginalPrice(item)">{{ money(Number(item.original_price) * item.quantity) }}</del></span></div><div class="quantity"><button :disabled="submitting" :aria-label="`Уменьшить количество ${item.name}`" @click="changeCartLine(item.cart_line_id, -1)">−</button><b aria-live="polite" aria-atomic="true">{{ item.quantity }}</b><button :disabled="submitting || item.quantity >= maxProductQuantity" :aria-label="`Увеличить количество ${item.name}`" @click="changeCartLine(item.cart_line_id, 1)">+</button></div></div><div class="cart-total"><span>Итого</span><strong>{{ money(total) }}</strong></div><form class="checkout" :aria-busy="submitting" @submit.prevent="submitOrder">
        <div v-if="branchOptions.length === 1" class="checkout-branch-summary" :aria-label="fulfillmentType === 'pickup' ? 'Пункт самовывоза' : 'Филиал доставки'"><small>{{ fulfillmentType === 'pickup' ? 'Пункт самовывоза' : 'Филиал доставки' }}</small><strong>{{ branchOptions[0]!.name }}</strong><span v-if="branchOptions[0]!.address">{{ branchOptions[0]!.address }}</span></div>
        <label v-else-if="branchOptions.length > 1">{{ fulfillmentType === 'pickup' ? 'Филиал самовывоза' : 'Филиал доставки' }}<select v-model="selectedBranchId" required :disabled="submitting"><option :value="null" disabled>Выберите филиал</option><option v-for="branch in branchOptions" :key="branch.id" :value="branch.id">{{ branch.name }}</option></select><small v-if="selectedBranch?.address" class="checkout-selected-branch-address">{{ selectedBranch.address }}</small></label>
        <p v-if="fulfillmentType === 'delivery' && minimumDeliveryOrderAmount > 0" class="checkout-minimum-message">{{ deliveryMinimumReached ? `Минимальная сумма заказа ${money(minimumDeliveryOrderAmount)} достигнута.` : `Добавьте ещё ${money(deliveryMinimumRemaining)} до минимальной суммы ${money(minimumDeliveryOrderAmount)}.` }}</p>
        <label>Телефон<input ref="checkoutPhoneInput" v-model="phone" required type="tel" autocomplete="tel" maxlength="40" :disabled="submitting" placeholder="+7 900 000-00-00" :aria-invalid="phone.length > 0 && !phoneIsValid" :aria-describedby="phone.length > 0 && !phoneIsValid ? 'checkout-phone-error' : undefined"><small v-if="phone.length > 0 && !phoneIsValid" id="checkout-phone-error" class="checkout-field-error">Введите номер с 7–15 цифрами.</small></label>
        <LazyDeliveryAddressPicker
          v-if="availableFulfillmentTypes.length"
          v-model="address"
          v-model:coordinates="deliveryCoordinates"
          v-model:zone-estimate="deliveryZoneEstimate"
          v-model:fulfillment-type="fulfillmentType"
          v-model:selected-branch-id="selectedBranchId"
          :details-storage-key="deliveryAddressDetailsStorageKey"
          :tenant-slug="tenant.slug || tenantSlug"
          :fulfillment-types="availableFulfillmentTypes"
          :branches="branchOptions"
          :location-query="selectedBranch?.address || tenant.address"
          :delivery-zones="tenant.delivery_zones"
          :open-request="addressPickerOpenRequest"
          :disabled="submitting"
          @delivery-error="showStorefrontToast($event)"
        />
        <p v-if="branchesStatus === 'pending'" class="checkout-branch-message" role="status">Загружаем список филиалов…</p>
        <div v-else-if="branchesStatus === 'error'" class="checkout-branch-error" role="alert"><p>Не удалось загрузить список филиалов. Заказ не отправлен, пока мы не подтвердим, в какой филиал его направить.</p><button type="button" @click="refreshBranches()">Повторить загрузку</button></div>
        <p v-if="!availableFulfillmentTypes.length" class="storefront-state">Заказы временно недоступны.</p>
        <div v-if="idempotencyConflict" class="checkout-idempotency-warning" role="alert"><p>Предыдущая отправка могла создать заказ. Свяжитесь с кафе и уточните статус, чтобы не оформить дубликат. Если кафе подтвердит, что заказа нет, можно отправить его заново.</p><a v-if="phoneHref" :href="phoneHref">Позвонить в кафе</a></div>
        <button v-if="!idempotencyConflict" class="primary-button full" :disabled="submitting || branchesUnavailable || !availableFulfillmentTypes.length || !deliveryMinimumReached || (branchOptions.length > 1 && selectedBranchId === null) || (fulfillmentType === 'pickup' && !selectedBranchId)">{{ submitting ? 'Отправляем…' : 'Оформить заказ' }} <span>→</span></button>
        <button v-if="idempotencyConflict" type="button" class="checkout-new-attempt-button" :disabled="submitting || branchesUnavailable || !availableFulfillmentTypes.length || !deliveryMinimumReached || (branchOptions.length > 1 && selectedBranchId === null) || (fulfillmentType === 'pickup' && !selectedBranchId)" @click="submitAsNewOrderAttempt">Я проверил: заказ не создан — отправить заново</button>
      </form></div></section></div>
    <Transition name="storefront-toast"><div v-if="notice" :key="toastVersion" class="storefront-toast" role="status" aria-live="polite"><span>{{ notice }}</span><button type="button" aria-label="Скрыть сообщение" @click="dismissStorefrontToast">×</button><span :key="`progress-${toastVersion}`" class="storefront-toast-progress" aria-hidden="true" /></div></Transition>
    <button v-if="totalCount && !showCart" class="mobile-cart" @click="openCart">Корзина · {{ totalCount }} <strong>{{ money(total) }}</strong></button>
  </main>
</template>
