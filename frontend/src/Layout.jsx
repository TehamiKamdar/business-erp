import { useState } from 'react'
import { NavLink, Outlet } from 'react-router-dom'
import { useAuth } from './auth'
import { visibleMenu } from './menu'

export default function Layout() {
  const { me, logout } = useAuth()
  const [open, setOpen] = useState(false)
  const platform = me.user.is_platform_admin
  // platform admin ki sidebar ulti (dark) hai, taake farq foran nazar aaye
  const side = platform ? 'bg-primary text-on-primary' : 'bg-surface text-text'
  const active = platform ? 'bg-on-primary text-primary' : 'bg-primary text-on-primary'

  return (
    <div className="min-h-screen md:flex">
      <aside className={`${open ? 'block' : 'hidden'} ${side} border-r border-line p-4 md:block md:w-60 md:shrink-0`}>
        <p className="mb-6 px-3 text-lg font-semibold">{platform ? 'Platform admin' : 'ERP'}</p>
        {visibleMenu(me).map((group) => (
          <nav key={group.title} className="mb-5">
            <p className="mb-1 px-3 text-xs opacity-60">{group.title}</p>
            {group.items.map(([label, path]) => (
              <NavLink key={path} to={path} end onClick={() => setOpen(false)}
                className={({ isActive }) => `block rounded-md px-3 py-1.5 text-sm ${isActive ? active : ''}`}>
                {label}
              </NavLink>
            ))}
          </nav>
        ))}
      </aside>

      <div className="min-w-0 flex-1">
        <header className="flex items-center gap-3 border-b border-line px-4 py-3">
          <button className="text-sm font-medium md:hidden" onClick={() => setOpen(!open)}>Menu</button>
          <div className="ml-auto flex items-center gap-3 text-sm">
            {!platform && me.branches?.length > 1 && (
              <select className="input w-auto" aria-label="Branch" defaultValue={localStorage.getItem('branch')}
                onChange={(e) => { localStorage.setItem('branch', e.target.value); window.location.reload() }}>
                {me.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </select>
            )}
            <span className="text-muted">{me.user.name}</span>
            <button className="btn" onClick={logout}>Log out</button>
          </div>
        </header>
        {me.setup_alerts?.map((a) => (
          <p key={a.code} role="alert" className="border-b border-line bg-surface px-4 py-2 text-sm font-medium">{a.message}</p>
        ))}
        <main className="p-6"><Outlet /></main>
      </div>
    </div>
  )
}
