<?php
declare(strict_types=1);

/*
 * Converts the Markdown of a ChurchTools appointment description ("Beschreibung",
 * API field `information`) into an Excel rich text cell.
 *
 * The ChurchTools editor offers text, headings 1-3, bullet and numbered lists,
 * quotes and code blocks, plus inline bold, italic, strikethrough, code and links.
 * Excel cells have no block layout, so blocks become lines: headings are bold and
 * larger, list items get "•" or their number, quotes get "│ " and are italic,
 * code uses Consolas.
 * A cell can carry only one hyperlink, so links are written as "Text (URL)".
 */

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\AbstractStringContainer;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Font;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class CtMarkdownToRichText
{
    private const MONO_FONT = 'Consolas';
    /** Extra font size per heading level 1..3 (deeper levels get the last value) */
    private const HEADING_SIZE_DELTA = [1 => 4, 2 => 2, 3 => 1];

    private static ?MarkdownParser $parser = null;

    private RichText $richText;
    /** Text after every line break: indent of lists and quote marks */
    private string $linePrefix = '';
    private bool $hasFormatting = false;
    /** Format applied to all text of the current block (italic inside quotes) */
    private array $blockFormat = [];

    /**
     * @param Font        $baseFont  font of the cell; formatted runs start from a copy of it
     * @param string|null $argbColor text color of the row (rich text runs do not inherit
     *                               the cell's font color), null keeps the base font color
     */
    private function __construct(private Font $baseFont, private ?string $argbColor)
    {
        $this->richText = new RichText();
    }

    /**
     * Write $markdown into $coordinate. Without formatting the cell gets plain text
     * (like ctSetText()); otherwise rich text with wrapping enabled.
     */
    public static function writeCell(Worksheet $sheet, string $coordinate, ?string $markdown,
                                     ?string $argbColor = null): void
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", trim((string)$markdown));
        if ($markdown === '') {
            ctSetText($sheet, $coordinate, '');
            return;
        }
        $baseFont = $sheet->getParent()?->getDefaultStyle()->getFont() ?? new Font();
        $converter = new self($baseFont, $argbColor);
        $converter->renderBlockChildren(self::parser()->parse($markdown));

        $text = $converter->richText->getPlainText();
        if (!$converter->hasFormatting) {
            ctSetText($sheet, $coordinate, $text);
        } else {
            // Rich text is stored as an inline string, never as a formula
            $sheet->getCell($coordinate)->setValueExplicit($converter->richText, DataType::TYPE_INLINE);
        }
        if (str_contains($text, "\n")) {
            $sheet->getStyle($coordinate)->getAlignment()->setWrapText(true);
        }
    }

    private static function parser(): MarkdownParser
    {
        if (self::$parser === null) {
            $environment = new Environment([
                // Raw HTML is never interpreted, only shown as text (see HtmlBlock/HtmlInline)
                'html_input' => 'allow',
                'allow_unsafe_links' => true,
                'max_nesting_level' => 20,
            ]);
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new StrikethroughExtension());
            self::$parser = new MarkdownParser($environment);
        }
        return self::$parser;
    }

    // ---- blocks -------------------------------------------------------------

    private function renderBlockChildren(Node $parent): void
    {
        $first = true;
        foreach ($parent->children() as $block) {
            if (!$first) {
                $this->newline();
            }
            $first = false;
            $this->renderBlock($block);
        }
    }

    private function renderBlock(Node $block): void
    {
        if ($block instanceof Paragraph) {
            $this->renderInlineChildren($block, []);
        } elseif ($block instanceof Heading) {
            $delta = self::HEADING_SIZE_DELTA[min($block->getLevel(), 3)];
            $this->renderInlineChildren($block, ['bold' => true, 'sizeDelta' => $delta]);
        } elseif ($block instanceof ListBlock) {
            $this->renderList($block);
        } elseif ($block instanceof BlockQuote) {
            [$savedPrefix, $savedFormat] = [$this->linePrefix, $this->blockFormat];
            $this->linePrefix .= '│ ';
            $this->blockFormat = ['italic' => true] + $this->blockFormat;
            $this->append('│ ', []);
            $this->renderBlockChildren($block);
            [$this->linePrefix, $this->blockFormat] = [$savedPrefix, $savedFormat];
        } elseif ($block instanceof FencedCode || $block instanceof IndentedCode) {
            $this->appendMultiline(rtrim($block->getLiteral(), "\n"), ['mono' => true]);
        } elseif ($block instanceof ThematicBreak) {
            $this->append(str_repeat('─', 20), []);
        } elseif ($block instanceof HtmlBlock) {
            $this->appendMultiline(rtrim($block->getLiteral(), "\n"), []);
        } else {
            $this->renderBlockChildren($block);
        }
    }

    private function renderList(ListBlock $list): void
    {
        $data = $list->getListData();
        $number = $data->start ?? 1;
        $ordered = $data->type === ListBlock::TYPE_ORDERED;
        $first = true;
        foreach ($list->children() as $item) {
            if (!$item instanceof ListItem) {
                continue;
            }
            if (!$first) {
                $this->newline();
            }
            $first = false;
            $marker = $ordered
                ? $number++ . ($data->delimiter === ListBlock::DELIM_PAREN ? ') ' : '. ')
                : '• ';
            $this->append($marker, []);
            $saved = $this->linePrefix;
            $this->linePrefix .= str_repeat(' ', mb_strlen($marker) + 1);
            $this->renderBlockChildren($item);
            $this->linePrefix = $saved;
        }
    }

    // ---- inlines ------------------------------------------------------------

    /** @param array<string, mixed> $format */
    private function renderInlineChildren(Node $parent, array $format): void
    {
        foreach ($parent->children() as $inline) {
            $this->renderInline($inline, $format);
        }
    }

    /** @param array<string, mixed> $format */
    private function renderInline(Node $inline, array $format): void
    {
        if ($inline instanceof Newline) {
            $this->newline();
        } elseif ($inline instanceof Strong) {
            $this->renderInlineChildren($inline, ['bold' => true] + $format);
        } elseif ($inline instanceof Emphasis) {
            $this->renderInlineChildren($inline, ['italic' => true] + $format);
        } elseif ($inline instanceof Strikethrough) {
            $this->renderInlineChildren($inline, ['strike' => true] + $format);
        } elseif ($inline instanceof Code) {
            $this->append($inline->getLiteral(), ['mono' => true] + $format);
        } elseif ($inline instanceof Link || $inline instanceof Image) {
            $before = $this->richText->getPlainText();
            $this->renderInlineChildren($inline, ['underline' => true] + $format);
            $label = mb_substr($this->richText->getPlainText(), mb_strlen($before));
            $url = $inline->getUrl();
            $shownUrl = preg_replace('/^mailto:/i', '', $url);
            if ($url !== '' && trim($label) !== $shownUrl && trim($label) !== $url) {
                $this->append(' (' . $shownUrl . ')', $format);
            }
        } elseif ($inline instanceof HtmlInline) {
            if (preg_match('#^<br\s*/?>$#i', $inline->getLiteral()) === 1) {
                $this->newline();
            } else {
                $this->append($inline->getLiteral(), $format);
            }
        } elseif ($inline instanceof AbstractStringContainer) {
            $this->append($inline->getLiteral(), $format);
        } else {
            $this->renderInlineChildren($inline, $format);
        }
    }

    // ---- output -------------------------------------------------------------

    private function newline(): void
    {
        $this->append("\n" . $this->linePrefix, []);
    }

    /** @param array<string, mixed> $format */
    private function appendMultiline(string $text, array $format): void
    {
        foreach (explode("\n", $text) as $i => $line) {
            if ($i > 0) {
                $this->newline();
            }
            $this->append($line, $format);
        }
    }

    /** @param array<string, mixed> $format */
    private function append(string $text, array $format): void
    {
        if ($text === '') {
            return;
        }
        if (trim($text) !== '') {
            $format += $this->blockFormat;
        }
        if ($format === []) {
            // Plain text keeps the cell's own style (row color, background)
            $this->richText->createText($text);
            return;
        }
        $this->hasFormatting = true;
        $font = clone $this->baseFont;
        if ($this->argbColor !== null) {
            $font->setColor(new Color($this->argbColor));
        }
        $font->setBold(!empty($format['bold']))
            ->setItalic(!empty($format['italic']))
            ->setStrikethrough(!empty($format['strike']))
            ->setUnderline(!empty($format['underline']) ? Font::UNDERLINE_SINGLE : Font::UNDERLINE_NONE);
        if (!empty($format['mono'])) {
            $font->setName(self::MONO_FONT);
        }
        if (!empty($format['sizeDelta'])) {
            $font->setSize((float)$font->getSize() + $format['sizeDelta']);
        }
        $this->richText->createTextRun($text)->setFont($font);
    }
}
