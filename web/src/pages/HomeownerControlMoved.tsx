import { Link } from 'react-router-dom'
import { BRAND_ASSETS } from '../brand/assets'
import { useAuth } from '../auth/AuthContext'
import { isStaff } from '../auth/api'
import BrandLogo from '../components/BrandLogo'

type Props = {
  /** Short name of the gated surface (e.g. Levels, Claim). */
  surface?: string
}

/**
 * Shown when homeowner web control is gated off (see HOMEOWNER_WEB_CONTROL).
 * Keeps deep links from 404ing while pointing people at the Swift iPhone app.
 */
export default function HomeownerControlMoved({ surface }: Props) {
  const { user } = useAuth()
  const staff = isStaff(user)

  return (
    <section className="page">
      <div className="brand-empty-state" style={{ borderTop: 'none', paddingTop: 0 }}>
        <BrandLogo className="brand-logo brand-logo-admin" />
        <img
          className="brand-empty-art"
          src={BRAND_ASSETS.supportEmpty}
          alt=""
          decoding="async"
        />
      </div>
      <h1>Use the Lynx Devices app</h1>
      <p className="lede">
        {surface ? (
          <>{surface} on the web portal is retired for homeowners.</>
        ) : (
          <>Homeowner device control on the web portal is retired.</>
        )}{' '}
        Live control, home tiles, claim, and sharing live in the native Lynx Devices
        iPhone app. This site is for platform administration only (PoolMan, Green Thumb, LED
        DRIVER fleet tools).
      </p>
      <div className="stub-panel">
        {staff ? (
          <>
            <p>You have staff access — open Admin for inventory, flash, OTA, and users.</p>
            <div className="admin-links">
              <Link to="/admin">Admin hub</Link>
              <Link to="/admin/inventory">Inventory</Link>
              <Link to="/admin/flash">USB flash</Link>
              <Link to="/admin/ota">OTA targets</Link>
            </div>
          </>
        ) : user ? (
          <p>
            Signed in as <code>{user.email}</code>. Device control is not available in
            this browser portal.
          </p>
        ) : (
          <>
            <p>Staff can sign in to manage devices, firmware, and accounts.</p>
            <div className="admin-links">
              <Link to="/login">Sign in</Link>
            </div>
          </>
        )}
      </div>
      <p className="auth-switch">
        <Link to="/">Portal home</Link>
      </p>
    </section>
  )
}
