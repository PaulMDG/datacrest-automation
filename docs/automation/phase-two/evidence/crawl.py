#!/usr/bin/env python3
"""Read-only, rate-limited SEO sample crawl (Phase Two audit, 2026-11-28). GET/HEAD only, 1 request per second."""
import json, random, re, sys, time, http.client, ssl, urllib.parse
from html.parser import HTMLParser

HOST, OUT, SITEMAP_URLS = sys.argv[1], sys.argv[2], sys.argv[3]
UA = 'Mozilla/5.0 (compatible; DatacrestSEOAudit/1.0; read-only owner audit)'
GBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'
RATE = 1.0
ctx = ssl.create_default_context()
last = [0.0]


def fetch(url, method='GET', ua=UA, follow=True, maxhops=6):
    hops, t0 = [], None
    for _ in range(maxhops):
        wait = RATE - (time.time() - last[0])
        if wait > 0:
            time.sleep(wait)
        u = urllib.parse.urlsplit(url)
        conn = (http.client.HTTPSConnection if u.scheme == 'https' else http.client.HTTPConnection)(u.netloc, timeout=30, **({'context': ctx} if u.scheme == 'https' else {}))
        path = (u.path or '/') + (('?' + u.query) if u.query else '')
        t0 = time.time()
        try:
            conn.request(method, path, headers={'User-Agent': ua, 'Accept': 'text/html,*/*', 'Accept-Encoding': 'identity'})
            r = conn.getresponse()
            ttfb = time.time() - t0
            body = r.read() if method == 'GET' else b''
        except Exception as e:
            last[0] = time.time()
            return {'url': url, 'error': str(e)[:120], 'hops': hops}
        last[0] = time.time()
        hdr = {k.lower(): v for k, v in r.getheaders()}
        hops.append([url, r.status])
        if follow and r.status in (301, 302, 303, 307, 308) and 'location' in hdr:
            url = urllib.parse.urljoin(url, hdr['location'])
            continue
        return {'url': hops[0][0], 'final': url, 'status': r.status, 'hops': hops, 'ttfb': round(ttfb, 3), 'bytes': len(body),
                'headers': {k: hdr.get(k) for k in ('content-type', 'cache-control', 'x-robots-tag', 'cf-cache-status', 'content-encoding')},
                'body': body.decode('utf-8', 'replace') if method == 'GET' else ''}
    return {'url': hops[0][0] if hops else url, 'status': 'loop', 'hops': hops}


class P(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.d = {'title': '', 'canon': [], 'hreflang': [], 'robots': [], 'desc': [], 'og': {}, 'h': [], 'links': [], 'imgs': 0, 'img_noalt': 0,
                  'img_nolazy': 0, 'jsonld': [], 'scripts': 0, 'lang': None, 'viewport': False, 'text': 0}
        self._t = None
        self._buf = ''
        self._skip = 0

    def handle_starttag(self, tag, a):
        a = dict(a)
        if tag == 'html':
            self.d['lang'] = a.get('lang')
        if tag in ('script', 'style'):
            self._skip += 1
            if tag == 'script':
                self.d['scripts'] += 1
                if a.get('type') == 'application/ld+json':
                    self._t = 'ld'
                    self._buf = ''
        if tag == 'title':
            self._t, self._buf = 'title', ''
        if tag in ('h1', 'h2', 'h3', 'h4'):
            self._t, self._buf = tag, ''
        if tag == 'link':
            rel = (a.get('rel') or '').lower()
            if rel == 'canonical':
                self.d['canon'].append(a.get('href'))
            if rel == 'alternate' and a.get('hreflang'):
                self.d['hreflang'].append([a.get('hreflang'), a.get('href')])
        if tag == 'meta':
            n = (a.get('name') or a.get('property') or '').lower()
            if n == 'robots' or n == 'googlebot':
                self.d['robots'].append(a.get('content'))
            if n == 'description':
                self.d['desc'].append(a.get('content') or '')
            if n.startswith('og:') or n.startswith('twitter:'):
                self.d['og'][n] = a.get('content')
            if n == 'viewport':
                self.d['viewport'] = True
        if tag == 'a' and a.get('href'):
            self.d['links'].append([a.get('href'), (a.get('rel') or '')])
        if tag == 'img':
            self.d['imgs'] += 1
            if not (a.get('alt') or '').strip():
                self.d['img_noalt'] += 1
            if a.get('loading') != 'lazy':
                self.d['img_nolazy'] += 1

    def handle_endtag(self, tag):
        if tag in ('script', 'style'):
            self._skip = max(0, self._skip - 1)
            if self._t == 'ld' and tag == 'script':
                self.d['jsonld'].append(self._buf)
                self._t = None
        if self._t == tag and tag in ('title', 'h1', 'h2', 'h3', 'h4'):
            if tag == 'title':
                self.d['title'] = self._buf.strip()
            else:
                self.d['h'].append([tag, self._buf.strip()[:120]])
            self._t = None

    def handle_data(self, data):
        if self._t:
            self._buf += data
        elif not self._skip:
            self.d['text'] += len(data.strip())


def analyse(res):
    if 'body' not in res or not res.get('body'):
        res.pop('body', None)
        return res
    p = P()
    try:
        p.feed(res['body'])
    except Exception as e:
        res['parse_error'] = str(e)[:80]
    d = p.d
    types, bad = [], 0
    for blob in d['jsonld']:
        try:
            j = json.loads(blob)
            for item in (j if isinstance(j, list) else j.get('@graph', [j])):
                if isinstance(item, dict):
                    types.append(item.get('@type'))
        except Exception:
            bad += 1
    d['jsonld_types'], d['jsonld_invalid'] = types, bad
    d['jsonld_raw'] = [b[:3000] for b in d['jsonld']]
    del d['jsonld']
    res['page'] = d
    res['has_noindex'] = any('noindex' in (r or '').lower() for r in d['robots'])
    body = res.pop('body')
    res['schedule_rows_hint'] = len(re.findall(r'(?i)(register now|apply now|book now)', body))
    res['mentions_certificate'] = bool(re.search(r'(?i)certificat', body))
    res['accreditation_terms'] = sorted(set(m.lower() for m in re.findall(r'(?i)\b(accredit\w*|iso \d{4,5}|kasneb|nita|cpd)\b', body)))[:8]
    return res


random.seed(20261128)
sm = [l.strip() for l in open(SITEMAP_URLS) if l.strip()]
courses = [u for u in sm if '/course/' in u]
cats = [u for u in sm if '/category/' in u]
static = [u for u in sm if '/course/' not in u and '/category/' not in u]
sample = random.sample(courses, 150)
base = f'https://{HOST}'
slug = sample[0].rsplit('/', 1)[1]
cat = cats[0]
edge = [base + '/', base + '/ke', base + '/ng', base + '/us', base + '/ke/', f'{base}/ke/course/{slug}', f'{base}/ng/course/{slug}', f'{base}/gb/course/{slug}',
        f'{base}/zz/course/{slug}', f'https://www.{HOST}/', f'http://{HOST}/', f'{base}/course/{slug.upper()}', f'{base}/course/{slug}?utm_source=x',
        f'{base}/course/{slug}/', f'{base}/nonexistent-page-xyz', f'{base}/course/this-course-does-not-exist-xyz', f'{base}/course/208',
        cat + '?page=2', cat + '?page=999', f'{base}/allcourses?page=2', f'{base}/ke/category/' + cat.rsplit('/', 1)[1], f'{base}/llms.txt', f'{base}/ke/llms.txt',
        f'{base}/search?q=project', f'{base}/ke/about-us', f'{base}/index.php/about-us']
targets = [('edge', u) for u in edge] + [('static', u) for u in static] + [('category', u) for u in cats] + [('course', u) for u in sample]

out = open(OUT, 'w')
links = {}
for kind, u in targets:
    r = analyse(fetch(u))
    r['kind'] = kind
    out.write(json.dumps(r) + '\n')
    out.flush()
    for href, rel in (r.get('page') or {}).get('links', []):
        links.setdefault(urllib.parse.urljoin(r.get('final', u), href.split('#')[0]), set()).add(kind)

# Googlebot view of a few URLs (bot-specific rules)
for u in [f'{base}/ke/course/{slug}', f'{base}/course/{slug}', base + '/', cat]:
    r = analyse(fetch(u, ua=GBOT))
    r['kind'] = 'googlebot'
    out.write(json.dumps(r) + '\n')

# Link check: internal links not yet fetched (sample 250), external unique (up to 60), HEAD then GET on 405
done = {t[1] for t in targets}
internal = [l for l in links if urllib.parse.urlsplit(l).netloc in (HOST, 'www.' + HOST) and l not in done and l.startswith('http')]
external = [l for l in links if l.startswith('http') and urllib.parse.urlsplit(l).netloc not in (HOST, 'www.' + HOST)]
random.shuffle(internal)
ext_hosts = {}
for l in external:
    ext_hosts.setdefault(urllib.parse.urlsplit(l).netloc, l)
summary = {'internal_links_found': len([l for l in links if urllib.parse.urlsplit(l).netloc in (HOST, 'www.' + HOST)]), 'external_links_found': len(external),
           'external_hosts': sorted(ext_hosts)}
out.write(json.dumps({'kind': 'linksummary', **summary}) + '\n')
for l in internal[:250]:
    r = fetch(l, method='GET')
    r.pop('body', None)
    r['kind'] = 'link-internal'
    out.write(json.dumps(r) + '\n')
for l in list(dict.fromkeys(external))[:60]:
    r = fetch(l, method='GET', maxhops=5)
    r.pop('body', None)
    r['kind'] = 'link-external'
    out.write(json.dumps(r) + '\n')
out.close()
print('done', HOST)
