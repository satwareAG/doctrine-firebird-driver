<?php

declare(strict_types=1);

namespace Satag\DoctrineFirebirdDriver\Compat;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\TypeProvider;

use function method_exists;

/**
 * Compatibility helpers for DBAL 4.4 / 4.5 Column API divergence.
 *
 * DBAL 4.5 (doctrine/dbal#7490) deprecates Column::getType() in favour of
 * Column::getTypeName() and resolves the Type instance through the registry.
 * Feature detection (method_exists) keeps one code base on both API shapes;
 * no version sniffing.
 *
 * dbal 4.6 additionally deprecates the static Type::getType() resolution
 * (dbal#7342): callers that CAN reach their connection's provider pass it as
 * $provider (platforms stash the injected provider at setTypeProvider time);
 * static contexts (e.g. the Comparator) fall back to the registry path.
 *
 * @see https://github.com/doctrine/dbal/pull/7490
 * @see https://github.com/doctrine/dbal/pull/7342
 */
final class ColumnCompat
{
    /**
     * Returns the Type instance of the column, resolved through the given
     * provider when available, otherwise through the registry.
     */
    public static function type(Column $column, TypeProvider|null $provider = null): Type
    {
        if ($provider !== null && method_exists($column, 'getTypeName')) {
            return $provider->get($column->getTypeName());
        }

        if (method_exists($column, 'getTypeName')) {
            // Registry fallback for static contexts: deprecated on dbal >= 4.6
            // (runtime effect nil in the default no-trigger mode).
            // @phpstan-ignore staticMethod.deprecated (dbal < 4.6 path; provider not reachable here)
            return Type::getType($column->getTypeName());
        }

        // @phpstan-ignore method.deprecated (dbal 4.5 shape; deprecated again on 4.6)
        return $column->getType();
    }

    /**
     * Sets the column's type by doctrine type name, on both Column API shapes.
     *
     * dbal 4.5+ carries the type NAME (setTypeName); the dbal 4.4 floor only
     * accepts a Type instance, resolved through the registry. The deprecated
     * static is the only 4.4-shape path; dbal 4.6 validates instances against
     * the registry, so fresh `new StringType()`-style instances are rejected.
     */
    public static function setName(Column $column, string $typeName): void
    {
        if (method_exists($column, 'setTypeName')) {
            $column->setTypeName($typeName);

            return;
        }

        // @phpstan-ignore staticMethod.deprecated, method.deprecated (dbal 4.4 floor shape only)
        $column->setType(Type::getType($typeName));
    }
}
