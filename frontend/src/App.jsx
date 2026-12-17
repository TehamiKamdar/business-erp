import { useEffect } from 'react'
import { RouterProvider } from 'react-router-dom'
import router from './app/router'
import AppProviders from './app/providers'
import echo from './services/echo'

function App() {
  useEffect(() => {
    const channel = echo.channel('tradeflow-test')

    channel.listen('.tradeflow.test', (event) => {
      console.log('Broadcast Event Received:', event)
    })

    return () => {
      echo.leaveChannel('tradeflow-test')
    }
  }, [])

  return (
    <AppProviders>
      <RouterProvider router={router} />
    </AppProviders>
  )
}

export default App