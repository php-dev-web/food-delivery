type AdminUser = { id: number; name: string; email: string; is_platform_admin: boolean; companies?: Array<{ id: number; name: string; slug: string; role: string }> }

function isAdminUser(value: unknown): value is AdminUser {
  if (value === null || typeof value !== 'object') return false
  const candidate = value as Partial<AdminUser>
  return typeof candidate.id === 'number'
    && typeof candidate.name === 'string'
    && typeof candidate.email === 'string'
    && typeof candidate.is_platform_admin === 'boolean'
    && (candidate.companies === undefined || (Array.isArray(candidate.companies) && candidate.companies.every((company: unknown) => {
      if (company === null || typeof company !== 'object') return false
      const record = company as Record<string, unknown>
      return typeof record.id === 'number'
        && typeof record.name === 'string'
        && typeof record.slug === 'string'
        && typeof record.role === 'string'
    })))
}

export function useAdminApi() {
  const config = useRuntimeConfig()
  const token = useState<string>('admin-token', () => '')
  const user = useState<AdminUser | null>('admin-user', () => null)
  const initialized = useState<boolean>('admin-session-ready', () => false)
  const apiBase = String(config.public.apiBase).replace(/\/$/, '')

  function errorDetails(error: unknown) {
    const details = error !== null && typeof error === 'object'
      ? error as { statusCode?: unknown; data?: unknown; message?: unknown }
      : {}
    const data = details.data !== null && typeof details.data === 'object'
      ? details.data as { message?: unknown; errors?: unknown }
      : {}
    const errorBag = data.errors !== null && typeof data.errors === 'object' && !Array.isArray(data.errors)
      ? data.errors as Record<string, unknown>
      : {}
    const validationError = Object.entries(errorBag)
      .flatMap(([field, value]) => (Array.isArray(value) ? value : [value])
        .filter((message): message is string => typeof message === 'string' && message.trim() !== '')
        .map(message => `${field}: ${message}`))
      .at(0)

    return {
      statusCode: details.statusCode,
      data: details.data,
      message: [validationError, data.message, details.message].find((value): value is string => typeof value === 'string' && value.trim() !== '')
    }
  }

  function clearStoredSession() {
    try {
      sessionStorage.removeItem('eda-admin-token')
      sessionStorage.removeItem('eda-admin-user')
    } catch {
      // In-memory session state still resets when browser storage is unavailable.
    }
  }

  function storeSession(sessionToken: string, sessionUser: AdminUser) {
    try {
      sessionStorage.setItem('eda-admin-token', sessionToken)
      sessionStorage.setItem('eda-admin-user', JSON.stringify(sessionUser))
    } catch {
      // Login still works for this page session if browser storage is unavailable.
    }
  }

  function initialize() {
    if (import.meta.client && !initialized.value) {
      try {
        const storedToken = sessionStorage.getItem('eda-admin-token') || ''
        const storedUser = sessionStorage.getItem('eda-admin-user')
        const parsedUser: unknown = storedUser ? JSON.parse(storedUser) : null

        if (storedToken && isAdminUser(parsedUser)) {
          token.value = storedToken
          user.value = parsedUser
        } else {
          clearStoredSession()
          token.value = ''
          user.value = null
        }
      } catch {
        clearStoredSession()
        token.value = ''
        user.value = null
      }
      initialized.value = true
    }
  }

  async function login(email: string, password: string) {
    const result = await $fetch<{ token: string; user: AdminUser }>(`${apiBase}/auth/token`, {
      method: 'POST', body: { email, password, device_name: 'web-admin' }
    })
    token.value = result.token
    user.value = result.user
    initialized.value = true
    storeSession(result.token, result.user)
    return result.user
  }

  async function request<T>(path: string, options: Record<string, unknown> = {}) {
    if (!token.value) throw new Error('Войдите в админку, чтобы продолжить.')
    try {
      return await $fetch<T>(`${apiBase}${path}`, {
        ...options,
        headers: { ...((options.headers || {}) as Record<string, string>), Authorization: `Bearer ${token.value}` }
      })
    } catch (error: unknown) {
      const details = errorDetails(error)
      if (details.statusCode === 401) await logout()
      throw new Error(details.message || 'Не удалось выполнить запрос.')
    }
  }

  async function download(path: string, filename: string, body?: Record<string, unknown>) {
    if (!token.value) throw new Error('Войдите в админку, чтобы продолжить.')
    try {
      const blob = await $fetch<Blob>(`${apiBase}${path}`, {
        ...(body ? { method: 'POST', body } : {}),
        headers: { Authorization: `Bearer ${token.value}` },
        responseType: 'blob'
      })
      const url = URL.createObjectURL(blob)
      const link = document.createElement('a')
      link.href = url
      link.download = filename
      document.body.append(link)
      link.click()
      link.remove()
      window.setTimeout(() => URL.revokeObjectURL(url), 1000)
    } catch (error: unknown) {
      const details = errorDetails(error)
      let responseMessage = ''
      if (typeof Blob !== 'undefined' && details.data instanceof Blob) {
        try {
          const payload: unknown = JSON.parse(await details.data.text())
          if (payload !== null && typeof payload === 'object' && 'message' in payload && typeof payload.message === 'string') {
            responseMessage = payload.message
          }
        } catch {
          // Keep the HTTP error message when the response is not JSON.
        }
      }
      if (details.statusCode === 401) await logout()
      throw new Error(responseMessage || details.message || 'Не удалось скачать файл.')
    }
  }

  async function logout() {
    const activeToken = token.value
    token.value = ''
    user.value = null
    if (import.meta.client) {
      clearStoredSession()
      if (activeToken) {
        void $fetch(`${apiBase}/auth/token`, { method: 'DELETE', headers: { Authorization: `Bearer ${activeToken}` } })
          .catch(() => { /* Local logout remains effective if the API is unavailable. */ })
      }
      await navigateTo('/admin/login')
    }
  }

  return { token, user, initialized, initialize, login, request, download, logout }
}
