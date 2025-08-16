<?php

// Updated ProcessTaskFollowupsCommand.php

namespace App\Console\Commands;

use App\Models\TaskFollowup;
use App\Services\SlackService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ProcessTaskFollowupsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'follow-up-slack-app:process-task-followups-command';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process task follow-ups and send due date notifications';

    protected SlackService $slackService;

    public function __construct(SlackService $slackService)
    {
        parent::__construct();
        $this->slackService = $slackService;
    }

    public function handle()
    {
        $this->info('Processing task follow-ups and notifications...');

        // Process regular follow-ups
        $this->processFollowups();

        // NEW: Process 24h deadline reminders
        $this->processDeadlineReminders();

        // Process due date notifications
        $this->processDueDateNotifications();

        // Check for overdue tasks
        $this->processOverdueTasks();

        $this->info('Task processing completed.');
    }

    private function processFollowups()
    {
        $this->info('Processing follow-up reminders...');

        $pendingTasks = TaskFollowup::pendingFollowup()->get();

        $processed = 0;
        foreach ($pendingTasks as $task) {
            try {
                // Send follow-up message (will automatically post in thread if applicable)
                $this->slackService->sendFollowupMessage($task);

                // Schedule next follow-up
                $task->scheduleNextFollowup();

                $processed++;
                $this->info("Sent follow-up for task: {$task->task_title} " .
                            ($task->post_in_thread ? "(in thread)" : "(new message)"));

            } catch (\Exception $e) {
                Log::alert('Failed Process Task Command', ['message'=> $e->getMessage(), 'context' => $e->getTraceAsString()]);
                $this->error("Failed to process follow-up for task {$task->id}: " . $e->getMessage());
            }
        }

        $this->info("Processed {$processed} follow-up reminders");
    }

    private function processDueDateNotifications()
    {
        $this->info('Processing due date notifications...');

        // Get tasks that are due today and have custom messages with mentions
        $dueTasks = TaskFollowup::query()
                                ->where('due_date', today())
                                ->active()
                                ->get();

        $processed = 0;
        foreach ($dueTasks as $task) {
            try {
                // Log what we're about to process
                $this->info("Processing due date notification for task {$task->id}: {$task->task_title}");

                // Send due date notification with mentions
                $result = $this->slackService->sendDueDateNotification($task);

                if ($result) {
                    $processed++;
                    $this->info("✅ Sent due date notification for task: {$task->task_title}");
                } else {
                    $this->warn("⚠️ No notification sent for task: {$task->task_title} (no custom message or mentions)");
                }

            } catch (\Exception $e) {
                Log::alert('Failed Process Task Command', ['message'=> $e->getMessage(), 'context' => $e->getTraceAsString()]);
                $this->error("❌ Failed to send due date notification for task {$task->id}: " . $e->getMessage());
            }
        }

        if ($dueTasks->count() === 0) {
            $this->info("No tasks due today with custom messages found.");
        } else {
            $this->info("Processed {$processed}/{$dueTasks->count()} due date notifications");
        }
    }

    private function processOverdueTasks()
    {
        $this->info('Checking for overdue tasks...');

        $overdueTasks = TaskFollowup::query()
                                    ->active()
                                    ->where('due_date', '<', now()->toDateString())
                                    ->where('status', '!=', 'completed')
                                    ->get();

        foreach ($overdueTasks as $task) {
            try {
                // Notify executive about overdue task
                $this->slackService->notifyExecutiveOverdue($task);

                $this->warn("Notified executive about overdue task: {$task->task_title}");
            } catch (\Exception $e) {
                Log::alert('Failed Process Task Command', ['message'=> $e->getMessage(), 'context' => $e->getTraceAsString()]);
                $this->error("Failed to notify about overdue task {$task->id}: " . $e->getMessage());
            }
        }

        if ($overdueTasks->count() > 0) {
            $this->warn("Found {$overdueTasks->count()} overdue tasks");
        } else {
            $this->info("No overdue tasks found");
        }
    }

    // NEW: Process 24h deadline reminders
    private function processDeadlineReminders()
    {
        $this->info('Processing 24h deadline reminders...');

        // Get tasks that are due tomorrow, have reminder enabled, and haven't been sent yet
        $reminderTasks = TaskFollowup::query()->needingDeadlineReminder()->get();

        $processed = 0;
        foreach ($reminderTasks as $task) {
            try {
                $this->info("Sending deadline reminder for task {$task->id}: {$task->task_title}");

                // Send 24h deadline reminder to assignee
                $result = $this->slackService->sendDeadlineReminder($task);

                if ($result) {
                    // Mark reminder as sent
                    $task->markDeadlineReminderSent();
                    $processed++;
                    $this->info("✅ Sent deadline reminder for task: {$task->task_title}");
                } else {
                    $this->error("❌ Failed to send deadline reminder for task: {$task->task_title}");
                }

            } catch (\Exception $e) {
                Log::alert('Failed to send deadline reminder', [
                    'message' => $e->getMessage(),
                    'context' => $e->getTraceAsString(),
                    'task_id' => $task->id
                ]);
                $this->error("❌ Failed to send deadline reminder for task {$task->id}: " . $e->getMessage());
            }
        }

        if ($reminderTasks->count() === 0) {
            $this->info("No tasks need 24h deadline reminders.");
        } else {
            $this->info("Processed {$processed}/{$reminderTasks->count()} deadline reminders");
        }
    }
}
