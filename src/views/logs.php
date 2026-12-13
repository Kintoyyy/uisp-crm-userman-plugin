<?php
// SPDX-License-Identifier: GPL-2.0-only
?>
<div class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title">Sync Logs</h2>
            <div class="help">Showing newest entries first (retaining up to <?= (int) $settings['maxLogLines'] ?> lines in <code>data/plugin.log</code>).</div>
        </div>
        <div class="toolbar-group">
            <a class="btn sm" href="public.php?tab=logs&download=1">Download Log</a>
            <form class="inline" method="post" action="public.php?tab=logs" onsubmit="return confirm('Clear all entries from plugin.log?')">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <button class="btn sm danger" name="action" value="clear-log" <?= !$logLines ? 'disabled' : '' ?>>Clear Log</button>
            </form>
        </div>
    </div>

    <div class="toolbar">
        <div class="toolbar-group">
            <input class="input" type="search" id="log-search" placeholder="Search log messages…" style="min-width:240px;">
            <select class="select" id="log-level">
                <option value="all">All entries (<?= count($logLines) ?>)</option>
                <option value="ok">Success</option>
                <option value="err">Errors</option>
                <option value="dry">Dry-Run</option>
            </select>
        </div>
        <span class="muted" id="log-visible-count"><?= count($logLines) ?> shown</span>
    </div>

    <?php if (!$logLines): ?>
        <div class="muted">No log entries yet. Run a sync or push to record activity.</div>
    <?php else: ?>
        <div class="log-list" id="log-list">
            <?php foreach ($logLines as $line): ?>
                <?php
                $cls = 'ok';
                if (stripos($line, 'failed') !== false || stripos($line, 'error') !== false) $cls = 'err';
                elseif (stripos($line, '[DRY-RUN]') !== false) $cls = 'dry';
                ?>
                <div class="log-row <?= $cls ?>" data-level="<?= $cls ?>" data-text="<?= $escape(strtolower($line)) ?>">
                    <span class="log-dot"></span>
                    <span><?= $escape($line) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<script>
(function () {
    var search = document.getElementById('log-search');
    var level = document.getElementById('log-level');
    var counter = document.getElementById('log-visible-count');
    function filterLogs() {
        var q = search ? search.value.trim().toLowerCase() : '';
        var lvl = level ? level.value : 'all';
        var shown = 0;
        document.querySelectorAll('#log-list .log-row').forEach(function (row) {
            var matchText = !q || row.getAttribute('data-text').indexOf(q) !== -1;
            var matchLevel = lvl === 'all' || row.getAttribute('data-level') === lvl;
            var vis = matchText && matchLevel;
            row.style.display = vis ? '' : 'none';
            if (vis) shown++;
        });
        if (counter) counter.textContent = shown + ' shown';
    }
    if (search) search.addEventListener('input', filterLogs);
    if (level) level.addEventListener('change', filterLogs);
})();
</script>
