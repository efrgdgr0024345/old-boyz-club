from bs4 import BeautifulSoup
import re,requests
from concurrent.futures import ThreadPoolExecutor
def check(domain):
    try:
        r=requests.get('https://www.'+domain+'/sitemap.xml',timeout=10)
        links=re.findall(r'<loc>([^<]+)',r.text)
        if not links:
            r=requests.get('https://www.'+domain+'/',timeout=10)
            links=[x.get('href','') for x in BeautifulSoup(r.content,'html.parser').select('a')]
        print('::notice::',domain,r.status_code,[x for x in links if re.search('board|leadership|director|governance',x,re.I)][:12],links[:2])
    except Exception as exc: print('::notice::',domain,str(exc)[:90])
with ThreadPoolExecutor(4) as pool:list(pool.map(check,['bluescope.com','jbhifi.com.au','agl.com.au','orica.com','aurizon.com.au','qube.com.au','superretailgroup.com.au','alsglobal.com']))
