import { useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { claimDevice, setSelectedDeviceId } from '../api/devices'
import SoftApProvision from '../components/SoftApProvision'
import { DEFAULT_API_BASE } from '../api/softap'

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
    deviceToken: string | null
    apiBase: string
    apSsidPrefix: string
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
      const token = res.provisioning?.device_token ?? null
      setResult({
        serial: res.serial ?? 'unknown',
        status: res.status ?? 'claimed',
        deviceToken: token,
        apiBase: res.provisioning?.http?.api_base ?? DEFAULT_API_BASE,
        apSsidPrefix: res.provisioning?.ap_ssid_prefix ?? 'Lynx-',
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
        <SoftApProvision
          deviceId={deviceId}
          serial={result.serial}
          deviceToken={result.deviceToken}
          apiBase={result.apiBase}
          apSsidPrefix={result.apSsidPrefix}
          onClearToken={() =>
            setResult((prev) => (prev ? { ...prev, deviceToken: null } : prev))
          }
        />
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
