<?php

namespace PSFS\base\types\helpers;

/** Deployment choice only. Both non-legacy profiles are observational in 4.1. */
enum SecurityProfile: string
{
    case Legacy = 'legacy';
    case Audit = 'audit';
    case Production = 'production';

    public static function current(): self
    {
        return self::tryFrom(trim((string)getenv('PSFS_SECURITY_PROFILE'))) ?? self::Legacy;
    }
}
