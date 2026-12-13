<?php
// SPDX-License-Identifier: GPL-2.0-only
$latestLog = $logLines[0] ?? 'No sync runs logged yet.';
$latestIsError = stripos($latestLog, 'failed') !== false || stripos($latestLog, 'error') !== false;
?>
<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-label">Routers</div>
        <div class="kpi-value"><?= count($routers) ?></div>
        <div class="kpi-sub">
            <?= $enabledCount ?> enabled · <?= $pausedCount ?> paused
            <?php if ($errorRoutersCount > 0): ?> · <span style="color:var(--danger)"><?= $errorRoutersCount ?> error</span><?php endif; ?>
        </div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Tracked Accounts</div>
        <div class="kpi-value"><?= count($uniqueUsernames) ?></div>
        <div class="kpi-sub"><?= $totalManagedRecords ?> total router-account bindings</div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Sync Safety</div>
        <div class="kpi-value" style="font-size:18px;margin-top:8px;">
            <?php if (!empty($settings['dryRun'])): ?>
                <span class="pill warn">Dry-Run Mode</span>
            <?php else: ?>
                <span class="pill success">Live Provisioning</span>
            <?php endif; ?>
        </div>
        <div class="kpi-sub">
            Suspended: <?= $escape(($settings['suspendedAction'] ?? 'group') === 'group' ? ('group:' . ($settings['suspendedGroup'] ?? 'expired')) : ($settings['suspendedAction'] ?? 'group')) ?><?= ((int) ($settings['suspendedGraceDays'] ?? 5)) > 0 ? (' (' . (int) $settings['suspendedGraceDays'] . 'd grace)') : '' ?> ·
            Paused: <?= $escape($settings['pausedAction'] ?? 'disable') ?> ·
            Ended: <?= $escape($settings['endedAction'] ?? 'remove') ?>
        </div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Latest Activity</div>
        <div class="kpi-value" style="font-size:18px;margin-top:8px;">
            <?php if (!$logLines): ?>
                <span class="pill neutral">Idle</span>
            <?php elseif ($latestIsError): ?>
                <span class="pill danger">Last run had errors</span>
            <?php else: ?>
                <span class="pill success">Healthy</span>
            <?php endif; ?>
        </div>
        <div class="kpi-sub"><?= count($logLines) ?> / <?= (int) $settings['maxLogLines'] ?> log entries retained</div>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2 class="card-title">Router Health</h2>
        <div class="toolbar-group">
            <a class="btn sm" href="public.php?tab=preview">Dry-Run Preview</a>
            <a class="btn sm primary" href="public.php?tab=routers&new=1">+ Add Router</a>
        </div>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Router</th>
                    <th>Mode &amp; Priority</th>
                    <th>Tracked Users</th>
                    <th>Last Status</th>
                    <th>Quick Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($routers as $router): ?>
                    <?php
                    $rid = (string) ($router['id'] ?? '');
                    $trackedCount = isset($managedState[$rid]) && is_array($managedState[$rid]) ? count($managedState[$rid]) : 0;
                    $allowedPlans = parseAllowedPlans($router['allowedPlans'] ?? []);
                    ?>
                    <tr>
                        <td>
                            <strong><?= $escape($router['name'] ?? '') ?></strong>
                            <?php if (!empty($router['paused'])): ?><span class="pill warn">Paused</span><?php endif; ?>
                            <?php if (empty($router['enabled'])): ?><span class="pill neutral">Disabled</span><?php endif; ?>
                            <?php if ($allowedPlans): ?><span class="pill info"><?= count($allowedPlans) ?> plan filter</span><?php endif; ?>
                            <?php $rProto = routerProtocol($router); ?>
                            <div class="muted mono"><?= $escape($router['host'] ?? '') ?>:<?= (int) ($router['port'] ?? routerDefaultPort($rProto)) ?> · <?= $escape(routerProtocolLabel($rProto)) ?></div>
                            <?php if (!empty($router['notes'])): ?><div class="muted"><?= $escape($router['notes']) ?></div><?php endif; ?>
                        </td>
                        <td>
                            <span class="pill neutral">P<?= (int) ($router['priority'] ?? 1) ?></span>
                            <?= $escape($modeLabels[$router['syncMode'] ?? 'auto'] ?? ($router['syncMode'] ?? 'auto')) ?>
                        </td>
                        <td>
                            <a href="public.php?tab=users&router=<?= rawurlencode($rid) ?>" class="btn sm"><?= $trackedCount ?> users</a>
                        </td>
                        <td>
                            <?= $statusBadge((string) ($router['lastStatus'] ?? 'not tested')) ?>
                            <?php if (!empty($router['lastChecked'])): ?>
                                <div class="muted" style="margin-top:3px;"><?= $escape($router['lastChecked']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="actions">
                            <form class="inline" method="post" action="public.php?tab=overview">
                                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                                <input type="hidden" name="return_tab" value="overview">
                                <input type="hidden" name="id" value="<?= $escape($rid) ?>">
                                <button class="btn sm" name="action" value="test">Test</button>
                            </form>
                            <form class="inline" method="post" action="public.php?tab=overview">
                                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                                <input type="hidden" name="return_tab" value="overview">
                                <input type="hidden" name="id" value="<?= $escape($rid) ?>">
                                <button class="btn sm primary" name="action" value="push" <?= empty($router['enabled']) || ($router['syncMode'] ?? 'auto') === 'read_only' ? 'disabled' : '' ?>>Push</button>
                            </form>
                            <a class="btn sm" href="public.php?tab=routers&bindings=<?= rawurlencode($rid) ?>">Bindings</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$routers): ?>
                    <tr><td colspan="5" class="muted">No routers configured yet. Click <strong>+ Add Router</strong> to get started.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
$diagIssues = $syncDiagnostics['services'] ?? [];
$diagGlobal = (string) ($syncDiagnostics['globalError'] ?? '');
?>
<?php if ($diagGlobal !== '' || !empty($diagIssues)): ?>
<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Sync Issues &amp; <code>UM: error</code> Causes (<?= count($diagIssues) ?>)</h2>
            <div class="help">Exact reasons from the last sync explaining why clients received <code>UM: error</code> or <code>UM: missing creds</code> tags.</div>
        </div>
        <a class="btn sm" href="public.php?tab=preview">Run Dry-Run Preview</a>
    </div>
    <?php if ($diagGlobal !== ''): ?>
        <div class="banner error"><span><strong>Router sync error:</strong> <?= $escape($diagGlobal) ?></span></div>
    <?php endif; ?>
    <?php if (!empty($diagIssues)): ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Service ID</th>
                        <th>PPPoE Username</th>
                        <th>Tag Status</th>
                        <th>Cause</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($diagIssues, 0, 30, true) as $dsid => $drow): ?>
                        <?php $dst = (string) ($drow['status'] ?? 'error'); ?>
                        <tr>
                            <td class="mono">#<?= $escape($dsid) ?></td>
                            <td class="mono"><strong><?= $escape(($drow['username'] ?? '') !== '' ? $drow['username'] : '—') ?></strong></td>
                            <td>
                                <span class="pill <?= $dst === 'missing_creds' ? 'warn' : 'danger' ?>">
                                    <?= $escape($dst === 'missing_creds' ? 'missing creds' : 'error') ?>
                                </span>
                            </td>
                            <td><?= $escape(implode(' · ', (array) ($drow['reasons'] ?? []))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($diagIssues) > 30): ?>
            <div class="help" style="margin-top:8px;">Showing first 30 of <?= count($diagIssues) ?> issues. Use <strong>Dry-Run Preview</strong> to search all services.</div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-head">
        <h2 class="card-title">Recent Sync Log</h2>
        <a class="btn sm" href="public.php?tab=logs">View All Logs</a>
    </div>
    <?php if (!$logLines): ?>
        <div class="muted">No sync runs have been recorded yet.</div>
    <?php else: ?>
        <div class="log-list">
            <?php foreach (array_slice($logLines, 0, 6) as $line): ?>
                <?php
                $cls = 'ok';
                if (stripos($line, 'failed') !== false || stripos($line, 'error') !== false) $cls = 'err';
                elseif (stripos($line, '[DRY-RUN]') !== false) $cls = 'dry';
                ?>
                <div class="log-row <?= $cls ?>">
                    <span class="log-dot"></span>
                    <span><?= $escape($line) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
