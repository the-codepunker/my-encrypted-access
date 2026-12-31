<?php

declare(strict_types=1);

namespace Codepunker\Cli;

use PhpSchool\CliMenu\CliMenu;
use PhpSchool\CliMenu\Frame;
use PhpSchool\CliMenu\MenuItem\MenuItemInterface;
use PhpSchool\CliMenu\MenuItem\SplitItem;
use PhpSchool\CliMenu\MenuStyle;
use PhpSchool\CliMenu\Style\DefaultStyle;
use PhpSchool\CliMenu\Style\ItemStyle;
use PhpSchool\CliMenu\Util\StringUtil;
use PhpSchool\Terminal\Terminal;

/**
 * CliMenu subclass that renders a thin 1-cell rounded hairline border (╭─╮ │ ╰─╯)
 * instead of CliMenu's solid background block border.
 */
class ThinFrameMenu extends CliMenu
{
    private string $borderAnsi;

    /**
     * @param list<MenuItemInterface> $items
     */
    public function __construct(
        ?string $title,
        array $items,
        ?Terminal $terminal = null,
        ?MenuStyle $style = null,
        string $borderAnsi = "\033[36m"
    ) {
        parent::__construct($title, $items, $terminal, $style);
        $this->borderAnsi = $borderAnsi;
    }

    public static function fromMenu(CliMenu $source, string $borderAnsi = "\033[36m"): self
    {
        $items = array_values($source->getItems());
        $instance = new self(
            $source->getTitle(),
            $items,
            $source->getTerminal(),
            $source->getStyle(),
            $borderAnsi
        );

        $mappings = $source->getCustomControlMappings();
        if ($mappings !== []) {
            $instance->addCustomControlMappings($mappings);
        }

        return $instance;
    }

    /**
     * Creates a non-selectable centered banner item that preserves ANSI sequences
     * (such as blinking underscore) while computing visible width accurately.
     *
     * @param list<string> $styledLines
     */
    public static function centeredBannerItem(array $styledLines): MenuItemInterface
    {
        return new class ($styledLines) implements MenuItemInterface {
            /** @var list<string> */
            private array $lines;
            private DefaultStyle $style;

            /** @param list<string> $lines */
            public function __construct(array $lines)
            {
                $this->lines = $lines;
                $this->style = new DefaultStyle();
            }

            public function getRows(MenuStyle $style, bool $selected = false): array
            {
                $contentWidth = $style->getContentWidth();
                $rows = [];

                foreach ($this->lines as $line) {
                    $visible = mb_strwidth(StringUtil::stripAnsiEscapeSequence($line));
                    $leftPad = max(0, (int) floor(($contentWidth - $visible) / 2));
                    $rows[] = str_repeat(' ', $leftPad) . $line;
                }

                return $rows;
            }

            public function getText(): string
            {
                return implode("\n", $this->lines);
            }

            public function canSelect(): bool
            {
                return false;
            }

            public function getSelectAction(): ?callable
            {
                return null;
            }

            public function showsItemExtra(): bool
            {
                return false;
            }

            public function showItemExtra(): void
            {
            }

            public function hideItemExtra(): void
            {
            }

            public function getStyle(): ItemStyle
            {
                return $this->style;
            }

            public function setStyle(DefaultStyle $style): void
            {
                $this->style = $style;
            }
        };
    }

    /**
     * Creates a non-selectable single-line item preserving inline ANSI styles
     * without CliMenu's wordwrap miscounting escape sequences.
     */
    public static function styledStaticItem(string $styledLine): MenuItemInterface
    {
        return new class ($styledLine) implements MenuItemInterface {
            private string $line;
            private DefaultStyle $style;

            public function __construct(string $line)
            {
                $this->line = $line;
                $this->style = new DefaultStyle();
            }

            public function getRows(MenuStyle $style, bool $selected = false): array
            {
                return [$this->line];
            }

            public function getText(): string
            {
                return $this->line;
            }

            public function canSelect(): bool
            {
                return false;
            }

            public function getSelectAction(): ?callable
            {
                return null;
            }

            public function showsItemExtra(): bool
            {
                return false;
            }

            public function showItemExtra(): void
            {
            }

            public function hideItemExtra(): void
            {
            }

            public function getStyle(): ItemStyle
            {
                return $this->style;
            }

            public function setStyle(DefaultStyle $style): void
            {
                $this->style = $style;
            }
        };
    }

    protected function draw(): void
    {
        $innerWidth = $this->style->getWidth();
        $termWidth = $this->terminal->getWidth();
        $margin = max(0, (int) floor(($termWidth - ($innerWidth + 2)) / 2));
        $marginStr = str_repeat(' ', $margin);
        $border = $this->borderAnsi;
        $reset = $this->style->getColoursResetCode();
        $coloursSet = $this->style->getColoursSetCode();

        $frame = new Frame();
        $frame->newLine(1);

        $frame->addRows([
            sprintf("%s%s╭%s╮%s\n", $marginStr, $border, str_repeat('─', $innerWidth), $reset),
        ]);

        $padTB = $this->style->getPaddingTopBottom();
        if ($padTB > 0) {
            $emptyRow = sprintf("%s%s│%s%s%s%s%s│%s\n", $marginStr, $border, $reset, $coloursSet, str_repeat(' ', $innerWidth), $reset, $border, $reset);
            $frame->addRows(array_fill(0, $padTB, $emptyRow));
        }

        foreach ($this->items as $index => $item) {
            $frame->addRows($this->drawFramedItem($item, $index === $this->selectedItem, $marginStr));
        }

        if ($padTB > 0) {
            $emptyRow = sprintf("%s%s│%s%s%s%s%s│%s\n", $marginStr, $border, $reset, $coloursSet, str_repeat(' ', $innerWidth), $reset, $border, $reset);
            $frame->addRows(array_fill(0, $padTB, $emptyRow));
        }

        $frame->addRows([
            sprintf("%s%s╰%s╯%s\n", $marginStr, $border, str_repeat('─', $innerWidth), $reset),
        ]);

        $frame->newLine(1);

        $this->terminal->moveCursorToTop();
        foreach ($frame->getRows() as $row) {
            if ($row === "\n") {
                $this->terminal->clearLine();
            }
            $this->terminal->write($row);
        }
        $this->terminal->clearDown();
    }

    /**
     * @return list<string>
     */
    private function drawFramedItem(MenuItemInterface $item, bool $selected, string $marginStr): array
    {
        $rows = $item->getRows($this->style, $selected);
        if ($item instanceof SplitItem) {
            $selected = false;
        }

        $border = $this->borderAnsi;
        $reset = $this->style->getColoursResetCode();
        $coloursSet = $this->style->getColoursSetCode();
        $invertedSet = $selected ? $this->style->getInvertedColoursSetCode() : '';
        $invertedUnset = $selected ? $this->style->getInvertedColoursUnsetCode() : '';
        $padLR = str_repeat(' ', $this->style->getPaddingLeftRight());

        return array_map(function (string $row) use ($marginStr, $border, $reset, $coloursSet, $invertedSet, $invertedUnset, $padLR): string {
            $visibleWidth = mb_strwidth(StringUtil::stripAnsiEscapeSequence($row));
            $rightPad = str_repeat(' ', $this->style->getRightHandPadding($visibleWidth));

            return sprintf(
                "%s%s│%s%s%s%s%s%s%s%s%s│%s\n",
                $marginStr,
                $border,
                $reset,
                $coloursSet,
                $invertedSet,
                $padLR,
                $row,
                $rightPad,
                $invertedUnset,
                $reset,
                $border,
                $reset
            );
        }, $rows);
    }
}
