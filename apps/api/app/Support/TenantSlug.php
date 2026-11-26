<?php

namespace App\Support;

class TenantSlug
{
    public const PATTERN = '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    public const RESERVED = ['admin', 'api', 'www', 'platform', 'mail', 'ftp', 'localhost'];

    public static function normalize(string $slug): string
    {
        return mb_strtolower(trim($slug));
    }
}
