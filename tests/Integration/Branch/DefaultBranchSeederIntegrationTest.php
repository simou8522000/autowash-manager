<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Branch;

use AutoWashManager\Core\Config\Config;
use AutoWashManager\Database\Seed\DefaultBranchSeeder;
use AutoWashManager\Infrastructure\Persistence\Branch\BranchMapper;
use AutoWashManager\Infrastructure\Persistence\Branch\WeeklyScheduleSerializer;
use AutoWashManager\Infrastructure\Persistence\Branch\WpdbBranchRepository;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;
use AutoWashManager\Tests\Integration\Support\NullLogger;
use AutoWashManager\Tests\Integration\Support\RecordingDispatcher;

/**
 * Integration tests for the default branch seeder against real persistence.
 *
 * @covers \AutoWashManager\Database\Seed\DefaultBranchSeeder
 */
final class DefaultBranchSeederIntegrationTest extends IntegrationTestCase
{
    private WpdbBranchRepository $repository;
    private DefaultBranchSeeder $seeder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new WpdbBranchRepository(
            $this->wpdb,
            new NullLogger(),
            new BranchMapper(new WeeklyScheduleSerializer()),
            new RecordingDispatcher(),
        );

        $this->seeder = new DefaultBranchSeeder(
            $this->repository,
            new Config(),
            new NullLogger(),
        );
    }

    public function testSeedingCreatesADefaultBranch(): void
    {
        $this->seeder->seed();

        $default = $this->repository->findDefault();

        $this->assertNotNull($default);
        $this->assertTrue($default->isDefault());
        $this->assertTrue($default->isActive());
    }

    public function testTheDefaultBranchTakesItsNameFromTheSite(): void
    {
        $GLOBALS['awm_test_blogname'] = 'Sparkle Wash';

        $this->seeder->seed();

        $this->assertSame('Sparkle Wash', $this->repository->findDefault()?->name());
    }

    public function testTheDefaultBranchIdIsRecordedInConfig(): void
    {
        $this->seeder->seed();

        $config = new Config();
        $config->flush();

        $this->assertSame(
            $this->repository->findDefault()?->requireId()->toInt(),
            $config->getInt('default_branch_id')
        );
    }

    /**
     * Idempotence: reactivation is routine, and it must not create a second
     * default branch.
     */
    public function testSeedingTwiceCreatesOnlyOneBranch(): void
    {
        $this->seeder->seed();
        $this->seeder->seed();

        $this->assertSame(1, $this->repository->countAll());
    }

    /**
     * A site whose timezone is a fixed offset (which WordPress permits) must not
     * break seeding; the branch falls back to UTC.
     */
    public function testAFixedOffsetSiteTimezoneFallsBackToUtc(): void
    {
        $GLOBALS['awm_test_timezone'] = '+03:00';

        $this->seeder->seed();

        $this->assertSame('UTC', $this->repository->findDefault()?->timezone()->identifier);
    }

    public function testAValidSiteTimezoneIsUsed(): void
    {
        $GLOBALS['awm_test_timezone'] = 'Asia/Riyadh';

        $this->seeder->seed();

        $this->assertSame('Asia/Riyadh', $this->repository->findDefault()?->timezone()->identifier);
    }
}
