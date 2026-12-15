<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

enum Role: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case Assistant = 'assistant';

    /** Compact index used when packing per-row state into an int. */
    public function index(): int
    {
        return match ($this) {
            self::Student => 0,
            self::Teacher => 1,
            self::Assistant => 2,
        };
    }

    public static function fromIndex(int $i): self
    {
        return match ($i) {
            0 => self::Student,
            1 => self::Teacher,
            default => self::Assistant,
        };
    }
}