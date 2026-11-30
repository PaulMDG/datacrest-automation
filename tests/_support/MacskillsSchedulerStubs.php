<?php

/**
 * Stand-ins for the Macskills sites' own scheduling services (App\Services\ComSchedules on .com,
 * App\Services\NairobiSchedules on .org), with the same public signatures. They record calls instead of writing dates.
 */

namespace App\Services;

if (! class_exists(ComSchedules::class, false)) {
    class ComSchedules
    {
        /** @var list<array{0: int, 1: int, 2: int}> */
        public static array $calls = [];

        public static function create(int $courseID, int $days, int $createdBy): int
        {
            self::$calls[] = [$courseID, $days, $createdBy];

            return $days === 10 ? 40 : 53;
        }
    }
}

if (! class_exists(NairobiSchedules::class, false)) {
    class NairobiSchedules
    {
        /** @var list<array{0: int, 1: int, 2: float, 3: int, 4: int}> */
        public static array $calls = [];

        public static ?string $error = null;

        public static function feeFor(int $days): int
        {
            return $days === 10 ? 3000 : 1500;
        }

        /** @return array{created: int, error: string|null} */
        public static function create(int $courseID, int $durationDays, float $fee, int $trainerID = 0, int $createdBy = 1): array
        {
            self::$calls[] = [$courseID, $durationDays, $fee, $trainerID, $createdBy];

            return ['created' => self::$error ? 0 : 52, 'error' => self::$error];
        }
    }
}
