#!/usr/bin/env python3
"""Summarise a crawl.jsonl into the facts the audit needs (no network)."""
import collections, json, re, statistics, sys, urllib.parse

path, host = sys.argv[1], sys.argv[2]
rows = [json.loads(l) for l in open(path)]
pages = [r for r in rows if r.get('kind') in ('edge', 'static', 'category', 'course', 'googlebot')]
out = {}


def p(r):
    return r.get('page') or {}


# Edge cases: status chains
out['edge'] = [[r['url'].replace('https://' + host, ''), [h[1] for h in r.get('hops', [])], (r.get('final') or '').replace('https://' + host, ''),
                (p(r).get('canon') or [''])[0].replace('https://' + host, '') if p(r).get('canon') else None, r.get('has_noindex')] for r in rows if r.get('kind') in ('edge', 'googlebot')]

for kind in ('course', 'category', 'static'):
    rs = [r for r in pages if r['kind'] == kind and r.get('status') == 200]
    allr = [r for r in pages if r['kind'] == kind]
    st = collections.Counter(str(r.get('status')) for r in allr)
    canon_self = sum(1 for r in rs if p(r).get('canon') and p(r)['canon'][0].rstrip('/') == r['final'].split('?')[0].rstrip('/'))
    multi_canon = sum(1 for r in rs if len(p(r).get('canon', [])) > 1)
    no_canon = sum(1 for r in rs if not p(r).get('canon'))
    h1 = collections.Counter(sum(1 for h in p(r).get('h', []) if h[0] == 'h1') for r in rs)
    tl = [len(p(r).get('title', '')) for r in rs]
    dl = [len((p(r).get('desc') or [''])[0]) for r in rs]
    types = collections.Counter(t if isinstance(t, str) else json.dumps(t) for r in rs for t in p(r).get('jsonld_types', []))
    hre = collections.Counter(len(p(r).get('hreflang', [])) for r in rs)
    og = sum(1 for r in rs if 'og:title' in p(r).get('og', {}) and 'og:image' in p(r).get('og', {}))
    ttfb = [r['ttfb'] for r in rs if r.get('ttfb')]
    size = [r['bytes'] for r in rs]
    text = [p(r).get('text', 0) for r in rs]
    noalt = sum(p(r).get('img_noalt', 0) for r in rs); imgs = sum(p(r).get('imgs', 0) for r in rs)
    links = [len(p(r).get('links', [])) for r in rs]
    cc_links = [sum(1 for a in p(r).get('links', []) if re.match(r'^(https?://[^/]+)?/[a-z]{2}/course/', a[0])) for r in rs]
    root_links = [sum(1 for a in p(r).get('links', []) if re.match(r'^(https?://[^/]+)?/course/', a[0])) for r in rs]
    heading_skips = sum(1 for r in rs if any(int(b[0][1]) - int(a[0][1]) > 1 for a, b in zip(p(r).get('h', []), p(r).get('h', [])[1:])))
    cert = sum(1 for r in rs if r.get('mentions_certificate'))
    accr = collections.Counter(t for r in rs for t in r.get('accreditation_terms', []))
    invalid_ld = sum(p(r).get('jsonld_invalid', 0) for r in rs)
    dup_titles = sum(c - 1 for c in collections.Counter(p(r).get('title') for r in rs).values() if c > 1)
    out[kind] = {
        'fetched': len(allr), 'status': dict(st), 'ok': len(rs), 'canonical_self': canon_self, 'canonical_missing': no_canon, 'canonical_multiple': multi_canon,
        'h1_counts': dict(h1), 'heading_level_skips': heading_skips,
        'title_len_median': statistics.median(tl) if tl else None, 'title_over_60': sum(1 for x in tl if x > 60),
        'desc_len_median': statistics.median(dl) if dl else None, 'desc_missing': sum(1 for x in dl if x == 0), 'desc_over_160': sum(1 for x in dl if x > 160),
        'jsonld_types': dict(types.most_common(12)), 'jsonld_invalid_blocks': invalid_ld, 'hreflang_counts': dict(hre), 'og_title_and_image': og,
        'ttfb_median': statistics.median(ttfb) if ttfb else None, 'ttfb_p90': sorted(ttfb)[int(0.9 * (len(ttfb) - 1))] if ttfb else None,
        'html_kb_median': round(statistics.median(size) / 1024) if size else None, 'text_chars_median': statistics.median(text) if text else None,
        'img_total': imgs, 'img_no_alt': noalt, 'links_median': statistics.median(links) if links else None,
        'links_to_cc_course_median': statistics.median(cc_links) if cc_links else None, 'links_to_root_course_median': statistics.median(root_links) if root_links else None,
        'mentions_certificate_pages': cert, 'accreditation_terms': dict(accr), 'duplicate_titles_in_sample': dup_titles,
        'noindex': sum(1 for r in rs if r.get('has_noindex')), 'viewport': sum(1 for r in rs if p(r).get('viewport')),
        'lang': dict(collections.Counter(p(r).get('lang') for r in rs)),
        'cache': dict(collections.Counter((r.get('headers') or {}).get('cf-cache-status') for r in rs)),
        'x_robots': dict(collections.Counter((r.get('headers') or {}).get('x-robots-tag') for r in rs)),
    }
# sample of a course JSON-LD
c = next((r for r in pages if r['kind'] == 'course' and r.get('status') == 200), None)
out['course_example'] = {'url': c['url'], 'title': p(c)['title'], 'desc': (p(c).get('desc') or [''])[0], 'canon': p(c).get('canon'), 'hreflang': p(c).get('hreflang')[:3],
                         'h': p(c)['h'][:12], 'og': p(c).get('og'), 'jsonld': [b[:1500] for b in p(c).get('jsonld_raw', [])]} if c else None

li = [r for r in rows if r.get('kind') == 'link-internal']
le = [r for r in rows if r.get('kind') == 'link-external']
summ = next((r for r in rows if r.get('kind') == 'linksummary'), {})
out['links'] = {'summary': {k: v for k, v in summ.items() if k != 'external_hosts'}, 'external_hosts': summ.get('external_hosts', [])[:40],
                'internal_checked': len(li), 'internal_status': dict(collections.Counter(str(r.get('status', r.get('error', 'err'))) for r in li)),
                'internal_redirected': sum(1 for r in li if len(r.get('hops', [])) > 1), 'internal_chains_2plus': sum(1 for r in li if len(r.get('hops', [])) > 2),
                'internal_bad': [[r['url'], r.get('status'), [h[1] for h in r.get('hops', [])]] for r in li if r.get('status') not in (200,)][:15],
                'external_checked': len(le), 'external_status': dict(collections.Counter(str(r.get('status', 'error')) for r in le)),
                'external_bad': [[r['url'], r.get('status', r.get('error'))] for r in le if r.get('status') not in (200,)][:15]}
print(json.dumps(out, indent=1, default=str))
