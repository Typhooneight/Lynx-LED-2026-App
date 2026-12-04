import { NavLink, Route, Routes } from 'react-router-dom'
import './App.css'
import { useAuth } from './auth/AuthContext'
import InstallPrompt from './components/InstallPrompt'
import RequireAuth from './components/RequireAuth'
import AdminFlash from './pages/AdminFlash'
import AdminInventory from './pages/AdminInventory'
import AdminOta from './pages/AdminOta'
import AdminShell from './pages/AdminShell'
import ChangePassword from './pages/ChangePassword'
import Claim from './pages/Claim'
import Home from './pages/Home'
import Levels from './pages/Levels'
import Login from './pages/Login'
import OAuthCallback from './pages/OAuthCallback'
import Placeholder from './pages/Placeholder'
import Presets from './pages/Presets'
import Register from './pages/Register'
import Settings from './pages/Settings'
import ShareAccept from './pages/ShareAccept'

export default function App() {
  const { user, loading, logout } = useAuth()

  return (
    <div className="app-shell">
      <header className="topbar">
        <NavLink to="/" className="brand">
          Lynx LED
        </NavLink>
        <nav className="nav" aria-label="Primary">
          <NavLink to="/levels">Levels</NavLink>
          <NavLink to="/presets">Presets</NavLink>
          <NavLink to="/settings">Settings</NavLink>
          {(user?.role === 'administrator' || user?.role === 'operator') && (
            <NavLink to="/admin">Admin</NavLink>
          )}
          {!loading && !user && <NavLink to="/login">Sign in</NavLink>}
          {!loading && user && (
            <button type="button" className="nav-btn" onClick={() => void logout()}>
              Sign out
            </button>
          )}
        </nav>
      </header>

      <InstallPrompt />

      <main className="main">
        <Routes>
          <Route path="/" element={<Home />} />
          <Route path="/login" element={<Login />} />
          <Route path="/oauth/callback" element={<OAuthCallback />} />
          <Route path="/register" element={<Register />} />
          <Route path="/change-password" element={<ChangePassword />} />
          <Route
            path="/claim"
            element={
              <RequireAuth>
                <Claim />
              </RequireAuth>
            }
          />
          <Route
            path="/share"
            element={
              <RequireAuth>
                <ShareAccept />
              </RequireAuth>
            }
          />
          <Route
            path="/levels"
            element={
              <RequireAuth>
                <Levels />
              </RequireAuth>
            }
          />
          <Route
            path="/presets"
            element={
              <RequireAuth>
                <Presets />
              </RequireAuth>
            }
          />
          <Route
            path="/settings"
            element={
              <RequireAuth>
                <Settings />
              </RequireAuth>
            }
          />
          <Route
            path="/admin"
            element={
              <RequireAuth staffOnly>
                <AdminShell />
              </RequireAuth>
            }
          />
          <Route
            path="/admin/users"
            element={
              <RequireAuth roles={['administrator']}>
                <Placeholder
                  title="Users"
                  note="Administrator user CRUD + role assign — Phase 5 stub."
                />
              </RequireAuth>
            }
          />
          <Route
            path="/admin/inventory"
            element={
              <RequireAuth staffOnly>
                <AdminInventory />
              </RequireAuth>
            }
          />
          <Route
            path="/admin/ota"
            element={
              <RequireAuth staffOnly>
                <AdminOta />
              </RequireAuth>
            }
          />
          <Route
            path="/admin/flash"
            element={
              <RequireAuth staffOnly>
                <AdminFlash />
              </RequireAuth>
            }
          />
          <Route
            path="/admin/activity"
            element={
              <RequireAuth staffOnly>
                <Placeholder
                  title="Activity log"
                  note="Read activity events from MySQL — Phase 5 stub."
                />
              </RequireAuth>
            }
          />
          <Route
            path="*"
            element={<Placeholder title="Not found" note="No route for this path." />}
          />
        </Routes>
      </main>
    </div>
  )
}
