<?php

declare(strict_types=1);

namespace App\Tests\Service\Strava;

use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\InvalidPlan;
use App\Repository\StravaWeeklyPlanRepository;
use App\Service\Strava\WeeklyPlanCsv;
use App\Service\Strava\WeeklyPlanManager;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function array_column;
use function str_replace;

/** Integration tests against a real database (Postgres in CI, see .github/workflows/ci.yml). */
#[Group('database')]
final class WeeklyPlanManagerTest extends KernelTestCase
{
    private const int ATHLETE_ID = 12345;

    private const int OTHER_ATHLETE_ID = 67890;

    private EntityManagerInterface $entityManager;

    private StravaWeeklyPlanRepository $repository;

    private WeeklyPlanManager $manager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $entityManager = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        $repository = $container->get(StravaWeeklyPlanRepository::class);
        self::assertInstanceOf(StravaWeeklyPlanRepository::class, $repository);
        $this->repository = $repository;

        $manager = $container->get(WeeklyPlanManager::class);
        self::assertInstanceOf(WeeklyPlanManager::class, $manager);
        $this->manager = $manager;

        $this->entityManager->getConnection()->executeStatement('DELETE FROM strava_weekly_plan');
        $this->entityManager->getConnection()->executeStatement('DELETE FROM strava_weekly_stat');
    }

    public function testEachAthleteOnlySeesTheirOwnPlans(): void
    {
        $week = new DateTimeImmutable('2026-11-23');
        $this->manager->save(self::ATHLETE_ID, $week, ['Mon' => ['Run' => 5]], null);
        $this->manager->save(self::OTHER_ATHLETE_ID, $week, ['Mon' => ['Run' => 9]], null);

        $stat = new StravaWeeklyStat(self::ATHLETE_ID, $week);
        $stat->update(16093.4, 8046.7);
        $this->entityManager->persist($stat);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(
            [['weekStart' => '2026-11-23', 'days' => ['Mon' => ['Run' => 9.0]], 'notes' => null, 'dayNotes' => [], 'actual' => null]],
            $this->manager->getWeeks(self::OTHER_ATHLETE_ID, $week, 1),
        );
        self::assertSame(['Mon' => ['Run' => 5.0]], $this->manager->getWeeks(self::ATHLETE_ID, $week, 1)[0]['days']);
    }

    public function testSaveCreatesThenReplacesTheWeeksPlan(): void
    {
        $week = new DateTimeImmutable('2026-11-23');

        $this->manager->save(self::ATHLETE_ID, $week, ['Mon' => ['Run' => 5], 'Sat' => ['Bike' => 30]], 'Build week', ['Mon' => 'Easy']);
        $view = $this->manager->save(self::ATHLETE_ID, $week, ['Tue' => ['Swim' => 1]], null, ['Tue' => 'Drills']);
        $this->entityManager->clear();

        $plan = $this->repository->findOneByAthleteAndWeek(self::ATHLETE_ID, $week);
        self::assertNotNull($plan);
        self::assertSame(['Tue' => ['Swim' => 1.0]], $plan->getDays());
        self::assertNull($plan->getNotes());
        self::assertSame(['Tue' => 'Drills'], $plan->getDayNotes());
        self::assertSame(['Tue' => 'Drills'], $view['dayNotes']);
        self::assertSame('2026-11-23', $view['weekStart']);
        self::assertSame(['Tue' => ['Swim' => 1.0]], $view['days']);
        self::assertCount(1, $this->repository->findAll());
    }

    public function testSavingAnEmptyPlanRemovesIt(): void
    {
        $week = new DateTimeImmutable('2026-11-23');
        $this->manager->save(self::ATHLETE_ID, $week, ['Mon' => ['Run' => 5]], null);

        $this->manager->save(self::ATHLETE_ID, $week, [], '');
        $this->entityManager->clear();

        self::assertNull($this->repository->findOneByAthleteAndWeek(self::ATHLETE_ID, $week));
    }

    public function testInvalidPlanIsNotStored(): void
    {
        try {
            $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-11-23'), ['Mon' => ['Run' => -5]], null);
            self::fail('Expected an InvalidPlan exception');
        } catch (InvalidPlan) {
        }

        self::assertSame([], $this->repository->findAll());
    }

    public function testGetWeeksListsEveryWeekWithItsPlanAndActualMileage(): void
    {
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-11-23'), ['Mon' => ['Run' => 5]], 'Easy');

        $stat = new StravaWeeklyStat(self::ATHLETE_ID, new DateTimeImmutable('2026-11-16'));
        $stat->update(16093.4, 8046.7);
        $this->entityManager->persist($stat);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $weeks = $this->manager->getWeeks(self::ATHLETE_ID, new DateTimeImmutable('2026-11-16'), 3);

        self::assertSame(['2026-11-16', '2026-11-23', '2026-11-30'], array_column($weeks, 'weekStart'));

        // Actual mileage, no plan.
        self::assertSame([], $weeks[0]['days']);
        self::assertSame(['totalMiles' => 10.0, 'fiveWeekAverage' => 5.0], $weeks[0]['actual']);

        // Plan, no actual mileage yet.
        self::assertSame(['Mon' => ['Run' => 5.0]], $weeks[1]['days']);
        self::assertSame('Easy', $weeks[1]['notes']);
        self::assertNull($weeks[1]['actual']);

        // Neither.
        self::assertSame([], $weeks[2]['days']);
        self::assertNull($weeks[2]['actual']);
    }

    public function testSaveManySavesEveryWeek(): void
    {
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-11-30'), ['Mon' => ['Run' => 5]], null);

        $saved = $this->manager->saveMany(self::ATHLETE_ID, [
            '2026-11-30' => ['days' => [], 'notes' => null, 'dayNotes' => []],
            '2026-11-23' => ['days' => ['Sat' => ['Run' => 10.0]], 'notes' => 'Long run', 'dayNotes' => ['Sat' => 'Easy pace']],
        ]);
        $this->entityManager->clear();

        self::assertSame(2, $saved);
        $plans = $this->repository->findAll();
        self::assertCount(1, $plans); // 11.30 was cleared.
        self::assertSame('2026-11-23', $plans[0]->getWeekStart()->format('Y-m-d'));
        self::assertSame('Long run', $plans[0]->getNotes());
        self::assertSame(['Sat' => 'Easy pace'], $plans[0]->getDayNotes());
    }

    public function testImportedCsvExportsTheSame(): void
    {
        $csv      = new WeeklyPlanCsv();
        $from     = new DateTimeImmutable('2026-11-30');
        $imported = $csv->example($from);

        $this->manager->saveMany(self::ATHLETE_ID, $csv->parse($imported));
        $this->entityManager->clear();

        self::assertSame($imported, $csv->export($this->manager->getWeeks(self::ATHLETE_ID, $from, 2)));

        // Re-importing an edited CSV updates and removes days, activities and notes.
        $edited = str_replace(
            ['2026-11-30,,,,,5,', ',,6,,1,', 'FTP ride: 6-8 x 5 min', '2026-12-07,,,1.5,'],
            ['2026-11-30,,,,,7,', ',,6,,,', 'Easy spin', '2026-12-07,,,,'],
            $imported,
        );
        self::assertNotSame($imported, $edited);
        $this->manager->saveMany(self::ATHLETE_ID, $csv->parse($edited));
        $this->entityManager->clear();

        $weeks = $this->manager->getWeeks(self::ATHLETE_ID, $from, 2);
        self::assertSame($edited, $csv->export($weeks));
        self::assertSame(['Run' => 7.0], $weeks[0]['days']['Tue']);
        self::assertSame(['Run' => 6.0], $weeks[0]['days']['Thu']);
        self::assertStringStartsWith('Easy spin', $weeks[0]['dayNotes']['Wed']);
        self::assertArrayNotHasKey('Mon', $weeks[1]['days']);
    }

    public function testFindsAPlanByIsoWeek(): void
    {
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-12-28'), ['Tue' => ['Bike' => 20]], null, ['Tue' => 'FTP ride']);
        $this->entityManager->clear();

        $plan = $this->repository->findOneByAthleteAndIsoWeek(self::ATHLETE_ID, 2026, 53);
        self::assertNotNull($plan);
        self::assertSame('2026-12-28', $plan->getWeekStart()->format('Y-m-d'));
        self::assertSame('FTP ride', $plan->getDayPlan('Tue')?->getNotes());
        self::assertNull($this->repository->findOneByAthleteAndIsoWeek(self::OTHER_ATHLETE_ID, 2026, 53));
        self::assertNull($this->repository->findOneByAthleteAndIsoWeek(self::ATHLETE_ID, 2027, 1));
    }

    public function testParseWeekStart(): void
    {
        self::assertSame('2026-11-23', WeeklyPlanManager::parseWeekStart('2026-11-23')->format('Y-m-d'));

        $this->expectException(InvalidPlan::class);
        WeeklyPlanManager::parseWeekStart('2026-02-30');
    }
}
