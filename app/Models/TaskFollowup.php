<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Enums\TaskStatusEnum;
use App\Enums\TaskPriorityEnum;
use Illuminate\Database\Eloquent\SoftDeletes;

class TaskFollowup extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'task_title',
        'task_description',
        'assignee_slack_id',
        'assignee_name',
        'executive_slack_id',
        'executive_name',
        'channel_id',
        'thread_ts',
        'created_from_message',
        'original_message_ts',
        'original_message_text',
        'original_message_permalink',
        'custom_message',
        'mentioned_users',
        'post_in_thread',
        'due_date',
        'followup_interval_days',
        'next_followup_at',
        'last_followup_at',
        'followup_count',
        'status',
        'priority',
        'project_category',
        'latest_update',
        'last_status_update',
        'timezone',
        'deadline_reminder_enabled',    // NEW
        'deadline_reminder_sent'        // NEW
    ];

    protected $casts = [
        'due_date' => 'date',
        'next_followup_at' => 'datetime',
        'last_followup_at' => 'datetime',
        'last_status_update' => 'datetime',
        'requested_due_date' => 'date',
        'status' => TaskStatusEnum::class,
        'priority' => TaskPriorityEnum::class,
        'mentioned_users' => 'array',
        'deadline_reminder_enabled' => 'boolean',    // NEW
        'deadline_reminder_sent' => 'boolean'        // NEW
    ];

    // Scopes
    public function scopePendingFollowup($query)
    {
        return $query->where('next_followup_at', '<=', now())
                     ->whereIn('status', [
                         TaskStatusEnum::PENDING,
                         TaskStatusEnum::IN_PROGRESS,
                         TaskStatusEnum::NEED_HELP
                     ]);
    }

    // NEW: Scope for deadline reminders (due tomorrow and reminder not sent yet)
    public function scopeNeedingDeadlineReminder($query)
    {
        return $query->where('deadline_reminder_enabled', true)
                     ->where('deadline_reminder_sent', false)
                     ->where('due_date', now()->addDay()->toDateString())
                     ->whereNotIn('status', [
                         TaskStatusEnum::COMPLETED,
                         TaskStatusEnum::CANCELLED
                     ]);
    }

    public function scopeByExecutive($query, $executiveId)
    {
        return $query->where('executive_slack_id', $executiveId);
    }

    public function scopeActive($query)
    {
        return $query->whereNotIn('status', [
            TaskStatusEnum::COMPLETED,
            TaskStatusEnum::CANCELLED
        ]);
    }

    // Methods
    public function isOverdue(): bool
    {
        return $this->due_date->isPast() &&
            !in_array($this->status, [TaskStatusEnum::COMPLETED, TaskStatusEnum::CANCELLED]);
    }

    public function scheduleNextFollowup(): void
    {
        $this->next_followup_at = now()->addDays($this->followup_interval_days);
        $this->save();
    }

    public function markCompleted(): void
    {
        $this->update([
                          'status' => TaskStatusEnum::COMPLETED,
                          'last_status_update' => now(),
                          'next_followup_at' => null
                      ]);
    }

    public function updateStatus(TaskStatusEnum $status, $message = null): void
    {
        $this->update([
                          'status' => $status,
                          'latest_update' => $message,
                          'last_status_update' => now()
                      ]);
    }

    public function extensionRequests()
    {
        return $this->hasMany(TaskExtensionRequest::class);
    }

    public function pendingExtensionRequest()
    {
        return $this->hasOne(TaskExtensionRequest::class)->pending();
    }

    public function hasPendingExtensionRequest(): bool
    {
        return $this->pendingExtensionRequest()->exists();
    }

    public function getLatestExtensionRequest()
    {
        return $this->extensionRequests()->latest()->first();
    }

    // NEW: Mark deadline reminder as sent
    public function markDeadlineReminderSent(): void
    {
        $this->update(['deadline_reminder_sent' => true]);
    }
}
