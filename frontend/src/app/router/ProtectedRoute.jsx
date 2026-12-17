import { Navigate, Outlet } from 'react-router-dom'
import useAuthStore from '../../services/auth/store'

function ProtectedRoute() {
    const isAuthenticated = useAuthStore(
        (state) => state.isAuthenticated
    )

    if (!isAuthenticated) {
        return <Navigate to="/login" replace />
    }

    return <Outlet />
}

export default ProtectedRoute