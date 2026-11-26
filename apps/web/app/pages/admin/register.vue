<script setup lang="ts">
import { getAdminErrorMessage } from '~/utils/admin-error'

const config = useRuntimeConfig()
const apiBase = String(config.public.apiBase).replace(/\/$/, '')
const form = reactive({ owner_name: '', email: '', password: '', password_confirmation: '', company_name: '', slug: '' })
const slugEdited = ref(false)
const error = ref('')
const busy = ref(false)
const registeredCompany = ref<{ name: string; slug: string } | null>(null)
const trialEndsOn = ref('')
const verificationEmailStatus = ref<'sent' | 'logged' | 'not_delivered' | 'failed'>('sent')
const resendNotice = ref('')
const resendingVerification = ref(false)

const cyrillicToLatin = new Map([
  ['а', 'a'], ['б', 'b'], ['в', 'v'], ['г', 'g'], ['д', 'd'], ['е', 'e'], ['ё', 'yo'], ['ж', 'zh'], ['з', 'z'], ['и', 'i'], ['й', 'y'],
  ['к', 'k'], ['л', 'l'], ['м', 'm'], ['н', 'n'], ['о', 'o'], ['п', 'p'], ['р', 'r'], ['с', 's'], ['т', 't'], ['у', 'u'], ['ф', 'f'],
  ['х', 'kh'], ['ц', 'ts'], ['ч', 'ch'], ['ш', 'sh'], ['щ', 'shch'], ['ъ', ''], ['ы', 'y'], ['ь', ''], ['э', 'e'], ['ю', 'yu'], ['я', 'ya']
])

function suggestCompanySlug(value: string): string {
  return value.toLocaleLowerCase('ru-RU')
    .replace(/[а-яё]/g, letter => cyrillicToLatin.get(letter) ?? '')
    .normalize('NFKD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9-]+/g, '-')
    .replace(/-+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 63)
    .replace(/-+$/g, '')
}

function updateSuggestedSlug(event: Event) {
  if (slugEdited.value || !(event.target instanceof HTMLInputElement)) return
  form.slug = suggestCompanySlug(event.target.value)
}

async function registerCompany() {
  error.value = ''
  busy.value = true
  try {
    const result = await $fetch<{ company: { name: string; slug: string }; trial_ends_on: string; verification_email_sent: boolean; verification_email_status?: 'sent' | 'logged' | 'not_delivered' | 'failed' }>(`${apiBase}/auth/register`, {
      method: 'POST',
      body: form
    })
    registeredCompany.value = result.company
    trialEndsOn.value = result.trial_ends_on
    verificationEmailStatus.value = result.verification_email_status || (result.verification_email_sent ? 'sent' : 'failed')
  } catch (cause: unknown) {
    error.value = getAdminErrorMessage(cause, 'Не удалось создать кабинет. Попробуйте ещё раз.')
  } finally {
    busy.value = false
  }
}

async function resendVerification() {
  if (resendingVerification.value) return
  resendNotice.value = ''
  resendingVerification.value = true
  try {
    const result = await $fetch<{ message: string }>(`${apiBase}/auth/email/verification-notification`, {
      method: 'POST',
      body: { email: form.email }
    })
    resendNotice.value = result.message
  } catch (cause: unknown) {
    resendNotice.value = getAdminErrorMessage(cause, 'Не удалось отправить письмо подтверждения.')
  } finally {
    resendingVerification.value = false
  }
}
</script>

<template>
  <main class="admin-login page-shell">
    <a class="brand" href="/"><span class="brand-mark">Е</span><span>еда</span></a>
    <section v-if="registeredCompany" class="admin-login-card">
      <span class="eyebrow"><i /> Кабинет создан</span>
      <h1>{{ registeredCompany.name }}</h1>
      <p>Для компании открыт пробный период до {{ new Date(`${trialEndsOn}T00:00:00`).toLocaleDateString('ru-RU') }}.</p>
      <p v-if="verificationEmailStatus === 'sent'">Мы отправили ссылку на {{ form.email }}. Подтвердите адрес, чтобы войти и настроить витрину.</p>
      <p v-else-if="verificationEmailStatus === 'logged'">Почтовая доставка не настроена: ссылка записана в журнал Laravel. Администратор сервера может взять ссылку из журнала и передать её вам; настройте SMTP, чтобы отправлять письма автоматически.</p>
      <p v-else-if="verificationEmailStatus === 'not_delivered'">Выбранный почтовый транспорт не доставляет письма. Настройте SMTP, чтобы отправить ссылку подтверждения.</p>
      <template v-else><p>Кабинет создан, но письмо отправить не удалось. Проверьте настройки почты или попробуйте отправить ссылку ещё раз.</p><button class="admin-secondary" :disabled="resendingVerification" @click="resendVerification">{{ resendingVerification ? 'Отправляем письмо…' : 'Отправить ссылку ещё раз' }}</button><small role="status" aria-live="polite">{{ resendNotice }}</small></template>
      <NuxtLink class="admin-primary" :to="`/admin/login?company=${encodeURIComponent(registeredCompany.slug)}`">Перейти ко входу →</NuxtLink>
    </section>
    <form v-else class="admin-login-card" @submit.prevent="registerCompany">
      <span class="eyebrow"><i /> Начало работы</span>
      <h1>Создать кабинет</h1>
      <p>Заполните данные владельца и компании. После регистрации откроется ограниченный пробный период.</p>
      <label>Название компании<input v-model="form.company_name" autocomplete="organization" maxlength="160" required @input="updateSuggestedSlug" /></label>
      <label>Адрес витрины<input v-model="form.slug" autocomplete="off" pattern="[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?" minlength="2" maxlength="63" required @input="slugEdited = true" /><small>Предложили адрес по названию компании. Используйте латинские буквы, цифры и дефис; служебные адреса admin, api и platform зарезервированы.</small></label>
      <label>Ваше имя<input v-model="form.owner_name" autocomplete="name" maxlength="160" required /></label>
      <label>Email<input v-model="form.email" type="email" autocomplete="email" maxlength="255" required /></label>
      <label>Пароль<input v-model="form.password" type="password" autocomplete="new-password" minlength="12" maxlength="255" required /><small>Не менее 12 символов.</small></label>
      <label>Повторите пароль<input v-model="form.password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="255" required /></label>
      <p v-if="error" class="admin-error" role="alert">{{ error }}</p>
      <button class="admin-primary" :disabled="busy">{{ busy ? 'Создаём кабинет…' : 'Зарегистрировать компанию' }}</button>
      <small>Уже зарегистрированы? <NuxtLink to="/admin/login">Войти в кабинет</NuxtLink></small>
    </form>
  </main>
</template>
