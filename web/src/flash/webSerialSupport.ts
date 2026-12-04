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

const USB_BRIDGE_NAMES: Record<number, string> = {
  0x10c4: 'Silicon Labs CP210x',
  0x1a86: 'WCH CH340',
  0x0403: 'FTDI',
  0x067b: 'Prolific',
  0x303a: 'Espressif USB',
}

export type ListedSerialPort = {
  /** Stable-ish key for React select (VID:PID:index). */
  key: string
  port: SerialPort
  label: string
  usbVendorId: number | null
  usbProductId: number | null
}

function hexId(n: number | undefined): string {
  if (n === undefined) return '????'
  return n.toString(16).toUpperCase().padStart(4, '0')
}

export function describeSerialPort(port: SerialPort, index: number): ListedSerialPort {
  const info = port.getInfo()
  const vid = info.usbVendorId
  const pid = info.usbProductId
  const bridge =
    vid !== undefined ? (USB_BRIDGE_NAMES[vid] ?? `USB VID ${hexId(vid)}`) : 'Serial device'
  const label =
    vid !== undefined
      ? `${bridge} · VID ${hexId(vid)} · PID ${hexId(pid)} (#${index + 1})`
      : `Authorized serial port (#${index + 1})`
  return {
    key: `${hexId(vid)}:${hexId(pid)}:${index}`,
    port,
    label,
    usbVendorId: vid ?? null,
    usbProductId: pid ?? null,
  }
}

/** Ports the user has already granted to this origin (Web Serial cannot list all COM ports). */
export async function listGrantedSerialPorts(): Promise<ListedSerialPort[]> {
  if (!checkWebSerialSupport().supported) return []
  const ports = await navigator.serial.getPorts()
  return ports.map((port, index) => describeSerialPort(port, index))
}

export async function requestSerialPort(
  filters: SerialPortFilter[] = ESP_USB_FILTERS,
): Promise<SerialPort> {
  return navigator.serial.requestPort({ filters })
}

export function subscribeSerialPortChanges(onChange: () => void): () => void {
  if (!checkWebSerialSupport().supported) return () => {}
  const handler = () => onChange()
  navigator.serial.addEventListener('connect', handler)
  navigator.serial.addEventListener('disconnect', handler)
  return () => {
    navigator.serial.removeEventListener('connect', handler)
    navigator.serial.removeEventListener('disconnect', handler)
  }
}
