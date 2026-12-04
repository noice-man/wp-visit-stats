#!/usr/bin/env python3
"""Generate a small, entirely synthetic export; no user data."""
import hashlib
import json
import sys
import zipfile

def sha(s):
    return hashlib.sha256(s.encode()).hexdigest()

with zipfile.ZipFile(sys.argv[1], "w", zipfile.ZIP_DEFLATED) as z:
    with z.open("fixture.ndjson", "w") as out:
        def line(x):
            out.write((json.dumps(x, ensure_ascii=False) + "\n").encode())
        line({"format": "wp-visit-stats-ndjson", "schema": 1})
        for kind in ("event", "goal"):
            for i in (9, 2, 17, 44):
                d = dict(event_uid=sha(kind+str(i)), created_at="2026-12-01 10:00:00",
                         local_day="2026-12-01", visitor_hash=sha("v"+str(i%2)),
                         visitor_key=sha("pv"+str(i%2)), session_hash=sha("s"+str(i)),
                         session_key=sha("ps"+str(i)), post_id=1, path="/test/")
                if kind=="event":
                    d.update(ref_domain="yandex.ru", utm_source="", utm_medium="", utm_campaign="", device="desktop", browser="Chrome")
                else:
                    d.update(goal_name="tool_start", counter_id=123, source="metrika")
                line({"type":kind,"source_row_id":i,"data":d})
    z.writestr("__MACOSX/._fixture.ndjson", "synthetic metadata")
