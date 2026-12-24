<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Page;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Support\ClientBrief;
use App\Modules\Plan\Support\SiteData;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Collection;

/**
 * Ready-to-paste JSON-LD for the pages that miss it. Built only from the crawl and the Client
 * Brief: what neither knows (prices, dates, authors) is listed for the team, never made up.
 */
class SchemaMarkupHandler extends TableStepHandler
{
    private const MAX_PAGES = 80;

    /** Common types that already describe the business itself. */
    private const BUSINESS_TYPES = [
        'Organization', 'LocalBusiness', 'Corporation', 'OnlineBusiness', 'OnlineStore', 'Store', 'ProfessionalService', 'Restaurant',
        'FoodEstablishment', 'LodgingBusiness', 'Hotel', 'MedicalBusiness', 'Dentist', 'LegalService', 'FinancialService', 'RealEstateAgent',
        'TravelAgency', 'HomeAndConstructionBusiness', 'AutomotiveBusiness', 'HealthAndBeautyBusiness', 'EducationalOrganization', 'NGO', 'MovingCompany',
    ];

    public function __construct(private SiteData $site) {}

    public function intro(): string
    {
        return 'Code that tells Google what each page is. Paste it into the page\'s <head>, or into the SEO plugin. Fill in the missing details first, and only describe what visitors can see on the page.';
    }

    public function columns(): array
    {
        return [
            'url' => ['Page', 'url'],
            'types' => ['Adds', 'text'],
            'todo' => ['Missing details', 'long'],
            'code' => ['Code', 'code', ['edit' => true]],
        ];
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        $crawl = $this->site->crawl($project);
        if (! $crawl) {
            return StepResult::needs(SiteData::NO_CRAWL);
        }
        $brief = ClientBrief::for($project);
        $pages = $this->site->livePages($crawl)->orderBy('depth')->orderByDesc('inlinks')
            ->get(['id', 'url', 'url_hash', 'title', 'h1', 'meta_description', 'images', 'schema_types', 'ai_signals', 'inlinks'])
            ->reject(fn ($p) => SiteData::isUtility($p->url))->values();

        $home = $pages->first(fn ($p) => SiteData::isHome($p->url));
        $byHash = $pages->keyBy('url_hash');
        $rows = [];
        $left = 0;
        foreach ($pages as $page) {
            [$nodes, $todo] = $this->nodes($project, $brief, $page, $home, $byHash);
            if ($nodes === []) {
                continue;
            }
            if (count($rows) >= self::MAX_PAGES) {
                $left++;

                continue;
            }
            $types = array_map(fn ($n) => $n['@type'], $nodes);
            $rows[] = ['key' => $page->url, 'data' => [
                'url' => $page->url, 'types' => implode(', ', $types), 'main' => $types[0],
                'todo' => implode("\n", $todo) ?: 'Nothing. Check the text, then paste.',
                'code' => self::script($nodes),
            ]];
        }

        return new StepResult($rows, notice: match (true) {
            $rows === [] => 'Every page already has the schema this step can write.',
            $left > 0 => 'The first '.self::MAX_PAGES." pages are listed. {$left} more need code too.",
            $brief->get('business_name') === '' => 'Fill in the Client Brief, then press Refresh data, to add the business name, phone, address and areas.',
            default => null,
        });
    }

    /** @return array{0: list<array>, 1: list<string>} schema nodes the page lacks, details to fill in */
    private function nodes(Project $project, ClientBrief $brief, Page $page, ?Page $home, Collection $byHash): array
    {
        $has = $page->schema_types ?? [];
        $origin = rtrim($project->url, '/').'/';
        $name = SiteData::pageName($page);
        $image = collect($page->images ?? [])->pluck('src')->first(fn ($s) => preg_match('#^https?://\S+\.(jpe?g|png|webp|gif)#i', (string) $s) && ! preg_match('/logo|icon|avatar|placeholder/i', (string) $s));
        $business = ['@type' => $brief->get('address') !== '' ? 'LocalBusiness' : 'Organization', '@id' => $origin.'#business', 'name' => $brief->businessName($project)];
        $nodes = $todo = [];

        if (SiteData::isHome($page->url)) {
            if (! array_intersect($has, self::BUSINESS_TYPES)) {
                $nodes[] = array_filter($business + [
                    'url' => $origin, 'telephone' => $brief->get('phone'), 'address' => preg_replace('/\s*\R\s*/', ', ', $brief->get('address')),
                    'areaServed' => $brief->lines('areas'), 'sameAs' => $brief->profiles(),
                ]);
                $todo[] = 'Logo address ("logo")';
                foreach (['phone' => 'Phone', 'profiles' => 'Social and profile links'] as $field => $label) {
                    if ($brief->get($field) === '') {
                        $todo[] = $label.' (from the Client Brief)';
                    }
                }
            }
            if (! in_array('WebSite', $has, true)) {
                $nodes[] = ['@type' => 'WebSite', '@id' => $origin.'#website', 'url' => $origin, 'name' => $brief->businessName($project), 'publisher' => ['@id' => $origin.'#business']];
            }

            return [$nodes, $todo];
        }

        $kind = self::kind($page);
        if ($name !== '' && $kind === 'Article' && ! array_intersect($has, ['Article', 'BlogPosting', 'NewsArticle'])) {
            $nodes[] = array_filter(['@type' => 'Article', 'headline' => mb_substr($name, 0, 110), 'description' => $page->meta_description,
                'image' => $image, 'mainEntityOfPage' => $page->url, 'publisher' => $business]);
            array_push($todo, 'Date published ("datePublished")', 'Author name ("author")');
        } elseif ($name !== '' && $kind === 'Product' && ! array_intersect($has, ['Product', 'ProductGroup'])) {
            $nodes[] = array_filter(['@type' => 'Product', 'name' => $name, 'description' => $page->meta_description, 'image' => $image, 'url' => $page->url]);
            $todo[] = 'Price, currency and stock ("offers"). Google shows product results only with these or real reviews.';
        } elseif ($name !== '' && $kind === 'Service' && ! in_array('Service', $has, true)) {
            $nodes[] = array_filter(['@type' => 'Service', 'name' => $name, 'description' => $page->meta_description, 'url' => $page->url,
                'provider' => $business, 'areaServed' => $brief->lines('areas')]);
        }
        if (in_array($kind, ['Article', 'Product'], true) && $nodes && ! $image) {
            $todo[] = 'Main image ("image")';
        }

        if (! in_array('BreadcrumbList', $has, true)) {
            $crumbs = $this->crumbs($page, $home, $byHash);
            if (count($crumbs) >= 3) { // Home > Page says nothing new
                $nodes[] = ['@type' => 'BreadcrumbList', 'itemListElement' => $crumbs];
            }
        }

        return [$nodes, $todo];
    }

    /** What the page is about, from its address. Null when that is not clear. */
    public static function kind(Page $page): ?string
    {
        $path = strtolower((string) parse_url($page->url, PHP_URL_PATH));

        return match (true) {
            (bool) preg_match('#/(blog|blogs|news|articles?|guides?|insights)/.*[^/]#', $path) => 'Article',
            (bool) preg_match('#/(products?|shop|store)/.*[^/]#', $path) => 'Product',
            (bool) preg_match('#/services?/.*[^/]#', $path), (bool) preg_match('#/[^/]*-services?/?$#', $path) => 'Service',
            default => null,
        };
    }

    /** Home, each parent folder that is a real page, then the page. */
    private function crumbs(Page $page, ?Page $home, Collection $byHash): array
    {
        if (! $home) {
            return [];
        }
        $items = [['name' => 'Home', 'item' => $home->url]];
        $base = preg_replace('#^(https?://[^/]+).*$#i', '$1', $page->url);
        $path = '';
        foreach (array_filter(explode('/', (string) parse_url($page->url, PHP_URL_PATH)), fn ($s) => $s !== '') as $segment) {
            $path .= '/'.$segment;
            $p = $byHash->get(Page::hashUrl($base.$path));
            if ($p && SiteData::pageName($p) !== '') {
                $items[] = ['name' => SiteData::pageName($p), 'item' => $p->url];
            }
        }

        return array_map(fn ($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1] + $c, $items, array_keys($items));
    }

    private static function script(array $nodes): string
    {
        $json = count($nodes) === 1 ? ['@context' => 'https://schema.org'] + $nodes[0] : ['@context' => 'https://schema.org', '@graph' => $nodes];

        // HEX_TAG: page text such as "</script>" must not end the code early.
        return "<script type=\"application/ld+json\">\n"
            .json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE)."\n</script>";
    }

    public function cleanEdit(Project $project, string $column, string $value): string
    {
        $json = preg_replace('#^\s*<script[^>]*>|</script>\s*$#i', '', $value);
        if ($column === 'code' && json_decode($json) === null) {
            throw new \InvalidArgumentException('The code is not valid JSON. Check for a missing comma or quote.');
        }

        return $value;
    }

    public function task(StepRow $row): ?array
    {
        return ['title' => 'Add '.$row->data['types'].' schema', 'detail' => 'Paste the code from the Schema Markup step.', 'url' => $row->data['url'],
            'check' => ['type' => 'schema', 'url' => $row->data['url'], 'schema' => $row->data['main']]];
    }
}
