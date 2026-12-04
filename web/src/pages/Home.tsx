import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'

type Health = {
  ok?: boolean
  version?: string
  db?: { name_set?: boolean; local_config?: boolean; reachable?: boolean }
  message?: string
}

export default function Home() {
  const { user } = useAuth()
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
        Home LED control under <code>/lynx_led</code>. Sign in to open Levels, Presets, and
        Settings. Device messaging is MQTT-style HTTPS (not a broker).
      </p>
      <div className="stub-panel">
        {user ? (
          <>
            <p>
              Signed in as <code>{user.email}</code> ({user.role}).
            </p>
            <div className="admin-links">
              <Link to="/levels">Levels</Link>
              <Link to="/presets">Presets</Link>
              <Link to="/settings">Settings</Link>
              {(user.role === 'administrator' || user.role === 'operator') && (
                <Link to="/admin">Admin</Link>
              )}
            </div>
          </>
        ) : (
          <>
            <p>Create an account or sign in to continue.</p>
            <div className="admin-links">
              <Link to="/login">Sign in</Link>
              <Link to="/register">Create account</Link>
            </div>
          </>
        )}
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
