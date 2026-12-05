import api from './api'
export const getDashboard = () => api.get('/admin/dashboard')
export const getUsers = (params) => api.get('/admin/users', { params })
export const getReports = () => api.get('/admin/reports')
export const getEventReportAttendees = (eventId, params) => api.get(`/admin/events/${eventId}/report-attendees`, { params })
export const getAdminEvents = (params) => api.get('/admin/events', { params })
export const regenerateEventCheckInQr = (eventId) => api.post(`/admin/events/${eventId}/check-in-qr`)
export const getEventCheckInSummary = (eventId, params) => api.get(`/admin/events/${eventId}/check-ins`, { params })

// Matching a whole file can take a while, so these get longer than the default timeout.
export const previewAttendeeImport = (eventId, data) => api.post(`/admin/events/${eventId}/attendee-import/preview`, data, { timeout: 120000 })
export const applyAttendeeImport = (eventId, data) => api.post(`/admin/events/${eventId}/attendee-import/apply`, data, { timeout: 120000 })
