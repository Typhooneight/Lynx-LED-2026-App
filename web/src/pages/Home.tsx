import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { BRAND_ASSETS } from '../brand/assets'
import { useAuth } from '../auth/AuthContext'
import { isStaff } from '../auth/api'
import BrandLogo from '../components/BrandLogo'
import ProductFamilyStrip from '../components/ProductFamilyStrip'
import { HOMEOWNER_WEB_CONTROL } from '../config/features'
import { API_ROOT, PUBLIC_BASE } from '../config/paths'

type Health = {
  ok?: boolean
  version?: string
  db?: { name_set?: boolean; local_config?: boolean; reachable?: boolean }
  message?: string
}

export default function Home() {
  const { user } = useAuth()
  const staff = isStaff(user)
  const [health, setHealth] = useState<Health | null>(null)

  useEffect(() => {
    let cancelled = false
    fetch(`${API_ROOT}/health`)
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
    <section className="page page-branded-home">
      <div className="home-hero">
        <img
          className="home-hero-atmosphere"
          src={BRAND_ASSETS.atmosphereSplash}
          alt=""
          decoding="async"
        />
        <div className="home-hero-copy">
          <BrandLogo className="brand-logo brand-logo-hero" />
          <h1>Lynx Devices Admin</h1>
          <p className="lede">
            Platform administration under <code>{PUBLIC_BASE}</code> — inventory, USB flash, OTA,
            users, and provisioning for PoolMan, Green Thumb, LED DRIVER, and the wider Lynx
            Devices family. Homeowner live control is in the Lynx Devices iPhone app.
          </p>
        </div>
      </div>

      <ProductFamilyStrip showScenes />

      <div className="stub-panel">
        {staff ? (
          <>
            <p>
              Signed in as <code>{user?.email}</code> ({user?.role}).
            </p>
            <div className="admin-links">
              <Link to="/admin">Admin hub</Link>
              <Link to="/admin/inventory">Field inventory</Link>
              <Link to="/admin/flash">USB flash</Link>
              <Link to="/admin/ota">OTA targets</Link>
              <Link to="/admin/users">Users &amp; roles</Link>
            </div>
          </>
        ) : user ? (
          <>
            <p>
              Signed in as <code>{user.email}</code> ({user.role}).
            </p>
            {HOMEOWNER_WEB_CONTROL ? (
              <div className="admin-links">
                <Link to="/levels">Levels</Link>
                <Link to="/presets">Presets</Link>
                <Link to="/settings">Settings</Link>
              </div>
            ) : (
              <p>
                This portal is for staff management. Use the Lynx Devices iPhone app for
                device control.
              </p>
            )}
          </>
        ) : (
          <>
            <p>Sign in with a staff account to manage the platform.</p>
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
