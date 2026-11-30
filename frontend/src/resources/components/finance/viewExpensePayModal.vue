<script setup>
import { computed, ref, watch } from 'vue'
import moment from 'moment'
import { usePayStore } from '@/services/store/pay.store'
import { useExpenseStore } from '@/services/store/expense.store'
import voucherModal from '@/components/pay/voucherModal.vue'

const props = defineProps({
  dialog: {
    type: Boolean,
    default: false
  },
  expense: {
    type: Object,
    default: null
  }
})

const emit = defineEmits(['closeModal', 'updated'])

const payStore = usePayStore()
const expenseStore = useExpenseStore()
const dialogVisible = ref(props.dialog)
const loading = ref(false)
const payData = ref(null)
const showVoucherModal = ref(false)

// Edit state
const isEditing = ref(false)
const editLoading = ref(false)
const editForm = ref({
  amount: 0,
  reference: '',
  pay_date: '',
  change_description: '',
  vaucher: null,
})
const editFormErrors = ref({})
const calendarDate = ref('')

const urlMedia = import.meta.env.VITE_LARAVEL_API_URL || ''

const isPdf = (url) => {
  if (!url) return false
  return /\.pdf$/i.test(url)
}

const isImage = (url) => {
  if (!url) return false
  return /\.(jpg|jpeg|png|webp)$/i.test(url)
}

const formatMoney = (value) => {
  const n = Number(value)
  if (!Number.isFinite(n)) return '0.00'
  const fixed = n.toFixed(2)
  const [intPart, decPart] = fixed.split('.')
  const withThousands = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '.')
  return `${withThousands},${decPart}`
}

const formatDate = (date) => {
  if (!date) return '—'
  const parsed = moment(date)
  if (!parsed.isValid()) return date
  return parsed.format('DD/MM/YYYY')
}

const fileName = (url) => {
  if (!url) return ''
  return url.split('/').pop() || ''
}

const voucherUrl = computed(() => {
  const path = payData.value?.vaucher
  if (!path) return ''
  if (path.startsWith('http')) return path
  return urlMedia + path
})

const handleUpload = (event) => {
  const file = event.target.files[0]
  if (!file) return
  const validTypes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']
  if (!validTypes.includes(file.type)) {
    editFormErrors.value.vaucher = 'Solo se permiten imágenes (JPG, PNG, WEBP) o PDF'
    return
  }
  if (file.size > 10 * 1024 * 1024) {
    editFormErrors.value.vaucher = 'El archivo no puede superar 10 MB'
    return
  }
  editFormErrors.value.vaucher = null
  editForm.value.vaucher = file
}

const removeVoucher = () => {
  editForm.value.vaucher = null
  const input = document.getElementById('editVaucherPay')
  if (input) input.value = ''
}

const fileSizeInMB = computed(() => {
  if (!editForm.value.vaucher) return 0
  const size = editForm.value.vaucher.size / (1024 * 1024)
  return size.toFixed(2)
})

const loadPayData = async () => {
  if (!props.expense) return
  if (props.expense.pay) {
    payData.value = props.expense.pay
    return
  }

  const payId = props.expense.pay_id
  if (!payId) {
    payData.value = null
    return
  }

  loading.value = true
  try {
    const res = await payStore.getPayById(payId)
    if (res?.code === 200) {
      payData.value = res.data
    }
  } catch (err) {
    console.error('Error al cargar detalle del pago', err)
    payData.value = null
  } finally {
    loading.value = false
  }
}

const openVoucher = () => {
  if (!voucherUrl.value) return
  if (isPdf(voucherUrl.value)) {
    window.open(voucherUrl.value, '_blank')
  } else {
    showVoucherModal.value = true
  }
}

const close = () => {
  isEditing.value = false
  editFormErrors.value = {}
  emit('closeModal')
}

const startEdit = () => {
  if (!payData.value) return
  editForm.value = {
    amount: payData.value.amount || 0,
    reference: payData.value.reference || '',
    pay_date: payData.value.pay_date
      ? moment(payData.value.pay_date).format('DD-MM-YYYY')
      : moment().format('DD-MM-YYYY'),
    change_description: '',
    vaucher: null,
  }
  calendarDate.value = editForm.value.pay_date
  editFormErrors.value = {}
  isEditing.value = true
}

const cancelEdit = () => {
  isEditing.value = false
  editFormErrors.value = {}
}

const applyCalendarDate = () => {
  editForm.value.pay_date = calendarDate.value
}

const optionsFn = (date) => {
  return date <= moment().format('YYYY/MM/DD')
}

const submitEdit = async () => {
  editFormErrors.value = {}

  if (!editForm.value.amount || Number(editForm.value.amount) <= 0) {
    editFormErrors.value.amount = 'El monto debe ser mayor a cero'
    return
  }
  if (!editForm.value.pay_date) {
    editFormErrors.value.pay_date = 'Seleccione una fecha de pago'
    return
  }
  if (moment(editForm.value.pay_date, 'DD-MM-YYYY').isAfter(moment(), 'day')) {
    editFormErrors.value.pay_date = 'La fecha de pago no puede ser mayor a la actual'
    return
  }
  if (!editForm.value.change_description || editForm.value.change_description.trim().length < 5) {
    editFormErrors.value.change_description = 'El motivo del cambio es obligatorio (mínimo 5 caracteres)'
    return
  }

  editLoading.value = true
  try {
    const fd = new FormData()
    fd.append('amount', editForm.value.amount)
    fd.append('reference', editForm.value.reference || '')
    fd.append('pay_date', moment(editForm.value.pay_date, 'DD-MM-YYYY').format('YYYY-MM-DD'))
    fd.append('change_description', editForm.value.change_description)
    if (editForm.value.vaucher) {
      fd.append('vaucher', editForm.value.vaucher)
    }

    const res = await expenseStore.updateExpensePay(payData.value.id, fd)
    if (res?.data?.pay) {
      payData.value = res.data.pay
    }
    isEditing.value = false
    emit('updated')
  } catch (e) {
    editFormErrors.value.general = e || 'Error al actualizar el pago'
  } finally {
    editLoading.value = false
  }
}

watch(
  () => props.dialog,
  (val) => {
    dialogVisible.value = val
    if (val) {
      isEditing.value = false
      loadPayData()
    }
  }
)

watch(dialogVisible, (val) => {
  if (!val && props.dialog) {
    close()
  }
})
</script>

<template>
  <q-dialog v-model="dialogVisible" persistent @hide="close">
    <q-card class="q-py-md q-px-lg" style="min-width: 340px; max-width: 540px; width: 95%; border-radius: 1rem;">
      <div class="row items-center justify-between pb-2" style="border-bottom: 1px solid #e0e0e0;">
        <div class="flex items-center gap-2">
          <q-icon name="eva-checkmark-circle-2" color="positive" size="1.75rem" />
          <div class="text-h6 text-bold text-gray-900">
            {{ isEditing ? 'Editar datos del pago' : 'Detalle del pago' }}
          </div>
        </div>
        <q-btn flat dense round icon="eva-close-outline" color="grey-7" @click="close" />
      </div>

      <div v-if="loading" class="flex flex-center py-10">
        <q-spinner-dots color="primary" size="3rem" />
      </div>

      <!-- ═══ MODO VISTA ═══ -->
      <div v-else-if="payData && !isEditing" class="q-mt-md">
        <!-- Resumen del gasto -->
        <div class="bg-grey-1 rounded-lg p-3 q-mb-md" style="border: 1px solid #eeeeee;">
          <div class="text-caption text-grey-6 font-semibold">Gasto asociado</div>
          <div class="text-subtitle2 text-bold text-gray-900">
            {{ expense?.provider?.name || 'Proveedor' }}
          </div>
          <div v-if="expense?.invoice_number" class="text-xs text-grey-7">
            Factura N°: <span class="font-medium">{{ expense.invoice_number }}</span>
          </div>
          <div v-if="expense?.description" class="text-xs text-grey-7 line-clamp-2 mt-1">
            {{ expense.description }}
          </div>
        </div>

        <!-- Tarjetas de datos del pago -->
        <div class="row q-col-gutter-sm q-mb-md">
          <div class="col-12 col-md-6">
            <div class="bg-green-50 rounded-lg p-3 text-center" style="border: 1px solid #c8e6c9;">
              <div class="text-caption text-grey-7 font-semibold">Monto de la factura</div>
              <div class="text-h6 text-bold text-primary">
                S/ {{ formatMoney(parseFloat(expense.amount)) }}
              </div>
            </div>
          </div>
          <div class="col-12 col-md-6">
            <div class="bg-green-50 rounded-lg p-3 text-center" style="border: 1px solid #c8e6c9;">
              <div class="text-caption text-grey-7 font-semibold">Monto pagado</div>
              <div class="text-h6 text-bold text-green-8">
                S/ {{ formatMoney(payData.amount) }}
              </div>
            </div>
          </div>
          <div class="col-12">
            <div class="bg-blue-50 rounded-lg p-3 text-center" style="border: 1px solid #bbdefb;">
              <div class="text-caption text-grey-7 font-semibold">Fecha de pago</div>
              <div class="text-h6 text-bold text-blue-9">
                {{ formatDate(payData.pay_date) }}
              </div>
            </div>
          </div>
        </div>

        <div class="row q-col-gutter-sm q-mb-md text-sm">
          <div class="col-6">
            <div class="text-caption text-grey-6">N° Operación / Referencia</div>
            <div class="font-bold text-gray-800">
              {{ payData.reference || '—' }}
            </div>
          </div>
          <div class="col-6">
            <div class="text-caption text-grey-6">Código de pago</div>
            <div class="font-bold text-gray-800">
              {{ payData.pay_id || ('# ' + payData.id) }}
            </div>
          </div>

          <div v-if="payData.financial_transaction?.financial_account?.name" class="col-12 col-md-6 mt-2">
            <div class="text-caption text-grey-6">Cuenta financiera</div>
            <div class="font-bold text-gray-800">
              {{ payData.financial_transaction.financial_account.name }}
            </div>
          </div>

          <div v-if="payData.financial_transaction?.transaction_category?.name" class="col-12 col-md-6 mt-2">
            <div class="text-caption text-grey-6">Categoría contable</div>
            <div class="font-bold text-gray-800">
              {{ payData.financial_transaction.transaction_category.name }}
            </div>
          </div>
        </div>

        <!-- Último motivo de cambio -->
        <div v-if="payData.change_description" class="q-mb-md bg-orange-1 rounded-lg p-3" style="border: 1px solid #ffe0b2;">
          <div class="text-caption text-orange-9 font-semibold">Último motivo de modificación</div>
          <div class="text-body2 text-grey-9 mt-1">{{ payData.change_description }}</div>
        </div>

        <!-- Comprobante / Voucher -->
        <div class="q-mt-md pt-4" style="border-top: 1px solid #e0e0e0;">
          <div class="text-subtitle2 font-semibold text-gray-800 q-mb-xs text-center">Comprobante de pago</div>

          <div v-if="payData.vaucher" class="bg-grey-1 rounded-lg p-3 flex items-center justify-between" style="border: 1px solid #e0e0e0;">
            <div class="flex items-center gap-2">
              <q-icon
                :name="isPdf(payData.vaucher) ? 'eva-file-text-outline' : 'eva-image-outline'"
                :color="isPdf(payData.vaucher) ? 'negative' : 'primary'"
                size="1.75rem"
              />
              <div>
                <div class="text-xs font-bold text-gray-900">
                  {{ fileName(payData.vaucher) }}
                </div>
                <div class="text-caption text-grey-6">
                  {{ isPdf(payData.vaucher) ? 'Documento PDF' : 'Imagen de voucher' }}
                </div>
              </div>
            </div>

            <div class="flex gap-2">
              <q-btn
                flat
                dense
                color="primary"
                icon="eva-eye-outline"
                label="Ver"
                @click="openVoucher"
              />
              <q-btn
                flat
                dense
                color="primary"
                icon="eva-download-outline"
                :href="voucherUrl"
                download
                target="_blank"
              />
            </div>
          </div>

          <div v-else class="text-caption text-grey-6 italic">
            No se adjuntó comprobante para este pago.
          </div>
        </div>
      </div>

      <!-- ═══ MODO EDICIÓN ═══ -->
      <div v-else-if="payData && isEditing" class="q-mt-md">
        <div v-if="editFormErrors.general" class="bg-red-1 text-red-7 q-pa-sm rounded q-mb-md text-body2">
          {{ editFormErrors.general }}
        </div>

        <div class="text-subtitle2 text-black">Monto *</div>
        <q-input
          v-model="editForm.amount"
          type="number"
          prefix="S/"
          dense
          borderless
          class="form__inputsR mt-1 q-mb-md"
          color="primary"
          :error="!!editFormErrors.amount"
          :error-message="editFormErrors.amount"
        />

        <div class="text-subtitle2 text-black">Referencia</div>
        <q-input
          v-model="editForm.reference"
          dense
          borderless
          clearable
          class="form__inputsR mt-1 q-mb-md"
          color="primary"
        />

        <div class="text-subtitle2 text-black">Fecha de pago *</div>
        <q-input
          v-model="editForm.pay_date"
          dense
          borderless
          class="form__inputsR mt-1 q-mb-md"
          color="primary"
          :error="!!editFormErrors.pay_date"
          :error-message="editFormErrors.pay_date"
        >
          <template v-slot:append>
            <q-icon name="eva-calendar-outline" class="cursor-pointer">
              <q-popup-proxy
                cover
                transition-show="scale"
                transition-hide="scale"
                @before-show="calendarDate = editForm.pay_date"
              >
                <q-card>
                  <q-date
                    v-model="calendarDate"
                    mask="DD-MM-YYYY"
                    :options="optionsFn"
                    :navigation-max-year-month="moment().format('YYYY/MM')"
                  />
                  <div class="row justify-end q-pa-sm">
                    <q-btn flat dense label="Cancelar" color="grey-7" v-close-popup />
                    <q-btn
                      flat
                      dense
                      label="Aceptar"
                      color="primary"
                      v-close-popup
                      @click="applyCalendarDate"
                    />
                  </div>
                </q-card>
              </q-popup-proxy>
            </q-icon>
          </template>
        </q-input>

        <div class="text-caption text-grey-6 q-mb-xs">Reemplazar comprobante (opcional)</div>
        <div class="rounded-lg q-mb-md px-3 py-2" style="border: 1px dashed #bdbdbd; cursor: pointer;">
          <label for="editVaucherPay" style="cursor: pointer; display: block;">
            <template v-if="!editForm.vaucher">
              <div class="flex flex-center column py-2">
                <div v-if="payData.vaucher" class="w-full p-3">
                <!-- Vista previa si es imagen -->
                <div v-if="!isPdf(payData.vaucher)" class="flex flex-center column">
                  <img
                    :src="voucherUrl"
                    alt="Vista previa del comprobante anterior"
                    class="cursor-pointer"
                    style="max-width: 100%; max-height: 180px; border-radius: 0.5rem; object-fit: contain; border: 1px solid #e0e0e0;"
                  />
                  <div class="row items-center justify-between full-width mt-2 px-1">
                    <div class="text-caption text-grey-7 font-medium ellipsis" style="max-width: 70%;">
                      {{ fileName(payData.vaucher) }}
                    </div>
                    <q-btn
                      flat
                      dense
                      color="primary"
                      icon="eva-eye-outline"
                      label="Ver completo"
                      size="sm"
                      @click="openVoucher"
                    />
                  </div>
                </div>

                <!-- Vista previa / enlace si es PDF -->
                <div v-else class="flex items-center justify-between">
                  <div class="flex items-center gap-2">
                    <q-icon name="eva-file-text-outline" color="negative" size="2rem" />
                    <div>
                      <div class="text-xs font-bold text-gray-900">
                        {{ fileName(payData.vaucher) }}
                      </div>
                      <div class="text-caption text-grey-6">Documento PDF</div>
                    </div>
                  </div>
                  <q-btn
                    flat
                    dense
                    color="primary"
                    icon="eva-eye-outline"
                    label="Abrir PDF"
                    size="sm"
                    @click="openVoucher"
                  />
                </div>
              </div>
              <div v-else class="text-caption text-grey-6 italic bg-grey-1 rounded-lg p-2" style="border: 1px solid #eeeeee;">
                No se adjuntó comprobante para este pago.
              </div>
              </div>
            </template>
            <template v-else>
              <div class="flex items-center justify-between">
                <div class="flex items-center">
                  <q-icon color="positive" name="eva-checkmark-circle-2" size="1.4rem" />
                  <div class="ml-2">
                    <div class="text-caption text-positive font-medium">Voucher adjuntado correctamente</div>
                    <div class="text-caption text-black">
                      {{ editForm.vaucher.name.slice(0, 10) }}***{{ editForm.vaucher.name.slice(-5) }} - {{ fileSizeInMB }} MB
                    </div>
                  </div>
                </div>
                <q-btn
                  flat
                  dense
                  round
                  icon="eva-close-outline"
                  color="negative"
                  size="sm"
                  @click.prevent.stop="removeVoucher"
                >
                  <q-tooltip>Quitar archivo</q-tooltip>
                </q-btn>
              </div>
            </template>
          </label>
          <input
            type="file"
            id="editVaucherPay"
            style="display: none;"
            accept="image/*,.pdf"
            @change="handleUpload"
          />
        </div>
        <div v-if="editFormErrors.vaucher" class="text-negative text-caption q-mb-sm" style="margin-top: -0.75rem;">
          {{ editFormErrors.vaucher }}
        </div>
        <div class="text-subtitle2 text-black">Motivo del cambio *</div>
        <q-input
          v-model="editForm.change_description"
          type="textarea"
          dense
          borderless
          autogrow
          class="form__inputsR mt-1 q-mb-md"
          color="primary"
          placeholder="Describa el motivo por el cual se modifican los datos del pago..."
          :error="!!editFormErrors.change_description"
          :error-message="editFormErrors.change_description"
        />
      </div>

      <div v-else class="py-8 text-center text-grey-7">
        No se encontró la información del pago de este gasto.
      </div>

      <!-- ═══ BOTONES ═══ -->
      <div class="flex justify-between mt-5 pt-3" style="border-top: 1px solid #e0e0e0;">
        <template v-if="isEditing">
          <q-btn
            outline
            color="grey-7"
            label="Cancelar"
            style="border-radius: 0.5rem;"
            :disable="editLoading"
            @click="cancelEdit"
          />
          <q-btn
            color="primary"
            label="Guardar cambios"
            style="border-radius: 0.5rem;"
            :loading="editLoading"
            @click="submitEdit"
          />
        </template>
        <template v-else>
          <q-btn
            v-if="payData"
            outline
            color="primary"
            label="Modificar datos de pago"
            style="border-radius: 0.5rem;"
            @click="startEdit()"
          />
          <q-btn
            outline
            color="grey-7"
            label="Cerrar"
            style="border-radius: 0.5rem;"
            @click="close"
          />
        </template>
      </div>
    </q-card>

    <voucherModal
      v-if="payData?.vaucher && !isPdf(payData.vaucher)"
      :vaucher="payData.vaucher"
      :dialog="showVoucherModal"
      @closeModal="showVoucherModal = false"
    />
  </q-dialog>
</template>

<style lang="scss">
.form__inputsR {
  & .q-field__inner {
    box-shadow: 0px 3px 4px 0px #bfbfbf48;
    border-radius: 0.5rem;
    border: 1px solid rgb(223, 223, 223);
    padding: 0px 1rem;
    background: white;
  }

  &.q-field--error .q-field__inner {
    border-color: #c10015;
  }

  &.q-field--auto-height .q-field__control-container {
    padding-top: 6px;
    padding-bottom: 6px;
  }
}

@media (max-width: 780px) {
  .form__inputsR {
    & .q-field__inner {
      padding: 0.1rem 1rem;
    }
  }
}
</style>
