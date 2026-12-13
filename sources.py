from bs4 import BeautifulSoup
import re,requests
from concurrent.futures import ThreadPoolExecutor
def check(url):
    try:
        r=requests.get('https://'+url,timeout=12)
        if '.xml' in url:
            links=re.findall(r'<loc>([^<]+)',r.text)
            print('::notice::',url,r.status_code,[x for x in links if re.search('board|leadership|director|governance',x,re.I)][:8])
        else:
            h=BeautifulSoup(r.content,'html.parser')
            print('::notice::',r.url,r.status_code,[(x.name,x.get_text(' ',strip=True)[:60]) for x in h.select('h1,h2,h3,h4,h5,h6,p,span') if x.name.startswith('h') or re.search('director|chair',x.text,re.I) and len(x.text)<100][:53],[(x.text.strip()[:30],x.get('href')) for x in h.select('a') if re.search('board|director|leadership',x.text,re.I)][:4])
    except Exception as exc: print('::notice::',url,str(exc)[:90])
for url in ['https://www.bluescope.com/our-company/who-we-are/our-leadership','https://www.transurban.com/about-us/board-of-directors.html']:
    h=BeautifulSoup(requests.get(url,timeout=12).content,'html.parser')
    print('::notice::',[(x.name,x.get_text(' ',strip=True)[:90]) for x in h.select('h1,h2,h3,h4,h5,h6')][:45])
    print('::notice::',str(h.get_text(' ',strip=True)).split('Our board of directors')[-1][:1250])
    print('::notice::',[(x.name,x.get('class'),x.get_text(' ',strip=True)[:100]) for x in h.select('p,div,span,b,strong') if re.search('director|chair',x.text,re.I) and len(x.text)<120][:20])
