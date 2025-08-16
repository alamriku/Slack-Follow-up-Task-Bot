<?php

namespace App\Enums;

enum SlackBlockIdEnum: string
{
    // Task Assignment Modal Blocks
    case ASSIGNEE_SELECT = 'assignee_select';
    case TASK_TITLE = 'task_title';
    case TASK_DESCRIPTION = 'task_description';
    case DUE_DATE = 'due_date';
    case FOLLOWUP_INTERVAL = 'followup_interval';
    case PRIORITY = 'priority';

    // Reschedule Modal Blocks
    case NEXT_FOLLOWUP = 'next_followup';
    case PROGRESS_UPDATE = 'progress_update';

    // Help Request Modal Blocks
    case HELP_DESCRIPTION = 'help_description';

    // Extension Request Modal Blocks
    case NEW_DUE_DATE = 'new_due_date';
    case EXTENSION_REASON = 'extension_reason';

    // Message Blocks
    case TASK_ACTIONS = 'task_actions';
    case TASK_INFO = 'task_info';
    // NEW: Enhanced Modal Blocks
    case CUSTOM_MESSAGE = 'custom_message';

    // NEW: Deadline Reminder Block
    case DEADLINE_REMINDER = 'deadline_reminder';

}
