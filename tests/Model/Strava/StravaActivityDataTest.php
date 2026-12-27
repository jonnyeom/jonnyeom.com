<?php

declare(strict_types=1);

namespace App\Tests\Model\Strava;

use App\Model\Strava\StravaActivityData;
use PHPUnit\Framework\TestCase;

final class StravaActivityDataTest extends TestCase
{
    public function testFromStravaNormalizesMetersToMilesAndDates(): void
    {
        $data = StravaActivityData::fromStrava([
            'id' => 2001,
            'name' => 'Morning Run',
            'sport_type' => 'Run',
            'distance' => 16093.4,
            'start_date_local' => '2026-11-18T08:30:00Z',
        ]);

        self::assertSame(2001, $data->stravaId);
        self::assertSame('Run', $data->sportType);
        self::assertSame(10.0, $data->miles);
        self::assertSame('2026-11-18', $data->dateKey());
        self::assertSame('2026.47', $data->weekKey());
        self::assertSame('2026-11-18 08:30:00', $data->startDateLocal->format('Y-m-d H:i:s'));
    }

    public function testFromStravaAllowsMissingId(): void
    {
        $data = StravaActivityData::fromStrava([
            'sport_type' => 'Swim',
            'distance' => 1609.34,
            'start_date_local' => '2025-12-29T07:00:00Z',
        ]);

        self::assertNull($data->stravaId);
        self::assertSame('Swim', $data->sportType);
        self::assertSame(1.0, $data->miles);
        self::assertSame('2026.01', $data->weekKey());
    }
}
