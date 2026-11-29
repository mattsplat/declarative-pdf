# declarative-pdf vs. FPDF, TCPDF, tc-lib-pdf, dompdf, PDFBlocks

An honest read on where this library sits. Short version: it competes on the
**layout engine**, not on PDF-feature coverage — and for anything that needs
digital signatures, encryption, CMYK, barcodes or CJK, the others win today.

The PHP libraries (FPDF / TCPDF / tc-lib-pdf) are the direct lineage.
[dompdf](#dompdf-html--pdf) is what most Laravel projects reach for first, and
is covered on its own because it is a different kind of tool. [PDFBlocks](#pdfblocks-swift) is covered separately at the end — it's the same
*idea* (declarative tree → layout engine → PDF) in a different ecosystem.

## What each one is

| | Model | Size | Deps | Licence | Age |
|---|---|---|---|---|---|
| **FPDF 1.9** | imperative cursor (`AddPage`/`SetFont`/`Cell`/`MultiCell`/`Ln`); you do the layout math | one ~2k-line untyped class | 0 | permissive | ~20 yr |
| **TCPDF** | imperative + an HTML/CSS renderer (`writeHTML`) | one ~27k-line class | 0 | LGPL-2.1 | ~15 yr |
| **tc-lib-pdf** | imperative drawing API (`getPage()`, `addTextCell()`); you compute positions | ~15 composer packages | several | LGPL-3 | ~8 yr |
| **declarative-pdf** | immutable node tree → `measure → paginate → render → serialise`; the engine places everything | ~230 files, one package | 0 (`zlib` + `mbstring` + `dom`) | MIT | months |

## Feature matrix

| | FPDF | TCPDF | tc-lib-pdf | declarative-pdf |
|---|---|---|---|---|
| Text wrap / flow across styles | one font per `MultiCell` | `writeHTML` | manual | **engine** |
| Pagination: keep-together, widow/orphan, keep-with-next | manual | partial | manual | **engine** |
| Auto table column sizing | hand-coded widths | rudimentary | manual | **engine** (CSS-style) |
| Table row split across pages, repeating header | manual | partial | manual | **engine** |
| Headers / footers | subclass | subclass / methods | manual | closures + real page count |
| Multi-column flow | `AcceptPageBreak` hack | columns | manual | `Columns` block |
| Core-14 fonts | ✓ | ✓ | ✓ | ✓ |
| Embed TrueType | via `makefont` | ✓ | ✓ (loads `.ttf` directly) | via `makefont` |
| Font subsetting | ✗ | ✓ | ✓ | TrueType ✓; CFF embedded whole |
| OTF / CFF outlines | ✗ | ✓ | ✓ | ✓ |
| CID fonts, CJK, RTL / bidi | ✗ | ✓ | ✓ | ✗ (one single-byte code page per font) |
| Numeric font weights | ✗ | ✗ | ✓ | ✓ |
| Vector drawing (paths / béziers / gradients / clipping) | lines + rects | ✓ | ✓ | ✓ (no dash arrays, rotation or opacity) |
| Charts | ✗ | ✗ | ✗ | bar / line / pie / sparkline |
| CMYK / spot / ICC colour | ✗ | ✓ | ✓ | ✗ (RGB + gray) |
| Images (JPEG/PNG/GIF/WebP), soft masks | JPEG/PNG/GIF | ✓ | ✓ | ✓ (+ URL / `data:` sources) |
| Internal + external links | manual | ✓ | ✓ | ✓ |
| Bookmarks / outlines | ✓ | ✓ | ✓ | ✓ |
| AcroForms / JavaScript | ✗ | ✓ | partial | ✓ (self-drawn appearances; JS opt-in) |
| Digital signatures | ✗ | ✓ | ✓ | ✗ |
| Encryption (RC4 / AES) | ✗ | ✓ | ✓ | ✗ |
| Barcodes (1D / 2D) | script | ✓ | ✓ | ✗ |
| SVG | ✗ | ✓ | partial | vector import (no text / filters) |
| Tagged PDF / PDF-A / PDF-UA | ✗ | ✓ | partial | ✗ |
| PDF import / merge | FPDI (separate) | ✓ | ✗ | 1 page → vector Form XObject |
| UTF-8 input | ✗ (tFPDF fork) | ✓ | ✓ | ✓ |
| Deterministic / golden-testable output | incidental | ✗ | ✗ | **design goal** |
| Static types / analysis | ✗ | ✗ | partial | PHPStan level 6 |
| Production mileage | vast | vast | moderate | none yet |

## Where declarative-pdf genuinely wins

- **The layout engine.** Nobody in the FPDF/TCPDF lineage has a designed box
  model with `split()`-based pagination, widow/orphan control, `keepWithNext`,
  and table rows that break across pages re-emitting their header. `writeHTML`
  is the nearest thing and it is an unpredictable HTML renderer, not an engine
  you can reason about. For invoices, reports, contracts, long tables — this is
  a category better.
- **Immutable typed tree.** Build it in one place, render in another, snapshot
  it, diff it, unit-test layout logic without emitting a byte.
- **Determinism.** With a fixed clock and `compress: false` the output is
  byte-stable, so golden-file tests actually catch regressions. No other library
  here treats this as a requirement.
- **MIT** vs. LGPL for TCPDF / tc-lib.
- **Zero runtime deps** — matches FPDF, avoids tc-lib-pdf's package sprawl.

## Where it loses

- **Feature breadth is still behind.** No digital signatures, encryption,
  barcodes, CMYK, tagged PDF / PDF-A, CFF subsetting or CJK/RTL. TCPDF has all
  of it today.
- **It inherited FPDF's font model** — one single-byte code page and 256 glyphs
  per font, and the offline `makefont` `.json` step. That model is exactly what
  blocks CID fonts and proper Unicode: a character outside the font's code page
  prints as `?`. tc-lib-pdf-font subsets straight from a `.ttf` with no build
  step.
- **The declarative promise breaks for designed layouts.** `place()` / `frame()`
  with manual point coordinates is the same arithmetic you'd do in FPDF — see
  [`examples/detail-sheet.php`](../examples/detail-sheet.php). The engine's
  advantage is specific to *flowing* content.
- **No escape hatch.** FPDF lets you `_out()` raw operators; TCPDF exposes
  low-level draw calls. Here the pipeline is closed — if the engine can't
  express it, you wait for a library change.
- **No streaming.** Two-pass layout + whole-document buffering; large batch jobs
  will hurt.
- **New, one author, no ecosystem.** No FPDI equivalent, no barcode package, no
  community scripts. The ported writer is FPDF-proven at the byte level;
  everything above it is not.

## Syntax — a flowing report with a repeating-header table

```php
use Pdf\Document;
use Pdf\Layout\PageContext;
use Pdf\Node\{Paragraph, TableCell, TableRow};
use Pdf\Style\{StylePatch, TextAlign};

$rows = [new TableRow([new TableCell('Region'), new TableCell('Revenue')])];
foreach (['North' => '4.2', 'South' => '3.1', 'West' => '5.8'] as $region => $rev) {
    $rows[] = new TableRow([
        new TableCell($region),
        new TableCell($rev, patch: new StylePatch(align: TextAlign::Right)),
    ]);
}

Document::create()
    ->meta(fn ($m) => $m->title('Q3 Results'))
    ->page(function ($p) use ($rows) {
        $p->header(fn (PageContext $c) => new Paragraph(
            "Q3 Results — page {$c->pageNumber}/{$c->pageCount}",
            new StylePatch(fontSizePt: 9),
        ));
        $p->heading(1, 'Regional breakdown');
        $p->paragraph('The table is column-sized automatically and its header row '
            . 'repeats on every page it spills onto.');
        $p->table($rows, headerRows: 1);
    })
    ->save('q3.pdf');
```

The FPDF equivalent is ~50 lines: a subclass for the header, hand-computed
column widths, manual `MultiCell`/`Ln`, and an `AcceptPageBreak` override to
repeat the header. The TCPDF equivalent is a `writeHTML('<h1>…</h1><table>…')`
string — concise, but the pagination and column widths are whatever the HTML
engine decides.

For a **fixed layout** the picture flips: `place()` / `frame()` with manual
coordinates is no more concise than FPDF's `Rect()` / `SetXY()` / `Cell()`.

## Which to use

| Need | Reach for |
|---|---|
| Flowing multi-page reports, invoices, contracts, long tables | **declarative-pdf** |
| Reproducible / golden-tested output, a typed codebase | **declarative-pdf** |
| Signatures, encryption, barcodes, PDF/A, CJK/RTL | **TCPDF** (or **tc-lib-pdf** if you want it modular and can take LGPL-3) |
| A tiny dependency for simple documents, or an existing FPDF codebase | **FPDF** |
| Merge / stamp / import existing PDFs at scale | FPDI + FPDF, or shell out to `qpdf` |
| An HTML/Blade template you already have, or CSS you want to reuse | **dompdf** |
| Pixel-exact designed one-pagers (cutsheets, labels) | any of them — it's manual coordinates regardless |
| SwiftUI-style DSL, on-device on macOS / iOS, with gradients + vector graphics | **[PDFBlocks](#pdfblocks-swift)** (Swift; not for servers) |

## dompdf (HTML → PDF) {#dompdf-html--pdf}

[dompdf](https://github.com/dompdf/dompdf) (LGPL-2.1) takes an HTML document
with CSS and renders it. In Laravel it is usually reached through
`barryvdh/laravel-dompdf`: `Pdf::loadView('invoice', $data)->download()`.

| | dompdf | declarative-pdf |
|---|---|---|
| You write | HTML + CSS (a Blade view) | PHP: builder calls and `StylePatch` objects |
| To learn | nothing new if you know HTML — but only the CSS dompdf supports (mostly CSS 2.1; no flexbox or grid) | a new vocabulary (`StylePatch`, `Edges`, `InlineSequence`, `ColumnWidth`) |
| Dependencies | several Composer packages | 0 |
| Fonts | loads a `.ttf` directly | offline `makefont` step |
| Unicode | any script the embedded font covers (no shaping for RTL / Indic) | one single-byte code page per font |
| Pagination control | CSS `page-break-*` | keep-together, keep-with-next, widow / orphan, row splitting, repeating table headers — designed into the engine |
| "Page n of N", per-page header / footer | a CSS counter for *n*; the total needs a PHP script embedded in the HTML | `pageNumbers()` / header and footer closures |
| Data tables with group headers and subtotals | build the HTML yourself | `DataTable` |
| Byte-stable output | no | yes |
| Fillable form fields, charts | ✗ | ✓ |
| Laravel integration | first-class wrapper | none — return `response($doc->toString(), 200, ['Content-Type' => 'application/pdf'])` |

**Pick dompdf** when the document already exists as HTML, when a designer
maintains it, or when you need non-Latin text today. **Pick declarative-pdf**
when the document is long and tabular (statements, reports, contracts), when
page breaks have to land predictably, or when you want output you can lock in a
test. Neither needs a headless browser — that is the trade the Chrome-based
tools (Browsershot, `spatie/laravel-pdf`) make for full CSS support.

## PDFBlocks (Swift) {#pdfblocks-swift}

[dkyowell/PDFBlocks](https://github.com/dkyowell/PDFBlocks) (MIT, v0.2.4 beta) is
the closest thing to a sibling: a **SwiftUI-inspired declarative layout engine
for PDF**. Same core idea as declarative-pdf — you declare a tree of blocks and
the engine handles positioning and pagination — but a very different set of
trade-offs because of what it's built on.

### The architectural fork

| | PDFBlocks | declarative-pdf |
|---|---|---|
| Renders via | Apple **CoreGraphics** PDF context + **CoreText** | a hand-written PDF byte writer (ported from FPDF) |
| Runs on | macOS / iOS only | any host with PHP 8.3 (Linux servers, CI, containers) |
| Gets "for free" from the platform | text shaping, kerning, ligatures, font embedding + subsetting, vector paths, gradients, rotation, opacity, blend | nothing — paths, gradients and TrueType subsetting are hand-built; shaping, kerning, rotation and opacity are absent |
| Byte-deterministic output | no (CG stamps time / version) | yes (a design goal; golden-file tested) |
| Automated tests | none yet — "Unit tests" is a *long-term* roadmap goal | 570+ tests + golden PDFs |

PDFBlocks trades **portability and reproducibility** for **typography and
drawing polish**; declarative-pdf trades the reverse.

### Syntax

PDFBlocks decorates **nodes with chained modifiers** (`Text("x").bold().padding(8)`)
assembled by Swift **result builders**; declarative-pdf passes a **`StylePatch`
value object** to a node and builds children as **PHP arrays / closures**.
PDFBlocks reads like SwiftUI; declarative-pdf reads like a builder API — and its
`Table` is hand-assembled per cell where PDFBlocks' takes type-safe `KeyPath`
columns with automatic data grouping.

### Feature deltas

**PDFBlocks has, declarative-pdf doesn't:** `rotationEffect` / `scaleEffect` /
`opacity` / `offset` on any block, text stroke/fill, real kerning, `ZStack` /
`VGrid`, `.environment`-style value propagation, and instant Xcode-Preview
rendering while you type. (Both have vector shapes and linear + radial
gradients.)

**declarative-pdf has, PDFBlocks doesn't (PDFBlocks roadmap items marked ⏳):**
internal + external links ⏳, clickable regions ⏳, justified text ⏳,
AcroForms and JavaScript, bookmarks, charts, SVG import, single-page PDF
import, images from URL / `data:` URIs, byte-deterministic output, and a real
test suite.

**Neither has:** encryption, digital signatures, tagged PDF/PDF-A, barcodes.

### When PDFBlocks is the right call

Apple-platform app that generates reports/invoices on-device or on a Mac, wants
SwiftUI-grade ergonomics, and needs gradients / vector graphics / good
typography. It cannot run on a Linux server, and its output isn't reproducible —
if either matters, it's out.

## Roadmap context

The gaps that remain — CID fonts and full Unicode, CFF subsetting, encryption,
digital signatures, tagged PDF / PDF-A, full document merge — are tracked in
[`roadmap.md`](roadmap.md).
