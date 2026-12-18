<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

/**
 * Tracks bracket nesting for {@see SpanRenderer}: it hands out the opening tag for
 * each (), [] or {} character of a punctuation run, so an opener and its closer get
 * the same depth class. Strings and comments are other token kinds, so the brackets
 * inside them never reach it.
 *
 * All three kinds share one depth, as in editors. A closer that matches an opener
 * further down the stack closes it and every opener above it, which were never
 * closed; a closer with no opener of its kind open is unmatched. A count per kind
 * keeps that check constant-time, so the work stays linear in the input.
 *
 * @internal
 */
final class BracketPairs
{
    public const string CHARS = '()[]{}';

    private const array OPENER_OF = [')' => '(', ']' => '[', '}' => '{'];

    /** @var list<string> opening tag per level, index 0 for depth 1 */
    private readonly array $levelTags;

    private readonly string $unmatchedTag;

    /** @var list<string> the open brackets, innermost last */
    private array $stack = [];

    /** @var array<string, int> open bracket => how many of it are on the stack */
    private array $open = ['(' => 0, '[' => 0, '{' => 0];

    /** @var list<string>|null stack snapshot saved before entering removed diff lines */
    private ?array $savedStack = null;

    /** @var array<string, int>|null open-count snapshot saved before entering removed diff lines */
    private ?array $savedOpen = null;

    /**
     * @param string $extraClass a class every bracket keeps, such as the punctuation
     *                           class of a theme that styles punctuation; '' for none
     */
    public function __construct(string $classPrefix, int $levels, string $extraClass = '')
    {
        $lead = '<span class="' . ($extraClass !== '' ? $extraClass . ' ' : '') . $classPrefix . 'bracket-';
        $tags = [];
        for ($level = 1; $level <= $levels; $level++) {
            $tags[] = $lead . $level . '">';
        }
        $this->levelTags = $tags;
        $this->unmatchedTag = $lead . 'unmatched">';
    }

    public function reset(): void
    {
        $this->stack = [];
        $this->open = ['(' => 0, '[' => 0, '{' => 0];
        $this->savedStack = null;
        $this->savedOpen = null;
    }

    /**
     * Keep removed (`-`) diff lines from shifting the bracket depth of the added (`+`)
     * or context lines that follow them: snapshot before removed lines, restore after.
     */
    public function syncLine(bool $deleted): void
    {
        if ($deleted) {
            if ($this->savedStack === null) {
                $this->savedStack = $this->stack;
                $this->savedOpen = $this->open;
            }

            return;
        }
        if ($this->savedStack !== null && $this->savedOpen !== null) {
            $this->stack = $this->savedStack;
            $this->open = $this->savedOpen;
            $this->savedStack = null;
            $this->savedOpen = null;
        }
    }

    /** The opening tag for one bracket character, updating the nesting. */
    public function tag(string $bracket): string
    {
        $opener = self::OPENER_OF[$bracket] ?? null;
        if ($opener === null) {
            $tag = $this->levelTags[count($this->stack) % count($this->levelTags)];
            $this->stack[] = $bracket;
            $this->open[$bracket]++;

            return $tag;
        }
        if ($this->open[$opener] === 0) {
            return $this->unmatchedTag;
        }
        // Each opener is pushed once and popped once, so this loop is linear overall.
        while (($top = array_pop($this->stack)) !== $opener && $top !== null) {
            $this->open[$top]--;
        }
        $this->open[$opener]--;

        return $this->levelTags[count($this->stack) % count($this->levelTags)];
    }
}
