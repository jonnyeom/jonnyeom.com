<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\StravaWeeklyPlan;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

use function assert;

/** @extends ServiceEntityRepository<StravaWeeklyPlan> */
class StravaWeeklyPlanRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StravaWeeklyPlan::class);
    }

    /** The plan of an ISO week, with its days, like StravaWeeklyStatRepository::findOneByAthleteAndIsoWeek(). */
    public function findOneByAthleteAndIsoWeek(int $athleteId, int $year, int $weekNumber): StravaWeeklyPlan|null
    {
        $plan = $this->createQueryBuilder('p')
            ->addSelect('d', 'a')
            ->leftJoin('p.dayPlans', 'd')
            ->leftJoin('d.activities', 'a')
            ->andWhere('p.athleteId = :athleteId')
            ->andWhere('p.year = :year')
            ->andWhere('p.weekNumber = :weekNumber')
            ->setParameter('athleteId', $athleteId)
            ->setParameter('year', $year)
            ->setParameter('weekNumber', $weekNumber)
            ->getQuery()
            ->getOneOrNullResult();
        assert($plan instanceof StravaWeeklyPlan || $plan === null);

        return $plan;
    }

    /** The plan of the week, with its days. */
    public function findOneByAthleteAndWeek(int $athleteId, DateTimeImmutable $weekStart): StravaWeeklyPlan|null
    {
        $plan = $this->createQueryBuilder('p')
            ->addSelect('d', 'a')
            ->leftJoin('p.dayPlans', 'd')
            ->leftJoin('d.activities', 'a')
            ->andWhere('p.athleteId = :athleteId')
            ->andWhere('p.weekStart = :weekStart')
            ->setParameter('athleteId', $athleteId)
            ->setParameter('weekStart', $weekStart->format('Y-m-d'))
            ->getQuery()
            ->getOneOrNullResult();
        assert($plan instanceof StravaWeeklyPlan || $plan === null);

        return $plan;
    }

    /**
     * Plans of the weeks starting in [$from, $to], with their days.
     *
     * @return array<string, StravaWeeklyPlan> keyed by week start (Y-m-d), oldest first
     */
    public function findBetween(int $athleteId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        /** @var StravaWeeklyPlan[] $results */
        $results = $this->createQueryBuilder('p')
            ->addSelect('d', 'a')
            ->leftJoin('p.dayPlans', 'd')
            ->leftJoin('d.activities', 'a')
            ->andWhere('p.athleteId = :athleteId')
            ->andWhere('p.weekStart >= :from')
            ->andWhere('p.weekStart <= :to')
            ->setParameter('athleteId', $athleteId)
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('p.weekStart', 'ASC')
            ->getQuery()
            ->getResult();

        $byWeek = [];
        foreach ($results as $plan) {
            $byWeek[$plan->getWeekStart()->format('Y-m-d')] = $plan;
        }

        return $byWeek;
    }
}
