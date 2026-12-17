(() => {
  const find = document.querySelector('#find');
  const results = document.querySelector('#matches');
  const rail = document.querySelector('#rail-toggle');
  let trigger, panel;
  const close = () => {
    if (!panel) return;
    panel.classList.remove('open');
    panel = null;
    trigger.focus();
  };
  // Cancel superseded lookups and never download a directory to filter it locally.
  const lookup = (input, show, clear) => {
    let delay, request;
    const schedule = () => {
      clearTimeout(delay);
      request?.abort();
      clear();
      const q = input.value.trim();
      if (!q) return;
      delay = setTimeout(async () => {
        const controller = request = new AbortController();
        const query = new URLSearchParams({suggest: 1, q, kind: input.dataset.lookup || ''});
        try {
          const response = await fetch('?' + query, {signal: controller.signal});
          const data = await response.json();
          if (!controller.signal.aborted && document.activeElement === input) show(data);
        } catch { /* The ordinary search form still works offline from suggestions. */ }
      }, 140);
    };
    input.addEventListener('input', schedule);
    input.addEventListener('focus', schedule);
  };
  if (find) lookup(find, data => {
      results.replaceChildren();
      for (const group of ['Companies','People']) {
        const matches = data.filter(([type]) => type === group);
        if (!matches.length) continue;
        const title = document.createElement('b');
        title.textContent = group;
        results.append(title);
        for (const [,name,context,href] of matches.slice(0,6)) {
          const link = document.createElement('a');
          link.href = href;
          link.textContent = name + (context ? ' · ' + context : '');
          results.append(link);
        }
      }
      if (!results.childElementCount) {
        results.textContent = 'No matching records in this dataset for “' + find.value + '”';
        const browse = document.createElement('a');
        browse.href = '?companies=1';
        browse.textContent = 'Browse companies →';
        results.append(browse);
      }
      results.hidden = false;
  }, () => results.hidden = true);
  document.addEventListener('DOMContentLoaded', () => {
    document.querySelector('.endpoint [data-copy]')?.removeAttribute('hidden');
    for (const input of document.querySelectorAll('[data-lookup]')) {
      lookup(input, data => {
        for (const [,name,context,,id] of data) {
          input.list.append(new Option(name + (context ? ' · ' + context : ''), id));
        }
      }, () => input.list.replaceChildren());
    }
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      rail.checked = false;
      close();
      if (results && !results.hidden) { find.focus(); results.hidden = true; }
      document.querySelector('.scope')?.removeAttribute('open');
    }
    if (panel && e.key === 'Tab') {
      const links = panel.querySelectorAll('a,button');
      const first = links[0], last = links[links.length-1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
    if (results && !results.hidden && e.target.closest('.finder') && ['ArrowDown','ArrowUp'].includes(e.key)) {
      e.preventDefault();
      const links = [find,...results.querySelectorAll('a')];
      links[(links.indexOf(e.target) + (e.key==='ArrowDown'?1:-1) + links.length) % links.length].focus();
    }
  });
  document.addEventListener('click', async e => {
    if (results && !e.target.closest('.finder')) results.hidden = true;
    if (!e.target.closest('.scope')) document.querySelector('.scope')?.removeAttribute('open');
    const cite = e.target.closest('.citation');
    if (cite) {
      e.preventDefault();
      trigger = cite;
      panel = document.getElementById(cite.hash.slice(1));
      panel.classList.add('open');
      panel.querySelector('a').focus();
    }
    if (panel && (e.target.closest('.close-ref') || e.target === panel)) {
      e.preventDefault();
      close();
    }
    if (e.target.closest('a[href="#weights"]')) document.querySelector('#weights').open = true;
    const button = e.target.closest('[data-copy]');
    if (button) {
      const label = button.querySelector('span') || button;
      const original = label.textContent;
      if (original === 'Copied') return;
      try {
        await navigator.clipboard.writeText(button.dataset.copy);
        label.textContent = 'Copied';
        setTimeout(() => { label.textContent = original; }, 2000);
      } catch { window.prompt(original,button.dataset.copy); }
    }
  });
  document.addEventListener('DOMContentLoaded', () => {
    if (location.hash === '#weights' && document.querySelector('#weights')) document.querySelector('#weights').open = true;
  });
})();
