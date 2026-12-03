"""HTTP acceptance against the private local WordPress CI server."""
import csv
import http.cookiejar
import io
import json
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zipfile
from html.parser import HTMLParser

BASE = "http://127.0.0.1:8098"
UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36"

def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def call(opener, path, data=None, headers=None, raw=None):
    h = {"User-Agent": UA, **(headers or {})}
    if data is not None:
        raw = urllib.parse.urlencode(data).encode()
        h["Content-Type"] = "application/x-www-form-urlencoded"
    req = urllib.request.Request(BASE + path, data=raw, headers=h)
    try:
        with opener.open(req, timeout=40) as r:
            return r.status, r.read(), dict(r.headers)
    except urllib.error.HTTPError as e:
        return e.code, e.read(), dict(e.headers)

def check(b, msg):
    if not b:
        raise AssertionError(msg)

class Forms(HTMLParser):
    def __init__(self):
        super().__init__()
        self.fields = None
        self.forms = []
        self.report = None
    def handle_starttag(self, tag, attrs):
        d = dict(attrs)
        if tag == "div" and d.get("id") == "wpvs-dashboard-report":
            self.report = d
        if tag == "form":
            self.fields = {}
        if tag == "input" and self.fields is not None and d.get("name"):
            self.fields[d["name"]] = d.get("value", "")
    def handle_endtag(self, tag):
        if tag == "form" and self.fields is not None:
            self.forms.append(self.fields)
            self.fields = None

def parse(body):
    p = Forms()
    p.feed(body.decode("utf-8", errors="replace"))
    return p

def nonce(body, action):
    forms = parse(body).forms
    return next(f["_wpnonce"] for f in forms if f.get("action") == action and "_wpnonce" in f)

def track():
    c = client()
    for _ in range(50):
        try:
            call(c, "/wp-login.php")
            break
        except OSError:
            time.sleep(.2)
    else:
        raise AssertionError("HTTP server did not start")
    status, body, _ = call(c, "/wp-admin/admin-ajax.php", {"action": "wpvs_track", "path": "/"}, {"Origin": "https://invalid.example"})
    check(status == 403 and not json.loads(body)["success"], "foreign origin must fail")
    for data in [
        {"action": "wpvs_track", "path": "/", "referrer": "https://yandex.ru/"},
        {"action": "wpvs_goal", "path": "/", "goal": "tool_start"},
        {"action": "wpvs_goal", "path": "/", "goal": "tool_success"},
    ]:
        status, body, _ = call(c, "/wp-admin/admin-ajax.php", data, {"Origin": BASE})
        check(status == 200 and json.loads(body)["success"], "HTTP tracking " + str(status) + " " + body[:200].decode(errors="replace"))

def admin():
    c = client()
    call(c, "/wp-login.php")
    status, body, _ = call(c, "/wp-login.php", {"log":"wpvsadmin","pwd":"isolated-test-password","wp-submit":"Log In","redirect_to":BASE+"/wp-admin/","testcookie":"1"})
    check(status == 200 and b"wp-admin-bar" in body, "admin login")
    return c

def page(c, name):
    status, body, _ = call(c, "/wp-admin/admin.php?page=" + name)
    check(status == 200 and b"wpvs-wrap" in body, "admin page " + name)
    return body

def multipart(fields, content):
    boundary = "wpvs-" + uuid.uuid4().hex
    b = bytearray()
    for k,v in fields.items():
        b.extend(("--"+boundary+"\r\nContent-Disposition: form-data; name=\""+k+"\"\r\n\r\n"+v+"\r\n").encode())
    b.extend(("--"+boundary+"\r\nContent-Disposition: form-data; name=\"wpvs_import_file\"; filename=\"ci.ndjson\"\r\nContent-Type: application/x-ndjson\r\n\r\n").encode())
    b.extend(content)
    b.extend(("\r\n--"+boundary+"--\r\n").encode())
    return bytes(b), "multipart/form-data; boundary="+boundary

def compact():
    c = admin()
    for name in ["wp-visit-stats-goals","wp-visit-stats-virtual-goals","wp-visit-stats-funnels","wp-visit-stats-settings"]:
        page(c,name)
    body = page(c, "wp-visit-stats")
    d = parse(body).report
    check(d is not None, "dashboard container")
    q = urllib.parse.urlencode({"action":"wpvs_dashboard_report","nonce":d["data-nonce"],"wpvs_from":d["data-from"],"wpvs_to":d["data-to"],"refresh":"1"})
    status, result, _ = call(c, "/wp-admin/admin-ajax.php?"+q)
    check(status == 200 and json.loads(result)["success"], "actual dashboard AJAX")
    check("wpvs-chart" in json.loads(result)["data"]["html"], "dashboard chart")
    # Unauthorized administrator endpoints must not expose statistics.
    status, _, _ = call(client(), "/wp-admin/admin-ajax.php?"+q)
    check(status != 200, "anonymous dashboard denied")
    transfer = page(c,"wp-visit-stats-transfer")
    status, data, _ = call(c,"/wp-admin/admin-post.php",{"action":"wpvs_export_data","_wpnonce":nonce(transfer,"wpvs_export_data")})
    check(status == 200, "NDJSON download")
    rows = [json.loads(l) for l in data.splitlines()]
    check(rows[0]["format"]=="wp-visit-stats-ndjson" and len(rows)==7, "full transfer contains 6 records")
    check(sum(r.get("type")=="event" for r in rows)==2, "exported views")
    transfer = page(c,"wp-visit-stats-transfer")
    raw, ct = multipart({"action":"wpvs_import_data","_wpnonce":nonce(transfer,"wpvs_import_data")},data)
    status, result, _ = call(c,"/wp-admin/admin-post.php",headers={"Content-Type":ct},raw=raw)
    check(status == 200 and "Импорт завершён" in result.decode(), "multipart import completed")
    analytics = page(c,"wp-visit-stats-analytics-export")
    status, data, _ = call(c,"/wp-admin/admin-post.php",{"action":"wpvs_export_analytics","_wpnonce":nonce(analytics,"wpvs_export_analytics"),"from":d["data-from"],"to":d["data-to"],"detailed":"1","virtual":"1"})
    check(status == 200, "analytics download")
    with zipfile.ZipFile(io.BytesIO(data)) as z:
        period = next(csv.DictReader(io.StringIO(z.read("period.csv").decode("utf-8-sig"))))
        check(int(period["views"])==2 and int(period["visitors"])==2, "analytics totals")
        check("goals.csv" in z.namelist(), "goal export")
    print("OK: actual admin pages, authenticated AJAX, NDJSON download and multipart duplicate import, analytics ZIP")

track()
if sys.argv[1]=="compact":
    compact()
print("OK: HTTP stage "+sys.argv[1])
