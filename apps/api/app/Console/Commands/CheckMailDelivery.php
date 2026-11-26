<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class CheckMailDelivery extends Command
{
    protected $signature = 'mail:check {recipient : Address that should receive the diagnostic message}';

    protected $description = 'Send one diagnostic message through the configured SMTP transport';

    public function handle(): int
    {
        $recipient = trim((string) $this->argument('recipient'));
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Укажите корректный email получателя.');

            return self::INVALID;
        }

        if (config('mail.default') !== 'smtp') {
            $this->error('Команда отправляет только через SMTP. Установите MAIL_MAILER=smtp и повторите.');

            return self::FAILURE;
        }

        $smtp = config('mail.mailers.smtp', []);
        $fromAddress = strtolower((string) config('mail.from.address'));
        $fromDomain = substr(strrchr($fromAddress, '@') ?: '', 1);
        $port = (int) ($smtp['port'] ?? 0);
        $timeout = (float) ($smtp['timeout'] ?? 0);
        $scheme = $smtp['scheme'] ?? null;
        if (
            blank($smtp['host'] ?? null)
            || $port < 1
            || $port > 65535
            || $timeout <= 0
            || $timeout > 120
            || (!blank($scheme) && !in_array($scheme, ['smtp', 'smtps'], true))
            || filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false
            || in_array($fromDomain, ['example.com', 'example.net', 'example.org', 'example.test', 'localhost'], true)
        ) {
            $this->error('SMTP host, port или MAIL_FROM_ADDRESS настроены некорректно. Проверьте окружение и config cache.');

            return self::FAILURE;
        }

        try {
            Mail::raw(
                'Диагностическое письмо платформы доставки. Если вы получили это сообщение, почта дошла до вашего ящика.',
                function (Message $message) use ($recipient): void {
                    $message->to($recipient)->subject('Проверка доставки почты');
                },
            );
        } catch (Throwable $exception) {
            Log::warning('Platform SMTP delivery check failed', ['exception_class' => $exception::class]);
            $this->error('SMTP не принял письмо. Проверьте конфигурацию, config cache и журнал приложения.');

            return self::FAILURE;
        }

        $this->info('SMTP принял диагностическое письмо. Проверьте входящие и папку «Спам» у получателя.');

        return self::SUCCESS;
    }
}
