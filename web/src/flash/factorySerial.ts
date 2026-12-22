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

export type PickFactoryPortOpts = {
  /** PoolMan Admin flash uses CP210x (UART0). Prefer it over phantom/native CDC. */
  preferUartBridge?: boolean
}

/**
 * Pick a factory-console port. v0.1.18+ answers on CP210x UART0; older builds only
 * on native Espressif CDC. Phantom CDC COM ports are common on Windows — do not
 * prefer them ahead of the flash bridge when `preferUartBridge` is true.
 */
export function pickFactorySerialPort(
  ports: ListedSerialPort[],
  preferredKey?: string,
  opts?: PickFactoryPortOpts,
): ListedSerialPort | null {
  if (ports.length === 0) return null
  if (preferredKey) {
    const preferred = ports.find((p) => p.key === preferredKey)
    if (preferred) return preferred
  }
  const preferBridge = opts?.preferUartBridge !== false
  const cp210 = ports.find((p) => p.usbVendorId === CP210X_VID)
  const espressif = ports.find((p) => p.usbVendorId === ESPRESSIF_USB_VID)
  if (preferBridge) {
    if (cp210) return cp210
    if (espressif) return espressif
  } else {
    if (espressif) return espressif
    if (cp210) return cp210
  }
  return ports[0] ?? null
}

/** Ordered candidates for FACTORY_GET probe (responsive port wins). */
export function orderFactorySerialPorts(
  ports: ListedSerialPort[],
  preferredKey?: string,
  opts?: PickFactoryPortOpts,
): ListedSerialPort[] {
  const picked = pickFactorySerialPort(ports, preferredKey, opts)
  const rest = ports.filter((p) => p !== picked)
  return picked ? [picked, ...rest] : [...ports]
}

export type FactoryProbeResult = {
  responsive: boolean
  rawTail?: string
}

/** Quick FACTORY_GET — true when FACTORY JSON or OK/ERR appears. */
export async function probeFactoryPort(
  port: SerialPort,
  opts?: { baudRate?: number; bootWaitMs?: number; timeoutMs?: number },
): Promise<FactoryProbeResult> {
  const baudRate = opts?.baudRate ?? 115200
  const bootWaitMs = opts?.bootWaitMs ?? 1200
  const timeoutMs = opts?.timeoutMs ?? 2500

  if (port.readable || port.writable) {
    try {
      await port.close()
    } catch {
      /* closed */
    }
  }

  await port.open({ baudRate, flowControl: 'none' })
  try {
    try {
      await port.setSignals({ dataTerminalReady: false, requestToSend: false })
    } catch {
      /* ignore */
    }
    await sleep(bootWaitMs)
    const writer = port.writable?.getWriter()
    const reader = port.readable?.getReader()
    if (!writer || !reader) {
      return { responsive: false }
    }
    const decoder = new TextDecoder()
    try {
      await writer.write(new TextEncoder().encode('FACTORY_GET\n'))
      const buffer = await readAvailable(reader, decoder, timeoutMs)
      const responsive = /FACTORY_OK\b|FACTORY_ERR\b|FACTORY \{/.test(buffer)
      return { responsive, rawTail: buffer.slice(-200) || undefined }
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

/**
 * Prefer a port that answers FACTORY_GET; fall back to heuristic pick.
 */
export async function pickResponsiveFactoryPort(
  ports: ListedSerialPort[],
  preferredKey?: string,
  opts?: PickFactoryPortOpts,
): Promise<ListedSerialPort | null> {
  if (ports.length === 0) return null
  const ordered = orderFactorySerialPorts(ports, preferredKey, opts)
  for (const listed of ordered) {
    const probe = await probeFactoryPort(listed.port)
    if (probe.responsive) {
      return listed
    }
  }
  return pickFactorySerialPort(ports, preferredKey, opts)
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
    /** Skip FACTORY_GET before FACTORY_SET (already probed). */
    skipProbe?: boolean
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
      if (!opts?.skipProbe) {
        // Probe — also drains boot chatter.
        await writer.write(new TextEncoder().encode('FACTORY_GET\n'))
        buffer += await readAvailable(reader, decoder, Math.min(4000, timeoutMs))
      }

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
