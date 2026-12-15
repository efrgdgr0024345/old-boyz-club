"""Exercise streaming imports, pagination and scores in a disposable installation."""
import json
from pathlib import Path
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time
import urllib.request

firms = int(sys.argv[1]) if len(sys.argv) > 1 else 200
assert firms >= 100
dense = 10000
source = 'https://example.org/annual#page=9'


def records():
    yield dict(type='person', id='1', name='Multiple Seats')
    yield dict(type='company', id='1', name='Large roster')
    for n in range(dense):
        yield dict(type='person', id=f'd{n}', name=f'Solo {n}')
        yield dict(type='membership', person_id=f'd{n}', company_id='1', year=2023, role='Director', source=source)
    for n in range(firms):
        code = f'firm-{n}'
        yield dict(type='company', id=code, name=f'Enterprise {n}', ticker=f'Z{n}', sector='Other')
        yield dict(type='membership', person_id='1', company_id=code, year=2023, role='Chair', source=source)
        for j in range(10):
            pid = f'p{n}-{j}'
            yield dict(type='person', id=pid, name=f'Worker {n} {j}')
            yield dict(type='membership', person_id=pid, company_id=code, year=2023, role='Director', source=source)
        yield dict(type='relationship', from_kind='company', from_id=code, label='invested in',
                   to_kind='company', to_id='1', observed='2022', source=source)


with tempfile.TemporaryDirectory() as tmp:
    root = Path(tmp)
    web = root / 'public'
    web.mkdir()
    shutil.copy('public/index.php', web)
    shutil.copy('snapshot.json', root)
    batch = root / 'batch.ndjson'
    with batch.open('w') as f:
        for row in records():
            print(json.dumps(row), file=f)
    cli = ['php', '-d', 'memory_limit=48M', str(web / 'index.php'), '--import-research']
    start = time.monotonic()
    with batch.open('r') as f:
        subprocess.run(cli, stdin=f, check=True)
    print(f'Import time {time.monotonic()-start:.2f}s')
    db = sqlite3.connect(root / 'data' / 'research.sqlite')
    def number(query):
        return db.execute(query).fetchone()[0]
    assert number("SELECT count(*) FROM entity WHERE kind='person'") == 58 + 1 + dense + firms*10
    assert number("SELECT count(*) FROM entity WHERE kind='company'") == 7 + 1 + firms
    assert number('SELECT count(*) FROM seat') == 67 + dense + firms*11
    assert number('SELECT count(*) FROM relation') == firms
    assert number('SELECT count(*) FROM tie') < 4*firms + 1000
    assert abs(number('SELECT sum(mass) FROM baseline')-1) < 1e-8
    expected = dense*(dense-1)//2 + 55*firms + 268
    print(f'{firms+8:,} companies, {59+dense+firms*10:,} people, {expected:,} colleague pairs')
    assert number('SELECT sum(a.size*(b.size-(t.a=t.b)))/2 FROM tie t JOIN cohort a ON a.id=t.a JOIN cohort b ON b.id=t.b') == expected
    db.close()
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        host = '127.0.0.1:%d' % sock.getsockname()[1]
    server = subprocess.Popen(['php','-d','memory_limit=48M','-S',host,'-t',str(web)],stderr=subprocess.DEVNULL)
    try:
        def page(query):
            began=time.monotonic()
            with urllib.request.urlopen('http://'+host+'/?'+query, timeout=30) as response:
                raw = response.read()
            assert len(raw)<200000, (query,len(raw))
            body = raw.decode()
            assert all(x not in body for x in ('Fatal error','Warning:', 'Deprecated:')), query
            if len(sys.argv)>1: print(f"{time.monotonic()-began:.3f}s {len(raw)} bytes {query}")
            return body

        for _ in range(100):
            try:
                assert 'BlueScope Steel' in page('')
                break
            except urllib.error.URLError:
                time.sleep(.03)
        assert 'Next →' in page('companies=1')
        assert 'Previous' in page('companies=1&firms=2')
        assert f'Enterprise {firms-1}' in page(f'companies=1&q=Z{firms-1}')
        assert 'Board records' in page('companies=1&entity=1&records=20')
        assert 'invested in' in page('companies=1&entity=1&links=3')
        assert 'Board service' in page('people=1&entity=1&records=2')
        assert 'Multiple Seats' in page('companies=1&compare=1&left=firm-1&right=firm-2')
        assert 'Not covered' in page('evidence=1')
        assert 'Next →' in page('people=1&company=1')
        assert 'Next →' in page('network=1&person=1&memberships=2')
        assert '9999 fellow directors' in page('network=1&person=d1')
        assert 'Default rank' in page('network=1&person=1&w%5Bfirm-1%5D=2')
        assert 'How PageRank works' in page('method=1&person=d1')
        assert f'{expected:,}' in page('stats=1')
        assert len(json.loads(page('suggest=1&q=Worker'))) == 6
        assert json.loads(page(f'suggest=1&q=p{firms-1}-9'))[0][-1] == f'p{firms-1}-9'
        assert json.loads(page('suggest=1')) == []
        print('PASS bounded directory, search, profile, comparison, network, custom score, method and stats')
    finally:
        server.terminate()
        server.wait()
