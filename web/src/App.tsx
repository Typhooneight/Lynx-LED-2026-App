import { NavLink, Route, Routes } from 'react-router-dom'
import './App.css'
import AdminShell from './pages/AdminShell'
import Home from './pages/Home'
import Levels from './pages/Levels'
import Placeholder from './pages/Placeholder'
import Presets from './pages/Presets'
import Settings from './pages/Settings'

export default function App() {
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
          <NavLink to="/admin">Admin</NavLink>
        </nav>
      </header>

      <main className="main">
        <Routes>
          <Route path="/" element={<Home />} />
          <Route path="/levels" element={<Levels />} />
          <Route path="/presets" element={<Presets />} />
          <Route path="/settings" element={<Settings />} />
          <Route path="/admin" element={<AdminShell />} />
          <Route
            path="/admin/users"
            element={
              <Placeholder
                title="Users"
                note="Administrator user CRUD + role assign — Phase 5 stub."
              />
            }
          />
          <Route
            path="/admin/inventory"
            element={
              <Placeholder
                title="Inventory"
                note="Field inventory (serial, status, owner, firmware) — Phase 5 stub."
              />
            }
          />
          <Route
            path="/admin/activity"
            element={
              <Placeholder
                title="Activity log"
                note="Read activity events from MySQL — Phase 5 stub."
              />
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
