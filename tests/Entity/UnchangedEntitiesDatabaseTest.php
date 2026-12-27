<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\StravaToken;
use App\Entity\StravaWeeklyPlan;
use App\Entity\StravaWeeklyStat;
use App\Model\Strava\StravaActivityData;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Entities that are only read must not be written back: their properties have to match the types Doctrine reads.
 */
#[Group('database')]
final class UnchangedEntitiesDatabaseTest extends KernelTestCase
{
    /** Larger than 32 bits, and not used by other tests: they leave rows behind. */
    private const int ATHLETE_ID = 9876543211;

    public function testReadingEntitiesDoesNotChangeThem(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $connection = $entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $monday = new DateTimeImmutable('2035-01-01');
            $stat   = new StravaWeeklyStat(self::ATHLETE_ID, $monday);
            $stat->replaceActivities([
                StravaActivityData::fromStrava(['id' => 12345678901, 'sport_type' => 'VirtualRide', 'distance' => 5012.3, 'start_date_local' => '2035-01-02T07:30:00Z']),
            ]);
            $stat->setFiveWeekAverage(2.5);
            $plan = new StravaWeeklyPlan(self::ATHLETE_ID, $monday);
            $plan->update(['Tue' => ['Bike' => 20.5]], null, ['Tue' => 'FTP ride']);

            $entities = [
                new StravaToken(self::ATHLETE_ID, new AccessToken(['access_token' => 'a', 'refresh_token' => 'r', 'expires' => 1])),
                $plan,
                $stat,
            ];
            foreach ($entities as $entity) {
                $entityManager->persist($entity);
            }

            $entityManager->flush();
            $entityManager->clear();

            $unitOfWork = $entityManager->getUnitOfWork();
            foreach ($entities as $entity) {
                $read = $entityManager->find($entity::class, $entity->getId());
                self::assertNotNull($read);
                self::assertSame(self::ATHLETE_ID, $read->getAthleteId());

                $unitOfWork->computeChangeSets();
                self::assertSame([], $unitOfWork->getEntityChangeSet($read), $entity::class);
            }

            // The days and activities of the plan and the stat, too.
            $plan = $entityManager->find(StravaWeeklyPlan::class, $plan->getId());
            $stat = $entityManager->find(StravaWeeklyStat::class, $stat->getId());
            self::assertNotNull($plan);
            self::assertNotNull($stat);
            $rows = [];
            foreach ($plan->getDayPlans() as $dayPlan) {
                $rows = [...$rows, $dayPlan, ...$dayPlan->getActivities()];
            }

            foreach ($stat->getDayStats() as $dayStat) {
                $rows = [...$rows, $dayStat, ...$dayStat->getActivities()];
            }

            self::assertCount(4, $rows);
            $unitOfWork->computeChangeSets();
            foreach ($rows as $row) {
                self::assertSame([], $unitOfWork->getEntityChangeSet($row), $row::class);
            }

            self::assertSame(12345678901, $stat->getDayStat('Tue')?->getActivities()[0]->getStravaId());
        } finally {
            $connection->rollBack();
        }
    }
}
