
import { Outlet, useNavigate } from 'react-router-dom'
import useAuthStore from '../services/auth/store'

function DashboardLayout() {
    const navigate = useNavigate()
    const user = useAuthStore((state) => state.user)
    const logout = useAuthStore((state) => state.logout)

    const handleLogout = async () => {
        await logout()
        navigate('/login', { replace: true })
    }

    return (
        <div className="flex min-h-screen bg-gray-100">
            <aside className="w-64 shrink-0 bg-gray-900 text-white">
                <div className="border-b border-gray-800 px-6 py-5">
                    <h1 className="text-xl font-bold">
                        TradeFlow ERP
                    </h1>
                    <p className="mt-1 text-xs text-gray-400">
                        Business Management
                    </p>
                </div>

                <nav className="p-4">
                    <p className="px-3 py-2 text-xs font-semibold uppercase tracking-wider text-gray-500">
                        Main Menu
                    </p>

                    <div className="rounded-lg bg-gray-800 px-3 py-2 text-sm font-medium">
                        Dashboard
                    </div>
                </nav>
            </aside>

            <div className="flex min-w-0 flex-1 flex-col">
                <header className="flex h-16 items-center justify-between border-b border-gray-200 bg-white px-6">
                    <h2 className="font-semibold text-gray-800">
                        TradeFlow ERP
                    </h2>

                    <div className="flex items-center gap-4">
                        <span className="text-sm text-gray-600">
                            {user?.name || 'User'}
                        </span>

                        <button
                            onClick={handleLogout}
                            className="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700"
                        >
                            Logout
                        </button>
                    </div>
                </header>

                <main className="flex-1 p-6">
                    <Outlet />
                </main>
            </div>
        </div>
    )
}

export default DashboardLayout
