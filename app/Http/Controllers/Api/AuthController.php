<?php

namespace App\Http\Controllers\Api;

use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\JoinCommunityRequest;
use App\Http\Requests\Auth\RegisterResidentRequest;
use App\Http\Requests\Auth\ValidateCommunityCodeRequest;
use App\Mail\ResetPasswordMail;
use App\Models\Community;
use App\Models\Rol;
use App\Models\Unit;
use App\Models\User;
use App\Services\UsernameGenerator;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function login()
    {
        request()->validate([
            'username' => 'required|string',
            'password' => 'required',
        ]);

        $login = trim((string) request()->username);

        $user = User::where('username', $login)->first()
            ?? User::where('email', $login)->first();
        if (! $user || ! Hash::check(request()->password, $user->password)) {
            return $this->returnFail(505, 'Credenciales no validas');
        }
        if ($user->status == 3) {
            return $this->returnFail(505, 'Usuario Inactivo');
        }

        if ($user->register_status !== RegistrationStatus::Active) {
            // Un usuario registrado que aún no elige comunidad puede iniciar
            // sesión: el frontend lo lleva a completar ese paso y, mientras
            // tanto, solo puede acceder a inicio, perfil y unirse a comunidad.
            $canJoinCommunity = $user->community_id === null
                && $user->register_status === RegistrationStatus::Pending;

            if (! $canJoinCommunity) {
                return $this->returnFail(403, match ($user->register_status) {
                    RegistrationStatus::Pending => 'Debes activar tu cuenta desde el enlace enviado a tu correo.',
                    RegistrationStatus::Quarantine => 'Tu registro está pendiente de aprobación por la administración.',
                    RegistrationStatus::Suspended => 'Tu cuenta está suspendida.',
                    default => 'Cuenta no habilitada.',
                });
            }
        }

        if ($user->community !== null && ! $user->community->isActive()) {
            return $this->returnFail(403, 'La comunidad se encuentra inactiva.');
        }

        return $this->returnSuccess(
            200,
            ['token' => $user->createToken(request()->userAgent())->plainTextToken]
        );
    }

    public function register(RegisterResidentRequest $request): JsonResponse
    {
        $email = $request->string('email')->toString();
        $password = $request->string('password')->toString();

        $existing = User::withTrashed()->where('email', $email)->first();

        if ($existing) {
            $canResume = ! $existing->trashed()
                && $existing->community_id === null
                && $existing->register_status === RegistrationStatus::Pending
                && Hash::check($password, $existing->password);

            if (! $canResume) {
                return $this->returnFail(422, 'El correo ya está registrado.');
            }

            $user = $existing;
        } else {
            $user = DB::transaction(function () use ($request, $email) {
                return User::create([
                    'name' => $request->string('nombre')->toString(),
                    'email' => $email,
                    'username' => UsernameGenerator::fromEmail($email),
                    'password' => $request->string('password')->toString(),
                    'rol_id' => Rol::PROPIETARIO,
                    'register_status' => RegistrationStatus::Pending,
                    'status' => 4,
                ]);
            });
        }

        $plainToken = $this->issueRegistrationToken($user);

        return $this->returnSuccess(201, [
            'message' => 'Cuenta creada. Ahora ingresa el código de tu comunidad.',
            // La cuenta queda autenticada para completar el paso de comunidad.
            'token' => $user->createToken($request->userAgent() ?? 'registration')->plainTextToken,
            'registration_token' => $plainToken,
            'expires_at' => now()->addDay()->toIso8601String(),
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
        ]);
    }

    public function validateCommunityCode(ValidateCommunityCodeRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return $this->returnFail(401, 'Debes iniciar sesión para unirte a una comunidad.');
        }

        if ($user->community_id !== null || $user->register_status !== RegistrationStatus::Pending) {
            return $this->returnFail(422, 'Tu cuenta ya tiene una comunidad asignada.');
        }

        $community = Community::findByInvitationCode($request->string('invitation_code')->toString());

        if (! $community || ! $community->isActive()) {
            return $this->returnFail(422, 'Código de invitación inválido o comunidad inactiva.');
        }

        return $this->returnSuccess(200, [
            'community' => $community->only(['id', 'name', 'logo_url']),
            'blocks' => $this->blocksForCommunity($community),
        ]);
    }

    public function joinCommunity(JoinCommunityRequest $request): JsonResponse
    {
        $outcome = DB::transaction(function () use ($request) {
            // Se relee el usuario para no arrastrar atributos calculados que
            // agrega /api/user al modelo en memoria.
            $user = $request->user()?->fresh();

            if (! $user) {
                return ['status' => 401, 'error' => 'Debes iniciar sesión para unirte a una comunidad.'];
            }

            if ($user->community_id !== null || $user->register_status !== RegistrationStatus::Pending) {
                return ['status' => 422, 'error' => 'Tu cuenta ya tiene una comunidad asignada.'];
            }

            $community = Community::findByInvitationCode($request->string('invitation_code')->toString());

            if (! $community || ! $community->isActive()) {
                return ['status' => 422, 'error' => 'Código de invitación inválido o comunidad inactiva.'];
            }

            $esInquilino = $request->string('tipo_residente')->toString() === 'inquilino';

            $user->forceFill([
                'community_id' => $community->id,
                'phone' => $request->string('telefono_contacto')->toString(),
                'rol_id' => $esInquilino ? Rol::INQUILINO : Rol::PROPIETARIO,
                'register_status' => RegistrationStatus::Quarantine,
            ])->save();

            // La cuenta queda pendiente de aprobación por la administración:
            // se cierra la sesión para que no acceda hasta ser aprobada.
            $user->tokens()->delete();
            $user->activationTokens()->where('purpose', 'registration')->delete();

            return ['community' => $community];
        });

        if (isset($outcome['error'])) {
            return $this->returnFail($outcome['status'], $outcome['error']);
        }

        return $this->returnSuccess(200, [
            'message' => 'Solicitud enviada. Tu acceso queda pendiente de aprobación por la administración.',
            'register_status' => RegistrationStatus::Quarantine->value,
            'community' => $outcome['community']->only(['id', 'name']),
        ]);
    }

    /**
     * Torres o bloques conocidos de la comunidad (unidades ya registradas por
     * sus propietarios). El formulario permite escribir uno nuevo si aún no
     * existe.
     *
     * @return list<string>
     */
    private function blocksForCommunity(Community $community): array
    {
        return Unit::query()
            ->where('type', Unit::TYPE_APARTMENT)
            ->whereNotNull('block')
            ->where('block', '<>', '')
            ->whereHas('owner', fn ($query) => $query->where('community_id', $community->id))
            ->distinct()
            ->orderBy('block')
            ->pluck('block')
            ->all();
    }

    private function issueRegistrationToken(User $user): string
    {
        $user->activationTokens()->where('purpose', 'registration')->delete();

        $plainToken = Str::random(64);

        $user->activationTokens()->create([
            'purpose' => 'registration',
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addDay(),
        ]);

        return $plainToken;
    }

    public function logout()
    {
        auth()->user()->tokens()->delete();

        return $this->returnSuccess(200, 'Sesión cerrada');
    }

    public function forgotPassword(): JsonResponse
    {
        request()->validate([
            'email' => 'required|email',
        ]);

        $email = request()->email;

        $user = User::where('email', $email)->first();

        if (! $user) {
            return $this->returnSuccess(400, [
                'message' => 'Correo no registrado.',
            ]);
        }

        DB::table('password_reset_tokens')
            ->where('email', $email)
            ->delete();

        $token = Str::random(64);

        DB::table('password_reset_tokens')->insert([
            'email' => $email,
            'token' => $token,
            'created_at' => now(),
        ]);

        try {
            Mail::to($user->email)->send(new ResetPasswordMail($user, $token));
        } catch (Exception $e) {
            return $this->returnFail(500, $e->getMessage());
        }

        return $this->returnSuccess(200, [
            'message' => 'Correo enviado, recibirás un enlace para restablecer tu contraseña.',
        ]);
    }
}
