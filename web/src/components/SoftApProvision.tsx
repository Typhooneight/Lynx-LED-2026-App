import { useEffect, useRef, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { listMyDevices } from '../api/devices'
import { BRAND_ASSETS } from '../brand/assets'
import {
  DEFAULT_API_BASE,
  postSoftApProvision,
  probeSoftAp,
  softApSsidFromSerial,
  submitSoftApFormNavigation,
  type SoftApProvisionPayload,
} from '../api/softap'

type Props = {
  deviceId: string
  serial: string
  /** Held only in parent memory for this handoff — never persist or log. */
  deviceToken: string | null
  apiBase?: string
  apSsidPrefix?: string
  /** Clear token from parent after success, skip, or form navigation. */
  onClearToken: () => void
  onDone?: () => void
  heading?: string
}

type Phase = 'join' | 'creds' | 'sending' | 'done' | 'skipped'

export default function SoftApProvision({
  deviceId,
  serial,
  deviceToken,
  apiBase,
  apSsidPrefix = 'Lynx-',
  onClearToken,
  onDone,
  heading = 'Connect device to Wi‑Fi',
}: Props) {
  const apSsid =
    apSsidPrefix === 'Lynx-'
      ? softApSsidFromSerial(serial)
      : `${apSsidPrefix}${serial.trim().slice(-4) || '????'}`
  const resolvedApiBase = (apiBase ?? DEFAULT_API_BASE).replace(/\/$/, '')

  const [phase, setPhase] = useState<Phase>('join')
  const [wifiSsid, setWifiSsid] = useState('')
  const [wifiPassword, setWifiPassword] = useState('')
  const [probeMsg, setProbeMsg] = useState<string | null>(null)
  const [probeOk, setProbeOk] = useState<boolean | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [onlineHint, setOnlineHint] = useState(false)
  const [busy, setBusy] = useState(false)
  const tokenRef = useRef<string | null>(deviceToken)

  useEffect(() => {
    tokenRef.current = deviceToken
  }, [deviceToken])

  useEffect(() => {
    let cancelled = false
    async function pollOnline() {
      const res = await listMyDevices()
      if (cancelled) return
      const row = res.devices.find((d) => d.id === deviceId)
      if (row && (row.status === 'online' || row.status === 'claimed')) {
        // Prefer explicit online; claimed alone is not enough — only show skip when online.
        if (row.status === 'online') setOnlineHint(true)
      }
    }
    void pollOnline()
    const id = window.setInterval(() => void pollOnline(), 8000)
    return () => {
      cancelled = true
      window.clearInterval(id)
    }
  }, [deviceId])

  useEffect(() => {
    return () => {
      // Leaving the handoff: drop any residual reference.
      tokenRef.current = null
    }
  }, [])

  async function onCheckSoftAp() {
    setBusy(true)
    setError(null)
    setProbeMsg(null)
    setProbeOk(null)
    try {
      const result = await probeSoftAp()
      setProbeOk(result.ok)
      setProbeMsg(result.detail)
      if (result.ok) setPhase('creds')
    } finally {
      setBusy(false)
    }
  }

  function buildPayload(): SoftApProvisionPayload | null {
    const token = tokenRef.current
    if (!token) {
      setError(
        'No device token in memory for this handoff. Re-claim with rotate, or use Admin → Issue device token, then provision immediately.',
      )
      return null
    }
    const ssid = wifiSsid.trim()
    if (!ssid) {
      setError('Enter your home Wi‑Fi name (SSID).')
      return null
    }
    return {
      wifi_ssid: ssid,
      wifi_password: wifiPassword,
      device_id: deviceId,
      device_token: token,
      api_base: resolvedApiBase,
    }
  }

  async function onSubmit(e: FormEvent) {
    e.preventDefault()
    const payload = buildPayload()
    if (!payload) return

    setBusy(true)
    setError(null)
    setPhase('sending')
    try {
      // Prefer JSON fetch (contract §7.2).
      const result = await postSoftApProvision(payload)
      if (result.ok) {
        tokenRef.current = null
        onClearToken()
        setWifiPassword('')
        setPhase('done')
        onDone?.()
        return
      }

      if (result.reason === 'mixed_content' || result.reason === 'unreachable') {
        // iPhone Safari / HTTPS PWA: top-level form POST is allowed where fetch is not.
        setError(
          `${result.detail} Sending via browser navigation to SoftAP (form POST with the same field names)…`,
        )
        tokenRef.current = null
        onClearToken()
        setWifiPassword('')
        submitSoftApFormNavigation(payload)
        return
      }

      setError(result.detail)
      setPhase('creds')
    } finally {
      setBusy(false)
    }
  }

  function onFormHandoff() {
    const payload = buildPayload()
    if (!payload) return
    setError(null)
    tokenRef.current = null
    onClearToken()
    setWifiPassword('')
    submitSoftApFormNavigation(payload)
  }

  function onSkip() {
    tokenRef.current = null
    onClearToken()
    setWifiPassword('')
    setPhase('skipped')
    onDone?.()
  }

  if (phase === 'done' || phase === 'skipped') {
    return (
      <div className="control-panel softap-panel">
        <h2 className="subhead">{phase === 'skipped' ? 'Skipped SoftAP' : 'Provision sent'}</h2>
        <p className="lede">
          {phase === 'skipped'
            ? 'SoftAP handoff skipped. If the device is already on your network with a valid token, it should appear online shortly.'
            : 'Credentials and device token were handed to the SoftAP. Rejoin the site Wi‑Fi; the device should check in soon. The token is no longer kept in this page.'}
        </p>
        <div className="control-actions">
          <Link className="btn-primary link-btn" to="/admin/inventory">
            Inventory
          </Link>
          <Link className="btn-secondary link-btn" to="/admin">
            Admin hub
          </Link>
        </div>
      </div>
    )
  }

  return (
    <div className="control-panel softap-panel">
      <h2 className="subhead">{heading}</h2>
      <img
        className="softap-brand-art"
        src={BRAND_ASSETS.supportSoftAp}
        alt=""
        decoding="async"
      />
      <p className="lede">
        <code>{serial}</code> is bound to your account. Next, join the device SoftAP and send home
        Wi‑Fi plus the one-time device token (kept in memory only — never shown again).
      </p>

      <ol className="softap-steps">
        <li>
          On the device, confirm SoftAP is up (LED / serial shows AP mode).
        </li>
        <li>
          <strong>iPhone:</strong> Settings → Wi‑Fi → join <code>{apSsid}</code>. Stay on this
          Safari tab; iOS cannot join SoftAP for you.
        </li>
        <li>
          <strong>Android:</strong> join <code>{apSsid}</code>; if asked, choose “Stay connected”
          without internet.
        </li>
        <li>Return here, enter home SSID/password, Submit.</li>
      </ol>

      <dl className="kv-list">
        <div>
          <dt>SoftAP SSID</dt>
          <dd>
            <code>{apSsid}</code>
          </dd>
        </div>
        <div>
          <dt>SoftAP URL</dt>
          <dd>
            <code>http://192.168.4.1/</code>
          </dd>
        </div>
        <div>
          <dt>device_id</dt>
          <dd>
            <code>{deviceId}</code>
          </dd>
        </div>
        <div>
          <dt>api_base</dt>
          <dd>
            <code>{resolvedApiBase}</code>
          </dd>
        </div>
        <div>
          <dt>device_token</dt>
          <dd className="muted-note">
            {deviceToken
              ? 'Held in memory for this handoff only (not displayed).'
              : 'Not available — idempotent re-claim did not mint a token.'}
          </dd>
        </div>
      </dl>

      <div className="control-actions">
        <button type="button" className="btn-secondary" disabled={busy} onClick={() => void onCheckSoftAp()}>
          {busy && phase === 'join' ? 'Checking…' : 'Check SoftAP (192.168.4.1)'}
        </button>
        <button
          type="button"
          className="btn-secondary"
          disabled={busy}
          onClick={() => setPhase('creds')}
        >
          I joined {apSsid} — continue
        </button>
      </div>

      {probeMsg ? (
        <p className={probeOk ? 'status-line' : 'form-error'} role="status">
          {probeMsg}
        </p>
      ) : null}

      {(phase === 'creds' || phase === 'sending') && (
        <form className="auth-form softap-form" onSubmit={(e) => void onSubmit(e)}>
          <label>
            Home Wi‑Fi SSID
            <input
              type="text"
              name="wifi_ssid"
              autoComplete="off"
              autoCapitalize="none"
              spellCheck={false}
              value={wifiSsid}
              disabled={busy}
              onChange={(e) => setWifiSsid(e.target.value)}
              required
            />
          </label>
          <label>
            Home Wi‑Fi password
            <input
              type="password"
              name="wifi_password"
              autoComplete="current-password"
              value={wifiPassword}
              disabled={busy}
              onChange={(e) => setWifiPassword(e.target.value)}
            />
          </label>
          {error ? <p className="form-error">{error}</p> : null}
          <div className="control-actions">
            <button
              type="submit"
              className="btn-primary"
              disabled={busy || !deviceToken}
            >
              {busy ? 'Sending…' : 'Submit to SoftAP'}
            </button>
            <button
              type="button"
              className="btn-secondary"
              disabled={busy || !deviceToken}
              onClick={onFormHandoff}
              title="Top-level form POST — works on iPhone Safari when fetch is blocked"
            >
              Safari handoff
            </button>
          </div>
          <p className="muted-note">
            POST JSON fields: <code>wifi_ssid</code>, <code>wifi_password</code>,{' '}
            <code>device_id</code>, <code>device_token</code>, <code>api_base</code>. Safari handoff
            uses the same names as form fields when HTTPS blocks fetch.
          </p>
        </form>
      )}

      {!deviceToken ? (
        <p className="muted-note">
          Already claimed by you — no new token was issued. SoftAP needs a fresh token from claim
          rotate or Admin → Issue device token.
        </p>
      ) : null}

      {onlineHint ? (
        <div className="softap-skip">
          <p className="status-line">This device already appears <strong>online</strong>.</p>
          <button type="button" className="btn-secondary" disabled={busy} onClick={onSkip}>
            Already online / skip
          </button>
        </div>
      ) : (
        <div className="softap-skip">
          <button type="button" className="linkish" disabled={busy} onClick={onSkip}>
            Skip SoftAP for now
          </button>
        </div>
      )}
    </div>
  )
}
