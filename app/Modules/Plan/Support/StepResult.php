<?php

namespace App\Modules\Plan\Support;

/** What a step handler collected. */
final class StepResult
{
    /**
     * @param  list<array{key:string, data:array}>  $rows  key identifies the row across refreshes
     * @param  ?string  $needs  what is missing before the step can collect anything
     * @param  ?string  $notice  something the team should know about the rows
     * @param  array  $extra  more values for the step's screen
     */
    public function __construct(
        public readonly array $rows = [],
        public readonly ?string $needs = null,
        public readonly ?string $notice = null,
        public readonly array $extra = [],
    ) {}

    public static function needs(string $what): self
    {
        return new self(needs: $what);
    }
}
