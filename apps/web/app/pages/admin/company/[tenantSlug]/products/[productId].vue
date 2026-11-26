<script setup lang="ts">
import type { AdminProduct, AdminProductResponse } from '~/types/admin-product'
import type { ProductModifierGroup, ProductModifierOption } from '~/types/product-modifier'
import { getAdminErrorMessage } from '~/utils/admin-error'

definePageMeta({ layout: 'admin' })
useHead({ link: [{ rel: 'stylesheet', href: '/admin.css' }] })

const route = useRoute()
const { user, token, initialize, request, logout } = useAdminApi()
const tenantSlug = computed(() => String(route.params.tenantSlug))
const base = computed(() => `/tenant/${encodeURIComponent(tenantSlug.value)}`)
const productId = computed(() => String(route.params.productId))
const isNew = computed(() => productId.value === 'new')
const company = computed(() => user.value?.companies?.find(item => item.slug === tenantSlug.value))
const companyName = computed(() => company.value?.name || tenantSlug.value)
const categories = ref<string[]>([])
const loading = ref(true)
const formReady = ref(false)
const saving = ref(false)
const error = ref('')
const productImageFile = ref<File | null>(null)
const productImagePreviewUrl = ref('')
const productImageInput = ref<HTMLInputElement | null>(null)
const persistedProductId = ref<number | null>(null)
const modifierGroups = ref<ProductModifierGroup[]>([])
const form = reactive({ name: '', description: '', badge: '', category: '', price: '', original_price: '', emoji: '', weight_grams: '', iiko_product_id: '', iiko_size_id: '', image_url: '', is_available: true })
const snapshot = ref('')
const currentSnapshot = () => JSON.stringify({ form, modifierGroups: modifierGroups.value })
const dirty = computed(() => currentSnapshot() !== snapshot.value || productImageFile.value !== null)
const backUrl = computed(() => `/admin/company/${encodeURIComponent(tenantSlug.value)}?tab=products`)
let allowProtectedLeave = false

function setForm(product: AdminProduct) {
  persistedProductId.value = product.id
  Object.assign(form, {
    name: product.name,
    description: product.description || '',
    badge: product.badge || '',
    category: product.category,
    price: String(product.price),
    original_price: product.original_price ? String(product.original_price) : '',
    emoji: product.emoji || '',
    weight_grams: product.weight_grams ? String(product.weight_grams) : '',
    iiko_product_id: product.iiko_product_id || '',
    iiko_size_id: product.iiko_size_id || '',
    image_url: product.image_url || '',
    is_available: product.is_available,
  })
  modifierGroups.value = product.modifier_groups ? JSON.parse(JSON.stringify(product.modifier_groups)) as ProductModifierGroup[] : []
  snapshot.value = currentSnapshot()
}

function newModifierId(): string {
  return crypto.randomUUID()
}

function newModifierOption(): ProductModifierOption {
  return { id: newModifierId(), name: '', price: 0, iiko_product_id: null }
}

function addModifierGroup() {
  modifierGroups.value.push({ id: newModifierId(), name: '', min_select: 0, max_select: 1, options: [newModifierOption()] })
}

function addModifierOption(group: ProductModifierGroup) {
  if (group.options.length < 20) group.options.push(newModifierOption())
}

function removeModifierGroup(groupId: string) {
  modifierGroups.value = modifierGroups.value.filter(group => group.id !== groupId)
}

function removeModifierOption(group: ProductModifierGroup, optionId: string) {
  if (group.options.length > 1) group.options = group.options.filter(option => option.id !== optionId)
}

function setError(value: unknown) {
  error.value = getAdminErrorMessage(value, 'Не удалось сохранить блюдо. Проверьте данные и повторите попытку.')
}

function clearImageSelection() {
  if (productImagePreviewUrl.value) URL.revokeObjectURL(productImagePreviewUrl.value)
  productImagePreviewUrl.value = ''
  productImageFile.value = null
  if (productImageInput.value) productImageInput.value.value = ''
}

function chooseProductImage(event: Event) {
  const input = event.target
  const file = input instanceof HTMLInputElement ? input.files?.[0] || null : null
  if (productImagePreviewUrl.value) URL.revokeObjectURL(productImagePreviewUrl.value)
  productImageFile.value = file
  productImagePreviewUrl.value = file ? URL.createObjectURL(file) : ''
}

async function optimizeProductImage(file: File): Promise<File> {
  let bitmap: ImageBitmap | null = null
  try {
    bitmap = await createImageBitmap(file)
    const scale = Math.min(1, 1800 / Math.max(bitmap.width, bitmap.height))
    if (scale === 1 && file.type === 'image/webp' && file.size <= 400 * 1024) return file
    const canvas = document.createElement('canvas')
    canvas.width = Math.max(1, Math.round(bitmap.width * scale))
    canvas.height = Math.max(1, Math.round(bitmap.height * scale))
    const context = canvas.getContext('2d')
    if (!context) return file
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height)
    const blob = await new Promise<Blob | null>(resolve => canvas.toBlob(resolve, 'image/webp', 0.82))
    if (!blob || blob.type !== 'image/webp' || blob.size >= file.size) return file
    return new File([blob], 'product-image.webp', { type: 'image/webp', lastModified: file.lastModified })
  } catch {
    return file
  } finally {
    bitmap?.close()
  }
}

async function loadProduct() {
  loading.value = true
  error.value = ''
  try {
    const [categoryResult, productResult] = await Promise.all([
      request<{ categories: string[] }>(`${base.value}/product-categories`),
      isNew.value ? Promise.resolve(null) : request<AdminProductResponse>(`${base.value}/products/${encodeURIComponent(productId.value)}`)
    ])
    categories.value = categoryResult.categories
    if (!isNew.value) {
      if (!productResult) throw new Error('Блюдо не найдено или больше недоступно.')
      setForm(productResult.product)
      formReady.value = true
    } else {
      snapshot.value = currentSnapshot()
      formReady.value = true
    }
  } catch (loadError: unknown) {
    setError(loadError)
  } finally {
    loading.value = false
  }
}

async function saveProduct() {
  if (saving.value || loading.value) return
  saving.value = true
  error.value = ''
  const requestedCategory = form.category.trim().replace(/\s+/g, ' ')
  const category = categories.value.find(existing => existing.localeCompare(requestedCategory, 'ru', { sensitivity: 'accent' }) === 0) || requestedCategory
  const body = {
    name: form.name.trim(),
    description: form.description.trim() || null,
    badge: form.badge.trim() || null,
    category,
    price: Number(form.price),
    original_price: form.original_price ? Number(form.original_price) : null,
    emoji: form.emoji.trim() || null,
    weight_grams: form.weight_grams ? Number(form.weight_grams) : null,
    iiko_product_id: form.iiko_product_id.trim() || null,
    iiko_size_id: form.iiko_size_id.trim() || null,
    image_url: form.image_url.trim() || null,
    is_available: form.is_available,
    modifier_groups: modifierGroups.value,
  }
  try {
    const result = persistedProductId.value
      ? await request<AdminProductResponse>(`${base.value}/products/${persistedProductId.value}`, { method: 'PATCH', body })
      : await request<AdminProductResponse>(`${base.value}/products`, { method: 'POST', body })
    persistedProductId.value = result.product.id
    setForm(result.product)
    if (productImageFile.value) {
      const imageData = new FormData()
      imageData.append('image', await optimizeProductImage(productImageFile.value))
      try {
        const imageResult = await request<AdminProductResponse>(`${base.value}/products/${persistedProductId.value}/image`, { method: 'POST', body: imageData })
        setForm(imageResult.product)
      } catch (imageError: unknown) {
        setError(`Блюдо сохранено, но фотографию загрузить не удалось. Выбранный файл оставлен в форме: ${getAdminErrorMessage(imageError, 'повторите загрузку или выберите другой файл.')}`)
        return
      }
    }
    clearImageSelection()
    allowProtectedLeave = true
    try {
      await navigateTo(backUrl.value)
    } finally {
      allowProtectedLeave = false
    }
  } catch (saveError: unknown) {
    setError(saveError)
  } finally {
    saving.value = false
  }
}

function guardUnsaved(event: BeforeUnloadEvent) {
  if (!dirty.value && !saving.value) return
  event.preventDefault()
  event.returnValue = ''
}

function confirmDiscardProductDraft() {
  return !dirty.value || window.confirm('Есть незавершённые изменения. Перейти без сохранения?')
}

async function logoutProductEditor() {
  if (saving.value) return
  if (!confirmDiscardProductDraft()) return
  allowProtectedLeave = true
  try {
    await logout()
  } finally {
    allowProtectedLeave = false
  }
}

onBeforeRouteLeave(() => {
  if (allowProtectedLeave || !token.value) return true
  if (saving.value) return false
  return confirmDiscardProductDraft()
})
onMounted(async () => {
  initialize()
  await nextTick()
  if (!token.value || !company.value) {
    await navigateTo('/admin/login')
    return
  }
  if (company.value.role === 'operator') {
    await navigateTo(backUrl.value)
    return
  }
  window.addEventListener('beforeunload', guardUnsaved)
  await loadProduct()
})
onUnmounted(() => {
  window.removeEventListener('beforeunload', guardUnsaved)
  if (productImagePreviewUrl.value) URL.revokeObjectURL(productImagePreviewUrl.value)
})
</script>

<template>
  <main class="admin-shell page-shell">
    <header class="admin-topbar">
      <a class="brand" href="/"><span class="brand-mark">Л</span><span>еда</span></a>
      <div class="admin-user"><span>{{ user?.email }}</span><button class="admin-link" type="button" :disabled="saving" @click="logoutProductEditor">Выйти</button></div>
    </header>
    <div class="admin-title"><div><span class="eyebrow"><i /> {{ companyName }}</span><h1>{{ isNew ? 'Добавить блюдо' : 'Редактировать блюдо' }}</h1><p>Каталог · карточка блюда</p></div></div>
    <nav class="admin-tabs" aria-label="Навигация по каталогу"><NuxtLink class="admin-secondary" :to="backUrl">← Назад к меню</NuxtLink></nav>
    <p v-if="error" class="admin-error" role="alert"><span>{{ error }}</span><button v-if="!formReady" type="button" class="admin-link" :disabled="loading" @click="loadProduct">{{ loading ? 'Загружаем…' : 'Повторить загрузку' }}</button></p>
    <div v-if="loading" class="admin-loading" role="status" aria-live="polite"><span class="admin-loading-indicator" aria-hidden="true" /> Загружаем блюдо…</div>
    <section v-else-if="formReady" class="admin-panel">
      <div class="admin-panel-heading"><div><span class="eyebrow">Каталог</span><h2>{{ isNew ? 'Новое блюдо' : form.name }}</h2><p>Заполните карточку и сохраните изменения.</p></div></div>
      <form class="admin-product-form" @submit.prevent="saveProduct">
        <fieldset class="admin-form-grid admin-product-fields" :disabled="saving"><legend class="admin-sr-only">Поля блюда</legend>
          <label>Название<input v-model="form.name" maxlength="160" autocomplete="off" required /></label>
          <label>Категория<input v-model="form.category" list="admin-product-categories" maxlength="80" required /><datalist id="admin-product-categories"><option v-for="category in categories" :key="category" :value="category" /></datalist><small class="admin-field-help">Выберите существующую категорию или введите новую.</small></label>
          <label>Цена сейчас, ₽<input v-model="form.price" type="number" min="0.01" max="99999999.99" step="0.01" required /></label>
          <label>Цена до скидки, ₽<input v-model="form.original_price" type="number" max="99999999.99" :min="(Number(form.price || 0) + 0.01).toFixed(2)" step="0.01" /><small class="admin-field-help">Укажите сумму выше текущей цены, чтобы показать скидку.</small></label>
          <label>Вес, г<input v-model="form.weight_grams" type="number" min="1" max="65535" step="1" /></label>
          <label>Эмодзи<input v-model="form.emoji" maxlength="16" /></label>
          <label class="admin-span-2">ID блюда в iikoCloud<input v-model="form.iiko_product_id" maxlength="120" placeholder="Нужно для передачи заказов в iiko" /></label>
          <label>ID размера iiko<input v-model="form.iiko_size_id" maxlength="80" placeholder="Заполняется при импорте меню" /></label>
          <label class="admin-span-2">URL фотографии (необязательно)<input v-model="form.image_url" type="url" maxlength="2048" placeholder="https://example.ru/photo.jpg" /><small class="admin-field-help">Можно вставить ссылку или выбрать файл ниже. Загружаемый файл заменит ссылку.</small><img v-if="form.image_url" class="admin-product-image-preview" :src="form.image_url" alt="Текущая фотография блюда" loading="lazy" /></label>
          <label class="admin-span-2">Загрузить фотографию<input ref="productImageInput" type="file" accept="image/jpeg,image/png,image/webp" :disabled="saving" @change="chooseProductImage" /><small class="admin-field-help">JPG, PNG или WebP · до 5 МБ · максимум 6000 × 6000 пикселей.</small><small v-if="productImageFile" class="admin-image-selected">Выбрано: {{ productImageFile.name }}</small></label>
          <div v-if="productImageFile && productImagePreviewUrl" class="admin-image-upload-preview"><img :src="productImagePreviewUrl" alt="Предпросмотр выбранной фотографии блюда" /><button type="button" class="admin-secondary" :disabled="saving" @click="clearImageSelection">Убрать выбранный файл</button></div>
          <label class="admin-span-2">Описание<textarea v-model="form.description" rows="3" maxlength="2000" /></label>
          <label>Метка на карточке<input v-model="form.badge" maxlength="80" placeholder="Например: Бестселлер" /></label>
          <label class="admin-check"><input v-model="form.is_available" type="checkbox" /> Доступно для заказа</label>
        </fieldset>
        <section class="admin-modifier-editor" aria-labelledby="modifier-groups-heading">
          <div class="admin-modifier-editor-heading"><div><h3 id="modifier-groups-heading">Начинки и добавки</h3><p>Создайте группы выбора, например «Начинка» и «Топпинги». Доплата за вариант прибавится к цене блюда.</p></div><button type="button" class="admin-secondary" :disabled="saving || modifierGroups.length >= 12" @click="addModifierGroup">Добавить группу</button></div>
          <article v-for="(group, groupIndex) in modifierGroups" :key="group.id" class="admin-modifier-group">
            <div class="admin-modifier-group-heading"><strong>Группа {{ groupIndex + 1 }}</strong><button type="button" class="admin-link danger" :disabled="saving" @click="removeModifierGroup(group.id)">Удалить группу</button></div>
            <div class="admin-modifier-group-fields"><label>Название группы<input v-model="group.name" maxlength="80" placeholder="Например, Начинка" required :disabled="saving" /></label><label>Минимум вариантов<input v-model.number="group.min_select" type="number" min="0" max="20" required :disabled="saving" /></label><label>Максимум вариантов<input v-model.number="group.max_select" type="number" min="1" max="20" required :disabled="saving" /></label></div>
            <p class="admin-modifier-help">Вариантов в группе: {{ group.options.length }}. Для кассы iiko укажите ID товара добавки.</p>
            <div class="admin-modifier-options"><div v-for="(option, optionIndex) in group.options" :key="option.id" class="admin-modifier-option"><label>Вариант {{ optionIndex + 1 }}<input v-model="option.name" maxlength="100" placeholder="Например, сыр" required :disabled="saving" /></label><label>Доплата, ₽<input v-model.number="option.price" type="number" min="0" max="99999999.99" step="0.01" required :disabled="saving" /></label><label>ID товара iiko<input v-model="option.iiko_product_id" maxlength="120" placeholder="Необязательно" :disabled="saving" /></label><button type="button" class="admin-link danger" :disabled="saving || group.options.length <= 1" :aria-label="`Удалить вариант ${optionIndex + 1}`" @click="removeModifierOption(group, option.id)">Удалить</button></div></div>
            <button type="button" class="admin-link" :disabled="saving || group.options.length >= 20" @click="addModifierOption(group)">+ Добавить вариант</button>
          </article>
          <p v-if="!modifierGroups.length" class="admin-modifier-empty">У блюда пока нет выбора добавок. Добавьте группу, чтобы гость мог настроить состав.</p>
        </section>
        <div class="admin-form-action"><NuxtLink class="admin-secondary" :to="backUrl">Отмена</NuxtLink><button class="admin-primary" :disabled="saving || loading">{{ saving ? 'Сохраняем…' : 'Сохранить блюдо' }}</button></div>
      </form>
    </section>
  </main>
</template>
