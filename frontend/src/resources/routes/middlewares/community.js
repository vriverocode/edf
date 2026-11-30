import ApiService from '@/services/axios'
import { useAuthStore } from '@/services/store/auth.services'

// Rutas permitidas mientras el usuario completa su comunidad. Se incluye el
// perfil completo (menú, datos personales y cuentas bancarias).
const ALLOWED_WITHOUT_COMMUNITY = [
  '/dashboard',
  '/profile/menu',
  '/client/profile/edit',
  '/client/account-bank',
  '/register/comunidad',
]

const PUBLIC_PATHS = new Set([
  '/',
  '/login',
  '/register',
  '/forgot-password',
  '/reset-password',
  '/activar-cuenta',
])

const matchesAllowedPath = (path) =>
  ALLOWED_WITHOUT_COMMUNITY.some(
    (base) => path === base || path.startsWith(`${base}/`)
  )

export default async function community(to, _from, next) {
  // Las rutas públicas las resuelven los middlewares auth/guest.
  if (PUBLIC_PATHS.has(to.path)) {
    return next()
  }

  if (!ApiService.getToken()) {
    return next()
  }

  const authStore = useAuthStore()

  if (!authStore.user?.id) {
    try {
      await authStore.currentUser()
    } catch (error) {
      // Sesión inválida: el middleware auth redirige al login.
      return next()
    }
  }

  const user = authStore.user
  const needsCommunity =
    user?.community_id == null && user?.register_status === 'pending'

  if (!needsCommunity) {
    // Quien ya tiene comunidad no debe volver al paso de unirse.
    if (to.path === '/register/comunidad') {
      return next('/dashboard')
    }

    return next()
  }

  if (matchesAllowedPath(to.path)) {
    return next()
  }

  return next('/register/comunidad')
}
