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

export type OAuthProviderStatus = {
  enabled: boolean
  url: string
}

export type OAuthProviders = {
  google: OAuthProviderStatus
  apple: OAuthProviderStatus
}

export type AuthResponse = {
  token?: string
  user?: User
  error?: string
  message?: string
  oauth?: OAuthProviders
}
