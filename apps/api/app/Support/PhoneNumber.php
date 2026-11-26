<?php

namespace App\Support;

class PhoneNumber
{
    public static function digits(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        // Russian national format uses 8 as a trunk prefix; canonicalize it to +7.
        if (strlen($digits) === 11 && str_starts_with($digits, '8')) {
            return '7'.substr($digits, 1);
        }

        return $digits;
    }
}
