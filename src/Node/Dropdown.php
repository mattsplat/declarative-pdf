<?php

declare(strict_types=1);

namespace Pdf\Node;

use Pdf\Interactive\Js;
use Pdf\Style\StylePatch;
use Pdf\Style\TextAlign;

/**
 * A combo box (`/FT /Ch` with the Combo flag): a drop-down list of choices,
 * optionally with a free-text entry field (`editable`).
 *
 * `options` are `value => label` pairs; a list of bare strings is used as both.
 *
 * `framed: false` drops the default grey border and fill, so whatever the page
 * draws behind the field shows through. A `border` or `background` in the patch
 * replaces the default either way.
 *
 * `change` is JavaScript ({@see Js}) run as soon as another option is picked.
 * A recipe such as {@see Js::showByValue()} supplies its own keystroke action
 * unless `keystroke` is given explicitly.
 */
final readonly class Dropdown implements FormField
{
    /** @var list<array{export: string, label: string}> */
    public array $options;

    /**
     * @param iterable<string, string>|iterable<int, string> $options
     */
    public function __construct(
        public string $name,
        iterable $options,
        public string $value = '',
        public ?string $label = null,
        public ?float $widthPt = null,
        public ?float $heightPt = null,
        public bool $editable = false,
        public bool $sort = false,
        public bool $required = false,
        public bool $readOnly = false,
        public ?string $tooltip = null,
        private StylePatch $patch = new StylePatch(),
        public TextAlign $align = TextAlign::Left,
        public bool $framed = true,
        public ?Js $change = null,
        public ?Js $keystroke = null,
    ) {
        $this->options = ChoiceOptions::normalise($options);
    }

    public function fieldName(): string
    {
        return $this->name;
    }

    public function fieldLabel(): ?string
    {
        return $this->label;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function patch(): StylePatch
    {
        return $this->patch;
    }
}
