import { useEffect, useState } from 'react'
import {
  enqueueCommand,
  listPresets,
  setFade,
  type DeviceSummary,
  type PresetSlot,
} from '../api/devices'
import DevicePicker from '../components/DevicePicker'

export default function Presets() {
  const [device, setDevice] = useState<DeviceSummary | null>(null)
  const [presets, setPresets] = useState<PresetSlot[]>([])
  const [fadeMs, setFadeMsLocal] = useState(1000)
  const [powerOn, setPowerOn] = useState(false)
  const [activePreset, setActivePreset] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)
  const [status, setStatus] = useState<string | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)

  async function refresh(deviceId: string) {
    const res = await listPresets(deviceId)
    if (res.error) {
      setLoadError(res.message ?? res.error)
      return
    }
    setLoadError(null)
    setPresets(res.presets ?? [])
    setFadeMsLocal(res.fade_ms ?? 1000)
    setPowerOn(Boolean(res.power_on))
    setActivePreset(res.active_preset ?? null)
  }

  useEffect(() => {
    if (!device) {
      setPresets([])
      return
    }
    let cancelled = false
    void refresh(device.id).then(() => {
      if (cancelled) return
    })
    return () => {
      cancelled = true
    }
  }, [device?.id])

  async function recallOff() {
    if (!device) return
    setBusy(true)
    setStatus(null)
    const res = await enqueueCommand(device.id, 'set_power', {
      power_on: false,
      fade_ms: fadeMs,
    })
    setBusy(false)
    if (res.error) {
      setStatus(res.message ?? res.error)
      return
    }
    setPowerOn(false)
    setActivePreset(null)
    setStatus('Queued OFF (set_power)')
    void refresh(device.id)
  }

  async function recallSlot(slot: number) {
    if (!device) return
    setBusy(true)
    setStatus(null)
    const res = await enqueueCommand(device.id, 'recall_preset', {
      slot,
      fade_ms: fadeMs,
    })
    setBusy(false)
    if (res.error) {
      setStatus(res.message ?? res.error)
      return
    }
    setActivePreset(slot)
    setPowerOn(true)
    setStatus(`Queued recall_preset slot ${slot}`)
    void refresh(device.id)
  }

  async function applyFade() {
    if (!device) return
    setBusy(true)
    setStatus(null)
    const res = await setFade(device.id, fadeMs)
    setBusy(false)
    if (res.error) {
      setStatus(res.message ?? res.error)
      return
    }
    setStatus(`Fade set to ${res.fade_ms ?? fadeMs} ms`)
  }

  return (
    <section className="page">
      <h1>Presets</h1>
      <p className="lede">
        OFF plus twelve named presets. Recall enqueues <code>recall_preset</code> (or{' '}
        <code>set_power</code> for OFF) and stops any running colour cycle.
      </p>

      <DevicePicker onChange={setDevice} />

      {!device ? null : (
        <div className="control-panel">
          {loadError && <p className="form-error">{loadError}</p>}

          <div className="fade-row">
            <label className="inline-field">
              Fade ms
              <input
                type="number"
                min={0}
                max={120000}
                value={fadeMs}
                onChange={(e) => setFadeMsLocal(Math.max(0, Number(e.target.value) || 0))}
                className="num-md"
              />
            </label>
            <button type="button" className="btn-secondary" disabled={busy} onClick={() => void applyFade()}>
              Apply fade
            </button>
            <span className="stub-meta">
              <span>{powerOn ? 'power on' : 'power off'}</span>
              {activePreset != null && <span>active {activePreset}</span>}
            </span>
          </div>

          <div className="preset-grid">
            <button
              type="button"
              className={`preset-tile off${!powerOn ? ' active' : ''}`}
              disabled={busy}
              onClick={() => void recallOff()}
            >
              <strong>OFF</strong>
              <span>All dark</span>
            </button>
            {presets.map((p) => (
              <button
                key={p.slot}
                type="button"
                className={`preset-tile${activePreset === p.slot ? ' active' : ''}${!p.exists ? ' empty' : ''}`}
                disabled={busy}
                onClick={() => void recallSlot(p.slot)}
              >
                <strong>
                  {p.slot}. {p.name}
                </strong>
                <span>{p.exists ? `master ${p.master ?? '—'}` : 'empty slot'}</span>
              </button>
            ))}
          </div>

          {status && <p className="status-line">{status}</p>}
        </div>
      )}
    </section>
  )
}
