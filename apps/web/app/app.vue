<template>
  <NuxtLayout>
    <NuxtPage />
  </NuxtLayout>
</template>

<script setup lang="ts">
const route = useRoute()
const isAdminRoute = computed(() => route.path === '/admin' || route.path.startsWith('/admin/'))

useHead(() => ({
  meta: isAdminRoute.value ? [{ name: 'robots', content: 'noindex, nofollow' }] : []
}))
</script>
