<?php
declare(strict_types=1);

// Adapted from efrgdgr0024345/AIcontrol loader at 7fedb46a.
if (PHP_SAPI === 'cli' && !defined('OBC_LOADER_TEST') && !in_array($argv[1] ?? '', ['--crawl','--import-research'],true)) {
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
  const pins = document.querySelectorAll('.pin-input');
  if (pins.length) {
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'btn';
    toggle.textContent = 'Show PIN';
    toggle.onclick = () => {
      const visible = pins[0].type === 'password';
      pins.forEach(input => input.type = visible ? 'text' : 'password');
      toggle.textContent = visible ? 'Hide PIN' : 'Show PIN';
    };
    pins[pins.length-1].after(toggle);
  }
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
body{background:#f6f5ef;color:#15393b;font:16px/1.5 system-ui}
.auth-aside{background:linear-gradient(155deg,#145d61,#103637)}
.auth-caption{color:#c2dfd9}.auth-story h2,h1,.ac-brand{font-family:Georgia,serif;letter-spacing:-.035em}
.ac-brand{font-size:32px}.eyebrow,.auth-foot,.form-hint,.setup-steps,.muted{color:#52696b}
.btn-primary{background:#145d61}.btn:focus-visible,input:focus-visible{outline:3px solid #ba7b21}
.card,dialog,.alert{border:1px solid #dce3df;box-shadow:none}
.auth-card{background:#fff;border:1px solid #dce3df;padding:clamp(20px,3vw,40px);border-radius:14px;max-width:480px}
.pin-input{letter-spacing:.25em}button,input,.btn{border-radius:8px}
@media(max-width:740px){.auth-aside{padding:18px 6vw}.auth-main{padding:24px 5vw}}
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
            return '<a class="ac-brand" href="' . self::e($href) . '"><span class="ac-mark">' . self::icon('spark') . '</span><span>Financial Ties</span></a>';
        }
        return '<a class="ac-brand" href="' . self::e($href) . '"><img width="92" alt="" src="data:image/webp;base64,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">Financial Ties</a>';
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
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . self::e($title) . ' · Financial Ties</title>' . self::favicon() . '<style nonce="' . self::e($nonce) . '">' . self::css() . '</style></head><body><a class="skip-link" href="#main-content">Skip to content</a><div class="auth-layout"><aside class="auth-aside">' . self::brand($entry) . '<div class="auth-story"><h2>Australian boards.<br>One directory.</h2><p>Explore director profiles and trace each appointment to its annual report.</p></div><div class="auth-caption">Australian board connections</div></aside><main class="auth-main" id="main-content">';
    }

    public static function end(): void
    {
        echo '</main></div><script nonce="' . self::e(self::$nonce ?? '') . '">' . self::js() . '</script></body></html>';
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

    public static function publicRequest(): bool
    {
        $private = ['crawler','documents','review','agents','host','installer','workspace',
            'pin','pin_api','identity','receipt','update_api','mcp','refresh','stream'];
        return in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET','HEAD'], true)
            && !array_intersect_key($_GET, array_flip($private));
    }

    public static function gate(string $entry, string $marker, bool $secure, bool $allowGuest = false): ?array
    {
        $pinTarget = $entry . match (true) {
            ($_GET['agents'] ?? '') === '1' => '?agents=1',
            isset($_GET['crawler']) => '?crawler=1',
            isset($_GET['workspace']) => '?workspace=1',
            default => '',
        };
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
            $bootstrap = realpath(sys_get_temp_dir()) . '/obc-pin-' . hash('sha256', defined('FT_LOCAL_LIBRARY') ? $marker : __FILE__);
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
                    $directory = $base . '/obc-pin-' . hash('sha256', defined('FT_LOCAL_LIBRARY') ? $marker : __FILE__);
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
                    if (defined('FT_LOCAL_LIBRARY')) self::relocate($marker, __DIR__.'/data');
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
                        header('Location: ' . $pinTarget, true, 303);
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
        if ($allowGuest && !$authenticated && $record !== null) {
            session_write_close();
            session_id('');
            return ['guest' => true];
        }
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
            echo '<p class="lead-copy">Your PIN is set. Sign in on your next visit and we will get your workspace ready.</p><a class="btn btn-primary w-100" href="' . $escape($pinTarget === $entry ? $entry . '?workspace=1' : $pinTarget) . '">Continue to sign in ' . ObcUi::icon('arrow') . '</a>';
        } else {
            echo '<p class="lead-copy">' . ($setup ? 'Choose a PIN for your workspace. Use it to manage collections and updates.' : 'Enter your PIN to unlock Workspace.') . '</p>';
            if ($error !== '') { echo '<div class="alert alert-danger" role="alert">' . $escape($error) . '</div>'; }
            echo '<form method="post" action="' . $escape($pinTarget) . '"><input type="hidden" name="pin_action" value="' . ($setup ? 'setup' : 'login') . '"><input type="hidden" name="pin_csrf" value="' . $escape($_SESSION['pin_csrf']) . '"><div class="form-field"><label class="form-label" for="pin-code">PIN</label><input class="form-control pin-input" id="pin-code" type="password" inputmode="numeric" name="pin" pattern="[0-9]{6,12}" minlength="6" maxlength="12" autocomplete="' . ($setup ? 'new-password' : 'current-password') . '" required autofocus></div>';
            if ($setup) {
                echo '<div class="form-field"><label class="form-label" for="pin-confirm">Confirm PIN</label><input class="form-control pin-input" id="pin-confirm" type="password" inputmode="numeric" name="pin_confirm" pattern="[0-9]{6,12}" minlength="6" maxlength="12" autocomplete="new-password" required><div class="form-hint">Choose 6–12 digits. Your server stores a hash, not the PIN.</div></div>';
            }
            echo '<button class="btn btn-primary w-100">' . ($setup ? 'Set PIN' : 'Sign in') . ObcUi::icon('arrow') . '</button></form>';
        }
        if (defined('FT_LOCAL_LIBRARY') || is_file(dirname($marker).'/.obc-location.php')) echo '<p class="auth-foot"><a href="' . $escape($entry . '?overview=1') . '">Browse the public directory</a></p>';
        echo '</div>';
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

if (PHP_SAPI === 'cli' && in_array($argv[1] ?? '', ['--crawl','--import-research'],true)) {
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
    if ($argv[1]==='--import-research') {
        define('OBC_DIRECTORY',true);
        require $release.'/public/index.php';
        return;
    }
    define('OBC_NETWORK_TEST',true);
    require $release.'/public/index.php';
    fclose($lock);
    $pilot=new Pilot($home);
    // Only advance a run explicitly started on the signed-in Crawler page.
    $pilot->scheduled();
    echo $pilot->state().($pilot->paceNote!==''?' · '.$pilot->paceNote:'')."\n";
    exit;
}

if (defined('OBC_LOADER_TEST') || defined('FT_LOCAL_LIBRARY')) {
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
<title>Financial Ties</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100svh;display:grid;place-items:center;background:#faf0e9;color:#081e2b;font-family:system-ui,sans-serif}
main{width:min(92vw,102svh,850px);text-align:center;padding:4svh 0;container-type:inline-size}
img{display:block;width:72%;margin:auto;aspect-ratio:833/535;object-fit:cover}
h1{margin:.12em 0 0;font:bold 11.9cqw/1 "Times New Roman",serif;letter-spacing:-.055em;text-transform:uppercase;white-space:nowrap}
p{margin:2.3cqw 0 0;color:#08466a;font-size:clamp(16px,4cqw,32px);font-weight:500}
a{display:inline-block;margin-top:4cqw;background:#03466c;color:white;text-decoration:none;border-radius:9.6px;padding:.7em 1.6em;font-size:clamp(13.6px,2.56cqw,20.8px);font-weight:650}
a:hover{background:#082f49}
a:focus-visible{outline:3px solid #ab421b;outline-offset:4px}
</style>
<main>
<img src="data:image/webp;base64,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" alt="Three directors connected by their knotted ties">
<h1>Financial Ties</h1>
<p>Australian board connections</p>
<a href="<?=defined('FT_LOCAL_DOOR') ? '?overview=1' : 'loader.php'?>">Open the directory</a>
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
    // The agent connection has its own authentication. Confine it to that route.
    if ($mcpRequest) $_GET = ['mcp' => '1'];
    $public = is_file($location) && ObcPin::publicRequest();
    if ($mcpRequest && !file_exists($location)) {
        http_response_code(404);
        header('Content-Type: '.($mcpRequest ? 'application/json' : 'text/plain').'; charset=utf-8');
        echo $mcpRequest ? '{"error":"not installed"}' : 'Not installed';
        return;
    }
    if ($mcpRequest && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":"POST a JSON-RPC initialize request to this MCP endpoint."}';
        return;
    }
    if (!$mcpRequest) {
        $pinAccess = ObcPin::gate($entry, $pinMarker, $secure, $public);
        if ($pinAccess === null) {
            return;
        }
    } else {
        $pinAccess = ['csrf' => '', 'identity' => 'mcp', 'directory' => ''];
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
            // Serve the bundled catalogue separately from private imports and reviews.
            if (!empty($pinAccess['guest'])) {
                define('FT_PUBLIC_HOME', $home . '/public-directory');
            } else {
                define('OBC_DIRECTORY', true);
            }
            if ($mcpRequest) {
                define('OBC_MCP', true);
            }
            $styleNonce = base64_encode(random_bytes(18));
            header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$styleNonce'; script-src 'nonce-$styleNonce'; connect-src 'self'; img-src data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
            require $release . '/public/index.php';
            return;
        }
        if (!empty($pinAccess['guest'])) {
            http_response_code(503);
            echo 'Directory installation is incomplete.';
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
    echo '<section class="card setup-card"><div class="card-header"><h2 class="card-title">Review this release</h2><span class="status-pill ' . ($expired ? 'amber' : 'green') . ' ms-auto">' . ($expired ? 'Selection expired' : 'Required checks passed') . '</span></div><div class="card-body"><h2>Ready when you are.</h2><p class="setup-copy">This is the exact commit your server will install. The selection is signed and can be used once.</p><dl class="setup-facts"><dt>Application</dt><dd>Financial Ties</dd><dt>Exact commit</dt><dd class="mono">' . $escape($selected['sha']) . '</dd><dt>Selection expires</dt><dd>' . ObcUi::e(ObcUi::time($selected['checked_at'] + 600)) . '</dd><dt>Server storage</dt><dd>Configured automatically</dd></dl><form method="post" data-update-install action="' . $escape($entry . '?installer=1') . '"><input type="hidden" name="csrf" value="' . $escape($_SESSION['csrf']) . '"><input type="hidden" name="action" value="install"><input type="hidden" name="sha" value="' . $escape($selected['sha']) . '"><button class="btn btn-primary"' . ($expired ? ' disabled' : '') . '>' . ObcUi::icon('upload') . 'Install this checked commit</button></form><details class="setup-details"><summary>Release details and verification</summary><dl class="setup-facts"><dt>Manifest SHA-256</dt><dd><code>' . $escape($selected['manifest_hash']) . '</code></dd><dt>Private storage</dt><dd><code>' . $escape($selected['home']) . '</code></dd><dt>Required check</dt><dd>' . OBC_REQUIRED_CHECK . '</dd></dl></details></div></section>';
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
    echo '<details class="setup-details"><summary>Installation details</summary><dl class="setup-facts"><dt>Application</dt><dd>Financial Ties</dd><dt>Release channel</dt><dd class="mono">' . OBC_RELEASE_REF . '</dd>';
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
