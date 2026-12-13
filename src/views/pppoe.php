<?php
// SPDX-License-Identifier: GPL-2.0-only
$selectedRouterId = $pppoeRouter ? (string) ($pppoeRouter['id'] ?? '') : '';

// Index active and latest sessions by username
$activeSessionsByUser = [];
$latestSessionByUser = [];
$onlineCount = 0;
$totalDown = 0.0;
$totalUp = 0.0;

foreach ($pppoeSessions as $sess) {
    if (!is_array($sess)) continue;
    $u = (string) ($sess['user'] ?? '');
    if ($u === '') continue;
    $isActive = enabledValue($sess['active'] ?? false);
    if ($isActive) {
        $onlineCount++;
        $totalDown += is_numeric($sess['download'] ?? 0) ? (float) $sess['download'] : 0.0;
        $totalUp += is_numeric($sess['upload'] ?? 0) ? (float) $sess['upload'] : 0.0;
        if (!isset($activeSessionsByUser[$u])) {
            $activeSessionsByUser[$u] = $sess;
        }
    }
    $latestSessionByUser[$u] = $sess;
}

// Build combined rows for JSON-driven client-side fast search + pagination (handles 5000+ users smoothly)
$managedCount = 0;
$disabledCount = 0;
$combinedRows = [];
foreach ($pppoeUsers as $u) {
    if (!is_array($u) || !isset($u['name'])) continue;
    $name = (string) $u['name'];
    $group = (string) ($u['group'] ?? '—');
    $disabled = enabledValue($u['disabled'] ?? false);
    $comment = (string) ($u['comment'] ?? '');
    $otherBranch = otherOwnerBranch($comment, $settings);
    $managed = isOwnedByInstance($comment, $settings, true);
    $isBridge = isUispBridgeComment($comment);
    if ($managed) $managedCount++;
    if ($disabled) $disabledCount++;

    $activeSess = $activeSessionsByUser[$name] ?? null;
    $sess = $activeSess ?? ($latestSessionByUser[$name] ?? null);
    $isOnline = $activeSess !== null;

    $combinedRows[] = [
        'name' => $name,
        'group' => $group,
        'disabled' => $disabled,
        'managed' => $managed,
        'otherBranch' => $otherBranch ?: '',
        'bridge' => $isBridge,
        'shared' => (string) ($u['shared-users'] ?? '1'),
        'comment' => $comment,
        'online' => $isOnline,
        'ip' => (string) ($sess['user-address'] ?? ''),
        'mac' => (string) ($sess['calling-station-id'] ?? ''),
        'uptime' => (string) ($sess['uptime'] ?? ''),
        'started' => (string) ($sess['started'] ?? ''),
        'nas' => (string) ($sess['nas-ip-address'] ?? ''),
        'nasPort' => (string) ($sess['nas-port-id'] ?? ''),
        'down' => $sess ? formatBytes($sess['download'] ?? 0) : '',
        'up' => $sess ? formatBytes($sess['upload'] ?? 0) : '',
        'cause' => (!$isOnline && $sess) ? (string) ($sess['terminate-cause'] ?? '') : '',
    ];
}

// Sort online users first, then alphabetically by username
usort($combinedRows, static function ($a, $b) {
    if ($a['online'] !== $b['online']) return $a['online'] ? -1 : 1;
    return strcasecmp($a['name'], $b['name']);
});

$rowsJson = json_encode($combinedRows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
if ($rowsJson === false) $rowsJson = '[]';
?>

<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">PPPoE RADIUS Monitor<?= $pppoeRouter ? ' — ' . $escape($pppoeRouter['name']) : '' ?></h2>
            <div class="help">Live PPPoE accounts, active sessions, IPs, MACs, uptime, and traffic directly from RouterOS User Manager.</div>
        </div>
        <div class="toolbar-group">
            <?php if ($routers): ?>
                <select class="select" onchange="window.location='public.php?tab=pppoe&router=' + encodeURIComponent(this.value) + '&sessions=<?= $escape($pppoeSessionScope) ?>'">
                    <?php foreach ($routers as $r): ?>
                        <option value="<?= $escape($r['id']) ?>" <?= $selectedRouterId === (string) $r['id'] ? 'selected' : '' ?>>
                            <?= $escape($r['name']) ?> (<?= $escape($r['host']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <select class="select" onchange="window.location='public.php?tab=pppoe&router=<?= rawurlencode($selectedRouterId) ?>&sessions=' + encodeURIComponent(this.value)">
                    <option value="active" <?= $pppoeSessionScope === 'active' ? 'selected' : '' ?>>Active sessions (fast)</option>
                    <option value="all" <?= $pppoeSessionScope === 'all' ? 'selected' : '' ?>>All sessions</option>
                </select>
                <a class="btn primary" href="public.php?tab=pppoe&router=<?= rawurlencode($selectedRouterId) ?>&sessions=<?= $escape($pppoeSessionScope) ?>">Refresh</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$routers): ?>
        <div class="muted">No routers configured yet. Add a MikroTik router first.</div>
    <?php else: ?>
        <?php if ($pppoeError !== ''): ?>
            <div class="banner error"><span><?= $escape($pppoeError) ?></span></div>
        <?php endif; ?>

        <div class="kpi-grid">
            <div class="kpi">
                <div class="kpi-label">Online Now</div>
                <div class="kpi-value" style="color:var(--success)"><?= $onlineCount ?></div>
                <div class="kpi-sub">Active PPPoE sessions on RADIUS</div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Total PPPoE Users</div>
                <div class="kpi-value"><?= count($combinedRows) ?></div>
                <div class="kpi-sub"><?= count($combinedRows) - $disabledCount ?> enabled · <?= $disabledCount ?> disabled</div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Plugin Managed</div>
                <div class="kpi-value"><?= $managedCount ?></div>
                <div class="kpi-sub"><?= count($combinedRows) - $managedCount ?> unmanaged on router</div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Active Traffic</div>
                <div class="kpi-value" style="font-size:18px;margin-top:8px;"><?= $escape(formatBytes($totalDown)) ?> ↓</div>
                <div class="kpi-sub"><?= $escape(formatBytes($totalUp)) ?> ↑ across active sessions</div>
            </div>
        </div>

        <div class="toolbar">
            <div class="toolbar-group">
                <input class="input" type="search" id="pppoe-search" placeholder="Search username, IP, MAC, group, NAS…" style="min-width:260px;">
                <select class="select" id="pppoe-filter">
                    <option value="all">All users (<?= count($combinedRows) ?>)</option>
                    <option value="online" <?= $onlineCount > 0 ? 'selected' : '' ?>>Online now (<?= $onlineCount ?>)</option>
                    <option value="offline">Offline</option>
                    <option value="disabled">Disabled (<?= $disabledCount ?>)</option>
                    <option value="managed">This branch (<?= $managedCount ?>)</option>
                    <option value="bridge">uisp-bridge (legacy)</option>
                    <option value="other_branch">Other UISP branches</option>
                    <option value="unmanaged">Unmanaged</option>
                </select>
            </div>
            <div class="toolbar-group">
                <span class="muted" id="pppoe-page-info"></span>
                <button type="button" class="btn sm" id="pppoe-prev">Prev</button>
                <button type="button" class="btn sm" id="pppoe-next">Next</button>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>PPPoE Account</th>
                        <th>Group</th>
                        <th>IP &amp; MAC Address</th>
                        <th>Uptime &amp; NAS</th>
                        <th>Traffic (↓ / ↑)</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody id="pppoe-tbody">
                    <tr><td colspan="6" class="muted">Loading…</td></tr>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($routers): ?>
<script>
(function () {
    var allRows = <?= $rowsJson ?>;
    var searchEl = document.getElementById('pppoe-search');
    var filterEl = document.getElementById('pppoe-filter');
    var tbody = document.getElementById('pppoe-tbody');
    var pageInfo = document.getElementById('pppoe-page-info');
    var prevBtn = document.getElementById('pppoe-prev');
    var nextBtn = document.getElementById('pppoe-next');
    var pageSize = 50;
    var page = 1;
    var filtered = allRows;

    function esc(s) {
        return String(s || '').replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function applyFilter(resetPage) {
        var q = searchEl ? searchEl.value.trim().toLowerCase() : '';
        var f = filterEl ? filterEl.value : 'all';
        filtered = allRows.filter(function (r) {
            if (f === 'online' && !r.online) return false;
            if (f === 'offline' && r.online) return false;
            if (f === 'disabled' && !r.disabled) return false;
            if (f === 'managed' && !r.managed) return false;
            if (f === 'bridge' && !r.bridge) return false;
            if (f === 'other_branch' && !r.otherBranch) return false;
            if (f === 'unmanaged' && (r.managed || r.otherBranch || r.bridge)) return false;
            if (!q) return true;
            var hay = (r.name + ' ' + r.group + ' ' + r.ip + ' ' + r.mac + ' ' + r.nas + ' ' + r.nasPort + ' ' + r.comment).toLowerCase();
            return hay.indexOf(q) !== -1;
        });
        if (resetPage) page = 1;
        render();
    }

    function render() {
        var total = filtered.length;
        var pages = Math.max(1, Math.ceil(total / pageSize));
        if (page > pages) page = pages;
        var start = (page - 1) * pageSize;
        var slice = filtered.slice(start, start + pageSize);

        if (pageInfo) {
            pageInfo.textContent = total === 0
                ? '0 matching users'
                : ('Showing ' + (start + 1) + '–' + Math.min(start + pageSize, total) + ' of ' + total + ' (page ' + page + '/' + pages + ')');
        }
        if (prevBtn) prevBtn.disabled = page <= 1;
        if (nextBtn) nextBtn.disabled = page >= pages;

        if (!tbody) return;
        if (!slice.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="muted">No PPPoE users match this filter.</td></tr>';
            return;
        }
        var html = [];
        for (var i = 0; i < slice.length; i++) {
            var r = slice[i];
            var badge = r.online
                ? '<span class="pill success">Online</span>'
                : (r.disabled ? '<span class="pill warn">Disabled</span>' : '<span class="pill neutral">Offline</span>');
            var managedTag = r.managed
                ? ' <span class="pill info">This branch</span>'
                : (r.otherBranch
                    ? ' <span class="pill warn">Branch: ' + esc(r.otherBranch) + '</span>'
                    : (r.bridge ? ' <span class="pill warn">uisp-bridge</span>' : ''));
            var ipMac = r.ip
                ? ('<div class="mono"><strong>' + esc(r.ip) + '</strong></div>' + (r.mac ? '<div class="muted mono">' + esc(r.mac) + '</div>' : ''))
                : '<span class="muted">—</span>';
            var uptimeNas = r.uptime
                ? ('<div>' + esc(r.uptime) + '</div>' + ((r.nas || r.nasPort) ? '<div class="muted mono">' + esc(r.nas) + (r.nasPort ? ' · ' + esc(r.nasPort) : '') + '</div>' : ''))
                : (r.cause ? '<div class="muted">Last: ' + esc(r.cause) + '</div>' : '<span class="muted">—</span>');
            var traffic = r.down
                ? ('<div class="mono">' + esc(r.down) + ' ↓</div><div class="muted mono">' + esc(r.up) + ' ↑</div>')
                : '<span class="muted">—</span>';
            html.push(
                '<tr>' +
                '<td><strong class="mono">' + esc(r.name) + '</strong>' + managedTag + (r.shared && r.shared !== '1' ? '<div class="muted">Shared: ' + esc(r.shared) + '</div>' : '') + '</td>' +
                '<td><strong>' + esc(r.group) + '</strong></td>' +
                '<td>' + ipMac + '</td>' +
                '<td>' + uptimeNas + '</td>' +
                '<td>' + traffic + '</td>' +
                '<td>' + badge + (r.started ? '<div class="muted" style="margin-top:2px;">' + esc(r.started) + '</div>' : '') + '</td>' +
                '</tr>'
            );
        }
        tbody.innerHTML = html.join('');
    }

    var searchTimer;
    if (searchEl) searchEl.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { applyFilter(true); }, 120);
    });
    if (filterEl) filterEl.addEventListener('change', function () { applyFilter(true); });
    if (prevBtn) prevBtn.addEventListener('click', function () { if (page > 1) { page--; render(); } });
    if (nextBtn) nextBtn.addEventListener('click', function () { page++; render(); });
    applyFilter(true);
})();
</script>
<?php endif; ?>
