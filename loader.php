<?php
declare(strict_types=1);

// Adapted from efrgdgr0024345/AIcontrol loader at 7fedb46a.
if (PHP_SAPI === 'cli' && !defined('OBC_LOADER_TEST') && ($argv[1] ?? '')!=='--crawl') {
    if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) define('OBC_IMPORT', true);
    require_once __DIR__.'/import.php';
    return;
}

/** Standalone bootstrap. First visit sets a PIN; later visits sign in with it. */
const OBC_REPOSITORY = 'efrgdgr0024345/old-boyz-club';
define('OBC_RELEASE_REF', getenv('OBC_RELEASE_REF') ?: 'main');
const OBC_REQUIRED_CHECK = 'board-directory';

if (!class_exists('ObcUi', false)) {
final class ObcUi
{
    private static ?string $nonce = null;
    public static function js(): string
    {
        return <<<'OBC_UI_JS'
(() => {
  'use strict';
  let installing = false;
  function progressDialog() {
    let dialog = document.querySelector('#update-progress-dialog');
    if (dialog) return dialog;
    dialog = document.createElement('dialog');
    dialog.id = 'update-progress-dialog';
    dialog.className = 'update-dialog';
    dialog.setAttribute('aria-labelledby', 'update-progress-title');
    dialog.innerHTML = '<div class="update-dialog-body"><div class="eyebrow">VERIFIED SERVER UPDATE</div><h2 id="update-progress-title">Preparing your update</h2><p data-progress-detail aria-live="polite">Confirming the checked selection.</p><div data-progress-checklist><progress class="update-progress" max="9" value="0" aria-label="Completed update stages"></progress><p class="muted" data-progress-count>0 of 9 stages complete</p><ol class="update-stage-list" data-progress-stages></ol></div><div class="update-result" data-progress-result hidden></div><div class="update-dialog-actions" data-progress-actions hidden></div></div>';
    dialog.addEventListener('cancel', event => { if (installing) event.preventDefault(); });
    document.body.append(dialog);
    return dialog;
  }

  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-update-install]') || !window.fetch || !window.ReadableStream) return;
    event.preventDefault();
    if (installing) return;
    installing = true;
    const submit = form.querySelector('button[type=submit],button:not([type])');
    if (submit) submit.disabled = true;
    const dialog = progressDialog();
    const title = dialog.querySelector('#update-progress-title');
    const detail = dialog.querySelector('[data-progress-detail]');
    const checklist = dialog.querySelector('[data-progress-checklist]');
    const bar = dialog.querySelector('progress');
    const count = dialog.querySelector('[data-progress-count]');
    const list = dialog.querySelector('[data-progress-stages]');
    const result = dialog.querySelector('[data-progress-result]');
    const actions = dialog.querySelector('[data-progress-actions]');
    list.replaceChildren(); result.replaceChildren(); actions.replaceChildren();
    checklist.hidden = false; result.hidden = true; actions.hidden = true; bar.value = 0;
    title.textContent = 'Preparing your update'; detail.textContent = 'Confirming the checked selection.'; count.textContent = '0 of 9 stages complete';
    dialog.dataset.state = 'working';
    if (!dialog.open) dialog.showModal();
    const destination = new URL(form.getAttribute('action') || location.href, location.href);
    destination.searchParams.set('stream', '1');
    let finished = false;
    const render = update => {
      if (update.event === 'progress') {
        title.textContent = update.label;
        detail.textContent = update.detail;
        bar.value = Math.max(0, update.step - 1);
        count.textContent = Math.max(0, update.step - 1) + ' of ' + update.total + ' stages complete';
        for (const item of list.children) item.dataset.state = 'complete';
        let item = list.querySelector('[data-step="' + Number(update.step) + '"]');
        if (!item) { item = document.createElement('li'); item.dataset.step = String(update.step); list.append(item); }
        item.textContent = update.label; item.dataset.state = 'working';
      } else if (['complete', 'up_to_date', 'error'].includes(update.event)) {
        finished = true;
        const success = update.event === 'complete';
        const current = update.event === 'up_to_date';
        dialog.dataset.state = update.event;
        title.textContent = {complete: 'Update installed', up_to_date: 'You’re up to date', error: 'Update stopped'}[update.event];
        detail.textContent = update.message;
        checklist.hidden = current;
        if (success) { bar.value = 9; count.textContent = '9 of 9 stages complete'; for (const item of list.children) item.dataset.state = 'complete'; }
        if (update.summary) {
          const summary = document.createElement('ul');
          const changes = update.summary.changes || {};
          const added = changes.added?.length || 0;
          const changed = changes.changed?.length || 0;
          const removed = changes.removed?.length || 0;
          const workspace = added || changed || removed
            ? added + ' files added · ' + changed + ' changed · ' + removed + ' removed'
            : 'Workspace files already matched the checked release.';
          for (const text of [update.summary.loader_updated ? 'Loader updated and its saved hash verified.' : 'Loader already matched the checked hash.',
            workspace,
            'PIN, signing keys and project data retained.']) { const line = document.createElement('li'); line.textContent = text; summary.append(line); }
          result.append(summary);
          result.hidden = false;
        }
        actions.hidden = false;
        const destinations = success || current ? [['Open directory', '']] : [];
        if (!current) destinations.push([success ? 'Update details' : 'Return to updates', '?installer=1']);
        for (const [text, query] of destinations) {
          const link = document.createElement('a'); link.className = 'btn ' + (actions.childElementCount ? 'btn-outline-secondary' : 'btn-primary'); link.href = destination.pathname + query; link.textContent = text; actions.append(link);
        }
      }
    };
    try {
      const payload = new FormData(form);

    const response = await fetch(destination, {method: 'POST', body: payload, credentials: 'same-origin', headers: {'Accept': 'application/x-ndjson'}});
      if (!(response.headers.get('content-type') || '').includes('application/x-ndjson') || !response.body) throw new Error('Session expired or progress is unavailable. Open updates to confirm the active version.');
      const reader = response.body.getReader(), decoder = new TextDecoder();
      let buffer = '';
      while (true) {
        const chunk = await reader.read();
        buffer += decoder.decode(chunk.value || new Uint8Array(), {stream: !chunk.done});
        let end;
        while ((end = buffer.indexOf('\n')) >= 0) { const line = buffer.slice(0, end).trim(); buffer = buffer.slice(end + 1); if (line) render(JSON.parse(line)); }
        if (chunk.done) break;
      }
      if (buffer.trim()) render(JSON.parse(buffer));
      if (!finished) throw new Error('The connection ended before the update result was received. Open updates to confirm its status; do not repeat it blindly.');
    } catch (failure) {
      render({event: 'error', message: failure instanceof Error ? failure.message : 'Update progress was interrupted. Verify the installed version before retrying.'});
    } finally {
      installing = false;
    }
  });
})();
OBC_UI_JS;
    }

    public static function css(): string
    {
        return <<<'OBC_UI_CSS'
*{box-sizing:border-box}body{margin:0;font:17px/1.45 Inter,Helvetica,system-ui;background:#f2f2f7;color:#1c1c1e}
.auth-layout{display:grid;grid-template-columns:36% 1fr;min-height:100vh}
.auth-aside{background:#1c1c1e;color:white;padding:5vw;display:flex;flex-direction:column;justify-content:space-between}
.ac-brand,.btn,.auth-feature{display:inline-flex;align-items:center;gap:10px;text-decoration:none}
.ac-brand{font-weight:700;color:white;align-items:center}.site-mark{width:128px;height:auto;border-radius:10px;background:#f2f2f7}
.auth-feature{display:flex;margin:12px 0}
.auth-quote{margin:0;padding:8px 22px 28px;text-align:center;color:#8e8e93;font:600 16px/1.3 Inter,Helvetica,system-ui}
.auth-story h2{font:700 clamp(32px,4vw,56px)/1.1 Inter,Helvetica,system-ui;letter-spacing:-.03em}
.auth-main{padding:6vw;align-self:center;overflow-wrap:anywhere;min-width:0}
.auth-card,.setup-content{max-width:680px;margin:auto}.auth-card{max-width:400px}
.icon{width:21px;height:21px}.eyebrow,.auth-caption{font:600 12px Inter,Helvetica,system-ui;letter-spacing:.04em;color:#8e8e93}
h1,h2{line-height:1.2}h1{font:700 34px/1.15 Inter,Helvetica,system-ui;letter-spacing:-.03em;margin:12px 0}
button,input,.btn{border:1px solid #e5e5ea;border-radius:12px;padding:12px 18px;font:inherit}
input,.w-100,progress{width:100%}input{display:block;margin:6px 0 14px;background:white}
.btn{cursor:pointer;background:white;color:#1c1c1e;margin:8px 6px 8px 0;justify-content:center}
.btn-primary{background:#1c1c1e;color:white}.btn:hover{outline:2px solid #007aff}
.card,dialog,.alert{background:white;padding:24px;border:0;border-radius:16px;margin:16px auto;box-shadow:0 10px 28px #1c1c1e14}
dialog{max-width:min(520px,94vw)}dialog::backdrop{background:#1c1c1e66}
.alert-danger{color:#932d17}.setup-steps{display:flex;gap:12px;flex-wrap:wrap}.setup-step span{margin-right:6px}
.active,dt,[data-state=working] li[data-state=working]{font-weight:bold}
dd{margin:0 0 10px}.auth-foot,.muted,.form-hint,.setup-steps{font-size:15px;color:#8e8e93}
summary{cursor:pointer}details{margin:16px 0}.skip-link:not(:focus){position:absolute;left:-100vw}
@media(max-width:740px){.auth-layout{display:block}.auth-story,.auth-caption{display:none}.card{padding:16px}}
OBC_UI_CSS;
    }

    public static function e(string|int $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function siteIcon(): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" rx="6" fill="#1c1c1e"/><path d="M16 6v11L6 24m10-7 10 7" fill="none" stroke="#007aff" stroke-width="2" stroke-linecap="round"/><g fill="#007aff"><circle cx="16" cy="17" r="4.8"/><circle cx="16" cy="6" r="3"/><circle cx="6" cy="24" r="3"/><circle cx="26" cy="24" r="3"/></g></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    public static function favicon(): string
    {
        return '<link rel="icon" href="' . self::siteIcon() . '">';
    }

    public static function icon(string $name): string
    {
        $paths = [
            'spark' => '<path d="m12 3 2.5 6.5L21 12l-6.5 2.5L12 21l-2.5-6.5L3 12l6.5-2.5Z"/>',
            'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
            'folder' => '<path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1Z"/>',
            'task' => '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V2h6v2M9 11l2 2 4-4M9 17h6"/>',
            'robot' => '<rect x="4" y="7" width="16" height="13" rx="4"/><path d="M12 7V3m-2 0h4M8 12h.01M16 12h.01M9 16h6M1 11v5m22-5v5"/>',
            'plug' => '<path d="m8 3 4 4m5-4-4 4M7 8l9 9M4 11l7-7 9 9-7 7a5 5 0 0 1-7-7l1-1M3 21l4-4"/>',
            'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'upload' => '<path d="M12 16V3m-5 5 5-5 5 5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/>',
            'lock' => '<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 4v3"/>',
            'check' => '<path d="m5 12 4 4L19 6"/>',
            'arrow' => '<path d="M4 12h16m-6-6 6 6-6 6"/>',
            'plus' => '<path d="M12 5v14M5 12h14"/>',
            'search' => '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/>',
            'github' => '<path d="M9 19c-4 1-4-2-6-2m12 5v-4a3.5 3.5 0 0 0-1-3c3-.3 6-1.5 6-5a4 4 0 0 0-1-3c.3-1 .3-2 0-3-2 0-3 1-3 1a11 11 0 0 0-6 0s-1-1-3-1c-.3 1-.3 2 0 3a4 4 0 0 0-1 3c0 3.5 3 4.7 6 5a3.5 3.5 0 0 0-1 3v4"/>',
            'server' => '<rect x="3" y="3" width="18" height="7" rx="2"/><rect x="3" y="14" width="18" height="7" rx="2"/><path d="M7 6.5h.01M7 17.5h.01M12 6.5h5M12 17.5h5"/>',
            'receipt' => '<path d="M5 3h14v19l-3-2-4 2-4-2-3 2Zm4 5h6M9 12h6"/>',
        ];
        return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? $paths['spark']) . '</svg>';
    }

    public static function brand(string $href, bool $legacy = false): string
    {
        if ($legacy) {
            return '<a class="ac-brand" href="' . self::e($href) . '"><span class="ac-mark">' . self::icon('spark') . '</span><span>Obc</span></a>';
        }
        return '<a class="ac-brand" href="' . self::e($href) . '"><img class="site-mark" src="data:image/jpeg;base64,/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAYEBAUEBAYFBQUGBgYHCQ4JCQgICRINDQoOFRIWFhUSFBQXGiEcFxgfGRQUHScdHyIjJSUlFhwpLCgkKyEkJST/2wBDAQYGBgkICREJCREkGBQYJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCT/wAARCADwAeMDASIAAhEBAxEB/8QAHQAAAQQDAQEAAAAAAAAAAAAAAAEEBwgDBQYCCf/EAFEQAAECBAMEBgUHCAgDCAMAAAECAwAEBREGEiEHMUFRCBMiYXGBFDJSkaEVI0JiscHSFyQzVnKCpNEWQ1OSorLC4TRj8BglRnODo7PxJkXD/8QAGgEAAgMBAQAAAAAAAAAAAAAAAAQBAgMFBv/EADARAAICAQQBAgYBAgcBAAAAAAABAhEDBBIhMVETQQUUIiMy8GEzgRVCcZGh0fHB/9oADAMBAAIRAxEAPwCzcEEEXJCCCCAAggggAIIIIACCG8/PylLkn56fmWZWVl0Fx151QShtI3kk7ohHGvSipcrLvyuEJF6emj2W56bR1cuk+0EE519wISDEN0BObriGW1OurS22nUrWQEjxJjTOY4wq051bmJ6Ghe7KqfaB/wA0UlxHimt4smlTWIKpPVJajezyiWkdyWx2UjwEaxLTZbzIbbKOaQLRXeTR9AZKfk6kjrJGclptHtMOpcHvSTDiPnvKOqlH+ulHHZSYQb9YwstrHeFJIMSdg3pB4zwu4hqoTP8ASCQTYKZnVfPJH1XgL3/azeUCkRRbmFjnMC48ou0Kiiq0Z5RCVdW/Luizss5a+VY+wjQjUR0cXAIIIIAEhYIIACCCCAAggggAIIIIACCCObxntDw3gCVbfr1RSwt0HqZdtJceetvyoGtu82HfAB0kaqsYrw/h/Sr1ymU8+zMzSG1e4m8Vg2kdIHEGLnnZOiPTFBovqhLawmZmBzWtJ7I+qk+JMRY2lDrilpyuOK1UrNmUe8neYq5E0XbY2sYBmHA23jKglR0AM4gfaY6aTnZWoMCYkpliaZVucYcC0nzBIigLoKLlQ7A393+0OKXU5/D8yJykT83TZi+jso6pok99tD53iN4UX8giuOzPpJzyZ2WpONy0/LuqDaKs2gIW0omw65I7JTzUALcQd8WOiydkBCQsESAkLBBAAQQQQAEJeFhIAFghIWAAhIWCAAgAJ3CI/wBpW2fDuzqXel1OoqNcCR1VNZX2gTuLityE8ddTwBir2L9qOLMcPrVWK0+iXUezIyqyzLoHLKD2vFRJirdAXKnsX4bpbhbnsQ0eVWN6Hp1tBHkVRlp2JaHWFZabWqZOq5S8024fckmKDBlLXaRLIynikCBDTT6syUJzA8rEH7ojcTR9CyCN4gikuE9q+M8GuINMrsy9LIOsnPKL7Khyso5k/ukRarZjtHkdpeHvlGXZ9FnJdfUzkoVZupctcWPFJGoPlvBiU7IZ2EEEEWAIIIIACCCCAAggggAIIIIACCCCAAggggAIIIIACDjaCOd2gYtbwLg+p4gcbDqpVsdS0TYOOqIShPgVEX7rwEFfekDtaTi2YfwfSNKVJTI9KmgTmmnmyeyn/lpVx4lPADWFFzLbPZQ+lFvZFz749zKl9WStacyiSTa5USdwHjE/4C2A0WSpLE1imXNQqbyQtbCllLUvfXIAkjMRxJ47oT1GojiVyGMOCWV1Er6mbftmbf61PK9jCqmCUl5om/0haxUOIPfFmqvsEwNU2z6PT3qW/wAHpN5SSPFKrpPujgKh0a66xMq+TK3TZlhXGZStpfmEhQMY49dil26NZ6LLHpWRItfaaWDe5y+IP/Qhw482y8b7g3r7zb/ruiWKd0aKser9PxFIMhHCXYW6feopja/9mOnKbVnxRUFOk3zejIy34XF7kecWetwr/MQtJmfscNsj2ijZvixdRmJebmZCbllS8yxLFOYkEFC7KIBKTm47lGLaYNxtQseUr5SoU517SVZHW1pyOsLtfKtJ1B+B4ExSvFeD6tgSvuUqpLQ+opDjT6UkIfbJsFJ5biCOBHnHT7GcZqwPj+RmH3y1TJ8iSnvZyq9RZ/ZXbXgCqG4TTSa6FpRadMuVCwQkalQghYIAEtCwQQAJCwQQAEJCwQAabF2K6ZgnD03Xas4pMtLJHZQLrdWTZKEjionQfyEUqxviqbx3iufxHPAtKmSkNSwczJl2kiyUA8eZ7yTEzdKjFbL66VhJi6nmlCpTKr6JBStDabcSbqV3WHOIGo2G6ni6uSlFprSOvmVEDrD2UJGqlqtwA+4bzGc5JdkxTbpDEzTl7NvNDuAv98eS8VLAeTZV+ysHS/jvBixFK6NmEpeUQipvT8/MW7bgc6pN+5Kdw8SYbVfo1UZ5sij1mekif6uaAmEf6VD3mEVr8LdDj0OVKyBxMqWOrcN1p3H2h/OMPXlMopvkcqfJWkTFKdGirdcDN4lkUtpBGZqWWpRHgSB8Y6yldHXCUmlBqL1Sqjide291SL/sosfeTEy12GPvZEdHlftRXbrULDqDbL6p894+yJ72ddJd+R+T6Pi2RYEi003LfKcsVZ28oCQt1BJuNLkpOm+xjPi/o94dn6WtWG2XKbUWgVNJ69a2nj7Kgoki/tDd3xALQLZWysKS42ooW25vQoGxSe8G4jbBqY5VcDLNglidSPoKhaXEJWhSVoUAUqSbhQO4g8RHqIm6OGM1YiwV8iTSiZ2hFMvcm5cYVctK8gCj9wc4lmGjAIIIIkAghIWAAggggAISFggASIk26bY5jACZah0JLSq1ONF5T7iQpMo1ewVl4rUQbA6CxJvoIlpa0NoU44pKEJBUpSjYJA3knlFEcdYhOI8XVutuTJmUTU46WXdbKZCilqwPDIE2EVk6A007MuzU7MT80Vzc5MuKeeedVdTi1G5UT3nlDczT17Fqw+oof7R0+A9mVc2jPPLk0olpFhWR2cmb5ArflSkaqNvC198SOnouoS3cYrcQ79WSGX3Z4UyarFB7ZPkYhpsk1cVwQkhRAK2FeKdwPcRwMLnKXG3Uk2X2T3i1xEszXRrxEy+FSdbpMwncVOJcaJHgAr7Y3VB6NTCVIcxDXFvJQb9RIIyA+K1XPuAir1mFK9xZaTK3VEFOzOUOlS0pKlAAk8bC8bzC+Ma5heYdmcPVubpy3socDCxldy3tmSQQq1zvHGLR0bZng6gthEjh2nBQFuteaDzh8VLuYjDbXsqptKpbuKKBJNyoZUn02UaSA2pCjbrEp3JIJFwNCDfhrnj18Jz21RfJopwjuskrYltkc2gIfotbQy1XZRvrQ40MqJtq4BWE/RUCRmA01BHECV4oVhjEk7hCtyeIKQspmpFecIVucTay21dyk3HuPCL1UupMVemSdRlr9ROMNzDd/ZWkKHwMdGLsSY6hYSFiwBBBBAAQQQQAEEEEABBBBAAQQQQAEEEEABEYdJCVXMbJqktN7S8zKvKH1Q8kH/NEnxye1iVlZ7ZpiWVm32WG3ZB1KVurCU9Za6Bc8SoJAHOIYFOMFyCKrjShyikFwuT7AULX7IWFKFuVgbxcJ55tlHWPOobTf1lqCR7zFd+jbTmZzFVRqq2w4qTkkhq/0VOqsT3GySPMxvcQ7NHcZ1ibmq1WKlW55pSi6zIrbYk5AbwylblwVAcAL8VWvHF1ijky7ZOqOppXLHj3RV2TahaVpC0KCkncpJuDC8YhbAeFm8NVOlVXD9YxKxRJ11Da0T7DZl5gqGiLBQUkk6BzJa+4kHWaAY5+XGoOk7H8WRzVtULblBbhEQ7Qv6UVGsT7zeMJqhYdkj1SnpOUWUNrCQVBxaVBRNza47IuBe940dIltqeF6kgylXmauQC6KVVFZXJtoet1ZUpQzAbwFhQ0uLRrHTXG9ysylqadbXRsOkvKMKkMPzRFnkvvNBSd4SUAn4pEQW+4TJu3Nz1atU8dN4ifekJT1VLBtHrgDzBl5hIUy4LFIeR9Ie0FJSPMxEWzzDpxZjehUPJduZm0qfA4NI7bnllSR5x1dBzhSOZrf6rZeGkF40iQMxfr/Rmusv7WQX+N4dwXub7oI6IoEJCwQAJCwkLAAQQkLAAQhgjX4grDGHaFUKxMWLUlLrfI9rKLhPmbDziAKp9ItlxjaxUVE/ppSVcQTwGQp+1Jhx0bJRlzFlYmz2nWpBKUqO+ynNf8ojBtOw89NYRp9b9ACqlJ9Wa3P5gFOuTCQ5YjerKpaBfgFWGm7p9gFMNKwVWMRy8oqdqMw6tptlBAK0tJGVsE6C61HXw5RztTmU8Mmvfgd0+JxzJP/UmgJPAXg8Yhl3ZTj7GDxn8U41XT3HDmTJSGdTbA9kWUlOnn4mOxwNgvEWD5xbU1i56t0pbZAl5to9Y0u4sUrKjpvBEcmWKCXE7Z1I5Zt8xpHamEKTa/CA3sbWvwvES1XYbUsTzK5vEGOqnNPrJIS0yEtN9yUlRAHhaKY4xl+UqLZJSX4qyWlJI7oqHtFl2pfaBiENAIIqDtrbtTcg+ZMTlg/AuLtn1Zl25avGu4efV1cxLTN0Oy19ziLkjQ2uARcX0JiLNv1IZo20B2bZTlbqMqibcSB9MEoUfPIk+JMP6FRhlaTu0I6xuWNNqqZ33RNl1mpYqmyeylmUZt33dV/wBeMWMEV1wVKjZwMKPvU5FPnmX2mqw6FBXpLE2lYzqUN+R1CdD6uXTfFiyLGx4R1sORZI2jm5Mbg6YQQQRsUCCCCAAggggAIIISADhNuc7MyOybEjsqpSHFS6WSpO8IW4hC/wDCoxTJxakgJQlObmfoiL4Yxw+jFWFKvQ12Hp8o4wkngop7J8lWPlFCJpbsuFB9tSHWiUuNkapWnRQPgQYpIEWz2QyDNP2a4fQwB89KiYcI+ktZKlE+Z+EdhEcoxANlWy2gtvsO1GpKYbl5aTbvmeeUM5SLAnKkE62OgHOOWa2sbVGF9fN7PlOS6tQlEo+hQHjc/ZHnZYJ5JSkurZ3Y5o44qL8E3wb44XAm0Gu4wqDjE5g6dokqy0VOTMytVlLuAlCQpCb/AEieVo3uMqdXqrQnJTDlWbpU+tafzhaMwyfSA0JBsbgjXSMHjcZbZcGyyKUd0eTxiPaDhfCTgZrNZl5eYIuGE3cdtzKEgkDxhpN1qi7Q8FVpqhTrVQQ9JvMlCLhaVlByhSTYg3ta4jlsP9HzDUiTM16Ym69POHO4t5xTbZUd5sDmPipRjraFs5w1heq/KtEkFU+YLZacSy8vq3UnXtJJINiLg6RrL0Y/i22v9jJerL8kqf8AuVFMxaXcdN9EG4OhBtuMX0wVJKp2DaBJL9eXpss0rxDSQYpnjyhsSu1Kp0kqRLyz9TQLk2Sht0pWT3ABaj3AReKXWy6w2uWWhxhSQW1oUClSbaEEaEWj0WKW6Kkvc4c47Xt8GSCCCNSoQQQQAEEEEABBBBAAQQQQAEEEEABCQsEABEcbSap1GIqa0sBz0OTcm5dkoKw7NLcSy12QRcgFdtRbMTcWvEjxFGOnBV8fSvydb02mMKkm3DqgTDoC1LI4hlrtd6nkiF9U6xM206vIjgtndHnp3FOLJ6RSqkUifca9KdCsrrLyc5fl2zuSQtSrr4DdqbjuW5eTn6cM6G6fhWWRmQ16vpiRrmXxDR3gb13udDYvVUECWlsPy7S0UtpOeacUe1M3JOQniVKupZ43t9I289ezUnnKlOLS3R6cSpkq9V5xO9480p3J5m6vZjgzybnf7/6diENqr9/8NRin0d6hzFXxCH5enMpvIU9C1NOl2xyLVlIPWeyncgXJ1vbY06pVFezhmomYa+UvkkO9ctQyF0NesSdLX1vuhtU596Slk1ecaHyrPLElSZJz+pU5okEe0R21nglJHDV9U8Prl8E/I0iOuck5ZoMBe51TJSpKT3KKLHxijapJ+SyTtteDW0VUnTqQ1VZV92ew/VGw7OekrLqmlqFlOqzX7JOjidySL2AzQ7mKezKIao0+pxymOrT8nzgWQ7Ju/QRn3gj6C+Pqm+mbIxUJVtUvXZNQVR6zkL6SNGXVWCXCOGY9hY55T7UZJaQZYXMYZnEFcg+0pUnc6hv6TV+aCQU8cpHsmJb5/f20Qlx+/vJHm3GszEvgN2jVdSfT0zcutt5IypnGQSesA4KBACk8CQRooRj2L4abwLP0/Fk1PU+ornkNyL8vLrCl04PuJSleYEhRzZUqFhYE2Jtr2OKMK/05w07Rao2h2q0t5LrDqxYPKTqlV/ZcTdKuRzchDErlp6tplpRvq1YkmqfMMNlFlIUy6kTKCObaWBccLw7pszjthDzz/wACmfEm3OfjgnOCA6knnBeO2coIWEggJFgghIAFhIWEgADEebZH1ztMpmGmlEKq80kO2/skKSP862/IGJDtEaYqbequ0Rt1ptTjFEYbSq39otLjhT4/8PGGpnsxtmuGG6aRyeLZVmrbOqu24+iUbrVVS0h5VsraTMoaQrXhlbSY89HxDrGBZiVmUlD0tVJllxHsqGW4994d4xp7sps9o1NVLhx0OMNraULhS+qWcp8VaRsNmbEpKU6pS0stTq/TEvOuq3vKcYaVnPedb9944Up/acf5v/4diMPuKX8UZq3jt3D9RdlZzCuIn2AR1M3TpYTTbo7wk5kHuI84cylZnMQUOpzE1RJ6jSoYX1JnVJS+vsklRbSTkA0tc37hHQ21jT4revTUU4OBpVUeEiHDuQFpUVnxyJUB3kRhFp0qNZRa5s2UhMLmJCVfdFnHGULV4lIJjmqtjueoM69Lz+D6/MMBZDE1S2kzbbqeBIBCkK5gjzMdWlACbJFkgWAHAQoEVi0nyrLuLa4dGow7XJ6usuzM1QpyjsggMonVp65wcVKQknIN1rm55CIh26UX5exzT2C6GWZaivTbzh+ilC1EDxKsqf3onS1oj/H7NPerDTiGc9RbTLocJNwpgqcXlI4AZS5fmhMa4Mmye5IyzY90NrYuMJVFcpcu+QclQpLlgOK0ZH0D3JcHnEoYFrK6/hGlz7ysz6meqfPN1slCz5qST5xwVIkXprCOD19WpamG5VTqePVqYLavgu/lG+2RofplMqNAm05X5CYQ4Be90Otg381pdjp/D503A5+thwpnewQl4WOqc8IISFgAIIIIACCCCADytSUJKlKCUpFySbADnFNNr2D5x2o1TG9MkFow3Vny8ytShnSXAO2pA9VC1XUk7+0LgXi39dlHZ+iVGUYPzsxKvMo/aUggfExCNVDDuF6JMpZmZmUqkkxJTUmlRKXGi1ZYCSbJW3lKhbW6bcYT1Wd49te4xp8Kybr9jt6C+xOYepVT6kOuGRbdbUlIKwFNpJCe86eMcNtH2vVvZ67T0TGA58iog+irdmkfOEEC1mwuytR2b31juMHUWYw7hWl0ibfbmHpFhLBeQCAsJ0Sde60bhbr+QIbeyAG4BBIB5gX3xw4Sxxm96tHXlHJKK2OmM6e3WgwlVcYp7D60JcDUo6tZbuNUrzJFiO6G80+prEEgyTZD0tMZeWdKmz/lv7jGzbSUpsVqWripW8mNViSVeXIpnpbKJqnL9LazmyVZUkLQTwCkFSb8Lg8Io3GU+FSNEpRjy7aODx/hLalM1ynDCOMHVUyYSBNqfLLCpReY5jYIBKMtrWudDEkMUhikKU3LVSqVBsgXXPPBwg806AiCWclqnKy882klD7SHUE3SrKoAi/kYcGNMmoco7NqX9jPHgUZb9zZFS5X5P2zViptMsuTj0pLNSxeBKW8yPnXLDU2S2lOnFYiVdnC/R2q7SUAJYp9SUGEDc2h1pt7KOQCnF2HAWjk6pImtYtZaTLtA01TLqpo2BQ2tLmZN+/KkeF46/Zu11tJnawUkCsTzk41fiyAlpo/vIbSr96OhoHKU79qQlrIxjCve2dbBBBHXOaEEEEABBBBAAkELBAAQQQQAJCwQQAEEEEACFQR2leqNT4RFWCpFcxKs1+YUFPT7Kpgcwp5xTqyfG7afBAiR67Meh0OpTN7dTKPOX8EE/dHHYaZ9Hw5SWSLFuSYTbwbTHL+KTail5Oh8PinJs2KkhaFIULpUCCOYhhN0lM65JtEoRJS6g4ZdIsFqTbqweGVJ1tzCeUbCNTi2prpGG5+aYNpjquqY73lkIR/iUI4sbukdWVVyc+1TP6cVCYrJmX5ZmTdLNJeatdBQrtvAEEHOoW1GqUjnHQsylZ65hUxU2S03+kS3Li7x8T6o8PfDGmYXeoVKlpal1ebk22WkpLS0JfauBqQlQzDwCgO6MrQrcyrI1XqUu28pp6sw/wDetF5NPp8FY2u0MaVKtSNYq2GZlsLp0+hc7LIO7Ks2fbHgpQX/AOoeUb2Up6zISjNQWJiYlVhSXwbKUU3CVnvKfWG7UjdHPViRmKRVqFV5upzE4tM6JVeZCG20IeSUaJSPbKN5O6OxtBN9Uwik2ebRzBlVUXGUhUEtjqFVNlSVW9X0ltbDqR4rDSz3kx1No1GIxmTSW+K6xIAeT6D90aaSTjljXkpqYp43ZIcFoII9OeeFhIWEgJFghIIACCCAwAEcDLaYqxUg7/TmVeRlGbfZHfRwYARjXE49pcov3y6R/phD4j/RY3of6qGmM5B6fw1PIlUgzbCBNS4P9q0Q4geZTbzjltnOIU1qvVJ5Mo7KNT0lLTbSVqSoOZVONqUkpJuPU1Nj3RIg14RFVOflcJfIdWcUlmUlH36TMK3BLK3ShCj3BbbZJ5FRjiQdxcf394OxJU7/AH95JT8TYRrlopGK6SU2lKpT3wDwcQq27zB8xGxtGtnMN0ieeVMPSDXXq3vNEtOK8VoIPxjONe5d37GJrC1NT6OlbC30SxBZQ6oqCCNx13kczD2arEjJzTMk5Mt+mPk9VLhV3F2F93AabzYcL6xqk4Zpz6w27I1Mo49bUnlI93WG/ujbU+k0+kNqbkJOXlUq1V1SAkq8TvPnE/T5I+pjkm4uAdddYiiu1SYqGKKzR5eUdK6tONUtqazJCEIQ0gPW1zZkhThta3foYkiv1ySw1RpysVBwIlZRsuLPFVtyRzJNgBzMcbhSnPIq9C9NSkzfUzlSfI1s+4U5gPDrlDwAi+Ljl/vuVnzwv32JBabQ02lttIQhACUpG4AaARjwhdWMcRKG5MrIo87vn7xGWPGCBfEWKV8nZRHkGL/6oa+G85v7Cuv4xf3OwhYII9AcYIIIIACCCCAAggggAIjDEdIYwxMPtzyFow7MzJnJacb/AP1kwVZlJX7LZUSpKj2QVKSqwteT4QpBBB3HeIyzYY5Y7ZGmLI8ct0SNsN1+XrUzVpeXnpedEnMpCVsOJWnq1tpUnVOmhKh5Q7qWIqTR3ksT080w8tOZLar3INwPMkEAHeRYXhMXy8nhTEEhW0tS8lTp1lUhOLQkNttuAlxlaraAG7qb81Jjkqyt2bwrUppTCzP4ieQ1Iy67JUNAGBr6pASXTfcSeUcHPpvTybX1wdfDqHPHa7O3fl01GTUw6H2kvI7QQ4W3E8fWSbg+Bjk6xM4SaZTL1qupm5WVUCtp55TqLjd1uW4V4KhhOSPps7U14rp2I5SVmHUlkSs267LobCRfMGFEglWYnMm1rQ5o2FJFbhqOHK6xPFB7CZ5tE2hj6qLZVNeR8oxUEuW/3/U1c2+kbxGMaOpoONOTRltEibEm76Om+gJXlCbXI1vbvEeximSROJp80l1mbDiWHQG1KaacUbISXLZRn0Kb2JuOcaGrN1acU+xi+XfTRjpkpAU406n/AJ5HzoF+CU5bbyY1Uimn1ecPyXTPkqgVZhUizNtZUl+aBztvKbvdOXqzlURmJOoAtFljjRDySs6elYUmcW4mxJ19TMvRkvS0pMyzLVnZnKwlZR1t+yghyxAFyLi4vEpobQ02lttCUIQAlKUiwSBoABwEcbsoLi8OTT04WxVXqjMLqLaNzL+YJyC/AIS3Y8QQeMdpHoNPjUMaS8I4uabnNthBBBG5kEEJCwAEEEEABBBBAAQQQQAEEJCwAEA13QWJ4Xir23fbK5iOcdwvhubUikSy7TU0ysgzjgPqpI/q0n+8RyGtoQcnSKykoq2TLtAxS3MUiqUWQl514LUJCeqDTBXLyKVj53OofSSgncCAVJuRrZ1LOMOS7S5Zba2FJHVqbUFJKbaWI3iK67Lduld2eLap80FVWhZiVSyz86zmN1KbWeNySUq0PMb4n1hinV2lIxds/dbmpR8lczTG+yl5X0sqT+ifHEaBXHUhQQ+JaLJKmvYc0OrhBtP3NiY4ivVuSquNqRh5x8Il5V30p9ah2HJjKepYzbs1ipdjqcqbRodpu2qTw3TUS1CUmZqc02VozggS6dQVLSdQQQRlOtwb2tGeRwqmUwZSau5LqnpaqSLT9aCklai8pIX6SRy1sq3qhKCLBJjk49JkcHka4/5Olk1UFNY7JPELHDSc5iKksoak56UqcrYFtNQzdYE8LPIvnFtxKSe8w4ViTFKxlRTaIyT9NU064B+71ab+8QpS8jXPg2GPZRE3hKpJU+3Lqbb65DziglLa0kKQok7rKAMPMMYgl8UUGSq8sezMtBakcUK+kk94Nx5Rxs7TpmfmZZ6ruv1yoLX+ZyLaAhrOP7Nm9tOLiycu+4jDVZtex4SVVqs4lyXrc6UT0u2n5uVeUkqzt8SgBNlX1J7WlyIYx6eWSDcFdfvBjPNHHNKbq/3kkzWNJimYZp8tTqlNOJalpGqSj7y1mwSgOhJUTyGa/gIcsVN6szCZCgNtzc0UJW46s/MSiFblOKG8neEDVW/QdqNPjLE2Bdl60uV91eKMS5c6JdYStTd9xCD82wnvtmI9qN9FpMk5Ka6F9XqoQi4e5KUvMsTjCJiWeafYcGZDrSwpCxzBGhEZOMVVoPSKrNHxE4+KbJS+HpmcMw/TWUlamUqtnLazbW912sAVE6C8Wdo9dpWIZRE5R6jKVCXWAoOS7oWLHnbce4x6GUJR/I4sZKXQ9ghYSKlggggvAAQQWjl9o2P6fs5w09V52zz6j1UpKhVlTLxGiRyA3k8APCBKyLNzWq3LUOWQ6+l1515xLLEswkKdmHFbkoBI5EkkgAAkkARwlMqCzX6qurysxS6nUporalJtOUlltIQ2EKBKHDlTmOUmxUeUVcfxliKYxM5ig1eaarTjhcM0yspKL6ZUjcEAaZd1hxidtnW3el43YbwrtElpUPPkIZninIy8v6Ob+ycvuUkgX3ZTaKazRSyY6ZbTapY57qJLvbdHCPSsjKVKlUycmGBKSr6qhPvP2DaWGbrcWu+llOKQnX2of7Qa3NbJqU+9UTMVGQIyyM3vcK+DDp3ZuS9xAN9R2qyYox9VMVMuocKmGH8rjyAdXim+QHkhNzlRzJUbqNxydH8PyPN9XSOpqtdjWL6e2T5g7HTaET78szNP4Ubm1NyLim1ekSjGRCklSTdS2iFXSfWSm1wRukaXmmJ2XbmZV5t9h1OZDragpKxzBG+ObkcFzFPwxRK5S2FvMOUyVTOSjKbuEJZSEvNj6SgNFJ3qSBbUWOtaoyGx8oUOozMgiZJWXZFaSw8eJLagUZuZsFc4V1uLZkbapPpjGjyKeNKL5XaO6EMqzWpCgyZm6g/1aCciEgFS3VnchCRqpR5COYtiA6KxPM2+rJsBXvyH7Iwijok5xqadE9VKtM3bl+tX1kw9zS2NEtp9ogJSBqYVik3S5f8AAzK0rfCNPNYhlq9ityj4syUxmfpq26My6btMTTvWISp5Y7PWlIOXgnUAk6x1OFEiqNyNTJ6qZl0LZfZUO0kkZXGzyKXED+6Y5TbzgoUHZSJueU2/VZmqS7j606oQMjiUtIv9FIUdeJKjpewi3BG2So4VqDJqQcm5ZxYTMulV1KTYDOocVpAGv0gNdQDHayaCc9PFxXMfY5GPWwjnkpdMtMshCVLUQlKRckmwA5xo6HX1U6s1asSdMqNRoUzLtOTE7LNXQ041dJUnMQXUlBFy2FW6vjeHLbUjNUZeKsZOpkMPMoDzMjMaB1P0XH071FWmVrvFwVGyYW2kdIeu4pccp+GlvUKjDsBTZyzL6frKH6MfVTrzPCJ+HaCalvff72V12tjJbF0Wll5libZQ9LvNvNLAUlbagpKgRcEEdxEZYpXsq2kTWzPEKZodY7SJkhuflU65kcHEj207+8XHK1zZGdlqlJMT0k+iYlZhtLrLrZulxBFwQeVo6uTG4Omc+E1JcGeCEhYoXCCEhYACCCDebCAAgjRYix3hfCaSa5XqfIqAv1TjwLh8EC6j5CIkxl0qaRJsrlsJ0uZqE0sFLc1Np6llBt62T11Ab7EJvziVFvohyS7O/wAcuiv1VnDGQOSTDaJ+oo0+e7R6hjXgpSCs9yANyo5LGFBXNSrFSrDjy8kygvLlb3pzGpKmdL5swRmctmy5rWGkYdi3yhPYQXX6xNvTlRrU27NOvvG6lJB6tAHJICNANBfSO4m2TMyrzCXVNF1tSA4negkWuO8b487rM7eZrxwdvS4EsSfnk0koirsS7czTKnLV2SULoEwpKHFD6ryBlV5p/ejGtVCrc6huelHqZV7WbLnzEwf/AC3UGyx3JURzEa2iU+UklN0qV/8AxyuMtgFtkXl54JFusSg9lwHebWcTfUjedy9PIcbFOxPT2ENuEBL4GeVdVw1OrauQVx3KMLvh8Gy5XI8kZarST6WnptuoSp0DroDb7fjlGVfjZJ8YaVXBtNqE6zU2UmRqcu51zU0wN67EXWj1V6EjXWxNiI20jKiRYDCXn3UJPZ65edSR7OY6kDvue+M5N4z3tO0a7E1TNNKTczh3EElVX0NNs1Jxun1JDZ+bKycrD4vuOYhBvwWL3yiJHMR1iyipxFhmqUhQ/wCLlnGknku3ZPkqx8ohTAPSXxDhaUlqVXpAVyVbGVDy3iiaQBvQVEELtwvY9+kd34XOWTG4+DjfEILHNPyWwgiMaD0i8AVoJTM1CYo7x3on2SlIP7acyfeREg0us0yuMB+lVGTn2j9OVeS4P8JMdFprsSTT6HsEJCxBIkLBBAAQQQQAEEJCwAEcftP2kSGzTDpqMwgTM6+otSUpmsX3LXuTwQkak+A3kR2AFzYcYpRtqxw7jzH885LukyMkTJSljdKWkkhSx3rUCfDLyi+OG50UnLajXYn2n4yxvMu/KdfnUsFRzS8q4WWAPYShJFxzKrnvjngMosAABoLQNtpbQEIFkiPVo6MIKK4E5SbCOu2ZbSqps0ronpTO/IPkJnZK+j6PaHJxPA+R0McjHlS0tpUtRASBck8ImcVJUwi2naOi2wYlomL8e1GsYeZKJOYSgLdKcvpDoT2nMp9W+g78t+MXH2VoZVs5w0+jUu0uWKlf+knSKDy93ny5lyhSs2XkIud0f68EbLJCXqcwhv5Nlut61w5U+jErKVE8k5VoP/lxz9RDbGNDOOVyZscZYfpuD6fM12WnpCnU5q635KeVllrk/wBUoAltRP0QCkn6IJvHKYTxRTtoFT+S8PPU2RmEt9a4qcdS66E8S00hRC7c1KTbiDEfdJKpYhrb9Eqk2l2Ww/M9b6BKKSUlKk2+ccHtrSbgfRGm/NETYbVVU4gpvyC661V1TLaZNbfrJdKrJPhrrwte+kKf4bhyr1ZLkZWvy4/txfBfHD+Fafh3rHWA5MTrwAenZg5nnQOF9yUjglICRyivnTDn2/SsO0xggPBD844ngb5UIP8An90T5hrEi5+RmGqsGpWp03sT6b5WxpcOpv8A1agCRfdYg6pMU8274kmcWbQqnOLBaZZbal5VtQsUNZMySRwKs5URwzW4Rtp4fUkvYxyydWyRavtmouBNn1Jwxs3Wlcy/KNuPzygCqWKkjMVe0+eR0SAO4RBrzzsy84++64886orcdcUVLWo7yonUnvhrKFsy6OrFk2tbkeN++8Z46OHFGC4FZzcmA0jHKTD9HnkzEnMPSri1XQ8w4ptaFcsySDrGSPLjSXkFCtx+HfGko2UTolHBfSJxfhuZbZqswrEFPBHWNTNuvSnmh3eT3KvfmN8WooNckMTUaTrFLfD8lONh1pe425EcCDcEcCDHz/liU5m1m7iT2j7XIxZDop4lddla3hh5wqRLqTPyySfVSs5XAO7MEnxUYUzYkluQxim7pk/wQQi1JQkqWoJSkXKjuA5wqbkb7atrzWzGkMtSSGZitzoUZdp25QygaF1YGpF9AOJ8DFVcQYvxFjScTUMSVN6efSClpKwEoYSTcpSlIAF9L+A5Q42hYtc2hY3qWIFqUZNTvVSaTwZRoj4XV4qMaSHsGJJbmK5clukEeVKQBlWUgK0so74VRCUlR3AXMNClUy6bJCCpu1l66X3i3jujacq4M4qyQqjthrM7sxdwJUm/TQ6422xOvHMptlJzZFX1KgUgJVwBPIX4JDQSCN5IteMFRmPUlW7lYspRGpAG73w4ZS4UJU7bPxCd0UhGKbotJtpWXw2Wz6ans3wxMpN81MlwT3pQEn4gw3xThemyCJzEMtUWaE4hJem3XADKvADVTyLjX66SFcyd0cV0ZK04cCSlImnCoBcw5JqUfopdIcb/AHSpKvBwco5jpH1OtYowsKhTXFpwtJTqWXAkH88XqA8TxbSsBKRxJzbsscqWJTlsl0OxyOK3R7HlG2t0XEdWlKRJz1Ipr00vq0T0wsraJvYZEWSq54dZkHjuMz4fwrI4fLjzZdmp58APzswQp50DcLgAJSOCUgAcr6x8/DlCVZhdNtRF2dlVSr1KotJw5i5a3Ki5JIelJlwavJygqZUeLjYI1+knXeFQPQ49P+HuWeryZvzZyXSynkt4KpEhcBczUwu3MIaXf4qTFWUumSmGZ1CGlrlnEPhDouhRQoKsocRprEzdJyuuVrE9JyOkyLDL6JZAOjllpSt3zUlSR3N34xCU+HVMEN7j61hc27of08ftCeV/Wd/tP2tVPaZOMOTAXI0iWSDLSJV6qiNXFnireByHeTfiwQoAggg7iIZtOmeYQtOXOhXaSd1/+jHuWcygJINlKVZQ3X5WjaFRqK6KSuXLHV43eHdo+L8EONpouIJ2WkwezKrV1rCTfd1argAnlbXxjRwi0pcSUqAKSLERecFJclYya6Lk7INqjG02jOqeZblKxI5UzkugkpIPquIvrlNjodxBGuhPfRSbYti5zBu0ikOvOlMvNOCRmFE6LZdISCe9K8h8u+LtWtpHOyw2yocxytWEGpNhCRwu2zGLuC9nlQnJRwtz82UyUqoHVC3L3UO9KQpXiBFErdFrpWcVtM6SMvh2ozFFwrKS9RnGFFt6dmFH0dtY3pQlNi4RxNwL84hLEO1bHGKCsVHEk8GVb2JVXo7VuWVFr+ZMckUJKMmoFtDxHfHlpZUntesk2V4x0IYYx7QpLJJnqwzFVrqVqVcT4mEkZSYqU2lmUbU9MvuBhhpO9SibAeZ+EeHnSiyUAKcVokfee6J26Pcvs9q8iqj1NKpXGDj5eYnVEIXoCEiWXwIBN0H1rm4UN0Z5uEbiiccVJ8kr4aoyMO4dplHQQoSUs2wVDcopSAT5m5842doYuqn6BPNU6uZFdcrJKVBtOVqZPBCh/Vu/V3K+id6Q+WtLaSpaglI1JJsBHhc0Jwm1Ps9dinGUU4dDGsUeSrMmZaeZDiAc6VXsptQ3KSoapI5jWODoe02my2InsLVaqy06yHRKMzrq0BSnSP0Lqb9rgOstYk5TrqW20THNXq1IqslgllbqZSUXMzdTGiENg2IaP01myrEadlWtxaKz9TmRzB58Y6eh+GSzRcpul7f9nP1nxBYpKMOX7/8ARevLlFgLW0tygGkRHsvx5XpDCtIdxbLvP02dDiJKqIBWpKWyRlfG/ckkL1uAb7iYleVmmJ1hExLPtvsuDMhxtQUlQ5giObnwTwycZD+HNHLHdEy3tqOEVH2qYZXhbGVTlFp6qXmHVTko5wKFqKtP2VXSfDvi1c3PPelN02nS/plTfTmbYzZUtovYuOK+igc95OgBMchteZwRhLCszK4sHy9iSpMkS+SyXmiDcKa3hhpKhv1Kra5zHU+ELJCbmlw+DnfE5QlFR90VebUpTaVEFJIuRyjLLvPSb4flXnZZ5OodZWW1j95NjDdDjiFht8pJV6q0iwJ5eMZo9XSa5PP9EjYT6QON8LutNzVQ+XZMGypeoHMsj6ro7QPjmHdFosD42pWP8PM1ukqUG1ktusufpJdweshQ5i413EEEb4oiz84pTvA9lPhEwdGnFTlFx4qiOOESlaZUjIToH2wVIV4lIWn3coVzYlt3RNseR3TLXQQQQoMhBBBAAQQkc/jvG1N2f4bmK3U1Zko7DDCTZcw6fVbT48TwAJ4QBZxPSI2hPYOwf8mUqaDNaq6upayK7bLH9Y6OWnZB5q03RUuXYSw2EJ8zzMbfE2JanjCuzVcrD3WzkyrUD1GkD1W0DglI3eZOpMa2OhhxbFz2J5J7mJBBCxuZHk6Rr5l70h0tJN0NntfWVy8ocTz5bSG2z84vd9UcTDaWaDTyDayVApHiNf5xnJ26LJVyO2W+rR3nfFs9g9Ep2Kdl9BdnQ4pVPemZdaEqsh9AfK0ocH0kg5VW5jkSDVARabonVAP4Iq0gVXVK1JSgOSVtoP2hUYatfQma4H9Rm6Vz0knZ5JsPJvNO1Jv0ZQ3oISsrPhluPMREHRjl5B3arKenhTzqJSYck81rIeAGu7U5Cu0dT0t6wp7EVAo6VdiWlHJpSfrOLyj4Nn3xHexOfNO2sYYeBsFzZYPeHEKR9qhGeOH2Wy0pfcLk13CtNrk0xOTnWtlpJQ71a8qZlm+YtO+0i4Bt4jcVA0YxXV/6R4mrFXVqJ+cefT+ypZy/4bRdXaxX/wCjWzjENSSrK6iTW00f+Y52Ef4lCKKpSEJCRuAsINHHthnfSGjSzLTJQfUcNvBXA+cPhDGoJDgQgXzK1JHADj9kOJV4vNdr109lXjzhyLp0YPqzPBBBaLlTE+hVw62O2jh7Q4iJN6OVcl6ZtPkg9MJaaqEq9KJKjYKWrKpCfElFh36RG8Ny8/TpluZllFCkuJcQoG2RwEFJ8yB5xlljcWi8HTs+hx0iEukTtWNCkF4Oor9qnPNfnryDrKy6h6o5LWPcm54iOpxftipdB2byeLpVSJiYqzKfk6WUdVvEahQ4BBvm8LbyIqHPT01VJ6Yn5+YXMzc04p155frOLO8n+XAWEKYMW52+hjLkpUjAkBKQlIAAFgBwhYII6AoBFxYxgc6uRaU4lN1HspBJNzwHhGfjGucd9LfzDVCeyjv5mKSLIJJJU651hzKvnJ53/wDqH5hstAYUy4NwORR7j/vaHMEVXAN+5Y/o1U+RxVgGrUWdW+hUjVOvbcl3C24hLjSQQFDUBQDiT3E8dYlDa03TKfsmxEzMyzYkWaatttlAypSbWbCeVlZbeEQn0S6r6PiuuUpSrCbkkPpTzU2ux+DvwiROlHUzJbL1SiVWM/PMMEcwklw//GI5uSP3do3B/RZVbBglGcY0Nyp3fkU1GW9IQu1lI6xN76buMX3rdDk6/JeiTodCQsOIcZcLbjSxuUhY1Sd4uOBI4x883CpLaig2UBcHv4R9CsOVH5Yw/S6je/pcoy/f9tAV98aauNNMpgdplSukZNsubTHabKoQ1LUmRlpJttHqoGUrsB++PdEYRvsfVgYhxxiCqhWZEzPvKQfqBWVP+FIjn3XA02pZ+iL+MOYltgkYTdyYxLno06txJ+bFkrA49/l/OH6WWgrrEi5OoN9NeIhsJY+jgK/Sese8nfBIu5by54C6PDl5RKVPkH/A9vBAII0KGN9jrkWuUqScyVDek84uHsGx+/j3Aza6g71lXprhk5wq9ZdhdDh/aSRrxIMVAMdbsw2gTOzfFTVVbC3ZF4BioS6d7rN/WA9tJ1HmOML58W5WuzbFOnTLsndFeuljU1XwzSUq7JMxOLHeAlCf8y4n6QqEpVZGXn5F9ExKzLaXWXUG6VoULgiKgbecQzNf2nVZp5d2KWoSEujglKQCo+JWpR93KFcEbmjbK6iR7eMDrgl3CtW5adw3lQ+83+EZlAWuTa3HlGBpKphSXljsj9GP9UdB/wACqPTDSgS45q4vfySOQjOlSkLStKlJUkhSVJNikjUEEbiOcEIYKIsspsd20SmMZQYIx2WpiZmE9TLTb/qzg4IWeDvJX0rcFb8tfpE9M7Q5PAldnnJmiTNOfmZJ5DuV6YUgpCUvAesUAnuXYE8RFZEuI6wIzjONQAqxHfHcbPcbVeY22YarNeqDk68p9qSDzpGjSkloA+BVcniSTvjn6jRwb310N4tRKK232W6wzhBikU5Tc4GpqYf1mFlsIQskWtlGiUhICQncAAO+KG1lhlNUn0UxxaZNL7wlgoAkNhZCLn9m0X8xpUzRsH1ypXymUkH3geRS2oj4xQBsFKEg7wAInSRu2VzvovNQcOUeu7OaFLU9KmJQ06WXKrQbLbshJQoH2gdb84iHF7NWwLtAwvRsMdW7Vq488qoIeV1bEySpPbKB2W7dsjINwtrEkdHWqmqbJaOlSrrk1PSh7ghxWX/CUxA3SfxDML2tt+gPqamaTLSzTLiDYtukl3MDzGZPuhf0VkbhJWbLK4VKJM2O8dUrYph4sy7iKpimpjrbub3VbutcA9VpO5KBysPpGKqVir1Cv1OYqtVm3ZyemVZ3XnDqo8hyA3ADQCCu1+fxBVZir1mdMzPTaszjq7C/ABI3BIGgA3Q0joafBHGv5FcuRzdnhxsOoKFbjGBTy0IU0v8AS2sk+1fQH+cOoxvMh5I1spJulXsmN2vBmn5FQgNpCBuSLCNthKrGhYsolVzhAk59h1SibAJCxmv3ZSY0aHlOqLak5FI9cfy7ozWuLW0gaUlQJ07PoSCDqkgg6gg7xCxH+weuoruy6in0hT0xItmRfzG6krbNgD+4UEdxESBHKap0PJ2gggggJEPeQO8xTTbNtEc2hYudWw4TR6cpUvIIvosXsp7xWRp9UDvizO2SuO4e2Y4hnpdZQ+ZX0dpQ3pU6oNgjvGe/lFKUJCUhI0AFhDOmhb3MwzSpUeoIIIeFQjy64lptS1myUi5j1Gum3w/MdQn1G+0rvV/tFZOiUrEZSuYdK1iyl7/qjlDyZb+Yugat2UkeEJKoyt5uJjMIhR4Jb5PKSFJCgbgi4ifOiTVAzXMQ0on/AIiVZmUjvQtST/8AImK/S/Yzsn+rOn7J1H8vKJM6PdY+R9rFISpWVueQ9JK78yCpP+JCYzzrdjZfG6mZOkhPmd2uVNsm6ZSXl5dPd82Fn4rMcZgWYMpjnDj406uqyh/95Mb7a21OVfafiabl5WZfZVOqQhxtpSkqCEpRoQLH1Y5yiS8xI4io632HmSJ6XUA4gpvZ1O68UhKPpbU+aJknvuix/Sxr4lMKUmhIVZdQnC8sX3ttC/8AnUj3RV60Sp0lcR/Lm05+SbXmYpEuiUFjp1ivnF/5kj92ImmVkIDaTZThyg8hxPui2njtx2RldyJU2R7AKttCKK7VlrplAWbNLA+emkA/1YPqpJv2j5Aw4227CTs8cGIsOpeew+vK3MtOKKnJNR0Cr71IJ47xfXS0R5/THECZZqVGI6wJdpAbbaTOuhCEgWAACrAARqahOTU+0oPzU4+Dv61xarjzMU2ZN26yd0KqjJCw1kXi41lUe22cqr8eR90OYaTtGVUEItCXEFChdJFiIW8YptRTLuWNiRlHnpAwR6l5ycmZKXYmJp16Xls6ZVtZ7LSFKzKsOGY6nyjJpHhKQgBI0AFhHqIjGlQN2wgJhd0eVGwJJsBFiBtPPFDYaSbLc08BxP8A1zjzJtAG9tE6CGanS/M9adxBCRyTp/8AcbOWTlaT36xnHl2WfCPTrYdbUg7lC0Y5dZcbGb1h2VeI3xnht+hmrfReF/3h/MfZFn3ZBIewusih7VqA8pWVuZdVJL7w6gpH+LJEr9LybKaNhmTB0cm3niP2Wwn/AFxXGUnXabNsT7BIelXUPtke0hQUPiInXpQzqsRO4Pdp7bsy05JPTYDSCvKl3qykmw0uEm3gYUypLLGTN4O4NIgC0XHwrij5F6OklXVLsuSoRyHmtCChI/vACKhu02eYQpbslNtoTqVLZUAPEkRMmIMTeidF/DVIQuztSm1y5HNtp9xavilA84M9ZNu13yGK43ZCbYKUJBNyBYnnHTYC2b1rabWxTaSlttiXCXpybeNm2Ek9m/EkkGyRvy8BrHNEhKSSbAC5MeJR5aGlLzup645ilJNrcL27vtMMzuqiZRq7Zb6T2K7NKBhaYolSdknX5lFnqlNPoRMBY3KQSbN2O4DTneKo46wwcH4lmKaxU5GqNsnrGJuTeStDqDe18pOVW8FJ3eFjGvV1ajfqio88v848TCczdwnLl8IyhilHlysvKafSM7TiXW0uJ9VQuI9xr6e9kecl1aAnMjx4j7/fGwjeLtGTVCQsEEWIJz6PW09FDptYw/V3bykhKvVSTKj6qUDM60P8wHeqIRqFRmavPzVSnFZpqceXMPH661FR+JhrMuLbaK0LUixAUUm10nRQPcQSDGFx1bzvUtXSnetfEDu8YwjBRk2aOTlFIUj0pZR/VJPa+seXhzhxCIQltISkAJAsAI9RskUbEjw6vq0ggXJNgOZjJHlSEuJyqFxygfXAIbJslC3lkJQ2sqKbXOblfjvjzIvvtTSZ1Csr7S0upI+ipJukDwIjBMu51JDdgw0rd7R4ny/nD9psNpA98ZRinwXb9y521yuN1DYXWKvLq+bn6a0tBHsvFA+xUUyMT8/iMVTolrbW585JvtU1dzwRMoKR/cKIgALT7affGWljtTX8l8zui1PRMnOtwNVpMn/h6oogdy2mz9oMVx2oVUYkx1iGqpUVNvz7oQoH6CVZEEeSREudH3EowvgDaFUlKsZBluaR3rLbgSPNSUiIJCTkCVnMbdonieMRih9yTCcvoQ1adU8CSpIcQgpWCLgj2hDiXX2UIKSnsApJN7j+cMFBbc0VtHVrQclcwfhGwlupWgONJyhW8cR3RtFfVwUfRlgggjYzMTzJUQ42QHE7idxHI90Ky6HU3AKSDZSTvSeUZIwzDKyetZUEugeShyMVfHKJJx6LmKfk/E9Rw285Zmps+ksJJ065sdoDvKD/AO3Fm4oDhjEk1h6t0+tyqSmap8wl9KfbyntI803HnF9KVU5Ws0yUqci4HZWcZQ+yscUKAI+BhDPGpWvcbwvimO4IIIxNSOukHKuTeyWudWCSx1D6gPZS8gq+Fz5RTwRf2qU2VrFMm6bOt9ZKzjK2Hk80KSQfgYo7jPBtTwFiGYoVUQoLbJLD5FkzTV+y4k8bjeOBuIb0s0riL549M0sEEYXZhKBZFlK+EON0LHiemjLtlLf6VQ7Pd3xr20hDoSPY9+sdngDZdiTaZUMlJlskolVn6i+CGGu6/wBJX1U+dt8dhtx2V0fZpLYUl6UHHXX0TCZubd9eYcSWyCRuSBc2SN3ebmFnkTmkbKD22RmkZUgco9QghYZMRvNfNONvDd6i/A7j742VCqzlArlNq7RsuQm2pkfuLCiPcDDN1sOtqQoaKFjGCWWVoLa9VtnKq/HvijV8eSyfud1iXaDiGUxNWWKTXJtmnoqEyJZtBSUpb61VrXG6NDM4tqdTqdOna5UX5tuSfQ4C5bsJzpKrWH1fhGglCQ0UKJKkKKSSbk6wswOsLbP9orXwGphaGkwx+pQSfmlZtLPkfDk6NtWqq9XqzUKvMfpp+ZdmVjkVqKreV7eUatj555T/ANEdhHhxME0pRCWUGy3NL8hxMZ20BtCUpFgBYQyl7eDFv3PRhCLgjnCwRcqasu+iTKVn1Sci/DgfKNmIYTzRUpVrX0UPGPUhMDqwgm6Roknh3GM4unRdq1Y+jBOXMssj6Nle43+6M/fCEAixGhi75RUQHNqN0eobMOpaX6MtQzJ9Qn6SeHnDgkcSBAnYNCwxqTpKCwg7x2z3cB5/ZGd2aCAQjU8+Ajo9n+yrEu0iaSmlSZakc3z1RmAUsN87H6au5N++0Z5JpLktCLbOLA+fSPqn7RG3SLADlEqbcdk1F2a4ewuKWlx6Ydffam51315hRSgi43JSMqrJG653m5iLBBhluVhkVOgjFMtFxohOix2knvEZoSNGiiMLTodbSsC1945HiI72q7Q6uzhzCiKXVX5SYlqcuQmerIuoNPL6q9wdyFj3xHwHo8yUfQd7Se5XEQi7tzguTlcRoL6Aj/a3ujDLijkSU1aNYTcOYujpJ/HWJqpKOyc7W5t+XeTlcbUU2UORsIx1TEJqeH8PUdKrt0lqZuP+Y7MLUf8ACG/fGlKglJJOg1MY5azUsXV9nNdxXdfX7IIYMeOlCKXvwqJllnL8nYkzd1aJYfT1X3JH8/5w60AtwhvJoUrM+sWU4b25DgIcRsvJk/Alo8OjM2od0ZDCEaRII0zmbM4pByqQpKgeVgI2su+H2goCx3KHIxMuzjYZTNo+yY1BLnoFdM9MejzliUOITlSG3E8U3SdRqLnfuMT4nwhX8BVVVPrtOdk3r2Qs6tPgcUL3KHxHECF8eRbmjWUHVjeFjE3MIXxynkYyHde+kM2Y0N6grLKkAXKlJAHPUR7Ya6tGuqlaqPMx4SoTTyXEm7Td8p4KVz8BDiKrl2WfVBBBBFiokNZ14pAZbNlrGpH0U84cOupZbU4s2AhgyhbzhUv11m57hy8opJ+xZeTNKy6VJOZIyWygR6lVKyqaWbraOU944H3Q6SkJAA3CGszdh5MwPVPZX4c/KCq5Ds7zCWMn6HgiuU9sMOONT8pUJdqYbDjaiQtly6Tv0LZ8bRjO1OuE/wDA0EeFOR/OOImlKQhDgUQEqGYA7034+dj5RlG6Fcmiw5JOWSKbNo6jJBJRdHRUzEiqfg3ElHSsBysTEiFJGnzbanXFacrhA845uYd6lpS7XO4DmeEY2u3NOOewkNj7T90H/ETYH0GdT3q/2hiMdqde5k3fZ6RK2lgg6r3k8zxhq24ZR0qOjajZY5HnGy3w1m2fpgaHQxaS8EJ+RyDcXELGvlJgsr6hZOXeknl/tD+JUrRDVCwQb4IsQYXE9W6HANFEJWPsP3Rajov4lVVMFTVDeXmdo0zlbv8A2Dt1pHkrrB4ARV0i4sYm/oourTinEDIJyLkGlnxDpA/zGFtRH6LNsL+qizEEJrBCI2LGmxRhCg4zp/yfX6YxPy4OZIcFlNnmhQsUnvBEbmCACFJzoo4OffK5arV6VaJ/RB1twDwKkX95MbmgdG3Z7RHEvP0+aq7qdR8oPlaL/sJCUnzBiUoIs5yfuVUV4MUrKy8jLty0qw1LsNDKhppAQhA5ADQRBvSxk+sw9hydt+hn3Gif22if9ETvER9J6U6/ZiH7XMrUZdy/K+ZH+uJxupIJ/iyqghYQboWOoICQ0mPzd9L49U9lzw4GHl48LQlaSlQuCLGIkrJTGh+bnFDg6kK8xp/KPTJBedfWbIbGUH4n7obPZmm7KBKpc6c1IOn22jM22pzJLk9lHadPNW+0Zp8lmjNLIUsqmFiyl+qD9FPAQ4gAgjVKirAwQsEBAznuwnPyBi00/wBHig4uwPh/Ks0iuS9Ml21TjKApLxDY0dRpm1vqCCOZGkVmZkVVKblJNAuqYmGmQO9awn74+gaGksoS0gWSgBI8BpCWpk1JUM4VadlOqx0d9o9DdUmWpkvV2Aey7JTCdR+yspUPjC0Xo+7SK0+lt+kM0hkntPzr6LJHclBUo+7zi4sFoz9edUX9GNkf4J2J4VwjhmYos1JMVlc9lM9MTjQPXkbgB9BKbmwBvre9408/0YdnU48XWpeqyQJv1cvOqyDwzhRHviWIWMtz7svtRHVC6P2zmgupeRQRPupNwuoPKfAP7J7PwiQWWWmG0NMtobbQMqUISEpSOQA3CMkEQ232SlXRDXSnp4mdnsjNgXMpVWVX5BSFo+0iKuxcTb/Jem7Ja7pcy4ZmB3ZHkE/C8U8h3Sv6WhbOuQhIWCGjAwzLPXtFINlDVJ5GGzy+ulUvWstpQKhy4H7bw/MNH0BlwuH9E6Mrg5d8UkiyPD6utShpJ/SkDy4/C8e3h6Q8lhPqJspf3CG0spTRWpYzKa+aSPaUf9re+H8u11KNTdajdR5mIj9RL4MgFhAIIWNCgWhLQR5cXkbWrkCYGCLkbBJD0DZJh9JFi+05Mn/1HVqHwIjtKrR6dXJJcjVZGWnpRz1mZhsLQfI8e+NfgSQ+S8EYfkrWLFOl0Ed/Vpv8Y3sch9nQXRE9W6MuzypOFyXlajTCTfLJzZyeSVhQHlGagdHDZ9QplEy7ITdWcQQpKai/nbB70JCUnzBiUoS14nc+rI2rwUY2g4fOFsdV6kdX1bbE64tlIFh1SznRbuyqA8o0Fos10itls1iWWaxVQ5ZT9RkWuqm5dsXXMMAkhSRxUgk6byCeIAisiSFC4NxHQwTUo0KZI0xYRRCRdRtHlx5DY1NzyEdXs92VV/aap+YlkLk6RLIWpyeUnsqUASEN39dROmmg48jec1FWysYuXRwrzpmn/wDltnTvV/tDyWaypzHeYaSbXWJQLWFgTGyEEV7hLwJCLQFoKFDQi0eoIsQMmk9Y05KOHtJFgeaeBgYf/Nsy9CkWV4iMs02pOV9sdtHD2hxEM1JDkwG0nsTBC/L6X2fGM26LLkzoUZaTSq3zrhuB9Y/y+6M8uz1LQRvO8nmYxtfnD5fPqJ0bH2mHUWivchhCFIUCDuhYDFiDWTLBByg2UDdKozScznGVehGh7jyjPMN50X4iJD2b7F1bScCVqqU94MVqTnQ1K9YqzT6A0lSm1cjdQsrgd+h0ynLZyXit3BwJghahI1HD9QepdYkn5KcYNnGX05Vp/mORGh4R5SoLFwbxrGSatFGqFMWI6KFEWiTxBXlpIQ+41JNKPHICtdvNaR5RBWGsM1bGFbYotFljMTjx1Nuwyji44fopHx3DWLsYKwpJ4JwxIUCRJU1KN2U4RYvOE3Ws96lEmFtTNVtRvhjzZvIISCEhkIWCCAAggggASI66QjId2R1sn+rVLuDxD7cSNEadIqaEvskqyTvfdlmR5vIP2AxMe0Vl0yoYELCCFjrCAWhIWCJAazjedxoJF1i6h4Dn3XI90ZZdCW2wlBzc1b7mMUy2px7Km1y2d/HtDSPTDSwtSyC2DYZBbXvMZc7ui/sOISFgEaFAggMEAHQ7O5ZM5tAwxLqFwuqSxI8HAr7ovLFHdmT6ZbaRhZ1W4VRgHzVl++LxQhqfzG8H4hBBBC5sEJCwQAJBCwQAcntYYExsyxU2eNLmFeYQSPsikgN9YuxtemRKbLsUunT/ALteQPFQyj4qikwFtIc0nuLZ/Y9QQQQ4LhHleXIrMAU2N78o9Rimr+jO/sK+yKvolDeSYsELc5XSknXXefu8oeQzUytRISgXUQUuadkafZDxKSN5J7zFMfiiZC2gggjQqIY8PJztqT7Qy++MkY3lZGlqG9IKvdES6JXZ9BZZsMSzLQ0DbaUDyFoyRhk3kzUnLzCTdLrSFg9xAMZ45J0BIIIWABONxvjhMW7EsDYym3J6oUjqJ1w3XMyThYWs81AdlR7yCY7yCBOuiKsi+jdG/Z1SZlMw5TJqpKSbhM/MqcQPFAsk+YMSXLyjEsw3KS7LbDCE5ENNpCUoTyAGgEZIVPrJ8YG2+wSSPn0uUElNTLHFt9xv+6oj7oSHNTdS/VZ95Nsrk08sW5FxRH2w2jqw/FCEuwgggi5AGGCmLzLiEEhG4n2b6qt46fGH8MlNlbjhyZ0hw3T5Cx1jLIXiOwkJAAFgN0LGKXbW22ApR42T7IvoLxli65RVhCwGEiSAi1XRglEy+zJboFi/U5hfuyp/0xVWLX9GV9Luy9DY3s1CZQfNQV9ihCuq/FG+Ds7zEuC8O4zlky+IKRKVBCPUU6jtt/srFlJ8jHB/9mPZ16T13otVCL36kT68n4vjEsQkJptdDLSfZqMNYQoODpEyVApctT2FG6w0ntOHmpRupR7yTG3hYIgkIIIIAEhYIIACCCEgAWIR6VVUDGEaPSwe1OVDrSOaWm1fetMTbFVuk/X1VTHstSG3LNUmTSCBb9K721X/AHQ3GmFXNGeR1FkRCFjH84OKFeREekqzEi1iDY63jppiZ63wQXgvAQYVm0yyeaVD7D90ZYxP6LYVyct7wYy3iq7JYu+CC8BixAXhIRSsoGlyTYR5u4dyEjxMFgO6bPGl1SRqCTYyky1Mf3FhX3Rf1LiXAFoN0qGYHmDHz2KFuJUlSwAoWOURd7ZPX1Ym2c0CpOEF5Uqll4j+0bJbV8U384S1S5TGcD7R1sEEJCowLBCQsABBBBABF/SOqYkNlc8zmsqemZeVT39sLPwQYqQInzpX19S5ig4cbWAlCV1B62+5u23/AP0iAPnBxQrytD2mVRsUzO5GSCPCVnMEqTYnXfePcM2YhHl1OZtSeYIj1CQAY5c52G1c0g/CMsYZM/m6Rf1SU+4kRmiI9EvsIN0EESQIYRSQpJSdxFo8halAFKBY6gkwtnDvUkeAiLJLxbMap8s7OsNz2bMXKcylR+slISr4pMdNEQ9GKuqqWz56luKBcpM4tpPPq3PnE/FSx5RL0cqSptD0XasIWCCILBCQsEABGvxBUk0egVOpLVZMpKPPk/soKvuh/EbdIWvGh7Lqk02QHqmtFPRfgFm6z/cSqBK3RDdclP2Qrq0ZvWsL+PGMkeLuDghXwhM5GqkEDncGOsuBAyQb4NYIkgLRha0efT9YK94H8ozRgGk2v6zaT7if5xD7JRmgggiSAgMEeCshRSElRG/dAwPcWR6KFRDmHsQU0ntMTzcwB3ONgfa2YrVdw/RQPE3iX+jDXVUzaA/S3Fjq6tJqQBa3zjXbT/hLkL6hXA1wupFqxCwQQgOBBBBAAQQQQAEJCwQAEEEJAAsUe2szjj21DFC5k3UKi4gKT2khKbJSL9yQB4gxeDMlAKlGyU6k8hFA6vUVVis1CpqN1Ts09M/31lX3wxpl9RjmfAyDzSvVcQfOBg5klXtKJhVNoWe0hKvER64Q8kxUDGN5wt5EpAKlmwvuGkZIRbaXE2WLjf4QSuuAX8jGcfJQySLFD11W3af/AHDxbiUGxzX7kk/ZDCoi60sthICWzp4n/aH7K+saQr2kg/CM43bLPo9iFhII1KHh/RvN7JB+MelEJ3kDxhd4ItcRjEsyP6pHuiCRDMNDTrATyTqfhFrOi3MuzGzZ9C/0bNTfQ0CdQClCjccNVE+cVXAAFgAPCLE9E+p5pTElJKv0bzE2kftJUhX/AMaYX1Ke2zbC/qJ/ggghEaCCEhYACEhYIAKf9I6cW5tZqKH1dlmWlm27agJ6vNryN1KiNUuNr9VaVeBjrdrFSFX2m4mm0qun09bCT9VoBsf5I5JTSF+shJ8RHSxJqCEsnMmINZg/VRb3n/aMseENpbFkpCR3R7jVIzCG6JoqUgqSAhe4g6jS+sOIazTbbDDzqUgKym3cTyik77RZUeKUr81Xfgsq9+v3w7Q4ld7ZtOaSPthlTVKStxsgDspIsb938ofwQ6QS7CFvCQXi5UxMfo7eySn3GPRfaSbFxN+QNzCKYaWrMptBJ4kR7ShKB2UgeAivJJOnRNnHFVnE0sm4ZVLS7pCtDmC1gEDlYn4RZOKm9Gip+h7TfRSqyZ+nvs25qSUuD4JVFsReOfnVTY5if0oWCEhYyNAhIWEgALxAHS0nXG5DDEoTaXW/MPKN960oSkaeC1axP/CKxdKmp9fjCj0wG4k5BTpHJTrh+5sRphVzRnk/FkKJcQv1VJV4G8I96qU+0oD7/uhVNNr9ZCT4iBLLaDdKbHhrujpciZ7gggMSQYHXlIWUoQFZRdVzaMIdz1NspPZUzb36/dDhxhDpuoG9raEi45GGC3CJ7ME9lLqU3vu0t98ZStPkuqrg2PWoz5Nb/sn7Y9QkLGpQIx7pj9pH2H/eMkeVtpcACk3tuiGSClBOqiAO8x1GyifVL7TsLOSywXPlFpvfplXdChfduUY5QS7STcNpvztD6kVBVIq9PqSDZUnNMzIPLIsK+6KTTcWiYOmi/wBBCBQWApJulWoPdBHMHxYIIIACCCCAAgghIAFggggA5/aDVvkPAuIKkDZUvTn1IP1shCfiRFFkI6tCUeyAIv1XaHT8S0mZpFVY9IkppIQ61nKcwBBtcEHeBHGfkC2c/q9/FPfjjfBlULsyyY3Lop1ugi4p2BbOP1e/invxwn5AtnP6vfxT34o3+aj4MfQkU7Agi4o2BbOR/wCHv4p78cIdgWzn9X/4p78UHzUfAehIpW585NPK9myfcP8AeM8gby6U+wSn3GLkjo9bNUlRGHPWJJ/O3tb/AL8emuj7s3auEYdtc3P529+OKrURTss8LKe7oIuL+QLZz+r/APFPfihPyBbOR/4e/invxxb5qPgj0JFO4WLifkC2c/q9/FPfjg/IFs5/V/8AinvxQfNR8B6EinVrRLnRgqXoe0aZkybJnqa4m3NSFoUPhmiafyBbOf1e/invxxscP7IsF4Xq7FXpFH9GnmAoNu+kOKyhSSk6FRB0JjPJnjKLRaGJxlZ2ELBBCowEEEEACRjmJhEpLuzLhshlCnFHkEi5+yMsYJ2UZn5N+TmElbEw2ppxIJGZKgQRcajQwAUBemlz77s44SVzLin1E81qKj9seYuInYDs4SkJGHbACw/Onvxwv5AtnI/8PfxT34odWpilVCrwyZTqC0XFGwPZx+r38U9+KD8gezn9Xv4p78cT81HwHoSKdw1qKvmAn21pHxv90XO/IHs5/V7+Ke/HHhfR82bO2z4dvlNx+dvaf44iWpi1QLC0UuZ+bm2/rJKfhf7ofxcE9HvZqVhf9HNUm4/O3vxxk/IFs4/V7+Le/HER1MUS8LZTqFtFxPyBbOP1e/invxQn5AdnP6v/AMU9+KLfNRK+hIp5BFxPyBbOP1f/AIp78cH5AtnP6vfxT344PmYk+gysuyipfJO0vDM0TlT6ehlR7nAWz/ni7kcDLbCtnspMszLFByPMOJdbUJp7sqSQQfW4ECO+OpvC2aanK0bY4OKphBCQsZGgQkLCQAEU227VL5U2r15QVdMstqUT3ZG03H94qi5UcLUtiWAqvUZqoztDL01NuqfecMy6M61G5Ngqw8o0wzUJWzPJFyVIplBvi4v5AtnH6vfxT344PyBbOP1e/invxw181HwY+hIp3BFxPyBbOf1e/invxwfkC2c/q9/FPfig+aj4D0JFOo06iVsKWN6iVD33EXdOwHZwQQcP6HT/AIp78cYR0edmgQEDDnZHD0t78cVlqIslYWin6TnSFDcoAwsXDR0f9nDaQlOHrJSLAelvfjj1+QLZz+r38U9+OLfNR8FfQkU6gi4v5AtnH6vfxT34oT8gWzn9Xv4p78UHzUfAehIp3HlxHWNqQfpAiLj/AJAtnP6v/wAU9+OD8gezn9Xv4p78UHzUfBPoSOi2fVX5bwJh6olWZUxTmFKP1sgCviDHQQwoVDp+G6TLUilsejyUqkoZazFWQXJtckneTD+ERpBBBBAAQQQQAf/Z" alt="" width="128" height="64"><span>Boys in the real hood</span></a>';
    }

    public static function time(string|int $value): string
    {
        try {
            $date = is_int($value) ? new DateTimeImmutable('@' . $value) : new DateTimeImmutable($value);
            return $date->setTimezone(new DateTimeZone('Australia/Perth'))->format('j M Y, g:i a') . ' AWST';
        } catch (Throwable) {
            return 'Time unavailable';
        }
    }

    public static function begin(string $title, string $entry): void
    {
        $nonce = base64_encode(random_bytes(18));
        self::$nonce = $nonce;
        header("Content-Security-Policy: default-src 'none'; style-src 'nonce-" . $nonce . "'; script-src 'nonce-" . $nonce . "'; connect-src 'self'; img-src data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . self::e($title) . ' · Boys in the real hood</title>' . self::favicon() . '<style nonce="' . self::e($nonce) . '">' . self::css() . '</style></head><body><a class="skip-link" href="#main-content">Skip to content</a><div class="auth-layout"><aside class="auth-aside">' . self::brand($entry) . '<div class="auth-story"><h2>Australian boards.<br>One directory.</h2><p>Explore director profiles and trace each appointment to its annual report.</p></div><div class="auth-caption">so why all this evil?</div></aside><main class="auth-main" id="main-content">';
    }

    public static function end(): void
    {
        echo '</main></div><p class="auth-quote">so why all this evil?</p><script nonce="' . self::e(self::$nonce ?? '') . '">' . self::js() . '</script></body></html>';
    }
}
}


final class ObcProgress
{
    public static bool $stream = false;
    private static bool $started = false;

    public static function emit(array $event): void
    {
        if (!self::$stream) { return; }
        if (!self::$started) {
            header('Content-Type: application/x-ndjson; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Accel-Buffering: no');
            @ini_set('zlib.output_compression', '0');
            ignore_user_abort(true);
            self::$started = true;
        }
        echo json_encode($event + ['at' => gmdate('c')], JSON_THROW_ON_ERROR) . "\n";
        if (ob_get_level() > 0) { @ob_flush(); }
        flush();
    }

    public static function stage(int $step, string $label, string $detail): void
    {
        self::emit(['event' => 'progress', 'step' => $step, 'total' => 9, 'label' => $label, 'detail' => $detail]);
    }
}

final class ObcUpdates
{
    public static function signedState(string $home, string $name): ?array
    {
        if (!is_file($home . '/' . $name)) { return null; }
        $signer = ObcInstaller::$signer;
        if ($signer === null) { throw new RuntimeException('Signing identity is required.'); }
        $payload = ObcSigning::verify(ObcInstaller::readJson($home . '/' . $name), $signer->identity()['public_key']);
        if ($payload === null) { throw new RuntimeException('Saved update state signature is invalid.'); }
        return $payload;
    }

    public static function save(string $home, string $name, array $payload): array
    {
        $signer = ObcInstaller::$signer;
        if ($signer === null) { throw new RuntimeException('Signing identity is required.'); }
        $receipt = $signer->record($payload);
        ObcInstaller::jsonFile($home . '/' . $name, $receipt);
        return $receipt;
    }

    public static function baseline(string $home, string $loader): array
    {
        $state = self::signedState($home, 'bootstrap-state.json');
        if ($state !== null) {
            if (($state['loader_path_sha256'] ?? '') !== hash('sha256', $loader)
                || !preg_match('/^[a-f0-9]{64}$/D', $state['loader_sha256'] ?? '')) {
                throw new RuntimeException('Saved loader identity does not match this installation.');
            }
            return $state;
        }
        $state = ['event' => 'bootstrap.baseline', 'loader_sha256' => hash_file('sha256', $loader), 'loader_path_sha256' => hash('sha256', $loader), 'source_commit' => null];
        self::save($home, 'bootstrap-state.json', $state);
        return $state;
    }

    public static function changedFiles(array $before, array $after): array
    {
        $added = $changed = $removed = [];
        foreach ($after as $path => $hash) {
            if (!array_key_exists($path, $before)) { $added[] = $path; }
            elseif (!hash_equals($before[$path], $hash)) { $changed[] = $path; }
        }
        foreach ($before as $path => $hash) { if (!array_key_exists($path, $after)) { $removed[] = $path; } }
        return ['added' => $added, 'changed' => $changed, 'removed' => $removed];
    }

    public static function components(array $installedFiles, array $latestFiles, string $runningLoaderHash, ?string $latestLoaderHash): array
    {
        return ['app_update' => ObcSigning::canonical($installedFiles) !== ObcSigning::canonical($latestFiles),
            'loader_update' => $latestLoaderHash !== null && !hash_equals($runningLoaderHash, $latestLoaderHash)];
    }

    // The caller holds the deployment lock while comparing the checked
    // manifest with the files that are actually installed.
    public static function review(string $home, string $loader, array $release): array
    {
        $installed = is_file($home . '/current.json') ? ObcInstaller::readJson($home . '/current.json') : null;
        $files = $installed === null ? [] : ObcInstaller::verify(
            $home . '/releases/' . ObcInstaller::sha($installed['sha']),
            $installed['manifest_hash']
        );
        $runningHash = hash_file('sha256', $loader);
        if ($runningHash === false) { throw new RuntimeException('The current loader could not be verified.'); }
        $baseline = self::baseline($home, $loader);
        $checkedHash = $release['bootstrap_hash'] ?? null;
        $integrityChanged = !hash_equals($baseline['loader_sha256'], $runningHash);
        if ($integrityChanged && $checkedHash !== $runningHash) {
            throw new RuntimeException('The current loader differs from its saved hash and the checked GitHub release. No code was replaced.');
        }
        $components = self::components($files, $release['files'], $runningHash, $checkedHash);
        $needsInstall = $installed === null || $components['app_update'] || $components['loader_update'];
        if (!$needsInstall && $integrityChanged) {
            // A manually uploaded copy matches the checked bootstrap exactly.
            self::recordManualLoader($home, $loader, $runningHash, $release['sha']);
            $integrityChanged = false;
        }
        return $components + ['installed' => $installed, 'files' => $files, 'running_loader_hash' => $runningHash,
            'integrity_changed' => $integrityChanged, 'needs_install' => $needsInstall];
    }

    public static function checkedStatus(array $installed, array $release, array $components, string $runningHash, bool $integrityChanged): array
    {
        return ['state' => $components['app_update'] || $components['loader_update'] ? 'update_available' : 'up_to_date',
            'installed_sha' => $installed['sha'], 'latest_sha' => $release['sha'], 'app_update' => $components['app_update'],
            'loader_update' => $components['loader_update'], 'integrity_changed' => $integrityChanged,
            'running_loader_hash' => $runningHash, 'expected_loader_hash' => $release['bootstrap_hash'],
            'release_title' => $release['title'], 'correlation_id' => ObcInstaller::$operation['correlation_id'],
            'checked_at' => $release['checked_at'], 'expires_at' => $release['checked_at'] + 900];
    }

    public static function availability(string $home, string $loader, bool $refresh = false): array
    {
        $current = ObcInstaller::readJson($home . '/current.json');
        $baseline = self::baseline($home, $loader);
        $actualHash = hash_file('sha256', $loader);
        $cached = self::signedState($home, 'update-status.json');
        if ($cached !== null && ($cached['installed_sha'] ?? '') === $current['sha']
            && ($cached['running_loader_hash'] ?? '') === $actualHash && ($cached['expires_at'] ?? 0) > time()
            && (!$refresh || ($cached['checked_at'] ?? 0) > time() - 60)) {
            return $cached;
        }
        $lockPath = $home . '/update-check.lock';
        if (is_link($lockPath)) { throw new RuntimeException('Unsafe update-check lock.'); }
        $lock = fopen($lockPath, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) { fclose($lock); }
            return ['state' => 'checking', 'installed_sha' => $current['sha']];
        }
        try {
            ObcInstaller::$operation = ['repository' => OBC_REPOSITORY, 'correlation_id' => bin2hex(random_bytes(16)), 'operation' => 'update.availability'];
            try {
                $release = ObcInstaller::check(OBC_RELEASE_REF);
                $currentFiles = ObcInstaller::manifest(file_get_contents($home . '/releases/' . ObcInstaller::sha($current['sha']) . '/release-manifest.json'));
                $components = self::components($currentFiles, $release['files'], $actualHash, $release['bootstrap_hash']);
                $integrityChanged = !hash_equals($baseline['loader_sha256'], $actualHash);
                $status = self::checkedStatus($current, $release, $components, $actualHash, $integrityChanged);
            } catch (Throwable $failure) {
                $waiting = str_contains($failure->getMessage(), 'required GitHub Actions check') || str_contains($failure->getMessage(), 'Required check board-directory');
                $status = ['state' => $waiting ? 'checks_pending' : 'check_failed', 'installed_sha' => $current['sha'], 'running_loader_hash' => $actualHash,
                    'checked_at' => time(), 'expires_at' => time() + 60, 'message' => $waiting ? 'The latest release is waiting for required checks. Your current version remains active.' : 'A checked release could not be confirmed. Open updates to retry.'];
            }
            self::save($home, 'update-status.json', ['event' => 'update.availability'] + $status);
            return $status;
        } finally {
            flock($lock, LOCK_UN); fclose($lock);
        }
    }

    public static function atomicLoader(string $path, string $contents, string $expected): void
    {
        if (!hash_equals($expected, hash('sha256', $contents))) { throw new RuntimeException('Loader checksum mismatch.'); }
        token_get_all($contents, TOKEN_PARSE);
        $temporary = dirname($path) . '/.obc-bootstrap-' . bin2hex(random_bytes(8)) . '.php';
        try {
            if (file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents) || !chmod($temporary, 0600)
                || !rename($temporary, $path) || !hash_equals($expected, hash_file('sha256', $path))) {
                throw new RuntimeException('Could not activate the checked loader.');
            }
            if (function_exists('opcache_invalidate')) {
                $invalidated = @opcache_invalidate($path, true);
                if (!$invalidated && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)
                    && !filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOL) && PHP_SAPI !== 'cli') {
                    throw new RuntimeException('Hosting opcode cache could not be refreshed.');
                }
            }
        } finally {
            if (is_file($temporary)) { unlink($temporary); }
        }
    }

    private static function recordManualLoader(string $home, string $loader, string $hash, string $sourceSha): void
    {
        self::save($home, 'bootstrap-state.json', ['event' => 'bootstrap.manual_verified', 'loader_sha256' => $hash,
            'loader_path_sha256' => hash('sha256', $loader), 'source_commit' => $sourceSha]);
    }

    public static function prepareBootstrap(string $home, string $loader, string $staged, string $expected, string $sourceSha): array
    {
        $baseline = self::baseline($home, $loader);
        $actualHash = hash_file('sha256', $loader);
        if (!hash_equals($baseline['loader_sha256'], $actualHash)) {
            if (!hash_equals($expected, $actualHash)) {
                throw new RuntimeException('The current loader differs from its saved hash. It was preserved; verify the uploaded file before updating.');
            }
            self::recordManualLoader($home, $loader, $actualHash, $sourceSha);
        }
        if (is_link($staged) || !is_file($staged) || !hash_equals($expected, hash_file('sha256', $staged))) {
            throw new RuntimeException('The staged loader does not match the checked release hash.');
        }
        $backups = $home . '/bootstrap-backups';
        if (!is_dir($backups) && !mkdir($backups, 0700)) { throw new RuntimeException('Cannot create loader backup storage.'); }
        if (is_link($backups) || realpath($backups) !== $backups || (fileperms($backups) & 0777) !== 0700) { throw new RuntimeException('Unsafe loader backup storage.'); }
        $backup = $backups . '/' . $actualHash . '.php';
        if (!file_exists($backup)) {
            if (file_put_contents($backup, file_get_contents($loader), LOCK_EX) === false) { throw new RuntimeException('Cannot retain prior loader.'); }
            chmod($backup, 0600);
        }
        if (is_link($backup) || !hash_equals($actualHash, hash_file('sha256', $backup))) { throw new RuntimeException('Prior loader backup failed verification.'); }
        return ['old_hash' => $actualHash, 'new_hash' => $expected, 'path_hash' => hash('sha256', $loader),
            'previous_state' => ObcInstaller::readJson($home . '/bootstrap-state.json')];
    }

    public static function restoreBootstrap(string $home, string $loader, array $bootstrap): void
    {
        if (($bootstrap['path_hash'] ?? '') !== hash('sha256', $loader)) { throw new RuntimeException('Recovery loader path mismatch.'); }
        $old = $bootstrap['old_hash'] ?? '';
        if (!preg_match('/^[a-f0-9]{64}$/D', $old)) { throw new RuntimeException('Invalid loader recovery hash.'); }
        $actual = hash_file('sha256', $loader);
        if (!hash_equals($actual, $old) && !hash_equals($actual, $bootstrap['new_hash'])) {
            throw new RuntimeException('Loader changed during recovery; existing code was preserved for operator review.');
        }
        $backup = $home . '/bootstrap-backups/' . $old . '.php';
        if (is_link($backup) || !is_file($backup) || !hash_equals($old, hash_file('sha256', $backup))) { throw new RuntimeException('Loader recovery backup is missing or modified.'); }
        if (!hash_equals($actual, $old)) { self::atomicLoader($loader, file_get_contents($backup), $old); }
        $previous = $bootstrap['previous_state'] ?? [];
        $signer = ObcInstaller::$signer;
        $payload = $signer === null ? null : ObcSigning::verify($previous, $signer->identity()['public_key']);
        if ($payload === null || ($payload['loader_sha256'] ?? '') !== $old || ($payload['loader_path_sha256'] ?? '') !== hash('sha256', $loader)) { throw new RuntimeException('Saved loader baseline is invalid.'); }
        ObcInstaller::jsonFile($home . '/bootstrap-state.json', $previous);
    }
}


final class ObcPin
{
    private const PREFIX = "<?php exit; ?>\n";

    public static function read(string $marker): array
    {
        if (is_link($marker) || !is_file($marker) || (fileperms($marker) & 0777) !== 0600) {
            throw new RuntimeException('PIN configuration is missing or unsafe. Server recovery is required.');
        }
        $raw = file_get_contents($marker);
        if (!str_starts_with($raw, self::PREFIX)) {
            throw new RuntimeException('PIN configuration is damaged. Server recovery is required.');
        }
        $pointer = json_decode(substr($raw, strlen(self::PREFIX)), true, 8, JSON_THROW_ON_ERROR);
        $directory = $pointer['directory'] ?? '';
        if (!is_string($directory) || realpath($directory) !== $directory || is_link($directory) || (fileperms($directory) & 0777) !== 0700) {
            throw new RuntimeException('PIN storage is missing or unsafe. Server recovery is required.');
        }
        $state = ObcInstaller::readJson($directory . '/auth.json');
        if (($state['version'] ?? null) !== 1 || !is_string($state['hash'] ?? null) || (password_get_info($state['hash'])['algo'] ?? null) === null) {
            throw new RuntimeException('PIN record is damaged. Server recovery is required.');
        }
        return ['directory' => $directory, 'state' => $state];
    }

    public static function relocate(string $marker, string $home): void
    {
        $record = self::read($marker);
        $destination = $home . '/pin';
        if ($record['directory'] === $destination) {
            return;
        }
        if (file_exists($destination) || !mkdir($destination, 0700)) {
            throw new RuntimeException('Existing PIN destination needs server inspection.');
        }
        ObcInstaller::jsonFile($destination . '/auth.json', $record['state']);
        ObcInstaller::writeLocation($marker, ['directory' => $destination]);
        // Old bootstrap copy is no longer authoritative; remove only known files.
        unlink($record['directory'] . '/auth.json');
        if (is_file($record['directory'] . '/attempts.lock')) {
            unlink($record['directory'] . '/attempts.lock');
        }
        @rmdir($record['directory']);
    }

    public static function gate(string $entry, string $marker, bool $secure): ?array
    {
        $pinApi = ($_GET['pin_api'] ?? '') === '1';
        session_name('obc_pin');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        session_set_cookie_params(['lifetime' => 0, 'path' => $entry, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
        if (!session_start()) {
            throw new RuntimeException('PIN session storage is unavailable.');
        }
        $_SESSION['pin_csrf'] ??= bin2hex(random_bytes(32));
        $record = file_exists($marker) || is_link($marker) ? self::read($marker) : null;
        if ($record === null) {
            $bootstrap = realpath(sys_get_temp_dir()) . '/obc-pin-' . hash('sha256', __FILE__);
            $location = dirname($marker) . '/.obc-location.php';
            $knownEnrollment = file_exists($bootstrap);
            if (is_file($location)) {
                $raw = file_get_contents($location);
                if (!str_starts_with($raw, self::PREFIX)) {
                    throw new RuntimeException('Installation configuration needs server recovery.');
                }
                $existing = json_decode(substr($raw, strlen(self::PREFIX)), true, 16, JSON_THROW_ON_ERROR);
                $knownEnrollment = $knownEnrollment || ($existing['pin_required'] ?? false)
                    || (is_string($existing['home'] ?? null) && is_dir($existing['home'] . '/pin'));
            }
            if ($knownEnrollment) {
                throw new RuntimeException('PIN enrollment marker is missing. Server recovery is required.');
            }
        }
        $error = '';
        $saved = false;
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($pinApi && $method !== 'GET' && ($method !== 'POST' || ($_POST['pin_action'] ?? '') !== 'login')) {
            self::json(['error' => 'Use the existing PIN to continue.'], 400);
            session_write_close();
            return null;
        }
        if (isset($_POST['pin_action'])) {
            $field = static fn(string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 4096 || !hash_equals($_SESSION['pin_csrf'], $field('pin_csrf'))) {
                http_response_code(403);
                $error = 'Form expired. Reload and try again.';
            } elseif ($field('pin_action') === 'setup' && $record === null) {
                $pin = $field('pin');
                if (!preg_match('/^[0-9]{6,12}$/D', $pin) || !hash_equals($pin, $field('pin_confirm'))) {
                    http_response_code(422);
                    $error = 'Choose a matching PIN of 6–12 digits.';
                } else {
                    $base = realpath(sys_get_temp_dir());
                    foreach ([__DIR__, $_SERVER['DOCUMENT_ROOT'] ?? __DIR__] as $root) {
                        $public = realpath($root);
                        if ($base === false || $public === false || $public === '/' || $base === $public || str_starts_with($base . '/', $public . '/')) {
                            throw new RuntimeException('Server temporary storage must be outside the website.');
                        }
                    }
                    $directory = $base . '/obc-pin-' . hash('sha256', __FILE__);
                    $enrollment = @fopen($marker, 'x');
                    if (!$enrollment) {
                        throw new RuntimeException('A PIN has already been set. Reload to sign in.');
                    }
                    chmod($marker, 0600);
                    try {
                        if (file_exists($directory) || !mkdir($directory, 0700)) {
                            throw new RuntimeException('Existing PIN bootstrap storage needs server inspection.');
                        }
                        ObcInstaller::jsonFile($directory . '/auth.json', ['version' => 1, 'hash' => password_hash($pin, PASSWORD_DEFAULT), 'failures' => 0, 'window' => time()]);
                        $pointer = self::PREFIX . json_encode(['directory' => $directory], JSON_THROW_ON_ERROR);
                        if (fwrite($enrollment, $pointer) !== strlen($pointer) || !fflush($enrollment)) {
                            throw new RuntimeException('PIN enrollment could not be retained.');
                        }
                    } finally {
                        fclose($enrollment);
                        unset($pin);
                    }
                    $_SESSION = ['pin_csrf' => bin2hex(random_bytes(32))];
                    session_regenerate_id(true);
                    $saved = true; // Do not authenticate enrollment: the next visit signs in.
                    $record = self::read($marker);
                }
            } elseif ($field('pin_action') === 'login' && $record !== null) {
                $lockPath = $record['directory'] . '/attempts.lock';
                if (is_link($lockPath)) {
                    throw new RuntimeException('Unsafe PIN attempt state.');
                }
                $lock = fopen($lockPath, 'c');
                if (!$lock || !flock($lock, LOCK_EX)) {
                    throw new RuntimeException('PIN attempt state is unavailable.');
                }
                try {
                    $state = ObcInstaller::readJson($record['directory'] . '/auth.json');
                    if (time() - $state['window'] >= 600) {
                        $state['window'] = time();
                        $state['failures'] = 0;
                    }
                    if ($state['failures'] >= 5) {
                        http_response_code(429);
                        header('Retry-After: 600');
                        $error = 'Too many incorrect PINs. Try again in ten minutes.';
                    } elseif (preg_match('/^[0-9]{6,12}$/D', $field('pin')) && password_verify($field('pin'), $state['hash'])) {
                        $state['failures'] = 0;
                        session_regenerate_id(true);
                        $_SESSION = ['pin_csrf' => bin2hex(random_bytes(32)), 'pin_identity' => hash('sha256', $state['hash']), 'pin_until' => time() + 1800];
                        ObcInstaller::jsonFile($record['directory'] . '/auth.json', $state);
                        session_write_close();
                        if ($pinApi) {
                            self::json(['signed_in' => true]);
                            return null;
                        }
                        header('Location: ' . $entry, true, 303);
                        return null;
                    } else {
                        $state['failures']++;
                        http_response_code(401);
                        $error = 'Incorrect PIN.';
                    }
                    ObcInstaller::jsonFile($record['directory'] . '/auth.json', $state);
                } finally {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            } elseif ($field('pin_action') === 'logout') {
                $_SESSION = ['pin_csrf' => bin2hex(random_bytes(32))];
                session_regenerate_id(true);
            } else {
                http_response_code(409);
                $error = 'PIN setup is already complete. Sign in with the existing PIN.';
            }
        }
        $authenticated = !$saved && $record !== null && ($_SESSION['pin_until'] ?? 0) > time()
            && hash_equals(hash('sha256', $record['state']['hash']), $_SESSION['pin_identity'] ?? '');
        if ($pinApi && (!$authenticated || $error !== '')) {
            if ($record === null) {
                self::json(['error' => 'Set up the workspace PIN first.'], 409);
            } else {
                self::json(['pin_required' => true, 'pin_csrf' => $_SESSION['pin_csrf'],
                    'error' => $error === 'Form expired. Reload and try again.' ? 'Try entering your PIN again.' : $error],
                    $error === '' ? 401 : (int) http_response_code());
            }
            session_write_close();
            return null;
        }
        if ($authenticated) {
            if (($_GET['pin'] ?? '') === 'manage') {
                $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                header('Content-Type: text/html; charset=utf-8');
                ObcUi::begin('PIN session', $entry);
                echo '<div class="auth-card"><div class="auth-icon">' . ObcUi::icon('lock') . '</div><div class="eyebrow">WORKSPACE ACCESS</div><h1>PIN session</h1><p class="lead-copy">Lock this workspace when you are finished. Your projects and settings stay right where they are.</p><form method="post" action="' . $escape($entry) . '"><input type="hidden" name="pin_action" value="logout"><input type="hidden" name="pin_csrf" value="' . $escape($_SESSION['pin_csrf']) . '"><button class="btn btn-primary w-100">' . ObcUi::icon('lock') . 'Lock directory</button></form><p class="auth-foot"><a href="' . $escape($entry) . '">Return to directory</a></p></div>';
                ObcUi::end();
                session_write_close();
                return null;
            }
            $result = ['identity' => $_SESSION['pin_identity'], 'csrf' => $_SESSION['pin_csrf']];
            session_write_close();
            session_id(''); // Installer sessions must not reuse and overwrite the PIN session file.
            return $result;
        }
        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        header('Content-Type: text/html; charset=utf-8');
        $setup = $record === null;
        $title = $saved ? 'PIN saved' : ($setup ? 'Set your PIN' : 'Enter your PIN');
        ObcUi::begin($title, $entry);
        echo '<div class="auth-card"><div class="auth-icon ' . ($saved ? 'success' : '') . '">' . ObcUi::icon($saved ? 'check' : 'lock') . '</div><div class="eyebrow">' . ($setup ? 'LET’S GET YOU STARTED' : 'YOUR WORKSPACE IS WAITING') . '</div><h1>' . $title . '</h1>';
        if ($saved) {
            echo '<p class="lead-copy">Your PIN is set. Sign in on your next visit and we will get your workspace ready.</p><a class="btn btn-primary w-100" href="' . $escape($entry) . '">Continue to sign in ' . ObcUi::icon('arrow') . '</a>';
        } else {
            echo '<p class="lead-copy">' . ($setup ? 'Choose a PIN for your workspace. You will use it to open the directory and manage application updates.' : 'Welcome back. Enter your PIN to pick up where you left off.') . '</p>';
            if ($error !== '') { echo '<div class="alert alert-danger" role="alert">' . $escape($error) . '</div>'; }
            echo '<form method="post" action="' . $escape($entry) . '"><input type="hidden" name="pin_action" value="' . ($setup ? 'setup' : 'login') . '"><input type="hidden" name="pin_csrf" value="' . $escape($_SESSION['pin_csrf']) . '"><div class="form-field"><label class="form-label" for="pin-code">PIN</label><input class="form-control pin-input" id="pin-code" type="password" inputmode="numeric" name="pin" pattern="[0-9]{6,12}" minlength="6" maxlength="12" autocomplete="' . ($setup ? 'new-password' : 'current-password') . '" required autofocus></div>';
            if ($setup) {
                echo '<div class="form-field"><label class="form-label" for="pin-confirm">Confirm PIN</label><input class="form-control pin-input" id="pin-confirm" type="password" inputmode="numeric" name="pin_confirm" pattern="[0-9]{6,12}" minlength="6" maxlength="12" autocomplete="new-password" required><div class="form-hint">Choose 6–12 digits. Your server stores a hash, not the PIN.</div></div>';
            }
            echo '<button class="btn btn-primary w-100">' . ($setup ? 'Set PIN' : 'Sign in') . ObcUi::icon('arrow') . '</button></form>';
        }
        echo '<p class="auth-foot">One PIN. Your workspace and application updates.</p></div>';
        ObcUi::end();
        session_write_close();
        return null;
    }

    public static function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_THROW_ON_ERROR);
    }
}

/** Server-held installation identity. Never serialize or return its private key. */
final class ObcSigning
{
    private string $secret;
    private string $public;
    private string $home;

    public function __construct(string $home, ?string $pinnedPublic, bool $allowCreation = false)
    {
        $this->home = $home;
        $directory = $home . '/signing';
        if (!is_dir($directory)) {
            if (!$allowCreation || $pinnedPublic !== null || file_exists($directory) || is_link($directory) || !mkdir($directory, 0700)) {
                throw new RuntimeException('Signing identity is missing; refusing to replace it.');
            }
            $pair = sodium_crypto_sign_keypair();
            $secret = sodium_crypto_sign_secretkey($pair);
            $public = sodium_crypto_sign_publickey($pair);
            $file = fopen($directory . '/identity.json', 'x');
            if (!$file) {
                throw new RuntimeException('Cannot create signing identity.');
            }
            chmod($directory . '/identity.json', 0600);
            $json = json_encode(['version' => 1, 'algorithm' => 'Ed25519', 'public_key' => base64_encode($public), 'private_key' => base64_encode($secret)], JSON_THROW_ON_ERROR);
            $expectedLength = strlen($json);
            $written = fwrite($file, $json);
            fflush($file);
            fclose($file);
            sodium_memzero($pair);
            sodium_memzero($secret);
            sodium_memzero($json);
            if ($written !== $expectedLength) {
                throw new RuntimeException('Cannot store signing identity.');
            }
            mkdir($home . '/receipts', 0700);
        }
        foreach ([$directory, $home . '/receipts'] as $path) {
            clearstatcache(true, $path);
            if (is_link($path) || realpath($path) !== $path || (fileperms($path) & 0777) !== 0700) {
                throw new RuntimeException('Unsafe signing storage.');
            }
        }
        $keyFile = $directory . '/identity.json';
        if (!is_file($keyFile) || is_link($keyFile)) {
            throw new RuntimeException('Signing identity is missing; refusing to replace it.');
        }
        if (function_exists('posix_geteuid') && fileowner($keyFile) !== posix_geteuid()) {
            throw new RuntimeException('Signing identity owner mismatch.');
        }
        $identity = ObcInstaller::readJson($keyFile);
        $secret = base64_decode($identity['private_key'] ?? '', true);
        $public = base64_decode($identity['public_key'] ?? '', true);
        if (($identity['version'] ?? null) !== 1 || ($identity['algorithm'] ?? '') !== 'Ed25519'
            || $secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
            || $public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Signing identity is damaged.');
        }
        $derived = sodium_crypto_sign_seed_keypair(substr($secret, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $matches = hash_equals(sodium_crypto_sign_secretkey($derived), $secret)
            && hash_equals(sodium_crypto_sign_publickey($derived), $public);
        sodium_memzero($derived);
        if (!$matches || ($pinnedPublic !== null && !hash_equals($pinnedPublic, base64_encode($public)))) {
            throw new RuntimeException('Signing identity does not match its pinned public key.');
        }
        $this->secret = $secret;
        $this->public = $public;
        unset($identity);
    }

    public function __destruct()
    {
        if (isset($this->secret)) {
            sodium_memzero($this->secret);
        }
    }

    public function identity(): array
    {
        return ['version' => 1, 'algorithm' => 'Ed25519', 'key_id' => hash('sha256', $this->public), 'public_key' => base64_encode($this->public)];
    }

    public static function canonical(array $payload): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (is_array($value)) {
                if (!array_is_list($value)) {
                    ksort($value, SORT_STRING);
                }
                foreach ($value as $key => $item) {
                    $value[$key] = $sort($item);
                }
            } elseif (!is_string($value) && !is_int($value) && !is_bool($value) && $value !== null) {
                throw new RuntimeException('Unsupported signing payload.');
            }
            return $value;
        };
        return json_encode($sort($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function sign(array $payload): array
    {
        $raw = self::canonical($payload);
        return $this->identity() + ['payload' => base64_encode($raw), 'signature' => base64_encode(sodium_crypto_sign_detached("Obc/receipt/v1\0" . $raw, $this->secret))];
    }

    /** A separately pinned key is mandatory; never trust the envelope's key alone. */
    public static function verify(array $envelope, string $pinnedPublic): ?array
    {
        try {
            $public = base64_decode($pinnedPublic, true);
            $payload = base64_decode($envelope['payload'] ?? '', true);
            $signature = base64_decode($envelope['signature'] ?? '', true);
            if ($public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || $payload === false || strlen($payload) > 32768 || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
                || ($envelope['version'] ?? null) !== 1 || ($envelope['algorithm'] ?? '') !== 'Ed25519'
                || !hash_equals($pinnedPublic, $envelope['public_key'] ?? '')
                || !hash_equals(hash('sha256', $public), $envelope['key_id'] ?? '')
                || !sodium_crypto_sign_verify_detached($signature, "Obc/receipt/v1\0" . $payload, $public)) {
                return null;
            }
            $decoded = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
            return is_array($decoded) && self::canonical($decoded) === $payload ? $decoded : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function record(array $payload): array
    {
        $id = bin2hex(random_bytes(16));
        $envelope = $this->sign($payload + ['receipt_id' => $id, 'recorded_at' => gmdate('c')]);
        $file = fopen($this->home . '/receipts/' . $id . '.json', 'x');
        if (!$file) {
            throw new RuntimeException('Cannot retain a signed receipt.');
        }
        try {
            $json = json_encode($envelope, JSON_THROW_ON_ERROR);
            if (fwrite($file, $json) !== strlen($json) || !fflush($file)) {
                throw new RuntimeException('Cannot retain a complete signed receipt.');
            }
        } finally {
            fclose($file);
        }
        return $envelope;
    }
}

final class ObcInstaller
{
    public const LOCATION_PREFIX = "<?php exit; ?>\n";
    public static ?ObcSigning $signer = null;
    public static array $operation = [];

    public static function writeLocation(string $location, array $config): void
    {
        $temporary = $location . '.' . bin2hex(random_bytes(8));
        $data = self::LOCATION_PREFIX . json_encode($config, JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $data, LOCK_EX) !== strlen($data) || !chmod($temporary, 0600) || !rename($temporary, $location)) {
            throw new RuntimeException('Cannot retain loader location and signing pin.');
        }
    }

    public static function sha(string $sha): string
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $sha)) {
            throw new RuntimeException('A full Git commit SHA is required.');
        }
        return $sha;
    }

    public static function jsonFile(string $file, array $value): void
    {
        $temporary = $file . '.' . bin2hex(random_bytes(8));
        if (file_put_contents($temporary, json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Cannot write installation state.');
        }
        chmod($temporary, 0600);
        if (!rename($temporary, $file)) {
            unlink($temporary);
            throw new RuntimeException('Cannot activate installation state.');
        }
    }

    public static function readJson(string $file): array
    {
        if (is_link($file) || !is_file($file) || (fileperms($file) & 0777) !== 0600) {
            throw new RuntimeException('Missing or unsafe installation state.');
        }
        $value = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new RuntimeException('Invalid installation state.');
        }
        return $value;
    }

    public static function home(string $path, array $roots, bool $create = false): string
    {
        if (!str_starts_with($path, '/') || str_contains($path, "\0") || rtrim($path, '/') !== $path) {
            throw new RuntimeException('Use a canonical absolute private-directory path.');
        }
        $parent = realpath(dirname($path));
        if ($parent === false || $parent . '/' . basename($path) !== $path || is_link($path)) {
            throw new RuntimeException('The private directory parent must already exist without symlink aliases.');
        }
        foreach ($roots as $root) {
            if (!is_string($root) || ($public = realpath($root)) === false || $public === '/'
                || $path === $public || str_starts_with($path . '/', $public . '/')) {
                throw new RuntimeException('Private storage must be outside every document root.');
            }
        }
        if ($create && !file_exists($path) && !mkdir($path, 0700)) {
            throw new RuntimeException('Cannot create private storage.');
        }
        if (file_exists($path) && (!is_dir($path) || realpath($path) !== $path || (fileperms($path) & 0777) !== 0700)) {
            throw new RuntimeException('Private storage must have permissions 0700.');
        }
        return $path;
    }

    /** Hosting-derived defaults, never a browser-supplied filesystem destination. */
    public static function autoStorage(array $server, string $loader, ?string $accountHome = null): array
    {
        $roots = [dirname($loader)];
        foreach (['DOCUMENT_ROOT', 'CONTEXT_DOCUMENT_ROOT'] as $name) {
            if (is_string($server[$name] ?? null) && realpath($server[$name]) !== false) {
                $roots[] = realpath($server[$name]);
            }
        }
        if ($accountHome === null && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $account = posix_getpwuid(posix_geteuid());
            $accountHome = is_array($account) ? ($account['dir'] ?? null) : null;
        }
        $candidates = [];
        if (is_string($accountHome) && realpath($accountHome) !== false) {
            $accountHome = realpath($accountHome);
            foreach (['public_html', 'www', 'htdocs', 'httpdocs'] as $name) {
                if (is_dir($accountHome . '/' . $name)) {
                    $roots[] = realpath($accountHome . '/' . $name);
                }
            }
            $candidates[$accountHome] = 'account-home';
        }
        foreach ($roots as $root) {
            // cPanel primary/addon subdirectories commonly share public_html.
            if (preg_match('~^(.*)/(?:public_html|htdocs|httpdocs)(?:/|$)~', $root, $match)) {
                $candidates[$match[1]] ??= 'hosting-home';
            }
        }
        $documentRoot = realpath($server['DOCUMENT_ROOT'] ?? dirname($loader));
        if ($documentRoot !== false) {
            $candidates[dirname($documentRoot)] ??= 'document-root-parent';
        }
        $roots = array_values(array_unique($roots));
        $suffix = substr(hash('sha256', $loader), 0, 16);
        foreach ($candidates as $base => $rule) {
            if ($base === '/' || realpath($base) !== $base || !is_writable($base)) {
                continue;
            }
            $path = $base . '/.obc-' . $suffix;
            try {
                self::home($path, $roots);
            } catch (RuntimeException $error) {
                if (file_exists($path) || is_link($path)) {
                    throw new RuntimeException('Existing automatic storage needs server recovery; no replacement was created.', 0, $error);
                }
                continue;
            }
            if (file_exists($path)) {
                throw new RuntimeException('Automatic private storage already exists without a loader record. Server recovery is required; existing data was preserved.');
            }
            if (!@mkdir($path, 0700)) {
                continue;
            }
            self::home($path, $roots);
            return ['home' => $path, 'roots' => $roots, 'rule' => $rule, 'policy_version' => 1];
        }
        throw new RuntimeException('The host has no writable private location outside its detected web roots. Hosting support must provide private storage; no existing files were changed.');
    }

    public static function request(string $url): string
    {
        for ($redirect = 0; $redirect < 4; $redirect++) {
            $parts = parse_url($url);
            if (($parts['scheme'] ?? '') !== 'https' || !in_array($parts['host'] ?? '', ['api.github.com', 'codeload.github.com'], true)
                || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) {
                throw new RuntimeException('GitHub returned an unapproved download destination.');
            }
            $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'];
            if (self::$signer === null) {
                throw new RuntimeException('A server signing identity is required before GitHub requests.');
            }
            $requestId = bin2hex(random_bytes(16));
            $started = microtime(true);
            $proof = self::$signer->record(self::$operation + [
                'event' => 'github.request', 'request_id' => $requestId, 'method' => 'GET',
                'destination_host' => $parts['host'], 'url_sha256' => hash('sha256', $url),
                'issued_at' => time(), 'expires_at' => time() + 120, 'nonce' => bin2hex(random_bytes(16)),
            ]);
            $headers[] = 'X-Obc-Key-Id: ' . $proof['key_id'];
            $headers[] = 'X-Obc-Payload: ' . $proof['payload'];
            $headers[] = 'X-Obc-Signature: ' . $proof['signature'];
            $token = getenv('OBC_GITHUB_TOKEN');
            if ($parts['host'] === 'api.github.com' && is_string($token) && $token !== '') {
                $headers[] = 'Authorization: Bearer ' . $token;
            }
            $body = '';
            $providerRequestId = null;
            $client = curl_init($url);
            curl_setopt_array($client, [
                CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => 'Obc-standalone-loader/1',
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 45, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$providerRequestId): int {
                    if (preg_match('/^x-github-request-id:\s*([A-Za-z0-9:-]{1,128})\s*$/i', trim($line), $match)) {
                        $providerRequestId = $match[1];
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 10 * 1024 * 1024) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($client);
            $status = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
            $next = curl_getinfo($client, CURLINFO_REDIRECT_URL);
            curl_close($client);
            self::$signer->record(self::$operation + [
                'event' => 'github.response', 'request_id' => $requestId,
                'request_receipt_id' => ObcSigning::verify($proof, $proof['public_key'])['receipt_id'],
                'http_status' => $status, 'transport_succeeded' => $ok !== false,
                'provider_request_id' => $providerRequestId, 'body_sha256' => hash('sha256', $body),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
            if ($ok === false) {
                throw new RuntimeException('GitHub download failed TLS, size, timeout or connectivity checks.');
            }
            if ($status === 200) {
                return $body;
            }
            if (in_array($status, [301, 302, 303, 307, 308], true) && $next !== '') {
                $url = $next;
                continue;
            }
            throw new RuntimeException('GitHub request failed (HTTP ' . $status . '). Check repository access and API limits.');
        }
        throw new RuntimeException('Too many GitHub redirects.');
    }

    public static function check(string $ref): array
    {
        if (!preg_match('~^[A-Za-z0-9_./-]{1,160}$~D', $ref)) {
            throw new RuntimeException('Invalid GitHub ref.');
        }
        $base = 'https://api.github.com/repos/' . OBC_REPOSITORY;
        $commit = json_decode(self::request($base . '/commits/' . rawurlencode($ref)), true, 64, JSON_THROW_ON_ERROR);
        $sha = self::sha($commit['sha'] ?? '');
        self::$operation['source_commit'] = $sha;
        self::checks($sha);
        $file = json_decode(self::request($base . '/contents/release-manifest.json?ref=' . $sha), true, 32, JSON_THROW_ON_ERROR);
        $manifest = base64_decode(str_replace("\n", '', $file['content'] ?? ''), true);
        if ($manifest === false) {
            throw new RuntimeException('GitHub manifest is unavailable.');
        }
        self::manifest($manifest);
        if (json_decode($manifest, true, 32, JSON_THROW_ON_ERROR)['version'] !== 2) {
            throw new RuntimeException('Select a current password-free release (manifest version 2).');
        }
        return ['sha' => $sha, 'manifest_hash' => hash('sha256', $manifest), 'checked_at' => time(), 'ref' => $ref, 'files' => self::manifest($manifest), 'bootstrap_hash' => json_decode($manifest, true, 32, JSON_THROW_ON_ERROR)['bootstrap']['sha256'] ?? null, 'title' => mb_strcut(explode("\n", $commit['commit']['message'] ?? 'Checked release')[0], 0, 160, 'UTF-8')];
    }

    public static function checks(string $sha): void
    {
        $base = 'https://api.github.com/repos/' . OBC_REPOSITORY;
        $checks = json_decode(self::request($base . '/commits/' . self::sha($sha) . '/check-runs?per_page=100'), true, 64, JSON_THROW_ON_ERROR);
        $found = false;
        foreach ($checks['check_runs'] ?? [] as $check) {
            if (($check['name'] ?? '') === OBC_REQUIRED_CHECK) {
                if (($check['head_sha'] ?? '') !== $sha || ($check['status'] ?? '') !== 'completed'
                    || ($check['conclusion'] ?? '') !== 'success' || ($check['app']['slug'] ?? '') !== 'github-actions') {
                    throw new RuntimeException('The required GitHub Actions check has not passed for this commit.');
                }
                $found = true;
            }
        }
        if (!$found) {
            throw new RuntimeException('Required check board-directory is missing. Wait for GitHub Actions, then check again.');
        }
    }

    public static function manifest(string $raw): array
    {
        $manifest = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!in_array($manifest['version'] ?? null, [1, 2], true) || !is_array($manifest['files'] ?? null)
            || count($manifest['files']) !== 2) {
            throw new RuntimeException('Invalid release manifest.');
        }
        foreach ($manifest['files'] as $path => $hash) {
            if (!is_string($path) || !preg_match('~^(public/index\.php|snapshot\.json)$~D', $path)
                || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                throw new RuntimeException('Unsafe release manifest entry.');
            }
        }
        $required = ['public/index.php', 'snapshot.json'];
        foreach ($required as $path) {
            if (!isset($manifest['files'][$path])) {
                throw new RuntimeException('Release manifest is incomplete.');
            }
        }
        if (($manifest['bootstrap']['path'] ?? '') !== 'loader.php'
            || !is_string($manifest['bootstrap']['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $manifest['bootstrap']['sha256'])) {
            throw new RuntimeException('Invalid bootstrap manifest.');
        }
        return $manifest['files'];
    }

    public static function selection(array $selection, string $sha): void
    {
        if (($selection['sha'] ?? '') !== self::sha($sha) || !is_int($selection['checked_at'] ?? null)
            || time() - $selection['checked_at'] >= 600 || $selection['checked_at'] > time()
            || !preg_match('/^[a-f0-9]{64}$/D', $selection['manifest_hash'] ?? '')) {
            throw new RuntimeException('Selection changed or expired. Check GitHub again.');
        }
    }

    public static function selectionPayload(array $selection): array
    {
        return [
            'event' => 'selection.checked', 'repository' => OBC_REPOSITORY,
            'source_commit' => self::sha($selection['sha']), 'manifest_hash' => $selection['manifest_hash'],
            'destination_sha256' => hash('sha256', $selection['home']),
            'roots_sha256' => hash('sha256', ObcSigning::canonical($selection['roots'])),
            'access_mode' => $selection['access_mode'], 'host_identity' => $selection['host_identity'],
            'checked_at' => $selection['checked_at'], 'expires_at' => $selection['checked_at'] + 600,
            'correlation_id' => $selection['correlation_id'], 'ref' => $selection['ref'], 'uses' => 1,
            'bootstrap_hash' => $selection['bootstrap_hash'] ?? null, 'files_hash' => hash('sha256', ObcSigning::canonical($selection['files'] ?? [])),
        ];
    }

    public static function verifySelection(array $selection, ObcSigning $signer): void
    {
        $payload = ObcSigning::verify($selection['proof'] ?? [], $signer->identity()['public_key']);
        if ($payload === null) {
            throw new RuntimeException('Checked selection signature is invalid.');
        }
        unset($payload['receipt_id'], $payload['recorded_at']);
        if (ObcSigning::canonical($payload) !== ObcSigning::canonical(self::selectionPayload($selection))) {
            throw new RuntimeException('Checked selection changed after signing. Check GitHub again.');
        }
    }

    public static function stage(string $zipFile, string $stage, array $selection): void
    {
        self::selection($selection, $selection['sha'] ?? '');
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException('Invalid GitHub archive.');
        }
        try {
            $first = $zip->statIndex(0);
            $folder = explode('/', $first['name'] ?? '')[0];
            if (!preg_match('/^(?:old-boyz-club|efrgdgr0024345-old-boyz-club)-([a-f0-9]{7,40})$/D', $folder, $match)
                || !str_starts_with($selection['sha'], $match[1])) {
                throw new RuntimeException('Archive root does not match the checked commit.');
            }
            $prefix = $folder . '/';
            $names = [];
            $size = 0;
            if ($zip->numFiles > 1000) {
                throw new RuntimeException('Archive has too many entries.');
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $name = $stat['name'];
                $zip->getExternalAttributesIndex($index, $os, $attributes);
                $type = ($attributes >> 16) & 0170000;
                if (!str_starts_with($name, $prefix) || !preg_match('~^[A-Za-z0-9_./-]+$~D', $name)
                    || preg_match('~(^|/)\.{1,2}(/|$)~', $name) || str_contains($name, '//') || isset($names[$name])
                    || !in_array($type, [0, 0100000, 0040000], true) || $stat['size'] > 2 * 1024 * 1024) {
                    throw new RuntimeException('Archive contains an unsafe, duplicate or oversized entry.');
                }
                $size += $stat['size'];
                if ($size > 20 * 1024 * 1024) {
                    throw new RuntimeException('Archive expands beyond the size limit.');
                }
                $names[$name] = $index;
            }
            $manifestName = $prefix . 'release-manifest.json';
            $raw = isset($names[$manifestName]) ? $zip->getFromIndex($names[$manifestName]) : false;
            if ($raw === false || !hash_equals($selection['manifest_hash'], hash('sha256', $raw))) {
                throw new RuntimeException('Archive does not match the checked manifest.');
            }
            $files = self::manifest($raw);
            if (file_exists($stage) || !mkdir($stage, 0700)) {
                throw new RuntimeException('Cannot create a fresh staging directory.');
            }
            foreach ($files as $path => $hash) {
                $data = isset($names[$prefix . $path]) ? $zip->getFromIndex($names[$prefix . $path]) : false;
                if ($data === false || !hash_equals($hash, hash('sha256', $data))) {
                    throw new RuntimeException('A release file failed its checksum.');
                }
                if (str_ends_with($path, '.php')) {
                    token_get_all($data, TOKEN_PARSE);
                }
                $destination = $stage . '/' . $path;
                if (!is_dir(dirname($destination))) {
                    mkdir(dirname($destination), 0700, true);
                }
                if (file_put_contents($destination, $data) !== strlen($data)) {
                    throw new RuntimeException('Cannot write a staged release file.');
                }
            }
            $bootstrap = json_decode($raw, true, 32, JSON_THROW_ON_ERROR)['bootstrap'] ?? null;
            if ($bootstrap !== null) {
                $code = isset($names[$prefix . 'loader.php']) ? $zip->getFromIndex($names[$prefix . 'loader.php']) : false;
                if ($code === false || !hash_equals($bootstrap['sha256'], hash('sha256', $code))) {
                    throw new RuntimeException('Loader file failed its checked release hash.');
                }
                token_get_all($code, TOKEN_PARSE);
                file_put_contents($stage . '/.bootstrap-loader.php', $code);
            }
            file_put_contents($stage . '/release-manifest.json', $raw);
        } finally {
            $zip->close();
        }
    }

    public static function verify(string $release, string $manifestHash): array
    {
        if (is_link($release) || !is_dir($release)) {
            throw new RuntimeException('Release directory is unsafe.');
        }
        $raw = file_get_contents($release . '/release-manifest.json');
        if (!hash_equals($manifestHash, hash('sha256', $raw))) {
            throw new RuntimeException('Installed manifest was modified.');
        }
        $applicationFiles = self::manifest($raw);
        $files = $applicationFiles;
        $bootstrap = json_decode($raw, true, 32, JSON_THROW_ON_ERROR)['bootstrap'] ?? null;
        if ($bootstrap !== null) { $files['.bootstrap-loader.php'] = $bootstrap['sha256']; }
        $seen = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($release, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($release) + 1);
            if ($file->isLink() || !($file->isFile()) || ($relative !== 'release-manifest.json' && !isset($files[$relative]))) {
                throw new RuntimeException('Unexpected local release modification.');
            }
            $seen[$relative] = true;
        }
        foreach ($files as $path => $hash) {
            if (!isset($seen[$path]) || !hash_equals($hash, hash_file('sha256', $release . '/' . $path))) {
                throw new RuntimeException('Installed release was modified.');
            }
        }
        return $applicationFiles;
    }

    /** @return resource */
    public static function deploymentLock(string $home)
    {
        $path = $home . '/deployment.lock';
        if (is_link($path)) { throw new RuntimeException('Unsafe deployment lock.'); }
        $lock = fopen($path, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) { fclose($lock); }
            throw new RuntimeException('An installation is in progress. Try again shortly.');
        }
        return $lock;
    }

    public static function removeStage(string $stage): void
    {
        if (!preg_match('/^stage-[a-f0-9]{16}$/D', basename($stage)) || !is_dir($stage) || is_link($stage)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($stage);
    }

    public static function recover(string $home, ?string $loader = null): void
    {
        if (!file_exists($home . '/journal.json')) {
            return;
        }
        $journal = self::readJson($home . '/journal.json');
        if (($journal['phase'] ?? '') === 'activating') {
            if (isset($journal['bootstrap'])) { ObcUpdates::restoreBootstrap($home, $loader ?? __FILE__, $journal['bootstrap']); }
            if (is_array($journal['previous'] ?? null)) {
                self::jsonFile($home . '/current.json', $journal['previous']);
            } elseif (is_file($home . '/current.json')) {
                unlink($home . '/current.json');
            }
            $journal['phase'] = 'recovered';
            self::jsonFile($home . '/journal.json', $journal);
        }
    }

    public static function activate(string $home, array $target, callable $health, ?array $bootstrap = null): void
    {
        $previous = is_file($home . '/current.json') ? self::readJson($home . '/current.json') : null;
        $journal = ['phase' => 'activating', 'previous' => $previous, 'target' => $target];
        if ($bootstrap !== null) { $journal['bootstrap'] = $bootstrap['state']; }
        self::jsonFile($home . '/journal.json', $journal);
        self::jsonFile($home . '/current.json', $target);
        try {
            $health();
            if ($bootstrap !== null) {
                $replace = !hash_equals($bootstrap['state']['new_hash'], hash_file('sha256', $bootstrap['path']));
                ObcProgress::stage(8, $replace ? 'Update the loader' : 'Verify the loader', $replace ? 'Activate the checked bootstrap and preserve its signing identity.' : 'The loader already matches the checked release hash.');
                if ($replace) { ObcUpdates::atomicLoader($bootstrap['path'], file_get_contents($bootstrap['staged']), $bootstrap['state']['new_hash']); }
                ObcUpdates::save($home, 'bootstrap-state.json', ['event' => $replace ? 'bootstrap.updated' : 'bootstrap.verified', 'loader_sha256' => $bootstrap['state']['new_hash'], 'loader_path_sha256' => hash('sha256', $bootstrap['path']), 'source_commit' => $target['sha']]);
            }
            $journal['phase'] = 'healthy';
            self::jsonFile($home . '/journal.json', $journal);
        } catch (Throwable $error) {
            self::recover($home, $bootstrap['path'] ?? null);
            throw new RuntimeException('Health check failed; previous code restored. Private data was retained.', 0, $error);
        }
    }
}

if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--crawl') {
    umask(0077);
    $marker = __DIR__.'/.obc-location.php';
    if (!is_file($marker) || is_link($marker) || (fileperms($marker)&0777)!==0600) {
        fwrite(STDERR,"Install through the PIN-protected loader first.\n");
        exit(1);
    }
    $raw=file_get_contents($marker);
    if (!str_starts_with($raw,ObcInstaller::LOCATION_PREFIX)) exit(1);
    $config=json_decode(substr($raw,strlen(ObcInstaller::LOCATION_PREFIX)),true,32,JSON_THROW_ON_ERROR);
    $home=ObcInstaller::home($config['home'],[__DIR__,...$config['roots']]);
    $lock=ObcInstaller::deploymentLock($home);
    $current=ObcInstaller::readJson($home.'/current.json');
    $release=$home.'/releases/'.ObcInstaller::sha($current['sha']);
    ObcInstaller::verify($release,$current['manifest_hash']);
    define('OBC_NETWORK_TEST',true);
    require $release.'/public/index.php';
    fclose($lock);
    $pilot=new Pilot($home);
    // Only advance a run explicitly started on the signed-in Crawler page.
    $pilot->command('step');
    echo $pilot->state().($pilot->paceNote!==''?' · '.$pilot->paceNote:'')."\n";
    exit;
}

if (defined('OBC_LOADER_TEST')) {
    return;
}

function obcDoorSource(): string
{
    return <<<'OBC_DOOR_HTML'
<?php
/* OBC_DOOR */
header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en-AU">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Boys in the real hood</title>
<style>
*{box-sizing:border-box}
html,body{height:100%;margin:0}
body{display:grid;place-items:center;background:#f2f2f7;color:#1c1c1e;font:17px/1.35 Inter,Helvetica,system-ui}
main{width:min(760px,92vw);text-align:center;padding:56px 0 72px}
img{width:100%;height:auto;border-radius:22px;display:block}
h1{margin:32px 0 0;font:700 clamp(40px,6vw,64px)/1.02 Inter,Helvetica,system-ui;letter-spacing:-.045em}
p{margin:16px 0 0;color:#8e8e93;font:500 clamp(18px,2.4vw,22px)/1.3 Inter,Helvetica,system-ui}
a{display:inline-block;margin-top:36px;background:#1c1c1e;color:#fff;text-decoration:none;border-radius:999px;padding:14px 26px;font-weight:650;letter-spacing:-.01em}
a:hover{background:#3a3a3c}
a:focus-visible{outline:3px solid #007aff;outline-offset:4px}
</style>
<main>
<img src="data:image/jpeg;base64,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" alt="Three bankers. One covers his eyes, one his ears, and one his mouth.">
<h1>Boys in the real hood</h1>
<p>so why all this evil?</p>
<a href="loader.php">Open the directory</a>
</main>
</html>

OBC_DOOR_HTML;
}

function obcPublishDoor(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    $path = $dir . '/index.php';
    if (is_link($path)) {
        return;
    }
    $body = obcDoorSource();
    if (is_file($path)) {
        $current = file_get_contents($path);
        if ($current === $body) {
            return;
        }
        if (!is_string($current) || !str_contains($current, 'OBC_DOOR')) {
            return;
        }
    }
    $tmp = $dir . '/.obc-door-' . bin2hex(random_bytes(4)) . '.php';
    if (file_put_contents($tmp, $body, LOCK_EX) !== strlen($body)) {
        @unlink($tmp);
        return;
    }
    chmod($tmp, 0644);
    if (!rename($tmp, $path)) {
        @unlink($tmp);
    }
}

ini_set('display_errors', '0');
umask(0077);
obcPublishDoor(__DIR__);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$entry = $_SERVER['SCRIPT_NAME'] ?? '/loader.php';
$entry = preg_match('~^/[A-Za-z0-9_./-]+\.php$~D', $entry) ? $entry : '/loader.php';
$location = __DIR__ . '/.obc-location.php';
$home = null;
$message = '';
$matchedRelease = null;
try {
    if (PHP_VERSION_ID < 80200 || PHP_VERSION_ID >= 80600) {
        throw new RuntimeException('PHP 8.2–8.5 is required.');
    }
    foreach (['curl', 'zip', 'mbstring', 'session', 'tokenizer', 'sodium'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException('Enable the PHP ' . $extension . ' extension.');
        }
    }
    $secure = in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true);
    $local = getenv('OBC_LOCAL_DEV') === '1' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (!$secure && !$local) {
        throw new RuntimeException('Open the installer over HTTPS.');
    }
    $pinMarker = __DIR__ . '/.obc-pin.php';
    $mcpRequest = ($_GET['mcp'] ?? '') === '1';
    $agentBrief = !$mcpRequest && ($_GET['agents'] ?? '') === '1' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !isset($_GET['installer']);
    if (($mcpRequest || $agentBrief) && !file_exists($location)) {
        http_response_code(404);
        header('Content-Type: '.($mcpRequest ? 'application/json' : 'text/plain').'; charset=utf-8');
        echo $mcpRequest ? '{"error":"not installed"}' : 'Not installed';
        return;
    }
    if ($mcpRequest && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":"POST the MCP request"}';
        return;
    }
    if (!$mcpRequest && !$agentBrief) {
        $pinAccess = ObcPin::gate($entry, $pinMarker, $secure);
        if ($pinAccess === null) {
            return;
        }
    } else {
        $pinAccess = ['csrf' => '', 'identity' => $mcpRequest ? 'mcp' : 'agents', 'directory' => ''];
    }
    $accessMode = 'pin';
    ObcProgress::$stream = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_GET['stream'] ?? '') === '1';

    if (file_exists($location)) {
        if (is_link($location) || (fileperms($location) & 0777) !== 0600) {
            throw new RuntimeException('Unsafe loader location file.');
        }
        $raw = file_get_contents($location);
        if (!str_starts_with($raw, ObcInstaller::LOCATION_PREFIX)) {
            throw new RuntimeException('Invalid loader location file.');
        }
        $config = json_decode(substr($raw, strlen(ObcInstaller::LOCATION_PREFIX)), true, 32, JSON_THROW_ON_ERROR);
        $home = ObcInstaller::home($config['home'], array_merge([__DIR__, $_SERVER['DOCUMENT_ROOT'] ?: __DIR__], $config['roots']));
        if (!is_dir($home)) {
            throw new RuntimeException('Private installation state is missing.');
        }
        if (realpath($home . '/releases') !== $home . '/releases' || (fileperms($home . '/releases') & 0777) !== 0700) {
            throw new RuntimeException('Unsafe releases directory.');
        }
        $lock = ObcInstaller::deploymentLock($home);
        ObcPin::relocate($pinMarker, $home);
        if (!($config['pin_required'] ?? false)) {
            $config['pin_required'] = true;
            ObcInstaller::writeLocation($location, $config);
        }
        $signer = new ObcSigning($home, $config['signing_public_key'] ?? null, !isset($config['signing_public_key']));
        ObcInstaller::$signer = $signer;
        if (!isset($config['signing_public_key'])) {
            $config['signing_public_key'] = $signer->identity()['public_key'];
            ObcInstaller::writeLocation($location, $config);
        }
        $wasInterrupted = is_file($home . '/journal.json') && (ObcInstaller::readJson($home . '/journal.json')['phase'] ?? '') === 'activating';
        ObcInstaller::recover($home);
        if ($wasInterrupted) {
            $signer->record(['event' => 'update.recovered', 'repository' => OBC_REPOSITORY, 'outcome' => 'prior_code_pointer_restored']);
        }
        ObcUpdates::baseline($home, __FILE__);
        if (($_GET['update_api'] ?? '') === 'status' && is_file($home . '/current.json')) {
            $apiCurrent = ObcInstaller::readJson($home . '/current.json');
            ObcInstaller::verify($home . '/releases/' . ObcInstaller::sha($apiCurrent['sha']), $apiCurrent['manifest_hash']);
            flock($lock, LOCK_UN); fclose($lock);
            header('Content-Type: application/json');
            echo json_encode(ObcUpdates::availability($home, __FILE__, ($_GET['refresh'] ?? '') === '1'), JSON_THROW_ON_ERROR);
            return;
        }
        if (isset($_GET['identity']) || isset($_GET['receipt'])) {
            $export = $signer->identity();
            if (isset($_GET['receipt'])) {
                if (!is_string($_GET['receipt']) || !preg_match('/^[a-f0-9]{32}$/D', $_GET['receipt'])) {
                    throw new RuntimeException('Invalid receipt reference.');
                }
                $export = ObcInstaller::readJson($home . '/receipts/' . $_GET['receipt'] . '.json');
                if (ObcSigning::verify($export, $signer->identity()['public_key']) === null) {
                    throw new RuntimeException('Receipt verification failed.');
                }
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            header('Content-Type: application/json');
            echo json_encode($export, JSON_THROW_ON_ERROR);
            return;
        }
        if (!isset($_GET['installer']) && is_file($home . '/current.json')) {
            $current = ObcInstaller::readJson($home . '/current.json');
            $release = $home . '/releases/' . ObcInstaller::sha($current['sha']);
            ObcInstaller::verify($release, $current['manifest_hash']);
            flock($lock, LOCK_UN);
            fclose($lock);
            define('OBC_DIRECTORY', true);
            if ($mcpRequest) {
                define('OBC_MCP', true);
            }
            $styleNonce = base64_encode(random_bytes(18));
            header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$styleNonce'; img-src data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
            require $release . '/public/index.php';
            return;
        }
        if ($mcpRequest) {
            flock($lock, LOCK_UN);
            fclose($lock);
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo '{"error":"not installed"}';
            return;
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    if (($_GET['pin_api'] ?? '') === '1') {
        ObcPin::json(['signed_in' => true]);
        return;
    }

    session_name('obc_installer');
    $installerCookie = $_COOKIE['obc_installer'] ?? '';
    session_id(is_string($installerCookie) && preg_match('/^[A-Za-z0-9,-]{16,128}$/D', $installerCookie) ? $installerCookie : '');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_set_cookie_params(['path' => $entry, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
    session_start();
    $identity = $pinAccess['identity'];
    if (($_SESSION['host_identity'] ?? '') !== $identity) {
        session_regenerate_id(true);
        $_SESSION = ['host_identity' => $identity];
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $input = static function (string $name): string {
        if (!is_string($_POST[$name] ?? '')) {
            throw new RuntimeException('Invalid form input.');
        }
        return $_POST[$name] ?? '';
    };
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384 || !hash_equals($_SESSION['csrf'], $input('csrf'))) {
            throw new RuntimeException('Request verification failed.');
        }
        $action = $input('action');
        if ($action === 'check') {
            unset($_SESSION['selection']);
            if ($home === null) {
                $automatic = ObcInstaller::autoStorage($_SERVER, __FILE__);
                $home = $automatic['home'];
                $roots = $automatic['roots'];
                if (count(scandir($home)) > 2) {
                    throw new RuntimeException('Private directory changed before initialization.');
                }
                mkdir($home . '/releases', 0700);
                ObcInstaller::jsonFile($home . '/bootstrap.json', ['access_mode' => $accessMode, 'roots' => $roots]);
                ObcPin::relocate($pinMarker, $home);
                $signer = new ObcSigning($home, null, true);
                ObcInstaller::$signer = $signer;
                if (file_exists($location)) {
                    throw new RuntimeException('A loader location already exists.');
                }
                ObcInstaller::writeLocation($location, ['home' => $home, 'roots' => $roots, 'storage_policy' => $automatic['policy_version'], 'storage_rule' => $automatic['rule'], 'signing_public_key' => $signer->identity()['public_key'], 'pin_required' => true]);
            }
            if (isset($config)) {
                $roots = $config['roots'];
            }
            $correlationId = bin2hex(random_bytes(16));
            ObcInstaller::$operation = ['correlation_id' => $correlationId, 'repository' => OBC_REPOSITORY, 'source_commit' => null];
            $selection = ObcInstaller::check(OBC_RELEASE_REF);
            $lock = ObcInstaller::deploymentLock($home);
            try {
                ObcInstaller::recover($home);
                $review = ObcUpdates::review($home, __FILE__, $selection);
                if ($review['installed'] !== null) {
                    $status = ObcUpdates::checkedStatus($review['installed'], $selection, $review, $review['running_loader_hash'], $review['integrity_changed']);
                    ObcUpdates::save($home, 'update-status.json', ['event' => 'update.availability'] + $status);
                }
                if (!$review['needs_install']) {
                    $matchedRelease = $selection['sha'];
                } else {
                    $selection['home'] = $home;
                    $selection['roots'] = $roots;
                    $selection['access_mode'] = $accessMode;
                    $selection['host_identity'] = $identity;
                    $selection['correlation_id'] = $correlationId;
                    $selection['proof'] = $signer->record(ObcInstaller::selectionPayload($selection));
                    $_SESSION['selection'] = $selection;
                    $message = $review['loader_update'] && !$review['app_update']
                        ? 'A loader update is available. The workspace files already match.'
                        : 'GitHub checked. Review the exact commit below. The selection expires in ten minutes.';
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } elseif ($action === 'install') {
            $selected = $_SESSION['selection'] ?? [];
            ObcProgress::stage(1, 'Verify the selection', 'Confirm the exact commit, signed selection and expiry.');
            ObcInstaller::selection($selected, $input('sha'));
            if ($home === null || !isset($signer) || ($selected['host_identity'] ?? '') !== $identity) {
                throw new RuntimeException('The checked signing identity is unavailable. Check GitHub again.');
            }
            ObcInstaller::verifySelection($selected, $signer);
            unset($_SESSION['selection']); // one checked selection permits one installation attempt
            if (ObcProgress::$stream) { session_write_close(); }
            $lock = ObcInstaller::deploymentLock($home);
            ObcInstaller::$operation = ['correlation_id' => $selected['correlation_id'], 'repository' => OBC_REPOSITORY, 'source_commit' => $selected['sha'], 'manifest_hash' => $selected['manifest_hash']];
            $activated = false;
            try {
                ObcInstaller::recover($home);
                ObcProgress::stage(2, 'Compare installed files', 'Verify the workspace and loader hashes against the checked release.');
                $review = ObcUpdates::review($home, __FILE__, $selected);
                if (!$review['needs_install']) {
                    $matchedRelease = $selected['sha'];
                } else {
                    $signer->record(ObcInstaller::$operation + ['event' => 'update.requested', 'prior_commit' => $review['installed']['sha'] ?? null]);
                    ObcProgress::stage(3, 'Confirm GitHub checks', 'Require successful checks for this exact commit.');
                    ObcInstaller::checks($selected['sha']);
                    ObcProgress::stage(4, 'Download the release', 'Download directly from GitHub to this server.');
                    $archive = ObcInstaller::request('https://api.github.com/repos/' . OBC_REPOSITORY . '/zipball/' . $selected['sha']);
                    $zipPath = $home . '/download-' . bin2hex(random_bytes(8)) . '.zip';
                    file_put_contents($zipPath, $archive);
                    $stage = $home . '/releases/stage-' . bin2hex(random_bytes(8));
                    try {
                        ObcProgress::stage(5, 'Verify the download', 'Validate archive paths, syntax and every manifest checksum.');
                        ObcInstaller::stage($zipPath, $stage, $selected);
                    } catch (Throwable $error) {
                        ObcInstaller::removeStage($stage);
                        throw $error;
                    } finally {
                        unlink($zipPath);
                    }
                    $release = $home . '/releases/' . $selected['sha'];
                    if (file_exists($release)) {
                        ObcInstaller::removeStage($stage);
                        ObcInstaller::verify($release, $selected['manifest_hash']);
                    } elseif (!rename($stage, $release)) {
                        throw new RuntimeException('Cannot retain the staged release.');
                    }
                    ObcProgress::stage(6, 'Prepare recovery backups', 'Keep prior code and loader; leave PIN, keys and runtime data untouched.');
                    $releaseManifest = json_decode(file_get_contents($release . '/release-manifest.json'), true, 32, JSON_THROW_ON_ERROR);
                    $bootstrapPlan = null;
                    $oldLoaderHash = $review['running_loader_hash'];
                    if (isset($releaseManifest['bootstrap'])) {
                        $bootstrapPlan = ['path' => __FILE__, 'staged' => $release . '/.bootstrap-loader.php',
                            'state' => ObcUpdates::prepareBootstrap($home, __FILE__, $release . '/.bootstrap-loader.php', $releaseManifest['bootstrap']['sha256'], $selected['sha'])];
                    }
                    $updateSummary = ['source_commit' => $selected['sha'], 'title' => $selected['title'] ?? 'Checked release',
                        'changes' => ObcUpdates::changedFiles($review['files'], $releaseManifest['files']),
                        'loader_updated' => isset($releaseManifest['bootstrap']) && !hash_equals($oldLoaderHash, $releaseManifest['bootstrap']['sha256']),
                        'loader_hash' => $releaseManifest['bootstrap']['sha256'] ?? $oldLoaderHash,
                        'manifest_hash' => $selected['manifest_hash']];
                    $target = ['sha' => $selected['sha'], 'manifest_hash' => $selected['manifest_hash'], 'bootstrap_hash' => $updateSummary['loader_hash']];
                    ObcProgress::stage(7, 'Activate and check the workspace', 'Activate checked files and verify the board profiles.');
                    ObcInstaller::activate($home, $target, static function () use ($release, $selected): void {
                        ObcInstaller::verify($release, $selected['manifest_hash']);
                        $profiles = json_decode(file_get_contents($release . '/snapshot.json'), true, 32, JSON_THROW_ON_ERROR);
                        if (!is_array($profiles) || !array_is_list($profiles) || !$profiles) {
                            throw new RuntimeException('Missing board profiles.');
                        }
                        foreach ($profiles as $profile) {
                            if (!isset($profile['name'], $profile['company'], $profile['source'])) {
                                throw new RuntimeException('Incomplete board profile.');
                            }
                        }
                    }, $bootstrapPlan);
                    if ($bootstrapPlan === null) { ObcProgress::stage(8, 'Keep the current loader', 'This release does not include a bootstrap replacement.'); }
                    $activated = true;
                    ObcProgress::stage(9, 'Save the update result', 'Retain signed evidence and the exact hashes now installed.');
                    $completed = $signer->record(ObcInstaller::$operation + ['event' => 'update.completed', 'outcome' => 'local_readiness_passed']);
                    if (is_file($home . '/bootstrap.json')) {
                        unlink($home . '/bootstrap.json');
                    }
                    $receiptId = ObcSigning::verify($completed, $signer->identity()['public_key'])['receipt_id'];
                    ObcUpdates::save($home, 'last-update.json', ['event' => 'update.summary', 'summary' => $updateSummary, 'completed_at' => time(), 'receipt_id' => $receiptId]);
                    ObcUpdates::save($home, 'update-status.json', ['event' => 'update.availability', 'state' => 'up_to_date', 'installed_sha' => $selected['sha'], 'latest_sha' => $selected['sha'], 'loader_update' => false, 'app_update' => false, 'integrity_changed' => false, 'running_loader_hash' => hash_file('sha256', __FILE__), 'checked_at' => time(), 'expires_at' => time() + 900]);
                    $completedReceipt = $receiptId;
                    $message = 'Installed checked commit ' . $selected['sha'] . '. Open the directory below.';
                }
            } catch (Throwable $error) {
                $signer->record(ObcInstaller::$operation + ['event' => 'update.stopped', 'outcome' => $activated ? 'code_activated_receipt_or_cleanup_failed' : 'installation_failed_or_recovered']);
                throw $error;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } else {
            throw new RuntimeException('Unknown installer operation.');
        }
    }
} catch (Throwable $error) {
    http_response_code(503);
    // Only our bounded, nonsecret diagnostic messages are shown; never HTTP bodies, tokens or stack traces.
    $message = $error instanceof RuntimeException && !($error instanceof PDOException)
        ? $error->getMessage() : 'Installation failed safely. Inspect server configuration and retained private state.';
}

if ($matchedRelease !== null) {
    $message = 'The workspace and loader match the checked release.';
}
if (ObcProgress::$stream) {
    $success = isset($completedReceipt);
    $event = $matchedRelease !== null ? 'up_to_date' : ($success ? 'complete' : 'error');
    ObcProgress::emit(['event' => $event, 'message' => $message, 'summary' => $success ? $updateSummary : null]);
    return;
}
if (isset($_GET['update_api'])) {
    header('Content-Type: application/json');
    echo json_encode(['state' => 'check_failed', 'message' => 'Update status is unavailable. Open application updates to inspect the connection.'], JSON_THROW_ON_ERROR);
    return;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    return;
}
header('Content-Type: text/html; charset=utf-8');
ObcUi::begin('Application setup', $entry);
$installedState = null;
if ($home !== null && is_file($home . '/current.json')) {
    try { $installedState = ObcInstaller::readJson($home . '/current.json'); } catch (Throwable) {}
}
$lastUpdate = null;
if ($home !== null && is_file($home . '/last-update.json')) {
    try { $lastUpdate = ObcUpdates::signedState($home, 'last-update.json'); }
    catch (Throwable) { echo '<div class="alert alert-danger" role="alert">The saved update summary could not be verified.</div>'; }
}
$selected = is_array($_SESSION['selection'] ?? null) ? $_SESSION['selection'] : null;
$hasInstalled = $installedState !== null;
$finished = isset($completedReceipt) || $matchedRelease !== null;
$expired = $selected !== null && (time() - $selected['checked_at'] >= 600 || $selected['checked_at'] > time());
echo '<div class="setup-content"><div class="setup-heading"><div class="eyebrow">' . ($hasInstalled ? 'APPLICATION UPDATES' : 'LET’S MAKE IT YOURS') . '</div><h1>' . ($hasInstalled ? 'Keep your workspace moving.' : 'Set up your workspace.') . '</h1><p>We handle the settings. You review the release and choose when to install.</p></div>';
if ($matchedRelease !== null) {
    echo '<div class="alert alert-success" role="status" data-update-current="' . $escape($matchedRelease) . '"><strong>You’re up to date.</strong> ' . $escape($message) . '</div>';
} else {
    echo '<div class="setup-steps" aria-label="Installation progress">';
    $active = $finished ? 3 : ($selected !== null ? 2 : 1);
    foreach (['Check release', 'Review & install', 'Open workspace'] as $index => $step) {
        $number = $index + 1;
        echo '<div class="setup-step ' . ($number < $active ? 'done' : ($number === $active ? 'active' : '')) . '"><span>' . ($number < $active ? ObcUi::icon('check') : $number) . '</span>' . $step . '</div>';
    }
    echo '</div>';
}
if ($matchedRelease === null && $message !== '') {
    echo '<div class="alert ' . ((http_response_code() ?: 200) >= 400 ? 'alert-danger' : ($finished ? 'alert-success' : 'alert-info')) . '" role="' . ((http_response_code() ?: 200) >= 400 ? 'alert' : 'status') . '">' . $escape($message) . '</div>';
}
if ($selected !== null) {
    echo '<section class="card setup-card"><div class="card-header"><h2 class="card-title">Review this release</h2><span class="status-pill ' . ($expired ? 'amber' : 'green') . ' ms-auto">' . ($expired ? 'Selection expired' : 'Required checks passed') . '</span></div><div class="card-body"><h2>Ready when you are.</h2><p class="setup-copy">This is the exact commit your server will install. The selection is signed and can be used once.</p><dl class="setup-facts"><dt>Repository</dt><dd>' . OBC_REPOSITORY . '</dd><dt>Exact commit</dt><dd class="mono">' . $escape($selected['sha']) . '</dd><dt>Selection expires</dt><dd>' . ObcUi::e(ObcUi::time($selected['checked_at'] + 600)) . '</dd><dt>Server storage</dt><dd>Configured automatically</dd></dl><form method="post" data-update-install action="' . $escape($entry . '?installer=1') . '"><input type="hidden" name="csrf" value="' . $escape($_SESSION['csrf']) . '"><input type="hidden" name="action" value="install"><input type="hidden" name="sha" value="' . $escape($selected['sha']) . '"><button class="btn btn-primary"' . ($expired ? ' disabled' : '') . '>' . ObcUi::icon('upload') . 'Install this checked commit</button></form><details class="setup-details"><summary>Release details and verification</summary><dl class="setup-facts"><dt>Manifest SHA-256</dt><dd><code>' . $escape($selected['manifest_hash']) . '</code></dd><dt>Private storage</dt><dd><code>' . $escape($selected['home']) . '</code></dd><dt>Required check</dt><dd>' . OBC_REQUIRED_CHECK . '</dd></dl></details></div></section>';
}
if ($lastUpdate !== null && isset($lastUpdate['summary'])) {
    $summary = $lastUpdate['summary'];
    echo '<section class="card setup-card mt-3"><div class="card-header"><h2 class="card-title">Last installation</h2><span class="status-pill green ms-auto">Verified result</span></div><div class="card-body"><p class="setup-copy">' . $escape($summary['title'] ?? 'Checked release') . '</p><dl class="setup-facts"><dt>Completed</dt><dd>' . ObcUi::e(ObcUi::time((int) $lastUpdate['completed_at'])) . '</dd><dt>Release commit</dt><dd class="mono">' . $escape($summary['source_commit']) . '</dd><dt>Loader</dt><dd>' . (!empty($summary['loader_updated']) ? 'Updated and verified' : 'Already matched the checked hash') . '</dd><dt>Retained</dt><dd>PIN, signing identity and project data</dd></dl><details><summary>Changed files and hashes</summary><dl class="setup-facts"><dt>Loader SHA-256</dt><dd><code>' . $escape($summary['loader_hash']) . '</code></dd><dt>Manifest SHA-256</dt><dd><code>' . $escape($summary['manifest_hash']) . '</code></dd></dl>';
    if (empty($summary['changes']['added']) && empty($summary['changes']['changed']) && empty($summary['changes']['removed'])) {
        echo '<p class="muted">Workspace files already matched the checked release.</p>';
    }
    foreach (['added' => 'Added', 'changed' => 'Changed', 'removed' => 'Removed'] as $kind => $label) {
        $paths = $summary['changes'][$kind] ?? [];
        if ($paths === []) { continue; }
        echo '<h3 class="card-title mt-3">' . $label . ' (' . count($paths) . ')</h3><ul class="muted">';
        foreach ($paths as $path) { echo '<li class="mono">' . $escape($path) . '</li>'; }
        echo '</ul>';
    }
    echo '</details></div></section>';
}
if (isset($_SESSION['csrf'])) {
    $csrf = '<input type="hidden" name="csrf" value="' . $escape($_SESSION['csrf']) . '">';
    echo '<section class="card setup-card ' . ($selected !== null ? 'mt-3' : '') . '"><div class="card-body"><span class="connection-icon">' . ObcUi::icon($hasInstalled ? 'upload' : 'github') . '</span><h2>' . ($hasInstalled ? 'Your next update starts here.' : 'Bring your workspace online.') . '</h2><p class="setup-copy">Your server downloads a checked release directly from GitHub. Storage, signing keys and installation settings are handled automatically.</p><form method="post" action="' . $escape($entry . '?installer=1') . '">' . $csrf . '<input type="hidden" name="action" value="check"><button class="btn ' . ($selected !== null || $finished ? 'btn-outline-secondary' : 'btn-primary') . '">' . ObcUi::icon('github') . 'Check GitHub</button></form>';
    if ($hasInstalled) {
        echo '<div class="setup-secondary"><a class="btn btn-primary" href="' . $escape($entry) . '">Open directory ' . ObcUi::icon('arrow') . '</a><span class="muted">Your projects and settings are retained.</span></div>';
    }
    echo '</div></section>';
}
if ($home !== null) {
    echo '<details class="setup-details"><summary>Installation details</summary><dl class="setup-facts"><dt>Repository</dt><dd>' . OBC_REPOSITORY . '</dd><dt>Release channel</dt><dd class="mono">' . OBC_RELEASE_REF . '</dd>';
    if ($hasInstalled) { echo '<dt>Installed commit</dt><dd class="mono">' . $escape($installedState['sha']) . '</dd>'; }
    if ($matchedRelease !== null) { echo '<dt>Checked commit</dt><dd class="mono">' . $escape($matchedRelease) . '</dd>'; }
    if (isset($signer)) {
        echo '<dt>Signing identity</dt><dd><code>' . $escape($signer->identity()['key_id']) . '</code></dd><dt>Public key</dt><dd><a href="' . $escape($entry . '?identity=1') . '">Public verification key</a></dd>';
    }
    if (isset($completedReceipt)) { echo '<dt>Update evidence</dt><dd><a href="' . $escape($entry . '?receipt=' . $completedReceipt) . '">Signed installation result</a></dd>'; }
    echo '</dl></details>';
}
if (isset($pinAccess)) {
    echo '<form method="post" action="' . $escape($entry) . '"><input type="hidden" name="pin_action" value="logout"><input type="hidden" name="pin_csrf" value="' . $escape($pinAccess['csrf']) . '"><button class="btn btn-outline-secondary">' . ObcUi::icon('lock') . 'Lock directory</button></form>';
}
echo '</div>';
ObcUi::end();
