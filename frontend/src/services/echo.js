import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

console.log('Echo configuration:', {
    key: import.meta.env.VITE_REVERB_APP_KEY,
    host: import.meta.env.VITE_REVERB_HOST,
    port: import.meta.env.VITE_REVERB_PORT,
})

window.Pusher = Pusher

const echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: Number(import.meta.env.VITE_REVERB_PORT),
    wssPort: Number(import.meta.env.VITE_REVERB_PORT),
    forceTLS: import.meta.env.VITE_REVERB_SCHEME === 'https',
    enabledTransports: ['ws', 'wss'],
    disableStats: true,
})

const connection = echo.connector.pusher.connection

connection.bind('connected', () => {
    console.log('WebSocket Connected:', connection.socket_id)
})

connection.bind('disconnected', () => {
    console.log('WebSocket Disconnected')
})

connection.bind('error', (error) => {
    console.error('WebSocket Error:', error)
})

console.log('Echo instance created:', echo)

export default echo