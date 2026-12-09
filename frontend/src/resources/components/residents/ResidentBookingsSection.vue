<script setup>
import moment from 'moment'

defineProps({
  bookings: { type: Array, default: () => [] },
  title: { type: String, default: 'Reservas realizadas' },
  emptyText: { type: String, default: 'No hay reservas registradas.' },
})

const formatDate = (date) => (date ? moment(date).format('DD/MM/YYYY') : '—')

const paymentAmount = (booking) => {
  if (Number(booking.amount) > 0) {
    return `S/. ${booking.amount}`
  }

  return 'Gratis'
}
</script>

<template>
  <div>
    <div class="text-sm font-bold text-gray-900 uppercase">{{ title }}</div>

    <div v-if="bookings.length" class="space-y-2 mt-2">
      <div
        v-for="booking in bookings"
        :key="booking.id"
        class="flex flex-col md:flex-row md:items-center md:justify-between gap-2 rounded-lg border border-gray-200 px-3 py-2"
      >
        <div class="min-w-0">
          <div class="font-semibold text-gray-900 truncate">
            {{ booking.comun_area?.name || 'Área común' }}
          </div>
          <div class="text-xs text-gray-500 flex flex-wrap items-center gap-2 mt-1">
            <span class="flex items-center gap-1">
              <q-icon name="eva-calendar-outline" size="0.9rem" />
              {{ formatDate(booking.date) }}
            </span>
            <span v-if="booking.time_from || booking.time_to" class="flex items-center gap-1">
              <q-icon name="eva-clock-outline" size="0.9rem" />
              {{ booking.time_from || '—' }} - {{ booking.time_to || '—' }}
            </span>
            <span>{{ paymentAmount(booking) }}</span>
          </div>
        </div>

        <q-badge :color="booking.status_color || 'grey'" class="self-start md:self-center">
          {{ booking.status_label || 'Sin estado' }}
        </q-badge>
      </div>
    </div>

    <div v-else class="mt-2 rounded-lg bg-gray-50 px-3 py-3 text-sm text-gray-500">
      {{ emptyText }}
    </div>
  </div>
</template>
