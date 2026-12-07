"""Checks the signed store feed (/asyntai/feed) against a real Sylius shop
with the standard demo data (sylius:install -s default).

Settings are written straight into the asyntai_config table, and shop data
is changed with SQL for a moment and put back after each check.

    SHOP_URL=http://127.0.0.1:8301 SQL_CMD="wsl -d Ubuntu-24.04 -e bash sql.sh 2.3.1" python test_feed.py

SQL_CMD is any command that runs one SQL statement (its last argument) on
the shop database and prints the result as tab-separated rows.
"""
import hashlib
import hmac
import json
import os
import shlex
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

URL = os.environ.get('SHOP_URL', 'http://127.0.0.1:8301').rstrip('/')
SQL_CMD = shlex.split(os.environ['SQL_CMD'])
FEED = URL + '/asyntai/feed'
PAGES = URL + '/asyntai/feed/pages'
TOKEN = 'b' * 48
OTHER = 'c' * 48

failures = 0


def check(name, ok, detail=''):
    global failures
    print(('  OK   ' if ok else '  FAIL ') + name + ('' if ok else '  ' + str(detail)[:500]))
    if not ok:
        failures += 1


def sql(statement):
    out = subprocess.run(SQL_CMD + [statement], check=True, capture_output=True, text=True).stdout
    return [line.split('\t') for line in out.strip().splitlines()[1:]] if out.strip() else []


def setting(key, value):
    if value is None:
        sql(f"DELETE FROM asyntai_config WHERE config_key='{key}'")
    else:
        sql(f"REPLACE INTO asyntai_config (config_key, config_value) VALUES ('{key}', '{value}')")


def signed(base, token=TOKEN, page='1', limit='100', ids='', ts=None, tamper=False):
    ts = str(int(time.time())) if ts is None else ts
    sig = hmac.new(token.encode(), f'page={page}&limit={limit}&ids={ids}&ts={ts}'.encode(), hashlib.sha256).hexdigest()
    if tamper:
        page = '2'
    return base + '?' + urllib.parse.urlencode({'page': page, 'limit': limit, 'ids': ids, 'ts': ts, 'sig': sig})


def get(url):
    try:
        with urllib.request.urlopen(url, timeout=180) as r:
            return r.status, json.loads(r.read().decode())
    except urllib.error.HTTPError as e:
        body = e.read().decode()
        try:
            return e.code, json.loads(body)
        except ValueError:
            return e.code, body[:300]


def status_of(url):
    try:
        with urllib.request.urlopen(url, timeout=120) as r:
            return r.status
    except urllib.error.HTTPError as e:
        return e.code


def all_products(limit='100'):
    first = get(signed(FEED, limit=limit))[1]
    items = list(first.get('products', []))
    for p in range(2, first.get('pages', 0) + 1):
        items += get(signed(FEED, page=str(p), limit=limit))[1].get('products', [])
    return first, items


def by_id(items, pid):
    return next((p for p in items if p['id'] == str(pid)), None)


print('Feed:', FEED)

for key in ('feed_token', 'pending_token', 'share', 'channel_code'):
    setting(key, None)
code, body = get(signed(FEED))
check('no token: 403', code == 403, (code, body))

setting('feed_token', TOKEN)
code, body = get(FEED)
check('unsigned: 403', code == 403, (code, body))
code, body = get(signed(FEED, token=OTHER))
check('wrong token: 403', code == 403, (code, body))
code, body = get(signed(FEED, ts=str(int(time.time()) - 900)))
check('old timestamp: 403', code == 403, (code, body))
code, body = get(signed(FEED, tamper=True))
check('changed query: 403', code == 403, (code, body))
code, body = get(signed(PAGES, token=OTHER))
check('pages, wrong token: 403', code == 403, (code, body))

# --- the catalogue ----------------------------------------------------------
channel = sql("SELECT id, code FROM sylius_channel WHERE enabled=1 ORDER BY id LIMIT 1")[0]
expected = int(sql(
    "SELECT COUNT(DISTINCT p.id) FROM sylius_product p JOIN sylius_product_channels pc ON pc.product_id=p.id "
    f"WHERE p.enabled=1 AND pc.channel_id={channel[0]}")[0][0])
first, items = all_products()
check('store name and currency', first.get('store', {}).get('name') and first['store'].get('currency'), first.get('store'))
check('pages_url on the same host', first.get('store', {}).get('pages_url') == PAGES, first.get('store'))
check(f'total = enabled products in {channel[1]} ({expected})', first.get('total') == expected, first.get('total'))
check('paging returns every product once', len(items) == expected and len({p['id'] for p in items}) == expected, len(items))
check('categories on page 1', len(first.get('categories', [])) > 0 and all(c.get('name') for c in first['categories']), first.get('categories'))
check('every product has a name, url and price',
      all(p.get('name') and p.get('url', '').startswith(URL) and isinstance(p.get('price'), (int, float)) for p in items),
      [p for p in items if not p.get('url') or 'price' not in p][:2])
sample = items[0]
check('product page opens (200)', status_of(sample['url']) == 200, sample['url'])
if sample.get('image_url'):
    check('product image opens (200)', status_of(sample['image_url']) == 200, sample['image_url'])
check('descriptions are plain text', all('<' not in p.get('description', '') for p in items), '')

# A disabled product disappears.
pid = sample['id']
sql(f"UPDATE sylius_product SET enabled=0 WHERE id={pid}")
_, after = all_products()
check('disabled product is not shared', by_id(after, pid) is None and len(after) == expected - 1, len(after))
sql(f"UPDATE sylius_product SET enabled=1 WHERE id={pid}")

# A product that is not in the channel disappears.
pid2 = items[1]['id']
sql(f"DELETE FROM sylius_product_channels WHERE product_id={pid2} AND channel_id={channel[0]}")
_, after = all_products()
check('product outside the channel is not shared', by_id(after, pid2) is None, len(after))
sql(f"INSERT INTO sylius_product_channels (product_id, channel_id) VALUES ({pid2}, {channel[0]})")

# Offer price: Sylius keeps the price before a promotion in original_price.
variant = sql(f"SELECT v.id FROM sylius_product_variant v WHERE v.product_id={pid} ORDER BY v.position, v.id LIMIT 1")[0][0]
pricing = sql(f"SELECT price, original_price FROM sylius_channel_pricing WHERE product_variant_id={variant} AND channel_code='{channel[1]}'")[0]
sql(f"UPDATE sylius_channel_pricing SET price=4000, original_price=5000 WHERE product_variant_id={variant} AND channel_code='{channel[1]}'")
code, body = get(signed(FEED, ids=pid))
rec = (body.get('products') or [{}])[0] if isinstance(body, dict) else {}
check('offer price: price 50.00, special 40.00', rec.get('price') == 50 and rec.get('special') == 40, rec)
orig = 'NULL' if pricing[1] in ('NULL', '') else pricing[1]
sql(f"UPDATE sylius_channel_pricing SET price={pricing[0]}, original_price={orig} WHERE product_variant_id={variant} AND channel_code='{channel[1]}'")

# Tracked stock: out of stock is said in words.
sql(f"UPDATE sylius_product_variant SET tracked=1, on_hand=0, on_hold=0 WHERE product_id={pid}")
code, body = get(signed(FEED, ids=pid))
rec = (body.get('products') or [{}])[0] if isinstance(body, dict) else {}
check('tracked stock 0: quantity 0, out of stock', rec.get('quantity') == 0 and rec.get('stock_status') == 'Out of stock', rec)
sql(f"UPDATE sylius_product_variant SET tracked=1, on_hand=7, on_hold=2 WHERE product_id={pid}")
code, body = get(signed(FEED, ids=pid))
rec = (body.get('products') or [{}])[0] if isinstance(body, dict) else {}
variants = int(sql(f"SELECT COUNT(*) FROM sylius_product_variant WHERE product_id={pid} AND enabled=1")[0][0])
check(f'tracked stock: on hand minus on hold ({5 * variants})', rec.get('quantity') == 5 * variants, rec.get('quantity'))
sql(f"UPDATE sylius_product_variant SET tracked=0, on_hand=0, on_hold=0 WHERE product_id={pid}")

# Lookup by id: only those, unknown ones left out.
code, body = get(signed(FEED, ids=f'{pid},{pid2},999999'))
check('lookup by id', code == 200 and sorted(p['id'] for p in body.get('products', [])) == sorted([pid, pid2]), body)

# --- shop information -------------------------------------------------------
code, body = get(signed(PAGES))
titles = [i['title'] for i in body.get('items', [])] if isinstance(body, dict) else []
check('pages: shipping, payment, contact', code == 200 and titles == ['Shipping methods', 'Payment methods', 'Contact'], titles)
text = '\n'.join(i['content'] for i in body.get('items', [])) if isinstance(body, dict) else ''
fees = sql("SELECT COUNT(*) FROM sylius_shipping_method WHERE is_enabled=1")[0][0]
check(f'shipping fees are listed ({fees} enabled methods)', text.count(first['store']['currency']) >= int(fees), text[:300])

# --- the pending token, sharing off, the channel ------------------------------
setting('pending_token', OTHER)
code, body = get(signed(FEED, token=OTHER, limit='1'))
check('pending token accepted', code == 200 and body.get('total') == expected, (code, body.get('total') if isinstance(body, dict) else body))
setting('pending_token', None)

setting('share', '0')
code, body = get(signed(FEED))
check('sharing off: still connected, empty catalogue', code == 200 and body.get('total') == 0 and body.get('products') == [], body)
code, body = get(signed(PAGES))
check('sharing off: empty pages, so Asyntai removes them', code == 200 and body.get('items') == [], body)
setting('share', '1')

second = sql("SELECT id, code FROM sylius_channel WHERE enabled=1 ORDER BY id LIMIT 1 OFFSET 1")
if second:
    setting('channel_code', second[0][1])
    currency = sql(f"SELECT c.code FROM sylius_channel ch JOIN sylius_currency c ON c.id=ch.base_currency_id WHERE ch.id={second[0][0]}")[0][0]
    code, body = get(signed(FEED, limit='1'))
    check(f'channel {second[0][1]}: its own currency ({currency})', code == 200 and body.get('store', {}).get('currency') == currency, body.get('store') if isinstance(body, dict) else body)
    setting('channel_code', None)

print()
print('FAILED: %d' % failures if failures else 'ALL PASSED')
sys.exit(1 if failures else 0)
