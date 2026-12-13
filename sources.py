import requests,bs4
r=requests.get('https://www.bendigobank.com.au/about-us/leadership/',timeout=15)
h=bs4.BeautifulSoup(r.content,'html.parser')
print('::notice::',r.url,r.status_code,[(x.name,x.get_text(' ',strip=True)[:90]) for x in h.select('h1,h2,h3,h4,h5,h6,strong,b')][:80])
print('::notice::',[(x.name,x.get_text(' ',strip=True)[:90]) for x in h.select('p,span,div') if 'director' in x.get_text().lower() and len(x.get_text())<120][:30])
