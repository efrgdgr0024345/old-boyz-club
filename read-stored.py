"""Read one archived report from the live Workspace with a trusted local Poppler."""
import argparse
import getpass
import hashlib
import http.cookiejar
import json
from pathlib import Path
import re
import runpy
import shutil
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor

URL = "https://easyai.com.au/boysclub/loader.php"
reader = runpy.run_path(str(Path(__file__).parent / "functions/read/packages/pdf/read/__main__.py"))
session = build_opener(HTTPCookieProcessor(http.cookiejar.CookieJar()))


def request(query="", **fields):
    payload = urlencode(fields).encode() if fields else None
    with session.open(URL + query, payload, timeout=100) as response:
        return response.read(reader["LIMIT"] + 1)


def csrf(query, name="csrf"):
    page = request(query).decode()
    return re.search('name="' + name + '" value="([^"]+)"', page)[1]


def process(symbol, year, enrich=False):
    jobs = json.loads(request("?crawler=1&export=1"))["jobs"]
    for job in jobs:
        if job["symbol"] == symbol and job["year"] == year:
            break
    else:
        raise SystemExit("Company and year not in queue")
    if not job["object"] or job["stage"] != "extract" or job["status"] not in (("found",) if enrich else ("pending", "gap")):
        raise SystemExit("No stored PDF awaiting extraction")
    fields = dict(csrf=csrf("?crawler=1"), year=year, place=job["place"])
    pdf = request("?crawler=1", task="fetch", **fields)
    if len(pdf) > reader["LIMIT"] or hashlib.sha256(pdf).hexdigest() != job["digest"]:
        raise SystemExit("Stored PDF checksum or size mismatch")
    print(symbol, year, len(pdf), "bytes verified", flush=True)
    result = reader["extract"](pdf, shutil.which("pdftotext"))
    reply = request("?crawler=1", task="reading", enrich=int(enrich), reading=json.dumps(result, ensure_ascii=False), **fields)
    print("Accepted", json.loads(reply)["ok"])


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("symbol")
    parser.add_argument("year", type=int)
    parser.add_argument("--enrich", action="store_true", help="Fill gaps in an already extracted report")
    args = parser.parse_args()
    if not shutil.which("pdftotext"):
        raise SystemExit("Install Poppler first")
    request(pin_action="login", pin_csrf=csrf("?crawler=1", "pin_csrf"), pin=getpass.getpass())
    try:
        process(args.symbol.upper(), args.year, args.enrich)
    finally:
        request(pin_action="logout", pin_csrf=csrf("?pin=manage", "pin_csrf"))
