/**
 * Write factory identity (serial / claim QR / device_id) to PoolMan over USB CDC.
 * Firmware listens for: FACTORY_SET {"serial":"…","qr_payload":"…","device_id":"…"}
 * and replies FACTORY_OK {…} (see factory_console.cpp).
 */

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
}

function encodeLine(identity: FactoryIdentityWrite): string {
  const body: Record<string, string> = {}
  if (identity.serial) body.serial = identity.serial
  if (identity.deviceId) body.device_id = identity.deviceId
  const qr = identity.qrPayload || identity.qrUrl
  if (qr) {
    body.qr_payload = qr
    body.qr_url = qr
  }
  if (identity.displayName) body.name = identity.displayName
  return `FACTORY_SET ${JSON.stringify(body)}\n`
}

async function readUntil(
  reader: ReadableStreamDefaultReader<Uint8Array>,
  pred: (text: string) => boolean,
  timeoutMs: number,
): Promise<{ matched: boolean; buffer: string }> {
  const decoder = new TextDecoder()
  let buffer = ''
  const deadline = Date.now() + timeoutMs
  while (Date.now() < deadline) {
    const remaining = Math.max(50, deadline - Date.now())
    const result = await Promise.race([
      reader.read(),
      new Promise<{ value?: undefined; done: true }>((resolve) =>
        setTimeout(() => resolve({ done: true }), Math.min(remaining, 400)),
      ),
    ])
    if ('value' in result && result.value) {
      buffer += decoder.decode(result.value, { stream: true })
      if (pred(buffer)) {
        return { matched: true, buffer }
      }
    }
  }
  return { matched: pred(buffer), buffer }
}

/**
 * Open `port` at 115200, send FACTORY_SET, wait for FACTORY_OK / FACTORY_ERR.
 * Caller should pass a port that is not held by esptool (flash disconnects first).
 */
export async function writeFactoryIdentity(
  port: SerialPort,
  identity: FactoryIdentityWrite,
  opts?: { baudRate?: number; bootWaitMs?: number; timeoutMs?: number },
): Promise<FactoryWriteResult> {
  const baudRate = opts?.baudRate ?? 115200
  const bootWaitMs = opts?.bootWaitMs ?? 2500
  const timeoutMs = opts?.timeoutMs ?? 8000
  const line = encodeLine(identity)

  if (port.readable || port.writable) {
    try {
      await port.close()
    } catch {
      /* already closed */
    }
  }

  await port.open({ baudRate })

  try {
    // Brief settle after flash hard-reset / port reopen (USB-CDC).
    await new Promise((r) => setTimeout(r, bootWaitMs))

    const writer = port.writable?.getWriter()
    if (!writer) {
      return { ok: false, error: 'Serial port is not writable' }
    }
    try {
      await writer.write(new TextEncoder().encode(line))
    } finally {
      writer.releaseLock()
    }

    const reader = port.readable?.getReader()
    if (!reader) {
      return { ok: false, error: 'Serial port is not readable' }
    }
    try {
      const { matched, buffer } = await readUntil(
        reader,
        (t) => /FACTORY_OK\b/.test(t) || /FACTORY_ERR\b/.test(t),
        timeoutMs,
      )
      const okLine = buffer
        .split(/\r?\n/)
        .map((s) => s.trim())
        .find((s) => s.startsWith('FACTORY_OK') || s.startsWith('FACTORY_ERR'))
      if (/FACTORY_OK\b/.test(buffer)) {
        return { ok: true, responseLine: okLine }
      }
      if (/FACTORY_ERR\b/.test(buffer)) {
        return {
          ok: false,
          responseLine: okLine,
          error: okLine || 'FACTORY_ERR from device',
        }
      }
      return {
        ok: false,
        error: matched
          ? 'Unexpected factory console response'
          : 'Timed out waiting for FACTORY_OK (is the board on USB CDC / v0.1.6+?)',
        responseLine: buffer.slice(-240) || undefined,
      }
    } finally {
      reader.releaseLock()
    }
  } finally {
    try {
      await port.close()
    } catch {
      /* ignore */
    }
  }
}
