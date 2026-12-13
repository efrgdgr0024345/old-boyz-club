import requests,bs4,re,time
for url in ['https://api.markitdigital.com/xasx-research/1.0/companies/BEN/header','https://www.asx.com.au/asx/1/company/BEN','https://www.asx.com.au/asx/research/ASXListedCompanies.csv','https://www.bendigoadelaide.com.au/','https://www.boq.com.au/','https://www.boq.com.au/Shareholder-centre','https://www.bendigoadelaide.com.au/sitemap.xml','https://www.boq.com.au/sitemap.xml']:
    try:
        r=requests.get(url, timeout=10)
        html=bs4.BeautifulSoup(r.content,'html.parser')
        print('::notice::',r.url,r.status_code, (r.text[:280] if 'asx' in url else html.get_text(' ',strip=True)[:80]), [a.get('href',a.text) for a in html.select('a,loc') if re.search('board|director|leadership|governance|about-us|annual-report',a.get('href',a.text),re.I)][:20],flush=True)
    except Exception as exc:print('::notice::',str(exc)[:140])
    time.sleep(1)
