
import { createBrowserRouter } from 'react-router-dom'
import LoginPage from '../../features/auth/pages/LoginPage'
import DashboardPage from '../../features/dashboard/pages/DashboardPage'
import DashboardLayout from '../../layouts/DashboardLayout'
import ProtectedRoute from './ProtectedRoute'

const router = createBrowserRouter([
    {
        path: '/login',
        element: <LoginPage />,
    },
    {
        element: <ProtectedRoute />,
        children: [
            {
                element: <DashboardLayout />,
                children: [
                    {
                        path: '/',
                        element: <DashboardPage />,
                    },
                ],
            },
        ],
    },
])

export default router
