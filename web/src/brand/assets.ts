import { PUBLIC_BASE } from '../config/paths'

/** Brand palette from lynx-brand-colors + refs-v2 DNA (dark grey x). */
export const BRAND_COLORS = {
  red: '#E81820',
  xGrey: '#3A3A3C',
  subtitle: '#C0C0C0',
  black: '#000000',
  elevated: '#111111',
  white: '#FFFFFF',
} as const

const root = `${PUBLIC_BASE}/branding`

export const BRAND_ASSETS = {
  logoDevices: `${root}/lockups/lynx-devices.png`,
  logoControl: `${root}/lockups/lynx-control.png`,
  logoAutomation: `${root}/lockups/lynx-automation.png`,
  logoLedDriver: `${root}/lockups/lynx-led-driver.png`,
  tileLed: `${root}/tiles/tile-led.png`,
  tilePool: `${root}/tiles/tile-pool.png`,
  tileGarden: `${root}/tiles/tile-garden.png`,
  tileLedIllustrated: `${root}/tiles/tile-led-illustrated.png`,
  tilePoolIllustrated: `${root}/tiles/tile-pool-illustrated.png`,
  tileGardenIllustrated: `${root}/tiles/tile-garden-illustrated.png`,
  sceneLed: `${root}/scenes/led.png`,
  scenePool: `${root}/scenes/pool.png`,
  sceneGarden: `${root}/scenes/garden.png`,
  supportSoftAp: `${root}/support/softap.png`,
  supportEmpty: `${root}/support/empty-home.png`,
  atmosphereSplash: `${root}/atmosphere/splash.png`,
} as const

export type DeviceFamilyKey = 'devices' | 'led' | 'poolman' | 'green_thumb'

export type DeviceFamilyVisual = {
  key: DeviceFamilyKey
  /** Short product name shown in admin UI (PoolMan, Green Thumb, …). */
  productName: string
  /** Family lockup subtitle / mark name (Control, Automation, …). */
  familyMark: string
  lockup: string
  tile: string
  tileIllustrated: string
  scene: string
}

/**
 * Product families surfaced in the admin portal.
 * No dedicated PoolMan / Green Thumb lockups in refs-v2 — use Control / Automation.
 */
export const PRODUCT_FAMILIES: DeviceFamilyVisual[] = [
  {
    key: 'led',
    productName: 'Lynx LED DRIVER',
    familyMark: 'LED DRIVER',
    lockup: BRAND_ASSETS.logoLedDriver,
    tile: BRAND_ASSETS.tileLed,
    tileIllustrated: BRAND_ASSETS.tileLedIllustrated,
    scene: BRAND_ASSETS.sceneLed,
  },
  {
    key: 'poolman',
    productName: 'Lynx PoolMan',
    familyMark: 'Control',
    lockup: BRAND_ASSETS.logoControl,
    tile: BRAND_ASSETS.tilePool,
    tileIllustrated: BRAND_ASSETS.tilePoolIllustrated,
    scene: BRAND_ASSETS.scenePool,
  },
  {
    key: 'green_thumb',
    productName: 'Lynx Green Thumb',
    familyMark: 'Automation',
    lockup: BRAND_ASSETS.logoAutomation,
    tile: BRAND_ASSETS.tileGarden,
    tileIllustrated: BRAND_ASSETS.tileGardenIllustrated,
    scene: BRAND_ASSETS.sceneGarden,
  },
]

const DEVICES_FALLBACK: DeviceFamilyVisual = {
  key: 'devices',
  productName: 'Lynx Devices',
  familyMark: 'Devices',
  lockup: BRAND_ASSETS.logoDevices,
  tile: BRAND_ASSETS.tileLed,
  tileIllustrated: BRAND_ASSETS.tileLedIllustrated,
  scene: BRAND_ASSETS.atmosphereSplash,
}

function isPoolManType(key: string): boolean {
  return (
    key === 'lynx_poolman' ||
    key === 'lynx_pool' ||
    key.includes('poolman') ||
    (key.includes('pool') && !key.includes('poolman_x'))
  )
}

function isGreenThumbType(key: string): boolean {
  return (
    key === 'lynx_green_thumb' ||
    key === 'lynx_greenthumb' ||
    key === 'lynx_garden' ||
    key === 'lynx_watering' ||
    key === 'lynx_garden_water' ||
    key.includes('green_thumb') ||
    key.includes('greenthumb') ||
    key.includes('garden') ||
    key.includes('watering') ||
    key.includes('automation')
  )
}

function isLedType(key: string): boolean {
  return key === 'lynx_led' || key.includes('led')
}

/** Map Ace Host `device_type` to product-family visuals. */
export function deviceFamilyVisual(deviceType?: string | null): DeviceFamilyVisual {
  const key = (deviceType ?? '').toLowerCase().trim()
  if (isPoolManType(key)) {
    return PRODUCT_FAMILIES[1]
  }
  if (isGreenThumbType(key)) {
    return PRODUCT_FAMILIES[2]
  }
  if (isLedType(key)) {
    return PRODUCT_FAMILIES[0]
  }
  return DEVICES_FALLBACK
}

/** Display label for admin tables when catalog label is missing. */
export function productDisplayName(deviceType?: string | null): string {
  return deviceFamilyVisual(deviceType).productName
}
