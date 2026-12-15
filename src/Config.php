<?php

declare(strict_types=1);

namespace EnrolmentSync;

/** All settings come from environment variables; nothing is hard-coded beyond local-dev fallbacks. */
final class Config
{
    public function __construct(
        public readonly string $dbHost,
        public readonly int $dbPort,
        public readonly string $dbName,
        public readonly string $dbUser,
        public readonly string $dbPassword,
        public readonly string $storageDir,
        public readonly int $lockTimeoutMs,
        public readonly int $previewTtl,
    ) {
    }

    /** @param array<string,string|false>|null $env */
    public static function fromEnv(?array $env = null): self
    {
        $env ??= getenv();
        $get = static fn (string $k, string $default): string => (isset($env[$k]) && $env[$k] !== '') ? (string) $env[$k] : $default;
        return new self(
            $get('DB_HOST', '127.0.0.1'),
            (int) $get('DB_PORT', '5432'),
            $get('DB_NAME', 'sync'),
            $get('DB_USER', 'sync'),
            $get('DB_PASSWORD', 'sync'),
            rtrim($get('STORAGE_DIR', dirname(__DIR__) . '/storage'), '/\\'),
            max(0, (int) $get('LOCK_TIMEOUT_MS', '30000')),
            max(60, (int) $get('PREVIEW_TTL', '3600')),
        );
    }

    public function withDatabase(string $name): self
    {
        return new self($this->dbHost, $this->dbPort, $name, $this->dbUser, $this->dbPassword, $this->storageDir, $this->lockTimeoutMs, $this->previewTtl);
    }
}