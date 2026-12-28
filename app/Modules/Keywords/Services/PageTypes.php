<?php

namespace App\Modules\Keywords\Services;

/**
 * What kind of page a URL is, from its address alone: good enough to tell whether Google ranks
 * shop categories, product pages or guides for a keyword, and whether the site's own page fits.
 */
class PageTypes
{
    public const LABELS = [
        'category' => 'Shop category', 'product' => 'Product page', 'article' => 'Blog / guide',
        'home' => 'Home page', 'forum' => 'Forum / Q&A', 'video' => 'Video',
    ];

    /** What to build when Google wants this kind of page. */
    public const ADVICE = [
        'category' => 'a collection (category) page', 'product' => 'a product page', 'article' => 'a blog post or guide',
        'home' => 'the home page (a brand search)', 'forum' => 'a guide that answers the question', 'video' => 'a video plus a guide',
    ];

    /** Whether the site's own page is the kind Google ranks: a home page passes for a category. */
    public static function fits(?string $mine, ?string $google): bool
    {
        $norm = fn ($t) => $t === 'home' ? 'category' : $t;

        return $mine !== null && $norm($mine) === $norm($google);
    }

    /** Parenting, review and news sites: their pages are guides even when the address does not say /blog/. */
    public const GUIDE_SITES = [
        'babycentre.co.uk', 'babycenter.com', 'madeformums.com', 'motherandbaby.com', 'nct.org.uk', 'emmasdiary.co.uk', 'thebump.com',
        'whattoexpect.com', 'verywellfamily.com', 'parents.com', 'babylist.com', 'scarymommy.com', 'nhs.uk', 'healthline.com',
        'which.co.uk', 'goodhousekeeping.com', 'bbc.co.uk', 'theguardian.com', 'independent.co.uk', 'telegraph.co.uk', 'standard.co.uk',
        'mirror.co.uk', 'thesun.co.uk', 'dailymail.co.uk', 'express.co.uk', 'metro.co.uk', 'timeout.com', 'forbes.com',
        'businessinsider.com', 'vogue.co.uk', 'elle.com', 'harpersbazaar.com', 'cosmopolitan.com', 'glamourmagazine.co.uk',
        'womanandhome.com', 'idealhome.co.uk', 'netmums.com', 'gurgle.com', 'bounty.com', 'tommys.org', 'medium.com',
    ];

    public static function classify(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $host = preg_replace('/^(www|m)\./', '', mb_strtolower((string) parse_url($url, PHP_URL_HOST)));
        $path = mb_strtolower(rtrim((string) parse_url($url, PHP_URL_PATH), '/'));

        return match (true) {
            (bool) preg_match('/(^|\.)(youtube\.com|youtu\.be|tiktok\.com|vimeo\.com)$/', $host) => 'video',
            (bool) preg_match('/(^|\.)(reddit\.com|quora\.com|mumsnet\.com|netmums\.com|stackexchange\.com)$/', $host) => 'forum',
            str_ends_with($host, 'wikipedia.org') => 'article',
            (bool) array_filter(self::GUIDE_SITES, fn ($d) => $host === $d || str_ends_with($host, '.'.$d)) => 'article',
            $path === '' => 'home',
            (bool) preg_match('~/(products?|dp|itm|item|pd)/|/p/\d|-p\d{4,}|/gp/product~', $path.'/') => 'product',
            (bool) preg_match('~/(blogs?|news|articles?|guides?|advice|inspiration|ideas|magazine|journal|stories|how-to|learn|tips|discover|editorial|reviews?|buying-guides?|features?|lifestyle|parenting|pregnancy|indybest|hello-baby|expert-advice)(/|$)~', $path) => 'article',
            (bool) preg_match('~/(best-(?!sell)|top-\d+-|what-|how-|why-|when-)[^/]*$~', $path) => 'article',
            default => 'category',
        };
    }

    /**
     * The kind of page Google ranks most for a keyword.
     *
     * A shop's home page works as its main category, so for anything but a brand search home pages
     * count as shop categories ("organic clothing for infants" → small shops' home pages).
     *
     * @param  list<array{url:string}>  $top
     * @return array{type:?string, share:int, total:int, counts:array<string,int>}
     */
    public static function dominant(array $top, bool $brandSearch = false): array
    {
        $counts = [];
        foreach (array_slice($top, 0, 10) as $r) {
            if ($t = self::classify($r['url'] ?? null)) {
                $t = $t === 'home' && ! $brandSearch ? 'category' : $t;
                $counts[$t] = ($counts[$t] ?? 0) + 1;
            }
        }
        arsort($counts);

        return ['type' => array_key_first($counts), 'share' => (int) (reset($counts) ?: 0), 'total' => array_sum($counts), 'counts' => $counts];
    }
}
