import { Link } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'

export default function AdminShell() {
  const { user } = useAuth()

  return (
    <section className="page">
      <h1>Admin</h1>
      <p className="lede">
        Signed in as <code>{user?.email}</code> ({user?.role}). User CRUD, inventory, and
        activity log screens land next — this hub is role-gated.
      </p>
      <div className="stub-panel">
        <div className="admin-links">
          <Link to="/admin/users">Users &amp; roles</Link>
          <Link to="/admin/inventory">Field inventory</Link>
          <Link to="/admin/activity">Activity log</Link>
        </div>
        <div className="stub-meta">
          <span>USB register stubs next</span>
          <span>claim QR</span>
        </div>
      </div>
    </section>
  )
}
