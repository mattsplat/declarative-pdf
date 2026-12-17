<?php

declare(strict_types=1);

namespace Pdf\Render;

use Pdf\Font\FontRegistry;
use Pdf\Font\FontRepository;
use Pdf\Geometry\PageGeometry;
use Pdf\Image\ImageFactory;
use Pdf\Layout\AnchorMark;
use Pdf\Layout\LineBreaker;
use Pdf\Layout\LinkRect;
use Pdf\Layout\Measurer;
use Pdf\Layout\Paginator;
use Pdf\Layout\PhysicalPage;
use Pdf\Layout\WidgetRect;
use Pdf\Exception\LayoutException;
use Pdf\Exception\PdfException;
use Pdf\Interactive\FieldSpec;
use Pdf\Node\Document;
use Pdf\Node\Transition;
use Pdf\Node\Watermark;
use Pdf\Style\Stylesheet;
use Pdf\Svg\SvgFactory;
use Pdf\Text\Encoding;
use Pdf\Style\StyleResolver;
use Pdf\Support\Clock;
use Pdf\Support\SystemClock;

/**
 * Runs the full pipeline: paginate every page, render each sheet's content
 * (collecting links and anchors), then serialise the PDF.
 *
 * Object numbering and buffer ordering mirror `_enddoc()` / `_putpages()` /
 * `_putresources()` (fpdf.php:1948, 1616, 1895): per-page objects (page dict,
 * content stream, then one annotation per link), the pages tree as object 1,
 * fonts, images, the resource dictionary as object 2, info, catalog.
 */
final class DocumentRenderer
{
    public function __construct(
        private readonly FontRepository $fontRepository,
        private readonly Clock $clock = new SystemClock(),
        private readonly bool $compress = true,
        private readonly string $producer = 'mattsplat/declarative-pdf',
        /**
         * Refuse to fetch an image or SVG URL that resolves — itself or through
         * a redirect — to a loopback, private, link-local or otherwise
         * non-public address. Turn it on whenever a URL can come from a user.
         */
        private readonly bool $publicUrlsOnly = false,
        /**
         * Raise a {@see \Pdf\Exception\FontException} for a character the
         * resolved font's encoding lacks, instead of printing it as `?`.
         */
        private readonly bool $strictEncoding = false,
    ) {
    }

    public static function default(): self
    {
        return new self(FontRepository::withBundledFonts());
    }

    /**
     * A {@see Measurer} backed by this renderer's fonts — used by the builder to
     * answer measurement queries (`PageBuilder::textWidth()` &c.) before the
     * document tree is rendered.
     */
    public function newMeasurer(?Stylesheet $stylesheet = null): Measurer
    {
        return new Measurer(
            new StyleResolver($stylesheet),
            new FontRegistry($this->fontRepository),
            new LineBreaker(),
            new ImageFactory(publicUrlsOnly: $this->publicUrlsOnly),
            svg: new SvgFactory(publicUrlsOnly: $this->publicUrlsOnly),
        );
    }

    public function render(Document $document): string
    {
        return Encoding::strictly($this->strictEncoding, function () use ($document): string {
            $measurer = $this->newMeasurer($document->stylesheet);
            $fonts = $measurer->fonts();
            $paginator = new Paginator($measurer);

            $pages = $paginator->paginate($document);

            return $this->serialise($document, $pages, $fonts, $measurer);
        });
    }

    /**
     * @param list<PhysicalPage> $pages
     */
    private function serialise(Document $document, array $pages, FontRegistry $fonts, Measurer $measurer): string
    {
        $images = $measurer->imageRegistry();
        $imports = $measurer->importRegistry();

        // --- Watermarks: intern their fonts, tally distinct translucencies ---
        /** @var array<string, int> $watermarkGs  gs resource name => opacity in permille */
        $watermarkGs = [];
        /** @var array<string, array{0: float, 1: float}> $pathAlphas  gs name => (fill, stroke) alpha */
        $pathAlphas = [];
        foreach ($pages as $page) {
            if ($page->watermark === null) {
                continue;
            }
            $fonts->use($page->watermark->fontFamily, $page->watermark->fontFace);
            $name = $this->watermarkGsName($page->watermark);
            if ($name !== null) {
                $watermarkGs[$name] ??= (int) round($this->watermarkOpacity($page->watermark) * 1000);
            }
        }

        // --- Pass A: render content streams, collect links + anchors + shadings + widgets ---
        $namer = new ResourceNamer();
        /** @var list<ShadingResource> $shadings */
        $shadings = [];
        /** @var list<array{geometry: PageGeometry, content: string, links: list<LinkRect>, anchors: list<AnchorMark>, widgets: list<WidgetRect>, transition: ?Transition, dur: ?float}> $rendered */
        $rendered = [];
        foreach ($pages as $page) {
            $stream = new ContentStream($page->geometry, namer: $namer);
            $content = $page->geometry->contentBox();

            if ($page->watermark !== null && !$page->watermark->overlay) {
                $this->renderWatermark($stream, $page->geometry, $page->watermark, $fonts);
            }

            $page->header?->render($stream, $content->x, $page->headerTopPt, $content->width);
            $page->body->render($stream, $content->x, $page->bodyTopPt, $content->width);
            $page->footer?->render($stream, $content->x, $page->footerTopPt, $content->width);

            foreach ($page->areas as $area) {
                $this->renderArea($stream, $page->geometry, $area, $namer);
            }

            $widgets = $stream->collectedWidgets();
            if ($page->watermark !== null && $page->watermark->overlay) {
                $this->renderWatermark($stream, $page->geometry, $page->watermark, $fonts);
                $widgets = $this->watermarkLayers($widgets, $page->geometry, $page->watermark, $fonts);
            }

            foreach ($stream->collectedShadings() as $shading) {
                $shadings[] = $shading;
            }

            foreach ($stream->collectedAlphas() as $name => $alpha) {
                $pathAlphas[$name] = $alpha;
            }

            $rendered[] = [
                'geometry' => $page->geometry,
                'content' => $stream->toString(),
                'links' => $stream->collectedLinks(),
                'anchors' => $stream->collectedAnchors(),
                'widgets' => $widgets,
                'transition' => $page->transition,
                'dur' => $page->autoAdvanceSec,
            ];
        }

        // --- Anchor map: name -> [pageIndex, yTopPt] ---
        /** @var array<string, array{0: int, 1: float}> $anchorMap */
        $anchorMap = [];
        foreach ($rendered as $index => $r) {
            foreach ($r['anchors'] as $anchor) {
                $anchorMap[$anchor->name] ??= [$index, $anchor->yTopPt];
            }
        }

        $hasWidgets = false;
        foreach ($rendered as $r) {
            if ($r['widgets'] !== []) {
                $hasWidgets = true;
                break;
            }
        }

        $requiresPdf15 = false;
        foreach ($pages as $page) {
            if ($page->transition !== null && $page->transition->requiresPdf15()) {
                $requiresPdf15 = true;
                break;
            }
        }

        $registry = new ObjectRegistry(2);
        $writer = new PdfWriter($registry, $this->compress);
        if ($requiresPdf15) {
            $writer->header('1.5');
        } else {
            // `/ExtGState` transparency is a PDF 1.4 feature: a 1.3 consumer is
            // entitled to ignore it and paint translucent artwork opaque.
            $hasTransparency = $watermarkGs !== [] || $pathAlphas !== [];
            $writer->header(
                $images->requiresPdf14() || !$imports->isEmpty() || $hasWidgets || $hasTransparency
                    ? '1.4'
                    : '1.3',
            );
        }
        $withAlpha = $images->hasAlpha();

        // --- Pre-allocate per-page object numbers, in FPDF's order ---
        $pageObjects = [];
        $contentObjects = [];
        /** @var list<list<int>> $linkObjects */
        $linkObjects = [];
        foreach ($rendered as $index => $r) {
            $pageObjects[$index] = $registry->allocate();
            $contentObjects[$index] = $registry->allocate();
            $linkObjects[$index] = array_map(static fn () => $registry->allocate(), $r['links']);
        }

        // Interactive form: allocate widget / field / appearance objects now so
        // each page's /Annots array can reference them below.
        $acroForm = new AcroFormWriter($writer);
        if ($hasWidgets) {
            $acroForm->plan(array_map(
                static fn (int $index): array => [
                    'geometry' => $rendered[$index]['geometry'],
                    'pageObject' => $pageObjects[$index],
                    'widgets' => $rendered[$index]['widgets'],
                ],
                array_keys($rendered),
            ));
        }

        $defaultGeometry = $rendered[0]['geometry'];

        // --- Write pages, content, annotations ---
        foreach ($rendered as $index => $r) {
            $writer->beginObject($pageObjects[$index]);
            $writer->line('<</Type /Page');
            $writer->line('/Parent 1 0 R');
            if (!$this->sameSize($r['geometry'], $defaultGeometry)) {
                $writer->line(sprintf(
                    '/MediaBox [0 0 %.2F %.2F]',
                    $r['geometry']->widthPt(),
                    $r['geometry']->heightPt(),
                ));
            }
            $writer->line('/Resources 2 0 R');
            if ($withAlpha) {
                $writer->line('/Group <</Type /Group /S /Transparency /CS /DeviceRGB>>');
            }
            $annots = [...$linkObjects[$index], ...$acroForm->annotRefsForPage($index)];
            if ($annots !== []) {
                $refs = implode(' ', array_map(static fn (int $n) => $n . ' 0 R', $annots));
                $writer->line('/Annots [' . $refs . ']');
            }
            if ($r['transition'] !== null) {
                $writer->line('/Trans ' . $r['transition']->dictionary());
            }
            if ($r['dur'] !== null) {
                $writer->line('/Dur ' . self::formatNumber($r['dur']));
            }
            $writer->line('/Contents ' . $contentObjects[$index] . ' 0 R>>');
            $writer->endObject();

            $writer->streamObjectAt($contentObjects[$index], $r['content']);

            foreach ($r['links'] as $k => $linkRect) {
                $this->writeAnnotation(
                    $writer,
                    $linkObjects[$index][$k],
                    $r['geometry'],
                    $linkRect,
                    $anchorMap,
                    $pageObjects,
                    $rendered,
                );
            }
        }

        // Pages tree (object 1).
        $writer->beginObject(1);
        $writer->line('<</Type /Pages');
        $writer->line('/Kids [' . implode(' ', array_map(static fn (int $n) => $n . ' 0 R', $pageObjects)) . ']');
        $writer->line('/Count ' . count($pageObjects));
        $writer->line(sprintf(
            '/MediaBox [0 0 %.2F %.2F]',
            $defaultGeometry->widthPt(),
            $defaultGeometry->heightPt(),
        ));
        $writer->line('>>');
        $writer->endObject();

        // Fonts and images.
        (new FontWriter($writer))->write($fonts->used());
        (new ImageWriter($writer))->write($images->used());
        (new FormXObjectWriter($writer))->write($imports->used());

        // Document outline (bookmarks) — pre-allocated as a block, FPDF-style.
        $outlinesObject = $this->writeOutlines($writer, $document, $anchorMap, $pageObjects, $rendered);

        // Interactive form objects, at the numbers reserved during planning.
        $acroFormObject = $acroForm->write($fonts);

        // Document-level JavaScript name tree.
        $namesObject = $this->writeNames($writer, $document);

        // ExtGState objects for every distinct translucency: watermarks first,
        // then translucent paths, sorted by name so the bytes never depend on
        // the order pages happened to collect them in.
        /** @var array<string, array{0: float, 1: float}> $gsAlphas */
        $gsAlphas = [];
        foreach ($watermarkGs as $name => $permille) {
            $gsAlphas[$name] = [$permille / 1000, $permille / 1000];
        }
        ksort($pathAlphas);
        foreach ($pathAlphas as $name => $alpha) {
            $gsAlphas[$name] ??= $alpha;
        }

        /** @var array<string, int> $gsObjects  gs name => object number */
        $gsObjects = [];
        foreach ($gsAlphas as $name => [$fillAlpha, $strokeAlpha]) {
            $object = $writer->beginObject();
            $writer->line(sprintf('<</Type /ExtGState /ca %.3F /CA %.3F>>', $fillAlpha, $strokeAlpha));
            $writer->endObject();
            $gsObjects[$name] = $object;
        }

        // Shading objects for gradient-filled paths.
        /** @var array<string, int> $shadingObjects  shading name => object number */
        $shadingObjects = [];
        foreach ($shadings as $shading) {
            $shading->objectNumber = $writer->beginObject();
            $writer->line($shading->dictionary);
            $writer->endObject();
            $shadingObjects[$shading->name] = $shading->objectNumber;
        }

        // Resource dictionary (object 2).
        $writer->beginObject(2);
        $writer->line('<<');
        $writer->line('/ProcSet [/PDF /Text /ImageB /ImageC /ImageI]');
        $writer->line('/Font <<');
        foreach ($fonts->used() as $font) {
            $writer->line('/F' . $font->index . ' ' . $font->objectNumber . ' 0 R');
        }
        $writer->line('>>');
        $writer->line('/XObject <<');
        foreach ($images->used() as $image) {
            $writer->line('/I' . $image->index . ' ' . $image->objectNumber . ' 0 R');
        }
        foreach ($imports->used() as $import) {
            $writer->line('/Import' . $import->index . ' ' . $import->objectNumber . ' 0 R');
        }
        $writer->line('>>');
        if ($gsObjects !== []) {
            $writer->line('/ExtGState <<');
            foreach ($gsObjects as $name => $object) {
                $writer->line('/' . $name . ' ' . $object . ' 0 R');
            }
            $writer->line('>>');
        }
        if ($shadingObjects !== []) {
            $writer->line('/Shading <<');
            foreach ($shadingObjects as $name => $object) {
                $writer->line('/' . $name . ' ' . $object . ' 0 R');
            }
            $writer->line('>>');
        }
        $writer->line('>>');
        $writer->endObject();

        // Info dictionary.
        $infoObject = $writer->beginObject();
        $writer->line('<<');
        $writer->line('/Producer ' . PdfString::text($this->producer));
        foreach ($document->meta->entries() as $key => $value) {
            $writer->line('/' . $key . ' ' . PdfString::text($value));
        }
        $writer->line('/CreationDate ' . PdfString::text($this->creationDate()));
        $writer->line('>>');
        $writer->endObject();

        // Catalog.
        $catalogObject = $writer->beginObject();
        $writer->line('<<');
        $writer->line('/Type /Catalog');
        $writer->line('/Pages 1 0 R');
        if ($document->presentation) {
            $writer->line('/PageMode /FullScreen');
            $writer->line('/PageLayout /SinglePage');
        }
        if ($outlinesObject !== null) {
            $writer->line('/Outlines ' . $outlinesObject . ' 0 R');
        }
        if ($acroFormObject !== null) {
            $writer->line('/AcroForm ' . $acroFormObject . ' 0 R');
        }
        if ($namesObject !== null) {
            $writer->line('/Names ' . $namesObject . ' 0 R');
        }
        $writer->line('>>');
        $writer->endObject();

        $writer->finish($catalogObject, $infoObject);

        return $writer->toBytes();
    }

    /**
     * @param array<string, array{0: int, 1: float}>                                                        $anchorMap
     * @param list<int>                                                                                     $pageObjects
     * @param list<array{geometry: PageGeometry, content: string, links: list<LinkRect>, anchors: list<AnchorMark>, transition: ?Transition, dur: ?float}> $rendered
     */
    private function writeAnnotation(
        PdfWriter $writer,
        int $objectNumber,
        PageGeometry $geometry,
        LinkRect $link,
        array $anchorMap,
        array $pageObjects,
        array $rendered,
    ): void {
        $x1 = $link->xPt;
        $x2 = $link->xPt + $link->widthPt;
        $yTop = $geometry->flipY($link->yTopPt);
        $yBottom = $geometry->flipY($link->yTopPt + $link->heightPt);

        $writer->beginObject($objectNumber);
        $dict = sprintf(
            '<</Type /Annot /Subtype /Link /Rect [%.2F %.2F %.2F %.2F] /Border [0 0 0] ',
            $x1,
            $yBottom,
            $x2,
            $yTop,
        );

        if ($link->isInternal()) {
            $target = $anchorMap[$link->anchorName()] ?? null;
            if ($target !== null) {
                [$pageIndex, $destY] = $target;
                $dict .= $this->destination($pageIndex, $destY, $pageObjects, $rendered) . '>>';
            } else {
                $dict .= '>>';
            }
        } else {
            $dict .= '/A <</S /URI /URI ' . PdfString::text($link->target) . '>>>>';
        }

        $writer->line($dict);
        $writer->endObject();
    }

    /**
     * A `/Dest` array jumping to the top-left of an anchor's landing spot,
     * `[<page> 0 R /XYZ 0 <y> null]`. Shared by link annotations and outline
     * items so the destination syntax lives in one place.
     *
     * @param list<int>                                                                                           $pageObjects
     * @param list<array{geometry: PageGeometry, content: string, links: list<LinkRect>, anchors: list<AnchorMark>, transition: ?Transition, dur: ?float}> $rendered
     */
    private function destination(int $pageIndex, float $yTopPt, array $pageObjects, array $rendered): string
    {
        return sprintf(
            '/Dest [%d 0 R /XYZ 0 %.2F null]',
            $pageObjects[$pageIndex],
            $rendered[$pageIndex]['geometry']->flipY($yTopPt),
        );
    }

    /**
     * Write the `/Outlines` dictionary and one item dict per bookmark, returning
     * the outline root's object number (or null when there are no bookmarks).
     *
     * Item objects are all allocated up front so `/Prev` / `/Next` / `/First` /
     * `/Last` can reference siblings and children that come later in the block.
     *
     * @param array<string, array{0: int, 1: float}>                                                              $anchorMap
     * @param list<int>                                                                                           $pageObjects
     * @param list<array{geometry: PageGeometry, content: string, links: list<LinkRect>, anchors: list<AnchorMark>, transition: ?Transition, dur: ?float}> $rendered
     */
    private function writeOutlines(
        PdfWriter $writer,
        Document $document,
        array $anchorMap,
        array $pageObjects,
        array $rendered,
    ): ?int {
        $tree = new OutlineTree($document->bookmarks);
        if ($tree->isEmpty()) {
            return null;
        }

        foreach ($tree->items as $bookmark) {
            if (!isset($anchorMap[$bookmark->anchor])) {
                throw new PdfException(sprintf(
                    'Bookmark "%s" targets anchor "%s", which no Anchor node defines.',
                    $bookmark->title,
                    $bookmark->anchor,
                ));
            }
        }

        $registry = $writer->registry();
        $rootObject = $registry->allocate();
        $itemObjects = array_map(static fn () => $registry->allocate(), $tree->items);

        $writer->beginObject($rootObject);
        $writer->line('<</Type /Outlines');
        $writer->line('/First ' . $itemObjects[$tree->roots[0]] . ' 0 R');
        $writer->line('/Last ' . $itemObjects[$tree->roots[count($tree->roots) - 1]] . ' 0 R');
        $writer->line('/Count ' . count($tree->items));
        $writer->line('>>');
        $writer->endObject();

        foreach ($tree->items as $index => $bookmark) {
            $parentObject = $tree->parents[$index] === -1
                ? $rootObject
                : $itemObjects[$tree->parents[$index]];

            [$pageIndex, $destYTopPt] = $anchorMap[$bookmark->anchor];
            $previous = $tree->previousSibling($index);
            $next = $tree->nextSibling($index);
            $childIndices = $tree->children[$index];

            $writer->beginObject($itemObjects[$index]);
            $writer->line('<</Title ' . PdfString::text($bookmark->title));
            $writer->line('/Parent ' . $parentObject . ' 0 R');
            if ($previous !== null) {
                $writer->line('/Prev ' . $itemObjects[$previous] . ' 0 R');
            }
            if ($next !== null) {
                $writer->line('/Next ' . $itemObjects[$next] . ' 0 R');
            }
            if ($childIndices !== []) {
                $writer->line('/First ' . $itemObjects[$childIndices[0]] . ' 0 R');
                $writer->line('/Last ' . $itemObjects[$childIndices[count($childIndices) - 1]] . ' 0 R');
                $writer->line('/Count ' . $tree->counts[$index]);
            }
            $writer->line($this->destination($pageIndex, $destYTopPt, $pageObjects, $rendered) . '>>');
            $writer->endObject();
        }

        return $rootObject;
    }

    /**
     * Write the catalog's `/Names /JavaScript` name tree — one entry per
     * document-level script — and return the `/Names` root object number, or
     * null when the document has no scripts. Keys are sorted so the tree is
     * byte-stable.
     */
    private function writeNames(PdfWriter $writer, Document $document): ?int
    {
        $scripts = $document->scripts;
        if ($scripts === []) {
            return null;
        }
        ksort($scripts);

        $registry = $writer->registry();
        $rootObject = $registry->allocate();
        /** @var array<string, int> $entryObjects */
        $entryObjects = [];
        foreach (array_keys($scripts) as $name) {
            $entryObjects[$name] = $registry->allocate();
        }

        $writer->beginObject($rootObject);
        $writer->line('<</JavaScript <</Names [');
        foreach ($scripts as $name => $source) {
            $writer->line(PdfString::text($name) . ' ' . $entryObjects[$name] . ' 0 R');
        }
        $writer->line(']>>>>');
        $writer->endObject();

        foreach ($scripts as $name => $source) {
            $writer->beginObject($entryObjects[$name]);
            $writer->line('<</S /JavaScript /JS ' . PdfString::text($source) . '>>');
            $writer->endObject();
        }

        return $rootObject;
    }

    private function renderArea(
        ContentStream $stream,
        PageGeometry $geometry,
        \Pdf\Layout\PlacedArea $area,
        ResourceNamer $namer,
    ): void {
        $rect = $area->rectPt;
        $rw = $rect->width;
        $rh = $rect->height;
        if ($rw <= 0.0 || $rh <= 0.0) {
            return;
        }

        if ($area->frameBorder !== null || $area->frameBackground !== null) {
            if ($area->frameBackground !== null) {
                $stream->fillRect($rect->x, $rect->y, $rw, $rh, $area->frameBackground);
            }
            if ($area->frameBorder !== null && $area->frameBorder->isVisible()) {
                $stream->strokeEdges($rect->x, $rect->y, $rw, $rh, $area->frameBorder->widthPt, $area->frameBorder->color);
            }
            return;
        }

        if ($area->layerField !== null) {
            $this->renderLayerArea($stream, $geometry, $area, $area->layerField, $namer);
            return;
        }

        if ($area->blocks !== null) {
            $this->renderBlockArea($stream, $geometry, $area, $namer);
            return;
        }

        if ($area->importIndex !== null && $area->importPage !== null) {
            $this->renderImportArea($stream, $geometry, $area);
            return;
        }

        if ($area->vectorShapes !== null) {
            $this->renderVectorArea($stream, $area);
            return;
        }

        if ($area->imageIndex === null) {
            return;
        }

        [$sx, $sy] = $area->fit->scale($area->sourceWidthPt, $area->sourceHeightPt, $rw, $rh);
        $drawnW = $sx * $area->sourceWidthPt;
        $drawnH = $sy * $area->sourceHeightPt;
        $x = $rect->x + $area->align->horizontalFraction() * ($rw - $drawnW);
        $y = $rect->y + $area->align->verticalFraction() * ($rh - $drawnH);

        $index = $area->imageIndex;
        if ($area->fit->clips()) {
            $stream->withClip($rect->x, $rect->y, $rw, $rh, static function () use ($stream, $index, $x, $y, $drawnW, $drawnH): void {
                $stream->image($index, $x, $y, $drawnW, $drawnH);
            });
        } else {
            $stream->image($index, $x, $y, $drawnW, $drawnH);
        }
    }

    /**
     * Draw a placed SVG. The shapes are scaled into the fitted rectangle here
     * rather than through a `cm`, so the gradient boxes each shape carries stay
     * in the same space as its geometry.
     */
    private function renderVectorArea(ContentStream $stream, \Pdf\Layout\PlacedArea $area): void
    {
        $shapes = $area->vectorShapes;
        if ($shapes === null || $shapes === []) {
            return;
        }

        $rect = $area->rectPt;
        $rw = $rect->width;
        $rh = $rect->height;
        [$sx, $sy] = $area->fit->scale($area->sourceWidthPt, $area->sourceHeightPt, $rw, $rh);
        $drawnW = $sx * $area->sourceWidthPt;
        $drawnH = $sy * $area->sourceHeightPt;
        $x = $rect->x + $area->align->horizontalFraction() * ($rw - $drawnW);
        $y = $rect->y + $area->align->verticalFraction() * ($rh - $drawnH);

        $draw = static function () use ($stream, $shapes, $sx, $sy, $x, $y, $drawnW, $drawnH): void {
            foreach ($shapes as $shape) {
                $scaled = $shape->scaled($sx, $sy);
                $stream->path($scaled->commands, $x, $y, $scaled->paint, $drawnW, $drawnH);
            }
        };

        if ($area->fit->clips()) {
            $stream->withClip($rect->x, $rect->y, $rw, $rh, $draw);
        } else {
            $draw();
        }
    }

    private function renderImportArea(ContentStream $stream, PageGeometry $geometry, \Pdf\Layout\PlacedArea $area): void
    {
        $page = $area->importPage;
        if ($page === null || $area->importIndex === null) {
            return;
        }

        $rect = $area->rectPt;
        $rw = $rect->width;
        $rh = $rect->height;
        [$sx, $sy] = $area->fit->scale($area->sourceWidthPt, $area->sourceHeightPt, $rw, $rh);
        $drawnW = $sx * $area->sourceWidthPt;
        $drawnH = $sy * $area->sourceHeightPt;
        $destXTop = $rect->x + $area->align->horizontalFraction() * ($rw - $drawnW);
        $destYTop = $rect->y + $area->align->verticalFraction() * ($rh - $drawnH);
        $destYBottom = $geometry->flipY($destYTop + $drawnH);

        [$llx, $lly] = [$page->boundingBox[0], $page->boundingBox[1]];
        $bw = $page->boxWidthPt();
        $bh = $page->boxHeightPt();

        // form content -> origin -> rotate -> back to first quadrant -> scale -> place
        $m = [1.0, 0.0, 0.0, 1.0, -$llx, -$lly];
        $m = self::concat($this->rotationMatrix($page->rotation), $m);
        $m = self::concat([1.0, 0.0, 0.0, 1.0, ...$this->rotationAdjust($page->rotation, $bw, $bh)], $m);
        $m = self::concat([$sx, 0.0, 0.0, $sy, 0.0, 0.0], $m);
        $m = self::concat([1.0, 0.0, 0.0, 1.0, $destXTop, $destYBottom], $m);

        $index = $area->importIndex;
        $draw = static function () use ($stream, $index, $m): void {
            $stream->formXObject($index, $m[0], $m[1], $m[2], $m[3], $m[4], $m[5]);
        };

        if ($area->fit->clips()) {
            $stream->withClip($rect->x, $rect->y, $rw, $rh, $draw);
        } else {
            $draw();
        }
    }

    /** @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} */
    private function rotationMatrix(int $rotation): array
    {
        return match ($rotation % 360) {
            90 => [0.0, 1.0, -1.0, 0.0, 0.0, 0.0],
            180 => [-1.0, 0.0, 0.0, -1.0, 0.0, 0.0],
            270 => [0.0, -1.0, 1.0, 0.0, 0.0, 0.0],
            default => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0],
        };
    }

    /** @return array{0: float, 1: float} */
    private function rotationAdjust(int $rotation, float $bw, float $bh): array
    {
        return match ($rotation % 360) {
            90 => [$bh, 0.0],
            180 => [$bw, $bh],
            270 => [0.0, $bw],
            default => [0.0, 0.0],
        };
    }

    /**
     * Concatenate 2-D affine matrices: apply $inner, then $outer.
     *
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $outer
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $inner
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    private static function concat(array $outer, array $inner): array
    {
        [$a2, $b2, $c2, $d2, $e2, $f2] = $outer;
        [$a1, $b1, $c1, $d1, $e1, $f1] = $inner;

        return [
            $a2 * $a1 + $c2 * $b1,
            $b2 * $a1 + $d2 * $b1,
            $a2 * $c1 + $c2 * $d1,
            $b2 * $c1 + $d2 * $d1,
            $a2 * $e1 + $c2 * $f1 + $e2,
            $b2 * $e1 + $d2 * $f1 + $f2,
        ];
    }

    private function renderBlockArea(
        ContentStream $stream,
        PageGeometry $geometry,
        \Pdf\Layout\PlacedArea $area,
        ResourceNamer $namer,
    ): void {
        $rect = $area->rectPt;
        $contentHeight = max($area->blocksNaturalHeightPt, 0.0);
        $scale = ($area->blocksGeometricShrink && $contentHeight > 0.0 && $contentHeight > $rect->height)
            ? $rect->height / $contentHeight
            : 1.0;

        $drawnHeight = $scale * $contentHeight;
        $drawnWidth = $scale * $rect->width;
        $originX = $rect->x + $area->align->horizontalFraction() * ($rect->width - $drawnWidth);
        $originYTop = $rect->y + $area->align->verticalFraction() * ($rect->height - $drawnHeight);

        $sub = new ContentStream(new PageGeometry(
            new \Pdf\Geometry\PageSize($rect->width, max(1.0, $contentHeight)),
            \Pdf\Geometry\Orientation::Portrait,
            new \Pdf\Geometry\Edges(),
        ), emitPreamble: false, namer: $namer);
        $area->blocks?->render($sub, 0.0, 0.0, $rect->width);

        $ty = $geometry->flipY($originYTop + $scale * $contentHeight);
        $stream->raw(sprintf('q %.4F 0 0 %.4F %.2F %.2F cm', $scale, $scale, $originX, $ty));
        $stream->raw($sub->toString());
        $stream->raw('Q');

        foreach ($sub->collectedLinks() as $link) {
            $stream->link(
                $originX + $scale * $link->xPt,
                $originYTop + $scale * $link->yTopPt,
                $scale * $link->widthPt,
                $scale * $link->heightPt,
                $link->target,
            );
        }
        foreach ($sub->collectedAnchors() as $anchor) {
            $stream->anchor($anchor->name, $originYTop + $scale * $anchor->yTopPt);
        }
        foreach ($sub->collectedShadings() as $shading) {
            $stream->recordShading($shading);
        }
        foreach ($sub->collectedAlphas() as $name => $alpha) {
            $stream->recordAlpha($name, $alpha);
        }
        foreach ($sub->collectedWidgets() as $widget) {
            $stream->widget($widget->scaled($scale, $originX, $originYTop));
        }
    }

    /**
     * Render a layer's areas to a stream of their own, in page space, and record
     * it as the appearance of the layer's widget.
     */
    private function renderLayerArea(
        ContentStream $stream,
        PageGeometry $geometry,
        \Pdf\Layout\PlacedArea $area,
        FieldSpec $field,
        ResourceNamer $namer,
    ): void {
        $rect = $area->rectPt;
        $layer = new ContentStream($geometry, namer: $namer);
        if ($area->layerBackground !== null) {
            $layer->fillRect($rect->x, $rect->y, $rect->width, $rect->height, $area->layerBackground);
        }
        foreach ($area->layerAreas as $nested) {
            $this->renderArea($layer, $geometry, $nested, $namer);
        }

        if ($layer->collectedWidgets() !== []) {
            throw new LayoutException(sprintf(
                'Layer "%s" contains a form field or another layer; place it on the page, after the layer.',
                $field->fullName,
            ));
        }

        foreach ($layer->collectedAnchors() as $anchor) {
            $stream->anchor($anchor->name, $anchor->yTopPt);
        }
        foreach ($layer->collectedShadings() as $shading) {
            $stream->recordShading($shading);
        }
        foreach ($layer->collectedAlphas() as $name => $alpha) {
            $stream->recordAlpha($name, $alpha);
        }
        $stream->widget(new WidgetRect(
            $rect->x,
            $rect->y,
            $rect->width,
            $rect->height,
            $field,
            content: $layer->toString(),
        ));
    }

    /**
     * A layer is a widget, which viewers paint above the page content, so an
     * overlay watermark is drawn into each layer's appearance too.
     *
     * @param list<WidgetRect> $widgets
     * @return list<WidgetRect>
     */
    private function watermarkLayers(array $widgets, PageGeometry $geometry, Watermark $watermark, FontRegistry $fonts): array
    {
        $mark = new ContentStream($geometry, emitPreamble: false);
        $this->renderWatermark($mark, $geometry, $watermark, $fonts);
        $operators = $mark->toString();

        $result = [];
        foreach ($widgets as $widget) {
            if ($widget->content !== null && $operators !== '') {
                $widget = new WidgetRect(
                    $widget->xPt,
                    $widget->yTopPt,
                    $widget->widthPt,
                    $widget->heightPt,
                    $widget->spec,
                    $widget->optionExport,
                    $widget->optionSelected,
                    $widget->content . "\n" . $operators,
                );
            }
            $result[] = $widget;
        }

        return $result;
    }

    private function renderWatermark(
        ContentStream $stream,
        PageGeometry $geometry,
        Watermark $watermark,
        FontRegistry $fonts,
    ): void {
        $font = $fonts->use($watermark->fontFamily, $watermark->fontFace);
        $encoded = Encoding::forFont($watermark->text, $font->definition->encoding);
        if (trim($encoded) === '') {
            return;
        }

        $w = $geometry->widthPt();
        $h = $geometry->heightPt();

        $unitWidth = $font->metrics->stringWidth($encoded, 1.0);   // advance at 1 pt
        $size = $watermark->fontSizePt
            ?? ($unitWidth > 0.0 ? 0.85 * sqrt($w * $w + $h * $h) / $unitWidth : 24.0);
        $textWidth = $unitWidth * $size;

        $theta = deg2rad($watermark->angleDeg);
        $gs = '';
        $gsName = $this->watermarkGsName($watermark);
        if ($gsName !== null) {
            $gs = '/' . $gsName . ' gs ';
        }

        // Rotate about the page centre, then draw the string centred on that origin.
        $stream->raw(sprintf(
            'q %.5F %.5F %.5F %.5F %.2F %.2F cm %s%s BT /F%d %.2F Tf %.2F %.2F Td (%s) Tj ET Q',
            cos($theta),
            sin($theta),
            -sin($theta),
            cos($theta),
            $w / 2,
            $h / 2,
            $gs,
            $watermark->color->textOp(),
            $font->index,
            $size,
            -$textWidth / 2,
            -$size * 0.3,
            PdfString::escape($encoded),
        ));
    }

    private function watermarkOpacity(Watermark $watermark): float
    {
        return max(0.0, min(1.0, $watermark->opacity));
    }

    private function watermarkGsName(Watermark $watermark): ?string
    {
        $opacity = $this->watermarkOpacity($watermark);

        return $opacity < 1.0 ? 'GSwm' . (int) round($opacity * 1000) : null;
    }

    private function sameSize(PageGeometry $a, PageGeometry $b): bool
    {
        return abs($a->widthPt() - $b->widthPt()) < 1e-6
            && abs($a->heightPt() - $b->heightPt()) < 1e-6;
    }

    /** A locale-independent, trimmed fixed-point number for the PDF body. */
    private static function formatNumber(float $value): string
    {
        $formatted = rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');

        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }

    private function creationDate(): string
    {
        $formatted = $this->clock->now()->format('YmdHisO');

        return 'D:' . substr($formatted, 0, -2) . "'" . substr($formatted, -2) . "'";
    }
}
