<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { Notify } from 'quasar'
import { useApartmentStore } from '@/services/store/apartment.store'
import { usePayStore } from '@/services/store/pay.store'
import { useReserveStore } from '@/services/store/reserve.store'
import moment from 'moment'
import esMx from 'moment/locale/es-mx'
moment.locale('es-mx', {
  relativeTime: {
    future: 'en %s',
    past: 'hace %s',
    s: 'unos segundos',
    ss: '%d segundos',
    m: 'un minuto',
    mm: '%d minutos',
    h: 'una hora',
    hh: '%d horas',
    d: 'un día',
    dd: '%d días',
    w: 'una semana',
    ww: '%d semanas',
    M: 'un mes',
    MM: '%d meses',
    y: 'un año',
    yy: '%d años',
  },
});
const route = useRoute()
const apartmentStore = useApartmentStore()
const payStore = usePayStore()
const reserveStore = useReserveStore()

const loading = ref(true)
const apartment = ref(null)
const owner = ref(null)
const ownerPays = ref([])
const ownerReserves = ref([])
const reservesPage = ref(1)
const reservesPerPage = ref(5)
const reservesTotal = ref(0)
const occupancyPeople = ref([])

const ownerName = computed(() => owner.value?.name || 'Sin propietario asignado')

const rentTypeMeta = computed(() => {
  const rentType = Number(apartment.value?.rent_type ?? 0)
  const meta = {
    1: { label: apartment.value?.rent_type_label || 'Propietario', color: 'blue' },
    2: { label: apartment.value?.rent_type_label || 'Inquilino', color: 'orange' },
    3: { label: apartment.value?.rent_type_label || 'Airbnb', color: 'deep-purple' },
  }

  return meta[rentType] || { label: 'Sin definir', color: 'grey' }
})

const occupancySections = computed(() => [
  {
    key: 'inquilinos',
    title: 'Inquilinos',
    icon: 'eva-person-outline',
    color: 'orange',
    empty: 'Sin inquilinos registrados.',
    people: occupancyPeople.value.filter((person) => Number(person.type) === 3),
  },
  {
    key: 'residentes',
    title: 'Residentes',
    icon: 'eva-people-outline',
    color: 'teal',
    empty: 'Sin residentes o familiares registrados.',
    people: occupancyPeople.value.filter((person) => Number(person.type) === 4),
  },
  {
    key: 'airbnb',
    title: 'Airbnb',
    icon: 'eva-globe-2-outline',
    color: 'deep-purple',
    empty: 'Sin registros Airbnb.',
    people: occupancyPeople.value.filter((person) => Number(person.type) === 5),
  },
])

const occupancyTotal = computed(() => occupancyPeople.value.length)

const formatOccupancyDate = (date) => {
  if (!date) return '—'
  const parsed = moment(date)
  return parsed.isValid() ? parsed.format('DD/MM/YYYY') : date
}

const occupantStatusLabel = (person) => {
  if (!person?.user) return '—'
  if (person.user.deleted_at) return 'Eliminado'
  return person.user.status_label || '—'
}

const occupantStatusColor = (person) => {
  if (!person?.user || person.user.deleted_at) return 'grey'
  const colors = { 1: 'positive', 2: 'negative', 3: 'grey' }
  return colors[Number(person.user.status)] || 'grey'
}

const reservesMaxPage = computed(() =>
  Math.max(1, Math.ceil(reservesTotal.value / reservesPerPage.value))
)

const paginatedReserves = computed(() => {
  const start = (reservesPage.value - 1) * reservesPerPage.value
  return ownerReserves.value.slice(start, start + reservesPerPage.value)
})

const loadOwnerInfo = async () => {
  loading.value = true
  try {
    const [apartmentResponse, peopleResponse] = await Promise.all([
      apartmentStore.getApartmentById(route.params.id),
      apartmentStore.getApartmentPeople(route.params.id)
    ])
    if (apartmentResponse.code !== 200) throw apartmentResponse
    if (peopleResponse.code !== 200) throw peopleResponse
    apartment.value = apartmentResponse.data
    owner.value = apartmentResponse.data.owner || null
    occupancyPeople.value = (peopleResponse.data?.people || []).filter((person) =>
      [3, 4, 5].includes(Number(person.type))
    )

    if (!owner.value) {
      ownerPays.value = []
      ownerReserves.value = []
      reservesTotal.value = 0
      reservesPage.value = 1
      return
    }

    const [paysResponse, reservesResponse] = await Promise.all([
      payStore.getPaysByUser({}),
      reserveStore.getReservesByUser({ user_id: owner.value.id, per_page: 100 })
    ])
    ownerPays.value = (paysResponse.data || []).filter((pay) => pay.user_id === owner.value.id)
    ownerReserves.value = reservesResponse.data?.data || []
    reservesTotal.value = reservesResponse.data?.total || ownerReserves.value.length
    reservesPage.value = 1
  } catch (error) {

    console.log(error)
    Notify.create({
      type: 'negative',
      message: 'No se pudo cargar la información del propietario'
    })
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  loadOwnerInfo()
})
</script>

<template>
  <div class="md:px-32 px-2 pb-12 h-full" style="overflow: auto; ">
    <q-card flat bordered class="q-mb-md">
      <q-card-section>
        <div class="text-h6 text-weight-bold">Propietario del {{ apartment?.type_label }}</div>
        <div class="text-subtitle2 q-mt-xs" v-if="apartment" style="text-transform: uppercase;">
          Unidad #{{ apartment.number }} <template v-if="apartment.type == 1">
            - {{ apartment.address }}
          </template>
        </div>
      </q-card-section>
      <q-separator />
      <q-card-section v-if="!loading">
        <div class="row q-col-gutter-md">
          <div class="col-12 col-md-6">
            <div class="text-caption text-grey-7">Nombre</div>
            <div class="text-subtitle1 text-weight-medium">{{ ownerName }}</div>
          </div>
          <div class="col-12 col-md-6" v-if="apartment">
            <div class="text-caption text-grey-7">Tipo de renta actual</div>
            <q-badge :color="rentTypeMeta.color" class="q-mt-xs">
              <div class="px-2 py-1 text-weight-medium" style="font-size:0.9rem">
                {{ rentTypeMeta.label }}
              </div>
            </q-badge>
          </div>
          <div class="col-12 col-md-6" v-if="owner">
            <div class="text-caption text-grey-7">Correo</div>
            <div class="text-subtitle1 text-weight-medium">{{ owner.email }}</div>
          </div>
          <div class="col-12 col-md-6" v-if="owner">
            <div class="text-caption text-grey-7">Teléfono</div>
            <div class="text-subtitle1 text-weight-medium">{{ owner.phone || 'Sin teléfono' }}</div>
          </div>
          <div class="col-12 col-md-6" v-if="owner">
            <div class="text-caption text-grey-7">Creado:</div>
            <div class="text-subtitle1 text-weight-medium">{{ moment(owner.created_at).from(moment()) || '-----' }}
            </div>
          </div>
          <div class="col-12 col-md-6" v-if="owner">
            <div class="text-caption text-grey-7">Estado</div>
            <q-badge :color="owner.status === 2 ? 'negative' : 'positive'" class="q-mt-xs">
              <div class="px-2 py-1 text-weight-medium" style="font-size:0.9rem">
                {{ owner.status_label || '---' }}
              </div>
            </q-badge>
          </div>
        </div>
      </q-card-section>
      <q-card-section v-else class="flex flex-center">
        <q-spinner-dots color="primary" size="3rem" />
      </q-card-section>
    </q-card>

    <q-card flat bordered class="q-mb-md">
      <q-card-section class="row items-center justify-between">
        <div>
          <div class="text-subtitle1 text-weight-bold">Ocupantes de la unidad</div>
          <div class="text-caption text-grey-7">
            Inquilinos, residentes y Airbnb vinculados a esta unidad.
          </div>
        </div>
        <q-badge color="primary">{{ occupancyTotal }}</q-badge>
      </q-card-section>
      <q-separator />
      <q-card-section v-if="loading" class="flex flex-center">
        <q-spinner-dots color="primary" size="3rem" />
      </q-card-section>
      <q-card-section v-else class="row q-col-gutter-md">
        <div class="col-12 col-md-4" v-for="section in occupancySections" :key="section.key">
          <div class="occupancy-section">
            <div class="row items-center justify-between q-mb-sm">
              <div class="row items-center" style="gap: 0.4rem">
                <q-icon :name="section.icon" size="20px" :color="section.color" />
                <span class="text-weight-bold">{{ section.title }}</span>
              </div>
              <q-badge :color="section.color">{{ section.people.length }}</q-badge>
            </div>
            <div v-if="section.people.length === 0" class="text-caption text-grey-6">
              {{ section.empty }}
            </div>
            <div v-else class="column" style="gap: 0.5rem">
              <div v-for="person in section.people" :key="person.id" class="occupant-row">
                <div class="row items-start justify-between" style="gap: 0.5rem">
                  <div class="text-weight-medium" style="overflow-wrap: anywhere">
                    {{ person.user?.name || '—' }}
                  </div>
                  <q-badge :color="occupantStatusColor(person)">
                    {{ occupantStatusLabel(person) }}
                  </q-badge>
                </div>
                <div class="text-caption text-grey-7">
                  {{ person.user?.email || 'Sin correo' }}
                </div>
                <div class="text-caption text-grey-7">
                  {{ person.user?.phone || 'Sin teléfono' }}
                </div>
                <div class="text-caption text-grey-6 q-mt-xs">
                  Asignado: {{ formatOccupancyDate(person.assigned_at) }}
                </div>
                <div
                  v-if="person.user?.active_time || person.user?.end_time"
                  class="text-caption text-grey-6"
                >
                  Periodo: {{ formatOccupancyDate(person.user.active_time) }} -
                  {{ formatOccupancyDate(person.user.end_time) }}
                </div>
              </div>
            </div>
          </div>
        </div>
      </q-card-section>
    </q-card>

    <q-card flat bordered class="q-mb-md">
      <q-card-section class="row items-center justify-between">
        <div class="text-subtitle1 text-weight-bold">Historial de pagos</div>
        <q-badge color="primary">{{ ownerPays.length }}</q-badge>
      </q-card-section>
      <q-separator />
      <q-card-section v-if="!loading && ownerPays.length === 0" class="text-grey-7">
        Sin pagos registrados para este propietario.
      </q-card-section>
      <q-card-section v-else class="q-pa-none">
        <q-markup-table flat dense class="desktopTable">
          <thead>
            <tr>
              <th class="text-left " style="padding:0.8rem">Código</th>
              <th class="text-left " style="padding:0.8rem">Fecha</th>
              <th class="text-left " style="padding:0.8rem">Monto</th>
              <th class="text-left " style="padding:0.8rem">Tipo</th>
              <th class="text-left " style="padding:0.8rem">Estado</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="pay in ownerPays" :key="pay.id">
              <td class="" style="padding:0.8rem">{{ pay.pay_id }}</td>
              <td class="" style="padding:0.8rem">{{ pay.pay_date }}</td>
              <td class="" style="padding:0.8rem">S/ {{ pay.amount }}</td>
              <td class="" style="padding:0.8rem">{{ pay.title_pay }}</td>
              <td class="" style="padding:0.8rem">
                <q-badge :color="pay.status_color">{{ pay.status_label }}</q-badge>
              </td>
            </tr>
          </tbody>
        </q-markup-table>
        <div class="mobileCards q-pa-sm">
          <q-card v-for="pay in ownerPays" :key="'m-pay-' + pay.id" flat bordered class="q-mb-sm">
            <q-card-section>
              <div class="text-body2 text-weight-medium">{{ pay.pay_id }}</div>
              <div class="text-caption text-grey-7">{{ pay.pay_date }}</div>
              <div class="q-mt-sm">S/ {{ pay.amount }} - {{ pay.title_pay }}</div>
              <q-badge class="q-mt-sm" :color="pay.status_color">{{ pay.status_label }}</q-badge>
            </q-card-section>
          </q-card>
        </div>
      </q-card-section>
    </q-card>

    <q-card flat bordered>
      <q-card-section class="row items-center justify-between">
        <div class="text-subtitle1 text-weight-bold">Historial de reservas</div>
        <q-badge color="deep-purple">{{ reservesTotal }}</q-badge>
      </q-card-section>
      <q-separator />
      <q-card-section v-if="!loading && ownerReserves.length === 0" class="text-grey-7">
        Sin reservas registradas para este propietario.
      </q-card-section>
      <q-card-section v-else class="q-pa-none">
        <q-markup-table flat dense class="desktopTable">
          <thead>
            <tr>
              <th class="text-left" style="padding:0.8rem">Reserva</th>
              <th class="text-left" style="padding:0.8rem">Área común</th>
              <th class="text-left" style="padding:0.8rem">Fecha</th>
              <th class="text-left" style="padding:0.8rem">Horario</th>
              <th class="text-left" style="padding:0.8rem">Estado</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="booking in paginatedReserves" :key="booking.id">
              <td style="padding:0.8rem">#{{ booking.booking_number }}</td>
              <td style="padding:0.8rem">{{ booking.comun_area?.name || '-' }}</td>
              <td style="padding:0.8rem">{{ booking.date }}</td>
              <td style="padding:0.8rem">{{ booking.time_from }} - {{ booking.time_to }}</td>
              <td style="padding:0.8rem">
                <q-badge :color="booking.status_color">{{ booking.status_label }}</q-badge>
              </td>
            </tr>
          </tbody>
        </q-markup-table>
        <div class="mobileCards q-pa-sm">
          <q-card v-for="booking in paginatedReserves" :key="'m-res-' + booking.id" flat bordered class="q-mb-sm">
            <q-card-section>
              <div class="text-body2 text-weight-medium">#{{ booking.booking_number }}</div>
              <div class="text-caption text-grey-7">{{ booking.date }} | {{ booking.time_from }} - {{ booking.time_to }}
              </div>
              <div class="q-mt-sm">{{ booking.comun_area?.name || 'Sin área común' }}</div>
              <q-badge class="q-mt-sm" :color="booking.status_color">{{ booking.status_label }}</q-badge>
            </q-card-section>
          </q-card>
        </div>
      </q-card-section>
      <q-separator v-if="reservesMaxPage > 1" />
      <div v-if="reservesMaxPage > 1" class="flex flex-center q-pa-md">
        <q-pagination
          v-model="reservesPage"
          :max="reservesMaxPage"
          boundary-numbers
          direction-links
          color="primary"
        />
      </div>
    </q-card>
  </div>
</template>

<style scoped>
.ownerInfoPage {
  max-width: 1100px;
  margin: 0 auto;
}

.mobileCards {
  display: none;
}

.occupancy-section {
  height: 100%;
  padding: 0.75rem;
  border: 1px solid rgba(0, 0, 0, 0.08);
  border-radius: 0.5rem;
  background: #fafafa;
}

.occupant-row {
  padding: 0.55rem 0.65rem;
  border: 1px solid rgba(0, 0, 0, 0.08);
  border-radius: 0.4rem;
  background: #ffffff;
}

@media (max-width: 768px) {
  .desktopTable {
    display: none;
  }

  .mobileCards {
    display: block;
  }
}
</style>
