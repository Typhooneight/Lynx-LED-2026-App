import type { AuthResponse, OAuthProviders, User } from './types'
import { API_ROOT } from '../config/paths'

const TOKEN_KEY = 'lynx_session_token'
const API = API_ROOT

export type { OAuthProviders }

export function getStoredToken(): string | null {
  try {
    return localStorage.getItem(TOKEN_KEY)
  } catch {
    return null
  }
}

export function storeToken(token: string | null): void {
  try {
    if (token) localStorage.setItem(TOKEN_KEY, token)
    else localStorage.removeItem(TOKEN_KEY)
  } catch {
    /* ignore quota / private mode */
  }
}

async function parseJson(res: Response): Promise<AuthResponse> {
  try {
    return (await res.json()) as AuthResponse
  } catch {
    return { error: 'bad_response', message: `HTTP ${res.status}` }
  }
}

export async function apiFetch(path: string, init: RequestInit = {}): Promise<Response> {
  const headers = new Headers(init.headers)
  if (!headers.has('Content-Type') && init.body) {
    headers.set('Content-Type', 'application/json')
  }
  const token = getStoredToken()
  if (token && !headers.has('Authorization')) {
    headers.set('Authorization', `Bearer ${token}`)
  }
  return fetch(`${API}${path}`, { ...init, headers })
}

/** Sign in with email or username (bootstrap admin identifier is `admin`). */
export async function login(loginOrEmail: string, password: string): Promise<AuthResponse> {
  const res = await apiFetch('/auth/login', {
    method: 'POST',
    // Send both keys so older/newer API handlers accept the identifier.
    body: JSON.stringify({ login: loginOrEmail, email: loginOrEmail, password }),
  })
  const body = await parseJson(res)
  if (res.ok && body.token) storeToken(body.token)
  return body
}

export async function register(
  email: string,
  password: string,
  displayName?: string,
): Promise<AuthResponse> {
  const res = await apiFetch('/auth/register', {
    method: 'POST',
    body: JSON.stringify({
      email,
      password,
      display_name: displayName || undefined,
    }),
  })
  const body = await parseJson(res)
  if (res.ok && body.token) storeToken(body.token)
  return body
}

export async function fetchMe(): Promise<{ user: User | null; error?: string; message?: string }> {
  const token = getStoredToken()
  if (!token) return { user: null }
  const res = await apiFetch('/auth/me')
  const body = await parseJson(res)
  if (!res.ok) {
    if (res.status === 401) storeToken(null)
    return { user: null, error: body.error, message: body.message }
  }
  return { user: body.user ?? null }
}

export async function logout(): Promise<void> {
  try {
    await apiFetch('/auth/logout', { method: 'POST', body: '{}' })
  } finally {
    storeToken(null)
  }
}

export async function changePassword(
  currentPassword: string,
  newPassword: string,
): Promise<AuthResponse> {
  const res = await apiFetch('/auth/change-password', {
    method: 'POST',
    body: JSON.stringify({
      current_password: currentPassword,
      new_password: newPassword,
    }),
  })
  return parseJson(res)
}

export function isStaff(user: User | null | undefined): boolean {
  return user?.role === 'administrator' || user?.role === 'operator'
}

export async function fetchOAuthStatus(): Promise<OAuthProviders | null> {
  try {
    const res = await fetch(`${API}/auth/oauth/status`, { method: 'GET' })
    if (!res.ok) return null
    const body = (await res.json()) as { oauth?: OAuthProviders }
    return body.oauth ?? null
  } catch {
    return null
  }
}
