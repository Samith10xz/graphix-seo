<?php

namespace App\Modules\Plan\Support;

use App\Modules\Projects\Models\Project;

/** The client's own facts from the Client Brief step, used by later steps. */
final class ClientBrief
{
    /** key => [label, hint, long text?] */
    public const FIELDS = [
        'business_name' => ['Business name', 'Exactly as customers see it.', false],
        'services' => ['Services or products', 'One per line, most important first.', true],
        'areas' => ['Areas served', 'One town, city or country per line.', true],
        'customers' => ['Best customers', 'Who they are and what they need.', true],
        'goal' => ['Main goal', 'For example: more quote requests from Colombo.', false],
        'tone' => ['Tone of voice', 'For example: friendly and simple.', false],
        'avoid' => ['Claims or words to avoid', 'Anything the client must not say.', true],
        'phone' => ['Phone', 'The number on the Google Business Profile.', false],
        'address' => ['Address', 'Leave empty if customers never visit.', true],
        'profiles' => ['Social and profile links', 'One full link per line.', true],
    ];

    public const REQUIRED = ['business_name', 'services', 'goal'];

    /** @param array<string,string> $values */
    private function __construct(private array $values) {}

    public static function for(Project $project): self
    {
        $step = $project->steps()->where('key', 'client_brief')->first();

        return new self($step?->data['brief'] ?? []);
    }

    public function get(string $key): string
    {
        return trim((string) ($this->values[$key] ?? ''));
    }

    /** A one-per-line field as a list. @return list<string> */
    public function lines(string $key): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $this->get($key))))));
    }

    /** http(s) links only. @return list<string> */
    public function profiles(): array
    {
        return array_values(array_filter($this->lines('profiles'), fn ($u) => (bool) preg_match('#^https?://\S+$#i', $u)));
    }

    public function businessName(Project $project): string
    {
        return $this->get('business_name') ?: $project->name;
    }
}
