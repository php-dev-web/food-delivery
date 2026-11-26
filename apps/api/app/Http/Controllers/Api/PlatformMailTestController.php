<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PlatformIntegrationConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class PlatformMailTestController extends Controller
{
    public function __invoke(Request $request, PlatformIntegrationConfiguration $configuration): JsonResponse
    {
        if (!$configuration->mailIsConfigured()) {
            return response()->json(['message' => 'Сначала настройте SMTP в окружении API и обновите конфигурационный кэш.'], 503);
        }

        $user = $request->user();

        try {
            Mail::raw('Проверочное письмо подтверждает, что почтовый транспорт платформы принимает сообщения.', function ($message) use ($user): void {
                $message->to($user->email)->subject('Проверка почты платформы');
            });
        } catch (Throwable $exception) {
            Log::warning('Platform SMTP test email failed.', [
                'user_id' => $user->id,
                'exception_type' => $exception::class,
            ]);

            return response()->json(['message' => 'SMTP не принял тестовое письмо. Проверьте настройки почты и журнал API.'], 503);
        }

        return response()->json(['message' => 'Тестовое письмо отправлено на адрес вашей учётной записи.']);
    }
}
