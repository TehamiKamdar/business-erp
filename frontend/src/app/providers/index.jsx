import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { useEffect } from 'react'
import echo from '../../services/echo'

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
    useEffect(() => {
        console.log('TradeFlow Echo initialized:', echo)
    }, [])

    return (
        <QueryClientProvider client={queryClient}>
            {children}
        </QueryClientProvider>
    )
}

export default AppProviders