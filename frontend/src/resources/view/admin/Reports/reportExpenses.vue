<script setup>
import { computed, onMounted, ref } from 'vue'
import { Notify } from 'quasar'
import moment from 'moment'
import { useExpenseStore } from '@/services/store/expense.store'
import viewExpensePayModal from '@/components/finance/viewExpensePayModal.vue'

const expenseStore = useExpenseStore()

const now = new Date()
const loading = ref(false)
const expenses = ref([])
const search = ref('')
const providers = ref([])
const categories = ref([])

const showViewPayModal = ref(false)
const selectedPayExpense = ref(null)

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

const statusMeta = (status) => {
  const map = {
    1: { label: 'Pendiente', class: 'repexp-badge--pending', color: 'warning' },
    2: { label: 'Aprobado p/ pago', class: 'repexp-badge--approved', color: 'primary' },
    3: { label: 'Pagado', class: 'repexp-badge--paid', color: 'positive' },
  }
  return map[Number(status)] || { label: '—', class: 'repexp-badge--none', color: 'grey-6' }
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
  visibleExpenses.value.reduce((s, e) => s + (Number(e.amount) || 0), 0),
)

const totalPaidAmount = computed(() =>
  paidExpenses.value.reduce((s, e) => s + (Number(e.pay?.amount ?? e.amount) || 0), 0),
)

const totalPendingAmount = computed(() =>
  pendingExpenses.value.reduce((s, e) => s + (Number(e.amount) || 0), 0),
)

const paidPercentage = computed(() => {
  if (totalAmount.value <= 0) return 0
  return Math.min(100, Math.round((totalPaidAmount.value / totalAmount.value) * 1000) / 10)
})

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
          expenseStore.getExpenses({ ...baseParams, page: idx + 2 }),
        ),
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

const openInvoiceAttachment = (url) => {
  if (!url) return
  const target = url.startsWith('http') ? url : urlMedia + url
  window.open(target, '_blank')
}

const openPayDetail = (expense) => {
  selectedPayExpense.value = expense
  showViewPayModal.value = true
}

const exportCsv = () => {
  const headers = [
    'Emisión',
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
  ]

  const rows = visibleExpenses.value.map((e) => [
    formatDate(e.issue_date),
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
  ])

  const totalRow = [
    'TOTALES',
    '',
    '',
    `${visibleExpenses.value.length} registros`,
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
  <div class="q-py-md md:px-24 lg:px-32 px-3 pb-12 h-full" style="overflow: auto;">
    <!-- Encabezado corporativo -->
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 md:p-5 q-mb-md">
      <div class="row items-center justify-between q-col-gutter-sm">
        <div class="col-12 col-md-7">
          <div class="text-overline text-primary font-bold tracking-wider" style="line-height: 1.2;">
            CONTROL FINANCIERO Y RENDICIÓN DE CUENTAS
          </div>
          <h1 class="text-h5 text-bold text-gray-900 q-my-xs">
            Informe Mensual de Justificación de Gastos
          </h1>
          <div class="text-caption text-grey-7 flex flex-wrap items-center gap-3">
            <span class="flex items-center gap-1">
              <q-icon name="eva-calendar-outline" size="14px" color="primary" />
              Periodo: <strong class="text-gray-900">{{ periodTitle }}</strong>
            </span>
            <span class="flex items-center gap-1">
              <q-icon name="eva-clock-outline" size="14px" color="grey-7" />
              Emitido el {{ moment().format('DD/MM/YYYY HH:mm') }}
            </span>
          </div>
        </div>

        <div class="col-12 col-md-5 flex md:justify-end gap-2 no-print">
          <q-btn
            v-if="hasActiveFilter"
            outline
            color="grey-7"
            size="sm"
            no-caps
            icon="eva-refresh-outline"
            label="Restablecer"
            style="border-radius: 0.5rem;"
            @click="clearFilters"
          />
          <q-btn
            outline
            color="primary"
            size="sm"
            no-caps
            icon="eva-printer-outline"
            label="Imprimir / PDF"
            style="border-radius: 0.5rem;"
            :disable="visibleExpenses.length === 0"
            @click="printReport"
          />
          <q-btn
            unelevated
            color="positive"
            size="sm"
            no-caps
            icon="eva-download-outline"
            label="Exportar Excel (CSV)"
            style="border-radius: 0.5rem;"
            :disable="visibleExpenses.length === 0"
            @click="exportCsv"
          />
        </div>
      </div>

      <!-- Filtros -->
      <div class="row q-col-gutter-sm q-mt-md pt-3 no-print" style="border-top: 1px solid #f0f0f0;">
        <div class="col-12 col-sm-6 col-md-3">
          <div class="text-subtitle2 text-black q-mb-xs">Buscar</div>
          <q-input
            v-model="search"
            dense
            borderless
            clearable
            color="primary"
            class="form__inputsR"
            placeholder="Factura, proveedor, concepto..."
          >
            <template #prepend>
              <q-icon name="eva-search-outline" color="grey-6" />
            </template>
          </q-input>
        </div>
        <div class="col-6 col-sm-3 col-md-2">
          <div class="text-subtitle2 text-black q-mb-xs">Mes</div>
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
            @update:model-value="fetchExpenses"
          />
        </div>
        <div class="col-6 col-sm-3 col-md-2">
          <div class="text-subtitle2 text-black q-mb-xs">Año</div>
          <q-input
            v-model.number="filter.year"
            type="number"
            dense
            borderless
            color="primary"
            class="form__inputsR"
            @update:model-value="fetchExpenses"
          />
        </div>
        <div class="col-6 col-sm-4 col-md-2">
          <div class="text-subtitle2 text-black q-mb-xs">Estado de pago</div>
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
            @update:model-value="fetchExpenses"
          />
        </div>
        <div class="col-6 col-sm-4 col-md-3">
          <div class="text-subtitle2 text-black q-mb-xs">Proveedor</div>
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
            @update:model-value="fetchExpenses"
          />
        </div>
        <div class="col-12 col-sm-4 col-md-3">
          <div class="text-subtitle2 text-black q-mb-xs">Categoría</div>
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
            @update:model-value="fetchExpenses"
          />
        </div>
      </div>
    </div>

    <!-- Cargando -->
    <div v-if="loading" class="flex justify-center py-12">
      <q-spinner-dots color="primary" size="3.5rem" />
    </div>

    <!-- Vacío -->
    <div
      v-else-if="visibleExpenses.length === 0"
      class="bg-white rounded-xl border border-gray-200 text-center q-py-xl q-px-md"
    >
      <q-icon name="eva-file-text-outline" size="3.5rem" color="grey-5" />
      <div class="text-h6 text-grey-8 q-mt-sm">No se encontraron gastos para {{ periodTitle }}</div>
      <div class="text-caption text-grey-6">Ajusta los filtros de periodo, proveedor o estado para consultar otros registros.</div>
    </div>

    <!-- Contenido del reporte -->
    <template v-else>
      <!-- Tabla corporativa de justificación -->
      <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden q-mb-lg">
        <div class="px-4 py-3 flex items-center justify-between bg-grey-1" style="border-bottom: 1px solid #e5e7eb;">
          <div class="text-subtitle2 text-bold text-gray-900">
            Detalle de Gastos Incurridos y Situación de Pago
          </div>
          <div class="text-caption text-grey-7">
            {{ visibleExpenses.length }} registro(s) · {{ paidExpenses.length }} pagado(s) · {{ pendingExpenses.length }} pendiente(s)
          </div>
        </div>

        <div class="repexp-wrapper">
          <table class="repexp-table">
            <thead>
              <tr>
                <th style="min-width: 105px;">Fecha</th>
                <th style="min-width: 120px;">Comprobante</th>
                <th style="min-width: 170px;">Proveedor / Categoría</th>
                <th style="min-width: 240px;">Justificación del Gasto</th>
                <th class="text-right" style="min-width: 115px;">Monto</th>
                <th class="text-center" style="min-width: 125px;">Estado</th>
                <th style="min-width: 195px;">Respaldo de Pago</th>
                <th class="text-center no-print" style="min-width: 105px;">Soportes</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(expense, idx) in visibleExpenses" :key="expense.id">
                <!-- Fecha -->
                <td data-title="Fecha">
                  <div class="font-semibold text-gray-900">{{ formatDate(expense.issue_date) }}</div>
                  <div v-if="expense.due_date" class="text-xs" :class="isOverdue(expense) ? 'text-negative font-semibold' : 'text-grey-6'">
                    Vence: {{ formatDate(expense.due_date) }}
                  </div>
                </td>

                <!-- Comprobante -->
                <td data-title="Comprobante">
                  <div class="font-semibold text-gray-900">
                    {{ expense.invoice_number || `#${expense.id}` }}
                  </div>
                  <div class="text-xs text-grey-6">
                    {{ expense.expense_type_label || '—' }}
                  </div>
                  <div v-if="expense.monthly_bill" class="text-xs text-primary">
                    Ppto: {{ monthlyBillLabel(expense.monthly_bill) }}
                  </div>
                </td>

                <!-- Proveedor / Categoría -->
                <td data-title="Proveedor / Categoría">
                  <div class="font-semibold text-gray-900">
                    {{ expense.provider?.name || '—' }}
                  </div>
                  <div class="text-xs text-grey-7">
                    {{ expense.service_category?.name || 'Sin categoría' }}
                  </div>
                </td>

                <!-- Justificación -->
                <td data-title="Justificación del Gasto">
                  <div class="text-gray-800 repexp-desc">
                    {{ expense.description || '—' }}
                  </div>
                  <div v-if="expense.location_scope || expense.unit" class="text-xs text-grey-6 mt-1">
                    <span v-if="expense.location_scope">{{ expense.location_scope }}</span>
                    <span v-if="expense.location_scope && expense.unit"> · </span>
                    <span v-if="expense.unit">{{ expense.unit }}</span>
                  </div>
                </td>

                <!-- Monto -->
                <td data-title="Monto" class="text-right tabular-nums">
                  <div class="font-bold text-gray-900">{{ formatMoney(expense.amount) }}</div>
                </td>

                <!-- Estado -->
                <td data-title="Estado" class="text-center">
                  <span class="repexp-badge" :class="statusMeta(expense.status).class">
                    {{ statusMeta(expense.status).label }}
                  </span>
                  <div v-if="isOverdue(expense)" class="text-xs text-negative font-semibold mt-1">
                    Vencido
                  </div>
                </td>

                <!-- Respaldo de pago -->
                <td data-title="Respaldo de Pago">
                  <template v-if="Number(expense.status) === 3 && expense.pay">
                    <div class="font-semibold text-green-800 tabular-nums">
                      Pagado: {{ formatMoney(expense.pay.amount) }}
                    </div>
                    <div class="text-xs text-grey-8">
                      Fecha: {{ formatDate(expense.pay.pay_date) }}
                    </div>
                    <div v-if="expense.pay.financial_transaction?.financial_account?.name" class="text-xs text-grey-7">
                      {{ expense.pay.financial_transaction.financial_account.name }}
                    </div>
                    <div v-if="expense.pay.reference" class="text-xs text-grey-6">
                      Op: {{ expense.pay.reference }}
                    </div>
                  </template>
                  <template v-else>
                    <span class="text-xs text-grey-6 italic">Sin pago registrado</span>
                  </template>
                </td>

                <!-- Soportes -->
                <td data-title="Soportes" class="text-center no-print">
                  <div class="flex items-center justify-center gap-1">
                    <q-btn
                      v-if="expense.attachment_url"
                      flat
                      dense
                      round
                      size="sm"
                      color="primary"
                      icon="eva-file-text-outline"
                      @click="openInvoiceAttachment(expense.attachment_url)"
                    >
                      <q-tooltip>Ver factura adjunta</q-tooltip>
                    </q-btn>
                    <q-btn
                      v-if="Number(expense.status) === 3 && (expense.pay || expense.pay_id)"
                      flat
                      dense
                      round
                      size="sm"
                      color="positive"
                      icon="eva-checkmark-circle-2-outline"
                      @click="openPayDetail(expense)"
                    >
                      <q-tooltip>Ver detalle y voucher de pago</q-tooltip>
                    </q-btn>
                    <span
                      v-if="!expense.attachment_url && !(Number(expense.status) === 3 && (expense.pay || expense.pay_id))"
                      class="text-xs text-grey-5"
                    >
                      —
                    </span>
                  </div>
                </td>
              </tr>
            </tbody>

            <tfoot>
              <tr class="repexp-footer">
                <td colspan="4" class="text-bold">
                  TOTALES DEL PERIODO ({{ visibleExpenses.length }} comprobantes)
                </td>
                <td class="text-right text-bold tabular-nums">
                  {{ formatMoney(totalAmount) }}
                </td>
                <td class="text-center text-xs font-semibold">
                  {{ paidPercentage }}% pagado
                </td>
                <td class="tabular-nums">
                  <div class="text-bold text-green-900">Pagado: {{ formatMoney(totalPaidAmount) }}</div>
                  <div class="text-xs text-amber-900">Pendiente: {{ formatMoney(totalPendingAmount) }}</div>
                </td>
                <td class="no-print"></td>
              </tr>
            </tfoot>
          </table>
        </div>
      </div>

      <!-- Estadísticas al final de la tabla -->
      <div class="q-mt-md">
        <div class="text-subtitle1 text-bold text-gray-900 q-mb-sm flex items-center gap-2">
          <q-icon name="eva-pie-chart-outline" color="primary" size="1.3rem" />
          Resumen Ejecutivo y Estadísticas del Periodo
        </div>

        <!-- KPIs -->
        <div class="row q-col-gutter-md q-mb-md">
          <div class="col-12 col-sm-6 col-md-3">
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 h-full">
              <div class="flex items-center justify-between q-mb-xs">
                <span class="text-caption text-grey-7 font-semibold uppercase">Total Comprometido</span>
                <q-icon name="eva-file-text-outline" color="primary" size="1.25rem" />
              </div>
              <div class="text-h5 text-bold text-gray-900 tabular-nums">{{ formatMoney(totalAmount) }}</div>
              <div class="text-caption text-grey-6 mt-1">{{ visibleExpenses.length }} gasto(s) registrado(s)</div>
            </div>
          </div>

          <div class="col-12 col-sm-6 col-md-3">
            <div class="bg-white rounded-xl border border-green-200 shadow-sm p-4 h-full" style="background: #f6fef9;">
              <div class="flex items-center justify-between q-mb-xs">
                <span class="text-caption text-green-800 font-semibold uppercase">Total Pagado</span>
                <q-icon name="eva-checkmark-circle-2-outline" color="positive" size="1.25rem" />
              </div>
              <div class="text-h5 text-bold text-green-800 tabular-nums">{{ formatMoney(totalPaidAmount) }}</div>
              <div class="text-caption text-green-700 mt-1">{{ paidExpenses.length }} gasto(s) cancelado(s)</div>
            </div>
          </div>

          <div class="col-12 col-sm-6 col-md-3">
            <div class="bg-white rounded-xl border border-amber-200 shadow-sm p-4 h-full" style="background: #fffdf5;">
              <div class="flex items-center justify-between q-mb-xs">
                <span class="text-caption text-amber-800 font-semibold uppercase">Pendiente por Pagar</span>
                <q-icon name="eva-clock-outline" color="warning" size="1.25rem" />
              </div>
              <div class="text-h5 text-bold text-amber-800 tabular-nums">{{ formatMoney(totalPendingAmount) }}</div>
              <div class="text-caption text-amber-700 mt-1">{{ pendingExpenses.length }} gasto(s) por pagar</div>
            </div>
          </div>

          <div class="col-12 col-sm-6 col-md-3">
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 h-full">
              <div class="flex items-center justify-between q-mb-xs">
                <span class="text-caption text-grey-7 font-semibold uppercase">Nivel de Ejecución</span>
                <q-icon name="eva-trending-up-outline" color="primary" size="1.25rem" />
              </div>
              <div class="text-h5 text-bold text-primary tabular-nums">{{ paidPercentage }}%</div>
              <q-linear-progress
                :value="paidPercentage / 100"
                color="positive"
                track-color="grey-3"
                rounded
                size="8px"
                class="q-mt-sm"
              />
            </div>
          </div>
        </div>

        <!-- Desglose por categoría y por estado/tipo -->
        <div class="row q-col-gutter-md">
          <div class="col-12 col-md-7">
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 h-full">
              <div class="text-subtitle2 text-bold text-gray-900 q-mb-sm">
                Distribución por Categoría de Servicio
              </div>
              <div class="space-y-3">
                <div v-for="cat in categoryBreakdown" :key="cat.name">
                  <div class="flex items-center justify-between text-sm q-mb-xs">
                    <div>
                      <span class="font-semibold text-gray-900">{{ cat.name }}</span>
                      <span class="text-xs text-grey-6 ml-1">({{ cat.count }})</span>
                    </div>
                    <div class="text-right tabular-nums">
                      <span class="font-bold text-gray-900">{{ formatMoney(cat.total) }}</span>
                      <span class="text-xs text-grey-6 ml-1">· {{ cat.share }}%</span>
                    </div>
                  </div>
                  <q-linear-progress
                    :value="cat.share / 100"
                    color="primary"
                    track-color="grey-2"
                    rounded
                    size="6px"
                  />
                  <div class="flex justify-between text-xs text-grey-6 mt-1 tabular-nums">
                    <span class="text-green-800">Pagado: {{ formatMoney(cat.paid) }}</span>
                    <span class="text-amber-800">Pendiente: {{ formatMoney(cat.pending) }}</span>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div class="col-12 col-md-5 flex flex-col gap-4">
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4">
              <div class="text-subtitle2 text-bold text-gray-900 q-mb-sm">
                Resumen por Estado de Pago
              </div>
              <div class="space-y-2">
                <div
                  v-for="st in statusBreakdown"
                  :key="st.label"
                  class="flex items-center justify-between py-1"
                  style="border-bottom: 1px dashed #eeeeee;"
                >
                  <div class="flex items-center gap-2 text-sm text-gray-800">
                    <span class="w-2.5 h-2.5 rounded-full inline-block" :class="st.dotClass"></span>
                    <span>{{ st.label }}</span>
                    <span class="text-xs text-grey-6">({{ st.count }})</span>
                  </div>
                  <div class="font-semibold text-sm text-gray-900 tabular-nums">
                    {{ formatMoney(st.total) }}
                  </div>
                </div>
              </div>
            </div>

            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4">
              <div class="text-subtitle2 text-bold text-gray-900 q-mb-sm">
                Clasificación por Naturaleza del Gasto
              </div>
              <div class="space-y-2">
                <div
                  v-for="tp in typeBreakdown"
                  :key="tp.label"
                  class="flex items-center justify-between py-1"
                  style="border-bottom: 1px dashed #eeeeee;"
                >
                  <div class="text-sm text-gray-800">
                    {{ tp.label }} <span class="text-xs text-grey-6">({{ tp.count }})</span>
                  </div>
                  <div class="font-semibold text-sm text-gray-900 tabular-nums">
                    {{ formatMoney(tp.total) }}
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </template>

    <viewExpensePayModal
      :dialog="showViewPayModal"
      :expense="selectedPayExpense"
      @close-modal="showViewPayModal = false"
      @updated="fetchExpenses"
    />
  </div>
</template>

<style lang="scss" scoped>
.form__inputsR {
  & :deep(.q-field__inner) {
    box-shadow: 0px 3px 4px 0px #bfbfbf48;
    border-radius: 0.5rem;
    border: 1px solid rgb(223, 223, 223);
    padding: 0px 0.75rem;
    background: #ffffff;
  }
}

.repexp-wrapper {
  width: 100%;
  overflow-x: auto;
}

.repexp-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.8125rem;
}

.repexp-table thead tr {
  background: $primary;
  color: #ffffff;
}

.repexp-table th {
  padding: 10px 12px;
  font-weight: 700;
  text-transform: uppercase;
  font-size: 0.72rem;
  letter-spacing: 0.04em;
  text-align: left;
  white-space: nowrap;
}

.repexp-table th.text-right {
  text-align: right;
}

.repexp-table th.text-center {
  text-align: center;
}

.repexp-table tbody tr {
  border-bottom: 1px solid #eef0f3;
  background: #ffffff;
  transition: background-color 0.15s ease;
}

.repexp-table tbody tr:nth-child(even) {
  background: #fafbfc;
}

.repexp-table tbody tr:hover {
  background: #f1f6fb;
}

.repexp-table td {
  padding: 10px 12px;
  vertical-align: top;
}

.repexp-desc {
  max-width: 300px;
  line-height: 1.35;
  word-break: break-word;
}

.repexp-footer {
  background: #eef4fb;
  color: #153e75;
  border-top: 2px solid #cbd5e1;
}

.repexp-footer td {
  padding: 12px;
  vertical-align: middle;
}

.repexp-badge {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 9999px;
  font-size: 0.72rem;
  font-weight: 700;
  white-space: nowrap;
}

.repexp-badge--paid {
  background: #dcfce7;
  color: #166534;
}

.repexp-badge--approved {
  background: #dbeafe;
  color: #1e40af;
}

.repexp-badge--pending {
  background: #fef3c7;
  color: #92400e;
}

.repexp-badge--none {
  background: #f3f4f6;
  color: #6b7280;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

@media (max-width: 720px) {
  .repexp-table thead {
    display: none;
  }

  .repexp-table,
  .repexp-table tbody,
  .repexp-table tfoot,
  .repexp-table tr,
  .repexp-table td {
    display: block;
    width: 100%;
  }

  .repexp-table tbody tr {
    padding: 10px 0;
    border-bottom: 2px solid #e5e7eb;
  }

  .repexp-table tbody td {
    padding: 4px 14px;
    text-align: left !important;
  }

  .repexp-table tbody td::before {
    content: attr(data-title);
    display: block;
    font-size: 0.65rem;
    font-weight: 700;
    text-transform: uppercase;
    color: #9ca3af;
    margin-bottom: 2px;
  }

  .repexp-desc {
    max-width: 100%;
  }
}

@media print {
  .no-print {
    display: none !important;
  }
}
</style>
