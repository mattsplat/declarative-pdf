# Getting started

## Install

```
composer require mattsplat/declarative-pdf
```

Requires PHP 8.3+, `ext-zlib`, `ext-mbstring` and `ext-dom`. `ext-gd` is needed
for GIF/WebP images; `ext-iconv` for font encodings other than Windows-1252.

## Hello world

```php
use Pdf\Builder\PageBuilder;
use Pdf\Document;

Document::create()
    ->page(fn (PageBuilder $p) => $p
        ->heading(1, 'Hello world')
        ->paragraph('The layout engine wraps this text, breaks pages, and '
            . 'positions everything — you never move a cursor.'))
    ->save('hello.pdf');
```

You list what goes on the page; the library wraps the text, breaks pages and
repeats table headers for you. Type the closure parameter as `PageBuilder` and
your editor will complete every block it can add. The examples below leave the
type off for brevity.

## A `page()` is not one sheet

`page()` adds a run of content that shares one page setup — size, margins,
header, footer. The content flows onto as many sheets as it needs, so a
fifty-page report is usually a single `page()` call.

```php
Document::create()
    ->page(function ($p) use ($chapters) {
        foreach ($chapters as $chapter) {
            $p->heading(1, $chapter->title);
            $p->paragraph($chapter->body);
            $p->pageBreak();              // next chapter starts on a new sheet
        }
    })
    ->page(fn ($p) => $p->landscape()->heading(1, 'Appendix'))   // different setup
    ->save('report.pdf');
```

Call `page()` again only when the setup changes; use `pageBreak()` to start a
new sheet within the same run.

## Output

End the chain with one of:

| call | result |
|---|---|
| `->save('out.pdf')` | write to a file |
| `->toString()` | return the PDF as a string |
| `->output()->inline('doc.pdf')` | send to the browser to view (`Content-Disposition: inline`) |
| `->output()->download('doc.pdf')` | send to the browser as a download |

`inline()` and `download()` call `header()` and `echo` directly. Inside a
framework, return the bytes through its own response instead — in Laravel:

```php
return response($document->toString(), 200, [
    'Content-Type' => 'application/pdf',
    'Content-Disposition' => 'inline; filename="invoice.pdf"',
]);
```

## Styling

`heading()`, `paragraph()` and `html()` take style overrides by name; anything
left out is inherited from the parent.

```php
use Pdf\Color\Color;

$p->paragraph('Warning', bold: true, color: Color::fromHex('#b41e1e'), fontSizePt: 14);
```

The names are the fields of `StylePatch` — a sparse set of overrides. Every
block also accepts one as an object, which is the way to reuse a style or to
style a block that has no named form (a list, a container, a table cell):

```php
use Pdf\Style\StylePatch;

$warning = new StylePatch(bold: true, color: Color::fromHex('#b41e1e'), spaceAfterPt: 12);

$p->paragraph('Check the totals.', $warning);
$p->bulletList(['Row 4', 'Row 9'], $warning);
```

Document-wide defaults: `->baseStyle(Style)`. Per-node-type rules:
`->stylesheet((new Stylesheet())->heading(1, $patch)->paragraph($patch))`.

## Units

One rule covers the whole API:

- **A bare number is in millimetres** — `margin(20)`, `spacer(5)`, an image
  width, `place()` coordinates. Most of these take a `Unit` argument, and
  `$p->units(Unit::In)` changes the unit `place()` uses.
- **Anything named `…Pt` is in points** (1/72 inch) — `fontSizePt`,
  `spaceAfterPt`, `gutterPt`. So are the values inside an `Edges` (padding,
  `margins()`) and a `ColumnWidth::fixed()`.

## Next

- [Cookbook](cookbook.md) — task-oriented recipes
- [Reference](reference.md) — every method, node and option
- [FPDF vs. declarative](fpdf-vs-declarative.md) — the 7 FPDF tutorials, side by side
- [Architecture](architecture.md) — the pipeline, and how to build the node
  tree directly instead of through the builder
