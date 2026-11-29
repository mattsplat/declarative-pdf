<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Pdf\Builder\PageBuilder;
use Pdf\Document;

/*
 * FPDF tutorial 1 ("Hello World"): the smallest useful document. You list the
 * blocks; the layout engine wraps the text and places everything. intro.php
 * is the same idea with styling, a header and page numbers.
 */

Document::create()
    ->page(fn (PageBuilder $p) => $p
        ->heading(1, 'Hello, World')
        ->paragraph('This paragraph wraps to the page width on its own. There is no cursor to '
            . 'move and no line height to add up: you say what is on the page, in order.')
        ->bulletList(['Headings, paragraphs and lists', 'Tables, images and charts', 'Page breaks handled for you']))
    ->save(__DIR__ . '/hello.pdf');

echo 'Wrote ' . __DIR__ . "/hello.pdf\n";
