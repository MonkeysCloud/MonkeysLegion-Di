<?php
declare(strict_types=1);

namespace MonkeysLegion\DI;

/** A one-shot child container. The caller owns its lifetime. */
final class RequestScope extends Container
{
    /** @param array<string, mixed> $values Initial values for declared scoped IDs. */
    public function __construct(Container $root, array $values = [])
    {
        $this->initializeScope($root, $values);
    }

    /** Drop the scope's references, without resetting the root or externally held services. */
    public function close(): void
    {
        $this->closeScope();
    }
}
