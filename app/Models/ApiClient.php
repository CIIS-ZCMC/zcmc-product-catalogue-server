<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

class ApiClient extends Model
{
    protected $fillable = [
        'name',
        'system_code',
        'description',
        'key_prefix',
        'key_hash',
        'is_active',
        'rate_limit_per_minute',
        'allowed_ips',
        'expires_at',
        'requests_count',
        'last_used_at',
        'last_used_ip',
        'created_by',
    ];

    protected $hidden = [
        'key_hash',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'rate_limit_per_minute' => 'integer',
        'allowed_ips' => 'array',
        'expires_at' => 'datetime',
        'requests_count' => 'integer',
        'last_used_at' => 'datetime',
    ];

    protected $appends = [
        'is_expired',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getIsExpiredAttribute(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Generate a high-entropy plaintext API key for external systems.
     */
    public static function generatePlainKey(): string
    {
        return 'zcmc_api_'.Str::random(40);
    }

    /**
     * Extract the display prefix shown to administrators (never the full key).
     */
    public static function prefixFromKey(string $plainKey): string
    {
        return substr($plainKey, 0, 16);
    }

    /**
     * Hash the API key with SHA-256 before persistence or lookup.
     */
    public static function hashKey(string $plainKey): string
    {
        return hash('sha256', $plainKey);
    }

    /**
     * Check whether the given client IP is permitted by this client's allowlist.
     */
    public function allowsIp(?string $ip): bool
    {
        $allowlist = array_values(array_filter($this->allowed_ips ?? [], fn ($entry) => is_string($entry) && trim($entry) !== ''));
        if (empty($allowlist)) {
            return true;
        }

        if (empty($ip)) {
            return false;
        }

        return IpUtils::checkIp($ip, $allowlist);
    }
}
