
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { useEffect } from 'react'
import echo from '../../services/echo'
import useAuthStore from '../../services/auth/store'

const queryClient = new QueryClient({
    defaultOptions: {
        queries: {
            staleTime: 1000 * 60,
            retry: 1,
            refetchOnWindowFocus: false,
        },
    },
})

function AppProviders({ children }) {
    const initializeAuth = useAuthStore((state) => state.initializeAuth)

    useEffect(() => {
        console.log('AppProviders mounted')

        console.log('Token:', Boolean(localStorage.getItem('tradeflow_auth_token')))

        initializeAuth()

        console.log('initializeAuth called')

        console.log('TradeFlow Echo initialized:', echo)
    }, [initializeAuth])

    return (
        <QueryClientProvider client={queryClient}>
            {children}
        </QueryClientProvider>
    )
}

export default AppProviders
