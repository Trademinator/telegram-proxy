<?php

declare(strict_types=1);

namespace App\Storage;

use RuntimeException;

final class StorageUnavailable extends RuntimeException
{
    public function __construct()
    {
        // Never chain a database/Redis exception: it may contain bindings or a DSN.
        parent::__construct('Proxy storage unavailable.');
    }
}
