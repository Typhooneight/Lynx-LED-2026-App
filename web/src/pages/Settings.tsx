import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import {
  createShareInvite,
  defaultChannelNames,
  defaultPalette,
  deviceLabel,
  emptyColourGroup,
  getDeviceState,
  listShares,
  putColourGroups,
  renameDevice,
  revokeShare,
  setChannelNames,
  setFade,
  type ColourGroup,
  type ColourGroupKind,
  type DeviceShare,
  type DeviceSummary,
  type ShareInvite,
} from '../api/devices'
import DevicePicker from '../components/DevicePicker'

export default function Settings() {
  const [device, setDevice] = useState<DeviceSummary | null>(null)
  const [displayName, setDisplayName] = useState('')
  const [fadeMs, setFadeMs] = useState(1000)
  const [names, setNames] = useState<string[]>(defaultChannelNames())
  const [groups, setGroups] = useState<ColourGroup[]>([])
  const [invites, setInvites] = useState<ShareInvite[]>([])
  const [shares, setShares] = useState<DeviceShare[]>([])
  const [inviteUrl, setInviteUrl] = useState<string | null>(null)
  const [maxUses, setMaxUses] = useState(1)
  const [status, setStatus] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const isOwner = device?.access === 'owner' || device?.access === 'staff'

  const load = useCallback(async (d: DeviceSummary) => {
    setError(null)
    setInviteUrl(null)
    setDisplayName(d.display_name ?? '')
    setFadeMs(d.state?.fade_ms ?? 1000)
    const stateRes = await getDeviceState(d.id)
    if (stateRes.state) {
      setFadeMs(stateRes.state.fade_ms ?? 1000)
      if (Array.isArray(stateRes.state.channel_names) && stateRes.state.channel_names.length === 16) {
        setNames(stateRes.state.channel_names.map((n) => String(n)))
      } else {
        setNames(defaultChannelNames())
      }
      setGroups(
        Array.isArray(stateRes.state.colour_groups)
          ? stateRes.state.colour_groups.map((g) => ({
              ...g,
              palette: g.palette ?? defaultPalette(g.kind),
              period_ms: g.period_ms ?? 3000,
              mode: 'static',
            }))
          : [],
      )
    } else {
      setGroups([])
    }
    if (d.access === 'owner' || d.access === 'staff') {
      const shareRes = await listShares(d.id)
      if (!shareRes.error) {
        setInvites(shareRes.invites ?? [])
        setShares(shareRes.shares ?? [])
      } else {
        setInvites([])
        setShares([])
      }
    } else {
      setInvites([])
      setShares([])
    }
  }, [])

  useEffect(() => {
    if (!device) return
    void load(device)
  }, [device, load])

  async function saveRename() {
    if (!device || !isOwner) return
    setBusy(true)
    setError(null)
    try {
      const res = await renameDevice(device.id, displayName.trim() || null)
      if (res.error) {
        setError(res.message ?? res.error)
        return
      }
      setStatus(`Renamed to ${res.display_name ?? device.serial}`)
      setDevice({ ...device, display_name: res.display_name ?? null })
    } finally {
      setBusy(false)
    }
  }

  async function saveFade() {
    if (!device) return
    setBusy(true)
    setError(null)
    try {
      const res = await setFade(device.id, Math.max(0, Math.round(fadeMs)))
      if (res.error) {
        setError(res.message ?? res.error)
        return
      }
      setStatus(`Fade default set to ${res.fade_ms ?? fadeMs} ms`)
    } finally {
      setBusy(false)
    }
  }

  async function saveNames() {
    if (!device) return
    setBusy(true)
    setError(null)
    try {
      const res = await setChannelNames(device.id, names)
      if (res.error) {
        setError(res.message ?? res.error)
        return
      }
      if (res.channel_names) setNames(res.channel_names)
      setStatus('Channel names saved')
    } finally {
      setBusy(false)
    }
  }

  function updateGroup(index: number, patch: Partial<ColourGroup>) {
    setGroups((prev) => {
      const next = [...prev]
      const cur = { ...next[index], ...patch }
      if (patch.kind && patch.kind !== prev[index].kind) {
        const len = patch.kind === 'rgb' ? 3 : 4
        const channels = [...(cur.channels ?? [])].slice(0, len)
        while (channels.length < len) channels.push(channels.length)
        cur.channels = channels
        cur.palette = defaultPalette(patch.kind)
      }
      next[index] = cur
      return next
    })
  }

  function setGroupChannel(index: number, chIndex: number, value: number) {
    setGroups((prev) => {
      const next = [...prev]
      const channels = [...next[index].channels]
      channels[chIndex] = Math.max(0, Math.min(15, Math.round(value)))
      next[index] = { ...next[index], channels }
      return next
    })
  }

  async function saveGroups() {
    if (!device) return
    setBusy(true)
    setError(null)
    try {
      const payload: ColourGroup[] = groups.map((g) => ({
        id: g.id.trim() || 'g1',
        kind: g.kind,
        channels: g.channels,
        mode: 'static',
        period_ms: null,
        palette: g.palette && g.palette.length > 0 ? g.palette : defaultPalette(g.kind),
      }))
      const res = await putColourGroups(device.id, payload)
      if (res.error) {
        setError(res.message ?? res.error)
        return
      }
      if (res.colour_groups) {
        setGroups(
          res.colour_groups.map((g) => ({
            ...g,
            palette: g.palette ?? defaultPalette(g.kind),
            period_ms: g.period_ms ?? 3000,
          })),
        )
      }
      setStatus(`Saved ${res.colour_groups?.length ?? payload.length} colour group(s)`)
    } finally {
      setBusy(false)
    }
  }

  async function onCreateInvite() {
    if (!device || !isOwner) return
    setBusy(true)
    setError(null)
    try {
      const res = await createShareInvite(device.id, maxUses)
      if (res.error || !res.invite) {
        setError(res.message ?? res.error ?? 'Could not create invite')
        return
      }
      setInviteUrl(res.invite.qr_url)
      setStatus('Share invite created (secret shown once in URL)')
      const list = await listShares(device.id)
      setInvites(list.invites ?? [])
      setShares(list.shares ?? [])
    } finally {
      setBusy(false)
    }
  }

  async function onRevokeInvite(id: string) {
    if (!device) return
    setBusy(true)
    try {
      await revokeShare(device.id, { invite_id: id })
      const list = await listShares(device.id)
      setInvites(list.invites ?? [])
      setShares(list.shares ?? [])
      setStatus('Invite revoked')
    } finally {
      setBusy(false)
    }
  }

  async function onRevokeShare(id: string) {
    if (!device) return
    setBusy(true)
    try {
      await revokeShare(device.id, { share_id: id })
      const list = await listShares(device.id)
      setInvites(list.invites ?? [])
      setShares(list.shares ?? [])
      setStatus('Share revoked')
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="page">
      <h1>Settings</h1>
      <p className="lede">
        Name outputs, set fade defaults, define RGB/RGBW colour groups for cycle effects, rename
        devices you own, and create share invites.
      </p>

      <DevicePicker onChange={setDevice} />

      {!device ? null : (
        <div className="control-panel">
          <p className="muted-note">
            Editing <strong>{deviceLabel(device)}</strong> · {device.status} · {device.access}
          </p>

          {isOwner ? (
            <div className="settings-block">
              <h2 className="subhead">Device name</h2>
              <div className="fade-row">
                <label className="inline-field">
                  Display name
                  <input
                    type="text"
                    value={displayName}
                    maxLength={128}
                    onChange={(e) => setDisplayName(e.target.value)}
                    placeholder={device.serial}
                  />
                </label>
                <button
                  type="button"
                  className="btn-secondary"
                  disabled={busy}
                  onClick={() => void saveRename()}
                >
                  Save name
                </button>
              </div>
            </div>
          ) : null}

          <div className="settings-block">
            <h2 className="subhead">Fade default</h2>
            <div className="fade-row">
              <label className="inline-field">
                fade_ms
                <input
                  className="num-md"
                  type="number"
                  min={0}
                  max={120000}
                  value={fadeMs}
                  onChange={(e) => setFadeMs(Number(e.target.value))}
                />
              </label>
              <button
                type="button"
                className="btn-secondary"
                disabled={busy}
                onClick={() => void saveFade()}
              >
                Save fade
              </button>
            </div>
          </div>

          <div className="settings-block">
            <h2 className="subhead">Output / channel names</h2>
            <div className="channel-name-grid">
              {names.map((name, i) => (
                <label key={i} className="channel-name-row">
                  <span>Ch {i}</span>
                  <input
                    type="text"
                    maxLength={64}
                    value={name}
                    onChange={(e) => {
                      const next = [...names]
                      next[i] = e.target.value
                      setNames(next)
                    }}
                  />
                </label>
              ))}
            </div>
            <button
              type="button"
              className="btn-secondary"
              disabled={busy}
              onClick={() => void saveNames()}
            >
              Save channel names
            </button>
          </div>

          <div className="settings-block">
            <h2 className="subhead">Colour groups (RGB / RGBW)</h2>
            <p className="muted-note">
              Map channel indexes into groups. Levels can then start a cycle (period + palette).
              Saving here stores static group defs; start/stop cycle from Levels.
            </p>
            {groups.length === 0 ? (
              <p className="muted-note">No groups configured.</p>
            ) : (
              <div className="group-editor-list">
                {groups.map((g, gi) => (
                  <div key={`${g.id}-${gi}`} className="group-editor">
                    <div className="fade-row">
                      <label className="inline-field">
                        Id
                        <input
                          type="text"
                          maxLength={64}
                          value={g.id}
                          onChange={(e) => updateGroup(gi, { id: e.target.value })}
                        />
                      </label>
                      <label className="inline-field">
                        Kind
                        <select
                          value={g.kind}
                          onChange={(e) =>
                            updateGroup(gi, { kind: e.target.value as ColourGroupKind })
                          }
                        >
                          <option value="rgb">RGB</option>
                          <option value="rgbw">RGBW</option>
                        </select>
                      </label>
                      <button
                        type="button"
                        className="btn-secondary"
                        disabled={busy}
                        onClick={() => setGroups((prev) => prev.filter((_, i) => i !== gi))}
                      >
                        Remove
                      </button>
                    </div>
                    <div className="fade-row">
                      {g.channels.map((ch, ci) => (
                        <label key={ci} className="inline-field">
                          {g.kind === 'rgbw'
                            ? ['R', 'G', 'B', 'W'][ci]
                            : ['R', 'G', 'B'][ci]}{' '}
                          ch#
                          <input
                            className="num-sm"
                            type="number"
                            min={0}
                            max={15}
                            value={ch}
                            onChange={(e) => setGroupChannel(gi, ci, Number(e.target.value))}
                          />
                        </label>
                      ))}
                    </div>
                    <p className="muted-note">
                      Default palette: {g.palette?.length ?? 0} colours (used when Levels starts
                      cycle).
                    </p>
                  </div>
                ))}
              </div>
            )}
            <div className="fade-row">
              <button
                type="button"
                className="btn-secondary"
                disabled={busy || groups.length >= 8}
                onClick={() =>
                  setGroups((prev) => [
                    ...prev,
                    emptyColourGroup(`g${prev.length + 1}`, 'rgb'),
                  ])
                }
              >
                Add RGB group
              </button>
              <button
                type="button"
                className="btn-secondary"
                disabled={busy || groups.length >= 8}
                onClick={() =>
                  setGroups((prev) => [
                    ...prev,
                    emptyColourGroup(`g${prev.length + 1}`, 'rgbw'),
                  ])
                }
              >
                Add RGBW group
              </button>
              <button
                type="button"
                className="btn-primary"
                disabled={busy}
                onClick={() => void saveGroups()}
              >
                Save colour groups
              </button>
            </div>
          </div>

          {isOwner ? (
            <div className="settings-block">
              <h2 className="subhead">Share access</h2>
              <p className="muted-note">
                Create a short-lived invite QR URL. Invitees get Standard control of this device
                only.
              </p>
              <div className="fade-row">
                <label className="inline-field">
                  Max uses
                  <input
                    className="num-sm"
                    type="number"
                    min={1}
                    max={10}
                    value={maxUses}
                    onChange={(e) => setMaxUses(Math.max(1, Math.min(10, Number(e.target.value))))}
                  />
                </label>
                <button
                  type="button"
                  className="btn-primary"
                  disabled={busy}
                  onClick={() => void onCreateInvite()}
                >
                  Generate share invite
                </button>
              </div>
              {inviteUrl ? (
                <div className="secret-once">
                  <span>Share URL (secret once)</span>
                  <code className="secret-value wrap">{inviteUrl}</code>
                  <button
                    type="button"
                    className="btn-secondary"
                    onClick={() => void navigator.clipboard?.writeText(inviteUrl)}
                  >
                    Copy URL
                  </button>
                </div>
              ) : null}

              {invites.length > 0 ? (
                <div className="share-list">
                  <h3 className="subhead">Invites</h3>
                  <ul>
                    {invites.map((inv) => (
                      <li key={inv.id}>
                        <span>
                          {inv.active ? 'active' : 'ended'} · {inv.use_count}/{inv.max_uses} uses ·
                          expires {new Date(inv.expires_at).toLocaleString()}
                        </span>
                        {inv.active ? (
                          <button
                            type="button"
                            className="btn-secondary"
                            disabled={busy}
                            onClick={() => void onRevokeInvite(inv.id)}
                          >
                            Revoke
                          </button>
                        ) : null}
                      </li>
                    ))}
                  </ul>
                </div>
              ) : null}

              {shares.length > 0 ? (
                <div className="share-list">
                  <h3 className="subhead">People with access</h3>
                  <ul>
                    {shares.map((s) => (
                      <li key={s.id}>
                        <span>
                          {s.email ?? s.user_id}
                          {s.active ? '' : ' (revoked)'}
                        </span>
                        {s.active ? (
                          <button
                            type="button"
                            className="btn-secondary"
                            disabled={busy}
                            onClick={() => void onRevokeShare(s.id)}
                          >
                            Revoke
                          </button>
                        ) : null}
                      </li>
                    ))}
                  </ul>
                </div>
              ) : null}
            </div>
          ) : null}

          <p className="muted-note">
            Account password: <Link to="/change-password">Change password</Link>
          </p>

          {error ? <p className="form-error">{error}</p> : null}
          {status ? <p className="status-line">{status}</p> : null}
        </div>
      )}
    </section>
  )
}
