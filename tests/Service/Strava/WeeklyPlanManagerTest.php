<?php

declare(strict_types=1);

namespace App\Tests\Service\Strava;

use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\InvalidPlan;
use App\Model\Strava\StravaActivityData;
use App\Repository\StravaWeeklyPlanRepository;
use App\Service\Strava\WeeklyPlanCsv;
use App\Service\Strava\WeeklyPlanManager;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function array_column;
use function array_map;
use function str_repeat;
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
        $stat->replaceActivities([new StravaActivityData(null, 'Run', 10.0, new DateTimeImmutable('2026-11-23T08:00:00Z'))]);
        $stat->setFiveWeekAverage(5.0 * StravaActivityData::METERS_PER_MILE);
        $this->entityManager->persist($stat);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(
            [
                [
                    'weekStart' => '2026-11-23',
                    'days' => ['Mon' => ['Run' => 9.0]],
                    'notes' => null,
                    'dayNotes' => [],
                    'name' => null,
                    'dayNames' => [],
                    'actual' => null,
                // Nothing in the 4 weeks before: 9 / 5.
                    'plannedAverage' => 1.8,
                ],
            ],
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

    public function testSaveStoresTheNamesOfTheWeekAndItsDays(): void
    {
        $week = new DateTimeImmutable('2026-11-23');

        $view = $this->manager->save(
            self::ATHLETE_ID,
            $week,
            ['Wed' => ['Bike' => 20]],
            null,
            [],
            '  FTP build phase 1 week 4 ',
            // A day with only a name is kept.
            ['Wed' => 'FTP Ride 1hr & Legs', 'Sat' => 'Rest & stretch', 'Sun' => ' '],
        );
        $this->entityManager->clear();

        self::assertSame('FTP build phase 1 week 4', $view['name']);
        self::assertSame(['Wed' => 'FTP Ride 1hr & Legs', 'Sat' => 'Rest & stretch'], $view['dayNames']);
        $stored = $this->manager->getWeeks(self::ATHLETE_ID, $week, 1)[0];
        self::assertSame('FTP build phase 1 week 4', $stored['name']);
        self::assertSame(['Wed' => 'FTP Ride 1hr & Legs', 'Sat' => 'Rest & stretch'], $stored['dayNames']);

        // A week with only a name is kept too.
        $this->manager->save(self::ATHLETE_ID, $week, [], null, [], 'Taper');
        self::assertNotNull($this->repository->findOneByAthleteAndWeek(self::ATHLETE_ID, $week));
    }

    public function testATooLongNameIsNotStored(): void
    {
        $this->expectException(InvalidPlan::class);
        $this->expectExceptionMessage('The name of Mon must be at most 100 characters.');

        $tooLong = ['Mon' => str_repeat('x', 101)];
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-11-23'), [], null, [], null, $tooLong);
    }

    public function testAnImportKeepsTheNames(): void
    {
        $week = new DateTimeImmutable('2026-11-23');
        $this->manager->save(self::ATHLETE_ID, $week, ['Wed' => ['Bike' => 20]], null, [], 'Build', ['Wed' => 'FTP Ride']);

        $imported = ['days' => ['Wed' => ['Bike' => 25]], 'notes' => null, 'dayNotes' => []];
        $this->manager->saveMany(self::ATHLETE_ID, ['2026-11-23' => $imported]);
        $this->entityManager->clear();

        $stored = $this->manager->getWeeks(self::ATHLETE_ID, $week, 1)[0];
        self::assertSame(['Wed' => ['Bike' => 25.0]], $stored['days']);
        self::assertSame('Build', $stored['name']);
        self::assertSame(['Wed' => 'FTP Ride'], $stored['dayNames']);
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
        $stat->replaceActivities([new StravaActivityData(null, 'Run', 10.0, new DateTimeImmutable('2026-11-16T08:00:00Z'))]);
        $stat->setFiveWeekAverage(5.0 * StravaActivityData::METERS_PER_MILE);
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

    public function testThePlannedAverageIsThePlanOfTheWeekAndTheActualMilesOfThe4DoneBefore(): void
    {
        // Before the weeks asked for: only counts for the averages.
        $this->stat('2026-06-22', 10);
        $this->stat('2026-11-02', 4);
        // The week itself: its plan counts, not its actual miles.
        $this->stat('2026-11-16', 50);
        // Done: its actual miles count, not its plan.
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-06-22'), ['Mon' => ['Run' => 99]], null);
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-07-20'), ['Mon' => ['Run' => 5]], null);
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-11-16'), ['Mon' => ['Run' => 6]], null);
        $this->entityManager->clear();

        $current = new DateTimeImmutable('2026-11-23');
        $july    = $this->manager->getWeeks(self::ATHLETE_ID, new DateTimeImmutable('2026-07-20'), 1, $current);
        $weeks   = $this->manager->getWeeks(self::ATHLETE_ID, new DateTimeImmutable('2026-11-16'), 2, $current);

        self::assertSame(3.0, $july[0]['plannedAverage']); // (10 + 0 + 0 + 0 + 5) / 5
        self::assertSame(2.0, $weeks[0]['plannedAverage']); // (0 + 0 + 4 + 0 + 6) / 5
        // Nothing planned.
        self::assertNull($weeks[1]['plannedAverage']);
    }

    public function testThePlannedAverageCountsThePlansFromTheCurrentWeekOn(): void
    {
        $this->stat('2026-11-09', 2);
        $this->stat('2026-11-16', 6);
        $this->stat('2026-11-23', 3);
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-11-16'), ['Mon' => ['Run' => 99]], null);
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-11-23'), ['Mon' => ['Run' => 8]], null);
        // Run-equivalent: 35 bike miles are 10.
        $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable('2026-11-30'), ['Sat' => ['Bike' => 35]], null);
        $this->entityManager->clear();

        $weeks = $this->manager->getWeeks(
            self::ATHLETE_ID,
            new DateTimeImmutable('2026-11-30'),
            1,
            new DateTimeImmutable('2026-11-23'),
        );

        self::assertSame(5.2, $weeks[0]['plannedAverage']); // (0 + 2 + 6 + 8 planned + 10) / 5
    }

    public function testProgressIsTheActualMilesBeforeTheCurrentWeekAndThePlanFromIt(): void
    {
        foreach (['2026-11-23' => 10, '2026-12-07' => 20, '2026-12-14' => 30] as $weekStart => $miles) {
            $stat = new StravaWeeklyStat(self::ATHLETE_ID, new DateTimeImmutable($weekStart));
            $stat->replaceActivities([new StravaActivityData(null, 'Run', (float) $miles, new DateTimeImmutable($weekStart . 'T08:00:00Z'))]);
            $stat->setFiveWeekAverage(15 * StravaActivityData::METERS_PER_MILE);
            $this->entityManager->persist($stat);
        }

        $this->entityManager->flush();
        $plans = [
            // A done week counts its actual miles, not its plan.
            '2026-12-14' => ['Mon' => ['Run' => 99]],
            // Run-equivalent: 35 bike miles are 10, 2 swim miles 8.
            '2026-12-21' => ['Mon' => ['Run' => 10], 'Sat' => ['Bike' => 35]],
            '2026-12-28' => ['Tue' => ['Swim' => 2]],
            '2027-01-11' => ['Sun' => ['Run' => 40]],
        ];
        foreach ($plans as $weekStart => $days) {
            $this->manager->save(self::ATHLETE_ID, new DateTimeImmutable($weekStart), $days, null);
        }

        $this->entityManager->clear();

        $progress = $this->manager->getProgress(self::ATHLETE_ID, new DateTimeImmutable('2026-12-21'));

        self::assertSame('2026-12-21', $progress['currentWeek']);
        self::assertSame(
            [
                ['2026-11-23', 2026, 48, 10.0, 15.0],
                // Not loaded from Strava.
                ['2026-11-30', 2026, 49, null, null],
                ['2026-12-07', 2026, 50, 20.0, 15.0],
                ['2026-12-14', 2026, 51, 30.0, 15.0],
            ],
            array_map(static fn (array $week): array => [
                $week['weekStart'],
                $week['year'],
                $week['week'],
                $week['totalMiles'],
                $week['fiveWeekAverage'],
            ], $progress['done']),
        );
        self::assertSame(
            [
                // (10 + 0 + 20 + 30 + 20) / 5
                ['2026-12-21', 2026, 52, 20.0, 16.0],
                // (0 + 20 + 30 + 20 + 8) / 5
                ['2026-12-28', 2026, 53, 8.0, 15.6],
                // Nothing planned.
                ['2027-01-04', 2027, 1, 0.0, null],
                // (30 + 20 + 8 + 0 + 40) / 5
                ['2027-01-11', 2027, 2, 40.0, 19.6],
            ],
            array_map(static fn (array $week): array => [
                $week['weekStart'],
                $week['year'],
                $week['week'],
                $week['plannedMiles'],
                $week['expectedFiveWeekAverage'],
            ], $progress['planned']),
        );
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

    private function stat(string $weekStart, float $miles): void
    {
        $stat = new StravaWeeklyStat(self::ATHLETE_ID, new DateTimeImmutable($weekStart));
        $stat->replaceActivities([new StravaActivityData(null, 'Run', $miles, new DateTimeImmutable($weekStart . 'T08:00:00Z'))]);
        $this->entityManager->persist($stat);
        $this->entityManager->flush();
    }
}
