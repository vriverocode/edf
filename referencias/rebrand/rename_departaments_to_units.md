# Traspaso — Renombrado `departaments` → `units` (+ `Urbanismo` → `Community`)

Fecha: 2026-11-29
Rama: `rebrand`
Estado: **completado en código y BD local; verificación final y sync Android hechos**

---

## 1. Objetivo

Renombrar todo el dominio `departaments` (tabla, modelo, columnas FK, relaciones, controladores,
stores y vistas) a `units`, incluyendo:

- `departaments` → `units`
- `departament_id` → `unit_id` (11 tablas)
- `peoples_x_departments` → `unit_tenants`
- `quotas.peoples_x_departments_id` → `quotas.unit_tenant_id`
- `department_charges` → `unit_charges`
- `charge_quota.department_charge_id` → `charge_quota.unit_charge_id`
- Modelos: `Departament` → `Unit`, `PeoplesXDepartaments` → `UnitTenant`, `DepartmentCharge` → `UnitCharge`

### Decisiones tomadas con el usuario

| Decisión | Resultado |
|---|---|
| Alcance | Tabla + columnas + modelo + código interno |
| URLs públicas | **Se mantienen** (`/api/apartments`, `/api/department-charges`, `/api/departments/...`, `/last-by-department`, etc.) para no romper la app Android instalada |
| Pivote | Sí renombrado a `unit_tenants` / `unit_tenant_id` |
| `department_charges` | Sí renombrado a `unit_charges` |
| JSON | Corte limpio: solo `unit` / `unit_id` (sin alias `departament`) |

---

## 2. Estado actual

### 2.1 Base de datos (LOCAL, ya migrada)

Migración creada y ejecutada:

`database/migrations/2026_11_27_150000_rename_departaments_to_units.php`

- `up()` y `down()` probados en BD scratch (`edf_units_test`): migrar → rollback → re-migrar OK.
- Verificado: 0 columnas/tablas/índices/constraints con `departament`.
- Conteos post-migración (idénticos a antes):

| Tabla | Filas |
|---|---|
| `units` | 383 |
| `unit_tenants` | 51 |
| `unit_charges` | 1 |
| `quotas` | 1576 |
| `bookings` | 413 |

Respaldo previo al cambio:
`C:\Users\Victor\AppData\Local\Temp\opencode\edf_app_before_units.sql`

> La migración usa SQL crudo porque MariaDB 10.4 **no soporta** `RENAME INDEX` ni `RENAME COLUMN`.
> Los índices se dropean/recrean y las columnas se renombran con `CHANGE COLUMN` leyendo la
> definición desde `information_schema`.

### 2.2 Backend

Completado:

- Modelos: `app/Models/Unit.php` (`$table = 'units'`), `UnitTenant.php`, `UnitCharge.php`.
- Controladores: `UnitController.php`, `UnitChargeController.php`.
- Requests: `StoreUnitRequest.php`, `UpdateUnitRequest.php`.
- Factory: `database/factories/Api/UnitFactory.php`.
- Comando: `BackfillQuotasUnitTenant` con signature `backfill:quotas-unit-tenant`.
- Constantes: `Unit::TYPE_APARTMENT|TYPE_PARKING|TYPE_DEPOSIT|TYPE_LAUNDRY`.
- Relaciones `unit()` / `units()` / `unitTenants*()` actualizadas en todos los modelos.
- `User`: `apartaments()` → `apartments()`, `departments*()` → `unitTenants*()`,
  `airbnbDepartment()` → `airbnbTenant()`.
- Validaciones `exists:units,id` y `exists:unit_charges,id`.
- Payload batch de cuotas: `departments` → `units` (validación y controller).
- `routes/api.php`: controladores/métodos renombrados; **paths públicos intactos**.
- Blade `resources/views/bills/*` y `mails/*` actualizados.
- `tests/Feature/OnboardingFlowTest.php` actualizado a `Unit`.
- `AGENTS.md` actualizado.

### 2.3 Frontend

Completado:

- Stores: `apartment.store.js` → `unit.store.js`, `departmentCharge.store.js` → `unitCharge.store.js`
  (composable `useUnitStore` / `useUnitChargeStore`).
- Vistas:
  - `view/admin/Department/` → `view/admin/Unit/`
    (`unitList.vue`, `updateUnit.vue`, `ownerUnitInfo.vue`, `createUnit.vue`)
  - `view/admin/DepartmentCharges/` → `view/admin/UnitCharges/`
  - `view/security/Departments/` → `view/security/Units/`
- Assets: `departamentos.png` → `unidades.png`, `mi_departamento.svg` → `mi_unidad.svg`.
- Todas las claves `departament*` → `unit*`, `department*` → `unit*`.
- Textos en español: `departamento(s)` → `unidad(es)` con corrección de género
  ("una unidad", "la unidad", "Unidad no encontrada", etc.).
- `user.unit_tenants_inquilino` corregido en:
  - `view/admin/Reports/reportMonthlyPays.vue`
  - `view/client/Reserves/createReserve.vue`
- Métodos de `unit.store.js` renombrados (ya no queda ningún sufijo `Apartment`):
  `createUnit`, `getUnitById`, `getUnitByUser`, `getPaginationUnit`, `deleteUnit`,
  `updateUnit`, `getOwnersWithoutUnit`, `getUnitsByFind`. Pinia id: `'Unit'`.
  Todas las llamadas `unitStore.*` actualizadas (21 archivos).
- Variables internas `apartment*` renombradas a `unit*` en las vistas del dominio:
  `view/admin/Unit/unitList.vue`, `ownerUnitInfo.vue`, `updateUnit.vue`,
  `view/security/Units/unitsSecurityList.vue` y `components/admin/initialWaterReadingModal.vue`
  (prop `apartment` → `unit`).
- Eliminado `view/admin/Unit/createDepartment.vue` (duplicado muerto de `createUnit.vue`,
  sin referencias en rutas).
- `app/Exports/DelinquentsExport.php`: etiquetas de cabecera `DEPARTAMENTO` → `UNIDAD`.
- `npm run build` ejecutado con éxito **después** de todos los cambios (25.9 s).

### 2.4 Smoke test backend (servidor en `:8030`, token Sanctum admin)

Todos responden `200`:

```
GET /api/apartments?page=1
GET /api/apartments/byId/1
GET /api/apartments/byUser
GET /api/apartments/byFind?number=101
GET /api/apartments/byOwner/1
GET /api/department-charges
GET /api/water-readings?month=11&year=2026
GET /api/quotas?year=2026&month=11
GET /api/pays?year=2026
GET /api/visits
GET /api/bookings
GET /api/user
GET /api/departments/1/credit-balance
GET /api/departments/1/credit-transactions
GET /api/water-readings/last-by-department/1
GET /api/water-readings/departments-without-reading?month=11&year=2026
GET /api/bookings/byDepartment/1?page=1
```

`422` esperados por validación (no son fallos del rename):
- `/api/departments/credit-balance?month=11&year=2026` → "Se requiere al menos un ID de unidad"
- `/api/water-readings/previous-by-department/1` → "The month field is required."

---

## 3. Pendientes

### 3.1 Verificación final — HECHA ✅

```sh
cd /d/Documentos/Trabajos/edf

# 1. Build frontend -> OK (✓ built in 25.93s)
cd frontend && npm run build && cd ..

# 2. Pint -> passed ; php -l -> sin errores
./vendor/bin/pint --dirty
find app routes database -name '*.php' -print0 | xargs -0 -n1 php -l

# 3. Rutas -> OK
php artisan route:list > /dev/null

# 4. Barrido de nombres viejos -> solo URLs públicas y docs históricos
grep -rn "departament\|Departament" app routes resources tests frontend/src \
  --include=*.php --include=*.js --include=*.vue | head
```

Si se vuelve a tocar código, repetir 1–4 antes de commitear.

### 3.2 Sync Android — HECHO ✅

```sh
cd frontend && npx cap sync android   # Sync finished in 4.001s
```

Recordar: `frontend/dist/` está en `.gitignore`; hay que rebuild + sync antes de compilar el APK.

### 3.3 Consistencia interna `apartment` → `unit` — HECHA ✅

Ya no queda nomenclatura `apartment` en el código interno: solo quedan las **URLs públicas**
`/api/apartments/...` (intocables) y `Unit::TYPE_APARTMENT` (tipo de unidad, no el nombre antiguo).

Cambios aplicados en esta pasada:

- Backend: relación `User::apartments()` → `User::apartmentUnits()` (filtra `TYPE_APARTMENT`);
  actualizados `BookingController`, `VisitController`, `EventController`, `NoticeController`,
  `UserController`, `QuotaController`. `NoticeController` ahora emite la clave JSON `unit`.
  `UserController::show` ya no duplica `units` + `apartments` (solo `units`).
- Frontend: `view/client/Apartments/` → `view/client/Units/` y sus rutas; iconos
  `apartment`/`payApartment` → `unit`/`payUnit`; variables `apartments*` → `units*`,
  `formData.apartment` → `formData.unit` en `assignUnitModal`, `createUser`, `createFamiliar`,
  `createVisit`, `assingApartment`; `userUnits` en `createReserve`; `units` en `myUnit.vue`,
  `assignPropertyPage.vue`, `userDetail.vue`; `hasUnit` en filtros de visitas/airbnb.
- VisitController devuelve la clave `units` (antes `apartments`) para los filtros de visitas.
- `filterModal` de visitas: el prop se usa como `:unit-options` (antes `:apartment-options`,
  que no coincidía con el prop `unitOptions` y no aplicaba el filtro).
- Identificadores internos `dept*` normalizados a `unit*`: `deptOptions`, `deptId/deptIds`,
  `deptRows`, `selectedDept`, `deptSearch`, `deptFilter`, `byDept`, `deptLoading`, etc.
  Se conservan a propósito:
  - Las **rutas públicas** `/api/departments/...`, `/api/department-charges`,
    `/admin/department/...`, etc.
  - Los nombres de parámetros que son contrato con el backend: `dept_search` y el campo
    `dept_number` de reportes.
  - Las etiquetas de UI `Depto`/`depto` y las abreviaturas internas `dpt` (alias de columnas
    del Excel de residentes).

### 3.4 Revisar / decidir

- ~~`frontend/src/resources/view/admin/Unit/createDepartment.vue`~~: **eliminado** (duplicado muerto
  de `createUnit.vue`, sin referencias en rutas).
- `frontend/src/resources/view/admin/Users/assingApartment.vue`: vista legacy, no referenciada en
  rutas (la modal vigente es `components/admin/users/modal/assignUnitModal.vue`). Sus variables
  internas ya usan `unit*`; queda pendiente decidir si se elimina en otro commit.
- `.opencode/plans/*.md`: documentación histórica con nombres viejos. No actualizar salvo que se
  quiera consistencia total.
- `referencias/` contiene documentación histórica; no se tocó.

---

## 4. Rename `Urbanismo` → `Community` (RESUELTO)

Antes, `php artisan test` fallaba con:

```
SQLSTATE[42S02]: Base table or view not found: 1146 Table 'edf_app.urbanismos' doesn't exist
```

Causa: la migración `2026_11_11_000001_create_urbanismos_table.php` había sido modificada para
crear `communities` (columnas en inglés) y `users` ya tenía `community_id` / `register_status`,
pero el modelo `Urbanismo` y todo el código seguían con `urbanismos` y columnas en español.

Decisión del usuario: **completar el rename a `Community`** (no volver a `urbanismos`).

### Cambios aplicados

- Nuevo `app/Models/Community.php` (`$table = 'communities'`, columnas en inglés,
  `isActive()` = `status === 1`, `findByInvitationCode()` / `generateInvitationCode()`).
  Eliminado `app/Models/Urbanismo.php`.
- `app/Enums/RegistrationStatus.php`: casos y valores en inglés
  (`Pending='pending'`, `Active='active'`, `Quarantine='quarantine'`, `Suspended='suspended'`).
- `User`: `community_id` y `register_status` en `$fillable`/casts; relación `community()`;
  `isRegistrationActive()` usa `register_status`.
- `AuthController`: login/registro/validación/unión usan `community`, `community_id`,
  `register_status`, `invitation_code`; respuestas JSON con clave `community` (sin alias).
  Se habilitó el bloqueo de login para cuentas no activas (pendiente sin comunidad sí puede
  entrar; cuarentena/suspendido → 403).
- `OnboardingController`, `ResidentImportService`, `EnsureUserHasCommunity`,
  `ResidentWelcomeMail`, `ResidentOnboardingMail`, `SendOnboardingMagicLinkJob` y blades:
  tipos/relaciones/columnas en inglés.
- Rutas públicas: `/api/urbanismos/...` → `/api/communities/...`.
- `JoinCommunityRequest` / `ValidateCommunityCodeRequest`: `codigo_invitacion` → `invitation_code`.
- Decisión del usuario: **no persistir** torre/número de vivienda en `users` (la migración ya
  había quitado `unidad` y `torre_bloque`; la fuente de verdad es `units`). El flujo de unión
  guarda solo `community_id`, `register_status`, teléfono y rol.
- `down()` de la migración `2026_11_11_000001` corregido: `dropIfExists('communities')`.
- **No** se renombraron los archivos de migración `2026_11_11_000001_create_urbanismos_table.php` ni
  `2026_11_11_000002_add_urbanismo_fields_to_users_table.php`: ya están aplicados y la tabla
  `migrations` los referencia por nombre; renombrarlos haría que Laravel intente re-ejecutarlos.
- Frontend: `community_id` / `register_status === 'pending'` en middleware y vistas;
  `joinCommunity.vue` y `activateAccount.vue` usan `invitation_code` y `data.community.name`.
- `tests/Feature/OnboardingFlowTest.php`: actualizado a `Community`, columnas/estados en inglés,
  rutas `/api/communities/...`, autenticación en el paso de unión y sin aserciones de `unidad`.

### Verificación

```
php artisan test  →  18 passed (73 assertions)
npm run build     →  ✓ built
pint --dirty      →  passed
route:list        →  api/communities/{community}/...
```

> Nota: `users.unidad` / `users.torre_bloque` ya no existen en la BD y se eliminaron de todo el
> código. La relación residente→vivienda vive en `units.user_id`.

---

## 5. Cómo revertir

```sh
# 1. Rollback de la migración (restaura departaments/peoples_x_departments/department_charges)
php artisan migrate:rollback --step=1

# 2. Revertir código
git checkout -- app routes resources database tests frontend/src AGENTS.md
# o restaurar el respaldo SQL completo:
# mysql -h 127.0.0.1 -u root edf_app < C:/Users/Victor/AppData/Local/Temp/opencode/edf_app_before_units.sql
```

> Si se restaura el dump, borrar antes las tablas nuevas que no existían en el dump:
> `units`, `unit_tenants`, `unit_charges`, `community_access_requests`.

---

## 6. Mapa de nombres

| Antes | Después |
|---|---|
| `departaments` | `units` |
| `departament_id` | `unit_id` |
| `peoples_x_departments` | `unit_tenants` |
| `peoples_x_departments_id` | `unit_tenant_id` |
| `department_charges` | `unit_charges` |
| `department_charge_id` | `unit_charge_id` |
| `Departament` | `Unit` |
| `PeoplesXDepartaments` | `UnitTenant` |
| `DepartmentCharge` | `UnitCharge` |
| `DepartamentController` | `UnitController` |
| `DepartmentChargeController` | `UnitChargeController` |
| `apartment.store.js` | `unit.store.js` |
| `departmentCharge.store.js` | `unitCharge.store.js` |
| `TYPE_DEPARTAMENTO` | `TYPE_APARTMENT` |
| `TYPE_ESTACIONAMIENTO` | `TYPE_PARKING` |
| `TYPE_DEPOSITO` | `TYPE_DEPOSIT` |
| `TYPE_LAV` | `TYPE_LAUNDRY` |
| `idApartament` (payload) | `unitId` |
| `departments` (payload batch cuotas) | `units` |
| `urbanismos` | `communities` |
| `Urbanismo` | `Community` |
| `users.urbanismo_id` | `users.community_id` |
| `users.estado_registro` | `users.register_status` |
| `nombre` (comunidad) | `name` |
| `codigo_invitacion` | `invitation_code` |
| `activo` (comunidad) | `status` (=1 activa) |
| `/api/urbanismos/{id}/...` | `/api/communities/{id}/...` |
| `departments_inquilino` (JSON) | `unit_tenants_inquilino` |

### URLs que NO cambian (por compatibilidad)

```
/api/apartments/*
/api/department-charges/*
/api/departments/{id}/credit-*
/api/security/departments/*
/api/water-readings/last-by-department/*
/api/water-readings/previous-by-department/*
/api/water-readings/departments-without-reading
/api/bookings/byDepartment/{id}
/api/users/without-apartment
/admin/department/*
/admin/department-charges/*
/client/department/*
/security/departments/list
```

---

## 7. Archivos clave

- Migración: `database/migrations/2026_11_27_150000_rename_departaments_to_units.php`
- Modelo: `app/Models/Unit.php`
- Controlador: `app/Http/Controllers/Api/UnitController.php`
- Rutas: `routes/api.php`
- Store: `frontend/src/resources/services/store/unit.store.js`
- Vistas admin: `frontend/src/resources/view/admin/Unit/`
- Vistas cargos: `frontend/src/resources/view/admin/UnitCharges/`
- Vistas seguridad: `frontend/src/resources/view/security/Units/`
