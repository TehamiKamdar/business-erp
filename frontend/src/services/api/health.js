import api from './axios'

export const checkApiHealth = async () => {
    const response = await api.get('/health')
    return response.data
}