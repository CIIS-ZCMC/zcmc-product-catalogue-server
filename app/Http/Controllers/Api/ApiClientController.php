<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\ApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Administrator management of external REST API keys and client integrations.
 */
class ApiClientController extends Controller
{
    /**
     * List all registered external API clients.
     */
    public function index(): JsonResponse
    {
        $clients = ApiClient::orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $clients,
        ]);
    }

    /**
     * Create a new API client and issue a one-time plaintext API key.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'system_code' => 'nullable|string|max:60',
            'description' => 'nullable|string|max:1000',
            'rate_limit_per_minute' => 'nullable|integer|min:10|max:5000',
            'allowed_ips' => 'nullable|array',
            'allowed_ips.*' => 'string|max:45',
            'expires_at' => 'nullable|date',
            'is_active' => 'nullable|boolean',
        ]);

        $plainKey = ApiClient::generatePlainKey();

        $client = ApiClient::create([
            'name' => trim($validated['name']),
            'system_code' => ! empty($validated['system_code']) ? strtoupper(trim($validated['system_code'])) : null,
            'description' => ! empty($validated['description']) ? trim($validated['description']) : null,
            'key_prefix' => ApiClient::prefixFromKey($plainKey),
            'key_hash' => ApiClient::hashKey($plainKey),
            'is_active' => $validated['is_active'] ?? true,
            'rate_limit_per_minute' => $validated['rate_limit_per_minute'] ?? 120,
            'allowed_ips' => $this->normalizeAllowedIps($validated['allowed_ips'] ?? null),
            'expires_at' => $validated['expires_at'] ?? null,
            'created_by' => $request->user()?->id,
        ]);

        ActivityLog::record(
            'API_CLIENT_CREATED',
            "Created external API client: {$client->name}".($client->system_code ? " ({$client->system_code})" : ''),
            'ApiClient',
            $client->id,
            $client->system_code ?: $client->name,
            null,
            [
                'name' => $client->name,
                'system_code' => $client->system_code,
                'key_prefix' => $client->key_prefix,
                'rate_limit_per_minute' => $client->rate_limit_per_minute,
                'is_active' => $client->is_active,
            ]
        );

        return response()->json([
            'message' => 'API key created successfully.',
            'client' => $client->fresh(),
            'plain_text_key' => $plainKey,
        ], 201);
    }

    /**
     * Update an existing API client configuration (supports partial updates such as toggling is_active).
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $client = ApiClient::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:120',
            'system_code' => 'sometimes|nullable|string|max:60',
            'description' => 'sometimes|nullable|string|max:1000',
            'rate_limit_per_minute' => 'sometimes|integer|min:10|max:5000',
            'allowed_ips' => 'sometimes|nullable|array',
            'allowed_ips.*' => 'string|max:45',
            'expires_at' => 'sometimes|nullable|date',
            'is_active' => 'sometimes|boolean',
        ]);

        $oldValues = $client->only([
            'name', 'system_code', 'description', 'rate_limit_per_minute', 'allowed_ips', 'expires_at', 'is_active',
        ]);

        if (array_key_exists('name', $validated)) {
            $validated['name'] = trim($validated['name']);
        }
        if (array_key_exists('system_code', $validated)) {
            $validated['system_code'] = ! empty($validated['system_code'])
                ? strtoupper(trim($validated['system_code']))
                : null;
        }
        if (array_key_exists('description', $validated)) {
            $validated['description'] = ! empty($validated['description'])
                ? trim($validated['description'])
                : null;
        }
        if (array_key_exists('allowed_ips', $validated)) {
            $validated['allowed_ips'] = $this->normalizeAllowedIps($validated['allowed_ips']);
        }

        $client->update($validated);
        $fresh = $client->fresh();

        $newValues = $fresh->only([
            'name', 'system_code', 'description', 'rate_limit_per_minute', 'allowed_ips', 'expires_at', 'is_active',
        ]);

        ActivityLog::record(
            'API_CLIENT_UPDATED',
            "Updated external API client: {$fresh->name}",
            'ApiClient',
            $fresh->id,
            $fresh->system_code ?: $fresh->name,
            $oldValues,
            $newValues
        );

        return response()->json([
            'message' => 'API client updated successfully.',
            'client' => $fresh,
        ]);
    }

    /**
     * Rotate an API client's key, immediately invalidating the previous key.
     */
    public function rotate(int $id): JsonResponse
    {
        $client = ApiClient::findOrFail($id);
        $oldPrefix = $client->key_prefix;

        $plainKey = ApiClient::generatePlainKey();
        $client->update([
            'key_prefix' => ApiClient::prefixFromKey($plainKey),
            'key_hash' => ApiClient::hashKey($plainKey),
        ]);

        $fresh = $client->fresh();

        ActivityLog::record(
            'API_KEY_ROTATED',
            "Rotated API key for external client: {$fresh->name}",
            'ApiClient',
            $fresh->id,
            $fresh->system_code ?: $fresh->name,
            ['key_prefix' => $oldPrefix],
            ['key_prefix' => $fresh->key_prefix]
        );

        return response()->json([
            'message' => 'API key rotated successfully.',
            'client' => $fresh,
            'plain_text_key' => $plainKey,
        ]);
    }

    /**
     * Permanently revoke and delete an API client.
     */
    public function destroy(int $id): JsonResponse
    {
        $client = ApiClient::findOrFail($id);
        $snapshot = $client->only(['id', 'name', 'system_code', 'key_prefix']);

        $client->delete();

        ActivityLog::record(
            'API_CLIENT_DELETED',
            "Deleted external API client: {$snapshot['name']}",
            'ApiClient',
            $snapshot['id'],
            $snapshot['system_code'] ?: $snapshot['name'],
            $snapshot,
            null
        );

        return response()->json([
            'message' => 'API client deleted successfully.',
        ]);
    }

    /**
     * Trim and deduplicate IP allowlist entries, returning null when empty.
     *
     * @param  array<int, string>|null  $ips
     * @return array<int, string>|null
     */
    private function normalizeAllowedIps(?array $ips): ?array
    {
        if (empty($ips)) {
            return null;
        }

        $cleaned = array_values(array_unique(array_filter(
            array_map(fn ($ip) => trim((string) $ip), $ips),
            fn ($ip) => $ip !== ''
        )));

        return empty($cleaned) ? null : $cleaned;
    }
}
