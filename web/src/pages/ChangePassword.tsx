import { useState, type FormEvent } from 'react'
import { Navigate, useNavigate } from 'react-router-dom'
import { changePassword } from '../auth/api'
import { useAuth } from '../auth/AuthContext'

export default function ChangePassword() {
  const { user, loading, setUser, logout } = useAuth()
  const navigate = useNavigate()

  const [currentPassword, setCurrentPassword] = useState('')
  const [newPassword, setNewPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  if (loading) {
    return (
      <section className="page">
        <p className="lede">Loading…</p>
      </section>
    )
  }

  if (!user) {
    return <Navigate to="/login" replace />
  }

  async function onSubmit(e: FormEvent) {
    e.preventDefault()
    setError(null)
    if (newPassword !== confirm) {
      setError('New passwords do not match')
      return
    }
    setBusy(true)
    try {
      const body = await changePassword(currentPassword, newPassword)
      if (body.error || !body.user) {
        setError(body.message ?? body.error ?? 'Could not change password')
        return
      }
      setUser(body.user)
      const next =
        body.user.role === 'administrator' || body.user.role === 'operator' ? '/admin' : '/'
      navigate(next, { replace: true })
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="page auth-page">
      <h1>Change password</h1>
      <p className="lede">
        {user.must_change_password
          ? 'Bootstrap admin must set a new password before using admin tools.'
          : 'Update your account password.'}
      </p>
      <form className="auth-form" onSubmit={onSubmit}>
        <label>
          Current password
          <input
            type="password"
            name="current_password"
            autoComplete="current-password"
            value={currentPassword}
            onChange={(e) => setCurrentPassword(e.target.value)}
            required
          />
        </label>
        <label>
          New password
          <input
            type="password"
            name="new_password"
            autoComplete="new-password"
            value={newPassword}
            onChange={(e) => setNewPassword(e.target.value)}
            required
            minLength={8}
          />
        </label>
        <label>
          Confirm new password
          <input
            type="password"
            name="confirm_password"
            autoComplete="new-password"
            value={confirm}
            onChange={(e) => setConfirm(e.target.value)}
            required
            minLength={8}
          />
        </label>
        {error ? <p className="form-error">{error}</p> : null}
        <button type="submit" className="btn-primary" disabled={busy}>
          {busy ? 'Saving…' : 'Save new password'}
        </button>
      </form>
      <p className="auth-switch">
        <button type="button" className="linkish" onClick={() => void logout()}>
          Sign out
        </button>
      </p>
    </section>
  )
}
