<?php

namespace App\Services\Pos;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class IikoRequestRejected extends RuntimeException implements IikoAdminMessage, ShouldntReport
{
    private readonly string $adminMessageText;

    public function __construct(
        public readonly int $httpStatus,
        public readonly ?string $correlationId,
        public readonly ?string $errorCode = null,
        ?string $description = null,
    ) {
        $details = $errorCode ? ' ('.$errorCode.')' : '';
        $message = 'iikoCloud отклонил запрос: HTTP '.$httpStatus.$details.'.';
        if ($description !== null && trim($description) !== '') {
            $message .= ' '.mb_substr(trim($description), 0, 500);
        }
        $this->adminMessageText = mb_substr($message, 0, 500);
        parent::__construct('iikoCloud rejected the request: HTTP '.$httpStatus.'.');
    }

    public function adminMessage(): string
    {
        return $this->adminMessageText;
    }
}
