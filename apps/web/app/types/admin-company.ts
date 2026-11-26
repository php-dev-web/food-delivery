export type AdminCompanyStats = {
  new_orders: number
  orders_today: number
  sales_today: number | string
  active_products: number
  active_branches: number
  total_domains: number
  active_domains: number
}

export type AdminSubscriptionUsage = {
  products: number
  branches: number
  domains: number
}

export type AdminSubscription = {
  plan_name: string | null
  status: string | null
  starts_on: string | null
  ends_on: string | null
  max_products: number | null
  max_branches: number | null
  max_domains: number | null
  usage?: AdminSubscriptionUsage
  auto_renew_enabled?: boolean
  plan?: { id: number; name: string; slug: string } | null
}

export type AdminDashboardResponse = {
  access_as_of_date: string
  company: { id: number; name: string; slug: string }
  subscription: AdminSubscription
  stats: AdminCompanyStats
}

export type AdminBillingPlan = {
  id: number
  name: string
  slug: string
  amount: number | string
  currency: string
  duration_days: number
  max_products: number | null
  max_branches: number | null
  max_domains: number | null
  is_active: boolean
}

export type AdminBillingPayment = {
  id: number
  subscription_plan_id: number
  status: 'creating' | 'pending' | 'waiting_for_capture' | 'succeeded' | 'canceled' | 'failed'
  amount: number | string
  currency: string
  confirmation_url: string | null
  paid_at: string | null
  created_at: string
}

export type AdminPaymentResult = {
  id: number
  status: AdminBillingPayment['status']
  amount: number | string
  currency: string
  confirmation_url: string | null
  paid_at: string | null
  kind: string
  auto_renew_requested: boolean
}

export type AdminBillingResponse = {
  plans: AdminBillingPlan[]
  subscription: AdminSubscription | null
  auto_renew_available: boolean
  auto_renew_needs_consent: boolean
  payments: AdminBillingPayment[]
}

export type AdminBranch = {
  id: number
  name: string
  address: string | null
  is_active: boolean
  iiko_terminal_group_id: string | null
}

export type AdminTenantDomain = {
  id: number
  domain: string
  status: 'pending' | 'active'
  created_at: string
}

export type AdminDomainDns = {
  domain_id: number
  domain: string
  record_type: 'TXT'
  host: string
  value: string
  target: string | null
}

export type AdminTeamMember = {
  id: number
  name: string
  email: string
  role: 'owner' | 'admin' | 'operator'
}

export type AdminTeamInvitation = {
  id: number
  email: string
  role: 'admin' | 'operator'
  expires_at: string
  created_at: string
}

export type AdminMobileBuild = {
  id: number
  platform: 'android' | 'ios'
  build_type: 'preview' | 'release'
  status: 'queued' | 'preparing' | 'building' | 'succeeded' | 'failed' | 'expired'
  artifact_name: string | null
  artifact_size: number | null
  error: string | null
  artifact_expires_at: string | null
  created_at: string
}

export type AdminMobileBuildsResponse = {
  builds: AdminMobileBuild[]
  release_available: boolean
  ios_release_available: boolean
  artifact_retention_days: number | null
}
