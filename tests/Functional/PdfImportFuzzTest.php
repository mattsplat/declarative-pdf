<?php

declare(strict_types=1);

namespace Pdf\Tests\Functional;

use Pdf\Document;
use Pdf\Exception\PdfException;
use Pdf\Font\FontRepository;
use Pdf\Import\PdfImportDocument;
use Pdf\Import\PdfReader;
use Pdf\Render\DocumentRenderer;
use Pdf\Support\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Backs the SECURITY.md promise for the importer: damaged input is either
 * read or refused with a {@see PdfException} — never a TypeError, a warning
 * or a loop that does not end. The mutations are seeded, so a failure names a
 * case that can be replayed.
 */
final class PdfImportFuzzTest extends TestCase
{
    private const CASES = 2000;

    public function test_damaged_pdfs_are_read_or_refused(): void
    {
        $seeds = [self::source(compress: false), self::source(compress: true)];
        mt_srand(12345);

        $refused = 0;
        for ($case = 0; $case < self::CASES; $case++) {
            $bytes = self::mutate($seeds[$case % 2], $case % 5);

            try {
                $document = new PdfImportDocument(new PdfReader($bytes));
                for ($page = 1; $page <= min($document->pageCount(), 3); $page++) {
                    $document->page($page)->extractText();
                }
            } catch (PdfException) {
                $refused++;
            } catch (\Throwable $error) {
                self::fail(sprintf('Case %d raised %s: %s', $case, $error::class, $error->getMessage()));
            }
        }

        self::assertGreaterThan(0, $refused, 'the mutations should break at least some inputs');
        self::assertLessThan(self::CASES, $refused, 'and leave at least some readable');
    }

    private static function mutate(string $bytes, int $kind): string
    {
        $length = strlen($bytes);

        switch ($kind) {
            case 0: // truncate
                return substr($bytes, 0, mt_rand(0, $length));
            case 1: // corrupt a few bytes
                for ($i = mt_rand(1, 8); $i > 0; $i--) {
                    $bytes[mt_rand(0, $length - 1)] = chr(mt_rand(0, 255));
                }

                return $bytes;
            case 2: // swap some numbers for hostile ones
                return (string) preg_replace_callback(
                    '/\d+/',
                    static fn (array $m): string => mt_rand(0, 60) === 0
                        ? (string) [0, -1, 99999999999, 2147483648, 7][mt_rand(0, 4)]
                        : $m[0],
                    $bytes,
                );
            case 3: // cut a span out
                $from = mt_rand(0, $length - 1);

                return substr($bytes, 0, $from) . substr($bytes, mt_rand($from, $length));
            default: // splice a span in from elsewhere
                $at = mt_rand(0, $length - 1);

                return substr($bytes, 0, $at)
                    . substr($bytes, mt_rand(0, $length - 1), mt_rand(1, 200))
                    . substr($bytes, $at);
        }
    }

    private static function source(bool $compress): string
    {
        $renderer = new DocumentRenderer(
            FontRepository::withBundledFonts(),
            FixedClock::at('2026-08-26T12:00:00+00:00'),
            $compress,
        );

        return Document::create()->using($renderer)
            ->page(fn ($p) => $p
                ->heading(1, 'Source')
                ->paragraph(str_repeat('Body text here. ', 40))
                ->image(__DIR__ . '/../fixtures/dot-rgba.png'))
            ->toString();
    }
}
