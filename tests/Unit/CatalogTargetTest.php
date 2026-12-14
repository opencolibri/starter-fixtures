<?php

declare(strict_types=1);

namespace OpenColibri\Starter\Fixtures\Tests\Unit;

use OpenColibri\Starter\Fixtures\CatalogTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogTargetTest extends TestCase
{
    public function testTheDefaultChannelKeepsItsCatalogKey(): void
    {
        $target = CatalogTarget::forChannel('web_store', 'Cellar', 'ignored.app.test');

        static::assertTrue($target->isDefaultChannel());
        static::assertSame(CatalogTarget::DEFAULT_KEY, $target->key);
        static::assertNull($target->hostname);
        static::assertStringContainsString('--keep-channel', $target->resetCommand());
    }

    public function testAnotherChannelGetsAChannelOfItsOwn(): void
    {
        $target = CatalogTarget::forChannel('Wine_Shop', 'Cellar', 'wine-shop.app.test');

        static::assertFalse($target->isDefaultChannel());
        static::assertSame('WINE_SHOP', $target->channelCode);
        static::assertSame('wine_shop', $target->key);
        static::assertSame('wine-shop.app.test', $target->hostname);
        static::assertSame('wine_shop_category', $target->menuTaxonCode());
        static::assertStringNotContainsString('--keep-channel', $target->resetCommand());
    }

    #[DataProvider('invalidChannels')]
    public function testRejectsAnInvalidChannelCode(string $channel): void
    {
        $this->expectException(\InvalidArgumentException::class);

        CatalogTarget::forChannel($channel, 'Cellar');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidChannels(): iterable
    {
        yield 'empty' => [''];
        yield 'dash' => ['WINE-SHOP'];
        yield 'starts with an underscore' => ['_SHOP'];
        yield 'mixes with the default catalog' => ['CATALOG'];
    }
}
