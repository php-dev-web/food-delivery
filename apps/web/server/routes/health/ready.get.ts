defineRouteMeta({
  openAPI: {
    tags: ['Health'],
    summary: 'Check that the Nuxt web process can serve requests',
    responses: {
      '200': { description: 'Nuxt web process is ready' },
    },
  },
})

export default defineEventHandler((event) => {
  setResponseHeader(event, 'cache-control', 'no-store')

  return { status: 'ready' }
})
