import { createRoot } from 'react-dom/client'
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { AuthProvider, useAuth } from './auth'
import Layout from './Layout'
import Login from './Login'
import { visibleMenu } from './menu'
import './theme.css'

function App() {
  const { me, loading } = useAuth()
  if (loading) return <p className="p-6">Loading…</p>
  if (!me) return <Login />

  const pages = visibleMenu(me).flatMap((g) => g.items)
  const home = me.user.is_platform_admin ? '/platform' : '/'

  return (
    <Routes>
      <Route element={<Layout />}>
        {pages.map(([label, path]) => (
          <Route key={path} path={path} element={<h1 className="text-xl font-semibold">{label}</h1>} />
        ))}
        <Route path="*" element={<Navigate to={home} replace />} />
      </Route>
    </Routes>
  )
}

createRoot(document.getElementById('root')).render(
  <BrowserRouter><AuthProvider><App /></AuthProvider></BrowserRouter>
)
