<?php

namespace App\Enums;

enum TaskStatusEnum: string
{
    case PENDING = 'pending';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';
    case NEED_HELP = 'need_help';
    case EXTENSION_REQUESTED = 'extension_requested';
    case CANCELLED = 'cancelled';
}
