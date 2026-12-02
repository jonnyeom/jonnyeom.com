<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\StravaWeeklyStat;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<StravaWeeklyStat> */
class StravaWeeklyStatRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StravaWeeklyStat::class);
    }

    /**
     * @param string[] $weekStarts week start dates (Y-m-d)
     *
     * @return array<string, StravaWeeklyStat> keyed by week start (Y-m-d)
     */
    public function findByAthleteAndWeeks(int $athleteId, array $weekStarts): array
    {
        if ($weekStarts === []) {
            return [];
        }

        /** @var StravaWeeklyStat[] $results */
        $results = $this->createQueryBuilder('s')
            ->andWhere('s.athleteId = :athleteId')
            ->andWhere('s.weekStart IN (:weekStarts)')
            ->setParameter('athleteId', $athleteId)
            ->setParameter('weekStarts', $weekStarts, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        $byWeek = [];
        foreach ($results as $stat) {
            $byWeek[$stat->getWeekStart()->format('Y-m-d')] = $stat;
        }

        return $byWeek;
    }

    /**
     * The $limit stored weeks right before $weekStart.
     *
     * @return StravaWeeklyStat[] newest first
     */
    public function findBeforeWeek(int $athleteId, DateTimeImmutable $weekStart, int $limit): array
    {
        /** @var StravaWeeklyStat[] $results */
        $results = $this->createQueryBuilder('s')
            ->andWhere('s.athleteId = :athleteId')
            ->andWhere('s.weekStart < :weekStart')
            ->setParameter('athleteId', $athleteId)
            ->setParameter('weekStart', $weekStart->format('Y-m-d'))
            ->orderBy('s.weekStart', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $results;
    }

    public function deleteForAthlete(int $athleteId): void
    {
        $this->createQueryBuilder('s')
            ->delete()
            ->andWhere('s.athleteId = :athleteId')
            ->setParameter('athleteId', $athleteId)
            ->getQuery()
            ->execute();
    }

    /** @return StravaWeeklyStat[] oldest first */
    public function findAllForAthlete(int $athleteId): array
    {
        /** @var StravaWeeklyStat[] $results */
        $results = $this->createQueryBuilder('s')
            ->andWhere('s.athleteId = :athleteId')
            ->setParameter('athleteId', $athleteId)
            ->orderBy('s.weekStart', 'ASC')
            ->getQuery()
            ->getResult();

        return $results;
    }

    /** @return StravaWeeklyStat[] newest first */
    public function findLatestForAthlete(int $athleteId, int $limit): array
    {
        /** @var StravaWeeklyStat[] $results */
        $results = $this->createQueryBuilder('s')
            ->andWhere('s.athleteId = :athleteId')
            ->setParameter('athleteId', $athleteId)
            ->orderBy('s.weekStart', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $results;
    }

    /**
     * The first and last week the athlete has stats for; nulls without any.
     *
     * @return array{first: DateTimeImmutable|null, last: DateTimeImmutable|null}
     */
    public function findWeekRange(int $athleteId): array
    {
        /** @var array{first: string|null, last: string|null} $range */
        $range = $this->createQueryBuilder('s')
            ->select('MIN(s.weekStart) AS first, MAX(s.weekStart) AS last')
            ->andWhere('s.athleteId = :athleteId')
            ->setParameter('athleteId', $athleteId)
            ->getQuery()
            ->getSingleResult();

        return [
            'first' => $range['first'] === null ? null : new DateTimeImmutable($range['first']),
            'last' => $range['last'] === null ? null : new DateTimeImmutable($range['last']),
        ];
    }
}
