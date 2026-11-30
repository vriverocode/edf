<?php

declare(strict_types=1);

namespace App\Enums;

enum RegistrationStatus: string
{
    case Pending = 'pending';

    case Active = 'active';

    case Quarantine = 'quarantine';

    case Suspended = 'suspended';
}
