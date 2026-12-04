/** Web Serial availability for Chrome/Edge (not Safari). Requires HTTPS. */

export type WebSerialSupport = {
  supported: boolean
  secureContext: boolean
  reason: string | null
}

export function checkWebSerialSupport(): WebSerialSupport {
  const secureContext =
    typeof window !== 'undefined' ? window.isSecureContext === true : false
  const hasSerial =
    typeof navigator !== 'undefined' &&
    'serial' in navigator &&
    typeof (navigator as Navigator & { serial?: Serial }).serial?.requestPort ===
      'function'

  if (!secureContext) {
    return {
      supported: false,
      secureContext: false,
      reason:
        'Web Serial needs a secure context (HTTPS). Open this admin page over HTTPS.',
    }
  }
  if (!hasSerial) {
    const ua = typeof navigator !== 'undefined' ? navigator.userAgent : ''
    const safari = /Safari/i.test(ua) && !/Chrome|Chromium|Edg/i.test(ua)
    return {
      supported: false,
      secureContext: true,
      reason: safari
        ? 'Safari does not support Web Serial. Use Google Chrome or Microsoft Edge on desktop to flash over USB.'
        : 'This browser does not expose Web Serial. Use Chrome or Edge (desktop) to flash over USB.',
    }
  }
  return { supported: true, secureContext: true, reason: null }
}

/** Common USB-UART bridges on NodeMCU / ESP-12 boards. */
export const ESP_USB_FILTERS: SerialPortFilter[] = [
  { usbVendorId: 0x10c4 }, // Silicon Labs CP210x
  { usbVendorId: 0x1a86 }, // WCH CH340
  { usbVendorId: 0x0403 }, // FTDI
  { usbVendorId: 0x067b }, // Prolific
]
