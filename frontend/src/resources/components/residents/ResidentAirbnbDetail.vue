<script setup>
import { ref } from 'vue'
import moment from 'moment'
import ResidentBookingsSection from './ResidentBookingsSection.vue'

defineProps({
  rents: { type: Array, default: () => [] },
})

const mediaUrl = (import.meta.env.VITE_LARAVEL_MEDIA_URL || '').replace(/\/+$/, '')

const photoDialog = ref(false)
const selectedGuestPhoto = ref('')
const selectedGuestName = ref('')

const formatDate = (date) => (date ? moment(date).format('DD/MM/YYYY') : '—')
const formatDateTime = (date) => (date ? moment(date).format('DD/MM/YYYY hh:mm A') : '—')

const durationDays = (rent) => {
  if (rent.duration_days !== undefined && rent.duration_days !== null) {
    return rent.duration_days
  }

  if (!rent.init_day || !rent.end_date) {
    return null
  }

  return moment(rent.end_date).startOf('day').diff(moment(rent.init_day).startOf('day'), 'days') + 1
}

const guests = (rent) => rent.guest || []

const guestStatusInfo = (guest) => {
  const status = Number(guest?.status)

  if (status === 3 || guest?.departed_date) {
    return { label: 'Salida confirmada', color: 'positive' }
  }

  if (status === 2 || guest?.arrived_date) {
    return { label: 'Ya llegó · Falta confirmar salida', color: 'primary' }
  }

  if (status === 0) {
    return { label: 'Cancelada', color: 'negative' }
  }

  return { label: 'Pendiente', color: 'warning' }
}

const rentGuestStatusInfo = (rent) => {
  const guestList = guests(rent)

  if (!guestList.length) {
    return guestStatusInfo({ status: rent.status })
  }

  const statuses = guestList.map((guest) => Number(guest.status))

  if (statuses.every((status) => status === 3)) {
    return { label: 'Salida confirmada', color: 'positive' }
  }

  if (statuses.some((status) => status === 2)) {
    return { label: 'Ya llegó · Falta confirmar salida', color: 'primary' }
  }

  if (statuses.every((status) => status === 0)) {
    return { label: 'Cancelada', color: 'negative' }
  }

  return { label: 'Pendiente', color: 'warning' }
}

const guestPhotoUrl = (guest) => {
  if (!guest?.photo) {
    return ''
  }

  if (String(guest.photo).startsWith('http')) {
    return guest.photo
  }

  return `${mediaUrl}${String(guest.photo).startsWith('/') ? '' : '/'}${guest.photo}`
}

const openGuestPhoto = (guest) => {
  if (!guest?.photo) {
    return
  }

  selectedGuestPhoto.value = guestPhotoUrl(guest)
  selectedGuestName.value = guest.fullname || 'Huésped'
  photoDialog.value = true
}
</script>

<template>
  <div>
    <div class="text-sm font-bold text-gray-900 uppercase pt-2">Estadía Airbnb</div>

    <div v-if="rents.length" class="space-y-4 mt-2">
      <div v-for="rent in rents" :key="rent.id" class="">
        <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-3">
          <div>
            <div class="text-base font-bold text-gray-900">
              {{ rent.name_to || `Estadía #${rent.id}` }}
            </div>
            <div class="text-xs text-gray-500 mt-1">
              Unidad #{{ rent.departament?.number || 'N/A' }}
              <template v-if="rent.departament?.owner?.name">
                · Propietario: {{ rent.departament.owner.name }}
              </template>
            </div>
          </div>

          <div class="flex flex-wrap justify-end gap-2">
            <q-badge :color="rent.status_color || 'grey'" style="width: max-content">
              {{ rent.status_label || 'Sin estado' }}
            </q-badge>
            <q-badge :color="rentGuestStatusInfo(rent).color" style="width: max-content">
              {{ rentGuestStatusInfo(rent).label }}
            </q-badge>
          </div>
        </div>

        <div class="grid grid-cols-2 gap-x-6 gap-y-3 mt-4">
          <div>
            <div class="text-xs uppercase tracking-wide text-gray-500">Fechas de estadía</div>
            <div class="font-semibold text-gray-900">
              {{ formatDate(rent.init_day) }} al {{ formatDate(rent.end_date) }}
            </div>
          </div>

          <div>
            <div class="text-xs uppercase tracking-wide text-gray-500">Duración</div>
            <div class="font-semibold text-gray-900">
              {{ durationDays(rent) !== null ? `${durationDays(rent)} días` : '—' }}
            </div>
          </div>

          <div>
            <div class="text-xs uppercase tracking-wide text-gray-500">Huéspedes declarados</div>
            <div class="font-semibold text-gray-900">
              {{ rent.quantity || guests(rent).length }}
            </div>
          </div>

          <div>
            <div class="text-xs uppercase tracking-wide text-gray-500">Cuenta Airbnb</div>
            <div class="font-semibold text-gray-900">{{ rent.user?.name || '—' }}</div>
            <div v-if="rent.user?.email" class="text-xs text-gray-500">{{ rent.user.email }}</div>
            <div v-if="rent.user?.phone" class="text-xs text-gray-500">{{ rent.user.phone }}</div>
          </div>

          <div>
            <div class="text-xs uppercase tracking-wide text-gray-500">Registrada por</div>
            <div class="font-semibold text-gray-900">{{ rent.creator?.name || '—' }}</div>
          </div>

          <div>
            <div class="text-xs uppercase tracking-wide text-gray-500">Huéspedes registrados</div>
            <div class="font-semibold text-gray-900">{{ guests(rent).length }}</div>
          </div>
        </div>

        <div class="mt-5 pt-4 border-t border-gray-100">
          <div class="text-xs font-bold text-gray-900 uppercase">Huéspedes</div>

          <div v-if="guests(rent).length" class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-2">
            <div
              v-for="guest in guests(rent)"
              :key="guest.id"
              class="flex items-start gap-3 rounded-lg border border-gray-200 p-3"
            >
              <div
                class="guest-photo flex items-center justify-center bg-gray-100 text-gray-600 font-bold"
                :class="{ 'cursor-pointer': guest.photo }"
                @click="openGuestPhoto(guest)"
              >
                <img
                  v-if="guest.photo"
                  :src="guestPhotoUrl(guest)"
                  :alt="guest.fullname"
                  class="guest-photo-img"
                />
                <span v-else>{{ guest.fullname?.charAt(0)?.toUpperCase() || '?' }}</span>
              </div>

              <div class="min-w-0 flex-1">
                <div class="font-semibold text-gray-900 truncate">
                  {{ guest.fullname || 'Huésped' }}
                </div>
                <div class="text-xs text-gray-500">DNI: {{ guest.dni || '—' }}</div>
                <div v-if="guest.arrived_date" class="text-xs text-gray-500">
                  Llegada: {{ formatDateTime(guest.arrived_date) }}
                </div>
                <div v-if="guest.departed_date" class="text-xs text-gray-500">
                  Salida: {{ formatDateTime(guest.departed_date) }}
                </div>
                <div v-if="guest.photo" class="text-xs text-primary font-semibold mt-1">
                  Ver foto
                </div>
              </div>

              <q-badge :color="guestStatusInfo(guest).color" class="self-start">
                {{ guestStatusInfo(guest).label }}
              </q-badge>
            </div>
          </div>

          <div v-else class="mt-2 rounded-lg bg-gray-50 px-3 py-3 text-sm text-gray-500">
            Esta estadía no tiene huéspedes registrados.
          </div>
        </div>

        <div class="mt-5 pt-4 border-t border-gray-100">
          <ResidentBookingsSection
            :bookings="rent.bookings || []"
            title="Reservas durante la estadía"
            empty-text="No hay reservas realizadas durante esta estadía."
          />
        </div>
      </div>
    </div>

    <div v-else class="mt-2 rounded-lg bg-gray-50 px-3 py-3 text-sm text-gray-500">
      No hay estadías Airbnb registradas para este residente.
    </div>

    <q-dialog v-model="photoDialog">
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
  </div>
</template>

<style scoped>
.guest-photo {
  height: 3rem;
  width: 3rem;
  min-width: 3rem;
  border-radius: 0.6rem;
  overflow: hidden;
}

.guest-photo-img {
  height: 100%;
  width: 100%;
  object-fit: cover;
}
</style>
