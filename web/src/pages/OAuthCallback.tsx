import { useEffect, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { storeToken } from '../auth/api'
import { useAuth } from '../auth/AuthContext'

/** Receives session token from PHP OAuth redirect and finishes client login. */
export default function OAuthCallback() {
  const [params] = useSearchParams()
  const navigate = useNavigate()
  const { refresh } = useAuth()
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    const token = params.get('token')
    const next = params.get('next') || '/'
    if (!token) {
      setError('Missing session token from sign-in provider.')
      return
    }
    storeToken(token)
    void (async () => {
      try {
        await refresh()
        const path = next.startsWith('/') && !next.startsWith('//') ? next : '/'
        navigate(path, { replace: true })
      } catch {
        setError('Signed in on the server, but the session could not be loaded.')
      }
    })()
  }, [params, navigate, refresh])

  if (error) {
    return (
      <section className="page auth-page">
        <h1>Sign-in problem</h1>
        <p className="form-error">{error}</p>
        <p className="auth-switch">
          <Link to="/login">Back to sign in</Link>
        </p>
      </section>
    )
  }

  return (
    <section className="page auth-page">
      <h1>Finishing sign-in…</h1>
      <p className="lede">One moment while we open your Lynx Devices account.</p>
    </section>
  )
}
