import { useEffect, useState, type FormEvent } from 'react'
import { Link, Navigate, useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'
import { fetchOAuthStatus, isStaff, type OAuthProviders } from '../auth/api'
import BrandLogo from '../components/BrandLogo'
import ProductFamilyStrip from '../components/ProductFamilyStrip'
import { HOMEOWNER_WEB_CONTROL } from '../config/features'
import { API_ROOT } from '../config/paths'

export default function Login() {
  const { user, loading, login } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [search] = useSearchParams()
  const from = (location.state as { from?: string } | null)?.from ?? '/'

  const [identifier, setIdentifier] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [oauth, setOauth] = useState<OAuthProviders | null>(null)

  useEffect(() => {
    const code = search.get('oauth_error')
    const message = search.get('oauth_message')
    if (code) {
      setError(message || code)
    }
  }, [search])

  useEffect(() => {
    let cancelled = false
    void (async () => {
      const status = await fetchOAuthStatus()
      if (!cancelled) setOauth(status)
    })()
    return () => {
      cancelled = true
    }
  }, [])

  function postAuthPath(roleUser: typeof user, requestedFrom: string): string {
    if (!HOMEOWNER_WEB_CONTROL && isStaff(roleUser) && (requestedFrom === '/' || !requestedFrom)) {
      return '/admin'
    }
    return requestedFrom || '/'
  }

  if (!loading && user) {
    if (user.must_change_password) {
      return <Navigate to="/change-password" replace />
    }
    return <Navigate to={postAuthPath(user, from)} replace />
  }

  async function onSubmit(e: FormEvent) {
    e.preventDefault()
    setError(null)
    setBusy(true)
    try {
      // Bootstrap admin uses username `admin` (not an email address).
      const result = await login(identifier.trim(), password)
      if (!result.ok) {
        setError(result.message ?? 'Login failed')
        return
      }
      navigate(postAuthPath(result.user ?? null, from), { replace: true })
    } finally {
      setBusy(false)
    }
  }

  const googleOn = oauth?.google.enabled === true
  const appleOn = oauth?.apple.enabled === true
  const returnTo = encodeURIComponent(from.startsWith('/') ? from : '/')

  return (
    <section className="page auth-page auth-page-branded">
      <div className="auth-brand-hero">
        <BrandLogo className="brand-logo brand-logo-auth" />
      </div>
      <h1>Sign in</h1>
      <p className="lede">
        Staff sign-in for the Lynx Devices admin portal. Manage PoolMan, Green Thumb, LED
        DRIVER, and shared platform tools. Use your email, or the bootstrap admin username{' '}
        <code>admin</code>
        {googleOn || appleOn ? ', or continue with Google or Apple.' : '.'}
      </p>
      <ProductFamilyStrip className="product-family-strip product-family-strip-compact" />

      {(googleOn || appleOn) && (
        <div className="oauth-buttons" aria-label="Social sign-in">
          {googleOn ? (
            <a
              className="btn-oauth btn-oauth-google"
              href={`${API_ROOT}/auth/oauth/google?return_to=${returnTo}`}
            >
              Continue with Google
            </a>
          ) : null}
          {appleOn ? (
            <a
              className="btn-oauth btn-oauth-apple"
              href={`${API_ROOT}/auth/oauth/apple?return_to=${returnTo}`}
            >
              Continue with Apple
            </a>
          ) : null}
          <p className="oauth-divider">
            <span>or</span>
          </p>
        </div>
      )}

      <form className="auth-form" onSubmit={onSubmit}>
        <label>
          Email or username
          <input
            type="text"
            name="username"
            inputMode="text"
            autoComplete="username"
            autoCapitalize="none"
            autoCorrect="off"
            spellCheck={false}
            value={identifier}
            onChange={(e) => setIdentifier(e.target.value)}
            required
            placeholder="admin or you@example.com"
          />
        </label>
        <label>
          Password
          <input
            type="password"
            name="password"
            autoComplete="current-password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            required
          />
        </label>
        {error ? <p className="form-error">{error}</p> : null}
        <button type="submit" className="btn-primary" disabled={busy}>
          {busy ? 'Signing in…' : 'Sign in'}
        </button>
      </form>
      <p className="auth-switch">
        No account? <Link to="/register">Create one</Link>
      </p>
    </section>
  )
}
