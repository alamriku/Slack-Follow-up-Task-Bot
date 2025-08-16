<?php

use App\Http\Controllers\Api\V1\SlackController;
use Illuminate\Support\Facades\Route;

// Health check endpoint
Route::get('/slack/health', function() {
    return response()->json([
                                'status' => 'ok',
                                'timestamp' => now()->toISOString(),
                                'app' => config('app.name', 'WPPOOL Slack Bot')
                            ]);
});

Route::prefix('/v1')->group(function() {
    // Slack Events API endpoint (with middleware for signature verification)
    Route::post('/slack/events', [SlackController::class, 'handleEvents'])
         ->middleware('verify.slack');

// Slack Slash Commands (with middleware for signature verification)
    Route::post('/slack/commands/follow-up', [SlackController::class, 'handleFollowUpCommand'])
         ->middleware('verify.slack');

    Route::post('/slack/commands/task-status', [SlackController::class, 'handleTaskStatusCommand'])
         ->middleware('verify.slack');

// Interactive Components - Button clicks, Modal submissions (with middleware)
    Route::post('/slack/interactive', [SlackController::class, 'handleInteractiveComponent'])
         ->middleware('verify.slack');

});

// Development/Testing endpoints (only available in local environment)
if (app()->environment('local')) {
    Route::get('/slack/test', function() {
        return response()->json([
                                    'message' => 'Slack bot test endpoint',
                                    'config' => [
                                        'bot_token_set' => !empty(config('services.follow-up-slack.bot_token')),
                                        'signing_secret_set' => !empty(config('services.follow-up-slack.signing_secret')),
                                        'verify_requests' => config('services.follow-up-slack.verify_requests'),
                                    ]
                                ]);
    });
}
