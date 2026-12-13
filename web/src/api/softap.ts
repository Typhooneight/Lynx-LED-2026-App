/** SoftAP Wi‑Fi handoff (device-identity contract §7.2). */

import { DEFAULT_API_BASE as CANONICAL_API_BASE } from '../config/paths'

export const SOFTAP_BASE = 'http://192.168.4.1'
export const SOFTAP_PROVISION_PATH = '/'
export const DEFAULT_API_BASE = CANONICAL_API_BASE
export const AP_SSID_PREFIX = 'Lynx-'

export type SoftApProvisionPayload = {
  wifi_ssid: string
  wifi_password: string
  device_id: string
  device_token: string
  api_base: string
}

export type SoftApProbeResult =
  | { ok: true; detail: string }
  | { ok: false; reason: 'unreachable' | 'mixed_content' | 'error'; detail: string }

export type SoftApPostResult =
  | { ok: true; mode: 'fetch'; status: number; bodyText?: string }
  | {
      ok: false
      mode: 'fetch'
      reason: 'unreachable' | 'mixed_content' | 'http_error' | 'error'
      detail: string
      status?: number
    }

/** Match firmware `lynx::wifi::softApSsid` — Lynx- + last 4 of serial (or short id). */
export function softApSsidFromSerial(serial: string): string {
  const cleaned = serial.trim()
  const suffix = cleaned.length > 4 ? cleaned.slice(-4) : cleaned || '????'
  return `${AP_SSID_PREFIX}${suffix}`
}

export function softApProvisionUrl(): string {
  return `${SOFTAP_BASE}${SOFTAP_PROVISION_PATH}`
}

function isLikelyMixedContent(err: unknown): boolean {
  const msg = err instanceof Error ? err.message : String(err)
  const lower = msg.toLowerCase()
  return (
    lower.includes('mixed content') ||
    lower.includes('insecure') ||
    (typeof window !== 'undefined' &&
      window.location.protocol === 'https:' &&
      (lower.includes('failed to fetch') || lower.includes('networkerror')))
  )
}

/**
 * Probe SoftAP before POST. From an HTTPS PWA this often fails (mixed content);
 * callers should treat failure as “join Lynx-XXXX first” + manual steps.
 */
export async function probeSoftAp(timeoutMs = 4000): Promise<SoftApProbeResult> {
  const ctrl = new AbortController()
  const timer = window.setTimeout(() => ctrl.abort(), timeoutMs)
  try {
    const res = await fetch(softApProvisionUrl(), {
      method: 'GET',
      mode: 'cors',
      cache: 'no-store',
      signal: ctrl.signal,
    })
    return {
      ok: true,
      detail: `SoftAP responded HTTP ${res.status}`,
    }
  } catch (err) {
    if (isLikelyMixedContent(err) && window.location.protocol === 'https:') {
      return {
        ok: false,
        reason: 'mixed_content',
        detail:
          'This browser blocks HTTPS pages from talking to http://192.168.4.1. Join Lynx-… then use Submit — we fall back to a top-level form POST Safari allows.',
      }
    }
    return {
      ok: false,
      reason: 'unreachable',
      detail:
        'Cannot reach 192.168.4.1. Join the device Wi‑Fi (Lynx-XXXX), wait a few seconds, then try again. Leave mobile data on if your phone asks.',
    }
  } finally {
    window.clearTimeout(timer)
  }
}

/** POST JSON per contract §7.2. Token must stay in memory only — never log the body. */
export async function postSoftApProvision(
  payload: SoftApProvisionPayload,
  timeoutMs = 12000,
): Promise<SoftApPostResult> {
  const ctrl = new AbortController()
  const timer = window.setTimeout(() => ctrl.abort(), timeoutMs)
  try {
    const res = await fetch(softApProvisionUrl(), {
      method: 'POST',
      mode: 'cors',
      cache: 'no-store',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/plain, */*' },
      body: JSON.stringify(payload),
      signal: ctrl.signal,
    })
    let bodyText: string | undefined
    try {
      bodyText = await res.text()
    } catch {
      bodyText = undefined
    }
    if (!res.ok) {
      return {
        ok: false,
        mode: 'fetch',
        reason: 'http_error',
        status: res.status,
        detail: `SoftAP returned HTTP ${res.status}${bodyText ? `: ${bodyText.slice(0, 160)}` : ''}`,
      }
    }
    return { ok: true, mode: 'fetch', status: res.status, bodyText }
  } catch (err) {
    if (isLikelyMixedContent(err) && window.location.protocol === 'https:') {
      return {
        ok: false,
        mode: 'fetch',
        reason: 'mixed_content',
        detail:
          'Browser blocked the JSON request to SoftAP (HTTPS → HTTP). Use the Safari/iPhone form handoff instead.',
      }
    }
    return {
      ok: false,
      mode: 'fetch',
      reason: 'unreachable',
      detail:
        'SoftAP did not respond. Confirm you are on Lynx-XXXX (not home Wi‑Fi), then retry. iPhone: Settings → Wi‑Fi → Lynx-…',
    }
  } finally {
    window.clearTimeout(timer)
  }
}

/**
 * Top-level form POST (urlencoded). Allowed from HTTPS where fetch is mixed-content blocked.
 * Field names match contract JSON keys so firmware can accept either Content-Type.
 * Navigates the tab to the SoftAP response — caller should clear in-memory token first.
 */
export function submitSoftApFormNavigation(payload: SoftApProvisionPayload): void {
  const form = document.createElement('form')
  form.method = 'POST'
  form.action = softApProvisionUrl()
  form.enctype = 'application/x-www-form-urlencoded'
  form.acceptCharset = 'UTF-8'
  form.style.display = 'none'

  const fields: Array<[keyof SoftApProvisionPayload, string]> = [
    ['wifi_ssid', payload.wifi_ssid],
    ['wifi_password', payload.wifi_password],
    ['device_id', payload.device_id],
    ['device_token', payload.device_token],
    ['api_base', payload.api_base],
  ]
  for (const [name, value] of fields) {
    const input = document.createElement('input')
    input.type = 'hidden'
    input.name = name
    input.value = value
    form.appendChild(input)
  }
  document.body.appendChild(form)
  form.submit()
}
