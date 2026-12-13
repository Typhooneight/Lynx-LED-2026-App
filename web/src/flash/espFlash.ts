import { ESPLoader, Transport, type FlashOptions, type LoaderOptions } from 'esptool-js'
import { ESP_USB_FILTERS } from './webSerialSupport'

export type FlashDefaults = {
  flashMode: 'dio' | 'dout' | 'qio' | 'qout' | 'keep'
  flashFreq: '40m' | '26m' | '20m' | '80m' | 'keep'
  flashSize: '16MB' | '8MB' | '4MB' | '2MB' | '1MB' | 'detect' | 'keep'
  /** Single-image offset (ESP8266 app @ 0x0; unused when parts[] is set). */
  flashOffset: number
  baudrate: number
}

/** One esptool-js writeFlash segment (ESP32 Web flasher style). */
export type FlashPart = {
  data: Uint8Array
  address: number
  label?: string
}

export const NODEMCU_FLASH_DEFAULTS: FlashDefaults = {
  flashMode: 'dio',
  flashFreq: '40m',
  flashSize: '4MB',
  flashOffset: 0x0,
  baudrate: 115200,
}

/**
 * ESP32-S3 PoolMan — app lives at 0x10000; USB flash must send bootloader+table+otadata+app.
 *
 * Use flashMode/flashFreq/flashSize = `keep` so esptool-js does NOT rewrite the bootloader
 * image header. PoolMan release bins are built with DIO+80m+16MB in the header (even when
 * platformio.ini says board_build.flash_mode=qio / qio_opi). Forcing `qio` here rewrote
 * byte 2 DIO→QIO and left the TFT black/white after a "successful" web flash.
 */
export const ESP32S3_FLASH_DEFAULTS: FlashDefaults = {
  flashMode: 'keep',
  flashFreq: 'keep',
  flashSize: 'keep',
  flashOffset: 0x10000,
  baudrate: 115200,
}

/** Force keep for prebuilt ESP32 release images (never patch bootloader flash params). */
export function preserveEsp32ImageFlashParams(
  defaults: Partial<FlashDefaults>,
): Partial<FlashDefaults> {
  return {
    ...defaults,
    flashMode: 'keep',
    flashFreq: 'keep',
    flashSize: 'keep',
  }
}

/** Standard Arduino-ESP32 / PlatformIO upload layout for ESP32-S3. */
export const ESP32S3_PART_OFFSETS = {
  bootloader: 0x0,
  partitions: 0x8000,
  bootApp0: 0xe000,
  app: 0x10000,
} as const

export type FlashPhase =
  | 'idle'
  | 'requesting_port'
  | 'connecting'
  | 'erasing'
  | 'writing'
  | 'resetting'
  | 'done'
  | 'error'

export type FlashProgress = {
  phase: FlashPhase
  percent: number
  chip: string | null
  message: string
  logLine?: string
}

type FlashArgs = {
  /** Single image (ESP8266 or merged factory @ 0x0). Ignored when parts is non-empty. */
  firmware?: Uint8Array
  /** Multi-part ESP32 layout (preferred for ESP32-S3). */
  parts?: FlashPart[]
  /** Already-authorized SerialPort from the COM dropdown; otherwise requestPort(). */
  port?: SerialPort
  defaults?: Partial<FlashDefaults>
  eraseAll?: boolean
  onProgress: (p: FlashProgress) => void
  signal?: AbortSignal
}

function assertNotAborted(signal?: AbortSignal): void {
  if (signal?.aborted) {
    throw new DOMException('Flash cancelled', 'AbortError')
  }
}

function toHex(n: number): string {
  return `0x${n.toString(16)}`
}

/**
 * @deprecated Use flashFirmware — name kept for older imports.
 */
export async function flashEsp8266(args: FlashArgs): Promise<{ chip: string }> {
  return flashFirmware(args)
}

/**
 * Connect with esptool-js and write one or more flash segments, then hard-reset.
 * ESP8266: single firmware @ 0x0.
 * ESP32-S3: bootloader @ 0x0, partitions @ 0x8000, boot_app0 @ 0xe000, app @ 0x10000.
 */
export async function flashFirmware(args: FlashArgs): Promise<{ chip: string }> {
  const opts: FlashDefaults = { ...NODEMCU_FLASH_DEFAULTS, ...args.defaults }
  let port: SerialPort | null = null
  let transport: Transport | null = null
  let esploader: ESPLoader | null = null

  const report = (partial: Partial<FlashProgress> & Pick<FlashProgress, 'phase'>) => {
    args.onProgress({
      percent: 0,
      chip: null,
      message: '',
      ...partial,
    })
  }

  const disconnect = async () => {
    try {
      if (transport) {
        await transport.disconnect()
      }
    } catch {
      /* ignore */
    }
    try {
      if (port?.readable || port?.writable) {
        await port.close()
      }
    } catch {
      /* ignore */
    }
    transport = null
    esploader = null
    port = null
  }

  try {
    assertNotAborted(args.signal)

    const parts: FlashPart[] =
      args.parts && args.parts.length > 0
        ? args.parts
        : args.firmware
          ? [{ data: args.firmware, address: opts.flashOffset, label: 'firmware' }]
          : []

    if (parts.length === 0) {
      throw new Error('No firmware image(s) to flash.')
    }
    for (const part of parts) {
      if (part.data.byteLength < 16) {
        throw new Error(
          `Flash part ${part.label ?? toHex(part.address)} is too small (${part.data.byteLength} bytes).`,
        )
      }
    }

    if (args.port) {
      port = args.port
      report({ phase: 'connecting', message: 'Opening selected serial port…', percent: 2 })
    } else {
      report({ phase: 'requesting_port', message: 'Select the USB serial port…', percent: 0 })
      port = await navigator.serial.requestPort({ filters: ESP_USB_FILTERS })
    }
    assertNotAborted(args.signal)

    try {
      if (port.readable || port.writable) {
        await port.close()
      }
    } catch {
      /* ignore */
    }

    transport = new Transport(port, true)
    const terminal = {
      clean() {},
      writeLine(data: string) {
        args.onProgress({
          phase: 'connecting',
          percent: 5,
          chip: null,
          message: 'Connecting…',
          logLine: data,
        })
      },
      write(data: string) {
        args.onProgress({
          phase: 'connecting',
          percent: 5,
          chip: null,
          message: 'Connecting…',
          logLine: data,
        })
      },
    }

    const loaderOptions: LoaderOptions = {
      transport,
      baudrate: opts.baudrate,
      romBaudrate: 115200,
      terminal,
      debugLogging: false,
    }
    esploader = new ESPLoader(loaderOptions)

    report({
      phase: 'connecting',
      message: 'Connecting to MCU (hold BOOT + tap RESET if this stalls)…',
      percent: 5,
    })
    assertNotAborted(args.signal)
    const chip = await esploader.main()
    assertNotAborted(args.signal)

    const partSummary = parts
      .map((p) => `${p.label ?? 'img'}@${toHex(p.address)}`)
      .join(', ')
    report({
      phase: args.eraseAll ? 'erasing' : 'writing',
      message: args.eraseAll
        ? 'Erasing flash…'
        : `Connected to ${chip}. Writing ${parts.length} part(s): ${partSummary}`,
      percent: 10,
      chip,
    })

    const flashOptions: FlashOptions = {
      fileArray: parts.map((p) => ({ data: p.data, address: p.address })),
      flashMode: opts.flashMode,
      flashFreq: opts.flashFreq,
      flashSize: opts.flashSize,
      eraseAll: args.eraseAll === true,
      compress: true,
      reportProgress: (_fileIndex, written, total) => {
        const pct = total > 0 ? Math.min(99, Math.round(10 + (written / total) * 85)) : 10
        args.onProgress({
          phase: 'writing',
          percent: pct,
          chip,
          message: `Writing… ${written.toLocaleString()} / ${total.toLocaleString()} bytes`,
        })
      },
    }

    await esploader.writeFlash(flashOptions)
    assertNotAborted(args.signal)

    report({ phase: 'resetting', message: 'Hard reset…', percent: 98, chip })
    await esploader.after('hard_reset')

    report({ phase: 'done', message: 'Flash complete.', percent: 100, chip })
    return { chip }
  } catch (err) {
    const message =
      err instanceof DOMException && err.name === 'NotFoundError'
        ? 'No serial port selected.'
        : err instanceof Error
          ? err.message
          : String(err)
    report({ phase: 'error', message, percent: 0 })
    throw err
  } finally {
    await disconnect()
  }
}

export function isEsp32ChipDefaults(chip: string | null | undefined): boolean {
  if (!chip) return false
  const u = chip.toUpperCase()
  return u.includes('ESP32') || u.includes('S3')
}

export function parseFlashOffset(raw: string | undefined, fallback: number): number {
  if (!raw) return fallback
  const n = Number.parseInt(raw, 16)
  return Number.isFinite(n) ? n : fallback
}
