<script setup lang="ts">
const { user, initialize } = useAdminApi()
onMounted(async () => {
  initialize()
  await nextTick()
  if (user.value?.is_platform_admin) return navigateTo('/admin/platform')
  const company = user.value?.companies?.[0]
  if (company) return navigateTo(`/admin/company/${company.slug}`)
  return navigateTo('/admin/login')
})
</script>

<template><main class="admin-login page-shell"><p>Открываем админку…</p></main></template>
