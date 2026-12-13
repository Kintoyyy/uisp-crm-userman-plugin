<?php
// SPDX-License-Identifier: GPL-2.0-only
$statusLabels = [
    0 => ['Prepared', 'neutral'],
    1 => ['Active', 'success'],
    2 => ['Ended', 'neutral'],
    3 => ['Suspended', 'warn'],
    4 => ['Blocked', 'warn'],
    5 => ['Obsolete', 'neutral'],
    6 => ['Deferred', 'neutral'],
    7 => ['Quoted', 'neutral'],
    8 => ['Paused', 'warn'],
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>MikroTik User Manager</title>
<style>
:root {
    color-scheme: light;
    --bg: #ffffff;
    --row-alt: #fafbfc;
    --border: #ebeef2;
    --input-border: #d4dce4;
    --text: #333840;
    --muted: #8a94a6;
    --blue: #00a0df;
    --blue-hover: #0086bc;
    --green: #18b270;
    --amber: #f39c12;
    --red: #e05246;
    --gray: #b8c4d0;
}
* { box-sizing: border-box; }
body {
    margin: 0;
    padding: 16px 20px;
    background: var(--bg);
    color: var(--text);
    font: 13px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    -webkit-font-smoothing: antialiased;
}

/* UISP Card Header */
.crm-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
}
.crm-title {
    margin: 0;
    font-size: 13px;
    font-weight: 700;
    letter-spacing: .02em;
    text-transform: uppercase;
    color: #3a404a;
}
.crm-head-actions {
    display: flex;
    align-items: center;
    gap: 14px;
}
.crm-link {
    background: none;
    border: 0;
    padding: 0;
    color: var(--blue);
    font: 11px/1.2 inherit;
    font-weight: 600;
    letter-spacing: .04em;
    text-transform: uppercase;
    text-decoration: none;
    cursor: pointer;
}
.crm-link:hover { color: var(--blue-hover); text-decoration: underline; }

/* Notices */
.crm-notice {
    margin-bottom: 12px;
    padding: 8px 12px;
    border-radius: 3px;
    font-size: 12px;
    background: #eefaf4;
    color: #137a4e;
    border-left: 3px solid var(--green);
}
.crm-notice.warn {
    background: #fff8eb;
    color: #9a5b00;
    border-left-color: var(--amber);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.crm-notice.error {
    background: #fdf1f0;
    color: #b83227;
    border-left-color: var(--red);
}

/* Status dot (like UISP Services card) */
.dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    flex: 0 0 auto;
}
.dot.success { background: var(--green); }
.dot.warn { background: var(--amber); }
.dot.danger { background: var(--red); }
.dot.neutral { background: transparent; border: 1.5px solid var(--gray); }

/* UISP Key-Value List (like BILLING SETTINGS) */
.kv-list {
    display: grid;
    grid-template-columns: 165px 1fr;
    row-gap: 8px;
    column-gap: 16px;
    padding: 2px 0 8px;
}
.kv-k {
    color: var(--muted);
    font-size: 13px;
}
.kv-v {
    color: var(--text);
    font-size: 13px;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}

/* UISP Clean Borderless Table (like LOGS / SERVICES) */
.crm-table {
    width: 100%;
    border-collapse: collapse;
    margin-top: 2px;
}
.crm-table th {
    padding: 0 8px 8px 0;
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: var(--muted);
    text-align: left;
    border-bottom: 1px solid var(--border);
}
.crm-table td {
    padding: 10px 8px 10px 0;
    border-bottom: 1px solid var(--border);
    vertical-align: middle;
}
.crm-table tbody tr:last-child td { border-bottom: 0; }
.crm-table tbody tr:hover { background: var(--row-alt); }
.crm-table td:last-child, .crm-table th:last-child { padding-right: 0; text-align: right; }

.primary-text { font-weight: 500; color: var(--text); }
.sub-text { font-size: 12px; color: var(--muted); margin-top: 1px; }
.mono { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: 12.5px; }
.status-inline { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; }
.nowrap { white-space: nowrap; }

/* UISP-style Account List (matches native SERVICES card in half-width column) */
.acct-list { border-top: 1px solid var(--border); }
.acct-item {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 4px;
    border-bottom: 1px solid var(--border);
    transition: background .12s ease;
}
.acct-item:last-child { border-bottom: 0; }
.acct-item:hover { background: var(--row-alt); }
.acct-left {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    min-width: 0;
    flex: 1;
}
.acct-left > .dot { margin-top: 6px; }
.acct-body { min-width: 0; flex: 1; }
.acct-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 8px;
    line-height: 1.35;
}
.acct-user {
    font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
    font-size: 13.5px;
    font-weight: 600;
    color: var(--text);
}
.acct-service {
    font-size: 12.5px;
    font-weight: 500;
    color: #556070;
}
.acct-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 10px;
    margin-top: 4px;
    font-size: 12px;
    color: var(--muted);
}
.acct-meta-item {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    white-space: nowrap;
}
.acct-actions {
    display: flex;
    align-items: center;
    gap: 12px;
    flex: 0 0 auto;
    padding-top: 2px;
}
.tag {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 1px 7px;
    border-radius: 3px;
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
}
.tag.success { background: #e8f7ef; color: #127c4d; }
.tag.warn { background: #fff6e5; color: #9e5f00; }
.tag.danger { background: #fdeeee; color: #c4362b; }
.tag.neutral { background: #eef2f6; color: #5b6778; }
.tag.info { background: #e8f6fc; color: #007fb3; }

.empty-state {
    padding: 28px 12px;
    text-align: center;
    color: var(--muted);
    font-size: 12.5px;
}

/* UISP-style Modal */
.modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(30, 41, 59, 0.42);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 16px;
    z-index: 100;
}
.modal-backdrop.open { display: flex; }
.modal {
    width: 100%;
    max-width: 440px;
    background: #ffffff;
    border-radius: 4px;
    box-shadow: 0 12px 32px rgba(15, 23, 42, 0.22);
    overflow: hidden;
}
.modal-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 18px;
    border-bottom: 1px solid var(--border);
}
.modal-title {
    margin: 0;
    font-size: 13px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .03em;
    color: #3a404a;
}
.modal-close {
    background: none;
    border: 0;
    font-size: 18px;
    line-height: 1;
    color: var(--muted);
    cursor: pointer;
    padding: 2px 4px;
}
.modal-close:hover { color: var(--text); }
.modal-body { padding: 16px 18px; }
.field { margin-bottom: 12px; }
.field:last-child { margin-bottom: 0; }
.field label {
    display: block;
    font-size: 12px;
    color: var(--muted);
    margin-bottom: 5px;
}
.input {
    width: 100%;
    height: 34px;
    padding: 6px 10px;
    border: 1px solid var(--input-border);
    border-radius: 3px;
    background: #ffffff;
    color: var(--text);
    font: 13px/1.3 inherit;
}
.input:focus { border-color: var(--blue); outline: none; }
.pw-row { display: flex; gap: 8px; align-items: center; }
.pw-row .input { flex: 1; }
.check-row {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    font-size: 12.5px;
    color: var(--text);
    margin-top: 4px;
    cursor: pointer;
}
input[type=checkbox] { accent-color: var(--blue); }
.modal-foot {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
    padding: 12px 18px;
    background: var(--row-alt);
    border-top: 1px solid var(--border);
}
.btn-primary {
    border: 0;
    border-radius: 3px;
    padding: 7px 16px;
    background: var(--blue);
    color: #ffffff;
    font: 11.5px/1.2 inherit;
    font-weight: 600;
    letter-spacing: .04em;
    text-transform: uppercase;
    cursor: pointer;
}
.btn-primary:hover { background: var(--blue-hover); }
.btn-cancel {
    background: none;
    border: 0;
    padding: 7px 8px;
    color: var(--muted);
    font: 11.5px/1.2 inherit;
    font-weight: 600;
    letter-spacing: .04em;
    text-transform: uppercase;
    cursor: pointer;
}
.btn-cancel:hover { color: var(--text); }
</style>
</head>
<body>

<div class="crm-head">
    <h2 class="crm-title"><?= $widgetMode === 'service' ? 'PPPoE &amp; RADIUS' : 'PPPoE Accounts' ?></h2>
    <div class="crm-head-actions">
        <?php if ($canEditServiceCreds && $widgetServices): ?>
            <?php if ($widgetMode === 'service'): ?>
                <button type="button" class="crm-link" id="open-service-modal">Edit</button>
                <button type="button" class="crm-link" id="open-override-modal">Override</button>
            <?php else: ?>
                <button type="button" class="crm-link" id="open-add-modal">+ Add PPPoE</button>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($canManagePlugins && $routers): ?>
            <form method="post" action="<?= $escape($widgetActionUrl) ?>" style="margin:0;display:inline;">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="action" value="widget-sync">
                <input type="hidden" name="widgetMode" value="<?= $escape($widgetMode) ?>">
                <input type="hidden" name="clientId" value="<?= $escape($widgetClientId) ?>">
                <input type="hidden" name="serviceId" value="<?= $escape($widgetServiceId) ?>">
                <button type="submit" class="crm-link"><?= !empty($settings['dryRun']) ? 'Dry-Run Sync' : 'Sync Now' ?></button>
            </form>
        <?php endif; ?>
        <a class="crm-link" href="public.php?tab=overview" target="_blank" rel="noopener">Manager</a>
    </div>
</div>

<?php if ($notice !== ''): ?>
    <div class="crm-notice"><?= $escape($notice) ?></div>
<?php endif; ?>
<?php if (!empty($widgetDiagReasons)): ?>
    <div class="crm-notice error">
        <strong>Sync issue details:</strong>
        <?php foreach ($widgetDiagReasons as $dr): ?>
            <div style="margin-top:2px;">• <?= $escape($dr) ?></div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if ($widgetError !== ''): ?>
    <div class="crm-notice error"><?= $escape($widgetError) ?></div>
<?php elseif (!$widgetServices): ?>
    <div class="empty-state">No services found for this client.</div>
<?php elseif ($widgetMode === 'service'): ?>
    <?php
    $svc = $widgetServices[0];
    $st = $statusLabels[$svc['status']] ?? ['Status ' . $svc['status'], 'neutral'];
    $needsCreds = in_array($svc['status'], [1, 3, 4, 8], true) && ($svc['username'] === '' || !$svc['hasPassword']);
    ?>
    <?php if ($needsCreds && $canEditServiceCreds): ?>
        <div class="crm-notice warn">
            <span>PPPoE credentials are required for this service to sync to RADIUS.</span>
            <button type="button" class="crm-link" id="warn-open-modal">Configure now</button>
        </div>
    <?php endif; ?>
    <div class="kv-list">
        <div class="kv-k">PPPoE username</div>
        <div class="kv-v">
            <span class="mono primary-text"><?= $svc['username'] !== '' ? $escape($svc['username']) : '—' ?></span>
        </div>
        <div class="kv-k">PPPoE password</div>
        <div class="kv-v">
            <?php if ($svc['hasPassword']): ?>
                <span class="mono" id="svc-pw-display" data-pw="<?= $escape($svc['password']) ?>">••••••••</span>
                <button type="button" class="crm-link" id="svc-pw-reveal">Show</button>
            <?php else: ?>
                <span class="sub-text">Not set</span>
            <?php endif; ?>
        </div>
        <div class="kv-k">Service status</div>
        <div class="kv-v">
            <span class="status-inline"><span class="dot <?= $st[1] ?>"></span><?= $escape($st[0]) ?></span>
        </div>
        <div class="kv-k">Overdue / Grace</div>
        <div class="kv-v">
            <?php
            $ov = $svc['override'] ?? null;
            $od = (int) ($svc['overdueDays'] ?? 0);
            $gd = (int) ($svc['graceDays'] ?? 5);
            if (is_array($ov)):
                $ovUntil = !empty($ov['until']) ? (' until ' . date('d M Y', strtotime((string) $ov['until']))) : ' (indefinite)';
                $ovLabel = ($ov['mode'] === 'force_active')
                    ? ('Override: Keep Active' . $ovUntil)
                    : 'Override: Force Expired';
                $ovDot = ($ov['mode'] === 'force_active') ? 'success' : 'danger';
            ?>
                <span class="status-inline">
                    <span class="dot <?= $ovDot ?>"></span>
                    <span class="primary-text"><?= $escape($ovLabel) ?></span>
                    <?php if (!empty($ov['reason'])): ?><span class="sub-text">· <?= $escape($ov['reason']) ?></span><?php endif; ?>
                </span>
            <?php elseif (!empty($svc['inGrace'])): ?>
                <span class="status-inline">
                    <span class="dot warn"></span>
                    <span class="primary-text">Overdue <?= $od ?>d</span>
                    <span class="sub-text">· Grace active (<?= max(0, $gd - $od) ?>d left before <?= $escape($settings['suspendedGroup'] ?? 'expired') ?>)</span>
                </span>
            <?php elseif ($od > 0 && $gd > 0 && $od >= $gd): ?>
                <span class="status-inline">
                    <span class="dot danger"></span>
                    <span class="primary-text">Overdue <?= $od ?>d</span>
                    <span class="sub-text">· ≥ <?= $gd ?>d threshold (<?= $escape($settings['suspendedGroup'] ?? 'expired') ?>)</span>
                </span>
            <?php elseif ($od > 0): ?>
                <span class="status-inline">
                    <span class="dot warn"></span>
                    <span>Overdue <?= $od ?>d</span>
                    <?php if ($gd > 0): ?><span class="sub-text">· <?= max(0, $gd - $od) ?>d before <?= $escape($settings['suspendedGroup'] ?? 'expired') ?></span><?php endif; ?>
                </span>
            <?php else: ?>
                <span class="status-inline"><span class="dot success"></span><span class="sub-text">Current (no overdue invoices · <?= $gd ?>d grace)</span></span>
            <?php endif; ?>
        </div>
        <?php
        $svcOnlineTotal = 0;
        $svcCheckedAny = false;
        $svcFirstIp = '';
        $svcFirstUptime = '';
        foreach ($svc['routers'] as $rs) {
            if (!empty($rs['sessionChecked'])) $svcCheckedAny = true;
            if (!empty($rs['sessionCount'])) {
                $svcOnlineTotal += (int) $rs['sessionCount'];
                if ($svcFirstIp === '' && !empty($rs['sessionIp'])) $svcFirstIp = (string) $rs['sessionIp'];
                if ($svcFirstUptime === '' && !empty($rs['sessionUptime'])) $svcFirstUptime = (string) $rs['sessionUptime'];
            }
        }
        ?>
        <div class="kv-k">Session status</div>
        <div class="kv-v">
            <?php if ($svcOnlineTotal > 0): ?>
                <span class="status-inline">
                    <span class="dot success"></span>
                    <span class="primary-text"><?= $svcOnlineTotal > 1 ? ($svcOnlineTotal . ' active sessions') : 'Online' ?></span>
                    <?php if ($svcFirstIp !== ''): ?><span class="sub-text mono">· <?= $escape($svcFirstIp) ?></span><?php endif; ?>
                    <?php if ($svcFirstUptime !== ''): ?><span class="sub-text">· <?= $escape($svcFirstUptime) ?></span><?php endif; ?>
                </span>
            <?php elseif ($svcCheckedAny): ?>
                <span class="status-inline"><span class="dot neutral"></span><span class="sub-text">Offline (no active session)</span></span>
            <?php else: ?>
                <span class="sub-text">—</span>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($svc['routers']): ?>
        <table class="crm-table" style="margin-top:8px;">
            <thead>
                <tr>
                    <th>RADIUS Router</th>
                    <th>Group</th>
                    <th>Active Session</th>
                    <th>Sync Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($svc['routers'] as $rs): ?>
                    <tr>
                        <td class="nowrap">
                            <div class="primary-text"><?= $escape($rs['routerName']) ?></div>
                            <div class="sub-text mono"><?= $escape($rs['host']) ?></div>
                        </td>
                        <td><span class="primary-text"><?= $escape($rs['group']) ?></span></td>
                        <td>
                            <?php if (!empty($rs['sessionCount'])): ?>
                                <span class="status-inline">
                                    <span class="dot success"></span>
                                    <span class="primary-text"><?= $rs['sessionCount'] > 1 ? ((int) $rs['sessionCount'] . ' active') : 'Online' ?></span>
                                </span>
                                <div class="sub-text mono">
                                    <?= $escape($rs['sessionIp'] !== '' ? $rs['sessionIp'] : 'Active session') ?><?= $rs['sessionUptime'] !== '' ? ' · ' . $escape($rs['sessionUptime']) : '' ?>
                                </div>
                                <?php if ($rs['sessionDown'] !== '' || $rs['sessionUp'] !== ''): ?>
                                    <div class="sub-text mono"><?= $escape($rs['sessionDown']) ?> ↓ / <?= $escape($rs['sessionUp']) ?> ↑</div>
                                <?php endif; ?>
                            <?php elseif (!empty($rs['sessionChecked'])): ?>
                                <span class="status-inline"><span class="dot neutral"></span><span class="sub-text">Offline</span></span>
                            <?php else: ?>
                                <span class="sub-text">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="status-inline"><span class="dot <?= $rs['pill'] ?>"></span><?= $escape($rs['label']) ?></span>
                            <div class="sub-text"><?= $escape($rs['note']) ?></div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <div class="empty-state">No enabled MikroTik routers configured.</div>
    <?php endif; ?>

    <?php if ($canEditServiceCreds): ?>
        <div class="modal-backdrop" id="cred-modal" role="dialog" aria-modal="true">
            <div class="modal">
                <div class="modal-head">
                    <h3 class="modal-title"><?= $svc['username'] !== '' ? 'Edit PPPoE Account' : 'Add PPPoE Account' ?></h3>
                    <button type="button" class="modal-close" data-close-modal>&times;</button>
                </div>
                <form method="post" action="<?= $escape($widgetActionUrl) ?>">
                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                    <input type="hidden" name="action" value="widget-save-creds">
                    <input type="hidden" name="widgetMode" value="service">
                    <input type="hidden" name="serviceId" value="<?= $escape($svc['id']) ?>">
                    <div class="modal-body">
                        <div class="field">
                            <label>PPPoE username</label>
                            <div class="pw-row">
                                <input class="input mono" id="modal-user" name="pppoeUsername" required value="<?= $escape($svc['username']) ?>" placeholder="Enter username">
                                <?php if ($routers): ?><button type="button" class="crm-link" id="modal-um-check">Check / Pull</button><?php endif; ?>
                            </div>
                            <div class="sub-text" id="modal-um-status" style="margin-top:4px;"></div>
                        </div>
                        <div class="field">
                            <label>PPPoE password</label>
                            <div class="pw-row">
                                <input class="input mono" id="modal-pw" type="password" name="pppoePassword" value="<?= $escape($svc['password']) ?>" placeholder="Leave blank to pull if user exists">
                                <button type="button" class="crm-link" id="modal-pw-toggle">Show</button>
                            </div>
                        </div>
                        <label class="check-row">
                            <input type="checkbox" name="syncAfterSave" value="1" checked>
                            Sync to RADIUS immediately
                        </label>
                    </div>
                    <div class="modal-foot">
                        <button type="button" class="btn-cancel" data-close-modal>Cancel</button>
                        <button type="submit" class="btn-primary">Save</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
        (function () {
            var modal = document.getElementById('cred-modal');
            var openBtn = document.getElementById('open-service-modal');
            var userIn = document.getElementById('modal-user');
            var pw = document.getElementById('modal-pw');
            var pwToggle = document.getElementById('modal-pw-toggle');
            var umCheck = document.getElementById('modal-um-check');
            var umStatus = document.getElementById('modal-um-status');
            var svcReveal = document.getElementById('svc-pw-reveal');
            var svcDisplay = document.getElementById('svc-pw-display');

            if (svcReveal && svcDisplay) svcReveal.addEventListener('click', function () {
                var hidden = svcDisplay.textContent === '••••••••';
                svcDisplay.textContent = hidden ? (svcDisplay.getAttribute('data-pw') || '') : '••••••••';
                svcReveal.textContent = hidden ? 'Hide' : 'Show';
            });
            function openModal() {
                if (umStatus) umStatus.textContent = '';
                if (modal) modal.classList.add('open');
                if (userIn) userIn.focus();
            }
            function closeModal() { if (modal) modal.classList.remove('open'); }
            if (openBtn) openBtn.addEventListener('click', openModal);
            var warnOpenBtn = document.getElementById('warn-open-modal');
            if (warnOpenBtn) warnOpenBtn.addEventListener('click', openModal);
            <?php if ($needsCreds && $notice === '' && $widgetError === ''): ?>
            openModal();
            <?php endif; ?>
            document.querySelectorAll('[data-close-modal]').forEach(function (el) { el.addEventListener('click', closeModal); });
            if (modal) modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
            if (pwToggle && pw) pwToggle.addEventListener('click', function () {
                var show = pw.type === 'password';
                pw.type = show ? 'text' : 'password';
                pwToggle.textContent = show ? 'Hide' : 'Show';
            });
            if (umCheck && userIn) umCheck.addEventListener('click', async function () {
                var u = userIn.value.trim();
                if (!u) return;
                umCheck.disabled = true;
                if (umStatus) { umStatus.style.color = '#8a94a6'; umStatus.textContent = 'Checking RADIUS…'; }
                try {
                    var body = new URLSearchParams({
                        action: 'widget-lookup-um',
                        csrf: <?= json_encode($csrf) ?>,
                        username: u,
                        serviceId: <?= json_encode($svc['id']) ?>
                    });
                    var res = await fetch(<?= json_encode($widgetActionUrl) ?>, {
                        method: 'POST', credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: body.toString()
                    });
                    var data = await res.json();
                    if (!res.ok) throw new Error(data.error || 'Lookup failed');
                    if (data.duplicate) {
                        umStatus.style.color = '#e05246';
                        umStatus.textContent = 'Already assigned to ' + data.duplicate.serviceName + ' (service #' + data.duplicate.serviceId + ').';
                    } else if (data.found && data.account && data.account.otherBranch) {
                        umStatus.style.color = '#e05246';
                        umStatus.textContent = 'Owned by another UISP branch ("' + data.account.otherBranch + '") on ' + data.account.routerName + ' — choose a different username.';
                    } else if (data.found && data.account) {
                        userIn.value = data.account.name;
                        if (data.account.passwordReadable && data.account.password) {
                            pw.value = data.account.password;
                            umStatus.style.color = '#18b270';
                            umStatus.textContent = 'Found on ' + data.account.routerName + ' (Group: ' + (data.account.group || '—') + ') — password pulled.';
                        } else {
                            umStatus.style.color = '#f39c12';
                            umStatus.textContent = 'Found on ' + data.account.routerName + ' (Group: ' + (data.account.group || '—') + '), but password is masked (add sensitive policy or type it).';
                        }
                    } else {
                        umStatus.style.color = '#8a94a6';
                        umStatus.textContent = 'Not on RADIUS yet — will be created on save.';
                    }
                } catch (err) {
                    if (umStatus) { umStatus.style.color = '#e05246'; umStatus.textContent = err.message; }
                } finally {
                    umCheck.disabled = false;
                }
            });
        })();
        </script>
    <?php endif; ?>
<?php else: ?>
    <?php
    $missingCredsServices = [];
    foreach ($widgetServices as $sItem) {
        if (in_array($sItem['status'], [1, 3, 4, 8], true) && ($sItem['username'] === '' || !$sItem['hasPassword'])) {
            $missingCredsServices[] = $sItem;
        }
    }
    ?>
    <?php if ($missingCredsServices && $canEditServiceCreds): ?>
        <div class="crm-notice warn">
            <span><?= count($missingCredsServices) ?> service<?= count($missingCredsServices) === 1 ? ' is' : 's are' ?> missing PPPoE credentials.</span>
            <button type="button" class="crm-link client-open-modal" data-service-id="<?= $escape($missingCredsServices[0]['id']) ?>">Add PPPoE now</button>
        </div>
    <?php endif; ?>
    <div class="acct-list">
        <?php foreach ($widgetServices as $svc): ?>
            <?php
            $st = $statusLabels[$svc['status']] ?? ['Status ' . $svc['status'], 'neutral'];
            $rowOv = $svc['override'] ?? null;
            $rowOd = (int) ($svc['overdueDays'] ?? 0);
            $rowGd = (int) ($svc['graceDays'] ?? 5);
            // Primary dot reflects overall health (router sync worst state or service status)
            $mainDot = $st[1];
            foreach ($svc['routers'] as $rsCheck) {
                if ($rsCheck['pill'] === 'danger') { $mainDot = 'danger'; break; }
                if ($rsCheck['pill'] === 'warn' && $mainDot !== 'danger') { $mainDot = 'warn'; }
            }
            ?>
            <div class="acct-item">
                <div class="acct-left">
                    <span class="dot <?= $mainDot ?>"></span>
                    <div class="acct-body">
                        <div class="acct-top">
                            <?php if ($svc['username'] !== ''): ?>
                                <span class="acct-user"><?= $escape($svc['username']) ?></span>
                            <?php else: ?>
                                <span class="tag warn">No PPPoE account</span>
                            <?php endif; ?>
                            <span class="acct-service"><?= $escape($svc['name']) ?></span>
                            <span class="tag <?= $st[1] ?>"><?= $escape($st[0]) ?></span>
                            <?php if (is_array($rowOv)): ?>
                                <span class="tag <?= $rowOv['mode'] === 'force_active' ? 'info' : 'danger' ?>">
                                    <?= $rowOv['mode'] === 'force_active' ? 'Override: Keep Active' : 'Override: Expired' ?>
                                </span>
                            <?php elseif (!empty($svc['inGrace'])): ?>
                                <span class="tag warn">Grace: <?= max(0, $rowGd - $rowOd) ?>d left</span>
                            <?php elseif ($rowOd > 0): ?>
                                <span class="tag <?= ($rowGd > 0 && $rowOd >= $rowGd) ? 'danger' : 'warn' ?>">
                                    Overdue <?= $rowOd ?>d
                                </span>
                            <?php endif; ?>
                        </div>

                        <?php if (!$svc['routers']): ?>
                            <div class="acct-meta"><span>No enabled MikroTik routers</span></div>
                        <?php else: ?>
                            <?php foreach ($svc['routers'] as $rs): ?>
                                <div class="acct-meta">
                                    <span class="acct-meta-item">
                                        <strong style="color:var(--text);font-weight:500;"><?= $escape($rs['routerName']) ?></strong>
                                        <span>· <?= $escape($rs['group']) ?></span>
                                    </span>
                                    <span class="tag <?= $rs['pill'] ?>"><?= $escape($rs['label']) ?></span>
                                    <?php if (!empty($rs['sessionCount'])): ?>
                                        <span class="acct-meta-item" style="color:#127c4d;font-weight:500;">
                                            <span class="dot success"></span>
                                            <?= $rs['sessionCount'] > 1 ? ((int) $rs['sessionCount'] . ' online') : 'Online' ?>
                                            <?php if ($rs['sessionIp'] !== ''): ?><span class="mono" style="color:var(--muted);font-weight:400;">(<?= $escape($rs['sessionIp']) ?>)</span><?php endif; ?>
                                        </span>
                                    <?php elseif (!empty($rs['sessionChecked'])): ?>
                                        <span class="acct-meta-item">
                                            <span class="dot neutral"></span>Offline
                                        </span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($canEditServiceCreds): ?>
                    <div class="acct-actions">
                        <button
                            type="button"
                            class="crm-link client-open-modal"
                            data-service-id="<?= $escape($svc['id']) ?>"
                            data-username="<?= $escape($svc['username']) ?>"
                            data-password="<?= $escape($svc['password']) ?>"
                        ><?= $svc['username'] !== '' ? 'Edit' : 'Add' ?></button>
                        <button
                            type="button"
                            class="crm-link client-open-override"
                            data-service-id="<?= $escape($svc['id']) ?>"
                            data-service-name="<?= $escape($svc['name']) ?>"
                            data-override-mode="<?= $escape(is_array($rowOv) ? ($rowOv['mode'] ?? 'auto') : 'auto') ?>"
                            data-override-reason="<?= $escape(is_array($rowOv) ? ($rowOv['reason'] ?? '') : '') ?>"
                        >Override</button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($canEditServiceCreds): ?>
        <div class="modal-backdrop" id="cred-modal" role="dialog" aria-modal="true">
            <div class="modal">
                <div class="modal-head">
                    <h3 class="modal-title" id="modal-heading">Add PPPoE Account</h3>
                    <button type="button" class="modal-close" data-close-modal>&times;</button>
                </div>
                <form method="post" action="<?= $escape($widgetActionUrl) ?>">
                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                    <input type="hidden" name="action" value="widget-save-creds">
                    <input type="hidden" name="widgetMode" value="client">
                    <input type="hidden" name="clientId" value="<?= $escape($widgetClientId) ?>">
                    <div class="modal-body">
                        <div class="field">
                            <label>Connected service</label>
                            <select class="input" name="serviceId" id="modal-svc" required>
                                <?php foreach ($widgetServices as $svc): ?>
                                    <?php $st = $statusLabels[$svc['status']] ?? ['Status ' . $svc['status'], 'neutral']; ?>
                                    <option
                                        value="<?= $escape($svc['id']) ?>"
                                        data-username="<?= $escape($svc['username']) ?>"
                                        data-password="<?= $escape($svc['password']) ?>"
                                    >
                                        <?= $escape($svc['name']) ?> (<?= $escape($st[0]) ?>)<?= $svc['username'] !== '' ? ' · ' . $escape($svc['username']) : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>PPPoE username</label>
                            <div class="pw-row">
                                <input class="input mono" id="modal-user" name="pppoeUsername" required placeholder="Enter username">
                                <?php if ($routers): ?><button type="button" class="crm-link" id="modal-um-check">Check / Pull</button><?php endif; ?>
                            </div>
                            <div class="sub-text" id="modal-um-status" style="margin-top:4px;"></div>
                        </div>
                        <div class="field">
                            <label>PPPoE password</label>
                            <div class="pw-row">
                                <input class="input mono" id="modal-pw" type="password" name="pppoePassword" placeholder="Leave blank to pull if user exists">
                                <button type="button" class="crm-link" id="modal-pw-toggle">Show</button>
                            </div>
                        </div>
                        <label class="check-row">
                            <input type="checkbox" name="syncAfterSave" value="1" checked>
                            Sync to RADIUS immediately
                        </label>
                    </div>
                    <div class="modal-foot">
                        <button type="button" class="btn-cancel" data-close-modal>Cancel</button>
                        <button type="submit" class="btn-primary">Save</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
        (function () {
            var modal = document.getElementById('cred-modal');
            var heading = document.getElementById('modal-heading');
            var svcSelect = document.getElementById('modal-svc');
            var userInput = document.getElementById('modal-user');
            var pwInput = document.getElementById('modal-pw');
            var pwToggle = document.getElementById('modal-pw-toggle');
            var umCheck = document.getElementById('modal-um-check');
            var umStatus = document.getElementById('modal-um-status');
            var addBtn = document.getElementById('open-add-modal');

            function syncFieldsFromSelect() {
                if (!svcSelect) return;
                var opt = svcSelect.options[svcSelect.selectedIndex];
                if (!opt) return;
                var u = opt.getAttribute('data-username') || '';
                var p = opt.getAttribute('data-password') || '';
                if (userInput) userInput.value = u;
                if (pwInput) {
                    pwInput.value = p;
                    pwInput.type = 'password';
                    if (pwToggle) pwToggle.textContent = 'Show';
                }
                if (umStatus) umStatus.textContent = '';
                if (heading) heading.textContent = u ? 'Edit PPPoE Account' : 'Add PPPoE Account';
            }

            function openModal(serviceId) {
                if (svcSelect && serviceId) {
                    svcSelect.value = serviceId;
                } else if (svcSelect) {
                    // Default to first service without PPPoE if available
                    for (var i = 0; i < svcSelect.options.length; i++) {
                        if (!svcSelect.options[i].getAttribute('data-username')) {
                            svcSelect.selectedIndex = i;
                            break;
                        }
                    }
                }
                syncFieldsFromSelect();
                if (modal) modal.classList.add('open');
                if (userInput) userInput.focus();
            }

            function closeModal() {
                if (modal) modal.classList.remove('open');
            }

            if (svcSelect) svcSelect.addEventListener('change', syncFieldsFromSelect);
            if (addBtn) addBtn.addEventListener('click', function () { openModal(''); });
            document.querySelectorAll('.client-open-modal').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    openModal(btn.getAttribute('data-service-id') || '');
                });
            });
            document.querySelectorAll('[data-close-modal]').forEach(function (el) { el.addEventListener('click', closeModal); });
            if (modal) modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
            if (pwToggle && pwInput) pwToggle.addEventListener('click', function () {
                var show = pwInput.type === 'password';
                pwInput.type = show ? 'text' : 'password';
                pwToggle.textContent = show ? 'Hide' : 'Show';
            });
            if (umCheck && userInput) umCheck.addEventListener('click', async function () {
                var u = userInput.value.trim();
                if (!u) return;
                umCheck.disabled = true;
                if (umStatus) { umStatus.style.color = '#8a94a6'; umStatus.textContent = 'Checking RADIUS…'; }
                try {
                    var body = new URLSearchParams({
                        action: 'widget-lookup-um',
                        csrf: <?= json_encode($csrf) ?>,
                        username: u,
                        serviceId: svcSelect ? svcSelect.value : ''
                    });
                    var res = await fetch(<?= json_encode($widgetActionUrl) ?>, {
                        method: 'POST', credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: body.toString()
                    });
                    var data = await res.json();
                    if (!res.ok) throw new Error(data.error || 'Lookup failed');
                    if (data.duplicate) {
                        umStatus.style.color = '#e05246';
                        umStatus.textContent = 'Already assigned to ' + data.duplicate.serviceName + ' (service #' + data.duplicate.serviceId + ').';
                    } else if (data.found && data.account && data.account.otherBranch) {
                        umStatus.style.color = '#e05246';
                        umStatus.textContent = 'Owned by another UISP branch ("' + data.account.otherBranch + '") on ' + data.account.routerName + ' — choose a different username.';
                    } else if (data.found && data.account) {
                        userInput.value = data.account.name;
                        if (data.account.passwordReadable && data.account.password) {
                            pwInput.value = data.account.password;
                            umStatus.style.color = '#18b270';
                            umStatus.textContent = 'Found on ' + data.account.routerName + ' (Group: ' + (data.account.group || '—') + ') — password pulled.';
                        } else {
                            umStatus.style.color = '#f39c12';
                            umStatus.textContent = 'Found on ' + data.account.routerName + ' (Group: ' + (data.account.group || '—') + '), but password is masked (add sensitive policy or type it).';
                        }
                    } else {
                        umStatus.style.color = '#8a94a6';
                        umStatus.textContent = 'Not on RADIUS yet — will be created on save.';
                    }
                } catch (err) {
                    if (umStatus) { umStatus.style.color = '#e05246'; umStatus.textContent = err.message; }
                } finally {
                    umCheck.disabled = false;
                }
            });
        })();
        </script>
    <?php endif; ?>
<?php endif; ?>

<?php if ($canEditServiceCreds && $widgetServices): ?>
<?php
$defaultOverrideSvc = $widgetServices[0];
$defaultOvMode = is_array($defaultOverrideSvc['override'] ?? null) ? (string) ($defaultOverrideSvc['override']['mode'] ?? 'auto') : 'auto';
$defaultOvReason = is_array($defaultOverrideSvc['override'] ?? null) ? (string) ($defaultOverrideSvc['override']['reason'] ?? '') : '';
?>
<div class="modal-backdrop" id="override-modal" role="dialog" aria-modal="true">
    <div class="modal">
        <div class="modal-head">
            <h3 class="modal-title" id="ov-modal-title">Lifecycle Override</h3>
            <button type="button" class="modal-close" data-close-override>&times;</button>
        </div>
        <form method="post" action="<?= $escape($widgetActionUrl) ?>">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="action" value="widget-save-override">
            <input type="hidden" name="widgetMode" value="<?= $escape($widgetMode) ?>">
            <input type="hidden" name="clientId" value="<?= $escape($widgetClientId) ?>">
            <input type="hidden" name="serviceId" id="ov-service-id" value="<?= $escape($defaultOverrideSvc['id']) ?>">
            <div class="modal-body">
                <div class="field">
                    <label>Override action</label>
                    <select class="input" name="overrideMode" id="ov-mode">
                        <option value="auto" <?= $defaultOvMode === 'auto' ? 'selected' : '' ?>>Automatic (overdue ≥ <?= (int) ($settings['suspendedGraceDays'] ?? 5) ?>d → <?= $escape($settings['suspendedGroup'] ?? 'expired') ?>)</option>
                        <option value="force_active" <?= $defaultOvMode === 'force_active' ? 'selected' : '' ?>>Keep Active (bypass <?= $escape($settings['suspendedGroup'] ?? 'expired') ?>)</option>
                        <option value="force_expired" <?= $defaultOvMode === 'force_expired' ? 'selected' : '' ?>>Force <?= $escape($settings['suspendedGroup'] ?? 'expired') ?> now (ignore grace period)</option>
                    </select>
                </div>
                <div class="field" id="ov-days-field">
                    <label>Keep Active duration</label>
                    <select class="input" name="overrideDays" id="ov-days">
                        <option value="3">3 days</option>
                        <option value="7" selected>7 days</option>
                        <option value="14">14 days</option>
                        <option value="30">30 days</option>
                        <option value="0">Indefinite (until manually cleared)</option>
                    </select>
                </div>
                <div class="field">
                    <label>Reason / note (optional)</label>
                    <input class="input" name="overrideReason" id="ov-reason" maxlength="160" value="<?= $escape($defaultOvReason) ?>" placeholder="e.g. Promised to pay Friday">
                </div>
                <label class="check-row">
                    <input type="checkbox" name="syncAfterSave" value="1" checked>
                    Sync to RADIUS immediately
                </label>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-cancel" data-close-override>Cancel</button>
                <button type="submit" class="btn-primary">Apply Override</button>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    var ovModal = document.getElementById('override-modal');
    var ovTitle = document.getElementById('ov-modal-title');
    var ovSid = document.getElementById('ov-service-id');
    var ovMode = document.getElementById('ov-mode');
    var ovDaysField = document.getElementById('ov-days-field');
    var ovReason = document.getElementById('ov-reason');

    function updateDaysVisibility() {
        if (ovDaysField && ovMode) {
            ovDaysField.style.display = ovMode.value === 'force_active' ? '' : 'none';
        }
    }
    function openOverride(sid, name, mode, reason) {
        if (ovSid && sid) ovSid.value = sid;
        if (ovTitle) ovTitle.textContent = name ? ('Override — ' + name) : 'Lifecycle Override';
        if (ovMode && mode) ovMode.value = mode;
        if (ovReason) ovReason.value = reason || '';
        updateDaysVisibility();
        if (ovModal) ovModal.classList.add('open');
    }
    function closeOverride() { if (ovModal) ovModal.classList.remove('open'); }

    var svcOvBtn = document.getElementById('open-override-modal');
    if (svcOvBtn) svcOvBtn.addEventListener('click', function () {
        openOverride(<?= json_encode((string) $defaultOverrideSvc['id']) ?>, <?= json_encode((string) $defaultOverrideSvc['name']) ?>, <?= json_encode($defaultOvMode) ?>, <?= json_encode($defaultOvReason) ?>);
    });
    document.querySelectorAll('.client-open-override').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openOverride(
                btn.getAttribute('data-service-id') || '',
                btn.getAttribute('data-service-name') || '',
                btn.getAttribute('data-override-mode') || 'auto',
                btn.getAttribute('data-override-reason') || ''
            );
        });
    });
    if (ovMode) ovMode.addEventListener('change', updateDaysVisibility);
    document.querySelectorAll('[data-close-override]').forEach(function (el) { el.addEventListener('click', closeOverride); });
    if (ovModal) ovModal.addEventListener('click', function (e) { if (e.target === ovModal) closeOverride(); });
    updateDaysVisibility();
})();
</script>
<?php endif; ?>

<?php if ($widgetMode === 'client'): ?>
<script>
(function () {
    var attempts = 0;
    function moveAboveJobs() {
        attempts++;
        try {
            var iframe = window.frameElement;
            var doc = window.parent && window.parent.document;
            if (!iframe || !doc) return false;

            var anchor = null;
            var all = doc.querySelectorAll('a,button,h1,h2,h3,h4,h5,h6,div,span,p');
            for (var i = 0; i < all.length; i++) {
                var t = (all[i].textContent || '').trim().toUpperCase();
                if (all[i].children.length === 0 && (t === 'ADD JOB' || t === 'JOBS')) {
                    anchor = all[i];
                    if (t === 'ADD JOB') break;
                }
            }
            if (!anchor) return false;

            function findCard(node, hints) {
                var cur = node;
                while (cur && cur.parentElement && cur.parentElement !== doc.body) {
                    var parent = cur.parentElement;
                    if (parent.children.length >= 2) {
                        var pText = (parent.textContent || '').toUpperCase();
                        var cText = (cur.textContent || '').toUpperCase();
                        for (var h = 0; h < hints.length; h++) {
                            if (pText.indexOf(hints[h]) !== -1 && cText.indexOf(hints[h]) === -1) {
                                return cur;
                            }
                        }
                    }
                    cur = parent;
                }
                return null;
            }

            var jobsCard = findCard(anchor, ['NEXT INVOICE PREVIEW', 'ACTIVE TICKETS']);
            var widgetCard = findCard(iframe, ['LOGS', 'SERVICES', 'NEXT INVOICE PREVIEW', 'ACTIVE TICKETS']);
            if (!jobsCard || !widgetCard || !jobsCard.parentElement || widgetCard === jobsCard) return false;
            if (widgetCard.parentElement === jobsCard.parentElement && widgetCard.nextElementSibling === jobsCard) return true;

            jobsCard.parentElement.insertBefore(widgetCard, jobsCard);
            return true;
        } catch (e) {
            return true;
        }
    }

    if (!moveAboveJobs()) {
        var timer = setInterval(function () {
            if (moveAboveJobs() || attempts >= 10) clearInterval(timer);
        }, 300);
    }
})();
</script>
<?php endif; ?>
<?php if (!empty($_GET['refreshParent'])): ?>
<script>
(function () {
    setTimeout(function () {
        try {
            if (window.parent && window.parent !== window) {
                window.parent.location.reload();
            }
        } catch (e) {}
    }, 700);
})();
</script>
<?php endif; ?>
</body>
</html>
