#!/usr/bin/env python3
"""Crawler activity from one day of Apache access log (combined format). Read-only; prints aggregates only (no IPs)."""
import collections, json, re, sys

BOTS = [('Googlebot', r'Googlebot'), ('Bingbot', r'bingbot'), ('OAI-SearchBot', r'OAI-SearchBot'), ('ChatGPT-User', r'ChatGPT-User'),
        ('GPTBot', r'GPTBot'), ('PerplexityBot', r'PerplexityBot'), ('Perplexity-User', r'Perplexity-User'), ('ClaudeBot', r'ClaudeBot'),
        ('Claude-SearchBot', r'Claude-SearchBot'), ('Claude-User', r'Claude-User'), ('Applebot', r'Applebot'), ('YandexBot', r'YandexBot'),
        ('AhrefsBot', r'AhrefsBot'), ('SemrushBot', r'SemrushBot'), ('DuckDuckBot', r'DuckDuckBot'), ('Amazonbot', r'Amazonbot'),
        ('meta-externalagent', r'meta-externalagent'), ('facebookexternalhit', r'facebookexternalhit'), ('LinkedInBot', r'LinkedInBot'),
        ('Bytespider', r'Bytespider'), ('other bot', r'(?i)bot|crawl|spider')]
LINE = re.compile(r'^(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) (\S+) [^"]*" (\d{3}) (\S+) "[^"]*" "([^"]*)"')


def ptype(path):
    p = path.split('?')[0]
    if re.match(r'^/[a-z]{2}/course/', p): return 'cc/course'
    if p.startswith('/course/'): return 'course'
    if re.match(r'^/[a-z]{2}/category/', p): return 'cc/category'
    if p.startswith('/category/'): return 'category'
    if p.startswith('/default/'): return 'default/'
    if re.match(r'^/(applyonline|applycourse|[a-z]{2}/apply)', p): return 'apply'
    if p in ('/robots.txt', '/sitemap.xml', '/llms.txt'): return p
    if re.match(r'^/(assets|public|uploads|faculties)/|\.(css|js|png|jpe?g|webp|svg|ico|woff2?)$', p): return 'asset'
    if re.match(r'^/[a-z]{2}/?$', p): return 'cc-home'
    if p == '/': return 'home'
    return 'other'


tot = collections.Counter(); st = collections.defaultdict(collections.Counter); ty = collections.defaultdict(collections.Counter)
humans = collections.Counter(); n = 0; first = last = None; www = collections.Counter()
for line in open(sys.argv[1], errors='replace'):
    m = LINE.match(line)
    if not m:
        continue
    n += 1
    ip, ts, meth, path, status, size, ua = m.groups()
    first = first or ts; last = ts
    bot = next((name for name, rx in BOTS if re.search(rx, ua)), None)
    if bot:
        tot[bot] += 1; st[bot][status] += 1; ty[bot][ptype(path)] += 1
    else:
        humans[ptype(path)] += 1
print(json.dumps({'lines': n, 'from': first, 'to': last, 'bots': dict(tot.most_common()),
                  'status_by_bot': {b: dict(st[b]) for b in ('Googlebot', 'Bingbot', 'OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot', 'ClaudeBot', 'GPTBot', 'Applebot')},
                  'types_by_bot': {b: dict(ty[b].most_common(10)) for b in ('Googlebot', 'Bingbot', 'OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot', 'Applebot')},
                  'non_bot_types': dict(humans.most_common(12))}, indent=1))
