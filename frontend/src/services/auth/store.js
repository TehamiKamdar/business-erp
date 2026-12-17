
import { create } from 'zustand'
import {
    login as loginApi,
    getCurrentUser,
    logout as logoutApi,
} from './auth'
import { getToken, setToken, removeToken } from './token'

const useAuthStore = create((set) => ({
    user: null,
    token: getToken(),
    isAuthenticated: Boolean(getToken()),
    isLoading: false,
    isInitialized: false,

    login: async (credentials) => {
        set({ isLoading: true })

        try {
            const response = await loginApi(credentials)

            const { user, token } = response.data

            if (!token) {
                throw new Error('Authentication token was not returned.')
            }

            setToken(token)

            set({
                user,
                token,
                isAuthenticated: true,
                isLoading: false,
                isInitialized: true,
            })

            return response
        } catch (error) {
            set({ isLoading: false })
            throw error
        }
    },

    initializeAuth: async () => {
        const token = getToken()

        if (!token) {
            set({
                user: null,
                token: null,
                isAuthenticated: false,
                isLoading: false,
                isInitialized: true,
            })
            return
        }

        set({ isLoading: true })

        try {
            const response = await getCurrentUser()

            const user = response.data.user

            set({
                user,
                token,
                isAuthenticated: true,
                isLoading: false,
                isInitialized: true,
            })
        } catch (error) {
            if (error.response?.status === 401) {
                removeToken()

                set({
                    user: null,
                    token: null,
                    isAuthenticated: false,
                    isLoading: false,
                    isInitialized: true,
                })

                return
            }

            set({
                isLoading: false,
                isInitialized: true,
            })

            console.error('Authentication initialization failed:', error)
        }
    },

    logout: async () => {
        try {
            await logoutApi()
        } catch {
            // Clear local authentication even if the API request fails.
        } finally {
            removeToken()

            set({
                user: null,
                token: null,
                isAuthenticated: false,
                isLoading: false,
            })
        }
    },

    clearAuth: () => {
        removeToken()

        set({
            user: null,
            token: null,
            isAuthenticated: false,
            isLoading: false,
        })
    },
}))

export default useAuthStore
