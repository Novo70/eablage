"""Simulate the Android share POST and confirmation against the disposable web image."""
from http.cookiejar import CookieJar
from html.parser import HTMLParser
import sys
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor, Request
from uuid import uuid4


class Confirmation(HTMLParser):
    def __init__(self):
        super().__init__()
        self.fields = {}

    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        if tag == 'input' and values.get('type') == 'hidden':
            self.fields[values['name']] = values['value']


url = sys.argv[1].rstrip('/') + '/teilen.php'
session = build_opener(HTTPCookieProcessor(CookieJar()))
boundary = uuid4().hex
payload = (f'--{boundary}\r\nContent-Disposition: form-data; name="dateien[]"; filename="Beleg.pdf"\r\n'
           f'Content-Type: application/pdf\r\n\r\n%PDF-1.4\n%%EOF\r\n--{boundary}--\r\n').encode()
request = Request(url, data=payload, headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
with session.open(request, timeout=5) as response:
    cookie = response.headers['Set-Cookie'].lower()
    assert 'httponly' in cookie and 'samesite=lax' in cookie, cookie
    form = Confirmation()
    form.feed(response.read().decode())
    assert set(form.fields) == {'aktion_token', 'batch'}
with session.open(url + '?aktion=bestaetigen', urlencode(form.fields).encode(), timeout=5) as response:
    assert 'Beleg.pdf – In die Inbox übernommen.' in response.read().decode()
