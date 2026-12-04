export type UserRole = 'administrator' | 'operator' | 'standard'

export type User = {
  id: string
  email: string
  display_name: string | null
  role: UserRole
  must_change_password: boolean
  created_at?: number | null
  last_login_at?: number | null
}

export type AuthResponse = {
  token?: string
  user?: User
  error?: string
  message?: string
  oauth?: { google: string; apple: string; status: string }
}
