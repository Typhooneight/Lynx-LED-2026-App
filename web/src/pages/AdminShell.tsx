import { Link } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'
import BrandLogo from '../components/BrandLogo'
import ProductFamilyStrip from '../components/ProductFamilyStrip'

export default function AdminShell() {
  const { user } = useAuth()

  return (
    <section className="page">
      <div className="admin-hub-header">
        <BrandLogo className="brand-logo brand-logo-admin" />
        <div>
          <h1>Admin</h1>
          <p className="lede">
            Signed in as <code>{user?.email}</code> ({user?.role}). Lynx Devices staff hub for
            inventory, USB flash, OTA targets, and upcoming user/activity screens across PoolMan
            (Control), Green Thumb (Automation), and LED DRIVER. Homeowner control stays in the
            iPhone app.
          </p>
        </div>
      </div>

      <ProductFamilyStrip />

      <div className="stub-panel">
        <div className="admin-links">
          <Link to="/admin/users">Users &amp; roles</Link>
          <Link to="/admin/inventory">Field inventory</Link>
          <Link to="/admin/flash">USB flash</Link>
          <Link to="/admin/ota">OTA targets</Link>
          <Link to="/admin/activity">Activity log</Link>
        </div>
        <div className="stub-meta">
          <span>Web Serial USB flash</span>
          <span>GitHub Releases OTA</span>
          <span>fleet + device pin</span>
          <span>PoolMan · Green Thumb · LED</span>
        </div>
      </div>
    </section>
  )
}
