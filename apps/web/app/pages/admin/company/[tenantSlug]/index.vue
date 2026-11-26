<script setup lang="ts">
import type { DeliveryZoneProperties } from '../../../../types/delivery-zone'
import { deliveryZoneMetadataError, hasOversizedDeliveryZoneRing, MAX_DELIVERY_ZONE_RINGS, MAX_DELIVERY_ZONE_TOTAL_VERTICES, MAX_DELIVERY_ZONE_VERTICES, validDeliveryZoneRings } from '../../../../utils/delivery-zones'

import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'
import type { AdminProduct, AdminProductListResponse, AdminProductResponse } from '~/types/admin-product'
import type { AdminOrder, AdminOrderListResponse, AdminOrderStatus } from '~/types/admin-order'
import type { AdminBillingPayment, AdminBillingPlan, AdminBillingResponse, AdminBranch, AdminDashboardResponse, AdminDomainDns, AdminMobileBuild, AdminMobileBuildsResponse, AdminPaymentResult, AdminTeamInvitation, AdminTeamMember, AdminTenantDomain } from '~/types/admin-company'
import { getAdminErrorMessage } from '~/utils/admin-error'
import { formatCalendarDate } from '~/utils/calendar-date'

definePageMeta({
  key: route => String(route.params.tenantSlug),
})

const route = useRoute()
const router = useRouter()
const { user, token, initialize, request, download, logout } = useAdminApi()
const tenantSlug = computed(() => String(route.params.tenantSlug))
const base = computed(() => `/tenant/${encodeURIComponent(tenantSlug.value)}`)
const adminTabIds = ['overview', 'orders', 'products', 'branches', 'domains', 'team', 'delivery_zones', 'settings', 'mobile'] as const
type AdminTab = typeof adminTabIds[number]
function isAdminTab(value: unknown): value is AdminTab { return typeof value === 'string' && adminTabIds.includes(value as AdminTab) }
function queryString(value: unknown): string { return typeof value === 'string' ? value : '' }
function queryPage(value: unknown): number {
  const parsed = Number(queryString(value))
  return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : 1
}
function ordersBrowserTimezone(): string {
  try { return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC' } catch { return 'UTC' }
}
const tab = ref<AdminTab>(isAdminTab(route.query.tab) ? route.query.tab : 'overview')
const error = ref('')
const notice = ref('')
const busy = ref(false)
const loadingTab = ref(false)
const tabLoadFailed = ref(false)
let tabLoadSequence = 0
const stats = ref<AdminDashboardResponse['stats'] | null>(null)
const subscription = ref<AdminDashboardResponse['subscription'] | null>(null)
const subscriptionCalendarDate = ref('')
const billingLoadFailed = ref(false)
const billingPlans = ref<AdminBillingPlan[]>([])
const billingPayments = ref<AdminBillingPayment[]>([])
const autoRenewAvailable = ref(false)
const autoRenewNeedsConsent = ref(false)
const autoRenewPlanId = ref<number | null>(null)
const cancelingAutoRenew = ref(false)
const subscriptionDaysRemaining = computed(() => {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(subscription.value?.ends_on || ''))
  if (!match) return null
  const [, year, month, day] = match
  const dateMatch = /^(\d{4})-(\d{2})-(\d{2})$/.exec(subscriptionCalendarDate.value)
  if (!dateMatch) return null
  const expiry = Date.UTC(Number(year), Number(month) - 1, Number(day))
  const expiryDate = new Date(expiry)
  if (expiryDate.getUTCFullYear() !== Number(year) || expiryDate.getUTCMonth() !== Number(month) - 1 || expiryDate.getUTCDate() !== Number(day)) return null
  const today = Date.UTC(Number(dateMatch[1]), Number(dateMatch[2]) - 1, Number(dateMatch[3]))
  const todayDate = new Date(today)
  if (todayDate.getUTCFullYear() !== Number(dateMatch[1]) || todayDate.getUTCMonth() !== Number(dateMatch[2]) - 1 || todayDate.getUTCDate() !== Number(dateMatch[3])) return null
  return Math.round((expiry - today) / 86_400_000)
})
const checkingOutPlanId = ref<number | null>(null)
const refreshingPayment = ref(false)
const companyName = ref('')
const products = ref<AdminProduct[]>([])
const failedImageUrls = reactive<Record<number, boolean>>({})
const updatingProductId = ref<number | null>(null)
const deletingProductId = ref<number | null>(null)
const productQuery = ref('')
const productAvailability = ref('all')
const productCategories = computed(() => [...new Set(products.value.map(product => product.category.trim()).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'ru')))
const filteredProducts = computed(() => {
  const query = productQuery.value.trim().toLocaleLowerCase('ru')
  return products.value.filter((product) => {
    const matchesQuery = !query || `${product.name} ${product.category} ${product.iiko_product_id || ''}`.toLocaleLowerCase('ru').includes(query)
    const matchesAvailability = productAvailability.value === 'all'
      || (productAvailability.value === 'available' && product.is_available)
      || (productAvailability.value === 'unavailable' && !product.is_available)
    return matchesQuery && matchesAvailability
  })
})
const orders = ref<AdminOrder[]>([])
const orderSearch = ref('')
const orderStatusFilter = ref(queryString(route.query.order_status))
const orderBranchFilter = ref(queryString(route.query.order_branch))
const orderFromDate = ref(queryString(route.query.order_from))
const orderToDate = ref(queryString(route.query.order_to))
const hasOrderFilters = computed(() => Boolean(orderSearch.value.trim() || orderStatusFilter.value || orderBranchFilter.value || orderFromDate.value || orderToDate.value))
const appliedOrderFilters = ref({
  search: '',
  status: orderStatusFilter.value,
  branch: orderBranchFilter.value,
  fromDate: orderFromDate.value,
  toDate: orderToDate.value,
})
const orderFiltersDirty = computed(() => orderSearch.value.trim() !== appliedOrderFilters.value.search
  || orderStatusFilter.value !== appliedOrderFilters.value.status
  || orderBranchFilter.value !== appliedOrderFilters.value.branch
  || orderFromDate.value !== appliedOrderFilters.value.fromDate
  || orderToDate.value !== appliedOrderFilters.value.toDate)
const orderBranches = ref<Array<{ id: number; name: string }>>([])
const orderPage = ref(queryPage(route.query.order_page))
const orderLastPage = ref(1)
const orderTotal = ref(0)
const orderRangeLabel = computed(() => {
  if (orderTotal.value === 0) return 'Показано 0 заказов'
  const first = (orderPage.value - 1) * 25 + 1
  const last = Math.min(orderTotal.value, first + orders.value.length - 1)
  return `Показано ${first}–${last} из ${orderTotal.value}`
})
const loadingOrders = ref(false)
const orderLoadError = ref('')
const lastOrdersUpdatedAt = ref('')
const orderRefreshError = ref('')
let ordersRequestSequence = 0
let orderRefreshInterval: number | undefined
let mobileBuildRefreshInterval: number | undefined
const exportingOrders = ref(false)
const copyingOrderId = ref<number | null>(null)
const updatingOrderId = ref<number | null>(null)
const retryingOrderId = ref<number | null>(null)
const orderActionConfirmation = ref<
  | { kind: 'retry'; order: AdminOrder }
  | { kind: 'cancel'; order: AdminOrder }
  | { kind: 'confirm'; title: string; description: string; confirmLabel: string; run: () => Promise<void> }
  | null
>(null)
const retryDuplicateRiskAccepted = ref(false)
const orderActionDialog = ref<HTMLElement | null>(null)
const retryDuplicateRiskCheckbox = ref<HTMLInputElement | null>(null)
let orderActionOpener: HTMLElement | null = null
const branches = ref<AdminBranch[]>([])
const removingBranchId = ref<number | null>(null)
const domains = ref<AdminTenantDomain[]>([])
const domainTargetConfigured = ref(false)
const domainTargetStatusLoaded = ref(false)
const domainActionId = ref<number | null>(null)
const domainActionKind = ref<'verify' | 'instructions' | 'remove' | null>(null)
const members = ref<AdminTeamMember[]>([])
const mobileBuilds = ref<AdminMobileBuild[]>([])
const mobileArtifactRetentionDays = ref<number | null>(null)
const releaseBuildAvailable = ref(false)
const iosReleaseBuildAvailable = ref(false)
const queueingMobileBuild = ref(false)
const refreshingMobileBuilds = ref(false)
const mobileBuildRefreshError = ref('')
const invitations = ref<AdminTeamInvitation[]>([])
const teamActionKey = ref<string | null>(null)
const memberRoleForms = reactive<Record<number, 'admin' | 'operator'>>({})
const invitationUrl = ref('')
const inviteForm = reactive({ email: '', role: 'operator' })
const domainDns = ref<AdminDomainDns | null>(null)
const domainInput = ref('')
const branchForm = reactive({ id: 0, name: '', address: '', is_active: true, iiko_terminal_group_id: '' })
const branchFormSnapshot = ref(JSON.stringify(branchForm))
const branchFormDirty = computed(() => JSON.stringify(branchForm) !== branchFormSnapshot.value)
const branchFormElement = ref<HTMLFormElement | null>(null)
const branchError = ref('')
const branchNotice = ref('')
watch(branchForm, () => {
  branchError.value = ''
  branchNotice.value = ''
}, { deep: true, flush: 'sync' })
const domainFormDirty = computed(() => Boolean(domainInput.value.trim()))
const invitationFormDirty = computed(() => Boolean(inviteForm.email.trim()))
const settings = reactive({ mobile_app_id: '', mobile_app_name: '', storefront_name: '', tagline: '', hero_title: '', hero_description: '', phone: '', address: '', accepts_delivery: true, accepts_pickup: false, primary_color: '#fff0df', accent_color: '#f08300', delivery_min_minutes: '', delivery_max_minutes: '', free_delivery_minimum: '', minimum_delivery_order_amount: '', opening_hours: '', about_title: '', about_text: '', pos_adapter: 'fake', iiko_api_key: '', iiko_api_key_configured: false, iiko_server_credentials_configured: false, iiko_organization_id: '', iiko_terminal_group_id: '', iiko_external_menu_id: '', iiko_price_category_id: '', iiko_webhook_configured: false, iiko_webhook_endpoint_available: false })
const savedSettingsSnapshot = ref<string | null>(null)
const settingsLoaded = ref(false)
const settingsDirty = computed(() => savedSettingsSnapshot.value !== null && savedSettingsSnapshot.value !== JSON.stringify(settings))
const iikoWebhookActionHint = computed(() => {
  if (settingsDirty.value) return 'Сначала сохраните изменения настроек.'
  if (!settings.iiko_api_key_configured) return 'Сначала укажите и сохраните API-ключ iiko.'
  if (!settings.iiko_organization_id) return 'Сначала выберите и сохраните организацию iiko.'
  if (!settings.iiko_webhook_endpoint_available) return 'Администратору платформы: задайте публичный HTTPS IIKO_WEBHOOK_URL на сервере.'
  return ''
})
const iikoMenuSyncActionHint = computed(() => {
  if (settingsDirty.value) return 'Сначала сохраните изменения настроек.'
  if (!settings.iiko_api_key_configured) return 'Сначала укажите и сохраните API-ключ iiko.'
  if (!settings.iiko_organization_id) return 'Сначала выберите и сохраните организацию iiko.'
  if (!settings.iiko_external_menu_id) return 'Сначала выберите External menu и сохраните настройки.'
  return ''
})
const emptyDeliveryZones = '{\n  "type": "FeatureCollection",\n  "features": []\n}'
const deliveryZonesJson = ref(emptyDeliveryZones)
const savedDeliveryZonesJson = ref(emptyDeliveryZones)
const deliveryZonesLoaded = ref(false)
const deliveryZonesSaving = ref(false)
const deliveryZonesDirty = computed(() => deliveryZonesLoaded.value && deliveryZonesJson.value !== savedDeliveryZonesJson.value)
const deliveryZoneCount = computed(() => {
  try {
    const parsed: unknown = JSON.parse(deliveryZonesJson.value)
    return parsed && typeof parsed === 'object' && 'features' in parsed && Array.isArray(parsed.features) ? parsed.features.length : 0
  } catch { return 0 }
})
const deliveryZonesMetadataError = computed(() => {
  let parsed: unknown
  try {
    parsed = JSON.parse(deliveryZonesJson.value)
  } catch {
    return 'Проверьте синтаксис GeoJSON. Например: лишняя запятая или незакрытая скобка.'
  }
  if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed) || !('type' in parsed) || parsed.type !== 'FeatureCollection' || !('features' in parsed) || !Array.isArray(parsed.features)) {
    return 'Зоны должны быть GeoJSON FeatureCollection со списком features.'
  }
  if (parsed.features.length > 20) return 'Можно сохранить не более 20 зон.'
  for (let index = 0; index < parsed.features.length; index += 1) {
    const feature: unknown = parsed.features[index]
    if (!feature || typeof feature !== 'object' || Array.isArray(feature) || !('type' in feature) || feature.type !== 'Feature' || !('geometry' in feature)) {
      return `Зона ${index + 1}: ожидается GeoJSON Feature.`
    }
    const geometry = feature.geometry
    if (geometry && typeof geometry === 'object' && !Array.isArray(geometry) && 'coordinates' in geometry && hasOversizedDeliveryZoneRing(geometry.coordinates)) {
      return `Зона ${index + 1}: каждый контур может содержать не более ${MAX_DELIVERY_ZONE_VERTICES} вершин.`
    }
    if (!geometry || typeof geometry !== 'object' || Array.isArray(geometry) || !('type' in geometry) || geometry.type !== 'Polygon' || !('coordinates' in geometry) || !Array.isArray(geometry.coordinates)) {
      return `Зона ${index + 1}: контур должен быть Polygon с замкнутыми кольцами минимум из трёх точек.`
    }
    const rings = geometry.coordinates
    if (rings.length > MAX_DELIVERY_ZONE_RINGS) return `Зона ${index + 1}: не более ${MAX_DELIVERY_ZONE_RINGS - 1} внутренних контуров.`
    if (hasOversizedDeliveryZoneRing(rings)) return `Зона ${index + 1}: каждый контур может содержать не более ${MAX_DELIVERY_ZONE_VERTICES} вершин.`
    if (rings.some(ring => !Array.isArray(ring) || !validDeliveryZoneRings([ring]))) return `Зона ${index + 1}: контур должен быть замкнутым и иметь корректные координаты.`
    const totalVertices = rings.reduce((total, ring) => total + (Array.isArray(ring) ? ring.length - 1 : 0), 0)
    if (totalVertices > MAX_DELIVERY_ZONE_TOTAL_VERTICES) return `Зона ${index + 1}: все контуры вместе могут содержать не более ${MAX_DELIVERY_ZONE_TOTAL_VERTICES} вершин.`
    if (!validDeliveryZoneRings(rings)) return `Зона ${index + 1}: внутренние контуры должны быть внутри внешнего и не пересекаться.`
    const featureRecord = feature as Record<string, unknown>
    if ('properties' in featureRecord && featureRecord.properties !== null && (typeof featureRecord.properties !== 'object' || Array.isArray(featureRecord.properties))) {
      return `Зона ${index + 1}: параметры зоны должны быть объектом.`
    }
    if (featureRecord.properties && typeof featureRecord.properties === 'object') {
      const errorMessage = deliveryZoneMetadataError(featureRecord.properties as DeliveryZoneProperties)
      if (errorMessage) return `Зона ${index + 1}: ${errorMessage}`
    }
  }
  return null
})
const settingsFulfillmentValid = computed(() => settings.accepts_delivery || settings.accepts_pickup)
const hasUnsavedDrafts = computed(() => settingsDirty.value || deliveryZonesDirty.value || branchFormDirty.value || domainFormDirty.value || invitationFormDirty.value || members.value.some(member => member.role !== 'owner' && memberRoleForms[member.id] !== member.role))
let allowDraftRouteLeave = false
const iikoOrganizations = ref<Array<{ id: string; name: string }>>([])
const iikoTerminalGroups = ref<Array<{ id: string; name: string; organization_id: string; is_active: boolean }>>([])
const iikoMenus = ref<Array<{ id: string; name: string; organization_id: string; price_categories: Array<{ id: string; name: string }> }>>([])
const testingIiko = ref(false)
const syncingIikoMenu = ref(false)
const iikoTerminalGroupOptions = computed(() => iikoTerminalGroups.value.filter(group => group.organization_id === settings.iiko_organization_id && group.is_active))
const iikoMenuOptions = computed(() => iikoMenus.value.filter(menu => menu.organization_id === settings.iiko_organization_id))
const iikoPriceCategoryOptions = computed(() => iikoMenuOptions.value.find(menu => menu.id === settings.iiko_external_menu_id)?.price_categories || [])
const statuses: Record<AdminOrderStatus, string> = { new: 'Новый', accepted: 'Принят', cooking: 'Готовится', ready: 'Готов', delivering: 'В доставке', completed: 'Завершён', cancelled: 'Отменён' }
const mobileBuildStatusLabels: Record<AdminMobileBuild['status'], string> = { queued: 'В очереди', preparing: 'Подготовка', building: 'Сборка', succeeded: 'Готово', failed: 'Ошибка сборки', expired: 'Истёк срок хранения' }
function mobileArtifactExpirationLabel(build: AdminMobileBuild): string {
  if (!build.artifact_expires_at) return ''
  const expiration = new Date(build.artifact_expires_at)
  return Number.isNaN(expiration.getTime()) ? '' : `Срок хранения до ${expiration.toLocaleDateString('ru-RU')}`
}
const nextStatuses: Record<AdminOrderStatus, AdminOrderStatus[]> = { new: ['accepted', 'cancelled'], accepted: ['cooking', 'cancelled'], cooking: ['ready', 'cancelled'], ready: ['delivering', 'completed', 'cancelled'], delivering: ['completed', 'cancelled'], completed: [], cancelled: [] }
const allTabs = [{ id: 'overview', label: 'Обзор' }, { id: 'orders', label: 'Заказы' }, { id: 'products', label: 'Меню' }, { id: 'branches', label: 'Филиалы' }, { id: 'domains', label: 'Домены' }, { id: 'team', label: 'Команда' }, { id: 'delivery_zones', label: 'Зоны доставки' }, { id: 'settings', label: 'Настройки' }, { id: 'mobile', label: 'Приложение' }]
const currentRole = computed(() => user.value?.companies?.find(c => c.slug === tenantSlug.value)?.role || '')
const tabs = computed(() => currentRole.value === 'operator' ? allTabs.filter(item => item.id === 'orders') : allTabs)

function fail(e: unknown) {
  const message = e instanceof Error
    ? e.message
    : e !== null && typeof e === 'object' && 'message' in e && typeof e.message === 'string'
      ? e.message
      : 'Произошла ошибка'
  error.value = message
  notice.value = ''
}
function subscriptionStatusLabel(status?: string | null) { return status === 'trialing' ? 'Пробный период' : status === 'active' ? 'Активен' : status === 'suspended' ? 'Приостановлен' : status === 'cancelled' ? 'Отменён' : 'Не назначен' }
async function loadOverview() {
  const [dashboardResult, billingResult] = await Promise.allSettled([
    request<AdminDashboardResponse>(`${base.value}?timezone=${encodeURIComponent(ordersBrowserTimezone())}`),
    request<AdminBillingResponse>(base.value + '/billing')
  ])
  if (dashboardResult.status === 'fulfilled') {
    const result = dashboardResult.value
    stats.value = result.stats; subscription.value = result.subscription; subscriptionCalendarDate.value = result.access_as_of_date; companyName.value = result.company.name
  }
  if (billingResult.status === 'fulfilled') {
    billingLoadFailed.value = false
    billingPlans.value = billingResult.value.plans
    billingPayments.value = billingResult.value.payments
    autoRenewAvailable.value = billingResult.value.auto_renew_available
    autoRenewNeedsConsent.value = billingResult.value.auto_renew_needs_consent
    if (billingResult.value.subscription) {
      if (dashboardResult.status === 'rejected' || !subscription.value) subscription.value = billingResult.value.subscription
      else Object.assign(subscription.value, { auto_renew_enabled: billingResult.value.subscription.auto_renew_enabled })
    }
  } else {
    billingLoadFailed.value = true
    throw billingResult.reason
  }
  if (dashboardResult.status === 'rejected') throw dashboardResult.reason
}
async function loadBilling() {
  try {
    const result = await request<AdminBillingResponse>(base.value + '/billing')
    billingLoadFailed.value = false
    billingPlans.value = result.plans; billingPayments.value = result.payments
    autoRenewAvailable.value = result.auto_renew_available
    autoRenewNeedsConsent.value = result.auto_renew_needs_consent
    if (result.subscription) {
      if (!subscription.value) subscription.value = result.subscription
      else Object.assign(subscription.value, { auto_renew_enabled: result.subscription.auto_renew_enabled })
    }
  } catch (e: unknown) {
    billingLoadFailed.value = true
    throw e
  }
}
async function checkoutPlan(plan: AdminBillingPlan) {
  checkingOutPlanId.value = plan.id; error.value = ''; notice.value = ''
  try {
    const result = await request<{ payment: AdminPaymentResult }>(base.value + '/billing/plans/' + plan.id + '/checkout', { method: 'POST', body: { auto_renew: autoRenewPlanId.value === plan.id } })
    if (result.payment.status === 'succeeded') {
      notice.value = result.payment.auto_renew_requested ? 'Тариф активирован. Автопродление подключено, если платёжный сервис подтвердил сохранение способа оплаты.' : 'Тариф активирован.'
      await loadOverview()
    } else if (result.payment.confirmation_url) {
      window.location.assign(result.payment.confirmation_url)
    } else {
      notice.value = 'Платёж создан. Обновите его статус через несколько секунд.'
      await loadBilling()
    }
  } catch (e: unknown) { fail(e) } finally { checkingOutPlanId.value = null }
}
async function refreshReturnedPayment() {
  const paymentId = String(route.query.billing_payment || '')
  if (!/^\d+$/.test(paymentId)) return
  refreshingPayment.value = true
  try {
    const result = await request<{ payment: AdminPaymentResult }>(base.value + '/billing/payments/' + paymentId)
    if (result.payment.status === 'succeeded') notice.value = result.payment.auto_renew_requested ? 'Оплата подтверждена. Проверяем состояние автопродления ниже.' : 'Оплата подтверждена, доступ продлён.'
    else if (result.payment.status === 'canceled') notice.value = 'Платёж отменён. Вы можете выбрать тариф и повторить оплату.'
    else notice.value = 'Платёж ещё обрабатывается. Обновите статус чуть позже.'
    await loadBilling()
    if (result.payment.status === 'succeeded') {
      try {
        const dashboard = await request<AdminDashboardResponse>(`${base.value}?timezone=${encodeURIComponent(ordersBrowserTimezone())}`)
        subscription.value = dashboard.subscription
        subscriptionCalendarDate.value = dashboard.access_as_of_date
      } catch (e: unknown) {
        error.value = getAdminErrorMessage(e, 'Оплата подтверждена, но не удалось обновить сводку тарифа. Нажмите «Обновить» и проверьте срок доступа.')
      }
    }
  } catch (e: unknown) { fail(e) } finally { refreshingPayment.value = false }
}
async function cancelAutoRenew() {
  cancelingAutoRenew.value = true; error.value = ''; notice.value = ''
  try {
    const result = await request<{ message: string }>(base.value + '/billing/auto-renew', { method: 'DELETE' })
    notice.value = result.message
    await loadBilling()
  } catch (e: unknown) { fail(e) } finally { cancelingAutoRenew.value = false }
}
function planQuota(used: number, maximum: number | null | undefined) { return maximum == null ? `${used} / без лимита` : `${used} / ${maximum}` }
function isCurrentTabLoad(expectedTab: AdminTab, sequence: number) {
  return tab.value === expectedTab && tabLoadSequence === sequence
}
async function loadProducts(sequence = tabLoadSequence) {
  try {
    const result = await request<AdminProductListResponse>(`${base.value}/products`)
    if (!isCurrentTabLoad('products', sequence)) return
    products.value = result.products
    tabLoadFailed.value = false
  } catch (e: unknown) {
    if (isCurrentTabLoad('products', sequence)) tabLoadFailed.value = true
    throw e
  }
}
async function loadBranches(sequence = tabLoadSequence) {
  try {
    const result = await request<{ branches: AdminBranch[] }>(`${base.value}/branches`)
    if (!isCurrentTabLoad('branches', sequence)) return
    branches.value = result.branches
    tabLoadFailed.value = false
  } catch (e: unknown) {
    if (isCurrentTabLoad('branches', sequence)) tabLoadFailed.value = true
    throw e
  }
}
async function loadOrders(page = orderPage.value, silent = false) {
  if (tab.value !== 'orders') return
  const requestSequence = ++ordersRequestSequence
  const tabSequence = tabLoadSequence
  const filters = {
    search: orderSearch.value.trim(),
    status: orderStatusFilter.value,
    branch: orderBranchFilter.value,
    fromDate: orderFromDate.value,
    toDate: orderToDate.value,
  }
  loadingOrders.value = true
  if (!silent && isCurrentTabLoad('orders', tabSequence)) {
    tabLoadFailed.value = false
    orderLoadError.value = ''
  }
  try {
    const params: Record<string, string> = { per_page: '25', page: String(page) }
    if (filters.search) params.search = filters.search
    if (filters.status) params.status = filters.status
    if (filters.branch) params.branch_id = filters.branch
    if (filters.fromDate) params.from_date = filters.fromDate
    if (filters.toDate) params.to_date = filters.toDate
    if (filters.fromDate || filters.toDate) params.timezone = ordersBrowserTimezone()
    const result = await request<AdminOrderListResponse>(`${base.value}/orders/search`, { method: 'POST', body: params })
    if (requestSequence !== ordersRequestSequence || !isCurrentTabLoad('orders', tabSequence)) return
    const canAnnounceIncomingOrders = silent && page === 1 && !filters.search && !filters.status && !filters.branch && !filters.fromDate && !filters.toDate
    if (canAnnounceIncomingOrders) {
      const visibleOrderIds = new Set(orders.value.map(order => order.id))
      const incomingCount = result.data.filter(order => !visibleOrderIds.has(order.id)).length
      if (incomingCount > 0) notice.value = incomingCount === 1 ? 'Поступил новый заказ. Список заказов обновлён.' : `Поступили новые заказы: ${incomingCount}. Список заказов обновлён.`
    }
    orders.value = result.data
    appliedOrderFilters.value = filters
    orderPage.value = result.current_page
    orderLastPage.value = result.last_page
    orderTotal.value = result.total
    if (queryPage(route.query.order_page) !== result.current_page) {
      const query = { ...route.query }
      if (result.current_page > 1) query.order_page = String(result.current_page)
      else delete query.order_page
      void router.replace({ query })
    }
    lastOrdersUpdatedAt.value = new Date().toLocaleTimeString('ru-RU')
    orderLoadError.value = ''
    orderRefreshError.value = ''
  } catch (e: unknown) {
    if (requestSequence === ordersRequestSequence && isCurrentTabLoad('orders', tabSequence)) {
      if (silent) {
        orderRefreshError.value = getAdminErrorMessage(e, 'Не удалось автоматически обновить заказы.')
      } else {
        tabLoadFailed.value = true
        orderLoadError.value = getAdminErrorMessage(e, 'Не удалось загрузить заказы.')
        fail(e)
      }
    }
  } finally {
    if (requestSequence === ordersRequestSequence && isCurrentTabLoad('orders', tabSequence)) loadingOrders.value = false
  }
}
function stopOrderPolling() {
  if (orderRefreshInterval !== undefined) window.clearInterval(orderRefreshInterval)
  orderRefreshInterval = undefined
}
function startOrderPolling() {
  stopOrderPolling()
  if (tab.value !== 'orders') return
  orderRefreshInterval = window.setInterval(() => {
    if (tab.value === 'orders' && document.visibilityState === 'visible' && !loadingOrders.value && !orderFiltersDirty.value && updatingOrderId.value === null && retryingOrderId.value === null) void loadOrders(orderPage.value, true)
  }, 15_000)
}
function refreshOrdersWhenVisible() {
  if (document.visibilityState === 'visible' && tab.value === 'orders' && !loadingOrders.value && !orderFiltersDirty.value && updatingOrderId.value === null && retryingOrderId.value === null) void loadOrders(orderPage.value, true)
}
function stopMobileBuildPolling() {
  if (mobileBuildRefreshInterval !== undefined) window.clearInterval(mobileBuildRefreshInterval)
  mobileBuildRefreshInterval = undefined
}
function startMobileBuildPolling() {
  stopMobileBuildPolling()
  if (tab.value !== 'mobile') return
  mobileBuildRefreshInterval = window.setInterval(() => {
    if (tab.value === 'mobile' && document.visibilityState === 'visible' && !loadingTab.value && !refreshingMobileBuilds.value && !queueingMobileBuild.value) void refreshMobileBuilds(true)
  }, 15_000)
}
function refreshMobileBuildsWhenVisible() {
  if (document.visibilityState === 'visible' && tab.value === 'mobile' && !loadingTab.value && !refreshingMobileBuilds.value && !queueingMobileBuild.value) void refreshMobileBuilds(true)
}
async function loadOrderFilters(sequence = tabLoadSequence) {
  const result = await request<{ branches: Array<{ id: number; name: string }> }>(`${base.value}/order-filters`)
  if (isCurrentTabLoad('orders', sequence)) orderBranches.value = result.branches
}
function syncOrderQuery(page: number) {
  const query = { ...route.query }
  const filters: Record<string, string> = {
    order_status: orderStatusFilter.value,
    order_branch: orderBranchFilter.value,
    order_from: orderFromDate.value,
    order_to: orderToDate.value,
    order_page: page > 1 ? String(page) : '',
  }
  let unchanged = true
  for (const [key, value] of Object.entries(filters)) {
    if (queryString(query[key]) !== value) unchanged = false
    if (value) query[key] = value
    else delete query[key]
  }
  if (unchanged) {
    void loadOrders(page)
    return
  }
  void router.push({ query })
}
function applyOrderFilters() { syncOrderQuery(1) }
function changeOrderPage(page: number) { syncOrderQuery(page) }
function clearOrderFilters() {
  orderSearch.value = ''
  orderStatusFilter.value = ''
  orderBranchFilter.value = ''
  orderFromDate.value = ''
  orderToDate.value = ''
  syncOrderQuery(1)
}
async function exportOrders() {
  exportingOrders.value = true; error.value = ''
  try {
    const params: Record<string, string> = {}
    if (orderSearch.value.trim()) params.search = orderSearch.value.trim()
    if (orderStatusFilter.value) params.status = orderStatusFilter.value
    if (orderBranchFilter.value) params.branch_id = orderBranchFilter.value
    if (orderFromDate.value) params.from_date = orderFromDate.value
    if (orderToDate.value) params.to_date = orderToDate.value
    if (orderFromDate.value || orderToDate.value) params.timezone = ordersBrowserTimezone()
    await download(`${base.value}/orders/export`, `orders-${tenantSlug.value}-${new Date().toISOString().slice(0, 10)}.csv`, params)
  } catch (e: unknown) { fail(e) } finally { exportingOrders.value = false }
}
async function loadDomains(sequence = tabLoadSequence) {
  try {
    domainTargetStatusLoaded.value = false
    const result = await request<{ domains: AdminTenantDomain[]; domain_target_configured: boolean }>(`${base.value}/domains`)
    if (!isCurrentTabLoad('domains', sequence)) return
    domains.value = result.domains
    domainTargetConfigured.value = result.domain_target_configured === true
    domainTargetStatusLoaded.value = true
    tabLoadFailed.value = false
  } catch (e: unknown) {
    if (isCurrentTabLoad('domains', sequence)) tabLoadFailed.value = true
    throw e
  }
}
async function loadSettings(sequence = tabLoadSequence, expectedTab: AdminTab = 'settings') {
  settingsLoaded.value = false
  deliveryZonesLoaded.value = false
  const result = await request<{ settings: typeof settings & { delivery_zones_json?: string | null } }>(`${base.value}/settings`)
  if (!isCurrentTabLoad(expectedTab, sequence)) return
  const { delivery_zones_json, ...generalSettings } = result.settings
  Object.assign(settings, generalSettings)
  deliveryZonesJson.value = delivery_zones_json || emptyDeliveryZones
  savedDeliveryZonesJson.value = deliveryZonesJson.value
  deliveryZonesLoaded.value = true
  savedSettingsSnapshot.value = JSON.stringify(settings)
  settingsLoaded.value = true
}
async function loadMobileBuilds(sequence = tabLoadSequence) {
  const result = await request<AdminMobileBuildsResponse>(base.value + '/mobile/builds')
  if (!isCurrentTabLoad('mobile', sequence)) return
  mobileBuilds.value = result.builds
  mobileArtifactRetentionDays.value = result.artifact_retention_days
  releaseBuildAvailable.value = result.release_available
  iosReleaseBuildAvailable.value = result.ios_release_available
}
async function refreshMobileBuilds(silent = false) {
  if (refreshingMobileBuilds.value || loadingTab.value || queueingMobileBuild.value) return
  const sequence = tabLoadSequence
  refreshingMobileBuilds.value = true
  try {
    await loadMobileBuilds(sequence)
    if (!isCurrentTabLoad('mobile', sequence)) return
    tabLoadFailed.value = false
    mobileBuildRefreshError.value = ''
    error.value = ''
    if (!silent) {
      notice.value = 'Очередь сборок обновлена.'
    }
  } catch (e: unknown) {
    if (!isCurrentTabLoad('mobile', sequence)) return
    if (silent) {
      mobileBuildRefreshError.value = getAdminErrorMessage(e, 'Не удалось автоматически обновить очередь сборок.')
    } else {
      tabLoadFailed.value = true
      fail(e)
    }
  } finally { refreshingMobileBuilds.value = false }
}
async function queueMobileBuild(platform: 'android' | 'ios', buildType: 'preview' | 'release') {
  const sequence = tabLoadSequence
  queueingMobileBuild.value = true; error.value = ''; notice.value = ''
  try {
    await request(base.value + '/mobile/builds', { method: 'POST', body: { platform, build_type: buildType } })
    notice.value = platform === 'ios' ? 'Сборка подписанного iOS IPA добавлена в очередь.' : buildType === 'release' ? 'Сборка подписанного Android AAB добавлена в очередь.' : 'Сборка Android preview добавлена в очередь.'
    try {
      await loadMobileBuilds(sequence)
      if (isCurrentTabLoad('mobile', sequence)) {
        tabLoadFailed.value = false
        mobileBuildRefreshError.value = ''
      }
    } catch (refreshError: unknown) {
      if (isCurrentTabLoad('mobile', sequence)) tabLoadFailed.value = true
      error.value = `Сборка добавлена в очередь, но статус не удалось обновить: ${getAdminErrorMessage(refreshError, 'повторите загрузку раздела.')}`
    }
  } catch (e: unknown) { fail(e) } finally { queueingMobileBuild.value = false }
}
async function downloadMobileBuild(build: AdminMobileBuild) {
  try {
    const extension = build.platform === 'ios' ? 'ipa' : build.build_type === 'release' ? 'aab' : 'apk'
    const filename = build.artifact_name || `${build.platform}-${build.build_type}.${extension}`
    await download(`${base.value}/mobile/builds/${build.id}/download`, filename)
  } catch (e: unknown) {
    fail(e)
    if (getAdminErrorMessage(e, '') === 'Срок хранения сборки истёк. Запустите новую сборку.') {
      await refreshMobileBuilds(true)
    }
  }
}
async function loadTeam(sequence = tabLoadSequence) {
  try {
    const result = await request<{ members: AdminTeamMember[]; invitations: AdminTeamInvitation[] }>(`${base.value}/team`)
    if (!isCurrentTabLoad('team', sequence)) return
    const draftRoles = new Map<number, 'admin' | 'operator'>()
    for (const member of members.value) {
      const draftRole = memberRoleForms[member.id]
      if (member.role !== 'owner' && draftRole && draftRole !== member.role) {
        draftRoles.set(member.id, draftRole)
      }
    }
    members.value = result.members
    const memberIds = new Set(result.members.map(member => member.id))
    for (const key of Object.keys(memberRoleForms)) {
      if (!memberIds.has(Number(key))) delete memberRoleForms[Number(key)]
    }
    for (const member of result.members) {
      if (member.role !== 'owner') memberRoleForms[member.id] = draftRoles.get(member.id) ?? member.role
    }
    invitations.value = result.invitations
    tabLoadFailed.value = false
  } catch (e: unknown) {
    if (isCurrentTabLoad('team', sequence)) tabLoadFailed.value = true
    throw e
  }
}
async function loadTab() {
  const requestSequence = ++tabLoadSequence
  loadingTab.value = true
  tabLoadFailed.value = false
  error.value = ''
  try {
    if (tab.value === 'overview') await loadOverview()
    if (tab.value === 'products') await loadProducts(requestSequence)
    if (tab.value === 'branches') await loadBranches(requestSequence)
    if (tab.value === 'orders') await Promise.all([loadOrders(), loadOrderFilters(requestSequence)])
    if (tab.value === 'domains') await loadDomains(requestSequence)
    if (tab.value === 'settings' || tab.value === 'delivery_zones') await loadSettings(requestSequence, tab.value)
    if (tab.value === 'mobile') {
      await loadMobileBuilds(requestSequence)
      mobileBuildRefreshError.value = ''
    }
    if (tab.value === 'team') await loadTeam(requestSequence)
  } catch (e: unknown) {
    if (requestSequence === tabLoadSequence) {
      tabLoadFailed.value = true
      fail(e)
    }
  } finally {
    if (requestSequence === tabLoadSequence) loadingTab.value = false
  }
}

onMounted(async () => {
  document.addEventListener('visibilitychange', refreshOrdersWhenVisible)
  document.addEventListener('visibilitychange', refreshMobileBuildsWhenVisible)
  window.addEventListener('beforeunload', guardUnsavedDraftsBeforeUnload)
  initialize()
  await nextTick()
  if (!token.value || !user.value?.companies?.some(c => c.slug === tenantSlug.value)) return navigateTo('/admin/login')
  companyName.value = user.value?.companies?.find(c => c.slug === tenantSlug.value)?.name || tenantSlug.value
  if (currentRole.value === 'operator') {
    if (tab.value === 'orders') {
      await loadTab()
    } else {
      tab.value = 'orders'
      syncTabQuery('orders', true)
    }
  } else {
    if (!isAdminTab(route.query.tab)) syncTabQuery('overview', true)
    await loadTab()
    if (tab.value === 'mobile') startMobileBuildPolling()
    await refreshReturnedPayment()
  }
  if (tab.value === 'orders') startOrderPolling()
})
onUnmounted(() => {
  stopOrderPolling()
  stopMobileBuildPolling()
  document.removeEventListener('visibilitychange', refreshOrdersWhenVisible)
  document.removeEventListener('visibilitychange', refreshMobileBuildsWhenVisible)
  window.removeEventListener('beforeunload', guardUnsavedDraftsBeforeUnload)
})
watch(tab, async (activeTab) => {
  stopOrderPolling()
  stopMobileBuildPolling()
  await loadTab()
  if (activeTab === 'orders' && tab.value === 'orders') startOrderPolling()
  if (activeTab === 'mobile' && tab.value === 'mobile') startMobileBuildPolling()
})

function resetBranch() {
  Object.assign(branchForm, { id: 0, name: '', address: '', is_active: true, iiko_terminal_group_id: '' })
  branchFormSnapshot.value = JSON.stringify(branchForm)
  branchError.value = ''
  branchNotice.value = ''
}
function editProduct(product: AdminProduct) {
  if (busy.value || updatingProductId.value !== null || deletingProductId.value !== null) return
  void navigateTo(`/admin/company/${encodeURIComponent(tenantSlug.value)}/products/${product.id}`)
}
async function saveBranch() {
  if (busy.value || removingBranchId.value !== null) return
  busy.value = true; error.value = ''; notice.value = ''; branchError.value = ''; branchNotice.value = ''
  try {
    const body = { name: branchForm.name, address: branchForm.address || null, is_active: branchForm.is_active, iiko_terminal_group_id: branchForm.iiko_terminal_group_id || null }
    if (branchForm.id) await request(`${base.value}/branches/${branchForm.id}`, { method: 'PATCH', body })
    else await request(`${base.value}/branches`, { method: 'POST', body })
    resetBranch()
    branchNotice.value = 'Изменения филиала сохранены.'
    try {
      await loadBranches()
    } catch {
      branchError.value = 'Изменения сохранены, но список не удалось обновить. Нажмите «Обновить» вверху страницы.'
    }
  } catch (e: unknown) {
    branchError.value = getAdminErrorMessage(e, 'Не удалось сохранить филиал. Проверьте данные и повторите попытку.')
  } finally { busy.value = false }
}
function editBranch(branch: AdminBranch) {
  if (busy.value || removingBranchId.value !== null) return
  if (branchFormDirty.value && !window.confirm('Есть незавершённые изменения филиала. Загрузить выбранный филиал и отменить их?')) return
  Object.assign(branchForm, { ...branch, iiko_terminal_group_id: branch.iiko_terminal_group_id || '' })
  branchFormSnapshot.value = JSON.stringify(branchForm)
  branchError.value = ''
  branchNotice.value = ''
  void nextTick(() => {
    branchFormElement.value?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' })
    branchFormElement.value?.querySelector<HTMLInputElement>('input:not([type="checkbox"])')?.focus({ preventScroll: true })
  })
}
function removeBranch(branch: AdminBranch, event?: MouseEvent) {
  if (removingBranchId.value !== null || busy.value) return
  const isEditingBranch = branchForm.id === branch.id
  requestAdminActionConfirmation({
    title: `Удалить филиал «${branch.name}»?`,
    description: isEditingBranch && branchFormDirty.value
      ? 'Несохранённые изменения этого филиала будут отброшены. Заказы с ним останутся в истории.'
      : 'Заказы с этим филиалом останутся в истории.',
    confirmLabel: 'Удалить филиал'
  }, async () => {
    removingBranchId.value = branch.id
    error.value = ''; notice.value = ''
    branchError.value = ''; branchNotice.value = ''
    try {
      await request(`${base.value}/branches/${branch.id}`, { method: 'DELETE' })
      if (isEditingBranch) resetBranch()
      notice.value = `Филиал «${branch.name}» удалён.`
      try {
        await loadBranches()
      } catch {
        notice.value = ''
        error.value = 'Филиал удалён, но список не удалось обновить. Нажмите «Повторить загрузку» выше.'
      }
    } catch (e: unknown) { fail(e) } finally { removingBranchId.value = null }
  }, event)
}
async function toggleProductAvailability(product: AdminProduct) {
  if (busy.value || updatingProductId.value !== null || deletingProductId.value !== null) return
  updatingProductId.value = product.id
  error.value = ''; notice.value = ''
  try {
    const result = await request<AdminProductResponse>(`${base.value}/products/${product.id}`, {
      method: 'PATCH',
      body: { is_available: !product.is_available }
    })
    Object.assign(product, result.product)
    notice.value = product.is_available ? `«${product.name}» снова доступно для заказа.` : `«${product.name}» снято с продажи.`
  } catch (e: unknown) { fail(e) } finally { updatingProductId.value = null }
}
function removeProduct(product: AdminProduct, event?: MouseEvent) {
  if (busy.value || updatingProductId.value !== null || deletingProductId.value !== null) return
  requestAdminActionConfirmation({
    title: `Удалить «${product.name}» из меню?`,
    description: 'Блюдо перестанет показываться в меню.',
    confirmLabel: 'Удалить блюдо'
  }, async () => {
    deletingProductId.value = product.id; error.value = ''; notice.value = ''
    try {
      await request(`${base.value}/products/${product.id}`, { method: 'DELETE' })
      notice.value = `«${product.name}» удалено из меню.`
      try {
        await loadProducts()
      } catch {
        notice.value = ''
        error.value = 'Блюдо удалено, но список не удалось обновить. Нажмите «Повторить загрузку» выше.'
      }
    } catch (e: unknown) { fail(e) } finally { deletingProductId.value = null }
  }, event)
}
async function changeStatus(order: AdminOrder, status: AdminOrderStatus) {
  if (updatingOrderId.value !== null || retryingOrderId.value !== null) return
  updatingOrderId.value = Number(order.id)
  error.value = ''; notice.value = ''
  try {
    await request(`${base.value}/orders/${order.id}/status`, { method: 'PATCH', body: { status } })
    notice.value = `Заказ №${order.id}: статус «${statuses[status]}» сохранён.`
    await loadOrders()
  } catch (e: unknown) {
    fail(e)
    await loadOrders()
  } finally {
    updatingOrderId.value = null
  }
}
function onOrderStatusChange(event: Event, order: AdminOrder) {
  const select = event.target as HTMLSelectElement
  const status = select.value as AdminOrderStatus
  if (!status) return
  if (status === 'cancelled') {
    select.value = order.status
    orderActionOpener = select
    retryDuplicateRiskAccepted.value = false
    orderActionConfirmation.value = { kind: 'cancel', order }
    void nextTick(() => orderActionDialog.value?.focus())
    return
  }
  void changeStatus(order, status)
}
function availableOrderTransitions(order: AdminOrder): AdminOrderStatus[] {
  const transitions = nextStatuses[order.status] || []
  return transitions.filter((status) => {
    if (status === 'delivering' && order.fulfillment_type !== 'delivery') return false
    return status === 'cancelled' ? order.can_cancel_locally : order.can_advance_status_locally
  })
}
function requestAdminActionConfirmation(
  details: { title: string; description: string; confirmLabel: string },
  run: () => Promise<void>,
  event?: MouseEvent
) {
  if (orderActionConfirmation.value) return
  orderActionOpener = event?.currentTarget instanceof HTMLElement
    ? event.currentTarget
    : document.activeElement instanceof HTMLElement ? document.activeElement : null
  orderActionConfirmation.value = { kind: 'confirm', ...details, run }
  void nextTick(() => orderActionDialog.value?.focus())
}
function orderSyncStatusLabel(status: string, posAdapter: AdminOrder['pos_adapter']): string {
  if (posAdapter === 'fake') {
    const labels: Record<string, string> = {
      pending: 'Ожидает обработки в кабинете',
      sending: 'Сохраняется в кабинете',
      accepted: 'Записан · тестовый режим, без отправки в кассу',
      failed: 'Ошибка сохранения',
      cancelled: 'Отменён до обработки',
    }
    return labels[status] || status
  }
  const labels: Record<string, string> = {
    pending: 'В очереди',
    sending: 'Отправляется',
    accepted: 'Принят POS',
    failed: 'Ошибка отправки',
    cancelled: 'Отменён до отправки',
  }
  return labels[status] || status
}
function orderPhoneHref(phone: string | null): string {
  if (!phone) return ''
  const dialablePhone = phone.replace(/[^+\d]/g, '')
  return dialablePhone ? `tel:${dialablePhone}` : ''
}
function orderMapHref(order: AdminOrder): string {
  if (order.fulfillment_type !== 'delivery') return ''
  if (order.delivery_latitude === null || order.delivery_latitude === '' || order.delivery_longitude === null || order.delivery_longitude === '') return ''
  const latitude = Number(order.delivery_latitude)
  const longitude = Number(order.delivery_longitude)
  if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) return ''
  return `https://www.openstreetmap.org/?mlat=${latitude}&mlon=${longitude}#map=17/${latitude}/${longitude}`
}
function orderDeliveryEstimateLabel(order: AdminOrder): string {
  const estimate = order.delivery_estimate
  if (!estimate) return ''
  const details: string[] = []
  if (estimate.delivery_price_min !== null && estimate.delivery_price_max !== null) {
    const minimum = Number(estimate.delivery_price_min).toLocaleString('ru-RU', { maximumFractionDigits: 2 })
    const maximum = Number(estimate.delivery_price_max).toLocaleString('ru-RU', { maximumFractionDigits: 2 })
    details.push(`${minimum}–${maximum} ₽`)
  }
  if (estimate.delivery_time_min !== null && estimate.delivery_time_max !== null) {
    details.push(`${estimate.delivery_time_min}–${estimate.delivery_time_max} мин.`)
  }
  return details.length ? `Оценка доставки · ${estimate.name}: ${details.join(' · ')}` : `Зона доставки · ${estimate.name}`
}
async function copyOrder(order: AdminOrder) {
  if (copyingOrderId.value !== null) return
  copyingOrderId.value = Number(order.id)
  error.value = ''
  notice.value = ''
  const details = [
    `Заказ №${order.id}`,
    `Создан: ${new Date(order.created_at).toLocaleString('ru-RU')}`,
    `Телефон: ${order.customer_phone || 'персональные данные удалены'}`,
    `Получение: ${order.fulfillment_type === 'pickup' ? 'Самовывоз' : 'Доставка'}`,
    ...(order.branch_name_snapshot ? [`Филиал: ${order.branch_name_snapshot}`] : []),
    ...(order.fulfillment_type === 'pickup' && order.branch_address_snapshot ? [`Адрес филиала: ${order.branch_address_snapshot}`] : []),
    ...(order.fulfillment_type === 'delivery' && order.address ? [`Адрес доставки: ${order.address}`] : []),
    ...(orderDeliveryEstimateLabel(order) ? [orderDeliveryEstimateLabel(order)] : []),
    ...(orderMapHref(order) ? [`Точка доставки на карте: ${orderMapHref(order)}`] : []),
    '',
    'Состав:',
    ...order.items.map(item => {
      const modifiers = (item.modifiers_snapshot || []).flatMap(group => group.options.map(option => option.name))
      return `${item.name_snapshot}${modifiers.length ? ` (${modifiers.join(', ')})` : ''} × ${item.quantity} — ${Number(item.line_total).toLocaleString('ru-RU')} ₽`
    }),
    `Итого: ${Number(order.total).toLocaleString('ru-RU')} ₽`,
  ].join('\n')
  try {
    if (!navigator.clipboard?.writeText) throw new Error('Clipboard API недоступен')
    await navigator.clipboard.writeText(details)
    notice.value = `Сводка заказа №${order.id} скопирована.`
  } catch {
    error.value = 'Не удалось скопировать заказ. Откройте кабинет по HTTPS и разрешите доступ к буферу обмена.'
  } finally {
    copyingOrderId.value = null
  }
}
function onIikoOrganizationChange() { settings.iiko_terminal_group_id = ''; settings.iiko_external_menu_id = ''; settings.iiko_price_category_id = '' }
async function retryOrderSync(order: AdminOrder, event?: MouseEvent) {
  if (retryingOrderId.value !== null || updatingOrderId.value !== null) return
  if (order.requires_retry_confirmation) {
    orderActionOpener = event?.currentTarget instanceof HTMLElement
      ? event.currentTarget
      : document.activeElement instanceof HTMLElement ? document.activeElement : null
    retryDuplicateRiskAccepted.value = false
    orderActionConfirmation.value = { kind: 'retry', order }
    void nextTick(() => retryDuplicateRiskCheckbox.value?.focus())
    return
  }
  await performOrderSyncRetry(order)
}
async function performOrderSyncRetry(order: AdminOrder, confirmDuplicateRisk = false) {
  if (retryingOrderId.value !== null || updatingOrderId.value !== null) return
  retryingOrderId.value = Number(order.id)
  error.value = ''; notice.value = ''
  try {
    await request(`${base.value}/orders/${order.id}/sync/retry`, {
      method: 'POST',
      ...(confirmDuplicateRisk ? { body: { confirm_duplicate_risk: true } } : {}),
    })
    notice.value = 'Повторная отправка заказа запущена.'
    await loadOrders()
  } catch (e: unknown) { fail(e) } finally { retryingOrderId.value = null }
}
async function confirmOrderAction() {
  const confirmation = orderActionConfirmation.value
  if (!confirmation || (confirmation.kind === 'retry' && !retryDuplicateRiskAccepted.value)) return
  orderActionConfirmation.value = null
  retryDuplicateRiskAccepted.value = false
  const opener = orderActionOpener
  orderActionOpener = null
  if (confirmation.kind === 'retry') await performOrderSyncRetry(confirmation.order, true)
  else if (confirmation.kind === 'cancel') await changeStatus(confirmation.order, 'cancelled')
  else await confirmation.run()
  if (opener?.isConnected) void nextTick(() => opener?.focus())
}
function closeOrderActionConfirmation() {
  if (!orderActionConfirmation.value) return
  orderActionConfirmation.value = null
  retryDuplicateRiskAccepted.value = false
  const opener = orderActionOpener
  orderActionOpener = null
  if (opener?.isConnected) void nextTick(() => opener?.focus())
}
function keepFocusInOrderActionDialog(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault()
    closeOrderActionConfirmation()
    return
  }
  if (event.key !== 'Tab' || !orderActionDialog.value) return
  const focusable = Array.from(orderActionDialog.value.querySelectorAll<HTMLElement>(
    'button:not([disabled]), input:not([disabled]), [href], [tabindex]:not([tabindex="-1"])'
  ))
  const first = focusable[0]
  const last = focusable.at(-1)
  if (!first || !last) {
    event.preventDefault()
    orderActionDialog.value.focus()
  } else if (event.shiftKey && document.activeElement === first) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault()
    first.focus()
  }
}
function setTab(id: string) {
  if (!isAdminTab(id) || (currentRole.value === 'operator' && id !== 'orders')) return
  const nextTab = id
  if (nextTab === tab.value || !confirmDiscardDrafts()) return
  tab.value = nextTab
  syncTabQuery(nextTab)
}
function syncTabQuery(nextTab: AdminTab, replace = false) {
  const query = { ...route.query }
  if (nextTab === 'overview') delete query.tab
  else query.tab = nextTab
  void (replace ? router.replace({ query }) : router.push({ query }))
}
function refreshCurrentTab() {
  if (!confirmDiscardDrafts()) return
  void loadTab()
}
function guardUnsavedDraftsBeforeUnload(event: BeforeUnloadEvent) {
  if (!hasUnsavedDrafts.value) return
  event.preventDefault()
  event.returnValue = ''
}
function confirmDiscardDrafts() {
  if (!hasUnsavedDrafts.value) return true
  if (!window.confirm('Есть незавершённые изменения. Перейти без сохранения?')) return false

  if (settingsDirty.value && savedSettingsSnapshot.value) {
    Object.assign(settings, JSON.parse(savedSettingsSnapshot.value) as typeof settings)
  }
  if (deliveryZonesDirty.value) deliveryZonesJson.value = savedDeliveryZonesJson.value
  if (branchFormDirty.value) resetBranch()
  if (domainFormDirty.value) domainInput.value = ''
  if (invitationFormDirty.value) Object.assign(inviteForm, { email: '', role: 'operator' })
  for (const member of members.value) {
    if (member.role !== 'owner') memberRoleForms[member.id] = member.role
  }
  error.value = ''
  notice.value = ''
  return true
}
onBeforeRouteLeave(() => allowDraftRouteLeave || !token.value || confirmDiscardDrafts())
onBeforeRouteUpdate((to, from) => {
  if (to.params.tenantSlug !== from.params.tenantSlug) return allowDraftRouteLeave || confirmDiscardDrafts()
  if (to.query.tab !== from.query.tab && hasUnsavedDrafts.value) return confirmDiscardDrafts()
})

watch(() => route.query.tab, (requestedTab) => {
  const nextTab = currentRole.value === 'operator' ? 'orders' : isAdminTab(requestedTab) ? requestedTab : 'overview'
  if (nextTab === tab.value) return
  if (hasUnsavedDrafts.value) {
    if (!confirmDiscardDrafts()) {
      syncTabQuery(tab.value, true)
      return
    }
  }
  tab.value = nextTab
  if (currentRole.value === 'operator' && requestedTab !== 'orders') syncTabQuery('orders', true)
})

watch(() => [route.query.order_status, route.query.order_branch, route.query.order_from, route.query.order_to, route.query.order_page] as const,
  ([status, branch, fromDate, toDate, page]) => {
    orderStatusFilter.value = queryString(status)
    orderBranchFilter.value = queryString(branch)
    orderFromDate.value = queryString(fromDate)
    orderToDate.value = queryString(toDate)
    orderPage.value = queryPage(page)
    if (tab.value === 'orders') void loadOrders(orderPage.value)
  })

async function switchCompany(event: Event) {
  const selector = event.target as HTMLSelectElement
  const slug = selector.value
  if (!user.value?.companies?.some(company => company.slug === slug) || !confirmDiscardDrafts()) {
    selector.value = tenantSlug.value
    return
  }
  allowDraftRouteLeave = true
  try {
    await navigateTo(`/admin/company/${encodeURIComponent(slug)}`)
  } finally {
    allowDraftRouteLeave = false
    if (String(route.params.tenantSlug) === tenantSlug.value) selector.value = tenantSlug.value
  }
}
async function logoutCompany() {
  if (!confirmDiscardDrafts()) return
  allowDraftRouteLeave = true
  try { await logout() } finally { allowDraftRouteLeave = false }
}
async function addDomain() {
  if (busy.value) return
  if (!domainTargetStatusLoaded.value || !domainTargetConfigured.value) {
    error.value = domainTargetStatusLoaded.value
      ? 'Подключение собственных доменов пока не настроено администратором платформы.'
      : 'Не удалось проверить DNS-цель платформы. Обновите раздел и попробуйте ещё раз.'
    return
  }
  busy.value = true; error.value = ''; notice.value = ''
  try {
    const result = await request<{ dns: AdminDomainDns }>(`${base.value}/domains`, { method: 'POST', body: { domain: domainInput.value } })
    domainDns.value = result.dns
    domainInput.value = ''
    notice.value = 'Домен добавлен. Настройте DNS-записи по инструкции ниже.'
    try {
      await loadDomains()
    } catch {
      notice.value = ''
      error.value = 'Домен добавлен, но список не удалось обновить. Инструкция по DNS остаётся доступна выше.'
    }
  } catch (e: unknown) { fail(e) } finally { busy.value = false }
}
async function verifyDomain(domain: AdminTenantDomain) {
  if (domainActionId.value !== null) return
  error.value = ''; notice.value = ''
  domainActionId.value = domain.id
  domainActionKind.value = 'verify'
  try {
    await request(`${base.value}/domains/${domain.id}/verify`, { method: 'POST' })
    notice.value = 'Домен подтверждён и привязан к компании.'
    try {
      await loadDomains()
    } catch {
      notice.value = ''
      error.value = 'Домен подтверждён, но список не удалось обновить. Нажмите «Повторить загрузку» выше.'
    }
  } catch (e: unknown) { fail(e) } finally { domainActionId.value = null; domainActionKind.value = null }
}
function renewDomainDnsInstructions(domain: AdminTenantDomain, event?: MouseEvent) {
  if (domainActionId.value !== null || domain.status !== 'pending') return
  requestAdminActionConfirmation({
    title: `Создать новую TXT-инструкцию для ${domain.domain}?`,
    description: 'Предыдущее значение токена перестанет подтверждать домен. Если вы уже добавили его в DNS, замените TXT-значение на новое.',
    confirmLabel: 'Создать новую инструкцию'
  }, async () => {
    error.value = ''; notice.value = ''
    domainActionId.value = domain.id
    domainActionKind.value = 'instructions'
    try {
      const result = await request<{ dns: AdminDomainDns; message: string }>(`${base.value}/domains/${domain.id}/dns-instructions`, { method: 'POST' })
      domainDns.value = result.dns
      notice.value = result.message
    } catch (e: unknown) { fail(e) } finally { domainActionId.value = null; domainActionKind.value = null }
  }, event)
}
function removeDomain(domain: AdminTenantDomain, event?: MouseEvent) {
  if (domainActionId.value !== null) return
  requestAdminActionConfirmation({
    title: `Отключить домен ${domain.domain}?`,
    description: 'Витрина перестанет открываться на этом домене. Записи домена и подтверждения будут удалены.',
    confirmLabel: 'Отключить домен'
  }, async () => {
    error.value = ''; notice.value = ''
    domainActionId.value = domain.id
    domainActionKind.value = 'remove'
    try {
      await request(`${base.value}/domains/${domain.id}`, { method: 'DELETE' })
      if (domainDns.value?.domain_id === domain.id) domainDns.value = null
      notice.value = `Домен ${domain.domain} отключён.`
      try {
        await loadDomains()
      } catch {
        notice.value = ''
        error.value = 'Домен отключён, но список не удалось обновить. Нажмите «Повторить загрузку» выше.'
      }
    } catch (e: unknown) { fail(e) } finally { domainActionId.value = null; domainActionKind.value = null }
  }, event)
}
async function copyDns() {
  if (!domainDns.value) return
  error.value = ''; notice.value = ''
  try {
    await navigator.clipboard.writeText(`${domainDns.value.host}\tTXT\t${domainDns.value.value}`)
    notice.value = 'TXT-запись скопирована.'
  } catch {
    error.value = 'Не удалось скопировать TXT-запись. Выделите значение в карточке и скопируйте вручную.'
  }
}
async function inviteMember() {
  if (busy.value) return
  busy.value = true; error.value = ''; notice.value = ''; invitationUrl.value = ''
  try {
    const result = await request<{ token: string; email_delivery?: 'sent' | 'failed' | 'not_configured' }>(`${base.value}/team/invitations`, { method: 'POST', body: inviteForm })
    const link = new URL('/admin/accept-invite', window.location.origin)
    link.hash = result.token
    invitationUrl.value = link.toString()
    inviteForm.email = ''
    notice.value = result.email_delivery === 'sent'
      ? 'Приглашение отправлено на email. Ссылка также доступна ниже для копирования.'
      : result.email_delivery === 'failed'
        ? 'Письмо отправить не удалось. Передайте сотруднику ссылку ниже.'
        : 'Приглашение создано. Передайте сотруднику ссылку ниже.'
    try {
      await loadTeam()
    } catch {
      notice.value = ''
      error.value = 'Приглашение создано, но список команды не удалось обновить. Ссылка остаётся доступна выше.'
    }
  } catch (e: unknown) { fail(e) } finally { busy.value = false }
}
function isMemberRoleDirty(member: AdminTeamMember) {
  return member.role !== 'owner' && memberRoleForms[member.id] !== member.role
}
function saveMemberRole(member: AdminTeamMember, event?: MouseEvent) {
  if (currentRole.value !== 'owner' || member.role === 'owner' || member.id === user.value?.id || teamActionKey.value !== null) return
  const role = memberRoleForms[member.id]
  if (!role || role === member.role) return
  const roleLabel = role === 'admin' ? 'администратора' : 'оператора'
  requestAdminActionConfirmation({
    title: `Изменить роль ${member.name}?`,
    description: `Сотрудник получит доступ на уровне ${roleLabel}. Применение роли не затрагивает его доступ к другим компаниям.`,
    confirmLabel: 'Изменить роль'
  }, async () => {
    error.value = ''; notice.value = ''
    teamActionKey.value = `role-${member.id}`
    try {
      await request(`${base.value}/team/members/${member.id}`, { method: 'PATCH', body: { role } })
      notice.value = `Роль сотрудника ${member.email} изменена.`
      try {
        await loadTeam()
      } catch {
        notice.value = ''
        error.value = 'Роль изменена, но список команды не удалось обновить. Повторите загрузку раздела.'
      }
    } catch (e: unknown) { fail(e) } finally { teamActionKey.value = null }
  }, event)
}
function removeMember(member: AdminTeamMember, event?: MouseEvent) {
  if (teamActionKey.value !== null) return
  requestAdminActionConfirmation({
    title: `Удалить доступ ${member.email}?`,
    description: 'Сотрудник сразу потеряет доступ к кабинету этой компании. Его аккаунт и доступ к другим компаниям не изменятся.',
    confirmLabel: 'Удалить доступ'
  }, async () => {
    error.value = ''; notice.value = ''
    teamActionKey.value = `member-${member.id}`
    try {
      await request(`${base.value}/team/members/${member.id}`, { method: 'DELETE' })
      notice.value = `Доступ ${member.email} удалён.`
      try {
        await loadTeam()
      } catch {
        notice.value = ''
        error.value = `Доступ ${member.email} удалён, но список команды не удалось обновить. Повторите загрузку раздела.`
      }
    } catch (e: unknown) { fail(e) } finally { teamActionKey.value = null }
  }, event)
}
function revokeInvitation(invitation: AdminTeamInvitation, event?: MouseEvent) {
  if (teamActionKey.value !== null || !canRevokeInvitation(invitation)) return
  requestAdminActionConfirmation({
    title: `Отозвать приглашение для ${invitation.email}?`,
    description: 'Ссылка-приглашение перестанет работать. Чтобы сотрудник вошёл позже, нужно будет создать новое приглашение.',
    confirmLabel: 'Отозвать приглашение'
  }, async () => {
    error.value = ''; notice.value = ''
    teamActionKey.value = `invitation-${invitation.id}`
    try {
      await request(`${base.value}/team/invitations/${invitation.id}`, { method: 'DELETE' })
      notice.value = `Приглашение для ${invitation.email} отозвано.`
      try {
        await loadTeam()
      } catch {
        notice.value = ''
        error.value = `Приглашение для ${invitation.email} отозвано, но список команды не удалось обновить. Повторите загрузку раздела.`
      }
    } catch (e: unknown) { fail(e) } finally { teamActionKey.value = null }
  }, event)
}
function canRevokeInvitation(invitation: AdminTeamInvitation) {
  return currentRole.value === 'owner' || invitation.role === 'operator'
}
async function copyInvitation() {
  if (!invitationUrl.value) return
  error.value = ''; notice.value = ''
  try {
    await navigator.clipboard.writeText(invitationUrl.value)
    notice.value = 'Ссылка приглашения скопирована.'
  } catch {
    error.value = 'Не удалось скопировать ссылку. Выделите её в карточке и скопируйте вручную.'
  }
}
async function saveSettings() {
  if (busy.value || !settingsLoaded.value || !settingsDirty.value || !settingsFulfillmentValid.value) return
  busy.value = true; error.value = ''; notice.value = ''
  try {
    const { iiko_api_key, iiko_api_key_configured, iiko_server_credentials_configured, iiko_webhook_configured, iiko_webhook_endpoint_available, ...fields } = settings
    const body = { ...fields, ...(iiko_api_key.trim() ? { iiko_api_key: iiko_api_key.trim() } : {}) }
    const result = await request<{ settings: typeof settings }>(`${base.value}/settings`, { method: 'PATCH', body })
    Object.assign(settings, result.settings, { iiko_api_key: '' }); savedSettingsSnapshot.value = JSON.stringify(settings); companyName.value = result.settings.storefront_name || companyName.value
    notice.value = 'Настройки витрины сохранены.'
  } catch (e: unknown) { fail(e) } finally { busy.value = false }
}
async function saveDeliveryZones() {
  if (deliveryZonesSaving.value || !deliveryZonesLoaded.value || !deliveryZonesDirty.value) return
  deliveryZonesSaving.value = true
  error.value = ''
  notice.value = ''
  try {
    const result = await request<{ settings: { delivery_zones_json?: string | null } }>(`${base.value}/settings`, {
      method: 'PATCH',
      body: { delivery_zones_json: deliveryZonesJson.value }
    })
    deliveryZonesJson.value = result.settings.delivery_zones_json || emptyDeliveryZones
    savedDeliveryZonesJson.value = deliveryZonesJson.value
    notice.value = 'Зоны доставки сохранены. Они появятся на карте оформления заказа.'
  } catch (e: unknown) {
    fail(e)
  } finally {
    deliveryZonesSaving.value = false
  }
}
function discardSettings() {
  if (busy.value || !settingsLoaded.value || !settingsDirty.value) return
  if (!window.confirm('Отменить все несохранённые изменения настроек?')) return
  const snapshot = savedSettingsSnapshot.value
  if (!snapshot) return
  Object.assign(settings, JSON.parse(snapshot) as typeof settings)
  error.value = ''
  notice.value = 'Несохранённые изменения отменены.'
}
function deleteIikoApiKey(event?: MouseEvent) {
  if (busy.value || settingsDirty.value || !settings.iiko_api_key_configured) return
  requestAdminActionConfirmation({
    title: 'Удалить сохранённый API-ключ iiko?',
    description: 'Заказы в очереди сначала нужно завершить или повторить. Пока ключ удалён, новые заказы не смогут отправляться в iiko.',
    confirmLabel: 'Удалить API-ключ'
  }, async () => {
    busy.value = true; error.value = ''; notice.value = ''
    try {
      const result = await request<{ message: string; settings: typeof settings }>(`${base.value}/settings/iiko-api-key`, { method: 'DELETE' })
      Object.assign(settings, result.settings, { iiko_api_key: '' })
      savedSettingsSnapshot.value = JSON.stringify(settings)
      notice.value = result.message
    } catch (e: unknown) { fail(e) } finally { busy.value = false }
  }, event)
}
async function configureIikoWebhook() {
  if (busy.value || settingsDirty.value) return
  busy.value = true; error.value = ''; notice.value = ''
  try {
    await request(base.value + '/iiko/webhook/configure', { method: 'POST' })
    settings.iiko_webhook_configured = true
    savedSettingsSnapshot.value = JSON.stringify(settings)
    notice.value = 'Уведомления iiko о статусах заказов настроены.'
  } catch (e: unknown) { fail(e) } finally { busy.value = false }
}
async function testIikoConnection() {
  testingIiko.value = true; error.value = ''; notice.value = ''
  try {
    const body = { ...(settings.iiko_api_key.trim() ? { iiko_api_key: settings.iiko_api_key.trim() } : {}), ...(settings.iiko_organization_id ? { iiko_organization_id: settings.iiko_organization_id } : {}) }
    const result = await request<{ connected: boolean; organizations: typeof iikoOrganizations.value; terminal_groups: typeof iikoTerminalGroups.value; external_menus: typeof iikoMenus.value }>(`${base.value}/iiko/test`, { method: 'POST', body })
    iikoOrganizations.value = result.organizations
    iikoTerminalGroups.value = result.terminal_groups
    iikoMenus.value = result.external_menus
    if (!iikoOrganizations.value.some(item => item.id === settings.iiko_organization_id)) settings.iiko_organization_id = ''
    if (!iikoTerminalGroupOptions.value.some(item => item.id === settings.iiko_terminal_group_id)) settings.iiko_terminal_group_id = ''
    if (!iikoMenuOptions.value.some(item => item.id === settings.iiko_external_menu_id)) settings.iiko_external_menu_id = ''
    if (!iikoPriceCategoryOptions.value.some(item => item.id === settings.iiko_price_category_id)) settings.iiko_price_category_id = ''
    notice.value = 'Соединение подтверждено. Если меню не появилось, выберите организацию и нажмите проверку ещё раз. Затем сохраните настройки.'
  } catch (e: unknown) { fail(e) } finally { testingIiko.value = false }
}
async function syncIikoMenu() {
  if (busy.value || settingsDirty.value || !settings.iiko_api_key_configured || !settings.iiko_organization_id || !settings.iiko_external_menu_id) return
  syncingIikoMenu.value = true; error.value = ''; notice.value = ''
  try {
    const result = await request<{ imported: number; ignored: number }>(`${base.value}/iiko/menu/sync`, { method: 'POST' })
    notice.value = `Меню iiko обновлено: блюд ${result.imported}, пропущено ${result.ignored}.`
    try {
      await loadProducts()
    } catch {
      notice.value = ''
      error.value = 'Импорт завершён, но список блюд не удалось обновить. Нажмите «Повторить загрузку» выше.'
    }
  } catch (e: unknown) { fail(e) } finally { syncingIikoMenu.value = false }
}
</script>

<template>
  <main class="admin-shell page-shell">
    <header class="admin-topbar"><a class="brand" href="/"><span class="brand-mark">Л</span><span>еда</span></a><div class="admin-user"><select v-if="(user?.companies?.length || 0) > 1" class="admin-company-switch" :value="tenantSlug" aria-label="Переключить компанию" @change="switchCompany"><option v-for="company in user?.companies" :key="company.id" :value="company.slug">{{ company.name }} · {{ company.role === 'owner' ? 'владелец' : company.role === 'admin' ? 'администратор' : 'оператор' }}</option></select><span>{{ user?.email }}</span><button class="admin-link" @click="logoutCompany">Выйти</button></div></header>
    <div class="admin-title"><div><span class="eyebrow"><i /> Кабинет компании</span><h1>{{ companyName || tenantSlug }}</h1><p>Ваше меню, заказы и подключённые домены.</p></div><button class="admin-primary admin-small" :disabled="loadingTab" @click="refreshCurrentTab">{{ loadingTab ? 'Обновляем…' : 'Обновить ↻' }}</button></div>
    <nav class="admin-tabs" aria-label="Разделы кабинета"><button v-for="item in tabs" :key="item.id" type="button" :class="{active:tab===item.id}" :aria-pressed="tab===item.id" @click="setTab(item.id)">{{ item.label }}</button></nav>
    <p v-if="error" class="admin-error" role="alert"><span>{{ error }}</span><button v-if="tabLoadFailed" type="button" class="admin-link" :disabled="loadingTab" @click="refreshCurrentTab">{{ loadingTab ? 'Повторяем…' : 'Повторить загрузку' }}</button></p><p v-if="notice" class="admin-notice" role="status" aria-live="polite" aria-atomic="true">{{ notice }}</p>
    <div v-if="loadingTab" class="admin-loading" role="status" aria-live="polite"><span class="admin-loading-indicator" aria-hidden="true" /> Загружаем раздел…</div>

    <section v-if="!loadingTab && tab==='overview' && stats" class="admin-stat-grid">
      <article class="admin-stat"><span>Заказы в работе</span><strong>{{ stats.new_orders ?? '—' }}</strong></article>
      <article class="admin-stat"><span>Заказы сегодня</span><strong>{{ stats.orders_today ?? '—' }}</strong></article>
      <article class="admin-stat"><span>Продажи сегодня</span><strong>{{ Number(stats.sales_today || 0).toLocaleString('ru-RU') }} ₽</strong></article>
      <article class="admin-stat"><span>Блюда в меню</span><strong>{{ stats.active_products ?? '—' }}</strong></article>
      <article class="admin-stat"><span>Активные филиалы</span><strong>{{ stats.active_branches ?? '—' }}</strong></article>
      <article class="admin-stat"><span>Подключённые домены</span><strong>{{ stats.active_domains ?? '—' }}</strong></article>
    </section>

    <section v-if="!loadingTab && tab==='overview' && stats && currentRole !== 'operator'" class="admin-panel admin-dashboard-actions" aria-labelledby="dashboard-actions-title">
      <div class="admin-panel-heading"><div><span class="eyebrow">Рабочее пространство</span><h2 id="dashboard-actions-title">Быстрый переход</h2><p>Откройте частые задачи кабинета в один шаг.</p></div></div>
      <div class="admin-dashboard-actions-grid">
        <button type="button" @click="setTab('orders')"><strong>Заказы</strong><span>{{ stats.new_orders ?? 0 }} в работе · открыть список</span></button>
        <button type="button" @click="setTab('products')"><strong>Меню</strong><span>{{ stats.active_products ?? 0 }} блюд доступно гостям</span></button>
        <button type="button" @click="setTab('branches')"><strong>Филиалы</strong><span>{{ stats.active_branches ?? 0 }} активных точек выдачи</span></button>
        <button type="button" @click="setTab('settings')"><strong>Настройки витрины</strong><span>Контакты, способы получения и интеграции</span></button>
      </div>
    </section>

    <section v-if="!loadingTab && tab==='overview' && stats?.active_products === 0" class="admin-panel admin-help">
      <span class="eyebrow">Первый шаг</span><h2>Добавьте блюда в меню</h2>
      <p>Пока в меню нет доступных блюд, гости не смогут оформить заказ.</p>
      <NuxtLink class="admin-primary" :to="`/admin/company/${encodeURIComponent(tenantSlug)}/products/new`">Добавить первое блюдо <span>→</span></NuxtLink>
    </section>
    <section v-if="!loadingTab && tab==='overview' && stats?.active_branches === 0" class="admin-panel admin-help">
      <span class="eyebrow">Точки выполнения</span><h2>Добавьте первый филиал</h2>
      <p>Филиал нужен для выдачи заказа на самовывоз и помогает команде видеть, где его готовить.</p>
      <button class="admin-primary" @click="setTab('branches')">Добавить филиал <span>→</span></button>
    </section>
    <section v-if="!loadingTab && tab==='overview' && stats?.total_domains === 0" class="admin-panel admin-help">
      <span class="eyebrow">Ваш сайт</span><h2>Подключите домен компании</h2>
      <p>Добавьте домен во вкладке «Домены», создайте указанную TXT-запись у DNS-провайдера и подтвердите её. После этого привяжите A/AAAA или CNAME к серверу и включите TLS.</p>
      <button class="admin-primary" @click="setTab('domains')">Перейти к доменам <span>→</span></button>
    </section>
    <section v-else-if="!loadingTab && tab==='overview' && stats && stats.total_domains > 0 && stats.active_domains === 0" class="admin-panel admin-help">
      <span class="eyebrow">Остался шаг DNS</span><h2>Подтвердите домен компании</h2>
      <p>Добавленный домен ещё не подтверждён. Создайте указанную TXT-запись у DNS-провайдера и нажмите «Проверить TXT» во вкладке «Домены».</p>
      <button class="admin-primary" @click="setTab('domains')">Проверить домен <span>→</span></button>
    </section>

    <section v-if="!loadingTab && tab==='overview'" id="billing-plans" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Тариф компании</span><h2>Продлить доступ</h2><p>После подтверждения оплаты тариф и лимиты применятся автоматически.</p></div><button v-if="route.query.billing_payment" class="admin-link" :disabled="refreshingPayment" @click="refreshReturnedPayment">{{ refreshingPayment ? 'Проверяем…' : 'Обновить статус платежа' }}</button></div>
      <div v-if="subscription?.auto_renew_enabled" class="admin-notice"><template v-if="!autoRenewAvailable"><span class="admin-settings-warning">Автопродление сейчас недоступно из-за настроек платёжной системы. Продлите тариф вручную или обратитесь к главному администратору. Уже начатый платёж может завершиться.</span><span v-if="autoRenewNeedsConsent" class="admin-settings-warning">После восстановления автопродления потребуется выбрать действующий тариф и подтвердить согласие заново.</span></template><span v-else-if="autoRenewNeedsConsent" class="admin-settings-warning">Тариф или условия автопродления изменились. Следующее списание не будет запущено без выбора действующего тарифа и нового согласия. Уже начатый платёж может завершиться.</span><span v-else>Автопродление включено. Ближайшее списание произойдёт за день до окончания оплаченного срока. Уже переданный в YooKassa платёж может завершиться.</span><button class="admin-link" :disabled="cancelingAutoRenew" @click="cancelAutoRenew">{{ cancelingAutoRenew ? 'Отключаем…' : 'Отключить автопродление' }}</button></div>
      <p v-if="autoRenewAvailable">Автосписание можно отменить в любой момент. При изменении цены или срока тарифа списания остановятся до нового согласия.</p>
      <div v-if="billingPlans.length" class="admin-stat-grid">
        <article v-for="plan in billingPlans" :key="plan.id" class="admin-stat"><span>{{ plan.name }} · {{ plan.duration_days }} дней</span><strong>{{ Number(plan.amount).toLocaleString('ru-RU') }} {{ plan.currency }}</strong><small>Блюда: {{ plan.max_products ?? 'без лимита' }} · Филиалы: {{ plan.max_branches ?? 'без лимита' }} · Домены: {{ plan.max_domains ?? 'без лимита' }}</small><label v-if="autoRenewAvailable && Number(plan.amount) > 0" class="billing-consent"><input type="checkbox" :checked="autoRenewPlanId === plan.id" @change="autoRenewPlanId = ($event.target as HTMLInputElement).checked ? plan.id : null" /><span>Подключить автопродление: {{ Number(plan.amount).toLocaleString('ru-RU') }} {{ plan.currency }} каждые {{ plan.duration_days }} дней. Списание за день до окончания срока.</span></label><button class="admin-primary" :disabled="checkingOutPlanId !== null || busy" @click="checkoutPlan(plan)">{{ checkingOutPlanId === plan.id ? 'Создаём платёж…' : Number(plan.amount) === 0 ? 'Подключить тариф' : 'Оплатить' }}</button></article>
      </div>
      <p v-else-if="billingLoadFailed" class="admin-empty">Не удалось загрузить тарифы. Повторите загрузку раздела.</p>
      <p v-else>Тарифы пока не опубликованы. Обратитесь к администратору платформы.</p>
      <div v-if="billingPayments.length" class="admin-payment-history">
        <h3>История платежей</h3>
        <div class="admin-table-wrap admin-billing-payments-desktop"><table class="admin-table"><thead><tr><th>Дата</th><th>Сумма</th><th>Статус</th><th /></tr></thead><tbody>
        <tr v-for="payment in billingPayments" :key="payment.id"><td>{{ new Date(payment.created_at).toLocaleString('ru-RU') }}</td><td>{{ Number(payment.amount).toLocaleString('ru-RU') }} {{ payment.currency }}</td><td>{{ payment.status === 'succeeded' ? 'Оплачен' : payment.status === 'canceled' ? 'Отменён' : payment.status === 'failed' ? 'Ошибка' : 'Ожидает оплаты' }}</td><td><a v-if="payment.status === 'pending' && payment.confirmation_url" :href="payment.confirmation_url">Продолжить оплату</a></td></tr>
        </tbody></table></div>
        <div class="admin-billing-payments-mobile" role="list" aria-label="История платежей компании">
          <article v-for="payment in billingPayments" :key="`mobile-payment-${payment.id}`" class="admin-payment-card" role="listitem">
            <div class="admin-payment-card-heading"><strong>{{ Number(payment.amount).toLocaleString('ru-RU') }} {{ payment.currency }}</strong><span :class="['admin-status', payment.status === 'succeeded' ? 'is-active' : ['canceled', 'failed'].includes(payment.status) ? 'is-off' : '']">{{ payment.status === 'succeeded' ? 'Оплачен' : payment.status === 'canceled' ? 'Отменён' : payment.status === 'failed' ? 'Ошибка' : 'Ожидает оплаты' }}</span></div>
            <small>{{ new Date(payment.created_at).toLocaleString('ru-RU') }}</small>
            <a v-if="payment.status === 'pending' && payment.confirmation_url" class="admin-secondary" :href="payment.confirmation_url">Продолжить оплату</a>
          </article>
        </div>
      </div>
    </section>

    <section v-if="!loadingTab && tab==='overview' && subscription?.usage" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Тариф компании</span><h2>{{ subscription.plan_name }} · {{ subscriptionStatusLabel(subscription.status) }}</h2><p>{{ subscription.ends_on ? `Действует до ${formatCalendarDate(subscription.ends_on)}` : 'Без даты окончания' }}</p></div></div>
      <p v-if="subscriptionDaysRemaining !== null && subscriptionDaysRemaining <= 7" class="admin-subscription-warning"><template v-if="subscriptionDaysRemaining < 0">Срок тарифа истёк {{ Math.abs(subscriptionDaysRemaining) }} дн. назад. Выберите тариф, чтобы восстановить доступ.</template><template v-else-if="subscriptionDaysRemaining === 0">Срок тарифа заканчивается сегодня. Выберите тариф, чтобы не потерять доступ.</template><template v-else>До окончания тарифа осталось {{ subscriptionDaysRemaining }} дн. Выберите тариф заранее, чтобы сохранить доступ.</template> <a href="#billing-plans">Перейти к тарифам</a></p>
      <div class="admin-stat-grid">
        <article class="admin-stat"><span>Блюда</span><strong>{{ planQuota(subscription.usage.products, subscription.max_products) }}</strong></article>
        <article class="admin-stat"><span>Филиалы</span><strong>{{ planQuota(subscription.usage.branches, subscription.max_branches) }}</strong></article>
        <article class="admin-stat"><span>Домены</span><strong>{{ planQuota(subscription.usage.domains, subscription.max_domains) }}</strong></article>
      </div>
    </section>

    <section v-if="!loadingTab && tab==='products'" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Каталог</span><h2>Блюда меню</h2><p>Управляйте блюдами отдельно от формы их редактирования.</p></div><NuxtLink class="admin-primary" :to="`/admin/company/${encodeURIComponent(tenantSlug)}/products/new`">Добавить блюдо <span>→</span></NuxtLink></div>
      <div class="admin-product-filters">
        <label>Поиск блюда<input v-model="productQuery" type="search" placeholder="Название, категория или iiko ID" /></label>
        <label>Доступность<select v-model="productAvailability"><option value="all">Все блюда</option><option value="available">В продаже</option><option value="unavailable">Скрытые</option></select></label>
        <span>Показано {{ filteredProducts.length }} из {{ products.length }}</span>
      </div>
      <div class="admin-products-desktop admin-table-wrap"><table class="admin-table admin-products-table"><thead><tr><th>Блюдо</th><th>Категория</th><th>Цена</th><th>iiko ID</th><th>В продаже</th><th /></tr></thead><tbody>
        <tr v-for="product in filteredProducts" :key="product.id"><td><div class="admin-product-row"><img v-if="product.image_url" :src="product.image_url" alt="" loading="lazy" /><strong>{{ product.emoji }} {{ product.name }}</strong></div><small v-if="product.description" :title="product.description">{{ product.description }}</small><small v-if="product.badge">Метка: {{ product.badge }}</small></td><td>{{ product.category }}</td><td><strong>{{ Number(product.price).toLocaleString('ru-RU') }} ₽</strong><del v-if="product.original_price" class="admin-old-price">{{ Number(product.original_price).toLocaleString('ru-RU') }} ₽</del></td><td>{{ product.iiko_product_id || '—' }}<small v-if="product.iiko_size_id">Размер {{ product.iiko_size_id }}</small></td><td><span :class="['admin-status', product.is_available?'is-active':'is-off']">{{ product.is_available?'В продаже':'Скрыто' }}</span><button class="admin-link" type="button" :disabled="busy || updatingProductId !== null || deletingProductId !== null" :aria-label="product.is_available ? `Снять ${product.name} с продажи` : `Опубликовать ${product.name}`" @click="toggleProductAvailability(product)">{{ updatingProductId === product.id ? 'Сохраняем…' : product.is_available ? 'Снять с продажи' : 'Опубликовать' }}</button></td><td><button type="button" class="admin-link" :disabled="busy || deletingProductId !== null || updatingProductId !== null" @click="editProduct(product)">Изменить</button> <button type="button" class="admin-link danger" :disabled="busy || deletingProductId !== null || updatingProductId !== null" @click="removeProduct(product, $event)">{{ deletingProductId === product.id ? 'Удаляем…' : 'Удалить' }}</button></td></tr>
        <tr v-if="!filteredProducts.length"><td colspan="6" class="admin-empty">{{ tabLoadFailed ? 'Не удалось загрузить меню. Повторите загрузку раздела.' : products.length ? 'Блюда по этим условиям не найдены.' : 'В меню пока нет блюд.' }}</td></tr>
      </tbody></table></div>
      <div class="admin-products-mobile" role="list" aria-label="Блюда в меню">
        <article v-for="product in filteredProducts" :key="product.id" class="admin-product-card" role="listitem">
          <div class="admin-product-card-heading"><div class="admin-product-row"><img v-if="product.image_url && !failedImageUrls[product.id]" :src="product.image_url" alt="" loading="lazy" @error="failedImageUrls[product.id] = true" /><strong>{{ product.emoji }} {{ product.name }}</strong></div><strong>{{ Number(product.price).toLocaleString('ru-RU') }} ₽</strong></div>
          <div class="admin-product-card-meta"><span>{{ product.category }}</span><span :class="['admin-status', product.is_available ? 'is-active' : 'is-off']">{{ product.is_available ? 'В продаже' : 'Скрыто' }}</span></div>
          <p v-if="product.description" class="admin-product-card-description">{{ product.description }}</p>
          <small v-if="product.badge">Метка: {{ product.badge }}</small>
          <small v-if="product.original_price" class="admin-product-card-old-price">До скидки: {{ Number(product.original_price).toLocaleString('ru-RU') }} ₽</small>
          <small v-if="product.iiko_product_id || product.iiko_size_id">iiko: {{ product.iiko_product_id || '—' }}<template v-if="product.iiko_size_id"> · размер {{ product.iiko_size_id }}</template></small>
          <div class="admin-product-card-actions">
            <button type="button" class="admin-secondary" :disabled="busy || updatingProductId !== null || deletingProductId !== null" :aria-label="`Изменить ${product.name}`" @click="editProduct(product)">Изменить</button>
            <button type="button" class="admin-secondary" :disabled="busy || updatingProductId !== null || deletingProductId !== null" :aria-label="product.is_available ? `Снять ${product.name} с продажи` : `Опубликовать ${product.name}`" @click="toggleProductAvailability(product)">{{ updatingProductId === product.id ? 'Сохраняем…' : product.is_available ? 'Снять с продажи' : 'Опубликовать' }}</button>
            <button type="button" class="admin-link danger" :disabled="busy || deletingProductId !== null || updatingProductId !== null" :aria-label="`Удалить ${product.name}`" @click="removeProduct(product, $event)">{{ deletingProductId === product.id ? 'Удаляем…' : 'Удалить блюдо' }}</button>
          </div>
        </article>
        <p v-if="!filteredProducts.length" class="admin-empty">{{ tabLoadFailed ? 'Не удалось загрузить меню. Повторите загрузку раздела.' : products.length ? 'Блюда по этим условиям не найдены.' : 'В меню пока нет блюд.' }}</p>
      </div>
    </section>

    <section v-if="!loadingTab && tab==='branches'" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Точки обслуживания</span><h2>{{ branchForm.id ? 'Редактировать филиал' : 'Добавить филиал' }}</h2></div><button v-if="branchForm.id" class="admin-link" :disabled="busy || removingBranchId !== null" @click="resetBranch">Отмена</button></div>
      <form ref="branchFormElement" class="admin-domain-form admin-branch-form" aria-label="Редактирование филиала" @submit.prevent="saveBranch">
        <label>Название филиала<input v-model="branchForm.name" maxlength="160" placeholder="Например, Центр" required :disabled="busy" /></label>
        <label>Адрес филиала<input v-model="branchForm.address" maxlength="255" placeholder="Улица, дом, город" :disabled="busy" /></label>
        <label v-if="iikoTerminalGroupOptions.length">Касса iiko<select v-model="branchForm.iiko_terminal_group_id" :disabled="busy"><option value="">Использовать кассу компании</option><option v-for="group in iikoTerminalGroupOptions" :key="group.id" :value="group.id">{{ group.name }} · {{ group.id }}</option></select></label>
        <label class="admin-check"><input v-model="branchForm.is_active" type="checkbox" :disabled="busy" /> Принимает заказы</label>
        <button class="admin-primary" :disabled="busy || removingBranchId !== null">{{ busy?'Сохраняем…':'Сохранить филиал' }}</button>
      </form>
      <p v-if="branchError" class="admin-error admin-branch-message" role="alert">{{ branchError }}</p>
      <p v-if="branchNotice" class="admin-notice admin-branch-message" role="status" aria-live="polite">{{ branchNotice }}</p>
      <p v-if="settings.pos_adapter === 'iiko' && !iikoTerminalGroupOptions.length" class="admin-help">Сначала проверьте подключение iiko на вкладке «Настройки», чтобы загрузить кассы.</p>
      <div class="admin-branches-desktop admin-table-wrap"><table class="admin-table"><thead><tr><th>Филиал</th><th>Адрес</th><th>Касса iiko</th><th>Статус</th><th /></tr></thead><tbody>
        <tr v-for="branch in branches" :key="branch.id"><td><strong>{{ branch.name }}</strong></td><td>{{ branch.address || '—' }}</td><td>{{ branch.iiko_terminal_group_id || 'Касса компании' }}</td><td><span :class="['admin-status', branch.is_active?'is-active':'is-off']">{{ branch.is_active?'Принимает заказы':'Отключён' }}</span></td><td><button type="button" class="admin-link" :disabled="busy || removingBranchId !== null" @click="editBranch(branch)">Изменить</button> <button type="button" class="admin-link danger" :disabled="busy || removingBranchId !== null" @click="removeBranch(branch, $event)">{{ removingBranchId === branch.id ? 'Удаляем…' : 'Удалить' }}</button></td></tr>
        <tr v-if="!branches.length"><td colspan="5" class="admin-empty">{{ tabLoadFailed ? 'Не удалось загрузить филиалы. Повторите загрузку раздела.' : 'Добавьте первый филиал.' }}</td></tr>
      </tbody></table></div>
      <div class="admin-branches-mobile" role="list" aria-label="Филиалы компании">
        <article v-for="branch in branches" :key="branch.id" class="admin-branch-card" role="listitem">
          <div class="admin-branch-card-heading"><h3>{{ branch.name }}</h3><span :class="['admin-status', branch.is_active ? 'is-active' : 'is-off']">{{ branch.is_active ? 'Принимает заказы' : 'Отключён' }}</span></div>
          <p>{{ branch.address || 'Адрес не указан' }}</p>
          <small>Касса iiko: {{ branch.iiko_terminal_group_id || 'Касса компании' }}</small>
          <div class="admin-branch-card-actions">
            <button type="button" class="admin-secondary" :disabled="busy || removingBranchId !== null" :aria-label="`Изменить филиал ${branch.name}`" @click="editBranch(branch)">Изменить</button>
            <button type="button" class="admin-link danger" :disabled="busy || removingBranchId !== null" :aria-label="`Удалить филиал ${branch.name}`" @click="removeBranch(branch, $event)">{{ removingBranchId === branch.id ? 'Удаляем…' : 'Удалить филиал' }}</button>
          </div>
        </article>
        <p v-if="!branches.length" class="admin-empty">{{ tabLoadFailed ? 'Не удалось загрузить филиалы. Повторите загрузку раздела.' : 'Добавьте первый филиал.' }}</p>
      </div>
    </section>

    <section v-if="!loadingTab && tab==='orders'" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Заказы клиентов</span><h2>Заказы</h2><p aria-live="polite">{{ orderRangeLabel }} · обновлено {{ lastOrdersUpdatedAt || '—' }} · автообновление каждые 15 секунд</p><p v-if="orderRefreshError" class="admin-orders-refresh-error" role="status">Автообновление не удалось: {{ orderRefreshError }}</p></div><div class="admin-actions"><button class="admin-secondary" type="button" :disabled="loadingOrders || orderFiltersDirty" :title="orderFiltersDirty ? 'Сначала нажмите «Найти заказы», чтобы применить условия' : ''" @click="loadOrders(orderPage)">{{ loadingOrders ? 'Обновляем…' : orderRefreshError ? 'Повторить обновление' : 'Обновить заказы' }}</button><button class="admin-secondary" :disabled="exportingOrders || orderFiltersDirty" :title="orderFiltersDirty ? 'Сначала нажмите «Найти заказы», чтобы применить условия' : ''" @click="exportOrders">{{ exportingOrders ? 'Готовим CSV…' : 'Скачать CSV' }}</button></div></div>
      <p v-if="orderFiltersDirty" class="admin-field-help" role="status">Условия изменены. Нажмите «Найти заказы», чтобы обновить список и выгрузку.</p>
      <form class="admin-form-grid" @submit.prevent="applyOrderFilters">
        <label>Поиск по номеру, телефону, адресу или блюду<input v-model="orderSearch" maxlength="120" placeholder="Например, 142, +7 900… или роллы" /></label>
        <label>Статус<select v-model="orderStatusFilter"><option value="">Все статусы</option><option v-for="(label, status) in statuses" :key="status" :value="status">{{ label }}</option></select></label>
        <label>Филиал<select v-model="orderBranchFilter"><option value="">Все филиалы</option><option v-for="branch in orderBranches" :key="branch.id" :value="String(branch.id)">{{ branch.name }}</option></select></label>
        <label>С даты<input v-model="orderFromDate" type="date" :max="orderToDate || undefined" /></label>
        <label>По дату<input v-model="orderToDate" type="date" :min="orderFromDate || undefined" /></label>
        <div class="admin-form-action"><button class="admin-primary" :disabled="loadingOrders">{{ loadingOrders ? 'Ищем…' : 'Найти заказы' }}</button><button v-if="hasOrderFilters" class="admin-secondary" type="button" :disabled="loadingOrders" @click="clearOrderFilters">Сбросить фильтры</button></div>
      </form>
      <div class="admin-orders-desktop admin-table-wrap"><table class="admin-table"><thead><tr><th>Заказ</th><th>Клиент</th><th>Состав</th><th>Сумма</th><th>Статус</th><th>Изменить</th></tr></thead><tbody>
        <tr v-for="order in orders" :key="order.id"><td><strong>#{{ order.id }}</strong><small>{{ new Date(order.created_at).toLocaleString('ru-RU') }}</small></td><td><a v-if="order.customer_phone" :href="orderPhoneHref(order.customer_phone)" class="admin-order-phone">{{ order.customer_phone }}</a><small v-else class="admin-order-redacted">Персональные данные удалены</small><small>{{ order.fulfillment_type === 'pickup' ? 'Самовывоз' : 'Доставка' }}</small><small v-if="order.address">{{ order.address }}</small><small v-if="orderMapHref(order)"><a :href="orderMapHref(order)" target="_blank" rel="noopener noreferrer">Открыть точку на карте</a></small><small v-if="order.fulfillment_type === 'delivery' && order.delivery_estimate">{{ orderDeliveryEstimateLabel(order) }}</small><small v-if="order.branch_name_snapshot">Филиал: {{ order.branch_name_snapshot }}</small><small v-if="order.fulfillment_type === 'pickup' && order.branch_address_snapshot">{{ order.branch_address_snapshot }}</small></td><td><small v-for="line in order.items" :key="line.id">{{ line.name_snapshot }} × {{ line.quantity }}<br /><span v-if="line.modifiers_snapshot?.length" class="admin-order-modifiers">{{ line.modifiers_snapshot.flatMap(group => group.options.map(option => option.name)).join(' · ') }}</span></small></td><td>{{ Number(order.total).toLocaleString('ru-RU') }} ₽</td><td><span :class="['admin-status', ['completed','cancelled'].includes(order.status)?'is-off':'is-active']">{{ statuses[order.status] || order.status }}</span><small>{{ order.pos_adapter === 'fake' ? 'Тестовый режим' : 'POS: iiko' }} · {{ orderSyncStatusLabel(order.sync_status, order.pos_adapter) }}</small><small v-if="order.pos_adapter === 'iiko' && order.sync_status === 'pending' && order.status !== 'cancelled'">Заказ ожидает отправки в iiko. До отправки его можно отменить здесь.</small><small v-else-if="order.pos_adapter === 'iiko' && ['sending','accepted'].includes(order.sync_status) && order.status !== 'cancelled'">Статусы заказа обновляются из iiko. Для отмены используйте кассу.</small><small v-else-if="order.pos_adapter === 'iiko' && order.sync_status === 'failed' && order.status === 'new'">iiko не подтвердила заказ. Сверьте его с рестораном перед повторной отправкой.</small><small v-if="order.iiko_delivery_status">Статус iiko: {{ order.iiko_delivery_status }}</small><small v-if="order.iiko_sync_error">{{ order.iiko_sync_error }}</small></td><td><select :value="order.status" :disabled="orderFiltersDirty || updatingOrderId !== null || retryingOrderId !== null || !availableOrderTransitions(order).length" @change="onOrderStatusChange($event, order)"><option :value="order.status">{{ statuses[order.status] }}</option><option v-for="status in availableOrderTransitions(order)" :key="status" :value="status">{{ statuses[status] }}</option></select><button v-if="order.pos_adapter === 'iiko' && order.sync_status==='failed' && order.status==='new'" class="admin-link" :disabled="orderFiltersDirty || retryingOrderId !== null || updatingOrderId !== null" @click="retryOrderSync(order)">{{ retryingOrderId===order.id ? 'Отправляем…' : 'Повторить iiko' }}</button><button type="button" class="admin-link" :disabled="copyingOrderId !== null" :aria-label="`Скопировать заказ ${order.id}`" @click="copyOrder(order)">{{ copyingOrderId === order.id ? 'Копируем…' : 'Скопировать заказ' }}</button></td></tr>
        <tr v-if="!orders.length"><td colspan="6" class="admin-empty">{{ loadingOrders ? 'Загружаем заказы…' : orderLoadError ? 'Не удалось загрузить список. Проверьте соединение и повторите запрос.' : hasOrderFilters ? 'По заданным условиям заказы не найдены.' : 'Заказов пока нет.' }}</td></tr>
      </tbody></table></div>
      <div class="admin-orders-mobile" role="list" aria-label="Список заказов">
        <article v-for="order in orders" :key="order.id" class="admin-order-card" role="listitem">
          <div class="admin-order-card-heading"><div><h3>Заказ №{{ order.id }}</h3><small>{{ new Date(order.created_at).toLocaleString('ru-RU') }}</small></div><strong>{{ Number(order.total).toLocaleString('ru-RU') }} ₽</strong></div>
          <div class="admin-order-card-customer"><a v-if="order.customer_phone" :href="orderPhoneHref(order.customer_phone)">{{ order.customer_phone }}</a><span v-else class="admin-order-redacted">Персональные данные удалены</span><span>{{ order.fulfillment_type === 'pickup' ? 'Самовывоз' : 'Доставка' }}</span><span v-if="order.address">{{ order.address }}</span><a v-if="orderMapHref(order)" :href="orderMapHref(order)" target="_blank" rel="noopener noreferrer">Открыть точку на карте</a><span v-if="order.fulfillment_type === 'delivery' && order.delivery_estimate">{{ orderDeliveryEstimateLabel(order) }}</span><span v-if="order.branch_name_snapshot">Филиал: {{ order.branch_name_snapshot }}</span><span v-if="order.fulfillment_type === 'pickup' && order.branch_address_snapshot">{{ order.branch_address_snapshot }}</span></div>
          <ul class="admin-order-card-items"><li v-for="line in order.items" :key="line.id"><span>{{ line.name_snapshot }}<small v-if="line.modifiers_snapshot?.length" class="admin-order-modifiers">{{ line.modifiers_snapshot.flatMap(group => group.options.map(option => option.name)).join(' · ') }}</small></span><strong>× {{ line.quantity }}</strong></li></ul>
          <div class="admin-order-card-status"><span :class="['admin-status', ['completed','cancelled'].includes(order.status)?'is-off':'is-active']">{{ statuses[order.status] || order.status }}</span><small>{{ order.pos_adapter === 'fake' ? 'Тестовый режим' : 'POS: iiko' }} · {{ orderSyncStatusLabel(order.sync_status, order.pos_adapter) }}</small><small v-if="order.pos_adapter === 'iiko' && order.sync_status === 'pending' && order.status !== 'cancelled'">Заказ ожидает отправки в iiko. До отправки его можно отменить здесь.</small><small v-else-if="order.pos_adapter === 'iiko' && ['sending','accepted'].includes(order.sync_status) && order.status !== 'cancelled'">Статусы заказа обновляются из iiko. Для отмены используйте кассу.</small><small v-else-if="order.pos_adapter === 'iiko' && order.sync_status === 'failed' && order.status === 'new'">iiko не подтвердила заказ. Сверьте его с рестораном перед повторной отправкой.</small><small v-if="order.iiko_delivery_status">Статус iiko: {{ order.iiko_delivery_status }}</small><small v-if="order.iiko_sync_error" class="admin-order-sync-error">{{ order.iiko_sync_error }}</small></div>
          <div class="admin-order-card-actions"><label>Изменить статус<select :value="order.status" :disabled="orderFiltersDirty || updatingOrderId !== null || retryingOrderId !== null || !availableOrderTransitions(order).length" :aria-label="`Изменить статус заказа ${order.id}`" @change="onOrderStatusChange($event, order)"><option :value="order.status">{{ statuses[order.status] }}</option><option v-for="status in availableOrderTransitions(order)" :key="status" :value="status">{{ statuses[status] }}</option></select></label><button v-if="order.pos_adapter === 'iiko' && order.sync_status==='failed' && order.status==='new'" class="admin-secondary" :disabled="orderFiltersDirty || retryingOrderId !== null || updatingOrderId !== null" @click="retryOrderSync(order)">{{ retryingOrderId===order.id ? 'Отправляем…' : 'Повторить отправку в iiko' }}</button><button type="button" class="admin-secondary" :disabled="copyingOrderId !== null" @click="copyOrder(order)">{{ copyingOrderId === order.id ? 'Копируем…' : 'Скопировать сводку заказа' }}</button></div>
        </article>
        <p v-if="!orders.length" class="admin-empty">{{ loadingOrders ? 'Загружаем заказы…' : orderLoadError ? 'Не удалось загрузить список. Проверьте соединение и повторите запрос.' : hasOrderFilters ? 'По заданным условиям заказы не найдены.' : 'Заказов пока нет.' }}</p>
      </div>
      <div class="admin-panel-heading"><button class="admin-secondary" :disabled="loadingOrders || orderFiltersDirty || orderPage <= 1" @click="changeOrderPage(orderPage - 1)">Назад</button><span>Страница {{ orderPage }} из {{ orderLastPage }}</span><button class="admin-secondary" :disabled="loadingOrders || orderFiltersDirty || orderPage >= orderLastPage" @click="changeOrderPage(orderPage + 1)">Дальше</button></div>
      <div v-if="orderActionConfirmation" class="admin-confirm-backdrop" @click.self="closeOrderActionConfirmation">
        <section ref="orderActionDialog" class="admin-confirm-dialog" role="alertdialog" aria-modal="true" aria-labelledby="order-action-title" aria-describedby="order-action-description" tabindex="-1" @keydown="keepFocusInOrderActionDialog">
          <span class="eyebrow">{{ orderActionConfirmation.kind === 'retry' ? 'Проверка перед отправкой' : orderActionConfirmation.kind === 'cancel' ? 'Подтверждение отмены' : 'Подтверждение действия' }}</span>
          <h2 id="order-action-title">{{ orderActionConfirmation.kind === 'retry' ? `Повторить заказ №${orderActionConfirmation.order.id} в iiko?` : orderActionConfirmation.kind === 'cancel' ? `Отменить заказ №${orderActionConfirmation.order.id}?` : orderActionConfirmation.title }}</h2>
          <p id="order-action-description">{{ orderActionConfirmation.kind === 'retry' ? 'Из-за предыдущей ошибки iiko могла уже получить этот заказ. Если отправить повторно, ресторан может увидеть дубликат. Сначала проверьте кассу или свяжитесь с рестораном.' : orderActionConfirmation.kind === 'cancel' ? 'Отмена изменит статус заказа для кафе и клиента. Убедитесь, что ресторан ещё не начал готовить заказ.' : orderActionConfirmation.description }}</p>
          <label v-if="orderActionConfirmation.kind === 'retry'" class="admin-confirm-check"><input ref="retryDuplicateRiskCheckbox" v-model="retryDuplicateRiskAccepted" type="checkbox"><span>Я проверил кассу: этого заказа в iiko нет</span></label>
          <div class="admin-confirm-actions">
            <button type="button" class="admin-secondary" @click="closeOrderActionConfirmation">Вернуться к заказу</button>
            <button type="button" class="admin-primary" :disabled="(orderActionConfirmation.kind === 'retry' && !retryDuplicateRiskAccepted) || retryingOrderId !== null || updatingOrderId !== null || busy || removingBranchId !== null || deletingProductId !== null || domainActionId !== null || teamActionKey !== null" @click="confirmOrderAction">{{ orderActionConfirmation.kind === 'retry' ? retryingOrderId === orderActionConfirmation.order.id ? 'Отправляем…' : 'Проверил, повторить отправку' : orderActionConfirmation.kind === 'cancel' ? updatingOrderId === orderActionConfirmation.order.id ? 'Отменяем…' : 'Да, отменить заказ' : orderActionConfirmation.confirmLabel }}</button>
          </div>
        </section>
      </div>
    </section>

    <section v-if="!loadingTab && tab==='domains'" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Адрес сайта</span><h2>Домены компании</h2><p>Добавьте домен, подтвердите его TXT-записью и направьте трафик на сервер.</p></div></div>
      <p v-if="domainTargetStatusLoaded && !domainTargetConfigured" class="admin-settings-warning" role="alert">Собственные домены пока не настроены на платформе. Обратитесь к главному администратору; форма подключения станет доступна после настройки DNS-цели.</p>
      <p v-else-if="!domainTargetStatusLoaded" class="admin-settings-warning" role="status">Не удалось проверить DNS-цель платформы. Обновите раздел, прежде чем добавлять домен.</p>
      <form class="admin-domain-form" @submit.prevent="addDomain"><label>Домен<input v-model="domainInput" maxlength="253" placeholder="shop.example.com" required :disabled="busy || !domainTargetStatusLoaded || !domainTargetConfigured" /></label><button class="admin-primary" :disabled="busy || !domainTargetStatusLoaded || !domainTargetConfigured">{{ busy?'Добавляем…':'Добавить домен' }}</button></form>
      <div v-if="domainDns" class="dns-card"><div><span class="eyebrow">Добавьте TXT-запись для {{ domainDns.domain }}</span><h3>{{ domainDns.host }}</h3><code>{{ domainDns.value }}</code><p v-if="domainDns.target">Укажите также DNS-цель: <strong>{{ domainDns.target }}</strong></p></div><button type="button" class="admin-secondary" @click="copyDns">Скопировать TXT</button></div>
      <div class="admin-domains-desktop admin-table-wrap"><table class="admin-table"><thead><tr><th>Домен</th><th>Статус</th><th>Создан</th><th /></tr></thead><tbody>
        <tr v-for="domain in domains" :key="domain.id"><td><strong>{{ domain.domain }}</strong></td><td><span :class="['admin-status', domain.status==='active'?'is-active':'is-off']">{{ domain.status==='active'?'Подтверждён':'Ожидает DNS' }}</span></td><td>{{ new Date(domain.created_at).toLocaleDateString('ru-RU') }}</td><td><button v-if="domain.status==='pending' && domainDns?.domain_id !== domain.id" type="button" class="admin-link" :disabled="domainActionId !== null" @click="renewDomainDnsInstructions(domain, $event)">{{ domainActionId === domain.id && domainActionKind === 'instructions' ? 'Создаём…' : 'Получить TXT-инструкцию' }}</button> <button v-if="domain.status!=='active'" type="button" class="admin-link" :disabled="domainActionId !== null" @click="verifyDomain(domain)">{{ domainActionId === domain.id && domainActionKind === 'verify' ? 'Проверяем…' : 'Проверить TXT' }}</button> <button type="button" class="admin-link danger" :disabled="domainActionId !== null" @click="removeDomain(domain, $event)">{{ domainActionId === domain.id && domainActionKind === 'remove' ? 'Отключаем…' : 'Отключить' }}</button></td></tr>
        <tr v-if="!domains.length"><td colspan="4" class="admin-empty">{{ tabLoadFailed ? 'Не удалось загрузить домены. Повторите загрузку раздела.' : 'Домены не подключены.' }}</td></tr>
      </tbody></table></div>
      <div class="admin-domains-mobile" role="list" aria-label="Домены компании">
        <article v-for="domain in domains" :key="domain.id" class="admin-record-card" role="listitem">
          <div class="admin-record-card-heading"><strong>{{ domain.domain }}</strong><span :class="['admin-status', domain.status === 'active' ? 'is-active' : 'is-off']">{{ domain.status === 'active' ? 'Подтверждён' : 'Ожидает DNS' }}</span></div>
          <small>Добавлен {{ new Date(domain.created_at).toLocaleDateString('ru-RU') }}</small>
          <div class="admin-record-card-actions">
            <button v-if="domain.status === 'pending' && domainDns?.domain_id !== domain.id" type="button" class="admin-secondary" :disabled="domainActionId !== null" :aria-label="`Получить новую TXT-инструкцию для ${domain.domain}`" @click="renewDomainDnsInstructions(domain, $event)">{{ domainActionId === domain.id && domainActionKind === 'instructions' ? 'Создаём…' : 'Получить TXT-инструкцию' }}</button>
            <button v-if="domain.status !== 'active'" type="button" class="admin-secondary" :disabled="domainActionId !== null" :aria-label="`Проверить TXT для ${domain.domain}`" @click="verifyDomain(domain)">{{ domainActionId === domain.id && domainActionKind === 'verify' ? 'Проверяем…' : 'Проверить TXT' }}</button>
            <button type="button" class="admin-link danger" :disabled="domainActionId !== null" :aria-label="`Отключить домен ${domain.domain}`" @click="removeDomain(domain, $event)">{{ domainActionId === domain.id && domainActionKind === 'remove' ? 'Отключаем…' : 'Отключить домен' }}</button>
          </div>
        </article>
        <p v-if="!domains.length" class="admin-empty">{{ tabLoadFailed ? 'Не удалось загрузить домены. Повторите загрузку раздела.' : 'Домены не подключены.' }}</p>
      </div>
    </section>

    <section v-if="!loadingTab && tab==='team'" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Доступ к кабинету</span><h2>Команда компании</h2><p>Приглашайте сотрудников по одноразовой ссылке. Ссылка действует 7 дней.</p></div></div>
      <form class="admin-domain-form" @submit.prevent="inviteMember"><label>Email сотрудника<input v-model="inviteForm.email" type="email" maxlength="255" required placeholder="name@example.com" :disabled="busy" /></label><label>Роль<select v-model="inviteForm.role" :disabled="busy"><option value="operator">Оператор заказов</option><option v-if="currentRole==='owner'" value="admin">Администратор</option></select></label><button class="admin-primary" :disabled="busy">{{ busy?'Создаём…':'Создать приглашение' }}</button></form>
      <div v-if="invitationUrl" class="dns-card"><div><span class="eyebrow">Ссылка-приглашение</span><code>{{ invitationUrl }}</code><p>Ссылка одноразовая и действует 7 дней. Скопируйте её сейчас: восстановить ссылку позже нельзя. Пароль задаётся при принятии приглашения.</p></div><button type="button" class="admin-secondary" @click="copyInvitation">Скопировать ссылку</button></div>
      <div class="admin-team-desktop admin-table-wrap"><table class="admin-table"><thead><tr><th>Сотрудник</th><th>Роль</th><th /></tr></thead><tbody>
        <tr v-for="member in members" :key="member.id"><td><strong>{{ member.name }}</strong><small>{{ member.email }}</small></td><td><span class="admin-status is-active">{{ member.role==='owner'?'Владелец':member.role==='admin'?'Администратор':'Оператор' }}</span><template v-if="currentRole==='owner' && member.role!=='owner' && member.id!==user?.id"><select v-model="memberRoleForms[member.id]" :aria-label="'Роль сотрудника ' + member.email" :disabled="teamActionKey !== null"><option value="admin">Администратор</option><option value="operator">Оператор</option></select><button v-if="isMemberRoleDirty(member)" type="button" class="admin-link" :disabled="teamActionKey !== null" @click="saveMemberRole(member, $event)">{{ teamActionKey === 'role-' + member.id ? 'Сохраняем…' : 'Сохранить роль' }}</button></template></td><td><button v-if="member.role!=='owner' && member.id!==user?.id && (currentRole==='owner' || member.role==='operator')" type="button" class="admin-link danger" :disabled="teamActionKey !== null" @click="removeMember(member, $event)">{{ teamActionKey === `member-${member.id}` ? 'Удаляем…' : 'Удалить доступ' }}</button></td></tr>
        <tr v-for="invitation in invitations" :key="`invite-${invitation.id}`"><td><strong>{{ invitation.email }}</strong><small>Приглашение до {{ new Date(invitation.expires_at).toLocaleString('ru-RU') }}</small></td><td><span class="admin-status is-off">{{ invitation.role==='admin'?'Администратор':'Оператор' }}</span></td><td><button v-if="canRevokeInvitation(invitation)" type="button" class="admin-link danger" :disabled="teamActionKey !== null" @click="revokeInvitation(invitation, $event)">{{ teamActionKey === `invitation-${invitation.id}` ? 'Отзываем…' : 'Отозвать' }}</button><small v-else>Отозвать может только владелец</small></td></tr>
        <tr v-if="!members.length && !invitations.length"><td colspan="3" class="admin-empty">{{ tabLoadFailed ? 'Не удалось загрузить команду. Повторите загрузку раздела.' : 'Пока только вы.' }}</td></tr>
      </tbody></table></div>
      <div class="admin-team-mobile" role="list" aria-label="Участники и приглашения команды">
        <article v-for="member in members" :key="member.id" class="admin-record-card" role="listitem">
          <div class="admin-record-card-heading"><strong>{{ member.name }}</strong><span class="admin-status is-active">{{ member.role === 'owner' ? 'Владелец' : member.role === 'admin' ? 'Администратор' : 'Оператор' }}</span></div>
          <small>{{ member.email }}</small>
          <div v-if="currentRole === 'owner' && member.role !== 'owner' && member.id !== user?.id" class="admin-record-card-actions"><label class="admin-team-role-control">Роль<select v-model="memberRoleForms[member.id]" :aria-label="'Роль сотрудника ' + member.email" :disabled="teamActionKey !== null"><option value="admin">Администратор</option><option value="operator">Оператор</option></select></label><button v-if="isMemberRoleDirty(member)" type="button" class="admin-secondary" :disabled="teamActionKey !== null" @click="saveMemberRole(member, $event)">{{ teamActionKey === 'role-' + member.id ? 'Сохраняем…' : 'Сохранить роль' }}</button></div>
          <div v-if="member.role !== 'owner' && member.id !== user?.id && (currentRole === 'owner' || member.role === 'operator')" class="admin-record-card-actions">
            <button type="button" class="admin-link danger" :disabled="teamActionKey !== null" :aria-label="`Удалить доступ ${member.email}`" @click="removeMember(member, $event)">{{ teamActionKey === `member-${member.id}` ? 'Удаляем…' : 'Удалить доступ' }}</button>
          </div>
        </article>
        <article v-for="invitation in invitations" :key="`mobile-invite-${invitation.id}`" class="admin-record-card" role="listitem">
          <div class="admin-record-card-heading"><strong>{{ invitation.email }}</strong><span class="admin-status is-off">{{ invitation.role === 'admin' ? 'Администратор' : 'Оператор' }}</span></div>
          <small>Приглашение действует до {{ new Date(invitation.expires_at).toLocaleString('ru-RU') }}</small>
          <div class="admin-record-card-actions"><button v-if="canRevokeInvitation(invitation)" type="button" class="admin-link danger" :disabled="teamActionKey !== null" :aria-label="`Отозвать приглашение для ${invitation.email}`" @click="revokeInvitation(invitation, $event)">{{ teamActionKey === `invitation-${invitation.id}` ? 'Отзываем…' : 'Отозвать приглашение' }}</button><small v-else>Отозвать может только владелец</small></div>
        </article>
        <p v-if="!members.length && !invitations.length" class="admin-empty">{{ tabLoadFailed ? 'Не удалось загрузить команду. Повторите загрузку раздела.' : 'Пока только вы.' }}</p>
      </div>
    </section>

    <section v-if="!loadingTab && tab==='mobile'" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Мобильное приложение</span><h2>Сборки Android и iOS</h2><p>Задайте название и идентификатор во вкладке «Настройки», затем подготовьте установочный файл для нужной платформы.</p></div><button type="button" class="admin-secondary" @click="setTab('settings')">Открыть настройки приложения</button></div>
      <div class="admin-panel-heading"><div><span class="eyebrow">Мобильное приложение</span><h3>Android-сборки</h3><p>Проверенный custom domain компании или серверный HTTPS URL используется как API. Preview APK подходит для установки на устройство; подписанный AAB предназначен для публикации в магазине. Нужен worker с Node 22 и Android SDK.</p></div><div class="admin-actions"><button type="button" class="admin-secondary" :disabled="queueingMobileBuild || refreshingMobileBuilds || busy" @click="queueMobileBuild('android', 'preview')">{{ queueingMobileBuild ? 'Ставим в очередь…' : 'Собрать APK preview' }}</button><button type="button" class="admin-secondary" :disabled="queueingMobileBuild || refreshingMobileBuilds || busy || !releaseBuildAvailable" :title="releaseBuildAvailable ? '' : 'На сервере не настроена release-подпись'" @click="queueMobileBuild('android', 'release')">Подготовить AAB</button></div></div>
      <div class="admin-panel-heading"><div><span class="eyebrow">iOS приложение</span><h3>Подписанная IPA-сборка</h3><p>Сборка отправляется в отдельную очередь macOS runner с Xcode. Для публикации в App Store Connect подготовьте App ID, provisioning profile и сертификат распространения; загрузка в App Store Connect не выполняется автоматически.</p></div><div class="admin-actions"><button type="button" class="admin-secondary" :disabled="queueingMobileBuild || refreshingMobileBuilds || busy || !iosReleaseBuildAvailable" :title="iosReleaseBuildAvailable ? '' : 'iOS runner или signing-профиль не настроен на сервере'" @click="queueMobileBuild('ios', 'release')">Собрать IPA</button></div></div>
      <div class="admin-panel-heading"><div><span class="eyebrow">Очередь сборок</span><p>Статус и приватные ссылки на готовые артефакты этой компании. Обновляется каждые 15 секунд, пока вкладка открыта.</p><p v-if="mobileArtifactRetentionDays !== null">Файлы хранятся {{ mobileArtifactRetentionDays }} дней после сборки. Срок хранения указан у каждой сборки.</p><p v-else class="admin-settings-warning">Срок хранения файлов не настроен на сервере. Скачать артефакты можно, пока они доступны.</p><p v-if="mobileBuildRefreshError" class="admin-orders-refresh-error" role="status">Автообновление не удалось: {{ mobileBuildRefreshError }}</p></div><div class="admin-actions"><button type="button" class="admin-link" :disabled="loadingTab || refreshingMobileBuilds" @click="() => refreshMobileBuilds()">{{ refreshingMobileBuilds ? 'Обновляем…' : 'Обновить статус' }}</button></div></div>
      <div v-if="mobileBuilds.length" class="admin-mobile-builds-desktop admin-table-wrap"><table class="admin-table"><thead><tr><th>Платформа</th><th>Дата</th><th>Статус</th><th>Результат</th></tr></thead><tbody><tr v-for="build in mobileBuilds" :key="build.id"><td>{{ build.platform === 'ios' ? 'iOS' : 'Android' }}</td><td>{{ new Date(build.created_at).toLocaleString('ru-RU') }}</td><td><span :class="['admin-status', build.status === 'succeeded' ? 'is-active' : ['failed', 'expired'].includes(build.status) ? 'is-off' : '']">{{ mobileBuildStatusLabels[build.status] }}</span></td><td><button v-if="build.status === 'succeeded'" type="button" class="admin-link" @click="downloadMobileBuild(build)">Скачать {{ build.platform === 'ios' ? 'IPA' : build.build_type === 'release' ? 'AAB' : 'APK' }}</button><small v-if="build.status === 'succeeded' && build.artifact_expires_at">{{ mobileArtifactExpirationLabel(build) }}</small><small v-else-if="build.error">{{ build.error }}</small><small v-else-if="build.status === 'expired'">Файл сборки удалён по сроку хранения. Запустите новую сборку для скачивания.</small><span v-else-if="build.status !== 'succeeded'">{{ mobileBuildStatusLabels[build.status] }}</span></td></tr></tbody></table></div>
      <div v-if="mobileBuilds.length" class="admin-mobile-builds-mobile" role="list" aria-label="Очередь мобильных сборок">
        <article v-for="build in mobileBuilds" :key="build.id" class="admin-record-card" role="listitem">
          <div class="admin-record-card-heading"><strong>{{ build.platform === 'ios' ? 'iOS' : 'Android' }} · {{ build.platform === 'ios' ? 'IPA' : build.build_type === 'release' ? 'AAB' : 'APK preview' }}</strong><span :class="['admin-status', build.status === 'succeeded' ? 'is-active' : ['failed', 'expired'].includes(build.status) ? 'is-off' : '']">{{ mobileBuildStatusLabels[build.status] }}</span></div>
          <small>{{ new Date(build.created_at).toLocaleString('ru-RU') }}</small>
          <small v-if="build.status === 'succeeded' && build.artifact_expires_at">{{ mobileArtifactExpirationLabel(build) }}</small>
          <small v-if="build.error">{{ build.error }}</small>
          <small v-else-if="build.status === 'expired'">Файл сборки удалён по сроку хранения. Запустите новую сборку для скачивания.</small>
          <div v-if="build.status === 'succeeded'" class="admin-record-card-actions"><button type="button" class="admin-secondary" @click="downloadMobileBuild(build)">Скачать {{ build.platform === 'ios' ? 'IPA' : build.build_type === 'release' ? 'AAB' : 'APK' }}</button></div>
        </article>
      </div>
      <p v-if="!mobileBuilds.length" class="admin-empty">{{ tabLoadFailed ? 'Не удалось загрузить очередь сборок. Повторите загрузку раздела.' : 'Сборок пока нет.' }}</p>
    </section>

    <section v-if="!loadingTab && tab==='delivery_zones' && !deliveryZonesLoaded" class="admin-panel">
      <p class="admin-empty">Зоны доставки не загрузились. Нажмите «Повторить загрузку» выше.</p>
    </section>
    <section v-if="!loadingTab && tab==='delivery_zones' && deliveryZonesLoaded" class="admin-panel">
      <div class="admin-panel-heading delivery-zones-panel-heading">
        <div><span class="eyebrow">Настройки доставки</span><h2>Зоны доставки</h2><p>Обведите на карте территорию, куда кафе доставляет заказы. Гости увидят выделенные зоны и получат уведомление, если выберут адрес за их пределами.</p></div>
        <div class="admin-actions"><button type="button" class="admin-secondary" :disabled="deliveryZonesSaving || !deliveryZonesDirty" @click="deliveryZonesJson = savedDeliveryZonesJson">Отменить изменения</button><button type="button" class="admin-primary" :disabled="deliveryZonesSaving || !deliveryZonesDirty || Boolean(deliveryZonesMetadataError)" @click="saveDeliveryZones">{{ deliveryZonesSaving ? 'Сохраняем…' : 'Сохранить зоны' }}</button></div>
      </div>
      <p v-if="deliveryZonesMetadataError" class="admin-settings-warning admin-span-2" role="alert">{{ deliveryZonesMetadataError }}</p>
      <DeliveryZonesEditor v-model="deliveryZonesJson" :location-query="settings.address" :tenant-slug="tenantSlug" />
      <p v-if="!deliveryZonesDirty && deliveryZoneCount" class="admin-status is-active" role="status">Сохранено зон: {{ deliveryZoneCount }}</p>
      <p v-if="deliveryZoneCount === 0" class="admin-settings-warning" role="status">Зоны ещё не заданы. Добавьте хотя бы одну зону, чтобы проверять адреса доставки по карте.</p>
    </section>

    <section v-if="!loadingTab && tab==='settings' && !settingsLoaded" class="admin-panel">
      <p class="admin-empty">Настройки не загрузились, поэтому форма скрыта, чтобы случайно не перезаписать данные. Нажмите «Повторить загрузку» выше.</p>
    </section>
    <section v-if="!loadingTab && tab==='settings' && settingsLoaded" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Компания</span><h2>Настройки сайта и заказов</h2><p>Управляйте витриной, доставкой, передачей заказов и мобильным приложением.</p><span v-if="settingsDirty" class="admin-status is-off" role="status">Есть несохранённые изменения</span></div></div>
      <form class="admin-settings-form" @submit.prevent="saveSettings">
        <fieldset class="admin-form-grid admin-settings-fields" :disabled="busy || testingIiko || syncingIikoMenu"><legend class="admin-sr-only">Настройки сайта и заказов</legend>
        <nav class="admin-settings-nav" aria-label="Разделы настроек">
          <a href="#settings-storefront">Витрина</a>
          <a href="#settings-delivery">Доставка</a>
          <a href="#settings-about">О компании</a>
          <a href="#settings-pos">Заказы и iiko</a>
          <a href="#settings-mobile">ID приложения</a>
          <a href="#settings-appearance">Цвета</a>
        </nav>
        <div id="settings-storefront" class="admin-form-section"><h3>Витрина и контакты</h3><p>Название и информация, которые увидят гости кафе.</p></div>
        <label>Название на сайте<input v-model="settings.storefront_name" maxlength="160" placeholder="Если пусто, используется название компании" /></label>
        <label>Телефон для заказов<input v-model="settings.phone" type="tel" maxlength="40" placeholder="+7 900 000-00-00" /></label>
        <label>Адрес или зона доставки<input v-model="settings.address" maxlength="255" placeholder="Город, район доставки" /></label>
        <label><input v-model="settings.accepts_delivery" type="checkbox" /> Принимать заказы с доставкой</label>
        <label><input v-model="settings.accepts_pickup" type="checkbox" /> Разрешить самовывоз</label>
        <p v-if="!settingsFulfillmentValid" class="admin-settings-warning admin-span-2" role="alert">Включите доставку или самовывоз. Сохранить настройки с обоими отключёнными способами нельзя.</p>
        <p v-if="settings.accepts_pickup" class="admin-span-2">Для самовывоза добавьте активный филиал с адресом; iiko-филиал можно связать с отдельной терминальной группой.</p>
        <label>Короткий слоган<input v-model="settings.tagline" maxlength="160" placeholder="Например: Готовим с любовью" /></label>
        <label>Заголовок на главной<input v-model="settings.hero_title" maxlength="160" placeholder="Закажите любимые блюда" /></label>
        <label class="admin-span-2">Описание на главной<textarea v-model="settings.hero_description" rows="3" maxlength="500" /></label>

        <div id="settings-delivery" class="admin-form-section"><h3>Доставка и заказ</h3><p>Сроки и пороги ниже применяются только к доставке.</p></div>
        <template v-if="settings.accepts_delivery">
          <label>Доставка от, минут<input v-model="settings.delivery_min_minutes" type="number" min="1" max="1440" /><small class="admin-field-help">Укажите целое число от 1 до 1 440 минут.</small></label>
          <label>Доставка до, минут<input v-model="settings.delivery_max_minutes" type="number" :min="Math.max(1, Number(settings.delivery_min_minutes) || 1)" max="1440" /><small class="admin-field-help">Верхняя граница должна быть не меньше нижней.</small></label>
          <label>Бесплатная доставка от, ₽<input v-model="settings.free_delivery_minimum" type="number" min="0" max="99999999.99" step="0.01" /></label>
          <label>Минимальная сумма заказа с доставкой, ₽<input v-model="settings.minimum_delivery_order_amount" type="number" min="0" max="99999999.99" step="0.01" placeholder="Без ограничения" /><small>Пустое поле или 0 отключает ограничение.</small></label>
        </template>
        <p v-else class="admin-span-2">Доставка отключена. Сохранённые сроки и пороги останутся в настройках и снова применятся, если включить доставку.</p>
        <label>Часы работы<input v-model="settings.opening_hours" placeholder="Например, ежедневно 10:00–22:00" maxlength="120" /></label>

        <div id="settings-about" class="admin-form-section"><h3>О компании</h3><p>Текстовый блок внизу витрины.</p></div>
        <label>Заголовок «О компании»<input v-model="settings.about_title" maxlength="160" /></label>
        <label class="admin-span-2">Текст «О компании»<textarea v-model="settings.about_text" rows="4" maxlength="5000" /></label>

        <div id="settings-pos" class="admin-form-section"><h3>Передача заказов</h3><p>Выберите тестовый режим или подключите iikoCloud.</p></div>
        <label class="admin-span-2">Источник отправки заказов<select v-model="settings.pos_adapter"><option value="fake">Тестовый адаптер</option><option value="iiko">iikoCloud</option></select></label>
        <template v-if="settings.pos_adapter === 'iiko'">
          <div class="admin-span-2"><span class="admin-status" :class="settings.iiko_api_key_configured ? 'is-active' : 'is-off'">{{ settings.iiko_api_key_configured ? 'API-ключ сохранён' : 'API-ключ не настроен' }}</span></div>
          <div class="admin-span-2"><span class="admin-status" :class="settings.iiko_server_credentials_configured ? 'is-active' : 'is-off'">{{ settings.iiko_server_credentials_configured ? 'Подключение iiko на сервере настроено' : 'На сервере платформы не настроено подключение iiko' }}</span><p v-if="!settings.iiko_server_credentials_configured" class="admin-field-help">Администратору платформы: задайте <code>IIKO_APP_ID</code> и <code>IIKO_CLIENT_SECRET</code> в окружении API и обновите конфигурацию Laravel. До этого касса не сможет принимать заказы.</p></div>
          <div class="admin-span-2"><span class="admin-status" :class="settings.iiko_webhook_configured ? 'is-active' : 'is-off'">{{ settings.iiko_webhook_configured ? 'Webhook настроен' : 'Статусы обновляются через polling' }}</span> <button type="button" class="admin-secondary" :disabled="busy || settingsDirty || !settings.iiko_api_key_configured || !settings.iiko_organization_id || !settings.iiko_webhook_endpoint_available" :title="iikoWebhookActionHint" @click="configureIikoWebhook">Настроить webhook статусов</button><p v-if="iikoWebhookActionHint" class="admin-field-help">{{ iikoWebhookActionHint }}</p></div>
          <label class="admin-span-2">API-ключ iikoWeb<input v-model="settings.iiko_api_key" type="password" autocomplete="new-password" maxlength="2048" placeholder="Введите ключ; пустое поле не меняет сохранённый" /></label>
          <div class="admin-span-2"><button type="button" class="admin-secondary" :disabled="testingIiko || busy || !settings.iiko_server_credentials_configured" :title="settings.iiko_server_credentials_configured ? '' : 'Сначала задайте IIKO_APP_ID и IIKO_CLIENT_SECRET на сервере платформы'" @click="testIikoConnection">{{ testingIiko ? 'Проверяем доступ…' : 'Проверить доступ и загрузить списки iiko' }}</button></div>
          <label>Организация iiko<select v-model="settings.iiko_organization_id" @change="onIikoOrganizationChange"><option value="">Выберите после проверки</option><option v-for="organization in iikoOrganizations" :key="organization.id" :value="organization.id">{{ organization.name }} · {{ organization.id }}</option></select><small class="admin-field-help">ID не длиннее 80 символов.</small></label>
          <label>Терминальная группа<select v-model="settings.iiko_terminal_group_id"><option value="">Выберите кассу</option><option v-for="group in iikoTerminalGroupOptions" :key="group.id" :value="group.id">{{ group.name }} · {{ group.id }}</option></select></label>
          <label>External menu<select v-model="settings.iiko_external_menu_id" @change="settings.iiko_price_category_id = ''"><option value="">Выберите меню</option><option v-for="menu in iikoMenuOptions" :key="menu.id" :value="menu.id">{{ menu.name || menu.id }}</option></select></label>
          <label>Категория цен<select v-model="settings.iiko_price_category_id"><option value="">Цена по умолчанию</option><option v-for="category in iikoPriceCategoryOptions" :key="category.id" :value="category.id">{{ category.name || category.id }}</option></select></label>
          <div class="admin-span-2"><button type="button" class="admin-secondary" :disabled="syncingIikoMenu || busy || settingsDirty || !settings.iiko_api_key_configured || !settings.iiko_organization_id || !settings.iiko_external_menu_id" :title="iikoMenuSyncActionHint" @click="syncIikoMenu">{{ syncingIikoMenu ? 'Импортируем меню…' : 'Импортировать меню iiko в каталог' }}</button><p v-if="iikoMenuSyncActionHint" class="admin-field-help">{{ iikoMenuSyncActionHint }}</p></div>
          <p class="admin-span-2">API-ключ хранится зашифрованным в БД компании. App ID и Client Secret задаются на сервере через IIKO_APP_ID и IIKO_CLIENT_SECRET. Импорт обновляет названия, категории, изображения, цены и iiko ID; отсутствующие в меню товары становятся недоступны.</p>
        </template>
        <div v-if="settings.iiko_api_key_configured" class="admin-span-2"><button type="button" class="admin-secondary" :disabled="busy || settingsDirty" :title="settingsDirty ? 'Сначала сохраните или отмените изменения' : ''" @click="deleteIikoApiKey($event)">Удалить сохранённый ключ iiko</button></div>

        <div id="settings-mobile" class="admin-form-section"><h3>Идентификатор приложения</h3><p>Используется при сборке Android и iOS. Очередь сборок доступна во вкладке «Приложение».</p></div>
        <label>Название мобильного приложения<input v-model="settings.mobile_app_name" maxlength="80" placeholder="Отображается под иконкой" /></label>
        <label>Идентификатор приложения<input v-model="settings.mobile_app_id" maxlength="160" pattern="[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+" placeholder="com.eda.company123" /><small class="admin-field-help">Каждая часть начинается с латинской буквы; используйте формат com.cafe.company.</small></label>

        <div id="settings-appearance" class="admin-form-section"><h3>Цвета витрины</h3><p>Основной фон и акцентный цвет кнопок.</p></div>
        <label>Основной цвет<input v-model="settings.primary_color" type="color" /></label>
        <label>Акцентный цвет<input v-model="settings.accent_color" type="color" /></label>
        <div class="admin-form-action"><button type="button" class="admin-secondary" :disabled="busy || !settingsDirty" @click="discardSettings">Отменить изменения</button><button class="admin-primary" :disabled="busy || !settingsDirty || !settingsFulfillmentValid" :title="!settingsFulfillmentValid ? 'Включите доставку или самовывоз' : ''">{{ busy?'Сохраняем…':settingsDirty?'Сохранить настройки':'Изменений нет' }}</button></div>
        </fieldset>
      </form>
    </section>
  </main>
</template>
