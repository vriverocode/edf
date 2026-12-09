<script setup>
import { computed, onMounted, ref } from 'vue'
import { Notify } from 'quasar'
import moment from 'moment'
import { useExpenseStore } from '@/services/store/expense.store'

const expenseStore = useExpenseStore()

const now = new Date()
const loading = ref(false)
const expenses = ref([])
const search = ref('')
const providers = ref([])
const categories = ref([])

const filter = ref({
  month: now.getMonth() + 1,
  year: now.getFullYear(),
  status: null,
  provider_id: null,
  category_id: null,
})

const monthOptions = [
  { value: null, name: 'Todos los meses' },
  { value: 1, name: 'Enero' },
  { value: 2, name: 'Febrero' },
  { value: 3, name: 'Marzo' },
  { value: 4, name: 'Abril' },
  { value: 5, name: 'Mayo' },
  { value: 6, name: 'Junio' },
  { value: 7, name: 'Julio' },
  { value: 8, name: 'Agosto' },
  { value: 9, name: 'Septiembre' },
  { value: 10, name: 'Octubre' },
  { value: 11, name: 'Noviembre' },
  { value: 12, name: 'Diciembre' },
]

const statusOptions = [
  { value: null, name: 'Todos' },
  { value: 3, name: 'Pagado' },
  { value: 2, name: 'Aprobado para pago' },
  { value: 1, name: 'Pendiente' },
]

const urlMedia = import.meta.env.VITE_LARAVEL_API_URL || ''

const formatMoney = (v) => {
  const n = Number(v) || 0
  return `S/. ${n.toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

const formatDate = (date) => {
  if (!date) return '—'
  const parsed = moment(date)
  return parsed.isValid() ? parsed.format('DD/MM/YYYY') : date
}

const monthlyBillLabel = (bill) => {
  if (!bill) return '—'
  const m = monthOptions.find((opt) => opt.value === Number(bill.month))?.name || bill.month
  return `${m} ${bill.year}`
}

// Construye la URL pública de un archivo (factura / voucher)
const fileUrl = (path) => {
  if (!path) return ''
  return path.startsWith('http') ? path : urlMedia + path
}

const invoiceUrl = (expense) => fileUrl(expense?.attachment_url)
const voucherUrl = (expense) => fileUrl(expense?.pay?.vaucher)
const hasVoucher = (expense) => Number(expense?.status) === 3 && !!expense?.pay?.vaucher

const isPdf = (path) => {
  const value = String(path || '').toLowerCase()
  return value.endsWith('.pdf')
}

const fileName = (path) => {
  if (!path) return ''
  return String(path).split('/').pop() || ''
}

const periodTitle = computed(() => {
  const monthName = filter.value.month
    ? monthOptions.find((m) => m.value === filter.value.month)?.name
    : 'Todos los meses'
  return filter.value.year ? `${monthName} ${filter.value.year}` : monthName
})

const isOverdue = (expense) => {
  if (!expense?.due_date || Number(expense.status) === 3) return false
  return moment(expense.due_date).isBefore(moment(), 'day')
}

const payId = (expense) => expense?.pay?.id ?? expense?.pay_id ?? null

const payLabel = (expense) => {
  const pay = expense?.pay
  if (pay?.pay_id) return pay.pay_id
  if (pay?.reference) return pay.reference
  const id = payId(expense)
  return id ? `#${id}` : '—'
}

const payDetailLink = (expense) => {
  const id = payId(expense)
  return id ? `/admin/pay/validate/${id}` : null
}

const conceptTitle = (expense) =>
  [expense?.description, expense?.location_scope, expense?.unit].filter(Boolean).join(' · ')

const statusMeta = (status) => {
  const map = {
    1: { label: 'Pendiente', color: 'warning' },
    2: { label: 'Aprobado p/ pago', color: 'primary' },
    3: { label: 'Pagado', color: 'positive' },
  }
  return map[Number(status)] || { label: '—', color: 'grey-6' }
}

// Excluir plantillas (status 4 / is_template) del reporte de gastos reales y aplicar búsqueda local
const visibleExpenses = computed(() => {
  const needle = search.value.trim().toLowerCase()
  return expenses.value.filter((e) => {
    if (Number(e.status) === 4 || e.is_template) return false
    if (!needle) return true
    const provider = (e.provider?.name || '').toLowerCase()
    const category = (e.service_category?.name || '').toLowerCase()
    const invoice = (e.invoice_number || '').toLowerCase()
    const desc = (e.description || '').toLowerCase()
    const ref = (e.pay?.reference || '').toLowerCase()
    return (
      provider.includes(needle) ||
      category.includes(needle) ||
      invoice.includes(needle) ||
      desc.includes(needle) ||
      ref.includes(needle)
    )
  })
})

const paidExpenses = computed(() => visibleExpenses.value.filter((e) => Number(e.status) === 3))
const pendingExpenses = computed(() => visibleExpenses.value.filter((e) => Number(e.status) !== 3))

const totalAmount = computed(() =>
  visibleExpenses.value.reduce((s, e) => s + (Number(e.amount) || 0), 0)
)

const totalPaidAmount = computed(() =>
  paidExpenses.value.reduce((s, e) => s + (Number(e.pay?.amount ?? e.amount) || 0), 0)
)

const totalPendingAmount = computed(() =>
  pendingExpenses.value.reduce((s, e) => s + (Number(e.amount) || 0), 0)
)

const paidPercentage = computed(() => {
  if (totalAmount.value <= 0) return 0
  return Math.min(100, Math.round((totalPaidAmount.value / totalAmount.value) * 1000) / 10)
})

const withInvoiceCount = computed(
  () => visibleExpenses.value.filter((e) => !!e.attachment_url).length
)
const withVoucherCount = computed(
  () => visibleExpenses.value.filter((e) => !!e.pay?.vaucher).length
)

const categoryBreakdown = computed(() => {
  const map = {}
  visibleExpenses.value.forEach((e) => {
    const cat = e.service_category?.name || 'Sin categoría'
    if (!map[cat]) {
      map[cat] = { name: cat, count: 0, total: 0, paid: 0, pending: 0 }
    }
    const amt = Number(e.amount) || 0
    map[cat].count += 1
    map[cat].total += amt
    if (Number(e.status) === 3) {
      map[cat].paid += Number(e.pay?.amount ?? amt) || 0
    } else {
      map[cat].pending += amt
    }
  })
  return Object.values(map)
    .map((row) => ({
      ...row,
      share: totalAmount.value > 0 ? Math.round((row.total / totalAmount.value) * 1000) / 10 : 0,
    }))
    .sort((a, b) => b.total - a.total)
})

const typeBreakdown = computed(() => {
  const ordinary = visibleExpenses.value.filter((e) => Number(e.expense_type) === 1)
  const extra = visibleExpenses.value.filter((e) => Number(e.expense_type) === 2)
  return [
    {
      label: 'Ordinario / Recurrente',
      count: ordinary.length,
      total: ordinary.reduce((s, e) => s + (Number(e.amount) || 0), 0),
    },
    {
      label: 'Extraordinario',
      count: extra.length,
      total: extra.reduce((s, e) => s + (Number(e.amount) || 0), 0),
    },
  ]
})

const statusBreakdown = computed(() => [
  {
    label: 'Pagados',
    count: paidExpenses.value.length,
    total: totalPaidAmount.value,
    dotClass: 'bg-green-600',
  },
  {
    label: 'Aprobados para pago',
    count: visibleExpenses.value.filter((e) => Number(e.status) === 2).length,
    total: visibleExpenses.value
      .filter((e) => Number(e.status) === 2)
      .reduce((s, e) => s + (Number(e.amount) || 0), 0),
    dotClass: 'bg-blue-600',
  },
  {
    label: 'Pendientes',
    count: visibleExpenses.value.filter((e) => Number(e.status) === 1).length,
    total: visibleExpenses.value
      .filter((e) => Number(e.status) === 1)
      .reduce((s, e) => s + (Number(e.amount) || 0), 0),
    dotClass: 'bg-amber-500',
  },
])

const hasActiveFilter = computed(() => {
  return (
    filter.value.month !== now.getMonth() + 1 ||
    filter.value.year !== now.getFullYear() ||
    filter.value.status !== null ||
    filter.value.provider_id !== null ||
    filter.value.category_id !== null ||
    search.value.trim() !== ''
  )
})

const clearFilters = () => {
  filter.value = {
    month: now.getMonth() + 1,
    year: now.getFullYear(),
    status: null,
    provider_id: null,
    category_id: null,
  }
  search.value = ''
  fetchExpenses()
}

const fetchExpenses = async () => {
  loading.value = true
  try {
    const baseParams = { ...filter.value, per_page: 100, page: 1 }
    const first = await expenseStore.getExpenses(baseParams)
    if (first?.code !== 200) throw first

    const pageData = first.data || {}
    let list = pageData.data || []
    const lastPage = Number(pageData.last_page || 1)

    if (lastPage > 1) {
      const rest = await Promise.all(
        Array.from({ length: lastPage - 1 }, (_, idx) =>
          expenseStore.getExpenses({ ...baseParams, page: idx + 2 })
        )
      )
      rest.forEach((res) => {
        if (res?.code === 200 && Array.isArray(res.data?.data)) {
          list = list.concat(res.data.data)
        }
      })
    }

    expenses.value = list
  } catch {
    Notify.create({ color: 'negative', message: 'Error al cargar los gastos del periodo' })
  } finally {
    loading.value = false
  }
}

const loadFormOptions = async () => {
  try {
    const res = await expenseStore.getExpenseFormOptions()
    if (res?.code === 200) {
      providers.value = res.data?.providers || []
      categories.value = res.data?.service_categories || []
    }
  } catch {
    // silencio
  }
}

const exportCsv = () => {
  const headers = [
    'N°',
    'Emisión',
    'Creación',
    'Vencimiento',
    'N° Factura',
    'Proveedor',
    'Categoría',
    'Tipo',
    'Presupuesto',
    'Concepto / Justificación',
    'Monto Factura',
    'Estado',
    'Fecha de Pago',
    'Monto Pagado',
    'Cuenta Financiera',
    'N° Operación / Referencia',
    'URL Factura',
    'URL Voucher',
  ]

  const rows = visibleExpenses.value.map((e, idx) => [
    idx + 1,
    formatDate(e.issue_date),
    formatDate(e.created_at),
    formatDate(e.due_date),
    e.invoice_number || '—',
    e.provider?.name || '—',
    e.service_category?.name || 'Sin categoría',
    e.expense_type_label || '—',
    monthlyBillLabel(e.monthly_bill),
    e.description || '—',
    (Number(e.amount) || 0).toFixed(2),
    statusMeta(e.status).label,
    e.pay?.pay_date ? formatDate(e.pay.pay_date) : '—',
    e.pay ? (Number(e.pay.amount) || 0).toFixed(2) : '0.00',
    e.pay?.financial_transaction?.financial_account?.name || '—',
    e.pay?.reference || '—',
    invoiceUrl(e) || '—',
    voucherUrl(e) || '—',
  ])

  const totalRow = [
    'TOTALES',
    '',
    '',
    `${visibleExpenses.length} registros`,
    '',
    '',
    '',
    '',
    '',
    '',
    totalAmount.value.toFixed(2),
    `${paidExpenses.value.length} pagados / ${pendingExpenses.value.length} pendientes`,
    '',
    totalPaidAmount.value.toFixed(2),
    '',
    '',
    '',
    '',
  ]

  const csv = [headers, ...rows, totalRow]
    .map((r) => r.map((c) => `"${String(c ?? '').replace(/"/g, '""')}"`).join(','))
    .join('\n')

  const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  const monthSuffix = filter.value.month ? String(filter.value.month).padStart(2, '0') : 'anual'
  a.href = url
  a.download = `informe-gastos-${filter.value.year || 'todos'}-${monthSuffix}.csv`
  a.click()
  URL.revokeObjectURL(url)
}

const printReport = () => {
  window.print()
}

onMounted(() => {
  loadFormOptions()
  fetchExpenses()
})
</script>

<template>
  <div class="report-container q-py-md md:px-36 px-2 pb-10 h-full" style="overflow: auto">
    <!-- Encabezado del informe -->
    <div class="row items-start justify-between q-col-gutter-sm q-mb-md">
      <div class="col-12 col-md">
        <div class="text-h6 text-weight-bold text-grey-9">Justificación de Gastos</div>
        <div
          class="text-caption text-grey-7 q-mt-xs flex flex-wrap items-center"
          style="gap: 0.75rem"
        >
          <span class="flex items-center" style="gap: 0.25rem">
            <q-icon name="eva-calendar-outline" size="14px" />
            Periodo: <span class="text-weight-medium text-grey-9">{{ periodTitle }}</span>
          </span>
          <span class="flex items-center" style="gap: 0.25rem">
            <q-icon name="eva-clock-outline" size="14px" />
            Emitido el {{ moment().format('DD/MM/YYYY HH:mm') }}
          </span>
        </div>
      </div>

      <div class="col-12 col-md-auto row q-gutter-sm items-center no-print">
        <q-btn
          v-if="hasActiveFilter"
          outline
          color="grey-7"
          size="sm"
          no-caps
          icon="eva-refresh-outline"
          label="Restablecer"
          @click="clearFilters"
        />
        <q-btn
          outline
          color="primary"
          size="sm"
          no-caps
          icon="eva-printer-outline"
          label="Imprimir"
          :disable="visibleExpenses.length === 0"
          @click="printReport"
        />
        <q-btn
          color="green"
          unelevated
          size="sm"
          no-caps
          icon="eva-download-outline"
          label="Exportar Excel"
          :disable="visibleExpenses.length === 0"
          @click="exportCsv"
        />
      </div>
    </div>

    <!-- Filtros -->
    <div class="row q-col-gutter-sm items-center q-mb-md no-print">
      <div class="col-12 col-md-3">
        <q-input
          v-model="search"
          dense
          borderless
          clearable
          color="primary"
          class="form__inputsR"
          label="Buscar factura, proveedor o concepto..."
        >
          <template #prepend>
            <q-icon name="eva-search-outline" />
          </template>
        </q-input>
      </div>

      <div class="col-6 col-md-2">
        <q-select
          v-model="filter.month"
          :options="monthOptions"
          option-label="name"
          option-value="value"
          emit-value
          map-options
          dense
          borderless
          clearable
          color="primary"
          class="form__inputsR"
          label="Mes"
          @update:model-value="fetchExpenses"
        />
      </div>

      <div class="col-6 col-md-1">
        <q-input
          v-model.number="filter.year"
          type="number"
          dense
          borderless
          color="primary"
          class="form__inputsR"
          label="Año"
          @update:model-value="fetchExpenses"
        />
      </div>

      <div class="col-6 col-md-2">
        <q-select
          v-model="filter.status"
          :options="statusOptions"
          option-label="name"
          option-value="value"
          emit-value
          map-options
          dense
          borderless
          clearable
          color="primary"
          class="form__inputsR"
          label="Estado"
          @update:model-value="fetchExpenses"
        />
      </div>

      <div class="col-6 col-md-2">
        <q-select
          v-model="filter.provider_id"
          :options="providers"
          option-label="name"
          option-value="id"
          emit-value
          map-options
          dense
          borderless
          clearable
          color="primary"
          class="form__inputsR"
          label="Proveedor"
          @update:model-value="fetchExpenses"
        />
      </div>

      <div class="col-12 col-md-2">
        <q-select
          v-model="filter.category_id"
          :options="categories"
          option-label="name"
          option-value="id"
          emit-value
          map-options
          dense
          borderless
          clearable
          color="primary"
          class="form__inputsR"
          label="Categoría"
          @update:model-value="fetchExpenses"
        />
      </div>
    </div>

    <!-- Cargando -->
    <div v-if="loading" class="flex justify-center py-10">
      <q-spinner-dots color="primary" size="3rem" />
    </div>

    <!-- Vacío -->
    <div v-else-if="visibleExpenses.length === 0" class="text-center text-grey-6 q-py-xl">
      <q-icon name="eva-info-outline" size="4rem" color="grey" />
      <div class="text-h6 q-mt-sm">No hay gastos para {{ periodTitle }}</div>
      <div class="text-caption">
        Ajusta los filtros de periodo, proveedor o estado para consultar otros registros.
      </div>
    </div>

    <!-- Contenido del reporte -->
    <template v-else>
      <!-- Tabla de registros -->
      <div class="table-wrapper q-mb-lg">
        <table class="expense-table">
          <thead>
            <tr>
              <th class="col-index">N°</th>
              <th style="min-width: 95px">Emisión</th>
              <th style="min-width: 95px">Creación</th>
              <th style="min-width: 105px">Vencimiento</th>
              <th style="min-width: 200px">Comprobante</th>
              <th style="min-width: 150px">Proveedor</th>
              <th style="min-width: 130px">Categoría</th>
              <th style="min-width: 230px">Concepto / Justificación</th>
              <th class="text-right" style="min-width: 110px">Monto</th>
              <th class="text-center" style="min-width: 130px">Estado</th>
              <th style="min-width: 155px">Pago registrado</th>
              <th class="text-center" style="min-width: 145px">Documentos</th>
            </tr>
          </thead>

          <tbody>
            <tr v-for="(expense, idx) in visibleExpenses" :key="expense.id">
              <td data-title="N°" class="col-index text-grey-7">{{ idx + 1 }}</td>

              <td data-title="Emisión" class="text-grey-9">
                {{ formatDate(expense.issue_date) }}
              </td>

              <td data-title="Creación" class="text-grey-9">
                {{ formatDate(expense.created_at) }}
              </td>

              <td
                data-title="Vencimiento"
                :class="isOverdue(expense) ? 'text-negative text-weight-medium' : 'text-grey-9'"
                :title="isOverdue(expense) ? 'Vencido' : null"
              >
                {{ formatDate(expense.due_date) }}
              </td>

              <td data-title="Comprobante">
                <div class="cell-line">
                  <span class="text-weight-medium text-grey-9">
                    {{ expense.invoice_number || `#${expense.id}` }}
                  </span>
                  <span class="cell-sep">·</span>
                  <span class="text-caption text-grey-7">
                    {{ expense.expense_type_label || '—' }}
                  </span>
                  <template v-if="expense.monthly_bill">
                    <span class="cell-sep">·</span>
                    <span class="text-caption text-primary">
                      Ppto: {{ monthlyBillLabel(expense.monthly_bill) }}
                    </span>
                  </template>
                </div>
              </td>

              <td data-title="Proveedor">
                <div class="cell-ellipsis text-grey-9" :title="expense.provider?.name || '—'">
                  {{ expense.provider?.name || '—' }}
                </div>
              </td>

              <td data-title="Categoría">
                <div
                  class="cell-ellipsis text-grey-8"
                  :title="expense.service_category?.name || 'Sin categoría'"
                >
                  {{ expense.service_category?.name || 'Sin categoría' }}
                </div>
              </td>

              <td data-title="Concepto / Justificación">
                <div class="expense-desc text-grey-8" :title="conceptTitle(expense)">
                  {{ expense.description || '—' }}
                </div>
              </td>

              <td data-title="Monto" class="text-right tabular-nums">
                <div class="text-weight-bold text-grey-9">{{ formatMoney(expense.amount) }}</div>
              </td>

              <td data-title="Estado" class="text-center">
                <div class="flex items-center justify-center gap-1">
                  <q-chip
                    :color="statusMeta(expense.status).color"
                    text-color="white"
                    size="sm"
                    class="text-weight-medium"
                  >
                    {{ statusMeta(expense.status).label }}
                  </q-chip>
                  <q-badge v-if="isOverdue(expense)" color="negative" class="text-weight-medium">
                    Vencido
                  </q-badge>
                </div>
              </td>

              <td data-title="Pago registrado">
                <router-link
                  v-if="payDetailLink(expense)"
                  :to="payDetailLink(expense)"
                  class="doc-link"
                  :title="`Ver detalle del pago ${payLabel(expense)}`"
                >
                  <q-icon name="eva-external-link-outline" size="14px" />
                  {{ payLabel(expense) }}
                </router-link>
                <span v-else class="text-caption text-grey-5">—</span>
              </td>

              <td data-title="Documentos" class="text-center">
                <div class="flex items-center justify-center gap-2">
                  <a
                    v-if="invoiceUrl(expense)"
                    :href="invoiceUrl(expense)"
                    target="_blank"
                    rel="noopener"
                    class="doc-link"
                    :title="fileName(expense.attachment_url)"
                  >
                    <q-icon
                      :name="
                        isPdf(expense.attachment_url)
                          ? 'eva-file-text-outline'
                          : 'eva-image-outline'
                      "
                      size="14px"
                    />
                    Factura
                  </a>

                  <a
                    v-if="hasVoucher(expense)"
                    :href="voucherUrl(expense)"
                    target="_blank"
                    rel="noopener"
                    class="doc-link"
                    :title="fileName(expense.pay.vaucher)"
                  >
                    <q-icon
                      :name="
                        isPdf(expense.pay.vaucher) ? 'eva-file-text-outline' : 'eva-image-outline'
                      "
                      size="14px"
                    />
                    Voucher
                  </a>

                  <span
                    v-if="!invoiceUrl(expense) && !hasVoucher(expense)"
                    class="text-caption text-grey-5"
                  >
                    —
                  </span>
                </div>
              </td>
            </tr>
          </tbody>

          <tfoot>
            <tr>
              <td colspan="7" class="text-weight-bold">
                TOTALES DEL PERIODO ({{ visibleExpenses.length }} comprobantes)
              </td>
              <td class="text-caption text-grey-7">
                {{ withInvoiceCount }} con factura · {{ withVoucherCount }} con voucher
              </td>
              <td class="text-right text-weight-bold tabular-nums">
                {{ formatMoney(totalAmount) }}
              </td>
              <td class="text-center text-caption text-weight-medium">
                {{ paidPercentage }}% pagado
              </td>
              <td class="tabular-nums">
                <div class="cell-line text-weight-medium text-positive">
                  Pagado: {{ formatMoney(totalPaidAmount) }}
                  <span class="cell-sep">·</span>
                  <span class="text-grey-8">Pendiente: {{ formatMoney(totalPendingAmount) }}</span>
                </div>
              </td>
              <td class="no-print"></td>
            </tr>
          </tfoot>
        </table>
      </div>

      <!-- Analítica del periodo -->
      <div class="text-subtitle2 text-grey-8 text-weight-bold q-mb-sm">
        Resumen analítico del periodo
      </div>

      <div class="row q-col-gutter-sm q-mb-md">
        <div class="col-12 col-sm-6 col-md-3">
          <q-card flat bordered class="q-pa-sm text-center h-full">
            <div class="text-h5 text-weight-bold text-grey-9 tabular-nums">
              {{ formatMoney(totalAmount) }}
            </div>
            <div class="text-caption text-grey-7">
              Total comprometido ({{ visibleExpenses.length }})
            </div>
          </q-card>
        </div>

        <div class="col-12 col-sm-6 col-md-3">
          <q-card flat bordered class="q-pa-sm text-center h-full">
            <div class="text-h5 text-weight-bold text-positive tabular-nums">
              {{ formatMoney(totalPaidAmount) }}
            </div>
            <div class="text-caption text-grey-7">Total pagado ({{ paidExpenses.length }})</div>
          </q-card>
        </div>

        <div class="col-12 col-sm-6 col-md-3">
          <q-card flat bordered class="q-pa-sm text-center h-full">
            <div class="text-h5 text-weight-bold text-warning tabular-nums">
              {{ formatMoney(totalPendingAmount) }}
            </div>
            <div class="text-caption text-grey-7">
              Pendiente por pagar ({{ pendingExpenses.length }})
            </div>
          </q-card>
        </div>

        <div class="col-12 col-sm-6 col-md-3">
          <q-card flat bordered class="q-pa-sm text-center h-full">
            <div class="text-h5 text-weight-bold text-primary tabular-nums">
              {{ paidPercentage }}%
            </div>
            <div class="text-caption text-grey-7 q-mb-xs">Nivel de ejecución</div>
            <q-linear-progress
              :value="paidPercentage / 100"
              color="primary"
              track-color="grey-3"
              rounded
              style="height: 6px"
            />
          </q-card>
        </div>
      </div>

      <div class="row q-col-gutter-sm">
        <div class="col-12 col-md-7">
          <q-card flat bordered class="q-pa-md h-full">
            <div class="text-subtitle2 text-grey-8 q-mb-md">
              Distribución por categoría de servicio
            </div>
            <div v-for="cat in categoryBreakdown" :key="cat.name" class="q-mb-sm">
              <div class="row items-center q-mb-xs">
                <div class="col text-weight-medium text-grey-8 text-no-wrap ellipsis">
                  {{ cat.name }}
                  <span class="text-caption text-grey-6">({{ cat.count }})</span>
                </div>
                <div class="col-auto text-grey-7 text-caption q-ml-sm">{{ cat.share }}%</div>
                <div
                  class="col-auto text-grey-9 text-weight-medium q-ml-sm tabular-nums"
                  style="min-width: 96px; text-align: right"
                >
                  {{ formatMoney(cat.total) }}
                </div>
              </div>
              <q-linear-progress
                :value="cat.share / 100"
                color="primary"
                track-color="grey-3"
                rounded
                style="height: 6px"
              />
              <div class="row q-mt-xs">
                <div class="col text-caption text-positive tabular-nums">
                  Pagado: {{ formatMoney(cat.paid) }}
                </div>
                <div class="col-auto text-caption text-warning tabular-nums">
                  Pendiente: {{ formatMoney(cat.pending) }}
                </div>
              </div>
            </div>
          </q-card>
        </div>

        <div class="col-12 col-md-5">
          <div class="row q-col-gutter-sm">
            <div class="col-12">
              <q-card flat bordered class="q-pa-md">
                <div class="text-subtitle2 text-grey-8 q-mb-sm">Resumen por estado de pago</div>
                <div
                  v-for="st in statusBreakdown"
                  :key="st.label"
                  class="row items-center q-py-xs"
                  style="border-bottom: 1px solid #eeeeee"
                >
                  <div class="col text-grey-8">
                    <span
                      class="inline-block q-mr-sm"
                      :class="st.dotClass"
                      style="width: 9px; height: 9px; border-radius: 50%; display: inline-block"
                    ></span>
                    {{ st.label }}
                    <span class="text-caption text-grey-6">({{ st.count }})</span>
                  </div>
                  <div class="col-auto text-weight-medium text-grey-9 tabular-nums">
                    {{ formatMoney(st.total) }}
                  </div>
                </div>
              </q-card>
            </div>

            <div class="col-12">
              <q-card flat bordered class="q-pa-md">
                <div class="text-subtitle2 text-grey-8 q-mb-sm">
                  Clasificación por naturaleza del gasto
                </div>
                <div
                  v-for="tp in typeBreakdown"
                  :key="tp.label"
                  class="row items-center q-py-xs"
                  style="border-bottom: 1px solid #eeeeee"
                >
                  <div class="col text-grey-8">
                    {{ tp.label }}
                    <span class="text-caption text-grey-6">({{ tp.count }})</span>
                  </div>
                  <div class="col-auto text-weight-medium text-grey-9 tabular-nums">
                    {{ formatMoney(tp.total) }}
                  </div>
                </div>
              </q-card>
            </div>
          </div>
        </div>
      </div>

      <!-- Firmas (solo impresión) -->
      <div class="print-only row q-col-gutter-md q-mt-xl">
        <div class="col-4 text-center">
          <div class="signature-line"></div>
          <div class="text-caption">Elaborado por</div>
        </div>
        <div class="col-4 text-center">
          <div class="signature-line"></div>
          <div class="text-caption">Revisado por</div>
        </div>
        <div class="col-4 text-center">
          <div class="signature-line"></div>
          <div class="text-caption">Aprobado por</div>
        </div>
      </div>
    </template>
  </div>
</template>

<style lang="scss" scoped>
:deep(.form__inputsR .q-field__inner) {
  background: #ffffff;
  box-shadow: 0px 3px 4px 0px #bfbfbf48;
  border-radius: 0.5rem;
  border: 1px solid rgb(223, 223, 223);
  padding: 0px 1rem;
}

@media (max-width: 780px) {
  :deep(.form__inputsR .q-field__inner) {
    padding: 0.1rem 1rem;
  }
}

/* Wrapper: mismo look que q-table flat bordered */
.table-wrapper {
  overflow-x: auto;
  border: 1px solid rgba(0, 0, 0, 0.12);
  border-radius: 4px;
  background: #ffffff;
}

.expense-table {
  border-collapse: collapse;
  width: 100%;
  min-width: 1500px;
  font-size: 0.8125rem;
  font-family: inherit;
}

.expense-table th,
.expense-table td {
  border-bottom: 1px solid rgba(0, 0, 0, 0.12);
  padding: 8px 12px;
  vertical-align: middle;
}

/* Header: mismo aspecto que q-table thead */
.expense-table thead th {
  background: #f5f5f5;
  color: rgba(0, 0, 0, 0.54);
  font-weight: 500;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  font-size: 0.7rem;
  text-align: left;
  white-space: nowrap;
}

.expense-table thead th.text-right {
  text-align: right;
}

.expense-table thead th.text-center {
  text-align: center;
}

.expense-table tbody tr:hover {
  background: #f5f5f5;
}

.expense-table tbody td {
  white-space: nowrap;
}

.expense-table tfoot td {
  background: #fafafa;
  border-top: 2px solid rgba(0, 0, 0, 0.12);
  border-bottom: none;
  padding: 10px 12px;
  vertical-align: middle;
  white-space: nowrap;
}

.col-index {
  width: 44px;
  min-width: 44px;
  text-align: center;
}

.expense-desc {
  max-width: 280px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.cell-line {
  display: inline-flex;
  max-width: 100%;
  align-items: center;
  gap: 4px;
  white-space: nowrap;
}

.cell-sep {
  color: #9ca3af;
}

.cell-ellipsis {
  max-width: 170px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.doc-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  color: var(--q-primary);
  font-size: 0.75rem;
  font-weight: 600;
  text-decoration: none;
  white-space: nowrap;
}

.doc-link:hover {
  text-decoration: underline;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

.print-only {
  display: none;
}

.signature-line {
  border-top: 1px solid #9ca3af;
  margin: 56px 24px 6px;
}

@media (max-width: 720px) {
  .expense-table thead {
    display: none;
  }

  .expense-table,
  .expense-table tbody,
  .expense-table tfoot,
  .expense-table tr,
  .expense-table td {
    display: block;
    width: 100%;
  }

  .expense-table {
    min-width: 0;
  }

  .expense-table tbody tr {
    padding: 8px 0;
    border-bottom: 2px solid rgba(0, 0, 0, 0.12);
  }

  .expense-table tbody td {
    padding: 4px 14px;
    text-align: left !important;
    white-space: normal;
  }

  .expense-table tbody td::before {
    content: attr(data-title);
    display: block;
    font-size: 0.65rem;
    font-weight: 700;
    text-transform: uppercase;
    color: #9ca3af;
    margin-bottom: 2px;
  }

  .col-index {
    text-align: left;
  }

  .expense-desc,
  .cell-ellipsis,
  .cell-line {
    max-width: 100%;
    white-space: normal;
  }
}

@media print {
  .no-print {
    display: none !important;
  }

  .print-only {
    display: flex !important;
  }

  .report-container {
    padding: 0 !important;
    overflow: visible !important;
  }

  .table-wrapper {
    border: 1px solid #cccccc;
    overflow: visible;
  }

  .expense-table {
    min-width: 0;
    font-size: 0.7rem;
  }

  .expense-table thead th {
    background: #f0f0f0 !important;
    color: #000000 !important;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }

  .expense-table tbody tr {
    page-break-inside: avoid;
  }
}
</style>
