import requests,bs4
h=bs4.BeautifulSoup(requests.get('https://www.transurban.com/about-us/board-of-directors.html',timeout=12).content,'html.parser')
print('::notice::',h.get_text(' ',strip=True)[1210:2360])
print('::notice::',[(x.name,x.get('class'),x.get_text(' ',strip=True)[:110]) for x in h.select('.gridItem')][:25])
print('::notice::',str(h.find(string=lambda x:x and x.strip()=='Marina Go').parent.parent)[:650].replace('\n',' '))
for code in ['BSL','TCL']:
    r=requests.get('https://asx.api.markitdigital.com/asx-research/1.0/companies/'+code+'/header',timeout=12)
    print('::notice::',r.status_code,r.text[:380])
