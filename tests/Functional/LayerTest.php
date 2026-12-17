<?php

declare(strict_types=1);

namespace Pdf\Tests\Functional;

use Pdf\Builder\PageBuilder;
use Pdf\Color\Color;
use Pdf\Document;
use Pdf\Exception\LayoutException;
use Pdf\Geometry\PageSize;
use Pdf\Geometry\Unit;
use Pdf\Interactive\Js;
use Pdf\Node\Checkbox;
use Pdf\Node\Dropdown;
use Pdf\Node\Paragraph;
use Pdf\Node\Path;
use Pdf\Node\TextField;
use Pdf\Node\Watermark;
use Pdf\Style\Border;
use Pdf\Style\GradientStop;
use Pdf\Style\LinearGradient;
use Pdf\Style\Paint;
use Pdf\Style\StylePatch;
use Pdf\Style\TextAlign;
use Pdf\Tests\Support\Golden;
use Pdf\Tests\Support\Pdf;
use PHPUnit\Framework\TestCase;

final class LayerTest extends TestCase
{
    /** @param \Closure(PageBuilder): mixed $draw */
    private function page(\Closure $draw): string
    {
        return Document::create()->using(Pdf::deterministicRenderer())
            ->page(function (PageBuilder $p) use ($draw): void {
                $p->size(PageSize::letter())->landscape()->units(Unit::Pt);
                $draw($p);
            })
            ->toString();
    }

    /** The dictionary (and stream, if any) of the object holding the field `$name`. */
    private function field(string $pdf, string $name): string
    {
        foreach ($this->objects($pdf) as $body) {
            if (str_contains($body, '/T (' . $name . ')')) {
                return $body;
            }
        }

        self::fail("No field named {$name}.");
    }

    private function appearance(string $pdf, string $name): string
    {
        self::assertSame(1, preg_match('#/AP <</N (\d+) 0 R>>#', $this->field($pdf, $name), $m));

        return $this->objects($pdf)[(int) $m[1]];
    }

    /** @return array<int, string> object number => body */
    private function objects(string $pdf): array
    {
        preg_match_all('/^(\d+) 0 obj\n(.*?)\nendobj$/ms', $pdf, $m);

        return array_combine(array_map('intval', $m[1]), $m[2]);
    }

    /** A stock table with a STOCKED / ALL dropdown: the feature end to end. */
    private function stockingForm(): string
    {
        $table = static function (PageBuilder $p, array $rows, Color $pill): void {
            $p->frame(40, 40, 80, 14, background: $pill);
            foreach ($rows as $i => $row) {
                $p->place(40, 60 + 16 * $i, 200, 14, [new Paragraph($row)]);
                $p->hline(40, 75 + 16 * $i, 200);
            }
        };

        return $this->page(static function (PageBuilder $p) use ($table): void {
            $table($p, ['GB-50', 'GB-75', 'GB-250'], Color::gray(230));
            $p->placeLayer(0, 0, 792, 612, 'stocked_layer', static function (PageBuilder $layer) use ($table): void {
                $table($layer, ['GB-50', 'GB-250'], Color::rgb(212, 237, 189));
            });
            $p->place(40, 40, 80, 14, [new Dropdown(
                name: 'products',
                options: ['STOCKED', 'ALL'],
                value: 'ALL',
                heightPt: 14,
                patch: new StylePatch(fontSizePt: 7),
                align: TextAlign::Center,
                framed: false,
                change: Js::showByValue(['STOCKED' => 'stocked_layer', 'ALL' => null]),
            )]);
        });
    }

    public function test_a_layer_is_a_hidden_read_only_button_drawn_over_its_area(): void
    {
        $pdf = $this->page(static fn (PageBuilder $p) => $p->placeLayer(
            100,
            50,
            300,
            200,
            'alt',
            static fn (PageBuilder $l) => $l->place(110, 60, 200, 20, [new Paragraph('Alternate')]),
        ));

        $field = $this->field($pdf, 'alt');
        self::assertStringContainsString('/FT /Btn', $field);
        self::assertStringContainsString('/Ff 65537', $field);
        self::assertStringContainsString("/F 6\n", $field);
        self::assertStringContainsString('/Rect [100.00 362.00 400.00 562.00]', $field);
        self::assertStringNotContainsString('/MK', $field);

        // Page-space content: /BBox equals /Rect, so it maps on unchanged.
        $appearance = $this->appearance($pdf, 'alt');
        self::assertStringContainsString('/BBox [100.00 362.00 400.00 562.00] /Resources 2 0 R', $appearance);
        self::assertStringContainsString("q 1.000 g 100.00 362.00 300.00 200.00 re f Q\n", $appearance);
        self::assertStringContainsString('(Alternate) Tj', $appearance);
        self::assertSame(1, substr_count($pdf, '(Alternate) Tj'));
    }

    public function test_a_layer_can_start_visible_and_transparent(): void
    {
        $pdf = $this->page(static fn (PageBuilder $p) => $p->placeLayer(
            0,
            0,
            100,
            100,
            'alt',
            static fn (PageBuilder $l) => $l->hline(10, 10, 50),
            visible: true,
            background: null,
        ));

        self::assertStringContainsString("/F 4\n", $this->field($pdf, 'alt'));
        self::assertSame(1, substr_count($this->appearance($pdf, 'alt'), ' re f'));
    }

    public function test_a_layer_takes_images_vectors_and_gradients(): void
    {
        $fixtures = dirname(__DIR__) . '/fixtures';
        $pdf = $this->page(static fn (PageBuilder $p) => $p->placeLayer(
            0,
            0,
            792,
            612,
            'alt',
            static fn (PageBuilder $l) => $l
                ->placeImage(10, 10, 50, 50, $fixtures . '/bar.jpg')
                ->placeSvg(70, 10, 50, 50, $fixtures . '/icon.svg')
                ->place(10, 80, 100, 40, [Path::rectangle(
                    100,
                    40,
                    new Paint(fill: LinearGradient::horizontal([
                        new GradientStop(0.0, Color::white()),
                        new GradientStop(1.0, Color::black()),
                    ]), fillAlpha: 0.5),
                    Unit::Pt,
                )]),
        ));

        $appearance = $this->appearance($pdf, 'alt');
        self::assertStringContainsString('/I1 Do', $appearance);
        self::assertMatchesRegularExpression('#/(Sh\d+) sh#', $appearance);
        self::assertStringContainsString('/GSa500_1000 gs', $appearance);

        // All of it resolves through the shared page resources.
        $resources = $this->objects($pdf)[2];
        self::assertMatchesRegularExpression('#/I1 \d+ 0 R#', $resources);
        self::assertMatchesRegularExpression('#/Sh\d+ \d+ 0 R#', $resources);
        self::assertMatchesRegularExpression('#/GSa500_1000 \d+ 0 R#', $resources);
    }

    public function test_one_layer_name_on_two_pages_is_one_field_with_two_drawings(): void
    {
        $page = static fn (string $text): \Closure => static fn (PageBuilder $p) => $p->placeLayer(
            0,
            0,
            100,
            50,
            'alt',
            static fn (PageBuilder $l) => $l->place(0, 0, 100, 20, [new Paragraph($text)]),
        );
        $pdf = Document::create()->using(Pdf::deterministicRenderer())
            ->page($page('First'))
            ->page($page('Second'))
            ->toString();

        self::assertMatchesRegularExpression('#/Kids \[\d+ 0 R \d+ 0 R\]#', $this->field($pdf, 'alt'));
        self::assertSame(2, substr_count($pdf, "/F 6\n"));
        self::assertSame(1, substr_count($pdf, '(First) Tj'));
        self::assertSame(1, substr_count($pdf, '(Second) Tj'));
    }

    public function test_layers_sharing_a_name_keep_their_own_visibility(): void
    {
        $page = static fn (bool $visible): \Closure => static fn (PageBuilder $p) => $p->placeLayer(
            0,
            0,
            100,
            50,
            'alt',
            static fn (PageBuilder $l) => $l->hline(10, 10, 50),
            visible: $visible,
        );
        $pdf = Document::create()->using(Pdf::deterministicRenderer())
            ->page($page(true))
            ->page($page(false))
            ->toString();

        self::assertSame(1, substr_count($pdf, "/F 4\n"));
        self::assertSame(1, substr_count($pdf, "/F 6\n"));
    }

    public function test_a_layer_named_like_another_field_is_refused(): void
    {
        $this->expectException(LayoutException::class);
        $this->expectExceptionMessage('Two form fields are named "products"');

        $this->page(static fn (PageBuilder $p) => $p
            ->placeLayer(0, 0, 100, 100, 'products', static fn (PageBuilder $l) => $l->hline(10, 10, 50))
            ->place(200, 0, 60, 14, [new Dropdown('products', ['ALL'])]));
    }

    public function test_an_overlay_watermark_is_drawn_over_a_layer_too(): void
    {
        $pdf = $this->page(static fn (PageBuilder $p) => $p
            ->watermark('DRAFT')
            ->placeLayer(0, 0, 792, 612, 'alt', static fn (PageBuilder $l) => $l->hline(10, 10, 50), visible: true));

        self::assertStringContainsString('(DRAFT) Tj', $this->appearance($pdf, 'alt'));
        self::assertSame(2, substr_count($pdf, '(DRAFT) Tj'));
    }

    public function test_an_underlay_watermark_stays_out_of_a_layer(): void
    {
        $pdf = $this->page(static fn (PageBuilder $p) => $p
            ->watermark(new Watermark('DRAFT', overlay: false))
            ->placeLayer(0, 0, 792, 612, 'alt', static fn (PageBuilder $l) => $l->hline(10, 10, 50)));

        self::assertStringNotContainsString('(DRAFT) Tj', $this->appearance($pdf, 'alt'));
    }

    public function test_flow_content_in_a_layer_is_refused(): void
    {
        $this->expectException(LayoutException::class);
        $this->expectExceptionMessage('Layer "alt" has flow content');

        $this->page(static fn (PageBuilder $p) => $p->placeLayer(
            0,
            0,
            100,
            100,
            'alt',
            static fn (PageBuilder $l) => $l->paragraph('Flows'),
        ));
    }

    public function test_a_field_in_a_layer_is_refused(): void
    {
        $this->expectException(LayoutException::class);
        $this->expectExceptionMessage('Layer "alt" contains a form field');

        $this->page(static fn (PageBuilder $p) => $p->placeLayer(
            0,
            0,
            100,
            100,
            'alt',
            static fn (PageBuilder $l) => $l->place(0, 0, 100, 20, [new TextField('inner')]),
        ));
    }

    public function test_a_placed_field_fills_its_rectangle_exactly(): void
    {
        $pdf = $this->page(static fn (PageBuilder $p) => $p->place(362, 74, 49.5, 12, [
            new Dropdown('products', ['ALL'], heightPt: 12),
        ]));

        self::assertStringContainsString('/Rect [362.00 526.00 411.50 538.00]', $this->field($pdf, 'products'));
    }

    public function test_an_unframed_dropdown_paints_only_its_value(): void
    {
        $pdf = $this->page(static fn (PageBuilder $p) => $p->field(
            new Dropdown('d', ['ALL'], 'ALL', framed: false, align: TextAlign::Center),
        ));

        $field = $this->field($pdf, 'd');
        self::assertStringContainsString('/Q 1', $field);
        self::assertStringNotContainsString('/MK', $field);
        self::assertStringNotContainsString('/BS', $field);
        self::assertStringNotContainsString(' f', explode("stream\n", $this->appearance($pdf, 'd'))[1]);
    }

    public function test_a_dropdown_takes_its_border_and_background_from_the_patch(): void
    {
        $patch = new StylePatch(border: Border::uniform(2, Color::rgb(255, 0, 0)), background: Color::rgb(0, 255, 0));
        $field = $this->field(
            $this->page(static fn (PageBuilder $p) => $p->field(new Dropdown('d', ['ALL'], patch: $patch))),
            'd',
        );

        self::assertStringContainsString('/MK <</BG [0.000 1.000 0.000] /BC [1.000 0.000 0.000]>>', $field);
        self::assertStringContainsString('/BS <</W 2 /S /S>>', $field);
    }

    public function test_a_dropdown_change_script_commits_on_selection(): void
    {
        $field = $this->field($this->page(static fn (PageBuilder $p) => $p->field(
            new Dropdown('d', ['ALL'], change: Js::raw('changed();'), keystroke: Js::raw('typed();')),
        )), 'd');

        self::assertStringContainsString('/Ff ' . ((1 << 17) | (1 << 26)), $field);
        self::assertStringContainsString('/K <</S /JavaScript /JS (typed\\(\\);)>>', $field);
        self::assertStringContainsString('/V <</S /JavaScript /JS (changed\\(\\);)>>', $field);
    }

    public function test_a_checkbox_runs_its_click_script(): void
    {
        $field = $this->field($this->page(static fn (PageBuilder $p) => $p->field(
            new Checkbox('c', script: Js::showWhenChecked('alt')),
        )), 'c');

        self::assertStringContainsString('/A <</S /JavaScript /JS (this.getField\\("alt"\\).display = ', $field);
    }

    public function test_a_dropdown_placed_after_a_layer_sits_above_it_and_toggles_it(): void
    {
        $pdf = $this->stockingForm();

        self::assertSame(1, preg_match('#/Annots \[(\d+) 0 R (\d+) 0 R\]#', $pdf, $m));
        $objects = $this->objects($pdf);
        self::assertStringContainsString('/T (stocked_layer)', $objects[(int) $m[1]]);
        self::assertStringContainsString('/T (products)', $objects[(int) $m[2]]);

        self::assertStringContainsString('/K <</S /JavaScript', $objects[(int) $m[2]]);
        self::assertStringContainsString('/V <</S /JavaScript', $objects[(int) $m[2]]);

        $layer = $this->appearance($pdf, 'stocked_layer');
        self::assertStringContainsString('(GB-250) Tj', $layer);
        self::assertStringNotContainsString('(GB-75) Tj', $layer);
        self::assertSame(1, substr_count($pdf, '(GB-75) Tj'));
    }

    public function test_stocking_form_golden(): void
    {
        Golden::assert('layer.pdf', $this->stockingForm());
    }
}
