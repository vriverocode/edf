<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Dialog, Notify } from 'quasar'
import moment from 'moment'
import { useVisitStore } from '@/services/store/visits.store'

const route = useRoute()
const router = useRouter()
const visitStore = useVisitStore()

const rent = ref(null)
const loading = ref(false)
const error = ref(null)
const loadingGuestId = ref(null)
const photoModal = ref(false)
const selectedGuestPhoto = ref('')
const selectedGuestName = ref('')

const mediaUrl = (import.meta.env.VITE_LARAVEL_MEDIA_URL || '').replace(/\/+$/, '')

const guests = computed(() => rent.value?.guest || [])
const bookings = computed(() => rent.value?.bookings || [])
const departament = computed(() => rent.value?.departament || null)
const owner = computed(() => departament.value?.owner || null)

const formatDate = (date) => (date ? moment(date).format('DD/MM/YYYY') : '-')
const formatDateTime = (date) => (date ? moment(date).format('DD/MM/YYYY hh:mm A') : '-')

const getGuestPhotoUrl = (guest) => {
  const photo = guest?.photo
  if (!photo) return ''
  if (String(photo).startsWith('http')) return photo
  return `${mediaUrl}${String(photo).startsWith('/') ? '' : '/'}${photo}`
}

const hasGuestPhoto = (guest) => !!guest?.photo

const openPhotoModal = (guest) => {
  if (!hasGuestPhoto(guest)) {
    Notify.create({
      color: 'warning',
      message: 'Este huésped no tiene foto disponible',
      timeout: 2000,
    })
    return
  }
  selectedGuestPhoto.value = getGuestPhotoUrl(guest)
  selectedGuestName.value = guest.fullname || 'Huésped'
  photoModal.value = true
}

const loadRent = async (silent = false) => {
  const id = route.params.id
  if (!id) {
    error.value = 'ID de reserva Airbnb no proporcionado'
    return
  }

  if (!silent) {
    loading.value = true
  }
  error.value = null

  try {
    const response = await visitStore.getAirbnbDetail(id)
    rent.value = response.data
  } catch (err) {
    const message =
      typeof err === 'string' ? err : err?.error || err?.message || 'Error al cargar la reserva Airbnb'
    if (silent) {
      Notify.create({ color: 'negative', message })
    } else {
      error.value = message
    }
  } finally {
    if (!silent) {
      loading.value = false
    }
  }
}

const markGuestArrived = (guest) => {
  Dialog.create({
    title: 'Confirmar llegada',
    message: `¿Marcar a ${guest.fullname} como llegada confirmada?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    loadingGuestId.value = guest.id
    try {
      const response = await visitStore.markVisitArrived(guest.id)
      if (response.code !== 200) throw response
      Notify.create({
        color: 'primary',
        message: response.data?.message || 'Llegada confirmada',
        timeout: 2500,
      })
      await loadRent(true)
    } catch (err) {
      const msg =
        typeof err === 'string' ? err : err?.error || err?.message || 'No se pudo actualizar la visita'
      Notify.create({ color: 'negative', message: msg })
    } finally {
      loadingGuestId.value = null
    }
  })
}

const markGuestDeparted = (guest) => {
  Dialog.create({
    title: 'Confirmar salida',
    message: `¿Marcar a ${guest.fullname} como salida confirmada?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    loadingGuestId.value = guest.id
    try {
      const response = await visitStore.markVisitDeparted(guest.id)
      if (response.code !== 200) throw response
      Notify.create({
        color: 'positive',
        message: response.data?.message || 'Salida confirmada',
        timeout: 2500,
      })
      await loadRent(true)
    } catch (err) {
      const msg =
        typeof err === 'string' ? err : err?.error || err?.message || 'No se pudo actualizar la visita'
      Notify.create({ color: 'negative', message: msg })
    } finally {
      loadingGuestId.value = null
    }
  })
}

const goToOwner = () => {
  if (owner.value?.id) {
    router.push({ name: 'userDetail', params: { id: owner.value.id } })
  }
}

const goBack = () => {
  router.push({ name: 'airbnbList' })
}

onMounted(() => {
  loadRent()
})
</script>

<template>
  <div class="h-full relative" style="overflow: auto">
    <div class="relative pt-8 pb-8 md:px-6 px-3">
      <div v-if="loading" class="flex flex-col items-center justify-center py-20">
        <q-spinner-dots color="primary" size="4rem" />
        <p class="text-gray-600 font-medium">Cargando reserva Airbnb...</p>
      </div>

      <div v-else-if="error" class="flex flex-col items-center justify-center py-20">
        <div class="w-20 h-20 bg-red-100 rounded-full flex items-center justify-center mb-6">
          <q-icon name="eva-alert-circle-outline" size="2.5rem" color="negative" />
        </div>
        <h2 class="text-xl font-bold text-gray-900 mb-2">No se pudo cargar el detalle</h2>
        <p class="text-gray-600 text-center mb-6">{{ error }}</p>
        <div class="flex gap-3">
          <q-btn outline color="primary" no-caps label="Volver al listado" @click="goBack" />
          <q-btn color="primary" unelevated no-caps label="Reintentar" @click="loadRent()" />
        </div>
      </div>

      <div v-else-if="rent" class="max-w-5xl mx-auto pb-8">
        <q-btn
          flat
          color="primary"
          icon="eva-arrow-back-outline"
          label="Volver al listado"
          no-caps
          class="q-mb-md"
          @click="goBack"
        />

        <div class="bg-white rounded-xl shadow-lg border border-gray-100 overflow-hidden">
          <div
            class="flex flex-col md:flex-row md:items-start md:justify-between gap-4 p-5 border-b border-gray-100"
          >
            <div class="flex items-center gap-4">
              <div
                class="w-16 h-16 rounded-xl flex items-center justify-center text-2xl font-bold text-white shrink-0"
                style="background: #1976d2"
              >
                {{ rent.name_to?.charAt(0)?.toUpperCase() || 'A' }}
              </div>
              <div>
                <div class="text-2xl font-bold text-gray-900">
                  {{ rent.name_to || `Reserva #${rent.id}` }}
                </div>
                <div class="text-sm text-gray-500">Estadía Airbnb #{{ rent.id }}</div>
                <div class="flex flex-wrap items-center gap-2 mt-2">
                  <q-badge :color="rent.status_color">{{ rent.status_label }}</q-badge>
                  <span class="text-sm text-gray-500">
                    {{ formatDate(rent.init_day) }} al {{ formatDate(rent.end_date) }}
                  </span>
                </div>
              </div>
            </div>

            <div class="text-sm text-gray-500 md:text-right">
              <div>Creada el {{ formatDate(rent.created_at) }}</div>
              <div class="font-semibold text-gray-700">
                Unidad #{{ departament?.number || 'N/A' }}
              </div>
            </div>
          </div>

          <div class="p-5">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-x-10 gap-y-5">
              <div class="border-b border-gray-100 pb-3">
                <div class="text-xs uppercase tracking-wide text-gray-500">Estado</div>
                <div class="mt-1">
                  <q-badge :color="rent.status_color">{{ rent.status_label }}</q-badge>
                </div>
              </div>

              <div class="border-b border-gray-100 pb-3">
                <div class="text-xs uppercase tracking-wide text-gray-500">Fechas de estadía</div>
                <div class="font-semibold text-gray-900">
                  {{ formatDate(rent.init_day) }} al {{ formatDate(rent.end_date) }}
                </div>
              </div>

              <div class="border-b border-gray-100 pb-3">
                <div class="text-xs uppercase tracking-wide text-gray-500">Huéspedes</div>
                <div class="font-semibold text-gray-900">
                  {{ rent.quantity || guests.length }}
                </div>
              </div>

              <div class="border-b border-gray-100 pb-3">
                <div class="text-xs uppercase tracking-wide text-gray-500">Cuenta Airbnb</div>
                <div class="font-semibold text-gray-900">{{ rent.user?.name || '-' }}</div>
                <div v-if="rent.user?.email" class="text-sm text-gray-500">
                  {{ rent.user.email }}
                </div>
                <div v-if="rent.user?.phone" class="text-sm text-gray-500">
                  {{ rent.user.phone }}
                </div>
              </div>

              <div class="border-b border-gray-100 pb-3">
                <div class="text-xs uppercase tracking-wide text-gray-500">Creada por</div>
                <div class="font-semibold text-gray-900">{{ rent.creator?.name || '-' }}</div>
              </div>

              <div class="border-b border-gray-100 pb-3">
                <div class="text-xs uppercase tracking-wide text-gray-500">Unidad</div>
                <div class="font-semibold text-gray-900">
                  #{{ departament?.number || 'N/A' }}
                  <span v-if="departament?.type_label">· {{ departament.type_label }}</span>
                  <span v-if="departament?.rent_type_label">
                    · {{ departament.rent_type_label }}
                  </span>
                </div>
              </div>

              <div class="border-b border-gray-100 pb-3">
                <div class="text-xs uppercase tracking-wide text-gray-500">Ubicación</div>
                <div class="font-semibold text-gray-900">
                  {{ departament?.address || 'Sin dirección registrada' }}
                </div>
                <div class="text-sm text-gray-500">
                  <span v-if="departament?.block">Bloque {{ departament.block }} · </span>
                  <span v-if="departament?.floor">Piso {{ departament.floor }} · </span>
                  <span v-if="departament?.area">Área {{ departament.area }}</span>
                </div>
              </div>

              <div class="border-b border-gray-100 pb-3">
                <div class="text-xs uppercase tracking-wide text-gray-500">Propietario</div>
                <div
                  v-if="owner"
                  class="font-semibold text-primary cursor-pointer hover:underline"
                  @click="goToOwner"
                >
                  {{ owner.name }}
                </div>
                <div v-else class="font-semibold text-gray-900">-</div>
                <div v-if="owner?.phone" class="text-sm text-gray-500">{{ owner.phone }}</div>
                <div v-if="owner?.email" class="text-sm text-gray-500">{{ owner.email }}</div>
              </div>
            </div>
          </div>
        </div>

        <div class="mt-6 bg-white rounded-xl shadow-lg border border-gray-100 p-5">
          <div class="flex items-center justify-between mb-4">
            <div>
              <div class="text-lg font-bold text-gray-900">Huéspedes y visitas</div>
              <div class="text-sm text-gray-500">Visitas vinculadas a esta estadía</div>
            </div>
            <q-badge color="primary">{{ guests.length }}</q-badge>
          </div>

          <div v-if="guests.length" class="space-y-3">
            <div
              v-for="guest in guests"
              :key="guest.id"
              class="guest-row border border-gray-200 rounded-xl p-4"
            >
              <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-3">
                <div class="flex items-start gap-3">
                  <div
                    class="guest-avatar w-12 h-12 rounded-xl shrink-0 flex items-center justify-center text-lg font-bold text-white"
                    style="background: #226fb5"
                  >
                    <img
                      v-if="hasGuestPhoto(guest)"
                      :src="getGuestPhotoUrl(guest)"
                      :alt="guest.fullname"
                    />
                    <span v-else>{{ guest.fullname?.charAt(0)?.toUpperCase() || '?' }}</span>
                  </div>
                  <div>
                    <div class="font-semibold text-gray-900">{{ guest.fullname }}</div>
                    <div class="text-sm text-gray-500">DNI: {{ guest.dni || 'N/A' }}</div>
                    <div class="text-sm text-gray-500">
                      {{ formatDate(guest.date) }}
                      <template v-if="guest.hour">· {{ guest.hour }}</template>
                    </div>
                    <div v-if="guest.arrived_date" class="text-sm text-gray-500">
                      Llegada: {{ formatDateTime(guest.arrived_date) }}
                    </div>
                    <div v-if="guest.departed_date" class="text-sm text-gray-500">
                      Salida: {{ formatDateTime(guest.departed_date) }}
                    </div>
                    <q-btn
                      flat
                      dense
                      color="primary"
                      no-caps
                      label="Ver foto"
                      class="q-mt-xs q-px-none"
                      @click="openPhotoModal(guest)"
                    />
                  </div>
                </div>

                <div class="flex flex-col items-start md:items-end gap-2">
                  <q-badge :color="guest.status_color">{{ guest.status_label }}</q-badge>
                  <q-btn
                    v-if="Number(guest.status) === 1"
                    color="primary"
                    unelevated
                    no-caps
                    size="sm"
                    :loading="loadingGuestId === guest.id"
                    :disable="loadingGuestId !== null"
                    label="Marcar llegado"
                    @click="markGuestArrived(guest)"
                  />
                  <q-btn
                    v-else-if="Number(guest.status) === 2"
                    color="positive"
                    unelevated
                    no-caps
                    size="sm"
                    :loading="loadingGuestId === guest.id"
                    :disable="loadingGuestId !== null"
                    label="Marcar salida"
                    @click="markGuestDeparted(guest)"
                  />
                  <q-btn
                    v-else-if="Number(guest.status) === 3"
                    color="grey-6"
                    unelevated
                    no-caps
                    size="sm"
                    disable
                    label="Salida confirmada"
                  />
                </div>
              </div>
            </div>
          </div>

          <div v-else class="text-center text-gray-500 py-10">
            No hay huéspedes registrados en esta estadía.
          </div>
        </div>

        <div class="mt-6 bg-white rounded-xl shadow-lg border border-gray-100 p-5">
          <div class="flex items-center justify-between mb-4">
            <div>
              <div class="text-lg font-bold text-gray-900">Reservas realizadas</div>
              <div class="text-sm text-gray-500">
                Áreas comunes reservadas por la cuenta Airbnb durante la estadía
              </div>
            </div>
            <q-badge color="primary">{{ bookings.length }}</q-badge>
          </div>

          <div v-if="bookings.length" class="space-y-3">
            <div
              v-for="booking in bookings"
              :key="booking.id"
              class="border border-gray-200 rounded-xl p-4 flex flex-col md:flex-row md:items-center md:justify-between gap-3"
            >
              <div>
                <div class="font-semibold text-gray-900">
                  {{ booking.comunArea?.name || 'Área común' }}
                </div>
                <div class="text-sm text-gray-500">
                  {{ formatDate(booking.date) }} · {{ booking.time_from }} - {{ booking.time_to }}
                </div>
                <div class="text-sm text-gray-500">Reserva #{{ booking.booking_number }}</div>
              </div>
              <div class="flex items-center gap-3">
                <span v-if="booking.amount > 0" class="font-semibold text-gray-900">
                  S/ {{ booking.amount }}
                </span>
                <q-badge :color="booking.status_color">{{ booking.status_label }}</q-badge>
              </div>
            </div>
          </div>

          <div v-else class="text-center text-gray-500 py-10">
            No hay reservas registradas en las fechas de la estadía.
          </div>
        </div>
      </div>

      <div v-else class="flex flex-col items-center justify-center py-20">
        <div class="w-20 h-20 bg-gray-100 rounded-full flex items-center justify-center mb-6">
          <q-icon name="eva-home-outline" size="2.5rem" color="grey-5" />
        </div>
        <h2 class="text-xl font-bold text-gray-900 mb-2">Reserva Airbnb no encontrada</h2>
        <p class="text-gray-600 text-center mb-6">
          La reserva solicitada no existe o no tienes permisos para verla.
        </p>
        <q-btn color="primary" unelevated no-caps label="Volver al listado" @click="goBack" />
      </div>
    </div>
  </div>

  <q-dialog v-model="photoModal">
    <q-card style="width: 500px; max-width: 95vw; border-radius: 12px">
      <q-card-section class="row items-center justify-between q-pb-sm">
        <div class="text-h6 text-weight-bold">Foto de {{ selectedGuestName }}</div>
        <q-btn icon="eva-close" flat round dense v-close-popup />
      </q-card-section>

      <q-separator />

      <q-card-section class="flex flex-center q-pa-md">
        <img
          :src="selectedGuestPhoto"
          alt="Foto del huésped"
          style="max-width: 100%; height: auto; border-radius: 8px; object-fit: contain"
        />
      </q-card-section>
    </q-card>
  </q-dialog>
</template>

<style scoped>
.guest-row {
  overflow: hidden;
}

.guest-avatar {
  overflow: hidden;
}

.guest-avatar img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
</style>
