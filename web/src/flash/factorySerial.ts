/**
 * Write factory identity (serial / claim QR / device_id) to PoolMan over USB.
 *
 * Firmware listens for: FACTORY_SET {"serial":"…","qr_payload":"…","device_id":"…"}
 * and replies FACTORY_OK {…} (see factory_console.cpp).
 *
 * With USB CDC on boot, `Serial` is native Espressif USB (VID 0x303A). Admin
 * flash uses the CP210x bridge (VID 0x10C4) on UART0. Firmware v0.1.18+ listens
 * on both; older builds only answer on native CDC.
 */

import type { ListedSerialPort } from './webSerialSupport'

export const ESPRESSIF_USB_VID = 0x303a
export const CP210X_VID = 0x10c4

export type FactoryIdentityWrite = {
  serial?: string
  deviceId?: string
  /** Opaque lynxdevices:claim:… payload (preferred). */
  qrPayload?: string
  /** Legacy alias accepted by firmware. */
  qrUrl?: string
  displayName?: string
}

export type FactoryWriteResult = {
  ok: boolean
  responseLine?: string
  error?: string
  /** Last serial bytes (for log / debugging silent ports). */
  rawTail?: string
  portLabel?: string
}

/** Build the exact line an operator can paste into a serial monitor. */
export function encodeFactorySetLine(identity: FactoryIdentityWrite): string {
  const body: Record<string, string> = {}
  if (identity.serial) body.serial = identity.serial
  if (identity.deviceId) body.device_id = identity.deviceId
  const qr = identity.qrPayload || identity.qrUrl
  if (qr) {
    body.qr_payload = qr
    body.qr_url = qr
  }
  if (identity.displayName) body.name = identity.displayName
  return `FACTORY_SET ${JSON.stringify(body)}`
}

/**
 * Prefer native Espressif USB CDC for older firmware; fall back to the selected
 * / CP210x port (works with v0.1.18+ UART0 factory console).
 */
export function pickFactorySerialPort(
  ports: ListedSerialPort[],
  preferredKey?: string,
): ListedSerialPort | null {
  if (ports.length === 0) return null
  const espressif = ports.find((p) => p.usbVendorId === ESPRESSIF_USB_VID)
  if (espressif) return espressif
  if (preferredKey) {
    const preferred = ports.find((p) => p.key === preferredKey)
    if (preferred) return preferred
  }
  const cp210 = ports.find((p) => p.usbVendorId === CP210X_VID)
  if (cp210) return cp210
  return ports[0] ?? null
}

function sleep(ms: number): Promise<void> {
  return new Promise((r) => setTimeout(r, ms))
}

async function readAvailable(
  reader: ReadableStreamDefaultReader<Uint8Array>,
  decoder: TextDecoder,
  budgetMs: number,
): Promise<string> {
  let buffer = ''
  const deadline = Date.now() + budgetMs
  while (Date.now() < deadline) {
    const remaining = Math.max(20, deadline - Date.now())
    let timer: ReturnType<typeof setTimeout> | undefined
    const timeout = new Promise<'timeout'>((resolve) => {
      timer = setTimeout(() => resolve('timeout'), Math.min(remaining, 250))
    })
    const raced = await Promise.race([reader.read().then((r) => r as ReadableStreamReadResult<Uint8Array>), timeout])
    if (timer) clearTimeout(timer)
    if (raced === 'timeout') {
      if (buffer.length > 0) break
      continue
    }
    if (raced.done) break
    if (raced.value) {
      buffer += decoder.decode(raced.value, { stream: true })
      if (/FACTORY_OK\b|FACTORY_ERR\b|FACTORY \{/.test(buffer)) {
        break
      }
    }
  }
  return buffer
}

/**
 * Open `port` at 115200, probe with FACTORY_GET, send FACTORY_SET, wait for OK/ERR.
 */
export async function writeFactoryIdentity(
  port: SerialPort,
  identity: FactoryIdentityWrite,
  opts?: {
    baudRate?: number
    bootWaitMs?: number
    timeoutMs?: number
    portLabel?: string
  },
): Promise<FactoryWriteResult> {
  const baudRate = opts?.baudRate ?? 115200
  const bootWaitMs = opts?.bootWaitMs ?? 4500
  const timeoutMs = opts?.timeoutMs ?? 12000
  const line = encodeFactorySetLine(identity) + '\n'
  const portLabel = opts?.portLabel

  if (port.readable || port.writable) {
    try {
      await port.close()
    } catch {
      /* already closed */
    }
  }

  await port.open({ baudRate, flowControl: 'none' })

  try {
    // Avoid holding ESP32 in reset (CP210x auto-reset via DTR/RTS).
    try {
      await port.setSignals({ dataTerminalReady: false, requestToSend: false })
    } catch {
      /* some bridges ignore signals */
    }

    await sleep(bootWaitMs)

    const writer = port.writable?.getWriter()
    if (!writer) {
      return { ok: false, error: 'Serial port is not writable', portLabel }
    }
    const reader = port.readable?.getReader()
    if (!reader) {
      writer.releaseLock()
      return { ok: false, error: 'Serial port is not readable', portLabel }
    }

    const decoder = new TextDecoder()
    let buffer = ''

    try {
      // Probe — also drains boot chatter.
      await writer.write(new TextEncoder().encode('FACTORY_GET\n'))
      buffer += await readAvailable(reader, decoder, Math.min(4000, timeoutMs))

      await writer.write(new TextEncoder().encode(line))
      buffer += await readAvailable(reader, decoder, timeoutMs)

      const okLine = buffer
        .split(/\r?\n/)
        .map((s) => s.trim())
        .find((s) => s.startsWith('FACTORY_OK') || s.startsWith('FACTORY_ERR'))

      if (/FACTORY_OK\b/.test(buffer)) {
        return { ok: true, responseLine: okLine, rawTail: buffer.slice(-400), portLabel }
      }
      if (/FACTORY_ERR\b/.test(buffer)) {
        return {
          ok: false,
          responseLine: okLine,
          error: okLine || 'FACTORY_ERR from device',
          rawTail: buffer.slice(-400),
          portLabel,
        }
      }

      const silentHint =
        buffer.trim().length === 0
          ? ' No serial reply (port silent). On v0.1.17 and older, FACTORY_* only answers on native Espressif USB CDC (VID 303A), not CP210x. Flash v0.1.18+ for CP210x UART0 factory console, or plug the board’s native USB port.'
          : ''

      return {
        ok: false,
        error: `Timed out waiting for FACTORY_OK.${silentHint}`,
        rawTail: buffer.slice(-400) || undefined,
        portLabel,
      }
    } finally {
      try {
        reader.releaseLock()
      } catch {
        /* ignore */
      }
      try {
        writer.releaseLock()
      } catch {
        /* ignore */
      }
    }
  } finally {
    try {
      await port.close()
    } catch {
      /* ignore */
    }
  }
}
