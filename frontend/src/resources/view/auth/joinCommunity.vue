<script setup>
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { Notify } from 'quasar'
import { Capacitor } from '@capacitor/core'
import { BarcodeScanner, BarcodeFormat } from '@capacitor-mlkit/barcode-scanning'
import { useAuthStore } from '@/services/store/auth.services'
import iconsApp from '@/assets/icons/index'

const router = useRouter()
const authServices = useAuthStore()

const isNative = Capacitor.isNativePlatform()

const step = ref(1)
const community = ref(null)
const blocks = ref([])

const form = reactive({
  invitation_code: '',
})

const home = reactive({
  tipo_residente: 'propietario',
  torre_bloque: null,
  numero_vivienda: '',
  telefono_contacto: '',
})

const residentTypes = [
  { label: 'Propietario', value: 'propietario' },
  { label: 'Inquilino', value: 'inquilino' },
]

const loading = ref(false)
const scanning = ref(false)

const rules = {
  code: [(val) => (val && val.trim().length > 0) || 'Ingresa el código de tu comunidad'],
  numero: [(val) => (val && val.trim().length > 0) || 'Ingresa el número de tu vivienda'],
  telefono: [
    (val) => (val && val.trim().length > 0) || 'Ingresa un teléfono de contacto',
    (val) => /^[0-9+\-\s()]{6,20}$/.test((val || '').trim()) || 'Ingresa un teléfono válido',
  ],
}

const extractCode = (raw) => {
  const value = String(raw || '').trim()

  if (!value) return ''

  try {
    const url = new URL(value)
    const code = url.searchParams.get('codigo') || url.searchParams.get('code')

    if (code) return code.trim().toUpperCase()
  } catch {
    // El QR contiene el código en texto plano.
  }

  return value.toUpperCase()
}

const scanQr = async () => {
  if (scanning.value) return

  scanning.value = true

  try {
    const { barcodes } = await BarcodeScanner.scan({
      formats: [BarcodeFormat.QrCode],
    })

    const rawValue = barcodes?.[0]?.rawValue || barcodes?.[0]?.displayValue

    if (!rawValue) {
      Notify.create({ color: 'warning', message: 'No se detectó ningún código QR', timeout: 2200 })
      return
    }

    form.invitation_code = extractCode(rawValue)
    Notify.create({ color: 'positive', message: 'Código detectado', timeout: 1500 })
  } catch (error) {
    console.error('No se pudo escanear el QR:', error)
    Notify.create({ color: 'negative', message: 'No se pudo abrir el escáner', timeout: 2200 })
  } finally {
    scanning.value = false
  }
}

const handleSessionError = (error, fallback) => {
  if (error?.status === 401) {
    authServices.logoutAction()
    Notify.create({
      color: 'warning',
      message: 'Tu sesión expiró. Inicia sesión nuevamente.',
      timeout: 3000,
    })
    router.replace('/login')
    return true
  }

  const message = error?.data?.error || error?.data?.message || fallback

  Notify.create({ color: 'negative', message, timeout: 3200 })

  return false
}

const validateCode = async () => {
  if (loading.value) return

  loading.value = true

  try {
    const response = await authServices.validateCommunityCode({
      invitation_code: form.invitation_code,
    })

    if (response?.code !== 200) {
      Notify.create({
        color: 'negative',
        message: response?.error || 'No se pudo validar el código',
        timeout: 3200,
      })
      return
    }

    community.value = response?.data?.community || null
    blocks.value = response?.data?.blocks || []
    step.value = 2
  } catch (error) {
    handleSessionError(error, 'No se pudo validar el código')
  } finally {
    loading.value = false
  }
}

const backToCode = () => {
  step.value = 1
  community.value = null
  blocks.value = []
}

const submitHome = async () => {
  if (loading.value) return

  loading.value = true

  try {
    const response = await authServices.joinCommunity({
      invitation_code: form.invitation_code,
      tipo_residente: home.tipo_residente,
      torre_bloque: home.torre_bloque || null,
      numero_vivienda: home.numero_vivienda,
      telefono_contacto: home.telefono_contacto,
    })

    if (response?.code !== 200) {
      Notify.create({
        color: 'negative',
        message: response?.error || 'No se pudo enviar la solicitud',
        timeout: 3200,
      })
      return
    }

    Notify.create({
      color: 'positive',
      message: response?.data?.message || 'Solicitud enviada',
      timeout: 3500,
    })

    // La cuenta queda pendiente de aprobación por la administración: se
    // cierra la sesión local y se regresa al login.
    authServices.logoutAction()

    setTimeout(() => router.replace('/login'), 1600)
  } catch (error) {
    handleSessionError(error, 'No se pudo enviar la solicitud')
  } finally {
    loading.value = false
  }
}

const goLater = () => {
  router.push('/dashboard')
}

const leaveSession = async () => {
  await authServices.logout()
  router.replace('/login')
}
</script>

<template>
  <div>
    <template v-if="step === 1">
      <div class="text-center">
        <h2 class="text-xl font-extrabold text-brand-ink">Únete a tu comunidad</h2>
        <p class="mt-1 text-[0.8rem] leading-snug text-brand-muted">
          Ingresa el código de invitación o escanea el QR que te compartió la administración.
        </p>
      </div>

      <q-form class="mt-5 flex flex-col" greedy @submit="validateCode">
        <div class="mb-3">
          <label
            class="mb-[0.45rem] block text-[0.86rem] font-bold text-brand-ink"
            for="community-code"
          >
            Código de invitación
          </label>
          <q-input
            id="community-code"
            v-model="form.invitation_code"
            class="auth-field"
            borderless
            color="primary"
            placeholder="Ej: AB12CD34"
            autocomplete="off"
            autocapitalize="characters"
            input-class="text-center text-[1.05rem] font-bold tracking-[0.16em] text-brand-ink uppercase placeholder:font-normal placeholder:tracking-normal placeholder:text-[#A7B0A6]"
            :rules="rules.code"
            :disable="loading"
          >
            <template v-slot:prepend>
              <q-icon name="eva-keypad-outline" class="text-[1.15rem] text-brand-muted" />
            </template>
            <template v-slot:append>
              <div v-html="iconsApp.scan" class="h-5 w-5" @click="scanQr" />
            </template>
          </q-input>
        </div>

        <q-btn
          v-if="isNative"
          type="button"
          unelevated
          no-caps
          class="mb-4 min-h-[50px] w-full rounded-[0.9rem] border-[1.5px] border-solid border-brand-border bg-white font-bold text-brand-ink hover:bg-[#FDFAF3]"
          :loading="scanning"
          :disable="loading || scanning"
          @click="scanQr"
        >
          <span class="inline-flex items-center gap-2 text-[0.9rem]">
            <q-icon name="eva-camera-outline" class="text-[1.2rem]" />
            <span>Escanear QR</span>
          </span>
        </q-btn>

        <q-btn
          type="submit"
          unelevated
          no-caps
          class="min-h-[54px] w-full rounded-[0.9rem] bg-brand-amber text-white shadow-[0_12px_24px_rgba(227,163,60,0.28)] hover:bg-brand-amber-deep"
          :loading="loading"
          :disable="loading || scanning"
        >
          <span class="text-base font-extrabold text-white">Continuar</span>
        </q-btn>

        <q-btn
          type="button"
          flat
          no-caps
          class="mt-2 min-h-[48px] w-full rounded-[0.9rem] font-bold text-brand-green hover:bg-[#FDFAF3]"
          :disable="loading || scanning"
          @click="goLater"
        >
          Hacer luego
        </q-btn>
      </q-form>

      <p class="mt-3 text-center text-[0.72rem] leading-relaxed text-brand-muted">
        Si haces clic en "Hacer luego" solo podrás ver el inicio y tu perfil hasta que te unas a una
        comunidad.
      </p>
    </template>

    <template v-else>
      <div>
        <span
          class="inline-flex items-center rounded-full bg-brand-sage/20 px-3 py-[0.28rem] text-[0.7rem] font-extrabold uppercase tracking-[0.08em] text-brand-green"
        >
          Paso final
        </span>
        <h2 class="mt-3 text-[1.35rem] font-extrabold leading-tight text-brand-ink">
          Vincula tu vivienda
        </h2>
        <p class="mt-1 text-[0.82rem] leading-snug text-brand-muted">
          Indica tu ubicación en la comunidad
        </p>

        <div
          v-if="community?.name"
          class="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 rounded-xl bg-brand-field px-3 py-2"
        >
          <q-icon name="eva-home-outline" class="text-[1.05rem] text-brand-green" />
          <span class="text-[0.8rem] font-bold text-brand-ink">{{ community.name }}</span>
          <button
            type="button"
            class="ml-auto rounded text-[0.72rem] font-bold text-brand-green underline underline-offset-2 hover:text-brand-terracotta"
            @click="backToCode"
          >
            Cambiar código
          </button>
        </div>
      </div>

      <q-form class="mt-4 flex flex-col" greedy @submit="submitHome">
        <div class="mb-3">
          <span class="mb-[0.45rem] block text-[0.86rem] font-bold text-brand-ink">
            Tipo de residente
          </span>
          <div class="grid grid-cols-2 gap-2">
            <q-btn
              v-for="tipo in residentTypes"
              :key="tipo.value"
              type="button"
              unelevated
              no-caps
              class="min-h-[46px] w-full rounded-full text-[0.92rem] font-extrabold normal-case"
              :class="
                home.tipo_residente === tipo.value
                  ? 'bg-brand-green text-white'
                  : 'border border-brand-border bg-brand-field text-brand-ink'
              "
              :disable="loading"
              @click="home.tipo_residente = tipo.value"
            >
              {{ tipo.label }}
            </q-btn>
          </div>
        </div>

        <div class="mb-3">
          <label class="mb-[0.45rem] block text-[0.86rem] font-bold text-brand-ink">
            Torre o Bloque
          </label>
          <q-select
            v-model="home.torre_bloque"
            :options="blocks"
            use-input
            input-debounce="0"
            new-value-mode="add-unique"
            class="auth-field"
            borderless
            color="primary"
            placeholder="Selecciona o escribe tu torre/bloque"
            :disable="loading"
            hide-dropdown-icon
          >
            <template v-slot:prepend>
              <q-icon name="eva-grid-outline" class="text-[1.15rem] text-brand-muted" />
            </template>
            <template v-slot:append>
              <q-icon name="eva-chevron-down-outline" class="text-[1.05rem] text-brand-muted" />
            </template>
            <template v-slot:no-option>
              <q-item>
                <q-item-section class="text-[0.78rem] text-brand-muted">
                  Escribe el nombre y presiona Enter para agregarlo
                </q-item-section>
              </q-item>
            </template>
          </q-select>
        </div>

        <div class="mb-3">
          <label
            class="mb-[0.45rem] block text-[0.86rem] font-bold text-brand-ink"
            for="home-number"
          >
            Número de casa o apto
          </label>
          <q-input
            id="home-number"
            v-model="home.numero_vivienda"
            class="auth-field"
            borderless
            color="primary"
            placeholder="Apto 4B"
            autocomplete="off"
            input-class="text-[0.95rem] text-brand-ink placeholder:text-[#A7B0A6]"
            :rules="rules.numero"
            :disable="loading"
          >
            <template v-slot:prepend>
              <q-icon name="eva-home-outline" class="text-[1.15rem] text-brand-muted" />
            </template>
          </q-input>
        </div>

        <div class="mb-4">
          <label
            class="mb-[0.45rem] block text-[0.86rem] font-bold text-brand-ink"
            for="home-phone"
          >
            Teléfono de contacto
          </label>
          <q-input
            id="home-phone"
            v-model="home.telefono_contacto"
            class="auth-field"
            borderless
            color="primary"
            type="tel"
            placeholder="0414-0000000"
            autocomplete="off"
            input-class="text-[0.95rem] text-brand-ink placeholder:text-[#A7B0A6]"
            :rules="rules.telefono"
            :disable="loading"
          >
            <template v-slot:prepend>
              <q-icon name="eva-phone-outline" class="text-[1.15rem] text-brand-muted" />
            </template>
          </q-input>
        </div>

        <q-btn
          type="submit"
          unelevated
          no-caps
          class="min-h-[54px] w-full rounded-[0.9rem] bg-brand-amber text-white shadow-[0_12px_24px_rgba(227,163,60,0.28)] hover:bg-brand-amber-deep"
          :loading="loading"
          :disable="loading"
        >
          <span class="text-base font-extrabold text-white">Solicitar acceso</span>
        </q-btn>
      </q-form>

      <p class="mt-3 text-center text-[0.72rem] leading-relaxed text-brand-muted">
        Tu solicitud será revisada por la administración de la comunidad.
      </p>
    </template>

    <p class="mt-2 text-center text-[0.78rem] text-brand-muted">
      <template v-if="step === 2">
        <button
          type="button"
          class="rounded font-bold text-brand-green underline underline-offset-2 hover:text-brand-terracotta"
          @click="goLater"
        >
          Hacer luego
        </button>
        <span class="mx-2 text-brand-border">·</span>
      </template>
      <button
        type="button"
        class="rounded font-bold text-brand-green underline underline-offset-2 hover:text-brand-terracotta"
        @click="leaveSession"
      >
        Cerrar sesión
      </button>
    </p>
  </div>
</template>
