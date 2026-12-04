import { apiFetch } from '../auth/api'

export type DeviceSummary = {
  id: string
  serial: string
  status: string
  access: 'owner' | 'shared' | 'staff' | string
  firmware_version?: string | null
  last_seen_at?: number | null
  notes?: string | null
  hw_revision?: string | null
  state: {
    master: number
    power_on: boolean
    active_preset: number | null
    fade_ms: number
    updated_at: number | null
  }
}

export type DeviceState = {
  master: number
  power_on: boolean
  active_preset: number | null
  fade_ms: number
  channels: number[]
  channel_names: string[] | null
  colour_groups: unknown[]
  updated_at: number | null
}

export type PresetSlot = {
  id?: string | null
  slot: number
  name: string
  channels: number[]
  master: number | null
  updated_at: number | null
  exists: boolean
}

export type CommandResult = {
  ok?: boolean
  command?: {
    id: string
    device_id: string
    op: string
    created_at: number
    expires_at: number | null
  }
  error?: string
  message?: string
}

const DEVICE_KEY = 'lynx_selected_device_id'

export function getSelectedDeviceId(): string | null {
  try {
    return localStorage.getItem(DEVICE_KEY)
  } catch {
    return null
  }
}

export function setSelectedDeviceId(id: string | null): void {
  try {
    if (id) localStorage.setItem(DEVICE_KEY, id)
    else localStorage.removeItem(DEVICE_KEY)
  } catch {
    /* ignore */
  }
}

async function parseJson<T>(res: Response): Promise<T & { error?: string; message?: string }> {
  try {
    return (await res.json()) as T & { error?: string; message?: string }
  } catch {
    return { error: 'bad_response', message: `HTTP ${res.status}` } as T & {
      error?: string
      message?: string
    }
  }
}

export async function listMyDevices(): Promise<{
  devices: DeviceSummary[]
  error?: string
  message?: string
}> {
  const res = await apiFetch('/devices')
  const body = await parseJson<{ devices: DeviceSummary[] }>(res)
  if (!res.ok) {
    return { devices: [], error: body.error, message: body.message }
  }
  return { devices: body.devices ?? [] }
}

export async function getDeviceState(deviceId: string): Promise<{
  device_id?: string
  serial?: string
  status?: string
  access?: string
  state?: DeviceState
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/state`)
  return parseJson(res)
}

export async function listPresets(deviceId: string): Promise<{
  device_id?: string
  serial?: string
  fade_ms?: number
  power_on?: boolean
  active_preset?: number | null
  presets?: PresetSlot[]
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/presets`)
  return parseJson(res)
}

export async function savePreset(
  deviceId: string,
  slot: number,
  data: { name: string; channels: number[]; master: number | null },
): Promise<{ ok?: boolean; preset?: PresetSlot; error?: string; message?: string }> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/presets/${slot}`, {
    method: 'PUT',
    body: JSON.stringify(data),
  })
  return parseJson(res)
}

export async function setFade(
  deviceId: string,
  fadeMs: number,
): Promise<CommandResult & { fade_ms?: number }> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/fade`, {
    method: 'PATCH',
    body: JSON.stringify({ fade_ms: fadeMs }),
  })
  return parseJson(res)
}

export async function enqueueCommand(
  deviceId: string,
  op: string,
  payload: Record<string, unknown> = {},
): Promise<CommandResult> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/commands`, {
    method: 'POST',
    body: JSON.stringify({ op, payload }),
  })
  return parseJson(res)
}

export function emptyChannels(): number[] {
  return Array.from({ length: 16 }, () => 0)
}

export function clampChannel(n: number): number {
  if (!Number.isFinite(n)) return 0
  return Math.max(0, Math.min(4095, Math.round(n)))
}

export function clampMaster(n: number): number {
  if (!Number.isFinite(n)) return 0
  return Math.max(0, Math.min(100, Math.round(n)))
}
