<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates external system requests to /api/v1/* via X-API-Key or Bearer token,
 * enforcing active status, expiration, IP allowlisting, and per-client rate limits.
 */
class AuthenticateApiClient
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $rawKey = $this->extractApiKey($request);
        if (empty($rawKey)) {
            return response()->json([
                'message' => 'Missing API key. Supply X-API-Key header or Authorization: Bearer token.',
            ], 401);
        }

        $client = ApiClient::where('key_hash', ApiClient::hashKey($rawKey))->first();
        if (! $client) {
            return response()->json([
                'message' => 'Invalid API key.',
            ], 401);
        }

        if (! $client->is_active) {
            return response()->json([
                'message' => 'This API key has been deactivated.',
            ], 403);
        }

        if ($client->is_expired) {
            return response()->json([
                'message' => 'This API key has expired.',
            ], 403);
        }

        if (! $client->allowsIp($request->ip())) {
            return response()->json([
                'message' => 'Client IP address is not authorized for this API key.',
            ], 403);
        }

        $limit = max(1, (int) ($client->rate_limit_per_minute ?: 120));
        $limiterKey = 'external_api_client:'.$client->id;

        if (RateLimiter::tooManyAttempts($limiterKey, $limit)) {
            $retryAfter = RateLimiter::availableIn($limiterKey);

            return response()->json([
                'message' => "Rate limit exceeded. Maximum {$limit} requests per minute allowed.",
                'retry_after_seconds' => $retryAfter,
            ], 429)->withHeaders([
                'Retry-After' => (string) $retryAfter,
                'X-RateLimit-Limit' => (string) $limit,
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        RateLimiter::hit($limiterKey, 60);
        $remaining = RateLimiter::remaining($limiterKey, $limit);

        ApiClient::whereKey($client->id)->update([
            'requests_count' => DB::raw('requests_count + 1'),
            'last_used_at' => now(),
            'last_used_ip' => $request->ip(),
        ]);

        $request->attributes->set('api_client', $client);

        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) max(0, $remaining));

        return $response;
    }

    private function extractApiKey(Request $request): ?string
    {
        $headerKey = $request->header('X-API-Key');
        if (is_string($headerKey) && trim($headerKey) !== '') {
            return trim($headerKey);
        }

        $bearer = $request->bearerToken();
        if (is_string($bearer) && trim($bearer) !== '') {
            return trim($bearer);
        }

        return null;
    }
}
