"""Send a previously queued issuer report to Financial Ties through MCP."""
import argparse
import base64
import hashlib
import json
import re
from pathlib import Path
from urllib.request import HTTPRedirectHandler, Request, build_opener


class DirectOnly(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def connect(token):
    if not re.fullmatch('[a-f0-9]{64}', token):
        raise ValueError("Invalid agent token format")
    client = build_opener(DirectOnly())
    headers = {'Authorization': 'Bearer ' + token, 'Content-Type': 'application/json',
               'Accept': 'application/json, text/event-stream'}

    def rpc(method, params, notify=False):
        message = dict(jsonrpc="2.0", method=method, params=params)
        if not notify:
            message["id"] = 1
        req = Request("https://easyai.com.au/boysclub/loader.php?mcp=1",
                      json.dumps(message, separators=(',', ':')).encode(), headers)
        with client.open(req, timeout=150) as response:
            if not notify:
                return json.load(response)['result']

    rpc('initialize', dict(protocolVersion='2025-06-18', capabilities={},
                           clientInfo=dict(name='report-upload', version='1')))
    rpc('notifications/initialized', {}, True)
    if 'upload_pdf' not in {t['name'] for t in rpc('tools/list', {})['tools']}:
        raise RuntimeError("Upload permission required under Workspace → Agents")
    return rpc


def upload(rpc, symbol, year, url, path, chunk_size=4500000):
    size = path.stat().st_size
    if not 10 <= size <= 80000000 or not 5 <= chunk_size <= 4500000:
        raise ValueError("Invalid file or chunk size")
    digest = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1048576), b''):
            digest.update(block)
        meta = dict(symbol=symbol, year=year, pdf=url, bytes=size, sha256=digest.hexdigest())
        stream.seek(0)
        while data := stream.read(chunk_size):
            args = dict(meta, offset=stream.tell()-len(data), data=base64.b64encode(data).decode())
            result = rpc('tools/call', dict(name='upload_pdf', arguments=args))
            text = result['content'][0]['text']
            if result.get('isError'):
                raise RuntimeError(text)
            receipt = json.loads(text)
            if receipt.get('stored') is True:
                if any(receipt.get(k) != meta[k] for k in ('symbol','year','sha256','bytes')):
                    raise RuntimeError("Receipt mismatch")
                return receipt
            if receipt.get('offset') != stream.tell():
                raise RuntimeError("Unexpected upload offset")
    raise RuntimeError("No storage confirmation")


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('symbol')
    parser.add_argument('year', type=int)
    parser.add_argument('url')
    parser.add_argument('file', type=Path)
    parser.add_argument('--token-file', type=Path, required=True)
    parser.add_argument('--chunk-size', type=int, default=4500000)
    args = parser.parse_args()
    connection = connect(args.token_file.read_text().strip())
    print(json.dumps(upload(connection, args.symbol.upper(), args.year, args.url, args.file, args.chunk_size)))
