# MIZAN SEO Audit — Phase Zero

**Date:** 2026-11-29  
**Scope:** Public marketing surface (Saudi Arabic SaaS)  
**Stack reality:** Laravel + Livewire/Flux for the app; **marketing is server-rendered Blade**, not React/Inertia.

---

## Architecture summary

| Layer | Finding |
|--------|---------|
| Marketing home | `HomeController` → `resources/views/marketing/home.blade.php` |
| App UI | Livewire 4 + Flux (authenticated) |
| Front-end marketing | Vite + `resources/js/marketing.js` (vanilla) |
| React / Inertia / SSR | **Not used** — no `ssr.js`, no Inertia packages |
| Crawlability | Full HTML is in the initial response; Google does **not** need JS execution for primary copy |

**Implication:** Inertia SSR is **not required** for marketing SEO. Do not introduce a second rendering stack for SEO alone.

---

## Critical issues

1. **Incomplete Open Graph / Twitter cards** — `summary_large_image` without `og:image` / `twitter:image` / `og:url` / `og:locale`.
2. **No XML sitemap** — no route, file, or robots Sitemap directive.
3. **No canonical URL** — `/?lang=ar` redirect + query variants without a preferred absolute canonical.
4. **Locale/query mismatch** — `?lang=` can set `html lang` while marketing copy remains Arabic-only (risk of language mismatch signals).

## High-priority issues

5. **No structured data (JSON-LD)** — FAQ content exists but is not marked up.
6. **No analytics hooks** — no GA4/GTM; CSP would need allowlisting when IDs are configured.
7. **Thin organic surface** — only `/` is a public marketing page.
8. **Trust gaps** — privacy/terms and social icons point to `#home`; phone is a placeholder-style contact number already used in product copy.
9. **Google Fonts CDN** on marketing head while Vite already self-hosts fonts via Bunny — extra RTT + CSP `font-src` conflict if CSP is enforced.

## Medium-priority issues

10. **robots.txt** allows everything; private app areas are auth-gated but still crawlable as login walls.
11. **No marketing-branded 404**.
12. **No reusable SEO head component** — metadata is hard-coded in one Blade file.
13. **Home redirect hop** — first visit `/` → `/?lang=ar` (tested behavior).

## Low-priority issues

14. Decorative SVG mockups (no `<img>` alt issues today).
15. Scroll-reveal JS — content remains in DOM (low risk).
16. Composer package description still Canada-oriented (non-crawl).

---

## Existing strengths

- Server-rendered Arabic content with real `<title>` and meta description.
- Semantic landmarks, one clear H1, section headings, FAQ markup.
- `lang` + `dir` wired through `Locales`.
- Feature claims largely match real modules (accounting, invoices, sales/purchases, reports, VAT tools, multi-company).
- Conservative tax/ZATCA messaging (no unverified certification claims).
- Lead form posts to a real endpoint (`interest-requests`).

---

## Product capabilities verified for landing pages

Safe to describe (high level): double-entry accounting, invoices, sales & purchases, financial reports, VAT data tracking, multi-company.

Avoid inventing: public self-serve instant signup, guaranteed ZATCA Phase-2 certification wording unless product/compliance status is explicitly verified for marketing.

---

## Recommended approach (this codebase)

1. Blade SEO head partial + `config/seo.php` + page catalog.
2. Absolute canonicals via `CanonicalUrl` / `APP_URL`.
3. Dynamic `/sitemap.xml` + improved `robots.txt`.
4. JSON-LD: Organization, WebSite, SoftwareApplication, FAQPage (homepage), WebPage on landings.
5. Arabic SEO landing cluster only for verified features.
6. Content strategy for `/blog` **without** mass-publishing thin articles.
7. Optional GA4/GTM via env — no invented measurement IDs.
8. Prefer Vite fonts; drop Google Fonts CDN from marketing head.

---

## Technical risks

- Changing `/` → `/?lang=ar` redirect affects `ExampleTest` and locale UX.
- Enforcing CSP without updating `font-src`/`script-src` breaks fonts/analytics.
- Landing pages that overclaim VAT/e-invoicing create legal/compliance risk.
- Keyword cannibalization if homepage and `/accounting-software` share the same primary intent without distinct angles.

---

## Implementation roadmap

| Phase | Deliverable |
|-------|-------------|
| 0 | This audit |
| 1 | Keyword map |
| 2 | Metadata, canonical, robots, sitemap |
| 3 | Confirm Blade HTML SEO (SSR N/A) |
| 4 | Homepage on-page SEO |
| 5 | Landing page cluster |
| 6 | Blog content strategy (docs) |
| 7 | JSON-LD |
| 8–9 | Fonts/perf + image alt discipline |
| 10–11 | Locale/CRO event hooks |
| 12–13 | Search Console guide + implementation report |
