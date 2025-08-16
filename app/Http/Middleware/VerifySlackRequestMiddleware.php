<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifySlackRequestMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param Closure(Request): (Response) $next
     */
    public function handle(Request $request, Closure $next)
    {
        // Skip verification in local development
        if (app()->environment('local') && !config('services.follow-up-slack.verify_requests', true)) {
            return $next($request);
        }

        $signingSecret = config('services.follow-up-slack.signing_secret');

        if (!$signingSecret) {
            Log::error('Slack signing secret not configured');
            return response('Slack signing secret not configured', 500);
        }

        $timestamp = $request->header('X-Slack-Request-Timestamp');
        $signature = $request->header('X-Slack-Signature');

        if (!$timestamp || !$signature) {
            Log::warning('Missing Slack verification headers', [
                'timestamp' => $timestamp,
                'signature' => $signature ? 'present' : 'missing'
            ]);
            return response('Missing verification headers', 400);
        }

        // Check timestamp to prevent replay attacks (5 minutes tolerance)
        $timeDiff = abs(time() - $timestamp);
        if ($timeDiff > 300) {
            Log::alert('Slack request timestamp too old', [
                'timestamp' => $timestamp,
                'current_time' => time(),
                'diff' => $timeDiff
            ]);
            return response('Request timestamp too old', 400);
        }

        // Verify signature using signing secret
        $body = $request->getContent();
        $baseString = 'v0:' . $timestamp . ':' . $body;
        $expectedSignature = 'v0=' . hash_hmac('sha256', $baseString, $signingSecret);

        if (!hash_equals($expectedSignature, $signature)) {
            Log::alert('Invalid Slack request signature', [
                'expected' => $expectedSignature,
                'received' => $signature,
                'body_length' => strlen($body)
            ]);
            return response('Invalid signature', 401);
        }

        Log::alert('Slack request verified successfully');

        return $next($request);
    }
}
