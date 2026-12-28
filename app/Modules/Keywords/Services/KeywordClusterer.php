<?php

namespace App\Modules\Keywords\Services;

use App\Modules\Keywords\Models\RankCheck;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Collection;

/**
 * Plan step 4: group keywords that Google treats as the same search. Two keywords belong together when
 * their top 10 results share at least MIN_SHARED pages (the method of the SERP-overlap clustering tools).
 * Biggest keyword first: it heads a cluster and takes every free keyword that overlaps it enough, so each
 * cluster is named after its biggest search. Keywords with no Google results yet stay on their own.
 */
class KeywordClusterer
{
    public const MIN_SHARED = 3;

    /** @return array<int,string> keyword id => cluster name */
    public function cluster(Project $project): array
    {
        $keywords = $project->keywords()->targeting()->get()->sortByDesc(fn ($k) => [$k->volume ?? -1, -$k->id])->values();
        $urls = $this->topUrls($keywords->pluck('id'));

        $out = [];
        foreach ($keywords as $head) {
            if (isset($out[$head->id])) {
                continue;
            }
            $out[$head->id] = $head->keyword;
            $mine = $urls->get($head->id, []);
            if ($mine === []) {
                continue;
            }
            foreach ($keywords as $other) {
                if (! isset($out[$other->id]) && count(array_intersect($mine, $urls->get($other->id, []))) >= self::MIN_SHARED) {
                    $out[$other->id] = $head->keyword;
                }
            }
        }

        return $out;
    }

    /** @return Collection<int, list<string>> keyword id => its latest top-10 URLs, without tags or trailing slashes */
    public function topUrls(Collection $ids): Collection
    {
        return RankCheck::whereIn('keyword_id', $ids)->whereNotNull('top_results')->orderByDesc('checked_on')
            ->get(['keyword_id', 'top_results'])->unique('keyword_id')
            ->mapWithKeys(fn ($c) => [$c->keyword_id => array_values(array_unique(array_map(
                fn ($r) => rtrim(preg_replace('#^https?://(www\.)?#', '', \App\Modules\Keywords\Ranks\RankService::cleanUrl($r['url']) ?? ''), '/'),
                $c->top_results)))]);
    }
}
