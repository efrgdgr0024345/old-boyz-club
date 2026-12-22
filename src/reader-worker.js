// Run PDF.js in this dedicated worker. No rendering, remote resources or execution of PDF actions.
const lib = new URL(self.location.href);
async function load(name) {
  lib.searchParams.set('reader_asset', name);
  return import(lib.href);
}
const engine = (async () => {
  globalThis.pdfjsWorker = await load('engine');
  return load('pdf');
})();

function textLines(items) {
  // Keep PDF reading order for multi-column biographies. Reconstruct rows separately for tables.
  const fragments = items.filter(t => t.str && t.str.trim() && !/^For personal use only$/i.test(t.str.trim()) && Math.abs(t.transform[1])<=Math.abs(t.transform[0])).map(t => ({
    x:t.transform[4], y:t.transform[5], width:t.width, text:t.str.trim(), end:t.hasEOL
  }));
  const lines = [];
  let last;
  for (const f of fragments) {
    if (!last || last.end || Math.abs(last.y-f.y)>2 || f.x < last.x-1) lines.push(f.text);
    else lines[lines.length-1] += (f.x-last.x-last.width>0.6 ? ' ' : '') + f.text;
    last = f;
  }
  const rows = [];
  for (const f of fragments.sort((a,b) => b.y-a.y)) {
    if (!rows.length || rows.at(-1)[0].y-f.y>2) rows.push([]);
    rows.at(-1).push(f);
  }
  return [lines.join('\n'), rows.map(row => row.sort((a,b)=>a.x-b.x).map(f=>f.text).join(' ')).join('\n')];
}

self.onmessage = async ({data}) => {
  let task, loaded=false;
  try {
    const {getDocument} = await engine;
    loaded = true;
    const bytes = data.buffer.byteLength;
    const hash = await crypto.subtle.digest('SHA-256', data.buffer);
    const sha256 = Array.from(new Uint8Array(hash), b=>b.toString(16).padStart(2,'0')).join('');
    if (sha256 !== data.digest) throw Error('checksum');
    task = getDocument({data:data.buffer, isEvalSupported:false, disableFontFace:true,
      useSystemFonts:false, useWasm:false, useWorkerFetch:false, verbosity:0});
    const doc = await task.promise;
    const count = Math.min(doc.numPages,450);
    const tables=[], profiles=[], other=[];
    for (let n=1;n<=count;n++) {
      if (n===1 || n%10===0) self.postMessage({page:n,count});
      const page = await doc.getPage(n);
      const [raw,layout] = textLines((await page.getTextContent()).items);
      page.cleanup();
      const board = /\bboard\b/i.test(raw) && /director/i.test(raw) && /attend|meetings of|meetings held|directors.{0,3} meetings/i.test(raw);
      if (board && (!data.page || data.page===n)) {
        const high = data.page===n || (layout.match(/\b\d{1,2}[ /]+\d{1,2}\b/g)||[]).length>=5;
        const bucket = high ? tables : other;
        bucket.push({n,text:raw});
        if (layout!==raw) bucket.push({n,text:layout});
      }
      if (/qualifications:|biography:|skills and experience|term of office:|experience:/i.test(raw)) profiles.push({n,text:raw});
    }
    const pages=[], encoder = new TextEncoder();
    let used=0;
    for (const p of [...tables,...profiles,...other]) {
      if (pages.length===80) break;
      if (pages.some(q=>q.n===p.n && q.text===p.text)) continue;
      const size=encoder.encode(JSON.stringify(p)).length;
      if (used+size>900000) continue;
      pages.push(p);
      used+=size;
    }
    self.postMessage({result:{sha256,bytes,pages}});
  } catch (error) {
    self.postMessage({error:!loaded?'unsupported':error.message==='checksum'?'checksum':'reader'});
  } finally {
    await task?.destroy();
  }
};
