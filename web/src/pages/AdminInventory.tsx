import { useEffect, useState } from 'react'
import { listInventory, type InventoryDevice } from '../api/devices'

function fmtTs(ms: number | null | undefined): string {
  if (!ms) return '—'
  try {
    return new Date(ms).toLocaleString()
  } catch {
    return String(ms)
  }
}

export default function AdminInventory() {
  const [devices, setDevices] = useState<InventoryDevice[]>([])
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    let cancelled = false
    void listInventory().then((res) => {
      if (cancelled) return
      setLoading(false)
      if (res.error) {
        setError(res.message ?? res.error)
        setDevices([])
        return
      }
      setDevices(res.devices)
    })
    return () => {
      cancelled = true
    }
  }, [])

  return (
    <section className="page">
      <h1>Field inventory</h1>
      <p className="lede">Devices with status, serial, and owner (staff stub).</p>

      {loading ? <p className="muted-note">Loading…</p> : null}
      {error ? <p className="form-error">{error}</p> : null}

      {!loading && !error && devices.length === 0 ? (
        <p className="muted-note">No devices registered yet.</p>
      ) : null}

      {devices.length > 0 ? (
        <div className="inventory-wrap">
          <table className="inventory-table">
            <thead>
              <tr>
                <th>Serial</th>
                <th>Name</th>
                <th>Status</th>
                <th>Owner</th>
                <th>Firmware</th>
                <th>Last seen</th>
              </tr>
            </thead>
            <tbody>
              {devices.map((d) => (
                <tr key={d.id}>
                  <td>
                    <code>{d.serial}</code>
                  </td>
                  <td>{d.display_name ?? '—'}</td>
                  <td>{d.status}</td>
                  <td>{d.owner_email ?? '—'}</td>
                  <td>{d.firmware_version ?? '—'}</td>
                  <td>{fmtTs(d.last_seen_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : null}
    </section>
  )
}
