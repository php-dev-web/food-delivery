function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null
}

export function getAdminErrorMessage(error: unknown, fallback: string): string {
  if (isRecord(error) && isRecord(error.data)) {
    if (isRecord(error.data.errors)) {
      const firstValidationMessage = Object.values(error.data.errors)
        .flatMap(value => Array.isArray(value) ? value : [value])
        .find((message): message is string => typeof message === 'string' && message.trim() !== '')
      if (firstValidationMessage) return firstValidationMessage
    }
    if (typeof error.data.message === 'string' && error.data.message.trim()) return error.data.message
  }
  if (error instanceof Error && error.message) {
    if (/(?:fetch failed|failed to fetch|networkerror|network error|load failed|err_connection_|econnrefused|econnreset|enotfound|timed out|timeout of \d+\s*ms exceeded|aborterror|request aborted)/i.test(error.message)) {
      return 'Не удалось связаться с сервером. Проверьте подключение и попробуйте ещё раз.'
    }

    return error.message
  }
  return fallback
}

export function getAdminErrorCode(error: unknown): string | null {
  if (!isRecord(error) || !isRecord(error.data) || typeof error.data.code !== 'string') return null
  return error.data.code
}
