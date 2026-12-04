<?php

declare(strict_types=1);

use Mk\Framework\I18n\LocalizedImageUrl;
use PHPUnit\Framework\TestCase;

final class LocalizedImageUrlTest extends TestCase
{
    public function testPinsOnlyTheInternalImageProxy(): void
    {
        self::assertSame('/api/image.php?item=abc&retained=1&locale=' . (extension_loaded('intl') ? 'cs' : 'en'), LocalizedImageUrl::pin('/api/image.php?item=abc&retained=1', 'cs'));
        self::assertSame('/api/image.php?item=abc&locale=en', LocalizedImageUrl::pin('/api/image.php?item=abc&locale=en', 'cs'));
        self::assertSame('https://example.test/api/image.php?item=abc', LocalizedImageUrl::pin('https://example.test/api/image.php?item=abc', 'cs'));
        self::assertSame('//example.test/api/image.php?item=abc', LocalizedImageUrl::pin('//example.test/api/image.php?item=abc', 'cs'));
        self::assertSame('/api/image.php/extra?item=abc', LocalizedImageUrl::pin('/api/image.php/extra?item=abc', 'cs'));
    }
}
