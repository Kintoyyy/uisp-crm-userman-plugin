<?php
// SPDX-License-Identifier: GPL-2.0-only
$tagDefs = pluginTagDefinitions($settings);
// Origin UISP uses for plugin/widget iframes; compared in the browser with the address actually in use.
$urlParts = parse_url((string) ($runtime['pluginPublicUrl'] ?? $runtime['ucrmPublicUrl'] ?? ''));
$expectedOrigin = '';
if (isset($urlParts['scheme'], $urlParts['host'])) {
    $urlScheme = strtolower($urlParts['scheme']);
    $urlPort = $urlParts['port'] ?? null;
    $defaultPort = ($urlScheme === 'https' && $urlPort === 443) || ($urlScheme === 'http' && $urlPort === 80);
    $expectedOrigin = $urlScheme . '://' . strtolower($urlParts['host']) . ($urlPort && !$defaultPort ? ':' . $urlPort : '');
}
$doctorPill = ['ok' => ['success', 'OK'], 'warn' => ['warn', 'Warning'], 'error' => ['danger', 'Problem'], 'info' => ['neutral', 'Info']];
?>
<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Doctor</h2>
            <div class="help">Checks what commonly breaks syncing and fixes what the plugin can fix by itself. It contacts every router, so it can take a few seconds.</div>
        </div>
        <a class="btn sm primary" href="public.php?tab=settings&doctor=1">Run Doctor</a>
    </div>
    <?php if ($doctorResults !== null): ?>
        <?php $doctorProblems = count(array_filter($doctorResults, static function ($r) { return in_array($r['status'], ['warn', 'error'], true); })); ?>
        <div class="help" id="doctor-summary" data-problems="<?= $doctorProblems ?>" style="margin-bottom:10px;">
            <?= $doctorProblems ? $doctorProblems . ' check(s) need attention.' : 'Everything checked looks healthy.' ?>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Check</th><th>Status</th><th>Details</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($doctorResults as $row): [$pillClass, $pillText] = $doctorPill[$row['status']] ?? $doctorPill['info']; ?>
                    <tr>
                        <td><strong><?= $escape($row['label']) ?></strong></td>
                        <td><span class="pill <?= $pillClass ?>"><?= $pillText ?></span></td>
                        <td><?= $escape($row['detail']) ?></td>
                        <td class="actions">
                            <?php if ($row['fix'] !== ''): ?>
                                <form method="post" action="public.php?tab=settings&doctor=1" style="margin:0;">
                                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                                    <input type="hidden" name="fix" value="<?= $escape($row['fix']) ?>">
                                    <button class="btn sm primary" name="action" value="doctor-fix">Fix</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                    <tr id="doctor-widget-origin" data-expected="<?= $escape($expectedOrigin) ?>">
                        <td><strong>Widget address</strong></td>
                        <td><span class="pill neutral">Checking</span></td>
                        <td>Comparing UISP's plugin address with the one in your browser…</td>
                        <td></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <script>
        (function () {
            var row = document.getElementById('doctor-widget-origin');
            var expected = row.getAttribute('data-expected');
            var pill = row.cells[1].firstElementChild;
            var detail = row.cells[2];
            if (!expected) {
                pill.textContent = 'Info';
                detail.textContent = 'ucrm.json has no public plugin URL to compare.';
                return;
            }
            var ok = expected === window.location.origin;
            pill.className = 'pill ' + (ok ? 'success' : 'danger');
            pill.textContent = ok ? 'OK' : 'Problem';
            detail.textContent = ok
                ? 'UISP builds plugin and widget addresses with ' + expected + ', the same address you are using.'
                : 'UISP builds plugin and widget addresses with ' + expected + ', but you are using ' + window.location.origin
                    + '. The CRM refuses to show a frame from another address, so widgets show "This content is blocked".'
                    + ' In UISP, set the server domain name and HTTPS in System → Settings to match the address you use.';
            if (!ok) {
                var summary = document.getElementById('doctor-summary');
                var n = parseInt(summary.getAttribute('data-problems'), 10) + 1;
                summary.textContent = n + ' check(s) need attention.';
            }
        })();
        </script>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Global Plugin Settings</h2>
            <div class="help">Stored in <code>data/settings.json</code>, which UISP never overwrites. Username and password attributes stay synchronized with UISP's System → Plugins settings form.</div>
        </div>
    </div>

    <form method="post" action="public.php?tab=settings">
        <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="action" value="save-settings">

        <div class="section-label">Branch / Multi-UISP Instance Identity</div>
        <div class="grid-2">
            <div class="field">
                <label>Branch / Instance ID</label>
                <input class="input mono" name="branchId" required maxlength="32" value="<?= $escape($settings['branchId']) ?>" placeholder="mandaue">
                <div class="help">Give each UISP CRM server sharing the same MikroTik RADIUS a unique ID (e.g. <code>mandaue</code>, <code>cebu</code>). Stamped as <code><?= $escape(pluginOwnerTag($settings)) ?></code> so branches never overwrite or delete each other's users.</div>
            </div>
        </div>

        <div class="section-label">CRM Service Attributes</div>
        <div class="grid-2">
            <div class="field">
                <label>PPPoE Username Attribute</label>
                <input class="input" name="usernameAttribute" required value="<?= $escape($settings['usernameAttribute']) ?>">
                <div class="help">Custom service attribute key or name supplying the User Manager login (default: <code>pppoe-username</code>).</div>
            </div>
            <div class="field">
                <label>PPPoE Password Attribute</label>
                <input class="input" name="passwordAttribute" required value="<?= $escape($settings['passwordAttribute']) ?>">
                <div class="help">Custom service attribute key or name supplying the User Manager password (default: <code>pppoe-password</code>).</div>
            </div>
        </div>

        <div class="section-label">CRM Client Status Tags</div>
        <div class="checks">
            <label>
                <input type="checkbox" name="enableCrmTags" <?= !empty($settings['enableCrmTags']) ? 'checked' : '' ?>>
                Write status tags back to CRM clients after sync
            </label>
        </div>
        <div class="grid" style="margin-top:10px;">
            <div class="field">
                <label>Tag Prefix</label>
                <input class="input" id="tag-prefix-input" name="tagPrefix" maxlength="24" value="<?= $escape(trim((string) $settings['tagPrefix'])) ?>">
                <div class="help">Prefix for managed CRM client tags (e.g. <code>UM:</code>).</div>
            </div>
            <div class="field">
                <label>Synced Tag Color</label>
                <div class="color-row">
                    <input type="color" id="color-synced" name="tagColorSynced" value="<?= $escape($settings['tagColorSynced']) ?>">
                    <span class="mono muted"><?= $escape($settings['tagColorSynced']) ?></span>
                </div>
            </div>
            <div class="field">
                <label>No Active Service Color</label>
                <div class="color-row">
                    <input type="color" id="color-noservice" name="tagColorNoService" value="<?= $escape($settings['tagColorNoService']) ?>">
                    <span class="mono muted"><?= $escape($settings['tagColorNoService']) ?></span>
                </div>
            </div>
            <div class="field">
                <label>Missing Creds Color</label>
                <div class="color-row">
                    <input type="color" id="color-missing" name="tagColorMissingCreds" value="<?= $escape($settings['tagColorMissingCreds']) ?>">
                    <span class="mono muted"><?= $escape($settings['tagColorMissingCreds']) ?></span>
                </div>
            </div>
            <div class="field">
                <label>Error Tag Color</label>
                <div class="color-row">
                    <input type="color" id="color-error" name="tagColorError" value="<?= $escape($settings['tagColorError']) ?>">
                    <span class="mono muted"><?= $escape($settings['tagColorError']) ?></span>
                </div>
            </div>
        </div>
        <div style="margin-top:10px;">
            <span class="muted" style="margin-right:8px;">Preview:</span>
            <span class="tag-preview" id="prev-synced" style="background:<?= $escape($tagDefs['synced']['color']) ?>"><?= $escape($tagDefs['synced']['name']) ?></span>
            <span class="tag-preview" id="prev-noservice" style="background:<?= $escape($tagDefs['no_service']['color']) ?>"><?= $escape($tagDefs['no_service']['name']) ?></span>
            <span class="tag-preview" id="prev-missing" style="background:<?= $escape($tagDefs['missing_creds']['color']) ?>"><?= $escape($tagDefs['missing_creds']['name']) ?></span>
            <span class="tag-preview" id="prev-error" style="background:<?= $escape($tagDefs['error']['color']) ?>"><?= $escape($tagDefs['error']['name']) ?></span>
        </div>

        <div class="section-label">Service Lifecycle Actions</div>
        <?php
        $actionOptions = [
            'group' => 'Switch to User Manager group',
            'disable' => 'Disable User Manager user',
            'remove' => 'Remove User Manager user',
            'keep' => 'Keep active / unchanged',
        ];
        ?>
        <div class="grid">
            <div class="field">
                <label>Suspended Service Action</label>
                <select class="select" name="suspendedAction">
                    <?php foreach ($actionOptions as $val => $lbl): ?>
                        <option value="<?= $escape($val) ?>" <?= ($settings['suspendedAction'] ?? 'group') === $val ? 'selected' : '' ?>><?= $escape($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="help">Default: switch user to the <code>expired</code> group.</div>
            </div>
            <div class="field">
                <label>Paused / Inactive Service Action</label>
                <select class="select" name="pausedAction">
                    <?php foreach ($actionOptions as $val => $lbl): ?>
                        <option value="<?= $escape($val) ?>" <?= ($settings['pausedAction'] ?? 'disable') === $val ? 'selected' : '' ?>><?= $escape($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="help">Default: disable the User Manager user.</div>
            </div>
            <div class="field">
                <label>Ended Service Action</label>
                <select class="select" name="endedAction">
                    <?php foreach ($actionOptions as $val => $lbl): ?>
                        <option value="<?= $escape($val) ?>" <?= ($settings['endedAction'] ?? 'remove') === $val ? 'selected' : '' ?>><?= $escape($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="help">Default: remove the plugin-owned User Manager user.</div>
            </div>
            <div class="field">
                <label>Target Group Name (for "Switch to group")</label>
                <input class="input mono" name="suspendedGroup" value="<?= $escape($settings['suspendedGroup'] ?? 'expired') ?>" placeholder="expired">
                <div class="help">Must already exist in MikroTik User Manager (default: <code>expired</code>).</div>
            </div>
            <div class="field">
                <label>Overdue Grace Period (days)</label>
                <input class="input" type="number" name="suspendedGraceDays" min="0" max="90" value="<?= (int) ($settings['suspendedGraceDays'] ?? 5) ?>">
                <div class="help">Only switch Suspended services to <code><?= $escape($settings['suspendedGroup'] ?? 'expired') ?></code> once overdue by at least N days (default: 5; set 0 for immediate).</div>
            </div>
        </div>
        <div class="checks" style="margin-top:8px;">
            <label>
                <input type="checkbox" name="expireActiveWhenOverdue" <?= !empty($settings['expireActiveWhenOverdue']) ? 'checked' : '' ?>>
                Also apply Suspended action to <strong>Active</strong> services when unpaid invoice is overdue ≥ grace days
            </label>
        </div>

        <div class="section-label">Sync Safety &amp; Runtime</div>
        <div class="checks">
            <label>
                <input type="checkbox" name="adoptExistingUsers" <?= !isset($settings['adoptExistingUsers']) || !empty($settings['adoptExistingUsers']) ? 'checked' : '' ?>>
                <strong>Adopt existing User Manager users</strong> (link &amp; sync pre-existing RADIUS accounts that match a CRM PPPoE username instead of skipping them)
            </label>
        </div>
        <div class="checks">
            <label>
                <input type="checkbox" name="dryRun" <?= !empty($settings['dryRun']) ? 'checked' : '' ?>>
                <strong>Global Dry-Run Mode</strong> (simulate scheduled &amp; manual syncs without changing RouterOS or CRM tags)
            </label>
        </div>
        <div class="grid-2" style="margin-top:10px;">
            <div class="field">
                <label>HTTP Request Timeout (seconds)</label>
                <input class="input" type="number" name="httpTimeout" min="5" max="300" value="<?= (int) $settings['httpTimeout'] ?>">
                <div class="help">Applies to CRM API and RouterOS REST API requests (5–300 seconds).</div>
            </div>
            <div class="field">
                <label>Max Retained Log Lines</label>
                <input class="input" type="number" name="maxLogLines" min="50" max="5000" value="<?= (int) $settings['maxLogLines'] ?>">
                <div class="help">Automatically trims <code>data/plugin.log</code> to the newest N lines (50–5000).</div>
            </div>
        </div>

        <div style="margin-top:18px;">
            <button class="btn primary" type="submit">Save Settings</button>
        </div>
    </form>
</div>

<?php
$publicBase = trim((string) ($runtime['pluginPublicUrl'] ?? ''));
if ($publicBase === '') {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $path = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? '/public.php'), '?');
    $publicBase = $scheme . '://' . $host . $path;
}
$sep = strpos($publicBase, '?') === false ? '?' : '&';
$webhookUrl = $publicBase . $sep . 'webhook=1&token=' . rawurlencode((string) ($settings['webhookToken'] ?? ''));
?>
<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Real-Time Auto-Sync (UISP Webhook)</h2>
            <div class="help">Automatically sync to MikroTik RADIUS whenever a service is added, edited, suspended, paused, or ended in UISP CRM.</div>
        </div>
        <form method="post" action="public.php?tab=settings" onsubmit="return confirm('Regenerate webhook token? You will need to update the URL in UISP System → Webhooks.')">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <button class="btn sm" name="action" value="regenerate-webhook-token">Regenerate Token</button>
        </form>
    </div>
    <div class="field">
        <label>Webhook Endpoint URL</label>
        <div class="pre-wrap">
            <button type="button" class="copy-btn" data-copy-target="webhook-url-code">Copy</button>
            <pre class="pre"><code id="webhook-url-code"><?= $escape($webhookUrl) ?></code></pre>
        </div>
        <div class="help" style="margin-top:8px;">
            <strong>Setup in UISP CRM:</strong> Open <strong>System → Webhooks → Endpoints</strong>, click <strong>+</strong>, paste this URL, and enable <code>service.add</code>, <code>service.edit</code>, <code>service.activate</code>, <code>service.suspend</code>, <code>service.suspend_cancel</code>, <code>service.end</code>, <code>service.delete</code> (or select <em>Any event</em>).
        </div>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Backup, Export &amp; Import Configuration</h2>
            <div class="help">Export settings, routers, and plan bindings as JSON for backups or cloning across multiple UISP branches.</div>
        </div>
    </div>

    <div class="grid-2">
        <form method="get" action="public.php" style="padding:14px;border:1px solid var(--border);border-radius:5px;background:var(--surface-2);">
            <input type="hidden" name="tab" value="settings">
            <input type="hidden" name="export" value="1">
            <input type="hidden" name="exportForm" value="1">
            <div class="section-label" style="margin-top:0;">Export Configuration</div>
            <div class="checks" style="flex-direction:column;gap:8px;margin:8px 0 14px;">
                <label><input type="checkbox" name="includeSettings" value="1" checked> Global settings (attributes, tags, lifecycle, grace days)</label>
                <label><input type="checkbox" name="includeRouters" value="1" checked> Routers, plan allowlists &amp; plan-to-group bindings</label>
                <label><input type="checkbox" name="includePasswords" value="1" checked> Include MikroTik API passwords (uncheck for sanitized template)</label>
                <label><input type="checkbox" name="includeOverrides" value="1"> Include per-service manual overrides</label>
            </div>
            <button class="btn primary" type="submit">Download JSON Config</button>
        </form>

        <form method="post" action="public.php?tab=settings" enctype="multipart/form-data" style="padding:14px;border:1px solid var(--border);border-radius:5px;background:var(--surface-2);">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="action" value="import-config">
            <div class="section-label" style="margin-top:0;">Import Configuration</div>
            <div class="field" style="margin-bottom:10px;">
                <label>Upload exported JSON file</label>
                <input class="input" type="file" name="configFile" accept=".json,application/json" style="padding:5px;">
            </div>
            <div class="field" style="margin-bottom:10px;">
                <label>Or paste JSON directly</label>
                <textarea class="textarea mono" name="configJson" rows="3" placeholder='{"format":"uisp-crm-userman-plugin-config", ...}'></textarea>
            </div>
            <div class="field" style="margin-bottom:8px;">
                <label>Router import mode</label>
                <select class="select" name="routerImportMode">
                    <option value="merge" selected>Merge / update matching routers (recommended)</option>
                    <option value="replace">Replace all existing routers</option>
                </select>
            </div>
            <div class="checks" style="flex-direction:column;gap:7px;margin:8px 0 12px;">
                <label><input type="checkbox" name="keepIdentity" value="1" checked> <strong>Keep this server's Branch ID &amp; Webhook Token</strong> (prevents branch conflicts)</label>
                <label><input type="checkbox" name="importSettings" value="1" checked> Import global settings</label>
                <label><input type="checkbox" name="importRouters" value="1" checked> Import routers &amp; plan bindings</label>
                <label><input type="checkbox" name="importOverrides" value="1"> Import service overrides</label>
            </div>
            <button class="btn primary" type="submit" onclick="return confirm('Import this configuration into the plugin?')">Import Configuration</button>
        </form>
    </div>
</div>

<script>
(function () {
    var prefixInput = document.getElementById('tag-prefix-input');
    var pairs = [
        ['color-synced', 'prev-synced', 'synced'],
        ['color-noservice', 'prev-noservice', 'no active service'],
        ['color-missing', 'prev-missing', 'missing creds'],
        ['color-error', 'prev-error', 'error']
    ];
    function updatePreview() {
        var raw = prefixInput ? prefixInput.value.trim() : 'UM:';
        if (!raw) raw = 'UM:';
        var sep = raw.slice(-1) === ':' ? raw + ' ' : raw + ' ';
        pairs.forEach(function (item) {
            var colorEl = document.getElementById(item[0]);
            var badgeEl = document.getElementById(item[1]);
            if (badgeEl) {
                badgeEl.textContent = sep + item[2];
                if (colorEl) badgeEl.style.background = colorEl.value;
            }
        });
    }
    if (prefixInput) prefixInput.addEventListener('input', updatePreview);
    pairs.forEach(function (item) {
        var colorEl = document.getElementById(item[0]);
        if (colorEl) colorEl.addEventListener('input', updatePreview);
    });
})();
</script>
