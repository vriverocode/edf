<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useUserStore } from '@/services/store/users.store'
import ResidentAirbnbDetail from '@/components/residents/ResidentAirbnbDetail.vue'
import moment from 'moment'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const user = ref(null)
const loading = ref(false)
const error = ref(null)

const latestRent = computed(() => user.value?.airbnb_rents?.[0] ?? null)

const avatarInitial = computed(() =>
  user.value?.name ? user.value.name.charAt(0).toUpperCase() : '?'
)

const statusInfo = computed(() => {
  const status = user.value?.status
  if (status === 2) {
    return { label: 'Moroso', color: 'negative', icon: 'eva-alert-triangle-outline' }
  }
  if (status === 3) {
    return { label: 'Inactivo', color: 'grey-6', icon: 'eva-slash-outline' }
  }

  return { label: 'Al día', color: 'positive', icon: 'eva-checkmark-circle-outline' }
})

const assignedDepartments = computed(() => {
  const departments = (user.value?.departments ?? [])
    .map((item) => item.departament)
    .filter(Boolean)

  return departments.filter(
    (department, index) => departments.findIndex((item) => item.id === department.id) === index
  )
})

const formatDate = (date) => (date ? moment(date).format('DD/MM/YYYY') : '—')

const loadDetail = async () => {
  if (!route.params.id) {
    error.value = 'ID de Airbnb no proporcionado'
    return
  }

  loading.value = true
  error.value = null
  user.value = null

  try {
    const response = await userStore.getResidentDetail(route.params.id)
    const detail = response.data

    if (!detail) {
      throw 'Airbnb no encontrado'
    }

    if (Number(detail.rol_id) !== 5) {
      return router.replace({ name: 'familiarDetail', params: { id: detail.id } })
    }

    user.value = detail
  } catch (err) {
    error.value =
      typeof err === 'string' ? err : err?.error || err?.message || 'Error al cargar el Airbnb'
  } finally {
    loading.value = false
  }
}

const goBack = () => {
  router.push({ name: 'airbnbClientList' })
}

const goToEdit = () => {
  if (user.value?.id) {
    router.push({ name: 'familiarEdit', params: { id: user.value.id } })
  }
}

const goToBookings = () => {
  if (user.value?.id) {
    router.push({ name: 'familiarBookings', params: { id: user.value.id } })
  }
}

onMounted(loadDetail)
watch(() => route.params.id, loadDetail)
</script>

<template>
  <div class="h-full relative" style="overflow: auto">
    <div class="relative pt-0 pb-8 md:px-6 ">
      <div v-if="loading" class="flex flex-col items-center justify-center py-20">
        <q-spinner-dots color="primary" size="4rem" />
        <p class="text-gray-600 font-medium mt-4">Cargando Airbnb...</p>
      </div>

      <div v-else-if="error" class="flex flex-col items-center justify-center py-20">
        <div class="w-20 h-20 bg-red-100 rounded-full flex items-center justify-center mb-6">
          <q-icon name="eva-alert-circle-outline" size="2.5rem" color="negative" />
        </div>
        <h2 class="text-xl font-bold text-gray-900 mb-2">No se pudo cargar el Airbnb</h2>
        <p class="text-gray-600 text-center mb-6">{{ error }}</p>
        <div class="flex gap-3">
          <!-- <q-btn outline color="primary" no-caps label="Volver al listado" @click="goBack" /> -->
          <q-btn color="primary" unelevated no-caps label="Reintentar" @click="loadDetail" />
        </div>
      </div>

      <div v-else-if="user" class="flex flex-col items-center md:px-28 md:mx-28 pb-8">
        <!-- <q-btn
          flat
          color="primary"
          icon="eva-arrow-back-outline"
          label="Volver al listado Airbnb"
          no-caps
          class="self-start q-mb-md"
          @click="goBack"
        /> -->

        <div
          class="bg-white flex flex-col items-center w-full"
        >
          <div class="row w-full mb-3 items-start">
            <div class="col-12 text-right">
              <div class="flex justify-end md:pb-1">
                <div
                  class="px-4 py-2 text-primary text-md font-bold"
                  style="
                    border: 1px solid var(--q-primary);
                    width: fit-content;
                    border-bottom-left-radius: 1rem;
                    border-top-left-radius: 1rem;
                  "
                >
                  <span class="text-grey-7 font-medium text-md">Registrado el:</span>
                  {{ formatDate(user.created_at) }}
                </div>
              </div>
            </div>

            <div class="items-center col-12 md:px-4 px-7 pt-3 row ">
              <div class="col-4">
                <div
                  class="bg-primary rounded-xl p-4 flex flex-center text-white font-bold"
                  style="min-width: 4rem; min-height: 4rem; font-size: 2rem"
                >
                  {{ avatarInitial }}
                </div>
              </div>
              <div class=" col-8 justify-end items-end flex column pl-5">
                <h1 class="text-xl font-bold text-gray-900">{{ user.name }}</h1>
                <div class="flex gap-2 pt-2">
                  <q-btn
                    unelevated
                    icon="eva-edit-2-outline"
                    color="primary"
                    size="0.85rem"
                    style="border-radius: 0.5rem"
                    @click="goToEdit"
                  >
                    <span class="ml-1 hidden md:block">Editar</span>
                  </q-btn>
                  <q-btn
                    unelevated
                    icon="eva-calendar-outline"
                    color="light-green-9"
                    size="0.85rem"
                    style="border-radius: 0.5rem"
                    @click="goToBookings"
                  >
                    <span class="ml-1 hidden md:block">Reservas</span>
                  </q-btn>
                </div>
              </div>
            </div>
            <div class="col px-5">
                <div class="flex items-center gap-1 mt-2 flex-wrap">
                  <q-chip
                    dense
                    class="text-white text-weight-bold px-2"
                    style="background: #e17055"
                  >
                    Airbnb
                  </q-chip>
                  <q-chip
                    dense
                    :color="statusInfo.color"
                    text-color="white"
                    class="text-weight-bold px-2"
                  >
                    <q-icon :name="statusInfo.icon" size="0.9rem" class="mr-1" />
                    {{ statusInfo.label }}
                  </q-chip>
                
                  <q-chip
                    dense
                    v-if="latestRent?.status_label"
                    :color="latestRent.status_color || 'grey'"
                    text-color="white"
                    class="text-weight-bold px-2"
                  >
                    {{ latestRent.status_label }}
                  </q-chip>
                
                </div>
            </div>
          </div>

          <div class="w-full md:p-5 px-5 pt-5 mb-5" style="border-top: 1px solid lightgray">
            <div class="space-y-4">
              <div class="text-sm font-bold text-gray-900 uppercase">Datos de la cuenta</div>

              <div
                class="flex justify-between items-center pb-2 gap-4"
                style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
              >
                <span class="text-gray-600 font-medium">Nombre de cuenta</span>
                <span class="text-gray-900 font-semibold text-right">{{ user.name || '—' }}</span>
              </div>

              <div
                class="flex justify-between items-center pb-2 gap-4"
                style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
              >
                <span class="text-gray-600 font-medium">Usuario</span>
                <span class="text-gray-900 font-semibold">{{ user.username || '—' }}</span>
              </div>

              <div
                class="flex justify-between items-center pb-2 gap-4"
                style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
              >
                <span class="text-gray-600 font-medium">Correo electrónico</span>
                <a
                  v-if="user.email"
                  :href="'mailto:' + user.email"
                  class="text-primary font-semibold text-right"
                  style="text-decoration: none"
                >
                  {{ user.email }}
                </a>
                <span v-else class="text-gray-900 font-semibold">—</span>
              </div>

              <div
                class="flex justify-between items-center pb-2 gap-4"
                style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
              >
                <span class="text-gray-600 font-medium">Teléfono</span>
                <a
                  v-if="user.phone"
                  :href="'tel:' + user.phone"
                  class="text-primary font-semibold"
                  style="text-decoration: none"
                >
                  {{ user.phone }}
                </a>
                <span v-else class="text-gray-900 font-semibold">—</span>
              </div>

              <div
                class="flex justify-between items-center pb-2 gap-4"
                style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
              >
                <span class="text-gray-600 font-medium">DNI</span>
                <span class="text-gray-900 font-semibold">{{ user.dni || '—' }}</span>
              </div>

              <template v-if="assignedDepartments.length > 0">
                <div class="text-sm font-bold text-gray-900 uppercase pt-2">Unidad asignada</div>

                <div
                  v-for="department in assignedDepartments"
                  :key="department.id"
                  class="flex justify-between items-start gap-4 pb-2"
                  style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
                >
                  <span class="text-gray-600 font-medium">Departamento</span>
                  <div class="text-right">
                    <div class="text-gray-900 font-semibold flex items-center gap-1 justify-end">
                      <q-icon name="eva-home-outline" size="1rem" color="primary" />
                      N° {{ department.number }}
                      <span v-if="department.floor" class="text-gray-500 font-normal text-xs">
                        · Piso {{ department.floor }}
                      </span>
                    </div>
                    <div v-if="department.owner?.name" class="text-xs text-gray-500">
                      Propietario: {{ department.owner.name }}
                    </div>
                  </div>
                </div>
              </template>

              <ResidentAirbnbDetail :rents="user.airbnb_rents || []" />

              <template v-if="!user.airbnb_rents?.length && (user.active_time || user.end_time)">
                <div class="text-sm font-bold text-gray-900 uppercase pt-2">Período registrado</div>
                <div
                  class="flex justify-between items-center pb-2"
                  style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
                >
                  <span class="text-gray-600 font-medium">Fecha inicio</span>
                  <span class="text-gray-900 font-semibold">
                    {{ formatDate(user.active_time) }}
                  </span>
                </div>
                <div
                  class="flex justify-between items-center pb-2"
                  style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
                >
                  <span class="text-gray-600 font-medium">Fecha fin</span>
                  <span class="text-gray-900 font-semibold">{{ formatDate(user.end_time) }}</span>
                </div>
              </template>

              <template v-if="user.available_comun_areas && user.available_comun_areas.length > 0">
                <div class="text-sm font-bold text-gray-900 uppercase pt-2">
                  Áreas permitidas para reservar
                </div>

                <div
                  class="flex justify-between items-center pb-2"
                  style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
                >
                  <span class="text-gray-600 font-medium">Áreas</span>
                  <div class="flex flex-wrap gap-1 justify-end">
                    <q-chip
                      v-for="area in user.available_comun_areas"
                      :key="area.id"
                      dense
                      color="primary"
                      text-color="white"
                      class="px-4 py-3"
                    >
                      {{ area.name }}
                    </q-chip>
                  </div>
                </div>
              </template>

              <div class="text-sm font-bold text-gray-900 uppercase pt-2">
                Información del sistema
              </div>

              <div
                class="flex justify-between items-center pb-2"
                style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
              >
                <span class="text-gray-600 font-medium">ID de usuario</span>
                <span class="text-gray-900 font-semibold">#{{ user.id }}</span>
              </div>

              <div
                class="flex justify-between items-center pb-2"
                style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
              >
                <span class="text-gray-600 font-medium">Estado de cuenta</span>
                <q-badge :color="statusInfo.color" :label="statusInfo.label" />
              </div>

              <div
                class="flex justify-between items-center pb-2"
                style="border-bottom: 1px solid rgba(211, 211, 211, 0.534)"
              >
                <span class="text-gray-600 font-medium">Fecha de registro</span>
                <span class="text-gray-900 font-semibold">{{ formatDate(user.created_at) }}</span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div v-else class="flex flex-col items-center justify-center py-20">
        <div class="w-20 h-20 bg-gray-100 rounded-full flex items-center justify-center mb-6">
          <q-icon name="eva-person-outline" size="2.5rem" color="grey-5" />
        </div>
        <h2 class="text-xl font-bold text-gray-900 mb-2">Airbnb no encontrado</h2>
        <p class="text-gray-600 text-center mb-6">
          El Airbnb solicitado no existe o no tienes permisos para verlo.
        </p>
        <!-- <q-btn color="primary" unelevated no-caps label="Volver al listado" @click="goBack" /> -->
      </div>
    </div>
  </div>
</template>
