<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\StravaWeeklyStat;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

use function assert;
use function iterator_to_array;

/**
 * The finders load the weeks with their days and activities (no query per week).
 *
 * @extends ServiceEntityRepository<StravaWeeklyStat>
 */
class StravaWeeklyStatRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StravaWeeklyStat::class);
    }

    /** The stat of an ISO week, like StravaWeeklyPlanRepository::findOneByAthleteAndIsoWeek(). */
    public function findOneByAthleteAndIsoWeek(int $athleteId, int $year, int $weekNumber): StravaWeeklyStat|null
    {
        $stat = $this->createWithDays()
            ->andWhere('s.athleteId = :athleteId')
            ->andWhere('s.year = :year')
            ->andWhere('s.weekNumber = :weekNumber')
            ->setParameter('athleteId', $athleteId)
            ->setParameter('year', $year)
            ->setParameter('weekNumber', $weekNumber)
            ->getQuery()
            ->getOneOrNullResult();
        assert($stat instanceof StravaWeeklyStat || $stat === null);

        return $stat;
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
        $results = $this->createWithDays()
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
     * @return list<StravaWeeklyStat> newest first
     */
    public function findBeforeWeek(int $athleteId, DateTimeImmutable $weekStart, int $limit): array
    {
        return $this->limited(
            $this->createWithDays()
                ->andWhere('s.athleteId = :athleteId')
                ->andWhere('s.weekStart < :weekStart')
                ->setParameter('athleteId', $athleteId)
                ->setParameter('weekStart', $weekStart->format('Y-m-d'))
                ->orderBy('s.weekStart', 'DESC'),
            $limit,
        );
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

    /** @return list<StravaWeeklyStat> oldest first */
    public function findAllForAthlete(int $athleteId): array
    {
        /** @var list<StravaWeeklyStat> $results */
        $results = $this->createWithDays()
            ->andWhere('s.athleteId = :athleteId')
            ->setParameter('athleteId', $athleteId)
            ->orderBy('s.weekStart', 'ASC')
            ->getQuery()
            ->getResult();

        return $results;
    }

    /** @return list<StravaWeeklyStat> newest first */
    public function findLatestForAthlete(int $athleteId, int $limit): array
    {
        return $this->limited(
            $this->createWithDays()
                ->andWhere('s.athleteId = :athleteId')
                ->setParameter('athleteId', $athleteId)
                ->orderBy('s.weekStart', 'DESC'),
            $limit,
        );
    }

    public function findOldestForAthlete(int $athleteId): StravaWeeklyStat|null
    {
        $result = $this->createQueryBuilder('s')
            ->andWhere('s.athleteId = :athleteId')
            ->setParameter('athleteId', $athleteId)
            ->orderBy('s.weekStart', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        assert($result === null || $result instanceof StravaWeeklyStat);

        return $result;
    }

    private function createWithDays(): QueryBuilder
    {
        return $this->createQueryBuilder('s')
            ->addSelect('d', 'a')
            ->leftJoin('s.dayStats', 'd')
            ->leftJoin('d.activities', 'a');
    }

    /**
     * The first $limit weeks of the query. A plain setMaxResults() would limit the joined rows (one per
     * activity), not the weeks: the Paginator limits the weeks.
     *
     * @return list<StravaWeeklyStat>
     */
    private function limited(QueryBuilder $query, int $limit): array
    {
        /** @var Paginator<StravaWeeklyStat> $weeks */
        $weeks = new Paginator($query->setMaxResults($limit)->getQuery(), fetchJoinCollection: true);

        return iterator_to_array($weeks, false);
    }
}
