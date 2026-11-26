export type DeliveryZonePosition = [number, number]

export type DeliveryZoneProperties = {
  name?: string
  color?: string
  delivery_price_min?: number | string | null
  delivery_price_max?: number | string | null
  delivery_time_min?: number | string | null
  delivery_time_max?: number | string | null
}

export type DeliveryZoneFeature = {
  type: 'Feature'
  properties?: DeliveryZoneProperties
  geometry: { type: 'Polygon'; coordinates: number[][][] }
}

export type DeliveryZoneCollection = {
  type: 'FeatureCollection'
  features: DeliveryZoneFeature[]
}

export type DeliveryZoneEstimate = {
  name: string
  color: string
  deliveryPriceMin: number | null
  deliveryPriceMax: number | null
  deliveryTimeMin: number | null
  deliveryTimeMax: number | null
} | null
