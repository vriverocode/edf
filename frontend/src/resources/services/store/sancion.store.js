import { defineStore } from 'pinia'
import ApiService from '@/services/axios'

export const useSancionStore = defineStore('Sanciones', {
  actions: {
    async getSanciones(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        const params = new URLSearchParams()
        if (filters?.page) params.set('page', String(filters.page))
        if (filters?.per_page) params.set('per_page', String(filters.per_page))
        if (filters?.departament_id) params.set('departament_id', String(filters.departament_id))
        if (filters?.rule_id) params.set('rule_id', String(filters.rule_id))
        if (filters?.status !== undefined && filters?.status !== null && filters?.status !== '') {
          params.set('status', String(filters.status))
        }
        if (filters?.search) params.set('search', filters.search)
        if (filters?.date_from) params.set('date_from', filters.date_from)
        if (filters?.date_to) params.set('date_to', filters.date_to)

        const query = params.toString()
        ApiService.get('/api/sanciones' + (query ? `?${query}` : ''))
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al cargar sanciones')
          })
      })
    },

    async getSancionById(id) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        ApiService.get(`/api/sanciones/byId/${id}`)
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al cargar sanción')
          })
      })
    },

    async createSancion(payload) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        ApiService.post('/api/sanciones', payload)
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al crear sanción')
          })
      })
    },

    async updateSancion(id, payload) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        ApiService.post(`/api/sanciones/u/${id}`, payload)
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al actualizar sanción')
          })
      })
    },

    async deleteSancion(id) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        ApiService.post(`/api/sanciones/d/${id}`)
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al eliminar sanción')
          })
      })
    },

    async getRules(params = {}) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        const queryParams = new URLSearchParams()
        if (params.search) queryParams.set('search', params.search)
        if (params.active !== undefined) queryParams.set('active', String(params.active))
        if (params.type !== undefined) queryParams.set('type', String(params.type))
        queryParams.set('per_page', '100')
        const query = queryParams.toString()
        ApiService.get('/api/rules' + (query ? `?${query}` : ''))
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al cargar normas')
          })
      })
    },
  },
})
