<?php

declare(strict_types=1);

namespace Satag\DoctrineFirebirdDriver\DBAL;

use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\TypeProvider;
use Doctrine\DBAL\Types\Types;
use Generator;
use IteratorAggregate;
use Traversable;

/**
 * dbal 4.6+ type provider carrying the Firebird boolean override (specs/005,
 * delta 2026-12-29, #290).
 *
 * dbal 4.6 deprecates the global `Type::overrideType()` (dbal#7342); the
 * sanctioned path is a provider "with the type already overridden". This
 * decorator resolves `boolean` to {@see FirebirdBooleanType} and delegates
 * every other lookup to the provider it wraps - typically the provider the
 * Connection injected into the platform, so consumer-registered types stay
 * intact.
 *
 * Referenced only under the `interface_exists(TypeProvider::class)` guard
 * (never loaded on the dbal 4.4/4.5 floor).
 *
 * @implements IteratorAggregate<string, Type>
 */
final class FirebirdTypeProvider implements TypeProvider, IteratorAggregate
{
    private readonly TypeProvider $wrapped;

    private FirebirdBooleanType|null $boolean = null;

    public function __construct(TypeProvider $wrapped)
    {
        // Same-class private access is legal; idempotent double-decoration.
        $this->wrapped = $wrapped instanceof self ? $wrapped->wrapped : $wrapped;
    }

    public function get(string $name): Type
    {
        if ($name === Types::BOOLEAN) {
            return $this->boolean ??= new FirebirdBooleanType();
        }

        return $this->wrapped->get($name);
    }

    public function has(string $name): bool
    {
        return $this->wrapped->has($name);
    }

    /** @return Generator<string, Type> */
    public function getIterator(): Traversable
    {
        foreach ($this->wrapped as $typeName => $type) {
            yield $typeName => $typeName === Types::BOOLEAN ? $this->get(Types::BOOLEAN) : $type;
        }
    }
}
