<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Pdf\Builder\PageBuilder;
use Pdf\Color\Color;
use Pdf\Document;
use Pdf\Geometry\PageSize;
use Pdf\Geometry\Point;
use Pdf\Geometry\Unit;
use Pdf\Interactive\Js;
use Pdf\Node\Dropdown;
use Pdf\Node\Paragraph;
use Pdf\Node\Path;
use Pdf\Style\Border;
use Pdf\Style\Paint;
use Pdf\Style\StylePatch;
use Pdf\Style\TextAlign;

/*
 * One page, two renderings. The page itself shows every product; a hidden layer
 * over it holds a shorter table with the unstocked rows taken out and the gap
 * closed up. The STOCKED / ALL dropdown shows or hides that layer.
 *
 * The switch needs a viewer that runs PDF JavaScript, such as desktop Chrome.
 * Others (expect this of Preview, Safari and iOS) keep showing the full table.
 */

$products = [
    ['Model' => 'GB-50', 'Description' => '50 gpm grease interceptor', 'Min' => 4, 'On hand' => 6],
    ['Model' => 'GB-75', 'Description' => '75 gpm grease interceptor', 'Min' => 2, 'On hand' => 1],
    ['Model' => 'GB-250', 'Description' => '100 gpm grease interceptor, 275 gal', 'Min' => 0, 'On hand' => 0],
    ['Model' => 'GB-500', 'Description' => '200 gpm grease interceptor, 500 gal', 'Min' => 1, 'On hand' => 1],
    ['Model' => 'GB-1000', 'Description' => '200 gpm grease interceptor, 1000 gal', 'Min' => 0, 'On hand' => 0],
    ['Model' => 'FCR1', 'Description' => 'Riser, 4 - 18 in', 'Min' => 10, 'On hand' => 12],
    ['Model' => 'FCR2', 'Description' => 'Riser, 18 - 33 in', 'Min' => 0, 'On hand' => 0],
    ['Model' => 'SV24', 'Description' => 'Sampling port, 24 in', 'Min' => 3, 'On hand' => 2],
];
$stocked = array_values(array_filter($products, static fn (array $row): bool => $row['Min'] > 0));

$green = Color::fromHex('#127339');
$columns = ['Model' => 110, 'Description' => 360, 'Min' => 100, 'On hand' => 100];
[$left, $top, $rowHeight] = [61, 120, 22];

// Where the dropdown goes: on the pill drawn by the closure below.
[$pillX, $pillY, $pillWidth, $pillHeight] = [651, 70, 80, 16];

$draw = static function (PageBuilder $p, array $rows, Color $pillFill, Color $pillInk) use (
    $green, $columns, $left, $top, $rowHeight, $pillX, $pillY, $pillWidth, $pillHeight,
): void {
    $cell = static fn (string $text, StylePatch $patch): Paragraph => new Paragraph($text, $patch);

    $p->placeImage(61, 52, 34, 34, __DIR__ . '/../tests/fixtures/logo.svg');
    $p->place(106, 58, 400, 24, [$cell('Branch stocking form', new StylePatch(bold: true, fontSizePt: 18))]);

    $p->frame($pillX, $pillY, $pillWidth, $pillHeight, background: $pillFill);
    $p->place($pillX + $pillWidth - 12, $pillY + 6, 7, 5, [
        Path::polygon([new Point(0, 0), new Point(7, 0), new Point(3.5, 5)], Paint::filled($pillInk), Unit::Pt),
    ]);

    $width = array_sum($columns);
    $p->frame($left, $top, $width, $rowHeight, background: $green);
    foreach ([null, ...$rows] as $i => $row) {
        $y = $top + $i * $rowHeight;
        $x = $left;
        foreach ($columns as $name => $columnWidth) {
            $p->place($x + 6, $y + 5, $columnWidth - 12, $rowHeight - 6, [$cell(
                (string) ($row === null ? $name : $row[$name]),
                new StylePatch(
                    bold: $row === null,
                    fontSizePt: 10,
                    color: $row === null ? Color::white() : Color::black(),
                    align: in_array($name, ['Min', 'On hand'], true) ? TextAlign::Right : TextAlign::Left,
                ),
            )]);
            $x += $columnWidth;
        }
        $p->hline($left, $y + $rowHeight, $width, Border::uniform(0.5, Color::gray(190)));
    }

    $p->place($left, $top + (count($rows) + 1) * $rowHeight + 10, $width, 14, [
        $cell(count($rows) . ' products', new StylePatch(fontSizePt: 9, color: Color::gray(110))),
    ]);
};

Document::create()
    ->meta(fn ($m) => $m->title('Branch stocking form'))
    ->page(function (PageBuilder $p) use (
        $draw, $products, $stocked, $green, $pillX, $pillY, $pillWidth, $pillHeight,
    ): void {
        $p->size(PageSize::letter())->landscape()->units(Unit::Pt)->margin(0);

        $draw($p, $products, Color::gray(232), Color::gray(50));

        $p->placeLayer(0, 0, 792, 612, 'stocked_layer', static fn (PageBuilder $layer) => $draw(
            $layer,
            $stocked,
            Color::fromHex('#d4edbd'),
            $green,
        ));

        // After the layer, so it stays on top and clickable.
        $p->place($pillX, $pillY, $pillWidth, $pillHeight, [new Dropdown(
            name: 'products',
            options: ['STOCKED', 'ALL'],
            value: 'ALL',
            heightPt: $pillHeight,
            tooltip: 'Show all products, or only the ones this branch stocks',
            patch: new StylePatch(fontSizePt: 8),
            align: TextAlign::Center,
            framed: false,
            change: Js::showByValue(['STOCKED' => 'stocked_layer', 'ALL' => null]),
        )]);
    })
    ->save(__DIR__ . '/toggle-layer.pdf');

echo 'Wrote ' . __DIR__ . "/toggle-layer.pdf\n";
