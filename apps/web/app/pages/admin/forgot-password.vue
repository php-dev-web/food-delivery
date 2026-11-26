<script setup lang="ts">
import { getAdminErrorMessage } from '~/utils/admin-error'

const config = useRuntimeConfig()
const apiBase = String(config.public.apiBase).replace(/\/$/, '')
const email = ref('')
const error = ref('')
const notice = ref('')
const busy = ref(false)

async function requestReset() {
  error.value = ''
  notice.value = ''
  busy.value = true
  try {
    const result = await $fetch<{ message: string }>(`${apiBase}/auth/password/forgot`, { method: 'POST', body: { email: email.value } })
    notice.value = result.message
  } catch (cause: unknown) {
    error.value = getAdminErrorMessage(cause, 'Не удалось отправить письмо.')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <main class="admin-login page-shell">
    <a class="brand" href="/"><span class="brand-mark">Е</span><span>еда</span></a>
    <form class="admin-login-card" @submit.prevent="requestReset">
      <span class="eyebrow"><i /> Восстановление доступа</span>
      <h1>Забыли пароль?</h1>
      <p>Укажите email аккаунта. Если он существует, система обработает запрос на восстановление пароля.</p>
      <label>Email<input v-model="email" type="email" autocomplete="email" required /></label>
      <p v-if="notice" class="admin-notice" role="status" aria-live="polite">{{ notice }}</p>
      <p v-if="error" class="admin-error" role="alert">{{ error }}</p>
      <button class="admin-primary" :disabled="busy">{{ busy ? 'Отправляем…' : 'Отправить ссылку' }}</button>
      <small><NuxtLink to="/admin/login">Вернуться ко входу</NuxtLink></small>
    </form>
  </main>
</template>
