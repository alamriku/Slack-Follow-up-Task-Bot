<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('task_extension_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_followup_id')->constrained('task_followups')->cascadeOnDelete();
            $table->date('current_due_date'); // Due date when extension was requested
            $table->date('requested_due_date');
            $table->text('extension_reason');
            $table->enum('status', ['pending', 'approved', 'denied'])->default('pending');
            $table->string('requested_by_slack_id');
            $table->string('requested_by_name');
            $table->string('decided_by_slack_id')->nullable();
            $table->string('decided_by_name')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_extension_requests');
    }
};
