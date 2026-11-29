<?php

declare(strict_types=1);

namespace Pdf\Tests\Unit;

use Pdf\Output\PdfOutput;
use PHPUnit\Framework\TestCase;

final class PdfOutputTest extends TestCase
{
    private function disposition(string $name): string
    {
        return (new \ReflectionMethod(PdfOutput::class, 'encodeFilename'))->invoke(new PdfOutput('%PDF'), $name);
    }

    public function test_an_ascii_filename_is_sent_as_a_quoted_string(): void
    {
        self::assertSame('filename="report.pdf"', $this->disposition('report.pdf'));
    }

    public function test_characters_that_would_break_the_quoted_string_are_dropped(): void
    {
        self::assertSame('filename="ab; x=c.pdf"', $this->disposition("a\"b\\; x=\"c\r\n.pdf"));
    }

    public function test_a_non_ascii_filename_uses_the_rfc_5987_form(): void
    {
        self::assertSame("filename*=UTF-8''r%C3%A9sum%C3%A9.pdf", $this->disposition('résumé.pdf'));
    }
}
