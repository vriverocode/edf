import { defineStore } from 'pinia'
import moment from 'moment'
import ApiService from '@/services/axios'

export const useReportStore = defineStore('Report', {
  actions: {
    async getBookings(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw ''
        }
        ApiService.setHeader()
        const query = this.filterQuery(filters)
        const url = '/api/reports/bookings' + (query ? `?${query}` : '')
        ApiService.get(url)
          .then(({ data }) => {
            if (data.code != 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al cargar reporte')
          })
      })
    },

    async getBookingsMetrics(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw ''
        }
        ApiService.setHeader()
        const query = this.filterQuery(filters)
        const url = '/api/reports/bookings/metrics' + (query ? `?${query}` : '')
        ApiService.get(url)
          .then(({ data }) => {
            if (data.code != 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al cargar métricas')
          })
      })
    },

    async downloadBookingsExcel(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw ''
        }
        const token = ApiService.getToken()
        const query = this.filterQuery(filters)
        const url = import.meta.env.VITE_LARAVEL_API_URL + '/api/reports/bookings/download-excel' + (query ? `?${query}` : '')
        fetch(url, { headers: { Authorization: `Bearer ${token}` } })
          .then((res) => {
            if (!res.ok) throw new Error('Error al exportar')
            return res.blob()
          })
          .then((blob) => {
            const downloadUrl = window.URL.createObjectURL(blob)
            const a = document.createElement('a')
            a.href = downloadUrl
            a.download = `reporte-reservas-${moment().format('YYYY-MM-DD_HHmm')}.xlsx`
            document.body.appendChild(a)
            a.click()
            a.remove()
            window.URL.revokeObjectURL(downloadUrl)
            resolve(true)
          })
          .catch((err) => {
            console.error(err)
            reject('Error al descargar el archivo')
          })
      })
    },

    async getDelinquents(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        const query = this.filterQuery(filters)
        const url = '/api/reports/delinquents' + (query ? `?${query}` : '')
        ApiService.get(url)
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            reject(response?.data?.error || 'Error al cargar reporte de morosos')
          })
      })
    },

    async getDelinquentsMetrics() {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        ApiService.get('/api/reports/delinquents/metrics')
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            reject(response?.data?.error || 'Error al cargar métricas de morosos')
          })
      })
    },

    async exportDelinquents(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        const token = ApiService.getToken()
        const query = this.filterQuery(filters)
        const url = import.meta.env.VITE_LARAVEL_API_URL + '/api/reports/delinquents/export' + (query ? `?${query}` : '')
        fetch(url, { headers: { Authorization: `Bearer ${token}` } })
          .then((res) => {
            if (!res.ok) throw new Error('Error al exportar')
            return res.blob()
          })
          .then((blob) => {
            const downloadUrl = window.URL.createObjectURL(blob)
            const a = document.createElement('a')
            a.href = downloadUrl
            a.download = 'reporte-morosos.xlsx'
            document.body.appendChild(a)
            a.click()
            a.remove()
            window.URL.revokeObjectURL(downloadUrl)
            resolve(true)
          })
          .catch((err) => {
            console.error(err)
            reject('Error al descargar el archivo')
          })
      })
    },

    async getPaymentsReport(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        const query = this.filterQuery(filters)
        const url = '/api/reports/payments' + (query ? `?${query}` : '')
        ApiService.get(url)
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            reject(response?.data?.error || 'Error al cargar reporte de pagos')
          })
      })
    },

    async exportPaymentsReport(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        const token = ApiService.getToken()
        const query = this.filterQuery(filters)
        const url = import.meta.env.VITE_LARAVEL_API_URL + '/api/reports/payments/export' + (query ? `?${query}` : '')
        fetch(url, { headers: { Authorization: `Bearer ${token}` } })
          .then((res) => {
            if (!res.ok) throw new Error('Error al exportar')
            return res.blob()
          })
          .then((blob) => {
            const downloadUrl = window.URL.createObjectURL(blob)
            const a = document.createElement('a')
            a.href = downloadUrl
            a.download = 'reporte-pagos.xlsx'
            document.body.appendChild(a)
            a.click()
            a.remove()
            window.URL.revokeObjectURL(downloadUrl)
            resolve(true)
          })
          .catch((err) => {
            console.error(err)
            reject('Error al descargar el archivo')
          })
      })
    },

    async getEntriesOuts(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw ''
        }
        ApiService.setHeader()
        const query = this.entriesOutsQuery(filters)
        const url = '/api/reports/entries-outs' + (query ? `?${query}` : '')
        ApiService.get(url)
          .then(({ data }) => {
            if (data.code != 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al cargar reporte de entradas y salidas')
          })
      })
    },

    async exportEntriesOuts(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        const token = ApiService.getToken()
        const query = this.entriesOutsQuery(filters)
        const url = import.meta.env.VITE_LARAVEL_API_URL + '/api/reports/entries-outs/export' + (query ? `?${query}` : '')
        fetch(url, { headers: { Authorization: `Bearer ${token}` } })
          .then((res) => {
            if (!res.ok) throw new Error('Error al exportar')
            return res.blob()
          })
          .then((blob) => {
            const downloadUrl = window.URL.createObjectURL(blob)
            const a = document.createElement('a')
            a.href = downloadUrl
            a.download = `reporte-entradas-salidas-${moment().format('YYYY-MM-DD_HHmm')}.xlsx`
            document.body.appendChild(a)
            a.click()
            a.remove()
            window.URL.revokeObjectURL(downloadUrl)
            resolve(true)
          })
          .catch((err) => {
            console.error(err)
            reject('Error al descargar el archivo')
          })
      })
    },

    entriesOutsQuery(filter) {
      try {
        const params = new URLSearchParams()
        if (!filter || typeof filter !== 'object') return ''
        if (filter.search) params.set('search', String(filter.search))
        if (filter.type && filter.type !== 'all') params.set('type', String(filter.type))
        if (filter.status !== undefined && filter.status !== null && filter.status !== '') params.set('status', String(filter.status))
        if (filter.departament_id) params.set('departament_id', String(filter.departament_id))
        if (filter.date_from) params.set('date_from', String(filter.date_from))
        if (filter.date_to) params.set('date_to', String(filter.date_to))
        if (filter.per_page) params.set('per_page', String(filter.per_page))
        if (filter.page) params.set('page', String(filter.page))
        return params.toString()
      } catch (e) {
        return ''
      }
    },

    filterQuery(filter) {
      try {
        const params = new URLSearchParams()
        if (!filter || typeof filter !== 'object') return ''
        if (filter.search) params.set('search', String(filter.search))
        if (filter.status !== undefined && filter.status !== null && Number(filter.status) >= 0) params.set('status', String(filter.status))
        if (filter.include_cancelled) params.set('include_cancelled', '1')
        if (filter.area_id) params.set('area_id', String(filter.area_id))
        if (filter.rol_id) params.set('rol_id', String(filter.rol_id))
        if (filter.date_from) params.set('date_from', String(filter.date_from))
        if (filter.date_to) params.set('date_to', String(filter.date_to))
        if (filter.sort_by) params.set('sort_by', String(filter.sort_by))
        if (filter.sort_dir) params.set('sort_dir', String(filter.sort_dir))
        if (filter.per_page) params.set('per_page', String(filter.per_page))

        // ¡Esta es la línea clave que faltaba!
        if (filter.page) params.set('page', String(filter.page))

        return params.toString()
      } catch (e) {
        return ''
      }
    },
  },
})
