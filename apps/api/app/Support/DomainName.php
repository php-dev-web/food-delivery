<?php

namespace App\Support;

class DomainName
{
    public static function toAscii(string $domain): ?string
    {
        $domain = trim($domain);
        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }
        if ($domain === '') {
            return null;
        }

        $info = [];
        $ascii = idn_to_ascii(
            $domain,
            IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ,
            INTL_IDNA_VARIANT_UTS46,
            $info,
        );

        if (!is_string($ascii) || $ascii === '' || ($info['errors'] ?? 0) !== 0) {
            return null;
        }

        $ascii = strtolower($ascii);
        $pattern = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/';

        return preg_match($pattern, $ascii) === 1 ? $ascii : null;
    }
}
