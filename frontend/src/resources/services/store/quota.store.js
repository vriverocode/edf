import { defineStore } from 'pinia'
import ApiService from '@/services/axios'
import { Capacitor } from '@capacitor/core'
import { Filesystem, Directory } from '@capacitor/filesystem'
import { FileOpener } from '@capawesome-team/capacitor-file-opener'

const blobToBase64 = (blob) =>
  new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onerror = reject
    reader.onload = () => {
      const result = reader.result
      if (typeof result === 'string') {
        const base64 = result.includes(',') ? result.split(',')[1] : result
        resolve(base64)
      } else {
        reject(new Error('Failed to convert blob to base64'))
      }
    }
    reader.readAsDataURL(blob)
  })

const downloadPdfFromUrl = async (url, filename) => {
  const token = ApiService.getToken()
  const res = await fetch(url, { headers: { Authorization: 'Bearer ' + token } })
  if (!res.ok) throw new Error('download-failed')

  const contentType = res.headers.get('content-type') || ''
  if (contentType && !contentType.includes('application/pdf')) {
    let message = 'download-failed'
    if (contentType.includes('application/json')) {
      try {
        const data = await res.json()
        message = data.error || data.message || message
      } catch {}
    }
    throw new Error(message)
  }

  const blob = await res.blob()

  if (Capacitor.isNativePlatform()) {
    const base64Data = await blobToBase64(blob)
    const savedFile = await Filesystem.writeFile({
      path: filename,
      data: base64Data,
      directory: Directory.Cache,
      recursive: true
    })
    await FileOpener.openFile({
      path: savedFile.uri,
      mimeType: 'application/pdf'
    })
    return true
  }

  const downloadUrl = window.URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = downloadUrl
  a.download = filename
  document.body.appendChild(a)
  a.click()
  a.remove()
  window.URL.revokeObjectURL(downloadUrl)

  return true
}

export const useQuotaStore = defineStore('Quota', {
  actions: {
    async getQuotasByUser(filters) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }

        ApiService.setHeader();
        const query = this.filterQuery(filters);
        const url = '/api/quotas' + (query ? `?${query}` : '');

        ApiService.get(url)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });

      })
    },
    async getMonthlyGlobalQuotasForAdmin(filters) {
      return await this.getAdminGroupedByOwnerForMonth(filters?.month, { year: filters?.year, status: filters?.status });
    },
    async getAdminMonthlySummary(filters = {}) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        const query = this.filterQuery(filters);
        const url = '/api/quotas/admin/monthly-summary' + (query ? `?${query}` : '');
        ApiService.get(url)
          .then(({ data }) => {
            if (data.code != 200) throw data;
            resolve(data);
          })
          .catch(({ response }) => {
            reject(response?.data?.error ?? response?.data);
          });
      });
    },
    async getAdminGroupedByOwnerForMonth(month, { year, status, ownerSearch, deptSearch } = {}) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        const params = new URLSearchParams();
        if (year) params.set('year', String(year));
        if (status !== undefined && status !== null && status !== '' && Number(status) !== 4) {
          params.set('status', String(status));
        }
        if (ownerSearch) params.set('owner_search', String(ownerSearch));
        if (deptSearch) params.set('dept_search', String(deptSearch));
        const qs = params.toString();
        const url = `/api/quotas/admin/by-month/${month}` + (qs ? `?${qs}` : '');
        ApiService.get(url)
          .then(({ data }) => {
            if (data.code != 200) throw data;
            resolve(data);
          })
          .catch(({ response }) => {
            reject(response?.data?.error ?? response?.data);
          });
      });
    },
    async createQuota(data) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.post('/api/quotas', data)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            if (response.data.code == 403) {
              reject(response.data);
            }
            reject(response.data.error);
          });

      })

    },
    async createQuotaPay(postData) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.post('/api/pays/quotas', postData.data)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });

      })

    },

    async getQuotaById(id, quotaIds = []) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();

        const ids = (Array.isArray(quotaIds) ? quotaIds : String(quotaIds || '').split(','))
          .map(Number)
          .filter((quotaId) => quotaId > 0)
        const params = new URLSearchParams()
        ids.forEach((quotaId) => params.append('quota_ids[]', String(quotaId)))
        const query = params.toString()

        ApiService.get('/api/quotas/byId/' + id + (query ? '?' + query : ''))
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });

      })
    },
    async getQuotaByMonth(month, data = null) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        let query = '';
        if (data != null) {
          const params = new URLSearchParams()
          if (data.year) params.set('year', String(data.year))
          if (data.owner) params.set('owner', String(data.owner))
          if (data.status !== undefined && data.status !== null && data.status !== '') params.set('status', String(data.status))
          if (data.departament_ids && data.departament_ids.length) {
            data.departament_ids.forEach(id => params.append('departament_ids[]', String(id)))
          }
          const qs = params.toString()
          query = qs ? '?' + qs : ''
        }
        ApiService.setHeader();
        ApiService.get('/api/quotas/byMonth/' + month + query)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });

      })
    },
    // Cuotas mensuales pendientes de un usuario, agrupadas por mes. Solo admin
    // (registerPay.vue): permite registrar un pago abarcando varios meses sin
    // elegir mes/año de antemano.
    async getQuotasPendingByOwner(ownerId, status = 1) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.get('/api/quotas/by-owner/' + ownerId + '?status=' + status)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al obtener cuotas del usuario');
          });

      })
    },
    async getQuotaByPayId(payId) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.get('/api/quotas/byPay/' + payId)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });

      })
    },
    async getClientWaterDetailByQuotaId(id) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.get('/api/quotas/client-water-detail/' + id)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al obtener detalle de medicion de agua');
          });
      })
    },
    async getClientMaintenanceDetailByQuotaId(id) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.get('/api/quotas/client-maintenance-detail/' + id)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response?.data?.error || 'Error al obtener detalle de mantenimiento');
          });
      })
    },
    async getQuotaByArea(area) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.get('/api/quotas/byArea/' + area)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });

      })
    },

    async updateQuota(data) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.put('/api/quotas/' + data.id, data)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            if (response.data.code == 403) {
              reject(response.data);
            }
            reject(response.data.error);
          });

      })

    },
    async getMonthlyPaymentsReport(year, userId = null) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        const userParam = userId ? '&user_id=' + userId : ''
        ApiService.get('/api/reports/monthly-payments?year=' + year + userParam)
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            reject(response?.data?.error || 'Error al cargar reporte de pagos mensuales')
          })
      })
    },
    async exportMonthlyPaymentsReport(year, userId = null) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        const token = ApiService.getToken()
        const userParam = userId ? '&user_id=' + userId : ''
        const url = import.meta.env.VITE_LARAVEL_API_URL + '/api/reports/monthly-payments/export?year=' + year + userParam
        fetch(url, { headers: { Authorization: 'Bearer ' + token } })
          .then((res) => {
            if (!res.ok) throw new Error('Error al exportar')
            return res.blob()
          })
          .then((blob) => {
            const downloadUrl = window.URL.createObjectURL(blob)
            const a = document.createElement('a')
            a.href = downloadUrl
            a.download = 'reporte-cuotas-mensuales-' + year + '.xlsx'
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
    async getUserQuotasReport(year, month, search = '') {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        const params = `year=${year}&month=${month}&search=${encodeURIComponent(search || '')}`
        ApiService.get('/api/reports/user-quotas?' + params)
          .then(({ data }) => {
            if (data.code !== 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            reject(response?.data?.error || 'Error al cargar reporte de cuotas por usuario')
          })
      })
    },
    async exportUserQuotasReport(year, month, search = '') {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        const token = ApiService.getToken()
        const params = `year=${year}&month=${month}&search=${encodeURIComponent(search || '')}`
        const url = import.meta.env.VITE_LARAVEL_API_URL + '/api/reports/user-quotas/export?' + params
        fetch(url, { headers: { Authorization: 'Bearer ' + token } })
          .then((res) => {
            if (!res.ok) throw new Error('Error al exportar')
            return res.blob()
          })
          .then((blob) => {
            const downloadUrl = window.URL.createObjectURL(blob)
            const a = document.createElement('a')
            a.href = downloadUrl
            a.download = 'reporte-cuotas-usuario-' + month + '-' + year + '.xlsx'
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
    async downloadQuotaStatement(quotaIds) {
      const ids = (quotaIds || []).map(Number).filter((id) => id > 0)
      if (!ids.length) throw 'Debes seleccionar al menos una cuota.'
      if (!ApiService.getToken()) throw ''

      const params = new URLSearchParams()
      ids.forEach((id) => params.append('quota_ids[]', String(id)))
      const url = import.meta.env.VITE_LARAVEL_API_URL +
        '/api/bill-invoices/client-statement?' + params.toString()

      try {
        return await downloadPdfFromUrl(url, 'estado-cuenta-cuotas.pdf')
      } catch (err) {
        console.error(err)
        const msg = typeof err === 'string' ? err : err?.message
        throw (msg && msg !== 'download-failed') ? msg : 'No se pudo descargar el estado de cuenta'
      }
    },
    async downloadQuotaReceipt(quotaIdOrIds) {
      if (!ApiService.getToken()) throw ''

      let url = import.meta.env.VITE_LARAVEL_API_URL + '/api/bill-invoices/client-download'

      if (Array.isArray(quotaIdOrIds)) {
        const ids = quotaIdOrIds.map(Number).filter((id) => id > 0)
        if (!ids.length) throw 'Debes seleccionar al menos una cuota.'
        const params = new URLSearchParams()
        ids.forEach((id) => params.append('quota_ids[]', String(id)))
        url += '?' + params.toString()
      } else {
        url += '/' + quotaIdOrIds
      }

      try {
        const fileLabel = Array.isArray(quotaIdOrIds) ? quotaIdOrIds.join('-') : quotaIdOrIds
        return await downloadPdfFromUrl(url, 'recibo-cuota-' + fileLabel + '.pdf')
      } catch (err) {
        console.error(err)
        const msg = typeof err === 'string' ? err : err?.message
        throw (msg && msg !== 'download-failed') ? msg : 'No se pudo descargar el recibo'
      }
    },
    async getAvailableQuotaInDayByArea(data) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.get('/api/quotas/availableBooking/' + data.idArea + '?date=' + data.date + '&')
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });
      })

    },
    async deleteQuota(id) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.delete('/api/quotas/' + id)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });
      })
    },
    async cancelQuota(id) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.post('/api/quotas/cancel/' + id)
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });
      })
    },
    async getPendingQuota() {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        ApiService.get('/api/quotas/pendings')
          .then(({ data }) => {
            if (data.code != 200) throw data;

            resolve(data);
          }).catch(({ response }) => {
            console.error(response)
            reject(response.data.error);
          });
      })
    },
    async sendDelinquentReminder(userIds, message = null) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw '';
        ApiService.setHeader();
        ApiService.post('/api/reports/delinquents/send-reminder', { user_ids: userIds, message })
          .then(({ data }) => {
            if (data.code !== 200) throw data;
            resolve(data);
          })
          .catch(({ response }) => {
            reject(response?.data?.error || 'Error al enviar recordatorios');
          });
      });
    },
    async generateMonthlyQuotas(month, year) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        ApiService.post('/api/quotas/generate?month=' + month + '&year=' + year)
          .then(({ data }) => {
            if (data.code != 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            reject(response?.data?.error || 'Error al generar cuotas')
          })
      })
    },
    async createQuotasBatch(payload) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) throw ''
        ApiService.setHeader()
        ApiService.post('/api/quotas/admin/batch', payload)
          .then(({ data }) => {
            if (data.code != 200) throw data
            resolve(data)
          })
          .catch(({ response }) => {
            reject(response?.data?.error || 'Error al crear cuotas')
          })
      })
    },

    // Verifica si el usuario puede pagar las cuotas indicadas antes de abrir el
    // formulario de pago. Devuelve { payable, reason, blocked_by, message }.
    // La regla vive en QuotaPaymentEligibilityService, la misma que usa
    // storePay al registrar el pago.
    async getQuotaPaymentEligibility(quotaIds) {
      return await new Promise((resolve, reject) => {
        if (!ApiService.getToken()) {
          throw '';
        }
        ApiService.setHeader();
        const params = new URLSearchParams();
        (Array.isArray(quotaIds) ? quotaIds : [quotaIds])
          .filter((id) => id !== null && id !== undefined && id !== '')
          .forEach((id) => params.append('quota_ids[]', String(id)));
        const qs = params.toString();

        ApiService.get(`/api/quotas/payment-eligibility${qs ? '?' + qs : ''}`)
          .then(({ data }) => {
            if (data.code != 200) {
              throw data;
            }
            resolve(data.data);
          })
          .catch(({ response }) => {
            reject(response?.data?.error || 'No se pudo verificar la cuota');
          });
      });
    },

    filterQuery(filter) {
      try {
        const params = new URLSearchParams();
        if (!filter || typeof filter !== 'object') return '';
        if (filter.status !== undefined && Number(filter.status) !== 4) params.set('status', String(filter.status));
        if (filter.area_id) params.set('area_id', String(filter.area_id));
        if (filter.date_from) params.set('date_from', String(filter.date_from));
        if (filter.date_to) params.set('date_to', String(filter.date_to));
        if (filter.amount_type) params.set('amount_type', String(filter.amount_type));
        if (filter.sort_by) params.set('sort_by', String(filter.sort_by));
        if (filter.sort_dir) params.set('sort_dir', String(filter.sort_dir));
        if (Array.isArray(filter.departament_ids)) {
          filter.departament_ids.forEach(id => params.append('departament_ids[]', String(id)))
        }
        return params.toString();
      } catch (e) {
        return '';
      }
    }

  },
})
