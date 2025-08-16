<?php

namespace App\Enums;

enum SlackCallbackIdEnum: string
{
    case TASK_ASSIGNMENT = 'task_assignment';
    case RESCHEDULE_TASK = 'reschedule_task';
    case HELP_REQUEST = 'help_request';
    case EXTENSION_REQUEST = 'extension_request';
    case EXTENSION_APPROVAL = 'extension_approval';
    case TASK_ASSIGNMENT_FROM_MESSAGE = 'task_assignment_from_message';
    // NEW: Message shortcut callback
    case CREATE_FOLLOWUP_FROM_MESSAGE = 'create_followup_from_message';
}
