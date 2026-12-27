<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SportType;
use App\Model\Strava\StravaActivityData;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function abs;

/**
 * One Strava activity of a StravaDayStat: what was done, the counterpart of a StravaPlannedActivity.
 * Its miles are of the sport itself, like the plan's.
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

    public static function fromData(StravaDayStat $dayStat, StravaActivityData $data): self
    {
        return new self(
            $dayStat,
            $data->stravaId,
            $data->sportType,
            $data->miles,
            $data->startDateLocal,
        );
    }

    /** Whether this stored activity has the same fields as the incoming Strava activity. */
    public function matches(StravaActivityData $data): bool
    {
        return $this->stravaId === $data->stravaId
            && $this->stravaSportType === $data->sportType
            && abs($this->miles - $data->miles) < 1e-6
            && $this->startDateLocal->format('Y-m-d H:i:s') === $data->startDateLocal->format('Y-m-d H:i:s');
    }

    /** Re-derives the counted sport from Strava's sport_type (e.g. after SportType::fromStrava() changes). */
    public function refreshSport(): void
    {
        $this->sport = SportType::fromStrava($this->stravaSportType);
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

    /** Run-equivalent miles of this activity, or 0 when its sport doesn't count. */
    public function getRelativeMiles(): float
    {
        return $this->sport?->relativeDistance($this->miles) ?? 0.0;
    }

    public function getStartDateLocal(): DateTimeImmutable
    {
        return $this->startDateLocal;
    }
}
