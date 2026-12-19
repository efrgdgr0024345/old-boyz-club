import hashlib
import os
import re
import shutil
import subprocess
import tempfile
import urllib.request
from hmac import compare_digest

PDF = re.compile(r"^https://announcements\.asx\.com\.au/asxpdf/[0-9]{8}/pdf/[a-z0-9]+\.pdf$")
STORED = re.compile(
    r"https://[a-z0-9-]+\.[a-z0-9]+\.digitaloceanspaces\.com/"
    r"asx/[0-9]{4}/[A-Z0-9]{2,6}/([a-f0-9]{64})\.pdf\?X-Amz-Algorithm=AWS4-HMAC-SHA256&"
    r"[a-zA-Z0-9%&=._-]+&X-Amz-Signature=[a-f0-9]{64}"
)
BOARD = re.compile(r"\bboard\b", re.I)
DIRECTOR = re.compile(r"director", re.I)
ATTEND = re.compile(r"attend|meetings of|meetings held|directors.{0,3} meetings", re.I)
LIMIT = 80_000_000


class Refuse(Exception):
    pass


class NoRedirect(urllib.request.HTTPErrorProcessor):
    def http_response(self, request, response):
        if response.status in (301, 302, 303, 307, 308):
            raise Refuse("Redirect refused")
        return response

    https_response = http_response


def main(args):
    try:
        return read(args if isinstance(args, dict) else {})
    except Refuse as error:
        return {"error": str(error)}
    except Exception:
        return {"error": "The reader failed."}


def read(args):
    secret = os.environ.get("OBC_READER_SECRET", "")
    if not isinstance(secret, str) or secret == "":
        stored = args.get("OBC_READER_SECRET", "")
        secret = stored if isinstance(stored, str) else ""
    given = args.get("secret", "")
    if not secret or not isinstance(given, str) or not compare_digest(given, secret):
        raise Refuse("The reader secret did not match.")
    url = args.get("stored_url") or args.get("url", "")
    if not isinstance(url, str):
        raise Refuse("Unapproved source")
    stored = STORED.fullmatch(url)
    if not stored and PDF.fullmatch(url) is None:
        raise Refuse("Unapproved source")
    binary = bundled_binary()
    data = download(url)
    if stored and hashlib.sha256(data).hexdigest() != stored.group(1):
        raise Refuse("Stored report checksum mismatch")
    return extract(data, binary)


def extract(data, binary):
    if data[:5] != b"%PDF-":
        raise Refuse("Document is not a PDF")
    with tempfile.TemporaryDirectory() as tmp:
        pdf = os.path.join(tmp, "report.pdf")
        txt = os.path.join(tmp, "report.txt")
        with open(pdf, "wb") as handle:
            handle.write(data)
        run = subprocess.run([binary, "-raw", "-f", "1", "-l", "450", pdf, txt], capture_output=True, timeout=120, env=reader_env())
        if run.returncode != 0 or not os.path.isfile(txt) or os.path.getsize(txt) > 16_000_000:
            raise Refuse("Could not read PDF text")
        with open(txt, "r", errors="replace") as handle:
            text = handle.read()
        # Raw extraction sometimes joins entire name columns (e.g. StephenJohns).
        # Retain the original and offer the same page with spacing restored.
        alternate = []
        for number, page in enumerate(text.split("\f"), 1):
            if (len(alternate) >= 3 or number > 450):
                break
            if not (BOARD.search(page) and DIRECTOR.search(page) and ATTEND.search(page)):
                continue
            if len(re.findall(r"^[A-Z][a-z]+[A-Z][a-z]+ +[0-9]{1,2} +[0-9]{1,2}\b", page, re.M)) < 5:
                continue
            try:
                layout = subprocess.run([binary, "-layout", "-f", str(number), "-l", str(number), pdf, "-"],
                                        capture_output=True, timeout=10, env=reader_env())
                if layout.returncode == 0:
                    alternate.append((number, layout.stdout.decode(errors="replace")))
            except subprocess.TimeoutExpired:
                continue
    pages = []
    profiles = []
    used = 0
    truncated = False
    for number, page in enumerate(text.split("\f"), start=1):
        if number > 450:
            break
        if page.strip() == "":
            continue
        if BOARD.search(page) is None or DIRECTOR.search(page) is None or ATTEND.search(page) is None:
            if re.search(r"qualifications:|biography:|^Skills and experience\s*$", page, re.I | re.M):
                profiles.append((number, page))
            continue
        size = len(page.encode())
        if len(pages) >= 80 or used + size > 900_000:
            truncated = True
            break
        pages.append({"n": number, "text": page})
        used += size
    for number, page in alternate + profiles:
        size = len(page.encode())
        if len(pages) >= 80 or used + size > 900_000:
            truncated = True
            break
        pages.append({"n": number, "text": page})
        used += size
    result = {"sha256": hashlib.sha256(data).hexdigest(), "bytes": len(data), "pages": pages}
    if truncated:
        result["truncated"] = True
    return result


def bundled_binary():
    here = os.path.dirname(os.path.abspath(__file__))
    local = os.path.join(here, "pdftotext")
    if os.path.isfile(local):
        os.chmod(local, 0o755)
        return local
    found = shutil.which("pdftotext")
    if found:
        return found
    raise Refuse("pdftotext is not in the function package.")


def reader_env():
    env = os.environ.copy()
    libdir = os.path.join(os.path.dirname(os.path.abspath(__file__)), "lib")
    if os.path.isdir(libdir):
        old = env.get("LD_LIBRARY_PATH", "")
        env["LD_LIBRARY_PATH"] = libdir + ((":" + old) if old else "")
    return env


def download(url):
    opener = urllib.request.build_opener(NoRedirect)
    request = urllib.request.Request(
        url,
        headers={"User-Agent": "FinancialTies/1.0"},
    )
    try:
        with opener.open(request, timeout=60) as response:
            if response.status != 200:
                raise Refuse("Source returned HTTP %s" % response.status)
            chunks = []
            size = 0
            while True:
                chunk = response.read(256 * 1024)
                if not chunk:
                    break
                size += len(chunk)
                if size > LIMIT:
                    raise Refuse("Source exceeds download limit")
                chunks.append(chunk)
    except Refuse:
        raise
    except Exception:
        raise Refuse("Connection failed or response incomplete")
    data = b"".join(chunks)
    if not data:
        raise Refuse("Connection failed or response incomplete")
    return data
