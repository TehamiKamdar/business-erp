import { useState } from 'react'
import { NavLink, Outlet } from 'react-router-dom'
import { useAuth } from './auth'

export default function Shell({ nav, title, tone, filter }) {
  const { me, logout, has, can } = useAuth()
  const [open, setOpen] = useState(false)

  const groups = nav
    .map(([name, items]) => [name, filter
      ? items.filter(([, , module, perm]) => has(module) && (!perm || can(perm)))
      : items])
    .filter(([, items]) => items.length)

  const switchBranch = (e) => {
    localStorage.setItem('branch', e.target.value)
    location.reload()
  }

  return (
    <div className="min-h-screen md:flex">
      <aside className={`${tone} ${open ? 'block' : 'hidden'} md:block w-full md:w-60 shrink-0 text-white p-4 md:h-screen md:sticky md:top-0 overflow-y-auto`}>
        <p className="text-lg font-semibold mb-6">{title}</p>
        {groups.map(([name, items]) => (
          <nav key={name} className="mb-5">
            <p className="text-xs text-white/60 mb-1">{name}</p>
            {items.map(([label, path]) => (
              <NavLink key={path} to={path} end onClick={() => setOpen(false)}
                className={({ isActive }) => `block rounded px-2 py-1.5 text-sm ${isActive ? 'bg-white text-black font-medium' : 'hover:bg-white/10'}`}>
                {label}
              </NavLink>
            ))}
          </nav>
        ))}
      </aside>

      <div className="flex-1 min-w-0">
        <header className="flex items-center gap-3 bg-white border-b border-black/10 px-4 py-3">
          <button className="md:hidden border rounded px-2 py-1 text-sm" onClick={() => setOpen(!open)}>Menu</button>
          {me.branches.length > 0 && (
            <select aria-label="Branch" className="border rounded px-2 py-1 text-sm"
              defaultValue={localStorage.getItem('branch')} onChange={switchBranch}>
              {me.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          )}
          <span className="ml-auto text-sm">{me.user.name}</span>
          <button onClick={logout} className="text-sm underline">Log out</button>
        </header>

        {me.setup_alerts?.map((a) => (
          <p key={a.code} className="bg-amber-100 px-4 py-2 text-sm">{a.message}</p>
        ))}

        <main className="p-4 md:p-6"><Outlet /></main>
      </div>
    </div>
  )
}
