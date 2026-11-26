<script setup lang="ts">
import { getAdminErrorMessage } from '~/utils/admin-error'

const config = useRuntimeConfig()
const token = ref('')
const apiBase = String(config.public.apiBase).replace(/\/$/, '')
const name = ref('')
const hasNewAccountName = computed(() => name.value.trim().length > 0)
const password = ref('')
const confirmedEmail = ref('')
const error = ref('')
const busy = ref(false)

onMounted(() => { token.value = window.location.hash.slice(1) })

async function accept() {
  busy.value = true; error.value = ''
  try {
    const response = await $fetch<{ email: string }>(`${apiBase}/auth/accept-invitation`, {
      method: 'POST', body: { token: token.value, name: name.value, password: password.value }
    })
    confirmedEmail.value = response.email
    token.value = ''
    window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}`)
  } catch (e: unknown) {
    error.value = getAdminErrorMessage(e, 'Ссылка приглашения недействительна или истекла.')
  } finally { busy.value = false }
}
</script>

<template>
  <main class="admin-login page-shell">
    <a class="brand" href="/"><span class="brand-mark">Л</span><span>еда</span></a>
    <section class="admin-login-card">
      <span class="eyebrow"><i /> Приглашение в компанию</span>
      <template v-if="confirmedEmail">
        <h1>Доступ готов</h1><p>Учётная запись {{ confirmedEmail }} создана. Теперь можно войти в кабинет.</p><NuxtLink class="admin-primary" to="/admin/login">Перейти ко входу →</NuxtLink>
      </template>
      <template v-else>
        <h1>Принять приглашение</h1><p>Если у вас уже есть аккаунт, оставьте имя пустым и введите текущий пароль. Для нового аккаунта укажите имя и придумайте пароль от 12 символов.</p>
        <form @submit.prevent="accept"><label>Ваше имя <span class="admin-field-help">оставьте пустым для существующего аккаунта</span><input v-model="name" maxlength="160" autocomplete="name" /></label><label>Пароль<input v-model="password" type="password" required :minlength="hasNewAccountName ? 12 : undefined" maxlength="255" :autocomplete="hasNewAccountName ? 'new-password' : 'current-password'" /><small class="admin-field-help">Для нового аккаунта — от 12 символов; для существующего — текущий пароль.</small></label><p v-if="error" class="admin-error" role="alert">{{ error }}</p><button class="admin-primary" :disabled="busy || token.length!==64">{{ busy?'Принимаем приглашение…':'Принять приглашение' }}</button></form>
      </template>
    </section>
  </main>
</template>
