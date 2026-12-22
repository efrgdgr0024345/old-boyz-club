(() => {
  const el = id => document.getElementById(id);
  const start = el('start-work'), stop = el('stop-work'), pdf = el('process-pdfs');
  const plan = () => el('work-plan').dataset;
  const error = el('control-error'), note = el('run-note'), label = el('run-label');
  let mode = 'idle', stopping = false, busy = false, timer, deadline = 0, stepStart = 0;
  const hours = el('override-hours'), hoursNote = el('hours-note');
  const normalHours = hoursNote.textContent;
  let overrideHours = false;
  let pdfReady = !pdf.disabled;

  // The archive pass runs in parallel with the external collector. A database
  // lease prevents two tabs downloading the same report for enrichment.
  const archiveStatus = el('archive-status');
  const archiveCount = () => Number(el('archive-counts').dataset.waiting);
  let reading = false, readTimer, readError = false, readEpoch = 0;
  const archiveEnabled = () => mode === 'collection' && !stopping && !readError;
  const sleep = ms => new Promise(resolve => setTimeout(resolve,ms));

  async function archiveRequest(task, fields={}) {
    const response = await fetch('?crawler=1', {
      method:'POST', redirect:'error', cache:'no-store',
      body:new URLSearchParams({task, csrf:start.dataset.csrf, ...fields})
    });
    if (response.status === 429) return {wait:true};
    if (!response.ok) throw Error();
    if (task === 'read_copy' && response.headers.get('content-type') === 'application/octet-stream') {
      return response.arrayBuffer();
    }
    if (!response.headers.get('content-type')?.includes('application/json')) throw Error();
    return response.json();
  }

  async function readReport(job,buffer,title) {
    const worker = new Worker('?crawler=1&reader_asset=worker&v=1',{type:'module'});
    let timeout;
    try {
      return await new Promise((resolve,reject) => {
        timeout = setTimeout(reject,150000);
        worker.onerror = reject;
        worker.onmessage = ({data}) => {
          if (data.page) archiveStatus.textContent = title+' · Reading page '+data.page+' of '+data.count;
          if (data.error) reject(Error(data.error));
          if (data.result) resolve(data.result);
        };
        worker.postMessage({buffer,digest:job.digest,page:job.page},[buffer]);
      });
    } finally {
      clearTimeout(timeout);
      worker.terminate();
    }
  }

  function resetArchive() {
    clearTimeout(readTimer);
    readTimer = null;
    readEpoch++;
    if (reading) archiveStatus.textContent = 'Finishing the current archive step…';
  }

  async function archiveStep() {
    readTimer = null;
    if (reading || !archiveEnabled() || !archiveCount()) return;
    reading = true;
    const epoch = readEpoch;
    let lease;
    try {
      const job = await archiveRequest('claim_read');
      if (job.busy) {
        archiveStatus.textContent = 'Another tab is reading a report.';
        return;
      }
      if (job.empty || job.paused) {
        archiveStatus.textContent = job.empty ? 'Archive pass complete.' : 'Archive pass paused.';
        return;
      }
      lease = job.lease;
      if (!archiveEnabled() || epoch !== readEpoch) return;
      const title = job.symbol+' '+job.year+(job.page?' · Filling gaps':' · Recovering board');
      archiveStatus.textContent = title+' · Loading stored PDF…';
      const buffer = await archiveRequest('read_copy',{lease});
      if (buffer.wait) {
        archiveStatus.textContent = 'Waiting for the next storage transfer slot.';
        return;
      }
      if (!archiveEnabled() || epoch !== readEpoch) return;
      let result;
      try {
        result = await readReport(job,buffer,title);
      } catch (error) {
        if (error?.message !== 'reader') throw error;
        // An unreadable document requires review. Keep other queued reports moving.
        await archiveRequest('finish_read',{lease, review:'1'});
        lease = null;
        archiveStatus.textContent = title+' · Needs review';
        return;
      }
      if (!archiveEnabled() || epoch !== readEpoch) return;
      for (let attempt=0;attempt<20;attempt++) {
        const reply = await archiveRequest('finish_read',{lease,reading:JSON.stringify(result)});
        if (!reply.busy) {
          lease = null;
          const outcome = {updated:'Saved new evidence',unchanged:'No new fields',review:'Needs review'};
          archiveStatus.textContent = title+' · '+outcome[reply.outcome];
          return;
        }
        if (!archiveEnabled() || epoch !== readEpoch) return;
        await sleep(2500);
      }
      throw Error();
    } catch {
      readError = true;
      archiveStatus.textContent = 'Archive pass interrupted. Check storage and browser support, then restart collection. Other collection steps can continue.';
    } finally {
      if (lease) await archiveRequest('release_read',{lease}).catch(()=>{});
      reading = false;
      if (archiveEnabled()) readTimer = setTimeout(archiveStep,12000);
      else if (!readError) archiveStatus.textContent = 'Archive pass stopped.';
    }
  }

  function controls() {
    const active = mode === 'collection', batch = mode === 'pdf';
    hours.disabled = busy || stopping || batch || plan().queued === '0';
    hours.setAttribute('aria-pressed', String(overrideHours));
    hours.textContent = overrideHours ? 'Restore normal hours' : 'Override hours & run';
    hoursNote.textContent = overrideHours
      ? 'Hours override active in this tab. Stop or reload to reset. Daily limits, spacing and cooldowns still apply.'
      : normalHours;
    start.hidden = active;
    start.disabled = busy || stopping || batch || (plan().queued === '0' && !archiveCount());
    start.textContent = plan().queued === '0' && archiveCount() ? 'Run archive pass' : plan().state === 'running' ? 'Start in this tab' :
      plan().state === 'paused' ? 'Resume collection' : 'Start collection';
    stop.hidden = !active && plan().state !== 'running';
    stop.disabled = stopping || batch;
    stop.textContent = stopping ? 'Stopping…' : active ? 'Stop collection' : 'Pause queue';
    pdf.disabled = busy || !pdfReady || active || batch || stopping;
    el('stop-pdfs').hidden = !batch;
    el('stop-pdfs').disabled = stopping;
  }

  function show(title, message, working = false) {
    label.textContent = title;
    label.classList.toggle('working', working);
    note.textContent = message;
    deadline = stepStart = 0;
    controls();
  }

  function standby() {
    const p = plan();
    const text = {idle:'Ready to start', paused:'Collection paused', finished:'Queue finished',
      running:'Queue enabled · This tab is idle'};
    show(p.queued === '0' ? 'Queue empty' : text[p.state],
      p.hold || (p.queued === '0' ? (archiveCount() ? 'Stored reports are ready for another reading.' : 'Check flagged reports below.') :
      'Start here to search for reports, store PDFs and read board tables.'));
  }

  async function command(task) {
    const body = new URLSearchParams({task, csrf:start.dataset.csrf});
    if (task === 'step' && overrideHours) body.set('override_hours','1');
    const result = await fetch('?crawler=1&tick=1', {
      method:'POST', redirect:'error', cache:'no-store',
      body
    });
    if (!result.headers.get('content-type')?.includes('application/json')) throw Error();
    const data = await result.json();
    if (!result.ok || (task !== 'process_pdf' && !data.state)) {
      if (task === 'process_pdf' && data.message) return {message:data.message, continue:false};
      throw Error();
    }
    return data;
  }

  async function refresh() {
    const url = '?workspace=1&monitor=1' + (overrideHours ? '&override_hours=1' : '');
    const response = await fetch(url,{cache:'no-store',redirect:'error'});
    const doc = new DOMParser().parseFromString(await response.text(),'text/html');
    if (!response.ok || doc.getElementById('start-work')?.dataset.csrf !== start.dataset.csrf) throw Error();
    if (overrideHours && doc.getElementById('work-plan').dataset.state !== 'running') {
      overrideHours = false;
      return refresh();
    }
    pdfReady = !doc.getElementById('process-pdfs').disabled;
    for (const selector of ['#work-plan','#archive-counts','#updated','#collection-data','.project-goal','.project-grid','#pdf-title','#pdf-issues']) {
      const old = document.querySelector(selector), next = doc.querySelector(selector);
      if (old.contains(document.activeElement)) continue;
      if (old.open) next.open = true;
      if (!old.isEqualNode(next)) old.replaceWith(next);
    }
  }

  function schedule(seconds, task = 'refresh') {
    clearTimeout(timer);
    timer = setTimeout(() => run(task), seconds * 1000);
  }

  function nextStep(result) {
    const p = plan();
    if (p.state !== 'running' && !(p.state === 'finished' && archiveEnabled() && archiveCount())) mode = 'idle';
    if (archiveEnabled() && archiveCount() && !readTimer && !reading) archiveStep();
    if (mode === 'collection' && p.state === 'finished') {
      show('Reading stored reports','External collection finished. Archive processing continues.',true);
      schedule(15);
      return;
    }
    if (mode !== 'collection') {
      if (readTimer || reading) resetArchive();
      standby();
      schedule(30);
      return;
    }
    if (p.hold) {
      show('Waiting', p.hold);
      deadline = Date.now() + Math.min(+p.delay || 30, 30) * 1000;
      // Recheck even during a long hold in case an agent uploads a local PDF.
      schedule(Math.min(+p.delay || 30, 30));
      return;
    }
    const delay = result?.busy ? 5 : p.remote === '1' ? 3 : 1;
    show(result?.busy ? 'Another worker is busy' : 'Running in this tab', 'Next step queued.', true);
    deadline = Date.now() + delay * 1000;
    schedule(delay,'step');
  }

  // One request at a time. Stop also cancels a scheduled step during a cooldown.
  async function run(task) {
    if (busy) return;
    clearTimeout(timer);
    busy = true;
    controls();
    error.textContent = '';
    try {
      let result;
      if (task !== 'refresh') {
        show(task === 'start' ? 'Starting collection' : task === 'process_pdf' ? 'PDF batch' : 'Processing in this tab',
          'Waiting for the server…', true);
        stepStart = Date.now();
        result = await command(task);
        if (task === 'process_pdf') {
          el('pdf-status').textContent = result.message + ' ' + (result.hold || '');
        }
      }
      if (!stopping) await refresh();
      if (stopping) {
        if (mode === 'pdf') el('pdf-status').textContent += ' Batch stopped.';
        else await command('pause');
        mode = 'idle';
        overrideHours = false;
        await refresh();
        stopping = false;
      }
      if (result?.busy && mode === 'collection' && plan().state !== 'running') {
        error.textContent = 'Another worker is busy. Try starting again when its step finishes.';
      }
      if (mode === 'pdf' && result?.continue) {
        show('PDF batch', result.message, true);
        deadline = Date.now() + result.delay * 1000;
        schedule(result.delay,'process_pdf');
      } else {
        if (mode === 'pdf') mode = 'idle';
        nextStep(result);
      }
    } catch {
      resetArchive();
      const wasStopping = stopping;
      overrideHours = false;
      mode = 'idle';
      stopping = false;
      show('Status unavailable', 'This tab has stopped sending work. The shared queue may still be enabled.');
      error.textContent = (wasStopping ? 'Stop could not be confirmed. ' : '') +
        'Refresh the page and check your sign-in and collection status before restarting.';
    } finally {
      busy = false;
      controls();
    }
  }

  hours.onclick = () => {
    if (busy || stopping || mode === 'pdf') return;
    overrideHours = !overrideHours;
    if (mode === 'collection') run('refresh');
    else start.click();
  };
  start.onclick = () => {
    if (busy) return;
    readError = false;
    mode = 'collection';
    run('start');
  };
  pdf.onclick = () => {
    if (busy) return;
    mode = 'pdf';
    el('pdf-status').textContent = 'Processing the next PDF…';
    run('process_pdf');
  };
  stop.onclick = el('stop-pdfs').onclick = () => {
    stopping = true;
    resetArchive();
    show('Stopping', 'The current step will finish first.');
    if (!busy) run('refresh');
  };
  el('refresh-panel').onclick = event => {
    if (error.textContent) return;
    event.preventDefault();
    if (mode !== 'pdf') run('refresh');
  };
  setInterval(() => {
    if (deadline) note.textContent = (mode === 'pdf' ? 'PDF batch.' : (plan().hold || '')) + ' Next check in ' +
      Math.max(0,Math.ceil((deadline-Date.now())/1000)) + 's.';
    if (stepStart) note.textContent = 'Waiting for the server · ' + Math.floor((Date.now()-stepStart)/1000) + 's elapsed';
  },1000);
  standby();
  schedule(30);
})();
