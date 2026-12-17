<?php

declare(strict_types=1);

namespace Pdf\Node\Placement;

use Pdf\Color\Color;
use Pdf\Node\Placement;

/**
 * A set of placements drawn into a field's appearance instead of the page, so
 * a script can show or hide them as one unit — an alternate rendering of the
 * area. The field is a read-only button named `name`.
 *
 * The nested placements use page coordinates and are clipped to the layer's
 * own rectangle. They may not include form fields or further layers, and any
 * link inside is drawn but not clickable.
 */
final readonly class Layer implements PlacementContent
{
    /** @var list<Placement> */
    public array $placements;

    /** @param iterable<Placement> $placements */
    public function __construct(
        public string $name,
        iterable $placements,
        public bool $visible = false,
        public ?Color $background = new Color(255, 255, 255),
    ) {
        $this->placements = is_array($placements) ? array_values($placements) : iterator_to_array($placements, false);
    }
}
