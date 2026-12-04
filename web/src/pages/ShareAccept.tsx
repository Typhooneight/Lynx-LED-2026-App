import { useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { acceptShareInvite, setSelectedDeviceId } from '../api/devices'

export default function ShareAccept() {
  const [params] = useSearchParams()
  const deviceId = (params.get('d') ?? '').trim().toLowerCase()
  const inviteSecret = (params.get('i') ?? '').trim()
  const version = params.get('v') ?? '1'

  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<{ serial: string; access: string } | null>(null)

  const valid = useMemo(
    () => Boolean(deviceId && inviteSecret && version === '1'),
    [deviceId, inviteSecret, version],
  )

  async function onAccept() {
    if (!valid) return
    setBusy(true)
    setError(null)
    try {
      const res = await acceptShareInvite(deviceId, inviteSecret)
      if (res.error || !res.ok) {
        setError(res.message ?? res.error ?? 'Accept failed')
        return
      }
      setSelectedDeviceId(deviceId)
      setDone({
        serial: res.serial ?? deviceId,
        access: res.access ?? 'shared',
      })
    } finally {
      setBusy(false)
    }
  }

  if (!valid) {
    return (
      <section className="page">
        <h1>Accept share</h1>
        <p className="lede">This share link is missing required parameters (d, i, v=1).</p>
        <p className="auth-switch">
          <Link to="/">Home</Link>
        </p>
      </section>
    )
  }

  if (done) {
    return (
      <section className="page">
        <h1>Share accepted</h1>
        <p className="lede">
          You can control <code>{done.serial}</code> ({done.access}).
        </p>
        <div className="control-actions">
          <Link className="btn-primary link-btn" to="/levels">
            Open Levels
          </Link>
          <Link className="btn-secondary link-btn" to="/presets">
            Presets
          </Link>
        </div>
      </section>
    )
  }

  return (
    <section className="page">
      <h1>Accept share</h1>
      <p className="lede">
        An owner invited you to control this Lynx device. Accepting grants Standard access only —
        not Operator/Admin.
      </p>
      <div className="control-panel">
        <dl className="kv-list">
          <div>
            <dt>Device ID</dt>
            <dd>
              <code>{deviceId}</code>
            </dd>
          </div>
        </dl>
        {error ? <p className="form-error">{error}</p> : null}
        <button
          type="button"
          className="btn-primary"
          disabled={busy}
          onClick={() => void onAccept()}
        >
          {busy ? 'Accepting…' : 'Accept invite'}
        </button>
      </div>
    </section>
  )
}
