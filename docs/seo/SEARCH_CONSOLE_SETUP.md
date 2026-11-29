# Google Search Console Setup — MIZAN

This guide prepares the live domain for Search Console. **Do not claim verification or sitemap submission unless you have access to the production DNS / GSC property.**

---

## 1. Choose property type

**Recommended:** Domain property (`mizan.sa` or your production host) via DNS TXT record.

Alternative: URL-prefix property (`https://www.example.com/`) if DNS verification is unavailable.

---

## 2. DNS verification (domain property)

1. Open [Google Search Console](https://search.google.com/search-console).
2. Add a **Domain** property for the apex host.
3. Copy the TXT record Google provides.
4. Add it at your DNS provider.
5. Wait for DNS propagation, then click Verify.

Store the TXT value in your ops vault — do not commit secrets to the repo.

---

## 3. Confirm crawl endpoints

After deploy, open (replace with production origin):

| Endpoint | Expect |
|----------|--------|
| `/robots.txt` | `text/plain`, includes absolute `Sitemap:` |
| `/sitemap.xml` | `application/xml`, public marketing URLs only |
| `/` | 200, canonical absolute HTTPS URL |
| `/accounting-software` (and siblings) | 200, unique title/description |

---

## 4. Submit sitemap

1. In GSC → Sitemaps.
2. Submit: `https://YOUR_DOMAIN/sitemap.xml`
3. Monitor “Success” / discovered URLs.

This repository **does not** submit the sitemap for you.

---

## 5. URL Inspection workflow

For each important URL:

1. URL Inspection → enter canonical URL.
2. Confirm “URL is on Google” or request indexing after significant content changes.
3. Check rendered HTML for title, meta description, H1, and JSON-LD.

---

## 6. Indexing checks

- Coverage / Pages: watch for soft 404s, redirects, excluded by `noindex`, crawled currently not indexed.
- Ensure login/admin URLs are not the primary indexed set (robots Disallow is guidance only; auth still required).

---

## 7. Core Web Vitals & performance

- Use GSC Core Web Vitals report (field data) once traffic exists.
- Supplement with PageSpeed Insights / CrUX for lab checks.
- Targets (not guarantees): LCP ≤ 2.5s, INP ≤ 200ms, CLS ≤ 0.1.

---

## 8. Search performance monitoring

Weekly (after indexing starts):

- Queries → landing pages mapping
- CTR by title/description
- Cannibalization (same query hitting `/` and `/accounting-software`)

Adjust titles from real data — never invent volumes.

---

## 9. Analytics (optional, separate from GSC)

Set in environment when IDs exist:

```
GOOGLE_ANALYTICS_ID=G-XXXXXXXX
GOOGLE_TAG_MANAGER_ID=GTM-XXXXXXX
SEO_OG_IMAGE=/path/to/1200x630.jpg
```

Update CSP allowlists in `SecurityHeaders` before enforcing CSP with third-party tags.

Events already prepared in marketing JS (via `dataLayer` / `mizanTrack`):

- `form_start`
- `form_submit`
- `generate_lead`
- `cta_click`
- `contact_click`

---

## 10. Troubleshooting

| Symptom | Check |
|---------|--------|
| Sitemap fetch error | HTTPS, auth walls, XML validity, robots Allow |
| Duplicate without user-selected canonical | Confirm `<link rel="canonical">` absolute + consistent host |
| Wrong language | Marketing forces `lang="ar"`; avoid indexing empty EN shells |
| Rich results missing | Validate JSON-LD; FAQ must match visible FAQ text |
