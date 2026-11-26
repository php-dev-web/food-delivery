<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use App\Services\Pos\PosAdapter;
use App\Services\Pos\TenantPosAdapter;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PosAdapter::class, TenantPosAdapter::class);
    }

    public function boot(): void
    {
        RateLimiter::for('auth-login', function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email')));
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(5)->by(hash('sha256', $email.'|'.$ip)),
                Limit::perMinute(30)->by('auth-login-ip:'.hash('sha256', $ip)),
            ];
        });

        RateLimiter::for('order-tracking', function (Request $request): array {
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(120)->by('order-tracking-ip:'.hash('sha256', $ip)),
                Limit::perMinute(15)->by(hash('sha256', $ip.'|'.$request->route('publicId'))),
            ];
        });

        VerifyEmail::toMailUsing(fn ($user, string $url): MailMessage => (new MailMessage)
            ->subject('Подтвердите адрес электронной почты')
            ->greeting('Здравствуйте, '.$user->name.'!')
            ->line('Подтвердите email, чтобы войти в кабинет компании. Ссылка действует 60 минут.')
            ->action('Подтвердить email', $url)
            ->line('Если вы не создавали кабинет, просто проигнорируйте это письмо.'));

        ResetPassword::toMailUsing(function ($user, string $token): MailMessage {
            $url = rtrim((string) config('services.platform.frontend_url', config('app.url')), '/').'/admin/reset-password#'.http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ]);

            return (new MailMessage)
                ->subject('Смена пароля')
                ->greeting('Здравствуйте, '.$user->name.'!')
                ->line('Мы получили запрос на смену пароля. Ссылка действует 60 минут.')
                ->action('Задать новый пароль', $url)
                ->line('Если вы не отправляли запрос, проигнорируйте это письмо.');
        });
    }
}
