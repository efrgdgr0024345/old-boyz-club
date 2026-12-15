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
            return '<a class="ac-brand" href="' . self::e($href) . '"><span class="ac-mark">' . self::icon('spark') . '</span><span>Obc</span></a>';
        }
        return '<a class="ac-brand" href="' . self::e($href) . '">Old Boyz Club</a>';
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
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . self::e($title) . ' · Old Boyz Club</title>' . self::favicon() . '<style nonce="' . self::e($nonce) . '">' . self::css() . '</style></head><body><a class="skip-link" href="#main-content">Skip to content</a><div class="auth-layout"><aside class="auth-aside">' . self::brand($entry) . '<div class="auth-story"><h2>Australian boards.<br>One directory.</h2><p>Explore director profiles and trace each appointment to its annual report.</p></div><div class="auth-caption">Australian board connections</div></aside><main class="auth-main" id="main-content">';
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
<title>Old Boyz Club</title>
<style>
*{box-sizing:border-box}
html,body{height:100%;margin:0}
body{display:grid;place-items:center;background:#f6f5ef;color:#15393b;font:17px/1.35 Inter,Helvetica,system-ui}
main{width:min(760px,92vw);text-align:center;padding:56px 0 72px}
svg{width:124px;color:#145d61}
h1{margin:24px 0 0;font:700 clamp(44px,7vw,76px)/1.02 Georgia,serif;letter-spacing:-.045em}
p{margin:16px 0 0;color:#536b6d;font:500 clamp(18px,2.4vw,22px)/1.4 system-ui}
a{display:inline-block;margin-top:32px;background:#145d61;color:white;text-decoration:none;border-radius:8px;padding:14px 26px;font-weight:650}
a:hover{background:#103f40}
a:focus-visible{outline:3px solid #bb6713;outline-offset:4px}
</style>
<main>
<svg viewBox="0 0 120 85" fill="none" stroke="currentColor" aria-hidden="true">
<path d="M15 65 60 18 105 65Z"/><g fill="#f6f5ef" stroke-width="2"><circle cx="15" cy="65" r="13"/><circle cx="105" cy="65" r="13"/><circle cx="60" cy="18" r="16"/></g>
<g fill="currentColor"><circle cx="15" cy="65" r="8"/><circle cx="105" cy="65" r="8"/></g><circle cx="60" cy="18" r="11" fill="#bb8543" stroke="none"/>
</svg>
<h1>Old Boyz Club</h1>
<p>Australian board connections</p>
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
            header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$styleNonce'; script-src 'nonce-$styleNonce'; connect-src 'self'; img-src data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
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
