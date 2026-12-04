import { Link } from 'react-router-dom'

export default function AdminShell() {
  return (
    <section className="page">
      <h1>Admin</h1>
      <p className="lede">
        Role-gated administration (Administrator / Operator). Bootstrap admin seed and force
        password change land in a later auth phase — no production credentials in this repo.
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
