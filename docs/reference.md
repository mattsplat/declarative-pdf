# API reference

Namespace root is `Pdf\`. Everything is strict-typed; value objects are
`readonly`. Points are the internal unit; API inputs in other units are
converted at the boundary.

- [Entry point](#entry-point)
- [DocumentBuilder](#documentbuilder)
- [PageBuilder](#pagebuilder)
- [Block nodes](#block-nodes)
- [Inline content](#inline-content)
- [Style](#style)
- [Geometry](#geometry)
- [Rendering & output](#rendering--output)
- [Fonts](#fonts)
- [PDF import](#pdf-import)
- [Exceptions](#exceptions)

---

## Entry point

```php
Pdf\Document::create() : Pdf\Builder\DocumentBuilder
Pdf\Document::render(Pdf\Node\Document $tree, ?Pdf\Render\DocumentRenderer $r = null) : string
```

`create()` starts the fluent builder. `render()` renders an already-built
immutable tree.

---

## DocumentBuilder

| method | notes |
|---|---|
| `meta(callable(MetaBuilder))` | `title` / `author` / `subject` / `keywords` / `creator` — each `MetaBuilder` method returns `$this` |
| `page(callable(PageBuilder))` | append a logical page; the closure runs at `build()` / `toString()` time, once fonts are known, so it can call the measurement helpers below |
| `cover(callable(CoverBuilder))` | prepend a cover page; see [`Pdf\Builder\CoverBuilder`](#pdfbuildercoverbuilder) |
| `presentation(?float $advanceSeconds = null)` | open the document full-screen; `$advanceSeconds` sets a default `/Dur` on every page. See [page transitions](#pdfnodetransition) |
| `addPage(Pdf\Node\Page)` | append a pre-built page |
| `baseStyle(Pdf\Style\Style)` | document-wide defaults (default `Style::default()`) |
| `stylesheet(Pdf\Style\Stylesheet)` | per-node-type and named class rules |
| `pageNumbers(string $format = 'Page {n} of {N}', TextAlign = Center, float $fontSizePt = 9, ?Color = null, bool $inHeader = false)` | page numbers on every `page()` |
| `watermark(string\|Pdf\Node\Watermark)` | stamp on every `page()`; a page may override |
| `bookmark(string $title, string $anchor, int $level = 0)` | add an outline entry pointing at an existing `anchor()`; `$level` 0 is top-level, deeper items nest under the nearest preceding lower level in call order. Unresolved anchor → `PdfException` |
| `using(Pdf\Render\DocumentRenderer)` | custom renderer (fonts, clock, compression, producer) |
| `build() : Pdf\Node\Document` | the immutable tree |
| `toString() : string` | render to PDF bytes |
| `output() : Pdf\Output\PdfOutput` | render, wrapped for sending |
| `save(string $path) : void` | render and write to a file |

---

## PageBuilder

### Geometry

| method | |
|---|---|
| `size(PageSize)` | default `PageSize::a4()` |
| `orientation(Orientation)` · `landscape()` | |
| `margin(float $value, Unit = Mm)` | uniform margin |
| `margins(Edges $marginsPt)` | per-edge, in points |
| `units(Unit)` | the unit used by `place*()` / `frame()` coordinates (default `Mm`) |
| `unit() : Unit` | read the current coordinate unit back |
| `writableRectPt() : Rect` | the area inside the margins, in points (margins only — ignores any header/footer band; a snapshot of the current size/orientation/margin) |
| `grid(float $gutterPt = 0.0) : Pdf\Layout\Grid` | a [`Grid`](#pdflayoutgrid) over `writableRectPt()` |

### Header / footer / page numbers / watermark

```php
header(Closure(PageContext): (BlockNode | iterable<BlockNode>))
footer(Closure(PageContext): (BlockNode | iterable<BlockNode>))
pageNumbers(string $format = 'Page {n} of {N}', TextAlign = Center,
            float $fontSizePt = 9, ?Color = null, bool $inHeader = false) : self
watermark(string | Pdf\Node\Watermark) : self
transition(Pdf\Node\Transition) : self          // page transition in presentation mode
autoAdvance(float $seconds) : self              // this page's /Dur
```

`Pdf\Layout\PageContext` — `int $pageNumber`, `int $pageCount`,
`float $contentWidthPt`. In a `pageNumbers()` format, `{n}` is the current page
and `{N}` the total.

`Pdf\Node\Watermark(string $text, Color $color = gray(120), float $opacity = 0.12,
float $angleDeg = 45, ?float $fontSizePt = null, string $fontFamily = 'Helvetica',
FontFace $fontFace = new FontFace(700), bool $overlay = true)` — drawn once per
sheet, centred on the whole page and rotated; `opacity` below 1 emits an
`/ExtGState`, `fontSizePt` null auto-fits the page diagonal.

### Content

| method | node produced |
|---|---|
| `heading(int $level 1-6, string\|InlineSequence, StylePatch = new, ...$style)` | `Heading` |
| `paragraph(string\|InlineSequence, StylePatch = new, ...$style)` | `Paragraph` |
| `html(string, StylePatch = new, ...$style)` | `Paragraph` from inline HTML |
| `spacer(float $height, Unit = Mm)` | `Spacer` |
| `rule(float $thicknessPt = 0.5, ?Color = null)` | `Rule` |
| `path(Path)` | `Path` — vector linework; see [`Pdf\Node\Path`](#pdfnodepath) |
| `chart(Chart)` | `Chart` — bar / line / pie / sparkline; see [`Pdf\Node\Chart`](#pdfnodechart) |
| `clip(Path $region, iterable<BlockNode>, FillRule = NonZero, StylePatch = new)` | `Clip` — children masked to `$region` |
| `pageBreak()` | `PageBreak` |
| `anchor(string $name)` | `Anchor` (internal-link target) |
| `image(string $source, ?float $width = null, ?float $height = null, Unit = Mm, TextAlign = Left)` | `ImageBlock` — `source` is a path, `http(s)://` URL, or `data:` URI. A `.svg` / `.svgz` source dispatches to `svg()` |
| `svg(string $source, ?float $width = null, ?float $height = null, Unit = Mm, TextAlign = Left)` | `Svg` — vector import, not rasterised; same source forms as `image()`. `Svg::fromString()` takes markup already in memory |
| `container(iterable<BlockNode>, StylePatch = new)` | `Container` — the patch adds padding/border/background *and* cascades its inheriting style (font, colour, alignment, …) to descendants |
| `bulletList(iterable<ListItem\|string>, StylePatch = new)` | `BulletList` |
| `orderedList(iterable<ListItem\|string>, int $start = 1, StylePatch = new)` | `OrderedList` |
| `columns(iterable<BlockNode>, int $count = 2, float $gutterPt = 14.0)` | `Columns` |
| `table(iterable<TableRow>, ?ColumnWidth[] $columns = null, int $headerRows = 0, ?float $totalWidthPt = null)` | `Table` |
| `dataTable(Pdf\Builder\DataTable)` | `Table` built from rows + column specs; see [`DataTable`](#pdfbuilderdatatable) |
| `add(BlockNode)` | any node directly |

### Measurement

Both return values in the page's `units()`. Only available when the page is
built through `DocumentBuilder::page()` (a directly-constructed `PageBuilder`
has no renderer and these throw `LayoutException`).

| method | |
|---|---|
| `textWidth(string $text, StylePatch = new)` | advance width of one unbroken line (no wrapping, no `\n`); the patch resolves against the document base style, so the result matches the line breaker |
| `measureBlocks(iterable<BlockNode> $blocks, float $width)` | natural stacked height of `$blocks` flowed at `$width` — size a `place()` rectangle to its content |

For measuring outside the builder, `Pdf\Text\TextMeasurer` does the same in
points — see [Inline content](#inline-content).

### Absolute areas

Coordinates in the page's `units()`. Placements render on the **first physical
sheet** of the logical page, on top of the flow content.

| method | |
|---|---|
| `place(float $x, $y, $w, $h, iterable<BlockNode>, BoxAlign = TopLeft, ShrinkMode = Scale)` | block content; flows at width `w`, fitted to height `h` per `ShrinkMode` |
| `placeImage(float $x, $y, $w, $h, string $source, Fit = Contain, BoxAlign = Center)` | a raster image; `source` is a path, an `http(s)://` URL, or a `data:` URI. A `.svg` / `.svgz` source dispatches to `placeSvg()` |
| `placeSvg(float $x, $y, $w, $h, string $source, Fit = Contain, BoxAlign = Center)` | an SVG as vector linework |
| `placeImageData(float $x, $y, $w, $h, string $bytes, Fit = Contain, BoxAlign = Center)` | a raster image already in memory (carried inline as a `data:` URI — use `placeImage` with a path for large images) |
| `placePdf(float $x, $y, $w, $h, string $path, int $page = 1, Fit = Contain, BoxAlign = Center)` | one page of an external PDF as a vector Form XObject |
| `placeLayer(float $x, $y, $w, $h, string $name, Closure $draw, bool $visible = false, ?Color $background = white)` | an alternate rendering a script can show or hide; `$draw` gets a `PageBuilder` in page coordinates — see [Toggle layers](forms.md#toggle-layers) |
| `frame(float $x, $y, $w, $h, Border = new, ?Color $background = null)` | a bordered / filled rectangle |
| `hline(float $x, $y, $length, Border\|float $stroke = 0.5)` | horizontal hairline; `(x, y)` is the top edge (corner origin) |
| `vline(float $x, $y, $length, Border\|float $stroke = 0.5)` | vertical hairline; `(x, y)` is the left edge |

---

## Absolute-layout helpers

### `Pdf\Layout\Grid`

```php
Grid::inside(Rect $area, float $gutterPt = 0.0) : self       // also PageBuilder::grid()
->rect() : Rect                                              // this slice's rectangle
->gutter(float $gutterPt) : self                             // override the gutter for a sub-grid
->rows(float ...$weights) : list<Grid>                       // split top-to-bottom by weight
->columns(float ...$weights) : list<Grid>                    // split left-to-right by weight
->rowTracks(list<Track> $tracks) : list<Grid>               // mix fixed + fractional
->columnTracks(list<Track> $tracks) : list<Grid>
```

`Pdf\Layout\Track` — `Track::fr(float $weight = 1.0)` (share of the leftover) ·
`Track::pt(float $points)` (fixed). Every returned slice is itself a `Grid`, so
bands nest. Pure geometry, in points; an unsatisfiable split throws
`LayoutException`.

### `Pdf\Builder\Panel`

```php
Panel::at(float $x, $y, $w, $h) : self       // in the page's units()
Panel::in(Rect $rect) : self                 // in points (as Grid produces)
->showing(string $path, int $page = 1) : self   // .pdf -> placePdf, image ext -> placeImage
->containing(iterable<BlockNode> $blocks) : self
->inset(float $gap) : self                    // gap between frame and content (default 3)
->fitted(Fit $fit, ?BoxAlign $align = null) : self
->aligned(BoxAlign $align) : self             // blocks default TopLeft, images/PDF Center
->framed(Border $border) : self               // default 0.75pt, 30% grey
->drawOn(PageBuilder $p) : void
```

Immutable — every method returns a new instance.

### `Pdf\Support\Source`

```php
Source::first(list<string> $candidates, ?callable(): string $fallback = null) : string
```

The first candidate that is a readable file or an `http(s)://` URL answering
`2xx` (2 s HEAD timeout); else `$fallback()`, else `PdfException`.

### `Pdf\Builder\CoverBuilder`

```php
->title(string)  ->subtitle(string)  ->logo(string $path)
->line(string ...$lines)                       // caption lines (date, author, …)
->layout(CoverLayout $layout)                  // Centered | TopLeft | BottomBand
->size(PageSize)  ->orientation(Orientation)  ->landscape()
->bare(bool $bare = true)                      // drop inherited watermark + page numbers
```

Used via `DocumentBuilder::cover(fn ($c) => …)`. The cover has its own page
size (default A4 portrait); it keeps an inherited watermark but drops inherited
page numbers unless `->bare()` says otherwise.

### `Pdf\Builder\DataTable`

```php
DataTable::of(iterable<array<string,mixed>|object> $rows) : self
->column(string $key, string $header, ?TextAlign $align = null,
         ?ColumnWidth $width = null, ?callable(mixed): string $format = null) : self
->groupBy(string $key, ?callable(mixed): string $header = null) : self
->totals(array<string, Total> $spec) : self          // per-group subtotals + grand total
->grandTotals(array<string, Total> $spec) : self     // a distinct spec for the grand row
->headerRows(int)  ->borderWidthPt(float)  ->borderColor(Color)
->cellPaddingPt(Edges)  ->headerBackground(Color)
->build() : Table
```

`Pdf\Builder\Total` — `Total::sum()` · `Total::avg()` · `Total::count()` ·
`Total::label(string)` · `Total::of(callable(list<array>): int|float|string)`.
`sum` / `avg` operate on the raw value, then the column's formatter is applied;
non-numeric values are skipped. Rows must arrive grouped — `groupBy` groups
*consecutive* matches. Use via `PageBuilder::dataTable()` or `->build()`.

---

## Block nodes

`Pdf\Node\*`, all implementing `BlockNode`. Constructors take a trailing
`StylePatch` unless noted.

| node | constructor |
|---|---|
| `Heading` | `(int $level, string\|InlineSequence $content, StylePatch)` |
| `Paragraph` | `(string\|InlineSequence $content, StylePatch)` |
| `Spacer` | `(float $heightPt)` — or `Spacer::of(float, Unit)` |
| `Rule` | `(float $thicknessPt = 0.5, ?Color $color = null, StylePatch)` |
| `Path` | `(iterable<PathCommand> $commands, float $widthPt, float $heightPt, Paint, StylePatch)` — see below |
| `Clip` | `(Path $path, iterable<BlockNode> $children, FillRule $clipRule = NonZero, StylePatch)` — clips `$children` to `$path`'s region |
| `PageBreak` | `()` |
| `Anchor` | `(string $name)` |
| `Container` | `(iterable<BlockNode> $children, StylePatch)` |
| `BulletList` | `(iterable<ListItem\|string> $items, string $marker = "•", float $gutterPt = 18, float $itemSpacingPt = 3, StylePatch)` |
| `OrderedList` | `(iterable<ListItem\|string> $items, int $start = 1, string $suffix = ".", float $gutterPt = 22, float $itemSpacingPt = 3, StylePatch)` |
| `ListItem` | `(string\|InlineSequence\|iterable<BlockNode> $content, StylePatch)` |
| `Columns` | `(iterable<BlockNode> $children, int $count = 2, float $gutterPt = 14, StylePatch)` |
| `ImageBlock` | `(string $path, ?float $widthPt = null, ?float $heightPt = null, TextAlign = Left, float $dpi = 96, StylePatch)` — or `ImageBlock::of(string, ?float $w, ?float $h, Unit = Mm, TextAlign = Left)`. `$path` may be a filesystem path, an `http(s)://` URL, or a `data:` URI |
| `Table` | `(iterable<TableRow> $rows, ?ColumnWidth[] $columns = null, ?float $totalWidthPt = null, int $headerRows = 0, bool $repeatHeader = true, float $borderWidthPt = 0.5, Color $borderColor = black, Edges $cellPaddingPt = 3/4/3/4, ?Color $headerBackground = null, StylePatch)` |
| `TableRow` | `(iterable<TableCell\|string\|InlineSequence> $cells)` |
| `TableCell` | `(string\|InlineSequence\|iterable<BlockNode> $content, int $colspan = 1, VerticalAlign = Top, StylePatch, ?Color $background = null)` |
| `DefinitionList` | `(iterable $items, ?ColumnWidth $termWidth = null, StylePatch $termStyle = bold, StylePatch $bodyStyle = new)` — `$items` is a `term => body` map or a list of `[term, body]` pairs; a body is a string, `InlineSequence`, or block list |
| `Row` | `(iterable<BlockNode> $children, float $gapPt = 8, VerticalAlign $align = Middle, ?list<ColumnWidth\|null> $widths = null)` — children side by side; one `$widths` entry per child, `null` = size to content |
| `Card` | `(iterable<BlockNode> $content, InlineSequence\|string\|null $title = null, bool $rule = true, ?Edges $paddingPt = null, ?Border $border = null, ?Color $background = null, StylePatch $titleStyle = …)` |
| `Callout` | `(string\|InlineSequence\|iterable<BlockNode> $content, InlineSequence\|string\|null $title = null, Color $tint = rgb(244,247,252), Color $accent = rgb(64,120,200), Edge $accentEdge = Left, float $accentWidthPt = 3, ?Edges $paddingPt = null, StylePatch $titleStyle = …)` |
| `Component` | `abstract` — subclass it; see below |

`DefinitionList` / `Row` / `Card` / `Callout` are `Component`s — they expand to
the nodes above and compose anywhere a block does.

### `Pdf\Node\Component`

A reusable block. Subclass, take parameters in the constructor, return the tree
from `body()`:

```php
abstract public function body() : BlockNode | iterable<BlockNode>   // the expansion
public function patch() : StylePatch                                // optional: wraps body() like a Container
```

A component composes anywhere a `BlockNode` does and expands during the measure
pass; a non-empty `patch()` frames its `body()` (padding / border / background /
inherited style). `body()` must be pure — it is called more than once per
render. `$page->component($x)` is sugar for `$page->add($x)`. See the
[cookbook recipe](cookbook.md#reusable-components).

### `Pdf\Node\Path`

Vector linework: an ordered command list painted with a `Paint`.
Coordinates are relative to the path's own box, top-left origin, y increasing
downward. The box does **not** shrink-wrap the geometry — the author states its
size, and that is what the path occupies in block flow and what a `place()`
area scales. The constructor is points-only; every factory takes user units.

```php
Path::of(iterable<PathCommand>, float $width, float $height, Paint = new, Unit = Mm, StylePatch = new)
Path::line(float $x1, $y1, $x2, $y2, Paint = new, Unit = Mm, StylePatch = new)
Path::rectangle(float $width, float $height, Paint = new, Unit = Mm, StylePatch = new)
Path::ellipse(float $width, float $height, Paint = new, Unit = Mm, StylePatch = new)   // 4-Bézier approximation
Path::polygon(list<Point> $points, Paint = new, Unit = Mm, StylePatch = new)           // closed
```

`line()` and `polygon()` size the box to the extent of their points, never
narrower than the stroke, so a flat figure still reserves its own ink in flow.

A stroke straddles the line it is drawn on, so every factory insets the
geometry it generates by half the stroke width: `rectangle(60, 18, stroked 2)`
puts the outline's *outer* edge at 60×18, not 62×20, and the shape's ink never
bleeds into the neighbouring node's spacing or off the page into the margin. A
fill reaches the box edge exactly and is not inset. The constructor and
`Path::of()` take your commands verbatim — they inset nothing.

`Pdf\Geometry\PathCommand` builds the segments: `moveTo(x, y)`, `lineTo(x, y)`,
`curveTo(c1x, c1y, c2x, c2y, x, y)` (cubic Bézier), `close()`. A `moveTo`
starts a new subpath, so one flat list describes a multi-subpath figure.

`Pdf\Style\Paint` says how it is painted:

```php
new Paint(Color|Gradient|null $fill = null, ?Color $stroke = null, float $strokeWidthPt = 0.5,
          FillRule = NonZero, LineCap = Butt, LineJoin = Miter)
Paint::filled(Color, FillRule = NonZero)
Paint::gradient(Gradient, FillRule = NonZero)
Paint::stroked(Color, float $widthPt = 0.5, LineCap = Butt, LineJoin = Miter)
```

A `Paint` with neither half defaults to a hairline black outline. `FillRule`
is `NonZero` / `EvenOdd`; `LineCap` is `Butt` / `Round` / `Square`; `LineJoin`
is `Miter` / `Round` / `Bevel`.

#### Gradient fills

`Pdf\Style\Gradient` is `LinearGradient` (axial `/Shading` type 2) or
`RadialGradient` (radial type 3), painted with `sh` inside the path's own clip.
Stop offsets and the geometry below are fractions of the path's box; stops are
normalised to span 0→1.

```php
LinearGradient::horizontal(iterable<GradientStop>, GradientSpread = Pad)   // (0,½)→(1,½)
LinearGradient::vertical(iterable<GradientStop>, GradientSpread = Pad)     // (½,0)→(½,1)
LinearGradient::between(iterable<GradientStop>, float $x0, $y0, $x1, $y1, GradientSpread = Pad)
RadialGradient::centered(iterable<GradientStop>, float $cx = .5, $cy = .5, $radius = .5, GradientSpread = Pad)
RadialGradient::focused(iterable<GradientStop>, float $focalX, $focalY, $cx = .5, $cy = .5,
                        $radius = .5, $innerRadius = 0, GradientSpread = Pad)
GradientStop::at(float $offset, Color)
```

`GradientSpread` is `Pad` (hold the end colours across the whole shape) or
`None` (paint nothing past the first/last stop). A radius is a fraction of the
box's larger side.

#### Clipping

`$page->clip(Path $region, iterable<BlockNode> $children, FillRule = NonZero,
StylePatch = new)` (node: `Pdf\Node\Clip`) renders `$children` masked to
`$region`'s command list. The region path supplies geometry only — its paint is
ignored; add it again with `path()` to draw its outline. Like `Path`, a `Clip`
never splits across a page break.

A path never splits across a page break. Dash arrays, per-subpath paint and
node transforms are not implemented — see
[the roadmap](roadmap.md#vector-drawing).

### `Pdf\Node\Chart`

A fixed-size data chart drawn from `Path`s and text. It occupies a stated
`width` × `height` box in block flow or in a `place()` area, and — like a
`Path` — never splits across a page. Series colours left null are filled from
`Pdf\Chart\Palette` by position, keeping output deterministic.

```php
Chart::bar(iterable<Series>, iterable<string> $categories = [], float $width = 120, float $height = 70,
           Unit = Mm, LegendPosition = None, StylePatch = new)
Chart::line(iterable<Series>, iterable<string> $categories = [], float $width = 120, float $height = 70,
            Unit = Mm, LegendPosition = None, StylePatch = new)
Chart::pie(iterable<float> $values, iterable<string> $labels = [], float $size = 70,
           Unit = Mm, LegendPosition = Right, StylePatch = new)
Chart::sparkline(iterable<float> $values, float $width = 120, float $height = 22, ?Color = null,
                 Unit = Pt, StylePatch = new)
```

`Pdf\Chart\Series` is `new Series(string $label, iterable<float> $values, ?Color = null)`
(or `Series::of(...)`). `LegendPosition` is `None` / `Top` / `Bottom` / `Right`.

Bar and line draw a value axis rounded to a nice 1 / 2 / 5 step
(`Pdf\Chart\Scale`), tick labels, category labels and the legend. A bar axis
always spans zero; a line axis fits the data. A pie is polygon slices; a
sparkline is just the trend line with a dot at the last point. Stacked bars,
area fill, log / dual axes and data labels are not implemented — see
[the roadmap](roadmap.md#vector-drawing).

### `Pdf\Node\Document`, `Page`, `PageMaster`, `Meta`

```php
new Document(iterable<Page> $pages, Meta $meta = new, ?Style $baseStyle = null, ?Stylesheet $stylesheet = null, iterable<Bookmark> $bookmarks = [], iterable<string,string> $scripts = [], bool $presentation = false, ?float $presentationAdvanceSec = null)
new Bookmark(string $title, string $anchor, int $level = 0)   // outline entry; $anchor names an Pdf\Node\Anchor
new Page(PageMaster $master = new, iterable<BlockNode> $children = [], StylePatch $patch = new, iterable<Placement> $placements = [])
new PageMaster(PageSize $size = a4, Orientation = Portrait, Edges $marginsPt = 28.35, ?Closure $header = null, ?Closure $footer = null, ?Watermark = null, ?Transition = null, ?float $autoAdvanceSec = null)
  PageMaster::of(PageSize, Orientation = Portrait, float $margin = 10, Unit $marginUnit = Mm)
  $master->withHeader(Closure)  ->withFooter(Closure)  ->withWatermark(Watermark)  ->withTransition(Transition)  ->withAutoAdvance(float) : PageMaster
new Meta(?string $title = null, ?author = null, ?subject = null, ?keywords = null, ?creator = null)
```

### `Pdf\Node\Transition`

```php
Transition::split(TransitionAxis $axis = Horizontal, TransitionMotion $motion = In, float $durationSec = 1.0)
Transition::blinds(TransitionAxis $axis = Horizontal, float $durationSec = 1.0)
Transition::box(TransitionMotion $motion = In, float $durationSec = 1.0)
Transition::wipe(WipeDirection $direction = Rightward, float $durationSec = 1.0)
Transition::dissolve(float $durationSec = 1.0)
Transition::glitter(GlitterDirection $direction = Rightward, float $durationSec = 1.0)
Transition::fade(float $durationSec = 1.0)
Transition::push(PushDirection $direction = Rightward, float $durationSec = 1.0)
Transition::cover(PushDirection $direction = Rightward, float $durationSec = 1.0)
Transition::uncover(PushDirection $direction = Rightward, float $durationSec = 1.0)
Transition::fly(PushDirection $direction = Rightward, TransitionMotion $motion = In, float $durationSec = 1.0)
```

Direction is style-scoped — each enum exposes only the `/Di` angles its style
allows:

| enum | cases |
|---|---|
| `WipeDirection` | `Rightward` (0) · `Upward` (90) · `Leftward` (180) · `Downward` (270) |
| `GlitterDirection` | `Rightward` (0) · `Downward` (270) · `Diagonal` (315) |
| `PushDirection` | `Rightward` (0) · `Downward` (270) |

`TransitionAxis` — `Horizontal` / `Vertical` (`/Dm`). `TransitionMotion` —
`In` / `Out` (`/M`). Set a transition with `PageBuilder::transition()`; open the
document full-screen with `DocumentBuilder::presentation()`. `Fly` behaves as
`Push` (the `/B` and `/SS` entries are not modelled). The renderer emits
`%PDF-1.5` only for a document that carries a 1.5-era transition.

---

## Inline content

### `Pdf\Text\InlineSequence`

```php
InlineSequence::of(string) : self
InlineSequence::empty() : self
InlineSequence::fromRuns(TextRun[]) : self

->withRun(string, StylePatch = new) : self
->withBold(string) ->withItalic(string) ->withUnderline(string) ->withStrikethrough(string)
->withSuperscript(string) ->withSubscript(string)
->withLink(string $text, string $target, ?StylePatch = null) : self     // target: URI or "#anchor"; default style blue + underline
->withBreak() : self                                                    // hard line break
->withImage(string $path, ?float $width = null, ?float $height = null, Unit = Mm) : self
->plainText() : string
->isEmpty() : bool
```

A `\n` anywhere in a run's text is also a hard line break. All text input is
UTF-8 and is transcoded to the target font's encoding for measuring and output.

### `Pdf\Text\TextMeasurer`

```php
new TextMeasurer(Pdf\Font\FontRegistry $fonts)
TextMeasurer::withBundledFonts() : self
->width(string $text, Pdf\Style\Style $style) : float               // points
->widthOf(string $text, string $family, Pdf\Font\FontFace $face, float $sizePt) : float
```

Advance width of one unbroken run, in points. Transcodes to the resolved
font's encoding first, so the result agrees with the line breaker.
`PageBuilder::textWidth()` wraps this and converts to the page's units.

### `Pdf\Text\Html`

```php
Html::toInline(string $html) : InlineSequence
```

Recognised tags: `b`/`strong`, `i`/`em`, `u`, `s`/`strike`/`del`, `sup`, `sub`,
`a href="…"`, `br`. Tags nest; attributes on known tags are ignored; entities
are decoded; whitespace is collapsed. Any other `<…>` span is kept as literal
text. Inline only — no block tags. Also `$page->html('…')`.

---

## Style

### `Pdf\Style\StylePatch`

Every constructor argument is nullable and defaults to `null` ("inherit").

| field | type | meaning |
|---|---|---|
| `fontFamily` | `string` | e.g. `'Helvetica'`, `'Times'`, `'Courier'`, `'Symbol'`, a registered name |
| `fontStyle` | `FontStyle` | `Regular` / `Bold` / `Italic` / `BoldItalic` |
| `weight` | `int` | numeric cut, 100–900; wins over `bold` |
| `bold` / `italic` | `bool` | toggle without naming the full style (`bold: true` ≡ `weight: 700`) |
| `fontSizePt` | `float` | absolute size |
| `fontSizeScale` | `float` | multiply the inherited size (used by sub/superscript) |
| `color` | `Color` | text colour |
| `align` | `TextAlign` | `Left` / `Right` / `Center` / `Justify` |
| `lineHeight` | `float` | multiple of the font size |
| `spaceBeforePt` / `spaceAfterPt` | `float` | block margins (collapse between blocks) |
| `paddingPt` | `Edges` | inner padding (Container, table cells) |
| `border` | `Border` | box border |
| `background` | `Color` | box background |
| `underline` / `strikethrough` | `bool` | text decorations |
| `baselineShift` | `float` | fraction of the font size; positive raises |
| `keepWithNext` | `bool` | keep on the same page as the following block |
| `keepTogether` | `bool` | never split across a page |
| `orphans` / `widows` | `int` | min lines left behind / carried forward (default 2) |
| `class` | `string` | space-separated `Stylesheet` class-rule names (`'lead callout'`) the block opts into. **Block-level only** — ignored on an inline run. Not a visual property (`applyTo()` skips it), but a class-only patch is still non-empty |

Helpers: `StylePatch::superscript()`, `StylePatch::subscript()`,
`StylePatch::none()`. `$patch->applyTo(Style) : Style`.

### `Pdf\Style\Style`

`Style::default()` — Helvetica / Regular / 12 pt / black / left / line-height
1.15 / no spacing / no box properties. Headings additionally get Bold, a size
scale (h1 ×2, h2 ×1.5, h3 ×1.17, h4 ×1.0, h5 ×0.83, h6 ×0.75, off the resolved
base size) and `keepWithNext`.

### `Pdf\Style\Stylesheet`

```php
(new Stylesheet())
  ->heading(int $level, StylePatch)
  ->paragraph(StylePatch)
  ->set(string $selector, StylePatch)      // 'h1'..'h6', 'paragraph', 'list', 'table', 'container'
  ->class(string $name, StylePatch)        // a named rule; alias for ->set()
```

Applied by the resolver **between** the built-in defaults and the node's own
`StylePatch`. A block opts into a class rule with `StylePatch(class: 'lead')`
(a space-separated list is allowed); class rules are consulted after the
node-type rule (so a class beats the type, and a class listed later beats one
listed earlier) and before the node's own patch. `class` is block-level — it
does nothing on an inline run. Class-rule keys are namespaced internally, so
`->class('table', …)` never clashes with the `table` node-type rule.

### `Pdf\Style\ColumnWidth`

```php
ColumnWidth::auto(?float $minPt = null, ?float $maxPt = null)
ColumnWidth::fixed(float $widthPt)
ColumnWidth::fraction(float $weight = 1.0, ?float $minPt = null, ?float $maxPt = null)
```

Auto columns size to content between min/max intrinsic width; leftover space
goes to `fraction` columns by weight (else equally to `auto`). Column widths
always sum to `max(available, Σ minimum)`.

### `Pdf\Style\Border`

```php
Border::none()
Border::uniform(float $widthPt, Color $color = black)
new Border(Edges $widthPt = new, Color $color = black)
```

### `Pdf\Style\VerticalAlign` · `Pdf\Style\TextAlign`

`VerticalAlign` — `Top` / `Middle` / `Bottom` (table cells).
`TextAlign` — `Left` / `Right` / `Center` / `Justify`.

### `Pdf\Color\Color`

```php
Color::rgb(int $r, $g, $b)   Color::gray(int)   Color::black()   Color::white()
Color::fromHex(string)        // '#rrggbb' or '#rgb'
$color->equals(Color) : bool
```

---

## Geometry

### `Pdf\Geometry\Unit`

`Pt` / `Mm` / `Cm` / `In`. `$unit->toPoints(float)`, `$unit->fromPoints(float)`.

### `Pdf\Geometry\Orientation`

`Portrait` / `Landscape`.

### `Pdf\Geometry\PageSize`

```php
PageSize::a0() … PageSize::a5()
PageSize::letter()   PageSize::legal()   PageSize::tabloid()   // (alias: 'ledger')
PageSize::arch(string 'a'|'b'|'c'|'d'|'e'|'e1')                // architectural
PageSize::ansi(string 'a'|'b'|'c'|'d'|'e')                     // ANSI/ASME
PageSize::named(string)                                        // any of the above by name
PageSize::fromUnits(float $w, $h, Unit)
new PageSize(float $widthPt, $heightPt)
```

### `Pdf\Geometry\Edges`

```php
new Edges(float $top = 0, $right = 0, $bottom = 0, $left = 0)
Edges::all(float)   Edges::symmetric(float $vertical, $horizontal)   Edges::zero()
```

### `Pdf\Geometry\Edge`

`Top` / `Right` / `Bottom` / `Left` — one box side. `$edge->only(float $widthPt)`
returns an `Edges` with just that side set (used by `Callout`'s accent border).

### `Pdf\Geometry\Rect`

```php
new Rect(float $x, $y, $width, $height)    // top-left origin, user space
->right() : float   ->bottom() : float
->origin() : Point  ->size() : Size
->deflate(Edges $insets) : self   ->translate(float $dx, $dy) : self
```

Produced by `PageBuilder::writableRectPt()` and `Pdf\Layout\Grid` (in points);
consumed by `Panel::in()`.

### `Pdf\Geometry\BoxAlign` · `Pdf\Geometry\Fit`

`BoxAlign` — `TopLeft` `TopCenter` `TopRight` `CenterLeft` `Center` `CenterRight`
`BottomLeft` `BottomCenter` `BottomRight`.

`Fit` — `Contain` (scale to fit, keep aspect) · `Cover` (scale to fill, clip) ·
`Stretch` (fill both axes) · `ActualSize` (no scaling, clip) · `FitWidth` ·
`FitHeight`.

### `Pdf\Geometry\ShrinkMode`

How `place()` fits block content taller than its area:

`Scale` (default) — scale the rendered content down geometrically; strokes thin
out and the column under-fills its width. `FontSize` — lower the effective font
size (binary search in `[0.5, 1.0]`) so lines re-wrap and re-flow, then draw at
1:1; hard-coded `StylePatch(fontSizePt: …)` sizes shrink too. Falls back to
`Scale` if the 0.5 floor still overflows. `None` — leave content at natural
size; taller content spills past the area.

---

## Rendering & output

### `Pdf\Render\DocumentRenderer`

```php
new DocumentRenderer(
    Pdf\Font\FontRepository $fontRepository,        // FontRepository::withBundledFonts()
    Pdf\Support\Clock $clock = new SystemClock(),
    bool $compress = true,
    string $producer = 'mattsplat/declarative-pdf',
)
DocumentRenderer::default() : self
$renderer->render(Pdf\Node\Document) : string
```

`Pdf\Support\Clock` implementations: `SystemClock`, `FixedClock::at(string $iso8601)`.

### `Pdf\Output\PdfOutput`

```php
new PdfOutput(string $bytes)
->toString() : string
->save(string $path) : void
->inline(string $name = 'doc.pdf') : void        // echoes; sets inline headers (non-CLI)
->download(string $name = 'doc.pdf') : void       // echoes; sets attachment headers
```

---

## Fonts

### `Pdf\Font\FontRepository`

```php
FontRepository::withBundledFonts() : self         // the standard-14 core fonts
new FontRepository(string $fontDirectory, FontLoader $loader = new)
->register(string $family, FontFace $face, string $definitionPath) : void
->resolve(string $family, FontFace $face) : FontDefinition
```

A `register()`ed font wins over the `arial → helvetica` alias and takes effect
even after the family was previously resolved. Build a definition file with
`php tools/makefont/makefont.php Font.ttf cp1252`.

`.ttf` and `.otf` are both accepted:

| Source | Definition | Embedded as |
|---|---|---|
| `.ttf` / `.otf` with TrueType outlines | `type: TrueType`, `subsetted: true` | `/FontFile2`, subsetted |
| `.otf` with PostScript (CFF) outlines | `type: Type1`, `cff: true`, `size1` | `/FontFile3` `/Subtype /Type1C`, whole font |

CFF fonts are limited to 256 glyphs (WinAnsi + `/Differences`) and are not
subsetted; CID-keyed CFF and CFF2 (variable) fonts are rejected by the tool.

A cut resolves in this order: the exact registered cut → the bundled file, for
a core family → the nearest registered cut (nearest weight in the same slope,
else nearest in the other slope; ties to the lighter). Registering one cut of a
core family therefore overrides that cut only and leaves the rest bundled. A
family with neither a core fallback nor any registered cut raises a
`FontException`.

The core families only carry 400 and 700 per slope, so `new FontFace(600)`
resolves to the bold file. Weights outside 1–1000 are rejected.

### `Pdf\Font\FontFace`

One cut of a family — a CSS/OpenType weight plus a slope.

```php
new FontFace(int $weight = 400, bool $italic = false)   // weight 1..1000
FontFace::regular() ::bold() ::italic() ::boldItalic()
FontFace::fromLegacy(FontStyle $style) : self
->isBold() : bool            // weight >= 600
->equals(FontFace) : bool
```

### `Pdf\Font\FontStyle`

`Regular` / `Bold` / `Italic` / `BoldItalic` — a shorthand over `FontFace`.
`FontStyle::of(bool $bold, bool $italic)`, `->face() : FontFace`.

---

## PDF import

`Pdf\Import\*` — a pure-PHP reader for **trusted, unencrypted** PDFs. Classic
and stream cross-references, object streams and `/Prev` chains are handled;
`/Encrypt` is rejected.

```php
Pdf\Import\PdfImportDocument::fromFile(string $path) : self
new PdfImportDocument(Pdf\Import\PdfReader $reader)
->pageCount() : int
->page(int $oneBasedIndex) : Pdf\Import\ImportedPage

Pdf\Import\PdfReader::fromFile(string $path) : self
new PdfReader(string $bytes)
->trailer() : Pdf\Import\PdfDictionary
->object(int $number) : mixed
->resolve(mixed $value) : mixed          // follows a PdfReference

Pdf\Import\ImportedPage (readonly):
  string $contentBytes                   // decoded page content stream(s)
  Pdf\Import\PdfDictionary $resources
  array{float,float,float,float} $boundingBox   // crop or media box
  int $rotation                          // 0 / 90 / 180 / 270
  array<int,mixed> $dependencies
  ->boxWidthPt() ->boxHeightPt()         // the box as authored
  ->widthPt() ->heightPt()               // after the page's own rotation
  ->extractText() : string               // see TextExtractor below
```

Placing an imported page (`$page->placePdf(...)`) emits it as a vector Form
XObject with its fonts/images/resources copied and renumbered. Source
annotations, links and form fields are not carried over.

### `Pdf\Import\TextExtractor`

Best-effort plain-text extraction — see [the cookbook recipe](cookbook.md#extracting-text)
for what it does and does not cover.

```php
Pdf\Import\TextExtractor::fromFile(string $path) : self
new TextExtractor(PdfImportDocument $document)
->pages() : list<string>                       // one entry per page, in order
->text() : string                              // pages joined by a blank line
TextExtractor::extractPage(ImportedPage $page) : string   // static; what ->extractText() calls
```

---

## Exceptions

All extend `Pdf\Exception\PdfException` (which extends `\RuntimeException`).

| class | thrown when |
|---|---|
| `PdfException` | output can't be written; a stream can't be compressed; an imported PDF is malformed / encrypted / uses an unsupported stream filter |
| `FontException` | a font definition is missing / invalid / unresolvable |
| `ImageException` | an image can't be decoded or is an unsupported format |
| `LayoutException` | content can't be laid out — header + footer leave no room; an unsupported node type; pagination fails to terminate |
