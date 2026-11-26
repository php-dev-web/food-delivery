<script setup lang="ts">
import { getAdminErrorCode, getAdminErrorMessage } from '~/utils/admin-error'

const { user, initialized, initialize, login } = useAdminApi()
const route = useRoute()
const config = useRuntimeConfig()
const email = ref('')
const password = ref('')
const error = ref('')
const notice = ref('')
const busy = ref(false)
const resendingVerification = ref(false)
const needsVerification = ref(false)
const apiBase = String(config.public.apiBase).replace(/\/$/, '')

onMounted(async () => {
  initialize()
  if (route.query.verified === '1') notice.value = 'Email подтверждён. Теперь войдите в кабинет.'
  if (route.query.verification === 'invalid') {
    error.value = 'Ссылка подтверждения недействительна или устарела. Введите email и запросите новое письмо.'
    needsVerification.value = true
  }
  if (user.value?.is_platform_admin) {
    await navigateTo('/admin/platform')
    return
  }

  const requestedCompany = String(route.query.company || '')
  const company = user.value?.companies?.find(item => item.slug === requestedCompany) || user.value?.companies?.[0]
  if (company) await navigateTo(`/admin/company/${company.slug}`)
})

async function submit() {
  error.value = ''
  notice.value = ''
  needsVerification.value = false
  busy.value = true
  try {
    const account = await login(email.value, password.value)
    if (account.is_platform_admin) await navigateTo('/admin/platform')
    else if (account.companies?.length) {
      const requestedCompany = String(route.query.company || '')
      const company = account.companies.find(item => item.slug === requestedCompany) || account.companies[0]
      if (company) await navigateTo(`/admin/company/${company.slug}`)
    }
    else error.value = 'Учётная запись пока не добавлена ни в одну компанию.'
  } catch (e: unknown) {
    error.value = getAdminErrorMessage(e, 'Не удалось войти. Проверьте данные и попробуйте ещё раз.')
    needsVerification.value = getAdminErrorCode(e) === 'email_not_verified'
  } finally {
    busy.value = false
  }
}

async function resendVerification() {
  if (resendingVerification.value) return
  error.value = ''
  notice.value = ''
  resendingVerification.value = true
  try {
    const result = await $fetch<{ message: string }>(`${apiBase}/auth/email/verification-notification`, { method: 'POST', body: { email: email.value } })
    notice.value = result.message
  } catch (e: unknown) {
    error.value = getAdminErrorMessage(e, 'Не удалось отправить письмо.')
  } finally {
    resendingVerification.value = false
  }
}
</script>

<template>
  <main class="admin-login page-shell">
    <a class="brand" href="/"><span class="brand-mark">Л</span><span>еда</span></a>
    <form class="admin-login-card" @submit.prevent="submit">
      <span class="eyebrow"><i /> Личный кабинет</span>
      <h1>Войти в админку</h1>
      <p>Используйте учётную запись владельца платформы или компании.</p>
      <label>Email<input v-model="email" type="email" autocomplete="username" required /></label>
      <label>Пароль<input v-model="password" type="password" autocomplete="current-password" required /></label>
      <p v-if="notice" class="admin-notice" role="status" aria-live="polite">{{ notice }}</p>
      <p v-if="error" class="admin-error" role="alert">{{ error }}</p>
      <button v-if="needsVerification" class="admin-secondary" type="button" :disabled="resendingVerification" @click="resendVerification">{{ resendingVerification ? 'Отправляем письмо…' : 'Отправить письмо подтверждения ещё раз' }}</button>
      <button class="admin-primary" :disabled="busy || !initialized">{{ busy ? 'Входим…' : 'Войти' }}</button>
      <NuxtLink class="admin-link" to="/admin/forgot-password">Забыли пароль?</NuxtLink>
      <NuxtLink class="admin-link" to="/admin/register">Создать кабинет ресторана</NuxtLink>
    </form>
  </main>
</template>
