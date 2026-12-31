<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Worklist\AiWriter;
use App\Modules\Plan\Worklist\LivePages;
use App\Modules\Plan\Worklist\PlanPages;
use App\Modules\Plan\Worklist\Worklist;
use App\Modules\Projects\Models\Project;

/** What Meta Titles and Meta Descriptions share: the text now, a better one, and a check that it is live. */
abstract class MetaTextHandler extends Worklist
{
    protected const FIELD = '';   // the row's field, and the page column / live fact it is held against

    protected const COLUMN = '';

    protected const NOUN = '';

    protected const MIN = 0;

    protected const MAX = 0;

    protected const HARD_MAX = 0; // longer than this is certain to be cut off

    public function __construct(protected PlanPages $pages, protected LivePages $site, protected AiWriter $ai) {}

    /** A usable text without the AI. */
    abstract protected function draft(array $page, Project $project, string $brand): string;

    abstract protected function askFor(): string;

    public function screen(Project $project): array
    {
        return ['groups' => ['write' => 'Needs a new '.static::NOUN, 'same' => 'Good as it is'], 'open' => true, 'ai' => 'Write with AI', 'live' => 'Check live site'];
    }

    protected function build(Project $project, ProjectStep $step, array $items, array $live): array
    {
        $brand = $this->brand($project);
        $pages = $this->pages->all($project);
        $now = $pages->map(function ($p) use ($live) {
            $seen = $live[$p['path']] ?? null;

            return trim((string) ($seen && $seen['answered'] ? $seen[static::FIELD] : $p['page']?->{static::COLUMN}));
        });
        $drafts = [];
        $rows = $pages->map(function ($p, $path) use ($now, $items, $project, $brand, $live, &$drafts) {
            $current = $now[$path];
            $wrong = $this->faults($current, $p['primary']);
            $twin = $current !== '' ? $now->filter(fn ($t, $other) => $other !== $path && mb_strtolower($t) === mb_strtolower($current))->keys()->first() : null;
            if ($twin) {
                $wrong[] = "{$twin} has the same ".static::NOUN.'.';
            }
            $good = $wrong === [] || ($p['action'] === 'keep' && $current !== '' && ! $twin); // on page 1 already: leave it
            // Only the keyword is missing: someone wrote this text on purpose, so a machine-made one does not replace it.
            $fair = ! $good && ! $twin && mb_strlen($current) >= static::MIN && mb_strlen($current) <= static::MAX;
            $suggested = $good || $fair ? $current : $this->draft($p, $project, $brand);
            if (! $good && ! $fair && $suggested !== '') {
                $suggested = isset($drafts[$suggested]) ? '' : $suggested; // the same sentence stands on several pages
                $drafts[$suggested] = true;
            }
            $value = self::value($items, $path, static::FIELD, $suggested);
            $chosen = isset($items[$path]['values'][static::FIELD]) && empty($items[$path]['auto']);
            $done = $current !== '' && $value === $current && ($good || $chosen);
            $checks = $current === '' ? [self::check($p['exists'] ? false : null, $p['exists'] ? 'The page has no '.static::NOUN.'.' : 'The page is not written yet.')]
                : array_map(fn ($t) => self::check($good ? null : false, $t), $wrong);
            if ($good) {
                array_unshift($checks, self::check(true, $wrong ? 'Already on Google’s page 1: best left alone.' : 'Live, the right length, and it mentions the main keyword.'));
            } elseif ($done) {
                array_unshift($checks, self::check(null, 'You kept the text that is live now.'));
            } elseif ($fair && $value === $current) {
                $checks[] = self::check(null, 'It reads as a real '.static::NOUN.', so it stays until you write a better one. Happy with it? Press Mark done.');
            } elseif ($value === '') {
                $checks[] = self::check(null, 'No good suggestion from the page itself. Write it with AI, or type your own.');
            }
            if ($chosen && $value !== '' && $value !== $current && ! PlanPages::mentions($value, $p['primary'])) {
                $checks[] = self::check(null, "Your new text does not mention “{$p['primary']}”. That is your choice.");
            }
            if (($live[$path]['answered'] ?? true) === false) {
                $checks[] = self::check(null, 'The site did not answer the last live check.');
            }

            return ['id' => $path, 'group' => $good ? 'same' : 'write', 'title' => $p['primary'], 'sub' => $path, 'path' => $p['exists'] ? $path : null, 'volume' => $p['volume'],
                'status' => $done ? 'ok' : 'todo', 'checks' => $checks, 'exists' => $p['exists'], 'checked' => $live[$path]['at'] ?? null, 'fault' => $value === $current || $value === $suggested && $value === '' ? null : $this->fatal($value, $chosen ? null : $p['primary']),
                'fields' => [['key' => static::FIELD, 'label' => ucfirst(static::NOUN), 'type' => static::MAX > 100 ? 'text' : 'line', 'current' => $current, 'suggested' => $suggested, 'value' => $value,
                    'min' => static::MIN, 'max' => static::MAX, 'keyword' => $p['primary']]]];
        })->values()->all();

        return $rows;
    }

    /** @return list<string> */
    private function faults(string $text, string $keyword): array
    {
        $n = mb_strlen($text);

        return $text === '' ? ['There is none.'] : array_values(array_filter([
            PlanPages::mentions($text, $keyword) ? null : "It does not mention “{$keyword}”.",
            $n > static::MAX ? "It is {$n} characters, so Google cuts it off (aim for ".static::MIN.'–'.static::MAX.').' : null,
            $n < static::MIN ? "It is only {$n} characters (aim for ".static::MIN.'–'.static::MAX.').' : null,
        ]));
    }

    /** Why a new text cannot be approved, or null. */
    private function fatal(string $text, ?string $keyword): ?string
    {
        return match (true) {
            $text === '' => 'is empty',
            mb_strlen($text) > static::HARD_MAX => 'is '.mb_strlen($text).' characters (at most '.static::HARD_MAX.')',
            $keyword !== null && ! PlanPages::mentions($text, $keyword) => "does not mention “{$keyword}”",
            default => null,
        };
    }

    protected function blockers(array $rows): array
    {
        $open = collect($rows)->where('status', '!=', 'skip');
        $out = $open->whereNotNull('fault')->map(fn ($r) => "The new ".static::NOUN." for {$r['sub']} {$r['fault']}. Change it, or mark it Not needed.");
        $twins = $open->groupBy(fn ($r) => mb_strtolower($r['fields'][0]['value']))->filter(fn ($g, $text) => $text !== '' && $g->count() > 1 && $g->contains('status', 'todo'))
            ->map(fn ($g) => $g->pluck('sub')->implode(' and ').' have the same '.static::NOUN.'.');

        return $out->concat($twins)->values()->all();
    }

    public function look(Project $project, array $rows): array
    {
        $rows = array_filter($rows, fn ($r) => $r['path'] !== null);
        $pages = $this->pages->all($project)->only(array_column($rows, 'id'))->map(fn ($p) => ['url' => $p['url'], 'keyword' => $p['primary']])->all();

        return array_map(fn ($f) => array_intersect_key($f, array_flip(['at', 'answered', 'status', static::FIELD])), $this->site->read($project, $pages));
    }

    public function write(Project $project, array $rows): array
    {
        $pages = $this->pages->all($project)->only(array_column($rows, 'id'));
        $brand = $this->brand($project);
        $list = $pages->values()->map(fn ($p, $i) => ['n' => $i + 1, 'address' => $p['path'], 'main_keyword' => $p['primary'],
            'other_keywords' => array_slice(array_values(array_diff(array_column($p['keywords'], 'keyword'), [$p['primary']])), 0, 5),
            'title_now' => $p['page']?->title, 'description_now' => $p['page']?->meta_description, 'heading' => $p['page']?->h1[0] ?? null,
            'page_text' => mb_substr(trim((string) $p['page']?->body_text), 0, 900)]);
        $answer = $this->ai->json($project, static::FIELD === 'title' ? 'meta_titles' : 'meta_descriptions', AiWriter::voice($project).' '.$this->askFor()." The brand is “{$brand}”. "
            .'Answer as {"items":[{"n":1,"text":"..."}]}, one item for every page.', json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $out = [];
        foreach ($answer['items'] ?? [] as $item) {
            $page = $pages->values()->get((int) ($item['n'] ?? 0) - 1);
            $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($item['text'] ?? ''))));
            if ($page && $this->fatal($text, $page['primary']) === null) { // a faulty one keeps the suggestion that was there
                $out[$page['path']] = [static::FIELD => $text];
            }
        }

        return $out;
    }

    /** The name the site ends its titles with ("… | Lucy & Sam"), or the project's name. */
    protected function brand(Project $project): string
    {
        $ends = self::crawl($project)?->pages()->where('status_code', 200)->whereNotNull('title')->limit(300)->pluck('title')
            ->map(fn ($t) => preg_match('/.\s[|–—-]\s+([^|–—]{2,40})$/u', $t, $m) ? trim($m[1]) : null)->filter()->countBy()->sortDesc();

        return $ends && $ends->isNotEmpty() && $ends->first() >= 3 ? (string) $ends->keys()->first() : $project->name;
    }

    public static function headline(string $keyword): string
    {
        $small = ['a', 'an', 'and', 'at', 'for', 'from', 'in', 'of', 'on', 'or', 'the', 'to', 'with', 'vs'];
        $words = explode(' ', trim($keyword));

        return implode(' ', array_map(fn ($w, $i) => match (true) {
            in_array($w, ['uk', 'usa', 'uae', 'gots', 'diy', 'seo'], true) => mb_strtoupper($w),
            $i > 0 && in_array($w, $small, true) => $w,
            default => mb_strtoupper(mb_substr($w, 0, 1)).mb_substr($w, 1),
        }, $words, array_keys($words)));
    }
}
