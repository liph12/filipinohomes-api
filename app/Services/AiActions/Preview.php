<?php

namespace App\Services\AiActions;

/**
 * What the confirm page shows for a change Claude prepared: rendered from live data when the page asks, never from
 * Claude's own words. What will happen, the record it is about, each thing that changes (before and after), what
 * follows from it ("38 listings leave the site"), and the one button's label. `blocked` says why it cannot be
 * confirmed right now (the page shows it and disables the button).
 */
final class Preview
{
    /**
     * @param  array{type: string, label: string, link: string|null}  $record
     * @param  list<array{label: string, before: string|null, after: string|null}>  $changes
     * @param  list<string>  $consequences
     */
    public function __construct(
        public readonly string $summary,
        public readonly array $record,
        public readonly array $changes,
        public readonly array $consequences,
        public readonly string $confirmLabel,
        public readonly ?string $blocked = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'summary' => $this->summary,
            'record' => $this->record,
            'changes' => $this->changes,
            'consequences' => $this->consequences,
            'confirm_label' => $this->confirmLabel,
            'blocked' => $this->blocked,
        ];
    }
}
