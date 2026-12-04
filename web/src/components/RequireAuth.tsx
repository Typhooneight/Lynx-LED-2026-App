import { Navigate, useLocation } from 'react-router-dom'
import { useAuth } from '../auth/AuthContext'
import { isStaff } from '../auth/api'
import type { UserRole } from '../auth/types'

type Props = {
  children: React.ReactNode
  /** If set, user role must be one of these. */
  roles?: UserRole[]
  /** Staff = administrator | operator (admin UI). */
  staffOnly?: boolean
}

export default function RequireAuth({ children, roles, staffOnly }: Props) {
  const { user, loading } = useAuth()
  const location = useLocation()

  if (loading) {
    return (
      <section className="page">
        <p className="lede">Checking session…</p>
      </section>
    )
  }

  if (!user) {
    const from = `${location.pathname}${location.search}${location.hash}`
    return <Navigate to="/login" replace state={{ from }} />
  }

  if (user.must_change_password && location.pathname !== '/change-password') {
    return <Navigate to="/change-password" replace />
  }

  if (staffOnly && !isStaff(user)) {
    return (
      <section className="page">
        <h1>Forbidden</h1>
        <p className="lede">Administrator or Operator role required.</p>
      </section>
    )
  }

  if (roles && !roles.includes(user.role)) {
    return (
      <section className="page">
        <h1>Forbidden</h1>
        <p className="lede">Your role cannot open this page.</p>
      </section>
    )
  }

  return <>{children}</>
}
