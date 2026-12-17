
import { RouterProvider } from 'react-router-dom'
import router from './app/router'
import AppProviders from './app/providers'
import useAuthStore from './services/auth/store'

function AppContent() {
    const isLoading = useAuthStore((state) => state.isLoading)
    const isInitialized = useAuthStore((state) => state.isInitialized)

    if (!isInitialized || isLoading) {
        return <div>Loading TradeFlow ERP...</div>
    }

    return <RouterProvider router={router} />
}

function App() {
    return (
        <AppProviders>
            <AppContent />
        </AppProviders>
    )
}

export default App
