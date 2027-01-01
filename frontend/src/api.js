// SetActiveBranch middleware jo header parhta hai, wahi naam yahan likhein
const BRANCH_HEADER = 'X-Branch-ID'

export async function api(path, { method = 'GET', body } = {}) {
  const token = localStorage.getItem('token')
  const branch = localStorage.getItem('branch')

  const res = await fetch(`/api${path}`, {
    method,
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(token && { Authorization: `Bearer ${token}` }),
      ...(branch && { [BRANCH_HEADER]: branch }),
    },
    body: body && JSON.stringify(body),
  })

  const json = await res.json().catch(() => ({}))
  if (!res.ok) {
    const error = new Error(json.message || 'Request failed. Please try again.')
    error.status = res.status
    throw error
  }
  return json
}
