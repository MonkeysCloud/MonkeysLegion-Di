<?php
declare(strict_types=1);

namespace MonkeysLegion\DI\Tests\Unit;

use MonkeysLegion\DI\Attributes\Inject;
use MonkeysLegion\DI\Attributes\Lazy;
use MonkeysLegion\DI\CompiledContainer;
use MonkeysLegion\DI\Container;
use MonkeysLegion\DI\ContainerBuilder;
use MonkeysLegion\DI\ContainerDumper;
use MonkeysLegion\DI\Exceptions\CircularDependencyException;
use MonkeysLegion\DI\Exceptions\ServiceNotFoundException;
use MonkeysLegion\DI\Exceptions\ServiceResolveException;
use MonkeysLegion\DI\RequestScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class RequestScopeTest extends TestCase
{
    protected function tearDown(): void
    {
        Container::resetInstance();
    }

    public function testSequentialAndOverlappingScopesKeepStateAndRootSingletonsIndependent(): void
    {
        $root = (new ContainerBuilder())
            ->scoped(ScopeIdentity::class)
            ->scoped(ScopeState::class)
            ->scoped(ScopeHandler::class)
            ->bind(ScopeStateContract::class, ScopeState::class)
            ->alias('state', ScopeStateContract::class)
            ->tag('state', 'request')
            ->build();

        $first = $root->createScope([ScopeIdentity::class => new ScopeIdentity('alice')]);
        $second = $root->createScope([ScopeIdentity::class => new ScopeIdentity('bob')]);
        try {
            // Resolve the shared service under the first request, not at bootstrap.
            $handler = $first->get(ScopeHandler::class);
            self::assertSame('alice', $handler->identity->name);
            self::assertSame($first, $handler->container);
            self::assertSame($root, $handler->shared->container);
            self::assertSame($root, Container::instance());
            self::assertSame($handler, $first->get(ScopeHandler::class));
            self::assertSame($handler->state, $first->get('state'));
            self::assertSame([$handler->state], $first->getTagged('request'));
            $handler->state->count++;

            $next = $second->get(ScopeHandler::class);
            self::assertSame('bob', $next->identity->name);
            self::assertSame(0, $next->state->count);
            self::assertSame(1, $handler->state->count);
            self::assertSame($handler->shared, $next->shared);
            self::assertSame($root->get(ScopeShared::class), $next->shared);
        } finally {
            $first->close();
            $second->close();
        }

        $third = $root->createScope([ScopeIdentity::class => new ScopeIdentity('carol')]);
        try {
            self::assertSame('carol', $third->call(static fn(ScopeIdentity $id) => $id->name));
            self::assertSame(0, $third->get(ScopeStateContract::class)->count);
            self::assertSame($handler->shared, $third->get(ScopeShared::class));
        } finally {
            $third->close();
        }
    }

    public function testCloseReleasesSeededAndResolvedValuesEvenWhenDispatchThrows(): void
    {
        $root = new Container();
        $root->scoped('input');
        $root->scoped('service', static fn(Container $c) => (object) ['input' => $c->get('input')]);
        $input = new \stdClass();
        $inputRef = \WeakReference::create($input);
        $scope = $root->createScope(['input' => $input]);
        unset($input);

        try {
            try {
                $resultRef = \WeakReference::create($scope->get('service'));
                self::assertNotNull($resultRef->get());
                throw new \LogicException('dispatch failed');
            } finally {
                $scope->close();
            }
        } catch (\LogicException $e) {
            self::assertSame('dispatch failed', $e->getMessage());
        }

        $scope->close(); // Idempotent.
        self::assertNull($inputRef->get());
        self::assertNull($resultRef->get());
        self::assertFalse($scope->has('service'));
        $this->expectExceptionMessage('Request scope is closed');
        $scope->get(ScopeShared::class);
    }

    public function testMissingValuesAreNotInheritedAndNullFactoryResultsAreCached(): void
    {
        $calls = 0;
        $root = new Container(['input' => static fn() => 'old root value']);
        $root->scoped('input');
        $root->scoped('optional', static function () use (&$calls) {
            $calls++;
            return null;
        });
        $scope = $root->createScope(['input' => false]);
        self::assertFalse($scope->get('input'));
        self::assertTrue($scope->has('optional'));
        self::assertNull($scope->get('optional'));
        self::assertNull($scope->get('optional'));
        self::assertSame(1, $calls);
        $scope->close();

        $scope = $root->createScope();
        self::assertFalse($scope->has('input'));
        $this->expectException(ServiceNotFoundException::class);
        try {
            $scope->get('input');
        } finally {
            $scope->close();
        }
    }

    public function testCannotSeedUndeclaredRootId(): void
    {
        $this->expectException(ServiceResolveException::class);
        $this->expectExceptionMessage('Cannot seed undeclared');
        (new Container())->createScope([ScopeShared::class => new \stdClass()]);
    }

    public function testCannotInstallChildAsGlobalContainer(): void
    {
        $root = (new ContainerBuilder())->build();
        $scope = $root->createScope();
        $this->expectException(ServiceResolveException::class);
        try {
            Container::setInstance($scope);
        } finally {
            self::assertSame($root, Container::instance());
            $scope->close();
        }
    }

    #[DataProvider('rootCaptureIds')]
    public function testResolvingRootServicesThroughChildRejectsScopedCapture(string $id): void
    {
        $root = new Container(['factory' => static fn(Container $c) => $c->get('state')]);
        $root->scoped(ScopeState::class);
        $root->bind(ScopeStateContract::class, ScopeState::class);
        $root->alias('state', ScopeStateContract::class);
        $scope = $root->createScope();
        self::assertInstanceOf(ScopeState::class, $scope->get('state'));

        try {
            foreach ([$root, $scope] as $container) {
                try {
                    $container->get($id);
                    self::fail('Expected a scope lifetime violation');
                } catch (ServiceResolveException $e) {
                    self::assertStringContainsString('request-scoped service', $e->getMessage());
                }
            }
        } finally {
            $scope->close();
        }
    }

    public static function rootCaptureIds(): iterable
    {
        yield 'bound dependency' => [ScopeDirectCapture::class];
        yield 'transitive dependency' => [ScopeIndirectCapture::class];
        yield 'lazy dependency' => [ScopeLazyCapture::class];
        yield 'inject alias' => [ScopeAliasCapture::class];
        yield 'explicit factory' => ['factory'];
    }

    public function testScopedFactoriesDetectCyclesAndLeaveUnrelatedResolutionUsable(): void
    {
        $root = new Container();
        $root->scoped('a', static fn(Container $c) => $c->get('b'));
        $root->scoped('b', static fn(Container $c) => $c->get('a'));
        $scope = $root->createScope();
        $this->expectException(CircularDependencyException::class);
        try {
            $scope->get('a');
        } finally {
            self::assertSame($root->get(ScopeShared::class), $scope->get(ScopeShared::class));
            $scope->close();
        }
    }

    public function testDumperRejectsEmittedRootConstructorLookupOfScopedBinding(): void
    {
        $root = new Container([ScopeDirectCapture::class => static fn() => throw new \LogicException()]);
        $root->scoped(ScopeState::class);
        $root->bind(ScopeStateContract::class, ScopeState::class);
        $path = sys_get_temp_dir() . '/di-request-scope-' . bin2hex(random_bytes(8)) . '.php';

        $this->expectException(ServiceResolveException::class);
        $this->expectExceptionMessage('Cannot compile root service');
        try {
            (new ContainerDumper())->dump($root, $path);
        } finally {
            try {
                self::assertFileDoesNotExist($path);
            } finally {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function testCompiledContainerStillUsesRuntimeScopeDeclarations(): void
    {
        $root = new Container([
            ScopeShared::class => static fn(Container $c) => new ScopeShared($c),
            ScopeDirectCapture::class => static fn() => throw new \LogicException(),
        ]);
        $root->scoped(ScopeDirectCapture::class);
        $path = tempnam(sys_get_temp_dir(), 'di-scope-');
        try {
            (new ContainerDumper())->dump($root, $path);
            self::assertArrayNotHasKey(ScopeDirectCapture::class, require $path);
            $compiled = new CompiledContainer($path);
            $compiled->scoped(ScopeDirectCapture::class);
            $compiled->scoped(ScopeState::class);
            $compiled->bind(ScopeStateContract::class, ScopeState::class);
            $scope = $compiled->createScope();
            try {
                self::assertSame($compiled, $scope->get(ScopeShared::class)->container);
                self::assertSame($scope->get(ScopeState::class), $scope->get(ScopeDirectCapture::class)->state);
            } finally {
                $scope->close();
            }
        } finally {
            unlink($path);
        }
    }
}

final readonly class ScopeIdentity
{
    public function __construct(public string $name) {}
}

interface ScopeStateContract {}

final class ScopeState implements ScopeStateContract
{
    public int $count = 0;
}

final readonly class ScopeShared
{
    public function __construct(public ContainerInterface $container) {}
}

final readonly class ScopeHandler
{
    public function __construct(
        public ScopeIdentity $identity,
        public ScopeStateContract $state,
        public ScopeShared $shared,
        public RequestScope $container,
    ) {}
}

final readonly class ScopeDirectCapture
{
    public function __construct(public ScopeStateContract $state) {}
}

final readonly class ScopeIndirectCapture
{
    public function __construct(public ScopeDirectCapture $service) {}
}

final readonly class ScopeLazyCapture
{
    public function __construct(#[Lazy] public ScopeState $state) {}
}

final readonly class ScopeAliasCapture
{
    public function __construct(#[Inject('state')] public ScopeStateContract $state) {}
}
