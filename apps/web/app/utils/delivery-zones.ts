import type { DeliveryZoneFeature, DeliveryZoneProperties, DeliveryZonePosition } from '../types/delivery-zone'

export const DELIVERY_ZONE_COLORS = [
  '#f08300', '#4775c5', '#7bbf55', '#a655b5', '#d94e4e',
  '#2a9d8f', '#d69e2e', '#cf5d88', '#5c6bc0', '#779b2f',
  '#e76f51', '#3d91b2', '#936639', '#b3496b', '#597d76',
  '#5f9e75', '#c77932', '#718096', '#b84d3d', '#338a73'
] as const
export const MAX_DELIVERY_ZONE_VERTICES = 500
export const MAX_DELIVERY_ZONE_RINGS = 20
export const MAX_DELIVERY_ZONE_TOTAL_VERTICES = 1000

export function defaultDeliveryZoneColor(index: number): string {
  return DELIVERY_ZONE_COLORS[index % DELIVERY_ZONE_COLORS.length] ?? DELIVERY_ZONE_COLORS[0]
}

export function hasOversizedDeliveryZoneRing(value: unknown): boolean {
  return Array.isArray(value) && value.some(ring => Array.isArray(ring) && ring.length > MAX_DELIVERY_ZONE_VERTICES + 1)
}

function segmentsIntersect(a: DeliveryZonePosition, b: DeliveryZonePosition, c: DeliveryZonePosition, d: DeliveryZonePosition): boolean {
  const orientation = (first: DeliveryZonePosition, second: DeliveryZonePosition, point: DeliveryZonePosition) =>
    (second[0] - first[0]) * (point[1] - first[1]) - (second[1] - first[1]) * (point[0] - first[0])
  const onSegment = (first: DeliveryZonePosition, second: DeliveryZonePosition, point: DeliveryZonePosition) =>
    point[0] >= Math.min(first[0], second[0]) - 1e-10 && point[0] <= Math.max(first[0], second[0]) + 1e-10
    && point[1] >= Math.min(first[1], second[1]) - 1e-10 && point[1] <= Math.max(first[1], second[1]) + 1e-10
  const abc = orientation(a, b, c)
  const abd = orientation(a, b, d)
  const cda = orientation(c, d, a)
  const cdb = orientation(c, d, b)
  if (((abc > 1e-10 && abd < -1e-10) || (abc < -1e-10 && abd > 1e-10))
    && ((cda > 1e-10 && cdb < -1e-10) || (cda < -1e-10 && cdb > 1e-10))) return true
  return (Math.abs(abc) <= 1e-10 && onSegment(a, b, c))
    || (Math.abs(abd) <= 1e-10 && onSegment(a, b, d))
    || (Math.abs(cda) <= 1e-10 && onSegment(c, d, a))
    || (Math.abs(cdb) <= 1e-10 && onSegment(c, d, b))
}

export function isValidDeliveryZoneRing(value: unknown): value is DeliveryZonePosition[] {
  if (!Array.isArray(value) || value.length < 4 || value.length > MAX_DELIVERY_ZONE_VERTICES + 1) return false
  const positions: DeliveryZonePosition[] = []
  for (const position of value) {
    if (!Array.isArray(position) || position.length < 2 || !Number.isFinite(position[0]) || !Number.isFinite(position[1])) return false
    if (Math.abs(position[0]) > 180 || Math.abs(position[1]) > 90) return false
    positions.push([position[0], position[1]])
  }
  const first = positions[0]!
  const last = positions[positions.length - 1]!
  if (Math.abs(first[0] - last[0]) > 1e-10 || Math.abs(first[1] - last[1]) > 1e-10) return false

  const vertices = positions.slice(0, -1)
  if (new Set(vertices.map(([longitude, latitude]) => `${longitude},${latitude}`)).size < 3) return false
  const edgeCount = vertices.length
  let doubledArea = 0
  for (let index = 0; index < edgeCount; index++) {
    const start = vertices[index]!
    const end = vertices[(index + 1) % edgeCount]!
    if (Math.abs(start[0] - end[0]) <= 1e-10 && Math.abs(start[1] - end[1]) <= 1e-10) return false
    doubledArea += start[0] * end[1] - end[0] * start[1]
  }
  if (Math.abs(doubledArea) <= 1e-12) return false
  for (let firstEdge = 0; firstEdge < edgeCount; firstEdge++) {
    for (let secondEdge = firstEdge + 1; secondEdge < edgeCount; secondEdge++) {
      if (secondEdge === firstEdge + 1 || (firstEdge === 0 && secondEdge === edgeCount - 1)) continue
      if (segmentsIntersect(vertices[firstEdge]!, vertices[(firstEdge + 1) % edgeCount]!, vertices[secondEdge]!, vertices[(secondEdge + 1) % edgeCount]!)) return false
    }
  }
  return true
}

function pointInRing(point: DeliveryZonePosition, ring: number[][]): boolean {
  let inside = false
  for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
    const a = ring[i]
    const b = ring[j]
    if (!a || !b) continue
    const cross = (point[0] - a[0]!) * (b[1]! - a[1]!) - (point[1] - a[1]!) * (b[0]! - a[0]!)
    if (Math.abs(cross) < 1e-10
      && point[0] >= Math.min(a[0]!, b[0]!) - 1e-10 && point[0] <= Math.max(a[0]!, b[0]!) + 1e-10
      && point[1] >= Math.min(a[1]!, b[1]!) - 1e-10 && point[1] <= Math.max(a[1]!, b[1]!) + 1e-10) return true
    const crosses = ((a[1]! > point[1]) !== (b[1]! > point[1]))
      && point[0] < ((b[0]! - a[0]!) * (point[1] - a[1]!)) / ((b[1]! - a[1]!) || Number.EPSILON) + a[0]!
    if (crosses) inside = !inside
  }
  return inside
}

function ringsIntersect(firstRing: number[][], secondRing: number[][]): boolean {
  for (let firstIndex = 0; firstIndex < firstRing.length - 1; firstIndex++) {
    const firstStart = firstRing[firstIndex]
    const firstEnd = firstRing[firstIndex + 1]
    if (!firstStart || !firstEnd) continue
    for (let secondIndex = 0; secondIndex < secondRing.length - 1; secondIndex++) {
      const secondStart = secondRing[secondIndex]
      const secondEnd = secondRing[secondIndex + 1]
      if (!secondStart || !secondEnd) continue
      if (Math.max(firstStart[0]!, firstEnd[0]!) < Math.min(secondStart[0]!, secondEnd[0]!) - 1e-10
        || Math.max(secondStart[0]!, secondEnd[0]!) < Math.min(firstStart[0]!, firstEnd[0]!) - 1e-10
        || Math.max(firstStart[1]!, firstEnd[1]!) < Math.min(secondStart[1]!, secondEnd[1]!) - 1e-10
        || Math.max(secondStart[1]!, secondEnd[1]!) < Math.min(firstStart[1]!, firstEnd[1]!) - 1e-10) continue
      if (segmentsIntersect(
        [firstStart[0]!, firstStart[1]!],
        [firstEnd[0]!, firstEnd[1]!],
        [secondStart[0]!, secondStart[1]!],
        [secondEnd[0]!, secondEnd[1]!]
      )) return true
    }
  }
  return false
}

function ringsHaveValidTopology(rings: DeliveryZonePosition[][]): boolean {
  const outer = rings[0]
  if (!outer) return false
  for (let index = 1; index < rings.length; index++) {
    const hole = rings[index]
    const holePoint = hole?.[0]
    if (!hole || !holePoint || !pointInRing([holePoint[0]!, holePoint[1]!], outer) || ringsIntersect(outer, hole)) return false
    for (let otherIndex = 1; otherIndex < index; otherIndex++) {
      const otherHole = rings[otherIndex]
      const otherPoint = otherHole?.[0]
      if (!otherHole || !otherPoint
        || ringsIntersect(otherHole, hole)
        || pointInRing([holePoint[0]!, holePoint[1]!], otherHole)
        || pointInRing([otherPoint[0]!, otherPoint[1]!], hole)) return false
    }
  }
  return true
}

export function validDeliveryZoneRings(value: unknown): DeliveryZonePosition[][] | null {
  if (!Array.isArray(value) || value.length === 0 || value.length > MAX_DELIVERY_ZONE_RINGS) return null
  const rings: DeliveryZonePosition[][] = []
  let totalVertices = 0
  for (const ring of value) {
    if (!isValidDeliveryZoneRing(ring)) return null
    totalVertices += ring.length - 1
    if (totalVertices > MAX_DELIVERY_ZONE_TOTAL_VERTICES) return null
    rings.push(ring.map(([longitude, latitude]): DeliveryZonePosition => [longitude, latitude]))
  }
  return ringsHaveValidTopology(rings) ? rings : null
}

function featureContains(point: DeliveryZonePosition, feature: DeliveryZoneFeature): boolean {
  const rings = validDeliveryZoneRings(feature.geometry?.coordinates)
  if (!rings?.[0] || !pointInRing(point, rings[0])) return false
  return !rings.slice(1).some(hole => pointInRing(point, hole))
}

export function findDeliveryZone(point: DeliveryZonePosition | null, features: DeliveryZoneFeature[] | null | undefined): DeliveryZoneFeature | null {
  if (!point || !Array.isArray(features)) return null
  return features.find(feature => featureContains(point, feature)) ?? null
}

function rangeError(
  properties: DeliveryZoneProperties,
  minKey: 'delivery_price_min' | 'delivery_time_min',
  maxKey: 'delivery_price_max' | 'delivery_time_max',
  label: string,
  minimum: number,
  maximum: number
): string | null {
  const minRaw = properties[minKey]
  const maxRaw = properties[maxKey]
  const isSet = (value: unknown) => value !== null && value !== undefined && value !== ''
  if (isSet(minRaw) !== isSet(maxRaw)) return `Укажите обе границы диапазона «${label}» или оставьте обе пустыми.`
  if (!isSet(minRaw)) return null
  const min = Number(minRaw)
  const max = Number(maxRaw)
  const hasAtMostTwoFractionDigits = (value: unknown): boolean => {
    if (typeof value !== 'number' && typeof value !== 'string') return false
    const raw = String(value).trim()
    if (!/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/.test(raw)) return false
    return (raw.split('.')[1] ?? '').replace(/0+$/, '').length <= 2
  }
  const invalidFraction = label === 'стоимость доставки'
    && (!hasAtMostTwoFractionDigits(minRaw) || !hasAtMostTwoFractionDigits(maxRaw))
  const invalidMinutes = label === 'время доставки в минутах' && (!Number.isInteger(min) || !Number.isInteger(max))
  if (invalidFraction) return 'Стоимость доставки укажите с точностью до копеек (не более двух знаков после запятой).'
  if (!Number.isFinite(min) || !Number.isFinite(max) || min < minimum || max > maximum || max < min || invalidMinutes) {
    return `Проверьте диапазон «${label}»: допустимо от ${minimum} до ${maximum}, верхняя граница не меньше нижней.`
  }
  return null
}

export function deliveryZoneMetadataError(properties: DeliveryZoneProperties = {}): string | null {
  if (properties.color && !/^#[\da-f]{6}$/i.test(properties.color)) return 'Выберите корректный цвет зоны.'
  return rangeError(properties, 'delivery_price_min', 'delivery_price_max', 'стоимость доставки', 0, 99999999.99)
    ?? rangeError(properties, 'delivery_time_min', 'delivery_time_max', 'время доставки в минутах', 1, 1440)
}

export function zoneEstimate(feature: DeliveryZoneFeature, index: number): NonNullable<import('../types/delivery-zone').DeliveryZoneEstimate> {
  const properties = feature.properties ?? {}
  const optionalNumber = (value: number | string | null | undefined): number | null => {
    if (value === null || value === undefined || value === '') return null
    const parsed = Number(value)
    return Number.isFinite(parsed) ? parsed : null
  }
  return {
    name: properties.name?.trim() || `Зона ${index + 1}`,
    color: properties.color && /^#[\da-f]{6}$/i.test(properties.color) ? properties.color : defaultDeliveryZoneColor(index),
    deliveryPriceMin: optionalNumber(properties.delivery_price_min),
    deliveryPriceMax: optionalNumber(properties.delivery_price_max),
    deliveryTimeMin: optionalNumber(properties.delivery_time_min),
    deliveryTimeMax: optionalNumber(properties.delivery_time_max)
  }
}
