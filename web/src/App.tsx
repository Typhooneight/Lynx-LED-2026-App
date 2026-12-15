import { NavLink, Route, Routes } from 'react-router-dom'
import './App.css'
import { useAuth } from './auth/AuthContext'
import { isStaff } from './auth/api'
import BrandLogo from './components/BrandLogo'
import HomeownerControlGate from './components/HomeownerControlGate'
import RequireAuth from './components/RequireAuth'
import { HOMEOWNER_WEB_CONTROL } from './config/features'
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
  const staff = isStaff(user)

  return (
    <div className="app-shell">
      <header className="topbar">
        <NavLink to="/" className="brand" aria-label="Lynx Devices home">
          <BrandLogo className="brand-logo brand-logo-nav" />
          <span className="brand-text">
            Lynx Devices
            <span className="brand-sub">Admin</span>
          </span>
        </NavLink>
        <nav className="nav" aria-label="Primary">
          {HOMEOWNER_WEB_CONTROL ? (
            <>
              <NavLink to="/levels">Levels</NavLink>
              <NavLink to="/presets">Presets</NavLink>
              <NavLink to="/settings">Settings</NavLink>
            </>
          ) : null}
          {staff ? (
            <>
              <NavLink to="/admin">Admin</NavLink>
              <NavLink to="/admin/inventory">Inventory</NavLink>
              <NavLink to="/admin/flash">Flash</NavLink>
              <NavLink to="/admin/ota">OTA</NavLink>
            </>
          ) : null}
          {!loading && !user && <NavLink to="/login">Sign in</NavLink>}
          {!loading && user && (
            <button type="button" className="nav-btn" onClick={() => void logout()}>
              Sign out
            </button>
          )}
        </nav>
      </header>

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
              <HomeownerControlGate surface="Claim">
                <RequireAuth>
                  <Claim />
                </RequireAuth>
              </HomeownerControlGate>
            }
          />
          <Route
            path="/share"
            element={
              <HomeownerControlGate surface="Share">
                <RequireAuth>
                  <ShareAccept />
                </RequireAuth>
              </HomeownerControlGate>
            }
          />
          <Route
            path="/levels"
            element={
              <HomeownerControlGate surface="Levels">
                <RequireAuth>
                  <Levels />
                </RequireAuth>
              </HomeownerControlGate>
            }
          />
          <Route
            path="/presets"
            element={
              <HomeownerControlGate surface="Presets">
                <RequireAuth>
                  <Presets />
                </RequireAuth>
              </HomeownerControlGate>
            }
          />
          <Route
            path="/settings"
            element={
              <HomeownerControlGate surface="Settings">
                <RequireAuth>
                  <Settings />
                </RequireAuth>
              </HomeownerControlGate>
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
