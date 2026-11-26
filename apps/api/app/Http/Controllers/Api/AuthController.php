<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Tenant;
use App\Support\TenantSlug;
use App\Services\PlatformTrialConfiguration;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public function register(Request $request, PlatformTrialConfiguration $trialConfiguration): JsonResponse
    {
        $this->normalizeEmailInput($request);
        $slug = $request->input('slug');
        if (is_string($slug)) {
            $request->merge(['slug' => TenantSlug::normalize($slug)]);
        }
        $data = $request->validate([
            'owner_name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'max:255', 'confirmed'],
            'company_name' => ['required', 'string', 'max:160'],
            'slug' => ['required', 'string', 'min:2', 'max:63', Rule::regex(TenantSlug::PATTERN), 'unique:tenants,slug', Rule::notIn(TenantSlug::RESERVED)],
        ], ['slug.not_in' => 'Этот адрес зарезервирован платформой. Выберите другой.']);

        try {
            $trialSubscription = $trialConfiguration->subscriptionAttributes();
            $tenant = DB::transaction(function () use ($data, $trialSubscription): Tenant {
                $user = User::query()->create([
                    'name' => $data['owner_name'],
                    'email' => $data['email'],
                    'password' => $data['password'],
                    'email_verification_required' => true,
                ]);
                $tenant = Tenant::query()->create([
                    'name' => $data['company_name'],
                    'slug' => $data['slug'],
                    'is_active' => true,
                    'storefront_name' => $data['company_name'],
                    'tagline' => 'Свежая еда с доставкой',
                    'hero_title' => 'Закажите любимые блюда',
                    'hero_description' => 'Выберите блюда из меню и оформите заказ онлайн.',
                    'delivery_min_minutes' => 35,
                    'delivery_max_minutes' => 55,
                    'free_delivery_minimum' => 1500,
                    'opening_hours' => 'Ежедневно, 11:00–23:00',
                    'about_title' => 'Еда, которая собирает вместе',
                    'about_text' => 'Расскажите гостям о вашей кухне, команде и том, что делает вашу доставку особенной.',
                    'pos_adapter' => 'fake',
                ]);
                $tenant->update([
                    'mobile_app_id' => 'com.eda.company'.$tenant->id,
                    'mobile_app_name' => mb_substr($data['company_name'], 0, 80),
                ]);
                $tenant->subscription()->create($trialSubscription);
                $tenant->users()->attach($user->id, ['role' => 'owner']);

                return $tenant;
            });
        } catch (QueryException $exception) {
            try {
                if (User::query()->where('email', $data['email'])->exists()) {
                    throw ValidationException::withMessages(['email' => 'Этот email уже зарегистрирован.']);
                }
                if (Tenant::query()->where('slug', $data['slug'])->exists()) {
                    throw ValidationException::withMessages(['slug' => 'Этот адрес компании уже занят.']);
                }
            } catch (QueryException) {
                throw $exception;
            }

            throw $exception;
        }

        $verificationEmailStatus = $this->sendVerificationEmail($tenant->users()->firstOrFail());

        return response()->json([
            'message' => 'Кабинет создан. Подтвердите email, чтобы войти.',
            'company' => ['name' => $tenant->name, 'slug' => $tenant->slug],
            'trial_ends_on' => $tenant->subscription()->value('ends_on'),
            'verification_email_sent' => $verificationEmailStatus === 'sent',
            'verification_email_status' => $verificationEmailStatus,
        ], 201);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $this->normalizeEmailInput($request);
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $user = User::query()->where('email', $data['email'])->first();
        if ($user?->email_verification_required && !$user->hasVerifiedEmail()) {
            $this->sendVerificationEmail($user);
        }

        return response()->json(['message' => 'Если для этого адреса требуется подтверждение, запрос на отправку обработан. Проверьте почту; если письма нет, обратитесь к администратору.']);
    }

    public function verifyEmail(Request $request, string $id, string $hash): JsonResponse|\Illuminate\Http\RedirectResponse
    {
        $frontend = rtrim((string) config('services.platform.frontend_url', config('app.url')), '/');
        if (!URL::hasValidSignature($request)) {
            return redirect()->away($frontend.'/admin/login?verification=invalid');
        }

        $user = User::query()->find($id);
        if (!$user || !$user->email_verification_required || !hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return redirect()->away($frontend.'/admin/login?verification=invalid');
        }
        if (!$user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect()->away($frontend.'/admin/login?verified=1');
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $this->normalizeEmailInput($request);
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        try {
            Password::sendResetLink(['email' => $data['email']]);
        } catch (Throwable $exception) {
            Log::warning('Password reset notification failed.', [
                'exception_type' => $exception::class,
            ]);
        }

        return response()->json(['message' => 'Если аккаунт существует, запрос на восстановление пароля обработан. Проверьте почту; если письма нет, обратитесь к администратору.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $this->normalizeEmailInput($request);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:12', 'max:255', 'confirmed'],
        ]);
        $status = Password::reset(
            ['email' => $data['email'], 'token' => $data['token'], 'password' => $data['password'], 'password_confirmation' => $data['password_confirmation']],
            function (User $user, string $password): void {
                $user->forceFill(['password' => $password])->save();
                $user->apiTokens()->delete();
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Ссылка недействительна или срок её действия истёк. Запросите новую.'], 422);
        }

        return response()->json(['message' => 'Пароль изменён. Войдите с новым паролем.']);
    }

    public function token(Request $request): JsonResponse
    {
        $this->normalizeEmailInput($request);

        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:80'],
        ]);

        $user = User::query()->where('email', $credentials['email'])->first();
        if (!$user || !Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'Неверный email или пароль.'], 422);
        }
        if ($user->email_verification_required && !$user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Подтвердите email по ссылке из письма перед входом.', 'code' => 'email_not_verified'], 403);
        }

        $plainTextToken = Str::random(64);
        $expiresAt = now()->addDays(30);
        $user->apiTokens()->create([
            'name' => $credentials['device_name'] ?? 'api',
            'token_hash' => hash('sha256', $plainTextToken),
            'expires_at' => $expiresAt,
        ]);

        return response()->json([
            'token' => $plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toISOString(),
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_platform_admin' => $user->is_platform_admin,
                'companies' => $user->tenants()->get(['tenants.id', 'tenants.name', 'tenants.slug'])->map(fn ($tenant) => [
                    'id' => $tenant->id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'role' => $tenant->pivot->role,
                ]),
            ],
        ]);
    }

    public function revoke(Request $request): JsonResponse
    {
        $hash = hash('sha256', (string) $request->bearerToken());
        $request->user()->apiTokens()->where('token_hash', $hash)->delete();

        return response()->json(['message' => 'Токен отозван.']);
    }

    private function sendVerificationEmail(User $user): string
    {
        try {
            $user->sendEmailVerificationNotification();

            return match (config('mail.default')) {
                'log' => 'logged',
                'array' => 'not_delivered',
                default => 'sent',
            };
        } catch (Throwable $exception) {
            Log::warning('Email verification notification failed.', [
                'user_id' => $user->id,
                'exception_type' => $exception::class,
            ]);

            return 'failed';
        }
    }

    private function normalizeEmailInput(Request $request): void
    {
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }
    }
}
