export type PlatformIntegrationStatuses = {
  reverse_geocoding: boolean
  mail: boolean
  platform_domain: boolean
  yookassa: boolean
  iiko: boolean
  android_signing: boolean
  ios_signing: boolean
}

export type PlatformIntegrationStatusResponse = {
  integrations: PlatformIntegrationStatuses
  mail_setup_issues: string[]
  production_checks: Record<PlatformProductionCheckKey, boolean>
  runtime: PlatformRuntimeStatus
}

export type PlatformRuntimeCheckStatus = 'ready' | 'attention' | 'unavailable' | 'not_applicable'
export type PlatformRuntimeCheckKey =
  | 'database_connection'
  | 'database_migrations'
  | 'public_image_storage'
  | 'queue_backend'
  | 'persistent_cache_locks'
  | 'queue_table'
  | 'mobile_build_queue_table'
  | 'mobile_build_reservation_window'
  | 'failed_jobs_table'
  | 'geocoder_endpoints'

export type PlatformRuntimeStatus = {
  environment: string
  checked_at: string
  pending_migrations: number | null
  database_hint: string | null
  checks: Record<PlatformRuntimeCheckKey, PlatformRuntimeCheckStatus>
}

export type PlatformProductionCheckKey =
  | 'debug_disabled'
  | 'app_url_https'
  | 'platform_frontend_url_https'
  | 'geocoder_transport_secure'
  | 'production_geocoder_endpoint'
  | 'persistent_queue'
  | 'order_personal_data_retention'

export type PlatformProductionChecks = Record<PlatformProductionCheckKey, boolean>

export type PlatformIntegrationCard = {
  key: keyof PlatformIntegrationStatuses
  title: string
  description: string
  environment: string
}
