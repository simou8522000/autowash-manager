<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Core\Provider;

use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Application\WashBay\WashBayService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Event\EventDispatcherInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Plugin;
use AutoWashManager\Core\Provider\BranchProvider;
use AutoWashManager\Core\Provider\DatabaseProvider;
use AutoWashManager\Core\Provider\ServiceCatalogProvider;
use AutoWashManager\Core\Provider\StaffProvider;
use AutoWashManager\Core\Provider\WashBayProvider;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Database\Migration\MigrationInterface;
use AutoWashManager\Database\Migration\MigrationRegistry;
use AutoWashManager\Database\Migration\Version\CreateWashBayTable;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\ServiceCatalog\ServiceRepositoryInterface;
use AutoWashManager\Domain\Staff\StaffRepositoryInterface;
use AutoWashManager\Domain\WashBay\WashBayRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\WashBay\WashBayMapper;
use AutoWashManager\Infrastructure\Persistence\WashBay\WpdbWashBayRepository;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionParameter;
use wpdb;

/**
 * Wiring for the Wash Bay module: that the already-finished slices are
 * discoverable, resolve as a graph, and did not disturb the modules registered
 * before them.
 *
 * The provider is the one place in the codebase permitted to name a concrete
 * class, so it is also the one place where a mistake is invisible to every other
 * test in the suite: the Domain, Application and Infrastructure tests all
 * construct their collaborators by hand and would keep passing if nothing were
 * bound at all. That gap is what this test closes.
 *
 * WordPress is not loaded here, and nothing is resolved that would need it. Only
 * container wiring is exercised — no query runs, so the wpdb double is never
 * touched beyond being handed to a constructor.
 *
 * @covers \AutoWashManager\Core\Provider\WashBayProvider
 */
final class WashBayProviderTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();

        $this->container = new Container();

        // The collaborators other providers supply in a real request. Registered
        // as instances so this test exercises the Wash Bay wiring alone.
        $this->container->instance(wpdb::class, $this->createMock(wpdb::class));
        $this->container->instance(LoggerInterface::class, $this->createMock(LoggerInterface::class));
        $this->container->instance(
            EventDispatcherInterface::class,
            $this->createMock(EventDispatcherInterface::class)
        );
        $this->container->instance(
            BranchRepositoryInterface::class,
            $this->createMock(BranchRepositoryInterface::class)
        );
        $this->container->instance(TransactionInterface::class, $this->createMock(TransactionInterface::class));
    }

    // ---------------------------------------------------------------------
    // What the provider registers
    // ---------------------------------------------------------------------

    public function testTheMapperResolves(): void
    {
        $this->register();

        $this->assertInstanceOf(WashBayMapper::class, $this->container->get(WashBayMapper::class));
    }

    public function testTheRepositoryResolves(): void
    {
        $this->register();

        $this->assertInstanceOf(
            WpdbWashBayRepository::class,
            $this->container->get(WpdbWashBayRepository::class)
        );
    }

    public function testTheRepositoryResolvesThroughItsDomainContract(): void
    {
        // This alias is the Dependency Inversion seam: it is what lets the
        // application service depend on the interface alone.
        $this->register();

        $this->assertInstanceOf(
            WpdbWashBayRepository::class,
            $this->container->get(WashBayRepositoryInterface::class)
        );
    }

    public function testTheContractAndTheConcreteAreTheSameInstance(): void
    {
        $this->register();

        $this->assertSame(
            $this->container->get(WpdbWashBayRepository::class),
            $this->container->get(WashBayRepositoryInterface::class)
        );
    }

    public function testTheApplicationServiceResolves(): void
    {
        $this->register();

        $this->assertInstanceOf(WashBayService::class, $this->container->get(WashBayService::class));
    }

    public function testTheWholeGraphResolvesFromTheServiceDown(): void
    {
        // Resolving the top of the graph proves every binding beneath it: a
        // missing mapper, repository or alias would surface here as a
        // container failure rather than at runtime on a live site.
        $this->register();

        $this->assertInstanceOf(WashBayService::class, $this->container->get(WashBayService::class));
        $this->assertTrue($this->container->has(WashBayMapper::class));
        $this->assertTrue($this->container->has(WpdbWashBayRepository::class));
        $this->assertTrue($this->container->has(WashBayRepositoryInterface::class));
    }

    // ---------------------------------------------------------------------
    // Binding kinds
    // ---------------------------------------------------------------------

    public function testEveryBindingIsASharedSingleton(): void
    {
        $this->register();

        foreach ([WashBayMapper::class, WpdbWashBayRepository::class, WashBayService::class] as $id) {
            $this->assertSame(
                $this->container->get($id),
                $this->container->get($id),
                sprintf('%s must be shared, not rebuilt on every resolution.', $id)
            );
        }
    }

    public function testTheRepositoryIsNotGivenATransaction(): void
    {
        // A bay is a single row, so its write is already atomic. Only Booking
        // takes a transaction inside the repository, because it spans two tables.
        $constructor = (new ReflectionClass(WpdbWashBayRepository::class))->getConstructor();

        $this->assertNotNull($constructor);

        $types = array_map(
            static fn (ReflectionParameter $p): string => (string) $p->getType(),
            $constructor->getParameters()
        );

        $this->assertNotContains(TransactionInterface::class, $types);
    }

    // ---------------------------------------------------------------------
    // No duplicate registration
    // ---------------------------------------------------------------------

    public function testRegisteringDeclaresNoIdentifierTwice(): void
    {
        $this->register();

        $ids = $this->container->registeredIds();

        $this->assertSame(array_values(array_unique($ids)), $ids);
    }

    public function testTheProviderIsListedExactlyOnce(): void
    {
        $this->assertSame(
            1,
            count(array_keys(Plugin::PROVIDERS, WashBayProvider::class, true)),
            'A provider listed twice would register every binding twice.'
        );
    }

    public function testNoProviderIsListedTwice(): void
    {
        $providers = Plugin::PROVIDERS;

        $this->assertSame(array_values(array_unique($providers)), $providers);
    }

    public function testTheProviderIsRegisteredAfterTheModulesItDependsOn(): void
    {
        // Order does not affect correctness — the register/boot split guarantees
        // that — but the branch repository it consumes should read as already
        // present, so the startup sequence stays legible.
        $order = array_flip(Plugin::PROVIDERS);

        $this->assertArrayHasKey(WashBayProvider::class, $order);
        $this->assertGreaterThan(
            $order[BranchProvider::class],
            $order[WashBayProvider::class]
        );
    }

    // ---------------------------------------------------------------------
    // Migration registration
    // ---------------------------------------------------------------------

    public function testTheMigrationRegistryIncludesTheWashBayMigration(): void
    {
        (new DatabaseProvider())->register($this->container);

        /** @var MigrationRegistry $registry */
        $registry = $this->container->get(MigrationRegistry::class);

        $classes = array_map(
            static fn (MigrationInterface $m): string => $m::class,
            $registry->all()
        );

        $this->assertContains(CreateWashBayTable::class, $classes);
    }

    public function testTheWashBayMigrationIsTheNewTarget(): void
    {
        (new DatabaseProvider())->register($this->container);

        /** @var MigrationRegistry $registry */
        $registry = $this->container->get(MigrationRegistry::class);

        // Not "wash bays are the newest migration" — later migrations exist and
        // more will. What matters is that the wash bay table is reached before
        // the schema is considered up to date.
        $this->assertGreaterThanOrEqual(
            0,
            version_compare($registry->targetVersion(), CreateWashBayTable::version())
        );
    }

    public function testTheMigrationIsRegisteredOnlyOnce(): void
    {
        // MigrationRegistry rejects duplicate versions outright, so the registry
        // constructing at all proves no collision; this pins the count too.
        (new DatabaseProvider())->register($this->container);

        /** @var MigrationRegistry $registry */
        $registry = $this->container->get(MigrationRegistry::class);

        $classes = array_map(
            static fn (MigrationInterface $m): string => $m::class,
            $registry->all()
        );

        $this->assertSame(1, count(array_keys($classes, CreateWashBayTable::class, true)));
        $this->assertSame(array_values(array_unique($classes)), $classes);
    }

    // ---------------------------------------------------------------------
    // The modules registered before this one still resolve
    // ---------------------------------------------------------------------

    public function testStaffStillResolvesAlongsideWashBay(): void
    {
        (new StaffProvider())->register($this->container);
        $this->register();

        $this->assertInstanceOf(StaffService::class, $this->container->get(StaffService::class));
        $this->assertInstanceOf(WashBayService::class, $this->container->get(WashBayService::class));
    }

    public function testTheServiceCatalogStillResolvesAlongsideWashBay(): void
    {
        (new ServiceCatalogProvider())->register($this->container);
        $this->register();

        $this->assertInstanceOf(
            ServiceCatalogService::class,
            $this->container->get(ServiceCatalogService::class)
        );
        $this->assertInstanceOf(WashBayService::class, $this->container->get(WashBayService::class));
    }

    public function testEachModuleKeepsItsOwnRepositoryBinding(): void
    {
        // Three single-table modules share an identical provider shape; a
        // copy-paste slip would alias one module's contract at another's
        // implementation, and nothing else in the suite would notice.
        (new StaffProvider())->register($this->container);
        (new ServiceCatalogProvider())->register($this->container);
        $this->register();

        $this->assertInstanceOf(
            WpdbWashBayRepository::class,
            $this->container->get(WashBayRepositoryInterface::class)
        );
        $this->assertNotInstanceOf(
            WpdbWashBayRepository::class,
            $this->container->get(StaffRepositoryInterface::class)
        );
        $this->assertNotInstanceOf(
            WpdbWashBayRepository::class,
            $this->container->get(ServiceRepositoryInterface::class)
        );
    }

    public function testRegisteringEveryModuleDeclaresNoIdentifierTwice(): void
    {
        (new StaffProvider())->register($this->container);
        (new ServiceCatalogProvider())->register($this->container);
        $this->register();

        $ids = $this->container->registeredIds();

        $this->assertSame(array_values(array_unique($ids)), $ids);
    }

    // ---------------------------------------------------------------------
    // Scope guard
    // ---------------------------------------------------------------------

    public function testTheProviderBindsNothingSchedulingRelated(): void
    {
        // Where ServiceCatalogProvider registers BookingLineAssembler because the
        // catalogue genuinely feeds booking lines, this module has no
        // counterpart. A binding appearing here would mean a scheduling seam had
        // been opened in wiring rather than designed in a module.
        $this->register();

        $this->assertSame(
            [
                WashBayMapper::class,
                WpdbWashBayRepository::class,
                WashBayService::class,
                WashBayRepositoryInterface::class,
            ],
            array_values(array_filter(
                $this->container->registeredIds(),
                static fn (string $id): bool => str_contains($id, 'WashBay')
            ))
        );
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function register(): void
    {
        (new WashBayProvider())->register($this->container);
    }
}
