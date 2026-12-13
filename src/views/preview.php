<?php
// SPDX-License-Identifier: GPL-2.0-only
?>
<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Dry-Run / Sync Preview</h2>
            <div class="help">Simulates a sync against live CRM &amp; RouterOS data without creating, updating, or deleting any users or CRM tags.</div>
        </div>
        <form class="toolbar-group" method="post" action="public.php?tab=preview">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="action" value="preview">
            <select class="select" name="target">
                <option value="all" <?= $previewTarget === 'all' ? 'selected' : '' ?>>All eligible routers</option>
                <?php foreach ($routers as $r): ?>
                    <option value="<?= $escape($r['id']) ?>" <?= $previewTarget === (string) $r['id'] ? 'selected' : '' ?>>
                        <?= $escape($r['name']) ?><?= empty($r['enabled']) ? ' (disabled)' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button class="btn primary" type="submit" <?= !$routers ? 'disabled' : '' ?>>Run Dry-Run Preview</button>
        </form>
    </div>

    <?php if ($previewResult !== null): ?>
        <div class="kpi-grid" style="margin-top:12px;">
            <div class="kpi">
                <div class="kpi-label">Would Create</div>
                <div class="kpi-value" style="color:var(--success)">+<?= (int) $previewResult['created'] ?></div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Would Update</div>
                <div class="kpi-value" style="color:var(--primary)">~<?= (int) $previewResult['updated'] ?></div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Would Remove</div>
                <div class="kpi-value" style="color:var(--danger)">-<?= (int) $previewResult['removed'] ?></div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Skipped</div>
                <div class="kpi-value" style="color:var(--warn)"><?= (int) $previewResult['skipped'] ?></div>
            </div>
        </div>

        <div class="toolbar">
            <div class="toolbar-group">
                <label class="checks" style="margin:0;">
                    <input type="checkbox" id="preview-hide-unchanged" checked> Hide unchanged rows
                </label>
                <input class="input" type="search" id="preview-search" placeholder="Filter by username, group, detail…">
            </div>
            <form class="inline" method="post" action="public.php?tab=preview" onsubmit="return confirm('Apply these changes live to the selected router(s)?')">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="return_tab" value="overview">
                <input type="hidden" name="forceLive" value="1">
                <?php if ($previewTarget !== 'all' && $previewTarget !== ''): ?>
                    <input type="hidden" name="id" value="<?= $escape($previewTarget) ?>">
                    <button class="btn primary" name="action" value="push">Apply Live Push</button>
                <?php else: ?>
                    <button class="btn primary" name="action" value="sync-all">Apply Live Sync All</button>
                <?php endif; ?>
            </form>
        </div>

        <?php foreach (($previewResult['routerPlans'] ?? []) as $rPlan): ?>
            <div class="section-label">
                <?= $escape($rPlan['name']) ?>
                <span class="pill neutral" style="margin-left:6px;"><?= $escape($rPlan['mode']) ?></span>
            </div>
            <?php if (!empty($rPlan['error'])): ?>
                <div class="banner error"><span><?= $escape($rPlan['error']) ?></span></div>
            <?php else: ?>
                <div class="table-wrap" style="margin-bottom:14px;">
                    <table class="preview-table">
                        <thead>
                            <tr>
                                <th>Action</th>
                                <th>Service ID</th>
                                <th>Username</th>
                                <th>Group / Plan</th>
                                <th>State</th>
                                <th>Changes / Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (($rPlan['actions'] ?? []) as $act): ?>
                                <?php
                                $aType = (string) ($act['action'] ?? 'unchanged');
                                $pillClass = [
                                    'create' => 'success',
                                    'update' => 'info',
                                    'remove' => 'danger',
                                    'skip' => 'warn',
                                    'unchanged' => 'neutral',
                                ][$aType] ?? 'neutral';
                                $diffs = isset($act['diffs']) && is_array($act['diffs']) ? $act['diffs'] : [];
                                $searchStr = strtolower(($act['username'] ?? '') . ' ' . ($act['group'] ?? '') . ' ' . ($act['detail'] ?? '') . ' ' . ($act['serviceId'] ?? '') . ' ' . $aType);
                                ?>
                                <tr data-action="<?= $escape($aType) ?>" data-search="<?= $escape($searchStr) ?>">
                                    <td><span class="pill <?= $pillClass ?>"><?= $escape(ucfirst($aType)) ?></span></td>
                                    <td class="mono">#<?= $escape($act['serviceId'] ?? '—') ?></td>
                                    <td class="mono"><strong><?= $escape($act['username'] ?? '—') ?></strong></td>
                                    <td><?= $escape($act['group'] ?? '—') ?></td>
                                    <td><?= !empty($act['disabled']) ? '<span class="pill warn">Disabled</span>' : '<span class="pill success">Active</span>' ?></td>
                                    <td>
                                        <?php if ($diffs): ?>
                                            <?php foreach ($diffs as $diff): ?>
                                                <div class="mono" style="font-size:11.5px;margin:2px 0;">
                                                    <span class="muted"><?= $escape($diff['field']) ?>:</span>
                                                    <span style="color:var(--danger);text-decoration:line-through;opacity:.85;"><?= $escape($diff['from']) ?></span>
                                                    <span class="muted">→</span>
                                                    <strong style="color:var(--success);"><?= $escape($diff['to']) ?></strong>
                                                </div>
                                            <?php endforeach; ?>
                                            <?php if ($aType === 'remove' && !empty($act['detail'])): ?>
                                                <div class="muted" style="margin-top:2px;"><?= $escape($act['detail']) ?></div>
                                            <?php endif; ?>
                                        <?php elseif ($aType === 'remove'): ?>
                                            <span style="color:var(--danger);font-weight:500;"><?= $escape($act['detail'] ?? 'Removed') ?></span>
                                        <?php else: ?>
                                            <span class="muted"><?= $escape($act['detail'] ?? '') ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($rPlan['actions'])): ?>
                                <tr><td colspan="6" class="muted">No service actions planned for this router.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    <?php else: ?>
        <div class="muted">Select a target and click <strong>Run Dry-Run Preview</strong> to inspect planned creates, updates, disables, removals, and skips.</div>
    <?php endif; ?>
</div>

<script>
(function () {
    var hideUnchanged = document.getElementById('preview-hide-unchanged');
    var search = document.getElementById('preview-search');
    function applyPreviewFilter() {
        var hide = hideUnchanged ? hideUnchanged.checked : false;
        var q = search ? search.value.trim().toLowerCase() : '';
        document.querySelectorAll('.preview-table tbody tr[data-action]').forEach(function (row) {
            var isUnchanged = row.getAttribute('data-action') === 'unchanged';
            var matchText = !q || row.getAttribute('data-search').indexOf(q) !== -1;
            row.style.display = ((!hide || !isUnchanged) && matchText) ? '' : 'none';
        });
    }
    if (hideUnchanged) hideUnchanged.addEventListener('change', applyPreviewFilter);
    if (search) search.addEventListener('input', applyPreviewFilter);
    applyPreviewFilter();
})();
</script>
