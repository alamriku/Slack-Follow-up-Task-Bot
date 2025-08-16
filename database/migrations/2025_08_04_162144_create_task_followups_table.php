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
        Schema::create('task_followups', function (Blueprint $table) {
            $table->id();
            $table->string('task_title');
            $table->text('task_description');
            // Enhanced follow-up fields
            $table->text('custom_message')->nullable();
            //$table->boolean('mention_on_due_date')->default(false);
            $table->text('mentioned_users')->nullable(); // JSON array of user IDs
            //$table->boolean('due_date_mention_sent')->default(false);
            // Message context fields
            $table->string('original_message_ts')->nullable();
            $table->text('original_message_text')->nullable();
            $table->string('original_message_permalink')->nullable();
            $table->boolean('created_from_message')->default(false);

            $table->string('assignee_slack_id');
            $table->string('assignee_name');
            $table->string('executive_slack_id'); // Changed from assigner
            $table->string('executive_name');
            $table->string('channel_id');
            $table->string('thread_ts')->nullable();
            // Thread management
            $table->boolean('post_in_thread')->default(true);
            // Task scheduling
            $table->date('due_date'); // Task deadline
            $table->integer('followup_interval_days')->default(2); // How often to follow up
            // Custom follow-up date support
            $table->dateTime('next_followup_at')->nullable();
            $table->dateTime('last_followup_at')->nullable();
            $table->integer('followup_count')->default(0);

            // Task management
            $table->enum('status', ['pending', 'in_progress', 'completed', 'need_help', 'extension_requested', 'cancelled'])->default('pending');
            $table->enum('priority', ['low', 'medium', 'high'])->default('medium');
            $table->string('project_category')->nullable();

            // Status updates
            $table->text('latest_update')->nullable(); // Employee's latest status message
            $table->dateTime('last_status_update')->nullable();

            $table->string('timezone')->default('UTC');
            $table->softDeletes();
            $table->timestamps();

            $table->boolean('deadline_reminder_enabled')->default(false);
            $table->boolean('deadline_reminder_sent')->default(false);
            // Indexes for better performance
            $table->index(['status', 'next_followup_at']);
            $table->index(['executive_slack_id', 'status']);
            $table->index('assignee_slack_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_followups');
    }
};
