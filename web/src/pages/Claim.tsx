import { useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { claimDevice, setSelectedDeviceId } from '../api/devices'

export default function Claim() {
  const [params] = useSearchParams()
  const deviceId = (params.get('d') ?? '').trim().toLowerCase()
  const claimSecret = (params.get('c') ?? '').trim()
  const version = params.get('v') ?? '1'

  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [result, setResult] = useState<{
    serial: string
    status: string
    deviceToken?: string
    apiBase?: string
  } | null>(null)

  const valid = useMemo(
    () => Boolean(deviceId && claimSecret && version === '1'),
    [deviceId, claimSecret, version],
  )

  async function onClaim() {
    if (!valid) return
    setBusy(true)
    setError(null)
    try {
      const res = await claimDevice(deviceId, claimSecret)
      if (res.error || !res.device_id) {
        setError(res.message ?? res.error ?? 'Claim failed')
        return
      }
      setSelectedDeviceId(res.device_id)
      setResult({
        serial: res.serial ?? 'unknown',
        status: res.status ?? 'claimed',
        deviceToken: res.provisioning?.device_token,
        apiBase: res.provisioning?.http?.api_base,
      })
    } finally {
      setBusy(false)
    }
  }

  if (!valid) {
    return (
      <section className="page">
        <h1>Claim device</h1>
        <p className="lede">This claim link is missing required parameters (d, c, v=1).</p>
        <p className="form-error">Scan the claim QR from admin register, or open a valid claim URL.</p>
        <p className="auth-switch">
          <Link to="/">Home</Link>
        </p>
      </section>
    )
  }

  if (result) {
    return (
      <section className="page">
        <h1>Device claimed</h1>
        <p className="lede">
          <code>{result.serial}</code> is now bound to your account ({result.status}).
        </p>
        <div className="control-panel">
          <p className="muted-note">
            Next: join the device SoftAP (<code>Lynx-…</code>) and send Wi‑Fi plus the device
            token. The token is shown once below — do not screenshot or log it.
          </p>
          {result.deviceToken ? (
            <div className="secret-once">
              <span>device_token (once)</span>
              <code className="secret-value">{result.deviceToken}</code>
              <span>api_base</span>
              <code>{result.apiBase ?? 'https://www.typhooneight.com/lynx_led'}</code>
              <span>device_id</span>
              <code>{deviceId}</code>
            </div>
          ) : (
            <p className="muted-note">
              Already claimed by you — no new token was issued. Use SoftAP re-provision or admin
              rotate if the device needs a fresh token.
            </p>
          )}
          <div className="control-actions">
            <Link className="btn-primary link-btn" to="/settings">
              Open Settings
            </Link>
            <Link className="btn-secondary link-btn" to="/levels">
              Levels
            </Link>
          </div>
        </div>
      </section>
    )
  }

  return (
    <section className="page">
      <h1>Claim device</h1>
      <p className="lede">
        Bind this pre-provisioned Lynx device to your account. Wi‑Fi is configured after claim via
        SoftAP — not in this QR.
      </p>
      <div className="control-panel">
        <dl className="kv-list">
          <div>
            <dt>Device ID</dt>
            <dd>
              <code>{deviceId}</code>
            </dd>
          </div>
          <div>
            <dt>Payload</dt>
            <dd>v={version} · claim secret present</dd>
          </div>
        </dl>
        {error ? <p className="form-error">{error}</p> : null}
        <button type="button" className="btn-primary" disabled={busy} onClick={() => void onClaim()}>
          {busy ? 'Claiming…' : 'Claim this device'}
        </button>
      </div>
    </section>
  )
}
