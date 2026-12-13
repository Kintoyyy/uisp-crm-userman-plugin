<?php

// SPDX-License-Identifier: GPL-2.0-only

declare(strict_types=1);

require_once __DIR__ . '/routeros_api.php';

const OWNER = 'uisp-crm-userman-plugin';
const PAGE_SIZE = 500;

function jsonEncode(array $data, int $flags = 0): string
{
    $json = json_encode($data, $flags);
    if ($json === false) {
        throw new RuntimeException('Could not encode JSON: ' . json_last_error_msg());
    }
    return $json;
}

function isListArray(array $data): bool
{
    $expected = 0;
    foreach ($data as $key => $_) {
        if ($key !== $expected++) {
            return false;
        }
    }
    return true;
}

function enabledValue($value): bool
{
    return $value === true || in_array(strtolower((string) $value), ['1', 'true', 'yes'], true);
}

function normalizeHexColor(string $value, string $fallback): string
{
    $value = trim($value);
    return preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : $fallback;
}

function parseAllowedPlans($raw): array
{
    if (is_array($raw)) {
        $items = $raw;
    } else {
        $items = preg_split('/[\r\n,]+/', (string) $raw) ?: [];
    }
    $clean = [];
    foreach ($items as $item) {
        $name = trim((string) $item);
        if ($name !== '' && !in_array($name, $clean, true)) {
            $clean[] = $name;
        }
    }
    return $clean;
}

function normalizePlanBindings($raw): array
{
    if (!is_array($raw)) {
        return [];
    }
    $clean = [];
    foreach ($raw as $plan => $group) {
        $planName = trim((string) $plan);
        $groupName = trim((string) $group);
        if ($planName !== '' && $groupName !== '') {
            $clean[$planName] = $groupName;
        }
    }
    return $clean;
}

function resolvePlanGroup(array $router, string $planName): string
{
    $bindings = normalizePlanBindings($router['planBindings'] ?? []);
    if ($planName !== '' && isset($bindings[$planName])) {
        return $bindings[$planName];
    }
    return $planName;
}

function readJson(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('Required plugin file is missing: ' . basename($path));
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        throw new RuntimeException('Invalid JSON in ' . basename($path));
    }
    return $data;
}

function normalizeBranchId($value): string
{
    $clean = strtolower(trim((string) $value));
    $clean = (string) preg_replace('/[^a-z0-9._-]+/', '-', $clean);
    $clean = trim($clean, '.-_');
    return substr($clean, 0, 32);
}

function pluginOwnerTag(array $settings): string
{
    $branch = normalizeBranchId($settings['branchId'] ?? '');
    return $branch !== '' ? (OWNER . ':' . $branch) : OWNER;
}

function formatOwnerComment(array $settings, string $serviceId = '', string $clientName = ''): string
{
    $tag = pluginOwnerTag($settings);
    $parts = [$tag];
    if ($serviceId !== '') {
        $parts[] = 'svc#' . $serviceId;
        $parts[] = 'PPPoE';
    }
    $cleanName = trim((string) preg_replace('/[\r\n\t]+/', ' ', $clientName));
    if ($cleanName !== '') {
        $parts[] = substr($cleanName, 0, 80);
    }
    return implode(' ', $parts);
}

function parseOwnerBranch(string $comment): ?string
{
    $comment = trim($comment);
    if ($comment === '') {
        return null;
    }
    $first = strtok($comment, " \t\r\n");
    if ($first === OWNER) {
        return '';
    }
    if ($first !== false && strpos($first, OWNER . ':') === 0) {
        return substr($first, strlen(OWNER) + 1);
    }
    return null;
}

function isUispBridgeComment(string $comment): bool
{
    return (bool) preg_match('/^uisp-bridge\b/i', trim($comment));
}

function parseCommentServiceId(string $comment): ?string
{
    if (preg_match('/\bsvc#(\d+)\b/i', $comment, $m)) {
        return $m[1];
    }
    return null;
}

function parseBridgeClientName(string $comment): string
{
    if (preg_match('/\bPPPoE\s+(.+)$/i', trim($comment), $m)) {
        return trim($m[1]);
    }
    return '';
}

// Random ID the plugin generates when no Branch ID is set (Doctor warns about it).
function isAutoBranchId(string $branch): bool
{
    return (bool) preg_match('/^branch-[0-9a-f]{6}$/', $branch);
}

// Several CRMs can share one User Manager: a user stamped with any other branch belongs to that CRM and is never
// touched. The only exceptions are IDs this CRM itself used before (formerBranchIds: recorded when the Branch ID
// changes, or claimed in the Doctor); the next sync re-stamps those users with the current ID.
function otherOwnerBranch(string $comment, array $settings): ?string
{
    $ownerBranch = parseOwnerBranch($comment);
    if ($ownerBranch === null || $ownerBranch === '' || in_array($ownerBranch, $settings['formerBranchIds'] ?? [], true)) {
        return null;
    }
    $myBranch = normalizeBranchId($settings['branchId'] ?? '');
    return ($ownerBranch !== $myBranch) ? $ownerBranch : null;
}

function isOwnedByInstance(string $comment, array $settings, bool $allowLegacy = false): bool
{
    $ownerBranch = parseOwnerBranch($comment);
    if ($ownerBranch === null) {
        return false;
    }
    $myBranch = normalizeBranchId($settings['branchId'] ?? '');
    if ($ownerBranch === $myBranch) {
        return true;
    }
    return $allowLegacy && ($ownerBranch === '' || in_array($ownerBranch, $settings['formerBranchIds'] ?? [], true));
}

function crmClientDisplayName(array $client): string
{
    $company = trim((string) ($client['companyName'] ?? ''));
    if ($company !== '') return $company;
    $first = trim((string) ($client['firstName'] ?? ''));
    $last = trim((string) ($client['lastName'] ?? ''));
    return trim($first . ' ' . $last);
}

function defaultPluginSettings(): array
{
    return [
        'branchId' => '',
        'usernameAttribute' => 'pppoe-username',
        'passwordAttribute' => 'pppoe-password',
        'enableCrmTags' => true,
        'tagPrefix' => 'UM: ',
        'tagColorSynced' => '#2e7d32',
        'tagColorNoService' => '#546e7a',
        'tagColorMissingCreds' => '#e65100',
        'tagColorError' => '#c62828',
        'dryRun' => false,
        'adoptExistingUsers' => true,
        'disableSuspended' => true,
        'suspendedAction' => 'group',
        'suspendedGroup' => 'expired',
        'suspendedGraceDays' => 5,
        'expireActiveWhenOverdue' => false,
        'pausedAction' => 'disable',
        'endedAction' => 'remove',
        'httpTimeout' => 60,
        'maxLogLines' => 500,
        'webhookToken' => '',
    ];
}

function normalizeLifecycleAction($value, string $fallback): string
{
    $v = strtolower(trim((string) $value));
    return in_array($v, ['group', 'disable', 'remove', 'keep'], true) ? $v : $fallback;
}

// UISP owns data/config.json and can rewrite it (its System → Plugins form, plugin uploads), dropping branchId and the
// webhook token. The plugin's own copy in data/settings.json (never shipped in the ZIP) survives that.
function rawPluginSettings(string $root): array
{
    $configPath = $root . '/data/config.json';
    $ownPath = $root . '/data/settings.json';
    $config = is_file($configPath) ? readJson($configPath) : [];
    if (!is_file($ownPath)) return $config; // first run after upgrade: start from config.json
    $own = readJson($ownPath);
    // UISP's form edits these two in config.json, so that file wins for them.
    foreach (['usernameAttribute', 'passwordAttribute'] as $key) {
        if (trim((string) ($config[$key] ?? '')) !== '') $own[$key] = $config[$key];
    }
    return $own;
}

function pluginSettings(string $root): array
{
    $defaults = defaultPluginSettings();
    $raw = rawPluginSettings($root);
    $prefix = array_key_exists('tagPrefix', $raw) ? (string) $raw['tagPrefix'] : $defaults['tagPrefix'];
    $prefix = substr(trim($prefix), 0, 24);
    if ($prefix !== '' && substr($prefix, -1) !== ' ' && substr($prefix, -1) !== ':' && substr($prefix, -1) !== '-') {
        $prefix .= ' ';
    } elseif ($prefix !== '' && substr($prefix, -1) === ':') {
        $prefix .= ' ';
    }
    $disableSuspended = array_key_exists('disableSuspended', $raw) ? enabledValue($raw['disableSuspended']) : $defaults['disableSuspended'];
    $suspendedFallback = $disableSuspended ? $defaults['suspendedAction'] : 'keep';
    $suspendedGroup = trim((string) ($raw['suspendedGroup'] ?? '')) ?: $defaults['suspendedGroup'];
    $branchId = normalizeBranchId($raw['branchId'] ?? '');
    $webhookToken = trim((string) ($raw['webhookToken'] ?? ''));
    $autoUpdates = [];
    if ($branchId === '') {
        $branchId = 'branch-' . bin2hex(random_bytes(3));
        $autoUpdates['branchId'] = $branchId;
    }
    if ($webhookToken === '') {
        $webhookToken = bin2hex(random_bytes(16));
        $autoUpdates['webhookToken'] = $webhookToken;
    }
    if ($autoUpdates && is_dir($root . '/data')) {
        try {
            saveJsonFile($root . '/data/settings.json', array_merge($raw, $autoUpdates));
        } catch (Throwable $e) {
            // Non-fatal if read-only
        }
    }
    return [
        'branchId' => $branchId,
        'usernameAttribute' => trim((string) ($raw['usernameAttribute'] ?? '')) ?: $defaults['usernameAttribute'],
        'passwordAttribute' => trim((string) ($raw['passwordAttribute'] ?? '')) ?: $defaults['passwordAttribute'],
        'enableCrmTags' => array_key_exists('enableCrmTags', $raw) ? enabledValue($raw['enableCrmTags']) : $defaults['enableCrmTags'],
        'tagPrefix' => $prefix !== '' ? $prefix : $defaults['tagPrefix'],
        'tagColorSynced' => normalizeHexColor((string) ($raw['tagColorSynced'] ?? ''), $defaults['tagColorSynced']),
        'tagColorNoService' => normalizeHexColor((string) ($raw['tagColorNoService'] ?? ''), $defaults['tagColorNoService']),
        'tagColorMissingCreds' => normalizeHexColor((string) ($raw['tagColorMissingCreds'] ?? ''), $defaults['tagColorMissingCreds']),
        'tagColorError' => normalizeHexColor((string) ($raw['tagColorError'] ?? ''), $defaults['tagColorError']),
        'dryRun' => array_key_exists('dryRun', $raw) ? enabledValue($raw['dryRun']) : $defaults['dryRun'],
        'adoptExistingUsers' => array_key_exists('adoptExistingUsers', $raw) ? enabledValue($raw['adoptExistingUsers']) : $defaults['adoptExistingUsers'],
        'disableSuspended' => $disableSuspended,
        'suspendedAction' => normalizeLifecycleAction($raw['suspendedAction'] ?? $suspendedFallback, $suspendedFallback),
        'suspendedGroup' => $suspendedGroup,
        'suspendedGraceDays' => max(0, min(90, (int) ($raw['suspendedGraceDays'] ?? $defaults['suspendedGraceDays']))),
        'expireActiveWhenOverdue' => array_key_exists('expireActiveWhenOverdue', $raw) ? enabledValue($raw['expireActiveWhenOverdue']) : $defaults['expireActiveWhenOverdue'],
        'pausedAction' => normalizeLifecycleAction($raw['pausedAction'] ?? $defaults['pausedAction'], $defaults['pausedAction']),
        'endedAction' => normalizeLifecycleAction($raw['endedAction'] ?? $defaults['endedAction'], $defaults['endedAction']),
        'httpTimeout' => max(5, min(300, (int) ($raw['httpTimeout'] ?? $defaults['httpTimeout']))),
        'maxLogLines' => max(50, min(5000, (int) ($raw['maxLogLines'] ?? $defaults['maxLogLines']))),
        'webhookToken' => $webhookToken,
        'formerBranchIds' => array_values(array_filter(array_map('normalizeBranchId', (array) ($raw['formerBranchIds'] ?? [])))),
    ];
}

function savePluginSettings(string $root, array $updates): array
{
    $raw = rawPluginSettings($root);
    $oldBranch = normalizeBranchId($raw['branchId'] ?? '');
    if (isset($updates['branchId']) && $oldBranch !== '' && $oldBranch !== normalizeBranchId($updates['branchId'])) {
        // Users stamped with the old ID stay this CRM's (see otherOwnerBranch).
        $former = array_merge((array) ($updates['formerBranchIds'] ?? $raw['formerBranchIds'] ?? []), [$oldBranch]);
        $updates['formerBranchIds'] = array_values(array_diff(array_unique($former), [normalizeBranchId($updates['branchId'])]));
    }
    $merged = array_merge($raw, $updates);
    saveJsonFile($root . '/data/settings.json', $merged);
    // Keep UISP's own file in step so its System → Plugins form shows the same attribute names.
    $configPath = $root . '/data/config.json';
    saveJsonFile($configPath, array_merge(is_file($configPath) ? readJson($configPath) : [], $merged));
    return pluginSettings($root);
}

function pluginTagDefinitions(array $settings): array
{
    $prefix = (string) ($settings['tagPrefix'] ?? 'UM: ');
    return [
        'synced' => ['name' => $prefix . 'synced', 'color' => $settings['tagColorSynced'] ?? '#2e7d32'],
        'no_service' => ['name' => $prefix . 'no active service', 'color' => $settings['tagColorNoService'] ?? '#546e7a'],
        'missing_creds' => ['name' => $prefix . 'missing creds', 'color' => $settings['tagColorMissingCreds'] ?? '#e65100'],
        'error' => ['name' => $prefix . 'error', 'color' => $settings['tagColorError'] ?? '#c62828'],
    ];
}

function appendPluginLog(string $root, string $message, ?array $settings = null): void
{
    $settings = $settings ?? pluginSettings($root);
    $maxLines = max(50, min(5000, (int) ($settings['maxLogLines'] ?? 500)));
    $logPath = $root . '/data/plugin.log';
    $line = rtrim($message, "\r\n") . "\n";
    file_put_contents($logPath, $line, FILE_APPEND | LOCK_EX);
    $lines = @file($logPath, FILE_IGNORE_NEW_LINES);
    if (is_array($lines) && count($lines) > $maxLines) {
        $trimmed = array_slice($lines, -$maxLines);
        file_put_contents($logPath, implode("\n", $trimmed) . "\n", LOCK_EX);
    }
}

function readPluginLog(string $root, int $limit = 500): array
{
    $logPath = $root . '/data/plugin.log';
    if (!is_file($logPath)) {
        return [];
    }
    $lines = @file($logPath, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) {
        return [];
    }
    $lines = array_values(array_filter($lines, static function ($line) {
        return trim((string) $line) !== '';
    }));
    if ($limit > 0 && count($lines) > $limit) {
        $lines = array_slice($lines, -$limit);
    }
    return array_reverse($lines);
}

// The reason an API gave with an error status (CRM: message, RouterOS REST: detail), so logs say why, not just the code.
function httpErrorDetail(string $raw): string
{
    $data = json_decode($raw, true);
    $text = is_array($data) ? ($data['detail'] ?? $data['message'] ?? '') : '';
    $text = is_scalar($text) ? trim((string) preg_replace('/\s+/', ' ', (string) $text)) : '';
    return $text !== '' ? ' (' . substr($text, 0, 160) . ')' : '';
}

function requestJson(string $url, string $method, array $headers, ?array $body = null, array $options = []): array
{
    // UISP can rotate the plugin app key (ucrm.json is rewritten) while a long sync is running; once seen, use the new key.
    static $freshAppKey = null;
    if ($freshAppKey !== null) {
        $headers = preg_replace('/^X-Auth-App-Key:.*$/i', 'X-Auth-App-Key: ' . $freshAppKey, $headers);
    }
    $timeout = max(5, min(300, (int) ($options['timeout'] ?? 60)));
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => $options['verifyTls'] ?? true,
        CURLOPT_SSL_VERIFYHOST => ($options['verifyTls'] ?? true) ? 2 : 0,
    ]);
    if (isset($options['auth'])) {
        curl_setopt($ch, CURLOPT_USERPWD, $options['auth']);
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, jsonEncode($body, JSON_UNESCAPED_SLASHES));
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('Request failed (' . ($error ?: 'network error') . ')');
    }
    if ($status === 401 && preg_grep('/^X-Auth-App-Key:/i', $headers)) {
        $currentKey = trim((string) (readJson(__DIR__ . '/ucrm.json')['pluginAppKey'] ?? ''));
        if ($currentKey !== '' && !in_array('X-Auth-App-Key: ' . $currentKey, $headers, true)) {
            $freshAppKey = $currentKey;
            return requestJson($url, $method, $headers, $body, $options);
        }
        throw new RuntimeException($method . ' ' . parse_url($url, PHP_URL_PATH) . ' returned HTTP 401' . httpErrorDetail($raw) . ': the CRM refused the plugin app key from ucrm.json');
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException($method . ' ' . parse_url($url, PHP_URL_PATH) . ' returned HTTP ' . $status . httpErrorDetail($raw));
    }
    if ($raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Invalid JSON from ' . parse_url($url, PHP_URL_PATH));
    }
    return $decoded;
}

function crmApiBase(array $runtime): string
{
    $url = trim((string) ($runtime['ucrmLocalUrl'] ?? ''));
    if ($url === '') {
        $url = trim((string) ($runtime['ucrmPublicUrl'] ?? ''));
    }
    $url = rtrim($url, '/');
    if ($url === '') {
        return '';
    }
    if (preg_match('~/api/v1\.0$~i', $url)) {
        return $url;
    }
    if (preg_match('~/crm$~i', $url)) {
        return $url . '/api/v1.0';
    }
    return $url . '/crm/api/v1.0';
}

function crmList(string $base, string $appKey, string $path, int $timeout = 60): array
{
    $records = [];
    for ($offset = 0; ; $offset += PAGE_SIZE) {
        $url = $base . '/' . $path . '?' . http_build_query(['limit' => PAGE_SIZE, 'offset' => $offset]);
        $page = requestJson($url, 'GET', ['Accept: application/json', 'X-Auth-App-Key: ' . $appKey], null, ['timeout' => $timeout]);
        if (!isListArray($page)) {
            throw new RuntimeException('Unexpected CRM response for ' . $path);
        }
        foreach ($page as $record) {
            $records[] = $record;
        }
        if (count($page) < PAGE_SIZE) {
            return $records;
        }
    }
}

// The router mirrors copy from: the same pick the sync makes (lowest priority, then name).
function mainRouter(array $routers): ?array
{
    $eligible = array_values(array_filter($routers, static function ($r) {
        return !empty($r['enabled']) && empty($r['paused']) && !in_array($r['syncMode'] ?? 'auto', ['read_only', 'mirror'], true);
    }));
    usort($eligible, static function ($a, $b) {
        return ((int) ($a['priority'] ?? 1) <=> (int) ($b['priority'] ?? 1)) ?: strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });
    return $eligible[0] ?? null;
}

// A mirror maps CRM plans to groups exactly like the main router, so it carries the main's plan bindings, not its own.
function withMainBindings(array $routers): array
{
    // The configured main, even while it is paused or disabled (a mirror standing in still maps plans the same way).
    $main = mainRouter($routers) ?? mainRouter(array_map(static function ($r) { return ['enabled' => true, 'paused' => false] + $r; }, $routers));
    if (!$main) return $routers;
    foreach ($routers as $i => $r) {
        if (routerRole($r, $routers) === 'mirror') $routers[$i]['planBindings'] = $main['planBindings'] ?? [];
    }
    return $routers;
}

// Routers a sync uses, main routers first: mirrors run after them so they know whether a main answered.
function syncRouters(array $routers): array
{
    $eligible = array_values(array_filter($routers, static function ($r) {
        return !empty($r['enabled']) && empty($r['paused']) && ($r['syncMode'] ?? 'auto') !== 'read_only';
    }));
    usort($eligible, static function ($a, $b) use ($routers) {
        return ((routerRole($a, $routers) !== 'main') <=> (routerRole($b, $routers) !== 'main'))
            ?: ((int) ($a['priority'] ?? 1) <=> (int) ($b['priority'] ?? 1))
            ?: strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });
    return $eligible;
}

// What the form calls a router's Role, read from the stored priority/syncMode the sync uses:
// main (syncs from CRM), mirror (copies the main router) or read_only.
function routerRole(array $router, array $routers): string
{
    $mode = (string) ($router['syncMode'] ?? 'auto');
    if ($mode === 'read_only' || $mode === 'mirror') return $mode;
    if ($mode === 'crm') return 'main';
    $main = mainRouter($routers);
    return !$main || (int) ($router['priority'] ?? 1) <= (int) ($main['priority'] ?? 1) ? 'main' : 'mirror';
}

function routerProtocol(array $router): string
{
    $p = strtolower(trim((string) ($router['protocol'] ?? 'rest_https')));
    return in_array($p, ['rest_https', 'rest_http', 'api', 'api_ssl'], true) ? $p : 'rest_https';
}

function routerDefaultPort(string $protocol): int
{
    return [
        'rest_https' => 443,
        'rest_http' => 80,
        'api' => 8728,
        'api_ssl' => 8729,
    ][$protocol] ?? 443;
}

function routerProtocolUsesTls(string $protocol): bool
{
    return $protocol === 'rest_https' || $protocol === 'api_ssl';
}

function routerProtocolLabel(string $protocol): string
{
    return [
        'rest_https' => 'HTTPS REST',
        'rest_http' => 'HTTP REST',
        'api' => 'RouterOS API',
        'api_ssl' => 'RouterOS API-SSL',
    ][$protocol] ?? 'HTTPS REST';
}

function routerRequest(string $base, string $method, string $path, string $username, string $password, bool $verifyTls, ?array $body = null, int $timeout = 60): array
{
    $url = $base . '/rest/' . ltrim($path, '/');
    return requestJson($url, $method, ['Accept: application/json', 'Content-Type: application/json'], $body, [
        'auth' => $username . ':' . $password,
        'verifyTls' => $verifyTls,
        'timeout' => $timeout,
    ]);
}

function formatBytes($bytes): string
{
    $val = is_numeric($bytes) ? (float) $bytes : 0.0;
    if ($val <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $idx = 0;
    while ($val >= 1024 && $idx < count($units) - 1) {
        $val /= 1024;
        $idx++;
    }
    return number_format($val, $idx === 0 ? 0 : 2) . ' ' . $units[$idx];
}

function routerCall(array $router, string $method, string $path, ?array $body = null, int $timeout = 60, ?string $recordId = null): array
{
    $protocol = routerProtocol($router);
    $port = (int) ($router['port'] ?? routerDefaultPort($protocol));
    $address = routerAddress((string) ($router['host'] ?? ''), $port, $protocol);
    $username = trim((string) ($router['username'] ?? ''));
    $password = (string) ($router['password'] ?? '');
    if ($username === '' || $password === '') {
        throw new RuntimeException('Configure MikroTik API credentials first');
    }

    if ($protocol === 'api' || $protocol === 'api_ssl') {
        $resolvedRouter = array_merge($router, [
            'protocol' => $protocol,
            'host' => $address['host'],
            'port' => $address['port'],
            'username' => $username,
            'password' => $password,
        ]);
        $client = RouterOsApiClient::forRouter($resolvedRouter, $timeout);
        $basePath = trim($path, '/');
        if ($method === 'GET') {
            $queryParams = [];
            if (is_array($body)) {
                foreach ($body as $qk => $qv) {
                    $qKey = (string) $qk;
                    $queryParams[(isset($qKey[0]) && $qKey[0] === '?') ? $qKey : '?' . $qKey] = $qv;
                }
            }
            return $client->command($basePath . '/print', $queryParams);
        }
        if ($method === 'PUT') {
            return $client->command($basePath . '/add', $body ?? []);
        }
        if ($method === 'PATCH') {
            return $client->command($basePath . '/set', array_merge(['.id' => (string) $recordId], $body ?? []));
        }
        if ($method === 'DELETE') {
            return $client->command($basePath . '/remove', ['.id' => (string) $recordId]);
        }
        throw new RuntimeException('Unsupported RouterOS API method: ' . $method);
    }

    $verifyTls = $protocol === 'rest_https' ? !empty($router['verifyTls']) : false;
    $fullPath = $recordId !== null ? rtrim($path, '/') . '/' . routerRecordId($recordId) : $path;
    if ($method === 'GET' && is_array($body) && $body) {
        $qs = [];
        foreach ($body as $qk => $qv) {
            $qs[ltrim((string) $qk, '?')] = is_bool($qv) ? ($qv ? 'true' : 'false') : (string) $qv;
        }
        $fullPath .= '?' . http_build_query($qs);
        $body = null;
    }
    return routerRequest($address['url'], $method, $fullPath, $username, $password, $verifyTls, $body, $timeout);
}

// Likely cause and fix for a router connection error (Test button, router list, Doctor). '' when there is no hint.
function routerErrorHint(string $error, array $router): string
{
    $protocol = routerProtocol($router);
    $port = (int) ($router['port'] ?? routerDefaultPort($protocol));
    $service = ['api' => 'api', 'api_ssl' => 'api-ssl', 'rest_http' => 'www', 'rest_https' => 'www-ssl'][$protocol] ?? 'api';
    $e = strtolower($error);
    $has = static function (string ...$needles) use ($e): bool {
        foreach ($needles as $needle) if (strpos($e, $needle) !== false) return true;
        return false;
    };
    if ($has('login failed', 'http 401', 'invalid user')) {
        return 'Check the API username and password. The router user\'s group needs the ' . ($service === 'api' || $service === 'api-ssl' ? 'api' : 'rest-api') . ', read and write policies (plus sensitive on a main router that mirrors copy from).';
    }
    if ($has('closed', 'reset', 'empty reply')) {
        return 'The router accepted the connection, then dropped it. Usually /ip service ' . $service . ' has an "available-from" list without this UISP server\'s IP, the port belongs to another service (8728 is api, 8729 is api-ssl), or the service hit max-sessions. Check with /ip service print detail.';
    }
    if ($has('refused')) {
        return 'Nothing answers on port ' . $port . '. Enable the service (/ip service enable ' . $service . '), check its port, or the NAT rule if the router is behind one.';
    }
    if ($has('read timed out')) {
        return 'The router answered but too slowly. Raise the HTTP timeout in Settings or check the router\'s CPU load.';
    }
    if ($has('timed out', 'timeout', 'no route', 'unreachable')) {
        return 'No answer from ' . ($router['host'] ?? 'the router') . '. Check the route or VPN from the UISP server to it, and that its firewall input chain accepts TCP ' . $port . ' from UISP.';
    }
    if ($has('resolve', 'getaddrinfo', 'name or service')) {
        return 'The host name does not resolve from the UISP server. Use the router\'s IP address.';
    }
    if ($has('ssl', 'tls', 'certificate')) {
        return 'TLS failed. Untick certificate verification for a self-signed certificate, or check the certificate on /ip service ' . $service . '.';
    }
    if ($has('no such command', 'http 404')) {
        return 'User Manager is missing. Install the user-manager package (RouterOS v7) on this router.';
    }
    return '';
}

// ICMP ping with the system ping command: milliseconds, -1.0 for no reply, null when ping cannot run in this container.
function pingHost(string $host): ?float
{
    if (!function_exists('exec') || preg_match('/(^|,)\s*exec\s*(,|$)/', (string) ini_get('disable_functions'))) return null;
    $output = [];
    $code = 0;
    @exec('ping -c 1 -W 2 ' . escapeshellarg($host) . ' 2>&1', $output, $code);
    $text = implode("\n", $output);
    if (preg_match('/time[=<]\s*([\d.]+)\s*ms/', $text, $m)) return (float) $m[1];
    return $code === 1 && !preg_match('/permi|not found|unknown|bad address/i', $text) ? -1.0 : null;
}

// The Test button: ping, then the TCP port, then User Manager over the API. Each step says how far the connection got.
function testRouterConnection(array $router, int $timeout): array
{
    $protocol = routerProtocol($router);
    $address = routerAddress((string) ($router['host'] ?? ''), (int) ($router['port'] ?? routerDefaultPort($protocol)), $protocol);
    $steps = [];
    $ping = pingHost($address['host']);
    if ($ping !== null) $steps[] = $ping >= 0 ? sprintf('ping %.0f ms', $ping) : 'no ping reply (ICMP may be blocked)';
    $started = microtime(true);
    $errno = 0;
    $errstr = '';
    $socket = @fsockopen($address['host'], $address['port'], $errno, $errstr, min(10, $timeout));
    if (!$socket) {
        $reason = $errstr !== '' ? $errstr : 'connection timed out';
        $steps[] = 'port ' . $address['port'] . ' unreachable (' . $reason . ')';
        return ['ok' => false, 'message' => implode('; ', $steps), 'hint' => routerErrorHint($reason, $router)];
    }
    fclose($socket);
    $steps[] = sprintf('port %d open in %.0f ms', $address['port'], (microtime(true) - $started) * 1000);
    try {
        $groups = routerCall($router, 'GET', 'user-manager/user/group', null, $timeout);
        $users = routerCall($router, 'GET', 'user-manager/user', null, $timeout);
    } catch (Throwable $e) {
        $steps[] = $e->getMessage();
        return ['ok' => false, 'message' => implode('; ', $steps), 'hint' => routerErrorHint($e->getMessage(), $router)];
    }
    return ['ok' => true, 'message' => routerProtocolLabel($protocol) . ' connected; ' . count($groups) . ' groups, ' . count($users) . ' users (' . implode('; ', $steps) . ')', 'hint' => ''];
}

function routerRecordId($id): string
{
    return str_ireplace('%2A', '*', rawurlencode((string) $id));
}

function statusPriority(string $status): int
{
    return [
        'no_service' => 0,
        'synced' => 0,
        'missing_creds' => 3,
        'error' => 4,
        'UM: no active service' => 0,
        'UM: synced' => 0,
        'UM: missing creds' => 3,
        'UM: error' => 4,
    ][$status] ?? 0;
}

// Status tag name => CRM tag ID; creates the missing ones unless $create is false.
function crmStatusTagIds(string $crmBase, string $appKey, array $settings, bool $create = true): array
{
    $timeout = (int) ($settings['httpTimeout'] ?? 60);
    $colors = [];
    foreach (pluginTagDefinitions($settings) as $def) {
        $colors[$def['name']] = $def['color'];
    }
    $tagIds = [];
    foreach (crmList($crmBase, $appKey, 'client-tags', $timeout) as $tag) {
        if (isset($colors[$tag['name'] ?? ''])) {
            $tagIds[(string) $tag['name']] = (string) $tag['id'];
        }
    }
    if (!$create) return $tagIds;
    $headers = ['Accept: application/json', 'Content-Type: application/json', 'X-Auth-App-Key: ' . $appKey];
    foreach ($colors as $name => $background) {
        if (!isset($tagIds[$name])) {
            $created = requestJson($crmBase . '/client-tags', 'POST', $headers, [
                'name' => $name, 'colorBackground' => $background, 'colorText' => '#ffffff',
            ], ['timeout' => $timeout]);
            if (!isset($created['id'])) {
                throw new RuntimeException('CRM did not return an ID for status tag ' . $name);
            }
            $tagIds[$name] = (string) $created['id'];
        }
    }
    return $tagIds;
}

function writeCrmStatusTags(string $crmBase, string $appKey, array $services, array $serviceStatuses, ?array $settings = null, ?array $clientsCache = null): array
{
    $settings = $settings ?? defaultPluginSettings();
    $timeout = (int) ($settings['httpTimeout'] ?? 60);
    $defs = pluginTagDefinitions($settings);
    $colors = array_column($defs, 'color', 'name');
    $headers = ['Accept: application/json', 'Content-Type: application/json', 'X-Auth-App-Key: ' . $appKey];
    $tagIds = crmStatusTagIds($crmBase, $appKey, $settings);

    $activeStatusByClient = [];
    $clientsWithServices = [];
    foreach ($services as $service) {
        if (!isset($service['clientId'])) continue;
        $clientId = (string) $service['clientId'];
        $clientsWithServices[$clientId] = true;
        $serviceId = (string) ($service['id'] ?? '');
        if (!isset($serviceStatuses[$serviceId])) continue;
        $statusKey = $serviceStatuses[$serviceId];
        $current = $activeStatusByClient[$clientId] ?? 'synced';
        if (statusPriority($statusKey) > statusPriority($current)) {
            $activeStatusByClient[$clientId] = $statusKey;
        } else {
            $activeStatusByClient[$clientId] = $current;
        }
    }

    $clients = $clientsCache ?? crmList($crmBase, $appKey, 'clients', $timeout);
    $ownedNames = array_keys($colors);
    $updated = 0;
    $failed = [];
    $streak = 0;
    $stopped = false;
    foreach ($clients as $client) {
        if (!isset($client['id']) || enabledValue($client['isLead'] ?? false) || enabledValue($client['isArchived'] ?? false)) {
            continue;
        }
        $clientId = (string) $client['id'];
        $currentOwned = [];
        foreach (($client['tags'] ?? []) as $tag) {
            if (is_array($tag) && in_array((string) ($tag['name'] ?? ''), $ownedNames, true)) {
                $currentOwned[(string) $tag['name']] = true;
            }
        }
        if (!isset($clientsWithServices[$clientId]) && !$currentOwned) continue;
        $targetKey = $activeStatusByClient[$clientId] ?? 'no_service';
        $target = $defs[$targetKey]['name'] ?? $defs['no_service']['name'];
        try {
            $updated += applyClientStatusTag($crmBase, $headers, $client, $target, $tagIds, $ownedNames, $timeout);
            $streak = 0;
        } catch (Throwable $e) {
            // One client failing must not leave every other client's tag stale.
            $failed[$clientId] = $e->getMessage();
            // Unless the CRM refuses everything (e.g. the app key stopped working): then stop instead of failing per client.
            if (++$streak >= 5) {
                $stopped = true;
                break;
            }
        }
    }
    return ['changed' => $updated, 'failed' => $failed, 'stopped' => $stopped];
}

// Sets one client's status tag and removes this plugin's other status tags. If a call fails, the client is re-read once:
// the tag may already be right (a webhook sync changed it after the client list was read), else it is retried from there.
function applyClientStatusTag(string $crmBase, array $headers, array $client, string $target, array $tagIds, array $ownedNames, int $timeout): int
{
    $clientUrl = $crmBase . '/clients/' . rawurlencode((string) $client['id']);
    $changed = 0;
    for ($attempt = 0; ; $attempt++) {
        $tagNames = array_map(static function ($tag) { return (string) ($tag['name'] ?? ''); }, array_filter((array) ($client['tags'] ?? []), 'is_array'));
        $owned = array_values(array_intersect($tagNames, $ownedNames));
        try {
            foreach ($owned as $name) {
                if ($name === $target || !isset($tagIds[$name])) continue;
                requestJson($clientUrl . '/remove-tag/' . rawurlencode((string) $tagIds[$name]), 'PATCH', $headers, null, ['timeout' => $timeout]);
                $changed++;
            }
            if (!in_array($target, $owned, true) && isset($tagIds[$target])) {
                requestJson($clientUrl . '/add-tag/' . rawurlencode((string) $tagIds[$target]), 'PATCH', $headers, null, ['timeout' => $timeout]);
                $changed++;
            }
            return $changed;
        } catch (Throwable $e) {
            if ($attempt > 0) throw $e;
            usleep(500000);
            $client = requestJson($clientUrl, 'GET', $headers, null, ['timeout' => $timeout]);
        }
    }
}

// Log/notice text for clients whose tag could not be set; '' when all went through.
function crmTagFailureText(array $tags): string
{
    if (!$tags['failed']) return '';
    $items = [];
    foreach (array_slice($tags['failed'], 0, 3, true) as $clientId => $message) $items[] = 'client #' . $clientId . ': ' . $message;
    $more = count($tags['failed']) - count($items);
    return ($tags['stopped'] ? 'stopped after ' . count($tags['failed']) . ' clients in a row failed (the rest keep their tag until the next sync)' : count($tags['failed']) . ' client(s) could not be re-tagged and keep their old tag until the next sync')
        . ' — ' . implode('; ', $items) . ($more > 0 ? '; and ' . $more . ' more' : '');
}

function writeSingleClientStatusTag(string $crmBase, string $appKey, string $clientId, string $targetKey, array $settings): int
{
    if ($clientId === '' || empty($settings['enableCrmTags'])) {
        return 0;
    }
    $timeout = (int) ($settings['httpTimeout'] ?? 60);
    $defs = pluginTagDefinitions($settings);
    $headers = ['Accept: application/json', 'Content-Type: application/json', 'X-Auth-App-Key: ' . $appKey];
    $client = requestJson($crmBase . '/clients/' . rawurlencode($clientId), 'GET', $headers, null, ['timeout' => $timeout]);
    if (!is_array($client) || !isset($client['id']) || enabledValue($client['isLead'] ?? false) || enabledValue($client['isArchived'] ?? false)) {
        return 0;
    }
    $tagIds = crmStatusTagIds($crmBase, $appKey, $settings);
    $target = $defs[$targetKey]['name'] ?? $defs['no_service']['name'];
    return applyClientStatusTag($crmBase, $headers, $client, $target, $tagIds, array_column($defs, 'name'), $timeout);
}

function serviceAttributes(array $service): array
{
    $values = [];
    foreach (($service['attributes'] ?? []) as $attribute) {
        if (!is_array($attribute) || !isset($attribute['value'])) {
            continue;
        }
        $value = trim((string) $attribute['value']);
        foreach ([$attribute['key'] ?? '', $attribute['name'] ?? ''] as $key) {
            $key = (string) $key;
            if ($key !== '' && $value !== '') {
                $values[$key] = $value;
                $values[strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key))] = $value;
            }
        }
    }
    return $values;
}

function saveManaged(string $path, array $managed): void
{
    $json = jsonEncode($managed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $json . PHP_EOL, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Could not save plugin ownership state');
    }
}

function saveJsonFile(string $path, array $data): void
{
    saveManaged($path, $data);
}

function routerAddress(string $input, ?int $port = null, string $protocol = 'rest_https'): array
{
    $input = trim($input);
    if ($input === '') throw new RuntimeException('Enter a MikroTik host, IP, or URL');
    $protocol = in_array($protocol, ['rest_https', 'rest_http', 'api', 'api_ssl'], true) ? $protocol : 'rest_https';
    $defaultScheme = $protocol === 'rest_http' ? 'http' : 'https';
    $url = preg_match('~^https?://~i', $input) ? $input : $defaultScheme . '://' . $input;
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)
        || empty($parts['host']) || !filter_var($url, FILTER_VALIDATE_URL)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || !in_array($parts['path'] ?? '', ['', '/', '/rest'], true)) {
        throw new RuntimeException('Enter a MikroTik host, IP, or URL without credentials or a custom path');
    }
    $resolvedPort = ($port && $port > 0) ? $port : (int) ($parts['port'] ?? routerDefaultPort($protocol));
    $outScheme = $protocol === 'rest_http' ? 'http' : 'https';
    return [
        'host' => $parts['host'],
        'port' => $resolvedPort,
        'url' => $outScheme . '://' . $parts['host'] . ':' . $resolvedPort,
    ];
}

function saveRouterList(string $root, array $routers): void
{
    saveJsonFile($root . '/data/routers.json', array_values($routers));
}

function routerList(string $root, ?array $global = null): array
{
    $path = $root . '/data/routers.json';
    if (is_file($path)) return withMainBindings(readJson($path));
    $global = $global ?? readJson($root . '/data/config.json');
    $input = trim((string) ($global['routerUrl'] ?? ''));
    if ($input === '' || empty($global['routerUsername']) || empty($global['routerPassword'])) return [];
    $legacyProtocol = stripos($input, 'http://') === 0 ? 'rest_http' : 'rest_https';
    $address = routerAddress($input, null, $legacyProtocol);
    $router = [
        'id' => 'legacy-' . substr(hash('sha256', $address['host']), 0, 8),
        'name' => 'MikroTik',
        'protocol' => $legacyProtocol,
        'host' => $address['host'],
        'port' => $address['port'],
        'username' => trim((string) $global['routerUsername']),
        'password' => (string) $global['routerPassword'],
        'verifyTls' => !in_array(strtolower((string) ($global['verifyRouterTls'] ?? '1')), ['', '0', 'false', 'no'], true),
        'enabled' => true,
        'paused' => false,
        'priority' => 1,
        'syncMode' => 'auto',
        'syncAdd' => true,
        'syncUpdate' => true,
        'syncRemove' => true,
        'notes' => '',
        'allowedPlans' => [],
    ];
    saveRouterList($root, [$router]);
    return [$router];
}

function loadManagedState(string $root, array $routers): array
{
    $data = readJson($root . '/data/managed.json');
    if (isset($data['routers']) && is_array($data['routers'])) return $data['routers'];
    if (!$data || !$routers) return [];
    // Migrate the previous single-router ownership map to its seeded router.
    return [(string) $routers[0]['id'] => $data];
}

function saveManagedState(string $root, array $state): void
{
    saveJsonFile($root . '/data/managed.json', ['routers' => $state]);
}

function loadServiceOverrides(string $root): array
{
    $path = $root . '/data/overrides.json';
    if (!is_file($path)) {
        return [];
    }
    try {
        $data = readJson($path);
        return is_array($data) ? $data : [];
    } catch (Throwable $e) {
        return [];
    }
}

function saveServiceOverrides(string $root, array $overrides): void
{
    saveJsonFile($root . '/data/overrides.json', $overrides);
}

function loadSyncDiagnostics(string $root): array
{
    $path = $root . '/data/diagnostics.json';
    if (!is_file($path)) {
        return ['globalError' => '', 'services' => []];
    }
    try {
        $data = readJson($path);
        return [
            'globalError' => (string) ($data['globalError'] ?? ''),
            'services' => isset($data['services']) && is_array($data['services']) ? $data['services'] : [],
        ];
    } catch (Throwable $e) {
        return ['globalError' => '', 'services' => []];
    }
}

function saveSyncDiagnostics(string $root, array $diagnostics): void
{
    saveJsonFile($root . '/data/diagnostics.json', [
        'globalError' => (string) ($diagnostics['globalError'] ?? ''),
        'services' => isset($diagnostics['services']) && is_array($diagnostics['services']) ? $diagnostics['services'] : [],
        'updatedAt' => gmdate('c'),
    ]);
}

function buildExportConfig(string $root, array $options = []): array
{
    $includeSettings = !array_key_exists('includeSettings', $options) || !empty($options['includeSettings']);
    $includeRouters = !array_key_exists('includeRouters', $options) || !empty($options['includeRouters']);
    $includePasswords = !array_key_exists('includePasswords', $options) || !empty($options['includePasswords']);
    $includeOverrides = !empty($options['includeOverrides']);

    $settings = pluginSettings($root);
    $manifest = is_file($root . '/manifest.json') ? readJson($root . '/manifest.json') : [];
    $pluginVersion = (string) ($manifest['information']['version'] ?? '');

    $export = [
        'format' => 'uisp-crm-userman-plugin-config',
        'schemaVersion' => 1,
        'pluginVersion' => $pluginVersion,
        'exportedAt' => gmdate('c'),
    ];
    if ($includeSettings) {
        $export['settings'] = $settings;
    }
    if ($includeRouters) {
        $routers = routerList($root, $settings);
        $cleanRouters = [];
        foreach ($routers as $r) {
            if (!is_array($r)) continue;
            $item = [
                'id' => (string) ($r['id'] ?? bin2hex(random_bytes(8))),
                'name' => (string) ($r['name'] ?? 'MikroTik'),
                'protocol' => routerProtocol($r),
                'host' => (string) ($r['host'] ?? ''),
                'port' => (int) ($r['port'] ?? routerDefaultPort(routerProtocol($r))),
                'username' => (string) ($r['username'] ?? ''),
                'verifyTls' => !empty($r['verifyTls']),
                'enabled' => !empty($r['enabled']),
                'paused' => !empty($r['paused']),
                'priority' => max(1, min(99, (int) ($r['priority'] ?? 1))),
                'syncMode' => in_array($r['syncMode'] ?? 'auto', ['auto', 'crm', 'mirror', 'read_only'], true) ? (string) $r['syncMode'] : 'auto',
                'syncAdd' => !isset($r['syncAdd']) || !empty($r['syncAdd']),
                'syncUpdate' => !isset($r['syncUpdate']) || !empty($r['syncUpdate']),
                'syncRemove' => !isset($r['syncRemove']) || !empty($r['syncRemove']),
                'notes' => (string) ($r['notes'] ?? ''),
                'allowedPlans' => parseAllowedPlans($r['allowedPlans'] ?? []),
                'planBindings' => normalizePlanBindings($r['planBindings'] ?? []),
                'role' => 'usermanager',
            ];
            if ($includePasswords) {
                $item['password'] = (string) ($r['password'] ?? '');
            }
            $cleanRouters[] = $item;
        }
        $export['routers'] = $cleanRouters;
    }
    if ($includeOverrides) {
        $export['overrides'] = loadServiceOverrides($root);
    }
    return $export;
}

function importPluginConfig(string $root, array $payload, array $options = []): array
{
    if (($payload['format'] ?? '') !== 'uisp-crm-userman-plugin-config') {
        throw new RuntimeException('Invalid configuration file: expected format "uisp-crm-userman-plugin-config".');
    }
    $importSettings = !array_key_exists('importSettings', $options) || !empty($options['importSettings']);
    $importRouters = !array_key_exists('importRouters', $options) || !empty($options['importRouters']);
    $importOverrides = !empty($options['importOverrides']);
    $keepIdentity = !array_key_exists('keepIdentity', $options) || !empty($options['keepIdentity']);
    $replaceRouters = !empty($options['replaceRouters']);

    $currentSettings = pluginSettings($root);
    $defaults = defaultPluginSettings();
    $summary = ['settingsUpdated' => false, 'routersImported' => 0, 'overridesImported' => 0];

    if ($importSettings && isset($payload['settings']) && is_array($payload['settings'])) {
        $in = $payload['settings'];
        $updates = [
            'usernameAttribute' => trim((string) ($in['usernameAttribute'] ?? '')) ?: $defaults['usernameAttribute'],
            'passwordAttribute' => trim((string) ($in['passwordAttribute'] ?? '')) ?: $defaults['passwordAttribute'],
            'enableCrmTags' => array_key_exists('enableCrmTags', $in) ? enabledValue($in['enableCrmTags']) : $defaults['enableCrmTags'],
            'tagPrefix' => trim((string) ($in['tagPrefix'] ?? $defaults['tagPrefix'])) ?: $defaults['tagPrefix'],
            'tagColorSynced' => normalizeHexColor((string) ($in['tagColorSynced'] ?? ''), $defaults['tagColorSynced']),
            'tagColorNoService' => normalizeHexColor((string) ($in['tagColorNoService'] ?? ''), $defaults['tagColorNoService']),
            'tagColorMissingCreds' => normalizeHexColor((string) ($in['tagColorMissingCreds'] ?? ''), $defaults['tagColorMissingCreds']),
            'tagColorError' => normalizeHexColor((string) ($in['tagColorError'] ?? ''), $defaults['tagColorError']),
            'dryRun' => array_key_exists('dryRun', $in) ? enabledValue($in['dryRun']) : $defaults['dryRun'],
            'adoptExistingUsers' => array_key_exists('adoptExistingUsers', $in) ? enabledValue($in['adoptExistingUsers']) : $defaults['adoptExistingUsers'],
            'suspendedAction' => normalizeLifecycleAction($in['suspendedAction'] ?? $defaults['suspendedAction'], $defaults['suspendedAction']),
            'suspendedGroup' => trim((string) ($in['suspendedGroup'] ?? '')) ?: $defaults['suspendedGroup'],
            'suspendedGraceDays' => max(0, min(90, (int) ($in['suspendedGraceDays'] ?? $defaults['suspendedGraceDays']))),
            'expireActiveWhenOverdue' => array_key_exists('expireActiveWhenOverdue', $in) ? enabledValue($in['expireActiveWhenOverdue']) : $defaults['expireActiveWhenOverdue'],
            'pausedAction' => normalizeLifecycleAction($in['pausedAction'] ?? $defaults['pausedAction'], $defaults['pausedAction']),
            'endedAction' => normalizeLifecycleAction($in['endedAction'] ?? $defaults['endedAction'], $defaults['endedAction']),
            'httpTimeout' => max(5, min(300, (int) ($in['httpTimeout'] ?? $defaults['httpTimeout']))),
            'maxLogLines' => max(50, min(5000, (int) ($in['maxLogLines'] ?? $defaults['maxLogLines']))),
        ];
        $updates['disableSuspended'] = $updates['suspendedAction'] === 'disable';
        if (!$keepIdentity) {
            $inBranch = normalizeBranchId($in['branchId'] ?? '');
            if ($inBranch !== '') $updates['branchId'] = $inBranch;
            $inToken = trim((string) ($in['webhookToken'] ?? ''));
            if ($inToken !== '' && strlen($inToken) >= 16) $updates['webhookToken'] = $inToken;
        } else {
            $updates['branchId'] = $currentSettings['branchId'];
            $updates['webhookToken'] = $currentSettings['webhookToken'];
        }
        savePluginSettings($root, $updates);
        $summary['settingsUpdated'] = true;
    }

    if ($importRouters && isset($payload['routers']) && is_array($payload['routers'])) {
        $existingRouters = routerList($root, $currentSettings);
        $existingById = [];
        $existingByKey = [];
        foreach ($existingRouters as $er) {
            if (!is_array($er)) continue;
            $eid = (string) ($er['id'] ?? '');
            if ($eid !== '') $existingById[$eid] = $er;
            $ekey = strtolower((string) ($er['name'] ?? '') . '|' . (string) ($er['host'] ?? ''));
            $existingByKey[$ekey] = $er;
        }
        $nextRouters = $replaceRouters ? [] : $existingRouters;
        foreach ($payload['routers'] as $ir) {
            if (!is_array($ir)) continue;
            $name = trim((string) ($ir['name'] ?? ''));
            $host = trim((string) ($ir['host'] ?? ''));
            $username = trim((string) ($ir['username'] ?? ''));
            if ($name === '' || $host === '' || $username === '') continue;
            $protocol = routerProtocol($ir);
            $port = max(1, min(65535, (int) ($ir['port'] ?? routerDefaultPort($protocol))));
            $addr = routerAddress($host, $port, $protocol);
            $rid = trim((string) ($ir['id'] ?? ''));
            $ekey = strtolower($name . '|' . $addr['host']);
            $prev = ($rid !== '' && isset($existingById[$rid])) ? $existingById[$rid] : ($existingByKey[$ekey] ?? null);
            $password = (string) ($ir['password'] ?? '');
            if ($password === '' && is_array($prev)) {
                $password = (string) ($prev['password'] ?? '');
            }
            $entry = [
                'id' => ($prev && !empty($prev['id'])) ? (string) $prev['id'] : ($rid !== '' ? $rid : bin2hex(random_bytes(8))),
                'name' => substr($name, 0, 80),
                'protocol' => $protocol,
                'host' => $addr['host'],
                'port' => $addr['port'],
                'username' => $username,
                'password' => $password,
                'verifyTls' => routerProtocolUsesTls($protocol) ? !empty($ir['verifyTls']) : false,
                'enabled' => !empty($ir['enabled']),
                'paused' => !empty($ir['paused']),
                'priority' => max(1, min(99, (int) ($ir['priority'] ?? 1))),
                'syncMode' => in_array($ir['syncMode'] ?? 'auto', ['auto', 'crm', 'mirror', 'read_only'], true) ? (string) $ir['syncMode'] : 'auto',
                'syncAdd' => !isset($ir['syncAdd']) || !empty($ir['syncAdd']),
                'syncUpdate' => !isset($ir['syncUpdate']) || !empty($ir['syncUpdate']),
                'syncRemove' => !isset($ir['syncRemove']) || !empty($ir['syncRemove']),
                'notes' => substr(trim((string) ($ir['notes'] ?? '')), 0, 200),
                'allowedPlans' => parseAllowedPlans($ir['allowedPlans'] ?? []),
                'planBindings' => normalizePlanBindings($ir['planBindings'] ?? []),
                'role' => 'usermanager',
            ];
            if (is_array($prev) && isset($prev['lastStatus'])) {
                $entry['lastStatus'] = $prev['lastStatus'];
                $entry['lastChecked'] = $prev['lastChecked'] ?? '';
            }
            $replaced = false;
            foreach ($nextRouters as $idx => $nr) {
                if ((string) ($nr['id'] ?? '') === $entry['id']) {
                    $nextRouters[$idx] = $entry;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $nextRouters[] = $entry;
            }
            $summary['routersImported']++;
        }
        saveRouterList($root, $nextRouters);
    }

    if ($importOverrides && isset($payload['overrides']) && is_array($payload['overrides'])) {
        $overrides = loadServiceOverrides($root);
        foreach ($payload['overrides'] as $sid => $ov) {
            if (!is_array($ov) || !ctype_digit((string) $sid)) continue;
            $mode = (string) ($ov['mode'] ?? '');
            if (!in_array($mode, ['force_active', 'force_expired'], true)) continue;
            $overrides[(string) $sid] = [
                'mode' => $mode,
                'until' => (string) ($ov['until'] ?? ''),
                'reason' => substr(trim((string) ($ov['reason'] ?? '')), 0, 160),
                'updatedBy' => (string) ($ov['updatedBy'] ?? 'import'),
                'updatedAt' => (string) ($ov['updatedAt'] ?? gmdate('c')),
            ];
            $summary['overridesImported']++;
        }
        saveServiceOverrides($root, $overrides);
    }

    return $summary;
}

function activeServiceOverride(array $overrides, string $serviceId, ?int $now = null): ?array
{
    $entry = $overrides[$serviceId] ?? null;
    if (!is_array($entry)) {
        return null;
    }
    $mode = (string) ($entry['mode'] ?? '');
    if (!in_array($mode, ['force_active', 'force_expired'], true)) {
        return null;
    }
    $until = trim((string) ($entry['until'] ?? ''));
    if ($until !== '') {
        $untilTs = strtotime($until);
        $nowTs = $now ?? time();
        if ($untilTs !== false && $untilTs <= $nowTs) {
            return null;
        }
    }
    return $entry;
}

function fetchUnpaidInvoices(string $crmBase, string $appKey, ?string $clientId = null, int $timeout = 60): array
{
    $records = [];
    for ($offset = 0; ; $offset += PAGE_SIZE) {
        $query = ['statuses' => [1, 2], 'limit' => PAGE_SIZE, 'offset' => $offset];
        if ($clientId !== null && $clientId !== '') {
            $query['clientId'] = $clientId;
        }
        $url = $crmBase . '/invoices?' . http_build_query($query);
        $page = requestJson($url, 'GET', ['Accept: application/json', 'X-Auth-App-Key: ' . $appKey], null, ['timeout' => $timeout]);
        if (!isListArray($page)) {
            return $records;
        }
        foreach ($page as $inv) {
            $records[] = $inv;
        }
        if (count($page) < PAGE_SIZE) {
            return $records;
        }
    }
}

function computeOverdueMaps(array $invoices, ?int $now = null): array
{
    $nowTs = $now ?? time();
    $byClient = [];
    $byService = [];
    foreach ($invoices as $inv) {
        if (!is_array($inv)) continue;
        $st = (int) ($inv['status'] ?? -1);
        if (!in_array($st, [1, 2], true)) continue;
        $amountToPay = isset($inv['amountToPay']) ? (float) $inv['amountToPay'] : 1.0;
        if ($amountToPay <= 0.0001) continue;
        $dueStr = trim((string) ($inv['dueDate'] ?? ''));
        if ($dueStr === '') continue;
        $dueTs = strtotime($dueStr);
        if ($dueTs === false || $dueTs >= $nowTs) continue;
        $days = (int) floor(($nowTs - $dueTs) / 86400);
        if ($days <= 0) continue;
        $cid = isset($inv['clientId']) ? (string) $inv['clientId'] : '';
        if ($cid !== '' && (!isset($byClient[$cid]) || $days > $byClient[$cid])) {
            $byClient[$cid] = $days;
        }
        foreach (($inv['items'] ?? []) as $item) {
            if (!is_array($item) || empty($item['serviceId'])) continue;
            $sid = (string) $item['serviceId'];
            if (!isset($byService[$sid]) || $days > $byService[$sid]) {
                $byService[$sid] = $days;
            }
        }
    }
    return ['byClient' => $byClient, 'byService' => $byService];
}

function serviceOverdueDays(array $service, array $overdueMaps, ?int $now = null): int
{
    $nowTs = $now ?? time();
    $sid = (string) ($service['id'] ?? '');
    $cid = (string) ($service['clientId'] ?? '');
    if ($sid !== '' && isset($overdueMaps['byService'][$sid])) {
        return (int) $overdueMaps['byService'][$sid];
    }
    if ($cid !== '' && isset($overdueMaps['byClient'][$cid])) {
        return (int) $overdueMaps['byClient'][$cid];
    }
    $suspFrom = trim((string) ($service['suspendedFrom'] ?? ''));
    if ($suspFrom !== '') {
        $ts = strtotime($suspFrom);
        if ($ts !== false && $ts < $nowTs) {
            return (int) floor(($nowTs - $ts) / 86400);
        }
    }
    return 0;
}

function resolveEffectiveLifecycle(array $service, array $settings, array $overdueMaps, array $overrides, ?int $now = null): array
{
    $status = (int) ($service['status'] ?? -1);
    $sid = (string) ($service['id'] ?? '');
    $graceDays = max(0, min(90, (int) ($settings['suspendedGraceDays'] ?? 5)));
    $expireActive = enabledValue($settings['expireActiveWhenOverdue'] ?? false);
    $overdueDays = serviceOverdueDays($service, $overdueMaps, $now);
    $override = $sid !== '' ? activeServiceOverride($overrides, $sid, $now) : null;
    $suspendedAction = normalizeLifecycleAction($settings['suspendedAction'] ?? 'group', 'group');

    // Manual override takes precedence on active/suspended/paused services
    if ($override !== null && in_array($status, [1, 3, 4, 8], true)) {
        if ($override['mode'] === 'force_active') {
            return [
                'action' => 'active',
                'overdueDays' => $overdueDays,
                'graceDays' => $graceDays,
                'inGrace' => false,
                'override' => $override,
                'reason' => 'Manual override: keep active',
            ];
        }
        if ($override['mode'] === 'force_expired') {
            return [
                'action' => 'group',
                'overdueDays' => $overdueDays,
                'graceDays' => $graceDays,
                'inGrace' => false,
                'override' => $override,
                'reason' => 'Manual override: force expired',
            ];
        }
    }

    if ($status === 1) {
        if ($expireActive && $graceDays > 0 && $overdueDays >= $graceDays) {
            return [
                'action' => $suspendedAction,
                'overdueDays' => $overdueDays,
                'graceDays' => $graceDays,
                'inGrace' => false,
                'override' => null,
                'reason' => 'Overdue ' . $overdueDays . 'd (≥ ' . $graceDays . 'd threshold)',
            ];
        }
        return [
            'action' => 'active',
            'overdueDays' => $overdueDays,
            'graceDays' => $graceDays,
            'inGrace' => $overdueDays > 0 && $graceDays > 0 && $overdueDays < $graceDays,
            'override' => null,
            'reason' => $overdueDays > 0 ? ('Overdue ' . $overdueDays . 'd') : 'Current',
        ];
    }

    if ($status === 3) {
        if ($graceDays > 0 && $overdueDays < $graceDays && $suspendedAction !== 'keep') {
            $left = $graceDays - $overdueDays;
            return [
                'action' => 'active',
                'overdueDays' => $overdueDays,
                'graceDays' => $graceDays,
                'inGrace' => true,
                'override' => null,
                'reason' => 'Suspended grace period (' . $overdueDays . 'd/' . $graceDays . 'd · ' . $left . 'd left)',
            ];
        }
        return [
            'action' => $suspendedAction,
            'overdueDays' => $overdueDays,
            'graceDays' => $graceDays,
            'inGrace' => false,
            'override' => null,
            'reason' => $graceDays > 0 ? ('Overdue ' . $overdueDays . 'd (≥ ' . $graceDays . 'd)') : 'Suspended',
        ];
    }

    if ($status === 8 || $status === 4) {
        return [
            'action' => normalizeLifecycleAction($settings['pausedAction'] ?? 'disable', 'disable'),
            'overdueDays' => $overdueDays,
            'graceDays' => $graceDays,
            'inGrace' => false,
            'override' => null,
            'reason' => 'Paused / blocked',
        ];
    }

    if ($status === 2) {
        return [
            'action' => normalizeLifecycleAction($settings['endedAction'] ?? 'remove', 'remove'),
            'overdueDays' => $overdueDays,
            'graceDays' => $graceDays,
            'inGrace' => false,
            'override' => null,
            'reason' => 'Ended',
        ];
    }

    return [
        'action' => null,
        'overdueDays' => $overdueDays,
        'graceDays' => $graceDays,
        'inGrace' => false,
        'override' => null,
        'reason' => 'Inactive',
    ];
}

function serviceLifecycleAction(int $status, array $settings): ?string
{
    if ($status === 1) return 'active';
    if ($status === 3) return normalizeLifecycleAction($settings['suspendedAction'] ?? 'group', 'group');
    if ($status === 8 || $status === 4) return normalizeLifecycleAction($settings['pausedAction'] ?? 'disable', 'disable');
    if ($status === 2) return normalizeLifecycleAction($settings['endedAction'] ?? 'remove', 'remove');
    return null;
}

function findUserManagerAccount(array $routers, string $username, int $timeout = 15, ?array $settings = null): ?array
{
    $settings = $settings ?? defaultPluginSettings();
    $username = trim($username);
    if ($username === '') return null;
    $ordered = array_values(array_filter($routers, static function ($r) {
        return !empty($r['enabled']) && empty($r['paused']);
    }));
    usort($ordered, static function ($a, $b) {
        return ((int) ($a['priority'] ?? 1) <=> (int) ($b['priority'] ?? 1)) ?: strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });
    $t = max(5, min(30, $timeout));
    $candidates = [$username];
    $lower = strtolower($username);
    if ($lower !== $username) {
        $candidates[] = $lower;
    }
    foreach ($ordered as $r) {
        try {
            $match = null;
            foreach ($candidates as $probe) {
                $rows = routerCall($r, 'GET', 'user-manager/user', ['name' => $probe], $t);
                foreach ($rows as $row) {
                    if (is_array($row) && isset($row['name']) && strcasecmp((string) $row['name'], $username) === 0) {
                        $match = $row;
                        break 2;
                    }
                }
            }
            if ($match) {
                $rawPw = (string) ($match['password'] ?? '');
                $readable = $rawPw !== '' && strpos($rawPw, '*') === false;
                $comment = (string) ($match['comment'] ?? '');
                $otherBranch = otherOwnerBranch($comment, $settings);
                $ownerBranch = parseOwnerBranch($comment);
                return [
                    'routerId' => (string) ($r['id'] ?? ''),
                    'routerName' => (string) ($r['name'] ?? 'Router'),
                    'name' => (string) $match['name'],
                    'group' => (string) ($match['group'] ?? ''),
                    'disabled' => enabledValue($match['disabled'] ?? false),
                    'password' => ($readable && $otherBranch === null) ? $rawPw : '',
                    'passwordReadable' => ($readable && $otherBranch === null),
                    'managed' => isOwnedByInstance($comment, $settings, true),
                    'ownerBranch' => $ownerBranch,
                    'otherBranch' => $otherBranch,
                ];
            }
        } catch (Throwable $e) {
            continue;
        }
    }
    return null;
}

function findDuplicateCrmUsername(string $crmBase, string $appKey, array $settings, string $username, string $excludeServiceId = '', int $timeout = 30, ?array $managedState = null): ?array
{
    $needle = strtolower(trim($username));
    if ($needle === '') return null;
    if (is_array($managedState)) {
        foreach ($managedState as $entries) {
            if (!is_array($entries)) continue;
            foreach ($entries as $sid => $entry) {
                $sidStr = (string) $sid;
                if ($excludeServiceId !== '' && $sidStr === $excludeServiceId) continue;
                $trackedUser = is_array($entry) ? trim((string) ($entry['username'] ?? '')) : '';
                if ($trackedUser !== '' && strtolower($trackedUser) === $needle) {
                    return [
                        'serviceId' => $sidStr,
                        'clientId' => '',
                        'serviceName' => 'Service #' . $sidStr,
                        'username' => $trackedUser,
                    ];
                }
            }
        }
    }
    $userKey = (string) ($settings['usernameAttribute'] ?? 'pppoe-username');
    $userKeyFolded = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $userKey));
    for ($offset = 0; ; $offset += PAGE_SIZE) {
        $url = $crmBase . '/clients/services?' . http_build_query(['limit' => PAGE_SIZE, 'offset' => $offset]);
        $page = requestJson($url, 'GET', ['Accept: application/json', 'X-Auth-App-Key: ' . $appKey], null, ['timeout' => $timeout]);
        if (!isListArray($page)) break;
        foreach ($page as $svc) {
            if (!is_array($svc) || !isset($svc['id'])) continue;
            $sid = (string) $svc['id'];
            if ($excludeServiceId !== '' && $sid === $excludeServiceId) continue;
            $status = (int) ($svc['status'] ?? -1);
            if (!in_array($status, [1, 3, 4, 8], true)) continue;
            $attrs = serviceAttributes($svc);
            $u = trim((string) ($attrs[$userKey] ?? $attrs[$userKeyFolded] ?? ''));
            if ($u !== '' && strtolower($u) === $needle) {
                return [
                    'serviceId' => $sid,
                    'clientId' => (string) ($svc['clientId'] ?? ''),
                    'serviceName' => trim((string) ($svc['name'] ?? '')) ?: ('Service #' . $sid),
                    'username' => $u,
                ];
            }
        }
        if (count($page) < PAGE_SIZE) break;
    }
    return null;
}

function crmServiceStatusLabel(int $status): string
{
    return [
        0 => 'Prepared',
        1 => 'Active',
        2 => 'Ended',
        3 => 'Suspended',
        4 => 'Prepared blocked',
        5 => 'Obsolete',
        6 => 'Deferred',
        7 => 'Quoted',
        8 => 'Paused / Inactive',
    ][$status] ?? ('Status #' . $status);
}

function formatPlanDiffs(array $oldUser, array $changes): array
{
    $diffs = [];
    foreach ($changes as $field => $newVal) {
        if ($field === 'password') {
            $diffs[] = ['field' => 'password', 'from' => '••••••', 'to' => '(updated)'];
            continue;
        }
        if ($field === 'disabled') {
            $oldBool = enabledValue($oldUser['disabled'] ?? false);
            $newBool = (bool) $newVal;
            $diffs[] = [
                'field' => 'disabled',
                'from' => $oldBool ? 'yes (disabled)' : 'no (active)',
                'to' => $newBool ? 'yes (disabled)' : 'no (active)',
            ];
            continue;
        }
        $oldStr = trim((string) ($oldUser[$field] ?? ''));
        $newStr = trim((string) $newVal);
        $diffs[] = [
            'field' => $field,
            'from' => $oldStr !== '' ? $oldStr : '(empty)',
            'to' => $newStr !== '' ? $newStr : '(empty)',
        ];
    }
    return $diffs;
}

function formatDiffSummary(array $diffs): string
{
    $parts = [];
    foreach ($diffs as $d) {
        $parts[] = $d['field'] . ': ' . $d['from'] . ' → ' . $d['to'];
    }
    return implode(' · ', $parts);
}

function syncOneRouter(string $root, array $config, array $router, array &$managedState, bool $dryRun = false, ?array $crmCache = null): array
{
    $runtime = readJson($root . '/ucrm.json');
    $settings = array_merge(defaultPluginSettings(), $config);
    $timeout = max(5, min(300, (int) ($settings['httpTimeout'] ?? 60)));
    $suspendedGroup = trim((string) ($settings['suspendedGroup'] ?? 'expired')) ?: 'expired';
    $adoptExisting = enabledValue($settings['adoptExistingUsers'] ?? true);
    $ownerTag = pluginOwnerTag($settings);
    $routerId = (string) $router['id'];
    $managed = $managedState[$routerId] ?? [];
    $protocol = routerProtocol($router);
    routerAddress((string) ($router['host'] ?? ''), (int) ($router['port'] ?? routerDefaultPort($protocol)), $protocol);
    $routerUser = trim((string) ($router['username'] ?? ''));
    $routerPassword = (string) ($router['password'] ?? '');
    $appKey = trim((string) ($runtime['pluginAppKey'] ?? ''));
    $crmBase = crmApiBase($runtime);
    if ($routerUser === '' || $routerPassword === '' || $appKey === '' || $crmBase === '') {
        throw new RuntimeException('Configure the CRM plugin and MikroTik API credentials first');
    }
    $userKey = trim((string) ($settings['usernameAttribute'] ?? 'pppoe-username')) ?: 'pppoe-username';
    $passwordKey = trim((string) ($settings['passwordAttribute'] ?? 'pppoe-password')) ?: 'pppoe-password';
    $allowedPlans = parseAllowedPlans($router['allowedPlans'] ?? []);

    $services = ($crmCache && isset($crmCache['services'])) ? $crmCache['services'] : crmList($crmBase, $appKey, 'clients/services', $timeout);
    if (!$services) {
        throw new RuntimeException('CRM returned no services; skipped sync to protect existing users');
    }
    $clients = ($crmCache && isset($crmCache['clients'])) ? $crmCache['clients'] : crmList($crmBase, $appKey, 'clients', $timeout);
    $clientNames = [];
    foreach ($clients as $client) {
        if (isset($client['id'])) {
            $clientNames[(string) $client['id']] = crmClientDisplayName($client);
        }
    }
    $plans = ($crmCache && isset($crmCache['plans'])) ? $crmCache['plans'] : crmList($crmBase, $appKey, 'service-plans', $timeout);
    $needInvoices = ((int) ($settings['suspendedGraceDays'] ?? 5)) > 0 || !empty($settings['expireActiveWhenOverdue']);
    if ($crmCache && isset($crmCache['overdueMaps'])) {
        $overdueMaps = $crmCache['overdueMaps'];
    } elseif ($needInvoices) {
        try {
            $unpaidInvoices = fetchUnpaidInvoices($crmBase, $appKey, null, $timeout);
            $overdueMaps = computeOverdueMaps($unpaidInvoices);
        } catch (Throwable $invErr) {
            $overdueMaps = ['byClient' => [], 'byService' => []];
        }
    } else {
        $overdueMaps = ['byClient' => [], 'byService' => []];
    }
    $overrides = loadServiceOverrides($root);
    $planNames = [];
    $planTypes = [];
    foreach ($plans as $plan) {
        if (isset($plan['id'])) {
            $planTypes[(string) $plan['id']] = strtolower((string) ($plan['servicePlanType'] ?? 'internet'));
            if (!empty($plan['name']) && $planTypes[(string) $plan['id']] !== 'general') {
                $planNames[(string) $plan['id']] = trim((string) $plan['name']);
            }
        }
    }
    $groups = routerCall($router, 'GET', 'user-manager/user/group', null, $timeout);
    $groupNames = [];
    foreach ($groups as $group) {
        if (!empty($group['name'])) {
            $groupNames[(string) $group['name']] = true;
        }
    }
    $routerUsers = routerCall($router, 'GET', 'user-manager/user', null, $timeout);
    $usersByName = [];
    $usersByFoldedName = [];
    foreach ($routerUsers as $user) {
        if (isset($user['name'])) {
            $usersByName[(string) $user['name']] = $user;
            $usersByFoldedName[strtolower((string) $user['name'])] = $user;
        }
    }

    $currentServices = [];
    $desired = [];
    $claimed = [];
    $serviceStatuses = [];
    $removalReasons = [];
    $planActions = [];
    $skipped = 0;
    foreach ($services as $service) {
        $status = (int) ($service['status'] ?? -1);
        if (!isset($service['id'])) {
            continue;
        }
        $serviceId = (string) $service['id'];
        $eff = resolveEffectiveLifecycle($service, $settings, $overdueMaps, $overrides);
        $lifecycle = $eff['action'];
        if ($lifecycle === null) {
            $removalReasons[$serviceId] = 'CRM service status is ' . crmServiceStatusLabel($status) . ' (not eligible for provisioning)';
            continue;
        }
        if ($lifecycle === 'remove') {
            if ($status === 2) {
                $removalReasons[$serviceId] = 'CRM service ended (endedAction = remove)';
            } elseif ($status === 3) {
                $removalReasons[$serviceId] = 'CRM service suspended (' . $eff['reason'] . '; suspendedAction = remove)';
            } elseif ($status === 8 || $status === 4) {
                $removalReasons[$serviceId] = 'CRM service ' . strtolower(crmServiceStatusLabel($status)) . ' (pausedAction = remove)';
            } else {
                $removalReasons[$serviceId] = 'Lifecycle action set to remove (' . $eff['reason'] . ')';
            }
            continue;
        }
        if ($status === 2) {
            // For ended services with keep/disable/group, only act on services already tracked by this plugin.
            if (!isset($managed[$serviceId])) {
                continue;
            }
            if ($lifecycle === 'keep') {
                $currentServices[$serviceId] = true;
                continue;
            }
        }
        $currentServices[$serviceId] = true;
        if ($status !== 2) {
            $serviceStatuses[$serviceId] = 'synced';
        }
        if (!array_key_exists('attributes', $service)) {
            $detail = requestJson($crmBase . '/clients/services/' . rawurlencode($serviceId), 'GET', [
                'Accept: application/json', 'X-Auth-App-Key: ' . $appKey,
            ], null, ['timeout' => $timeout]);
            if (($detail['clientId'] ?? null) !== ($service['clientId'] ?? null) || !isset($detail['attributes']) || !is_array($detail['attributes'])) {
                throw new RuntimeException('CRM service detail did not match service #' . $serviceId);
            }
            $service = array_merge($service, $detail);
        }
        $attributes = serviceAttributes($service);
        $username = trim((string) ($attributes[$userKey] ?? $attributes[strtolower((string) preg_replace('/[^a-z0-9]/i', '', $userKey))] ?? ''));
        $password = (string) ($attributes[$passwordKey] ?? $attributes[strtolower((string) preg_replace('/[^a-z0-9]/i', '', $passwordKey))] ?? '');
        $planId = (string) ($service['servicePlanId'] ?? '');
        $wantDisabled = $lifecycle === 'disable';
        if (($planTypes[$planId] ?? '') === 'general') {
            $serviceStatuses[$serviceId] = 'error';
            $skipped++;
            $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $username ?: '—', 'group' => '—', 'disabled' => $wantDisabled, 'detail' => 'General service plan not eligible'];
            continue;
        }
        $planName = $planNames[$planId] ?? trim((string) ($service['servicePlanName'] ?? ''));
        if ($allowedPlans && !in_array($planName, $allowedPlans, true)) {
            unset($serviceStatuses[$serviceId]);
            $skipped++;
            $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $username ?: '—', 'group' => $planName ?: '—', 'disabled' => $wantDisabled, 'detail' => 'Filtered by router plan allowlist'];
            continue;
        }
        $group = $lifecycle === 'group' ? $suspendedGroup : resolvePlanGroup($router, $planName);
        if ($username === '') {
            if ($status !== 2) $serviceStatuses[$serviceId] = 'missing_creds';
            $skipped++;
            $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => '—', 'group' => $group ?: '—', 'disabled' => $wantDisabled, 'detail' => 'Missing PPPoE username'];
            continue;
        }
        $existingRouterUser = $usersByName[$username] ?? ($adoptExisting ? ($usersByFoldedName[strtolower($username)] ?? null) : null);
        $keepExistingPassword = false;
        if ($password === '') {
            if ($adoptExisting && $existingRouterUser) {
                $pulledPw = (string) ($existingRouterUser['password'] ?? '');
                if ($pulledPw !== '' && strpos($pulledPw, '*') === false) {
                    $password = $pulledPw;
                } else {
                    $keepExistingPassword = true;
                }
            } else {
                if ($status !== 2) $serviceStatuses[$serviceId] = 'missing_creds';
                $skipped++;
                $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $username, 'group' => $group ?: '—', 'disabled' => $wantDisabled, 'detail' => 'Missing PPPoE password'];
                continue;
            }
        }
        if ($group === '' || !isset($groupNames[$group])) {
            if ($status !== 2) $serviceStatuses[$serviceId] = 'error';
            $skipped++;
            $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $username, 'group' => $group ?: '—', 'disabled' => $wantDisabled, 'detail' => 'User Manager group "' . $group . '" missing on router'];
            continue;
        }
        $normalized = strtolower($username);
        if (isset($claimed[$normalized])) {
            $otherServiceId = $claimed[$normalized];
            if (isset($desired[$otherServiceId])) {
                unset($desired[$otherServiceId]);
                $skipped++;
                $planActions[] = ['action' => 'skip', 'serviceId' => $otherServiceId, 'username' => $username, 'group' => $group, 'disabled' => $wantDisabled, 'detail' => 'Duplicate PPPoE username (conflicts with service #' . $serviceId . ')'];
            }
            $serviceStatuses[$otherServiceId] = 'error';
            if ($status !== 2) $serviceStatuses[$serviceId] = 'error';
            $skipped++;
            $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $username, 'group' => $group, 'disabled' => $wantDisabled, 'detail' => 'Duplicate PPPoE username (conflicts with service #' . $otherServiceId . ')'];
            continue;
        }
        $claimed[$normalized] = $serviceId;
        $desired[$serviceId] = [
            'username' => $username,
            'password' => $password,
            'passwordHash' => $keepExistingPassword ? '' : hash('sha256', $password),
            'keepExistingPassword' => $keepExistingPassword,
            'plan' => $planName,
            'group' => $group,
            'disabled' => $wantDisabled,
            'clientName' => $clientNames[(string) ($service['clientId'] ?? '')] ?? '',
            'lifecycleReason' => (string) ($eff['reason'] ?? ''),
        ];
    }

    $counts = ['created' => 0, 'updated' => 0, 'disabled' => 0, 'removed' => 0, 'groupBindings' => 0, 'skipped' => $skipped];
    $nextManaged = $managed;
    foreach ($desired as $serviceId => $entry) {
        $previous = $managed[$serviceId] ?? null;
        $previousName = is_array($previous) ? (string) ($previous['username'] ?? '') : '';
        $user = $usersByName[$entry['username']] ?? null;
        $foldedUser = $usersByFoldedName[strtolower($entry['username'])] ?? null;
        if (!$user && $foldedUser) {
            $foldedOther = otherOwnerBranch((string) ($foldedUser['comment'] ?? ''), $settings);
            if ($foldedOther !== null) {
                $serviceStatuses[$serviceId] = 'error';
                $counts['skipped']++;
                $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $entry['username'], 'group' => $entry['group'], 'disabled' => $entry['disabled'], 'detail' => 'Owned by another UISP branch ("' . $foldedOther . '") — skipped'];
                continue;
            }
            if ($adoptExisting || (string) ($foldedUser['name'] ?? '') === $previousName) {
                $user = $foldedUser;
            } else {
                $serviceStatuses[$serviceId] = 'error';
                $counts['skipped']++;
                $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $entry['username'], 'group' => $entry['group'], 'disabled' => $entry['disabled'], 'detail' => 'Case-insensitive conflict with existing user ' . ($foldedUser['name'] ?? '')];
                continue;
            }
        }
        if ($user) {
            $otherBranch = otherOwnerBranch((string) ($user['comment'] ?? ''), $settings);
            if ($otherBranch !== null) {
                $serviceStatuses[$serviceId] = 'error';
                $counts['skipped']++;
                $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $entry['username'], 'group' => $entry['group'], 'disabled' => $entry['disabled'], 'detail' => 'Owned by another UISP branch ("' . $otherBranch . '") — skipped'];
                continue;
            }
        }
        $expectedComment = formatOwnerComment($settings, (string) $serviceId, (string) ($entry['clientName'] ?? ''));
        $isBridgeUser = $user && isUispBridgeComment((string) ($user['comment'] ?? ''));
        if ($user && !isOwnedByInstance((string) ($user['comment'] ?? ''), $settings, true) && !$isBridgeUser && $previousName !== $entry['username'] && !$adoptExisting) {
            $serviceStatuses[$serviceId] = 'error';
            $counts['skipped']++;
            $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $entry['username'], 'group' => $entry['group'], 'disabled' => $entry['disabled'], 'detail' => 'Existing router user is not owned by this plugin (enable Adopt existing users in Settings)'];
            continue;
        }
        if (!$user && empty($router['syncAdd'])) {
            $serviceStatuses[$serviceId] = 'error';
            $counts['skipped']++;
            $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $entry['username'], 'group' => $entry['group'], 'disabled' => $entry['disabled'], 'detail' => 'Create users is disabled on this router'];
            continue;
        }
        if ($user && empty($router['syncUpdate'])) {
            if (($user['group'] ?? '') === $entry['group']) {
                $counts['groupBindings']++;
            } else {
                $serviceStatuses[$serviceId] = 'error';
            }
            $counts['skipped']++;
            $planActions[] = ['action' => 'skip', 'serviceId' => $serviceId, 'username' => $entry['username'], 'group' => $entry['group'], 'disabled' => $entry['disabled'], 'detail' => 'Update users is disabled on this router'];
            continue;
        }
        if ($user) {
            $adoptedNow = !isOwnedByInstance((string) ($user['comment'] ?? ''), $settings, true);
            $changes = [];
            if (($user['group'] ?? '') !== $entry['group']) $changes['group'] = $entry['group'];
            if (enabledValue($user['disabled'] ?? false) !== $entry['disabled']) $changes['disabled'] = $entry['disabled'];
            if (empty($entry['keepExistingPassword'])) {
                $routerPw = (string) ($user['password'] ?? '');
                $routerPwReadable = $routerPw !== '' && strpos($routerPw, '*') === false;
                $pwMatchesRouter = $routerPwReadable && $routerPw === $entry['password'];
                if (!$pwMatchesRouter && (!is_array($previous) || ($previous['passwordHash'] ?? '') !== $entry['passwordHash'])) {
                    $changes['password'] = $entry['password'];
                }
            }
            if (($user['comment'] ?? '') !== $expectedComment) $changes['comment'] = $expectedComment;
            if ($changes) {
                if (!$dryRun) {
                    routerCall($router, 'PATCH', 'user-manager/user', $changes, $timeout, (string) ($user['.id'] ?? ''));
                }
                $counts['updated']++;
                $diffs = formatPlanDiffs($user, $changes);
                $detailPrefix = $isBridgeUser ? 'Migrated from uisp-bridge' : ($adoptedNow ? 'Adopted existing UM user' : '');
                $lcReason = (string) ($entry['lifecycleReason'] ?? '');
                $noteParts = [];
                if ($detailPrefix !== '') $noteParts[] = $detailPrefix;
                if ($lcReason !== '' && $lcReason !== 'Current') $noteParts[] = $lcReason;
                $planActions[] = [
                    'action' => 'update',
                    'serviceId' => $serviceId,
                    'username' => (string) ($user['name'] ?? $entry['username']),
                    'group' => $entry['group'],
                    'disabled' => $entry['disabled'],
                    'diffs' => $diffs,
                    'detail' => ($noteParts ? implode(' · ', $noteParts) . ' — ' : '') . formatDiffSummary($diffs),
                ];
            } else {
                $planActions[] = ['action' => 'unchanged', 'serviceId' => $serviceId, 'username' => (string) ($user['name'] ?? $entry['username']), 'group' => $entry['group'], 'disabled' => $entry['disabled'], 'detail' => 'Already in sync'];
            }
            $trackedName = (string) ($user['name'] ?? $entry['username']);
        } else {
            if (!$dryRun) {
                routerCall($router, 'PUT', 'user-manager/user', [
                    'name' => $entry['username'],
                    'password' => $entry['password'],
                    'group' => $entry['group'],
                    'disabled' => $entry['disabled'],
                    'comment' => $expectedComment,
                ], $timeout);
            }
            $counts['created']++;
            $createDiffs = [
                ['field' => 'group', 'from' => '(new)', 'to' => $entry['group']],
                ['field' => 'disabled', 'from' => '(new)', 'to' => $entry['disabled'] ? 'yes (disabled)' : 'no (active)'],
            ];
            $planActions[] = [
                'action' => 'create',
                'serviceId' => $serviceId,
                'username' => $entry['username'],
                'group' => $entry['group'],
                'disabled' => $entry['disabled'],
                'diffs' => $createDiffs,
                'detail' => ($entry['disabled'] ? 'Create disabled user' : 'Create active user') . ' in group "' . $entry['group'] . '"',
            ];
            $trackedName = $entry['username'];
        }
        $counts['groupBindings']++;
        $nextManaged[$serviceId] = ['username' => $trackedName, 'passwordHash' => $entry['passwordHash'], 'plan' => $entry['plan'], 'group' => $entry['group'], 'disabled' => $entry['disabled']];
        if ($entry['disabled']) $counts['disabled']++;
        if ($previousName !== '' && strcasecmp($previousName, $trackedName) !== 0 && !isset($claimed[strtolower($previousName)])) {
            $oldUser = $usersByName[$previousName] ?? null;
            if ($oldUser && isOwnedByInstance((string) ($oldUser['comment'] ?? ''), $settings, true)) {
                if (!$dryRun) {
                    routerCall($router, 'DELETE', 'user-manager/user', null, $timeout, (string) ($oldUser['.id'] ?? ''));
                }
                $counts['removed']++;
                $planActions[] = [
                    'action' => 'remove',
                    'serviceId' => $serviceId,
                    'username' => $previousName,
                    'group' => (string) ($oldUser['group'] ?? '—'),
                    'disabled' => enabledValue($oldUser['disabled'] ?? false),
                    'diffs' => [['field' => 'username', 'from' => $previousName, 'to' => $trackedName . ' (renamed)']],
                    'detail' => 'PPPoE username renamed from "' . $previousName . '" to "' . $trackedName . '"',
                ];
            }
        }
    }

    foreach ($managed as $serviceId => $previous) {
        if (isset($currentServices[(string) $serviceId]) || isset($desired[$serviceId])) {
            continue;
        }
        if (empty($router['syncRemove'])) continue;
        $name = is_array($previous) ? (string) ($previous['username'] ?? '') : '';
        if ($name !== '' && !isset($claimed[strtolower($name)])) {
            $user = $usersByName[$name] ?? null;
            if ($user && isOwnedByInstance((string) ($user['comment'] ?? ''), $settings, true)) {
                if (!$dryRun) {
                    routerCall($router, 'DELETE', 'user-manager/user', null, $timeout, (string) ($user['.id'] ?? ''));
                }
                $counts['removed']++;
                $removeReason = $removalReasons[(string) $serviceId] ?? ('Service #' . $serviceId . ' was deleted or is no longer present in CRM');
                $planActions[] = [
                    'action' => 'remove',
                    'serviceId' => (string) $serviceId,
                    'username' => $name,
                    'group' => (string) ($user['group'] ?? '—'),
                    'disabled' => enabledValue($user['disabled'] ?? false),
                    'detail' => $removeReason,
                ];
            }
        }
        unset($nextManaged[$serviceId]);
    }
    if (!$dryRun) {
        $managedState[$routerId] = $nextManaged;
        saveManagedState($root, $managedState);
    }
    return [
        'counts' => $counts,
        'serviceStatuses' => $serviceStatuses,
        'services' => $services,
        'clients' => $clients,
        'plans' => $plans,
        'overdueMaps' => $overdueMaps,
        'crmBase' => $crmBase,
        'appKey' => $appKey,
        'plan' => $planActions,
    ];
}

// Copies one User Manager group's settings from the main router; returns 'created', 'updated' or '' (already the same).
function mirrorGroup(array $router, array $source, ?array $current, int $timeout, bool $dryRun): string
{
    $fields = array_map('strval', array_intersect_key($source, array_flip(['name', 'attributes', 'inner-auths', 'outer-auths', 'comment'])));
    if ($current === null) {
        if (!$dryRun) routerCall($router, 'PUT', 'user-manager/user/group', array_filter($fields, 'strlen'), $timeout);
        return 'created';
    }
    $changes = [];
    foreach ($fields as $key => $value) if ((string) ($current[$key] ?? '') !== $value) $changes[$key] = $value;
    if (!$changes) return '';
    if (!$dryRun) routerCall($router, 'PATCH', 'user-manager/user/group', $changes, $timeout, (string) ($current['.id'] ?? ''));
    return 'updated';
}

function mirrorRouter(string $root, array $main, array $router, array &$managedState, bool $dryRun = false, ?array $settings = null): array
{
    $settings = $settings ?? pluginSettings($root);
    $timeout = max(5, min(300, (int) ($settings['httpTimeout'] ?? 60)));
    $ownerTag = pluginOwnerTag($settings);
    $mainGroups = routerCall($main, 'GET', 'user-manager/user/group', null, $timeout);
    $mainUsers = routerCall($main, 'GET', 'user-manager/user', null, $timeout);
    $targetGroups = routerCall($router, 'GET', 'user-manager/user/group', null, $timeout);
    $targetUsers = routerCall($router, 'GET', 'user-manager/user', null, $timeout);
    $groupsByName = [];
    foreach ($targetGroups as $group) if (isset($group['name'])) $groupsByName[(string) $group['name']] = $group;
    $sourceGroups = [];
    foreach ($mainGroups as $group) if (isset($group['name'])) $sourceGroups[(string) $group['name']] = $group;
    $usersByName = [];
    foreach ($targetUsers as $user) if (isset($user['name'])) $usersByName[(string) $user['name']] = $user;
    $sourceUsers = [];
    foreach ($mainUsers as $user) if (isset($user['name'])) $sourceUsers[(string) $user['name']] = $user;

    $mainId = (string) $main['id'];
    $routerId = (string) $router['id'];
    $sourceState = $managedState[$mainId] ?? [];
    $targetState = $managedState[$routerId] ?? [];
    $allowedPlans = parseAllowedPlans($router['allowedPlans'] ?? []);
    $desiredState = [];
    $counts = ['created' => 0, 'updated' => 0, 'disabled' => 0, 'removed' => 0, 'groupBindings' => 0, 'skipped' => 0];
    $statuses = [];
    $planActions = [];
    // A mirror follows the main router's groups: missing ones are created, changed ones updated (extra ones are left alone).
    foreach ($sourceGroups as $groupName => $sourceGroup) {
        try {
            $done = mirrorGroup($router, $sourceGroup, $groupsByName[$groupName] ?? null, $timeout, $dryRun);
        } catch (Throwable $groupError) {
            $planActions[] = ['action' => 'skip', 'username' => '—', 'group' => $groupName, 'disabled' => false, 'detail' => 'Could not copy group from ' . $main['name'] . ': ' . $groupError->getMessage()];
            continue;
        }
        if ($done === '') continue;
        $groupsByName[$groupName] = $sourceGroup;
        $planActions[] = ['action' => $done === 'created' ? 'create' : 'update', 'username' => '—', 'group' => $groupName, 'disabled' => false, 'detail' => 'Group ' . $done . ' from ' . $main['name']];
    }
    foreach ($sourceState as $serviceId => $managed) {
        $name = (string) ($managed['username'] ?? '');
        $source = $sourceUsers[$name] ?? null;
        if (!$source || !isOwnedByInstance((string) ($source['comment'] ?? ''), $settings, true)) {
            $statuses[(string) $serviceId] = 'error';
            $counts['skipped']++;
            $planActions[] = ['action' => 'skip', 'serviceId' => (string) $serviceId, 'username' => $name ?: '—', 'group' => '—', 'disabled' => false, 'detail' => 'Source user missing or not owned by this branch on main router'];
            continue;
        }
        $password = (string) ($source['password'] ?? '');
        if ($password === '' || strpos($password, '*') !== false) {
            throw new RuntimeException('Backup mirroring needs the main router API user to have the sensitive policy so User Manager passwords can be read');
        }
        $sourceGroupName = (string) ($source['group'] ?? '');
        $planName = (string) ($managed['plan'] ?? '');
        // Exactly the main router's group for this user (its plan binding, or the suspended group).
        $group = $sourceGroupName !== '' ? $sourceGroupName : resolvePlanGroup($router, $planName);
        $isDisabled = enabledValue($source['disabled'] ?? false);
        if ($allowedPlans && !in_array($planName !== '' ? $planName : $group, $allowedPlans, true)) {
            $counts['skipped']++;
            $planActions[] = ['action' => 'skip', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group ?: '—', 'disabled' => $isDisabled, 'detail' => 'Filtered by router plan allowlist'];
            continue;
        }
        $sourceGroup = $sourceGroups[$sourceGroupName] ?? null;
        if (!$sourceGroup) {
            $statuses[(string) $serviceId] = 'error';
            $counts['skipped']++;
            $planActions[] = ['action' => 'skip', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group ?: '—', 'disabled' => $isDisabled, 'detail' => 'Group missing on main router'];
            continue;
        }
        if (!isset($groupsByName[$group])) {
            $statuses[(string) $serviceId] = 'error';
            $counts['skipped']++;
            $planActions[] = ['action' => 'skip', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group, 'disabled' => $isDisabled, 'detail' => 'User Manager group missing on backup router'];
            continue;
        }
        $current = $usersByName[$name] ?? null;
        if ($current) {
            $targetOther = otherOwnerBranch((string) ($current['comment'] ?? ''), $settings);
            if ($targetOther !== null) {
                $statuses[(string) $serviceId] = 'error';
                $counts['skipped']++;
                $planActions[] = ['action' => 'skip', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group, 'disabled' => $isDisabled, 'detail' => 'Backup router user is owned by another UISP branch ("' . $targetOther . '")'];
                continue;
            }
        }
        if ($current && !isOwnedByInstance((string) ($current['comment'] ?? ''), $settings, true) && !isset($targetState[$serviceId])) {
            $statuses[(string) $serviceId] = 'error';
            $counts['skipped']++;
            $planActions[] = ['action' => 'skip', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group, 'disabled' => $isDisabled, 'detail' => 'Existing backup router user is not owned by this plugin'];
            continue;
        }
        $mirrorComment = trim((string) ($source['comment'] ?? ''));
        if (!isOwnedByInstance($mirrorComment, $settings, false)) {
            $mirrorComment = formatOwnerComment($settings, (string) $serviceId);
        }
        $fields = [
            'name' => $name,
            'password' => $password,
            'group' => $group,
            'disabled' => $isDisabled,
            'comment' => $mirrorComment,
        ];
        if (isset($source['attributes'])) $fields['attributes'] = $source['attributes'];
        if (!$current) {
            if (empty($router['syncAdd'])) {
                $statuses[(string) $serviceId] = 'error';
                $counts['skipped']++;
                $planActions[] = ['action' => 'skip', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group, 'disabled' => $isDisabled, 'detail' => 'Create users is disabled on this router'];
                continue;
            }
            if (!$dryRun) {
                routerCall($router, 'PUT', 'user-manager/user', $fields, $timeout);
            }
            $counts['created']++;
            $planActions[] = ['action' => 'create', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group, 'disabled' => $isDisabled, 'detail' => 'Mirror new user from ' . $main['name']];
        } elseif (empty($router['syncUpdate'])) {
            if ((string) ($current['group'] ?? '') === $group) {
                $counts['groupBindings']++;
                $statuses[(string) $serviceId] = 'synced';
                $desiredState[(string) $serviceId] = ['username' => $name, 'passwordHash' => (string) ($managed['passwordHash'] ?? hash('sha256', $password)), 'group' => $group, 'disabled' => $isDisabled];
                $planActions[] = ['action' => 'unchanged', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group, 'disabled' => $isDisabled, 'detail' => 'Update disabled; group matches'];
                continue;
            }
            $statuses[(string) $serviceId] = 'error';
            $counts['skipped']++;
            $planActions[] = ['action' => 'skip', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group, 'disabled' => $isDisabled, 'detail' => 'Update users is disabled on this router'];
            continue;
        } else {
            $changes = [];
            foreach ($fields as $key => $value) {
                if ($key === 'name') continue;
                if ($key === 'password') {
                    if ((string) ($current[$key] ?? '') !== $value) $changes[$key] = $value;
                } elseif ((string) ($current[$key] ?? '') !== (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value)) {
                    $changes[$key] = $value;
                }
            }
            if ($changes) {
                if (!$dryRun) {
                    routerCall($router, 'PATCH', 'user-manager/user', $changes, $timeout, (string) ($current['.id'] ?? ''));
                }
                $counts['updated']++;
                $mirrorDiffs = formatPlanDiffs($current, $changes);
                $planActions[] = [
                    'action' => 'update',
                    'serviceId' => (string) $serviceId,
                    'username' => $name,
                    'group' => $group,
                    'disabled' => $isDisabled,
                    'diffs' => $mirrorDiffs,
                    'detail' => 'Mirror from ' . $main['name'] . ' — ' . formatDiffSummary($mirrorDiffs),
                ];
            } else {
                $planActions[] = ['action' => 'unchanged', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => $group, 'disabled' => $isDisabled, 'detail' => 'Already in sync'];
            }
        }
        $counts['groupBindings']++;
        if ($isDisabled) $counts['disabled']++;
        $desiredState[(string) $serviceId] = ['username' => $name, 'passwordHash' => (string) ($managed['passwordHash'] ?? hash('sha256', $password)), 'group' => $group, 'disabled' => $isDisabled];
        $statuses[(string) $serviceId] = 'synced';
    }
    if (!empty($router['syncRemove'])) {
        foreach ($targetState as $serviceId => $managed) {
            if (isset($desiredState[(string) $serviceId])) continue;
            $name = (string) ($managed['username'] ?? '');
            $current = $usersByName[$name] ?? null;
            if ($current && isOwnedByInstance((string) ($current['comment'] ?? ''), $settings, true)) {
                if (!$dryRun) {
                    routerCall($router, 'DELETE', 'user-manager/user', null, $timeout, (string) ($current['.id'] ?? ''));
                }
                $counts['removed']++;
                $planActions[] = ['action' => 'remove', 'serviceId' => (string) $serviceId, 'username' => $name, 'group' => (string) ($current['group'] ?? '—'), 'disabled' => enabledValue($current['disabled'] ?? false), 'detail' => 'No longer present on main router (' . $main['name'] . ')'];
            }
        }
        if (!$dryRun) {
            $managedState[$routerId] = $desiredState;
        }
    } elseif (!$dryRun) {
        $managedState[$routerId] = array_merge($targetState, $desiredState);
    }
    if (!$dryRun) {
        saveManagedState($root, $managedState);
    }
    return ['counts' => $counts, 'serviceStatuses' => $statuses, 'plan' => $planActions];
}

function migrateUispBridge(string $root, array $router, bool $dryRun = false): array
{
    $lockHandle = null;
    if (!$dryRun) {
        $lockHandle = @fopen($root . '/data/sync.lock', 'c+');
        if ($lockHandle) {
            @flock($lockHandle, LOCK_EX);
        }
    }
    try {
        return migrateUispBridgeUnlocked($root, $router, $dryRun);
    } finally {
        if ($lockHandle) {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }
    }
}

function migrateUispBridgeUnlocked(string $root, array $router, bool $dryRun = false): array
{
    $settings = pluginSettings($root);
    $runtime = readJson($root . '/ucrm.json');
    $appKey = trim((string) ($runtime['pluginAppKey'] ?? ''));
    $crmBase = crmApiBase($runtime);
    if ($appKey === '' || $crmBase === '') {
        throw new RuntimeException('CRM API configuration is missing.');
    }
    $timeout = max(5, min(300, (int) ($settings['httpTimeout'] ?? 60)));
    $routers = routerList($root, $settings);
    $managedState = loadManagedState($root, $routers);
    $routerId = (string) $router['id'];
    $managed = $managedState[$routerId] ?? [];

    $services = crmList($crmBase, $appKey, 'clients/services', $timeout);
    $clients = crmList($crmBase, $appKey, 'clients', $timeout);
    $plans = crmList($crmBase, $appKey, 'service-plans', $timeout);
    $routerUsers = routerCall($router, 'GET', 'user-manager/user', null, $timeout);

    $clientNames = [];
    foreach ($clients as $c) {
        if (isset($c['id'])) $clientNames[(string) $c['id']] = crmClientDisplayName($c);
    }
    $planNames = [];
    foreach ($plans as $p) {
        if (isset($p['id']) && !empty($p['name'])) $planNames[(string) $p['id']] = trim((string) $p['name']);
    }
    $userKey = (string) $settings['usernameAttribute'];
    $userKeyFolded = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $userKey));

    $servicesById = [];
    $servicesByUsername = [];
    foreach ($services as $svc) {
        if (!is_array($svc) || !isset($svc['id'])) continue;
        $sid = (string) $svc['id'];
        $attrs = serviceAttributes($svc);
        $crmUser = trim((string) ($attrs[$userKey] ?? $attrs[$userKeyFolded] ?? ''));
        $servicesById[$sid] = [
            'id' => $sid,
            'clientId' => (string) ($svc['clientId'] ?? ''),
            'clientName' => $clientNames[(string) ($svc['clientId'] ?? '')] ?? '',
            'planName' => $planNames[(string) ($svc['servicePlanId'] ?? '')] ?? trim((string) ($svc['servicePlanName'] ?? '')),
            'username' => $crmUser,
        ];
        if ($crmUser !== '') {
            $servicesByUsername[strtolower($crmUser)] = $sid;
        }
    }

    $counts = ['found' => 0, 'migrated' => 0, 'skipped' => 0];
    $items = [];
    foreach ($routerUsers as $u) {
        if (!is_array($u) || !isset($u['name'])) continue;
        $comment = (string) ($u['comment'] ?? '');
        if (!isUispBridgeComment($comment)) continue;
        $counts['found']++;
        $uname = (string) $u['name'];
        $svcId = parseCommentServiceId($comment);
        $bridgeClient = parseBridgeClientName($comment);

        $matchedSvc = null;
        if ($svcId !== null && isset($servicesById[$svcId])) {
            $candidate = $servicesById[$svcId];
            $userMatch = $candidate['username'] !== '' && strcasecmp($candidate['username'], $uname) === 0;
            $nameMatch = $bridgeClient !== '' && $candidate['clientName'] !== '' && strcasecmp($candidate['clientName'], $bridgeClient) === 0;
            if ($userMatch || $nameMatch) {
                $matchedSvc = $candidate;
            }
        }
        if (!$matchedSvc && isset($servicesByUsername[strtolower($uname)])) {
            $matchedSvc = $servicesById[$servicesByUsername[strtolower($uname)]];
        }

        if (!$matchedSvc) {
            $counts['skipped']++;
            continue;
        }

        $sid = $matchedSvc['id'];
        $displayName = $matchedSvc['clientName'] !== '' ? $matchedSvc['clientName'] : $bridgeClient;
        $newComment = formatOwnerComment($settings, $sid, $displayName);
        if (!$dryRun) {
            routerCall($router, 'PATCH', 'user-manager/user', ['comment' => $newComment], $timeout, (string) ($u['.id'] ?? ''));
            $rawPw = (string) ($u['password'] ?? '');
            $pwHash = ($rawPw !== '' && strpos($rawPw, '*') === false) ? hash('sha256', $rawPw) : '';
            $managed[$sid] = [
                'username' => $uname,
                'passwordHash' => $pwHash,
                'plan' => $matchedSvc['planName'],
                'group' => (string) ($u['group'] ?? ''),
                'disabled' => enabledValue($u['disabled'] ?? false),
            ];
        }
        $counts['migrated']++;
        if (count($items) < 50) {
            $items[] = [
                'username' => $uname,
                'serviceId' => $sid,
                'clientName' => $displayName,
                'group' => (string) ($u['group'] ?? ''),
                'oldComment' => $comment,
                'newComment' => $newComment,
            ];
        }
    }

    if (!$dryRun && $counts['migrated'] > 0) {
        $managedState[$routerId] = $managed;
        saveManagedState($root, $managedState);
    }
    return ['counts' => $counts, 'items' => $items, 'dryRun' => $dryRun];
}

function syncSingleService(string $root, string $serviceId, ?bool $dryRunOverride = null): array
{
    $lockHandle = @fopen($root . '/data/sync.lock', 'c+');
    if ($lockHandle) {
        @flock($lockHandle, LOCK_EX);
    }
    try {
        return syncSingleServiceUnlocked($root, $serviceId, $dryRunOverride);
    } finally {
        if ($lockHandle) {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }
    }
}

function syncSingleServiceUnlocked(string $root, string $serviceId, ?bool $dryRunOverride = null): array
{
    $settings = pluginSettings($root);
    $dryRun = $dryRunOverride !== null ? $dryRunOverride : !empty($settings['dryRun']);
    $routers = routerList($root, $settings);
    if (!$routers) throw new RuntimeException('No MikroTik routers configured.');
    $eligible = syncRouters($routers);
    if (!$eligible) throw new RuntimeException('No enabled, unpaused routers available.');

    $runtime = readJson($root . '/ucrm.json');
    $appKey = trim((string) ($runtime['pluginAppKey'] ?? ''));
    $crmBase = crmApiBase($runtime);
    if ($appKey === '' || $crmBase === '') throw new RuntimeException('CRM API configuration is missing.');
    $timeout = max(5, min(300, (int) ($settings['httpTimeout'] ?? 60)));
    $headers = ['Accept: application/json', 'X-Auth-App-Key: ' . $appKey];
    $managedState = loadManagedState($root, $routers);
    $adoptExisting = enabledValue($settings['adoptExistingUsers'] ?? true);
    $suspendedGroup = trim((string) ($settings['suspendedGroup'] ?? 'expired')) ?: 'expired';
    $userKey = (string) $settings['usernameAttribute'];
    $passKey = (string) $settings['passwordAttribute'];
    $userKeyFolded = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $userKey));
    $passKeyFolded = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $passKey));

    $service = null;
    $serviceDeleted = false;
    try {
        $service = requestJson($crmBase . '/clients/services/' . rawurlencode($serviceId), 'GET', $headers, null, ['timeout' => $timeout]);
    } catch (Throwable $e) {
        if (strpos($e->getMessage(), 'HTTP 404') !== false) {
            $serviceDeleted = true;
        } else {
            throw $e;
        }
    }

    $out = ['dryRun' => $dryRun, 'created' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => 0, 'serviceId' => $serviceId];
    $clientId = (!$serviceDeleted && is_array($service)) ? (string) ($service['clientId'] ?? '') : '';
    $clientName = '';
    if ($clientId !== '') {
        try {
            $clientObj = requestJson($crmBase . '/clients/' . rawurlencode($clientId), 'GET', $headers, null, ['timeout' => $timeout]);
            if (is_array($clientObj)) $clientName = crmClientDisplayName($clientObj);
        } catch (Throwable $e) {
            $clientName = '';
        }
    }
    $planName = '';
    $isGeneralPlan = false;
    if (!$serviceDeleted && is_array($service)) {
        $planId = (string) ($service['servicePlanId'] ?? '');
        $planName = trim((string) ($service['servicePlanName'] ?? ''));
        if ($planId !== '') {
            $plans = crmList($crmBase, $appKey, 'service-plans', $timeout);
            foreach ($plans as $p) {
                if ((string) ($p['id'] ?? '') === $planId) {
                    $isGeneralPlan = strtolower((string) ($p['servicePlanType'] ?? 'internet')) === 'general';
                    if (!empty($p['name'])) $planName = trim((string) $p['name']);
                    break;
                }
            }
        }
    }

    $status = (!$serviceDeleted && is_array($service)) ? (int) ($service['status'] ?? -1) : 2;
    $overdueMaps = ['byClient' => [], 'byService' => []];
    $needInvoices = ((int) ($settings['suspendedGraceDays'] ?? 5)) > 0 || !empty($settings['expireActiveWhenOverdue']);
    if (!$serviceDeleted && $clientId !== '' && $needInvoices) {
        try {
            $unpaid = fetchUnpaidInvoices($crmBase, $appKey, $clientId, $timeout);
            $overdueMaps = computeOverdueMaps($unpaid);
        } catch (Throwable $invErr) {
            $overdueMaps = ['byClient' => [], 'byService' => []];
        }
    }
    $overrides = loadServiceOverrides($root);
    $eff = (!$serviceDeleted && is_array($service))
        ? resolveEffectiveLifecycle($service, $settings, $overdueMaps, $overrides)
        : ['action' => 'remove'];
    $lifecycle = $serviceDeleted ? 'remove' : $eff['action'];
    $attrs = (!$serviceDeleted && is_array($service)) ? serviceAttributes($service) : [];
    $username = trim((string) ($attrs[$userKey] ?? $attrs[$userKeyFolded] ?? ''));
    $password = (string) ($attrs[$passKey] ?? $attrs[$passKeyFolded] ?? '');

    $serviceIssues = [];
    $serviceStatus = ($lifecycle === null || $lifecycle === 'remove' || ($status === 2 && $lifecycle === 'keep')) ? 'no_service' : 'synced';
    $routerFailed = false;
    // The main router sets the tag status; while every main is down, the first mirror that answers stands in.
    // Other mirrors' issues are still recorded as reasons.
    $baseStatus = $serviceStatus;
    $source = null; // the router that answered as main; mirrors copy missing groups from it

    foreach ($eligible as $router) {
        $rid = (string) $router['id'];
        $rname = (string) ($router['name'] ?? 'Router');
        $isMain = routerRole($router, $routers) === 'main';
        $isPrimary = $isMain || $source === null;
        if (!$isMain && $isPrimary) $serviceStatus = $baseStatus; // standing in: the down main's error no longer applies
        $statusBeforeRouter = $serviceStatus;
        $threw = false;
        $managed = $managedState[$rid] ?? [];
        $previous = $managed[$serviceId] ?? null;
        $previousName = is_array($previous) ? (string) ($previous['username'] ?? '') : '';

        // Helper to remove previous tracked user on this router
        $removePrevious = function () use ($router, $previousName, $settings, $timeout, $dryRun, &$out, &$managed, $serviceId): void {
            if (empty($router['syncRemove'])) return;
            if ($previousName !== '') {
                $rows = routerCall($router, 'GET', 'user-manager/user', ['name' => $previousName], $timeout);
                $oldUser = $rows[0] ?? null;
                if (is_array($oldUser) && isOwnedByInstance((string) ($oldUser['comment'] ?? ''), $settings, true)) {
                    if (!$dryRun) {
                        routerCall($router, 'DELETE', 'user-manager/user', null, $timeout, (string) ($oldUser['.id'] ?? ''));
                    }
                    $out['removed']++;
                }
            }
            unset($managed[$serviceId]);
        };

        try {
            if ($lifecycle === null || $lifecycle === 'remove') {
                if ($previous !== null) $removePrevious();
                if (!$dryRun) $managedState[$rid] = $managed;
                continue;
            }
            if ($status === 2 && ($previous === null || $lifecycle === 'keep')) {
                continue;
            }
            $allowedPlans = parseAllowedPlans($router['allowedPlans'] ?? []);
            if ($isGeneralPlan) {
                $out['skipped']++;
                $serviceStatus = 'error';
                $serviceIssues[] = $rname . ': General service plan is not eligible for User Manager';
                continue;
            }
            if ($allowedPlans && !in_array($planName, $allowedPlans, true)) {
                $out['skipped']++;
                continue;
            }
            $group = $lifecycle === 'group' ? $suspendedGroup : resolvePlanGroup($router, $planName);
            if ($username === '') {
                $out['skipped']++;
                if (statusPriority('missing_creds') > statusPriority($serviceStatus)) $serviceStatus = 'missing_creds';
                $serviceIssues[] = $rname . ': Missing PPPoE username (' . $userKey . ')';
                continue;
            }
            if ($group === '') {
                $out['skipped']++;
                $serviceStatus = 'error';
                $serviceIssues[] = $rname . ': Service plan has no User Manager group mapping';
                continue;
            }
            // Check group exists (single filtered query!)
            $groupRows = routerCall($router, 'GET', 'user-manager/user/group', ['name' => $group], $timeout);
            if (!$groupRows && !$isMain && $source !== null) {
                // Mirrors follow the main router's groups.
                $groupRows = routerCall($source, 'GET', 'user-manager/user/group', ['name' => $group], $timeout);
                if ($groupRows) mirrorGroup($router, $groupRows[0], null, $timeout, $dryRun);
            }
            if (!$groupRows) {
                $out['skipped']++;
                $serviceStatus = 'error';
                $serviceIssues[] = $rname . ': User Manager group "' . $group . '" does not exist on router (map it in Routers → Bindings)';
                continue;
            }
            // Check target user (single filtered query!)
            $userRows = routerCall($router, 'GET', 'user-manager/user', ['name' => $username], $timeout);
            $user = $userRows[0] ?? null;
            if (is_array($user)) {
                $otherBr = otherOwnerBranch((string) ($user['comment'] ?? ''), $settings);
                if ($otherBr !== null) {
                    $out['skipped']++;
                    $serviceStatus = 'error';
                    $serviceIssues[] = $rname . ': Username "' . $username . '" is owned by another UISP branch ("' . $otherBr . '")';
                    continue;
                }
            }
            $keepExistingPw = false;
            $effectivePw = $password;
            if ($effectivePw === '') {
                if ($adoptExisting && is_array($user)) {
                    $rpw = (string) ($user['password'] ?? '');
                    if ($rpw !== '' && strpos($rpw, '*') === false) $effectivePw = $rpw;
                    else $keepExistingPw = true;
                } else {
                    $out['skipped']++;
                    if (statusPriority('missing_creds') > statusPriority($serviceStatus)) $serviceStatus = 'missing_creds';
                    $serviceIssues[] = $rname . ': Missing PPPoE password (' . $passKey . ')';
                    continue;
                }
            }
            $wantDisabled = $lifecycle === 'disable';
            $expectedComment = formatOwnerComment($settings, $serviceId, $clientName);
            $pwHash = $keepExistingPw ? '' : hash('sha256', $effectivePw);

            if (is_array($user)) {
                $isBridge = isUispBridgeComment((string) ($user['comment'] ?? ''));
                if (!isOwnedByInstance((string) ($user['comment'] ?? ''), $settings, true) && !$isBridge && $previousName !== $username && !$adoptExisting) {
                    $out['skipped']++;
                    $serviceStatus = 'error';
                    $serviceIssues[] = $rname . ': Existing router user "' . $username . '" is not owned by this plugin (enable Adopt existing users in Settings)';
                    continue;
                }
                if (empty($router['syncUpdate'])) {
                    $out['skipped']++;
                    if (($user['group'] ?? '') !== $group) {
                        $serviceStatus = 'error';
                        $serviceIssues[] = $rname . ': Update users is disabled on this router';
                    }
                    continue;
                }
                $changes = [];
                if (($user['group'] ?? '') !== $group) $changes['group'] = $group;
                if (enabledValue($user['disabled'] ?? false) !== $wantDisabled) $changes['disabled'] = $wantDisabled;
                if (!$keepExistingPw) {
                    $rpw = (string) ($user['password'] ?? '');
                    $pwMatches = ($rpw !== '' && strpos($rpw, '*') === false && $rpw === $effectivePw);
                    if (!$pwMatches && (!is_array($previous) || ($previous['passwordHash'] ?? '') !== $pwHash)) {
                        $changes['password'] = $effectivePw;
                    }
                }
                if (($user['comment'] ?? '') !== $expectedComment) $changes['comment'] = $expectedComment;
                if ($changes) {
                    if (!$dryRun) routerCall($router, 'PATCH', 'user-manager/user', $changes, $timeout, (string) ($user['.id'] ?? ''));
                    $out['updated']++;
                }
                $trackedName = (string) ($user['name'] ?? $username);
            } else {
                if (empty($router['syncAdd'])) {
                    $out['skipped']++;
                    $serviceStatus = 'error';
                    $serviceIssues[] = $rname . ': Create users is disabled on this router';
                    continue;
                }
                if (!$dryRun) {
                    routerCall($router, 'PUT', 'user-manager/user', [
                        'name' => $username,
                        'password' => $effectivePw,
                        'group' => $group,
                        'disabled' => $wantDisabled,
                        'comment' => $expectedComment,
                    ], $timeout);
                }
                $out['created']++;
                $trackedName = $username;
            }

            if ($previousName !== '' && strcasecmp($previousName, $trackedName) !== 0) {
                $removePrevious();
            }
            $managed[$serviceId] = [
                'username' => $trackedName,
                'passwordHash' => $pwHash,
                'plan' => $planName,
                'group' => $group,
                'disabled' => $wantDisabled,
            ];
            if (!$dryRun) $managedState[$rid] = $managed;
        } catch (Throwable $routerErr) {
            $threw = true;
            $routerFailed = true;
            $serviceStatus = 'error';
            $serviceIssues[] = $rname . ': ' . $routerErr->getMessage();
        } finally {
            // Runs on every `continue` inside the try too, so mirror skips/errors never change the status.
            if (!$isPrimary) $serviceStatus = $statusBeforeRouter;
            elseif (!$threw && $source === null) $source = $router;
        }
    }

    if (!$dryRun) {
        saveManagedState($root, $managedState);
        $diagnostics = loadSyncDiagnostics($root);
        if ($serviceIssues) {
            $diagnostics['services'][$serviceId] = [
                'serviceId' => $serviceId,
                'clientId' => $clientId,
                'username' => $username,
                'status' => $serviceStatus,
                'reasons' => array_values(array_unique($serviceIssues)),
                'updatedAt' => gmdate('c'),
            ];
        } else {
            unset($diagnostics['services'][$serviceId]);
        }
        if (!$routerFailed) {
            $diagnostics['globalError'] = '';
        }
        saveSyncDiagnostics($root, $diagnostics);

        // Always keep this client's CRM status tag up to date immediately
        if (!empty($settings['enableCrmTags']) && $clientId !== '') {
            try {
                $clientServices = requestJson(
                    $crmBase . '/clients/services?' . http_build_query(['clientId' => $clientId, 'limit' => 200]),
                    'GET',
                    $headers,
                    null,
                    ['timeout' => $timeout]
                );
                $clientTagKey = null;
                foreach ($clientServices as $cs) {
                    if (!is_array($cs) || !isset($cs['id'])) continue;
                    $csid = (string) $cs['id'];
                    $csStatus = (int) ($cs['status'] ?? -1);
                    $csEff = resolveEffectiveLifecycle($cs, $settings, $overdueMaps, $overrides);
                    if ($csEff['action'] === null || $csEff['action'] === 'remove' || ($csStatus === 2 && $csEff['action'] === 'keep')) {
                        continue;
                    }
                    if ($csid === $serviceId) {
                        $stKey = $serviceStatus;
                    } elseif (isset($diagnostics['services'][$csid]['status'])) {
                        $stKey = (string) $diagnostics['services'][$csid]['status'];
                    } else {
                        $csAttrs = serviceAttributes($cs);
                        $csU = trim((string) ($csAttrs[$userKey] ?? $csAttrs[$userKeyFolded] ?? ''));
                        $csP = (string) ($csAttrs[$passKey] ?? $csAttrs[$passKeyFolded] ?? '');
                        if ($csU === '' || ($csP === '' && !$adoptExisting)) {
                            $stKey = 'missing_creds';
                        } else {
                            $trackedAny = false;
                            foreach ($eligible as $er) {
                                if (isset($managedState[(string) $er['id']][$csid])) {
                                    $trackedAny = true;
                                    break;
                                }
                            }
                            $stKey = $trackedAny ? 'synced' : 'error';
                        }
                    }
                    if ($clientTagKey === null || statusPriority($stKey) > statusPriority($clientTagKey)) {
                        $clientTagKey = $stKey;
                    }
                }
                $out['crmTagsUpdated'] = writeSingleClientStatusTag(
                    $crmBase,
                    $appKey,
                    $clientId,
                    $clientTagKey ?? 'no_service',
                    $settings
                );
            } catch (Throwable $tagErr) {
                $out['crmTagError'] = $tagErr->getMessage();
            }
        }
    }
    $out['serviceStatus'] = $serviceStatus;
    $out['issues'] = $serviceIssues;
    return $out;
}

function syncPlugin(string $root, ?string $targetRouterId = null, ?bool $dryRunOverride = null): array
{
    $lockHandle = @fopen($root . '/data/sync.lock', 'c+');
    if ($lockHandle) {
        @flock($lockHandle, LOCK_EX);
    }
    try {
        return syncPluginUnlocked($root, $targetRouterId, $dryRunOverride);
    } finally {
        if ($lockHandle) {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }
    }
}

// The Fix tags button: re-tags every client from what a sync would report for the main router right now. It is a dry
// run, so no router changes; while every main is down, the first mirror that answers decides, as in a sync.
function fixCrmTags(string $root): array
{
    $lockHandle = @fopen($root . '/data/sync.lock', 'c+');
    if (!$lockHandle) throw new RuntimeException('Cannot open data/sync.lock.');
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        throw new RuntimeException('A sync is running. Try Fix tags again when it finishes; the sync updates tags too.');
    }
    try {
        $settings = pluginSettings($root);
        if (empty($settings['enableCrmTags'])) throw new RuntimeException('CRM status tags are turned off in Settings.');
        $routers = routerList($root, $settings);
        $managedState = loadManagedState($root, $routers);
        $lastError = null;
        foreach (syncRouters($routers) as $router) {
            try {
                $result = syncOneRouter($root, $settings, $router, $managedState, true);
            } catch (Throwable $e) {
                $lastError = $e;
                continue;
            }
            return writeCrmStatusTags($result['crmBase'], $result['appKey'], $result['services'], $result['serviceStatuses'], $settings, $result['clients'] ?? null);
        }
        throw new RuntimeException('No router could be read' . ($lastError ? ': ' . $lastError->getMessage() : '.'));
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}

// Webhooks only enqueue here, so a slow or hung router never holds CRM PHP workers or webhook delivery.
function queueWebhookSync(string $root, string $serviceId): void
{
    if (file_put_contents($root . '/data/webhook-queue.txt', $serviceId . "\n", FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Could not write the webhook sync queue');
    }
}

function takeWebhookQueue(string $root): array
{
    $handle = @fopen($root . '/data/webhook-queue.txt', 'c+');
    if (!$handle) return [];
    flock($handle, LOCK_EX);
    $ids = array_values(array_unique(array_filter(array_map('trim', explode("\n", (string) stream_get_contents($handle))))));
    ftruncate($handle, 0);
    flock($handle, LOCK_UN);
    fclose($handle);
    return $ids;
}

// At most one process drains; others return at once. Items queued while a manual sync holds the lock wait for the next webhook or scheduled run.
function drainWebhookQueue(string $root): void
{
    $queuePath = $root . '/data/webhook-queue.txt';
    do {
        $lockHandle = @fopen($root . '/data/sync.lock', 'c+');
        if (!$lockHandle) return;
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return;
        }
        try {
            while ($ids = takeWebhookQueue($root)) {
                $settings = pluginSettings($root);
                // A burst (e.g. a billing run suspending many services) is cheaper as one full sync than N single syncs.
                $jobs = (in_array('*', $ids, true) || count($ids) > 20) ? ['*'] : $ids;
                foreach ($jobs as $id) {
                    $scope = $id === '*' ? '' : 'svc#' . $id . ' ';
                    try {
                        $counts = $id === '*' ? syncPluginUnlocked($root) : syncSingleServiceUnlocked($root, $id);
                        appendPluginLog($root, sprintf(
                            '%s [WEBHOOK] %s%sSync complete: %d created, %d updated, %d removed, %d skipped%s',
                            gmdate('c'),
                            !empty($counts['dryRun']) ? '[DRY-RUN] ' : '',
                            $scope,
                            $counts['created'],
                            $counts['updated'],
                            $counts['removed'],
                            $counts['skipped'],
                            !empty($counts['crmTagError']) ? '. CRM status tags failed: ' . $counts['crmTagError'] : ''
                        ), $settings);
                    } catch (Throwable $error) {
                        appendPluginLog($root, gmdate('c') . ' [WEBHOOK] ' . $scope . 'Sync failed: ' . $error->getMessage(), $settings);
                    }
                }
            }
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
        // Re-check: something may have been queued after the last take but before the unlock.
        clearstatcache(true, $queuePath);
    } while (@filesize($queuePath) > 0);
}

function syncPluginUnlocked(string $root, ?string $targetRouterId = null, ?bool $dryRunOverride = null): array
{
    $settings = pluginSettings($root);
    $dryRun = $dryRunOverride !== null ? $dryRunOverride : !empty($settings['dryRun']);
    $routers = routerList($root, $settings);
    if (!$routers) throw new RuntimeException('Add an enabled MikroTik User Manager router in the router manager first');
    $managedState = loadManagedState($root, $routers);
    $eligible = $targetRouterId !== null
        ? array_values(array_filter($routers, function ($router) use ($targetRouterId) {
            return (string) $router['id'] === $targetRouterId && !empty($router['enabled']) && ($router['syncMode'] ?? 'auto') !== 'read_only';
        }))
        : syncRouters($routers);
    if (!$eligible) throw new RuntimeException('No enabled, unpaused User Manager routers are available');
    $forceDirect = $targetRouterId !== null;
    // The router mirrors copy: the first main router that synced, or while every main is down, the first mirror that did.
    $source = null;
    $standIn = '';
    $mainErrors = [];
    $out = [
        'dryRun' => $dryRun,
        'created' => 0,
        'updated' => 0,
        'disabled' => 0,
        'removed' => 0,
        'groupBindings' => 0,
        'skipped' => 0,
        'crmTagsUpdated' => 0,
        'routerResults' => [],
        'routerPlans' => [],
    ];
    $allStatuses = [];
    $services = null;
    $clients = null;
    $crmCache = null;
    $crmBase = '';
    $appKey = '';
    // CRM tags follow the main router (or the mirror standing in for it); other mirrors never mark a client as an error.
    $seenServices = [];
    $routerErrors = [];
    $diagByService = [];
    foreach ($eligible as $router) {
        $id = (string) $router['id'];
        $isMain = routerRole($router, $routers) === 'main';
        $isPrimary = $isMain || (!$forceDirect && $source === null);
        try {
            if (!$forceDirect && !$isMain && $source !== null) {
                $result = mirrorRouter($root, $source, $router, $managedState, $dryRun, $settings);
                $counts = $result['counts'];
                $routerStatuses = $result['serviceStatuses'];
                $modeLabel = 'mirror';
            } else {
                $result = syncOneRouter($root, $settings, $router, $managedState, $dryRun, $crmCache);
                $counts = $result['counts'];
                $routerStatuses = $result['serviceStatuses'];
                $modeLabel = $isMain || $forceDirect ? 'crm' : 'acting main';
                if ($isPrimary && $source === null) {
                    $source = $router;
                    if (!$isMain) $standIn = (string) $router['name'];
                }
                if ($crmCache === null && isset($result['services'], $result['clients'], $result['plans'])) {
                    $crmCache = [
                        'services' => $result['services'],
                        'clients' => $result['clients'],
                        'plans' => $result['plans'],
                        'overdueMaps' => $result['overdueMaps'] ?? ['byClient' => [], 'byService' => []],
                    ];
                }
                if ($services === null) {
                    $services = $result['services'];
                    $clients = $result['clients'] ?? null;
                    $crmBase = $result['crmBase'];
                    $appKey = $result['appKey'];
                }
            }
            foreach ($counts as $key => $value) if (isset($out[$key])) $out[$key] += (int) $value;
            foreach ($routerStatuses as $serviceId => $tag) {
                $seenServices[$serviceId] = true;
                if (!$isPrimary) continue;
                if (!isset($allStatuses[$serviceId]) || statusPriority($tag) > statusPriority($allStatuses[$serviceId])) $allStatuses[$serviceId] = $tag;
            }
            foreach (($result['plan'] ?? []) as $act) {
                if (($act['action'] ?? '') !== 'skip') continue;
                $asid = (string) ($act['serviceId'] ?? '');
                if ($asid === '') continue;
                $ast = $routerStatuses[$asid] ?? '';
                if (!in_array($ast, ['error', 'missing_creds'], true)) continue;
                if (!isset($diagByService[$asid])) {
                    $diagByService[$asid] = [
                        'serviceId' => $asid,
                        'username' => (string) ($act['username'] ?? ''),
                        'status' => $ast,
                        'reasons' => [],
                        'updatedAt' => gmdate('c'),
                    ];
                } elseif (statusPriority($ast) > statusPriority($diagByService[$asid]['status'])) {
                    $diagByService[$asid]['status'] = $ast;
                }
                $reasonText = (string) $router['name'] . ': ' . (string) ($act['detail'] ?? 'Skipped');
                if (!in_array($reasonText, $diagByService[$asid]['reasons'], true)) {
                    $diagByService[$asid]['reasons'][] = $reasonText;
                }
            }
            $prefix = ($dryRun ? 'dry-run — ' : 'ok — ') . ($modeLabel === 'acting main' ? 'acting main (main router down): ' : '');
            $statusLine = sprintf('%s%d created, %d updated, %d removed', $prefix, $counts['created'] ?? 0, $counts['updated'] ?? 0, $counts['removed'] ?? 0);
            $out['routerResults'][$router['name']] = $statusLine;
            $out['routerPlans'][$id] = [
                'id' => $id,
                'name' => (string) $router['name'],
                'mode' => $modeLabel,
                'counts' => $counts,
                'actions' => $result['plan'] ?? [],
                'error' => '',
            ];
            if (!$dryRun) {
                $router['lastStatus'] = $statusLine;
                $router['lastChecked'] = gmdate('c');
            }
        } catch (Throwable $error) {
            if ($isMain) $mainErrors[] = (string) $router['name'];
            $routerErrors[] = (string) $router['name'] . ': ' . $error->getMessage();
            $statusLine = 'error — ' . $error->getMessage();
            $out['routerResults'][$router['name']] = $statusLine;
            $out['routerPlans'][$id] = [
                'id' => $id,
                'name' => (string) $router['name'],
                'mode' => 'error',
                'counts' => ['created' => 0, 'updated' => 0, 'disabled' => 0, 'removed' => 0, 'groupBindings' => 0, 'skipped' => 0],
                'actions' => [],
                'error' => $error->getMessage(),
            ];
            if (!$dryRun) {
                $router['lastStatus'] = $statusLine;
                $router['lastChecked'] = gmdate('c');
            }
        }
        if (!$dryRun) {
            foreach ($routers as &$savedRouter) if ((string) $savedRouter['id'] === $id) $savedRouter = $router;
            unset($savedRouter);
        }
    }
    if (!$dryRun) {
        saveRouterList($root, $routers);
        if ($standIn !== '') {
            appendPluginLog($root, gmdate('c') . ' [FAILOVER] ' . implode(', ', $mainErrors) . ' down; ' . $standIn . ' synced from CRM as acting main and CRM tags follow it.', $settings);
        } elseif (!$forceDirect && $mainErrors) {
            // One of several main routers failed while another worked: its users are missing there, so flag them.
            foreach (array_keys($seenServices) as $serviceId) $allStatuses[$serviceId] = 'error';
        }
        if ($services) {
            $clientIdBySvc = [];
            foreach ($services as $sRow) {
                if (isset($sRow['id'], $sRow['clientId'])) {
                    $clientIdBySvc[(string) $sRow['id']] = (string) $sRow['clientId'];
                }
            }
            foreach ($diagByService as $dsid => &$dEntry) {
                $dEntry['clientId'] = $clientIdBySvc[$dsid] ?? '';
                // Per-service syncs read this status back for the client tag, so it must follow the main tier too.
                $dEntry['status'] = $allStatuses[$dsid] ?? $dEntry['status'];
            }
            unset($dEntry);
        }
        saveSyncDiagnostics($root, [
            'globalError' => implode(' | ', $routerErrors),
            'services' => $diagByService,
        ]);
        // Skip tags when no router synced as main (all down, or a push to a mirror) instead of resetting every client.
        if (!empty($settings['enableCrmTags']) && $services && $crmBase && $appKey && $source !== null && $allStatuses) {
            try {
                $tags = writeCrmStatusTags($crmBase, $appKey, $services, $allStatuses, $settings, $clients);
                $out['crmTagsUpdated'] = $tags['changed'];
                if ($tags['failed']) $out['crmTagError'] = crmTagFailureText($tags);
            } catch (Throwable $tagError) {
                $out['crmTagError'] = $tagError->getMessage();
            }
        }
    }
    return $out;
}

// Settings → Doctor. Each row: label, status (ok|warn|error|info), detail, and optional fix (handled by public.php doctor-fix).
function runDoctor(string $root, array $settings, array $runtime, array $routers): array
{
    $rows = [];
    $add = static function (string $label, string $status, string $detail, string $fix = '') use (&$rows): void {
        $rows[] = ['label' => $label, 'status' => $status, 'detail' => $detail, 'fix' => $fix];
    };

    is_writable($root . '/data')
        ? $add('Data folder', 'ok', 'data/ is writable.')
        : $add('Data folder', 'error', 'The plugin cannot write to data/, so syncs cannot save their state. Fix the plugin folder permissions on the UISP server.');

    is_file($root . '/data/settings.json')
        ? $add('Settings file', 'ok', 'Settings are kept in data/settings.json, so UISP rewriting config.json cannot reset them.')
        : $add('Settings file', 'warn', 'Settings only exist in data/config.json, which UISP can rewrite (that is how a branch ID gets lost).', 'settings-file');

    isAutoBranchId((string) $settings['branchId'])
        ? $add('Branch ID', 'warn', '"' . $settings['branchId'] . '" was generated automatically. Enter your real branch ID in the form below and save.')
        : $add('Branch ID', 'ok', 'Router users are stamped ' . pluginOwnerTag($settings) . '.' . ($settings['formerBranchIds']
            ? ' Users stamped ' . implode(', ', $settings['formerBranchIds']) . ' (IDs this CRM used before) are also this CRM\'s and get re-stamped.'
            : ''));

    // Users another branch owns are never touched (several CRMs can share one User Manager). The last sync lists them.
    $otherBranches = [];
    foreach ((loadSyncDiagnostics($root)['services'] ?? []) as $diag) {
        foreach ((array) ($diag['reasons'] ?? []) as $reason) {
            if (preg_match('/another UISP branch \("([^"]+)"\)/', (string) $reason, $m)) $otherBranches[$m[1]][(string) ($diag['serviceId'] ?? '')] = true;
        }
    }
    foreach ($otherBranches as $branch => $services) {
        $add('Branch "' . $branch . '"', 'warn', count($services) . ' service(s) skipped: the router already has their username, stamped by branch "' . $branch . '". If another CRM uses that branch, leave it: change the PPPoE username in one CRM. If this CRM used that ID before, Fix claims it and the next sync re-stamps those users as "' . $settings['branchId'] . '".', 'claim-branch:' . $branch);
    }

    // --- Sanity checks: configuration that connects fine but still makes syncs skip or fail. ---
    $userAttr = (string) $settings['usernameAttribute'];
    $passAttr = (string) $settings['passwordAttribute'];
    $fold = static function (string $key): string { return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key)); };
    if ($fold($userAttr) === $fold($passAttr)) {
        $add('Attribute names', 'error', 'The PPPoE username and password use the same CRM attribute ("' . $userAttr . '"). Set two different attributes in the form below.');
    }
    $routerKeys = [];
    foreach ($routers as $r) {
        if (empty($r['enabled'])) continue;
        $key = strtolower(trim((string) ($r['host'] ?? ''))) . ':' . (int) ($r['port'] ?? routerDefaultPort(routerProtocol($r)));
        if (isset($routerKeys[$key])) {
            $add('Duplicate router', 'warn', '"' . ($r['name'] ?? 'Router') . '" and "' . $routerKeys[$key] . '" both point to ' . $key . ', so that router gets every change twice. Disable or delete one in the Routers tab.');
        } else {
            $routerKeys[$key] = (string) ($r['name'] ?? 'Router');
        }
    }
    $diagnostics = loadSyncDiagnostics($root);
    $issueCount = count($diagnostics['services']);
    if ($diagnostics['globalError'] !== '') {
        $add('Last sync', 'warn', 'Router errors: ' . $diagnostics['globalError']);
    } elseif ($issueCount > 0) {
        $add('Last sync', 'warn', $issueCount . ' service(s) had problems in the last sync. The Overview tab lists each one and why.');
    } else {
        $add('Last sync', 'ok', 'No service problems recorded.');
    }

    $planNames = null; // CRM plans that need a User Manager group; stays null if the CRM can't be read
    $appKey = trim((string) ($runtime['pluginAppKey'] ?? ''));
    $crmBase = crmApiBase($runtime);
    if ($appKey === '' || $crmBase === '') {
        $add('CRM API', 'error', 'ucrm.json has no CRM URL or plugin app key. Try disabling and re-enabling the plugin in System → Plugins.');
    } else {
        try {
            $tagIds = crmStatusTagIds($crmBase, $appKey, ['httpTimeout' => 10] + $settings, false);
            $add('CRM API', 'ok', 'The CRM accepts the plugin app key.');
            $missing = count(pluginTagDefinitions($settings)) - count($tagIds);
            if (empty($settings['enableCrmTags'])) {
                $add('CRM status tags', 'info', 'Status tagging is turned off.');
            } elseif ($missing > 0) {
                $add('CRM status tags', 'warn', $missing . ' status tag(s) do not exist in the CRM yet. Creating them also proves the app key can write.', 'crm-tags');
            } else {
                $add('CRM status tags', 'ok', 'All status tags exist in the CRM.');
            }

            // Same matching as the sync: attribute key or name, exact or folded, service attributes only.
            $attrKeys = [];
            foreach (crmList($crmBase, $appKey, 'custom-attributes', 10) as $attr) {
                $type = strtolower((string) ($attr['attributeType'] ?? ''));
                if ($type !== '' && $type !== 'service') continue;
                foreach ([(string) ($attr['key'] ?? ''), (string) ($attr['name'] ?? '')] as $k) {
                    $attrKeys[$k] = true;
                    $attrKeys[$fold($k)] = true;
                }
            }
            $missingAttrs = array_values(array_filter([$userAttr, $passAttr], static function ($k) use ($attrKeys, $fold) {
                return !isset($attrKeys[$k]) && !isset($attrKeys[$fold($k)]);
            }));
            $missingAttrs
                ? $add('CRM attributes', 'error', 'The CRM has no service attribute "' . implode('" or "', $missingAttrs) . '", so every service looks like it has no PPPoE login. Create it in System → Other → Custom attributes, or correct the name in the form below.')
                : $add('CRM attributes', 'ok', 'Service attributes "' . $userAttr . '" and "' . $passAttr . '" exist.');

            $planNames = [];
            foreach (crmList($crmBase, $appKey, 'service-plans', 10) as $plan) {
                $planName = trim((string) ($plan['name'] ?? ''));
                if ($planName !== '' && strtolower((string) ($plan['servicePlanType'] ?? 'internet')) !== 'general' && empty($plan['archived'])) {
                    $planNames[] = $planName;
                }
            }
        } catch (Throwable $e) {
            $add('CRM API', 'error', $e->getMessage() . (strpos($e->getMessage(), '401') !== false ? '. Try disabling and re-enabling the plugin in System → Plugins, then run the Doctor again.' : ''));
        }
    }

    $queued = count(array_filter(explode("\n", (string) @file_get_contents($root . '/data/webhook-queue.txt'))));
    $lock = @fopen($root . '/data/sync.lock', 'c+');
    $syncRunning = $lock && !flock($lock, LOCK_EX | LOCK_NB);
    if ($lock) {
        if (!$syncRunning) flock($lock, LOCK_UN);
        fclose($lock);
    }
    if ($queued === 0) {
        $add('Webhook queue', 'ok', 'No webhook syncs waiting.' . ($syncRunning ? ' A sync is running now.' : ''));
    } elseif ($syncRunning) {
        $add('Webhook queue', 'info', $queued . ' service(s) queued; the sync running now will process them.');
    } else {
        $add('Webhook queue', 'warn', $queued . ' service(s) from webhooks are waiting and nothing is processing them.', 'webhook-queue');
    }
    function_exists('fastcgi_finish_request')
        ? $add('Webhook isolation', 'ok', 'Webhooks are answered before syncing, so slow routers never hold up the CRM.')
        : $add('Webhook isolation', 'warn', 'PHP here cannot finish a request early, so CRM webhook delivery waits for each sync.');

    $active = array_filter($routers, static function ($r) {
        return !empty($r['enabled']) && empty($r['paused']) && ($r['syncMode'] ?? 'auto') !== 'read_only';
    });
    if (!$active) $add('Routers', 'error', 'No enabled, unpaused router can sync. Add or resume one in the Routers tab.');
    $usesSuspendGroup = in_array('group', [$settings['suspendedAction'], $settings['pausedAction'], $settings['endedAction']], true);
    $mainGroups = []; // mirrors copy these, so they do not count as missing there
    $byMainFirst = $routers;
    usort($byMainFirst, static function ($a, $b) use ($routers) {
        return (routerRole($a, $routers) !== 'main') <=> (routerRole($b, $routers) !== 'main');
    });
    foreach ($byMainFirst as $r) {
        $name = (string) ($r['name'] ?? 'Router');
        if (empty($r['enabled']) || !empty($r['paused'])) {
            $add('Router: ' . $name, 'info', 'Disabled or paused, so it is skipped.');
            continue;
        }
        $role = str_replace('_', '-', routerRole($r, $routers));
        $started = microtime(true);
        try {
            $groups = array_column(routerCall($r, 'GET', 'user-manager/user/group', null, 5), 'name');
            if ($role === 'main' && !$mainGroups) $mainGroups = $groups;
            if ($role === 'mirror') $groups = array_merge($groups, $mainGroups);
            $add('Router: ' . $name . ' (' . $role . ')', 'ok', sprintf('User Manager answered in %.1fs.', microtime(true) - $started) . ($role === 'mirror' ? ' Groups and users are copied from the main router.' : ''));
            if ($planNames !== null && $role !== 'read-only') {
                // Groups each plan maps to on this router (bindings and plan allowlist applied), plus the suspend group if used.
                $allowed = parseAllowedPlans($r['allowedPlans'] ?? []);
                $needed = [];
                foreach ($planNames as $planName) {
                    if (!$allowed || in_array($planName, $allowed, true)) $needed[] = resolvePlanGroup($r, $planName);
                }
                if ($usesSuspendGroup) $needed[] = (string) $settings['suspendedGroup'];
                $missingGroups = array_values(array_diff(array_unique(array_filter($needed)), $groups));
                $missingGroups
                    ? $add('Groups on ' . $name, $role === 'main' ? 'error' : 'warn', count($missingGroups) . ' User Manager group(s) missing: ' . implode(', ', array_slice($missingGroups, 0, 8)) . (count($missingGroups) > 8 ? ', …' : '') . '. Services on those plans are skipped here. Create the groups on the router or map the plans in Routers → Bindings.')
                    : $add('Groups on ' . $name, 'ok', 'Every active CRM plan has its User Manager group.');
            }
        } catch (Throwable $e) {
            $add('Router: ' . $name . ' (' . $role . ')', $role === 'main' ? 'error' : 'warn', rtrim(trim($e->getMessage() . '. ' . routerErrorHint($e->getMessage(), $r))) . ($role === 'main'
                ? ' While it is down, an enabled mirror takes over as main and CRM tags follow it; with no mirror, clients keep their last tag.'
                : ' CRM tags are not affected; only this router misses updates.'));
        }
    }
    return $rows;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $root = __DIR__;
    try {
        $settings = pluginSettings($root);
        $counts = syncPlugin($root);
        $modePrefix = !empty($counts['dryRun']) ? '[DRY-RUN] ' : '';
        $line = sprintf(
            "%s %sSync complete: %d created, %d updated, %d group bindings, %d suspended, %d ended removed, %d skipped, %d CRM tag changes\n",
            gmdate('c'),
            $modePrefix,
            $counts['created'],
            $counts['updated'],
            $counts['groupBindings'],
            $counts['disabled'],
            $counts['removed'],
            $counts['skipped'],
            $counts['crmTagsUpdated'] ?? 0
        );
        if (!empty($counts['crmTagError'])) $line .= gmdate('c') . ' CRM status tags failed: ' . $counts['crmTagError'] . "\n";
        appendPluginLog($root, $line, $settings);
        echo $line;
        drainWebhookQueue($root);
    } catch (Throwable $error) {
        $line = gmdate('c') . ' Sync failed: ' . $error->getMessage() . "\n";
        appendPluginLog($root, $line);
        echo $line;
        exit(1);
    }
}
