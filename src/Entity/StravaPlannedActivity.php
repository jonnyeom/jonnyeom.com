<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SportType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One planned activity of a StravaDayPlan: a sport and its miles (of the sport itself). */
#[ORM\Entity]
#[ORM\Table(name: 'strava_planned_activity')]
class StravaPlannedActivity
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private int|null $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'activities')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StravaDayPlan $dayPlan,
        #[ORM\Column(type: Types::STRING, length: 20, enumType: SportType::class)]
        private SportType $sport,
        #[ORM\Column(type: Types::FLOAT)]
        private float $miles,
    ) {
    }

    public function getId(): int|null
    {
        return $this->id;
    }

    public function getDayPlan(): StravaDayPlan
    {
        return $this->dayPlan;
    }

    public function getSport(): SportType
    {
        return $this->sport;
    }

    public function getMiles(): float
    {
        return $this->miles;
    }

    public function setMiles(float $miles): void
    {
        $this->miles = $miles;
    }
}
