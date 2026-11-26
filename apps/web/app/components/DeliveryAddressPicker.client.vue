<script setup lang="ts">
import type { GeoJSONSource, Map as MapLibreMap, Marker as MapLibreMarker } from 'maplibre-gl'
import type { DeliveryZoneCollection, DeliveryZoneEstimate } from '../types/delivery-zone'
import { hasDeliveryHouseNumber } from '../utils/delivery-address'
import { defaultDeliveryZoneColor, findDeliveryZone, validDeliveryZoneRings, zoneEstimate } from '../utils/delivery-zones'

type FulfillmentType = 'delivery' | 'pickup'
type DeliveryCoordinates = { latitude: number; longitude: number }
type BranchOption = { id: number; name: string; address?: string | null }
type DeliveryAddressDraft = {
  streetAndHouse: string
  coordinates: DeliveryCoordinates | null
  corpus: string
  entrance: string
  intercom: string
  floor: string
  apartment: string
  privateHouse: boolean
  note: string
}
type ReverseGeocodeResponse = { streetAndHouse?: string; message?: string }
type ForwardGeocodeResponse = { latitude?: number; longitude?: number }
const props = defineProps<{
  modelValue: string
  coordinates: DeliveryCoordinates | null
  detailsStorageKey: string
  fulfillmentType: FulfillmentType
  fulfillmentTypes: FulfillmentType[]
  branches: BranchOption[]
  tenantSlug: string
  locationQuery?: string | null
  deliveryZones?: DeliveryZoneCollection | null
  zoneEstimate: DeliveryZoneEstimate
  selectedBranchId: number | null
  openRequest: number
  disabled?: boolean
}>()
const config = useRuntimeConfig()
const apiBase = String(config.public.apiBase || '/api/v1').replace(/\/$/, '')
const mapStyleUrl = String(config.public.mapStyleUrl || 'https://tiles.openfreemap.org/styles/bright')

const emit = defineEmits<{
  'update:modelValue': [value: string]
  'update:coordinates': [value: DeliveryCoordinates | null]
  'update:zoneEstimate': [value: DeliveryZoneEstimate]
  'update:fulfillmentType': [value: FulfillmentType]
  'update:selectedBranchId': [value: number | null]
  'delivery-error': [message: string]
}>()

const emptyDraft = (): DeliveryAddressDraft => ({
  streetAndHouse: '',
  coordinates: null,
  corpus: '',
  entrance: '',
  intercom: '',
  floor: '',
  apartment: '',
  privateHouse: false,
  note: ''
})
const outsideDeliveryZoneMessage = 'По этому адресу доставки нет. Выберите точку внутри отмеченной зоны.'
const unconfiguredDeliveryZonesMessage = 'Кафе пока не настроило зоны доставки. Укажите адрес вручную — кафе проверит возможность доставки.'

const hasUsableDeliveryZones = computed(() =>
  (props.deliveryZones?.features ?? []).some(feature => validDeliveryZoneRings(feature?.geometry?.coordinates) !== null)
)

function deliveryMapSelectionMessage(): string {
  return hasUsableDeliveryZones.value ? outsideDeliveryZoneMessage : unconfiguredDeliveryZonesMessage
}

const draft = reactive<DeliveryAddressDraft>(emptyDraft())
const addressPickerOpen = ref(false)
const addressError = ref('')
const addressDialog = ref<HTMLElement | null>(null)
const addressInput = ref<HTMLInputElement | null>(null)
const addressNoteInput = ref<HTMLTextAreaElement | null>(null)
const mapContainer = ref<HTMLElement | null>(null)
const mapLoading = ref(false)
const mapSetupLoading = ref(false)
const addressLookupPending = ref(false)
const mapError = ref('')
const draftReady = ref(false)
let map: MapLibreMap | null = null
let marker: MapLibreMarker | null = null
let mapLibre: typeof import('maplibre-gl') | null = null
let mapRequestId = 0
let mapLifecycleId = 0
let mapRequestController: AbortController | null = null
let mapLocationController: AbortController | null = null
let mapWasMovedByUser = false
let mapLookupFailed = false
let mapSetupTimeout: number | undefined
let addressPickerOpener: HTMLElement | null = null

const formattedAddress = computed(() => {
  const parts = [draft.streetAndHouse.trim()]
  if (draft.corpus.trim()) parts.push('корпус ' + draft.corpus.trim())
  if (draft.entrance.trim()) parts.push('подъезд ' + draft.entrance.trim())
  if (draft.intercom.trim()) parts.push('домофон ' + draft.intercom.trim())
  if (draft.floor.trim()) parts.push('этаж ' + draft.floor.trim())
  if (draft.apartment.trim()) parts.push('квартира ' + draft.apartment.trim())
  if (draft.privateHouse) parts.push('частный дом')
  if (draft.note.trim()) parts.push('примечание: ' + draft.note.trim())
  return parts.filter(Boolean).join(', ')
})

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function errorDescription(error: unknown): string {
  if (typeof error === 'string' && error.trim()) return error.trim()
  if (isRecord(error) && typeof error.message === 'string' && error.message.trim()) return error.message.trim()
  return ''
}

function selectFulfillmentType(type: FulfillmentType) {
  if (props.disabled || !props.fulfillmentTypes.includes(type)) return
  emit('update:fulfillmentType', type)
}

function confirmAddress() {
  if (props.disabled) return

  if (props.fulfillmentType === 'delivery') {
    if (!draft.streetAndHouse.trim()) {
      addressError.value = 'Укажите улицу и номер дома.'
      addressInput.value?.focus()
      return
    }
    if (!hasDeliveryHouseNumber(draft.streetAndHouse)) {
      addressError.value = 'Добавьте номер дома к адресу. Если карта его не распознала, укажите вручную.'
      addressInput.value?.focus()
      return
    }
    if (formattedAddress.value.length > 500) {
      addressError.value = 'Адрес слишком длинный для заказа. Сократите примечание к адресу.'
      addressNoteInput.value?.focus()
      return
    }
    const hasDeliveryZones = hasUsableDeliveryZones.value
    const selectedPoint: [number, number] | null = draft.coordinates
      ? [draft.coordinates.longitude, draft.coordinates.latitude]
      : null
    if (hasDeliveryZones && (!selectedPoint || !pointIsDeliverable(selectedPoint))) {
      addressError.value = 'Выберите точку внутри зоны доставки на карте.'
      emit('delivery-error', outsideDeliveryZoneMessage)
      return
    }
    addressError.value = ''
    emit('update:modelValue', formattedAddress.value)
    emit('update:coordinates', draft.coordinates)
  }

  mapLookupFailed = false
  closeAddressPicker()
}

function openAddressPicker(event?: MouseEvent) {
  const target = event?.currentTarget
  addressPickerOpener = target instanceof HTMLElement
    ? target
    : document.activeElement instanceof HTMLElement ? document.activeElement : null
  addressPickerOpen.value = true
}

function closeAddressPicker() {
  if (mapRequestController) mapLookupFailed = true
  mapRequestId += 1
  mapRequestController?.abort()
  mapRequestController = null
  mapLoading.value = false
  addressLookupPending.value = false
  addressPickerOpen.value = false
  void nextTick(() => {
    if (addressPickerOpener?.isConnected) addressPickerOpener.focus()
    addressPickerOpener = null
  })
}

function destroyMap() {
  mapLifecycleId += 1
  mapRequestId += 1
  if (mapSetupTimeout !== undefined) {
    window.clearTimeout(mapSetupTimeout)
    mapSetupTimeout = undefined
  }
  mapRequestController?.abort()
  mapRequestController = null
  mapLocationController?.abort()
  mapLocationController = null
  mapWasMovedByUser = false
  mapLoading.value = false
  mapSetupLoading.value = false
  addressLookupPending.value = false
  try { map?.remove() } catch { /* Releasing the map is best effort during dialog teardown. */ } finally {
    map = null
    marker = null
  }
}

function keepFocusInAddressDialog(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.stopPropagation()
    closeAddressPicker()
    return
  }
  if (event.key !== 'Tab' || !addressDialog.value) return

  const focusable = Array.from(addressDialog.value.querySelectorAll<HTMLElement>(
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
  )).filter(element => element.getAttribute('aria-hidden') !== 'true')
  const first = focusable[0]
  const last = focusable.at(-1)
  if (!first || !last) {
    event.preventDefault()
    addressDialog.value.focus()
    return
  }

  if (event.shiftKey && (document.activeElement === first || !addressDialog.value.contains(document.activeElement))) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && (document.activeElement === last || !addressDialog.value.contains(document.activeElement))) {
    event.preventDefault()
    first.focus()
  }
}

function onStreetAddressInput() {
  if (mapRequestController) mapLookupFailed = true
  mapRequestId += 1
  mapRequestController?.abort()
  mapRequestController = null
  mapLoading.value = false
  addressLookupPending.value = false
  mapError.value = ''
  addressError.value = ''
  // Editing an address returned by reverse geocoding invalidates the old pin.
  // If lookup failed or was cancelled, keep the user's in-zone point so they
  // can type the street and house manually without losing delivery coverage.
  if (!mapLookupFailed) {
    draft.coordinates = null
    marker?.remove()
    marker = null
  }
}

const activeZone = computed(() => {
  if (props.fulfillmentType !== 'delivery' || !draft.coordinates) return null
  const point: [number, number] = [draft.coordinates.longitude, draft.coordinates.latitude]
  const feature = findDeliveryZone(point, props.deliveryZones?.features)
  if (!feature) return null
  return zoneEstimate(feature, props.deliveryZones?.features.indexOf(feature) ?? 0)
})

function estimateRange(minimum: number | null, maximum: number | null, suffix: string): string | null {
  if (minimum === null || maximum === null) return null
  const format = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: suffix === '₽' ? 2 : 0 })
  return `${format.format(minimum)}–${format.format(maximum)} ${suffix}`
}

const activeZoneEstimateLabel = computed(() => {
  const estimate = activeZone.value
  if (!estimate) return ''
  const details = [
    estimateRange(estimate.deliveryPriceMin, estimate.deliveryPriceMax, '₽'),
    estimateRange(estimate.deliveryTimeMin, estimate.deliveryTimeMax, 'минут')
  ].filter(Boolean)
  const priceNote = estimate.deliveryPriceMin !== null && estimate.deliveryPriceMax !== null
    ? 'Ориентировочная стоимость доставки не включена в сумму заказа.'
    : ''
  return details.length
    ? `${estimate.name}: примерно ${details.join(' · ')}${priceNote ? `. ${priceNote}` : ''}`
    : `${estimate.name}: примерные стоимость и время уточнит кафе.`
})

watch(activeZone, estimate => emit('update:zoneEstimate', estimate), { immediate: true })

function placeMarker(coords: [number, number]) {
  if (!map || !mapLibre) return
  if (!marker) {
    // Address selection happens through a map click, which validates the
    // coverage polygon before changing the address or moving this marker.
    // A draggable marker can briefly leave coverage while pointer events are
    // being processed, making an invalid delivery point appear selectable.
    marker = new mapLibre.Marker({ color: '#f27b00', draggable: false, scale: 1.1 })
      .setLngLat(coords)
      .addTo(map)
  } else {
    marker.setLngLat(coords)
  }
}

const mapNameProperties = new Set(['name', 'name:latin', 'name:nonlatin', 'name:en', 'name_en'])

function hasMapNameExpression(value: unknown): boolean {
  if (!Array.isArray(value)) return false
  if (value[0] === 'get' && typeof value[1] === 'string' && mapNameProperties.has(value[1])) return true
  return value.some(hasMapNameExpression)
}

function applyRussianMapLabels(mapInstance: MapLibreMap) {
  for (const layer of mapInstance.getStyle().layers) {
    if (layer.type !== 'symbol') continue
    const textField = layer.layout?.['text-field']
    const hasName = typeof textField === 'string'
      ? mapNameProperties.has(textField)
      : hasMapNameExpression(textField)
    if (hasName) {
      // OpenFreeMap's default expression joins Latin and non-Latin names.
      // Replace the whole expression, rather than rewriting each nested get,
      // so cities and roads appear once in Russian instead of bilingually.
      mapInstance.setLayoutProperty(layer.id, 'text-field', ['coalesce', ['get', 'name:ru'], ['get', 'name:nonlatin']])
    }
  }
}

async function applyMapCoordinates(coords: [number, number]) {
  mapWasMovedByUser = true
  if (!pointIsDeliverable(coords)) {
    const previousCoordinates = draft.coordinates
    if (previousCoordinates && pointIsDeliverable([previousCoordinates.longitude, previousCoordinates.latitude])) {
      placeMarker([previousCoordinates.longitude, previousCoordinates.latitude])
    } else {
      if (previousCoordinates) discardCoordinatesOutsideDeliveryZones(false)
      else {
        marker?.remove()
        marker = null
      }
    }
    emit('delivery-error', deliveryMapSelectionMessage())
    return
  }
  mapLocationController?.abort()
  mapLocationController = null
  mapRequestController?.abort()
  mapRequestController = null
  const requestId = ++mapRequestId
  const controller = new AbortController()
  mapRequestController = controller
  mapLookupFailed = false
  let requestTimedOut = false
  let timeoutId: number | undefined
  let rejectTimeout: (reason: Error) => void = () => {}
  const timeoutPromise = new Promise<never>((_resolve, reject) => { rejectTimeout = reject })
  draft.streetAndHouse = ''
  draft.coordinates = { latitude: coords[1], longitude: coords[0] }
  mapLoading.value = true
  addressLookupPending.value = true
  mapError.value = ''
  try {
    timeoutId = window.setTimeout(() => {
      requestTimedOut = true
      controller.abort()
      if (requestId === mapRequestId) {
        // Clear the visible loading state independently of fetch cancellation.
        // Some embedded browsers can leave a request pending after abort().
        mapLoading.value = false
        addressLookupPending.value = false
        mapError.value = 'Сервис адресов не ответил за 15 секунд. Точка на карте сохранена. Введите улицу и дом вручную.'
      }
      rejectTimeout(new Error('Reverse geocoding timed out'))
    }, 15_000)
    placeMarker(coords)
    const lookupPromise = (async () => {
      const response = await fetch(`${apiBase}/geocoding/reverse`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ lat: coords[1], lon: coords[0] }),
        signal: controller.signal
      })
      const result = await response.json() as ReverseGeocodeResponse
      return { response, result }
    })()
    const { response, result } = await Promise.race([lookupPromise, timeoutPromise])
    if (requestId !== mapRequestId || requestTimedOut) return
    // Delivery zones may change while reverse geocoding is in flight. Never
    // accept a stale response that would restore a point no longer covered.
    if (!pointIsDeliverable(coords)) {
      discardCoordinatesOutsideDeliveryZones(false)
      emit('delivery-error', deliveryMapSelectionMessage())
      return
    }
    if (!response.ok) throw new Error(result.message || 'Не удалось определить адрес этой точки.')
    const streetAndHouse = result.streetAndHouse
    if (!streetAndHouse) {
      mapLookupFailed = true
      if (draft.coordinates) placeMarker([draft.coordinates.longitude, draft.coordinates.latitude])
      else {
        marker?.remove()
        marker = null
      }
      mapError.value = 'Не удалось определить адрес этой точки. Точка на карте сохранена. Введите улицу и дом вручную.'
      return
    }
    draft.streetAndHouse = streetAndHouse.slice(0, 180)
    draft.coordinates = { latitude: coords[1], longitude: coords[0] }
    mapLookupFailed = false
    addressError.value = ''
    placeMarker(coords)
  } catch (error: unknown) {
    if (requestId === mapRequestId) {
      mapLookupFailed = true
      if (draft.coordinates) placeMarker([draft.coordinates.longitude, draft.coordinates.latitude])
      else {
        marker?.remove()
        marker = null
      }
      const detail = errorDescription(error)
      const serviceMessage = /[А-Яа-яЁё]/.test(detail) ? detail : ''
      const baseMessage = requestTimedOut || controller.signal.aborted
        ? 'Сервис адресов не ответил за 15 секунд.'
        : serviceMessage || 'Не удалось определить адрес.'
      mapError.value = `${baseMessage} Точка на карте сохранена. Введите улицу и дом вручную.`
    }
  } finally {
    if (timeoutId !== undefined) window.clearTimeout(timeoutId)
    if (requestId === mapRequestId) {
      mapLoading.value = false
      addressLookupPending.value = false
      mapRequestController = null
    }
  }
}

function pointIsDeliverable(point: [number, number]): boolean {
  const zones = props.deliveryZones?.features || []
  if (!zones.length) return false
  return Boolean(findDeliveryZone(point, zones))
}

function discardCoordinatesOutsideDeliveryZones(notify = true) {
  if (props.fulfillmentType !== 'delivery' || !draft.coordinates) return false
  if (pointIsDeliverable([draft.coordinates.longitude, draft.coordinates.latitude])) return false

  // Invalidate any reverse-geocoding response for the now-disallowed point.
  // Aborting alone is insufficient because a response may already be queued.
  mapRequestId += 1
  mapRequestController?.abort()
  mapRequestController = null
  mapLoading.value = false
  addressLookupPending.value = false
  draft.coordinates = null
  emit('update:coordinates', null)
  marker?.remove()
  marker = null
  if (notify) emit('delivery-error', deliveryMapSelectionMessage())
  return true
}

function renderDeliveryZones(mapInstance: MapLibreMap) {
  const zones = props.deliveryZones
  const validFeatures = (Array.isArray(zones?.features) ? zones.features : []).flatMap((feature, index) => {
    const rings = validDeliveryZoneRings(feature?.geometry?.coordinates)
    if (!rings) return []
    const color = feature.properties?.color && /^#[\da-f]{6}$/i.test(feature.properties.color) ? feature.properties.color : defaultDeliveryZoneColor(index)
    return [{ ...feature, properties: { ...feature.properties, color }, geometry: { type: 'Polygon' as const, coordinates: rings } }]
  })
  const sourceId = 'delivery-zones'
  const fillLayerId = `${sourceId}-fill`
  const outlineLayerId = `${sourceId}-outline`
  const source = mapInstance.getSource(sourceId) as GeoJSONSource | undefined
  if (validFeatures.length === 0) {
    if (mapInstance.getLayer(fillLayerId)) mapInstance.removeLayer(fillLayerId)
    if (mapInstance.getLayer(outlineLayerId)) mapInstance.removeLayer(outlineLayerId)
    if (source) mapInstance.removeSource(sourceId)
    return
  }

  const validZones = { type: 'FeatureCollection' as const, features: validFeatures }
  if (source) source.setData(validZones as never)
  else mapInstance.addSource(sourceId, { type: 'geojson', data: validZones as never })
  if (!mapInstance.getLayer(fillLayerId)) {
    mapInstance.addLayer({ id: fillLayerId, type: 'fill', source: sourceId, paint: { 'fill-color': ['coalesce', ['get', 'color'], '#7bbf55'], 'fill-opacity': 0.25 } })
  }
  if (!mapInstance.getLayer(outlineLayerId)) {
    mapInstance.addLayer({ id: outlineLayerId, type: 'line', source: sourceId, paint: { 'line-color': ['coalesce', ['get', 'color'], '#427d2b'], 'line-width': 2.5 } })
  }
  const points = validFeatures.flatMap(feature => feature.geometry.coordinates.flat(1))
  if (points.length) {
    const longitudes = points.map(point => point[0])
    const latitudes = points.map(point => point[1])
    mapInstance.fitBounds([[Math.min(...longitudes), Math.min(...latitudes)], [Math.max(...longitudes), Math.max(...latitudes)]], { padding: 48, maxZoom: 13, duration: 0 })
  }
}

async function initializeMap() {
  if (!mapContainer.value || map) return
  const lifecycleId = ++mapLifecycleId
  mapWasMovedByUser = false
  mapError.value = ''
  mapSetupLoading.value = true
  mapSetupTimeout = window.setTimeout(() => {
    if (lifecycleId !== mapLifecycleId) return
    mapSetupTimeout = undefined
    mapSetupLoading.value = false
    mapError.value = 'Карта загружается слишком долго. Проверьте соединение; адрес можно указать вручную.'
  }, 15_000)
  try {
    const [mapLibrary, workerModule] = await Promise.all([
      import('maplibre-gl'),
      import('maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url'),
      import('maplibre-gl/dist/maplibre-gl.css')
    ])
    if (lifecycleId !== mapLifecycleId || !mapContainer.value || !addressPickerOpen.value) return
    mapLibre = mapLibrary
    mapLibrary.setWorkerUrl(workerModule.default)
    discardCoordinatesOutsideDeliveryZones()
    const currentMap = new mapLibrary.Map({
      container: mapContainer.value,
      style: mapStyleUrl,
      center: draft.coordinates
        ? [draft.coordinates.longitude, draft.coordinates.latitude]
        : [30.3141, 59.9386],
      zoom: draft.coordinates ? 15 : 10,
      attributionControl: {}
    })
    map = currentMap
    currentMap.addControl(new mapLibrary.NavigationControl({ showCompass: false }), 'top-right')
    currentMap.once('load', () => {
      if (lifecycleId !== mapLifecycleId || map !== currentMap) return
      if (mapSetupTimeout !== undefined) {
        window.clearTimeout(mapSetupTimeout)
        mapSetupTimeout = undefined
      }
      mapSetupLoading.value = false
      mapError.value = ''
      applyRussianMapLabels(currentMap)
      renderDeliveryZones(currentMap)
      if (draft.coordinates) placeMarker([draft.coordinates.longitude, draft.coordinates.latitude])
      const hasDeliveryZones = hasUsableDeliveryZones.value
      // Center only from the cafe's public address. Do not send a customer's typed address to the geocoder just to open the map.
      const initialLocationQuery = props.locationQuery?.trim() || ''
      if (props.fulfillmentType === 'delivery' && props.tenantSlug && !draft.coordinates && !hasDeliveryZones && initialLocationQuery) {
        const controller = new AbortController()
        mapLocationController?.abort()
        mapLocationController = controller
        void $fetch<ForwardGeocodeResponse>(`${apiBase}/geocoding/search`, {
          method: 'POST',
          body: { tenant_slug: props.tenantSlug, query: initialLocationQuery.slice(0, 180) },
          signal: controller.signal
        }).then((location) => {
          if (controller.signal.aborted || map !== currentMap || lifecycleId !== mapLifecycleId || mapWasMovedByUser || props.fulfillmentType !== 'delivery') return
          if (!Number.isFinite(location.latitude) || !Number.isFinite(location.longitude)) return
          currentMap.flyTo({ center: [location.longitude!, location.latitude!], zoom: 14, duration: 350 })
        }).catch(() => {
          // The manual map remains usable at its fallback center if address search is unavailable.
        }).finally(() => {
          if (mapLocationController === controller) mapLocationController = null
        })
      }
    })
    currentMap.on('click', event => {
      if (props.fulfillmentType !== 'delivery') return
      mapWasMovedByUser = true
      mapLocationController?.abort()
      mapLocationController = null
      const coords: [number, number] = [event.lngLat.lng, event.lngLat.lat]
      // Keep the current pin and address untouched when this point is outside
      // configured coverage (including when no delivery zones exist).
      if (!pointIsDeliverable(coords)) {
        emit('delivery-error', deliveryMapSelectionMessage())
        return
      }
      void applyMapCoordinates(coords)
    })
    currentMap.on('dragstart', () => {
      mapWasMovedByUser = true
      mapLocationController?.abort()
      mapLocationController = null
    })
    currentMap.on('zoomstart', () => {
      mapWasMovedByUser = true
      mapLocationController?.abort()
      mapLocationController = null
    })
    currentMap.on('wheel', () => {
      mapWasMovedByUser = true
      mapLocationController?.abort()
      mapLocationController = null
    })
    currentMap.on('touchstart', () => {
      mapWasMovedByUser = true
      mapLocationController?.abort()
      mapLocationController = null
    })
    if (lifecycleId !== mapLifecycleId || map !== currentMap) return
    await nextTick()
    if (lifecycleId === mapLifecycleId && addressPickerOpen.value) currentMap.resize()
  } catch {
    if (lifecycleId === mapLifecycleId) {
      if (mapSetupTimeout !== undefined) {
        window.clearTimeout(mapSetupTimeout)
        mapSetupTimeout = undefined
      }
      mapSetupLoading.value = false
      mapError.value = 'Не удалось загрузить интерактивную карту. Адрес можно указать вручную.'
    }
  }
}

onMounted(() => {
  try {
    const savedDraft = window.localStorage.getItem(props.detailsStorageKey)
    const parsedDraft: unknown = savedDraft ? JSON.parse(savedDraft) : null
    if (isRecord(parsedDraft)) {
      for (const key of ['streetAndHouse', 'corpus', 'entrance', 'intercom', 'floor', 'apartment', 'note'] as const) {
        if (typeof parsedDraft[key] === 'string') draft[key] = parsedDraft[key]
      }
      if (typeof parsedDraft.privateHouse === 'boolean') draft.privateHouse = parsedDraft.privateHouse
      if (isRecord(parsedDraft.coordinates)) {
        const latitude = parsedDraft.coordinates.latitude
        const longitude = parsedDraft.coordinates.longitude
        if (typeof latitude === 'number' && Number.isFinite(latitude) && Math.abs(latitude) <= 90 && typeof longitude === 'number' && Number.isFinite(longitude) && Math.abs(longitude) <= 180) {
          draft.coordinates = { latitude, longitude }
        }
      }
    }
    if (!draft.streetAndHouse && props.modelValue) draft.streetAndHouse = props.modelValue

  } catch { /* Address entry remains usable if local storage contains invalid data or is unavailable. */ }

  // Keep the locally saved pin until the parent finishes restoring its address.
  // Child mounted hooks run before the parent's hook, so props.modelValue may
  // still be empty at this point even when a committed address exists in storage.
  if (!draft.coordinates) draft.coordinates = props.coordinates
  if (draft.coordinates && props.modelValue.trim() && formattedAddress.value === props.modelValue) {
    emit('update:coordinates', draft.coordinates)
  }
  draftReady.value = true
})

watch(() => props.modelValue, modelValue => {
  if (!draftReady.value || !modelValue.trim() || !draft.coordinates) return
  // Reconcile after the storefront restores its saved address. A different
  // draft remains local until the customer explicitly confirms it.
  if (formattedAddress.value === modelValue) emit('update:coordinates', draft.coordinates)
})

watch(draft, value => {
  if (!draftReady.value) return
  try { window.localStorage.setItem(props.detailsStorageKey, JSON.stringify(value)) } catch { /* The current address remains available in memory. */ }
}, { deep: true, flush: 'sync' })

watch([() => props.fulfillmentType, () => props.deliveryZones?.features], () => {
  discardCoordinatesOutsideDeliveryZones()
  if (map?.isStyleLoaded()) renderDeliveryZones(map)
}, { deep: true })

watch(addressPickerOpen, async open => {
  if (!import.meta.client) return
  if (!open) {
    destroyMap()
    return
  }
  await nextTick()
  if (props.fulfillmentType === 'delivery') addressInput.value?.focus()
  else addressDialog.value?.querySelector<HTMLElement>('button:not([disabled]), select:not([disabled])')?.focus()
  await initializeMap()
})

onBeforeUnmount(destroyMap)

watch(() => props.openRequest, (request, previousRequest) => {
  if (request === previousRequest) return
  openAddressPicker()
  addressError.value = 'Укажите улицу и номер дома.'
  void nextTick(() => addressInput.value?.focus())
})
</script>

<template>
  <section class="delivery-address-picker">
    <div class="delivery-address-summary">
      <div>
        <small>{{ fulfillmentType === 'delivery' ? 'Адрес доставки' : 'Способ получения' }}</small>
        <strong v-if="fulfillmentType === 'delivery'">{{ modelValue || 'Адрес ещё не указан' }}</strong>
        <strong v-else>{{ branches.find(branch => branch.id === selectedBranchId)?.name || 'Самовывоз' }}</strong>
      </div>
      <button type="button" :disabled="disabled" @click="openAddressPicker">
        {{ fulfillmentType === 'delivery' ? (modelValue ? 'Изменить адрес' : 'Указать адрес') : 'Изменить' }}
      </button>
    </div>

    <div v-if="addressPickerOpen" ref="addressDialog" class="delivery-address-overlay" role="dialog" aria-modal="true" aria-label="Адрес доставки и способ получения" tabindex="-1" @keydown="keepFocusInAddressDialog">
      <section class="delivery-address-form-panel">
        <header class="delivery-address-header">
          <span>{{ fulfillmentType === 'delivery' ? 'Куда доставить заказ' : 'Получение заказа' }}</span>
          <button type="button" aria-label="Закрыть выбор адреса" @click="closeAddressPicker">×</button>
        </header>

        <div v-if="fulfillmentTypes.length > 1" class="delivery-address-fulfillment" role="group" aria-label="Способ получения заказа">
          <button
            v-for="method in fulfillmentTypes"
            :key="method"
            type="button"
            :class="{ 'is-selected': fulfillmentType === method }"
            :aria-pressed="fulfillmentType === method"
            :disabled="disabled"
            @click="selectFulfillmentType(method)"
          >{{ method === 'delivery' ? 'Доставка' : 'Самовывоз' }}</button>
        </div>

        <div class="delivery-address-fields">
          <template v-if="fulfillmentType === 'delivery'">
            <label class="delivery-address-street-field">
              <span>Адрес доставки</span>
              <span class="delivery-address-street-control">
                <input
                  ref="addressInput"
                  v-model="draft.streetAndHouse"
                  required
                  maxlength="180"
                  autocomplete="street-address"
                  placeholder="Улица и номер дома"
                  :disabled="disabled"
                  aria-describedby="delivery-address-help"
                  @input="onStreetAddressInput"
                >
              </span>
            </label>

            <div class="delivery-address-fields-grid">
              <label><span>Корпус</span><input v-model="draft.corpus" maxlength="24" autocomplete="address-line2" placeholder="Корпус" :disabled="disabled"></label>
              <label><span>Подъезд</span><input v-model="draft.entrance" maxlength="16" inputmode="numeric" placeholder="Подъезд" :disabled="disabled"></label>
              <label><span>Домофон</span><input v-model="draft.intercom" maxlength="32" placeholder="Домофон" :disabled="disabled"></label>
              <label><span>Этаж</span><input v-model="draft.floor" maxlength="16" inputmode="numeric" placeholder="Этаж" :disabled="disabled"></label>
              <label><span>Квартира</span><input v-model="draft.apartment" maxlength="16" inputmode="numeric" placeholder="Квартира" :disabled="disabled"></label>
            </div>

            <label class="delivery-address-private-house"><input v-model="draft.privateHouse" type="checkbox" :disabled="disabled"><span>Частный дом</span></label>
            <label class="delivery-address-note"><span>Примечание к адресу</span><textarea ref="addressNoteInput" v-model="draft.note" maxlength="160" placeholder="Например, вход со двора" :disabled="disabled"></textarea></label>
            <p id="delivery-address-help" class="delivery-address-help">Адрес и детали подъезда попадут в заказ. Если адрес не определился автоматически, точка на карте сохранена — укажите улицу и дом вручную.</p>
            <p v-if="activeZoneEstimateLabel" class="delivery-address-zone-estimate" role="status">{{ activeZoneEstimateLabel }}</p>
            <p v-if="addressError" class="delivery-address-error" role="alert">{{ addressError }}</p>
          </template>

          <template v-else>
            <label class="delivery-address-street-field">
              <span>Пункт самовывоза</span>
              <select
                :value="selectedBranchId"
                required
                :disabled="disabled || branches.length < 2"
                @change="emit('update:selectedBranchId', Number(($event.target as HTMLSelectElement).value) || null)"
              >
                <option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}{{ branch.address ? ' — ' + branch.address : '' }}</option>
              </select>
            </label>
            <p class="delivery-address-help">Выберите кафе, в котором заберёте заказ.</p>
          </template>
        </div>

        <button class="delivery-address-confirm" type="button" :disabled="disabled || addressLookupPending || (fulfillmentType === 'delivery' && !draft.streetAndHouse.trim()) || (fulfillmentType === 'pickup' && branches.length > 1 && selectedBranchId === null)" @click="confirmAddress">
          {{ fulfillmentType === 'delivery' ? 'Подтвердить адрес' : 'Подтвердить самовывоз' }}
        </button>
      </section>

      <section class="delivery-address-map-panel" aria-label="Карта зоны доставки">
        <div ref="mapContainer" class="delivery-address-map delivery-address-map-canvas">
          <div v-if="mapSetupLoading" class="delivery-address-map-loading" role="status"><span class="delivery-address-map-spinner" aria-hidden="true" />Загружаем карту…</div>
        </div>
        <p v-if="fulfillmentType === 'delivery'" class="delivery-address-map-note">{{ hasUsableDeliveryZones ? 'Выберите точку в цветной зоне доставки. За её пределами доставка недоступна.' : 'Зоны доставки пока не настроены. Введите адрес вручную — кафе проверит возможность доставки.' }}</p>
        <p v-if="mapLoading" class="delivery-address-map-status" role="status">Определяем адрес…</p>
        <p v-if="mapError" class="delivery-address-map-status is-error" role="alert">{{ mapError }}</p>
      </section>
    </div>
  </section>
</template>
