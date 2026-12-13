import { Link } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'

export default function AdminShell() {
  const { user } = useAuth()

  return (
    <section className="page">
      <h1>Admin</h1>
      <p className="lede">
        Signed in as <code>{user?.email}</code> ({user?.role}). Lynx Devices staff hub for
        inventory, USB flash, OTA targets, and upcoming user/activity screens. Homeowner
        control stays in the iPhone app.
      </p>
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
        </div>
      </div>
    </section>
  )
}
