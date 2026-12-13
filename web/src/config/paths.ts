/** Public Ace Host path (SPA + API). Must match Vite `base` and Apache RewriteBase. */
export const PUBLIC_BASE = '/lynxdevices'

/** Absolute API root under the public path. */
export const API_ROOT = `${PUBLIC_BASE}/api`

/** Canonical production api_base written into SoftAP / BLE provisioning payloads. */
export const DEFAULT_API_BASE = `https://www.typhooneight.com${PUBLIC_BASE}`
