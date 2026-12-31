<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Worklist\AiWriter;
use App\Modules\Plan\Worklist\PlanPages;
use App\Modules\Plan\Worklist\Worklist;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GscQuery;
use Illuminate\Support\Collection;

/** Content Brief: what to write on the pages that are new, thin, or never really talk about their keyword. */
class ContentBriefHandler extends Worklist
{
    /** Words of its own text a page should have, by kind. */
    private const GOAL = ['article' => 900, 'category' => 250, 'home' => 250, 'page' => 300, 'product' => 150];

    private const QUESTION = '/^(what|why|how|when|where|who|which|can|does|do|is|are|should|will)\b/';

    public function __construct(private PlanPages $pages, private AiWriter $ai) {}

    public function screen(Project $project): array
    {
        return ['intro' => 'A brief for every page that has to be written or needs more text. Each starts from your keywords and the questions people search; the AI can turn it into a full outline. Give it to your writer, and mark it done when the page is live.',
            'groups' => ['new' => 'New page', 'thin' => 'Too little text', 'off' => 'Keyword missing in the text'], 'open' => false, 'ai' => 'Write with AI'];
    }

    protected function build(Project $project, ProjectStep $step, array $items, array $live): array
    {
        $pages = $this->pages->all($project);

        return $pages->map(function ($p, $path) use ($project, $pages, $items) {
            $goal = self::GOAL[$p['type']] ?? 300;
            $text = (string) $p['page']?->body_text;
            $words = count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
            $headings = implode(' . ', array_column(array_filter($p['page']?->headings ?? [], fn ($h) => $h['level'] > 1), 'text'));
            [$group, $why] = match (true) {
                ! $p['exists'] => ['new', 'This page is not written yet.'],
                ! $p['page'], $p['action'] === 'keep' => [null, null],
                $words < $goal => ['thin', "The page has about {$words} words of its own; aim for {$goal} or more."],
                ! PlanPages::mentions($text, $p['primary']) => ['off', "The text never mentions “{$p['primary']}”."],
                ! PlanPages::mentions($headings, $p['primary']) && $p['type'] !== 'product' => ['off', "No subheading is about “{$p['primary']}”."],
                default => [null, null],
            };
            $suggested = $group ? $this->outline($project, $p, $pages, $goal) : '';

            return $group === null ? null : ['id' => $path, 'group' => $group, 'title' => $p['primary'], 'sub' => $path, 'path' => $p['exists'] ? $path : null, 'volume' => $p['volume'], 'status' => 'todo',
                'checks' => [self::check($group === 'new' ? null : false, $why)],
                'fields' => [['key' => 'brief', 'label' => 'Brief', 'type' => 'long', 'suggested' => $suggested, 'value' => self::value($items, $path, 'brief', $suggested)]]];
        })->filter()->values()->all();
    }

    private function outline(Project $project, array $p, Collection $pages, int $goal): string
    {
        $support = array_slice(array_values(array_diff(array_column($p['keywords'], 'keyword'), [$p['primary']])), 0, 12);
        $words = KeywordSitemap::words($p['primary']);
        $asked = GscQuery::where('project_id', $project->id)->where('query', 'like', '%'.addcslashes(explode(' ', $p['primary'])[0], '%_\\').'%')->orderByDesc('impressions')->limit(200)->pluck('query')
            ->concat($support)->filter(fn ($q) => preg_match(self::QUESTION, $q) && array_intersect($words, KeywordSitemap::words($q)))->unique()->take(6);
        $near = $pages->filter(fn ($o) => $o['path'] !== $p['path'] && $o['exists'] && array_intersect($words, KeywordSitemap::words($o['primary'])))
            ->sortByDesc(fn ($o) => count(array_intersect($words, KeywordSitemap::words($o['primary']))))->take(4);
        $name = MetaTextHandler::headline($p['primary']);
        $kind = ['article' => 'Guide or blog post', 'category' => 'Collection page: short intro above the products, the rest below them', 'product' => 'Product page', 'home' => 'Home page'][$p['type']] ?? 'Information page';

        $lines = ["PAGE: {$p['path']}", "TYPE: {$kind}", "MAIN KEYWORD: {$p['primary']}".($p['volume'] ? ' ('.number_format($p['volume']).' searches a month with its supporting keywords)' : ''),
            'SUPPORTING KEYWORDS: '.($support ? implode(', ', $support) : 'none'), "LENGTH: {$goal} words or more", '', "H1: {$name}", 'Opening: say what the page offers and use the main keyword in the first two sentences.', ''];
        foreach (array_slice($support, 0, 4) as $k) {
            if (! preg_match(self::QUESTION, $k)) {
                $lines[] = 'H2: '.MetaTextHandler::headline($k);
            }
        }
        foreach ($asked as $q) {
            $lines[] = 'H2 (question): '.mb_strtoupper(mb_substr($q, 0, 1)).mb_substr($q, 1).'?';
        }
        if ($near->isNotEmpty()) {
            array_push($lines, '', 'LINK TO:', ...$near->map(fn ($o) => "- {$o['path']} (“{$o['primary']}”)")->values()->all());
        }

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    public function write(Project $project, array $rows): array
    {
        $out = [];
        $pages = $this->pages->all($project);
        foreach (array_slice($rows, 0, 2) as $row) { // long answers: the screen sends these two at a time
            $p = $pages->get($row['id']);
            $answer = $this->ai->json($project, 'content_brief', AiWriter::voice($project).' You are an SEO editor. Improve the brief for a copywriter: keep the page address, the keywords and the links given, and do not add other links. '
                .'Give the H1, a one-line opening, 4 to 7 H2s in a sensible order with one or two sentences on what each must cover, and up to 5 questions to answer. Mark every fact the writer must get from the business as [ask]. '
                .'Plain text with line breaks, no Markdown symbols. Answer as {"brief":"..."}.',
                json_encode(['brief' => $row['fields'][0]['value'], 'page_text_now' => mb_substr((string) $p['page']?->body_text, 0, 2500)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 3000);
            $text = trim((string) ($answer['brief'] ?? ''));
            if (mb_strlen($text) > 100) {
                $out[$row['id']] = ['brief' => mb_substr($text, 0, 10000)];
            }
        }

        return $out;
    }
}
