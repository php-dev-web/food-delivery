<script setup lang="ts">
import { onBeforeRouteLeave } from 'vue-router'
import type { PlatformIntegrationCard, PlatformIntegrationStatusResponse, PlatformIntegrationStatuses, PlatformProductionCheckKey, PlatformProductionChecks, PlatformRuntimeCheckKey, PlatformRuntimeCheckStatus, PlatformRuntimeStatus } from '~/types/platform-integrations'
import { formatCalendarDate } from '~/utils/calendar-date'

const { user, token, initialize, request, logout } = useAdminApi()
type Company = { id: number; name: string; slug: string; is_active: boolean; users_count: number; domains_count: number; orders_count: number; products_count: number; branches_count: number; subscription: { plan_name: string; status: string; starts_on: string | null; ends_on: string | null; max_products: number | null; max_branches: number | null; max_domains: number | null } | null }
type Plan = { id: number; name: string; slug: string; amount: string; currency: string; duration_days: number; max_products: number | null; max_branches: number | null; max_domains: number | null; is_active: boolean }
type PlanForm = { name: string; slug: string; amount: string; currency: string; duration_days: string; max_products: string; max_branches: string; max_domains: string; is_active: boolean }
type SubscriptionForm = { plan_name: string; status: string; starts_on: string; ends_on: string; max_products: string; max_branches: string; max_domains: string }
type CompanyPagination = { current_page: number; last_page: number; per_page: number; total: number; as_of_date: string }
const companies = ref<Company[]>([])
const companyPagination = ref<CompanyPagination>({ current_page: 1, last_page: 1, per_page: 50, total: 0, as_of_date: '' })
const companyTotalLabel = computed(() => {
  const total = companyPagination.value.total
  const remainder100 = total % 100
  const remainder10 = total % 10
  const noun = remainder100 >= 11 && remainder100 <= 14
    ? 'компаний'
    : remainder10 === 1
      ? 'компания'
      : remainder10 >= 2 && remainder10 <= 4
        ? 'компании'
        : 'компаний'

  return `${total.toLocaleString('ru-RU')} ${noun}`
})
const plans = ref<Plan[]>([])
const integrationStatuses = ref<PlatformIntegrationStatuses | null>(null)
const productionChecks = ref<PlatformProductionChecks | null>(null)
const runtimeStatus = ref<PlatformRuntimeStatus | null>(null)
const mailSetupIssues = ref<string[]>([])
const integrationStatusError = ref('')
const integrationStatusLoading = ref(false)
const mailTestLoading = ref(false)
const mailTestMessage = ref('')
const mailTestFailed = ref(false)
const planForms = reactive<Record<number, PlanForm>>({})
const companyNameForms = reactive<Record<number, string>>({})
const planForm = reactive({ name: '', slug: '', amount: '', currency: 'RUB', duration_days: '30', max_products: '', max_branches: '', max_domains: '', is_active: true })
const subscriptionForms = reactive<Record<number, SubscriptionForm>>({})
const form = reactive({ name: '', slug: '', adminName: '', adminEmail: '', adminPassword: '' })
const error = ref('')
const success = ref('')
const busy = ref(false)
const loading = ref(false)
const loadFailed = ref(false)
const companyQuery = ref('')
const companyStatus = ref('all')
const appliedCompanyQuery = ref('')
const appliedCompanyStatus = ref('all')
const companyPage = ref(1)
const savingSubscriptionId = ref<number | null>(null)
const savingCompanyNameId = ref<number | null>(null)
const togglingCompanyId = ref<number | null>(null)
const companyListMutationBusy = computed(() => savingSubscriptionId.value !== null || savingCompanyNameId.value !== null || togglingCompanyId.value !== null)
let loadSequence = 0
let allowDraftLeave = false

const integrationCards: PlatformIntegrationCard[] = [
  { key: 'reverse_geocoding', title: 'Адреса на карте', description: 'Поиск адреса кафе для настройки зон и определение адреса по выбранной точке.', environment: 'PHOTON_GEOCODER_URL · PHOTON_GEOCODER_PROXY' },
  { key: 'mail', title: 'Почта владельцев', description: 'Подтверждение email, восстановление доступа и проверка SMTP отправкой письма на вашу учётную запись.', environment: 'MAIL_MAILER=smtp · MAIL_HOST · MAIL_FROM_ADDRESS' },
  { key: 'platform_domain', title: 'Домены кафе', description: 'Цель DNS для подключения собственных доменов.', environment: 'PLATFORM_DOMAIN_TARGET' },
  { key: 'yookassa', title: 'Оплата тарифов', description: 'Приём и проверка платежей через YooKassa.', environment: 'YOOKASSA_SHOP_ID · YOOKASSA_SECRET_KEY · HTTPS return URL' },
  { key: 'iiko', title: 'Касса iiko', description: 'Серверные реквизиты приложения iikoCloud.', environment: 'IIKO_APP_ID · IIKO_CLIENT_SECRET' },
  { key: 'android_signing', title: 'Android release', description: 'Переменные подписи заданы; наличие keystore на worker проверяется отдельно.', environment: 'MOBILE_ANDROID_KEYSTORE_PATH · signing credentials' },
  { key: 'ios_signing', title: 'iOS release', description: 'Параметры подписи IPA; сертификат и профиль проверяются на macOS worker.', environment: 'MOBILE_IOS_TEAM_ID · provisioning profile · signing identity' }
]

const productionCheckCards: Array<{ key: PlatformProductionCheckKey; title: string; description: string; environment: string }> = [
  { key: 'debug_disabled', title: 'Отладка выключена', description: 'Подробные ошибки приложения не должны быть доступны посетителям.', environment: 'APP_DEBUG=false' },
  { key: 'app_url_https', title: 'Защищённый адрес API', description: 'Основной адрес приложения должен использовать HTTPS.', environment: 'APP_URL=https://…' },
  { key: 'platform_frontend_url_https', title: 'Защищённый адрес кабинета', description: 'Ссылки входа, подтверждения email и приглашений должны вести на HTTPS.', environment: 'PLATFORM_FRONTEND_URL=https://…' },
  { key: 'geocoder_transport_secure', title: 'Защищённое соединение с геокодером', description: 'Удалённый геокодер должен использовать HTTPS; HTTP допустим только для локального сервиса.', environment: 'PHOTON_GEOCODER_URL' },
  { key: 'production_geocoder_endpoint', title: 'Выделенный геокодер', description: 'Общий публичный демон может ограничивать запросы и не гарантирует доступность.', environment: 'PHOTON_GEOCODER_URL · PHOTON_GEOCODER_PROXY' },
  { key: 'persistent_queue', title: 'Фоновая очередь', description: 'Задачи заказов и сборки приложений должны переживать перезапуск API.', environment: 'QUEUE_CONNECTION=database или redis' },
  { key: 'order_personal_data_retention', title: 'Срок хранения данных заказов', description: 'Сначала утвердите срок хранения телефонов и адресов с учётом резервных копий.', environment: 'ORDER_PERSONAL_DATA_RETENTION_DAYS=…' }
]
const productionCheckFailureCount = computed(() => productionChecks.value
  ? Object.values(productionChecks.value).filter(ready => !ready).length
  : null)
const runtimeCheckCards: Array<{ key: PlatformRuntimeCheckKey; title: string; description: string }> = [
  { key: 'database_connection', title: 'Подключение к БД', description: 'API может открыть соединение с основной базой.' },
  { key: 'database_migrations', title: 'Миграции базы', description: 'В базе применены все миграции приложения.' },
  { key: 'public_image_storage', title: 'Хранилище фотографий', description: 'Публичный каталог доступен приложению на чтение и запись.' },
  { key: 'queue_backend', title: 'Очередь задач', description: 'Настроенное хранилище очереди отвечает на запрос.' },
  { key: 'persistent_cache_locks', title: 'Блокировки задач', description: 'Кэш поддерживает межпроцессные блокировки.' },
  { key: 'queue_table', title: 'Основная очередь в базе', description: 'Для database queue существует таблица jobs.' },
  { key: 'mobile_build_queue_table', title: 'Очередь мобильных сборок', description: 'Worker сборок может получить задания из настроенной очереди.' },
  { key: 'mobile_build_reservation_window', title: 'Окно сборки', description: 'Резервирование задания дольше максимального времени сборки.' },
  { key: 'failed_jobs_table', title: 'Ошибки очереди', description: 'Для database failed-job драйвера существует таблица failed_jobs.' },
  { key: 'geocoder_endpoints', title: 'Поиск адреса', description: 'Сервер отвечает на поиск адреса и обратное определение адреса.' },
]
const runtimeAttentionCount = computed(() => runtimeStatus.value
  ? Object.values(runtimeStatus.value.checks).filter(status => status === 'attention' || status === 'unavailable').length
  : null)

function runtimeStatusLabel(status: PlatformRuntimeCheckStatus): string {
  if (status === 'ready') return 'Работает'
  if (status === 'not_applicable') return 'Не используется'
  if (status === 'unavailable') return 'Не удалось проверить'
  return 'Нужно внимание'
}

const mailSetupIssueLabels: Record<string, string> = {
  'MAIL_MAILER must be smtp.': 'Укажите MAIL_MAILER=smtp.',
  'MAIL_URL must be a valid smtp:// or smtps:// URL.': 'Проверьте формат MAIL_URL: нужен smtp:// или smtps:// адрес.',
  'Set MAIL_HOST to the SMTP server hostname.': 'Укажите имя SMTP-сервера в MAIL_HOST.',
  'Set MAIL_PORT to a number from 1 to 65535.': 'Укажите порт SMTP в MAIL_PORT (от 1 до 65535).',
  'MAIL_SCHEME must be empty, smtp, or smtps.': 'Оставьте MAIL_SCHEME пустым или укажите smtp либо smtps.',
  'Set MAIL_TIMEOUT to a value from 1 to 120 seconds.': 'Задайте MAIL_TIMEOUT от 1 до 120 секунд.',
  'Set MAIL_FROM_ADDRESS to a valid, non-placeholder sender address.': 'Укажите реальный адрес отправителя в MAIL_FROM_ADDRESS.'
}

function mailSetupIssueLabel(issue: string): string {
  return mailSetupIssueLabels[issue] || 'Проверьте настройки SMTP и обновите конфигурационный кэш.'
}

const companyTableHasDrafts = computed(() => companies.value.some(company => isSubscriptionFormDirty(company.id) || isCompanyNameDirty(company)))
const unsavedDraftCount = computed(() => companies.value.filter(company => isSubscriptionFormDirty(company.id)).length + plans.value.filter(plan => isPlanFormDirty(plan.id)).length)
const unsavedCompanyNameCount = computed(() => companies.value.filter(company => isCompanyNameDirty(company)).length)
const companyCreationFormDirty = computed(() => Object.values(form).some(value => value.trim() !== ''))
const planCreationFormDirty = computed(() => planForm.name.trim() !== ''
  || planForm.slug.trim() !== ''
  || planForm.amount.trim() !== ''
  || planForm.currency !== 'RUB'
  || planForm.duration_days !== '30'
  || planForm.max_products.trim() !== ''
  || planForm.max_branches.trim() !== ''
  || planForm.max_domains.trim() !== ''
  || !planForm.is_active)
const hasUnsavedDrafts = computed(() => unsavedDraftCount.value > 0 || unsavedCompanyNameCount.value > 0 || companyCreationFormDirty.value || planCreationFormDirty.value)
const unsavedDraftLabel = computed(() => {
  const count = unsavedDraftCount.value
  const lastTwo = count % 100
  if (lastTwo >= 11 && lastTwo <= 14) return 'строк'
  const last = count % 10
  return last === 1 ? 'строка' : last >= 2 && last <= 4 ? 'строки' : 'строк'
})
const unsavedDraftSummary = computed(() => {
  const parts: string[] = []
  if (unsavedDraftCount.value) parts.push(`строки тарифов и подписок: ${unsavedDraftCount.value} ${unsavedDraftLabel.value}`)
  if (unsavedCompanyNameCount.value) parts.push(`названия компаний: ${unsavedCompanyNameCount.value}`)
  if (companyCreationFormDirty.value) parts.push('форма создания компании')
  if (planCreationFormDirty.value) parts.push('форма создания тарифа')
  return parts.join('; ')
})

function confirmDiscardDrafts() {
  return !hasUnsavedDrafts.value || window.confirm('Есть несохранённые изменения. Покинуть страницу без сохранения?')
}

function guardUnsavedDraftsBeforeUnload(event: BeforeUnloadEvent) {
  if (!hasUnsavedDrafts.value) return
  event.preventDefault()
  event.returnValue = ''
}

onBeforeRouteLeave(() => allowDraftLeave || !token.value || confirmDiscardDrafts())

function planFormFrom(plan: Plan): PlanForm {
  return {
    name: plan.name,
    slug: plan.slug,
    amount: String(plan.amount),
    currency: plan.currency,
    duration_days: String(plan.duration_days),
    max_products: plan.max_products == null ? '' : String(plan.max_products),
    max_branches: plan.max_branches == null ? '' : String(plan.max_branches),
    max_domains: plan.max_domains == null ? '' : String(plan.max_domains),
    is_active: plan.is_active
  }
}

function subscriptionFormFrom(company: Company): SubscriptionForm {
  const subscription = company.subscription
  return {
    plan_name: subscription?.plan_name || '',
    status: subscription?.status || 'suspended',
    starts_on: subscription?.starts_on?.slice(0, 10) || '',
    ends_on: subscription?.ends_on?.slice(0, 10) || '',
    max_products: subscription?.max_products == null ? '' : String(subscription.max_products),
    max_branches: subscription?.max_branches == null ? '' : String(subscription.max_branches),
    max_domains: subscription?.max_domains == null ? '' : String(subscription.max_domains)
  }
}

function isCompanyNameDirty(company: Company) {
  return typeof companyNameForms[company.id] === 'string' && companyNameForms[company.id]?.trim() !== company.name
}

function changedDraftFields<T extends Record<string, string | number | boolean>>(
  current: T | undefined,
  baseline: T | undefined
): Partial<T> {
  const changes: Partial<T> = {}
  if (!current || !baseline) return changes

  for (const key of Object.keys(baseline) as Array<keyof T>) {
    if (current[key] !== baseline[key]) Object.assign(changes, { [key]: current[key] })
  }

  return changes
}

function isPlanFormDirty(planId: number) {
  const plan = plans.value.find(item => item.id === planId)
  const form = planForms[planId]
  return !!plan && !!form && JSON.stringify(form) !== JSON.stringify(planFormFrom(plan))
}

function isSubscriptionFormDirty(companyId: number) {
  const company = companies.value.find(item => item.id === companyId)
  const form = subscriptionForms[companyId]
  return !!company && !!form && JSON.stringify(form) !== JSON.stringify(subscriptionFormFrom(company))
}

function optionalLimitError(value: string, maximum: number, label: string): string | null {
  if (value.trim() === '') return null
  const parsed = Number(value)
  if (!Number.isSafeInteger(parsed) || parsed < 0 || parsed > maximum) {
    return `${label}: укажите целое число от 0 до ${maximum.toLocaleString('ru-RU')} или оставьте поле пустым.`
  }
  return null
}

function planFormError(value: PlanForm): string | null {
  if (!value.name.trim() || value.name.length > 80) return 'Укажите название тарифа длиной до 80 символов.'
  if (value.currency !== 'RUB') return 'Для тарифов сейчас доступна только валюта RUB.'
  if (!/^\d+(?:\.\d{0,2})?$/.test(value.amount.trim())) return 'Укажите цену в рублях с точностью до копеек.'
  const amount = Number(value.amount)
  if (!Number.isFinite(amount) || amount < 0 || amount > 99_999_999.99) return 'Цена должна быть от 0 до 99 999 999,99 ₽.'
  const duration = Number(value.duration_days)
  if (!Number.isSafeInteger(duration) || duration < 1 || duration > 3660) return 'Срок тарифа должен быть целым числом от 1 до 3 660 дней.'
  return optionalLimitError(value.max_products, 1_000_000, 'Лимит блюд')
    || optionalLimitError(value.max_branches, 100_000, 'Лимит филиалов')
    || optionalLimitError(value.max_domains, 100_000, 'Лимит доменов')
}

function subscriptionFormError(value: SubscriptionForm): string | null {
  if (!value.plan_name.trim() || value.plan_name.length > 80) return 'Укажите название тарифа длиной до 80 символов.'
  if (!['trialing', 'active', 'suspended', 'cancelled'].includes(value.status)) return 'Выберите допустимый статус тарифа.'
  if (value.ends_on && !value.starts_on) return 'Укажите дату начала тарифа, если задана дата окончания.'
  if (value.starts_on && value.ends_on && value.starts_on > value.ends_on) return 'Дата начала не может быть позже даты окончания.'
  return optionalLimitError(value.max_products, 1_000_000, 'Лимит блюд')
    || optionalLimitError(value.max_branches, 100_000, 'Лимит филиалов')
    || optionalLimitError(value.max_domains, 100_000, 'Лимит доменов')
}

function errorMessage(value: unknown) {
  return value instanceof Error ? value.message : 'Не удалось выполнить запрос. Попробуйте ещё раз.'
}

async function load() {
  const requestSequence = ++loadSequence
  loading.value = true
  error.value = ''
  try {
    const planDrafts = new Map<number, Partial<PlanForm>>()
    for (const plan of plans.value) {
      const changes = changedDraftFields(planForms[plan.id], planFormFrom(plan))
      if (Object.keys(changes).length) planDrafts.set(plan.id, changes)
    }
    const subscriptionDrafts = new Map<number, Partial<SubscriptionForm>>()
    const companyNameDrafts = new Map<number, string>()
    for (const company of companies.value) {
      const changes = changedDraftFields(subscriptionForms[company.id], subscriptionFormFrom(company))
      if (Object.keys(changes).length) subscriptionDrafts.set(company.id, changes)
      if (isCompanyNameDirty(company)) companyNameDrafts.set(company.id, companyNameForms[company.id]!)
    }
    const params = new URLSearchParams({
      page: String(companyPage.value),
      per_page: '50',
      search: appliedCompanyQuery.value,
      access: appliedCompanyStatus.value
    })
    const [result, planResult] = await Promise.all([
      request<{ companies: Company[]; pagination: CompanyPagination }>(`/platform/companies?${params.toString()}`),
      request<{ plans: Plan[] }>('/platform/plans')
    ])
    if (requestSequence !== loadSequence) return
    if (result.pagination.total > 0 && companyPage.value > result.pagination.last_page) {
      companyPage.value = result.pagination.last_page
      return await load()
    }
    companies.value = result.companies
    companyPagination.value = result.pagination
    plans.value = planResult.plans
    loadFailed.value = false
    for (const plan of plans.value) {
      planForms[plan.id] = { ...planFormFrom(plan), ...planDrafts.get(plan.id) }
    }
    for (const company of result.companies) {
      subscriptionForms[company.id] = { ...subscriptionFormFrom(company), ...subscriptionDrafts.get(company.id) }
      companyNameForms[company.id] = companyNameDrafts.get(company.id) ?? company.name
    }
  } catch (e: unknown) {
    if (requestSequence === loadSequence) {
      loadFailed.value = true
      throw e
    }
  } finally {
    if (requestSequence === loadSequence) loading.value = false
  }
}

function discardVisibleCompanyTableDrafts() {
  for (const company of companies.value) {
    companyNameForms[company.id] = company.name
    subscriptionForms[company.id] = subscriptionFormFrom(company)
  }
}

function confirmCompanyListChange() {
  if (!companyTableHasDrafts.value) return true
  if (!window.confirm('В таблице есть несохранённые изменения. Отбросить их и продолжить?')) return false
  discardVisibleCompanyTableDrafts()
  return true
}

async function applyCompanyFilters() {
  if (loading.value || companyListMutationBusy.value) return
  const nextQuery = companyQuery.value.trim()
  if (nextQuery === appliedCompanyQuery.value && companyStatus.value === appliedCompanyStatus.value && companyPage.value === 1) return
  if (!confirmCompanyListChange()) return
  appliedCompanyQuery.value = nextQuery
  appliedCompanyStatus.value = companyStatus.value
  companyPage.value = 1
  await load()
}

async function clearCompanyFilters() {
  if (loading.value || companyListMutationBusy.value) return
  if (!confirmCompanyListChange()) return
  companyQuery.value = ''
  companyStatus.value = 'all'
  appliedCompanyQuery.value = ''
  appliedCompanyStatus.value = 'all'
  companyPage.value = 1
  await load()
}

async function changeCompanyPage(page: number) {
  if (loading.value || companyListMutationBusy.value) return
  if (page < 1 || page > companyPagination.value.last_page || page === companyPage.value) return
  if (!confirmCompanyListChange()) return
  companyPage.value = page
  await load()
}

async function loadIntegrationStatuses() {
  integrationStatusLoading.value = true
  integrationStatusError.value = ''
  try {
    const result = await request<PlatformIntegrationStatusResponse>('/platform/integrations?refresh=1')
    integrationStatuses.value = result.integrations
    productionChecks.value = result.production_checks
    runtimeStatus.value = result.runtime
    mailSetupIssues.value = Array.isArray(result.mail_setup_issues) ? result.mail_setup_issues.filter((issue): issue is string => typeof issue === 'string') : []
  } catch {
    integrationStatusError.value = 'Не удалось загрузить системные статусы. Повторите запрос.'
  } finally {
    integrationStatusLoading.value = false
  }
}

async function sendMailTest() {
  if (mailTestLoading.value || !integrationStatuses.value?.mail) return
  mailTestLoading.value = true
  mailTestMessage.value = ''
  mailTestFailed.value = false
  try {
    const result = await request<{ message: string }>('/platform/integrations/mail/test', { method: 'POST' })
    mailTestMessage.value = result.message
  } catch (e: unknown) {
    mailTestFailed.value = true
    mailTestMessage.value = errorMessage(e)
  } finally {
    mailTestLoading.value = false
  }
}

onMounted(async () => {
  window.addEventListener('beforeunload', guardUnsavedDraftsBeforeUnload)
  initialize()
  await nextTick()
  if (!token.value || !user.value?.is_platform_admin) return navigateTo('/admin/login')
  try {
    await load()
    void loadIntegrationStatuses()
  } catch (e: unknown) { error.value = errorMessage(e) }
})
onUnmounted(() => window.removeEventListener('beforeunload', guardUnsavedDraftsBeforeUnload))

async function logoutPlatform() {
  if (!confirmDiscardDrafts()) return
  allowDraftLeave = true
  try { await logout() } finally { allowDraftLeave = false }
}

async function refreshAfterMutation(message: string) {
  success.value = message
  try {
    await load()
  } catch {
    success.value = ''
    error.value = `${message} Список не удалось обновить. Нажмите «Повторить» выше.`
  }
}

function planPayload(value: PlanForm) {
  return { ...value, amount: Number(value.amount), duration_days: Number(value.duration_days),
    max_products: value.max_products === '' ? null : Number(value.max_products),
    max_branches: value.max_branches === '' ? null : Number(value.max_branches),
    max_domains: value.max_domains === '' ? null : Number(value.max_domains) }
}
async function createPlan() {
  busy.value = true; error.value = ''; success.value = ''
  try {
    await request('/platform/plans', { method: 'POST', body: planPayload(planForm) })
    Object.assign(planForm, { name: '', slug: '', amount: '', currency: 'RUB', duration_days: '30', max_products: '', max_branches: '', max_domains: '', is_active: true })
    await refreshAfterMutation('Тариф создан.')
  } catch (e: unknown) { error.value = errorMessage(e) } finally { busy.value = false }
}
async function savePlan(plan: Plan) {
  const formValue = planForms[plan.id]
  if (!formValue) { error.value = 'Не удалось найти форму тарифа.'; success.value = ''; return }
  const validationError = planFormError(formValue)
  if (validationError) { error.value = validationError; success.value = ''; return }
  busy.value = true; error.value = ''; success.value = ''
  try {
    await request('/platform/plans/' + plan.id, { method: 'PATCH', body: planPayload(formValue) })
    await refreshAfterMutation(`Тариф «${plan.name}» сохранён.`)
  } catch (e: unknown) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function createCompany() {
  busy.value = true; error.value = ''; success.value = ''
  try {
    const result = await request<{ owner_account_created: boolean; owner_email_verification_required: boolean; trial_ends_on: string }>('/platform/companies', { method: 'POST', body: { name: form.name, slug: form.slug, admin: { name: form.adminName, email: form.adminEmail, password: form.adminPassword } } })
    Object.assign(form, { name: '', slug: '', adminName: '', adminEmail: '', adminPassword: '' })
    const trialEndLabel = formatCalendarDate(result.trial_ends_on)
    await refreshAfterMutation(result.owner_account_created
      ? `Компания создана на ограниченный пробный период до ${trialEndLabel}. Новый владелец может войти с указанным email и паролем.`
      : result.owner_email_verification_required
        ? `Компания создана на ограниченный пробный период до ${trialEndLabel} и привязана к существующему аккаунту. Владелец должен подтвердить email перед входом; на странице входа можно запросить письмо повторно. Используется его текущий пароль.`
        : `Компания создана на ограниченный пробный период до ${trialEndLabel} и привязана к существующему аккаунту. Для входа используется его текущий пароль.`)
  } catch (e: unknown) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function toggle(company: Company) {
  if (togglingCompanyId.value !== null) return
  const action = company.is_active ? 'приостановить' : 'снова включить'
  const impact = company.is_active
    ? 'Сотрудники компании не смогут работать с кабинетом, а посетители — оформить заказ.'
    : 'Доступ к кабинету и оформлению заказов будет восстановлен.'
  if (!window.confirm(`Вы действительно хотите ${action} компанию «${company.name}»? ${impact}`)) return
  togglingCompanyId.value = company.id; error.value = ''; success.value = ''
  try {
    await request(`/platform/companies/${company.id}`, { method: 'PATCH', body: { is_active: !company.is_active } })
    await refreshAfterMutation(company.is_active ? 'Компания приостановлена.' : 'Компания снова активна.')
  } catch (e: unknown) { error.value = errorMessage(e) } finally { togglingCompanyId.value = null }
}

async function saveCompanyName(company: Company) {
  if (savingCompanyNameId.value !== null) return
  const name = (companyNameForms[company.id] ?? '').trim()
  if (!name) { error.value = 'Название компании не может быть пустым.'; success.value = ''; return }
  if (name.length > 160) { error.value = 'Название компании должно быть не длиннее 160 символов.'; success.value = ''; return }
  if (name === company.name) return
  savingCompanyNameId.value = company.id; error.value = ''; success.value = ''
  try {
    await request(`/platform/companies/${company.id}`, { method: 'PATCH', body: { name } })
    companyNameForms[company.id] = name
    await refreshAfterMutation(`Название компании сохранено: «${name}».`)
  } catch (e: unknown) { error.value = errorMessage(e) } finally { savingCompanyNameId.value = null }
}

function discardCompanyName(company: Company) {
  companyNameForms[company.id] = company.name
}

async function saveSubscription(company: Company) {
  if (savingSubscriptionId.value !== null) return
  const subscription = subscriptionForms[company.id]
  if (!subscription) { error.value = 'Не удалось найти форму тарифа компании.'; success.value = ''; return }
  const validationError = subscriptionFormError(subscription)
  if (validationError) { error.value = validationError; success.value = ''; return }
  savingSubscriptionId.value = company.id; error.value = ''; success.value = ''
  try {
    await request(`/platform/companies/${company.id}`, {
      method: 'PATCH',
      body: { subscription: {
        ...subscription,
        starts_on: subscription.starts_on || null,
        ends_on: subscription.ends_on || null,
        max_products: subscription.max_products === '' ? null : Number(subscription.max_products),
        max_branches: subscription.max_branches === '' ? null : Number(subscription.max_branches),
        max_domains: subscription.max_domains === '' ? null : Number(subscription.max_domains)
      } }
    })
    await refreshAfterMutation(`Тариф компании «${company.name}» сохранён.`)
  } catch (e: unknown) { error.value = errorMessage(e) } finally { savingSubscriptionId.value = null }
}

function effectiveAccess(company: Company) {
  if (!company.is_active) return { label: 'Компания отключена', active: false }
  const subscription = company.subscription
  if (!subscription) return { label: 'Тариф не назначен', active: false }
  const today = companyPagination.value.as_of_date
  if (subscription.starts_on && subscription.starts_on.slice(0, 10) > today) return { label: 'Начнётся позже', active: false }
  if (subscription.ends_on && subscription.ends_on.slice(0, 10) < today) return { label: 'Срок истёк', active: false }
  if (subscription.status === 'trialing') return { label: 'Пробный период', active: true }
  if (subscription.status === 'active') return { label: 'Тариф активен', active: true }
  return { label: subscription.status === 'suspended' ? 'Тариф приостановлен' : 'Тариф отменён', active: false }
}
</script>

<template>
  <main class="admin-shell page-shell">
    <header class="admin-topbar"><a class="brand" href="/"><span class="brand-mark">Л</span><span>еда</span></a><div class="admin-user"><span>{{ user?.email }}</span><button class="admin-link" @click="logoutPlatform">Выйти</button></div></header>
    <div class="admin-title"><div><span class="eyebrow"><i /> Платформа</span><h1>Компании</h1><p>Управление компаниями, тарифами и подключением сайтов.</p></div><b class="admin-count">{{ companyTotalLabel }}</b></div>
    <div v-if="error" class="admin-error" role="alert"><span>{{ error }}</span><button class="admin-link" type="button" @click="load">Повторить</button></div>
    <p v-if="success" class="admin-success" role="status">{{ success }}</p>
    <p v-if="hasUnsavedDrafts" class="admin-notice" role="status">Есть несохранённые изменения ({{ unsavedDraftSummary }}). Сохраните изменённые строки или завершите формы перед выходом.</p>
    <section class="admin-panel" aria-labelledby="platform-production-checks-title">
      <div class="admin-panel-heading"><div><span class="eyebrow">Перед запуском</span><h2 id="platform-production-checks-title">Обязательные настройки production</h2><p>Проверяется конфигурация API без вывода секретов. Эти настройки не проверяют подключение к БД и доступность внешних сервисов.</p></div></div>
      <div v-if="integrationStatusLoading && !productionChecks" class="admin-loading" role="status"><span class="admin-loading-indicator" /> Проверяем настройки…</div>
      <div v-else-if="productionChecks" class="admin-integration-grid">
        <article v-for="check in productionCheckCards" :key="check.key" class="admin-integration-card">
          <div class="admin-integration-card-heading"><strong>{{ check.title }}</strong><span :class="['admin-integration-status', productionChecks[check.key] ? 'is-configured' : 'is-missing']">{{ productionChecks[check.key] ? 'Готово' : 'Нужно настроить' }}</span></div>
          <p>{{ check.description }}</p>
          <code>{{ check.environment }}</code>
        </article>
      </div>
      <p v-else class="admin-empty">Проверки пока недоступны. Нажмите «Обновить статусы» в разделе интеграций.</p>
      <p v-if="productionCheckFailureCount !== null" :class="productionCheckFailureCount ? 'admin-settings-warning' : 'admin-success'" role="status">{{ productionCheckFailureCount ? `Настроек требуют внимания: ${productionCheckFailureCount}.` : 'Все обязательные проверки конфигурации пройдены.' }} Для проверки БД, миграций, очереди и сетевой доступности выполните <code>APP_ENV=production php artisan runtime:preflight</code> на сервере.</p>
    </section>
    <section class="admin-panel" aria-labelledby="platform-integrations-title">
      <div class="admin-panel-heading">
        <div><span class="eyebrow">Конфигурация сервера</span><h2 id="platform-integrations-title">Интеграции</h2><p>Статус по параметрам API. Секреты не передаются в браузер; SMTP дополнительно можно проверить письмом на свою учётную запись.</p></div>
        <button class="admin-secondary" type="button" :disabled="integrationStatusLoading" @click="loadIntegrationStatuses">{{ integrationStatusLoading ? 'Проверяем…' : 'Обновить статусы' }}</button>
      </div>
      <p v-if="integrationStatusError" class="admin-orders-refresh-error" role="alert">{{ integrationStatusError }}</p>
      <div v-if="integrationStatusLoading && !integrationStatuses" class="admin-loading" role="status"><span class="admin-loading-indicator" /> Загружаем статусы интеграций…</div>
      <div v-else-if="integrationStatuses" class="admin-integration-grid">
        <article v-for="card in integrationCards" :key="card.key" class="admin-integration-card">
          <div class="admin-integration-card-heading"><strong>{{ card.title }}</strong><span :class="['admin-integration-status', integrationStatuses?.[card.key] ? 'is-configured' : 'is-missing']">{{ integrationStatuses?.[card.key] ? 'Настроено' : 'Не настроено' }}</span></div>
          <p>{{ card.description }}</p>
          <code>{{ card.environment }}</code>
          <ul v-if="card.key === 'mail' && !integrationStatuses.mail && mailSetupIssues.length" class="admin-integration-setup-issues">
            <li v-for="issue in mailSetupIssues" :key="issue">{{ mailSetupIssueLabel(issue) }}</li>
          </ul>
          <template v-if="card.key === 'mail' && integrationStatuses.mail">
            <button class="admin-secondary" type="button" :disabled="mailTestLoading" @click="sendMailTest">{{ mailTestLoading ? 'Отправляем…' : 'Отправить тестовое письмо себе' }}</button>
            <p v-if="mailTestMessage" :class="['admin-integration-test-message', { 'is-error': mailTestFailed }]" role="status">{{ mailTestMessage }}</p>
          </template>
        </article>
      </div>
      <p v-else class="admin-empty">Статусы пока недоступны. Нажмите «Обновить статусы».</p>
    </section>
    <section class="admin-panel" aria-labelledby="platform-runtime-title">
      <div class="admin-panel-heading">
        <div><span class="eyebrow">Текущая доступность</span><h2 id="platform-runtime-title">Сервисы приложения</h2><p>Проверяем соединения и таблицы на сервере. Результат не заменяет production-проверку настроек выше.</p></div>
        <div class="admin-actions"><span v-if="runtimeStatus" class="admin-status" :class="runtimeAttentionCount ? 'is-off' : 'is-active'">{{ runtimeStatus.environment }} · {{ runtimeAttentionCount ? `внимание: ${runtimeAttentionCount}` : 'все проверки пройдены' }}</span><span v-if="runtimeStatus" class="admin-field-help">Проверено {{ new Date(runtimeStatus.checked_at).toLocaleString('ru-RU') }}</span></div>
      </div>
      <div v-if="integrationStatusLoading && !runtimeStatus" class="admin-loading" role="status"><span class="admin-loading-indicator" /> Проверяем сервисы…</div>
      <div v-else-if="runtimeStatus" class="admin-integration-grid">
        <article v-for="check in runtimeCheckCards" :key="check.key" class="admin-integration-card">
          <div class="admin-integration-card-heading"><strong>{{ check.title }}</strong><span :class="['admin-integration-status', runtimeStatus.checks[check.key] === 'ready' ? 'is-configured' : runtimeStatus.checks[check.key] === 'not_applicable' ? '' : 'is-missing']">{{ runtimeStatusLabel(runtimeStatus.checks[check.key]) }}</span></div>
          <p>{{ check.description }}</p>
          <small v-if="check.key === 'database_migrations' && runtimeStatus.pending_migrations !== null">{{ runtimeStatus.pending_migrations ? `Ожидают применения: ${runtimeStatus.pending_migrations}` : 'Ожидающих миграций нет' }}</small>
          <small v-if="check.key === 'database_connection' && runtimeStatus.checks.database_connection !== 'ready' && runtimeStatus.database_hint">{{ runtimeStatus.database_hint }}</small>
        </article>
      </div>
      <p v-else class="admin-empty">Не удалось получить состояние сервисов. Нажмите «Обновить статусы».</p>
      <p v-if="runtimeAttentionCount" class="admin-settings-warning" role="status">Некоторые сервисы недоступны или требуют настройки. Обновите статусы после изменений на сервере.</p>
    </section>
    <section class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Новый клиент</span><h2>Подключить компанию</h2><p>Новая компания начнёт с ограниченного пробного периода. Его срок и лимиты задаются конфигурацией сервера; дату окончания покажем после создания.</p></div></div>
      <form @submit.prevent="createCompany">
        <fieldset class="admin-form-grid admin-control-fieldset" :disabled="busy"><legend class="admin-sr-only">Данные новой компании</legend>
        <label>Название компании<input v-model="form.name" autocomplete="organization" maxlength="160" required /></label>
        <label>Короткий адрес компании<input v-model="form.slug" minlength="2" maxlength="63" pattern="[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?" autocomplete="off" required /><small class="admin-field-help">Адрес ссылки кафе: латинские буквы, цифры и дефис, от 2 до 63 символов. Служебные адреса admin, api и platform зарезервированы.</small></label>
        <label>Имя владельца<input v-model="form.adminName" autocomplete="name" maxlength="160" /><small class="admin-field-help">Нужно только для нового аккаунта. Если email уже зарегистрирован, оставьте поле пустым.</small></label>
        <label>Email владельца<input v-model="form.adminEmail" type="email" autocomplete="email" maxlength="255" required /><small class="admin-field-help">Если email уже зарегистрирован, компания будет привязана к существующему аккаунту.</small></label>
        <label>Пароль владельца<input v-model="form.adminPassword" type="password" minlength="12" maxlength="255" autocomplete="new-password" /><small class="admin-field-help">Укажите пароль только для нового аккаунта (минимум 12 символов). Если email уже зарегистрирован, оставьте поле пустым: текущий пароль сохранится.</small></label>
        <div class="admin-form-action"><button class="admin-primary" type="submit">{{ busy ? 'Создаём…' : 'Создать компанию' }}</button></div>
        </fieldset>
      </form>
    </section>
    <section class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Клиенты</span><h2>Все компании</h2></div><button class="admin-secondary" type="button" :disabled="loading || companyListMutationBusy" @click="load">{{ loading ? 'Обновляем…' : 'Обновить список' }}</button></div>
      <p>Доступ можно назначить вручную или продлить после оплаты тарифа. Пустой лимит означает «без ограничения», а 0 запрещает добавлять этот тип ресурса.</p>
      <form class="admin-company-filters" @submit.prevent="applyCompanyFilters">
        <label class="admin-search">Поиск компании<input v-model="companyQuery" type="search" placeholder="Название или короткий адрес" /></label>
        <label class="admin-status-filter">Доступ<select v-model="companyStatus"><option value="all">Все</option><option value="active">Доступ открыт</option><option value="inactive">Доступ закрыт</option></select></label>
        <button class="admin-secondary" type="submit" :disabled="loading || companyListMutationBusy">Найти</button>
        <button class="admin-link" type="button" :disabled="loading || companyListMutationBusy || (!companyQuery && companyStatus === 'all' && !appliedCompanyQuery && appliedCompanyStatus === 'all')" @click="clearCompanyFilters">Сбросить</button>
        <span class="admin-filter-count" aria-live="polite">Показано {{ companies.length }} из {{ companyPagination.total }} · страница {{ companyPagination.current_page }} из {{ companyPagination.last_page }}</span>
      </form>
      <div v-if="loading" class="admin-loading" role="status"><span class="admin-loading-indicator" /> Загружаем компании и тарифы…</div>
      <div v-else class="admin-table-wrap admin-platform-companies-desktop"><table class="admin-table"><caption class="admin-sr-only">Компании, доступ и назначенные тарифы.</caption><thead><tr><th>Компания</th><th>Короткий адрес</th><th>Сотрудники</th><th>Домены</th><th>Заказы</th><th>Статус</th><th>Тариф</th><th>Лимиты (блюда / филиалы / домены)</th><th>Действует с</th><th>Действует до</th><th /></tr></thead><tbody>
        <tr v-for="company in companies" :key="company.id"><td><div class="admin-company-name-editor"><input v-model="companyNameForms[company.id]" :aria-label="`Название компании ${company.slug}`" maxlength="160" :disabled="savingCompanyNameId===company.id" /><small v-if="isCompanyNameDirty(company)" class="admin-draft-status">Не сохранено</small><div v-if="isCompanyNameDirty(company)" class="admin-company-name-actions"><button class="admin-link" type="button" :disabled="savingCompanyNameId!==null" @click="saveCompanyName(company)">{{ savingCompanyNameId===company.id ? 'Сохраняем…' : 'Сохранить название' }}</button><button class="admin-link" type="button" :disabled="savingCompanyNameId!==null" @click="discardCompanyName(company)">Отменить</button></div></div></td><td><code>{{ company.slug }}</code></td><td>{{ company.users_count }}</td><td>{{ company.domains_count }}</td><td>{{ company.orders_count }}</td><td><span :class="['admin-status', company.is_active ? 'is-active' : 'is-off']">{{ company.is_active ? 'Активна' : 'Отключена' }}</span><small :class="['admin-status', effectiveAccess(company).active ? 'is-active' : 'is-off']">{{ effectiveAccess(company).label }}</small><button class="admin-link" type="button" :disabled="togglingCompanyId!==null" @click="toggle(company)">{{ togglingCompanyId===company.id ? 'Обновляем…' : company.is_active ? 'Приостановить' : 'Включить' }}</button></td><td><input v-model="subscriptionForms[company.id]!.plan_name" :placeholder="company.subscription ? '' : 'Укажите название тарифа'" required maxlength="80" aria-label="Название тарифа" /><select v-model="subscriptionForms[company.id]!.status" aria-label="Статус тарифа"><option value="trialing">Пробный</option><option value="active">Активен</option><option value="suspended">Приостановлен</option><option value="cancelled">Отменён</option></select><small v-if="!company.subscription" class="admin-status is-off">Тариф не назначен</small><small v-if="isSubscriptionFormDirty(company.id)" class="admin-draft-status">Не сохранено</small></td><td><label>Блюда: {{ company.products_count }} · лимит {{ company.subscription ? (company.subscription.max_products ?? 'без лимита') : 'тариф не назначен' }}<input v-model="subscriptionForms[company.id]!.max_products" type="number" min="0" max="1000000" aria-label="Лимит блюд" /></label><label>Филиалы: {{ company.branches_count }} · лимит {{ company.subscription ? (company.subscription.max_branches ?? 'без лимита') : 'тариф не назначен' }}<input v-model="subscriptionForms[company.id]!.max_branches" type="number" min="0" max="100000" aria-label="Лимит филиалов" /></label><label>Домены: {{ company.domains_count }} · лимит {{ company.subscription ? (company.subscription.max_domains ?? 'без лимита') : 'тариф не назначен' }}<input v-model="subscriptionForms[company.id]!.max_domains" type="number" min="0" max="100000" aria-label="Лимит доменов" /></label></td><td><input v-model="subscriptionForms[company.id]!.starts_on" type="date" :max="subscriptionForms[company.id]!.ends_on || undefined" aria-label="Дата начала тарифа" /></td><td><input v-model="subscriptionForms[company.id]!.ends_on" type="date" :min="subscriptionForms[company.id]!.starts_on || undefined" aria-label="Дата окончания тарифа" /></td><td><button class="admin-link" type="button" :disabled="savingSubscriptionId!==null || !isSubscriptionFormDirty(company.id)" @click="saveSubscription(company)">{{ savingSubscriptionId===company.id ? 'Сохраняем…' : 'Сохранить' }}</button></td></tr>
        <tr v-if="!companies.length"><td colspan="11" class="admin-empty">{{ loadFailed ? 'Не удалось загрузить компании. Нажмите «Повторить» выше.' : companyPagination.total ? 'Компаний по этому запросу нет.' : 'Компаний пока нет.' }}</td></tr>
      </tbody></table></div>
      <div v-if="!loading" class="admin-company-cards-mobile" role="list" aria-label="Компании платформы">
        <article v-for="company in companies" :key="`mobile-company-${company.id}`" class="admin-company-card" role="listitem">
          <header class="admin-company-card-heading">
            <div><label>Название компании<input v-model="companyNameForms[company.id]" :aria-label="`Название компании ${company.slug}`" maxlength="160" :disabled="savingCompanyNameId===company.id" /></label><code>{{ company.slug }}</code></div>
            <span :class="['admin-status', effectiveAccess(company).active ? 'is-active' : 'is-off']">{{ effectiveAccess(company).label }}</span>
          </header>
          <div class="admin-company-card-counts"><span>{{ company.users_count }} сотрудников</span><span>{{ company.domains_count }} доменов</span><span>{{ company.orders_count }} заказов</span></div>
          <div v-if="isCompanyNameDirty(company)" class="admin-company-card-actions">
            <button class="admin-secondary" type="button" :disabled="savingCompanyNameId!==null" @click="saveCompanyName(company)">{{ savingCompanyNameId===company.id ? 'Сохраняем…' : 'Сохранить название' }}</button>
            <button class="admin-link" type="button" :disabled="savingCompanyNameId!==null" @click="discardCompanyName(company)">Отменить</button>
          </div>
          <div class="admin-company-card-actions">
            <span :class="['admin-status', company.is_active ? 'is-active' : 'is-off']">{{ company.is_active ? 'Компания активна' : 'Компания отключена' }}</span>
            <button class="admin-secondary" type="button" :disabled="togglingCompanyId!==null" @click="toggle(company)">{{ togglingCompanyId===company.id ? 'Обновляем…' : company.is_active ? 'Приостановить' : 'Включить' }}</button>
          </div>
          <section class="admin-company-card-section" :aria-label="`Тариф компании ${company.name}`">
            <div class="admin-company-card-section-heading"><strong>Тариф и доступ</strong><small v-if="isSubscriptionFormDirty(company.id)" class="admin-draft-status">Не сохранено</small></div>
            <label>Название тарифа<input v-model="subscriptionForms[company.id]!.plan_name" :placeholder="company.subscription ? '' : 'Укажите название тарифа'" required maxlength="80" /></label>
            <label>Статус тарифа<select v-model="subscriptionForms[company.id]!.status"><option value="trialing">Пробный</option><option value="active">Активен</option><option value="suspended">Приостановлен</option><option value="cancelled">Отменён</option></select></label>
            <small v-if="!company.subscription" class="admin-status is-off">Тариф не назначен</small>
            <div class="admin-company-card-limits">
              <label>Блюда · {{ company.products_count }}<input v-model="subscriptionForms[company.id]!.max_products" type="number" min="0" max="1000000" aria-label="Лимит блюд" /></label>
              <label>Филиалы · {{ company.branches_count }}<input v-model="subscriptionForms[company.id]!.max_branches" type="number" min="0" max="100000" aria-label="Лимит филиалов" /></label>
              <label>Домены · {{ company.domains_count }}<input v-model="subscriptionForms[company.id]!.max_domains" type="number" min="0" max="100000" aria-label="Лимит доменов" /></label>
            </div>
            <div class="admin-company-card-dates">
              <label>Действует с<input v-model="subscriptionForms[company.id]!.starts_on" type="date" :max="subscriptionForms[company.id]!.ends_on || undefined" /></label>
              <label>Действует до<input v-model="subscriptionForms[company.id]!.ends_on" type="date" :min="subscriptionForms[company.id]!.starts_on || undefined" /></label>
            </div>
            <button class="admin-primary" type="button" :disabled="savingSubscriptionId!==null || !isSubscriptionFormDirty(company.id)" @click="saveSubscription(company)">{{ savingSubscriptionId===company.id ? 'Сохраняем тариф…' : 'Сохранить тариф' }}</button>
          </section>
        </article>
        <p v-if="!companies.length" class="admin-empty">{{ loadFailed ? 'Не удалось загрузить компании. Нажмите «Повторить» выше.' : companyPagination.total ? 'Компаний по этому запросу нет.' : 'Компаний пока нет.' }}</p>
      </div>
      <div class="admin-actions admin-company-pagination"><button class="admin-secondary" type="button" :disabled="loading || companyListMutationBusy || companyPagination.current_page <= 1" @click="changeCompanyPage(companyPagination.current_page - 1)">Назад</button><span>Страница {{ companyPagination.current_page }} из {{ companyPagination.last_page }}</span><button class="admin-secondary" type="button" :disabled="loading || companyListMutationBusy || companyPagination.current_page >= companyPagination.last_page" @click="changeCompanyPage(companyPagination.current_page + 1)">Дальше</button></div>
    </section>
    <section class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Тарифы платформы</span><h2>Тарифы и лимиты</h2><p>Название, цена, период и ограничения сохраняются в базе данных.</p></div></div>
      <form @submit.prevent="createPlan">
        <fieldset class="admin-form-grid admin-control-fieldset" :disabled="busy"><legend class="admin-sr-only">Параметры тарифа</legend>
        <label>Название<input v-model="planForm.name" required maxlength="80" /></label>
        <label>Код тарифа<input v-model="planForm.slug" required maxlength="80" pattern="[A-Za-z0-9_-]+" /></label>
        <label>Цена<input v-model="planForm.amount" type="number" min="0" max="99999999.99" step="0.01" required /></label>
        <label>Валюта<select v-model="planForm.currency" required><option value="RUB">RUB · ₽</option></select></label>
        <label>Дней доступа<input v-model="planForm.duration_days" type="number" min="1" max="3660" required /></label>
        <label>Лимит блюд<input v-model="planForm.max_products" type="number" min="0" max="1000000" /></label>
        <label>Лимит филиалов<input v-model="planForm.max_branches" type="number" min="0" max="100000" /></label>
        <label>Лимит доменов<input v-model="planForm.max_domains" type="number" min="0" max="100000" /></label>
        <label><input v-model="planForm.is_active" type="checkbox" /> Показывать для покупки</label>
        <div class="admin-form-action"><button class="admin-primary" type="submit">{{ busy ? 'Сохраняем…' : 'Добавить тариф' }}</button></div>
        </fieldset>
      </form>
      <div v-if="plans.length" class="admin-table-wrap admin-platform-plans-desktop"><table class="admin-table"><thead><tr><th>Тариф</th><th>Цена</th><th>Срок</th><th>Лимиты</th><th>Продажа</th><th /></tr></thead><tbody>
        <tr v-for="plan in plans" :key="plan.id"><td><input v-model="planForms[plan.id]!.name" required maxlength="80" /><code>{{ plan.slug }}</code><small v-if="isPlanFormDirty(plan.id)" class="admin-draft-status">Не сохранено</small></td><td><input v-model="planForms[plan.id]!.amount" type="number" min="0" max="99999999.99" step="0.01" /><select v-model="planForms[plan.id]!.currency" aria-label="Валюта тарифа"><option value="RUB">RUB · ₽</option></select></td><td><input v-model="planForms[plan.id]!.duration_days" type="number" min="1" max="3660" /></td><td><label>Блюда<input v-model="planForms[plan.id]!.max_products" type="number" min="0" max="1000000" /></label><label>Филиалы<input v-model="planForms[plan.id]!.max_branches" type="number" min="0" max="100000" /></label><label>Домены<input v-model="planForms[plan.id]!.max_domains" type="number" min="0" max="100000" /></label></td><td><input v-model="planForms[plan.id]!.is_active" type="checkbox" /></td><td><button class="admin-link" type="button" :disabled="busy || !isPlanFormDirty(plan.id)" @click="savePlan(plan)">Сохранить</button></td></tr>
      </tbody></table></div>
      <div v-if="plans.length" class="admin-plan-cards-mobile" role="list" aria-label="Тарифы платформы">
        <article v-for="plan in plans" :key="`mobile-plan-${plan.id}`" class="admin-plan-card" role="listitem">
          <header class="admin-plan-card-heading"><div><label>Название тарифа<input v-model="planForms[plan.id]!.name" required maxlength="80" /></label><code>{{ plan.slug }}</code></div><span :class="['admin-status', planForms[plan.id]!.is_active ? 'is-active' : 'is-off']">{{ planForms[plan.id]!.is_active ? 'Доступен для покупки' : 'Скрыт от покупки' }}</span></header>
          <div class="admin-plan-card-fields">
            <label>Цена, ₽<input v-model="planForms[plan.id]!.amount" type="number" min="0" max="99999999.99" step="0.01" required /></label>
            <label>Дней доступа<input v-model="planForms[plan.id]!.duration_days" type="number" min="1" max="3660" required /></label>
            <label>Валюта<select v-model="planForms[plan.id]!.currency" required><option value="RUB">RUB · ₽</option></select></label>
          </div>
          <div class="admin-plan-card-limits">
            <label>Лимит блюд<input v-model="planForms[plan.id]!.max_products" type="number" min="0" max="1000000" /><small>Пусто — без ограничения</small></label>
            <label>Лимит филиалов<input v-model="planForms[plan.id]!.max_branches" type="number" min="0" max="100000" /><small>Пусто — без ограничения</small></label>
            <label>Лимит доменов<input v-model="planForms[plan.id]!.max_domains" type="number" min="0" max="100000" /><small>Пусто — без ограничения</small></label>
          </div>
          <div class="admin-plan-card-actions"><label class="admin-check"><input v-model="planForms[plan.id]!.is_active" type="checkbox" /> Показывать для покупки</label><small v-if="isPlanFormDirty(plan.id)" class="admin-draft-status">Есть несохранённые изменения</small><button class="admin-primary" type="button" :disabled="busy || !isPlanFormDirty(plan.id)" @click="savePlan(plan)">{{ busy ? 'Сохраняем…' : 'Сохранить тариф' }}</button></div>
        </article>
      </div>
      <p v-else class="admin-empty">{{ loadFailed ? 'Не удалось загрузить тарифы. Нажмите «Повторить» выше.' : 'Тарифы ещё не созданы.' }}</p>
    </section>
  </main>
</template>
