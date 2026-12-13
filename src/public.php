<?php

// SPDX-License-Identifier: GPL-2.0-only

declare(strict_types=1);

require_once __DIR__ . '/main.php';

// no-transform stops Cloudflare injecting its analytics beacon (blocked by the CRM's CSP) or rewriting our inline JS;
// no-store keeps pages that show PPPoE passwords and CSRF tokens out of caches.
header('Cache-Control: no-store, no-transform');

$root = __DIR__;
$runtime = readJson($root . '/ucrm.json');

// --- Real-Time UISP CRM Webhook Endpoint (runs before admin cookie auth) ---
if (!empty($_GET['webhook'])) {
    header('Content-Type: application/json; charset=utf-8');
    $settings = pluginSettings($root);
    $providedToken = (string) ($_GET['token'] ?? '');
    $expectedToken = (string) ($settings['webhookToken'] ?? '');
    if ($expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        http_response_code(403);
        echo jsonEncode(['status' => 'error', 'message' => 'Invalid webhook token']);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(200);
        echo jsonEncode(['status' => 'ok', 'message' => 'UISP User Manager webhook endpoint ready']);
        exit;
    }
    $rawBody = (string) file_get_contents('php://input');
    $payload = json_decode($rawBody, true);
    if (!is_array($payload)) {
        http_response_code(400);
        echo jsonEncode(['status' => 'error', 'message' => 'Invalid JSON payload']);
        exit;
    }
    $eventName = (string) ($payload['eventName'] ?? '');
    $changeType = (string) ($payload['changeType'] ?? '');
    if ($eventName === 'test' || $changeType === 'test') {
        appendPluginLog($root, gmdate('c') . ' [WEBHOOK] Test event received — connection verified.', $settings);
        echo jsonEncode(['status' => 'ok', 'event' => 'test']);
        exit;
    }
    // Only sync on service.* events to avoid feedback loops when writeCrmStatusTags updates client tags (client.edit)
    $isRelevant = strpos($eventName, 'service.') === 0;
    if (!$isRelevant) {
        echo jsonEncode(['status' => 'ignored', 'event' => $eventName]);
        exit;
    }
    $entityServiceId = (string) ($payload['entityId'] ?? $payload['extraData']['entity']['id'] ?? $payload['entity']['id'] ?? '');
    try {
        queueWebhookSync($root, $entityServiceId !== '' && ctype_digit($entityServiceId) ? $entityServiceId : '*');
    } catch (Throwable $err) {
        appendPluginLog($root, gmdate('c') . ' [WEBHOOK ' . $eventName . '] Queue failed: ' . $err->getMessage(), $settings);
        http_response_code(500);
        echo jsonEncode(['status' => 'error', 'message' => $err->getMessage()]);
        exit;
    }
    echo jsonEncode(['status' => 'queued', 'event' => $eventName]);
    // Answer the CRM now; router work runs after the response is sent.
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    // No time limit: being killed mid-sync could leave created users untracked. Only one drainer ever runs.
    @set_time_limit(0);
    drainWebhookQueue($root);
    exit;
}

function detectRouterSourceCidr(string $host, int $port, string $protocol = 'rest_https'): string
{
    $address = routerAddress($host, $port, $protocol);
    $socketHost = filter_var($address['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
        ? '[' . $address['host'] . ']'
        : $address['host'];
    $socket = @stream_socket_client('udp://' . $socketHost . ':' . $address['port'], $errno, $error, 2);
    if (!$socket) throw new RuntimeException('Could not detect the UISP source address for this router: ' . ($error ?: 'route unavailable'));
    $localEndpoint = stream_socket_get_name($socket, false);
    fclose($socket);
    $localIp = $localEndpoint ? parse_url('udp://' . $localEndpoint, PHP_URL_HOST) : false;
    if (!$localIp || !filter_var($localIp, FILTER_VALIDATE_IP)) throw new RuntimeException('Could not read the local address selected for this router.');
    return $localIp . (filter_var($localIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '/128' : '/32');
}

// --- UISP CRM Admin Session Verification ---
$crmBases = [];
foreach (['ucrmLocalUrl', 'ucrmPublicUrl'] as $key) {
    $url = trim((string) ($runtime[$key] ?? ''));
    if ($url !== '') {
        $url = rtrim($url, '/');
        $crmBases[] = preg_match('~/crm$~i', $url) ? $url . '/current-user' : $url . '/crm/current-user';
    }
}
$crmBases = array_values(array_unique($crmBases));
$cookies = [];
foreach (explode(';', (string) ($_SERVER['HTTP_COOKIE'] ?? '')) as $cookie) {
    $pair = explode('=', trim($cookie), 2);
    $name = trim($pair[0] ?? '');
    $value = trim($pair[1] ?? '');
    if (in_array($name, ['nms-crm-php-session-id', 'nms-session'], true)
        && $value !== '' && !preg_match('/[\r\n;]/', $value)) {
        $cookies[$name] = $name . '=' . $value;
    }
}
foreach (['nms-crm-php-session-id', 'nms-session'] as $name) {
    if (!isset($cookies[$name]) && !empty($_COOKIE[$name])) {
        $value = (string) $_COOKIE[$name];
        if (!preg_match('/[\r\n;]/', $value)) $cookies[$name] = $name . '=' . $value;
    }
}
$requiredCookies = ['nms-crm-php-session-id', 'nms-session'];
$hasSessionCookies = count(array_intersect($requiredCookies, array_keys($cookies))) === count($requiredCookies);
$user = [];
if ($crmBases && $hasSessionCookies) {
    foreach ($crmBases as $userUrl) {
        $curl = curl_init($userUrl);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Cookie: ' . implode('; ', array_values($cookies))],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($response !== false && $status >= 200 && $status < 300) {
            $decoded = json_decode($response, true);
            if (is_array($decoded)) $user = $decoded;
        }
        if ($user) break;
    }
}
$permissions = $user['permissions'] ?? [];
if (!$hasSessionCookies || !$crmBases || !$user || !isset($user['userId'])) {
    http_response_code(403);
    exit('Could not verify your UISP CRM session. Open this page from the CRM menu and reload it.');
}
if (!empty($user['isClient']) || !is_array($permissions)) {
    http_response_code(403);
    exit('CRM client accounts cannot manage MikroTik routers.');
}
$canManagePlugins = in_array('edit', [
    $permissions['system/plugins'] ?? '',
    $permissions['system/settings'] ?? '',
    $permissions['system/security/groups_and_permissions'] ?? '',
], true);
$canEditServiceCreds = $canManagePlugins || (($permissions['clients/services'] ?? '') === 'edit');
$widgetMode = (string) ($_GET['widget'] ?? $_POST['widgetMode'] ?? '');
$widgetClientId = trim((string) ($_GET['_clientId'] ?? $_POST['clientId'] ?? ''));
$widgetServiceId = trim((string) ($_GET['_serviceId'] ?? $_POST['serviceId'] ?? ''));
if ($widgetMode === '') {
    if ($widgetServiceId !== '') $widgetMode = 'service';
    elseif ($widgetClientId !== '') $widgetMode = 'client';
}
$isClientWidget = in_array($widgetMode, ['client', 'service'], true);
if (!$isClientWidget && !$canManagePlugins) {
    http_response_code(403);
    exit('Your CRM account needs edit access to System → Plugins, System → Settings, or Groups and Permissions to manage MikroTik routers.');
}

session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$csrf = (string) $_SESSION['csrf'];
// Release the session file lock so a slow router call doesn't block this user's other plugin pages and widgets.
session_write_close();

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$validTabs = ['overview', 'routers', 'pppoe', 'users', 'preview', 'logs', 'settings'];
$tab = (string) ($_GET['tab'] ?? 'overview');
if (isset($_GET['edit']) || isset($_GET['bindings']) || isset($_GET['new'])) {
    $tab = 'routers';
}
if (!in_array($tab, $validTabs, true)) {
    $tab = 'overview';
}

$settings = pluginSettings($root);
$routers = routerList($root, $settings);
$managedState = loadManagedState($root, $routers);
$syncDiagnostics = loadSyncDiagnostics($root);
$notice = (string) ($_GET['notice'] ?? '');
$error = '';
$previewResult = null;
$previewTarget = (string) ($_POST['target'] ?? $_GET['target'] ?? 'all');
$liveUsers = null;
$liveUsersRouter = null;
$liveUsersError = '';
$bridgeMigrationResult = null;
$bridgeMigrationRouter = null;

// Handle log download (GET)
if ($tab === 'logs' && !empty($_GET['download'])) {
    if (!$canManagePlugins) {
        http_response_code(403);
        exit('Permission denied.');
    }
    $logPath = $root . '/data/plugin.log';
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="uisp-userman-sync.log"');
    if (is_file($logPath)) {
        readfile($logPath);
    }
    exit;
}

// Handle config export download (GET)
if ($tab === 'settings' && !empty($_GET['export'])) {
    if (!$canManagePlugins) {
        http_response_code(403);
        exit('Permission denied.');
    }
    $fromForm = !empty($_GET['exportForm']);
    $exportData = buildExportConfig($root, [
        'includeSettings' => $fromForm ? !empty($_GET['includeSettings']) : (!isset($_GET['includeSettings']) || enabledValue($_GET['includeSettings'])),
        'includeRouters' => $fromForm ? !empty($_GET['includeRouters']) : (!isset($_GET['includeRouters']) || enabledValue($_GET['includeRouters'])),
        'includePasswords' => $fromForm ? !empty($_GET['includePasswords']) : (!isset($_GET['includePasswords']) || enabledValue($_GET['includePasswords'])),
        'includeOverrides' => !empty($_GET['includeOverrides']) && enabledValue($_GET['includeOverrides']),
    ]);
    $branchSlug = preg_replace('/[^a-z0-9._-]+/i', '-', (string) ($settings['branchId'] ?? 'plugin')) ?: 'plugin';
    $filename = 'uisp-userman-config-' . $branchSlug . '-' . gmdate('Y-m-d') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo jsonEncode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit;
}

// --- POST Handlers ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Invalid request token. Reload this page and try again.');
    }
    $action = (string) ($_POST['action'] ?? 'save');
    $widgetActions = ['widget-lookup-um', 'widget-save-creds', 'widget-save-override', 'widget-sync'];
    if (!$canManagePlugins && !in_array($action, $widgetActions, true)) {
        http_response_code(403);
        exit('Your CRM account needs edit access to System → Plugins, System → Settings, or Groups and Permissions for this action.');
    }
    $returnTab = in_array($_POST['return_tab'] ?? '', $validTabs, true) ? (string) $_POST['return_tab'] : $tab;
    $id = (string) ($_POST['id'] ?? '');
    $index = null;
    foreach ($routers as $i => $router) {
        if ((string) ($router['id'] ?? '') === $id) $index = $i;
    }

    try {
        if ($action === 'widget-lookup-um') {
            header('Content-Type: application/json; charset=utf-8');
            try {
                if (!$canEditServiceCreds) {
                    throw new RuntimeException('Permission denied.');
                }
                $lookupName = trim((string) ($_POST['username'] ?? ''));
                $excludeSid = trim((string) ($_POST['serviceId'] ?? ''));
                if ($lookupName === '') {
                    throw new RuntimeException('Enter a PPPoE username first.');
                }
                $appKey = trim((string) ($runtime['pluginAppKey'] ?? ''));
                $crmBase = crmApiBase($runtime);
                $timeout = min(15, (int) $settings['httpTimeout']);
                $duplicate = ($appKey !== '' && $crmBase !== '')
                    ? findDuplicateCrmUsername($crmBase, $appKey, $settings, $lookupName, $excludeSid, $timeout, $managedState)
                    : null;
                $found = $routers ? findUserManagerAccount($routers, $lookupName, $timeout, $settings) : null;
                echo jsonEncode([
                    'found' => $found !== null,
                    'account' => $found,
                    'duplicate' => $duplicate,
                ]);
            } catch (Throwable $lookupErr) {
                http_response_code(422);
                echo jsonEncode(['error' => $lookupErr->getMessage()]);
            }
            exit;
        }

        if ($action === 'widget-save-creds') {
            if (!$canEditServiceCreds) {
                throw new RuntimeException('Your CRM account does not have permission to edit service credentials.');
            }
            if ($widgetServiceId === '' || !ctype_digit($widgetServiceId)) {
                throw new RuntimeException('Invalid service ID.');
            }
            $newUsername = trim((string) ($_POST['pppoeUsername'] ?? ''));
            $newPassword = trim((string) ($_POST['pppoePassword'] ?? ''));
            if ($newUsername === '' || preg_match('/[\r\n\t]/', $newUsername)) {
                throw new RuntimeException('Enter a valid PPPoE username.');
            }
            $appKey = trim((string) ($runtime['pluginAppKey'] ?? ''));
            $crmBase = crmApiBase($runtime);
            if ($appKey === '' || $crmBase === '') {
                throw new RuntimeException('CRM API configuration is missing.');
            }
            $timeout = (int) $settings['httpTimeout'];
            $duplicate = findDuplicateCrmUsername($crmBase, $appKey, $settings, $newUsername, $widgetServiceId, $timeout, $managedState);
            if ($duplicate !== null) {
                throw new RuntimeException(sprintf(
                    'PPPoE username "%s" is already used by "%s" (service #%s). Choose a unique username.',
                    $newUsername,
                    $duplicate['serviceName'],
                    $duplicate['serviceId']
                ));
            }
            $adoptedInfo = null;
            if ($routers) {
                $existingUm = findUserManagerAccount($routers, $newUsername, min(15, $timeout), $settings);
                if ($existingUm !== null) {
                    if (!empty($existingUm['otherBranch'])) {
                        throw new RuntimeException(sprintf(
                            'PPPoE username "%s" on %s is already owned by another UISP branch ("%s"). Choose a different username to avoid cross-branch conflict.',
                            $existingUm['name'],
                            $existingUm['routerName'],
                            $existingUm['otherBranch']
                        ));
                    }
                    $adoptedInfo = $existingUm;
                    $newUsername = $existingUm['name'];
                    if ($newPassword === '') {
                        if ($existingUm['passwordReadable']) {
                            $newPassword = $existingUm['password'];
                        } else {
                            throw new RuntimeException(sprintf(
                                'User "%s" exists on %s, but its password is masked. Add the "sensitive" policy to your MikroTik API group to pull passwords automatically, or enter the password manually.',
                                $existingUm['name'],
                                $existingUm['routerName']
                            ));
                        }
                    }
                }
            }
            if ($newPassword === '') {
                throw new RuntimeException('Enter a PPPoE password (or enter an existing User Manager username to pull its password).');
            }
            $headers = ['Accept: application/json', 'Content-Type: application/json', 'X-Auth-App-Key: ' . $appKey];
            $userKey = (string) $settings['usernameAttribute'];
            $passKey = (string) $settings['passwordAttribute'];
            $userKeyFolded = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $userKey));
            $passKeyFolded = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $passKey));

            $allAttrs = crmList($crmBase, $appKey, 'custom-attributes', $timeout);
            $userAttrId = null;
            $passAttrId = null;
            foreach ($allAttrs as $attr) {
                if (!is_array($attr) || !isset($attr['id'])) continue;
                $aType = strtolower((string) ($attr['attributeType'] ?? ''));
                if ($aType !== '' && $aType !== 'service') continue;
                $keys = [(string) ($attr['key'] ?? ''), (string) ($attr['name'] ?? '')];
                foreach ($keys as $k) {
                    $folded = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $k));
                    if ($k === $userKey || $folded === $userKeyFolded) $userAttrId = (int) $attr['id'];
                    if ($k === $passKey || $folded === $passKeyFolded) $passAttrId = (int) $attr['id'];
                }
            }
            if ($userAttrId === null || $passAttrId === null) {
                throw new RuntimeException('Could not find CRM service custom attributes "' . $userKey . '" and "' . $passKey . '". Create them in System → Other → Custom attributes first.');
            }

            $currentSvc = requestJson($crmBase . '/clients/services/' . rawurlencode($widgetServiceId), 'GET', $headers, null, ['timeout' => $timeout]);
            $patchAttrs = [];
            foreach (($currentSvc['attributes'] ?? []) as $existingAttr) {
                if (!is_array($existingAttr) || !isset($existingAttr['customAttributeId'])) continue;
                $cid = (int) $existingAttr['customAttributeId'];
                if ($cid === $userAttrId || $cid === $passAttrId) continue;
                $patchAttrs[] = [
                    'customAttributeId' => $cid,
                    'value' => (string) ($existingAttr['value'] ?? ''),
                ];
            }
            $patchAttrs[] = ['customAttributeId' => $userAttrId, 'value' => $newUsername];
            $patchAttrs[] = ['customAttributeId' => $passAttrId, 'value' => $newPassword];

            requestJson($crmBase . '/clients/services/' . rawurlencode($widgetServiceId), 'PATCH', $headers, ['attributes' => $patchAttrs], ['timeout' => $timeout]);

            $msg = $adoptedInfo !== null
                ? 'Adopted existing UM user "' . $newUsername . '" from ' . $adoptedInfo['routerName'] . ' and saved in CRM.'
                : 'PPPoE credentials saved in CRM.';
            if (!empty($_POST['syncAfterSave']) && $routers) {
                $syncRes = syncSingleService($root, $widgetServiceId);
                $modePrefix = !empty($syncRes['dryRun']) ? '[DRY-RUN] ' : '';
                $syncSummary = sprintf(
                    '%sSynced: %d created, %d updated, %d removed, %d skipped.',
                    $modePrefix,
                    $syncRes['created'],
                    $syncRes['updated'],
                    $syncRes['removed'],
                    $syncRes['skipped']
                );
                appendPluginLog($root, gmdate('c') . ' Service #' . $widgetServiceId . ' credentials updated — ' . $syncSummary, $settings);
                $msg .= ' ' . $syncSummary;
                if (!empty($syncRes['issues'])) {
                    $msg .= ' Issue: ' . implode('; ', $syncRes['issues']);
                }
            }
            $redirectQuery = $widgetMode === 'client'
                ? 'widget=client&_clientId=' . rawurlencode($widgetClientId)
                : 'widget=service&_serviceId=' . rawurlencode($widgetServiceId);
            header('Location: public.php?' . $redirectQuery . '&refreshParent=1&notice=' . rawurlencode($msg));
            exit;
        }

        if ($action === 'widget-save-override') {
            if (!$canEditServiceCreds) {
                throw new RuntimeException('Your CRM account does not have permission to override service status.');
            }
            $overrideSid = trim((string) ($_POST['serviceId'] ?? $widgetServiceId));
            if ($overrideSid === '' || !ctype_digit($overrideSid)) {
                throw new RuntimeException('Invalid service ID.');
            }
            $mode = trim((string) ($_POST['overrideMode'] ?? 'auto'));
            $durationDays = (int) ($_POST['overrideDays'] ?? 0);
            $reason = trim((string) ($_POST['overrideReason'] ?? ''));
            if (strlen($reason) > 160) $reason = substr($reason, 0, 160);
            $overrides = loadServiceOverrides($root);
            $actor = trim((string) ($user['username'] ?? $user['fullName'] ?? ('admin#' . ($user['userId'] ?? ''))));

            if ($mode === 'force_active' || $mode === 'force_expired') {
                $until = ($mode === 'force_active' && $durationDays > 0 && $durationDays <= 365)
                    ? gmdate('c', time() + ($durationDays * 86400))
                    : '';
                $overrides[$overrideSid] = [
                    'mode' => $mode,
                    'until' => $until,
                    'reason' => $reason,
                    'updatedBy' => $actor,
                    'updatedAt' => gmdate('c'),
                ];
                $label = $mode === 'force_active'
                    ? ('Keep Active override set' . ($until !== '' ? (' for ' . $durationDays . 'd') : ' (indefinite)'))
                    : 'Force Expired override set';
            } else {
                unset($overrides[$overrideSid]);
                $label = 'Override cleared (automatic rules active)';
            }
            saveServiceOverrides($root, $overrides);

            $msg = $label . '.';
            if (!empty($_POST['syncAfterSave']) && $routers) {
                $syncRes = syncSingleService($root, $overrideSid);
                $modePrefix = !empty($syncRes['dryRun']) ? '[DRY-RUN] ' : '';
                $syncSummary = sprintf(
                    '%sSynced: %d created, %d updated, %d removed, %d skipped.',
                    $modePrefix,
                    $syncRes['created'],
                    $syncRes['updated'],
                    $syncRes['removed'],
                    $syncRes['skipped']
                );
                appendPluginLog($root, gmdate('c') . ' [OVERRIDE svc#' . $overrideSid . ' by ' . $actor . '] ' . $label . ($reason !== '' ? ' (' . $reason . ')' : '') . ' — ' . $syncSummary, $settings);
                $msg .= ' ' . $syncSummary;
                if (!empty($syncRes['issues'])) {
                    $msg .= ' Issue: ' . implode('; ', $syncRes['issues']);
                }
            } else {
                appendPluginLog($root, gmdate('c') . ' [OVERRIDE svc#' . $overrideSid . ' by ' . $actor . '] ' . $label . ($reason !== '' ? ' (' . $reason . ')' : ''), $settings);
            }
            $redirectQuery = $widgetMode === 'client'
                ? 'widget=client&_clientId=' . rawurlencode($widgetClientId)
                : 'widget=service&_serviceId=' . rawurlencode($overrideSid);
            header('Location: public.php?' . $redirectQuery . '&refreshParent=1&notice=' . rawurlencode($msg));
            exit;
        }

        if ($action === 'widget-sync') {
            if (!$canManagePlugins) {
                throw new RuntimeException('Your CRM account needs edit access to System → Plugins to run a sync.');
            }
            $result = ($widgetMode === 'service' && $widgetServiceId !== '' && ctype_digit($widgetServiceId))
                ? syncSingleService($root, $widgetServiceId)
                : syncPlugin($root);
            $modePrefix = !empty($result['dryRun']) ? '[DRY-RUN] ' : '';
            $summary = sprintf(
                '%sSync complete: %d created, %d updated, %d removed, %d skipped.',
                $modePrefix,
                $result['created'],
                $result['updated'],
                $result['removed'],
                $result['skipped']
            );
            if (!empty($result['issues'])) {
                $summary .= ' Issue: ' . implode('; ', $result['issues']);
            }
            appendPluginLog($root, gmdate('c') . ' ' . $summary, $settings);
            $widgetQuery = $widgetMode === 'service'
                ? 'widget=service&_serviceId=' . rawurlencode($widgetServiceId)
                : 'widget=client&_clientId=' . rawurlencode($widgetClientId);
            header('Location: public.php?' . $widgetQuery . '&refreshParent=1&notice=' . rawurlencode($summary));
            exit;
        }

        if ($action === 'detect-ip') {
            try {
                $protocol = routerProtocol(['protocol' => $_POST['protocol'] ?? 'rest_https']);
                $port = filter_var($_POST['port'] ?? routerDefaultPort($protocol), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
                if (!$port) throw new RuntimeException('Enter a valid RouterOS port first.');
                $cidr = detectRouterSourceCidr(trim((string) ($_POST['host'] ?? '')), (int) $port, $protocol);
                header('Content-Type: application/json');
                echo jsonEncode(['cidr' => $cidr]);
            } catch (Throwable $exception) {
                http_response_code(422);
                header('Content-Type: application/json');
                echo jsonEncode(['error' => $exception->getMessage()]);
            }
            exit;
        }

        if ($action === 'import-config') {
            $tab = 'settings';
            $rawJson = '';
            if (!empty($_FILES['configFile']['tmp_name']) && is_uploaded_file((string) $_FILES['configFile']['tmp_name'])) {
                $size = (int) ($_FILES['configFile']['size'] ?? 0);
                if ($size <= 0 || $size > 2 * 1024 * 1024) {
                    throw new RuntimeException('Upload a valid JSON config file under 2 MB.');
                }
                $rawJson = (string) file_get_contents((string) $_FILES['configFile']['tmp_name']);
            } else {
                $rawJson = trim((string) ($_POST['configJson'] ?? ''));
            }
            if ($rawJson === '') {
                throw new RuntimeException('Select a JSON config file to upload or paste exported JSON.');
            }
            $decoded = json_decode($rawJson, true);
            if (!is_array($decoded)) {
                throw new RuntimeException('Invalid JSON: ' . json_last_error_msg());
            }
            $res = importPluginConfig($root, $decoded, [
                'importSettings' => isset($_POST['importSettings']),
                'importRouters' => isset($_POST['importRouters']),
                'importOverrides' => isset($_POST['importOverrides']),
                'keepIdentity' => isset($_POST['keepIdentity']),
                'replaceRouters' => ($_POST['routerImportMode'] ?? 'merge') === 'replace',
            ]);
            $parts = [];
            if (!empty($res['settingsUpdated'])) $parts[] = 'global settings updated';
            if ($res['routersImported'] > 0) $parts[] = $res['routersImported'] . ' router' . ($res['routersImported'] === 1 ? '' : 's') . ' imported';
            if ($res['overridesImported'] > 0) $parts[] = $res['overridesImported'] . ' override' . ($res['overridesImported'] === 1 ? '' : 's') . ' imported';
            $summary = $parts ? ('Import complete: ' . implode(', ', $parts) . '.') : 'No matching sections were imported.';
            appendPluginLog($root, gmdate('c') . ' [CONFIG IMPORT] ' . $summary, $settings);
            header('Location: public.php?tab=settings&notice=' . rawurlencode($summary));
            exit;
        }

        if ($action === 'regenerate-webhook-token') {
            $tab = 'settings';
            $settings = savePluginSettings($root, ['webhookToken' => bin2hex(random_bytes(16))]);
            header('Location: public.php?tab=settings&notice=' . rawurlencode('Webhook token regenerated. Update the URL in UISP System → Webhooks.'));
            exit;
        }

        if ($action === 'doctor-fix') {
            $tab = 'settings';
            $fix = (string) ($_POST['fix'] ?? '');
            if ($fix === 'settings-file') {
                $settings = savePluginSettings($root, []);
                $msg = 'Settings saved to data/settings.json.';
            } elseif ($fix === 'crm-tags') {
                $appKey = trim((string) ($runtime['pluginAppKey'] ?? ''));
                $crmBase = crmApiBase($runtime);
                $before = count(crmStatusTagIds($crmBase, $appKey, $settings, false));
                $msg = 'CRM status tags ready (' . (count(crmStatusTagIds($crmBase, $appKey, $settings)) - $before) . ' created).';
            } elseif (strpos($fix, 'claim-branch:') === 0) {
                $claim = normalizeBranchId(substr($fix, strlen('claim-branch:')));
                if ($claim === '' || $claim === $settings['branchId']) throw new RuntimeException('Nothing to claim.');
                $settings = savePluginSettings($root, ['formerBranchIds' => array_values(array_unique(array_merge($settings['formerBranchIds'], [$claim])))]);
                $msg = 'Users stamped "' . $claim . '" are now treated as this CRM\'s; the next sync re-stamps them as "' . $settings['branchId'] . '".';
            } elseif ($fix === 'webhook-queue') {
                @set_time_limit(0);
                drainWebhookQueue($root);
                $msg = 'Queued webhook syncs processed. See Logs for each result.';
            } else {
                throw new RuntimeException('Unknown Doctor fix.');
            }
            appendPluginLog($root, gmdate('c') . ' [DOCTOR] ' . $msg, $settings);
            header('Location: public.php?tab=settings&doctor=1&notice=' . rawurlencode($msg));
            exit;
        }

        if ($action === 'save-settings') {
            $tab = 'settings';
            $branchId = normalizeBranchId($_POST['branchId'] ?? '');
            if ($branchId === '') {
                throw new RuntimeException('Enter a Branch / Instance ID (letters, numbers, dashes, e.g. mandaue or branch-1).');
            }
            $userAttr = trim((string) ($_POST['usernameAttribute'] ?? ''));
            $passAttr = trim((string) ($_POST['passwordAttribute'] ?? ''));
            if ($userAttr === '' || $passAttr === '') {
                throw new RuntimeException('CRM username and password attribute names cannot be empty.');
            }
            $prefix = trim((string) ($_POST['tagPrefix'] ?? 'UM:'));
            if ($prefix === '' || strlen($prefix) > 24) {
                throw new RuntimeException('Tag prefix must be between 1 and 24 characters.');
            }
            if (substr($prefix, -1) === ':') {
                $prefix .= ' ';
            }
            $timeout = filter_var($_POST['httpTimeout'] ?? 60, FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 300]]);
            $maxLogs = filter_var($_POST['maxLogLines'] ?? 500, FILTER_VALIDATE_INT, ['options' => ['min_range' => 50, 'max_range' => 5000]]);
            if (!$timeout || !$maxLogs) {
                throw new RuntimeException('Enter valid numeric values for HTTP timeout (5–300s) and max log lines (50–5000).');
            }
            $defaults = defaultPluginSettings();
            $suspendedAction = normalizeLifecycleAction($_POST['suspendedAction'] ?? $defaults['suspendedAction'], $defaults['suspendedAction']);
            $pausedAction = normalizeLifecycleAction($_POST['pausedAction'] ?? $defaults['pausedAction'], $defaults['pausedAction']);
            $endedAction = normalizeLifecycleAction($_POST['endedAction'] ?? $defaults['endedAction'], $defaults['endedAction']);
            $suspendedGroup = trim((string) ($_POST['suspendedGroup'] ?? ''));
            if (in_array('group', [$suspendedAction, $pausedAction, $endedAction], true) && $suspendedGroup === '') {
                throw new RuntimeException('Enter a User Manager group name (e.g. expired) when an action is set to Switch to group.');
            }
            $suspendedGraceDays = filter_var($_POST['suspendedGraceDays'] ?? 5, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 90]]);
            if ($suspendedGraceDays === false) {
                throw new RuntimeException('Enter a valid overdue grace period between 0 and 90 days.');
            }
            $settings = savePluginSettings($root, [
                'branchId' => $branchId,
                'usernameAttribute' => $userAttr,
                'passwordAttribute' => $passAttr,
                'enableCrmTags' => isset($_POST['enableCrmTags']),
                'tagPrefix' => $prefix,
                'tagColorSynced' => normalizeHexColor((string) ($_POST['tagColorSynced'] ?? ''), $defaults['tagColorSynced']),
                'tagColorNoService' => normalizeHexColor((string) ($_POST['tagColorNoService'] ?? ''), $defaults['tagColorNoService']),
                'tagColorMissingCreds' => normalizeHexColor((string) ($_POST['tagColorMissingCreds'] ?? ''), $defaults['tagColorMissingCreds']),
                'tagColorError' => normalizeHexColor((string) ($_POST['tagColorError'] ?? ''), $defaults['tagColorError']),
                'dryRun' => isset($_POST['dryRun']),
                'adoptExistingUsers' => isset($_POST['adoptExistingUsers']),
                'disableSuspended' => $suspendedAction === 'disable',
                'suspendedAction' => $suspendedAction,
                'suspendedGroup' => $suspendedGroup !== '' ? $suspendedGroup : $defaults['suspendedGroup'],
                'suspendedGraceDays' => (int) $suspendedGraceDays,
                'expireActiveWhenOverdue' => isset($_POST['expireActiveWhenOverdue']),
                'pausedAction' => $pausedAction,
                'endedAction' => $endedAction,
                'httpTimeout' => (int) $timeout,
                'maxLogLines' => (int) $maxLogs,
            ]);
            header('Location: public.php?tab=settings&notice=' . rawurlencode('Global settings saved.'));
            exit;
        }

        if ($action === 'fix-tags') {
            $tags = fixCrmTags($root);
            $msg = 'CRM tags fixed: ' . $tags['changed'] . ' tag change(s). Routers were not changed.' . ($tags['failed'] ? ' Failed: ' . crmTagFailureText($tags) : '');
            appendPluginLog($root, gmdate('c') . ' ' . $msg, $settings);
            header('Location: public.php?tab=' . rawurlencode($returnTab) . '&notice=' . rawurlencode($msg));
            exit;
        }

        if ($action === 'clear-log') {
            $logPath = $root . '/data/plugin.log';
            if (is_file($logPath)) {
                file_put_contents($logPath, '', LOCK_EX);
            }
            header('Location: public.php?tab=logs&notice=' . rawurlencode('Sync log cleared.'));
            exit;
        }

        if ($action === 'preview') {
            $tab = 'preview';
            $targetId = ($previewTarget !== '' && $previewTarget !== 'all') ? $previewTarget : null;
            $previewResult = syncPlugin($root, $targetId, true);
        } elseif ($action === 'sync-all') {
            $forceLive = !empty($_POST['forceLive']);
            $result = syncPlugin($root, null, $forceLive ? false : null);
            $modePrefix = !empty($result['dryRun']) ? '[DRY-RUN] ' : '';
            $summary = sprintf(
                '%sSync complete: %d created, %d updated, %d group bindings, %d suspended, %d removed, %d skipped, %d CRM tag changes.',
                $modePrefix,
                $result['created'],
                $result['updated'],
                $result['groupBindings'],
                $result['disabled'],
                $result['removed'],
                $result['skipped'],
                $result['crmTagsUpdated'] ?? 0
            );
            if (!empty($result['crmTagError'])) $summary .= ' CRM status tags failed: ' . $result['crmTagError'];
            appendPluginLog($root, gmdate('c') . ' ' . $summary, $settings);
            header('Location: public.php?tab=' . rawurlencode($returnTab) . '&notice=' . rawurlencode($summary));
            exit;
        } elseif ($action === 'migrate-bridge') {
            $tab = 'users';
            if ($index === null) throw new RuntimeException('Select a router to migrate uisp-bridge users from.');
            $bridgeMigrationRouter = $routers[$index];
            $isDry = !empty($_POST['dryRun']);
            $bridgeMigrationResult = migrateUispBridge($root, $bridgeMigrationRouter, $isDry);
            if (!$isDry) {
                $c = $bridgeMigrationResult['counts'];
                $summary = sprintf(
                    'Migrated %d of %d uisp-bridge users on %s (%d skipped — not matched to this CRM).',
                    $c['migrated'],
                    $c['found'],
                    $bridgeMigrationRouter['name'],
                    $c['skipped']
                );
                appendPluginLog($root, gmdate('c') . ' [MIGRATE uisp-bridge] ' . $summary, $settings);
                header('Location: public.php?tab=users&notice=' . rawurlencode($summary));
                exit;
            }
        } elseif ($action === 'inspect-live') {
            $tab = 'users';
            if ($index === null) throw new RuntimeException('Select a router to inspect.');
            $liveUsersRouter = $routers[$index];
            $liveUsers = routerCall($liveUsersRouter, 'GET', 'user-manager/user', null, (int) $settings['httpTimeout']);
        } elseif ($action === 'save') {
            $tab = 'routers';
            $name = trim((string) ($_POST['name'] ?? ''));
            $protocol = routerProtocol(['protocol' => $_POST['protocol'] ?? 'rest_https']);
            $host = trim((string) ($_POST['host'] ?? ''));
            $port = filter_var($_POST['port'] ?? routerDefaultPort($protocol), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $notes = trim((string) ($_POST['notes'] ?? ''));
            if (strlen($notes) > 200) $notes = substr($notes, 0, 200);
            $allowedPlans = parseAllowedPlans($_POST['allowedPlans'] ?? '');
            if ($name === '' || strlen($name) > 80 || !$port || $username === '') {
                throw new RuntimeException('Enter a name, host, valid port, and API username.');
            }
            $address = routerAddress($host, (int) $port, $protocol);
            $existing = $index !== null ? $routers[$index] : [];
            if ($password === '') $password = (string) ($existing['password'] ?? '');
            if ($password === '') throw new RuntimeException('Enter the MikroTik API password.');
            $entry = array_merge($existing, [
                'id' => $existing['id'] ?? bin2hex(random_bytes(8)),
                'name' => $name,
                'protocol' => $protocol,
                'host' => $address['host'],
                'port' => $address['port'],
                'username' => $username,
                'password' => $password,
                'verifyTls' => routerProtocolUsesTls($protocol) ? isset($_POST['verifyTls']) : false,
                'enabled' => isset($_POST['enabled']),
                'paused' => $existing['paused'] ?? false,
                // The form has one Role choice; it is stored as the priority + syncMode pair the sync already uses.
                'priority' => ($_POST['routerRole'] ?? 'main') === 'mirror' ? 2 : 1,
                'syncMode' => ['main' => 'crm', 'mirror' => 'mirror', 'read_only' => 'read_only'][(string) ($_POST['routerRole'] ?? 'main')] ?? 'crm',
                'syncAdd' => isset($_POST['syncAdd']),
                'syncUpdate' => isset($_POST['syncUpdate']),
                'syncRemove' => isset($_POST['syncRemove']),
                'notes' => $notes,
                'allowedPlans' => $allowedPlans,
                'role' => 'usermanager',
            ]);
            if ($index === null) $routers[] = $entry; else $routers[$index] = $entry;
            saveRouterList($root, $routers);
            header('Location: public.php?tab=routers&notice=' . rawurlencode('Router "' . $name . '" saved.'));
            exit;
        } elseif ($index === null) {
            throw new RuntimeException('Router not found.');
        } elseif ($action === 'save-bindings') {
            if (routerRole($routers[$index], $routers) === 'mirror') throw new RuntimeException('Mirrors use the main router\'s bindings; edit them there.');
            $rawBindings = isset($_POST['bindings']) && is_array($_POST['bindings']) ? $_POST['bindings'] : [];
            $routers[$index]['planBindings'] = normalizePlanBindings($rawBindings);
            saveRouterList($root, $routers);
            header('Location: public.php?tab=routers&bindings=' . rawurlencode($id) . '&notice=' . rawurlencode('Service plan bindings saved for ' . $routers[$index]['name'] . '.'));
            exit;
        } elseif ($action === 'delete') {
            $deletedName = (string) ($routers[$index]['name'] ?? 'Router');
            unset($routers[$index]);
            $state = loadManagedState($root, $routers);
            unset($state[$id]);
            saveManagedState($root, $state);
            saveRouterList($root, array_values($routers));
            header('Location: public.php?tab=routers&notice=' . rawurlencode($deletedName . ' removed from the manager. Router-side users were left unchanged.'));
            exit;
        } elseif ($action === 'pause') {
            $routers[$index]['paused'] = empty($routers[$index]['paused']);
            saveRouterList($root, $routers);
            $msg = $routers[$index]['name'] . ($routers[$index]['paused'] ? ' paused.' : ' resumed.');
            header('Location: public.php?tab=' . rawurlencode($returnTab) . '&notice=' . rawurlencode($msg));
            exit;
        } elseif ($action === 'test') {
            $test = testRouterConnection($routers[$index], (int) $settings['httpTimeout']);
            if (!$test['ok']) {
                // The catch below saves "error — message" as the router's status; the hint shows under it in the list.
                throw new RuntimeException($test['message'] . ($test['hint'] !== '' ? '. Possible fix: ' . $test['hint'] : ''));
            }
            $routers[$index]['lastStatus'] = 'ok — ' . $test['message'];
            $routers[$index]['lastChecked'] = gmdate('c');
            saveRouterList($root, $routers);
            header('Location: public.php?tab=' . rawurlencode($returnTab) . '&notice=' . rawurlencode($routers[$index]['name'] . ': ' . $routers[$index]['lastStatus']));
            exit;
        } elseif ($action === 'push') {
            if (empty($routers[$index]['enabled'])) throw new RuntimeException('Enable this router before pushing.');
            if (($routers[$index]['syncMode'] ?? 'auto') === 'read_only') throw new RuntimeException('Read-only routers cannot receive pushes.');
            $forceLive = !empty($_POST['forceLive']);
            $result = syncPlugin($root, $id, $forceLive ? false : null);
            $pushStatus = (string) ($result['routerResults'][$routers[$index]['name']] ?? '');
            if (strpos($pushStatus, 'error —') === 0) throw new RuntimeException($pushStatus);
            $modePrefix = !empty($result['dryRun']) ? '[DRY-RUN] ' : '';
            $summary = sprintf('%sPush complete: %d created, %d updated, %d service groups bound, %d removed, %d skipped.', $modePrefix, $result['created'], $result['updated'], $result['groupBindings'], $result['removed'], $result['skipped']);
            appendPluginLog($root, gmdate('c') . ' ' . $routers[$index]['name'] . ': ' . $summary, $settings);
            header('Location: public.php?tab=' . rawurlencode($returnTab) . '&notice=' . rawurlencode($routers[$index]['name'] . ' — ' . $summary));
            exit;
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
        if (($action === 'test' || $action === 'push') && $index !== null) {
            $routers[$index]['lastStatus'] = 'error — ' . preg_replace('/\. Possible fix: .*$/s', '', $error);
            $routers[$index]['lastChecked'] = gmdate('c');
            saveRouterList($root, $routers);
        }
        if ($action === 'inspect-live') {
            $liveUsersError = $error;
            $error = '';
        }
    }
}

if ($isClientWidget) {
    $widgetServices = [];
    $widgetDiagReasons = [];
    $widgetError = $error;
    $widgetActionUrl = $widgetMode === 'service'
        ? 'public.php?widget=service&_serviceId=' . rawurlencode($widgetServiceId)
        : 'public.php?widget=client&_clientId=' . rawurlencode($widgetClientId);
    if ($widgetError === '') {
        if ($widgetMode === 'service' && ($widgetServiceId === '' || !ctype_digit($widgetServiceId))) {
            $widgetError = 'Missing or invalid service ID.';
        } elseif ($widgetMode === 'client' && ($widgetClientId === '' || !ctype_digit($widgetClientId))) {
            $widgetError = 'Missing or invalid client ID.';
        } else {
            try {
                $appKey = trim((string) ($runtime['pluginAppKey'] ?? ''));
                $crmBase = crmApiBase($runtime);
                if ($appKey === '' || $crmBase === '') {
                    throw new RuntimeException('CRM API configuration is missing.');
                }
                // The widget must answer well inside the CRM gateway timeout, or the CRM serves an unframeable error page ("This content is blocked").
                $timeout = min(10, (int) $settings['httpTimeout']);
                $liveCheckDeadline = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) + 15;
                $headers = ['Accept: application/json', 'X-Auth-App-Key: ' . $appKey];
                if ($widgetMode === 'service') {
                    $single = requestJson(
                        $crmBase . '/clients/services/' . rawurlencode($widgetServiceId),
                        'GET',
                        $headers,
                        null,
                        ['timeout' => $timeout]
                    );
                    $rawServices = is_array($single) && isset($single['id']) ? [$single] : [];
                } else {
                    $rawServices = requestJson(
                        $crmBase . '/clients/services?' . http_build_query(['clientId' => $widgetClientId, 'limit' => 200]),
                        'GET',
                        $headers,
                        null,
                        ['timeout' => $timeout]
                    );
                }
                $plans = crmList($crmBase, $appKey, 'service-plans', $timeout);
                $planNames = [];
                $planTypes = [];
                foreach ($plans as $plan) {
                    if (isset($plan['id'])) {
                        $pid = (string) $plan['id'];
                        $planTypes[$pid] = strtolower((string) ($plan['servicePlanType'] ?? 'internet'));
                        if (!empty($plan['name'])) {
                            $planNames[$pid] = trim((string) $plan['name']);
                        }
                    }
                }
                $userKey = (string) $settings['usernameAttribute'];
                $passKey = (string) $settings['passwordAttribute'];
                $userKeyFolded = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $userKey));
                $passKeyFolded = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $passKey));
                $overrides = loadServiceOverrides($root);
                $groupExistsCache = [];
                // One failed call marks the router down for this page load, so a dead router costs one timeout, not one per service.
                $unreachableRouters = [];
                $widgetDiagReasons = [];
                if ($syncDiagnostics['globalError'] !== '') {
                    $widgetDiagReasons[] = 'Last sync router error: ' . $syncDiagnostics['globalError'];
                }

                $lookupClientId = $widgetClientId;
                if ($lookupClientId === '' && !empty($rawServices[0]['clientId'])) {
                    $lookupClientId = (string) $rawServices[0]['clientId'];
                }
                $overdueMaps = ['byClient' => [], 'byService' => []];
                if ($lookupClientId !== '') {
                    try {
                        $unpaidInvs = fetchUnpaidInvoices($crmBase, $appKey, $lookupClientId, min(12, $timeout));
                        $overdueMaps = computeOverdueMaps($unpaidInvs);
                    } catch (Throwable $invErr) {
                        $overdueMaps = ['byClient' => [], 'byService' => []];
                    }
                }

                foreach ($rawServices as $svc) {
                    if (!is_array($svc) || !isset($svc['id'])) continue;
                    $sid = (string) $svc['id'];
                    if (!array_key_exists('attributes', $svc)) {
                        $detail = requestJson($crmBase . '/clients/services/' . rawurlencode($sid), 'GET', $headers, null, ['timeout' => $timeout]);
                        if (is_array($detail)) $svc = array_merge($svc, $detail);
                    }
                    $attrs = serviceAttributes($svc);
                    $uname = trim((string) ($attrs[$userKey] ?? $attrs[$userKeyFolded] ?? ''));
                    $upass = (string) ($attrs[$passKey] ?? $attrs[$passKeyFolded] ?? '');
                    $pid = (string) ($svc['servicePlanId'] ?? '');
                    $planName = $planNames[$pid] ?? trim((string) ($svc['servicePlanName'] ?? ''));
                    $isGeneral = ($planTypes[$pid] ?? '') === 'general';
                    $status = (int) ($svc['status'] ?? -1);

                    $eff = resolveEffectiveLifecycle($svc, $settings, $overdueMaps, $overrides);
                    $lifecycle = $eff['action'];
                    $suspendedGroup = trim((string) ($settings['suspendedGroup'] ?? 'expired')) ?: 'expired';
                    $routerStatuses = [];
                    foreach ($routers as $r) {
                        if (empty($r['enabled'])) continue;
                        $rid = (string) ($r['id'] ?? '');
                        $rProto = routerProtocol($r);
                        $allowedPlans = parseAllowedPlans($r['allowedPlans'] ?? []);
                        $customBindings = normalizePlanBindings($r['planBindings'] ?? []);
                        $isCustomBinding = $planName !== '' && isset($customBindings[$planName]);
                        $resolvedGroup = $lifecycle === 'group' ? $suspendedGroup : resolvePlanGroup($r, $planName);
                        $tracked = $managedState[$rid][$sid] ?? null;
                        $trackedUsername = is_array($tracked) ? (string) ($tracked['username'] ?? '') : '';
                        $trackedGroup = is_array($tracked) ? (string) ($tracked['group'] ?? '') : '';
                        $trackedDisabled = is_array($tracked) ? enabledValue($tracked['disabled'] ?? false) : false;
                        $wantDisabled = $lifecycle === 'disable';
                        $needsResync = is_array($tracked) && (
                            ($trackedUsername !== '' && $trackedUsername !== $uname)
                            || ($trackedGroup !== '' && $trackedGroup !== $resolvedGroup)
                            || ($trackedDisabled !== $wantDisabled)
                        );

                        $groupMissingLive = false;
                        if ($resolvedGroup !== '' && empty($r['paused']) && in_array($lifecycle, ['active', 'group', 'disable', 'keep'], true)) {
                            $gk = $rid . '|' . $resolvedGroup;
                            if (!array_key_exists($gk, $groupExistsCache)) {
                                $groupExistsCache[$gk] = null;
                                if (empty($unreachableRouters[$rid]) && microtime(true) < $liveCheckDeadline) {
                                    try {
                                        $gRows = routerCall($r, 'GET', 'user-manager/user/group', ['name' => $resolvedGroup], min(6, $timeout));
                                        $groupExistsCache[$gk] = !empty($gRows);
                                    } catch (Throwable $ge) {
                                        $unreachableRouters[$rid] = true;
                                    }
                                }
                            }
                            if ($groupExistsCache[$gk] === false) {
                                $groupMissingLive = true;
                            }
                        }

                        if ($isGeneral) {
                            $label = 'General plan';
                            $pill = 'neutral';
                            $note = 'General plans are not provisioned to User Manager.';
                        } elseif ($allowedPlans && !in_array($planName, $allowedPlans, true)) {
                            $label = 'Filtered out';
                            $pill = 'neutral';
                            $note = 'Excluded by this router\'s plan allowlist.';
                        } elseif ($lifecycle === null) {
                            $label = $tracked ? 'Pending cleanup' : 'Inactive';
                            $pill = 'neutral';
                            $note = 'Service is not in an active lifecycle state.';
                        } elseif ($lifecycle === 'remove') {
                            $label = $tracked ? 'Pending removal' : 'Removed';
                            $pill = $tracked ? 'warn' : 'neutral';
                            $note = $tracked ? 'Will be removed from this router on next sync.' : 'Removed from User Manager.';
                        } elseif ($status === 2 && $lifecycle === 'keep') {
                            $label = $tracked ? 'Kept as-is' : 'Ended';
                            $pill = 'neutral';
                            $note = 'Ended service left unchanged per Settings.';
                        } elseif ($uname === '' || ($upass === '' && empty($settings['adoptExistingUsers']))) {
                            $label = 'Missing credentials';
                            $pill = 'warn';
                            $note = 'Enter PPPoE username and password to provision.';
                        } elseif ($groupMissingLive) {
                            $label = 'Group missing';
                            $pill = 'danger';
                            $note = 'User Manager group "' . $resolvedGroup . '" does not exist on ' . (string) ($r['name'] ?? 'router') . '. Map it in Routers → Bindings or create it in MikroTik.';
                            $widgetDiagReasons[] = (string) ($r['name'] ?? 'Router') . ': User Manager group "' . $resolvedGroup . '" does not exist (service #' . $sid . ')';
                        } elseif (is_array($tracked)) {
                            if ($needsResync) {
                                $label = 'Out of sync';
                                $pill = 'warn';
                                $note = 'Status, group, or credentials changed — click Sync Now.';
                            } elseif ($trackedDisabled) {
                                $label = 'Synced · Disabled';
                                $pill = 'warn';
                                $note = 'Account exists on this RADIUS but is disabled.';
                            } elseif ($lifecycle === 'group') {
                                $label = 'Synced · ' . $resolvedGroup;
                                $pill = 'warn';
                                $note = 'Switched to "' . $resolvedGroup . '" group on this RADIUS.';
                            } else {
                                $label = 'Synced · Active';
                                $pill = 'success';
                                $note = 'Active and provisioned on this RADIUS router.';
                            }
                        } else {
                            $label = 'Not synced yet';
                            $pill = 'danger';
                            $note = 'Not yet provisioned on this router. Click Sync Now.';
                        }
                        $sessionCount = 0;
                        $sessionChecked = false;
                        $sessionIp = '';
                        $sessionMac = '';
                        $sessionUptime = '';
                        $sessionDown = '';
                        $sessionUp = '';
                        $lookupUser = $trackedUsername !== '' ? $trackedUsername : $uname;
                        if ($lookupUser !== '' && empty($r['paused']) && empty($unreachableRouters[$rid]) && microtime(true) < $liveCheckDeadline) {
                            try {
                                $activeRows = routerCall(
                                    $r,
                                    'GET',
                                    'user-manager/session',
                                    ['active' => 'true', 'user' => $lookupUser],
                                    min(8, $timeout)
                                );
                                $sessionChecked = true;
                                foreach ($activeRows as $sRow) {
                                    if (!is_array($sRow)) continue;
                                    if (isset($sRow['active']) && !enabledValue($sRow['active'])) continue;
                                    if (isset($sRow['user']) && (string) $sRow['user'] !== $lookupUser) continue;
                                    $sessionCount++;
                                    if ($sessionIp === '' && !empty($sRow['user-address'])) $sessionIp = (string) $sRow['user-address'];
                                    if ($sessionMac === '' && !empty($sRow['calling-station-id'])) $sessionMac = (string) $sRow['calling-station-id'];
                                    if ($sessionUptime === '' && !empty($sRow['uptime'])) $sessionUptime = (string) $sRow['uptime'];
                                    if ($sessionDown === '' && isset($sRow['download'])) $sessionDown = formatBytes($sRow['download']);
                                    if ($sessionUp === '' && isset($sRow['upload'])) $sessionUp = formatBytes($sRow['upload']);
                                }
                            } catch (Throwable $sessErr) {
                                $sessionChecked = false;
                                $unreachableRouters[$rid] = true;
                            }
                        }
                        $routerStatuses[] = [
                            'routerId' => $rid,
                            'routerName' => (string) ($r['name'] ?? 'Router'),
                            'host' => (string) ($r['host'] ?? ''),
                            'port' => (int) ($r['port'] ?? routerDefaultPort($rProto)),
                            'protocolLabel' => routerProtocolLabel($rProto),
                            'routerNotes' => (string) ($r['notes'] ?? ''),
                            'group' => $resolvedGroup !== '' ? $resolvedGroup : '—',
                            'isCustomBinding' => $isCustomBinding,
                            'trackedUsername' => $trackedUsername,
                            'label' => $label,
                            'pill' => $pill,
                            'note' => $note,
                            'sessionChecked' => $sessionChecked,
                            'sessionCount' => $sessionCount,
                            'sessionIp' => $sessionIp,
                            'sessionMac' => $sessionMac,
                            'sessionUptime' => $sessionUptime,
                            'sessionDown' => $sessionDown,
                            'sessionUp' => $sessionUp,
                        ];
                    }

                    $svcDiag = $syncDiagnostics['services'][$sid] ?? null;
                    if (is_array($svcDiag) && !empty($svcDiag['reasons'])) {
                        foreach ($svcDiag['reasons'] as $dr) {
                            $widgetDiagReasons[] = 'Service #' . $sid . ' — ' . (string) $dr;
                        }
                    }
                    $widgetServices[] = [
                        'id' => $sid,
                        'name' => trim((string) ($svc['name'] ?? '')) ?: ($planName ?: ('Service #' . $sid)),
                        'planName' => $planName,
                        'status' => $status,
                        'username' => $uname,
                        'password' => $upass,
                        'hasPassword' => $upass !== '',
                        'overdueDays' => (int) ($eff['overdueDays'] ?? 0),
                        'graceDays' => (int) ($eff['graceDays'] ?? 5),
                        'inGrace' => !empty($eff['inGrace']),
                        'override' => $eff['override'] ?? null,
                        'effectiveAction' => $lifecycle,
                        'lifecycleReason' => (string) ($eff['reason'] ?? ''),
                        'diagReasons' => is_array($svcDiag) ? (array) ($svcDiag['reasons'] ?? []) : [],
                        'routers' => $routerStatuses,
                    ];
                }

                // Flag duplicate PPPoE usernames across active/suspended/paused services on this view
                $seenUsers = [];
                foreach ($widgetServices as $idx => $ws) {
                    if ($ws['username'] === '' || !in_array($ws['status'], [1, 3, 4, 8], true)) continue;
                    $seenUsers[strtolower($ws['username'])][] = $idx;
                }
                foreach ($seenUsers as $dupUser => $indices) {
                    if (count($indices) < 2) continue;
                    $widgetDiagReasons[] = 'Duplicate PPPoE username "' . $widgetServices[$indices[0]]['username'] . '" is used by multiple services on this client.';
                    foreach ($indices as $idx) {
                        foreach ($widgetServices[$idx]['routers'] as &$rsRef) {
                            $rsRef['pill'] = 'danger';
                            $rsRef['label'] = 'Duplicate username';
                            $rsRef['note'] = 'Shared by multiple services — edit to a unique username.';
                        }
                        unset($rsRef);
                    }
                }
                $widgetDiagReasons = array_values(array_unique($widgetDiagReasons));
            } catch (Throwable $exception) {
                $widgetError = $exception->getMessage();
            }
        }
    }
    require __DIR__ . '/views/client_widget.php';
    exit;
}

// --- View-specific data preparation ---
// Doctor runs only on request: it contacts every router, which can take a few seconds each.
$doctorResults = ($tab === 'settings' && !empty($_GET['doctor'])) ? runDoctor($root, $settings, $runtime, $routers) : null;
$selectedId = trim((string) ($_GET['edit'] ?? ''));
$isNewRouter = !empty($_GET['new']);
$editing = null;
foreach ($routers as $router) {
    if ((string) ($router['id'] ?? '') === $selectedId) $editing = $router;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $editing = array_merge($editing ?? [], $_POST);
    $editing['allowedPlans'] = parseAllowedPlans($_POST['allowedPlans'] ?? '');
}

$bindingId = trim((string) ($_GET['bindings'] ?? ''));
$bindingRouter = null;
$bindingRows = [];
$bindingRouterGroups = [];
$bindingError = '';
if ($bindingId !== '') {
    foreach ($routers as $router) {
        if ((string) ($router['id'] ?? '') === $bindingId) $bindingRouter = $router;
    }
    if (!$bindingRouter) {
        $bindingError = 'Router not found.';
    } elseif (routerRole($bindingRouter, $routers) === 'mirror') {
        $bindingError = $bindingRouter['name'] . ' is a mirror: it uses the main router\'s bindings. Edit them on ' . ((string) (mainRouter($routers)['name'] ?? '') ?: 'the main router') . '.';
        $bindingRouter = null;
    } else {
        try {
            $appKey = trim((string) ($runtime['pluginAppKey'] ?? ''));
            $crmBase = crmApiBase($runtime);
            if ($appKey === '' || $crmBase === '') throw new RuntimeException('CRM API configuration is missing.');
            $timeout = (int) $settings['httpTimeout'];
            $plans = crmList($crmBase, $appKey, 'service-plans', $timeout);
            $groups = routerCall($bindingRouter, 'GET', 'user-manager/user/group', null, $timeout);
            $groupNames = [];
            foreach ($groups as $group) {
                if (isset($group['name']) && trim((string) $group['name']) !== '') {
                    $groupNames[(string) $group['name']] = true;
                }
            }
            $bindingRouterGroups = array_keys($groupNames);
            natcasesort($bindingRouterGroups);
            $bindingRouterGroups = array_values($bindingRouterGroups);
            $allowedPlans = parseAllowedPlans($bindingRouter['allowedPlans'] ?? []);
            $savedBindings = normalizePlanBindings($bindingRouter['planBindings'] ?? []);
            foreach ($plans as $plan) {
                $name = trim((string) ($plan['name'] ?? ''));
                $type = strtolower((string) ($plan['servicePlanType'] ?? 'internet'));
                if ($name === '' || $type === 'general') continue;
                $allowed = !$allowedPlans || in_array($name, $allowedPlans, true);
                $customGroup = $savedBindings[$name] ?? '';
                $resolvedGroup = $customGroup !== '' ? $customGroup : $name;
                $bindingRows[] = [
                    'plan' => $name,
                    'customGroup' => $customGroup,
                    'group' => $resolvedGroup,
                    'exists' => isset($groupNames[$resolvedGroup]),
                    'allowed' => $allowed,
                ];
            }
        } catch (Throwable $exception) {
            $bindingError = $exception->getMessage();
        }
    }
}

$pppoeRouter = null;
$pppoeUsers = [];
$pppoeSessions = [];
$pppoeError = '';
$pppoeSessionScope = (string) ($_GET['sessions'] ?? 'active') === 'all' ? 'all' : 'active';
if ($tab === 'pppoe' && $routers) {
    $pppoeRouterId = trim((string) ($_GET['router'] ?? ''));
    foreach ($routers as $r) {
        if ($pppoeRouterId !== '' && (string) ($r['id'] ?? '') === $pppoeRouterId) {
            $pppoeRouter = $r;
            break;
        }
    }
    if (!$pppoeRouter) {
        foreach ($routers as $r) {
            if (!empty($r['enabled'])) {
                $pppoeRouter = $r;
                break;
            }
        }
        if (!$pppoeRouter) $pppoeRouter = $routers[0];
    }
    if ($pppoeRouter) {
        try {
            $timeout = (int) $settings['httpTimeout'];
            $pppoeUsers = routerCall($pppoeRouter, 'GET', 'user-manager/user', null, $timeout);
            try {
                $sessionFilter = $pppoeSessionScope === 'active' ? ['active' => 'true'] : null;
                $pppoeSessions = routerCall($pppoeRouter, 'GET', 'user-manager/session', $sessionFilter, $timeout);
            } catch (Throwable $sessionErr) {
                $pppoeSessions = [];
                $pppoeError = 'Loaded users, but could not fetch sessions: ' . $sessionErr->getMessage();
            }
        } catch (Throwable $exception) {
            $pppoeError = $exception->getMessage();
        }
    }
}

$logLines = readPluginLog($root, (int) $settings['maxLogLines']);
$totalManagedRecords = 0;
$uniqueUsernames = [];
foreach ($managedState as $routerEntries) {
    if (!is_array($routerEntries)) continue;
    $totalManagedRecords += count($routerEntries);
    foreach ($routerEntries as $entry) {
        if (is_array($entry) && !empty($entry['username'])) {
            $uniqueUsernames[strtolower((string) $entry['username'])] = true;
        }
    }
}

$enabledCount = 0;
$pausedCount = 0;
$errorRoutersCount = 0;
foreach ($routers as $r) {
    if (!empty($r['enabled'])) $enabledCount++;
    if (!empty($r['paused'])) $pausedCount++;
    if (strpos((string) ($r['lastStatus'] ?? ''), 'error') === 0) $errorRoutersCount++;
}

$statusBadge = static function (string $status) use ($escape): string {
    if ($status === '' || $status === 'not tested') {
        return '<span class="pill neutral">Not tested</span>';
    }
    if (strpos($status, 'error') === 0) {
        return '<span class="pill danger">' . $escape($status) . '</span>';
    }
    if (strpos($status, 'dry-run') === 0) {
        return '<span class="pill warn">' . $escape($status) . '</span>';
    }
    return '<span class="pill success">' . $escape($status) . '</span>';
};

$mainRouterName = (string) (mainRouter($routers)['name'] ?? '');
$roleLabel = static function (array $router) use ($routers, $mainRouterName, $escape): string {
    $role = routerRole($router, $routers);
    if ($role === 'mirror') {
        $of = $mainRouterName !== '' && $mainRouterName !== (string) ($router['name'] ?? '') ? $mainRouterName : 'the main router';
        return '<span class="pill info">Mirror</span> <span class="muted">of ' . $escape($of) . '</span>';
    }
    return $role === 'read_only' ? '<span class="pill neutral">Read-only</span>' : '<span class="pill success">Main</span> <span class="muted">syncs from CRM</span>';
};

?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>MikroTik User Manager · UISP Plugin</title>
<style>
:root {
    color-scheme: light;
    --bg: #f4f6f8;
    --surface: #ffffff;
    --surface-2: #f8fafc;
    --border: #e6ebf1;
    --border-strong: #d3dce6;
    --text: #273142;
    --muted: #768496;
    --primary: #00a0df;
    --primary-hover: #0089bf;
    --primary-soft: rgba(0, 160, 223, 0.11);
    --success: #138a56;
    --success-bg: #eaf8f1;
    --success-border: #bce6d0;
    --warn: #a66300;
    --warn-bg: #fff7e6;
    --warn-border: #f5d89e;
    --danger: #cc362b;
    --danger-bg: #fdf1f0;
    --danger-border: #f3c1bd;
    --neutral-bg: #eff3f7;
    --neutral-text: #5a687a;
    --code-bg: #f6f8fa;
    --code-text: #24292f;
    --shadow: 0 1px 3px rgba(15, 23, 42, 0.04), 0 1px 2px rgba(15, 23, 42, 0.02);
}
* { box-sizing: border-box; }
body {
    margin: 0;
    background: var(--bg);
    color: var(--text);
    font: 13px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    -webkit-font-smoothing: antialiased;
}
.header-band {
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    margin-bottom: 20px;
}
.header-inner {
    max-width: 1320px;
    margin: 0 auto;
    padding: 16px 24px 0;
}
.shell { max-width: 1320px; margin: 0 auto; padding: 0 24px 40px; }
.topbar {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between;
    gap: 12px; margin-bottom: 14px;
}
.brand { display: flex; align-items: center; gap: 12px; }
.brand-mark {
    width: 34px; height: 34px; border-radius: 7px;
    background: linear-gradient(135deg, #00a0df, #0077b6);
    color: #ffffff; display: inline-flex; align-items: center; justify-content: center;
    font-weight: 700; font-size: 13px; letter-spacing: .02em;
    box-shadow: 0 2px 6px rgba(0, 160, 223, 0.25);
    flex: 0 0 auto;
}
.brand h1 { margin: 0; font-size: 18px; font-weight: 600; letter-spacing: -0.015em; color: #1d2736; }
.brand-sub { color: var(--muted); font-size: 12px; margin-top: 1px; }
.topbar-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

.tabs {
    display: flex; flex-wrap: wrap; gap: 2px;
    margin: 0;
}
.tab {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 10px 14px 11px; border-bottom: 2px solid transparent;
    color: var(--muted); text-decoration: none; font-size: 13px; font-weight: 500;
    margin-bottom: -1px; transition: color .15s ease, border-color .15s ease;
}
.tab:hover { color: var(--text); }
.tab.active { color: var(--primary); border-bottom-color: var(--primary); font-weight: 600; }
.tab-count {
    font-size: 11px; font-weight: 600; padding: 1px 7px; border-radius: 999px;
    background: var(--neutral-bg); color: var(--neutral-text);
}
.tab.active .tab-count { background: var(--primary-soft); color: var(--primary); }

.banner {
    display: flex; align-items: center; justify-content: space-between; gap: 12px;
    margin-bottom: 16px; padding: 10px 14px; border-radius: 5px;
    border: 1px solid var(--border); border-left-width: 3px; background: var(--surface);
    font-size: 12.5px;
}
.banner.success { border-color: var(--success-border); border-left-color: var(--success); background: var(--success-bg); color: var(--success); }
.banner.error { border-color: var(--danger-border); border-left-color: var(--danger); background: var(--danger-bg); color: var(--danger); }
.banner.warn { border-color: var(--warn-border); border-left-color: var(--warn); background: var(--warn-bg); color: var(--warn); }

.kpi-grid {
    display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px; margin-bottom: 18px;
}
.kpi {
    padding: 16px 18px; border: 1px solid var(--border); border-radius: 6px;
    background: var(--surface); box-shadow: var(--shadow);
    transition: border-color .15s ease, box-shadow .15s ease;
}
.kpi:hover { border-color: #d6e0ea; box-shadow: 0 3px 10px rgba(15, 23, 42, 0.05); }
.kpi-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--muted); }
.kpi-value { font-size: 25px; font-weight: 700; margin: 5px 0 3px; color: #1d2736; font-variant-numeric: tabular-nums; letter-spacing: -0.02em; }
.kpi-sub { font-size: 12px; color: var(--muted); }

.card {
    padding: 18px 20px; border: 1px solid var(--border); border-radius: 6px;
    background: var(--surface); box-shadow: var(--shadow); margin-bottom: 18px;
}
.card-head {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between;
    gap: 10px; margin-bottom: 14px;
}
.card-title {
    margin: 0; font-size: 13px; font-weight: 700; text-transform: uppercase;
    letter-spacing: .04em; color: #364152;
}
.section-label {
    margin: 20px 0 12px; padding-bottom: 7px; border-bottom: 1px solid var(--border);
    font-size: 11px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--muted);
}
.section-label:first-child { margin-top: 0; }

.table-wrap { overflow-x: auto; border: 1px solid var(--border); border-radius: 5px; background: var(--surface); }
.card > .table-wrap, .card form > .table-wrap {
    border-left: 0; border-right: 0; border-bottom: 0; border-radius: 0;
    margin: 0 -20px;
}
table { width: 100%; border-collapse: collapse; }
th, td { padding: 11px 16px; border-bottom: 1px solid #eef2f6; text-align: left; vertical-align: middle; }
tbody tr:last-child td { border-bottom: 0; }
th {
    background: var(--surface-2); color: var(--muted); font-size: 11px; font-weight: 600;
    text-transform: uppercase; letter-spacing: .04em; white-space: nowrap;
}
tbody tr { transition: background .1s ease; }
tbody tr:hover { background: #f8fbfe; }
td.actions { white-space: nowrap; }

.pill {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 600;
    border: 1px solid transparent; white-space: nowrap;
}
.pill.success { background: var(--success-bg); color: var(--success); border-color: var(--success-border); }
.pill.warn { background: var(--warn-bg); color: var(--warn); border-color: var(--warn-border); }
.pill.danger { background: var(--danger-bg); color: var(--danger); border-color: var(--danger-border); }
.pill.neutral { background: var(--neutral-bg); color: var(--neutral-text); }
.pill.info { background: var(--primary-soft); color: var(--primary); }

.btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 5px;
    padding: 6px 12px; border: 1px solid var(--border-strong); border-radius: 4px;
    background: #ffffff; color: var(--text); font: 12.5px/1.3 inherit; font-weight: 500;
    text-decoration: none; cursor: pointer; transition: all .14s ease;
}
.btn:hover { background: var(--surface-2); border-color: var(--primary); color: var(--primary); }
.btn.primary { border-color: var(--primary); background: var(--primary); color: #fff; font-weight: 600; }
.btn.primary:hover { background: var(--primary-hover); border-color: var(--primary-hover); color: #fff; }
.btn.danger { border-color: var(--danger-border); color: var(--danger); background: #fff; }
.btn.danger:hover { background: var(--danger-bg); border-color: var(--danger); color: var(--danger); }
.btn.sm { padding: 4px 9px; font-size: 12px; }
.btn:disabled { opacity: .5; cursor: not-allowed; }
.inline { display: inline-block; margin: 0 3px 2px 0; }

.toolbar {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between;
    gap: 10px; margin-bottom: 14px;
}
.toolbar-group { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.input, .select, .textarea {
    min-height: 36px; padding: 6px 11px; border: 1px solid var(--border-strong);
    border-radius: 4px; background: #ffffff; color: var(--text); font: inherit;
    transition: border-color .14s ease, box-shadow .14s ease;
}
.input:focus, .select:focus, .textarea:focus {
    border-color: var(--primary);
    outline: none;
    box-shadow: 0 0 0 3px rgba(0, 160, 223, 0.14);
}
.textarea { width: 100%; min-height: 78px; resize: vertical; }
.grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; }
.grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 14px; }
.field label { display: block; margin-bottom: 5px; font-size: 12px; font-weight: 600; color: #475569; }
.field input:not([type=checkbox]):not([type=color]), .field select, .field textarea { width: 100%; }
.color-row { display: flex; align-items: center; gap: 8px; }
.color-row input[type=color] {
    width: 38px; height: 36px; padding: 2px; border: 1px solid var(--border-strong);
    border-radius: 4px; background: #ffffff; cursor: pointer;
}
.checks { display: flex; flex-wrap: wrap; gap: 18px; margin: 12px 0; }
.checks label { display: inline-flex; align-items: center; gap: 7px; cursor: pointer; font-size: 13px; }
input[type=checkbox] { accent-color: var(--primary); width: 15px; height: 15px; }

.muted, .help { color: var(--muted); font-size: 12px; }
.help { margin-top: 4px; line-height: 1.45; }
.mono { font-family: ui-monospace, SFMono-Regular, Consolas, "Liberation Mono", monospace; font-size: 12px; }

.pre-wrap { position: relative; margin-top: 8px; }
.pre {
    overflow-x: auto; margin: 0; padding: 12px 72px 12px 14px; border-radius: 5px;
    border: 1px solid var(--border); background: var(--code-bg); color: var(--code-text);
    font: 12px/1.6 ui-monospace, SFMono-Regular, Consolas, monospace; white-space: pre;
}
.copy-btn {
    position: absolute; top: 8px; right: 8px; padding: 4px 9px; font-size: 11px; font-weight: 600;
    border: 1px solid var(--border-strong); border-radius: 4px;
    background: var(--surface); color: var(--text); cursor: pointer;
}
.copy-btn:hover { border-color: var(--primary); color: var(--primary); }

.log-list {
    border: 1px solid var(--border); border-radius: 5px; background: var(--surface);
    max-height: 540px; overflow-y: auto;
}
.log-row {
    display: flex; align-items: flex-start; gap: 10px;
    padding: 9px 14px; border-bottom: 1px solid #eef2f6;
    font: 12px/1.5 ui-monospace, SFMono-Regular, Consolas, monospace;
}
.log-row:last-child { border-bottom: 0; }
.log-row:hover { background: var(--surface-2); }
.log-dot { width: 8px; height: 8px; border-radius: 50%; margin-top: 5px; flex: 0 0 auto; background: var(--muted); }
.log-row.ok .log-dot { background: var(--success); }
.log-row.err .log-dot { background: var(--danger); }
.log-row.dry .log-dot { background: var(--warn); }

.tag-preview {
    display: inline-block; padding: 3px 9px; border-radius: 4px; color: #fff;
    font-size: 11.5px; font-weight: 600; margin: 2px 4px 2px 0;
}
details { margin-top: 14px; }
summary { cursor: pointer; color: var(--primary); font-weight: 600; font-size: 12.5px; }
.footer {
    margin-top: 28px; padding-top: 14px; border-top: 1px solid var(--border);
    color: var(--muted); font-size: 12px; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px;
}

@media (max-width: 760px) {
    .header-inner { padding: 12px 14px 0; }
    .shell { padding: 0 14px 28px; }
    .topbar { align-items: flex-start; }
    .card { padding: 14px; }
    .card > .table-wrap, .card form > .table-wrap { margin: 0 -14px; }
}
</style>
</head>
<body>
<div class="header-band">
    <div class="header-inner">
        <div class="topbar">
            <div class="brand">
                <span class="brand-mark">UM</span>
                <div>
                    <h1>MikroTik User Manager Sync</h1>
                    <div class="brand-sub">UISP CRM → RouterOS v7 (REST &amp; Native API) · Multi-router PPPoE provisioning</div>
                </div>
            </div>
            <div class="topbar-actions">
                <span class="pill info" title="Owner tag: <?= $escape(pluginOwnerTag($settings)) ?>">Branch: <?= $escape($settings['branchId']) ?></span>
                <?php if (!empty($settings['dryRun'])): ?>
                    <span class="pill warn">Global Dry-Run Active</span>
                <?php endif; ?>
                <form class="inline" method="post" action="public.php?tab=<?= $escape($tab) ?>">
                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                    <input type="hidden" name="return_tab" value="<?= $escape($tab) ?>">
                    <?php if (!empty($settings['enableCrmTags'])): ?>
                        <button class="btn" name="action" value="fix-tags" <?= !$routers ? 'disabled' : '' ?> title="Re-tag every client in CRM from the main router's current state. No router is changed.">Fix Tags</button>
                    <?php endif; ?>
                    <button class="btn primary" name="action" value="sync-all" <?= !$routers ? 'disabled' : '' ?>>
                        <?= !empty($settings['dryRun']) ? 'Run Dry-Run Sync' : 'Sync All Routers' ?>
                    </button>
                </form>
            </div>
        </div>

        <nav class="tabs" aria-label="Views">
            <a class="tab <?= $tab === 'overview' ? 'active' : '' ?>" href="public.php?tab=overview">Overview</a>
            <a class="tab <?= $tab === 'routers' ? 'active' : '' ?>" href="public.php?tab=routers">Routers <span class="tab-count"><?= count($routers) ?></span></a>
            <a class="tab <?= $tab === 'pppoe' ? 'active' : '' ?>" href="public.php?tab=pppoe">PPPoE</a>
            <a class="tab <?= $tab === 'users' ? 'active' : '' ?>" href="public.php?tab=users">Managed Users <span class="tab-count"><?= count($uniqueUsernames) ?></span></a>
            <a class="tab <?= $tab === 'preview' ? 'active' : '' ?>" href="public.php?tab=preview">Dry-Run Preview</a>
            <a class="tab <?= $tab === 'logs' ? 'active' : '' ?>" href="public.php?tab=logs">Logs <span class="tab-count"><?= count($logLines) ?></span></a>
            <a class="tab <?= $tab === 'settings' ? 'active' : '' ?>" href="public.php?tab=settings">Settings</a>
        </nav>
    </div>
</div>
<div class="shell">

    <?php if (!empty($settings['dryRun']) && $tab !== 'settings'): ?>
        <div class="banner warn">
            <span><strong>Global Dry-Run Mode is enabled.</strong> Scheduled syncs and manual pushes will simulate changes without modifying RouterOS or CRM tags.</span>
            <a class="btn sm" href="public.php?tab=settings">Change in Settings</a>
        </div>
    <?php endif; ?>
    <?php if ($notice !== ''): ?>
        <div class="banner success"><span><?= $escape($notice) ?></span></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="banner error"><span><?= $escape($error) ?></span></div>
    <?php endif; ?>

    <?php
    $viewFile = __DIR__ . '/views/' . $tab . '.php';
    if (is_file($viewFile)) {
        require $viewFile;
    }
    ?>

    <div class="footer">
        <span>UISP User Manager Sync · RouterOS v7 REST &amp; Native API</span>
        <span>Attributes: <code><?= $escape($settings['usernameAttribute']) ?></code> / <code><?= $escape($settings['passwordAttribute']) ?></code> · Timeout: <?= (int) $settings['httpTimeout'] ?>s</span>
    </div>
</div>
<script>
(function () {
    document.querySelectorAll('[data-copy-target]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = document.getElementById(btn.getAttribute('data-copy-target'));
            if (!target) return;
            var text = target.textContent || '';
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () {
                    var orig = btn.textContent;
                    btn.textContent = 'Copied';
                    setTimeout(function () { btn.textContent = orig; }, 1400);
                });
            }
        });
    });
})();
</script>
</body>
</html>
