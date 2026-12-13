<?php
// SPDX-License-Identifier: GPL-2.0-only
$showForm = $editing !== null || $isNewRouter || !$routers;
$editingProtocol = routerProtocol($editing ?? []);
$setupUsername = trim((string) ($editing['username'] ?? 'uisp-userman')) ?: 'uisp-userman';
$setupUsername = str_replace(['\\', '"'], ['\\\\', '\\"'], $setupUsername);
$setupPort = (int) ($editing['port'] ?? routerDefaultPort($editingProtocol));
$formPassword = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $formPassword = (string) ($_POST['password'] ?? '');
} elseif (empty($editing['id'])) {
    $formPassword = bin2hex(random_bytes(24));
}
$editingAllowedPlans = parseAllowedPlans($editing['allowedPlans'] ?? []);
?>

<div class="card">
    <div class="card-head">
        <h2 class="card-title">Configured Routers</h2>
        <div class="toolbar-group">
            <input class="input" type="search" id="router-search" placeholder="Filter routers by name, host, notes…" style="min-width:220px;">
            <a class="btn primary" href="public.php?tab=routers&new=1">+ Add Router</a>
        </div>
    </div>
    <div class="table-wrap">
        <table id="routers-table">
            <thead>
                <tr>
                    <th>Name &amp; Notes</th>
                    <th>Endpoint &amp; Protocol</th>
                    <th>Sync Policy</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($routers as $router): ?>
                    <?php
                    $rid = (string) ($router['id'] ?? '');
                    $rProto = routerProtocol($router);
                    $allowedPlans = parseAllowedPlans($router['allowedPlans'] ?? []);
                    $searchText = strtolower(trim(($router['name'] ?? '') . ' ' . ($router['host'] ?? '') . ' ' . ($router['notes'] ?? '') . ' ' . routerRole($router, $routers) . ' ' . $rProto . ' ' . routerProtocolLabel($rProto)));
                    ?>
                    <tr data-search="<?= $escape($searchText) ?>">
                        <td>
                            <strong><?= $escape($router['name'] ?? '') ?></strong>
                            <?php if (!empty($router['paused'])): ?><span class="pill warn">Paused</span><?php endif; ?>
                            <?php if (empty($router['enabled'])): ?><span class="pill neutral">Disabled</span><?php endif; ?>
                            <?php if (routerProtocolUsesTls($rProto) && empty($router['verifyTls'])): ?><span class="pill warn">TLS Unverified</span><?php endif; ?>
                            <?php if (!empty($router['notes'])): ?><div class="muted" style="margin-top:2px;"><?= $escape($router['notes']) ?></div><?php endif; ?>
                        </td>
                        <td class="mono">
                            <?= $escape($router['username'] ?? '') ?>@<?= $escape($router['host'] ?? '') ?>:<?= (int) ($router['port'] ?? routerDefaultPort($rProto)) ?>
                            <div style="margin-top:3px;"><span class="pill <?= routerProtocolUsesTls($rProto) ? 'info' : 'neutral' ?>"><?= $escape(routerProtocolLabel($rProto)) ?></span></div>
                        </td>
                        <td>
                            <div><?= $roleLabel($router) ?></div>
                            <div class="muted" style="margin-top:3px;">
                                <?= !empty($router['syncAdd']) ? '+Add ' : '' ?><?= !empty($router['syncUpdate']) ? '~Update ' : '' ?><?= !empty($router['syncRemove']) ? '-Remove' : '' ?>
                                <?php if ($allowedPlans): ?>
                                    · <span class="pill info" title="<?= $escape(implode(', ', $allowedPlans)) ?>"><?= count($allowedPlans) ?> allowed plan<?= count($allowedPlans) === 1 ? '' : 's' ?></span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <?= $statusBadge((string) ($router['lastStatus'] ?? 'not tested')) ?>
                            <?php $hint = strpos((string) ($router['lastStatus'] ?? ''), 'error') === 0 ? routerErrorHint((string) $router['lastStatus'], $router) : ''; ?>
                            <?php if ($hint !== ''): ?>
                                <div class="help" style="margin-top:4px; max-width:420px;">Possible fix: <?= $escape($hint) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($router['lastChecked'])): ?>
                                <div class="muted" style="margin-top:3px;"><?= $escape($router['lastChecked']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="actions">
                            <form class="inline" method="post" action="public.php?tab=routers">
                                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                                <input type="hidden" name="return_tab" value="routers">
                                <input type="hidden" name="id" value="<?= $escape($rid) ?>">
                                <button class="btn sm" name="action" value="test">Test</button>
                            </form>
                            <form class="inline" method="post" action="public.php?tab=routers">
                                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                                <input type="hidden" name="return_tab" value="routers">
                                <input type="hidden" name="id" value="<?= $escape($rid) ?>">
                                <button class="btn sm" name="action" value="pause"><?= empty($router['paused']) ? 'Pause' : 'Resume' ?></button>
                            </form>
                            <form class="inline" method="post" action="public.php?tab=routers">
                                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                                <input type="hidden" name="return_tab" value="routers">
                                <input type="hidden" name="id" value="<?= $escape($rid) ?>">
                                <button class="btn sm primary" name="action" value="push" <?= empty($router['enabled']) || ($router['syncMode'] ?? 'auto') === 'read_only' ? 'disabled' : '' ?>>Push</button>
                            </form>
                            <?php if (routerRole($router, $routers) !== 'mirror'): /* mirrors use the main router's bindings */ ?><a class="btn sm" href="public.php?tab=routers&bindings=<?= rawurlencode($rid) ?>">Bindings</a><?php endif; ?>
                            <a class="btn sm" href="public.php?tab=routers&edit=<?= rawurlencode($rid) ?>">Edit</a>
                            <form class="inline" method="post" action="public.php?tab=routers" onsubmit="return confirm('Remove this router from the plugin? Router-side users will be left unchanged.')">
                                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                                <input type="hidden" name="return_tab" value="routers">
                                <input type="hidden" name="id" value="<?= $escape($rid) ?>">
                                <button class="btn sm danger" name="action" value="delete">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$routers): ?>
                    <tr><td colspan="5" class="muted">No routers configured yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($bindingId !== ''): ?>
    <?php
    $availCount = 0; $missingCount = 0; $filteredCount = 0;
    foreach ($bindingRows as $b) {
        if (!$b['allowed']) $filteredCount++;
        elseif ($b['exists']) $availCount++;
        else $missingCount++;
    }
    ?>
    <div class="card">
        <div class="card-head">
            <div>
                <h2 class="card-title">Service Plan Bindings<?= $bindingRouter ? ' — ' . $escape($bindingRouter['name']) : '' ?></h2>
                <div class="help">Map each CRM service plan to an existing RouterOS User Manager group (defaults to matching the plan name). The plugin never creates groups on a main router; mirrors use these bindings and copy its groups.</div>
            </div>
            <div class="toolbar-group">
                <?php if ($bindingError === ''): ?>
                    <span class="pill success"><?= $availCount ?> Available</span>
                    <span class="pill danger"><?= $missingCount ?> Missing</span>
                    <?php if ($filteredCount > 0): ?><span class="pill neutral"><?= $filteredCount ?> Filtered</span><?php endif; ?>
                <?php endif; ?>
                <a class="btn sm" href="public.php?tab=routers">Close</a>
            </div>
        </div>
        <?php if ($bindingError !== ''): ?>
            <div class="banner error"><span><?= $escape($bindingError) ?></span></div>
        <?php else: ?>
            <form method="post" action="public.php?tab=routers&bindings=<?= rawurlencode($bindingId) ?>">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="action" value="save-bindings">
                <input type="hidden" name="id" value="<?= $escape($bindingId) ?>">
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>CRM Service Plan</th><th>Bound User Manager Group (<?= count($bindingRouterGroups) ?> on router)</th><th>Plan Filter</th><th>Router Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($bindingRows as $binding): ?>
                                <?php
                                $planKey = (string) $binding['plan'];
                                $custom = (string) ($binding['customGroup'] ?? '');
                                $customMissing = $custom !== '' && !in_array($custom, $bindingRouterGroups, true);
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= $escape($planKey) ?></strong>
                                        <?php if ($custom !== ''): ?><span class="pill info" style="margin-left:4px;">Custom</span><?php endif; ?>
                                    </td>
                                    <td>
                                        <select class="select" name="bindings[<?= $escape($planKey) ?>]" style="min-width:240px;max-width:100%;">
                                            <option value="" <?= $custom === '' ? 'selected' : '' ?>>Auto (same name: <?= $escape($planKey) ?>)</option>
                                            <?php if ($customMissing): ?>
                                                <option value="<?= $escape($custom) ?>" selected><?= $escape($custom) ?> (missing on router)</option>
                                            <?php endif; ?>
                                            <?php foreach ($bindingRouterGroups as $gName): ?>
                                                <option value="<?= $escape($gName) ?>" <?= $custom === $gName ? 'selected' : '' ?>><?= $escape($gName) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td><?= $binding['allowed'] ? '<span class="pill info">Allowed</span>' : '<span class="pill neutral">Excluded</span>' ?></td>
                                    <td><?= $binding['exists'] ? '<span class="pill success">Available</span>' : '<span class="pill danger">Missing on router</span>' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$bindingRows): ?>
                                <tr><td colspan="4" class="muted">No eligible CRM service plans found.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($bindingRows): ?>
                    <div style="margin-top:14px;display:flex;align-items:center;gap:10px;">
                        <button class="btn primary" type="submit">Save Bindings</button>
                        <span class="muted">Changes apply on the next sync, push, or dry-run preview.</span>
                    </div>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </div>
<?php elseif ($showForm): ?>
    <div class="card">
        <div class="card-head">
            <h2 class="card-title"><?= $editing && !empty($editing['id']) ? 'Edit Router — ' . $escape($editing['name'] ?? '') : 'Add Router' ?></h2>
            <?php if ($routers): ?><a class="btn sm" href="public.php?tab=routers">Cancel</a><?php endif; ?>
        </div>
        <form id="router-form" method="post" action="public.php?tab=routers">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="action" value="save">
            <?php if ($editing && !empty($editing['id'])): ?>
                <input type="hidden" name="id" value="<?= $escape($editing['id']) ?>">
            <?php endif; ?>

            <div class="section-label">Connection &amp; Credentials</div>
            <div class="grid">
                <div class="field">
                    <label>Router Name</label>
                    <input class="input" name="name" required maxlength="80" placeholder="Core-PPPoE-01" value="<?= $escape($editing['name'] ?? '') ?>">
                </div>
                <div class="field">
                    <label>Protocol</label>
                    <select class="select" name="protocol" id="router-protocol">
                        <?php
                        $protoOptions = [
                            'rest_https' => 'HTTPS REST API (www-ssl · 443)',
                            'rest_http' => 'HTTP REST API (www · 80)',
                            'api' => 'RouterOS Native API (api · 8728)',
                            'api_ssl' => 'RouterOS Native API-SSL (api-ssl · 8729)',
                        ];
                        foreach ($protoOptions as $pval => $plabel): ?>
                            <option value="<?= $escape($pval) ?>" <?= $editingProtocol === $pval ? 'selected' : '' ?>><?= $escape($plabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="help">Choose REST (<code>www-ssl</code> / <code>www</code>) or native RouterOS API (<code>api</code> / <code>api-ssl</code>).</div>
                </div>
                <div class="field">
                    <label>Host / IP</label>
                    <input class="input" name="host" required placeholder="192.0.2.10" value="<?= $escape($editing['host'] ?? '') ?>">
                </div>
                <div class="field">
                    <label>Port</label>
                    <input class="input" name="port" id="router-port" type="number" min="1" max="65535" value="<?= $setupPort ?>">
                    <div class="help" id="port-help">Default: 443 (www-ssl), 80 (www), 8728 (api), 8729 (api-ssl).</div>
                </div>
                <div class="field">
                    <label>API Username</label>
                    <input class="input" name="username" required autocomplete="username" value="<?= $escape($editing['username'] ?? 'uisp-userman') ?>">
                </div>
                <div class="field">
                    <label>API Password <?= ($editing && !empty($editing['id'])) ? '(blank keeps current)' : '' ?></label>
                    <input class="input" id="router-password" type="password" name="password" autocomplete="new-password" value="<?= $escape($formPassword) ?>" <?= ($editing && !empty($editing['id'])) ? '' : 'required' ?>>
                    <div class="toolbar-group" style="margin-top:6px;">
                        <button class="btn sm" type="button" id="generate-password">Generate</button>
                        <button class="btn sm" type="button" id="toggle-password" aria-pressed="false">Show</button>
                    </div>
                </div>
                <div class="field">
                    <label>Notes / Location (optional)</label>
                    <input class="input" name="notes" maxlength="200" placeholder="POP North · Main RADIUS" value="<?= $escape($editing['notes'] ?? '') ?>">
                </div>
            </div>

            <div class="section-label">Sync Policy &amp; Filtering</div>
            <div class="grid">
                <?php
                // New routers default to Mirror once a main router exists.
                $editingRole = (string) ($editing['routerRole'] ?? ($editing !== null ? routerRole($editing, $routers) : (mainRouter($routers) ? 'mirror' : 'main')));
                $mirrorOf = $mainRouterName !== '' && $mainRouterName !== (string) ($editing['name'] ?? '') ? $mainRouterName : 'the main router';
                ?>
                <div class="field">
                    <label>Role</label>
                    <select class="select" name="routerRole">
                        <?php foreach (['main' => 'Main: syncs from CRM', 'mirror' => 'Mirror: copies ' . $mirrorOf, 'read_only' => 'Read-only: never changed'] as $value => $label): ?>
                            <option value="<?= $escape($value) ?>" <?= $editingRole === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="help">A mirror gets exactly the accounts on the main router. If the main router is down, mirrors sync from CRM until it is back.</div>
                </div>
                <div class="field">
                    <label>Allowed CRM Service Plans (optional)</label>
                    <textarea class="textarea" name="allowedPlans" placeholder="Leave blank to sync all internet plans.&#10;Or enter one plan name per line (or comma-separated)."><?= $escape(implode("\n", $editingAllowedPlans)) ?></textarea>
                    <div class="help">Restricts which CRM plans provision onto this router.</div>
                </div>
            </div>

            <div class="checks">
                <label id="verify-tls-label"><input type="checkbox" name="verifyTls" id="router-verify-tls" <?= !isset($editing['verifyTls']) || !empty($editing['verifyTls']) ? 'checked' : '' ?>> Verify TLS certificate</label>
                <label><input type="checkbox" name="enabled" <?= !isset($editing['enabled']) || !empty($editing['enabled']) ? 'checked' : '' ?>> Enabled</label>
                <label><input type="checkbox" name="syncAdd" <?= !isset($editing['syncAdd']) || !empty($editing['syncAdd']) ? 'checked' : '' ?>> Create users</label>
                <label><input type="checkbox" name="syncUpdate" <?= !isset($editing['syncUpdate']) || !empty($editing['syncUpdate']) ? 'checked' : '' ?>> Update users &amp; groups</label>
                <label><input type="checkbox" name="syncRemove" <?= !isset($editing['syncRemove']) || !empty($editing['syncRemove']) ? 'checked' : '' ?>> Remove ended users</label>
            </div>

            <div class="section-label">Router Allowlist &amp; Setup Snippet</div>
            <div class="toolbar-group" style="margin-bottom:8px;">
                <button class="btn sm" type="button" id="detect-source-ip">Detect UISP Source IP/CIDR</button>
                <span id="source-cidr" class="muted">Not detected</span>
            </div>

            <details>
                <summary>Minimal RouterOS v7 API user &amp; service commands</summary>
                <div class="pre-wrap">
                    <button type="button" class="copy-btn" data-copy-target="ros-cmd-main">Copy</button>
                    <pre class="pre"><code id="ros-cmd-main"></code></pre>
                </div>
                <div class="help" style="margin-top:8px;">For backup mirroring, add <code>sensitive</code> on the main router's API group so User Manager passwords can be read:</div>
                <div class="pre-wrap">
                    <button type="button" class="copy-btn" data-copy-target="ros-cmd-mirror">Copy</button>
                    <pre class="pre"><code id="ros-cmd-mirror"></code></pre>
                </div>
            </details>

            <div style="margin-top:16px;display:flex;gap:8px;">
                <button class="btn primary" type="submit">Save Router</button>
                <?php if ($routers): ?><a class="btn" href="public.php?tab=routers">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
<?php endif; ?>

<script>
(function () {
    var search = document.getElementById('router-search');
    if (search) {
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            document.querySelectorAll('#routers-table tbody tr[data-search]').forEach(function (row) {
                row.style.display = !q || row.getAttribute('data-search').indexOf(q) !== -1 ? '' : 'none';
            });
        });
    }

    var form = document.getElementById('router-form');
    if (!form) return;
    var password = document.getElementById('router-password');
    var username = form.querySelector('[name="username"]');
    var protocol = document.getElementById('router-protocol');
    var port = document.getElementById('router-port');
    var host = form.querySelector('[name="host"]');
    var verifyTls = document.getElementById('router-verify-tls');
    var verifyTlsLabel = document.getElementById('verify-tls-label');
    var generate = document.getElementById('generate-password');
    var toggle = document.getElementById('toggle-password');
    var detect = document.getElementById('detect-source-ip');
    var detectedCidr = '<UISP-PLUGIN-IP>/32';
    var defaultPorts = { rest_https: 443, rest_http: 80, api: 8728, api_ssl: 8729 };

    function renderCommands() {
        var proto = protocol ? protocol.value : 'rest_https';
        var u = (username ? username.value : 'uisp-userman').replace(/\\/g, '\\\\').replace(/"/g, '\\"') || 'uisp-userman';
        var p = (password && password.value ? password.value : 'SET_A_STRONG_PASSWORD').replace(/\\/g, '\\\\').replace(/"/g, '\\"');
        var prt = (port && port.value) ? port.value : String(defaultPorts[proto] || 443);
        var isApi = proto === 'api' || proto === 'api_ssl';
        var usesTls = proto === 'rest_https' || proto === 'api_ssl';
        var basePolicy = isApi ? 'read,write,api' : 'read,write,rest-api';
        var denyList = '!ftp,!ssh,!telnet,!winbox,!web,!reboot,!policy,!password,!sniff,!sensitive,!romon' + (isApi ? ',!rest-api' : ',!api');
        var mirrorDeny = '!ftp,!ssh,!telnet,!winbox,!web,!reboot,!policy,!password,!sniff,!romon' + (isApi ? ',!rest-api' : ',!api');
        var svcName = { rest_https: 'www-ssl', rest_http: 'www', api: 'api', api_ssl: 'api-ssl' }[proto] || 'www-ssl';

        var lines = [
            '/user group add name=uisp-userman policy=' + basePolicy + ',' + denyList,
            '/user add name="' + u + '" group=uisp-userman password="' + p + '" address=' + detectedCidr
        ];
        if (usesTls) {
            lines.push('/certificate add name=uisp-api common-name=uisp-api days-valid=3650');
            lines.push('/certificate sign uisp-api');
            lines.push('/ip service set ' + svcName + ' certificate=uisp-api address=' + detectedCidr + ' port=' + prt + ' disabled=no');
        } else {
            lines.push('/ip service set ' + svcName + ' address=' + detectedCidr + ' port=' + prt + ' disabled=no');
        }

        var mainEl = document.getElementById('ros-cmd-main');
        var mirrorEl = document.getElementById('ros-cmd-mirror');
        if (mainEl) mainEl.textContent = lines.join('\n');
        if (mirrorEl) mirrorEl.textContent = '/user group set [find name=uisp-userman] policy=' + basePolicy + ',sensitive,' + mirrorDeny;

        if (verifyTls && verifyTlsLabel) {
            verifyTls.disabled = !usesTls;
            verifyTlsLabel.style.opacity = usesTls ? '1' : '0.5';
        }
    }

    if (protocol) protocol.addEventListener('change', function () {
        var curPort = parseInt(port ? port.value : '0', 10);
        if (port && [443, 80, 8728, 8729, 0].indexOf(curPort) !== -1) {
            port.value = defaultPorts[protocol.value] || 443;
        }
        renderCommands();
    });

    if (generate && password) generate.addEventListener('click', function () {
        var bytes = new Uint8Array(24);
        window.crypto.getRandomValues(bytes);
        password.value = Array.prototype.map.call(bytes, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
        renderCommands();
    });
    if (username) username.addEventListener('input', renderCommands);
    if (password) password.addEventListener('input', renderCommands);
    if (port) port.addEventListener('input', renderCommands);
    if (toggle && password) toggle.addEventListener('click', function () {
        var visible = password.type === 'password';
        password.type = visible ? 'text' : 'password';
        toggle.textContent = visible ? 'Hide' : 'Show';
        toggle.setAttribute('aria-pressed', visible ? 'true' : 'false');
    });
    renderCommands();

    if (detect && host && port) {
        var status = document.getElementById('source-cidr');
        async function detectAddress() {
            if (!host.value.trim()) return;
            detect.disabled = true;
            status.textContent = 'Detecting…';
            var payload = new URLSearchParams({
                action: 'detect-ip',
                csrf: form.querySelector('[name="csrf"]').value,
                protocol: protocol ? protocol.value : 'rest_https',
                host: host.value,
                port: port.value
            });
            try {
                var response = await fetch(window.location.pathname, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: payload.toString()
                });
                var result = await response.json();
                if (!response.ok) throw new Error(result.error || 'Could not detect source address.');
                detectedCidr = result.cidr;
                status.textContent = result.cidr;
                renderCommands();
            } catch (err) {
                status.textContent = err.message;
            } finally {
                detect.disabled = false;
            }
        }
        detect.addEventListener('click', detectAddress);
        host.addEventListener('change', detectAddress);
        port.addEventListener('change', detectAddress);
        if (host.value.trim()) detectAddress();
    }
})();
</script>
