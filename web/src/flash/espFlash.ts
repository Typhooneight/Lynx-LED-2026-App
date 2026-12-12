import { ESPLoader, Transport, type FlashOptions, type LoaderOptions } from 'esptool-js'
import { ESP_USB_FILTERS } from './webSerialSupport'

export type FlashDefaults = {
  flashMode: 'dio' | 'dout' | 'qio' | 'qout' | 'keep'
  flashFreq: '40m' | '26m' | '20m' | '80m' | 'keep'
  flashSize: '16MB' | '8MB' | '4MB' | '2MB' | '1MB' | 'detect' | 'keep'
  /** PlatformIO firmware.bin offset (usually 0x0) */
  flashOffset: number
  baudrate: number
}

export const NODEMCU_FLASH_DEFAULTS: FlashDefaults = {
  flashMode: 'dio',
  flashFreq: '40m',
  flashSize: '4MB',
  flashOffset: 0x0,
  baudrate: 115200,
}

export const ESP32S3_FLASH_DEFAULTS: FlashDefaults = {
  flashMode: 'qio',
  flashFreq: '80m',
  flashSize: '16MB',
  flashOffset: 0x0,
  baudrate: 115200,
}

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

export type FlashSession = {
  disconnect: () => Promise<void>
}

type FlashArgs = {
  firmware: Uint8Array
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

/**
 * Request a serial port, connect with esptool-js, write firmware at the given
 * offset, hard-reset, and always release the port when finished or on error.
 * Works for ESP8266 and ESP32-class chips (chip auto-detected by esptool-js).
 */
export async function flashEsp8266(args: FlashArgs): Promise<{ chip: string }> {
  return flashFirmware(args)
}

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
    if (args.port) {
      port = args.port
      report({ phase: 'connecting', message: 'Opening selected serial port…', percent: 2 })
    } else {
      report({ phase: 'requesting_port', message: 'Select the USB serial port…', percent: 0 })
      port = await navigator.serial.requestPort({ filters: ESP_USB_FILTERS })
    }
    assertNotAborted(args.signal)

    // Ensure the port is closed before Transport opens it (prior flash / monitor).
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
      message: 'Connecting to MCU (hold BOOT/FLASH + tap RESET if this stalls)…',
      percent: 5,
    })
    assertNotAborted(args.signal)
    const chip = await esploader.main()
    assertNotAborted(args.signal)

    report({
      phase: args.eraseAll ? 'erasing' : 'writing',
      message: args.eraseAll ? 'Erasing flash…' : `Connected to ${chip}. Writing firmware…`,
      percent: 10,
      chip,
    })

    const flashOptions: FlashOptions = {
      fileArray: [{ data: args.firmware, address: opts.flashOffset }],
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
