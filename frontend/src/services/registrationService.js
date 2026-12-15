import api from './api'
export const createRegistration = (data) => api.post('/registrations', data)
export const getRegistration = (id) => api.get(`/registrations/${id}`)
export const answerAfterCheckIn = (id, answers) => api.put(`/registrations/${id}/after-check-in`, answers)
export const deleteRegistration = (id) => api.delete(`/registrations/${id}`)
