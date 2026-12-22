"""Exercise a single-file deployment against local GitHub responses."""
import base64
import hashlib
import http.cookiejar
import json
import os
from pathlib import Path
import re
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile

with tempfile.TemporaryDirectory() as tmp:
    root = Path(tmp)
    web = root / 'web'
    web.mkdir()
    # Substitute only transport and hosting account discovery in the test copy.
    code = Path('loader.php').read_text()
    code = code.replace('ObcInstaller::autoStorage($_SERVER, __FILE__)', 'ObcInstaller::autoStorage($_SERVER, __FILE__, dirname(__DIR__))')
    code = code.replace('for ($redirect = 0;', """
        $file = match (true) {
            str_contains($url, '/check-runs') => 'checks',
            str_contains($url, '/contents/') => 'contents',
            str_contains($url, '/zipball/') => 'archive',
            default => 'commit'
        };
        return file_get_contents(dirname(__DIR__).'/'.$file);
        for ($redirect = 0;""")
    assert "return file_get_contents(dirname(__DIR__)" in code
    loader = web / 'loader.php'
    loader.write_text(code)
    sha = 'a' * 40

    def fixture(updated, valid=True):
        files = {name: Path(name).read_bytes() for name in ['public/index.php', 'snapshot.json']}
        digest = lambda data: hashlib.sha256(data).hexdigest()
        manifest = dict(version=2, files={k: digest(v) for k, v in files.items()},
                        bootstrap=dict(path='loader.php', sha256=digest(updated)))
        raw = json.dumps(manifest).encode()
        (root / 'commit').write_text(json.dumps(dict(sha=sha)))
        (root / 'checks').write_text(json.dumps(dict(check_runs=[dict(
            name='board-directory', head_sha=sha, status='completed', conclusion='success',
            app=dict(slug='github-actions'))])))
        (root / 'contents').write_text(json.dumps(dict(content=base64.b64encode(raw).decode())))
        with zipfile.ZipFile(root / 'archive', 'w') as archive:
            files['loader.php'] = updated if valid else b'corrupt'
            files['release-manifest.json'] = raw
            for name, data in files.items():
                archive.writestr('efrgdgr0024345-old-boyz-club-'+sha[:7]+'/'+name, data)

    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        host = '127.0.0.1:%d' % sock.getsockname()[1]
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(query='', status=200, **fields):
        data = urllib.parse.urlencode(fields).encode() if fields else None
        try:
            response = opener.open('http://'+host+'/loader.php'+query, data, timeout=60)
        except urllib.error.HTTPError as exc:
            response = exc
        body = response.read().decode()
        assert response.code == status, (response.code, re.sub('<[^>]+>', '', body)[-900:])
        return body

    def token(body, name='pin_csrf'):
        return re.search('name="'+name+'" value="([a-f0-9]+)"', body)[1]

    server = subprocess.Popen(['php', '-d', 'sys_temp_dir='+tmp, '-S', host, '-t', str(web)],
                              env={**os.environ, 'OBC_LOCAL_DEV':'1'},
                              stderr=subprocess.DEVNULL)
    try:
        for _ in range(100):
            try:
                page = request()
                break
            except urllib.error.URLError:
                time.sleep(.03)
        assert 'Set your PIN' in page
        pin = '012345'
        page = request(pin_action='setup', pin_csrf=token(page), pin=pin, pin_confirm=pin)
        assert 'PIN saved' in page and 'Enter your PIN' in request()
        page = request(pin_action='login', pin_csrf=token(request()), pin='111111', status=401)
        assert 'Incorrect PIN' in page
        page = request(pin_action='login', pin_csrf=token(page), pin=pin)
        assert 'Check GitHub' in page
        for number, valid in [(1, True), (2, False), (2, True)]:
            sha = str(number)*40
            updated = (code+'\n// version '+str(number)+'\n').encode()
            fixture(updated, valid)
            old = loader.read_bytes()
            page = request('?installer=1', action='check', csrf=token(page, 'csrf'))
            assert sha in page
            events = request('?installer=1&stream=1', action='install', sha=sha, csrf=token(page, 'csrf'))
            result = json.loads(events.splitlines()[-1])
            assert result['event'] == ('complete' if valid else 'error'), result
            assert loader.read_bytes() == (updated if valid else old)
            assert 'BlueScope Steel' in request() and 'Mike Henry' in request('?archive=1')
            stats = request('?stats=1')
            assert 'Stats &amp; sources' in stats and 'No refresh counters' in stats
            assert stats.count('Board page ↗') == 2 and stats.count('PDF pages') == 4
            assert 'bhp_2024.pdf#page=102' in stats and 'ASX via Markit' in stats
            assert '10 requests per second' in stats and '48 requests per hour' in stats
            assert '49 dated appointments' in stats and '18 undated seats excluded' in stats
            assert 'Female 5 · Male 8' in stats and 'Female 40% · Male 60%' in stats
            if number == 1:
                url = '?network=1&person=michelle-hinchliffe&flow=85'
                profile = request(url)
                review = dict(appointment=token(profile,'appointment'),csrf=token(profile,'csrf'),
                              gender='female', source='https://example.org/fixture')
                request(url,status=403,**dict(review,csrf='bad'))
                request(url,status=422,**dict(review,source=''))
                request(url,status=422,**dict(review,gender='invalid'))
                saved_review = request(url,**review)
                assert 'Review saved.' in saved_review and 'https://example.org/fixture' in saved_review
                assert profile.split('class="score"')[1].split("\n")[0] == saved_review.split('class="score"')[1].split("\n")[0]
            assert '<strong>1</strong>Female' in request('?stats=1')
            if number==2 and valid:
                profile = request(url)
                request(url,**dict(review,csrf=token(profile,'csrf'),gender='unknown',source=''))
                assert '<strong>49</strong>Unreported' in request('?stats=1')
            method = request('?method=1&person=michelle-hinchliffe&flow=85&w%5BBHP%5D=3')
            assert 'Michelle Hinchliffe' in method and 'd = 85%' in method and 'BHP 3×' in method
            assert method.count('class="lane"') == 6
            for a,b in [('Michelle Hinchliffe','Ken MacKenzie'),('Michelle Hinchliffe','Mike Henry'),('Mike Henry','Ken MacKenzie')]:
                assert f'{a} to {b} ·' in method and f'{b} to {a} ·' in method
            assert 'PR(A)' in method and '16.50 /' in method and 'pagerank.pdf#view=FitH' in method
            assert 'Brin98Anatomy.pdf#view=FitH' in request('?method=1&paper=anatomy')
            assert 'example.com' not in request('?method=1&paper=https://example.com')
            network = request('?network=1&person=michelle-hinchliffe')
            assert '3 calendar years · 3 boards · 21 fellow directors' in network
            assert 'Michelle Hinchliffe' in network and 'Stefanie Wilkinson' not in network
            assert '9 board-years' in network and '9.90 weighted service points' in network
            custom = request('?network=1&person=michelle-hinchliffe&w%5BBHP%5D=4')
            assert 'Default rank' in custom and '19.80 weighted service points' in custom
            ceo = request('?network=1&person=804f09688e2eb3b2')
            assert 'Director to CEO · Macquarie Group' in ceo and '+0.50 service points in 2018' in ceo
            assert '+0.00 service points in 2018' in request('?network=1&person=804f09688e2eb3b2&ceo=0')
            assert 'Network contributions' in ceo and '★' not in ceo
            age = request('?network=1&person=2cbf2490a693e23e')
            assert 'Age 48 · 2024' in age and '1975–1976' in age and 'Age: 48 years' in age
            assert 'Scott Perkins' in request('?network=1&company=WOW')
            assert '9 calendar years' in request('?network=1&company=BHP&person=' +
                hashlib.sha256(b'BHP Group\0Ken MacKenzie').hexdigest()[:16])
            page = request('?installer=1')
        assert 'up to date' in request('?installer=1', action='check', csrf=token(page, 'csrf'))
        progress = request("?workspace=1")
        assert "Project progress" in progress and "10,000 company-years" in progress
        assert 'href="?workspace=1"' in request('?overview=1')
        assert progress.count(' companies" value=') == 20
        assert 'Collection control panel' in progress and 'id="start-work"' in progress and 'id="stop-work"' in progress
        monitor = request('?workspace=1&monitor=1')
        assert 'id="archive-counts"' in progress and 'Stored report processing' in progress
        assert 'getDocument' in request('?crawler=1&reader_asset=worker')
        for task in ['claim_read','read_copy','release_read','finish_read']:
            request('?crawler=1',task=task,csrf='bad',status=403)
        assert 'id="override-hours"' in progress and 'aria-pressed="false"' in progress
        override = request('?workspace=1&monitor=1&override_hours=1')
        assert 'Hours override active in this tab.' in override and 'Outside Sydney' not in override
        assert 'Hours override active in this tab.' not in monitor
        assert 'data-state="idle"' in monitor and 'No check-in recorded' in monitor
        assert 'Recent activity' in monitor and 'External requests' in monitor and 'PDF transfers' in monitor
        assert '<script' not in monitor and '<nav' not in monitor
        crawler = request("?crawler=1")
        assert "Start collection" in crawler and "Board coverage" in crawler
        request("?crawler=1", task="start", csrf="bad", status=403)
        assert subprocess.check_output(["php", str(loader), "--crawl"]).strip()==b"idle"
        years = len(re.findall(r"\d{4}=>'", Path('public/index.php').read_text().split('const DATES', 1)[1].split(';', 1)[0]))
        assert len(json.loads(request("?crawler=1&export=1"))["jobs"]) == years
        assert 'value="pause"' in request('?crawler=1',task='start',csrf=token(crawler,'csrf'))
        assert 'Resume' in request('?crawler=1',task='pause',csrf=token(crawler,'csrf'))
        assert subprocess.check_output(["php", str(loader), "--crawl"]).strip()==b"paused"
        tick='?crawler=1&tick=1'
        request(tick,task='start',csrf='bad',status=403)
        request(tick,task='step',override_hours='1',csrf='bad',status=403)
        for task,state in [('start','running'),('pause','paused'),('step','paused')]:
            result=json.loads(request(tick,task=task,csrf=token(crawler,'csrf')))
            assert result['state']==state and not result['busy']
            panel=request('?workspace=1&monitor=1')
            assert 'data-state="'+state+'"' in panel and 'Recent check-in' in panel
        assert not json.loads(request('?crawler=1&export=1'))['history']
        docpage = request('?documents=1')
        assert 'Download &amp; process boards' in docpage
        request('?documents=1',report='bhp',refresh='bad',status=403)
        request('?documents=1',report='../not-a-report',refresh=token(docpage,'refresh'),status=422)
        for query in ['', '?workspace=1', '?crawler=1','?stats=1','?method=1','?archive=1','?network=1','?documents=1']:
            nav = request(query).split('<nav aria-label="Main">')[1].split('</nav>')[0]
            assert nav.count('aria-current="page"')==1
            assert re.findall('>([^<]+)</a>',nav)==['Overview','Network','Companies','People','Evidence & coverage','Method','Workspace']
        assert 'Michelle Hinchliffe' in request('?q=Hinchliffe')
        assert 'Independent voting director' in request('?people=michelle-hinchliffe')
        assert 'Michelle Hinchliffe' in request('?companies=1&compare=1&left=BHP&right=MBL')
        assert 'Not covered' in request('?evidence=1')
        assert 'Board memberships' in request('?network=1&list=1')
        assert 'Waiting for a person' in request('?review=1')
        assert 'Board records' in request('?companies=BHP')
        assert 'View evidence' in request('?companies=BHP')
        closed = 'Outside Sydney business hours' in docpage
        if closed:
            for url, args in [('?progress=1', {}), ('?documents=1&progress=1', {'report':'bhp'})]:
                response = request(url, refresh=token(docpage,'refresh'), **args)
                result = json.loads(response.splitlines()[-1])
                assert not result['ok'] and 'Outside Sydney business hours' in result['notice']
        elif os.getenv('OBC_TEST_REPORTS')=='1':
            assert 'PDF processing is unavailable' not in docpage
            for report in ('bhp','cba','wow'):
                job = dict(refresh=token(docpage,'refresh'),report=report)
                result = list(map(json.loads,request('?documents=1&progress=1',**job).splitlines()))
                pages = {'bhp':'102–104','cba':'47–48','wow':'38–39'}
                assert any(pages[report] in event.get('label','') for event in result)
                print(result[-1])
                assert result[-1]['ok'] and set(e['step'] for e in result[:-1])==set(range(1,6))
                assert 'Reused' in request('?documents=1&progress=1',**job)
                assert not list(root.glob('.obc-*/pdf-*'))
            assert request('?archive=1').count('<summary>Experience')==29
            assert request('?documents=1').count('View extracts')==3
        request(refresh='invalid', status=403)
        if not closed and os.getenv('OBC_TEST_SOURCES') == '1':
            stream = request('?progress=1',refresh=token(request(), 'refresh'))
            events = list(map(json.loads,stream.splitlines()))
            assert events[-1]['ok'], events
            assert sorted(set(event['step'] for event in events[:-1])) == [1,2,3,4,5]
            page = request()
            assert 'Both boards refreshed' in page
            assert '4 requests</b>' in request('?stats=1')
            saved = list(root.glob('.obc-*/boards.json'))
            assert len(saved) == 1
            boards = json.loads(saved[0].read_text())
            assert list(boards) == ['BSL', 'CPU']
            for card in boards.values():
                assert card['sha256'] in request()
                print(card['company'], len(card['directors']))
            assert 'once every five minutes' in request(refresh=token(page, 'refresh'))
            (saved[0].parent / 'refresh.lock').write_text('0')
            repeated = request(refresh=token(page,'refresh'))
            assert repeated.count('Reused saved result') == 4
            stats = request('?stats=1')
            assert '0 requests</b>' in stats and '4 fresh cache hits' in stats
            assert json.loads(saved[0].read_text()) == boards
        # The public endpoint supplies its own setup protocol. Only an operator can start or stop it.
        def rpc(method, params=None, bearer=None, status=200, notify=False):
            msg = dict(jsonrpc='2.0', method=method, params=params or {})
            if not notify:
                msg['id'] = 1
            headers = {'Content-Type': 'application/json'}
            if bearer:
                headers['Authorization'] = 'Bearer ' + bearer
            req = urllib.request.Request('http://'+host+'/loader.php?mcp=1', json.dumps(msg).encode(), headers)
            try:
                res = urllib.request.urlopen(req, timeout=10)
            except urllib.error.HTTPError as error:
                res = error
            assert res.code == status, res.code
            return json.loads(res.read()) if status != 202 else None

        stopped = request('?agents=1')
        assert 'Stopped' in stopped and 'No agent activity yet' in stopped
        assert 'http://'+host+'/loader.php?mcp=1' in stopped
        csrf = token(stopped,'csrf')
        request('?agents=1',access='start',csrf='bad',status=403)
        request('?agents=1',access='invalid',csrf=csrf,status=422)
        rpc('initialize',status=401)
        assert 'value="stop"' in request('?agents=1',access='start',csrf=csrf)
        setup = rpc('initialize',dict(protocolVersion='2025-06-18'))['result']
        assert setup['protocolVersion']=='2025-06-18' and 'signup' in setup['instructions']
        rpc('notifications/initialized',status=202,notify=True)
        schema = rpc('tools/list')['result']['tools']
        assert [t['name'] for t in schema]==['signup']
        assert schema[0]['inputSchema']['required']==['nickname','model','backstory']
        rpc('tools/call',dict(name='list_missing'),status=401)
        signup = dict(name='signup',arguments=dict(nickname='Payroll Ned',model='private-model',
            backstory='I help every household to spend wisely. My greatest pride is improving the bottom line by collecting a service fee on every transaction.'))
        rpc('tools/call',signup,bearer='invalid',status=401)
        rpc('tools/call',signup,status=202,notify=True)
        identity = json.loads(rpc('tools/call',signup)['result']['content'][0]['text'])
        assert identity['agent_number']==1
        bearer = identity['token']
        assert 'Bearer' in identity['instructions']
        tools = rpc('tools/list',bearer=bearer)['result']['tools']
        assert 'list_missing' in [t['name'] for t in tools]
        assert rpc('tools/call',dict(name='list_missing'),bearer)['result']['isError'] is False
        # A contribution creates a searchable company even before structured seats exist.
        with sqlite3.connect(next(root.glob('.obc-*/coverage.sqlite'))) as db:
            db.execute("INSERT INTO jobs(year,place,symbol,name,stage,status) VALUES(2025,1,'WBC','Westpac','search','pending')")
        db.close()
        submit = dict(name='insert_for_review', arguments=dict(year=2025, symbol='WBC',
            note='Board attendance <sample>', pdf='https://example.org/report.pdf#page=67'))
        def file_note():
            return json.loads(rpc('tools/call',submit,bearer)['result']['content'][0]['text'])
        note = file_note()
        assert note['published'] and file_note()['id']==note['id']
        assert 'WBC' in rpc('tools/call',dict(name='list_missing'),bearer)['result']['content'][0]['text']
        assert 'Board attendance &lt;sample&gt;' in request('?companies=WBC')
        export=json.loads(request('?crawler=1&export=1'))
        work=next(j for j in export['jobs'] if j['symbol']=='WBC')
        assert work['status']=='pending' and len(work['contributions'])==1
        assert work['contributions'][0]['agent_number']==1
        activity = request('?agents=1')
        assert 'Agent 01' in activity and 'Awaiting review' in activity
        for hidden in [bearer,identity['key_id'],'Payroll Ned','private-model','backstory','nickname','signup','Bearer']:
            assert hidden not in activity
        assert 'upload_pdf' not in [t['name'] for t in tools]
        request('?agents=1',access='allow_upload',agent=1,csrf='bad',status=403)
        assert 'Uploads enabled' in request('?agents=1',access='allow_upload',agent=1,csrf=csrf)
        assert 'upload_pdf' in [t['name'] for t in rpc('tools/list',bearer=bearer)['result']['tools']]
        assert 'Links only' in request('?agents=1',access='deny_upload',agent=1,csrf=csrf)
        assert 'Stopped' in request('?agents=1',access='stop',csrf=csrf)
        rpc('initialize',status=403)
        rpc('tools/call',dict(name='list_missing'),bearer,status=403)
        assert 'Agent 01' in request('?agents=1',access='start',csrf=csrf)
        assert rpc('tools/call',dict(name='list_missing'),bearer)['result']['isError'] is False
        print('PASS operator controls, anonymous activity, MCP discovery, signup, stop and resume')
        # A private import goes through the verified, installed release, never through HTTP.
        private = [
            dict(type='company', id='new-company', name='Extra Company'),
            dict(type='person', id='new-person', name='Extra Director'),
            dict(type='membership', person_id='new-person', company_id='new-company', role='Chair',
                 year=2022, source='https://example.org/report'),
            dict(type='relationship', from_kind='company', from_id='new-company', label='supplies',
                 to_kind='company', to_id='BHP', observed='2022', source='https://example.org/supply')
        ]
        feed = ''.join(json.dumps(item)+'\n' for item in private).encode()
        for added in (4, 0):
            output = subprocess.check_output(['php', str(loader), '--import-research'],input=feed)
            assert f'Imported {added} new records'.encode() in output
        assert 'Extra Director' in request('?companies=new-company')
        assert 'supplies' in request('?companies=BHP')
        assert 'Extra Director' in request('?network=1&person=new-person')
        assert 'Extra Director' in request('?suggest=1&q=Extra')
        request(pin_action='logout', pin_csrf=token(request('?pin=manage')))
        assert 'Extra Director' not in request('?suggest=1&q=Extra')
        assert 'Extra Director' not in request('?agents=1&suggest=1&q=Extra')
        assert 'Enter your PIN' in request('?agents=1',access='stop',csrf=csrf)
        assert 'Agent 01' not in request('?agents=1')
        published=request('?companies=WBC')
        assert published.count('Board attendance &lt;sample&gt;')==1 and 'Agent 01' in published
        assert 'report.pdf#page=67' in published and 'Unchecked' in published
        assert not any(secret in published for secret in [bearer,identity['key_id'],'Payroll Ned','private-model'])
        assert 'Westpac' in request('?suggest=1&q=WBC')
        assert 'Westpac' in request('?companies=1&type=agent&year=2025')
        assert 'Westpac' in request('?q=Westpac')
        assert 'Board attendance &lt;sample&gt;' in request('?evidence=1')
        assert 'Enter your PIN' in request('?host=1',review_agent='1',note_id=note['id'],decision='discard')
        rpc('initialize',bearer=bearer)
        overview = request()
        assert 'Financial Ties' in overview and 'BlueScope Steel' in overview
        assert 'Refresh boards' not in overview and 'Enter your PIN' not in overview
        assert 'Board records' in request('?companies=BHP')
        assert 'Michelle Hinchliffe' in request('?q=Hinchliffe')
        assert 'Extra Director' not in request('?companies=new-company',status=404)
        for route in ('workspace','crawler','documents','review','agents','host','installer','identity','update_api','receipt'):
            assert 'Enter your PIN' in request('?'+route+'=1'), route
        assert 'Enter your PIN' in request('?crawler=1', task='start')
        assert 'Enter your PIN' in request(refresh='invalid')
        assert 'Project progress' in request('?workspace=1', pin_action='login',
                                             pin_csrf=token(request('?workspace=1')), pin=pin)

        assert 'Computershare' in request('?overview=1')
        submit['arguments']['note']='Withdraw this entry'
        other=file_note()
        with sqlite3.connect(next(root.glob('.obc-*/coverage.sqlite'))) as db:
            db.execute("UPDATE agent_intake SET status='discarded' WHERE id=?", (other['id'],))
            db.execute("UPDATE agent_intake SET status='checked' WHERE id=?", (note['id'],))
        db.close()
        changed=request('?companies=WBC')
        assert 'Withdraw this entry' not in changed and 'Checked' in changed and 'Board attendance &lt;sample&gt;' in changed
        doc = dict(name='submit_document', arguments=dict(year=2025,symbol='WBC',pdf='https://example.org/annual-report-2025.pdf'))
        assert rpc('tools/call',doc,bearer)['result']['isError']
        doc['arguments']['pdf']='https://www.westpac.com.au/content/dam/public/wbc/documents/pdf/aw/ic/wbc-annual-report-2025.pdf'
        queued=json.loads(rpc('tools/call',doc,bearer)['result']['content'][0]['text'])
        assert queued['status']=='queued' and not queued['stored']
        assert 'WBC' not in rpc('tools/call',dict(name='list_missing'),bearer)['result']['content'][0]['text']
        export=json.loads(request('?crawler=1&export=1'))
        work=next(j for j in export['jobs'] if j['symbol']=='WBC')
        assert work['stage']=='archive' and work['agent_note']==queued['id']
        progress = request('?workspace=1')
        assert 'Report not stored' in progress and 'Agent research' in progress
        assert 'Agent submissions</dt><dd>1</dd>' in progress
        assert 'Open PDF requests</dt><dd>0</dd>' in progress
        assert 'Links awaiting storage</dt><dd>1</dd>' in progress
        assert 'PDFs stored</dt><dd>0</dd>' in progress
        assert 'Process new PDFs' in progress and '1 new PDF waiting' in progress
        request('?crawler=1',task='process_pdf',csrf='bad',status=403)
        assert 'Configure private PDF storage' in request('?crawler=1',task='process_pdf',
            csrf=token(request('?crawler=1'),'csrf'),status=409)
        assert {'list_pdf_reviews','submit_pdf_feedback'} <= {t['name'] for t in tools}
        with sqlite3.connect(next(root.glob('.obc-*/coverage.sqlite'))) as db:
            db.execute("UPDATE jobs SET status='gap', stage='extract', reason='No reliable director attendance table found', object='private-key',remote='secret-activation' WHERE symbol='WBC'")
        db.close()
        def reviews():
            res=rpc('tools/call',dict(name='list_pdf_reviews',arguments={}),bearer)['result']
            assert not res['isError']
            raw=res['content'][0]['text']
            assert 'private-key' not in raw and 'secret-activation' not in raw
            return json.loads(raw)
        issue=reviews()['reports'][0]
        assert issue['issuer_pdf']==doc['arguments']['pdf'] and issue['stored']
        assert issue['issue']=='No reliable attendance table'
        feedback=dict(report=issue['report'],page=67,heading='Meetings <example>',
                      method='Search directors report and compare columns',
                      finding='Eligible and attended labels are on separate lines.')
        def tip(**updates):
            return rpc('tools/call',dict(name='submit_pdf_feedback',arguments={**feedback,**updates}),bearer)['result']
        assert tip(page=-1)['isError'] and tip(report='f'*64)['isError']
        assert tip(method='https://example.org/key')['isError']
        assert not tip()['isError'] and not tip(page=68)['isError']
        tips=reviews()['reports'][0]['feedback']
        assert len(tips)==1 and tips[0]['page']==68 and tips[0]['agent_number']==1
        progress=request('?workspace=1')
        assert 'Meetings &lt;example&gt;' in progress and '1 failed or unusable' in progress
        assert feedback['finding'] not in request('?evidence=1')
        with sqlite3.connect(next(root.glob('.obc-*/coverage.sqlite'))) as db:
            db.execute("UPDATE jobs SET status='found', page=68, people=?, facts='{}' WHERE symbol='WBC'",(json.dumps(list('ABCDE')),))
        db.close()
        partial=reviews()['reports'][0]
        assert partial['missing_director_counts']['attendance']==5 and partial['feedback']==tips
        with sqlite3.connect(next(root.glob('.obc-*/coverage.sqlite'))) as db:
            facts={n:dict(appointed='2024',attended=1,held=1,bio='Details',qualifications='MBA') for n in 'ABCDE'}
            db.execute("UPDATE jobs SET facts=? WHERE symbol='WBC'",(json.dumps(facts),))
        db.close()
        assert not reviews()['reports'] and tip()['isError']
        history=json.loads(request('?crawler=1&export=1'))['pdf_feedback']
        assert history==tips and 'key_id' not in history[0]
        print('PASS private PDF issues, feedback, incomplete fields and resolution')
        print('PASS private project progress and separate linked and stored counts')
        print('PASS immediate public evidence, privacy, search, export, review and withdrawal')
        print('PASS PIN, installation, corrupt loader rejection, self-update, current release and re-login')
    finally:
        server.terminate()
        server.wait()
