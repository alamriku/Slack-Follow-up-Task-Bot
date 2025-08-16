<?php

namespace App\Enums;

enum ExtensionStatusEnum: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case DENIED = 'denied';
}
