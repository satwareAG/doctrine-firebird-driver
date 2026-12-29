<?php

declare(strict_types=1);

namespace Satag\DoctrineFirebirdDriver\Test\Unit\DBAL;

use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\DBAL\Types\TypeProvider;
use PHPUnit\Framework\TestCase;
use Satag\DoctrineFirebirdDriver\DBAL\FirebirdBooleanType;
use Satag\DoctrineFirebirdDriver\DBAL\FirebirdTypeProvider;

/**
 * Contract of the dbal 4.6+ type-provider decorator (specs/005 delta 2026-12-29).
 *
 * Guarantees the Firebird boolean mapping per-connection without the
 * deprecated global Type::overrideType(): 'boolean' resolves to
 * FirebirdBooleanType, everything else delegates to the wrapped provider.
 */
final class FirebirdTypeProviderTest extends TestCase
{
    protected function setUp(): void
    {
        if (! interface_exists(TypeProvider::class)) {
            // dbal < 4.6 has no type-provider seam (specs/005 delta 2026-12-29):
            // the decorator is never loaded there.
            self::markTestSkipped('dbal >= 4.6 only: TypeProvider interface absent.');
        }
    }

    public function testGetBooleanReturnsFirebirdBooleanType(): void
    {
        $provider = new FirebirdTypeProvider(Type::getTypeRegistry());

        self::assertInstanceOf(FirebirdBooleanType::class, $provider->get(Types::BOOLEAN));
    }

    public function testGetDelegatesForNonBooleanTypes(): void
    {
        $provider = new FirebirdTypeProvider(Type::getTypeRegistry());

        self::assertSame(
            Type::getTypeRegistry()->get(Types::STRING),
            $provider->get(Types::STRING),
        );
    }

    public function testHasDelegates(): void
    {
        $provider = new FirebirdTypeProvider(Type::getTypeRegistry());

        self::assertTrue($provider->has(Types::BOOLEAN));
        self::assertTrue($provider->has(Types::STRING));
        self::assertFalse($provider->has('no-such-type'));
    }

    public function testIterationDelegatesAndKeepsBooleanOverrideVisible(): void
    {
        $provider   = new FirebirdTypeProvider(Type::getTypeRegistry());
        $resolved   = [];
        $boolIsMine = false;

        foreach ($provider as $typeName => $type) {
            $resolved[] = $typeName;
            if ($typeName === Types::BOOLEAN) {
                $boolIsMine = $type instanceof FirebirdBooleanType;
            }
        }

        self::assertContains(Types::BOOLEAN, $resolved);
        self::assertTrue($boolIsMine);
    }

    public function testGetReturnsStableBooleanInstance(): void
    {
        $provider = new FirebirdTypeProvider(Type::getTypeRegistry());

        self::assertSame($provider->get(Types::BOOLEAN), $provider->get(Types::BOOLEAN));
    }

    public function testDoubleWrappingUnwrapsToTheInnerBase(): void
    {
        $inner    = new FirebirdTypeProvider(Type::getTypeRegistry());
        $provider = new FirebirdTypeProvider($inner);

        self::assertSame(
            Type::getTypeRegistry()->get(Types::STRING),
            $provider->get(Types::STRING),
        );
        self::assertInstanceOf(FirebirdBooleanType::class, $provider->get(Types::BOOLEAN));
    }
}
