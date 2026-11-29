<?php

declare(strict_types=1);

namespace App\Services;

/** Candidate pipeline stages and the transitions permitted between them. */
final class StageMachine
{
    public const STAGES = ['applied', 'screening', 'interview', 'offer', 'hired', 'rejected', 'withdrawn'];

    private const TRANSITIONS = [
        'applied' => ['screening', 'rejected', 'withdrawn'],
        'screening' => ['interview', 'rejected', 'withdrawn'],
        'interview' => ['offer', 'screening', 'rejected', 'withdrawn'],
        'offer' => ['hired', 'interview', 'rejected', 'withdrawn'],
        'hired' => [],
        // Closed applications can be reopened to correct mistakes; hires are final.
        'rejected' => ['applied'],
        'withdrawn' => ['applied'],
    ];

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /** @return list<string> */
    public static function allowedFrom(string $from): array
    {
        return self::TRANSITIONS[$from] ?? [];
    }

    /** @return array<string, list<string>> */
    public static function transitions(): array
    {
        return self::TRANSITIONS;
    }
}
