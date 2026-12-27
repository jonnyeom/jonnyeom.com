<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SportType;
use App\Model\Strava\WeeklyStat;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function round;

/**
 * One Strava activity of a StravaDayStat: what was done, the counterpart of a StravaPlannedActivity.
 * Its miles are of the sport itself, like the plan's.
 *
 * @phpstan-import-type Activity from WeeklyStat
 */
#[ORM\Entity]
#[ORM\Table(name: 'strava_activity')]
class StravaActivity
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private int|null $id = null;

    /** The sport it counts as; null for the ones that don't count towards the mileage (e.g. walks). */
    #[ORM\Column(type: Types::STRING, length: 20, nullable: true, enumType: SportType::class)]
    private SportType|null $sport;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'activities')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StravaDayStat $dayStat,
        /** Strava's activity id; null for activities stored without it. */
        #[ORM\Column(type: Types::BIGINT, nullable: true)]
        private int|null $stravaId,
        /** Strava's sport_type, e.g. "VirtualRide". */
        #[ORM\Column(type: Types::STRING, length: 50)]
        private string $stravaSportType,
        #[ORM\Column(type: Types::FLOAT)]
        private float $miles,
        /** Strava's start_date_local: the local time, without a time zone. */
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $startDateLocal,
    ) {
        $this->sport = SportType::fromStrava($stravaSportType);
    }

    /** @param Activity $activity */
    public static function fromStrava(StravaDayStat $dayStat, array $activity): self
    {
        return new self(
            $dayStat,
            $activity['id'] ?? null,
            $activity['sport_type'],
            $activity['distance'] / WeeklyStat::METERS_PER_MILE,
            new DateTimeImmutable($activity['start_date_local']),
        );
    }

    /** @return Activity as Strava gives it (distance in meters) */
    public function toStrava(): array
    {
        $activity = [
            'sport_type' => $this->stravaSportType,
            // Rounded: miles converted back can be 4999.999… instead of 5000.
            'distance' => round($this->miles * WeeklyStat::METERS_PER_MILE, 2),
            'start_date_local' => $this->startDateLocal->format('Y-m-d\TH:i:s\Z'),
        ];

        return $this->stravaId === null ? $activity : ['id' => $this->stravaId] + $activity;
    }

    public function getId(): int|null
    {
        return $this->id;
    }

    public function getDayStat(): StravaDayStat
    {
        return $this->dayStat;
    }

    public function getStravaId(): int|null
    {
        return $this->stravaId;
    }

    public function getSport(): SportType|null
    {
        return $this->sport;
    }

    public function getStravaSportType(): string
    {
        return $this->stravaSportType;
    }

    /** The name of its Strava sport type, e.g. "Ride" for "VirtualRide" (SportType::stravaLabel()). */
    public function getSportLabel(): string
    {
        return SportType::stravaLabel($this->stravaSportType);
    }

    public function getMiles(): float
    {
        return $this->miles;
    }

    public function getStartDateLocal(): DateTimeImmutable
    {
        return $this->startDateLocal;
    }
}
