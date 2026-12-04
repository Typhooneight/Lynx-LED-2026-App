import { useCallback, useEffect, useState, type FormEvent } from 'react'
import {
  deactivateOtaTarget,
  listInventory,
  listOtaTargets,
  nudgeOtaTarget,
  setOtaTarget,
  type InventoryDevice,
  type OtaTarget,
} from '../api/devices'

function fmtTs(ms: number | null | undefined): string {
  if (!ms) return '—'
  try {
    return new Date(ms).toLocaleString()
  } catch {
    return String(ms)
  }
}

export default function AdminOta() {
  const [fleet, setFleet] = useState<OtaTarget | null>(null)
  const [devicePins, setDevicePins] = useState<OtaTarget[]>([])
  const [devices, setDevices] = useState<InventoryDevice[]>([])
  const [error, setError] = useState<string | null>(null)
  const [status, setStatus] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)

  const [scope, setScope] = useState<'fleet' | 'device'>('fleet')
  const [deviceId, setDeviceId] = useState('')
  const [releaseTag, setReleaseTag] = useState('')
  const [version, setVersion] = useState('')
  const [manifestUrl, setManifestUrl] = useState('')
  const [artifactUrl, setArtifactUrl] = useState('')
  const [sha256, setSha256] = useState('')
  const [minHw, setMinHw] = useState('')
  const [nudge, setNudge] = useState(true)

  const refresh = useCallback(async () => {
    setError(null)
    const [otaRes, invRes] = await Promise.all([listOtaTargets(), listInventory()])
    if (otaRes.error) {
      setError(otaRes.message ?? otaRes.error)
      setFleet(null)
      setDevicePins([])
    } else {
      setFleet(otaRes.fleet)
      setDevicePins(otaRes.devices)
    }
    if (!invRes.error) {
      setDevices(invRes.devices)
    }
    setLoading(false)
  }, [])

  useEffect(() => {
    void refresh()
  }, [refresh])

  async function onSubmit(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    setStatus(null)
    try {
      const res = await setOtaTarget({
        scope,
        device_id: scope === 'device' ? deviceId : undefined,
        release_tag: releaseTag.trim(),
        version: version.trim() || undefined,
        manifest_url: manifestUrl.trim() || undefined,
        artifact_url: artifactUrl.trim() || undefined,
        sha256: sha256.trim() || undefined,
        min_hw: minHw.trim() || undefined,
        nudge,
      })
      if (res.error) {
        setError(res.message ?? res.error)
        return
      }
      const count = res.nudged?.length ?? 0
      setStatus(
        nudge
          ? `Target saved. Enqueued ota_nudge for ${count} device${count === 1 ? '' : 's'}.`
          : 'Target saved (nudge skipped).',
      )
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

  const claimable = devices.filter(
    (d) => !['revoked', 'retired', 'pre_provisioned'].includes(d.status),
  )

  return (
    <section className="page">
      <h1>OTA targets</h1>
      <p className="lede">
        Point the fleet or a single device at a GitHub Release (
        <code>.bin</code> + <code>manifest.json</code>). Setting a target enqueues{' '}
        <code>ota_nudge</code> unless you uncheck nudge.
      </p>

      {loading ? <p className="muted-note">Loading…</p> : null}
      {error ? <p className="form-error">{error}</p> : null}
      {status ? <p className="status-line">{status}</p> : null}

      <div className="ota-current">
        <h2 className="subhead">Active targets</h2>
        {!fleet && devicePins.length === 0 ? (
          <p className="muted-note">No active fleet or device pins.</p>
        ) : null}

        {fleet ? (
          <div className="ota-card">
            <div className="ota-card-head">
              <strong>Fleet</strong>
              <code>{fleet.version}</code>
            </div>
            <p className="muted-note">
              Tag <code>{fleet.release_tag}</code>
              {fleet.set_by_email ? ` · set by ${fleet.set_by_email}` : ''} ·{' '}
              {fmtTs(fleet.set_at)}
            </p>
            {fleet.manifest_url ? (
              <p className="ota-url">
                Manifest: <a href={fleet.manifest_url}>{fleet.manifest_url}</a>
              </p>
            ) : null}
            {fleet.artifact_url ? (
              <p className="ota-url">
                Binary: <a href={fleet.artifact_url}>{fleet.artifact_url}</a>
              </p>
            ) : null}
            <div className="control-actions">
              <button
                type="button"
                className="btn-secondary"
                disabled={busy}
                onClick={() => void onNudge(fleet.id)}
              >
                Nudge fleet
              </button>
              <button
                type="button"
                className="btn-secondary"
                disabled={busy}
                onClick={() => void onDeactivate(fleet.id)}
              >
                Deactivate
              </button>
            </div>
          </div>
        ) : null}

        {devicePins.map((pin) => (
          <div className="ota-card" key={pin.id}>
            <div className="ota-card-head">
              <strong>Device pin</strong>
              <code>{pin.version}</code>
            </div>
            <p className="muted-note">
              {pin.device_serial ?? pin.device_id}
              {pin.device_display_name ? ` · ${pin.device_display_name}` : ''} · tag{' '}
              <code>{pin.release_tag}</code> · running{' '}
              {pin.device_firmware_version ?? '—'} · {fmtTs(pin.set_at)}
            </p>
            {pin.artifact_url ? (
              <p className="ota-url">
                Binary: <a href={pin.artifact_url}>{pin.artifact_url}</a>
              </p>
            ) : null}
            <div className="control-actions">
              <button
                type="button"
                className="btn-secondary"
                disabled={busy}
                onClick={() => void onNudge(pin.id)}
              >
                Nudge device
              </button>
              <button
                type="button"
                className="btn-secondary"
                disabled={busy}
                onClick={() => void onDeactivate(pin.id)}
              >
                Deactivate
              </button>
            </div>
          </div>
        ))}
      </div>

      <form className="auth-form ota-form" onSubmit={onSubmit}>
        <h2 className="subhead">Set target</h2>

        <label>
          Scope
          <select
            value={scope}
            onChange={(e) => setScope(e.target.value === 'device' ? 'device' : 'fleet')}
          >
            <option value="fleet">Fleet (default)</option>
            <option value="device">Per-device pin</option>
          </select>
        </label>

        {scope === 'device' ? (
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
                  {d.status}
                  {d.firmware_version ? ` · fw ${d.firmware_version}` : ''}
                </option>
              ))}
            </select>
          </label>
        ) : null}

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
          Version (optional if same as tag without v)
          <input
            type="text"
            value={version}
            onChange={(e) => setVersion(e.target.value)}
            placeholder="1.2.3"
          />
        </label>

        <label>
          Manifest URL (https)
          <input
            type="url"
            value={manifestUrl}
            onChange={(e) => setManifestUrl(e.target.value)}
            placeholder="https://github.com/…/releases/download/v1.2.3/manifest.json"
          />
        </label>

        <label>
          Artifact URL (https .bin) — optional if manifest resolves
          <input
            type="url"
            value={artifactUrl}
            onChange={(e) => setArtifactUrl(e.target.value)}
            placeholder="https://github.com/…/lynx-led-esp8266-v1.2.3.bin"
          />
        </label>

        <label>
          SHA-256 — optional if manifest resolves
          <input
            type="text"
            value={sha256}
            onChange={(e) => setSha256(e.target.value)}
            placeholder="64 hex chars"
            pattern="[a-fA-F0-9]{64}"
          />
        </label>

        <label>
          Min hardware (optional)
          <input
            type="text"
            value={minHw}
            onChange={(e) => setMinHw(e.target.value)}
            placeholder="esp8266-pwm-v1"
          />
        </label>

        <label className="ota-check">
          <input
            type="checkbox"
            checked={nudge}
            onChange={(e) => setNudge(e.target.checked)}
          />
          Enqueue <code>ota_nudge</code> now
        </label>

        <button type="submit" className="btn-primary" disabled={busy}>
          {busy ? 'Saving…' : 'Save OTA target'}
        </button>
      </form>

      <p className="muted-note ota-doc-hint">
        Asset layout: repo <code>docs/ota-github-releases.md</code> —{' '}
        <code>lynx-led-esp8266-vX.Y.Z.bin</code> + <code>manifest.json</code> (
        version, sha256, url, min_hw).
      </p>
    </section>
  )
}
