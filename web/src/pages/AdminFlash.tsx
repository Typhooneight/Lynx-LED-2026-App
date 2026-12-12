import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import {
  fetchFirmwareReleaseBin,
  issueDeviceToken,
  listFirmwareReleases,
  registerDevice,
  type FirmwareFlashDefaults,
  type FirmwareRelease,
  type FirmwareRepository,
} from '../api/devices'
import SoftApProvision from '../components/SoftApProvision'
import {
  ESP32S3_FLASH_DEFAULTS,
  flashFirmware,
  NODEMCU_FLASH_DEFAULTS,
  type FlashDefaults,
  type FlashPhase,
} from '../flash/espFlash'
import {
  checkWebSerialSupport,
  listGrantedSerialPorts,
  requestSerialPort,
  subscribeSerialPortChanges,
  type ListedSerialPort,
} from '../flash/webSerialSupport'

const PORT_REQUEST_NEW = '__request_new__'

type SourceMode = 'release' | 'local'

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
  const offset = Number.parseInt(api.flash_offset, 16)
  return {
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
    flashOffset: Number.isFinite(offset) ? offset : 0x0,
    baudrate: typeof api.baudrate === 'number' ? api.baudrate : undefined,
  }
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

  const selectedRepo = useMemo(
    () => repositories.find((r) => r.device_type === deviceType) ?? null,
    [repositories, deviceType],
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
      const repos = res.repositories ?? []
      setRepositories(repos)
      const initialType =
        repos.find((r) => r.device_type === res.device_type)?.device_type ??
        repos[0]?.device_type ??
        'lynx_led'
      const active = repos.find((r) => r.device_type === initialType) ?? null
      setDeviceType(initialType)
      setRepo(active?.full_name ?? res.repo)
      setFlashDefaults(active?.flash_defaults ?? res.flash_defaults)
      setHwRevision(active?.hw_revision ?? 'esp8266-pwm-v1')
      setReleases(active?.releases ?? res.releases)
      setReleaseWarning(active?.warning ?? res.warning ?? null)
      if ((active?.releases ?? res.releases).length > 0) {
        setSelectedTag((active?.releases ?? res.releases)[0].tag)
        setSource('release')
      } else {
        setSource('local')
        setSelectedTag('')
      }
    })
    return () => {
      cancelled = true
    }
  }, [])

  function onDeviceTypeChange(next: string) {
    setDeviceType(next)
    const active = repositories.find((r) => r.device_type === next) ?? null
    setRepo(active?.full_name ?? '')
    setFlashDefaults(active?.flash_defaults ?? null)
    setHwRevision(active?.hw_revision ?? 'esp8266-pwm-v1')
    setReleases(active?.releases ?? [])
    setReleaseWarning(active?.warning ?? null)
    setLocalFile(null)
    if (active && active.releases.length > 0) {
      setSelectedTag(active.releases[0].tag)
      setSource('release')
    } else {
      setSelectedTag('')
      setSource('local')
    }
  }

  async function loadFirmwareBytes(): Promise<Uint8Array> {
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
      const firmware = await loadFirmwareBytes()
      if (firmware.byteLength < 1024) {
        throw new Error('Firmware image looks too small — check the .bin file.')
      }
      let port = serialPorts.find((p) => p.key === selectedPortKey)?.port
      if (!port) {
        // No authorized port yet — browser picker (also adds it to the dropdown afterward).
        port = await requestSerialPort()
        await refreshSerialPorts()
      }
      const baseDefaults =
        deviceType === 'lynx_poolman' ? ESP32S3_FLASH_DEFAULTS : NODEMCU_FLASH_DEFAULTS
      await flashFirmware({
        firmware,
        port,
        eraseAll,
        defaults: { ...baseDefaults, ...toFlashDefaults(flashDefaults) },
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

  async function onRegister(e: FormEvent) {
    e.preventDefault()
    setRegBusy(true)
    setRegMsg(null)
    setClaimUrl(null)
    setIssuedToken(null)
    setRegDeviceSerial(null)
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
      setClaimUrl(res.claim?.qr_url ?? null)
      setRegMsg(
        `Registered ${res.serial} (${res.device_type ?? deviceType}, ${res.status}). Share the claim QR with the owner.`,
      )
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

      {repositories.length > 0 ? (
        <div className="flash-panel">
          <h2 className="subhead">Firmware repositories</h2>
          <p className="muted-note">
            Ace Host searches these GitHub repos for Release <code>.bin</code> assets (mapped per{' '}
            <code>device_type</code>; same mapping unblocks per-type OTA later).
          </p>
          <ul className="flash-repo-list">
            {repositories.map((r) => (
              <li key={r.device_type}>
                <button
                  type="button"
                  className={
                    r.device_type === deviceType ? 'flash-repo-item active' : 'flash-repo-item'
                  }
                  disabled={busy}
                  onClick={() => onDeviceTypeChange(r.device_type)}
                >
                  <span className="flash-repo-type">
                    <code>{r.device_type}</code> · {r.label}
                  </span>
                  <a
                    href={r.html_url}
                    target="_blank"
                    rel="noreferrer"
                    onClick={(e) => e.stopPropagation()}
                  >
                    {r.full_name}
                  </a>
                  <span className="muted-note">
                    {r.releases.length} release{r.releases.length === 1 ? '' : 's'}
                    {r.warning ? ' · warning' : ''}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </div>
      ) : null}

      {releaseWarning ? <p className="muted-note flash-warning">{releaseWarning}</p> : null}

      {flashDefaults ? (
        <div className="flash-defaults muted-note">
          Defaults: {flashDefaults.chip} / {flashDefaults.board} · mode{' '}
          <code>{flashDefaults.flash_mode}</code> · size{' '}
          <code>{flashDefaults.flash_size}</code> · freq{' '}
          <code>{flashDefaults.flash_freq}</code> · offset{' '}
          <code>{flashDefaults.flash_offset}</code> · baud{' '}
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
            USB flash does not invent a new provisioning protocol. Use the existing admin register
            + claim QR (or issue a lab device token).{' '}
            {deviceType === 'lynx_poolman'
              ? 'PoolMan uses Bluetooth LE handoff after claim.'
              : 'SoftAP handoff still applies after claim for legacy LED boards.'}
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
              <Link className="btn-secondary" to="/admin/inventory">
                Open inventory
              </Link>
            </div>
          </form>
          {regMsg ? <p className="status-line">{regMsg}</p> : null}
          {claimUrl ? (
            <p className="ota-url">
              Claim QR URL:{' '}
              <a href={claimUrl} target="_blank" rel="noreferrer">
                {claimUrl}
              </a>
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
