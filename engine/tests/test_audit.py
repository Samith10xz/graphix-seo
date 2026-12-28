import unittest

from app.audit import analyze_page, analyze_site

WEAK = "<html><head><title>Hi</title></head><body><p>short</p><img src=a.png></body></html>"

ANSWER = " ".join(["Courier delivery to the UK usually takes three to five working days from Colombo."] * 3)
GOOD = f"""<html lang=en><head><title>International Courier Service from Sri Lanka | Parcel.LK</title>
<meta name=description content="Send parcels from Sri Lanka to 200+ countries with tracking, door pickup and fast customs clearance. Get an instant quote today.">
<meta name=viewport content="width=device-width"><link rel=canonical href="https://parcel.lk/">
<meta property=og:title content=x><meta property=og:image content=y><meta name=author content=Team>
<script type="application/ld+json">{{"@context":"https://schema.org","@graph":[{{"@type":"Organization","name":"Parcel.LK"}},{{"@type":"FAQPage","datePublished":"2026-01-01"}}]}}</script>
</head><body><h1>International courier</h1><h2>How long does delivery to the UK take?</h2><p>{ANSWER}</p>
<ul><li>a</li></ul><a href="/rates">Courier rates</a><a href="https://dhl.com" rel="nofollow">DHL</a>
<img src="/box.png" alt="International courier box">
<p>{"Reliable shipping for families and businesses across the world. " * 40}</p></body></html>"""


class AuditTests(unittest.TestCase):
    def test_weak_page_has_issues_and_low_scores(self):
        r = analyze_page("https://example.com/x", 200, {}, WEAK, 1500)
        codes = {i["code"] for i in r["issues"]}
        self.assertIn("h1_missing", codes)
        self.assertIn("viewport_missing", codes)
        self.assertLess(r["scores"]["seo"], 50)
        self.assertLess(r["scores"]["ai"], 80)

    def test_good_page_scores_full(self):
        r = analyze_page("https://parcel.lk/", 200, {}, GOOD, 400)
        self.assertEqual(r["issues"], [])
        self.assertEqual(r["scores"], {"seo": 100, "ai": 100})
        self.assertEqual(r["schema_types"], ["FAQPage", "Organization"])

    def test_links_carry_anchor_and_nofollow(self):
        r = analyze_page("https://parcel.lk/", 200, {}, GOOD, 400)
        by_url = {l["url"]: l for l in r["links"]}
        self.assertEqual(by_url["https://parcel.lk/rates"]["anchor"], "Courier rates")
        self.assertTrue(by_url["https://parcel.lk/rates"]["internal"])
        self.assertTrue(by_url["https://dhl.com"]["nofollow"])
        self.assertFalse(by_url["https://dhl.com"]["internal"])

    def test_images_and_body_text_returned(self):
        r = analyze_page("https://parcel.lk/", 200, {}, GOOD, 400)
        self.assertEqual(r["images"][0]["alt"], "International courier box")
        self.assertIn("Reliable shipping", r["body_text"])
        self.assertNotIn("schema.org", r["body_text"])

    def test_noindex_header_detected(self):
        r = analyze_page("https://parcel.lk/", 200, {"X-Robots-Tag": "noindex"}, GOOD, 400)
        self.assertFalse(r["indexable"])

    def test_site_checks_and_redirects_excluded_from_score(self):
        good = analyze_page("https://parcel.lk/", 200, {}, GOOD, 400)
        redirect = {"url": "https://parcel.lk/old", "redirect": True, "issues": [], "scores": {"seo": None, "ai": None},
                    "indexable": False, "title": None, "description": None}
        s = analyze_site([good, redirect], "User-agent: GPTBot\nDisallow: /\n", False, False,
                         [{"from": "x", "to": "y", "status": 404}])
        codes = {i["code"] for i in s["issues"]}
        self.assertEqual(s["blocked_ai_bots"], ["GPTBot"])
        self.assertTrue({"sitemap_missing", "llms_txt_missing", "ai_bots_blocked", "broken_links"} <= codes)
        self.assertEqual(s["pages_crawled"], 1)
        self.assertEqual(s["redirects"], 1)


if __name__ == "__main__":
    unittest.main()


class QaFixesTest(unittest.TestCase):
    """Same regressions as tests/Unit/QaFixesTest.php, so both engines stay identical."""

    @staticmethod
    def page(head, body):
        return f'<html lang=en><head><meta name=viewport content="width=device-width">{head}</head><body>{body}</body></html>'

    def test_throttled_and_broken_statuses(self):
        from app.audit import is_broken, is_throttled
        self.assertTrue(is_throttled(429))
        self.assertTrue(is_throttled(503, "<title>Verifying your connection...</title>"))
        self.assertFalse(is_throttled(403, "<title>Forbidden</title>"))
        self.assertFalse(is_throttled(200, "<title>Verifying your connection...</title>"))
        for s in (0, 404, 410, 500):
            self.assertTrue(is_broken(s), s)
        for s in (200, 403, 429, 503, 999):
            self.assertFalse(is_broken(s), s)

    def test_error_page_gets_no_score(self):
        r = analyze_page("https://x.com/gone", 404, {}, self.page("<title>404</title>", "<h1>Gone</h1>"))
        self.assertEqual({"seo": None, "ai": None}, r["scores"])
        self.assertEqual(["http_error"], [i["code"] for i in r["issues"]])

    def test_noindex_tag_archive(self):
        html = self.page('<title>GOTS | ELKA</title><meta name=robots content="noindex, follow">', "<h1>GOTS</h1><p>x</p>")
        r = analyze_page("https://elkabrands.com/tag/gots/", 200, {}, html)
        self.assertEqual([("noindex", "notice")], [(i["code"], i["severity"]) for i in r["issues"]])
        home = analyze_page("https://elkabrands.com/", 200, {}, html)
        self.assertEqual("critical", next(i for i in home["issues"] if i["code"] == "noindex")["severity"])

    def test_body_text_is_main_content(self):
        menu = "<header><nav>" + '<a href="/x">Shop all collections and gifts</a> ' * 30 + "</nav></header>"
        intro = ("The right clothing manufacturer for your brand is the one that makes your product type well, "
                 "accepts your quantities and tells you the truth about timelines.")
        html = self.page("<title>How to Find a Clothing Manufacturer</title>",
                         f"{menu}<main><h1>How to find one</h1><p>{intro}</p></main><footer>Footer links</footer>")
        r = analyze_page("https://elkabrands.com/how-to-find-a-clothing-manufacturer/", 200, {}, html)
        self.assertIn("clothing manufacturer for your brand", r["body_text"])
        self.assertNotIn("Shop all collections", r["body_text"])
        self.assertNotIn("Footer links", r["body_text"])

    def test_site_ignores_error_scores_and_canonicalised_duplicates(self):
        def p(url, title, seo, canonical=""):
            return {"url": url, "title": title, "description": None, "indexable": seo is not None,
                    "canonical": canonical, "scores": {"seo": seo, "ai": seo}, "issues": []}
        pages = [
            p("https://x.com/pages/faq", "FAQs | Lucy & Sam", 90, "https://x.com/pages/faq"),
            p("https://x.com/pages/faq?_pos=23", "FAQs | Lucy & Sam", 90, "https://x.com/pages/faq"),
            p("https://x.com/a", "Same Title", 80),
            p("https://x.com/b", "Same Title", 80),
            p("https://x.com/products/blocked", "Verifying your connection...", None),
        ]
        r = analyze_site(pages, "User-agent: *\nAllow: /", True, True, [], 12)
        self.assertEqual(73, r["scores"]["seo"])
        self.assertEqual([{"value": "Same Title", "urls": ["https://x.com/a", "https://x.com/b"]}], r["duplicate_titles"])
        self.assertIn("crawl_throttled", [i["code"] for i in r["issues"]])

    def test_body_text_skips_buttons_and_screen_reader_labels(self):
        html = self.page("<title>Peacock Two Pack Leggings</title>",
                         '<main><a class="skip-to-content-link visually-hidden" href="#p">Skip to product information</a>'
                         "<button>Open media 1 in modal</button><h1>Peacock Two Pack Leggings</h1>"
                         "<p>" + "Soft GOTS organic cotton leggings for babies and toddlers. " * 4 + "</p>"
                         "<form><button>Add to cart</button></form></main>")
        r = analyze_page("https://www.lucyandsam.com/products/peacock-two-pack-leggings", 200, {}, html)
        self.assertTrue(r["body_text"].startswith("Peacock Two Pack Leggings Soft GOTS"), r["body_text"][:80])
        self.assertNotIn("Add to cart", r["body_text"])

    def test_sign_in_pages_are_not_link_checked(self):
        from app.audit import is_private_area
        self.assertTrue(is_private_area("https://shopify.com/9345272/account/orders"))
        self.assertTrue(is_private_area("https://shop.test/cart"))
        self.assertFalse(is_private_area("https://shop.test/blogs/accountability"))
        self.assertFalse(is_private_area("https://shop.test/products/cart-toy"))
