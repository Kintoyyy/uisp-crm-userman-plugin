<?php
// SPDX-License-Identifier: GPL-2.0-only
$filterRouter = trim((string) ($_GET['router'] ?? ''));
$routerNames = [];
foreach ($routers as $r) {
    $routerNames[(string) ($r['id'] ?? '')] = (string) ($r['name'] ?? 'Unknown');
}

$trackedRows = [];
foreach ($managedState as $rid => $entries) {
    if (!is_array($entries)) continue;
    if ($filterRouter !== '' && $filterRouter !== (string) $rid) continue;
    foreach ($entries as $serviceId => $entry) {
        if (!is_array($entry)) continue;
        $trackedRows[] = [
            'r' => $routerNames[(string) $rid] ?? ('Removed (' . $rid . ')'),
            'sid' => (string) $serviceId,
            'u' => (string) ($entry['username'] ?? ''),
            'g' => (string) ($entry['group'] ?? '—'),
            'st' => array_key_exists('disabled', $entry) ? (enabledValue($entry['disabled']) ? 'disabled' : 'active') : 'unknown',
        ];
    }
}
usort($trackedRows, static function ($a, $b) {
    return strcasecmp($a['u'], $b['u']) ?: strcasecmp($a['r'], $b['r']);
});
$trackedJson = json_encode($trackedRows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]';

$liveRows = [];
if ($liveUsers !== null && $liveUsersRouter !== null) {
    foreach ($liveUsers as $u) {
        if (!is_array($u)) continue;
        $ucomment = (string) ($u['comment'] ?? '');
        $isOwned = isOwnedByInstance($ucomment, $settings, true);
        $otherBr = otherOwnerBranch($ucomment, $settings);
        $isBridge = isUispBridgeComment($ucomment);
        $own = $isOwned ? 'mine' : ($otherBr !== null ? ('other:' . $otherBr) : ($isBridge ? 'bridge' : 'unmanaged'));
        $liveRows[] = [
            'u' => (string) ($u['name'] ?? ''),
            'g' => (string) ($u['group'] ?? '—'),
            'd' => enabledValue($u['disabled'] ?? false),
            'o' => $own,
            'c' => $ucomment,
        ];
    }
}
$liveJson = json_encode($liveRows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]';
?>

<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Tracked Managed Accounts (<?= count($trackedRows) ?>)</h2>
            <div class="help">Accounts owned by this plugin (from <code>managed.json</code>). Paginated for large CRMs.</div>
        </div>
        <div class="toolbar-group">
            <input class="input" type="search" id="user-search" placeholder="Search username, service ID, group…" style="min-width:220px;">
            <select class="select" id="user-router-filter" onchange="window.location='public.php?tab=users' + (this.value ? '&router=' + encodeURIComponent(this.value) : '')">
                <option value="">All routers</option>
                <?php foreach ($routers as $r): ?>
                    <option value="<?= $escape($r['id']) ?>" <?= $filterRouter === (string) $r['id'] ? 'selected' : '' ?>><?= $escape($r['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select class="select" id="user-state-filter">
                <option value="all">All states</option>
                <option value="active">Active</option>
                <option value="disabled">Disabled</option>
            </select>
        </div>
    </div>

    <div class="toolbar">
        <span class="muted" id="tracked-page-info"></span>
        <div class="toolbar-group">
            <button type="button" class="btn sm" id="tracked-prev">Prev</button>
            <button type="button" class="btn sm" id="tracked-next">Next</button>
        </div>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>PPPoE Username</th>
                    <th>CRM Service ID</th>
                    <th>Router</th>
                    <th>Group / Plan</th>
                    <th>State</th>
                </tr>
            </thead>
            <tbody id="tracked-tbody">
                <tr><td colspan="5" class="muted">Loading…</td></tr>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Migrate from <code>uisp-bridge</code></h2>
            <div class="help">Converts existing <code>uisp-bridge svc#&lt;id&gt; PPPoE &lt;name&gt;</code> comments on the router to <code><?= $escape(pluginOwnerTag($settings)) ?> svc#&lt;id&gt; PPPoE &lt;name&gt;</code> and registers them in this plugin. Only migrates accounts that match this UISP CRM (safe for multi-branch RADIUS). Passwords and active sessions are not touched.</div>
        </div>
        <form class="toolbar-group" method="post" action="public.php?tab=users">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="action" value="migrate-bridge">
            <select class="select" name="id" required>
                <option value="">Select router…</option>
                <?php foreach ($routers as $r): ?>
                    <option value="<?= $escape($r['id']) ?>" <?= ($bridgeMigrationRouter && (string) $bridgeMigrationRouter['id'] === (string) $r['id']) ? 'selected' : '' ?>><?= $escape($r['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn" type="submit" name="dryRun" value="1" <?= !$routers ? 'disabled' : '' ?>>Preview</button>
            <button class="btn primary" type="submit" name="dryRun" value="0" <?= !$routers ? 'disabled' : '' ?> onclick="return confirm('Migrate matching uisp-bridge users on this router to this plugin?')">Migrate Now</button>
        </form>
    </div>

    <?php if ($bridgeMigrationResult !== null && $bridgeMigrationRouter !== null): ?>
        <?php $mc = $bridgeMigrationResult['counts']; ?>
        <div class="banner success">
            <span>
                <strong>Preview on <?= $escape($bridgeMigrationRouter['name']) ?>:</strong>
                Found <strong><?= (int) $mc['found'] ?></strong> <code>uisp-bridge</code> users ·
                <strong><?= (int) $mc['migrated'] ?></strong> match this CRM and will be migrated ·
                <strong><?= (int) $mc['skipped'] ?></strong> skipped (other branch or not in this CRM).
            </span>
        </div>
        <?php if (!empty($bridgeMigrationResult['items'])): ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Username</th>
                            <th>Service ID</th>
                            <th>Group</th>
                            <th>Current Comment</th>
                            <th>New Comment</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bridgeMigrationResult['items'] as $mi): ?>
                            <tr>
                                <td class="mono"><strong><?= $escape($mi['username']) ?></strong></td>
                                <td class="mono">#<?= $escape($mi['serviceId']) ?></td>
                                <td><?= $escape($mi['group']) ?></td>
                                <td class="muted mono"><?= $escape($mi['oldComment']) ?></td>
                                <td class="mono"><?= $escape($mi['newComment']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($mc['migrated'] > count($bridgeMigrationResult['items'])): ?>
                <div class="help" style="margin-top:6px;">Showing first <?= count($bridgeMigrationResult['items']) ?> of <?= (int) $mc['migrated'] ?> matching users.</div>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Live Router User Manager Inspection</h2>
            <div class="help">Query a router's live User Manager user list on demand (via its configured REST or Native API) to verify ownership and actual router state.</div>
        </div>
        <form class="toolbar-group" method="post" action="public.php?tab=users">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="action" value="inspect-live">
            <select class="select" name="id" required>
                <option value="">Select router…</option>
                <?php foreach ($routers as $r): ?>
                    <option value="<?= $escape($r['id']) ?>" <?= ($liveUsersRouter && (string) $liveUsersRouter['id'] === (string) $r['id']) ? 'selected' : '' ?>><?= $escape($r['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn primary" type="submit" <?= !$routers ? 'disabled' : '' ?>>Fetch Live Users</button>
        </form>
    </div>

    <?php if ($liveUsersError !== ''): ?>
        <div class="banner error"><span><?= $escape($liveUsersError) ?></span></div>
    <?php elseif ($liveUsers !== null && $liveUsersRouter !== null): ?>
        <div class="toolbar">
            <div class="toolbar-group">
                <input class="input" type="search" id="live-user-search" placeholder="Filter <?= count($liveRows) ?> live users…" style="min-width:220px;">
                <span class="muted" id="live-page-info"></span>
            </div>
            <div class="toolbar-group">
                <button type="button" class="btn sm" id="live-prev">Prev</button>
                <button type="button" class="btn sm" id="live-next">Next</button>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>Group</th>
                        <th>Status</th>
                        <th>Ownership</th>
                        <th>Comment</th>
                    </tr>
                </thead>
                <tbody id="live-tbody">
                    <tr><td colspan="5" class="muted">Loading…</td></tr>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="muted">Choose a router and click <strong>Fetch Live Users</strong> to inspect its current User Manager directory.</div>
    <?php endif; ?>
</div>

<script>
(function () {
    function esc(s) {
        return String(s || '').replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function debounce(fn, ms) {
        var t;
        return function () { clearTimeout(t); t = setTimeout(fn, ms); };
    }

    var branchId = <?= json_encode((string) $settings['branchId']) ?>;
    var trackedData = <?= $trackedJson ?>;
    var tSearch = document.getElementById('user-search');
    var tState = document.getElementById('user-state-filter');
    var tBody = document.getElementById('tracked-tbody');
    var tInfo = document.getElementById('tracked-page-info');
    var tPrev = document.getElementById('tracked-prev');
    var tNext = document.getElementById('tracked-next');
    var tFiltered = trackedData, tPage = 1, pageSize = 50;

    function filterTracked(reset) {
        var q = tSearch ? tSearch.value.trim().toLowerCase() : '';
        var st = tState ? tState.value : 'all';
        tFiltered = trackedData.filter(function (r) {
            if (st !== 'all' && r.st !== st) return false;
            if (!q) return true;
            return (r.u + ' ' + r.sid + ' ' + r.r + ' ' + r.g).toLowerCase().indexOf(q) !== -1;
        });
        if (reset) tPage = 1;
        renderTracked();
    }
    function renderTracked() {
        var total = tFiltered.length, pages = Math.max(1, Math.ceil(total / pageSize));
        if (tPage > pages) tPage = pages;
        var start = (tPage - 1) * pageSize;
        var slice = tFiltered.slice(start, start + pageSize);
        if (tInfo) tInfo.textContent = total === 0 ? '0 tracked accounts' : ('Showing ' + (start + 1) + '–' + Math.min(start + pageSize, total) + ' of ' + total + ' (page ' + tPage + '/' + pages + ')');
        if (tPrev) tPrev.disabled = tPage <= 1;
        if (tNext) tNext.disabled = tPage >= pages;
        if (!tBody) return;
        if (!slice.length) { tBody.innerHTML = '<tr><td colspan="5" class="muted">No tracked managed accounts found.</td></tr>'; return; }
        tBody.innerHTML = slice.map(function (r) {
            var pill = r.st === 'disabled' ? '<span class="pill warn">Disabled</span>' : (r.st === 'active' ? '<span class="pill success">Active</span>' : '<span class="pill neutral">Tracked</span>');
            return '<tr><td class="mono"><strong>' + esc(r.u) + '</strong></td><td class="mono">#' + esc(r.sid) + '</td><td>' + esc(r.r) + '</td><td>' + esc(r.g) + '</td><td>' + pill + '</td></tr>';
        }).join('');
    }
    if (tSearch) tSearch.addEventListener('input', debounce(function () { filterTracked(true); }, 120));
    if (tState) tState.addEventListener('change', function () { filterTracked(true); });
    if (tPrev) tPrev.addEventListener('click', function () { if (tPage > 1) { tPage--; renderTracked(); } });
    if (tNext) tNext.addEventListener('click', function () { tPage++; renderTracked(); });
    filterTracked(true);

    var liveData = <?= $liveJson ?>;
    var lBody = document.getElementById('live-tbody');
    if (lBody) {
        var lSearch = document.getElementById('live-user-search');
        var lInfo = document.getElementById('live-page-info');
        var lPrev = document.getElementById('live-prev');
        var lNext = document.getElementById('live-next');
        var lFiltered = liveData, lPage = 1;
        function filterLive(reset) {
            var q = lSearch ? lSearch.value.trim().toLowerCase() : '';
            lFiltered = !q ? liveData : liveData.filter(function (r) {
                return (r.u + ' ' + r.g + ' ' + r.c).toLowerCase().indexOf(q) !== -1;
            });
            if (reset) lPage = 1;
            renderLive();
        }
        function renderLive() {
            var total = lFiltered.length, pages = Math.max(1, Math.ceil(total / pageSize));
            if (lPage > pages) lPage = pages;
            var start = (lPage - 1) * pageSize;
            var slice = lFiltered.slice(start, start + pageSize);
            if (lInfo) lInfo.textContent = total === 0 ? '0 users' : ('Showing ' + (start + 1) + '–' + Math.min(start + pageSize, total) + ' of ' + total + ' (page ' + lPage + '/' + pages + ')');
            if (lPrev) lPrev.disabled = lPage <= 1;
            if (lNext) lNext.disabled = lPage >= pages;
            if (!slice.length) { lBody.innerHTML = '<tr><td colspan="5" class="muted">No matching users.</td></tr>'; return; }
            lBody.innerHTML = slice.map(function (r) {
                var st = r.d ? '<span class="pill warn">Disabled</span>' : '<span class="pill success">Enabled</span>';
                var own = r.o === 'mine' ? ('<span class="pill info">This branch (' + esc(branchId) + ')</span>')
                    : (r.o.indexOf('other:') === 0 ? ('<span class="pill warn">Branch: ' + esc(r.o.slice(6)) + '</span>')
                    : (r.o === 'bridge' ? '<span class="pill warn">uisp-bridge (legacy)</span>' : '<span class="pill neutral">Unmanaged</span>'));
                return '<tr><td class="mono"><strong>' + esc(r.u) + '</strong></td><td>' + esc(r.g) + '</td><td>' + st + '</td><td>' + own + '</td><td class="muted mono">' + esc(r.c || '—') + '</td></tr>';
            }).join('');
        }
        if (lSearch) lSearch.addEventListener('input', debounce(function () { filterLive(true); }, 120));
        if (lPrev) lPrev.addEventListener('click', function () { if (lPage > 1) { lPage--; renderLive(); } });
        if (lNext) lNext.addEventListener('click', function () { lPage++; renderLive(); });
        filterLive(true);
    }
})();
</script>
