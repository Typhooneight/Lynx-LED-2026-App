import { apiFetch } from '../auth/api'

export type DeviceSummary = {
  id: string
  serial: string
  device_type?: string | null
  display_name?: string | null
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

export type ColourGroupKind = 'rgb' | 'rgbw'
export type ColourGroupMode = 'static' | 'cycle'

export type ColourGroup = {
  id: string
  kind: ColourGroupKind
  channels: number[]
  mode: ColourGroupMode
  period_ms: number | null
  palette: number[][] | null
}

export type DeviceState = {
  master: number
  power_on: boolean
  active_preset: number | null
  fade_ms: number
  channels: number[]
  channel_names: string[] | null
  colour_groups: ColourGroup[]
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

export type InventoryDevice = {
  id: string
  serial: string
  device_type?: string | null
  device_type_label?: string | null
  display_name?: string | null
  status: string
  connection_status?: string | null
  connection_status_label?: string | null
  connection_status_updated_at?: number | null
  owner_user_id?: string | null
  owner_email?: string | null
  owner_display_name?: string | null
  firmware_version?: string | null
  last_seen_at?: number | null
  claimed_at?: number | null
  created_at?: number
  hw_revision?: string | null
  notes?: string | null
}

export type DeviceTypeCatalogEntry = {
  device_type: string
  label: string
  builtin: boolean
  raw_state: boolean
}

export type ClaimQr = {
  secret: string
  expires_at: string
  /** Opaque lynxdevices:claim:… payload for QR encoding (not a web URL). */
  qr_payload: string
  qr?: {
    v: number
    kind: string
    device_id: string
    claim_secret: string
  }
}

export type OtaTarget = {
  id: string
  scope: 'fleet' | 'device' | string
  mode?: 'target' | 'hold' | string
  device_id?: string | null
  device_type?: string | null
  device_serial?: string | null
  device_display_name?: string | null
  device_firmware_version?: string | null
  device_status?: string | null
  release_tag: string
  version: string
  manifest_url?: string | null
  artifact_url?: string | null
  sha256?: string | null
  min_hw?: string | null
  set_by_user_id?: string | null
  set_by_email?: string | null
  set_at?: number | null
  is_active: boolean
}

export type OtaAutoPolicy = {
  enabled: boolean
  allow_prerelease: boolean
  min_interval_ms: number
  github_cache_ttl_ms: number
}

export type OtaNudgeResult = {
  device_id: string
  cmd_id: string
  serial?: string
}

export type ShareInvite = {
  id: string
  max_uses: number
  use_count: number
  expires_at: number
  revoked_at: number | null
  created_at: number
  active: boolean
}

export type DeviceShare = {
  id: string
  user_id: string
  email?: string | null
  display_name?: string | null
  created_at: number
  revoked_at: number | null
  active: boolean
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

/** Clean product token for default display names (matches firmware / iOS). */
export function productNameToken(deviceType?: string | null): string {
  const key = (deviceType ?? '').toLowerCase()
  switch (key) {
    case 'lynx_poolman':
    case 'lynx_pool':
      return 'PoolMan'
    case 'lynx_green_thumb':
    case 'lynx_greenthumb':
    case 'lynx_garden':
    case 'lynx_watering':
    case 'lynx_garden_water':
      return 'GreenThumb'
    case 'lynx_led':
      return 'LED'
    default:
      if (key.includes('pool')) return 'PoolMan'
      if (
        key.includes('garden') ||
        key.includes('water') ||
        key.includes('green') ||
        key.includes('automation')
      ) {
        return 'GreenThumb'
      }
      if (key.includes('led')) return 'LED'
      return 'Lynx'
  }
}

/** `{PoolMan|LED|Lynx}-{last4 serial}` when Ace Host has no display_name yet. */
export function defaultDisplayName(
  serial: string,
  deviceType?: string | null,
): string {
  const token = productNameToken(deviceType)
  const s = serial.trim().toUpperCase()
  if (s.length < 4) return token
  return `${token}-${s.slice(-4)}`
}

export function deviceLabel(
  d: Pick<DeviceSummary, 'serial' | 'display_name'> & { device_type?: string | null },
): string {
  const name =
    d.display_name?.trim() || defaultDisplayName(d.serial, d.device_type)
  return name ? `${name} (${d.serial})` : d.serial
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

export async function setChannelNames(
  deviceId: string,
  channelNames: string[],
): Promise<{ ok?: boolean; channel_names?: string[]; error?: string; message?: string }> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/channel-names`, {
    method: 'PATCH',
    body: JSON.stringify({ channel_names: channelNames }),
  })
  return parseJson(res)
}

export async function renameDevice(
  deviceId: string,
  displayName: string | null,
): Promise<{
  ok?: boolean
  display_name?: string | null
  serial?: string
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}`, {
    method: 'PATCH',
    body: JSON.stringify({ display_name: displayName }),
  })
  return parseJson(res)
}

export async function claimDevice(
  deviceId: string,
  claimSecret: string,
): Promise<{
  device_id?: string
  serial?: string
  status?: string
  owner_user_id?: string
  provisioning?: {
    mode?: string
    ap_ssid_prefix?: string
    device_token?: string
    http?: {
      api_base?: string
      device_id?: string
      auth?: string
      paths?: Record<string, string>
      logical_topics?: Record<string, string>
    }
  }
  error?: string
  message?: string
}> {
  const res = await apiFetch('/devices/claim', {
    method: 'POST',
    body: JSON.stringify({
      v: 1,
      kind: 'claim',
      device_id: deviceId,
      claim_secret: claimSecret,
    }),
  })
  return parseJson(res)
}

export async function createShareInvite(
  deviceId: string,
  maxUses = 1,
): Promise<{
  ok?: boolean
  invite?: {
    id: string
    device_id: string
    serial: string
    secret: string
    max_uses: number
    expires_at: string
    qr_url: string
  }
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/shares`, {
    method: 'POST',
    body: JSON.stringify({ max_uses: maxUses }),
  })
  return parseJson(res)
}

export async function acceptShareInvite(
  deviceId: string,
  inviteSecret: string,
): Promise<{
  ok?: boolean
  device_id?: string
  serial?: string
  access?: string
  share_id?: string
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/shares/accept`, {
    method: 'POST',
    body: JSON.stringify({
      v: 1,
      kind: 'share',
      invite_secret: inviteSecret,
    }),
  })
  return parseJson(res)
}

export async function listShares(deviceId: string): Promise<{
  device_id?: string
  serial?: string
  invites?: ShareInvite[]
  shares?: DeviceShare[]
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/shares`)
  return parseJson(res)
}

export async function revokeShare(
  deviceId: string,
  payload: { invite_id?: string; share_id?: string; user_id?: string },
): Promise<{ ok?: boolean; error?: string; message?: string }> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/shares/revoke`, {
    method: 'POST',
    body: JSON.stringify(payload),
  })
  return parseJson(res)
}

export async function listInventory(deviceType?: string | null): Promise<{
  devices: InventoryDevice[]
  device_types: DeviceTypeCatalogEntry[]
  filter?: { device_type?: string | null }
  error?: string
  message?: string
}> {
  const qs =
    deviceType && deviceType.trim() !== ''
      ? `?device_type=${encodeURIComponent(deviceType.trim())}`
      : ''
  const res = await apiFetch(`/admin/devices${qs}`)
  const body = await parseJson<{
    devices: InventoryDevice[]
    device_types?: DeviceTypeCatalogEntry[]
    filter?: { device_type?: string | null }
  }>(res)
  if (!res.ok) {
    return {
      devices: [],
      device_types: body.device_types ?? [],
      error: body.error,
      message: body.message,
    }
  }
  return {
    devices: body.devices ?? [],
    device_types: body.device_types ?? [],
    filter: body.filter,
  }
}

export async function listOtaTargets(includeInactive = false): Promise<{
  fleet: OtaTarget | null
  fleets: OtaTarget[]
  devices: OtaTarget[]
  holds: OtaTarget[]
  targets: OtaTarget[]
  auto?: OtaAutoPolicy
  error?: string
  message?: string
}> {
  const q = includeInactive ? '?include_inactive=1' : ''
  const res = await apiFetch(`/admin/ota/targets${q}`)
  const body = await parseJson<{
    fleet: OtaTarget | null
    fleets?: OtaTarget[]
    devices: OtaTarget[]
    holds?: OtaTarget[]
    targets: OtaTarget[]
    auto?: OtaAutoPolicy
  }>(res)
  if (!res.ok) {
    return {
      fleet: null,
      fleets: [],
      devices: [],
      holds: [],
      targets: [],
      error: body.error,
      message: body.message,
    }
  }
  return {
    fleet: body.fleet ?? null,
    fleets: body.fleets ?? (body.fleet ? [body.fleet] : []),
    devices: body.devices ?? [],
    holds: body.holds ?? [],
    targets: body.targets ?? [],
    auto: body.auto,
  }
}

export async function setOtaTarget(input: {
  scope: 'fleet' | 'device'
  mode?: 'target' | 'hold'
  device_id?: string
  device_type?: string
  release_tag?: string
  version?: string
  manifest_url?: string
  artifact_url?: string
  sha256?: string
  min_hw?: string
  nudge?: boolean
}): Promise<{
  ok?: boolean
  target?: OtaTarget
  nudged?: OtaNudgeResult[]
  error?: string
  message?: string
}> {
  const res = await apiFetch('/admin/ota/targets', {
    method: 'POST',
    body: JSON.stringify(input),
  })
  return parseJson(res)
}

export async function getOtaAuto(): Promise<{
  ok?: boolean
  auto?: OtaAutoPolicy
  error?: string
  message?: string
}> {
  const res = await apiFetch('/admin/ota/auto')
  return parseJson(res)
}

export async function putOtaAuto(input: Partial<OtaAutoPolicy>): Promise<{
  ok?: boolean
  auto?: OtaAutoPolicy
  error?: string
  message?: string
}> {
  const res = await apiFetch('/admin/ota/auto', {
    method: 'PUT',
    body: JSON.stringify(input),
  })
  return parseJson(res)
}

export async function nudgeOtaTarget(targetId: string): Promise<{
  ok?: boolean
  target_id?: string
  nudged?: OtaNudgeResult[]
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/admin/ota/targets/${encodeURIComponent(targetId)}/nudge`, {
    method: 'POST',
    body: '{}',
  })
  return parseJson(res)
}

export async function deactivateOtaTarget(targetId: string): Promise<{
  ok?: boolean
  target_id?: string
  is_active?: boolean
  error?: string
  message?: string
}> {
  const res = await apiFetch(
    `/admin/ota/targets/${encodeURIComponent(targetId)}/deactivate`,
    {
      method: 'POST',
      body: '{}',
    },
  )
  return parseJson(res)
}

export async function enqueueCommand(
  deviceId: string,
  op: string,
  payload: Record<string, unknown> = {},
): Promise<CommandResult & { stopped_cycles?: Array<{ id: string; group_id: string; mode: string }> }> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/commands`, {
    method: 'POST',
    body: JSON.stringify({ op, payload }),
  })
  return parseJson(res)
}

export async function putColourGroups(
  deviceId: string,
  colourGroups: ColourGroup[],
): Promise<{
  ok?: boolean
  colour_groups?: ColourGroup[]
  commands?: Array<{ id: string; op: string; group_id: string; mode: string }>
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/colour-groups`, {
    method: 'PUT',
    body: JSON.stringify({ colour_groups: colourGroups }),
  })
  return parseJson(res)
}

export async function setColourCycle(
  deviceId: string,
  input: {
    group_id: string
    mode: ColourGroupMode
    period_ms?: number | null
    palette?: number[][] | null
  },
): Promise<
  CommandResult & {
    colour_groups?: ColourGroup[]
  }
> {
  const res = await apiFetch(`/devices/${encodeURIComponent(deviceId)}/colour-cycle`, {
    method: 'POST',
    body: JSON.stringify(input),
  })
  return parseJson(res)
}

export function emptyColourGroup(id = 'g1', kind: ColourGroupKind = 'rgb'): ColourGroup {
  return {
    id,
    kind,
    channels: kind === 'rgb' ? [0, 1, 2] : [0, 1, 2, 3],
    mode: 'static',
    period_ms: null,
    palette: null,
  }
}

export function defaultPalette(kind: ColourGroupKind): number[][] {
  if (kind === 'rgbw') {
    return [
      [4095, 0, 0, 0],
      [0, 4095, 0, 0],
      [0, 0, 4095, 0],
      [4095, 4095, 4095, 1024],
    ]
  }
  return [
    [4095, 0, 0],
    [0, 4095, 0],
    [0, 0, 4095],
    [4095, 4095, 0],
    [0, 4095, 4095],
    [4095, 0, 4095],
  ]
}

export function emptyChannels(): number[] {
  return Array.from({ length: 16 }, () => 0)
}

export function defaultChannelNames(): string[] {
  return Array.from({ length: 16 }, (_, i) => `Ch ${i}`)
}

export function clampChannel(n: number): number {
  if (!Number.isFinite(n)) return 0
  return Math.max(0, Math.min(4095, Math.round(n)))
}

export function clampMaster(n: number): number {
  if (!Number.isFinite(n)) return 0
  return Math.max(0, Math.min(100, Math.round(n)))
}

export type FirmwareReleaseAsset = {
  name: string
  url: string
  size?: number | null
}

export type FirmwareRelease = {
  tag: string
  name: string
  prerelease: boolean
  published_at?: string | null
  bin: FirmwareReleaseAsset
  manifest?: FirmwareReleaseAsset | null
  proxy_bin_url: string
}

export type FirmwareFlashDefaults = {
  chip: string
  board: string
  flash_mode: string
  flash_freq: string
  flash_size: string
  flash_offset: string
  flash_layout?: string
  baudrate: number
  upload_baudrate: number
  boot_note: string
  parts?: Array<{ name: string; offset: string }>
}

export type FirmwareFlashPart = {
  name: string
  offset: string
  size?: number | null
  proxy_url: string
}

export type FirmwareFlashPartsResponse = {
  ok?: boolean
  device_type?: string
  tag?: string
  chip?: string
  flash_mode?: string
  flash_freq?: string
  flash_size?: string
  baudrate?: number
  flash_layout?: string
  parts?: FirmwareFlashPart[]
  source?: string
  error?: string
  message?: string
}

export type FirmwareRepository = {
  device_type: string
  label: string
  owner: string
  repo: string
  full_name: string
  html_url: string
  bin_prefix: string
  hw_revision: string
  flash_defaults: FirmwareFlashDefaults
  builtin?: boolean
  releases?: FirmwareRelease[]
  warning?: string | null
  github_status?: number | null
}

export type FirmwareRepositoryInput = {
  device_type: string
  label?: string
  github_owner?: string
  owner?: string
  github_repo?: string
  repo?: string
  full_name?: string
  bin_prefix: string
  hw_revision?: string
  chip?: string
}

export async function addFirmwareRepository(input: FirmwareRepositoryInput): Promise<{
  ok?: boolean
  repository?: FirmwareRepository
  repositories?: FirmwareRepository[]
  error?: string
  message?: string
}> {
  const res = await apiFetch('/admin/firmware/repositories', {
    method: 'POST',
    body: JSON.stringify(input),
  })
  return parseJson(res)
}

export async function removeFirmwareRepository(deviceType: string): Promise<{
  ok?: boolean
  removed?: FirmwareRepository
  repositories?: FirmwareRepository[]
  error?: string
  message?: string
}> {
  const res = await apiFetch(
    `/admin/firmware/repositories/${encodeURIComponent(deviceType)}`,
    { method: 'DELETE' },
  )
  return parseJson(res)
}

export async function resetFirmwareRepositories(): Promise<{
  ok?: boolean
  repositories?: FirmwareRepository[]
  error?: string
  message?: string
}> {
  const res = await apiFetch('/admin/firmware/repositories/reset', {
    method: 'POST',
    body: '{}',
  })
  return parseJson(res)
}

export async function listFirmwareReleases(deviceType?: string): Promise<{
  device_type: string
  repositories: FirmwareRepository[]
  repo: string
  flash_defaults: FirmwareFlashDefaults | null
  releases: FirmwareRelease[]
  warning?: string | null
  github_authenticated?: boolean
  github_status?: number | null
  error?: string
  message?: string
}> {
  const qs =
    deviceType && deviceType.trim() !== ''
      ? `?device_type=${encodeURIComponent(deviceType.trim())}`
      : ''
  const res = await apiFetch(`/admin/firmware/releases${qs}`)
  const body = await parseJson<{
    device_type?: string
    repositories?: FirmwareRepository[]
    repo: string
    flash_defaults: FirmwareFlashDefaults
    releases: FirmwareRelease[]
    warning?: string
    github_authenticated?: boolean
    github_status?: number | null
  }>(res)
  if (!res.ok) {
    return {
      device_type: deviceType ?? 'lynx_led',
      repositories: [],
      repo: '',
      flash_defaults: null,
      releases: [],
      error: body.error,
      message: body.message,
    }
  }
  return {
    device_type: body.device_type ?? deviceType ?? 'lynx_led',
    repositories: body.repositories ?? [],
    repo: body.repo ?? '',
    flash_defaults: body.flash_defaults ?? null,
    releases: body.releases ?? [],
    warning: body.warning ?? null,
    github_authenticated: body.github_authenticated === true,
    github_status: body.github_status ?? null,
  }
}

/** Download a Release .bin via the Ace Host proxy (staff session). */
export async function fetchFirmwareReleaseBin(
  tag: string,
  deviceType = 'lynx_led',
): Promise<{
  data?: Uint8Array
  error?: string
  message?: string
}> {
  const qs = `?device_type=${encodeURIComponent(deviceType)}`
  const res = await apiFetch(
    `/admin/firmware/releases/${encodeURIComponent(tag)}/bin${qs}`,
  )
  if (!res.ok) {
    const body = await parseJson(res)
    return { error: body.error ?? 'download_failed', message: body.message }
  }
  const buf = await res.arrayBuffer()
  return { data: new Uint8Array(buf) }
}

export async function fetchFirmwareFlashParts(
  tag: string,
  deviceType: string,
): Promise<FirmwareFlashPartsResponse> {
  const qs = `?device_type=${encodeURIComponent(deviceType)}`
  const res = await apiFetch(
    `/admin/firmware/releases/${encodeURIComponent(tag)}/flash-parts${qs}`,
  )
  const body = await parseJson<FirmwareFlashPartsResponse>(res)
  if (!res.ok) {
    return {
      error: body.error ?? 'flash_parts_failed',
      message: body.message,
    }
  }
  return body
}

export async function fetchFirmwareReleaseAsset(
  tag: string,
  deviceType: string,
  name: string,
): Promise<{
  data?: Uint8Array
  error?: string
  message?: string
}> {
  const qs = `?device_type=${encodeURIComponent(deviceType)}&name=${encodeURIComponent(name)}`
  const res = await apiFetch(
    `/admin/firmware/releases/${encodeURIComponent(tag)}/asset${qs}`,
  )
  if (!res.ok) {
    const body = await parseJson(res)
    return { error: body.error ?? 'download_failed', message: body.message }
  }
  const buf = await res.arrayBuffer()
  return { data: new Uint8Array(buf) }
}

export async function registerDevice(input: {
  serial?: string
  device_type?: string
  hw_revision?: string
  notes?: string
  display_name?: string
}): Promise<{
  device_id?: string
  serial?: string
  status?: string
  device_type?: string
  display_name?: string
  connection_status?: string
  claim?: ClaimQr
  provisioning_blob?: Record<string, string>
  error?: string
  message?: string
}> {
  const res = await apiFetch('/admin/devices/register', {
    method: 'POST',
    body: JSON.stringify(input),
  })
  return parseJson(res)
}

/** Rotate claim secret for a pre_provisioned device; returns fresh qr_payload once. */
export async function reissueClaim(deviceId: string): Promise<{
  device_id?: string
  serial?: string
  status?: string
  claim?: ClaimQr
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/admin/devices/${encodeURIComponent(deviceId)}/reissue-claim`, {
    method: 'POST',
    body: '{}',
  })
  return parseJson(res)
}

/** Remove device registration from Ace Host (frees serial). */
export async function unregisterDevice(deviceId: string): Promise<{
  ok?: boolean
  unregistered?: boolean
  device_id?: string
  serial?: string
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/admin/devices/${encodeURIComponent(deviceId)}/unregister`, {
    method: 'POST',
    body: '{}',
  })
  return parseJson(res)
}

export async function issueDeviceToken(deviceId: string): Promise<{
  device_id?: string
  serial?: string
  status?: string
  device_token?: string
  http?: Record<string, unknown>
  error?: string
  message?: string
}> {
  const res = await apiFetch(`/admin/devices/${encodeURIComponent(deviceId)}/issue-token`, {
    method: 'POST',
    body: '{}',
  })
  return parseJson(res)
}
