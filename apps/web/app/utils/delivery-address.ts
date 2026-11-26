const deliveryDetailsSeparator = /,\s*(?:корп(?:ус)?\.?|под(?:ъезд)?\.?|домофон|домоф\.?|этаж|эт\.?|квартира|кв\.?|частный\s+дом|примечание:)/iu
const houseNumberAtEnd = /(?:^|\s)(?:д(?:ом)?\.?\s*)?\d+[а-яёa-z]?(?:[-/]\d+[а-яёa-z]?)?(?:\s+(?:к|корп(?:ус)?\.?|стр(?:оение)?\.?|с|лит(?:ера)?\.?)\s*\d+[а-яёa-z]?)?(?:\s+(?:лит(?:ера)?\.?)\s*[а-яё])?$/iu

export function hasDeliveryHouseNumber(address: string): boolean {
  const deliveryAddressLine = address.trim().split(deliveryDetailsSeparator, 1)[0]?.trim() || ''

  return houseNumberAtEnd.test(deliveryAddressLine)
}
