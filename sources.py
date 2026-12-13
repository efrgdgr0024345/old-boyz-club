import requests,bs4,re,time
for url in ['https://asx.api.markitdigital.com/asx-research/1.0/companies/BEN/header','https://query1.finance.yahoo.com/v8/finance/chart/BOQ.AX','https://www.asx.com.au/asx/research/ASXListedCompanies.csv','https://www.bendigoadelaide.com.au/about-us/','https://www.bendigoadelaide.com.au/governance/','https://www.boq.com.au/about-us/board-of-directors']:
    try:
        r=requests.get(url,timeout=12)
        h=bs4.BeautifulSoup(r.content,'html.parser')
        data=[x for x in r.text.splitlines() if '"BEN"' in x or '"BOQ"' in x] if 'csv' in url else r.text[:600] if 'asx' in url or 'finance' in url else [(x.name,x.get('class'),x.get_text(' ',strip=True)[:65]) for x in h.select('h1,h2,h3,h4,h5,h6,strong,b')][:65]
        print('::notice::',r.url,r.status_code,str(data)[:3000],[(x.text.strip(),x.get('href')) for x in h.select('a') if re.search('board|director|leadership',x.text,re.I)][:8])
    except Exception as exc:print('::notice::',str(exc)[:140])
    time.sleep(1)
