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

  function controls() {
    const active = mode === 'collection', batch = mode === 'pdf';
    hours.disabled = busy || stopping || batch || plan().queued === '0';
    hours.setAttribute('aria-pressed', String(overrideHours));
    hours.textContent = overrideHours ? 'Restore normal hours' : 'Override hours & run';
    hoursNote.textContent = overrideHours
      ? 'Hours override active in this tab. Stop or reload to reset. Daily limits, spacing and cooldowns still apply.'
      : normalHours;
    start.hidden = active;
    start.disabled = busy || stopping || batch || plan().queued === '0';
    start.textContent = plan().state === 'running' ? 'Start in this tab' :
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
      p.hold || (p.queued === '0' ? 'Check flagged reports below.' :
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
    for (const selector of ['#work-plan','#updated','#collection-data','.project-goal','.project-grid','#pdf-title','#pdf-issues']) {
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
    if (p.state !== 'running') mode = 'idle';
    if (mode !== 'collection') {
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
