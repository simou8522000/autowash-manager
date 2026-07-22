<?php

declare(strict_types=1);

namespace AutoWash\Manager\Tests\Unit\Core\Container;

use AutoWash\Manager\Core\Container\Container;
use AutoWash\Manager\Core\Container\ContainerException;
use AutoWash\Manager\Core\Container\ServiceNotFoundException;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @covers \AutoWash\Manager\Core\Container\Container
 */
final class ContainerTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
    }

    public function testBindReturnsANewInstanceEachTime(): void
    {
        $this->container->bind('service', static fn (): stdClass => new stdClass());

        $this->assertNotSame(
            $this->container->get('service'),
            $this->container->get('service'),
            'bind() must produce a distinct instance per resolution.'
        );
    }

    public function testSingletonReturnsTheSameInstance(): void
    {
        $this->container->singleton('service', static fn (): stdClass => new stdClass());

        $this->assertSame(
            $this->container->get('service'),
            $this->container->get('service'),
            'singleton() must memoise its instance.'
        );
    }

    public function testSingletonFactoryRunsOnlyOnce(): void
    {
        $calls = 0;

        $this->container->singleton('service', static function () use (&$calls): stdClass {
            ++$calls;

            return new stdClass();
        });

        $this->container->get('service');
        $this->container->get('service');
        $this->container->get('service');

        $this->assertSame(1, $calls, 'A shared binding must invoke its factory exactly once.');
    }

    public function testBindingsAreLazy(): void
    {
        $invoked = false;

        $this->container->bind('service', static function () use (&$invoked): stdClass {
            $invoked = true;

            return new stdClass();
        });

        $this->assertFalse($invoked, 'Registering a binding must not construct anything.');

        $this->container->get('service');

        $this->assertTrue($invoked);
    }

    public function testInstanceRegistersAPrebuiltObject(): void
    {
        $object = new stdClass();

        $this->container->instance('service', $object);

        $this->assertSame($object, $this->container->get('service'));
    }

    public function testAliasResolvesToItsTarget(): void
    {
        $this->container->singleton('concrete', static fn (): stdClass => new stdClass());
        $this->container->alias('abstract', 'concrete');

        $this->assertSame(
            $this->container->get('concrete'),
            $this->container->get('abstract'),
            'An alias must resolve to the same shared instance as its target.'
        );
    }

    public function testAliasChainsAreFollowed(): void
    {
        $this->container->singleton('c', static fn (): stdClass => new stdClass());
        $this->container->alias('b', 'c');
        $this->container->alias('a', 'b');

        $this->assertSame($this->container->get('c'), $this->container->get('a'));
    }

    public function testHasReportsRegisteredIdentifiers(): void
    {
        $this->container->bind('bound', static fn (): stdClass => new stdClass());
        $this->container->instance('given', new stdClass());
        $this->container->alias('aliased', 'bound');

        $this->assertTrue($this->container->has('bound'));
        $this->assertTrue($this->container->has('given'));
        $this->assertTrue($this->container->has('aliased'));
        $this->assertFalse($this->container->has('absent'));
    }

    public function testUnknownIdentifierThrows(): void
    {
        $this->expectException(ServiceNotFoundException::class);

        $this->container->get('absent');
    }

    public function testSelfAliasIsRejected(): void
    {
        $this->expectException(ContainerException::class);

        $this->container->alias('same', 'same');
    }

    public function testCircularAliasIsDetected(): void
    {
        $this->container->alias('a', 'b');
        $this->container->alias('b', 'a');

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageMatches('/[Cc]ircular alias/');

        $this->container->get('a');
    }

    /**
     * A circular dependency must surface as a clear exception rather than
     * exhausting the stack — an infinite recursion in a container produces a
     * fatal error with no useful diagnostic.
     */
    public function testCircularDependencyIsDetected(): void
    {
        $this->container->bind('a', static fn (Container $c): mixed => $c->get('b'));
        $this->container->bind('b', static fn (Container $c): mixed => $c->get('a'));

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageMatches('/[Cc]ircular dependency/');

        $this->container->get('a');
    }

    public function testFactoryExceptionsAreWrappedWithContext(): void
    {
        $this->container->bind('broken', static function (): never {
            throw new \LogicException('inner failure');
        });

        try {
            $this->container->get('broken');
            $this->fail('Expected a ContainerException.');
        } catch (ContainerException $e) {
            $this->assertStringContainsString('broken', $e->getMessage());
            $this->assertStringContainsString('inner failure', $e->getMessage());
            $this->assertInstanceOf(\LogicException::class, $e->getPrevious());
        }
    }

    /**
     * A failed resolution must not leave the identifier marked as in-progress,
     * or every later attempt would be misreported as a circular dependency.
     */
    public function testResolutionStateIsClearedAfterFailure(): void
    {
        $this->container->bind('broken', static function (): never {
            throw new \LogicException('boom');
        });

        try {
            $this->container->get('broken');
        } catch (ContainerException) {
            // Expected.
        }

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageMatches('/boom/');

        $this->container->get('broken');
    }

    public function testRebindingClearsAPreviouslySharedInstance(): void
    {
        $this->container->singleton('service', static fn (): stdClass => new stdClass());
        $first = $this->container->get('service');

        $this->container->bind('service', static fn (): stdClass => new stdClass());

        $this->assertNotSame($first, $this->container->get('service'));
    }
}
