<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Enums\ExtensionStatusEnum;
use Illuminate\Database\Eloquent\SoftDeletes;

class TaskExtensionRequest extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'task_followup_id',
        'current_due_date',
        'requested_due_date',
        'extension_reason',
        'status',
        'requested_by_slack_id',
        'requested_by_name',
        'decided_by_slack_id',
        'decided_by_name',
        'decided_at'
    ];

    protected $casts = [
        'current_due_date' => 'date',
        'requested_due_date' => 'date',
        'decided_at' => 'datetime',
        'status' => ExtensionStatusEnum::class,
    ];

    public function task()
    {
        return $this->belongsTo(TaskFollowup::class, 'task_followup_id');
    }

    public function scopePending($query)
    {
        return $query->where('status', ExtensionStatusEnum::PENDING);
    }

    public function approve($decidedBy)
    {
        $this->update([
                          'status' => ExtensionStatusEnum::APPROVED,
                          'decided_by_slack_id' => $decidedBy['id'],
                          'decided_by_name' => $decidedBy['name'] ?? $decidedBy['username'],
                          'decided_at' => now()
                      ]);

        // Update the main task's due date
        $this->task->update(['due_date' => $this->requested_due_date]);
    }

    public function deny($decidedBy)
    {
        $this->update([
                          'status' => ExtensionStatusEnum::DENIED,
                          'decided_by_slack_id' => $decidedBy['id'],
                          'decided_by_name' => $decidedBy['name'] ?? $decidedBy['username'],
                          'decided_at' => now()
                      ]);
    }
}
