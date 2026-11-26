const isProduction = process.env.NODE_ENV === 'production'
const apiProxyTarget = (process.env.NUXT_API_PROXY_TARGET || 'http://127.0.0.1:8000').replace(/\/$/, '')

export default defineNuxtConfig({
  compatibilityDate: '2026-11-14',
  devtools: { enabled: true },
  css: ['~/assets/css/main.css', '~/assets/css/cafe-storefront.css'],
  runtimeConfig: {
    public: {
      // Keep browser requests same-origin; Nuxt forwards the API path in development.
      apiBase: process.env.NUXT_PUBLIC_API_BASE || '/api/v1',
      tenantSlug: process.env.NUXT_PUBLIC_TENANT_SLUG ?? (isProduction ? '' : 'demo'),
      platformHost: process.env.NUXT_PUBLIC_PLATFORM_HOST || (isProduction ? '' : 'localhost'),
      mapStyleUrl: 'https://tiles.openfreemap.org/styles/bright',
    }
  },
  // /api/** strips its mount prefix, then restores it in the target so
  // /api/v1/... reaches Laravel as /api/v1/... rather than /v1/....
  routeRules: {
    '/admin': { appLayout: 'admin' },
    '/admin/**': { appLayout: 'admin' },
    '/admin.css': { headers: { 'cache-control': 'no-cache' } },
    ...(!isProduction ? { '/api/**': { proxy: `${apiProxyTarget}/api/**` } } : {}),
  },
  app: {
    head: {
      title: 'Доставка еды',
      meta: [{ name: 'theme-color', content: '#f5f3ee' }, { name: 'viewport', content: 'width=device-width, initial-scale=1, viewport-fit=cover' }],
      link: [
        { rel: 'preload', href: '/fonts/manrope-cyrillic.woff2', as: 'font', type: 'font/woff2', crossorigin: 'anonymous' }
      ]
    }
  }
})
