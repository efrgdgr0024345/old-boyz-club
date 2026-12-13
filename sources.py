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
with ThreadPoolExecutor(4) as pool:list(pool.map(check,['www.bluescope.com/our-company/who-we-are/our-leadership','www.agl.com.au/aglenergy-sitemap.xml','www.agl.com.au/about-agl/who-we-are/our-leadership-team','www.jbhifi.com.au/pages/board-of-directors','www.medibank.com.au/about/company/board-of-directors/','www.jbhifi.com.au/sitemap_pages_1.xml','www.transurban.com/about-us/our-board','www.sonicdevel.com/board-of-directors/'][:-1]))
