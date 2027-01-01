import { createContext, useContext, useEffect, useState } from 'react'
import { api } from './api'

const AuthContext = createContext(null)
export const useAuth = () => useContext(AuthContext)

const clear = () => { localStorage.removeItem('token'); localStorage.removeItem('branch') }

export function AuthProvider({ children }) {
  const [me, setMe] = useState(null)
  const [loading, setLoading] = useState(!!localStorage.getItem('token'))

  async function loadMe() {
    const { data } = await api('/me')
    const saved = localStorage.getItem('branch')
    const branch = data.branches?.find((b) => b.id === saved) ?? data.branches?.[0]
    if (branch) localStorage.setItem('branch', branch.id)
    else localStorage.removeItem('branch')
    setMe(data)
  }

  useEffect(() => {
    if (loading) loadMe().catch((e) => e.status === 401 && clear()).finally(() => setLoading(false))
  }, [])

  async function login(email, password) {
    const { data } = await api('/login', { method: 'POST', body: { email, password } })
    localStorage.setItem('token', data.token)
    await loadMe()
  }

  async function logout() {
    await api('/logout', { method: 'POST' }).catch(() => {})
    clear()
    setMe(null)
  }

  return <AuthContext.Provider value={{ me, loading, login, logout }}>{children}</AuthContext.Provider>
}
