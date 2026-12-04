import { useEffect, useState } from 'react'
import {
  clampChannel,
  clampMaster,
  defaultPalette,
  emptyChannels,
  enqueueCommand,
  getDeviceState,
  savePreset,
  setColourCycle,
  type ColourGroup,
  type DeviceState,
  type DeviceSummary,
} from '../api/devices'
import DevicePicker from '../components/DevicePicker'

export default function Levels() {
  const [device, setDevice] = useState<DeviceSummary | null>(null)
  const [channels, setChannels] = useState<number[]>(emptyChannels())
  const [master, setMaster] = useState(100)
  const [powerOn, setPowerOn] = useState(false)
  const [fadeMs, setFadeMs] = useState(1000)
  const [activePreset, setActivePreset] = useState<number | null>(null)
  const [colourGroups, setColourGroups] = useState<ColourGroup[]>([])
  const [cyclePeriod, setCyclePeriod] = useState<Record<string, number>>({})
  const [status, setStatus] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [saveSlot, setSaveSlot] = useState(1)
  const [saveName, setSaveName] = useState('Preset 1')
  const [loadError, setLoadError] = useState<string | null>(null)
  const [dirty, setDirty] = useState(false)

  useEffect(() => {
    if (!device) return
    let cancelled = false
    setLoadError(null)
    setDirty(false)
    void getDeviceState(device.id).then((res) => {
      if (cancelled) return
      if (res.error || !res.state) {
        setLoadError(res.message ?? res.error ?? 'Failed to load state')
        return
      }
      applyState(res.state)
    })
    return () => {
      cancelled = true
    }
  }, [device?.id])

  // Poll only when the form is clean (not mid-edit).
  useEffect(() => {
    if (!device || dirty || busy) return
    const id = window.setInterval(() => {
      void getDeviceState(device.id).then((res) => {
        if (!res.state || res.error) return
        applyState(res.state)
      })
    }, 4000)
    return () => window.clearInterval(id)
  }, [device?.id, dirty, busy])

  function applyState(state: DeviceState) {
    if (Array.isArray(state.channels) && state.channels.length === 16) {
      setChannels(state.channels.map(clampChannel))
    }
    setMaster(clampMaster(state.master))
    setPowerOn(Boolean(state.power_on))
    setFadeMs(Math.max(0, state.fade_ms ?? 1000))
    setActivePreset(state.active_preset)
    const groups = Array.isArray(state.colour_groups)
      ? (state.colour_groups as ColourGroup[])
      : []
    setColourGroups(groups)
    setCyclePeriod((prev) => {
      const next = { ...prev }
      for (const g of groups) {
        if (next[g.id] == null) {
          next[g.id] = g.period_ms && g.period_ms > 0 ? g.period_ms : 3000
        } else if (g.mode === 'cycle' && g.period_ms) {
          next[g.id] = g.period_ms
        }
      }
      return next
    })
  }

  async function startCycle(group: ColourGroup) {
    if (!device) return
    const period = Math.max(100, cyclePeriod[group.id] ?? group.period_ms ?? 3000)
    const palette =
      Array.isArray(group.palette) && group.palette.length > 0
        ? group.palette
        : defaultPalette(group.kind)
    setBusy(true)
    setStatus(null)
    const res = await setColourCycle(device.id, {
      group_id: group.id,
      mode: 'cycle',
      period_ms: period,
      palette,
    })
    setBusy(false)
    if (res.error) {
      setStatus(res.message ?? res.error)
      return
    }
    if (res.colour_groups) setColourGroups(res.colour_groups)
    setActivePreset(null)
    setStatus(`Queued cycle on ${group.id} (${period} ms)`)
  }

  async function stopCycle(group: ColourGroup) {
    if (!device) return
    setBusy(true)
    setStatus(null)
    const res = await setColourCycle(device.id, {
      group_id: group.id,
      mode: 'static',
    })
    setBusy(false)
    if (res.error) {
      setStatus(res.message ?? res.error)
      return
    }
    if (res.colour_groups) setColourGroups(res.colour_groups)
    setStatus(`Stopped cycle on ${group.id}`)
  }

  function updateChannel(index: number, value: number) {
    setDirty(true)
    setChannels((prev) => {
      const next = [...prev]
      next[index] = clampChannel(value)
      return next
    })
    setActivePreset(null)
  }

  async function applyLevels() {
    if (!device) return
    setBusy(true)
    setStatus(null)
    const res = await enqueueCommand(device.id, 'set_levels', {
      power_on: powerOn,
      master,
      channels,
      fade_ms: fadeMs,
      active_preset: null,
    })
    setBusy(false)
    if (res.error) {
      setStatus(res.message ?? res.error)
      return
    }
    setDirty(false)
    setActivePreset(null)
    setStatus(`Queued set_levels (${res.command?.id?.slice(0, 8) ?? 'ok'}…)`)
  }

  async function applyMasterOnly() {
    if (!device) return
    setBusy(true)
    setStatus(null)
    const res = await enqueueCommand(device.id, 'set_master', {
      master,
      fade_ms: fadeMs,
    })
    setBusy(false)
    if (res.error) {
      setStatus(res.message ?? res.error)
      return
    }
    setDirty(false)
    setStatus(`Queued set_master (${res.command?.id?.slice(0, 8) ?? 'ok'}…)`)
  }

  async function togglePower() {
    if (!device) return
    const next = !powerOn
    setPowerOn(next)
    setBusy(true)
    setStatus(null)
    const res = await enqueueCommand(device.id, 'set_power', {
      power_on: next,
      fade_ms: fadeMs,
    })
    setBusy(false)
    if (res.error) {
      setPowerOn(!next)
      setStatus(res.message ?? res.error)
      return
    }
    setStatus(next ? 'Queued power on' : 'Queued power off')
  }

  async function saveToPreset() {
    if (!device) return
    setBusy(true)
    setStatus(null)
    const res = await savePreset(device.id, saveSlot, {
      name: saveName.trim() || `Preset ${saveSlot}`,
      channels,
      master,
    })
    setBusy(false)
    if (res.error) {
      setStatus(res.message ?? res.error)
      return
    }
    setStatus(`Saved “${res.preset?.name ?? saveName}” to slot ${saveSlot}`)
  }

  return (
    <section className="page">
      <h1>Levels</h1>
      <p className="lede">
        Edit sixteen channels (0–4095) and master (0–100). RGB/RGBW groups can run a colour
        cycle (period + palette). Preset recall stops the cycle; power-restore uses last static
        levels only.
      </p>

      <DevicePicker onChange={setDevice} />

      {!device ? null : (
        <div className="control-panel">
          {loadError && <p className="form-error">{loadError}</p>}

          <div className="control-toolbar">
            <button type="button" className="btn-primary" disabled={busy} onClick={() => void togglePower()}>
              {powerOn ? 'Turn off' : 'Turn on'}
            </button>
            <span className={`power-pill${powerOn ? ' on' : ''}`}>{powerOn ? 'ON' : 'OFF'}</span>
            <label className="inline-field">
              Master
              <input
                type="range"
                min={0}
                max={100}
                value={master}
                onChange={(e) => {
                  setDirty(true)
                  setMaster(clampMaster(Number(e.target.value)))
                }}
              />
              <input
                type="number"
                min={0}
                max={100}
                value={master}
                onChange={(e) => {
                  setDirty(true)
                  setMaster(clampMaster(Number(e.target.value)))
                }}
                className="num-sm"
              />
            </label>
            <label className="inline-field">
              Fade ms
              <input
                type="number"
                min={0}
                max={120000}
                value={fadeMs}
                onChange={(e) => {
                  setDirty(true)
                  setFadeMs(Math.max(0, Number(e.target.value) || 0))
                }}
                className="num-md"
              />
            </label>
            {activePreset != null && (
              <span className="stub-meta">
                <span>active preset {activePreset}</span>
              </span>
            )}
          </div>

          <div className="channel-grid">
            {channels.map((value, i) => (
              <label key={i} className="channel-row">
                <span className="channel-label">Ch {i + 1}</span>
                <input
                  type="range"
                  min={0}
                  max={4095}
                  value={value}
                  onChange={(e) => updateChannel(i, Number(e.target.value))}
                />
                <input
                  type="number"
                  min={0}
                  max={4095}
                  value={value}
                  onChange={(e) => updateChannel(i, Number(e.target.value))}
                  className="num-md"
                />
              </label>
            ))}
          </div>

          <div className="control-actions">
            <button type="button" className="btn-primary" disabled={busy} onClick={() => void applyLevels()}>
              Apply levels
            </button>
            <button type="button" className="btn-secondary" disabled={busy} onClick={() => void applyMasterOnly()}>
              Apply master only
            </button>
          </div>

          <div className="cycle-panel">
            <h2 className="subhead">Colour cycle</h2>
            {colourGroups.length === 0 ? (
              <p className="muted-note">
                No RGB/RGBW groups yet. Define them under Settings → Colour groups, then start a
                cycle here.
              </p>
            ) : (
              <div className="cycle-list">
                {colourGroups.map((g) => {
                  const cycling = g.mode === 'cycle'
                  return (
                    <div key={g.id} className={`cycle-row${cycling ? ' active' : ''}`}>
                      <div className="cycle-meta">
                        <strong>{g.id}</strong>
                        <span>
                          {g.kind.toUpperCase()} · ch [{g.channels.join(', ')}] ·{' '}
                          {cycling ? 'cycling' : 'static'}
                        </span>
                      </div>
                      <label className="inline-field">
                        Period ms
                        <input
                          type="number"
                          className="num-md"
                          min={100}
                          max={600000}
                          value={cyclePeriod[g.id] ?? g.period_ms ?? 3000}
                          disabled={busy || cycling}
                          onChange={(e) =>
                            setCyclePeriod((prev) => ({
                              ...prev,
                              [g.id]: Math.max(100, Number(e.target.value) || 100),
                            }))
                          }
                        />
                      </label>
                      {cycling ? (
                        <button
                          type="button"
                          className="btn-secondary"
                          disabled={busy}
                          onClick={() => void stopCycle(g)}
                        >
                          Stop cycle
                        </button>
                      ) : (
                        <button
                          type="button"
                          className="btn-primary"
                          disabled={busy}
                          onClick={() => void startCycle(g)}
                        >
                          Start cycle
                        </button>
                      )}
                    </div>
                  )
                })}
              </div>
            )}
          </div>

          <div className="save-preset-bar">
            <h2 className="subhead">Save to preset</h2>
            <div className="save-preset-fields">
              <label>
                Slot
                <select
                  value={saveSlot}
                  onChange={(e) => {
                    const slot = Number(e.target.value)
                    setSaveSlot(slot)
                    setSaveName((n) => (n.startsWith('Preset ') ? `Preset ${slot}` : n))
                  }}
                >
                  {Array.from({ length: 12 }, (_, i) => i + 1).map((slot) => (
                    <option key={slot} value={slot}>
                      {slot}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                Name
                <input
                  type="text"
                  maxLength={128}
                  value={saveName}
                  onChange={(e) => setSaveName(e.target.value)}
                />
              </label>
              <button type="button" className="btn-secondary" disabled={busy} onClick={() => void saveToPreset()}>
                Save snapshot
              </button>
            </div>
          </div>

          {status && <p className="status-line">{status}</p>}
        </div>
      )}
    </section>
  )
}
