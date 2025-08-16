<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\TaskExtensionRequest;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use App\Models\TaskFollowup;
use App\Services\SlackService;
use App\Enums\SlackActionIdEnum;
use App\Enums\SlackCallbackIdEnum;
use App\Enums\SlackBlockIdEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\ExtensionStatusEnum;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SlackController extends Controller
{
    protected $slackService;

    public function __construct(SlackService $slackService)
    {
        $this->slackService = $slackService;
    }

    /**
     * Handle Slack Events (app mentions, button interactions)
     */
    public function handleEvents(Request $request)
    {
        $payload = $request->all();

        // Slack URL verification challenge
        if (isset($payload['challenge'])) {
            return response($payload['challenge'], 200, ['Content-Type' => 'text/plain']);
        }

        // Handle different event types
        if (isset($payload['event'])) {
            $event = $payload['event'];

            switch ($event['type']) {
                case 'app_mention':
                    // Handle when bot is mentioned (future feature)
                    Log::info('Bot mentioned', ['event' => $event]);
                    break;

                default:
                    Log::debug('Unhandled event type', ['type' => $event['type']]);
            }
        }

        return response('OK', 200, ['Content-Type' => 'text/plain']);
    }

    /**
     * Handle /follow-up slash command
     */
    public function handleFollowUpCommand(Request $request): Application|Response|JsonResponse|ResponseFactory
    {
        $userId = $request->input('user_id');
        $userName = $request->input('user_name');
        $channelId = $request->input('channel_id');
        $triggerId = $request->input('trigger_id');

        Log::info('Follow-up command triggered', [
            'user_id' => $userId,
            'user_name' => $userName,
            'channel_id' => $channelId
        ]);

        // Open modal for task assignment
        $result = $this->slackService->openTaskAssignmentModal($triggerId, $channelId);

        if (!$result) {
            return response()->json([
                                        'response_type' => 'ephemeral',
                                        'text' => '❌ Failed to open task assignment modal. Please try again.'
                                    ]);
        }

        // Return empty response for slash commands when opening modal
        return response('');
    }

    /**
     * Handle modal submissions and button interactions
     * @throws \Exception
     */
    public function handleInteractiveComponent(Request $request): Application|Response|ResponseFactory|JsonResponse
    {
        // Parse JSON payload from Slack
        $payload = json_decode($request->input('payload'), true);

        if (!$payload) {
            Log::alert('Failed to decode interactive payload');
            return response('Invalid payload', 400);
        }

        Log::debug('Interactive component received', [
            'type' => $payload['type'],
            'user' => $payload['user']['id'] ?? 'unknown'
        ]);

        $interactionType = $payload['type'];

        switch ($interactionType) {
            case 'view_submission':
                return $this->handleModalSubmission($payload);

            case 'block_actions':
                return $this->handleButtonClick($payload);
            case 'message_action':
                return $this->handleMessageShortcut($payload);
            default:
                Log::warning('Unhandled interaction type', ['type' => $interactionType]);
        }

        return response('OK');

    }

    // NEW: Handle the shortcut action
    private function handleMessageShortcut($payload)
    {
        $callbackId = $payload['callback_id'];

        if ($callbackId === SlackCallbackIdEnum::CREATE_FOLLOWUP_FROM_MESSAGE->value) {
            return $this->handleCreateFollowupFromMessage($payload);
        }

        return response('');
    }

    private function handleCreateFollowupFromMessage($payload)
    {
        $user = $payload['user'];
        $message = $payload['message'];
        $channel = $payload['channel'];
        $triggerId = $payload['trigger_id'];

        // Extract message context
        $messageText = $message['text'] ?? '';
        $messageTs = $message['ts'];
        $messagePermalink = "https://slack.com/archives/{$channel['id']}/p" . str_replace('.', '', $messageTs);

        // Open the enhanced modal with message context
        $result = $this->slackService->openTaskAssignmentModalFromMessage(
            $triggerId,
            $channel['id'],
            $messageText,
            $messageTs,
            $messagePermalink
        );

        if (!$result) {
            return response()->json([
                                        'response_type' => 'ephemeral',
                                        'text' => '❌ Failed to open task assignment modal. Please try again.'
                                    ]);
        }

        return response('');
    }

    /**
     * Handle task assignment modal submission
     */
    private function handleModalSubmission($payload): Application|Response|ResponseFactory|JsonResponse
    {
        $user = $payload['user'];
        $view = $payload['view'];
        $values = $view['state']['values'];
        $callbackId = SlackCallbackIdEnum::from($view['callback_id']);

        switch ($callbackId) {
            case SlackCallbackIdEnum::TASK_ASSIGNMENT:
                return $this->handleTaskAssignmentSubmission($values, $user, $view);
            case SlackCallbackIdEnum::RESCHEDULE_TASK:
                return $this->handleRescheduleSubmission($values, $view);
            case SlackCallbackIdEnum::HELP_REQUEST:
                return $this->handleHelpRequestSubmission($values, $view);
            case SlackCallbackIdEnum::EXTENSION_REQUEST:
                return $this->handleExtensionRequestSubmission($values, $view);
            case SlackCallbackIdEnum::EXTENSION_APPROVAL:
                throw new \Exception('To be implemented');
        }

        return response('');
    }

    // Updated handleTaskAssignmentSubmission method in SlackController.php

    private function handleTaskAssignmentSubmission($values, $user, $view): Application|Response|JsonResponse|ResponseFactory
    {
        try {
            // Parse private metadata
            $metadata = json_decode($view['private_metadata'], true);
            $channelId = $metadata['channel_id'];
            $fromMessage = $metadata['from_message'] ?? false;
            $messageTs = $metadata['message_ts'] ?? null;
            $messageText = $metadata['message_text'] ?? null;
            $messagePermalink = $metadata['message_permalink'] ?? null;

            // Extract form data using enums
            $assigneeId = $values[SlackBlockIdEnum::ASSIGNEE_SELECT->value][SlackActionIdEnum::ASSIGNEE_SELECT->value]['selected_user'];
            $taskTitle = $values[SlackBlockIdEnum::TASK_TITLE->value][SlackActionIdEnum::TASK_TITLE->value]['value'];
            $taskDescription = $values[SlackBlockIdEnum::TASK_DESCRIPTION->value][SlackActionIdEnum::TASK_DESCRIPTION->value]['value'];
            $dueDate = $values[SlackBlockIdEnum::DUE_DATE->value][SlackActionIdEnum::DUE_DATE->value]['selected_date'];
            $followupInterval = $values[SlackBlockIdEnum::FOLLOWUP_INTERVAL->value][SlackActionIdEnum::FOLLOWUP_INTERVAL->value]['selected_option']['value'];
            $priority = $values[SlackBlockIdEnum::PRIORITY->value][SlackActionIdEnum::PRIORITY->value]['selected_option']['value'] ?? TaskPriorityEnum::MEDIUM->value;

            // NEW: Extract deadline reminder checkbox
            $deadlineReminderEnabled = false;
            if (isset($values[SlackBlockIdEnum::DEADLINE_REMINDER->value][SlackActionIdEnum::DEADLINE_REMINDER->value]['selected_options'])) {
                $selectedOptions = $values[SlackBlockIdEnum::DEADLINE_REMINDER->value][SlackActionIdEnum::DEADLINE_REMINDER->value]['selected_options'];
                $deadlineReminderEnabled = !empty($selectedOptions) && $selectedOptions[0]['value'] === 'enable_24h_reminder';
            }
            // Extract custom message and parse mentions
            $customMessageData = $values[SlackBlockIdEnum::CUSTOM_MESSAGE->value][SlackActionIdEnum::CUSTOM_MESSAGE->value] ?? null;
            $customMessage = null;
            $mentionedUsers = [];

            Log::info('Custom message data received', ['customMessageData' => $customMessageData]);

            if ($customMessageData) {
                if (isset($customMessageData['rich_text_value'])) {
                    // Handle rich text input
                    $richTextValue = $customMessageData['rich_text_value'];
                    $mentionedUsers = $this->parseMentionsFromRichText($richTextValue);
                    $customMessage = $this->extractPlainTextFromRichText($richTextValue);
                } elseif (isset($customMessageData['value'])) {
                    // Handle plain text input (fallback)
                    $customMessage = $customMessageData['value'];
                    $mentionedUsers = $this->parseMentionsFromPlainText($customMessage);
                } else {
                    // Handle direct string value
                    $customMessage = is_string($customMessageData) ? $customMessageData : null;
                }
            }

            // Create task in database
            $task = TaskFollowup::query()->create([
                                             'task_title' => $taskTitle,
                                             'task_description' => $taskDescription,
                                             'assignee_slack_id' => $assigneeId,
                                             'assignee_name' => $assigneeId, // Will be updated when we get user info
                                             'executive_slack_id' => $user['id'],
                                             'executive_name' => $user['name'] ?? 'Unknown',
                                             'channel_id' => $channelId,
                                             'due_date' => $dueDate,
                                             'followup_interval_days' => (int)$followupInterval,
                                             'next_followup_at' => now()->addDays((int)$followupInterval),
                                             'priority' => TaskPriorityEnum::from($priority),
                                             'status' => TaskStatusEnum::PENDING,

                                             // Enhanced fields
                                             'created_from_message' => $fromMessage,
                                             'original_message_ts' => $messageTs,
                                             'original_message_text' => $messageText,
                                             'original_message_permalink' => $messagePermalink,
                                             'custom_message' => $customMessage,
                                             'mentioned_users' => !empty($mentionedUsers) ? ($mentionedUsers) : null,
                                             'post_in_thread' => $fromMessage, // Post in thread if created from message
                                              // NEW: Deadline reminder fields
                                             'deadline_reminder_enabled' => $deadlineReminderEnabled,
                                             'deadline_reminder_sent' => false
                                         ]);

            // Post task assignment message
            if ($fromMessage && $messageTs) {
                // Post in the thread of the original message
                $messageResponse = $this->slackService->postTaskAssignmentInThread($task, $messageTs);
            } else {
                // Post new message
                $messageResponse = $this->slackService->postTaskAssignment($task);
            }

            if ($messageResponse && $messageResponse->getTs() !== null) {
                // Update task with thread timestamp
                $task->update([
                                  'thread_ts' => $fromMessage ? $messageTs : $messageResponse->getTs(),
                                  'original_message_ts' => $messageResponse->getTs()
                              ]);
            }

            Log::info('Enhanced task created successfully', [
                'task_id' => $task->id,
                'from_message' => $fromMessage,
                'has_custom_message' => !empty($customMessage),
                'mentioned_users_count' => count($mentionedUsers)
            ]);

            return response('');

        } catch (\Exception $e) {
            Log::error('Failed to create enhanced task', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                                        'response_action' => 'errors',
                                        'errors' => [
                                            SlackBlockIdEnum::TASK_TITLE->value => 'Failed to create task. Please try again.'
                                        ]
                                    ]);
        }
    }

    /**
     * Parse mentions from rich text input
     * Extracts user IDs from Slack's rich text format
     */
    private function parseMentionsFromRichText($richTextValue): array
    {
        $mentions = [];

        if (isset($richTextValue['elements'])) {
            foreach ($richTextValue['elements'] as $section) {
                if (isset($section['elements'])) {
                    foreach ($section['elements'] as $element) {
                        if ($element['type'] === 'user' && isset($element['user_id'])) {
                            $mentions[] = $element['user_id'];
                        }
                        // Also handle channel mentions if needed
                        elseif ($element['type'] === 'channel' && isset($element['channel_id'])) {
                            $mentions[] = $element['channel_id'];
                        }
                    }
                }
            }
        }

        return array_unique($mentions);
    }
    /**
     * Extract plain text from rich text for storage
     */
    private function extractPlainTextFromRichText($richTextValue): string
    {
        $text = '';

        if (isset($richTextValue['elements'])) {
            foreach ($richTextValue['elements'] as $section) {
                if (isset($section['elements'])) {
                    foreach ($section['elements'] as $element) {
                        if ($element['type'] === 'text' && isset($element['text'])) {
                            $text .= $element['text'];
                        } elseif ($element['type'] === 'user' && isset($element['user_id'])) {
                            $text .= "<@{$element['user_id']}>";
                        } elseif ($element['type'] === 'channel' && isset($element['channel_id'])) {
                            $text .= "<#{$element['channel_id']}>";
                        }
                    }
                }
            }
        }

        return trim($text);
    }

    /**
     * Fallback: Parse mentions from plain text (for backward compatibility)
     */
    private function parseMentionsFromPlainText($message): array
    {
        $mentions = [];

        // Extract @mentions using regex
        if (preg_match_all('/@([a-zA-Z0-9._-]+)/', $message, $matches)) {
            foreach ($matches[1] as $mention) {
                $mentions[] = $mention;
            }
        }

        return array_unique($mentions);
    }

    /**
     * Handle button clicks on follow-up messages
     */

    private function handleButtonClick($payload): Application|Response|JsonResponse|ResponseFactory|null
    {
        $user = $payload['user'];
        $actions = $payload['actions'];
        $action = $actions[0];

        // Extract task ID from button value
        $taskId = $action['value'];
        $task = TaskFollowup::query()->find($taskId);

        if (!$task) {
            Log::error('Task not found', ['task_id' => $taskId]);
            $this->sendSlackFollowup(
                $payload['response_url'],
                '❌ Task not found. It may have been deleted.'
            );
            return response()->json([
                                        'response_type' => 'in_channel',
                                        'replace_original' => true,
                                        'text' => '❌ Task not found. It may have been deleted.'
                                    ]);
        }

        // Check if extension request is still pending (prevent double-clicking)
        if (in_array($action['action_id'], ['approve_extension', 'deny_extension'])) {
            if (!$task->hasPendingExtensionRequest()) {
                $this->sendSlackFollowup(
                    $payload['response_url'],
                    '⚠️ This extension request has already been processed.'
                );
                return response('', 200);
            }
        }

        try {
            $actionId = SlackActionIdEnum::from($action['action_id']);
        } catch (\ValueError $e) {
            Log::error('Invalid action ID', ['action_id' => $action['action_id']]);
            return response()->json([
                                        'response_type' => 'in_channel',
                                        'replace_original' => true,
                                        'text' => '❌ Invalid action. Please try again.'
                                    ]);
        }

        try {
            return match ($actionId) {
                SlackActionIdEnum::TASK_COMPLETED => $this->handleTaskCompleted($task, $user, $payload),
                SlackActionIdEnum::STILL_WORKING => $this->handleStillWorking($task, $user, $payload['trigger_id']),
                SlackActionIdEnum::NEED_HELP => $this->handleNeedHelp($task, $user, $payload['trigger_id']),
                SlackActionIdEnum::REQUEST_EXTENSION => $this->handleRequestExtension($task, $user, $payload),
                SlackActionIdEnum::APPROVE_EXTENSION => $this->handleApproveExtension($task, $user, $payload),
                SlackActionIdEnum::DENY_EXTENSION => $this->handleDenyExtension($task, $user, $payload),
                default => response(''),
            };
        } catch (\Exception $e) {
            Log::error('Error handling button click', [
                'task_id' => $taskId,
                'action_id' => $action['action_id'],
                'error' => $e->getMessage(),
                'context' => $e->getTraceAsString(),
            ]);

            return response()->json([
                                        'response_type' => 'in_channel',
                                        'replace_original' => true,
                                        'text' => '❌ An error occurred while processing your request. Please try again.'
                                    ]);
        }
    }


    private function handleTaskCompleted($task, $user, $payload): JsonResponse
    {
        $task->markCompleted();

        // Notify executive
        $this->slackService->notifyExecutive($task, 'completed');

        Log::info('Task marked as completed', [
            'task_id' => $task->id,
            'completed_by' => $user['id'],
            'task_title' => $task->task_title
        ]);

        // If this was clicked from a follow-up message, update it to show completion
        if (isset($payload['message'])) {
            return response()->json([
                                        'response_type' => 'in_channel',
                                        'replace_original' => true,
                                        'blocks' => [
                                            [
                                                'type' => 'section',
                                                'text' => [
                                                    'type' => 'mrkdwn',
                                                    'text' => "✅ *Task Completed*\n\n*Task:* {$task->task_title}\n*Completed by:* <@{$task->assignee_slack_id}>\n*Completed on:* " . now()->format('M j, Y g:i A') . "\n\n*Originally assigned by:* <@{$task->executive_slack_id}>"
                                                ]
                                            ],
                                            [
                                                'type' => 'context',
                                                'elements' => [
                                                    [
                                                        'type' => 'mrkdwn',
                                                        'text' => "🎉 Task completed successfully! Executive has been notified."
                                                    ]
                                                ]
                                            ]
                                        ]
                                    ]);
        }

        // Fallback ephemeral response
        return response()->json([
                                    'response_type' => 'ephemeral',
                                    'text' => "✅ Task '*{$task->task_title}*' has been marked as completed!\n\n<@{$task->executive_slack_id}> has been notified of the completion."
                                ]);
    }

    private function handleStillWorking($task, $user, $triggerId): Application|Response|JsonResponse|ResponseFactory
    {
        $result = $this->slackService->openRescheduleModal($triggerId, $task->id);

        if (!$result) {
            return response()->json([
                                        'response_type' => 'ephemeral',
                                        'text' => '❌ Failed to open reschedule modal. Please try again.'
                                    ]);
        }

        return response('');
    }

    private function handleNeedHelp($task, $user, $triggerId): Application|Response|JsonResponse|ResponseFactory
    {
        $result = $this->slackService->openExtensionRequestModal($triggerId, $task->id);

        if (!$result) {
            return response()->json([
                                        'response_type' => 'ephemeral',
                                        'text' => '❌ Failed to open extension request modal. Please try again.'
                                    ]);
        }

        return response('');
    }

    private function handleRequestExtension($task, $user, $payload): Application|Response|JsonResponse|ResponseFactory
    {
        $triggerId = $payload['trigger_id'];
        // Check if there's already a pending extension request
        if ($task->hasPendingExtensionRequest()) {
            $this->sendSlackFollowup(
                $payload['response_url'],
                'There is a pending extension request found for this task.'
            );
            return response()->json('', 200);
        }

        $result = $this->slackService->openExtensionRequestModal($triggerId, $task->id);

        if (!$result) {
            return response()->json([
                                        'response_type' => 'ephemeral',
                                        'text' => '❌ Failed to open extension request modal. Please try again.'
                                    ]);
        }

        return response('');
    }

    private function handleRescheduleSubmission($values, $view): Application|Response|JsonResponse|ResponseFactory
    {
        $taskId = $view['private_metadata'];
        $task = TaskFollowup::query()->find($taskId);

        if (!$task) {
            return response()->json([
                                        'response_action' => 'errors',
                                        'errors' => [
                                            SlackBlockIdEnum::NEXT_FOLLOWUP->value => 'Task not found'
                                        ]
                                    ]);
        }

        $nextFollowupDays = $values[SlackBlockIdEnum::NEXT_FOLLOWUP->value][SlackActionIdEnum::NEXT_FOLLOWUP->value]['selected_option']['value'];
        $progressUpdate = $values[SlackBlockIdEnum::PROGRESS_UPDATE->value][SlackActionIdEnum::PROGRESS_UPDATE->value]['value'] ?? null;

        // Update task status and schedule next followup
        $task->updateStatus(TaskStatusEnum::IN_PROGRESS, $progressUpdate);
        $task->update([
                          'next_followup_at' => now()->addDays((int)$nextFollowupDays),
                          'followup_interval_days' => (int)$nextFollowupDays
                      ]);

        // Notify executive
        $message = $progressUpdate ? "Progress update: {$progressUpdate}" : "Task is still in progress";
        $this->slackService->notifyExecutive($task, 'progress_update', $message);

        Log::info('Task rescheduled', ['task_id' => $task->id, 'days' => $nextFollowupDays]);

        return response('');
    }

    private function handleHelpRequestSubmission($values, $view)
    {
        $taskId = $view['private_metadata'];
        $task = TaskFollowup::query()->find($taskId);

        if (!$task) {
            return response()->json([
                                        'response_action' => 'errors',
                                        'errors' => [
                                            SlackBlockIdEnum::HELP_DESCRIPTION->value => 'Task not found'
                                        ]
                                    ]);
        }

        $helpDescription = $values[SlackBlockIdEnum::HELP_DESCRIPTION->value][SlackActionIdEnum::HELP_DESCRIPTION->value]['value'];

        // Update task status
        $task->updateStatus(TaskStatusEnum::NEED_HELP, $helpDescription);

        // Notify executive immediately
        $this->slackService->notifyExecutive($task, 'help_needed', $helpDescription);

        Log::info('Help requested', ['task_id' => $task->id]);

        return response('');
    }

    private function handleExtensionRequestSubmission($values, $view)
    {
        $taskId = $view['private_metadata'];
        $task = TaskFollowup::query()->find($taskId);

        if (!$task) {
            return response('Task not found');
        }

        // Check again for pending request (double submission protection)
        if ($task->hasPendingExtensionRequest()) {
            Log::alert('Trying for another extension', []);
            return response()->json('', 200);
        }

        $newDueDate = $values[SlackBlockIdEnum::NEW_DUE_DATE->value][SlackBlockIdEnum::NEW_DUE_DATE->value]['selected_date'];
        $extensionReason = $values[SlackBlockIdEnum::EXTENSION_REASON->value][SlackActionIdEnum::EXTENSION_REASON->value]['value'];

        // Get employee info
        //$employeeInfo = $this->slackService->getUserInfo($task->assignee_slack_id);

        // Create new extension request
        $extensionRequest = TaskExtensionRequest::query()->create([
                                                             'task_followup_id' => $task->id,
                                                             'current_due_date' => $task->due_date,
                                                             'requested_due_date' => $newDueDate,
                                                             'extension_reason' => $extensionReason,
                                                             'requested_by_slack_id' => $task->assignee_slack_id,
                                                             'requested_by_name' => $task->assignee_slack_id
                                                         ]);

        // Update task status
        $task->update(['status' => TaskStatusEnum::EXTENSION_REQUESTED]);

        // Send approval request to executive with extension request ID
        $this->slackService->sendExtensionApprovalRequest($task, $extensionRequest);

        return response('');
    }


    private function handleApproveExtension($task, $user, $payload): JsonResponse
    {
        // Get the pending extension request
        $extensionRequest = $task->pendingExtensionRequest;

        if (!$extensionRequest) {
            $this->sendSlackFollowup(
                $payload['response_url'],
                '❌ No pending extension request found for this task.'
            );
            return response()->json('', 200);
        }

        // Extract extension details from the Slack message payload
        $messageText = $payload['message']['blocks'][0]['text']['text'];

        // Parse the message text to extract details
        preg_match('/\*Current Due Date:\* (.+?)\\n/', $messageText, $currentDueMatches);
        preg_match('/\*Requested Due Date:\* (.+?)\\n/', $messageText, $requestedDueMatches);
        preg_match('/\*Reason:\*\\n(.+?)$/', $messageText, $reasonMatches);

        $currentDueDate = $currentDueMatches[1] ?? $task->due_date->format('M j, Y');
        $requestedDueDate = $requestedDueMatches[1] ?? 'Unknown';
        $extensionReason = trim($reasonMatches[1] ?? 'No reason provided');

        // Approve the extension request
        $extensionRequest->approve($user);

        // Update task status
        $task->update(['status' => TaskStatusEnum::IN_PROGRESS]);

        // Notify employee
        $this->slackService->notifyEmployee($task, 'extension_approved');

        Log::info('Extension approved', [
            'task_id' => $task->id,
            'extension_request_id' => $extensionRequest->id,
            'new_due_date' => $extensionRequest->requested_due_date
        ]);

        // Return updated message blocks to replace the original message
        return response()->json([
                                    'response_type' => 'in_channel',
                                    'replace_original' => true,
                                    'blocks' => [
                                        [
                                            'type' => 'section',
                                            'text' => [
                                                'type' => 'mrkdwn',
                                                'text' => "📅 ✅ *Extension Request #" . $extensionRequest->id . " Approved*\n\n*Task:* {$task->task_title}\n*Employee:* <@{$task->assignee_slack_id}>\n*Original Due Date:* {$currentDueDate}\n*New Due Date:* {$requestedDueDate}\n*Reason:* {$extensionReason}\n\n*Approved by:* <@{$user['id']}>"
                                            ]
                                        ],
                                        [
                                            'type' => 'context',
                                            'elements' => [
                                                [
                                                    'type' => 'mrkdwn',
                                                    'text' => "✅ Extension approved and employee has been notified • " . now()->format('M j, Y g:i A')
                                                ]
                                            ]
                                        ]
                                    ]
                                ]);
    }

    private function handleDenyExtension($task, $user): JsonResponse
    {
        $requestedDueDate = $task->requested_due_date->format('M j, Y');
        $extensionReason = $task->extension_reason;

        // Notify employee
        $this->slackService->notifyEmployee($task, 'extension_denied');

        Log::info('Extension denied', ['task_id' => $task->id]);

        // Return updated message blocks to replace the original message
        return response()->json([
                                    'response_type' => 'in_channel',
                                    'replace_original' => true,
                                    'blocks' => [
                                        [
                                            'type' => 'section',
                                            'text' => [
                                                'type' => 'mrkdwn',
                                                'text' => "📅 ❌ *Extension Request Denied*\n\n*Task:* {$task->task_title}\n*Employee:* <@{$task->assignee_slack_id}>\n*Due Date Remains:* {$task->due_date->format('M j, Y')}\n*Requested Date:* {$requestedDueDate}\n*Reason:* {$extensionReason}\n\n*Denied by:* <@{$user['id']}>"
                                            ]
                                        ],
                                        [
                                            'type' => 'context',
                                            'elements' => [
                                                [
                                                    'type' => 'mrkdwn',
                                                    'text' => "❌ Extension denied and employee has been notified • " . now()->format('M j, Y g:i A')
                                                ]
                                            ]
                                        ]
                                    ]
                                ]);
    }

    /**
     * Get task dashboard for executives
     */
    public function handleTaskStatusCommand(Request $request): JsonResponse
    {
        $userId = $request->input('user_id');

        $tasks = TaskFollowup::query()->byExecutive($userId)
                             ->active()
                             ->orderBy('due_date')
                             ->get();

        $message = $this->slackService->formatTaskDashboard($tasks);

        Log::info('Task status requested', ['user_id' => $userId, 'task_count' => $tasks->count()]);

        return response()->json([
                                    'response_type' => 'ephemeral',
                                    'text' => $message
                                ]);
    }


    /**
     * Send a follow-up message using Slack's response_url
     */
    private function sendSlackFollowup($responseUrl, $text, $ephemeral = true)
    {
        try {
            Http::timeout(5)->post($responseUrl, [
                'response_type' => $ephemeral ? 'ephemeral' : 'in_channel',
                'text' => $text,
                'replace_original' => false
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send Slack follow-up message', [
                'error' => $e->getMessage(),
                'text' => $text
            ]);
        }
    }
}
