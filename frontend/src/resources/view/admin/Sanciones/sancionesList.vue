<script setup>
import { onMounted, ref } from 'vue'
import { Dialog, Notify } from 'quasar'
import moment from 'moment'
import { useRouter } from 'vue-router'
import { useSancionStore } from '@/services/store/sancion.store'

const router = useRouter()
const sancionStore = useSancionStore()

const sanciones = ref([])
const loading = ref(true)
const pagination = ref({ page: 1, lastPage: 1, perPage: 20, total: 0 })
const filters = ref({ search: '', status: null })

const statusOptions = [
  { label: 'Todos', value: null },
  { label: 'Registrada', value: 1 },
  { label: 'Cumplida', value: 2 },
  { label: 'Anulada', value: 3 },
]

const fetchSanciones = (page = 1) => {
  loading.value = true
  const params = { page, per_page: pagination.value.perPage }
  if (filters.value.search) params.search = filters.value.search
  if (filters.value.status !== null) params.status = filters.value.status

  sancionStore.getSanciones(params)
    .then((res) => {
      const pag = res.data || {}
      sanciones.value = pag.data || []
      pagination.value.lastPage = pag.last_page || 1
      pagination.value.page = pag.current_page || 1
      pagination.value.total = pag.total || 0
    })
    .catch((err) => {
      Notify.create({ color: 'negative', message: err || 'Error al cargar sanciones' })
    })
    .finally(() => {
      loading.value = false
    })
}

const applyFilters = () => {
  pagination.value.page = 1
  fetchSanciones(1)
}

const goToCreate = () => router.push('/admin/sanciones/create')
const goToEdit = (id) => router.push(`/admin/sanciones/${id}/edit`)

const confirmDelete = (sancion) => {
  Dialog.create({
    title: 'Confirmar eliminación',
    message: `¿Deseas eliminar la sanción del departamento ${sancion.departament?.number || ''}?`,
    cancel: true,
    persistent: true,
  }).onOk(() => {
    sancionStore.deleteSancion(sancion.id)
      .then(() => {
        Notify.create({ color: 'positive', message: 'Sanción eliminada con éxito' })
        fetchSanciones(pagination.value.page)
      })
      .catch((err) => {
        Notify.create({ color: 'negative', message: err || 'Error al eliminar la sanción' })
      })
  })
}

onMounted(() => {
  fetchSanciones()
})
</script>

<template>
  <div class="h-full" style="overflow: hidden;">
    <div class="reserve-list-footer px-4 flex justify-center items-center md:w-full md:px-36" style="height: 10%;">
      <q-btn
        color="primary"
        unelevated
        class="w-full"
        no-caps
        style="border-radius: 0.5rem;"
        @click="goToCreate"
      >
        <q-icon name="eva-plus-outline" size="1.2rem" class="mr-1" />
        Nueva Sanción
      </q-btn>
    </div>

    <div style="height: 90%; overflow: auto;" class="px-4 py-4 md:px-36">
      <div class="row q-col-gutter-sm items-center mb-4">
        <div class="col-12 col-md-6">
          <q-select
            v-model="filters.status"
            :options="statusOptions"
            option-label="label"
            option-value="value"
            dense
            borderless
            class="form__inputsList"
            color="primary"
            emit-value
            map-options
            label="Estado"
            clearable
            @clear="applyFilters"
            @update:model-value="applyFilters"
          />
        </div>

        <div class="col-12 col-md-6">
          <q-input
            v-model="filters.search"
            dense
            borderless
            class="form__inputsList"
            color="primary"
            placeholder="Buscar por departamento, norma o descripción..."
            clearable
            debounce="500"
            @update:model-value="applyFilters"
            @keyup.enter="applyFilters"
            @clear="applyFilters"
          >
            <template #prepend>
              <q-icon name="eva-search-outline" />
            </template>
          </q-input>
        </div>
      </div>

      <div v-if="loading" class="flex justify-center items-center py-20">
        <q-spinner-dots color="primary" size="4rem" />
      </div>

      <div v-else-if="!sanciones.length" class="flex flex-col items-center justify-center py-20 text-center">
        <div class="w-16 h-16 rounded-full bg-amber-50 flex items-center justify-center mb-4">
          <q-icon name="eva-alert-circle-outline" size="2.5rem" color="warning" />
        </div>
        <div class="text-h6 text-gray-700">No se encontraron sanciones</div>
        <div class="text-caption text-gray-500 mt-1">Puedes registrar una nueva sanción usando el botón superior.</div>
      </div>

      <div v-else class="space-y-3 pb-8">
        <div
          v-for="sancion in sanciones"
          :key="sancion.id"
          class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 relative hover:shadow-md transition-shadow"
        >
          <div class="row justify-between items-start">
            <div class="col-12 col-md-9">
              <div class="flex flex-wrap items-center gap-2 mb-1">
                <span class="text-subtitle1 text-bold text-primary">
                  Dpto. {{ sancion.departament?.number || '—' }}
                </span>
                <span v-if="sancion.departament?.owner?.name" class="text-caption text-gray-500">
                  ({{ sancion.departament.owner.name }})
                </span>
                <q-chip
                  :color="sancion.status_color"
                  text-color="white"
                  dense
                  size="0.75rem"
                  class="text-bold"
                >
                  {{ sancion.status_label }}
                </q-chip>
                <q-chip v-if="sancion.rule?.code" color="blue-1" text-color="blue-9" dense size="0.75rem">
                  Norma: {{ sancion.rule.code }}
                </q-chip>
              </div>

              <div class="text-body2 text-gray-800 font-medium mb-1">
                {{ sancion.description }}
              </div>

              <div class="row q-gutter-x-md text-caption text-gray-600 mt-2">
                <div>
                  <span class="text-gray-400">Fecha del incidente:</span>
                  {{ sancion.incident_date ? moment(sancion.incident_date).format('DD/MM/YYYY') : '—' }}
                </div>
                <div>
                  <span class="text-gray-400">Norma:</span>
                  {{ sancion.rule?.title || 'Sin norma vinculada' }}
                </div>
                <div v-if="sancion.resolved_date">
                  <span class="text-gray-400">Cumplida el:</span>
                  {{ moment(sancion.resolved_date).format('DD/MM/YYYY') }}
                </div>
              </div>

              <div v-if="sancion.resolution_notes" class="text-caption text-gray-500 mt-2">
                <span class="text-gray-400">Observación:</span>
                {{ sancion.resolution_notes }}
              </div>
            </div>

            <div class="col-12 col-md-3 flex justify-end mt-3 md:mt-0">
              <div class="flex q-gutter-xs">
                <q-btn flat round dense color="primary" icon="eva-edit-outline" @click="goToEdit(sancion.id)">
                  <q-tooltip>Editar sanción</q-tooltip>
                </q-btn>
                <q-btn flat round dense color="negative" icon="eva-trash-2-outline" @click="confirmDelete(sancion)">
                  <q-tooltip>Eliminar sanción</q-tooltip>
                </q-btn>
              </div>
            </div>
          </div>
        </div>

        <div v-if="pagination.lastPage > 1" class="flex justify-center mt-6">
          <q-pagination
            v-model="pagination.page"
            :max="pagination.lastPage"
            direction-links
            boundary-links
            color="primary"
            @update:model-value="fetchSanciones"
          />
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.form__inputsList {
  & :deep(.q-field__inner) {
    box-shadow: 0px 3px 4px 0px #bfbfbf48;
    border-radius: 0.5rem;
    border: 1px solid rgb(223, 223, 223);
    background: white;
    padding: 0px 1rem;
  }
}

@media (max-width: 780px) {
  .form__inputsList :deep(.q-field__inner) {
    padding: 0.1rem 1rem;
  }
}
</style>
