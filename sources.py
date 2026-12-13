from bs4 import BeautifulSoup
import requests,re
from concurrent.futures import ThreadPoolExecutor
def check(url):
    try:
        r=requests.get('https://'+url,timeout=10)
        h=BeautifulSoup(r.content,'html.parser')
        t=h.get_text(' ',strip=True)
        m=re.search(r'\b(?:Chairman|Chair|Independent Non.Executive Director)\b',t,re.I)
        print('::notice::',r.url,r.status_code,t[m.start()-40:m.start()+130] if m else '',[(x.name,x.get_text(' ',strip=True)[:60]) for x in h.select('h1,h2,h3,h4,h5,h6') if len(x.text)<75][-28:] if m else [(x.text.strip()[:30],x.get('href')) for x in h.select('a') if re.search('board|director|leadership',x.text,re.I)][:4])
    except Exception as exc: print('::notice::',url,str(exc)[:90])
with ThreadPoolExecutor(4) as pool:list(pool.map(check,['www.brambles.com/board-of-directors','www.ramsayhealth.com/en/about-us/board-of-directors/','www.cochlear.com/au/en/corporate/investors/board-of-directors','www.computershare.com/corporate/about-us/board-of-directors','www.qantas.com/au/en/qantas-group/our-company/board-of-directors.html','www.qantasgroup.com/about-us/our-leadership/board-of-directors.html','www.colesgroup.com.au/about-us/?page=board-of-directors','www.seek.com.au/about/investors/board-of-directors','www.telstra.com.au/aboutus/our-company/board-of-directors']))
