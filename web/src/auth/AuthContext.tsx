import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react'
import * as api from './api'
import type { User } from './types'

type AuthState = {
  user: User | null
  loading: boolean
  refresh: () => Promise<void>
  login: (
    loginOrEmail: string,
    password: string,
  ) => Promise<{ ok: boolean; message?: string; user?: User | null }>
  register: (
    email: string,
    password: string,
    displayName?: string,
  ) => Promise<{ ok: boolean; message?: string; user?: User | null }>
  logout: () => Promise<void>
  setUser: (user: User | null) => void
}

const AuthContext = createContext<AuthState | null>(null)

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null)
  const [loading, setLoading] = useState(true)

  const refresh = useCallback(async () => {
    const result = await api.fetchMe()
    setUser(result.user)
  }, [])

  useEffect(() => {
    let cancelled = false
    ;(async () => {
      try {
        const result = await api.fetchMe()
        if (!cancelled) setUser(result.user)
      } finally {
        if (!cancelled) setLoading(false)
      }
    })()
    return () => {
      cancelled = true
    }
  }, [])

  const login = useCallback(async (loginOrEmail: string, password: string) => {
    const body = await api.login(loginOrEmail, password)
    if (body.user && body.token) {
      setUser(body.user)
      return { ok: true, user: body.user }
    }
    return { ok: false, message: body.message ?? body.error ?? 'Login failed' }
  }, [])

  const register = useCallback(
    async (email: string, password: string, displayName?: string) => {
      const body = await api.register(email, password, displayName)
      if (body.user && body.token) {
        setUser(body.user)
        return { ok: true, user: body.user }
      }
      return { ok: false, message: body.message ?? body.error ?? 'Register failed' }
    },
    [],
  )

  const logout = useCallback(async () => {
    await api.logout()
    setUser(null)
  }, [])

  const value = useMemo(
    () => ({ user, loading, refresh, login, register, logout, setUser }),
    [user, loading, refresh, login, register, logout],
  )

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}

export function useAuth(): AuthState {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth must be used within AuthProvider')
  return ctx
}
