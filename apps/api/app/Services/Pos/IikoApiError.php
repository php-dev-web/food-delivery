<?php

namespace App\Services\Pos;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * An iiko API error can contain an echoed customer address or phone.
 * The full message is kept for the tenant order record, while log callers
 * record only the structured status, code, and correlation ID.
 */
class IikoApiError extends RuntimeException implements IikoAdminMessage, ShouldntReport
{
    private readonly string $adminMessageText;

    public function __construct(
        public readonly int $httpStatus,
        public readonly ?string $errorCode = null,
        public readonly ?string $correlationId = null,
        ?string $description = null,
    ) {
        $details = $errorCode ? ' ('.$errorCode.')' : '';
        if ($description !== null && trim($description) !== '') {
            $details .= ' '.mb_substr(trim($description), 0, 400);
        }
        if ($correlationId !== null && trim($correlationId) !== '') {
            $details .= ' correlationId '.trim($correlationId);
        }

        $this->adminMessageText = mb_substr('iikoCloud request failed: HTTP '.$httpStatus.$details.'.', 0, 500);
        parent::__construct('iikoCloud request failed: HTTP '.$httpStatus.'.');
    }

    public function adminMessage(): string
    {
        return $this->adminMessageText;
    }
}
