#!/usr/bin/env python3
"""Private WPVS benchmark: fresh local Docker DB, no published ports or uploads."""
import argparse
import json
import os
import re
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile
import time
import uuid
import zipfile

IMAGES = {"mysql": "mysql:8.4", "mariadb": "mariadb:10.11"}
DOCKERFILE = """FROM php:8.2-cli
RUN docker-php-ext-install mysqli
"""
MAX_BYTES = 8 * 1024**3

def extract(source, target):
    if zipfile.is_zipfile(source):
        with zipfile.ZipFile(source) as z:
            members = [i for i in z.infolist() if not i.is_dir()
                       and not i.filename.startswith("__MACOSX/")
                       and not Path(i.filename).name.startswith("._")
                       and i.filename.lower().endswith(".ndjson")]
            if len(members) != 1:
                raise ValueError("ZIP must contain exactly one NDJSON export")
            m = members[0]
            if m.file_size > MAX_BYTES or stat.S_ISLNK(m.external_attr >> 16):
                raise ValueError("Unsupported archive member")
            with z.open(m) as src, target.open("xb") as dst:
                shutil.copyfileobj(src, dst, 1024 * 1024)
    else:
        if source.stat().st_size > MAX_BYTES:
            raise ValueError("NDJSON exceeds 8 GiB limit")
        with source.open("rb") as src, target.open("xb") as dst:
            shutil.copyfileobj(src, dst, 1024 * 1024)
    with target.open("rb") as f:
        header = json.loads(f.readline(65536))
        if header.get("format") != "wp-visit-stats-ndjson" or header.get("schema") != 1:
            raise ValueError("Unsupported NDJSON header")
    target.chmod(0o600)

def docker(*args, **kw):
    return subprocess.run(["docker", *args], check=True, **kw)

def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("export", type=Path, help="Local ZIP or NDJSON export")
    p.add_argument("--engine", choices=IMAGES, default="mariadb")
    p.add_argument("--profile", choices=["narrow", "baseline"], default="narrow")
    p.add_argument("--site-host", default="convertico.ru", help="Original site hostname for first-touch attribution")
    p.add_argument("--reference", type=Path, help="Optional independent report-audit JSON; requires exact totals and range")
    p.add_argument("--output", type=Path, default=Path("wpvs-private-result.json"))
    args = p.parse_args()
    if not re.fullmatch(r'[A-Za-z0-9.-]{1,190}', args.site_host):
        p.error('Use a hostname without protocol, path or port')
    root = Path(__file__).resolve().parents[2]
    source = args.export.resolve(strict=True)
    output = args.output.resolve()
    if output.exists():
        p.error("Output already exists; choose a fresh path")
    if not (root / "tests/performance/storage-v2.php").is_file():
        p.error("Run from the full development repository, not the plugin ZIP")
    if not shutil.which("docker"):
        p.error("Docker with a running local engine is required")
    # Reject remote Docker contexts: the input must never be copied to a remote daemon.
    ctx = json.loads(docker("context", "inspect", capture_output=True, text=True).stdout)
    host = os.environ.get("DOCKER_HOST") or ctx[0]["Endpoints"]["docker"]["Host"]
    if not host.startswith(("unix://", "npipe://")) or os.environ.get("DOCKER_CONTEXT") not in (None, "", ctx[0]["Name"]):
        p.error("Only a local Unix socket or Windows named pipe Docker engine is allowed")
    token = "wpvs-local-" + uuid.uuid4().hex[:12]
    db, net, volume, image = token+"-db", token+"-net", token+"-data", token+"-php"
    # Download/build runtime images before introducing any input or result mounts.
    docker("pull", IMAGES[args.engine])
    docker("build", "-t", image, "-", input=DOCKERFILE, text=True)
    try:
        with tempfile.TemporaryDirectory(prefix="wpvs-private-") as temp:
            temp = Path(temp)
            raw = temp / "input.ndjson"
            extract(source, raw)
            outdir = temp / "result"
            outdir.mkdir(mode=0o700)
            try:
                docker("network", "create", "--internal", net)
                docker("volume", "create", volume)
                docker("run", "-d", "--name", db, "--network", net,
                       "--network-alias", "wpvs-db", "-e", "MYSQL_ROOT_PASSWORD=wpvs-test",
                       "-e", "MYSQL_ROOT_HOST=%", "-e", "MYSQL_DATABASE=wpvs",
                       "--mount", f"type=volume,source={volume},target=/var/lib/mysql",
                       IMAGES[args.engine])
                deadline = time.monotonic() + 180
                while time.monotonic() < deadline:
                    ready = subprocess.run(["docker","exec",db,"mysqladmin","ping","-h","127.0.0.1","-pwpvs-test"],
                                           stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
                    if ready.returncode == 0:
                        # TCP ping may return success on authentication failure; check actual DB.
                        q = subprocess.run(["docker","exec",db,"mysql","-uroot","-pwpvs-test","wpvs","-e","SELECT 1"],
                                           stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
                        if q.returncode == 0:
                            break
                    time.sleep(2)
                else:
                    raise RuntimeError("Disposable database did not initialize")
                docker("run", "--rm", "--name", token+"-bench", "--network", net,
                       "--mount", f"type=bind,source={root},target=/repo,readonly",
                       "--mount", f"type=bind,source={raw},target=/input.ndjson,readonly",
                       "--mount", f"type=bind,source={outdir},target=/result",
                       "-e","WPVS_BENCH_DB_HOST=wpvs-db","-e","WPVS_BENCH_NDJSON=/input.ndjson",
                       "-e","WPVS_BENCH_RESULT=/result/result.json",
                       "-e",f"WPVS_BENCH_PROFILE={args.profile}","-e","WPVS_BENCH_FOCUS=all",
                       "-e",f"WPVS_BENCH_SITE_HOST={args.site_host}",
                       image,"php","/repo/tests/performance/storage-v2.php")
                data = json.loads((outdir/"result.json").read_text())
                if data.get("dataset") != "private-export" or not data.get("full_row_verification") or not data.get("report_parity"):
                    raise RuntimeError("Full verification not confirmed")
                if args.reference:
                    reference = json.loads(args.reference.read_text(encoding="utf-8"))
                    expected = {"events": reference["reports"]["period"]["metrics"],
                                "goals": reference["reports"]["goals_summary"]["metrics"]}
                    match = (reference.get("all_match") is True
                             and reference.get("source_counts") == data["counts"]
                             and reference.get("period") == [data["from"], data["to"]]
                             and expected == data["period_totals"])
                    data["independent_reference_match"] = match
                # Exclusive creation: never overwrite existing user files.
                with output.open("x", encoding="utf-8") as f:
                    json.dump(data, f, ensure_ascii=False, indent=2)
                print("Verified aggregate benchmark:", output)
                if args.reference and not data["independent_reference_match"]:
                    raise RuntimeError("Independent reference differs; inspect aggregate result")
            finally:
                for command in [("rm","-f",token+"-bench"),("rm","-f",db),("volume","rm",volume),("network","rm",net)]:
                    subprocess.run(["docker",*command],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    finally:
        subprocess.run(["docker","image","rm",image],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
if __name__ == "__main__":
    try:
        main()
    except (ValueError, RuntimeError, OSError, subprocess.CalledProcessError) as e:
        print("Private benchmark stopped:", type(e).__name__, file=sys.stderr)
        sys.exit(1)
