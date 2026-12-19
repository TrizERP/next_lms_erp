<?php

namespace App\Services\AI\Pipeline;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Database-backed key/value state and distributed lock store shared across local and live servers
 * connected to the same database, with transparent fallback to Laravel's Cache store in minimal test setups.
 */
final class SharedPipelineStore
{
    public const STATE_TABLE = 'ai_pipeline_shared_state';
    public const LOCK_TABLE = 'ai_pipeline_shared_locks';

    /** @var array<int, bool> */
    private static array $verifiedConnections = [];

    public static function resetSchemaCacheForTests(): void
    {
        self::$verifiedConnections = [];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::ensureTables()) {
            try {
                $row = DB::table(self::STATE_TABLE)->where('state_key', $key)->first(['state_value', 'expires_at']);
                if ($row !== null) {
                    if ($row->expires_at !== null && (int) $row->expires_at <= time()) {
                        DB::table(self::STATE_TABLE)->where('state_key', $key)->delete();
                    } else {
                        $decoded = json_decode((string) $row->state_value, true);
                        if (json_last_error() === JSON_ERROR_NONE) {
                            return $decoded;
                        }
                    }
                }
            } catch (Throwable) {
            }
        }

        $cached = Cache::get($key);
        if ($cached !== null) {
            // Migrate existing host cache entries into shared DB automatically on first read.
            if (self::ensureTables()) {
                self::writeDb($key, $cached, null);
            }

            return $cached;
        }

        return $default;
    }

    public static function put(string $key, mixed $value, ?int $ttlSeconds = null): void
    {
        $expiresAt = $ttlSeconds !== null ? time() + max(1, $ttlSeconds) : null;
        if (self::ensureTables()) {
            self::writeDb($key, $value, $expiresAt);
        }

        if ($ttlSeconds === null) {
            Cache::forever($key, $value);
        } else {
            Cache::put($key, $value, $ttlSeconds);
        }
    }

    public static function add(string $key, mixed $value, ?int $ttlSeconds = null): bool
    {
        if (self::ensureTables()) {
            try {
                $now = time();
                $expiresAt = $ttlSeconds !== null ? $now + max(1, $ttlSeconds) : null;
                $encoded = json_encode($value);
                if ($encoded !== false) {
                    DB::table(self::STATE_TABLE)
                        ->where('state_key', $key)
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<=', $now)
                        ->delete();

                    $inserted = DB::table(self::STATE_TABLE)->insertOrIgnore([
                        'state_key' => $key,
                        'state_value' => $encoded,
                        'expires_at' => $expiresAt,
                        'updated_at' => date('Y-m-d H:i:s', $now),
                    ]);
                    if ($inserted === 1) {
                        if ($ttlSeconds === null) {
                            Cache::forever($key, $value);
                        } else {
                            Cache::put($key, $value, $ttlSeconds);
                        }

                        return true;
                    }

                    return false;
                }
            } catch (Throwable) {
            }
        }

        return $ttlSeconds === null ? Cache::add($key, $value, 315360000) : Cache::add($key, $value, $ttlSeconds);
    }

    public static function has(string $key): bool
    {
        return self::get($key) !== null;
    }

    public static function pull(string $key, mixed $default = null): mixed
    {
        $value = self::get($key, $default);
        self::forget($key);

        return $value;
    }

    public static function forget(string $key): void
    {
        if (self::ensureTables()) {
            try {
                DB::table(self::STATE_TABLE)->where('state_key', $key)->delete();
            } catch (Throwable) {
            }
        }

        Cache::forget($key);
    }

    /**
     * Acquire a named lease stored in the shared database so two hosts never race on the same school/chapter.
     *
     * @return object{get:callable():bool,release:callable():void,forceRelease:callable():void}
     */
    public static function lock(string $name, int $seconds): object
    {
        if (! self::ensureTables()) {
            return Cache::lock($name, $seconds);
        }

        return new class ($name, max(1, $seconds)) {
            private string $token;

            public function __construct(
                private readonly string $name,
                private readonly int $seconds,
            ) {
                $this->token = (string) Str::uuid();
            }

            public function get(): bool
            {
                $now = time();
                try {
                    DB::table(SharedPipelineStore::LOCK_TABLE)
                        ->where('lock_name', $this->name)
                        ->where('expires_at', '<=', $now)
                        ->delete();

                    DB::table(SharedPipelineStore::LOCK_TABLE)->insert([
                        'lock_name' => $this->name,
                        'owner_token' => $this->token,
                        'expires_at' => $now + $this->seconds,
                    ]);

                    return true;
                } catch (Throwable) {
                    return false;
                }
            }

            public function release(): void
            {
                try {
                    DB::table(SharedPipelineStore::LOCK_TABLE)
                        ->where('lock_name', $this->name)
                        ->where('owner_token', $this->token)
                        ->delete();
                } catch (Throwable) {
                }
            }

            public function forceRelease(): void
            {
                try {
                    DB::table(SharedPipelineStore::LOCK_TABLE)
                        ->where('lock_name', $this->name)
                        ->delete();
                } catch (Throwable) {
                }
            }
        };
    }

    private static function writeDb(string $key, mixed $value, ?int $expiresAt): void
    {
        try {
            $encoded = json_encode($value);
            if ($encoded === false) {
                return;
            }
            $nowStr = date('Y-m-d H:i:s');
            $updated = DB::table(self::STATE_TABLE)
                ->where('state_key', $key)
                ->update([
                    'state_value' => $encoded,
                    'expires_at' => $expiresAt,
                    'updated_at' => $nowStr,
                ]);
            if ($updated === 0) {
                DB::table(self::STATE_TABLE)->insertOrIgnore([
                    'state_key' => $key,
                    'state_value' => $encoded,
                    'expires_at' => $expiresAt,
                    'updated_at' => $nowStr,
                ]);
            }
        } catch (Throwable) {
        }
    }

    private static function ensureTables(): bool
    {
        try {
            $conn = DB::connection();
            $connId = spl_object_id($conn);
            if (isset(self::$verifiedConnections[$connId])) {
                return true;
            }

            if (! Schema::hasTable(self::STATE_TABLE)) {
                Schema::create(self::STATE_TABLE, function (Blueprint $table) {
                    $table->string('state_key', 160)->primary();
                    $table->longText('state_value');
                    $table->unsignedInteger('expires_at')->nullable()->index();
                    $table->timestamp('updated_at')->nullable();
                });
            }
            if (! Schema::hasTable(self::LOCK_TABLE)) {
                Schema::create(self::LOCK_TABLE, function (Blueprint $table) {
                    $table->string('lock_name', 160)->primary();
                    $table->string('owner_token', 64);
                    $table->unsignedInteger('expires_at')->index();
                });
            }

            self::$verifiedConnections[$connId] = true;

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
