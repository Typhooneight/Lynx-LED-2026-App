import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'

type Health = {
  ok?: boolean
  version?: string
  db?: { name_set?: boolean; local_config?: boolean; reachable?: boolean }
  message?: string
}

export default function Home() {
  const [health, setHealth] = useState<Health | null>(null)

  useEffect(() => {
    let cancelled = false
    fetch('/lynx_led/api/health')
      .then(async (res) => {
        const body = (await res.json().catch(() => ({}))) as Health
        if (!cancelled) setHealth(body)
      })
      .catch(() => {
        if (!cancelled) {
          setHealth({ ok: false, message: 'API unreachable (start PHP or deploy to Ace Host)' })
        }
      })
    return () => {
      cancelled = true
    }
  }, [])

  return (
    <section className="page">
      <h1>Lynx LED</h1>
      <p className="lede">
        Ace Host scaffold — React SPA + PHP API under <code>/lynx_led</code>. Device
        control uses MQTT-style HTTPS (not a broker).
      </p>
      <div className="stub-panel">
        <p>Open a shell to continue building the control loop:</p>
        <div className="admin-links">
          <Link to="/levels">Levels</Link>
          <Link to="/presets">Presets</Link>
          <Link to="/settings">Settings</Link>
          <Link to="/admin">Admin</Link>
        </div>
      </div>
      <div className="health">
        API health:{' '}
        {health === null ? (
          <code>checking…</code>
        ) : health.ok ? (
          <code>
            ok · {health.version ?? 'unknown'}
            {health.db
              ? ` · db ${health.db.reachable ? 'up' : health.db.local_config ? 'down' : 'unconfigured'}`
              : ''}
          </code>
        ) : (
          <code>{health.message ?? 'error'}</code>
        )}
      </div>
    </section>
  )
}
