<script setup>
import { ref, computed, onMounted } from 'vue'
import { Notify } from 'quasar'
import { useSancionStore } from '@/services/store/sancion.store'
import { useApartmentStore } from '@/services/store/apartment.store'
import { useRoute, useRouter } from 'vue-router'

const route = useRoute()
const router = useRouter()
const sancionStore = useSancionStore()
const apartmentStore = useApartmentStore()

const isEdit = computed(() => !!route.params.id)
const loading = ref(false)
const saving = ref(false)
const loadingDepartments = ref(false)
const loadingRules = ref(false)

const departments = ref([])
const filteredDepartments = ref([])
const rules = ref([])

const form = ref({
  departament_id: null,
  rule_id: null,
  description: '',
  incident_date: new Date().toISOString().substring(0, 10),
  status: 1,
  resolved_date: null,
  resolution_notes: '',
})

const statusOptions = [
  { label: 'Registrada / Activa', value: 1 },
  { label: 'Cumplida', value: 2 },
  { label: 'Anulada', value: 3 },
]

const onRuleSelected = (ruleId) => {
  if (!ruleId) return
  const rule = rules.value.find((r) => r.id === ruleId)
  if (rule && !form.value.description) {
    form.value.description = `${rule.code ? `[${rule.code}] ` : ''}${rule.title || rule.description || ''}`
  }
}

const fetchDepartments = async () => {
  loadingDepartments.value = true
  try {
    const res = await apartmentStore.getApartmentsByFind('')
    departments.value = (res.data || []).map((d) => ({
      label: `${d.number} — ${d.owner?.name || 'Sin propietario'}`,
      value: d.id,
    }))
    filteredDepartments.value = departments.value
  } catch (err) {
    console.error(err)
    Notify.create({ color: 'negative', message: 'Error al cargar departamentos' })
  } finally {
    loadingDepartments.value = false
  }
}

const filterDepartments = (val, update) => {
  if (val === '') {
    update(() => {
      filteredDepartments.value = departments.value
    })
    return
  }
  update(() => {
    const needle = val.toLowerCase()
    filteredDepartments.value = departments.value.filter(
      (v) => v.label.toLowerCase().indexOf(needle) > -1
    )
  })
}

const fetchRules = async () => {
  loadingRules.value = true
  try {
    const res = await sancionStore.getRules({ active: 1, type: 1 })
    rules.value = res.data?.data || res.data || []
  } catch (err) {
    console.error(err)
  } finally {
    loadingRules.value = false
  }
}

const fetchSancion = async () => {
  if (!isEdit.value) return
  loading.value = true
  try {
    const res = await sancionStore.getSancionById(route.params.id)
    const data = res.data
    form.value = {
      departament_id: data.departament_id,
      rule_id: data.rule_id,
      description: data.description,
      incident_date: data.incident_date
        ? data.incident_date.substring(0, 10)
        : new Date().toISOString().substring(0, 10),
      status: Number(data.status) || 1,
      resolved_date: data.resolved_date ? data.resolved_date.substring(0, 10) : null,
      resolution_notes: data.resolution_notes || '',
    }
  } catch {
    Notify.create({ color: 'negative', message: 'Error al cargar la sanción' })
    router.push('/admin/sanciones')
  } finally {
    loading.value = false
  }
}

const submit = async () => {
  if (!form.value.departament_id || !form.value.description || !form.value.incident_date) {
    Notify.create({ color: 'negative', message: 'Completa todos los campos obligatorios (*)' })
    return
  }

  saving.value = true
  try {
    const payload = {
      departament_id: form.value.departament_id,
      rule_id: form.value.rule_id || null,
      description: form.value.description,
      incident_date: form.value.incident_date,
      status: Number(form.value.status) || 1,
      resolved_date: Number(form.value.status) === 2 ? form.value.resolved_date : null,
      resolution_notes: form.value.resolution_notes || null,
    }

    if (isEdit.value) {
      await sancionStore.updateSancion(route.params.id, payload)
      Notify.create({ color: 'positive', message: 'Sanción actualizada con éxito' })
    } else {
      await sancionStore.createSancion(payload)
      Notify.create({ color: 'positive', message: 'Sanción registrada con éxito' })
    }

    router.push('/admin/sanciones')
  } catch (err) {
    Notify.create({ color: 'negative', message: err || 'Error al guardar la sanción' })
  } finally {
    saving.value = false
  }
}

onMounted(async () => {
  await Promise.all([fetchDepartments(), fetchRules()])
  if (isEdit.value) {
    await fetchSancion()
  }
})
</script>

<template>
  <div class="h-full" style="overflow: hidden;">
    <div style="height: 100%; overflow: auto;" class="px-4 py-6 md:px-12 flex justify-center">
      <div v-if="loading" class="flex justify-center items-center py-20">
        <q-spinner-dots color="primary" size="4rem" />
      </div>

      <div v-else class="w-full" style="max-width: 900px;">
        <q-card flat class="rounded-xl border p-4 md:p-6 bg-white">
          <div class="row q-col-gutter-md">
            <div class="col-12 col-md-6">
              <label class="text-subtitle2 text-gray-700">Departamento sancionado *</label>
              <q-select
                v-model="form.departament_id"
                :options="filteredDepartments"
                dense
                borderless
                color="primary"
                use-input
                input-debounce="200"
                emit-value
                map-options
                label="Seleccionar departamento..."
                class="form__inputsList mt-1"
                :loading="loadingDepartments"
                @filter="filterDepartments"
              />
            </div>

            <div class="col-12 col-md-6">
              <label class="text-subtitle2 text-gray-700">Norma / Reglamento (opcional)</label>
              <q-select
                v-model="form.rule_id"
                :options="rules"
                option-label="title"
                option-value="id"
                dense
                borderless
                color="primary"
                clearable
                emit-value
                map-options
                label="Vincular a norma sin multa..."
                class="form__inputsList mt-1"
                :loading="loadingRules"
                @update:model-value="onRuleSelected"
              >
                <template #option="scope">
                  <q-item v-bind="scope.itemProps">
                    <q-item-section>
                      <q-item-label>
                        {{ scope.opt.code ? `[${scope.opt.code}] ` : '' }}{{ scope.opt.title }}
                      </q-item-label>
                      <q-item-label v-if="scope.opt.description" caption>
                        {{ scope.opt.description }}
                      </q-item-label>
                    </q-item-section>
                  </q-item>
                </template>
              </q-select>
            </div>

            <div class="col-12 col-md-6">
              <label class="text-subtitle2 text-gray-700">Fecha del incidente *</label>
              <q-input
                v-model="form.incident_date"
                type="date"
                dense
                borderless
                color="primary"
                class="form__inputsList mt-1"
              />
            </div>

            <div class="col-12 col-md-6">
              <label class="text-subtitle2 text-gray-700">Estado</label>
              <q-select
                v-model="form.status"
                :options="statusOptions"
                dense
                borderless
                color="primary"
                emit-value
                map-options
                class="form__inputsList mt-1"
              />
            </div>

            <div class="col-12">
              <label class="text-subtitle2 text-gray-700">Descripción o motivo de la sanción *</label>
              <q-input
                v-model="form.description"
                type="textarea"
                rows="3"
                dense
                borderless
                color="primary"
                class="form__inputsList mt-1"
                placeholder="Detalla la falta cometida, reincidencia, reporte de conserjería o evidencia..."
              />
            </div>

            <div v-if="Number(form.status) === 2" class="col-12 mt-2">
              <div class="p-4 bg-green-50/60 rounded-lg border border-green-200">
                <div class="text-subtitle1 text-bold text-positive mb-3 flex items-center gap-2">
                  <q-icon name="eva-checkmark-circle-outline" size="1.4rem" />
                  Cumplimiento de la sanción
                </div>

                <div class="row q-col-gutter-md">
                  <div class="col-12 col-md-6">
                    <label class="text-caption text-bold text-gray-700">Fecha de cumplimiento</label>
                    <q-input
                      v-model="form.resolved_date"
                      type="date"
                      dense
                      borderless
                      color="primary"
                      class="form__inputsList mt-1"
                    />
                  </div>

                  <div class="col-12">
                    <label class="text-caption text-bold text-gray-700">Observación de cierre</label>
                    <q-input
                      v-model="form.resolution_notes"
                      type="textarea"
                      rows="2"
                      dense
                      borderless
                      color="primary"
                      class="form__inputsList mt-1"
                      placeholder="Detalle de cómo se cumplió la sanción..."
                    />
                  </div>
                </div>
              </div>
            </div>
          </div>
        </q-card>

        <div class="flex justify-end mt-6 pb-6">
          <q-btn
            color="primary"
            unelevated
            no-caps
            class="w-full md:w-auto"
            style="border-radius: 0.5rem;"
            :loading="saving"
            @click="submit"
          >
            <q-icon name="eva-save-outline" size="1.2rem" class="mr-1" />
            {{ isEdit ? 'Guardar Cambios' : 'Registrar Sanción' }}
          </q-btn>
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
