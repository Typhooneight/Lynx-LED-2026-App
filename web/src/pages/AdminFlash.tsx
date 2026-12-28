import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import {
  addFirmwareRepository,
  fetchFirmwareFlashParts,
  fetchFirmwareReleaseAsset,
  fetchFirmwareReleaseBin,
  issueDeviceToken,
  listFirmwareReleases,
  registerDevice,
  removeFirmwareRepository,
  resetFirmwareRepositories,
  type FirmwareFlashDefaults,
  type FirmwareRelease,
  type FirmwareRepository,
} from '../api/devices'
import { deviceFamilyVisual } from '../brand/assets'
import DeviceTypeBadge from '../components/DeviceTypeBadge'
import SoftApProvision from '../components/SoftApProvision'
import {
  ESP32S3_FLASH_DEFAULTS,
  flashFirmware,
  isEsp32ChipDefaults,
  NODEMCU_FLASH_DEFAULTS,
  parseFlashOffset,
  preserveEsp32ImageFlashParams,
  type FlashDefaults,
  type FlashPart,
  type FlashPhase,
} from '../flash/espFlash'
import {
  encodeFactorySetLine,
  pickFactorySerialPort,
  pickResponsiveFactoryPort,
  writeFactoryIdentity,
  type FactoryIdentityWrite,
} from '../flash/factorySerial'
import {
  checkWebSerialSupport,
  listGrantedSerialPorts,
  requestSerialPort,
  subscribeSerialPortChanges,
  type ListedSerialPort,
} from '../flash/webSerialSupport'

const PORT_REQUEST_NEW = '__request_new__'

type SourceMode = 'release' | 'local'

function FlashRepoLabel({
  deviceType,
  label,
  builtin,
}: {
  deviceType: string
  label?: string | null
  builtin?: boolean
}) {
  const visual = deviceFamilyVisual(deviceType)
  const markNote =
    visual.key === 'poolman'
      ? ' · Control mark'
      : visual.key === 'green_thumb'
        ? ' · Automation mark'
        : visual.key === 'led'
          ? ' · LED DRIVER mark'
          : ''
  return (
    <>
      <span className="flash-repo-item-head">
        <DeviceTypeBadge
          deviceType={deviceType}
          label={label || visual.productName}
        />
      </span>
      <span className="flash-repo-type">
        <code>{deviceType}</code>
        {builtin ? ' · built-in' : ''}
        {markNote}
      </span>
    </>
  )
}

function phaseLabel(phase: FlashPhase): string {
  switch (phase) {
    case 'requesting_port':
      return 'Select port'
    case 'connecting':
      return 'Connecting'
    case 'erasing':
      return 'Erasing'
    case 'writing':
      return 'Writing'
    case 'resetting':
      return 'Resetting'
    case 'done':
      return 'Done'
    case 'error':
      return 'Failed'
    default:
      return 'Ready'
  }
}

function toFlashDefaults(api: FirmwareFlashDefaults | null | undefined): Partial<FlashDefaults> {
  if (!api) return {}
  const mode = api.flash_mode
  const freq = api.flash_freq
  const size = api.flash_size
  const fallbackOffset = isEsp32ChipDefaults(api.chip) ? 0x10000 : 0x0
  const offset = parseFlashOffset(api.flash_offset, fallbackOffset)
  const mapped: Partial<FlashDefaults> = {
    flashMode:
      mode === 'dio' || mode === 'dout' || mode === 'qio' || mode === 'qout' || mode === 'keep'
        ? mode
        : undefined,
    flashFreq:
      freq === '40m' || freq === '26m' || freq === '20m' || freq === '80m' || freq === 'keep'
        ? freq
        : undefined,
    flashSize:
      size === '16MB' ||
      size === '8MB' ||
      size === '4MB' ||
      size === '2MB' ||
      size === '1MB' ||
      size === 'detect' ||
      size === 'keep'
        ? size
        : undefined,
    flashOffset: offset,
    baudrate: typeof api.baudrate === 'number' ? api.baudrate : undefined,
  }
  // Prebuilt ESP32 release images: never let catalog/release "qio" rewrite the bootloader.
  if (isEsp32ChipDefaults(api.chip) || api.flash_layout === 'esp32-multipart') {
    return preserveEsp32ImageFlashParams(mapped)
  }
  return mapped
}

function usesEsp32Multipart(api: FirmwareFlashDefaults | null | undefined, deviceType: string): boolean {
  if (api?.flash_layout === 'esp32-multipart') return true
  if (api?.flash_layout === 'single') return false
  if (isEsp32ChipDefaults(api?.chip)) return true
  return deviceType === 'lynx_poolman'
}

function serialPlaceholder(deviceType: string): string {
  return deviceType === 'lynx_poolman' ? 'PMAN-…' : 'LYNX-…'
}

export default function AdminFlash() {
  const support = checkWebSerialSupport()
  const [repositories, setRepositories] = useState<FirmwareRepository[]>([])
  const [deviceType, setDeviceType] = useState('lynx_led')
  const [releases, setReleases] = useState<FirmwareRelease[]>([])
  const [flashDefaults, setFlashDefaults] = useState<FirmwareFlashDefaults | null>(null)
  const [repo, setRepo] = useState('')
  const [hwRevision, setHwRevision] = useState('esp8266-pwm-v1')
  const [loadError, setLoadError] = useState<string | null>(null)
  const [releaseWarning, setReleaseWarning] = useState<string | null>(null)
  const [source, setSource] = useState<SourceMode>('release')
  const [selectedTag, setSelectedTag] = useState('')
  const [localFile, setLocalFile] = useState<File | null>(null)
  const [eraseAll, setEraseAll] = useState(false)
  const [serialPorts, setSerialPorts] = useState<ListedSerialPort[]>([])
  const [selectedPortKey, setSelectedPortKey] = useState('')
  const [busy, setBusy] = useState(false)
  const [phase, setPhase] = useState<FlashPhase>('idle')
  const [percent, setPercent] = useState(0)
  const [chip, setChip] = useState<string | null>(null)
  const [status, setStatus] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [log, setLog] = useState<string[]>([])
  const abortRef = useRef<AbortController | null>(null)
  const mountedRef = useRef(true)

  const [regSerial, setRegSerial] = useState('')
  const [regBusy, setRegBusy] = useState(false)
  const [claimUrl, setClaimUrl] = useState<string | null>(null)
  const [regDeviceId, setRegDeviceId] = useState<string | null>(null)
  const [regDeviceSerial, setRegDeviceSerial] = useState<string | null>(null)
  const [issuedToken, setIssuedToken] = useState<string | null>(null)
  const [regMsg, setRegMsg] = useState<string | null>(null)
  const [factorySetLine, setFactorySetLine] = useState<string | null>(null)
  const [factoryIdentity, setFactoryIdentity] = useState<FactoryIdentityWrite | null>(null)

  const [repoBusy, setRepoBusy] = useState(false)
  const [repoMsg, setRepoMsg] = useState<string | null>(null)
  const [newDeviceType, setNewDeviceType] = useState('')
  const [newLabel, setNewLabel] = useState('')
  const [newFullName, setNewFullName] = useState('Typhooneight/')
  const [newBinPrefix, setNewBinPrefix] = useState('')
  const [newHwRevision, setNewHwRevision] = useState('')
  const [newChip, setNewChip] = useState('ESP32-S3')

  const selectedRepo = useMemo(
    () => repositories.find((r) => r.device_type === deviceType) ?? null,
    [repositories, deviceType],
  )

  const applyCatalog = useCallback(
    (
      repos: FirmwareRepository[],
      preferredType?: string,
      flat?: {
        repo?: string
        flash_defaults?: FirmwareFlashDefaults | null
        releases?: FirmwareRelease[]
        warning?: string | null
        device_type?: string
      },
    ) => {
      setRepositories(repos)
      const initialType =
        (preferredType && repos.some((r) => r.device_type === preferredType) && preferredType) ||
        (flat?.device_type && repos.some((r) => r.device_type === flat.device_type)
          ? flat.device_type
          : null) ||
        repos[0]?.device_type ||
        'lynx_led'
      const active = repos.find((r) => r.device_type === initialType) ?? null
      setDeviceType(initialType)
      setRepo(active?.full_name ?? flat?.repo ?? '')
      setFlashDefaults(active?.flash_defaults ?? flat?.flash_defaults ?? null)
      setHwRevision(active?.hw_revision ?? 'esp8266-pwm-v1')
      const nextReleases = active?.releases ?? flat?.releases ?? []
      setReleases(nextReleases)
      setReleaseWarning(active?.warning ?? flat?.warning ?? null)
      if (nextReleases.length > 0) {
        setSelectedTag(nextReleases[0].tag)
        setSource('release')
      } else {
        setSelectedTag('')
        setSource('local')
      }
    },
    [],
  )

  const reloadCatalog = useCallback(
    async (preferredType?: string) => {
      const res = await listFirmwareReleases(preferredType)
      if (res.error) {
        setLoadError(res.message ?? res.error)
        return false
      }
      setLoadError(null)
      applyCatalog(res.repositories ?? [], preferredType ?? res.device_type, res)
      return true
    },
    [applyCatalog],
  )

  useEffect(() => {
    mountedRef.current = true
    return () => {
      mountedRef.current = false
      abortRef.current?.abort()
    }
  }, [])

  const refreshSerialPorts = useCallback(async (preferKey?: string) => {
    if (!support.supported) {
      setSerialPorts([])
      setSelectedPortKey('')
      return
    }
    const listed = await listGrantedSerialPorts()
    if (!mountedRef.current) return
    setSerialPorts(listed)
    setSelectedPortKey((prev) => {
      const want = preferKey || prev
      if (want && listed.some((p) => p.key === want)) return want
      return listed[0]?.key ?? ''
    })
  }, [support.supported])

  useEffect(() => {
    void refreshSerialPorts()
    return subscribeSerialPortChanges(() => {
      void refreshSerialPorts()
    })
  }, [refreshSerialPorts])

  useEffect(() => {
    let cancelled = false
    void listFirmwareReleases().then((res) => {
      if (cancelled) return
      if (res.error) {
        setLoadError(res.message ?? res.error)
        setReleaseWarning(null)
        setSource('local')
        return
      }
      setLoadError(null)
      applyCatalog(res.repositories ?? [], res.device_type, res)
    })
    return () => {
      cancelled = true
    }
  }, [applyCatalog])

  function onDeviceTypeChange(next: string) {
    setDeviceType(next)
    const active = repositories.find((r) => r.device_type === next) ?? null
    setRepo(active?.full_name ?? '')
    setFlashDefaults(active?.flash_defaults ?? null)
    setHwRevision(active?.hw_revision ?? 'esp8266-pwm-v1')
    const nextReleases = active?.releases ?? []
    setReleases(nextReleases)
    setReleaseWarning(active?.warning ?? null)
    setLocalFile(null)
    if (nextReleases.length > 0) {
      setSelectedTag(nextReleases[0].tag)
      setSource('release')
    } else {
      setSelectedTag('')
      setSource('local')
    }
  }

  async function onAddRepository(e: FormEvent) {
    e.preventDefault()
    if (repoBusy) return
    setRepoBusy(true)
    setRepoMsg(null)
    try {
      const res = await addFirmwareRepository({
        device_type: newDeviceType.trim(),
        label: newLabel.trim() || undefined,
        full_name: newFullName.trim(),
        bin_prefix: newBinPrefix.trim(),
        hw_revision: newHwRevision.trim() || undefined,
        chip: newChip,
      })
      if (res.error || !res.ok) {
        setRepoMsg(res.message ?? res.error ?? 'Add repository failed')
        return
      }
      const addedType = res.repository?.device_type ?? newDeviceType.trim()
      setRepoMsg(`Added ${res.repository?.full_name ?? addedType}`)
      setNewDeviceType('')
      setNewLabel('')
      setNewFullName('Typhooneight/')
      setNewBinPrefix('')
      setNewHwRevision('')
      await reloadCatalog(addedType)
    } finally {
      setRepoBusy(false)
    }
  }

  async function onRemoveRepository(type: string) {
    if (repoBusy || busy) return
    const row = repositories.find((r) => r.device_type === type)
    const label = row ? `${row.label} (${row.full_name})` : type
    if (!window.confirm(`Remove firmware repository ${label} from the search list?`)) {
      return
    }
    setRepoBusy(true)
    setRepoMsg(null)
    try {
      const res = await removeFirmwareRepository(type)
      if (res.error || !res.ok) {
        setRepoMsg(res.message ?? res.error ?? 'Remove failed')
        return
      }
      setRepoMsg(`Removed ${res.removed?.full_name ?? type}`)
      const prefer =
        type === deviceType
          ? res.repositories?.[0]?.device_type
          : deviceType
      await reloadCatalog(prefer)
    } finally {
      setRepoBusy(false)
    }
  }

  async function onResetRepositories() {
    if (repoBusy || busy) return
    if (
      !window.confirm(
        'Reset firmware repository list to built-in Lynx LED + Lynx PoolMan entries?',
      )
    ) {
      return
    }
    setRepoBusy(true)
    setRepoMsg(null)
    try {
      const res = await resetFirmwareRepositories()
      if (res.error || !res.ok) {
        setRepoMsg(res.message ?? res.error ?? 'Reset failed')
        return
      }
      setRepoMsg('Restored built-in firmware repositories')
      await reloadCatalog('lynx_led')
    } finally {
      setRepoBusy(false)
    }
  }

  async function loadEsp32FlashParts(): Promise<{ parts: FlashPart[]; defaults: Partial<FlashDefaults> }> {
    if (source === 'local') {
      if (!localFile) {
        throw new Error('Choose a local .factory.bin (merged) or use a GitHub Release with flash_parts.')
      }
      const name = localFile.name.toLowerCase()
      if (!name.endsWith('.bin')) {
        throw new Error('Firmware file must be a .bin image.')
      }
      // Local ESP32: only accept merged factory images written at 0x0.
      if (!name.includes('factory')) {
        throw new Error(
          'ESP32-S3 USB flash needs bootloader+partitions+app. Pick a .factory.bin (merged), '
            + 'or use a GitHub Release that includes flash_parts.json. '
            + 'Do not flash the OTA app .bin alone at 0x0.',
        )
      }
      const buf = await localFile.arrayBuffer()
      return {
        parts: [{ data: new Uint8Array(buf), address: 0x0, label: localFile.name }],
        defaults: { flashOffset: 0x0 },
      }
    }
    if (!selectedTag) {
      throw new Error('Select a GitHub Release first.')
    }
    setStatus(`Resolving ESP32 flash parts for ${selectedTag}…`)
    const map = await fetchFirmwareFlashParts(selectedTag, deviceType)
    if (map.error || !map.parts?.length) {
      throw new Error(
        map.message ??
          map.error ??
          'ESP32 release is missing flash_parts (bootloader/partitions/boot_app0/app). Publish a new PoolMan release or use PlatformIO.',
      )
    }
    const parts: FlashPart[] = []
    for (const part of map.parts) {
      setStatus(`Downloading ${part.name} @ ${part.offset}…`)
      const res = await fetchFirmwareReleaseAsset(selectedTag, deviceType, part.name)
      if (!res.data) {
        throw new Error(res.message ?? res.error ?? `Failed to download ${part.name}`)
      }
      parts.push({
        data: res.data,
        address: parseFlashOffset(part.offset, 0),
        label: part.name,
      })
    }
    return {
      parts,
      // Always keep image flash params for ESP32 multipart — flash_parts.json may still
      // advertise qio from PlatformIO board settings even though the .bin headers are DIO.
      defaults: preserveEsp32ImageFlashParams({
        baudrate: typeof map.baudrate === 'number' ? map.baudrate : undefined,
      }),
    }
  }

  async function loadSingleFirmware(): Promise<Uint8Array> {
    if (source === 'local') {
      if (!localFile) {
        throw new Error('Choose a local .bin file first.')
      }
      if (!localFile.name.toLowerCase().endsWith('.bin')) {
        throw new Error('Firmware file must be a .bin image.')
      }
      const buf = await localFile.arrayBuffer()
      return new Uint8Array(buf)
    }
    if (!selectedTag) {
      throw new Error('Select a GitHub Release first.')
    }
    setStatus(`Downloading ${selectedTag} (${deviceType})…`)
    const res = await fetchFirmwareReleaseBin(selectedTag, deviceType)
    if (!res.data) {
      throw new Error(res.message ?? res.error ?? 'Download failed')
    }
    return res.data
  }

  async function onRequestNewPort() {
    if (!support.supported || busy) return
    setError(null)
    try {
      const port = await requestSerialPort()
      const listed = await listGrantedSerialPorts()
      const match = listed.find((p) => p.port === port)
      setSerialPorts(listed)
      setSelectedPortKey(match?.key ?? listed[0]?.key ?? '')
      setStatus(
        match
          ? `Authorized ${match.label}. Ready to flash.`
          : 'USB serial port authorized. Ready to flash.',
      )
    } catch (err) {
      if (err instanceof DOMException && err.name === 'NotFoundError') {
        setError('No serial port selected.')
        return
      }
      setError(err instanceof Error ? err.message : String(err))
    }
  }

  async function onPortSelectChange(value: string) {
    if (value === PORT_REQUEST_NEW) {
      await onRequestNewPort()
      return
    }
    setSelectedPortKey(value)
  }

  async function onFlash() {
    if (!support.supported || busy) return
    setBusy(true)
    setError(null)
    setStatus(null)
    setClaimUrl(null)
    setIssuedToken(null)
    setRegMsg(null)
    setLog([])
    setPhase('idle')
    setPercent(0)
    setChip(null)

    const ac = new AbortController()
    abortRef.current = ac

    try {
      const multipart = usesEsp32Multipart(flashDefaults, deviceType)
      const baseDefaults = multipart ? ESP32S3_FLASH_DEFAULTS : NODEMCU_FLASH_DEFAULTS
      let mergedDefaults: FlashDefaults = {
        ...baseDefaults,
        ...toFlashDefaults(flashDefaults),
      }

      let parts: FlashPart[] | undefined
      let firmware: Uint8Array | undefined
      if (multipart) {
        const loaded = await loadEsp32FlashParts()
        parts = loaded.parts
        mergedDefaults = {
          ...mergedDefaults,
          ...preserveEsp32ImageFlashParams(loaded.defaults),
        }
      } else {
        firmware = await loadSingleFirmware()
        if (firmware.byteLength < 1024) {
          throw new Error('Firmware image looks too small — check the .bin file.')
        }
      }

      let port = serialPorts.find((p) => p.key === selectedPortKey)?.port
      if (!port) {
        // No authorized port yet — browser picker (also adds it to the dropdown afterward).
        port = await requestSerialPort()
        await refreshSerialPorts()
      }
      await flashFirmware({
        firmware,
        parts,
        port,
        eraseAll,
        defaults: mergedDefaults,
        signal: ac.signal,
        onProgress: (p) => {
          if (!mountedRef.current) return
          setPhase(p.phase)
          setPercent(p.percent)
          setChip(p.chip)
          setStatus(p.message)
          if (p.logLine) {
            setLog((prev) => [...prev.slice(-40), p.logLine!])
          }
        },
      })
      if (mountedRef.current) {
        setStatus('Flash succeeded. Register the serial and issue a claim QR / device token next.')
        void refreshSerialPorts(selectedPortKey)
      }
    } catch (err) {
      if (!mountedRef.current) return
      if (err instanceof DOMException && err.name === 'AbortError') {
        setError('Flash cancelled.')
        setPhase('error')
        return
      }
      setError(err instanceof Error ? err.message : String(err))
      setPhase('error')
      void refreshSerialPorts()
    } finally {
      abortRef.current = null
      if (mountedRef.current) setBusy(false)
    }
  }

  async function pushFactoryNvs(identity: FactoryIdentityWrite): Promise<string> {
    const ports = await listGrantedSerialPorts()
    setSerialPorts(ports)
    const portPickOpts = {
      preferUartBridge: deviceType === 'lynx_poolman' || usesEsp32Multipart(flashDefaults, deviceType),
    }
    let listed = await pickResponsiveFactoryPort(ports, selectedPortKey, portPickOpts)
    if (!listed) {
      try {
        const port = await requestSerialPort()
        const refreshed = await listGrantedSerialPorts()
        setSerialPorts(refreshed)
        listed =
          (await pickResponsiveFactoryPort(refreshed, selectedPortKey, portPickOpts)) ??
          refreshed.find((p) => p.port === port) ??
          pickFactorySerialPort(refreshed, selectedPortKey, portPickOpts)
      } catch {
        listed = null
      }
    }
    if (!listed) {
      return 'Select a USB serial port (prefer Espressif USB CDC if shown), then retry Write factory NVS.'
    }
    setRegMsg(`Writing factory identity via ${listed.label}…`)
    const write = await writeFactoryIdentity(listed.port, identity, {
      portLabel: listed.label,
    })
    if (write.responseLine) {
      setLog((prev) => [...prev.slice(-40), write.responseLine!])
    } else if (write.rawTail) {
      setLog((prev) => [...prev.slice(-40), write.rawTail!])
    }
    if (write.ok) {
      return `Claim QR written to device factory NVS (FACTORY_OK via ${listed.label}).`
    }
    return `Factory NVS write failed on ${listed.label}: ${write.error ?? 'unknown'}`
  }

  async function onRegister(e: FormEvent) {
    e.preventDefault()
    setRegBusy(true)
    setRegMsg(null)
    setClaimUrl(null)
    setIssuedToken(null)
    setRegDeviceSerial(null)
    setFactorySetLine(null)
    setFactoryIdentity(null)
    try {
      const res = await registerDevice({
        serial: regSerial.trim() || undefined,
        device_type: deviceType,
        hw_revision: hwRevision,
        notes: 'USB Web Serial flash',
      })
      if (res.error || !res.device_id) {
        setRegMsg(res.message ?? res.error ?? 'Register failed')
        return
      }
      setRegDeviceId(res.device_id)
      setRegDeviceSerial(res.serial ?? regSerial)
      setRegSerial(res.serial ?? regSerial)
      const qrPayload = res.claim?.qr_payload ?? null
      setClaimUrl(qrPayload)
      let msg = `Registered ${res.serial} as ${res.display_name ?? res.serial} (${res.device_type ?? deviceType}, ${res.status}).`

      const needsFactoryNvs =
        deviceType === 'lynx_poolman' || usesEsp32Multipart(flashDefaults, deviceType)
      if (needsFactoryNvs && (qrPayload || res.serial || res.device_id)) {
        const identity: FactoryIdentityWrite = {
          serial: res.serial ?? undefined,
          deviceId: res.device_id,
          qrPayload: qrPayload ?? undefined,
          displayName: res.display_name ?? undefined,
        }
        setFactoryIdentity(identity)
        const line = encodeFactorySetLine(identity)
        setFactorySetLine(line)
        setRegMsg(`${msg} Writing factory identity to device NVS…`)
        msg += ` ${await pushFactoryNvs(identity)}`
        if (!msg.includes('FACTORY_OK')) {
          msg +=
            ' If silent: flash firmware v0.1.18+ (UART0/CP210x factory console), or use native Espressif USB, then click Write factory NVS. Paste line below works on a port that answers FACTORY_GET.'
        }
      } else {
        msg += ' Share the claim QR with the owner.'
      }
      setRegMsg(msg)
    } finally {
      setRegBusy(false)
    }
  }

  async function onRetryFactoryNvs() {
    if (!factoryIdentity) return
    setRegBusy(true)
    try {
      const result = await pushFactoryNvs(factoryIdentity)
      setRegMsg(result)
    } finally {
      setRegBusy(false)
    }
  }

  async function onIssueToken() {
    if (!regDeviceId) return
    setRegBusy(true)
    setRegMsg(null)
    try {
      const res = await issueDeviceToken(regDeviceId)
      if (res.error || !res.device_token) {
        setRegMsg(res.message ?? res.error ?? 'Issue token failed')
        return
      }
      setIssuedToken(res.device_token)
      setRegMsg(
        deviceType === 'lynx_poolman'
          ? 'Device token minted once — provision over Bluetooth from the iPhone app (token stays in memory only).'
          : 'Device token minted once — use SoftAP handoff below immediately (token stays in memory only).',
      )
    } finally {
      setRegBusy(false)
    }
  }

  return (
    <section className="page">
      <h1>USB flash</h1>
      <p className="lede">
        Flash Lynx Devices firmware over USB from this browser (Web Serial +{' '}
        <code>esptool-js</code>). Chrome or Edge on HTTPS only — Safari is not supported.
        Choose a <code>device_type</code> to pull the matching GitHub firmware repo.
        ESP32-S3 (PoolMan) uses a <strong>multi-part</strong> write (bootloader + partitions +
        boot_app0 + app @ <code>0x10000</code>) — same layout as PlatformIO. Flash
        mode/freq/size stay <code>keep</code> so the bootloader header is not rewritten.
        Never flash the OTA app <code>.bin</code> alone at <code>0x0</code>.
      </p>

      {!support.supported ? (
        <div className="flash-unsupported" role="alert">
          <p className="form-error">{support.reason}</p>
          <p className="muted-note">
            After flashing on a supported workstation, continue with{' '}
            <Link to="/admin/inventory">inventory</Link> register + claim QR, or OTA from{' '}
            <Link to="/admin/ota">OTA targets</Link>.
          </p>
        </div>
      ) : null}

      {loadError ? (
        <p className="form-error">Could not list releases: {loadError}</p>
      ) : null}

      <div className="flash-panel">
        <h2 className="subhead">Firmware repositories</h2>
        <p className="muted-note">
          Ace Host searches these GitHub repos for Release <code>.bin</code> assets (mapped per{' '}
          <code>device_type</code>). Add or remove entries; the list is stored in Ace Host{' '}
          <code>app_settings</code>.
        </p>
        {repositories.length === 0 ? (
          <p className="muted-note">No repositories configured — add one below or restore defaults.</p>
        ) : (
          <ul className="flash-repo-list">
            {repositories.map((r) => (
              <li key={r.device_type} className="flash-repo-row">
                <button
                  type="button"
                  className={
                    r.device_type === deviceType ? 'flash-repo-item active' : 'flash-repo-item'
                  }
                  disabled={busy || repoBusy}
                  onClick={() => onDeviceTypeChange(r.device_type)}
                >
                  <FlashRepoLabel deviceType={r.device_type} label={r.label} builtin={r.builtin} />
                  <a
                    href={r.html_url}
                    target="_blank"
                    rel="noreferrer"
                    onClick={(e) => e.stopPropagation()}
                  >
                    {r.full_name}
                  </a>
                  <span className="muted-note">
                    {(r.releases?.length ?? 0)} release{(r.releases?.length ?? 0) === 1 ? '' : 's'}
                    {r.warning ? ' · warning' : ''} · prefix <code>{r.bin_prefix}*</code>
                  </span>
                </button>
                <button
                  type="button"
                  className="btn-secondary flash-repo-remove"
                  disabled={busy || repoBusy}
                  onClick={() => void onRemoveRepository(r.device_type)}
                >
                  Remove
                </button>
              </li>
            ))}
          </ul>
        )}

        <form className="auth-form flash-repo-add" onSubmit={(e) => void onAddRepository(e)}>
          <h3 className="subhead">Add repository</h3>
          <label>
            Device type
            <input
              type="text"
              value={newDeviceType}
              onChange={(e) => setNewDeviceType(e.target.value.toLowerCase())}
              placeholder="lynx_poolman or lynx_green_thumb"
              disabled={repoBusy || busy}
              required
            />
          </label>
          <label>
            Label (optional)
            <input
              type="text"
              value={newLabel}
              onChange={(e) => setNewLabel(e.target.value)}
              placeholder="Lynx PoolMan / Lynx Green Thumb"
              disabled={repoBusy || busy}
            />
          </label>
          <label>
            GitHub owner/repo
            <input
              type="text"
              value={newFullName}
              onChange={(e) => setNewFullName(e.target.value)}
              placeholder="Typhooneight/Lynx-LED-2026-Firmware"
              disabled={repoBusy || busy}
              required
            />
          </label>
          <label>
            Bin asset prefix
            <input
              type="text"
              value={newBinPrefix}
              onChange={(e) => setNewBinPrefix(e.target.value)}
              placeholder="lynx-led-esp8266-"
              disabled={repoBusy || busy}
              required
            />
          </label>
          <label>
            HW revision (optional)
            <input
              type="text"
              value={newHwRevision}
              onChange={(e) => setNewHwRevision(e.target.value)}
              placeholder="esp8266-pwm-v1"
              disabled={repoBusy || busy}
            />
          </label>
          <label>
            Chip defaults
            <select
              value={newChip}
              onChange={(e) => setNewChip(e.target.value)}
              disabled={repoBusy || busy}
            >
              <option value="ESP8266">ESP8266</option>
              <option value="ESP32-S3">ESP32-S3</option>
            </select>
          </label>
          <div className="control-actions">
            <button type="submit" className="btn-primary" disabled={repoBusy || busy}>
              {repoBusy ? 'Saving…' : 'Add repository'}
            </button>
            <button
              type="button"
              className="btn-secondary"
              disabled={repoBusy || busy}
              onClick={() => void onResetRepositories()}
            >
              Restore defaults
            </button>
          </div>
          {repoMsg ? <p className="status-line">{repoMsg}</p> : null}
        </form>
      </div>

      {releaseWarning ? <p className="muted-note flash-warning">{releaseWarning}</p> : null}

      {flashDefaults ? (
        <div className="flash-defaults muted-note">
          Defaults: {flashDefaults.chip} / {flashDefaults.board} · mode{' '}
          <code>{flashDefaults.flash_mode}</code> · size{' '}
          <code>{flashDefaults.flash_size}</code> · freq{' '}
          <code>{flashDefaults.flash_freq}</code> · app offset{' '}
          <code>{flashDefaults.flash_offset}</code> · layout{' '}
          <code>{flashDefaults.flash_layout ?? 'single'}</code> · baud{' '}
          <code>{flashDefaults.baudrate}</code>
          {repo ? (
            <>
              {' '}
              · repo <code>{repo}</code>
            </>
          ) : null}
          <br />
          {flashDefaults.boot_note}
        </div>
      ) : null}

      <div className="flash-panel">
        <h2 className="subhead">Serial port</h2>
        {support.supported ? (
          <>
            <label className="flash-field">
              Connected / authorized COM devices
              <select
                value={selectedPortKey || ''}
                onChange={(e) => void onPortSelectChange(e.target.value)}
                disabled={busy}
              >
                {serialPorts.length === 0 ? (
                  <option value="" disabled>
                    No authorized ports yet
                  </option>
                ) : null}
                {serialPorts.map((p) => (
                  <option key={p.key} value={p.key}>
                    {p.label}
                  </option>
                ))}
                <option value={PORT_REQUEST_NEW}>Add USB device… (browser picker)</option>
              </select>
            </label>
            <div className="control-actions">
              <button
                type="button"
                className="btn-secondary"
                disabled={busy}
                onClick={() => void onRequestNewPort()}
              >
                Add USB device…
              </button>
              <button
                type="button"
                className="btn-secondary"
                disabled={busy}
                onClick={() => void refreshSerialPorts()}
              >
                Refresh ports
              </button>
            </div>
            <p className="muted-note">
              Browsers only list ports this site has been granted. Use{' '}
              <strong>Add USB device…</strong> once per adapter; plug/unplug updates the list
              automatically. OS COM names (COM3 /ttyUSB0) are not exposed by Web Serial.
            </p>
          </>
        ) : (
          <p className="muted-note">Serial port list unavailable in this browser.</p>
        )}
      </div>

      <div className="flash-panel">
        <h2 className="subhead">Firmware source</h2>
        <label className="flash-field">
          Device type
          <select
            value={deviceType}
            onChange={(e) => onDeviceTypeChange(e.target.value)}
            disabled={busy || repositories.length === 0}
          >
            {repositories.length === 0 ? (
              <option value={deviceType}>{deviceType}</option>
            ) : (
              repositories.map((r) => (
                <option key={r.device_type} value={r.device_type}>
                  {r.label} ({r.device_type})
                </option>
              ))
            )}
          </select>
        </label>
        {selectedRepo ? (
          <p className="muted-note">
            Searching <code>{selectedRepo.full_name}</code> for{' '}
            <code>{selectedRepo.bin_prefix}*.bin</code>
          </p>
        ) : null}

        <div className="flash-source-tabs" role="tablist">
          <button
            type="button"
            className={source === 'release' ? 'btn-primary' : 'btn-secondary'}
            disabled={busy}
            onClick={() => setSource('release')}
          >
            GitHub Release
          </button>
          <button
            type="button"
            className={source === 'local' ? 'btn-primary' : 'btn-secondary'}
            disabled={busy}
            onClick={() => setSource('local')}
          >
            Local .bin
          </button>
        </div>

        {source === 'release' ? (
          <label className="flash-field">
            Release
            <select
              value={selectedTag}
              onChange={(e) => setSelectedTag(e.target.value)}
              disabled={busy || releases.length === 0}
            >
              {releases.length === 0 ? (
                <option value="">No published .bin releases yet</option>
              ) : (
                releases.map((r) => (
                  <option key={r.tag} value={r.tag}>
                    {r.tag}
                    {r.prerelease ? ' (pre)' : ''} — {r.bin.name}
                    {r.bin.size ? ` · ${Math.round(r.bin.size / 1024)} KB` : ''}
                  </option>
                ))
              )}
            </select>
          </label>
        ) : (
          <label className="flash-field">
            Local firmware image
            <input
              type="file"
              accept=".bin,application/octet-stream"
              disabled={busy}
              onChange={(e) => setLocalFile(e.target.files?.[0] ?? null)}
            />
          </label>
        )}

        <label className="ota-check">
          <input
            type="checkbox"
            checked={eraseAll}
            disabled={busy}
            onChange={(e) => setEraseAll(e.target.checked)}
          />
          Erase entire flash before write (slower; clears NVS / Wi‑Fi)
        </label>

        <div className="control-actions">
          <button
            type="button"
            className="btn-primary"
            disabled={!support.supported || busy}
            onClick={() => void onFlash()}
          >
            {busy ? phaseLabel(phase) + '…' : 'Connect & flash'}
          </button>
          {busy ? (
            <button
              type="button"
              className="btn-secondary"
              onClick={() => abortRef.current?.abort()}
            >
              Cancel
            </button>
          ) : null}
        </div>

        <div className="flash-progress" aria-live="polite">
          <div className="flash-progress-meta">
            <span>{phaseLabel(phase)}</span>
            <span>{percent}%</span>
          </div>
          <progress max={100} value={percent} />
          {chip ? (
            <p className="muted-note">
              Chip: <code>{chip}</code>
            </p>
          ) : null}
          {status ? <p className="status-line">{status}</p> : null}
          {error ? <p className="form-error">{error}</p> : null}
        </div>

        {log.length > 0 ? (
          <pre className="flash-log" aria-label="Flasher log">
            {log.join('\n')}
          </pre>
        ) : null}
      </div>

      {(phase === 'done' || claimUrl || regDeviceId) && (
        <div className="flash-next">
          <h2 className="subhead">Next: register &amp; claim</h2>
          <p className="muted-note">
            Register on Ace Host, then write serial + claim QR into durable factory NVS over USB.
            {deviceType === 'lynx_poolman'
              ? ' PoolMan: flash uses CP210x; factory console needs firmware v0.1.18+ on that UART (or native Espressif USB on older builds). SoftAP button is deferred ~2 min after boot so UART RX stays free. BLE handoff after claim.'
              : ' SoftAP handoff still applies after claim for legacy LED boards.'}
          </p>
          <form className="auth-form" onSubmit={(e) => void onRegister(e)}>
            <label>
              Serial (optional — auto-generated if blank)
              <input
                type="text"
                value={regSerial}
                onChange={(e) => setRegSerial(e.target.value.toUpperCase())}
                placeholder={serialPlaceholder(deviceType)}
                disabled={regBusy}
              />
            </label>
            <p className="muted-note">
              Registers as <code>{deviceType}</code> · hw <code>{hwRevision}</code>
            </p>
            <div className="control-actions">
              <button type="submit" className="btn-primary" disabled={regBusy}>
                {regBusy ? 'Working…' : 'Register device'}
              </button>
              {regDeviceId ? (
                <button
                  type="button"
                  className="btn-secondary"
                  disabled={regBusy}
                  onClick={() => void onIssueToken()}
                >
                  Issue device token
                </button>
              ) : null}
              {factoryIdentity ? (
                <button
                  type="button"
                  className="btn-secondary"
                  disabled={regBusy}
                  onClick={() => void onRetryFactoryNvs()}
                >
                  Write factory NVS
                </button>
              ) : null}
              <Link className="btn-secondary" to="/admin/inventory">
                Open inventory
              </Link>
            </div>
          </form>
          {regMsg ? <p className="status-line">{regMsg}</p> : null}
          {factorySetLine ? (
            <p className="ota-url">
              Manual FACTORY_SET (newline-terminated; port must answer FACTORY_GET):{' '}
              <code>{factorySetLine}</code>
            </p>
          ) : null}
          {claimUrl ? (
            <p className="ota-url">
              Claim QR payload (app scan, not a web URL): <code>{claimUrl}</code>
            </p>
          ) : null}
          {issuedToken && regDeviceId && deviceType !== 'lynx_poolman' ? (
            <SoftApProvision
              heading="Lab SoftAP handoff"
              deviceId={regDeviceId}
              serial={(regDeviceSerial ?? regSerial) || 'LYNX'}
              deviceToken={issuedToken}
              onClearToken={() => setIssuedToken(null)}
            />
          ) : null}
          {issuedToken && deviceType === 'lynx_poolman' ? (
            <p className="muted-note">
              Token ready for BLE provision from the Lynx Devices iPhone app (not SoftAP).
            </p>
          ) : null}
        </div>
      )}

      <p className="muted-note ota-doc-hint">
        Docs: <code>docs/admin-usb-web-serial.md</code> · OTA remains{' '}
        <Link to="/admin/ota">Admin → OTA</Link> for in-field updates.
      </p>
    </section>
  )
}
