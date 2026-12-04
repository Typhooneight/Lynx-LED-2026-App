import { useEffect, useState } from 'react'
import {
  deviceLabel,
  getSelectedDeviceId,
  listMyDevices,
  setSelectedDeviceId,
  type DeviceSummary,
} from '../api/devices'

type Props = {
  onChange: (device: DeviceSummary | null) => void
}

export default function DevicePicker({ onChange }: Props) {
  const [devices, setDevices] = useState<DeviceSummary[]>([])
  const [selectedId, setSelectedId] = useState<string | null>(getSelectedDeviceId())
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    setLoading(true)
    void listMyDevices().then((res) => {
      if (cancelled) return
      setLoading(false)
      if (res.error) {
        setError(res.message ?? res.error)
        setDevices([])
        onChange(null)
        return
      }
      setError(null)
      const list = res.devices
      setDevices(list)
      const stored = getSelectedDeviceId()
      let nextId = stored
      if (!nextId || !list.some((d) => d.id === nextId)) {
        nextId = list[0]?.id ?? null
      }
      setSelectedId(nextId)
      setSelectedDeviceId(nextId)
      onChange(list.find((d) => d.id === nextId) ?? null)
    })
    return () => {
      cancelled = true
    }
  }, [onChange])

  function handleSelect(id: string) {
    setSelectedId(id)
    setSelectedDeviceId(id)
    onChange(devices.find((d) => d.id === id) ?? null)
  }

  if (loading) {
    return (
      <div className="device-picker">
        <label>
          Device
          <select disabled value="">
            <option>Loading…</option>
          </select>
        </label>
      </div>
    )
  }

  if (error) {
    return (
      <div className="device-picker">
        <p className="form-error">{error}</p>
      </div>
    )
  }

  if (devices.length === 0) {
    return (
      <div className="device-picker">
        <p className="muted-note">
          No devices yet. Claim a device or ask an admin to register one for you.
        </p>
      </div>
    )
  }

  return (
    <div className="device-picker">
      <label>
        Device
        <select
          value={selectedId ?? ''}
          onChange={(e) => handleSelect(e.target.value)}
          aria-label="Select device"
        >
          {devices.map((d) => (
            <option key={d.id} value={d.id}>
              {deviceLabel(d)} · {d.status} · {d.access}
            </option>
          ))}
        </select>
      </label>
    </div>
  )
}
