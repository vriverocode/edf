<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Notify } from 'quasar'
import moment from 'moment'
import { useReportStore } from '@/services/store/report.store'

const reportStore = useReportStore()

const loading = ref(false)
const exporting = ref(false)
const rows = ref([])
const summary = ref({ total: 0, visits: 0, airbnb: 0, in_stay: 0, departed: 0 })
const departmentOptions = ref([{ label: 'Todos los departamentos', value: null }])
const searchTimer = ref(null)

const pagination = ref({
  page: 1,
  rowsPerPage: 25,
  rowsNumber: 0,
})

const defaultFilters = () => ({
  search: '',
  type: 'all',
  status: 'marked',
  departament_id: null,
  date_from: null,
  date_to: null,
})

const filters = ref(defaultFilters())

const typeOptions = [
  { label: 'Visitas y Airbnb', value: 'all' },
  { label: 'Solo visitas', value: 'visit' },
  { label: 'Solo Airbnb', value: 'airbnb' },
]

const statusOptions = [
  { label: 'Solo marcadas', value: 'marked' },
  { label: 'En estancia', value: '2' },
  { label: 'Salida confirmada', value: '3' },
  { label: 'Pendiente de llegada', value: '1' },
  { label: 'Todos los estados', value: 'all' },
]

const summaryCards = computed(() => [
  { label: 'Total', value: summary.value.total || 0, icon: 'eva-list-outline', color: 'text-primary' },
  { label: 'Visitas', value: summary.value.visits || 0, icon: 'eva-person-outline', color: 'text-primary' },
  { label: 'Airbnb', value: summary.value.airbnb || 0, icon: 'eva-home-outline', color: 'text-purple-7' },
  { label: 'En estancia', value: summary.value.in_stay || 0, icon: 'eva-clock-outline', color: 'text-primary' },
  { label: 'Salidas confirmadas', value: summary.value.departed || 0, icon: 'eva-checkmark-outline', color: 'text-positive' },
])

const totalPages = computed(() => {
  const total = Number(pagination.value.rowsNumber) || 0
  const perPage = Number(pagination.value.rowsPerPage) || 25
  return Math.max(1, Math.ceil(total / perPage))
})

const resultsLabel = computed(() => {
  const total = Number(pagination.value.rowsNumber) || 0
  if (total === 0) return 'Sin resultados'
  const from = (pagination.value.page - 1) * pagination.value.rowsPerPage + 1
  const to = Math.min(pagination.value.page * pagination.value.rowsPerPage, total)
  return `${from}–${to} de ${total} registro(s)`
})

const formatDate = (value) => (value ? moment(value).format('DD/MM/YYYY') : '—')
const formatDateTime = (value) => (value ? moment(value).format('DD/MM/YYYY HH:mm') : '—')

const departmentDetailRoute = (id) => ({ name: 'ownerDepartmentInfo', params: { id } })
const airbnbDetailRoute = (id) => ({ name: 'airbnbDetail', params: { id } })

const applyFilters = () => {
  pagination.value.page = 1
  loadData()
}

const onSearchChange = () => {
  if (searchTimer.value) clearTimeout(searchTimer.value)
  searchTimer.value = setTimeout(applyFilters, 350)
}

const onPageChange = (page) => {
  pagination.value.page = page
  loadData()
}

const resetFilters = () => {
  if (searchTimer.value) clearTimeout(searchTimer.value)
  filters.value = defaultFilters()
  pagination.value.page = 1
  loadData()
}

const loadData = async () => {
  loading.value = true
  try {
    const response = await reportStore.getEntriesOuts({
      ...filters.value,
      per_page: pagination.value.rowsPerPage,
      page: pagination.value.page,
    })
    const payload = response.data
    const paginator = payload.data
    rows.value = paginator.data || []
    summary.value = payload.summary || { total: 0, visits: 0, airbnb: 0, in_stay: 0, departed: 0 }
    departmentOptions.value = [
      { label: 'Todos los departamentos', value: null },
      ...(payload.departments || []),
    ]
    pagination.value.page = paginator.current_page || 1
    pagination.value.rowsNumber = paginator.total || 0
    pagination.value.rowsPerPage = paginator.per_page || pagination.value.rowsPerPage
  } catch (error) {
    rows.value = []
    Notify.create({ type: 'negative', message: error || 'Error al cargar el reporte' })
  } finally {
    loading.value = false
  }
}

const handleExport = async () => {
  exporting.value = true
  try {
    await reportStore.exportEntriesOuts(filters.value)
    Notify.create({ type: 'positive', message: 'Reporte exportado correctamente' })
  } catch (error) {
    Notify.create({ type: 'negative', message: error || 'Error al exportar el reporte' })
  } finally {
    exporting.value = false
  }
}

onMounted(() => {
  loadData()
})

onBeforeUnmount(() => {
  if (searchTimer.value) clearTimeout(searchTimer.value)
})
</script>

<template>
  <div class="report-container q-py-md md:px-36 px-2 pb-10 h-full" style="overflow: auto">
    <div class="row items-center q-col-gutter-sm px-3 q-mb-md">
      <div class="col-12 col-md">
        <div class="text-h6 text-weight-bold text-grey-9">Reporte de entradas y salidas</div>
        <div class="text-caption text-grey-6">Visitas y Airbnb · filtro por fecha real de llegada</div>
      </div>
      <div class="col-12 col-md-auto">
        <q-btn
          unelevated
          color="primary"
          icon="eva-download-outline"
          label="Exportar Excel"
          :loading="exporting"
          @click="handleExport"
        />
      </div>
    </div>

    <q-card flat class="px-0 q-mb-md">
      <div class="row q-col-gutter-sm items-center">
        <div class="col-12 mt-2 md:mt-0 col-md-3">
          <q-input
            v-model="filters.search"
            dense
            borderless
            clearable
            color="primary"
            class="form__inputsR"
            debounce="0"
            placeholder="Persona, DNI, departamento o Airbnb"
            @update:model-value="onSearchChange"
          >
            <template #prepend>
              <q-icon name="eva-search-outline" />
            </template>
          </q-input>
        </div>
        <div class="col-12 mt-2 md:mt-0 col-sm-6 col-md-2">
          <q-select
            v-model="filters.type"
            :options="typeOptions"
            dense
            borderless
            clearable
            color="primary"
            class="form__inputsR"
            emit-value
            map-options
            label="Origen"
            @update:model-value="applyFilters"
          />
        </div>
        <div class="col-12 mt-2 md:mt-0 col-sm-6 col-md-2">
          <q-select
            v-model="filters.status"
            :options="statusOptions"
            dense
            borderless
            clearable
            color="primary"
            class="form__inputsR"
            emit-value
            map-options
            label="Estado"
            @update:model-value="applyFilters"
          />
        </div>
        <div class="col-12 mt-2 md:mt-0 col-sm-6 col-md-2">
          <q-select
            v-model="filters.departament_id"
            :options="departmentOptions"
            dense
            borderless
            clearable
            color="primary"
            class="form__inputsR"
            emit-value
            map-options
            label="Departamento"
            @update:model-value="applyFilters"
          />
        </div>
        <div class="col-6 col-md-1 mt-2 md:mt-0">
          <q-input v-model="filters.date_from" dense borderless color="primary" class="form__inputsR" type="date" label="Llegada desde" @update:model-value="applyFilters" />
        </div>
        <div class="col-6 col-md-1 mt-2 md:mt-0">
          <q-input v-model="filters.date_to" dense borderless color="primary" class="form__inputsR" type="date" label="Llegada hasta" @update:model-value="applyFilters" />
        </div>
      </div>
      <div class="row justify-end q-mt-sm mt-2 md:mt-0">
        <q-btn flat no-caps color="grey-7" icon="eva-refresh-outline" label="Limpiar filtros" @click="resetFilters" />
      </div>
    </q-card>

    <div class="row q-col-gutter-sm q-mb-md">
      <div v-for="card in summaryCards" :key="card.label" class="col-6 col-sm-4 col-md-2">
        <q-card flat bordered class="q-pa-sm summary-card">
          <div class="row items-center q-gutter-xs">
            <q-icon :name="card.icon" size="18px" :class="card.color" />
            <div class="text-caption text-grey-7">{{ card.label }}</div>
          </div>
          <div class="text-h6 text-weight-bold q-mt-xs" :class="card.color">{{ card.value }}</div>
        </q-card>
      </div>
    </div>

    <q-card flat bordered class="relative-position">
      <q-inner-loading :showing="loading" color="primary">
        <q-spinner-dots size="42px" color="primary" />
      </q-inner-loading>

      <div v-if="!loading && rows.length === 0" class="text-center q-pa-xl">
        <q-icon name="eva-inbox-outline" size="48px" color="grey-4" />
        <div class="text-grey-6 q-mt-sm">No se encontraron entradas ni salidas con los filtros seleccionados.</div>
      </div>

      <div v-else class="entries-wrapper">
        <div class="entries-table">
          <div class="entries-row entries-header">
            <div class="entries-cell">Tipo</div>
            <div class="entries-cell">Departamento</div>
            <div class="entries-cell">Propietario</div>
            <div class="entries-cell">Persona</div>
            <div class="entries-cell">DNI</div>
            <div class="entries-cell">Tipo visita</div>
            <div class="entries-cell">Reserva Airbnb</div>
            <div class="entries-cell">Programada</div>
            <div class="entries-cell">Llegada</div>
            <div class="entries-cell">Salida</div>
            <div class="entries-cell">Estado</div>
            <div class="entries-cell">Registrado por</div>
            <div class="entries-cell">Detalle</div>
          </div>

          <div v-for="row in rows" :key="row.id" class="entries-row">
            <div class="entries-cell" data-title="Tipo">
              <q-badge :color="row.origin === 'airbnb' ? 'purple' : 'primary'" class="q-px-sm q-py-xs">
                {{ row.origin_label }}
              </q-badge>
            </div>
            <div class="entries-cell" data-title="Departamento">
              <router-link
                v-if="row.departament?.id"
                :to="departmentDetailRoute(row.departament.id)"
                class="text-primary text-weight-medium hover:underline"
              >
                {{ row.departament.number }}
              </router-link>
              <span v-else class="text-grey-5">—</span>
            </div>
            <div class="entries-cell" data-title="Propietario">{{ row.departament?.owner_name || '—' }}</div>
            <div class="entries-cell" data-title="Persona">
              <div class="text-weight-medium">{{ row.fullname || '—' }}</div>
            </div>
            <div class="entries-cell" data-title="DNI">{{ row.dni || '—' }}</div>
            <div class="entries-cell" data-title="Tipo visita">{{ row.visit_type_label || '—' }}</div>
            <div class="entries-cell" data-title="Airbnb">
              <template v-if="row.airbnb">
                <router-link
                  :to="airbnbDetailRoute(row.airbnb.id)"
                  class="text-primary text-weight-medium hover:underline"
                >
                  {{ row.airbnb.range_label || '—' }}
                </router-link>
              </template>
              <span v-else class="text-grey-5">—</span>
            </div>
            <div class="entries-cell" data-title="Programada">
              <div>{{ formatDate(row.date) }}</div>
            </div>
            <div class="entries-cell" data-title="Llegada">{{ formatDateTime(row.arrived_date) }}</div>
            <div class="entries-cell" data-title="Salida">{{ formatDateTime(row.departed_date) }}</div>
            <div class="entries-cell" data-title="Estado">
              <q-badge :color="row.status_color" class="q-px-sm q-py-xs">{{ row.status_label }}</q-badge>
            </div>
            <div class="entries-cell" data-title="Registrado por">
              <div>{{ row.creator?.name || '—' }}</div>
              <div class="text-caption text-grey-6">{{ formatDateTime(row.created_at) }}</div>
            </div>
            <div class="entries-cell" data-title="Detalle">
              <div v-if="row.description" class="ellipsis" :title="row.description">{{ row.description }}</div>
              <span v-else class="text-grey-5">—</span>
            </div>
          </div>
        </div>
      </div>

      <div v-if="rows.length > 0" class="row items-center justify-between q-pa-md">
        <div class="text-caption text-grey-6">{{ resultsLabel }}</div>
        <q-pagination
          v-model="pagination.page"
          :max="totalPages"
          :max-pages="6"
          boundary-numbers
          direction-links
          color="primary"
          @update:model-value="onPageChange"
        />
      </div>
    </q-card>
  </div>
</template>

<style scoped>
.form__inputsR :deep(.q-field__inner) {
  box-shadow: 0px 3px 5px 0px #bfbfbfa3;
  border-radius: 0.8rem;
  border: 1px solid rgb(223, 223, 223);
  padding: 0px 1rem;
}

@media (max-width: 780px) {
  .form__inputsR :deep(.q-field__inner) {
    padding: 0px 0.75rem;
  }
}

.summary-card {
  min-height: 72px;
}

.entries-wrapper {
  overflow-x: auto;
}

.entries-table {
  min-width: 1780px;
}

.entries-row {
  display: grid;
  grid-template-columns: 90px 130px 150px 170px 95px 110px 190px 105px 140px 140px 150px 150px 220px;
  align-items: center;
  border-bottom: 1px solid #e0e0e0;
}

.entries-row:nth-child(odd):not(.entries-header) {
  background: #fafafa;
}

.entries-header {
  background: var(--q-primary);
  color: #fff;
  font-weight: 700;
}

.entries-cell {
  padding: 8px 12px;
  min-width: 0;
  white-space: normal;
  overflow-wrap: anywhere;
  line-height: 1.3;
}

.entries-header .entries-cell {
  font-size: 12px;
  letter-spacing: 0.2px;
}
</style>
