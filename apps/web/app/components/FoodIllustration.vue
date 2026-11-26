<script setup lang="ts">
const props = defineProps<{ category?: string | null }>()

const kind = computed(() => {
  const category = props.category?.toLocaleLowerCase('ru-RU') ?? ''
  if (category.includes('напит') || category.includes('drink') || category.includes('beverage')) return 'drink'
  if (category.includes('десерт') || category.includes('слад') || category.includes('dessert')) return 'dessert'

  return 'dish'
})

const accent = computed(() => kind.value === 'drink' ? '#79a846' : kind.value === 'dessert' ? '#c95d72' : '#e78334')
</script>

<template>
  <svg
    class="food-artwork"
    :class="`food-artwork--${kind}`"
    :style="{ '--food-accent': accent }"
    viewBox="0 0 160 128"
    xmlns="http://www.w3.org/2000/svg"
    aria-hidden="true"
    focusable="false"
  >
    <g v-if="kind === 'drink'">
      <ellipse cx="80" cy="111" rx="35" ry="7" fill="#382918" opacity=".1" />
      <path d="M50 35h60l-7 65H57z" fill="#fffaf0" stroke="#d8b994" stroke-width="3" stroke-linejoin="round" />
      <path d="M55 53h50l-4 40H59z" :fill="accent" opacity=".78" />
      <path d="m94 17 11 5-18 34-7-4z" fill="#f3a34c" stroke="#fff7e9" stroke-width="3" stroke-linejoin="round" />
      <circle cx="80" cy="71" r="7" fill="#f8edc8" opacity=".9" />
      <path d="M69 86c7 4 16 4 23 0" fill="none" stroke="#fff6da" stroke-width="3" stroke-linecap="round" />
      <path d="M46 35h68" fill="none" stroke="#fffdf5" stroke-width="5" stroke-linecap="round" />
    </g>
    <g v-else-if="kind === 'dessert'">
      <ellipse cx="80" cy="108" rx="45" ry="8" fill="#382918" opacity=".1" />
      <path d="m37 85 42-54 45 54z" fill="#f4d79c" stroke="#fffaf0" stroke-width="5" stroke-linejoin="round" />
      <path d="m37 85 42-54 45 54z" fill="none" stroke="#d5a86b" stroke-width="2" stroke-linejoin="round" />
      <path d="M38 84h86v13H38z" :fill="accent" />
      <path d="M38 97h86v8H38z" fill="#fff1d7" />
      <path d="M75 31c0-12 17-12 17 0 0 8-9 12-9 12s-8-4-8-12" fill="#e68c4b" />
      <circle cx="84" cy="25" r="4" fill="#fff5d7" />
    </g>
    <g v-else>
      <ellipse cx="80" cy="108" rx="54" ry="9" fill="#382918" opacity=".1" />
      <ellipse cx="80" cy="69" rx="61" ry="39" fill="#fffaf1" stroke="#ded3c1" stroke-width="3" />
      <path d="M26 66c4 30 24 47 54 47s50-17 54-47" :fill="accent" />
      <ellipse cx="80" cy="66" rx="55" ry="31" fill="#f4e5c6" stroke="#fffdf7" stroke-width="4" />
      <path d="M45 65c9-14 18 13 27-1s17 14 27-1 14 7 20 0" fill="none" stroke="#e6a14a" stroke-width="6" stroke-linecap="round" />
      <path d="M50 76c8-12 17 10 25-1s16 10 25-1 14 6 18 0" fill="none" stroke="#d77c3f" stroke-width="4" stroke-linecap="round" />
      <circle cx="56" cy="52" r="6" fill="#7a9c55" />
      <circle cx="105" cy="54" r="7" fill="#d95e68" />
      <circle cx="91" cy="82" r="5" fill="#edb94e" />
      <path d="m110 19 31 17" fill="none" stroke="#bb7a38" stroke-width="5" stroke-linecap="round" />
      <path d="m117 12 29 16" fill="none" stroke="#e8b45e" stroke-width="5" stroke-linecap="round" />
    </g>
  </svg>
</template>
