<script setup lang="ts">
import type { GeoJSONSource, Map as MapLibreMap } from 'maplibre-gl'
import type { DeliveryZoneCollection, DeliveryZoneFeature, DeliveryZonePosition, DeliveryZoneProperties } from '../types/delivery-zone'
import { defaultDeliveryZoneColor, deliveryZoneMetadataError, hasOversizedDeliveryZoneRing, isValidDeliveryZoneRing, MAX_DELIVERY_ZONE_RINGS, MAX_DELIVERY_ZONE_TOTAL_VERTICES, MAX_DELIVERY_ZONE_VERTICES, validDeliveryZoneRings } from '../utils/delivery-zones'

type NumericZoneProperty = 'delivery_price_min' | 'delivery_price_max' | 'delivery_time_min' | 'delivery_time_max'

const props = defineProps<{ modelValue: string; locationQuery?: string; tenantSlug: string }>()
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
const config = useRuntimeConfig()
const apiBase = String(config.public.apiBase || '/api/v1').replace(/\/$/, '')
const mapStyleUrl = String(config.public.mapStyleUrl || 'https://tiles.openfreemap.org/styles/bright')
const mapElement = ref<HTMLElement | null>(null)
const mapFrame = ref<HTMLElement | null>(null)
const mapError = ref('')
const collectionError = ref('')
const isMapReady = ref(false)
const isDrawing = ref(false)
const zoneName = ref('Зона доставки')
const zoneColor = ref(defaultDeliveryZoneColor(0))
const draftProperties = reactive({ delivery_price_min: '', delivery_price_max: '', delivery_time_min: '', delivery_time_max: '' })
const currentPoints = ref<DeliveryZonePosition[]>([])
const savedZones = ref<DeliveryZoneCollection>(emptyCollection())
let map: MapLibreMap | null = null
let mapLibrary: typeof import('maplibre-gl') | null = null
let mapResizeObserver: ResizeObserver | null = null
let mapLocationController: AbortController | null = null

function emptyCollection(): DeliveryZoneCollection {
  return { type: 'FeatureCollection', features: [] }
}

function parseCollection(value: string): DeliveryZoneCollection {
  try {
    const parsed: unknown = JSON.parse(value)
    if (typeof parsed !== 'object' || parsed === null || !('features' in parsed) || !Array.isArray(parsed.features) || !('type' in parsed) || parsed.type !== 'FeatureCollection') {
      throw new Error('Ожидается GeoJSON FeatureCollection.')
    }
    if (parsed.features.length > 20) throw new Error('Можно сохранить не более 20 зон.')
    const features: DeliveryZoneFeature[] = parsed.features.map((feature: unknown, index: number) => {
      if (typeof feature !== 'object' || feature === null || !('type' in feature) || feature.type !== 'Feature' || !('geometry' in feature)) {
        throw new Error('В GeoJSON найдена запись, которая не является Feature.')
      }
      const geometry = feature.geometry
      if (typeof geometry !== 'object' || geometry === null || !('type' in geometry) || geometry.type !== 'Polygon' || !('coordinates' in geometry) || !Array.isArray(geometry.coordinates) || geometry.coordinates.length === 0) {
        throw new Error('У каждой зоны должен быть Polygon с внешним контуром.')
      }
      const coordinateRings = geometry.coordinates as unknown[]
      if (coordinateRings.length > MAX_DELIVERY_ZONE_RINGS) throw new Error(`Одна зона может содержать не более ${MAX_DELIVERY_ZONE_RINGS - 1} внутренних контуров.`)
      if (hasOversizedDeliveryZoneRing(coordinateRings)) throw new Error(`Контур может содержать не более ${MAX_DELIVERY_ZONE_VERTICES} вершин.`)
      if (!coordinateRings.every(isValidRing)) throw new Error('Контур должен быть замкнутым и содержать минимум три разные точки с корректными координатами.')
      const totalVertices = coordinateRings.reduce((total, ring) => total + (Array.isArray(ring) ? ring.length - 1 : 0), 0)
      if (totalVertices > MAX_DELIVERY_ZONE_TOTAL_VERTICES) throw new Error(`Все контуры зоны вместе могут содержать не более ${MAX_DELIVERY_ZONE_TOTAL_VERTICES} вершин.`)
      const coordinates = validDeliveryZoneRings(coordinateRings)
      if (!coordinates) throw new Error('Внутренние контуры должны быть внутри внешнего и не пересекаться между собой или с его границей.')
      const properties = 'properties' in feature ? feature.properties : null
      const name = typeof properties === 'object' && properties !== null && 'name' in properties && typeof properties.name === 'string'
        ? properties.name
        : 'Зона доставки'
      const sourceProperties: Record<string, unknown> = typeof properties === 'object' && properties !== null ? properties as Record<string, unknown> : {}
      const color = 'color' in sourceProperties && typeof sourceProperties.color === 'string' && /^#[\da-f]{6}$/i.test(sourceProperties.color)
        ? sourceProperties.color
        : defaultDeliveryZoneColor(index)
      const normalizedProperties: DeliveryZoneProperties = { name, color }
      for (const key of ['delivery_price_min', 'delivery_price_max', 'delivery_time_min', 'delivery_time_max'] as const) {
        const value = key in sourceProperties ? sourceProperties[key] : undefined
        if (value === null || typeof value === 'number' || typeof value === 'string') normalizedProperties[key] = value
      }
      return { type: 'Feature', properties: normalizedProperties, geometry: { type: 'Polygon', coordinates } }
    })
    collectionError.value = ''
    return { type: 'FeatureCollection', features }
  } catch {
    collectionError.value = 'Сохранённые зоны содержат ошибку GeoJSON. Исправьте GeoJSON в разделе «Дополнительно», чтобы безопасно продолжить редактирование.'
    return emptyCollection()
  }
}

function isValidRing(value: unknown): value is DeliveryZonePosition[] {
  return isValidDeliveryZoneRing(value)
}

function previewCollection(): DeliveryZoneCollection {
  const features = [...savedZones.value.features]
  if (currentPoints.value.length >= 3) {
    const ring = [...currentPoints.value, currentPoints.value[0]!]
    features.push({ type: 'Feature', properties: draftZoneProperties(), geometry: { type: 'Polygon', coordinates: [ring] } })
  }
  return { type: 'FeatureCollection', features }
}

function rangeValue(value: string): number | null {
  return value.trim() ? Number(value) : null
}

function draftZoneProperties(): DeliveryZoneProperties {
  return {
    name: zoneName.value.trim() || `Зона ${savedZones.value.features.length + 1}`,
    color: zoneColor.value,
    delivery_price_min: rangeValue(draftProperties.delivery_price_min),
    delivery_price_max: rangeValue(draftProperties.delivery_price_max),
    delivery_time_min: rangeValue(draftProperties.delivery_time_min),
    delivery_time_max: rangeValue(draftProperties.delivery_time_max)
  }
}

const draftMetadataError = computed(() => deliveryZoneMetadataError(draftZoneProperties()))
const draftRingInvalid = computed(() => currentPoints.value.length >= 3
  && !isValidDeliveryZoneRing([...currentPoints.value, currentPoints.value[0]!]))

function emitSavedZones() {
  emit('update:modelValue', JSON.stringify(savedZones.value, null, 2))
  refreshMapData()
}

function updateSavedZoneField(index: number, key: 'name' | 'color' | NumericZoneProperty, event: Event) {
  const zone = savedZones.value.features[index]
  if (!zone) return
  const value = (event.target as HTMLInputElement).value
  zone.properties ??= {}
  if (key === 'name' || key === 'color') zone.properties[key] = value
  else zone.properties[key] = value === '' ? null : value
  emitSavedZones()
}

function savedZoneError(zone: DeliveryZoneFeature): string | null {
  return deliveryZoneMetadataError(zone.properties ?? {} as DeliveryZoneProperties)
}

function refreshMapData() {
  const source = map?.getSource('delivery-zones')
  if (source instanceof (mapLibrary?.GeoJSONSource ?? Object)) (source as GeoJSONSource).setData(previewCollection() as never)
  const pointsSource = map?.getSource('delivery-zone-draft-points')
  if (pointsSource instanceof (mapLibrary?.GeoJSONSource ?? Object)) {
    ;(pointsSource as GeoJSONSource).setData({
      type: 'FeatureCollection',
      features: currentPoints.value.map((coordinates, index) => ({
        type: 'Feature',
        properties: { number: index + 1 },
        geometry: { type: 'Point', coordinates }
      }))
    } as never)
  }
  const lineSource = map?.getSource('delivery-zone-draft-line')
  if (lineSource instanceof (mapLibrary?.GeoJSONSource ?? Object)) {
    ;(lineSource as GeoJSONSource).setData({
      type: 'FeatureCollection',
      features: currentPoints.value.length > 1 ? [{ type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: currentPoints.value } }] : []
    } as never)
  }
}

function startDrawing() {
  if (savedZones.value.features.length >= 20) {
    mapError.value = 'Можно сохранить не более 20 зон. Удалите существующую зону, чтобы добавить новую.'
    return
  }
  // A late geocoding result can recenter the map while the owner is drawing.
  mapLocationController?.abort()
  mapLocationController = null
  isDrawing.value = true
  zoneName.value = `Зона ${savedZones.value.features.length + 1}`
  zoneColor.value = defaultDeliveryZoneColor(savedZones.value.features.length)
  Object.assign(draftProperties, { delivery_price_min: '', delivery_price_max: '', delivery_time_min: '', delivery_time_max: '' })
  currentPoints.value = []
  mapError.value = ''
  syncDrawingMode()
}

function cancelDrawing() {
  isDrawing.value = false
  currentPoints.value = []
  syncDrawingMode()
  refreshMapData()
}

function finishDrawing() {
  if (savedZones.value.features.length >= 20) {
    mapError.value = 'Можно сохранить не более 20 зон. Удалите существующую зону, чтобы добавить новую.'
    return
  }
  if (draftMetadataError.value) {
    mapError.value = draftMetadataError.value
    return
  }
  if (currentPoints.value.length < 3) {
    mapError.value = 'Для зоны нужно отметить на карте минимум три точки.'
    return
  }
  const ring = [...currentPoints.value, currentPoints.value[0]!]
  if (!isValidDeliveryZoneRing(ring)) {
    mapError.value = 'Контур должен быть замкнутым, иметь площадь и не пересекать сам себя. Отмените последнюю точку или нарисуйте границу заново.'
    return
  }
  savedZones.value.features.push({
    type: 'Feature',
    properties: draftZoneProperties(),
    geometry: { type: 'Polygon', coordinates: [ring] }
  })
  emitSavedZones()
  isDrawing.value = false
  currentPoints.value = []
  syncDrawingMode()
  mapError.value = ''
  refreshMapData()
}

function setMapCursor(cursor: string) {
  if (!map) return
  map.getCanvas().style.cursor = cursor
  map.getCanvasContainer().style.cursor = cursor
}

function syncDrawingMode() {
  if (!map) return
  if (isDrawing.value) {
    // A plain click adds a vertex; a drag pans the map. MapLibre suppresses
    // the click event after a drag, so keep its normal gestures enabled.
    map.dragPan.enable()
    map.doubleClickZoom.disable()
    map.touchZoomRotate.enable()
    map.touchPitch.enable()
    setMapCursor('crosshair')
  } else {
    map.dragPan.enable()
    map.doubleClickZoom.enable()
    map.touchZoomRotate.enable()
    map.touchPitch.enable()
    setMapCursor('')
  }
}

function onEditorKeydown(event: KeyboardEvent) {
  if (!isDrawing.value || event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement) return
  if (event.key === 'Escape') {
    event.preventDefault()
    cancelDrawing()
  } else if (event.key === 'Backspace' && currentPoints.value.length) {
    event.preventDefault()
    undoPoint()
  } else if (event.key === 'Enter' && currentPoints.value.length >= 3) {
    event.preventDefault()
    finishDrawing()
  }
}

const mapNameProperties = new Set(['name', 'name:latin', 'name:nonlatin', 'name:en', 'name_en'])

function localizeMapNameExpression(value: unknown): unknown {
  if (!Array.isArray(value)) return value
  if (value[0] === 'get' && typeof value[1] === 'string' && mapNameProperties.has(value[1])) {
    return ['coalesce', ['get', 'name:ru'], ['get', 'name'], ['get', 'name:latin'], ['get', 'name:nonlatin']]
  }
  let changed = false
  const localized = value.map(item => {
    const next = localizeMapNameExpression(item)
    if (next !== item) changed = true
    return next
  })
  return changed ? localized : value
}

function applyRussianMapLabels(mapInstance: MapLibreMap) {
  for (const layer of mapInstance.getStyle().layers) {
    if (layer.type !== 'symbol') continue
    const textField = layer.layout?.['text-field']
    if (typeof textField === 'string' && mapNameProperties.has(textField)) {
      mapInstance.setLayoutProperty(layer.id, 'text-field', ['coalesce', ['get', 'name:ru'], ['get', 'name'], ['get', 'name:latin'], ['get', 'name:nonlatin']])
      continue
    }
    if (!Array.isArray(textField)) continue
    const localized = localizeMapNameExpression(textField)
    if (localized !== textField) mapInstance.setLayoutProperty(layer.id, 'text-field', localized as never)
  }
}

function removeZone(index: number) {
  savedZones.value.features.splice(index, 1)
  emitSavedZones()
}

function undoPoint() {
  currentPoints.value.pop()
  refreshMapData()
}

watch(() => props.modelValue, (value) => {
  savedZones.value = parseCollection(value)
  refreshMapData()
}, { immediate: true })
watch([zoneName, zoneColor, draftProperties], refreshMapData, { deep: true })

onMounted(async () => {
  let mapWasMovedByUser = false
  try {
    const [library, workerModule] = await Promise.all([
      import('maplibre-gl'),
      import('maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url'),
      import('maplibre-gl/dist/maplibre-gl.css')
    ])
    if (!mapElement.value) return
    mapLibrary = library
    library.setWorkerUrl(workerModule.default)
    const instance = new library.Map({
      container: mapElement.value,
      style: mapStyleUrl,
      center: [30.3141, 59.9386],
      zoom: 10,
      attributionControl: {}
    })
    map = instance
    instance.addControl(new library.NavigationControl({ showCompass: false }), 'top-right')
    instance.once('load', () => {
      isMapReady.value = true
      applyRussianMapLabels(instance)
      instance.addSource('delivery-zones', { type: 'geojson', data: previewCollection() as never })
      instance.addLayer({ id: 'delivery-zones-fill', type: 'fill', source: 'delivery-zones', paint: { 'fill-color': ['coalesce', ['get', 'color'], '#65a847'], 'fill-opacity': 0.3 } })
      instance.addLayer({ id: 'delivery-zones-outline', type: 'line', source: 'delivery-zones', paint: { 'line-color': ['coalesce', ['get', 'color'], '#36752d'], 'line-width': 3 } })
      instance.addSource('delivery-zone-draft-line', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } })
      instance.addLayer({ id: 'delivery-zone-draft-line', type: 'line', source: 'delivery-zone-draft-line', paint: { 'line-color': '#ed7900', 'line-width': 3, 'line-dasharray': [1.5, 1] } })
      instance.addSource('delivery-zone-draft-points', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } })
      instance.addLayer({ id: 'delivery-zone-draft-points', type: 'circle', source: 'delivery-zone-draft-points', paint: { 'circle-radius': 12, 'circle-color': '#f08300', 'circle-stroke-color': '#fff', 'circle-stroke-width': 3 } })
      instance.addLayer({ id: 'delivery-zone-draft-point-labels', type: 'symbol', source: 'delivery-zone-draft-points', layout: { 'text-field': ['get', 'number'], 'text-size': 12, 'text-font': ['Open Sans Bold', 'Arial Unicode MS Bold'] }, paint: { 'text-color': '#fff' } })
      const points = savedZones.value.features.flatMap(feature => feature.geometry.coordinates.flat(1))
      if (points.length) {
        const longitudes = points.map(point => point[0]!)
        const latitudes = points.map(point => point[1]!)
        const west = Math.min(...longitudes)
        const south = Math.min(...latitudes)
        const east = Math.max(...longitudes)
        const north = Math.max(...latitudes)
        if ([west, south, east, north].every(Number.isFinite)) instance.fitBounds([[west, south], [east, north]], { padding: 48, maxZoom: 13, duration: 0 })
      } else if (props.locationQuery?.trim()) {
        const controller = new AbortController()
        mapLocationController?.abort()
        mapLocationController = controller
        void $fetch<{ latitude: number; longitude: number }>(`${apiBase}/geocoding/search`, {
          method: 'POST',
          body: { tenant_slug: props.tenantSlug, query: props.locationQuery.trim().slice(0, 180) },
          signal: controller.signal
        }).then((location) => {
          if (controller.signal.aborted || map !== instance || mapWasMovedByUser || isDrawing.value) return
          if (!Number.isFinite(location.latitude) || !Number.isFinite(location.longitude)) return
          instance.flyTo({ center: [location.longitude, location.latitude], zoom: 13, duration: 350 })
        }).catch(() => {
          // Keep the fallback map usable if the address provider is unavailable.
        }).finally(() => {
          if (mapLocationController === controller) mapLocationController = null
        })
      }
      syncDrawingMode()
      requestAnimationFrame(() => instance.resize())
    })
    mapResizeObserver = new ResizeObserver(() => instance.resize())
    mapResizeObserver.observe(mapElement.value)
    instance.on('dragstart', () => {
      mapWasMovedByUser = true
      mapFrame.value?.classList.add('is-map-dragging')
      if (isDrawing.value) setMapCursor('grabbing')
    })
    instance.on('zoomstart', () => {
      mapWasMovedByUser = true
    })
    instance.on('wheel', () => {
      mapWasMovedByUser = true
    })
    instance.on('touchstart', () => {
      mapWasMovedByUser = true
    })
    instance.on('dragend', () => {
      mapFrame.value?.classList.remove('is-map-dragging')
      setMapCursor(isDrawing.value ? 'crosshair' : '')
    })
    instance.on('click', event => {
      mapWasMovedByUser = true
      if (!isDrawing.value) return
      if (currentPoints.value.length >= MAX_DELIVERY_ZONE_VERTICES) {
        mapError.value = `В одной зоне может быть не более ${MAX_DELIVERY_ZONE_VERTICES} точек.`
        return
      }
      currentPoints.value.push([event.lngLat.lng, event.lngLat.lat])
      refreshMapData()
      mapError.value = ''
    })
    instance.on('contextmenu', event => {
      if (!isDrawing.value) return
      event.preventDefault()
      undoPoint()
    })
  } catch {
    isMapReady.value = false
    mapError.value = 'Не удалось загрузить карту. Проверьте соединение и обновите страницу.'
  }
})

onBeforeUnmount(() => {
  mapLocationController?.abort()
  mapLocationController = null
  map?.remove()
  mapResizeObserver?.disconnect()
  mapResizeObserver = null
  map = null
  mapLibrary = null
  isMapReady.value = false
})
</script>

<template>
  <div class="delivery-zones-editor" @keydown="onEditorKeydown">
    <div class="delivery-zones-toolbar">
      <label>Название зоны<input v-model="zoneName" maxlength="80" :disabled="!isDrawing"></label>
      <label class="delivery-zone-color-field">Цвет<input v-model="zoneColor" type="color" aria-label="Цвет новой зоны" :disabled="!isDrawing"></label>
      <div class="delivery-zones-actions">
        <button v-if="!isDrawing" type="button" class="admin-secondary" :disabled="!isMapReady || Boolean(collectionError) || savedZones.features.length >= 20" @click="startDrawing">{{ savedZones.features.length >= 20 ? 'Лимит зон достигнут' : isMapReady ? 'Нарисовать зону на карте' : 'Загружаем карту…' }}</button>
        <template v-else>
          <button type="button" class="admin-secondary" :disabled="!currentPoints.length" @click="undoPoint">Отменить точку</button>
          <button type="button" class="admin-primary" :disabled="currentPoints.length < 3 || Boolean(draftMetadataError) || draftRingInvalid" @click="finishDrawing">Завершить зону</button>
          <button type="button" class="admin-link" @click="cancelDrawing">Отменить</button>
        </template>
      </div>
    </div>
    <div ref="mapFrame" class="delivery-zones-map-frame" :class="{ 'is-drawing': isDrawing }">
      <div ref="mapElement" class="delivery-zones-map" />
      <div v-if="isDrawing" class="delivery-zones-draw-banner" role="status"><span aria-hidden="true">＋</span> Рисование зоны · максимум {{ MAX_DELIVERY_ZONE_VERTICES }} точек · щёлкните по границе, тяните для перемещения</div>
      <div class="delivery-zones-legend"><i aria-hidden="true" /> Доставка</div>
    </div>
    <p class="delivery-zones-hint" aria-live="polite">{{ isDrawing ? currentPoints.length < 3 ? `Добавьте ещё ${3 - currentPoints.length} точки: щёлкните по границе зоны. Перетаскивайте карту, чтобы переместить её; колесо мыши меняет масштаб, правый клик отменяет последнюю точку.` : `Отмечено точек: ${currentPoints.length}. Перетаскивайте карту для перемещения; правый клик или Backspace отменит последнюю точку, Enter завершит зону, Esc отменит рисование.` : 'Цветные области показывают зоны доставки. За их пределами доставка недоступна.' }}</p>
    <div v-if="isDrawing" class="delivery-zone-ranges">
      <label>Доставка, ₽ от<input v-model="draftProperties.delivery_price_min" type="number" min="0" max="99999999.99" step="0.01" placeholder="Не задано"></label>
      <label>До, ₽<input v-model="draftProperties.delivery_price_max" type="number" min="0" max="99999999.99" step="0.01" placeholder="Не задано"></label>
      <label>Время, мин от<input v-model="draftProperties.delivery_time_min" type="number" min="1" max="1440" step="1" placeholder="Не задано"></label>
      <label>До, мин<input v-model="draftProperties.delivery_time_max" type="number" min="1" max="1440" step="1" placeholder="Не задано"></label>
      <small>Это примерные диапазоны для адреса в этой зоне. Они не прибавляются к сумме заказа.</small>
      <p v-if="draftMetadataError" class="delivery-zones-error" role="alert">{{ draftMetadataError }}</p>
      <p v-else-if="draftRingInvalid" class="delivery-zones-error" role="alert">Контур пересекает сам себя или не образует область. Отмените последнюю точку либо перерисуйте контур.</p>
    </div>
    <p v-if="collectionError || mapError" class="delivery-zones-error" role="alert">{{ collectionError || mapError }}</p>
    <ul v-if="savedZones.features.length" class="delivery-zones-list">
      <li v-for="(zone, index) in savedZones.features" :key="index">
        <div class="delivery-zone-row-heading">
          <label class="delivery-zone-color-field">Цвет<input type="color" :value="zone.properties?.color || defaultDeliveryZoneColor(index)" :aria-label="`Цвет зоны ${zone.properties?.name || index + 1}`" @input="updateSavedZoneField(index, 'color', $event)"></label>
          <label class="delivery-zone-name-field">Название<input :value="zone.properties?.name || ''" maxlength="80" @input="updateSavedZoneField(index, 'name', $event)"></label>
          <button type="button" class="admin-link" :aria-label="`Удалить ${zone.properties?.name || `зону ${index + 1}`}`" @click="removeZone(index)">Удалить</button>
        </div>
        <div class="delivery-zone-ranges">
          <label>Доставка, ₽ от<input type="number" min="0" max="99999999.99" step="0.01" placeholder="Не задано" :value="zone.properties?.delivery_price_min ?? ''" @input="updateSavedZoneField(index, 'delivery_price_min', $event)"></label>
          <label>До, ₽<input type="number" min="0" max="99999999.99" step="0.01" placeholder="Не задано" :value="zone.properties?.delivery_price_max ?? ''" @input="updateSavedZoneField(index, 'delivery_price_max', $event)"></label>
          <label>Время, мин от<input type="number" min="1" max="1440" step="1" placeholder="Не задано" :value="zone.properties?.delivery_time_min ?? ''" @input="updateSavedZoneField(index, 'delivery_time_min', $event)"></label>
          <label>До, мин<input type="number" min="1" max="1440" step="1" placeholder="Не задано" :value="zone.properties?.delivery_time_max ?? ''" @input="updateSavedZoneField(index, 'delivery_time_max', $event)"></label>
        </div>
        <small v-if="savedZoneError(zone)" class="delivery-zones-error" role="alert">{{ savedZoneError(zone) }}</small>
      </li>
    </ul>
    <details class="delivery-zones-advanced">
      <summary>Дополнительно: редактировать GeoJSON</summary>
      <textarea :value="modelValue" rows="6" spellcheck="false" aria-label="GeoJSON зон доставки" @input="emit('update:modelValue', ($event.target as HTMLTextAreaElement).value)" />
    </details>
  </div>
</template>

<style scoped>
.delivery-zones-editor{grid-column:1/-1;display:grid;gap:10px;min-width:0;overflow-anchor:none}
.delivery-zones-toolbar,.delivery-zone-row-heading{display:flex;align-items:end;gap:8px;flex-wrap:wrap}
.delivery-zones-actions{display:flex;align-items:center;gap:8px;min-height:38px}
.delivery-zones-toolbar label,.delivery-zone-ranges label{display:grid;gap:5px;min-width:120px;flex:1;font-size:12px;font-weight:650}
.delivery-zone-name-field{min-width:180px!important}
.delivery-zones-toolbar input,.delivery-zone-row-heading input:not([type=color]),.delivery-zone-ranges input,.delivery-zones-advanced textarea{box-sizing:border-box;width:100%;min-width:0;border:1px solid #ded8d0;border-radius:8px;padding:9px 10px;background:#fff;color:#292723;font:inherit}
.delivery-zone-color-field{flex:0 0 74px!important;min-width:74px!important}
.delivery-zone-color-field input[type=color]{box-sizing:border-box;width:100%;height:38px;padding:3px;border:1px solid #ded8d0;border-radius:8px;background:#fff;cursor:pointer}
.delivery-zone-color-field input:disabled{cursor:not-allowed}
.delivery-zone-ranges{display:grid;grid-template-columns:repeat(4,minmax(95px,1fr));gap:8px;padding:10px 12px;border:1px solid #e9e3dc;border-radius:9px;background:#fffdfa}
.delivery-zone-ranges small,.delivery-zone-ranges p{grid-column:1/-1;margin:0;color:#68645e;font-size:11px;line-height:1.45}
.delivery-zone-ranges .delivery-zones-error{color:#a13122}
.delivery-zones-hint{min-height:1.5em;margin:0;color:#68645e;font-size:12px;line-height:1.5}
.delivery-zones-map-frame{position:relative;isolation:isolate;z-index:0;width:100%;height:min(60vh,560px);min-height:340px;border:1px solid #e5ded5;border-radius:12px;overflow:hidden;background:#f3f1ec;overflow-anchor:none;overscroll-behavior:contain}
.delivery-zones-map{position:relative;width:100%;height:100%;overflow:hidden;background:#f3f1ec}
.delivery-zones-map-frame.is-drawing .maplibregl-canvas{cursor:crosshair!important}
.delivery-zones-map-frame.is-map-dragging .maplibregl-canvas{cursor:grabbing!important}
.delivery-zones-draw-banner,.delivery-zones-legend{position:absolute;z-index:3;display:flex;align-items:center;gap:8px;border:1px solid #e6dfd5;border-radius:8px;background:#fffefaed;padding:9px 12px;box-shadow:0 3px 14px #3026191c;color:#34291e;font-size:12px;font-weight:700;pointer-events:none}
.delivery-zones-draw-banner{top:12px;left:12px;color:#8d4b12}
.delivery-zones-draw-banner span{font-size:20px;line-height:12px}
.delivery-zones-legend{right:12px;bottom:12px}
.delivery-zones-legend i{width:12px;height:12px;border:1px solid #6659a6;border-radius:3px;background:linear-gradient(135deg,#f08300 0 50%,#4775c5 50%)}
.delivery-zones-error{margin:0;color:#a13122;font-size:13px}
.delivery-zones-list{list-style:none;margin:0;padding:0;display:grid;gap:8px}
.delivery-zones-list li{display:grid;gap:9px;min-width:0;border:1px solid #e9e3dc;border-radius:9px;padding:10px 12px;background:#fff}
.delivery-zone-row-heading{align-items:end}
.delivery-zone-row-heading .admin-link{margin-left:auto}
.delivery-zones-advanced{font-size:12px}
.delivery-zones-advanced summary{display:inline-block;border:0;background:none;color:#8d4b12;font:inherit;font-size:12px;cursor:pointer}
.delivery-zones-advanced textarea{margin-top:8px;font:12px/1.5 ui-monospace,monospace}
@media(max-width:600px){.delivery-zones-map-frame{height:55vh;min-height:280px}.delivery-zones-toolbar>*{flex:1 1 100%}.delivery-zones-actions{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,110px),1fr));width:100%}.delivery-zones-actions>*{min-width:0}.delivery-zones-actions button{min-height:40px;padding:6px 4px;font-size:11px;line-height:1.2;white-space:normal;overflow-wrap:anywhere}.delivery-zone-ranges{grid-template-columns:repeat(2,minmax(0,1fr))}.delivery-zone-row-heading{align-items:end}.delivery-zone-name-field{flex:1 1 calc(100% - 100px)!important}.delivery-zone-row-heading .admin-link{margin-left:0}}
</style>
