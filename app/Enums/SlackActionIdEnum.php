<?php

namespace App\Enums;

enum SlackActionIdEnum: string
{
    // Task Assignment Modal Actions
    case ASSIGNEE_SELECT = 'assignee';
    case TASK_TITLE = 'task_title';
    case TASK_DESCRIPTION = 'task_description';
    case DUE_DATE = 'due_date';
    case FOLLOWUP_INTERVAL = 'followup_interval';
    case PRIORITY = 'priority';

    // Follow-up Button Actions
    case TASK_COMPLETED = 'task_completed';
    case STILL_WORKING = 'still_working';
    case NEED_HELP = 'need_help';
    case REQUEST_EXTENSION = 'request_extension';

    // Reschedule Modal Actions
    case NEXT_FOLLOWUP = 'next_followup';
    case PROGRESS_UPDATE = 'progress_update';

    // Help Request Modal Actions
    case HELP_DESCRIPTION = 'help_description';

    // Extension Request Modal Actions
    case NEW_DUE_DATE = 'new_due_date';
    case EXTENSION_REASON = 'extension_reason';

    // Executive Approval Actions
    case APPROVE_EXTENSION = 'approve_extension';
    case DENY_EXTENSION = 'deny_extension';
    // NEW: Enhanced Modal Actions
    case CUSTOM_MESSAGE = 'custom_message';

    // NEW: Deadline Reminder
    case DEADLINE_REMINDER = 'deadline_reminder';
}
