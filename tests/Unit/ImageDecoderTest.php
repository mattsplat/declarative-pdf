<?php

declare(strict_types=1);

namespace Pdf\Tests\Unit;

use Pdf\Exception\ImageException;
use Pdf\Image\ImageFactory;
use PHPUnit\Framework\TestCase;

final class ImageDecoderTest extends TestCase
{
    private function fixture(string $name): string
    {
        return dirname(__DIR__) . '/fixtures/' . $name;
    }

    public function test_decodes_a_jpeg(): void
    {
        $image = (new ImageFactory())->fromPath($this->fixture('bar.jpg'));

        self::assertSame(24, $image->widthPx);
        self::assertSame(12, $image->heightPx);
        self::assertSame('DeviceRGB', $image->colorSpace);
        self::assertSame('DCTDecode', $image->filter);
        self::assertFalse($image->hasAlpha());
        self::assertFalse($image->requiresPdf14);
    }

    public function test_decodes_an_rgba_png_into_colour_plus_soft_mask(): void
    {
        $image = (new ImageFactory())->fromPath($this->fixture('dot-rgba.png'));

        self::assertSame(20, $image->widthPx);
        self::assertSame(16, $image->heightPx);
        self::assertSame('DeviceRGB', $image->colorSpace);
        self::assertSame('FlateDecode', $image->filter);
        self::assertTrue($image->hasAlpha(), 'alpha channel becomes a soft mask');
        self::assertTrue($image->requiresPdf14);
        // Soft mask inflates to width*height grayscale bytes plus one filter byte per row.
        self::assertNotNull($image->softMask);
        self::assertSame(20 * 16 + 16, strlen((string) gzuncompress((string) $image->softMask)));
    }

    public function test_decodes_a_gif_via_png(): void
    {
        $image = (new ImageFactory())->fromPath($this->fixture('square.gif'));

        self::assertSame(10, $image->widthPx);
        self::assertSame(10, $image->heightPx);
        self::assertContains($image->colorSpace, ['Indexed', 'DeviceRGB']);
        self::assertSame('FlateDecode', $image->filter);
    }

    public function test_caches_by_path(): void
    {
        $factory = new ImageFactory();

        self::assertSame(
            $factory->fromPath($this->fixture('bar.jpg')),
            $factory->fromPath($this->fixture('bar.jpg')),
        );
    }

    public function test_decodes_a_base64_data_uri(): void
    {
        $bytes = (string) file_get_contents($this->fixture('dot-rgba.png'));
        $uri = 'data:image/png;base64,' . base64_encode($bytes);

        $image = (new ImageFactory())->fromPath($uri);

        self::assertSame(20, $image->widthPx);
        self::assertSame(16, $image->heightPx);
        self::assertTrue($image->hasAlpha());
    }

    public function test_data_uri_type_is_sniffed_from_content_not_the_label(): void
    {
        $bytes = (string) file_get_contents($this->fixture('bar.jpg'));
        // Deliberately mislabel a JPEG as PNG; the content sniff must win.
        $uri = 'data:image/png;base64,' . base64_encode($bytes);

        self::assertSame('DCTDecode', (new ImageFactory())->fromPath($uri)->filter);
    }

    public function test_data_uris_cache_by_content(): void
    {
        $factory = new ImageFactory();
        $uri = 'data:;base64,' . base64_encode((string) file_get_contents($this->fixture('square.gif')));

        self::assertSame($factory->fromPath($uri), $factory->fromPath($uri));
    }

    public function test_a_png_whose_data_inflates_past_its_declared_size_is_rejected(): void
    {
        // A 1x1 RGBA header (5 bytes of pixel data) over 20 MB of IDAT.
        $ihdr = pack('NN', 1, 1) . "\x08\x06\x00\x00\x00";
        $idat = (string) gzcompress(str_repeat("\x00", 20 * 1024 * 1024));
        $png = "\x89PNG\r\n\x1a\n"
            . pack('N', 13) . 'IHDR' . $ihdr . "\x00\x00\x00\x00"
            . pack('N', strlen($idat)) . 'IDAT' . $idat . "\x00\x00\x00\x00"
            . pack('N', 0) . 'IEND' . "\x00\x00\x00\x00";

        $this->expectException(ImageException::class);
        $this->expectExceptionMessage('Cannot inflate PNG image data');
        (new ImageFactory())->fromBytes($png, 'png', 'bomb');
    }

    public function test_rejects_a_malformed_data_uri(): void
    {
        $this->expectException(ImageException::class);
        (new ImageFactory())->fromPath('data:image/png;base64');
    }

    public function test_rejects_a_malformed_url_without_touching_the_network(): void
    {
        $this->expectException(ImageException::class);
        (new ImageFactory())->fromPath('https://');
    }
}
