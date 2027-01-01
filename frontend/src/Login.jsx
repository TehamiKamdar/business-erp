import { useState } from 'react'
import { useAuth } from './auth'

export default function Login() {
  const { login } = useAuth()
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function submit(e) {
    e.preventDefault()
    const form = new FormData(e.target)
    setBusy(true)
    setError('')
    try {
      await login(form.get('email'), form.get('password'))
    } catch (err) {
      setError(err.message)
      setBusy(false)
    }
  }

  return (
    <main className="grid min-h-screen place-items-center p-4">
      <form onSubmit={submit} className="w-full max-w-sm space-y-4">
        <h1 className="text-2xl font-semibold">Log in</h1>
        <label className="block text-sm">Email
          <input className="input mt-1" name="email" type="email" required autoFocus />
        </label>
        <label className="block text-sm">Password
          <input className="input mt-1" name="password" type="password" required />
        </label>
        {error && <p role="alert" className="text-sm font-medium">{error}</p>}
        <button className="btn w-full" disabled={busy}>{busy ? 'Logging in…' : 'Log in'}</button>
      </form>
    </main>
  )
}
