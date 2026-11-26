export type AdminOrderStatus = 'new' | 'accepted' | 'cooking' | 'ready' | 'delivering' | 'completed' | 'cancelled'

export type AdminOrderItem = {
  id: number
  name_snapshot: string
  quantity: number
  line_total: number | string
  modifiers_snapshot?: Array<{
    group_id: string
    group_name: string
    options: Array<{ option_id: string; name: string; price: number | string }>
  }> | null
}

export type AdminDeliveryEstimate = {
  name: string
  color: string | null
  delivery_price_min: number | string | null
  delivery_price_max: number | string | null
  delivery_time_min: number | string | null
  delivery_time_max: number | string | null
}

export type AdminOrder = {
  id: number
  created_at: string
  customer_phone: string
  fulfillment_type: 'delivery' | 'pickup'
  address: string | null
  delivery_latitude: number | string | null
  delivery_longitude: number | string | null
  delivery_estimate: AdminDeliveryEstimate | null
  branch_name_snapshot: string | null
  branch_address_snapshot: string | null
  branch: { name: string; address: string | null } | null
  items: AdminOrderItem[]
  total: number | string
  status: AdminOrderStatus
  pos_adapter: 'fake' | 'iiko'
  sync_status: 'pending' | 'sending' | 'accepted' | 'failed' | 'cancelled'
  can_cancel_locally: boolean
  can_advance_status_locally: boolean
  requires_retry_confirmation: boolean
  iiko_delivery_status: string | null
  iiko_sync_error: string | null
}

export type AdminOrderListResponse = {
  data: AdminOrder[]
  current_page: number
  last_page: number
  total: number
}
