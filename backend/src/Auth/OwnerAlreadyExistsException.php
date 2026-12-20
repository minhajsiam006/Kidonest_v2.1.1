<?php
declare(strict_types=1);

namespace Kidonest\Auth;

use RuntimeException;

final class OwnerAlreadyExistsException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('An Owner account already exists.');
    }
}
