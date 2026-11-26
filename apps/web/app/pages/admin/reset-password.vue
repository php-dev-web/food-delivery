<script setup lang="ts">
import { getAdminErrorMessage } from '~/utils/admin-error'

const route = useRoute()
const config = useRuntimeConfig()
const apiBase = String(config.public.apiBase).replace(/\/$/, '')
const email = ref('')
const token = ref('')
const credentialsLoaded = ref(false)
const password = ref('')
const passwordConfirmation = ref('')
const error = ref('')
const notice = ref('')
const busy = ref(false)

onMounted(() => {
  const fragment = new URLSearchParams(window.location.hash.slice(1))
  email.value = fragment.get('email') || String(route.query.email || '')
  token.value = fragment.get('token') || String(route.query.token || '')
  credentialsLoaded.value = true
})

async function resetPassword() {
  error.value = ''
  notice.value = ''
  busy.value = true
  try {
    const result = await $fetch<{ message: string }>(`${apiBase}/auth/password/reset`, {
      method: 'POST',
      body: { email: email.value, token: token.value, password: password.value, password_confirmation: passwordConfirmation.value }
    })
    notice.value = result.message
    window.history.replaceState(window.history.state, '', window.location.pathname)
    token.value = ''
    email.value = ''
  } catch (cause: unknown) {
    error.value = getAdminErrorMessage(cause, 'Не удалось изменить пароль.')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <main class="admin-login page-shell">
    <a class="brand" href="/"><span class="brand-mark">Е</span><span>еда</span></a>
    <section v-if="!credentialsLoaded" class="admin-login-card" role="status"><h1>Проверяем ссылку</h1><p>Подождите немного…</p></section>
    <form v-else-if="token && email && !notice" class="admin-login-card" @submit.prevent="resetPassword">
      <span class="eyebrow"><i /> Новый пароль</span>
      <h1>Задайте пароль</h1>
      <p>Придумайте новый пароль для {{ email }}.</p>
      <label>Новый пароль<input v-model="password" type="password" autocomplete="new-password" minlength="12" maxlength="255" required /></label>
      <label>Повторите пароль<input v-model="passwordConfirmation" type="password" autocomplete="new-password" minlength="12" maxlength="255" required /></label>
      <p v-if="error" class="admin-error" role="alert">{{ error }}</p>
      <button class="admin-primary" :disabled="busy">{{ busy ? 'Сохраняем…' : 'Сменить пароль' }}</button>
    </form>
    <section v-else-if="credentialsLoaded" class="admin-login-card">
      <span class="eyebrow"><i /> Пароль изменён</span>
      <h1>{{ notice ? 'Готово' : 'Ссылка не найдена' }}</h1>
      <p>{{ notice || 'Откройте ссылку из письма полностью или запросите новую.' }}</p>
      <NuxtLink class="admin-primary" to="/admin/login">Перейти ко входу →</NuxtLink>
    </section>
  </main>
</template>
