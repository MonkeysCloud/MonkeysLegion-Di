# MonkeysLegion DI

A production-ready **PSR-11** dependency injection container for PHP 8.4+ with auto-wiring, PHP attributes, interface binding, and compiled container support.

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

## Installation

```bash
composer require monkeyscloud/monkeyslegion-di
```

## Quick Start

```php
use MonkeysLegion\DI\Container;

$container = new Container([
    LoggerInterface::class => fn() => new FileLogger('/var/log/app.log'),
]);

// Auto-wires dependencies automatically
$service = $container->get(UserService::class);
```

## Features

### Auto-Wiring

The container resolves constructor dependencies automatically by inspecting type hints — no configuration needed for concrete classes:

```php
class UserService {
    public function __construct(
        private UserRepository $repo,
        private LoggerInterface $logger,
    ) {}
}

// Just works — both dependencies are resolved recursively
$service = $container->get(UserService::class);
```

### Factory Definitions

Register services with factory closures for full control over instantiation:

```php
$container = new Container([
    PDO::class => fn() => new PDO('mysql:host=localhost;dbname=app', 'user', 'pass'),
    CacheInterface::class => fn(ContainerInterface $c) => new RedisCache(
        $c->get(Redis::class),
    ),
]);
```

### Runtime Registration

Register or override services at runtime:

```php
$container->set('mailer', fn() => new SmtpMailer($config));
$container->set(LoggerInterface::class, new NullLogger());
```

### Interface Binding

Map abstractions to concrete implementations:

```php
$container->bind(LoggerInterface::class, FileLogger::class);
$container->bind(CacheInterface::class, RedisCache::class);

// Now any class depending on LoggerInterface gets FileLogger
$service = $container->get(UserService::class);
```

### PHP 8.4 Attributes

#### `#[Inject]` — Override Parameter Resolution

```php
class NotificationService {
    public function __construct(
        #[Inject('slack.logger')]
        private LoggerInterface $logger,
    ) {}
}
```

#### `#[Transient]` — Fresh Instance Every Time

```php
#[Transient]
class RequestContext {
    public readonly string $id;
    
    public function __construct() {
        $this->id = uniqid('req_', true);
    }
}

// Each call returns a new instance
$a = $container->get(RequestContext::class);
$b = $container->get(RequestContext::class);
assert($a !== $b);
```

#### `#[Singleton]` — Explicit Singleton (Default Behavior)

```php
#[Singleton]
class DatabaseConnection {
    // Cached after first resolution (this is the default lifecycle,
    // but the attribute makes intent explicit)
}
```

#### `#[Tagged]` — Service Aggregation

```php
#[Tagged('event.listener')]
class UserCreatedListener { /* ... */ }

#[Tagged('event.listener')]
class AuditLogListener { /* ... */ }

// Retrieve all tagged services
$listeners = $container->getTagged('event.listener');
```

### Service Tagging (Programmatic)

```php
$container->tag(UserCreatedListener::class, 'event.listener');
$container->tag(AuditLogListener::class, ['event.listener', 'loggable']);

$listeners = $container->getTagged('event.listener');
```

### Transient Lifecycle (Programmatic)

```php
$container->transient(RequestContext::class);
```

### Builder Pattern

Use `ContainerBuilder` for structured setup with providers:

```php
use MonkeysLegion\DI\ContainerBuilder;

$builder = new ContainerBuilder();

$builder
    ->addDefinitions([
        PDO::class => fn() => new PDO($dsn, $user, $pass),
    ])
    ->set('app.debug', fn() => true)
    ->bind(LoggerInterface::class, FileLogger::class)
    ->tag(UserCreatedListener::class, 'event.listener')
    ->transient(RequestContext::class);

$container = $builder->build();
```

### Request scopes (opt-in)

Declare request-owned IDs on the root **before resolving any services**. Each scope
receives its own inputs, autowires declared concrete services, and evaluates declared
factories at most once per scope. Non-scoped IDs (including unregistered concrete IDs
resolved by `get()`) are resolved on the root, even on their first lookup. A root
factory receives the root, not the scope that requested it.

```php
use MonkeysLegion\DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;

$root = (new ContainerBuilder())
    ->scoped(ServerRequestInterface::class) // supplied by the request boundary
    ->scoped('request.locale', static fn(ContainerInterface $c) =>
        $c->get(ServerRequestInterface::class)->getAttribute('locale', 'en'))
    ->scoped(RequestHandler::class)       // application class, autowired in the scope
    ->build();

$scope = $root->createScope([ServerRequestInterface::class => $request]);
try {
    $response = $scope->get(RequestHandler::class)->handle($request);
} finally {
    $scope->close();
}
```

- Seed only declared, canonical IDs. Aliases and interface bindings that lead to
  a scoped ID resolve the same value. An unseeded ID with neither a factory nor
  an autowirable class is unavailable in that scope. A scoped declaration takes
  precedence over any ordinary root definition for that ID.
- The child is never installed as the global container. `close()` is idempotent,
  drops the child's references, and prevents further resolution. It does not close
  external resources, reset the root, or revoke values held by the caller. Keep the
  scope open through any work (including streaming) that still needs its state.
- Configure lifetimes on the root, not on the child. Scoped services use their
  seed, scoped factory, or eager autowiring; normal root extenders and lifecycle
  attributes do not change scoped construction. Use a scoped factory if special
  construction is needed. `make()` is uncached; use `get()` for declared scoped IDs.
- Root lookups of scoped IDs fail with a lifetime error, including lookups made
  by root factories and by autowiring. The dumper rejects scoped lookups in the
  constructor factories it actually emits; it does not validate the entire runtime
  dependency graph or inspect arbitrary callback bodies, captured values, or globals.
  Apply the same scoped registrations when loading a compiled container; the cache
  never stores scoped definitions or request values.
- This package does not open a scope for framework requests. A host must seed each
  scope, resolve request consumers from it, and close it at the request boundary.
  Existing globals and stateful root services still require separate auditing.

### Compiled Container (Production)

Pre-compile the container for faster boot times in production:

```php
use MonkeysLegion\DI\ContainerBuilder;
use MonkeysLegion\DI\ContainerDumper;

// Build and dump (deploy step)
$builder = new ContainerBuilder();
$builder->addDefinitions([/* ... */]);
$container = $builder->build();

$dumper = new ContainerDumper();
$dumper->dump($container, '/var/cache/compiled_container.php');

// Load in production (fast boot)
$builder = new ContainerBuilder();
$builder
    ->addDefinitions([/* same definitions */])
    ->enableCompilation('/var/cache');

$container = $builder->build(); // Returns CompiledContainer if cache exists
```

### Static Instance & ContainerAware Trait

For scenarios where constructor injection is not possible (e.g., legacy code or deep inheritance), the container supports a global static instance and a helper trait.

**1. Bootstrap Setup:**

```php
use MonkeysLegion\DI\Container;
use MonkeysLegion\DI\Traits\ContainerAware;

$container = new Container();
// ... logic to add definitions, bindings, etc.

// Set the global instance for both the Container and the Trait
Container::setInstance($container);
```

**2. Using ContainerAware Trait:**

```php
class LegacyService {
    use ContainerAware;

    public function doSomething() {
        // Access dependencies without constructor injection
        $db = $this->resolve(Database::class);
        
        if ($this->has('feature_flag')) {
            // ...
        }
    }
}
```

### Testing Support

```php
// Reset cached instances between tests
$container->reset();
```

## API Reference

### `Container`

| Method | Description |
|---|---|
| `setInstance(Container $container): void` | Sets the global static instance. |
| `instance(): self` | Retrieves the global instance (throws if not set). |
| `resetInstance(): void` | Clears the global static instance. |
| `get(string $id): mixed` | Resolve a service (PSR-11) |
| `has(string $id): bool` | Check if service exists (PSR-11) |
| `set(string $id, callable\|object $def): void` | Register/override at runtime |
| `bind(string $abstract, string $concrete): void` | Map interface → implementation |
| `tag(string $id, string\|array $tags): void` | Tag a service |
| `getTagged(string $tag): array` | Get all services with a tag |
| `transient(string $id): void` | Mark as non-singleton |
| `reset(): void` | Clear cached instances |
| `getDefinitions(): array` | Get registered definitions |

### `ContainerBuilder`

| Method | Description |
|---|---|
| `addDefinitions(array $defs): self` | Merge definitions (won't overwrite) |
| `set(string $id, callable\|object $def): self` | Register single definition |
| `bind(string $abstract, string $concrete): self` | Map interface → implementation |
| `tag(string $id, string\|array $tags): self` | Tag a service |
| `transient(string $id): self` | Mark as non-singleton |
| `enableCompilation(string $dir): self` | Enable compiled container |
| `build(): Container` | Build the container |

### `ContainerAware` Trait

| Method | Description |
|---|---|
| `resolve(string $id): mixed` | Resolves a service from the global container. |
| `has(string $id): bool` | Checks if a service exists. |
| `container(): ContainerInterface` | Returns the global container instance. |

### Attributes

| Attribute | Target | Description |
|---|---|---|
| `#[Inject('id')]` | Parameter | Override auto-wired parameter |
| `#[Singleton]` | Class | Explicit singleton (default) |
| `#[Transient]` | Class | New instance per `get()` |
| `#[Tagged('tag')]` | Class | Auto-register tag (repeatable) |

## Error Handling

The container throws PSR-11 compliant exceptions:

- **`ServiceNotFoundException`** — service ID not found (`Psr\Container\NotFoundExceptionInterface`)
- **`ServiceResolveException`** — circular dependency or unresolvable parameter (`Psr\Container\ContainerExceptionInterface`)

## Requirements

- PHP 8.4+
- `psr/container ^2.0`

## Testing

```bash
composer install
vendor/bin/phpunit --testdox
```

## License

MIT
