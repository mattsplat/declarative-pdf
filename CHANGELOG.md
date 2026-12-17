# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

While the version is `0.x`, minor releases may contain breaking changes.

## [Unreleased]

## [0.6.0] - 2026-12-17

Toggle layers: show or hide part of a page from a dropdown or checkbox. Every
0.5.1 golden is byte-identical.

### Added

- **Toggle layers** — `$page->placeLayer($x, $y, $w, $h, $name, $draw)` places an
  alternate rendering of part or all of a page, hidden until a script shows it
  (new `Pdf\Node\Placement\Layer`). `$draw` gets a builder in page coordinates,
  so one closure can draw both versions. Tested only in desktop Chrome; Preview,
  Safari and iOS are expected not to run the script and to keep the initial
  state.
- `Js::showByValue()` and `Js::showWhenChecked()` — show or hide layers and
  fields from a dropdown or a checkbox.
- `Dropdown` takes `change` and `keystroke` scripts, `align`, and
  `framed: false` for no border or fill. `Checkbox` takes a click `script`.
- Example: `toggle-layer.php`.

### Changed

- A `border` or `background` in a `Dropdown`'s `StylePatch` is now drawn; it
  used to be ignored in favour of the default grey.

## [0.5.1] - 2026-11-29

A one-fix release for the `makefont` tool. Nothing under `src/` changed and
every 0.5.0 golden is byte-identical.

### Fixed

- `makefont` on an OpenType font with PostScript (CFF) outlines wrote the
  code-page map's glyph names into `/Differences`, which most such fonts do not
  use, so any code page but Windows-1252 drew empty boxes. It now writes the
  names the font gives its own glyphs. Rebuild affected definitions to pick
  this up.

## [0.5.0] - 2026-11-29

A hardening release, from a security and API review of the whole project. No
public signature is removed or reordered and every 0.4.0 golden is
byte-identical — but input that exceeds the new limits below now throws where
it used to be processed.

### Added

- **`publicUrlsOnly`** on `DocumentRenderer` (off by default) — refuses image
  and SVG URLs, and redirects, that resolve to a non-public address. Use it
  when a URL can come from a user. It does not stop DNS rebinding: the address
  is checked when the name is resolved, and the fetch resolves it again.
- **`strictEncoding`** on `DocumentRenderer` (off by default) — a character the
  font's code page cannot encode raises a `FontException` naming it, where the
  default prints `?`.
- `heading()`, `paragraph()` and `html()` accept style overrides as named
  arguments — `$page->heading(1, 'Title', fontSizePt: 18)` — merged over any
  `StylePatch` passed. A misspelt name fails at run time.
- A seeded 2,000-case fuzz test of the PDF importer.
- Examples: `hello.php` is now the smallest possible document; the previous
  one is `intro.php`.
- Docs: README sections on character coverage and on untrusted input; cookbook
  recipes for text beyond Western European and for byte-stable output in
  tests; a dompdf section in the comparison.

### Changed

- Input beyond these limits now throws:

  | Limit | Value |
  |---|---|
  | `<use>` expansions per SVG | 50,000 |
  | Fetched image or SVG | 64 MB |
  | Inflated SVGZ | 64 MB |
  | Inflated stream in an imported PDF | 256 MB |
  | PNG with alpha | the size its header declares, up to 512 MB |

- The curl fallback may only fetch, and be redirected to, `http` or `https`,
  and is used only when the streams layer cannot make the request.
- The download filename drops quotes, backslashes and control characters.
- The unknown-font error says how to register the family.
- `docs/getting-started.md` is rewritten around a first document, and the
  examples use builder methods, hex colours and plain numbers. Their rendered
  content is unchanged.
- CI pins `setup-php` to a commit.

### Fixed

- The PDF importer hung on a classic xref subsection whose entry count ran
  past the end of the file; it now raises an exception, as does an xref stream
  with an invalid `/W`.

## [0.4.0] - 2026-09-14

A vector release: SVG artwork is imported as real linework rather than
rasterised. Every 0.3.0 golden is byte-identical — but note that a document of
your own using a translucent watermark now declares PDF 1.4 instead of 1.3, a
header change that corrects transparency a 1.3 reader was entitled to ignore.

### Added

- **SVG import** — `$page->svg('logo.svg', width: 40)` and
  `$page->placeSvg($x, $y, $w, $h, $source, Fit)`, plus `Pdf\Node\Svg` and
  `Svg::fromString()` for markup already in memory. Parsed to native vector
  linework through the existing drawing primitives (new `Pdf\Svg\SvgParser`),
  never rasterised, so artwork stays sharp at any zoom and needs no `ext-gd`.
  Covers `path` (the whole `d` grammar, including arcs and the packed arc-flag
  form), `rect` / `circle` / `ellipse` / `line` / `polyline` / `polygon`,
  `g` / `a` / `defs` / `symbol` / `use`, the full `transform` syntax,
  `viewBox` + `preserveAspectRatio`, solid fills and strokes with caps, joins
  and fill rule, `linearGradient` / `radialGradient` (including
  `gradientTransform` and `href` stop inheritance), and opacity in all its
  spellings. Sources may be a path, an `http(s)://` URL, a `data:` URI, or a
  gzipped `.svgz`; `image()` / `placeImage()` dispatch a `.svg` source here
  automatically. Results are cached per source, so a logo repeated on every
  page is parsed once.
- Anything that would paint but has no equivalent in the writer — `text`,
  filters, masks, `clipPath`, patterns, markers, nested viewports, `<style>`
  stylesheets, dashed strokes, gradient strokes, per-stop opacity — raises an
  `SvgException` naming the feature and the file, rather than being silently
  dropped. Elements that paint nothing (`title`, `desc`, `metadata`, editor
  metadata in a foreign namespace) are skipped. The inline `style="…"`
  *attribute* is fully supported; only the `<style>` *element* is refused.
- Example: `svg.php`.
- Example: `long.php` — a 100-page pagination stress test: a cover, eight
  chapters of flowing prose, then a ledger whose repeating header walks across
  the rest of the document, all from one `page()` call.
- **Rounded corners** — `Border::uniform($width, $color, radiusPt: 6.0)` (or
  `->withRadius()`) draws a combined fill + stroke rounded-rect path for any
  bordered block (`Container`, and anything else that resolves a `Style`
  border/background) instead of the straight `fillRect()` / `strokeEdges()`
  pair. A radius of `0.0` — the default — is untouched: every existing golden
  renders byte-identical. New `Pdf\Geometry\RoundedRect::commands()` builds
  the corner Bézier path, one quarter-circle approximation per corner so each
  can round independently; a box split across a page break keeps the corners
  on its suppressed edge square. A mixed-width `Border` strokes uniformly at
  its top-edge width once rounded, since a curved corner has no seam to blend
  separate edge widths across.

### Changed

- `Pdf\Style\Paint` carries `fillAlpha` / `strokeAlpha`, and the `/ExtGState`
  machinery that was hard-wired to translucent watermarks is now general, so
  the public `Path` node gains translucency too. Graphics-state resources are
  named from their alpha values, never from insertion order, keeping output
  byte-stable.
- A document containing any `/ExtGState` transparency is now written as
  PDF 1.4 rather than 1.3, which a conforming 1.3 reader was entitled to
  ignore and paint opaque. This also corrects the pre-existing translucent
  watermark case.
- `ext-dom` is now a runtime requirement (it ships enabled in stock PHP
  builds); the HTTP transport shared by the image and SVG loaders moved to
  `Pdf\Support\RemoteBytes`. `ImageFactory` still raises `ImageException`
  exactly as before.

### Fixed

- `Dropdown` / `ListBox` built their `/DA` string with a fixed `0 Tf`
  (auto-size) and no way to override it, so a multi-row list box overflowed in
  Acrobat. A `fontSizePt` on the field's `StylePatch` now pins the size, and
  auto-size remains the fallback.

## [0.3.0] - 2026-09-04

A single-feature release: reading text back out of a PDF. No engine or writer
behaviour changed — every 0.2.0 golden is byte-identical.

### Added

- **Text extraction** — `Pdf\Import\TextExtractor::fromFile($path)->text()` /
  `->pages()`, and `ImportedPage::extractText()`. Best-effort: decodes through
  each font's `/ToUnicode` CMap (new `Pdf\Import\ToUnicodeCmapParser`) or
  WinAnsi otherwise, using glyph widths to place spaces and line breaks. Does
  not descend into Form XObjects, so a page already placed into another
  document via `placePdf()` won't yield text — extract from the source PDF
  directly. `/Type0` composite fonts decode only via `/ToUnicode`,
  `/Differences` encodings fall back to WinAnsi, and reading order is
  top-to-bottom as drawn rather than column-aware.
- `PdfParser::readBareWord()` — factored out of its existing keyword parser so
  the new content-stream tokenizer reuses it.
- Example: `extract-text.php`.

## [0.2.0] - 2026-08-31

A component release: reusable blocks and builders that sit on top of the 0.1.0
engine, plus page transitions for slide decks. No engine or writer behaviour
changed — every 0.1.0 golden is byte-identical.

### Added

- **Absolute-layout kit** — compose sheet layouts without hand-computed
  coordinate arithmetic:
  - `Pdf\Layout\Grid` (`$page->grid()` / `Grid::inside()`) splits a rectangle
    into sub-rectangles by weight (`->rows()` / `->columns()`) or by a mix of
    fixed and fractional `Pdf\Layout\Track`s (`->rowTracks()` /
    `->columnTracks()`); every slice is itself a grid, so bands nest.
  - `Pdf\Builder\Panel` — a bordered, inset region holding a PDF page, an image,
    or block content (`->showing()` dispatches by source type, `->containing()`
    takes blocks); `Panel::in()` accepts a grid rectangle directly.
  - `PageBuilder::hline()` / `vline()` draw hairline divider rules;
    `PageBuilder::writableRectPt()` exposes the area inside the margins in
    points, and `PageBuilder::unit()` reads back the coordinate unit.
  - `Pdf\Support\Source::first()` resolves the first usable asset from a list of
    local paths and `http(s)://` URLs, with a fallback.
- **Flow-content components** — reusable `Pdf\Node\Component`s that expand to
  existing nodes, so they compose anywhere a block does:
  - `Pdf\Node\DefinitionList` — term/body pairs as a borderless two-column
    table; accepts a `term => body` map or `[term, body]` pairs.
  - `Pdf\Node\Row` — a horizontal stack (children side by side, per-child
    widths, a gap, cross-axis alignment).
  - `Pdf\Node\Card` — titled, framed content with an optional under-rule.
  - `Pdf\Node\Callout` — tinted content with a single-edge accent border.
  - `DocumentBuilder::cover()` + `Pdf\Builder\CoverBuilder` — prepend a cover
    page (title, subtitle, logo, caption lines, its own page size, and a
    `Centered` / `TopLeft` / `BottomBand` preset). The cover keeps an inherited
    watermark but drops inherited page numbers; `->bare()` drops both.
- **Data-driven tables** — `Pdf\Builder\DataTable` + `Pdf\Builder\Total`
  (`$page->dataTable(...)`): feed a row collection and column specs (key,
  header, alignment, width, a value-formatting callback); get automatic
  per-group subtotals and a grand total (`sum` / `avg` / `count` / a label /
  a callback), with `->groupBy()` emitting group-header rows. Emits the
  existing `Table` node, so pagination and column sizing are unchanged.
- **Page transitions & presentation mode** — `Pdf\Node\Transition` (`split`,
  `blinds`, `box`, `wipe`, `dissolve`, `glitter`, `fade`, `push`, `cover`,
  `uncover`, `fly`), set per page with `PageBuilder::transition()`.
  `PageBuilder::autoAdvance($seconds)` emits `/Dur`;
  `DocumentBuilder::presentation($advanceSeconds = null)` opens the document
  full-screen. Transition direction is a style-scoped enum
  (`WipeDirection` / `GlitterDirection` / `PushDirection`), so an out-of-spec
  `/Di` will not compile. The PDF header is bumped to `1.5` only when a page
  carries a transition that needs it.
- Examples: `grid.php`, `components.php`, `data-table.php`, `slides.php`.

### Changed

- `Pdf\Style\Edge` moved to **`Pdf\Geometry\Edge`** — a single box side is a
  geometry concept, and `Style\Edge` one namespace from `Geometry\Edges` read
  as a typo waiting to happen. Update any `use Pdf\Style\Edge;`.
- `DocumentRenderer` now emits `%PDF-1.5` for documents that use a 1.5-era
  transition; documents without transitions are unaffected.

## [0.1.0] - 2026-08-29

First tagged release. A from-scratch reimagining of FPDF 1.9 as a typed,
declarative library: you describe a document as an immutable tree of nodes and a
`measure → paginate → render → serialise` pipeline places everything.

### Added

- **Layout engine** — greedy line breaking, box-model pagination (split /
  keep-together / keep-with-next / widow–orphan), headers and footers,
  multi-column blocks.
- **Text & typography** — UTF-8 with per-font transcoding, inline decorations,
  sub/superscript, inline HTML (`b`/`i`/`u`/`s`/`sup`/`sub`/`a`/`br`), named
  stylesheets with class rules, public text/block measurement helpers.
- **Fonts** — the 14 core fonts plus embedded TrueType (subsetted) and
  OpenType/CFF; named and numeric font weights via `FontFace`.
- **Tables** — automatic column sizing, fixed / auto / fraction widths,
  repeating headers, colspans, per-cell alignment and backgrounds.
- **Images** — JPEG, PNG (with SMask), GIF and WebP, from a path, an
  `http(s)://` URL or a `data:` URI; block and inline placement.
- **Vector drawing** — `Path` with `moveTo`/`lineTo`/`curveTo`/`close`, solid or
  gradient fills (axial `/Shading` type 2, radial type 3), stroke, fill rules,
  caps and joins; `Clip` for masking to an arbitrary path.
- **Charts** — a thin `Chart` node over the path API: bar, line, pie, sparkline
  with a nice-number value axis and legends.
- **Interactive forms** — `TextField`, `Checkbox`, `RadioGroup`, `Dropdown`,
  `ListBox`, `PushButton`, `SignatureField` as `/AcroForm` fields with
  self-drawn `/AP` appearance streams (no `/NeedAppearances`); native
  `/SubmitForm` and `/ResetForm`; an opt-in Acrobat JavaScript layer
  (`Pdf\Interactive\Js`, `/AA`, `/CO`, document-level `/Names /JavaScript`).
- **Navigation & metadata** — internal and external links, an outline / bookmark
  tree, an Info dictionary.
- **Large-format & absolute layout** — `PageSize::arch()` / `ansi()` / `a0()`,
  `place()` / `placeImage()` / `placePdf()` / `frame()` with `Fit` + `BoxAlign`
  and `ShrinkMode`.
- **PDF import** — a pure-PHP reader for trusted, unencrypted PDFs; one page
  imported as a vector Form XObject.
- **Determinism** — with a `FixedClock`, `compress: false` and a fixed producer
  string the output is byte-stable; golden-file tests depend on it.

[Unreleased]: https://github.com/mattsplat/declarative-pdf/compare/v0.6.0...HEAD
[0.6.0]: https://github.com/mattsplat/declarative-pdf/compare/v0.5.1...v0.6.0
[0.5.1]: https://github.com/mattsplat/declarative-pdf/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/mattsplat/declarative-pdf/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/mattsplat/declarative-pdf/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/mattsplat/declarative-pdf/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/mattsplat/declarative-pdf/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/mattsplat/declarative-pdf/releases/tag/v0.1.0
