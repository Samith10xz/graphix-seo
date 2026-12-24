<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Services\Fetcher;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Support\ClientBrief;
use App\Modules\Plan\Support\SiteData;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;

/** Local search checks: what the website shows is checked here, the Google profile by hand. */
class LocalSeoHandler extends TableStepHandler
{
    public const STATUS = ['Done' => 'ok', 'Fix' => 'crit', 'To check' => 'warn'];

    /** key => [check, what to do] for things only a person can see. */
    private const MANUAL = [
        'gbp_verified' => ['Google Business Profile is claimed and verified', 'Search the business name on Google Maps. Claim or verify the profile at business.google.com.'],
        'gbp_category' => ['Main category on the profile is right', 'Pick the most exact main category, then add the other services as extra categories.'],
        'gbp_hours' => ['Opening hours and holiday hours are right', 'Check normal hours and the next public holidays.'],
        'gbp_photos' => ['The profile has recent photos', 'Add real photos of the place, team and work, and a few new ones each month.'],
        'gbp_reviews' => ['Every review has a reply', 'Reply to new reviews within a few days, also to the bad ones.'],
        'review_routine' => ['Happy customers are asked for a review', 'Send the profile\'s review link after each finished job. Never pay for or offer anything for reviews.'],
        'listings' => ['Name, address and phone match on other sites', 'Compare Facebook, local directories and map apps with the Client Brief, and correct the differences.'],
    ];

    public function __construct(private SiteData $site, private Fetcher $fetcher) {}

    public function intro(): string
    {
        return 'For businesses with customers in certain places. The website checks run by themselves. Set the status of the others after looking at the Google Business Profile. Hide this step for clients with no local customers.';
    }

    public function columns(): array
    {
        return [
            'check' => ['Check', 'text'],
            'status' => ['Status', 'pill', ['map' => self::STATUS, 'edit' => array_keys(self::STATUS)]],
            'found' => ['What was found', 'long'],
            'fix' => ['What to do', 'long', ['edit' => true]],
            'url' => ['Page', 'url'],
        ];
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        $crawl = $this->site->crawl($project);
        if (! $crawl) {
            return StepResult::needs(SiteData::NO_CRAWL);
        }
        $brief = ClientBrief::for($project);
        $pages = $this->site->livePages($crawl)->orderBy('depth')->get(['id', 'url', 'title', 'h1', 'schema_types']);
        $home = $pages->first(fn ($p) => SiteData::isHome($p->url));
        $contact = $pages->first(fn ($p) => preg_match('/contact/i', parse_url($p->url, PHP_URL_PATH).' '.SiteData::pageName($p)));

        $rows = [];
        $add = function (string $key, string $check, bool $ok, string $found, string $fix, ?string $url = null) use (&$rows) {
            $rows[] = ['key' => $key, 'data' => ['check' => $check, 'status' => $ok ? 'Done' : 'Fix', 'found' => $found, 'fix' => $ok ? null : $fix, 'url' => $url]];
        };

        $add('contact_page', 'The site has a contact page', $contact !== null, $contact ? 'Found.' : 'No page with "contact" in its address or heading.',
            'Add a contact page with the name, address, phone, hours and a map.', $contact?->url);

        // Footer and header are not part of the stored page text, so read the live pages.
        $urls = array_values(array_unique(array_filter([$home?->url, $contact?->url])));
        $html = implode(' ', array_column($this->fetcher->many($urls), 'body'));
        $digits = preg_replace('/\D+/', '', html_entity_decode(strip_tags(preg_replace('/href=["\']tel:([^"\']+)["\']/i', '>$1<', $html))));
        $phone = preg_replace('/\D+/', '', $brief->get('phone'));
        if (strlen($phone) >= 7 && $html !== '') {
            $ok = str_contains($digits, substr($phone, -min(9, strlen($phone))));
            $add('phone', 'The phone number is on the site', $ok, $ok ? 'Found on the home or contact page.' : 'Not found on the home or contact page.',
                'Show '.$brief->get('phone').' as text on every page, for example in the footer.', $contact->url ?? $home?->url);
        }
        if ($brief->get('address') !== '' && $html !== '') {
            $words = array_unique(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($brief->get('address')), flags: PREG_SPLIT_NO_EMPTY));
            $text = ' '.implode(' ', preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(html_entity_decode(strip_tags(str_replace('<', ' <', $html)))), flags: PREG_SPLIT_NO_EMPTY)).' ';
            $ok = count(array_filter($words, fn ($w) => str_contains($text, " {$w} "))) >= 0.7 * count($words);
            $add('address', 'The address is on the site', $ok, $ok ? 'Found on the home or contact page.' : 'The address from the Client Brief was not found on the home or contact page.',
                'Write the address on the contact page exactly as on the Google Business Profile.', $contact->url ?? $home?->url);
            $ok = (bool) preg_match('#google\.[a-z.]+/maps|maps\.google|maps\.app\.goo\.gl|goo\.gl/maps#i', $html);
            $add('map', 'The site links to Google Maps', $ok, $ok ? 'Found.' : 'No Google Maps link or map on the home or contact page.', 'Add a map or a "Get directions" link to the contact page.', $contact->url ?? $home?->url);
        }

        $local = $pages->first(fn ($p) => array_intersect($p->schema_types ?? [], ['LocalBusiness', 'Store', 'Restaurant', 'ProfessionalService', 'Dentist', 'Hotel', 'MedicalBusiness', 'LegalService']));
        $add('schema', 'Google can read the business details (LocalBusiness schema)', $local !== null, $local ? 'Found.' : 'No LocalBusiness schema on the site.',
            'Use the code from the Schema Markup step on the home page.', $local?->url);

        foreach (array_slice($brief->lines('areas'), 0, 15) as $area) {
            $page = $pages->first(fn ($p) => preg_match('/(?<![\p{L}])'.preg_quote($area, '/').'(?![\p{L}])/iu',
                str_replace(['-', '_', '/'], ' ', rawurldecode((string) parse_url($p->url, PHP_URL_PATH))).' '.$p->title.' '.implode(' ', $p->h1 ?? [])));
            $add('area:'.mb_strtolower($area), "A page is about {$area}", $page !== null, $page ? 'Found.' : "No page has {$area} in its address, title or main heading.",
                "If customers in {$area} matter, add a page with real local details: work done there, prices, directions. Do not copy one page for every town.", $page?->url);
        }

        foreach (self::MANUAL as $key => [$check, $fix]) {
            $rows[] = ['key' => $key, 'data' => ['check' => $check, 'status' => 'To check', 'found' => 'Needs a person to look.', 'fix' => $fix, 'url' => null]];
        }

        $missing = array_filter(['phone', 'address', 'areas'], fn ($f) => $brief->get($f) === '');

        return new StepResult($rows, notice: $missing
            ? 'Some checks are left out because the Client Brief has no '.implode(', ', array_map(fn ($f) => mb_strtolower(ClientBrief::FIELDS[$f][0]), $missing)).'. Add them, then press Refresh data.'
            : null);
    }

    public function validate(ProjectStep $step): array
    {
        $open = $this->kept($step)->filter(fn ($r) => $r->value('status') === 'To check')->count();

        return $open > 0 ? ["{$open} check(s) still say \"To check\". Set each one to Done or Fix, or dismiss it."] : parent::validate($step);
    }

    public function task(StepRow $row): ?array
    {
        return $row->value('status') === 'Fix'
            ? ['title' => 'Local SEO: '.$row->data['check'], 'detail' => $row->value('fix'), 'url' => $row->data['url'], 'check' => null]
            : null;
    }
}
