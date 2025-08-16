<?php

namespace App\Services;

use App\Models\TaskFollowup;
use App\Enums\SlackActionIdEnum;
use App\Enums\SlackCallbackIdEnum;
use App\Enums\SlackBlockIdEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TaskPriorityEnum;
use Illuminate\Support\Facades\Log;
use JoliCode\Slack\Api\Client;
use JoliCode\Slack\Api\Model\ChatPostMessagePostResponsedefault;
use JoliCode\Slack\Api\Model\ObjsUser;
use JoliCode\Slack\Api\Model\ViewsOpenPostResponsedefault;
use JoliCode\Slack\ClientFactory;
use JoliCode\Slack\Api\Model\ChatPostMessagePostResponse200;
use JoliCode\Slack\Api\Model\ViewsOpenPostResponse200;
use Psr\Http\Message\ResponseInterface;

class SlackService
{
    protected mixed $botToken;
    protected Client $client;

    public function __construct()
    {
        $this->botToken = config('services.follow-up-slack.bot_token');
        $this->client = ClientFactory::create($this->botToken);
    }

    /**
     * Open task assignment modal
     */
    // Update the original openTaskAssignmentModal to use enhanced blocks
    public function openTaskAssignmentModal($triggerId, $channelId)
    {
        $modal = [
            'type' => 'modal',
            'callback_id' => SlackCallbackIdEnum::TASK_ASSIGNMENT->value,
            'private_metadata' => json_encode([
                                                  'channel_id' => $channelId,
                                                  'from_message' => false
                                              ]),
            'title' => [
                'type' => 'plain_text',
                'text' => 'Assign Task Follow-up'
            ],
            'submit' => [
                'type' => 'plain_text',
                'text' => 'Create Task'
            ],
            'close' => [
                'type' => 'plain_text',
                'text' => 'Cancel'
            ],
            'blocks' => $this->getEnhancedModalBlocks()
        ];

        return $this->openEnhancedModal($triggerId, $modal);
    }

    /**
     * Post task assignment message
     */
    public function postTaskAssignment(TaskFollowup $task): ChatPostMessagePostResponse200|ChatPostMessagePostResponsedefault|ResponseInterface|null
    {
        $priorityEmoji = [
            TaskPriorityEnum::HIGH->value => '🔴',
            TaskPriorityEnum::MEDIUM->value => '🟡',
            TaskPriorityEnum::LOW->value => '🟢'
        ];

        $blocks = [
            [
                'type' => 'section',
                'block_id' => SlackBlockIdEnum::TASK_INFO->value,
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => "📋 *Task Assigned*\n\n*Task:* {$task->task_title}\n*Assigned to:* <@{$task->assignee_slack_id}>\n*Assigned by:* <@{$task->executive_slack_id}>\n*Due Date:* {$task->due_date->format('M j, Y')}\n*Priority:* {$priorityEmoji[$task->priority->value]} {$task->priority->value}\n\n*Description:*\n{$task->task_description}"
                ]
            ],
            [
                'type' => 'context',
                'elements' => [
                    [
                        'type' => 'mrkdwn',
                        'text' => "I'll follow up every {$task->followup_interval_days} day(s) until completion."
                    ]
                ]
            ]
        ];

        try {
            return $this->client->chatPostMessage([
                                                      'channel' => $task->executive_slack_id,
                                                      'blocks' => json_encode($blocks),
                                                      'text' => "Extension request for task: {$task->task_title}"
                                                  ]);
        } catch (\Exception $e) {
            Log::error('Failed to send extension approval request', [
                'error' => $e->getMessage(),
                'task_id' => $task->id
            ]);
            return null;
        }
    }

    /**
     * Enhanced follow-up message that works with threads
     */
    public function sendFollowupMessage(TaskFollowup $task)
    {
        $blocks = [
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => "🔔 *Task Follow-up Reminder*\n\n*Task:* {$task->task_title}\n*Due Date:* {$task->due_date->format('M j, Y')}\n*Assigned by:* <@{$task->executive_slack_id}>\n\nHey <@{$task->assignee_slack_id}>, how's the progress on this task?"
                ]
            ],
            [
                'type' => 'actions',
                'block_id' => SlackBlockIdEnum::TASK_ACTIONS->value,
                'elements' => [
                    [
                        'type' => 'button',
                        'text' => ['type' => 'plain_text', 'text' => '✅ Completed'],
                        'value' => (string)$task->id,
                        'action_id' => SlackActionIdEnum::TASK_COMPLETED->value,
                        'style' => 'primary'
                    ],
                    [
                        'type' => 'button',
                        'text' => ['type' => 'plain_text', 'text' => '🔄 Still Working'],
                        'value' => (string)$task->id,
                        'action_id' => SlackActionIdEnum::STILL_WORKING->value
                    ],
                    [
                        'type' => 'button',
                        'text' => ['type' => 'plain_text', 'text' => '⚠️ Need Help'],
                        'value' => (string)$task->id,
                        'action_id' => SlackActionIdEnum::NEED_HELP->value,
                        'style' => 'danger'
                    ],
                    [
                        'type' => 'button',
                        'text' => ['type' => 'plain_text', 'text' => '📅 Request Extension'],
                        'value' => (string)$task->id,
                        'action_id' => SlackActionIdEnum::REQUEST_EXTENSION->value
                    ]
                ]
            ]
        ];

        try {
            // Send to thread if task was created from message and has thread_ts
            if ($task->post_in_thread && $task->thread_ts) {
                $threadResponse = $this->client->chatPostMessage([
                                                                     'channel' => $task->channel_id,
                                                                     'thread_ts' => $task->thread_ts,
                                                                     'blocks' => json_encode($blocks),
                                                                     'text' => "Follow-up reminder for {$task->assignee_name}"
                                                                 ]);
            } else {
                // Fallback to regular channel message
                $threadResponse = $this->client->chatPostMessage([
                                                                     'channel' => $task->channel_id,
                                                                     'blocks' => json_encode($blocks),
                                                                     'text' => "Follow-up reminder for {$task->assignee_name}"
                                                                 ]);
            }

            // Always send DM to assignee
            $this->client->chatPostMessage([
                                               'channel' => $task->assignee_slack_id,
                                               'blocks' => json_encode($blocks),
                                               'text' => "Follow-up reminder for task: {$task->task_title}"
                                           ]);

            // Update follow-up count
            $task->increment('followup_count');
            $task->update(['last_followup_at' => now()]);

            return $threadResponse;
        } catch (\Exception $e) {
            Log::error('Failed to send enhanced followup message', [
                'error' => $e->getMessage(),
                'task_id' => $task->id,
                'post_in_thread' => $task->post_in_thread,
                'thread_ts' => $task->thread_ts
            ]);
            return null;
        }
    }


    /**
     * Send due date notification with custom mentions
     */
    public function sendDueDateNotification(TaskFollowup $task)
    {
//        if (!$task->custom_message || !$task->mentioned_users) {
//            return null; // No custom message or mentions to send
//        }

        $mentionedUsers = $task->mentioned_users ?? [];
        $mentions = '';

        // Convert usernames to mentions
        foreach ($mentionedUsers as $username) {
            $mentions .= "<@{$username}> ";
        }

        $message = "📅 *Due Date Notification*\n\n*Task:* {$task->task_title}\n*Assigned to:* <@{$task->assignee_slack_id}>\n*Due Date:* {$task->due_date->format('M j, Y')} (Today)\n\n*Custom Message:*\n{$task->custom_message}";

        $blocks = [
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => $message
                ]
            ]
        ];

        try {
            // Send in thread if applicable
            $response = $this->client->chatPostMessage([
                                                           'channel' => $task->channel_id,
                                                           'thread_ts' => $task->thread_ts,
                                                           'blocks' => json_encode($blocks),
                                                           'text' => "Due date notification for: {$task->task_title}"
                                                       ]);

            return $response;
        } catch (\Exception $e) {
            Log::error('Failed to send due date notification', [
                'error' => $e->getMessage(),
                'task_id' => $task->id
            ]);
            return null;
        }
    }
    /**
     * Get user information
     */
    public function getUserInfo($userId): ?ObjsUser
    {
        try {
            $response = $this->client->usersInfo(['user' => $userId]);
            Log::info('res', [$response]);
            return $response->getUser() ?: null;
        } catch (\Exception $e) {
            Log::error('Failed to get user info', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
                'context' => $e,
            ]);
            return null;
        }
    }

    /**
     * Open reschedule modal for "Still Working" action
     */
    public function openRescheduleModal($triggerId, $taskId): ViewsOpenPostResponsedefault|ResponseInterface|ViewsOpenPostResponse200|null
    {
        $modal = [
            'type' => 'modal',
            'callback_id' => SlackCallbackIdEnum::RESCHEDULE_TASK->value,
            'private_metadata' => (string)$taskId,
            'title' => ['type' => 'plain_text', 'text' => 'Reschedule Follow-up'],
            'submit' => ['type' => 'plain_text', 'text' => 'Update'],
            'close' => ['type' => 'plain_text', 'text' => 'Cancel'],
            'blocks' => [
                [
                    'type' => 'input',
                    'block_id' => SlackBlockIdEnum::NEXT_FOLLOWUP->value,
                    'element' => [
                        'type' => 'static_select',
                        'action_id' => SlackActionIdEnum::NEXT_FOLLOWUP->value,
                        'placeholder' => ['type' => 'plain_text', 'text' => 'When should I follow up?'],
                        'options' => [
                            ['text' => ['type' => 'plain_text', 'text' => 'Tomorrow'], 'value' => '1'],
                            ['text' => ['type' => 'plain_text', 'text' => 'In 2 days'], 'value' => '2'],
                            ['text' => ['type' => 'plain_text', 'text' => 'In 3 days'], 'value' => '3'],
                            ['text' => ['type' => 'plain_text', 'text' => 'Next week'], 'value' => '7']
                        ]
                    ],
                    'label' => ['type' => 'plain_text', 'text' => 'Next Follow-up']
                ],
                [
                    'type' => 'input',
                    'block_id' => SlackBlockIdEnum::PROGRESS_UPDATE->value,
                    'element' => [
                        'type' => 'plain_text_input',
                        'action_id' => SlackActionIdEnum::PROGRESS_UPDATE->value,
                        'multiline' => true,
                        'placeholder' => ['type' => 'plain_text', 'text' => 'What progress have you made?']
                    ],
                    'label' => ['type' => 'plain_text', 'text' => 'Progress Update'],
                    'optional' => true
                ]
            ]
        ];

        try {
            return $this->client->viewsOpen([
                                                'trigger_id' => $triggerId,
                                                'view' => json_encode($modal)
                                            ]);
        } catch (\Exception $e) {
            Log::error('Failed to open reschedule modal', [
                'error' => $e->getMessage(),
                'task_id' => $taskId
            ]);
            return null;
        }
    }

    /**
     * Open help request modal
     */
    public function openHelpRequestModal($triggerId, $taskId)
    {
        $modal = [
            'type' => 'modal',
            'callback_id' => SlackCallbackIdEnum::HELP_REQUEST->value,
            'private_metadata' => (string)$taskId,
            'title' => ['type' => 'plain_text', 'text' => 'Request Help'],
            'submit' => ['type' => 'plain_text', 'text' => 'Send Request'],
            'close' => ['type' => 'plain_text', 'text' => 'Cancel'],
            'blocks' => [
                [
                    'type' => 'input',
                    'block_id' => SlackBlockIdEnum::HELP_DESCRIPTION->value,
                    'element' => [
                        'type' => 'plain_text_input',
                        'action_id' => SlackActionIdEnum::HELP_DESCRIPTION->value,
                        'multiline' => true,
                        'placeholder' => ['type' => 'plain_text', 'text' => 'What specific help do you need?']
                    ],
                    'label' => ['type' => 'plain_text', 'text' => 'Help Description']
                ]
            ]
        ];

        try {
            return $this->client->viewsOpen([
                                                'trigger_id' => $triggerId,
                                                'view' => json_encode($modal)
                                            ]);
        } catch (\Exception $e) {
            Log::error('Failed to open help request modal', [
                'error' => $e->getMessage(),
                'task_id' => $taskId
            ]);
            return null;
        }
    }

    /**
     * Open extension request modal
     */
    public function openExtensionRequestModal($triggerId, $taskId)
    {
        $modal = [
            'type' => 'modal',
            'callback_id' => SlackCallbackIdEnum::EXTENSION_REQUEST->value,
            'private_metadata' => (string)$taskId,
            'title' => ['type' => 'plain_text', 'text' => 'Request Extension'],
            'submit' => ['type' => 'plain_text', 'text' => 'Send Request'],
            'close' => ['type' => 'plain_text', 'text' => 'Cancel'],
            'blocks' => [
                [
                    'type' => 'input',
                    'block_id' => SlackBlockIdEnum::NEW_DUE_DATE->value,
                    'element' => [
                        'type' => 'datepicker',
                        'action_id' => SlackActionIdEnum::NEW_DUE_DATE->value,
                        'placeholder' => ['type' => 'plain_text', 'text' => 'Select new due date']
                    ],
                    'label' => ['type' => 'plain_text', 'text' => 'New Due Date']
                ],
                [
                    'type' => 'input',
                    'block_id' => SlackBlockIdEnum::EXTENSION_REASON->value,
                    'element' => [
                        'type' => 'plain_text_input',
                        'action_id' => SlackActionIdEnum::EXTENSION_REASON->value,
                        'multiline' => true,
                        'placeholder' => ['type' => 'plain_text', 'text' => 'Why do you need an extension?']
                    ],
                    'label' => ['type' => 'plain_text', 'text' => 'Reason for Extension']
                ]
            ]
        ];

        try {
            return $this->client->viewsOpen([
                                                'trigger_id' => $triggerId,
                                                'view' => json_encode($modal)
                                            ]);
        } catch (\Exception $e) {
            Log::error('Failed to open extension request modal', [
                'error' => $e->getMessage(),
                'task_id' => $taskId
            ]);
            return null;
        }
    }

    /**
     * Send extension approval request to executive
     */
    /**
     * Send extension approval request to executive (updated version)
     */
    public function sendExtensionApprovalRequest($task, $extensionRequest)
    {
        $extensionCount = $task->extensionRequests()->count();
        $previousExtensions = $task->extensionRequests()
                                   ->where('id', '<', $extensionRequest->id)
                                   ->orderBy('created_at', 'desc')
                                   ->take(2)
                                   ->get();

        $previousExtensionText = '';
        if ($previousExtensions->count() > 0) {
            $previousExtensionText = "\n\n*Previous Extension History:*\n";
            foreach ($previousExtensions as $prev) {
                $status = match($prev->status->value) {
                    'approved' => '✅ Approved',
                    'denied' => '❌ Denied',
                    default => '⏳ Pending'
                };
                $previousExtensionText .= "• {$prev->created_at->format('M j')} - {$status} (from {$prev->current_due_date->format('M j')} to {$prev->requested_due_date->format('M j')})\n";
            }
        }

        $blocks = [
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => "📅 *Extension Request #" . $extensionRequest->id . "* " . ($extensionCount > 1 ? "(Request #{$extensionCount})" : "") . "\n\n*Task:* {$task->task_title}\n*Employee:* <@{$task->assignee_slack_id}>\n*Current Due Date:* {$extensionRequest->current_due_date->format('M j, Y')}\n*Requested Due Date:* {$extensionRequest->requested_due_date->format('M j, Y')}\n\n*Reason:*\n{$extensionRequest->extension_reason}" . $previousExtensionText
                ]
            ],
            [
                'type' => 'actions',
                'elements' => [
                    [
                        'type' => 'button',
                        'text' => ['type' => 'plain_text', 'text' => '✅ Approve'],
                        'value' => (string)$task->id,
                        'action_id' => SlackActionIdEnum::APPROVE_EXTENSION->value,
                        'style' => 'primary'
                    ],
                    [
                        'type' => 'button',
                        'text' => ['type' => 'plain_text', 'text' => '❌ Deny'],
                        'value' => (string)$task->id,
                        'action_id' => SlackActionIdEnum::DENY_EXTENSION->value,
                        'style' => 'danger'
                    ]
                ]
            ]
        ];

        return $this->client->chatPostMessage([
                                                  'channel' => $task->executive_slack_id,
                                                  'blocks' => json_encode($blocks),
                                                  'text' => "Extension request #{$extensionRequest->id} for task: {$task->task_title}"
                                              ]);
    }

    /**
     * Notify employee about extension decision
     */
    public function notifyEmployee($task, $type): ChatPostMessagePostResponse200|ChatPostMessagePostResponsedefault|ResponseInterface|null
    {
        $messages = [
            'extension_approved' => "✅ Your extension request has been approved!\n\n*Task:* {$task->task_title}\n*New Due Date:* {$task->due_date->format('M j, Y')}",
            'extension_denied' => "❌ Your extension request has been denied.\n\n*Task:* {$task->task_title}\n*Due Date remains:* {$task->due_date->format('M j, Y')}\n\nPlease continue working on the original timeline or discuss with your executive."
        ];

        $text = $messages[$type] ?? "Update on your task: {$task->task_title}";

        try {
            return $this->client->chatPostMessage([
                                                      'channel' => $task->assignee_slack_id,
                                                      'text' => $text
                                                  ]);
        } catch (\Exception $e) {
            Log::error('Failed to notify employee', [
                'error' => $e->getMessage(),
                'task_id' => $task->id,
                'type' => $type
            ]);
            return null;
        }
    }

    /**
     * Notify executive about task updates (enhanced version)
     */
    public function notifyExecutive($task, $type, $message = null): ChatPostMessagePostResponse200|ChatPostMessagePostResponsedefault|ResponseInterface|null
    {
        $notifications = [
            'completed' => "✅ Task completed by <@{$task->assignee_slack_id}>: *{$task->task_title}*",
            'help_needed' => "⚠️ <@{$task->assignee_slack_id}> needs help with: *{$task->task_title}*\n\n*Help Request:* {$message}",
            'extension_requested' => "📅 <@{$task->assignee_slack_id}> requested extension for: *{$task->task_title}*\n\n*Reason:* {$message}",
            'progress_update' => "🔄 Progress update from <@{$task->assignee_slack_id}> on: *{$task->task_title}*\n\n*Update:* {$message}",
            'overdue' => "🚨 Task is overdue: *{$task->task_title}*\n*Assigned to:* <@{$task->assignee_slack_id}>\n*Due Date:* {$task->due_date->format('M j, Y')}"
        ];

        $text = $notifications[$type] ?? "Task update for: {$task->task_title}";

        try {
            return $this->client->chatPostMessage([
                                                      'channel' => $task->executive_slack_id,
                                                      'text' => $text
                                                  ]);
        } catch (\Exception $e) {
            Log::error('Failed to notify executive', [
                'error' => $e->getMessage(),
                'task_id' => $task->id,
                'type' => $type
            ]);
            return null;
        }
    }

    /**
     * Update follow-up message after action
     */
    public function updateFollowupMessage($task, $message): ChatPostMessagePostResponse200|ChatPostMessagePostResponsedefault|ResponseInterface|null
    {
        try {
            return $this->client->chatPostMessage([
                                                      'channel' => $task->channel_id,
                                                      'thread_ts' => $task->thread_ts,
                                                      'text' => $message
                                                  ]);
        } catch (\Exception $e) {
            Log::error('Failed to update followup message', [
                'error' => $e->getMessage(),
                'task_id' => $task->id
            ]);
            return null;
        }
    }

    /**
     * Format task dashboard for executives
     */
    public function formatTaskDashboard($tasks): string
    {
        if ($tasks->isEmpty()) {
            return "📋 No active tasks assigned by you.";
        }

        $message = "📋 *Your Active Tasks*\n\n";

        foreach ($tasks as $task) {
            $statusEmoji = [
                TaskStatusEnum::PENDING->value => '⏳',
                TaskStatusEnum::IN_PROGRESS->value => '🔄',
                TaskStatusEnum::NEED_HELP->value => '⚠️',
                TaskStatusEnum::EXTENSION_REQUESTED->value => '📅'
            ];

            $emoji = $statusEmoji[$task->status->value] ?? '📝';
            $overdue = $task->isOverdue() ? ' 🚨 *OVERDUE*' : '';

            $message .= "{$emoji} *{$task->task_title}*{$overdue}\n";
            $message .= "   👤 <@{$task->assignee_slack_id}> | 📅 {$task->due_date->format('M j')} | 🔄 {$task->followup_count} follow-ups\n\n";
        }

        return $message;
    }

    /**
     * Notify executive about overdue tasks
     */
    public function notifyExecutiveOverdue($task): ChatPostMessagePostResponse200|ChatPostMessagePostResponsedefault|ResponseInterface|null
    {
        return $this->notifyExecutive($task, 'overdue');
    }

    public function openTaskAssignmentModalFromMessage($triggerId, $channelId, $messageText, $messageTs, $messagePermalink)
    {
        $modal = [
            'type' => 'modal',
            'callback_id' => SlackCallbackIdEnum::TASK_ASSIGNMENT->value,
            'private_metadata' => json_encode([
                                                  'channel_id' => $channelId,
                                                  'message_ts' => $messageTs,
                                                  'message_text' => $messageText,
                                                  'message_permalink' => $messagePermalink,
                                                  'from_message' => true
                                              ]),
            'title' => [
                'type' => 'plain_text',
                'text' => 'Create Follow-up Task'
            ],
            'submit' => [
                'type' => 'plain_text',
                'text' => 'Create Task'
            ],
            'close' => [
                'type' => 'plain_text',
                'text' => 'Cancel'
            ],
            'blocks' => $this->getEnhancedModalBlocks($messageText)
        ];

        return $this->openEnhancedModal($triggerId, $modal);
    }

    private function getEnhancedModalBlocks($messageText = null)
    {
        $blocks = [];

        // Context block if creating from message
        if ($messageText) {
            $blocks[] = [
                'type' => 'context',
                'elements' => [
                    [
                        'type' => 'mrkdwn',
                        'text' => "📎 *Creating follow-up for message:*\n" . (strlen($messageText) > 150 ? substr($messageText, 0, 150) . '...' : $messageText)
                    ]
                ]
            ];
            $blocks[] = ['type' => 'divider'];
        }

        // Assignee selection
        $blocks[] = [
            'type' => 'input',
            'block_id' => SlackBlockIdEnum::ASSIGNEE_SELECT->value,
            'element' => [
                'type' => 'users_select',
                'action_id' => SlackActionIdEnum::ASSIGNEE_SELECT->value,
                'placeholder' => [
                    'type' => 'plain_text',
                    'text' => 'Select team member'
                ]
            ],
            'label' => [
                'type' => 'plain_text',
                'text' => 'Assign to'
            ]
        ];

        // Task title
        $blocks[] = [
            'type' => 'input',
            'block_id' => SlackBlockIdEnum::TASK_TITLE->value,
            'element' => [
                'type' => 'plain_text_input',
                'action_id' => SlackActionIdEnum::TASK_TITLE->value,
                'placeholder' => [
                    'type' => 'plain_text',
                    'text' => 'Enter task title'
                ]
            ],
            'label' => [
                'type' => 'plain_text',
                'text' => 'Task Title'
            ]
        ];

        // Task description
        $blocks[] = [
            'type' => 'input',
            'block_id' => SlackBlockIdEnum::TASK_DESCRIPTION->value,
            'element' => [
                'type' => 'plain_text_input',
                'action_id' => SlackActionIdEnum::TASK_DESCRIPTION->value,
                'multiline' => true,
                'placeholder' => [
                    'type' => 'plain_text',
                    'text' => 'Describe the task in detail'
                ]
            ],
            'label' => [
                'type' => 'plain_text',
                'text' => 'Task Description'
            ]
        ];

        // Due date
        $blocks[] = [
            'type' => 'input',
            'block_id' => SlackBlockIdEnum::DUE_DATE->value,
            'element' => [
                'type' => 'datepicker',
                'action_id' => SlackActionIdEnum::DUE_DATE->value,
                'placeholder' => [
                    'type' => 'plain_text',
                    'text' => 'Select due date'
                ]
            ],
            'label' => [
                'type' => 'plain_text',
                'text' => 'Due Date'
            ]
        ];

        // Follow-up frequency
        $blocks[] = [
            'type' => 'input',
            'block_id' => SlackBlockIdEnum::FOLLOWUP_INTERVAL->value,
            'element' => [
                'type' => 'static_select',
                'action_id' => SlackActionIdEnum::FOLLOWUP_INTERVAL->value,
                'placeholder' => [
                    'type' => 'plain_text',
                    'text' => 'Select follow-up frequency'
                ],
                'options' => [
                    [
                        'text' => ['type' => 'plain_text', 'text' => 'Every 3 days'],
                        'value' => '3'
                    ],
                    [
                        'text' => ['type' => 'plain_text', 'text' => 'Weekly'],
                        'value' => '7'
                    ],
                ]
            ],
            'label' => [
                'type' => 'plain_text',
                'text' => 'Follow-up Frequency'
            ]
        ];

        // Priority
        $blocks[] = [
            'type' => 'input',
            'block_id' => SlackBlockIdEnum::PRIORITY->value,
            'element' => [
                'type' => 'static_select',
                'action_id' => SlackActionIdEnum::PRIORITY->value,
                'placeholder' => [
                    'type' => 'plain_text',
                    'text' => 'Select priority'
                ],
                'options' => [
                    [
                        'text' => ['type' => 'plain_text', 'text' => '🔴 High'],
                        'value' => TaskPriorityEnum::HIGH->value
                    ],
                    [
                        'text' => ['type' => 'plain_text', 'text' => '🟡 Medium'],
                        'value' => TaskPriorityEnum::MEDIUM->value
                    ],
                    [
                        'text' => ['type' => 'plain_text', 'text' => '🟢 Low'],
                        'value' => TaskPriorityEnum::LOW->value
                    ]
                ]
            ],
            'label' => [
                'type' => 'plain_text',
                'text' => 'Priority'
            ],
            'optional' => true
        ];

        // NEW: Deadline Reminder Checkbox
        $blocks[] = [
            'type' => 'input',
            'block_id' => SlackBlockIdEnum::DEADLINE_REMINDER->value,
            'element' => [
                'type' => 'checkboxes',
                'action_id' => SlackActionIdEnum::DEADLINE_REMINDER->value,
                'options' => [
                    [
                        'text' => [
                            'type' => 'plain_text',
                            'text' => 'Remind 1 Day Before Deadline'
                        ],
                        'description' => [
                            'type' => 'plain_text',
                            'text' => 'Assignee will get a DM 24 hours before the deadline'
                        ],
                        'value' => 'enable_24h_reminder'
                    ]
                ]
            ],
            'label' => [
                'type' => 'plain_text',
                'text' => 'Deadline Reminder'
            ],
            'optional' => true
        ];

        // Custom message with mentions
        $blocks[] = [
            'type' => 'input',
            'block_id' => SlackBlockIdEnum::CUSTOM_MESSAGE->value,
            'label' => ['type' => 'plain_text', 'text' => 'Custom Message & Mentions'],
            'optional' => true,
            'element' => [
                'type' => 'rich_text_input',
                'action_id' => SlackActionIdEnum::CUSTOM_MESSAGE->value,
                'placeholder' => [
                    'type' => 'plain_text',
                    'text' => 'Type your message. Use @ to mention people, # to mention channels'
                ]
            ]
        ];

        return $blocks;
    }

    private function openEnhancedModal($triggerId, $modal)
    {
        try {
            $response = $this->client->viewsOpen([
                                                     'trigger_id' => $triggerId,
                                                     'view' => json_encode($modal)
                                                 ]);

            Log::info('Enhanced modal opened successfully', [
                'trigger_id' => $triggerId,
                'callback_id' => $modal['callback_id']
            ]);

            return $response;
        } catch (\Exception $e) {
            Log::error('Failed to open enhanced modal', [
                'error' => $e->getMessage(),
                'trigger_id' => $triggerId,
                'trace' => $e->getTraceAsString()
            ]);
            return null;
        }
    }

    /**
     * Post task assignment in thread (for messages created from shortcuts)
     */
    public function postTaskAssignmentInThread(TaskFollowup $task, $threadTs): ChatPostMessagePostResponse200|ChatPostMessagePostResponsedefault|ResponseInterface|null
    {
        $priorityEmoji = [
            TaskPriorityEnum::HIGH->value => '🔴',
            TaskPriorityEnum::MEDIUM->value => '🟡',
            TaskPriorityEnum::LOW->value => '🟢'
        ];

        // Build the task message
        $taskMessage = "📋 *Task Assigned*\n\n*Task:* {$task->task_title}\n*Assigned to:* <@{$task->assignee_slack_id}>\n*Assigned by:* <@{$task->executive_slack_id}>\n*Due Date:* {$task->due_date->format('M j, Y')}\n*Priority:* {$priorityEmoji[$task->priority->value]} {$task->priority->value}\n\n*Description:*\n{$task->task_description}";

        // Add custom message with mentions if provided
        if ($task->custom_message) {
            $taskMessage .= "\n\n*Additional Notes:*\n{$task->custom_message}";
        }

        $blocks = [
            [
                'type' => 'section',
                'block_id' => SlackBlockIdEnum::TASK_INFO->value,
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => $taskMessage
                ]
            ],
            [
                'type' => 'context',
                'elements' => [
                    [
                        'type' => 'mrkdwn',
                        'text' => "I'll follow up every {$task->followup_interval_days} day(s) until completion."
                    ]
                ]
            ]
        ];

        try {
            return $this->client->chatPostMessage([
                                                      'channel' => $task->channel_id,
                                                      'thread_ts' => $threadTs,
                                                      'blocks' => json_encode($blocks),
                                                      'text' => "Task assigned: {$task->task_title}"
                                                  ]);
        } catch (\Exception $e) {
            Log::error('Failed to post task assignment in thread', [
                'error' => $e->getMessage(),
                'task_id' => $task->id,
                'thread_ts' => $threadTs
            ]);
            return null;
        }
    }

    /**
     * Send 24h deadline reminder to assignee
     */
    public function sendDeadlineReminder(TaskFollowup $task): ChatPostMessagePostResponse200|ChatPostMessagePostResponsedefault|ResponseInterface|null
    {
        $blocks = [
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => "⏰ *Deadline Reminder*\n\n*Task:* {$task->task_title}\n*Due Date:* {$task->due_date->format('M j, Y')} (Tomorrow)\n*Assigned by:* <@{$task->executive_slack_id}>\n\nHi <@{$task->assignee_slack_id}>, this is a friendly reminder that your task is due tomorrow. How's your progress?"
                ]
            ],
            [
                'type' => 'context',
                'elements' => [
                    [
                        'type' => 'mrkdwn',
                        'text' => "💡 You can update the status or request an extension if needed."
                    ]
                ]
            ]
        ];

        try {
            return $this->client->chatPostMessage([
                                                      'channel' => $task->assignee_slack_id,
                                                      'blocks' => json_encode($blocks),
                                                      'text' => "Deadline reminder: {$task->task_title} is due tomorrow"
                                                  ]);
        } catch (\Exception $e) {
            Log::alert('Failed to send deadline reminder', [
                'error' => $e->getMessage(),
                'context' => $e->getTraceAsString(),
                'task_id' => $task->id
            ]);
            return null;
        }
    }
}
