<?php

namespace App\Services\Pos;

class IikoErrorMessage
{
    /** Normalize documented iiko error shapes to short, readable text. */
    public static function from(array $payload): ?string
    {
        foreach ([
            'errorReason',
            'exception.message',
            'exception.description',
            'exception',
            'errorDescription',
            'message',
            'description',
            'errorInfo.message',
            'errorInfo.description',
            'errorInfo.errorDescription',
            'error',
        ] as $path) {
            $value = data_get($payload, $path);
            if (is_array($value)) {
                foreach (['message', 'description', 'errorReason', 'text'] as $key) {
                    if (is_string($value[$key] ?? null) && trim($value[$key]) !== '') {
                        return mb_substr(trim($value[$key]), 0, 500);
                    }
                }

                continue;
            }
            if (is_string($value) && trim($value) !== '') {
                return mb_substr(trim($value), 0, 500);
            }
        }

        return null;
    }
}
