<?php

declare(strict_types=1);

namespace App\Model\Strava;

use DateTimeImmutable;

/**
 * Normalized activity from Strava's GET /athlete/activities response. Converts Strava's raw array
 * (distance in meters, ISO-8601 date string) into the app's units once at the API boundary.
 */
final readonly class StravaActivityData
{
    /** Strava distances are in meters; the app works in miles. */
    public const float METERS_PER_MILE = 1609.34;

    public function __construct(
        public int|null $stravaId,
        public string $sportType,
        public float $miles,
        public DateTimeImmutable $startDateLocal,
    ) {
    }

    /**
     * Normalizes an activity as Strava returns it (distance in meters).
     *
     * @param array<string, mixed> $activity with at least sport_type, distance and start_date_local
     */
    public static function fromStrava(array $activity): self
    {
        return new self(
            isset($activity['id']) ? (int) $activity['id'] : null,
            (string) $activity['sport_type'],
            (float) $activity['distance'] / self::METERS_PER_MILE,
            new DateTimeImmutable((string) $activity['start_date_local']),
        );
    }

    /** ISO week key (e.g. "2026.47"), matching DateTimeInterface::format('o.W'). */
    public function weekKey(): string
    {
        return $this->startDateLocal->format('o.W');
    }

    /** Local calendar date (Y-m-d). */
    public function dateKey(): string
    {
        return $this->startDateLocal->format('Y-m-d');
    }
}
