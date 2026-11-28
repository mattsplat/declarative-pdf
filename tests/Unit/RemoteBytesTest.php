<?php

declare(strict_types=1);

namespace Pdf\Tests\Unit;

use Pdf\Exception\ImageException;
use Pdf\Exception\PdfException;
use Pdf\Image\ImageFactory;
use Pdf\Support\RemoteBytes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only the checks that run before any connection is made — address literals
 * need no DNS, so none of this touches the network.
 */
final class RemoteBytesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function nonPublicUrls(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/logo.png'];
        yield 'private' => ['http://10.0.0.5/logo.png'];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'ipv6 loopback' => ['http://[::1]/logo.png'];
        yield 'ipv4-mapped loopback' => ['http://[::ffff:127.0.0.1]/logo.png'];
    }

    #[DataProvider('nonPublicUrls')]
    public function test_the_guard_refuses_a_non_public_address(string $url): void
    {
        $this->expectException(PdfException::class);
        $this->expectExceptionMessage('not a public address');
        RemoteBytes::fetch($url, 'image/*', publicOnly: true);
    }

    public function test_an_image_factory_passes_the_guard_on(): void
    {
        $this->expectException(ImageException::class);
        $this->expectExceptionMessage('not a public address');
        (new ImageFactory(publicUrlsOnly: true))->fromPath('http://127.0.0.1/logo.png');
    }
}
