<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Notifications\TenantInvitationNotification;
use App\Services\PlatformIntegrationConfiguration;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class TenantTeamController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');

        return response()->json([
            'members' => $tenant->users()->orderBy('name')->get(['users.id', 'users.name', 'users.email'])->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->pivot->role,
            ]),
            'invitations' => $tenant->invitations()->whereNull('accepted_at')->where('expires_at', '>', now())
                ->latest()->get(['id', 'email', 'role', 'expires_at', 'created_at']),
        ]);
    }

    public function invite(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $currentRole = $request->attributes->get('tenantRole');
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'string', Rule::in($currentRole === 'owner' ? ['admin', 'operator'] : ['operator'])],
        ]);
        $email = mb_strtolower($data['email']);
        $plainToken = Str::random(64);
        $invitation = DB::transaction(function () use ($tenant, $request, $email, $data, $plainToken): TenantInvitation {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            if ($lockedTenant->users()->where('email', $email)->exists()) {
                throw ValidationException::withMessages(['email' => 'Этот сотрудник уже состоит в компании.']);
            }
            if ($lockedTenant->invitations()->where('email', $email)->whereNull('accepted_at')->where('expires_at', '>', now())->exists()) {
                throw ValidationException::withMessages(['email' => 'Для этого адреса уже есть активное приглашение.']);
            }

            return $lockedTenant->invitations()->create([
                'invited_by_user_id' => $request->user()->id,
                'email' => $email,
                'role' => $data['role'],
                'token_hash' => hash('sha256', $plainToken),
                'expires_at' => now()->addDays(7),
            ]);
        });

        $emailDelivery = 'not_configured';
        if (app(PlatformIntegrationConfiguration::class)->mailIsConfigured()) {
            try {
                $invitationUrl = rtrim((string) config('services.platform.frontend_url', config('app.url')), '/')
                    .'/admin/accept-invite#'.$plainToken;
                Notification::route('mail', $email)->notify(new TenantInvitationNotification(
                    tenantName: $tenant->storefront_name ?: $tenant->name,
                    role: $invitation->role,
                    invitationUrl: $invitationUrl,
                    expiresAt: $invitation->expires_at->timezone(config('app.timezone'))->format('d.m.Y H:i T'),
                ));
                $emailDelivery = 'sent';
            } catch (Throwable $exception) {
                Log::warning('Tenant invitation notification failed.', [
                    'tenant_id' => $tenant->id,
                    'invitation_id' => $invitation->id,
                    'exception_type' => $exception::class,
                ]);
                $emailDelivery = 'failed';
            }
        }

        return response()->json([
            'invitation' => ['id' => $invitation->id, 'email' => $invitation->email, 'role' => $invitation->role, 'expires_at' => $invitation->expires_at->toISOString()],
            'token' => $plainToken,
            'email_delivery' => $emailDelivery,
        ], 201);
    }

    public function revokeInvitation(Request $request, string $tenantSlug, string $invitationId): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $result = DB::transaction(function () use ($tenant, $request, $invitationId): string {
            // Match accept(): lock the invitation before touching tenant state.
            $invitation = $tenant->invitations()->whereKey($invitationId)->whereNull('accepted_at')->lockForUpdate()->first();
            if (!$invitation) {
                return 'unavailable';
            }
            if ($request->attributes->get('tenantRole') !== 'owner' && $invitation->role !== 'operator') {
                return 'forbidden';
            }
            $invitation->delete();

            return 'revoked';
        });

        if ($result === 'forbidden') {
            return response()->json(['message' => 'Только владелец может отозвать приглашение администратора.'], 403);
        }
        if ($result !== 'revoked') {
            abort(404);
        }

        return response()->json([], 204);
    }

    public function removeMember(Request $request, string $tenantSlug, string $userId): JsonResponse
    {
        $tenant = $request->attributes->get('currentTenant');
        $currentRole = $request->attributes->get('tenantRole');
        $result = DB::transaction(function () use ($tenant, $userId, $request, $currentRole): string {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $member = $lockedTenant->users()->whereKey($userId)->lockForUpdate()->firstOrFail();
            if ($member->pivot->role === 'owner' || $member->id === $request->user()->id) {
                throw ValidationException::withMessages(['member' => 'Нельзя удалить владельца или собственную учётную запись.']);
            }
            if ($currentRole !== 'owner' && $member->pivot->role !== 'operator') {
                return 'forbidden';
            }
            $lockedTenant->users()->detach($member->id);

            return 'removed';
        });

        if ($result === 'forbidden') {
            return response()->json(['message' => 'Только владелец может управлять администраторами.'], 403);
        }

        return response()->json([], 204);
    }

    public function updateMemberRole(Request $request, string $tenantSlug, string $userId): JsonResponse
    {
        if ($request->attributes->get('tenantRole') !== 'owner') {
            return response()->json(['message' => 'Только владелец может менять роли сотрудников.'], 403);
        }

        $data = $request->validate([
            'role' => ['required', 'string', Rule::in(['admin', 'operator'])],
        ]);
        $tenant = $request->attributes->get('currentTenant');
        $member = DB::transaction(function () use ($tenant, $request, $userId, $data): User {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $member = $lockedTenant->users()->whereKey($userId)->lockForUpdate()->firstOrFail();
            if ($member->pivot->role === 'owner' || $member->id === $request->user()->id) {
                throw ValidationException::withMessages(['role' => 'Нельзя менять роль владельца или собственной учётной записи.']);
            }

            if ($member->pivot->role !== $data['role']) {
                $lockedTenant->users()->updateExistingPivot($member->id, ['role' => $data['role']]);
            }

            return $member;
        });

        return response()->json([
            'member' => ['id' => $member->id, 'role' => $data['role']],
        ]);
    }

    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'name' => ['nullable', 'string', 'max:160'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $user = DB::transaction(function () use ($data): User {
            $invitation = TenantInvitation::query()
                ->where('token_hash', hash('sha256', $data['token']))
                ->lockForUpdate()
                ->first();
            if (!$invitation || $invitation->accepted_at || $invitation->expires_at->isPast()) {
                throw ValidationException::withMessages(['token' => 'Приглашение недействительно или срок его действия истёк.']);
            }
            $tenant = Tenant::query()->with('subscription')->whereKey($invitation->tenant_id)->lockForUpdate()->firstOrFail();
            if (!$tenant->hasPlatformAccess()) {
                throw ValidationException::withMessages(['token' => 'Доступ компании не активен. Обратитесь к администратору платформы.']);
            }

            $user = User::query()->where('email', $invitation->email)->first();
            if ($user && !Hash::check($data['password'], $user->password)) {
                throw ValidationException::withMessages(['password' => 'Для этого email уже есть аккаунт. Введите его текущий пароль.']);
            }
            if (!$user) {
                if (blank($data['name'] ?? null)) {
                    throw ValidationException::withMessages(['name' => 'Укажите имя для нового аккаунта.']);
                }
                if (mb_strlen($data['password']) < 12) {
                    throw ValidationException::withMessages(['password' => 'Пароль нового аккаунта должен содержать не менее 12 символов.']);
                }
                $user = User::query()->create([
                    'name' => $data['name'],
                    'email' => $invitation->email,
                    'password' => $data['password'],
                ]);
            }
            if ($tenant->users()->whereKey($user->id)->exists()) {
                throw ValidationException::withMessages(['token' => 'Эта учётная запись уже подключена к компании.']);
            }
            $tenant->users()->attach($user->id, ['role' => $invitation->role]);
            $invitation->update(['accepted_at' => now()]);

            return $user;
        });

        return response()->json(['message' => 'Приглашение принято. Теперь можно войти.', 'email' => $user->email], 201);
    }
}
