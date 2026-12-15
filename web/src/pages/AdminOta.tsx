import { useCallback, useEffect, useState, type FormEvent } from 'react'
import {
  deactivateOtaTarget,
  listFirmwareReleases,
  listInventory,
  listOtaTargets,
  nudgeOtaTarget,
  putOtaAuto,
  setOtaTarget,
  type FirmwareRelease,
  type InventoryDevice,
  type OtaAutoPolicy,
  type OtaTarget,
} from '../api/devices'
import { deviceFamilyVisual } from '../brand/assets'
import DeviceTypeBadge from '../components/DeviceTypeBadge'

function fmtTs(ms: number | null | undefined): string {
  if (!ms) return '—'
  try {
    return new Date(ms).toLocaleString()
  } catch {
    return String(ms)
  }
}

function versionFromTag(tag: string): string {
  return tag.replace(/^v/i, '')
}

/** Prefer newest non-prerelease; fall back to newest including prerelease. */
function pickLatestRelease(releases: FirmwareRelease[]): FirmwareRelease | null {
  if (releases.length === 0) return null
  const stable = releases.find((r) => !r.prerelease)
  return stable ?? releases[0]
}

function applyReleaseFields(
  release: FirmwareRelease,
  setters: {
    setReleaseTag: (v: string) => void
    setVersion: (v: string) => void
    setManifestUrl: (v: string) => void
    setArtifactUrl: (v: string) => void
    setMinHw: (v: string) => void
  },
): void {
  setters.setReleaseTag(release.tag)
  setters.setVersion(versionFromTag(release.tag))
  setters.setManifestUrl(release.manifest?.url ?? '')
  setters.setArtifactUrl(release.bin.url)
}

function TargetCard({
  title,
  target,
  busy,
  onNudge,
  onDeactivate,
}: {
  title: string
  target: OtaTarget
  busy: boolean
  onNudge: (id: string) => void
  onDeactivate: (id: string) => void
}) {
  const isHold = (target.mode ?? 'target') === 'hold'
  return (
    <div className="ota-card">
      <div className="ota-card-head">
        <strong>{title}</strong>
        <code>{isHold ? 'HOLD' : target.version}</code>
      </div>
      <p className="muted-note">
        {target.device_type ? (
          <>
            <DeviceTypeBadge deviceType={target.device_type} /> ·{' '}
            <code>{target.device_type}</code> ·{' '}
          </>
        ) : null}
        {target.device_serial ?? target.device_id ?? 'fleet'}
        {target.device_display_name ? ` · ${target.device_display_name}` : ''}
        {!isHold ? (
          <>
            {' '}
            · tag <code>{target.release_tag}</code>
          </>
        ) : null}
        {target.device_firmware_version ? ` · running ${target.device_firmware_version}` : ''} ·{' '}
        {fmtTs(target.set_at)}
      </p>
      {!isHold && target.artifact_url ? (
        <p className="ota-url">
          Binary: <a href={target.artifact_url}>{target.artifact_url}</a>
        </p>
      ) : null}
      <div className="control-actions">
        {!isHold ? (
          <button
            type="button"
            className="btn-secondary"
            disabled={busy}
            onClick={() => onNudge(target.id)}
          >
            Nudge
          </button>
        ) : null}
        <button
          type="button"
          className="btn-secondary"
          disabled={busy}
          onClick={() => onDeactivate(target.id)}
        >
          Deactivate
        </button>
      </div>
    </div>
  )
}

export default function AdminOta() {
  const [fleets, setFleets] = useState<OtaTarget[]>([])
  const [devicePins, setDevicePins] = useState<OtaTarget[]>([])
  const [devices, setDevices] = useState<InventoryDevice[]>([])
  const [releases, setReleases] = useState<FirmwareRelease[]>([])
  const [repo, setRepo] = useState('')
  const [auto, setAuto] = useState<OtaAutoPolicy | null>(null)
  const [releaseWarning, setReleaseWarning] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [status, setStatus] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [releasesLoading, setReleasesLoading] = useState(true)
  const [busy, setBusy] = useState(false)

  const [scope, setScope] = useState<'fleet' | 'device'>('fleet')
  const [mode, setMode] = useState<'target' | 'hold'>('target')
  const [deviceType, setDeviceType] = useState('lynx_led')
  const [deviceId, setDeviceId] = useState('')
  const [selectedTag, setSelectedTag] = useState('')
  const [releaseTag, setReleaseTag] = useState('')
  const [version, setVersion] = useState('')
  const [manifestUrl, setManifestUrl] = useState('')
  const [artifactUrl, setArtifactUrl] = useState('')
  const [sha256, setSha256] = useState('')
  const [minHw, setMinHw] = useState('')
  const [nudge, setNudge] = useState(false)
  const [showAdvanced, setShowAdvanced] = useState(false)

  const applySelected = useCallback((release: FirmwareRelease) => {
    setSelectedTag(release.tag)
    applyReleaseFields(release, {
      setReleaseTag,
      setVersion,
      setManifestUrl,
      setArtifactUrl,
      setMinHw,
    })
    setSha256('')
  }, [])

  const loadReleases = useCallback(async () => {
    setReleasesLoading(true)
    setReleaseWarning(null)
    try {
      const res = await listFirmwareReleases(deviceType)
      if (res.error) {
        setReleaseWarning(res.message ?? res.error)
        setReleases([])
        setRepo(res.repo || '')
        return
      }
      setRepo(res.repo)
      setReleases(res.releases)
      setReleaseWarning(res.warning ?? null)
      const latest = pickLatestRelease(res.releases)
      if (latest) {
        applySelected(latest)
      }
    } finally {
      setReleasesLoading(false)
    }
  }, [applySelected, deviceType])

  const refresh = useCallback(async () => {
    setError(null)
    const [otaRes, invRes] = await Promise.all([listOtaTargets(), listInventory()])
    if (otaRes.error) {
      setError(otaRes.message ?? otaRes.error)
      setFleets([])
      setDevicePins([])
      setAuto(null)
    } else {
      setFleets(otaRes.fleets)
      setDevicePins(otaRes.devices)
      setAuto(otaRes.auto ?? null)
    }
    if (!invRes.error) {
      setDevices(invRes.devices)
    }
    setLoading(false)
  }, [])

  useEffect(() => {
    void refresh()
  }, [refresh])

  useEffect(() => {
    void loadReleases()
  }, [loadReleases])

  function onSelectRelease(tag: string) {
    setSelectedTag(tag)
    const release = releases.find((r) => r.tag === tag)
    if (release) {
      applySelected(release)
    }
  }

  async function onSubmit(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    setStatus(null)
    try {
      const res = await setOtaTarget(
        mode === 'hold'
          ? {
              scope,
              mode: 'hold',
              device_id: scope === 'device' ? deviceId : undefined,
              device_type: scope === 'fleet' ? deviceType : undefined,
            }
          : {
              scope,
              mode: 'target',
              device_id: scope === 'device' ? deviceId : undefined,
              device_type: scope === 'fleet' ? deviceType : undefined,
              release_tag: releaseTag.trim(),
              version: version.trim() || undefined,
              manifest_url: manifestUrl.trim() || undefined,
              artifact_url: artifactUrl.trim() || undefined,
              sha256: sha256.trim() || undefined,
              min_hw: minHw.trim() || undefined,
              nudge,
            },
      )
      if (res.error) {
        setError(res.message ?? res.error)
        return
      }
      if (mode === 'hold') {
        setStatus('Hold saved — devices will skip auto OTA while Ace Host is reachable.')
      } else {
        const count = res.nudged?.length ?? 0
        setStatus(
          nudge
            ? `Force target saved. Enqueued ota_nudge for ${count} device${count === 1 ? '' : 's'}.`
            : 'Force target saved (nudge skipped — devices pick it up via ota/check).',
        )
      }
      await refresh()
    } finally {
      setBusy(false)
    }
  }

  async function onNudge(id: string) {
    setBusy(true)
    setError(null)
    setStatus(null)
    try {
      const res = await nudgeOtaTarget(id)
      if (res.error) {
        setError(res.message ?? res.error)
        return
      }
      const count = res.nudged?.length ?? 0
      setStatus(`Re-nudged ${count} device${count === 1 ? '' : 's'}.`)
    } finally {
      setBusy(false)
    }
  }

  async function onDeactivate(id: string) {
    setBusy(true)
    setError(null)
    setStatus(null)
    try {
      const res = await deactivateOtaTarget(id)
      if (res.error) {
        setError(res.message ?? res.error)
        return
      }
      setStatus('Target deactivated.')
      await refresh()
    } finally {
      setBusy(false)
    }
  }

  async function onToggleAuto(enabled: boolean) {
    setBusy(true)
    setError(null)
    setStatus(null)
    try {
      const res = await putOtaAuto({ enabled })
      if (res.error) {
        setError(res.message ?? res.error)
        return
      }
      setAuto(res.auto ?? null)
      setStatus(enabled ? 'Auto OTA enabled.' : 'Auto OTA disabled (devices see policy hold).')
    } finally {
      setBusy(false)
    }
  }

  const claimable = devices.filter(
    (d) => !['revoked', 'retired', 'pre_provisioned'].includes(d.status),
  )
  const selected = releases.find((r) => r.tag === selectedTag) ?? null
  const deviceTypes = Array.from(
    new Set([
      'lynx_led',
      'lynx_poolman',
      'lynx_green_thumb',
      ...devices.map((d) => d.device_type).filter(Boolean) as string[],
    ]),
  )

  return (
    <section className="page">
      <h1>OTA</h1>
      <p className="lede">
        Devices auto-check <code>GET /api/device/ota/check</code> and OTA from each product’s
        GitHub Releases (HTTPS + sha256) — PoolMan, Green Thumb, LED DRIVER, and any catalog type.
        Use this page to <strong>hold</strong> updates or <strong>force-pin</strong> a version.
        Routine updates do not need a nudge.
      </p>

      {loading ? <p className="muted-note">Loading…</p> : null}
      {error ? <p className="form-error">{error}</p> : null}
      {status ? <p className="status-line">{status}</p> : null}

      {auto ? (
        <div className="ota-card">
          <div className="ota-card-head">
            <strong>Auto GitHub check</strong>
            <code>{auto.enabled ? 'on' : 'off'}</code>
          </div>
          <p className="muted-note">
            Interval {Math.round(auto.min_interval_ms / 3600000)}h · GitHub cache{' '}
            {Math.round(auto.github_cache_ttl_ms / 60000)}m
            {auto.allow_prerelease ? ' · prereleases allowed' : ' · stable preferred'}
          </p>
          <div className="control-actions">
            <button
              type="button"
              className="btn-secondary"
              disabled={busy || auto.enabled}
              onClick={() => void onToggleAuto(true)}
            >
              Enable auto
            </button>
            <button
              type="button"
              className="btn-secondary"
              disabled={busy || !auto.enabled}
              onClick={() => void onToggleAuto(false)}
            >
              Disable (hold all)
            </button>
          </div>
        </div>
      ) : null}

      <div className="ota-current">
        <h2 className="subhead">Active pins / holds</h2>
        {fleets.length === 0 && devicePins.length === 0 ? (
          <p className="muted-note">
            No active pins or holds — devices follow auto GitHub latest for their{' '}
            <code>device_type</code>.
          </p>
        ) : null}

        {fleets.map((f) => (
          <TargetCard
            key={f.id}
            title={`Fleet${(f.mode ?? '') === 'hold' ? ' hold' : ' pin'}`}
            target={f}
            busy={busy}
            onNudge={(id) => void onNudge(id)}
            onDeactivate={(id) => void onDeactivate(id)}
          />
        ))}

        {devicePins.map((pin) => (
          <TargetCard
            key={pin.id}
            title={`Device${(pin.mode ?? '') === 'hold' ? ' hold' : ' pin'}`}
            target={pin}
            busy={busy}
            onNudge={(id) => void onNudge(id)}
            onDeactivate={(id) => void onDeactivate(id)}
          />
        ))}
      </div>

      <form className="auth-form ota-form" onSubmit={(e) => void onSubmit(e)}>
        <h2 className="subhead">Set pin / hold</h2>

        <label>
          Mode
          <select
            value={mode}
            onChange={(e) => setMode(e.target.value === 'hold' ? 'hold' : 'target')}
          >
            <option value="target">Force target (pin)</option>
            <option value="hold">Hold (suppress auto OTA)</option>
          </select>
        </label>

        <label>
          Scope
          <select
            value={scope}
            onChange={(e) => setScope(e.target.value === 'device' ? 'device' : 'fleet')}
          >
            <option value="fleet">Fleet (per device_type)</option>
            <option value="device">Per-device</option>
          </select>
        </label>

        {scope === 'fleet' ? (
          <label>
            Device type
            <select value={deviceType} onChange={(e) => setDeviceType(e.target.value)}>
              {deviceTypes.map((t) => (
                <option key={t} value={t}>
                  {deviceFamilyVisual(t).productName} ({t})
                </option>
              ))}
            </select>
          </label>
        ) : (
          <label>
            Device
            <select
              value={deviceId}
              onChange={(e) => setDeviceId(e.target.value)}
              required
            >
              <option value="">Select device…</option>
              {claimable.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.display_name ? `${d.display_name} (${d.serial})` : d.serial} —{' '}
                  {d.device_type ?? 'lynx_led'} · {d.status}
                  {d.firmware_version ? ` · fw ${d.firmware_version}` : ''}
                </option>
              ))}
            </select>
          </label>
        )}

        {mode === 'target' ? (
          <>
            <label>
              Firmware version (from GitHub)
              <select
                value={selectedTag}
                onChange={(e) => onSelectRelease(e.target.value)}
                disabled={releasesLoading || releases.length === 0}
                required={releases.length > 0}
              >
                {releasesLoading ? (
                  <option value="">Scanning GitHub releases…</option>
                ) : releases.length === 0 ? (
                  <option value="">No matching .bin releases found</option>
                ) : (
                  releases.map((r) => (
                    <option key={r.tag} value={r.tag}>
                      {r.tag}
                      {r.prerelease ? ' (pre)' : ''}
                      {r.bin?.name ? ` — ${r.bin.name}` : ''}
                      {r.published_at
                        ? ` · ${new Date(r.published_at).toLocaleDateString()}`
                        : ''}
                    </option>
                  ))
                )}
              </select>
            </label>

            <div className="control-actions">
              <button
                type="button"
                className="btn-secondary"
                disabled={releasesLoading || busy}
                onClick={() => void loadReleases()}
              >
                {releasesLoading ? 'Scanning…' : `Rescan ${repo || 'GitHub'}`}
              </button>
              {selected ? (
                <span className="muted-note">
                  Pick: <code>{selected.tag}</code>
                  {selected.manifest ? ' · manifest found' : ' · no manifest.json'}
                </span>
              ) : null}
            </div>

            {releaseWarning ? <p className="form-error">{releaseWarning}</p> : null}

            <label className="ota-check">
              <input
                type="checkbox"
                checked={showAdvanced}
                onChange={(e) => setShowAdvanced(e.target.checked)}
              />
              Show advanced fields (URLs / sha256)
            </label>

            {showAdvanced || releases.length === 0 ? (
              <>
                <label>
                  Release tag
                  <input
                    type="text"
                    value={releaseTag}
                    onChange={(e) => setReleaseTag(e.target.value)}
                    placeholder="v1.2.3"
                    required
                  />
                </label>
                <label>
                  Version
                  <input
                    type="text"
                    value={version}
                    onChange={(e) => setVersion(e.target.value)}
                    placeholder="1.2.3"
                  />
                </label>
                <label>
                  Manifest URL
                  <input
                    type="url"
                    value={manifestUrl}
                    onChange={(e) => setManifestUrl(e.target.value)}
                  />
                </label>
                <label>
                  Artifact URL
                  <input
                    type="url"
                    value={artifactUrl}
                    onChange={(e) => setArtifactUrl(e.target.value)}
                  />
                </label>
                <label>
                  SHA-256
                  <input
                    type="text"
                    value={sha256}
                    onChange={(e) => setSha256(e.target.value)}
                    pattern="[a-fA-F0-9]{64}"
                  />
                </label>
                <label>
                  Min hardware
                  <input
                    type="text"
                    value={minHw}
                    onChange={(e) => setMinHw(e.target.value)}
                  />
                </label>
              </>
            ) : (
              <dl className="kv-list">
                <div>
                  <dt>Release tag</dt>
                  <dd>
                    <code>{releaseTag || '—'}</code>
                  </dd>
                </div>
                <div>
                  <dt>Version</dt>
                  <dd>
                    <code>{version || '—'}</code>
                  </dd>
                </div>
              </dl>
            )}

            <label className="ota-check">
              <input
                type="checkbox"
                checked={nudge}
                onChange={(e) => setNudge(e.target.checked)}
              />
              Also enqueue <code>ota_nudge</code> now (optional — devices poll{' '}
              <code>ota/check</code> by default)
            </label>
          </>
        ) : (
          <p className="muted-note">
            Hold suppresses auto GitHub OTA for this scope while Ace Host is reachable. Clear
            with Deactivate.
          </p>
        )}

        <button type="submit" className="btn-primary" disabled={busy}>
          {busy ? 'Saving…' : mode === 'hold' ? 'Save hold' : 'Save force target'}
        </button>
      </form>

      <p className="muted-note ota-doc-hint">
        Contract: <code>docs/ota-github-releases.md</code> — device{' '}
        <code>GET /api/device/ota/check</code> returns{' '}
        <code>policy: auto|hold|force</code> + <code>target</code> + <code>check_after_s</code>.
        Private repos need <code>firmware.github_token</code> in <code>config.local.php</code>.
      </p>
    </section>
  )
}
