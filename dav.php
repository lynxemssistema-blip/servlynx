<?php
/**
 * ServLynx Drive — Servidor WebDAV RFC 4918 para montar o QNAP como Disco Rigido (L:)
 * Endpoint: https://servlynx.lynxems.com.br/dav.php
 */

require_once __DIR__ . '/bridge_lib.php';

function dav_require_auth() {
    $user = $_SERVER['PHP_AUTH_USER'] ?? '';
    $pass = $_SERVER['PHP_AUTH_PW'] ?? '';

    if ($user === '' && $pass === '') {
        $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/Basic\s+(.+)/i', $hdr, $m)) {
            $decoded = base64_decode(trim($m[1]), true);
            if ($decoded !== false && strpos($decoded, ':') !== false) {
                list($user, $pass) = explode(':', $decoded, 2);
            }
        }
    }

    if ($user !== '') {
        $ip = get_client_ip();
        $rlKey = $ip . '|' . strtolower($user);
        $rl = check_rate_limit('dav_auth', $rlKey, 12, 900);
        $rlIp = check_rate_limit('dav_ip', $ip, 60, 900);
        if (!$rl['allowed'] || !$rlIp['allowed']) {
            $retry = max((int)($rl['retry_after'] ?? 0), (int)($rlIp['retry_after'] ?? 0));
            http_response_code(429);
            header('Retry-After: ' . max(1, $retry));
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Muitas tentativas WebDAV. Aguarde alguns minutos.';
            exit;
        }
        $res = find_authenticated_dav_user($user, $pass);
        if (!empty($res['user'])) {
            clear_rate_limit('dav_auth', $rlKey);
            return $res['user'];
        }
        if (($res['code'] ?? 401) === 401) {
            record_rate_limit_hit('dav_auth', $rlKey, 900);
            record_rate_limit_hit('dav_ip', $ip, 900);
        }
    }

    header('WWW-Authenticate: Basic realm="ServLynx Drive QNAP"');
    http_response_code(401);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Autenticacao ServLynx necessaria.';
    exit;
}

function dav_base_prefix() {
    static $prefix = null;
    if ($prefix !== null) return $prefix;
    $uri = $_SERVER['REQUEST_URI'] ?? '/dav.php/';
    $qPos = strpos($uri, '?');
    if ($qPos !== false) {
        $uri = substr($uri, 0, $qPos);
    }
    if ($uri === '/dav.php' || strpos($uri, '/dav.php') !== false) {
        $prefix = '/dav.php';
    } elseif ($uri === '/dav' || strpos($uri, '/dav/') === 0) {
        $prefix = '/dav';
    } else {
        $prefix = '/dav';
    }
    return $prefix;
}

function dav_strip_prefix($uriPath) {
    $posPhp = strpos($uriPath, '/dav.php');
    if ($posPhp !== false) {
        return substr($uriPath, $posPhp + 8);
    }
    if ($uriPath === '/dav' || strpos($uriPath, '/dav/') === 0) {
        return substr($uriPath, 4);
    }
    return null;
}

function dav_extract_path() {
    $uri = $_SERVER['REQUEST_URI'] ?? '/dav.php/';
    $qPos = strpos($uri, '?');
    if ($qPos !== false) {
        $uri = substr($uri, 0, $qPos);
    }
    $stripped = dav_strip_prefix($uri);
    $rel = ($stripped !== null) ? $stripped : ($_SERVER['PATH_INFO'] ?? '/');
    $rel = rawurldecode($rel);
    return normalize_rel_path($rel ?: '/');
}

function dav_extract_dest_path() {
    $destHdr = $_SERVER['HTTP_DESTINATION'] ?? '';
    if (!$destHdr) return '';
    $parsed = parse_url($destHdr);
    $uriPath = $parsed['path'] ?? $destHdr;
    $stripped = dav_strip_prefix($uriPath);
    $rel = ($stripped !== null) ? $stripped : $uriPath;
    return normalize_rel_path(rawurldecode($rel ?: '/'));
}

function dav_href($relPath, $isDir = false) {
    $prefix = dav_base_prefix();
    $norm = normalize_rel_path($relPath);
    if ($norm === '/') {
        return $prefix . '/';
    }
    $segs = explode('/', ltrim($norm, '/'));
    $enc = implode('/', array_map('rawurlencode', $segs));
    return $prefix . '/' . $enc . ($isDir ? '/' : '');
}

function dav_is_windows_probe($relPath) {
    $base = strtolower(basename(normalize_rel_path($relPath)));
    return in_array($base, ['desktop.ini', 'autorun.inf', 'thumbs.db', 'folder.jpg', 'folder.gif', '.ds_store'], true);
}

function dav_list_dir_raw($dirPath, $maxAge = 45) {
    $norm = normalize_rel_path($dirPath);
    $cacheFile = slx_dir_cache_file($norm, false);
    $now = time();
    if ($maxAge > 0 && file_exists($cacheFile)) {
        $cached = read_json_file($cacheFile, null);
        if (is_array($cached) && isset($cached['items']) && ($cached['updated_at'] ?? 0) >= $now - $maxAge) {
            return ['ok' => true, 'items' => $cached['items']];
        }
    }
    return slx_dir_cache_with_lock($norm, false, function ($lockedCacheFile) use ($norm, $maxAge) {
        $now = time();
        $cached = file_exists($lockedCacheFile) ? read_json_file($lockedCacheFile, null) : null;
        if ($maxAge > 0 && is_array($cached) && isset($cached['items']) && ($cached['updated_at'] ?? 0) >= $now - $maxAge) {
            return ['ok' => true, 'items' => $cached['items']];
        }
        $res = call_qnap_bridge('list_dir', ['path' => $norm, 'show_hidden' => false], 20);
        if (!empty($res['ok'])) {
            write_json_file($lockedCacheFile, [
                'path' => $norm,
                'items' => $res['items'] ?? [],
                'updated_at' => time()
            ]);
            return ['ok' => true, 'items' => $res['items'] ?? []];
        }
        if (is_array($cached) && isset($cached['items'])) {
            return ['ok' => true, 'items' => $cached['items'], 'stale' => true];
        }
        return [
            'ok' => false,
            'bridge_timeout' => !empty($res['bridge_timeout']),
            'error' => $res['error'] ?? 'Directory list error'
        ];
    });
}

function dav_xml_escape($s) {
    return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function dav_response_entry($relPath, $isDir, $size, $mtime, $name, $preloadedLock = false) {
    $href = dav_xml_escape(dav_href($relPath, $isDir));
    $ts = $mtime ? (int)$mtime : time();
    $httpDate = gmdate('D, d M Y H:i:s', $ts) . ' GMT';
    $isoDate = gmdate('Y-m-d\TH:i:s\Z', $ts);
    $etag = '"' . md5($relPath . ':' . $ts . ':' . $size) . '"';
    $display = dav_xml_escape($name === '' ? 'ServLynx Drive' : $name);

    static $diskQuota = null;
    if ($diskQuota === null) {
        $st = read_json_file(STATE_FILE, []);
        $diskQuota = is_array($st['qnap_status']['disk'] ?? null) ? $st['qnap_status']['disk'] : [];
    }

    $quotaXml = '';
    if ($isDir) {
        $typeXml = '<D:resourcetype><D:collection/></D:resourcetype>';
        $lenXml = '<D:getcontentlength>0</D:getcontentlength>';
        $mimeXml = '<D:getcontenttype>httpd/unix-directory</D:getcontenttype>';
        if (isset($diskQuota['avail'], $diskQuota['used'])) {
            $availBytes = max(0, (int)$diskQuota['avail']);
            $usedBytes = max(0, (int)$diskQuota['used']);
            $quotaXml = "\n        <D:quota-available-bytes>{$availBytes}</D:quota-available-bytes>\n        <D:quota-used-bytes>{$usedBytes}</D:quota-used-bytes>";
        }
    } else {
        $mime = detect_media_mime($name);
        $typeXml = '<D:resourcetype/>';
        $lenXml = '<D:getcontentlength>' . (int)$size . '</D:getcontentlength>';
        $mimeXml = '<D:getcontenttype>' . dav_xml_escape($mime) . '</D:getcontenttype>';
    }

    $supportedLockXml = "<D:supportedlock>\n"
        . "          <D:lockentry><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockentry>\n"
        . "          <D:lockentry><D:lockscope><D:shared/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockentry>\n"
        . "        </D:supportedlock>";

    $lockDiscXml = '';
    if (!$isDir) {
        $actLock = ($preloadedLock !== false) ? $preloadedLock : dav_locks_get($relPath);
        if (is_array($actLock) && !empty($actLock['token'])) {
            $ownerEsc = dav_xml_escape($actLock['owner'] ?? 'ServLynx');
            $tokEsc = dav_xml_escape($actLock['token']);
            $remSec = max(60, (int)($actLock['expires_at'] ?? time()) - time());
            $lockDiscXml = "\n        <D:lockdiscovery><D:activelock>\n"
                . "          <D:locktype><D:write/></D:locktype>\n"
                . "          <D:lockscope><D:exclusive/></D:lockscope>\n"
                . "          <D:depth>0</D:depth>\n"
                . "          <D:owner>{$ownerEsc}</D:owner>\n"
                . "          <D:timeout>Second-{$remSec}</D:timeout>\n"
                . "          <D:locktoken><D:href>{$tokEsc}</D:href></D:locktoken>\n"
                . "        </D:activelock></D:lockdiscovery>";
        }
    }

    return "  <D:response>\n"
         . "    <D:href>{$href}</D:href>\n"
         . "    <D:propstat>\n"
         . "      <D:prop>\n"
         . "        <D:displayname>{$display}</D:displayname>\n"
         . "        {$typeXml}\n"
         . "        {$lenXml}\n"
         . "        {$mimeXml}\n"
         . "        <D:getlastmodified>{$httpDate}</D:getlastmodified>\n"
         . "        <D:creationdate>{$isoDate}</D:creationdate>\n"
         . "        <D:getetag>{$etag}</D:getetag>\n"
         . "        {$supportedLockXml}{$lockDiscXml}{$quotaXml}\n"
         . "      </D:prop>\n"
         . "      <D:status>HTTP/1.1 200 OK</D:status>\n"
         . "    </D:propstat>\n"
         . "  </D:response>\n";
}

function dav_match_item_in_list($items, $targetName) {
    foreach ($items as $it) {
        if (($it['name'] ?? '') === $targetName) {
            return $it;
        }
    }
    foreach ($items as $it) {
        if (strcasecmp((string)($it['name'] ?? ''), (string)$targetName) === 0) {
            return $it;
        }
    }
    return null;
}

function dav_find_entry($user, $relPath) {
    $norm = normalize_rel_path($relPath);
    if ($norm === '/') {
        return ['exists' => true, 'canonical_path' => '/', 'is_dir' => true, 'size' => 0, 'mtime' => time(), 'name' => 'ServLynx Drive'];
    }
    if (dav_is_windows_probe($norm)) {
        return ['exists' => false];
    }
    $parent = normalize_rel_path(dirname($norm));
    $targetName = basename($norm);
    $sawBridgeError = false;
    if (is_path_allowed($user, $parent, 'list')) {
        $res = dav_list_dir_raw($parent, 45);
        if (!empty($res['ok'])) {
            $items = filter_items_for_user($user, $parent, $res['items'] ?? []);
            $matched = dav_match_item_in_list($items, $targetName);
            if ($matched) {
                $realName = (string)$matched['name'];
                $canon = ($parent === '/' ? '' : $parent) . '/' . $realName;
                return [
                    'exists' => true,
                    'canonical_path' => $canon,
                    'is_dir' => !empty($matched['is_dir']),
                    'size' => (int)($matched['size'] ?? 0),
                    'mtime' => (int)($matched['mtime'] ?? time()),
                    'name' => $realName
                ];
            }
            // Exact parent already listed cleanly and item is absent (case-insensitive check done)
            return ['exists' => false];
        }
        if (!empty($res['bridge_timeout'])) {
            $sawBridgeError = true;
        }
    }

    // Resolucao case-insensitive por segmento quando a pasta pai usou maiusculas/minusculas diferentes
    $segs = explode('/', ltrim($norm, '/'));
    $curDir = '/';
    $lastMatched = null;
    foreach ($segs as $idx => $seg) {
        if (!is_path_allowed($user, $curDir, 'list')) {
            return ['exists' => false, 'bridge_error' => $sawBridgeError];
        }
        $res = dav_list_dir_raw($curDir, 45);
        if (empty($res['ok'])) {
            return ['exists' => false, 'bridge_error' => ($sawBridgeError || !empty($res['bridge_timeout']))];
        }
        $items = filter_items_for_user($user, $curDir, $res['items'] ?? []);
        $matched = dav_match_item_in_list($items, $seg);
        if (!$matched) {
            return ['exists' => false];
        }
        $realName = (string)$matched['name'];
        $nextPath = ($curDir === '/' ? '' : $curDir) . '/' . $realName;
        if ($idx < count($segs) - 1 && empty($matched['is_dir'])) {
            return ['exists' => false];
        }
        $curDir = $nextPath;
        $lastMatched = $matched;
    }
    if (!$lastMatched) {
        return ['exists' => false, 'bridge_error' => $sawBridgeError];
    }
    return [
        'exists' => true,
        'canonical_path' => $curDir,
        'is_dir' => !empty($lastMatched['is_dir']),
        'size' => (int)($lastMatched['size'] ?? 0),
        'mtime' => (int)($lastMatched['mtime'] ?? time()),
        'name' => (string)$lastMatched['name']
    ];
}

function dav_exit_missing_or_unavailable($entry = null) {
    if (is_array($entry) && !empty($entry['bridge_error'])) {
        http_response_code(503);
        header('Retry-After: 2');
        header('Content-Type: text/plain; charset=utf-8');
        exit('Servidor QNAP temporariamente ocupado, tente novamente.');
    }
    http_response_code(404);
    exit('Not found');
}

function dav_resolve_target_path($user, $relPath) {
    $norm = normalize_rel_path($relPath);
    if ($norm === '/') return '/';
    $existing = dav_find_entry($user, $norm);
    if (!empty($existing['exists']) && !empty($existing['canonical_path'])) {
        return $existing['canonical_path'];
    }
    $parent = normalize_rel_path(dirname($norm));
    $parentEntry = dav_find_entry($user, $parent);
    if (!empty($parentEntry['exists']) && !empty($parentEntry['is_dir']) && !empty($parentEntry['canonical_path'])) {
        $pCanon = $parentEntry['canonical_path'];
        return ($pCanon === '/' ? '' : $pCanon) . '/' . basename($norm);
    }
    return $norm;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// Permite OPTIONS antes ou depois, mas Windows WebClient aceita 200 com headers DAV
if ($method === 'OPTIONS') {
    header('DAV: 1, 2');
    header('MS-Author-Via: DAV');
    header('Allow: OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, MKCOL, COPY, MOVE, LOCK, UNLOCK');
    header('Public: OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, MKCOL, COPY, MOVE, LOCK, UNLOCK');
    http_response_code(200);
    exit;
}

$currentUser = dav_require_auth();
$davPathRaw = dav_extract_path();

if (in_array($method, ['PROPFIND', 'GET', 'HEAD'], true) && dav_is_windows_probe($davPathRaw)) {
    http_response_code(404);
    exit('Not found');
}

$davPath = dav_resolve_target_path($currentUser, $davPathRaw);

if (!is_path_allowed($currentUser, $davPath, 'list')) {
    http_response_code(403);
    exit('Acesso negado.');
}

if (!empty($_GET['slx_bundle']) && in_array($method, ['GET', 'POST'], true)) {
    @set_time_limit(180);
    if ($davPath === '/' || !is_path_allowed($currentUser, $davPath, 'read')) {
        http_response_code(403);
        exit('Acesso negado.');
    }
    $entry = dav_find_entry($currentUser, $davPath);
    if (!$entry['exists']) {
        dav_exit_missing_or_unavailable($entry);
    }
    $davPath = $entry['canonical_path'] ?? $davPath;
    if (empty($entry['is_dir'])) {
        http_response_code(400);
        exit('Bundle requer uma pasta.');
    }
    $listRes = dav_list_dir_raw($davPath, 45);
    if (empty($listRes['ok'])) {
        dav_exit_missing_or_unavailable(['bridge_error' => !empty($listRes['bridge_timeout'])]);
    }
    $visible = filter_items_for_user($currentUser, $davPath, $listRes['items'] ?? []);

    $wantedMap = null;
    if ($method === 'POST') {
        $rawBody = file_get_contents('php://input');
        $decoded = json_decode((string)$rawBody, true);
        if (is_array($decoded) && isset($decoded['names']) && is_array($decoded['names'])) {
            $wantedMap = [];
            foreach ($decoded['names'] as $wn) {
                $wnLow = strtolower(trim((string)$wn));
                if ($wnLow !== '') $wantedMap[$wnLow] = true;
            }
        }
    }

    $cadExts = ['sldasm', 'slddrw', 'sldprt', 'easm', 'edrw', 'eprt', 'step', 'stp', 'iges', 'igs', 'dxf', 'dwg'];
    $candidates = [];
    foreach ($visible as $it) {
        if (!empty($it['is_dir'])) continue;
        $name = (string)($it['name'] ?? '');
        if ($name === '' || strpos($name, '~$') === 0 || dav_is_windows_probe($name)) continue;
        if ($wantedMap !== null) {
            if (!isset($wantedMap[strtolower($name)])) continue;
        } else {
            $ext = strtolower((string)($it['ext'] ?? pathinfo($name, PATHINFO_EXTENSION)));
            if (!in_array($ext, $cadExts, true)) continue;
        }
        $sz = (int)($it['size'] ?? 0);
        if ($sz < 0 || $sz > 64 * 1024 * 1024) continue;
        $itemPath = ($davPath === '/' ? '' : $davPath) . '/' . $name;
        if (!is_path_allowed($currentUser, $itemPath, 'read')) continue;
        $candidates[] = [
            'name' => $name,
            'path' => $itemPath,
            'size' => $sz,
            'mtime' => (int)($it['mtime'] ?? time())
        ];
    }

    $maxBytes = max(1024 * 1024, min(42 * 1024 * 1024, (int)($_GET['max_bytes'] ?? 36 * 1024 * 1024)));
    $maxFiles = max(1, min(35, (int)($_GET['max_files'] ?? 30)));

    $ready = [];
    $needFetch = [];
    $packedBytes = 0;
    $needFetchBytes = 0;
    foreach ($candidates as $c) {
        list($cBin, $cMeta) = inline_cache_paths($c['path']);
        $fresh = slx_is_inline_cache_fresh($cBin, $cMeta, 21600, $c['size'], $c['mtime'] > 0 ? $c['mtime'] : null);
        if (is_array($fresh)) {
            if (count($ready) < $maxFiles && (count($ready) === 0 || $packedBytes + $c['size'] <= $maxBytes)) {
                $ready[] = array_merge($c, ['bin' => $cBin]);
                $packedBytes += $c['size'];
            }
        } else {
            if (count($needFetch) < 8 && (count($needFetch) === 0 || $needFetchBytes + $c['size'] <= 24 * 1024 * 1024)) {
                $needFetch[] = $c;
                $needFetchBytes += $c['size'];
            }
        }
    }

    if (count($needFetch) > 0 && count($ready) < $maxFiles) {
        $reqs = [];
        $metaReqs = [];
        foreach ($needFetch as $nf) {
            $dlId = 'dl_' . bin2hex(random_bytes(8));
            $idx = count($reqs);
            $reqs[$idx] = ['action' => 'download_push', 'payload' => ['dl_id' => $dlId, 'path' => $nf['path']]];
            $metaReqs[$idx] = array_merge($nf, ['dl_id' => $dlId]);
        }
        $bres = call_qnap_bridge_batch($reqs, 40);
        foreach ($metaReqs as $idx => $nf) {
            $r = $bres[$idx] ?? null;
            $tmpBin = DOWNLOAD_DIR . '/' . $nf['dl_id'] . '.bin';
            if (!empty($r['ok']) && file_exists($tmpBin)) {
                $srcMt = (int)($r['mtime'] ?? ($nf['mtime'] > 0 ? $nf['mtime'] : time()));
                if (seed_inline_cache($nf['path'], $tmpBin, true, $r['filename'] ?? $nf['name'], $r['mime'] ?? '', $srcMt)) {
                    list($cBin) = inline_cache_paths($nf['path']);
                    if (count($ready) < $maxFiles && (count($ready) === 0 || $packedBytes + $nf['size'] <= $maxBytes)) {
                        $ready[] = array_merge($nf, ['bin' => $cBin, 'mtime' => $srcMt]);
                        $packedBytes += $nf['size'];
                    }
                } elseif (file_exists($tmpBin)) {
                    @unlink($tmpBin);
                }
            } elseif (file_exists($tmpBin)) {
                @unlink($tmpBin);
            }
        }
    }

    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        exit('ZipArchive indisponivel.');
    }
    $zipPath = UPLOAD_DIR . '/bundle_' . bin2hex(random_bytes(8)) . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        exit('Erro ao criar bundle ZIP.');
    }
    $manifestFiles = [];
    foreach ($ready as $rf) {
        if (file_exists($rf['bin']) && $zip->addFile($rf['bin'], $rf['name'])) {
            if (defined('ZipArchive::CM_STORE')) {
                @$zip->setCompressionName($rf['name'], ZipArchive::CM_STORE);
            }
            $manifestFiles[] = [
                'name' => $rf['name'],
                'size' => (int)$rf['size'],
                'mtime' => (int)$rf['mtime']
            ];
        }
    }
    $remainingCount = max(0, count($candidates) - count($manifestFiles));
    $zip->addFromString('_slx_manifest.json', json_encode([
        'path' => $davPath,
        'files' => $manifestFiles,
        'remaining' => $remainingCount
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $zip->close();

    $zipLen = @filesize($zipPath) ?: 0;
    http_response_code(200);
    header('Content-Type: application/zip');
    header('Content-Length: ' . $zipLen);
    header('X-SLX-Bundle-Files: ' . count($manifestFiles));
    header('X-SLX-Bundle-Remaining: ' . $remainingCount);
    header('Cache-Control: no-store');
    $fp = @fopen($zipPath, 'rb');
    if ($fp) {
        while (!feof($fp)) {
            echo fread($fp, 65536);
            if (ob_get_level() > 0) @ob_flush();
            flush();
        }
        fclose($fp);
    }
    @unlink($zipPath);
    exit;
}

if ($method === 'PROPFIND') {
    $depth = $_SERVER['HTTP_DEPTH'] ?? '1';
    $entry = dav_find_entry($currentUser, $davPath);
    if (!$entry['exists']) {
        dav_exit_missing_or_unavailable($entry);
    }
    $davPath = $entry['canonical_path'] ?? $davPath;

    $allLocks = dav_locks_get_all();
    $selfLock = !empty($entry['is_dir']) ? null : ($allLocks[slx_dav_lock_key($davPath)] ?? null);
    $entriesXml = dav_response_entry($davPath, $entry['is_dir'], $entry['size'], $entry['mtime'], $entry['name'], $selfLock);

    if ($entry['is_dir'] && strtolower((string)$depth) !== '0') {
        $listRes = dav_list_dir_raw($davPath, 45);
        if (empty($listRes['ok'])) {
            if (!empty($listRes['bridge_timeout'])) {
                dav_exit_missing_or_unavailable(['bridge_error' => true]);
            }
        } else {
            $children = filter_items_for_user($currentUser, $davPath, $listRes['items'] ?? []);
            foreach ($children as $ch) {
                $childPath = rtrim($davPath, '/') . '/' . ($ch['name'] ?? '');
                if ($davPath === '/') $childPath = '/' . ($ch['name'] ?? '');
                $chIsDir = !empty($ch['is_dir']);
                $chLock = $chIsDir ? null : ($allLocks[slx_dav_lock_key($childPath)] ?? null);
                $entriesXml .= dav_response_entry(
                    $childPath,
                    $chIsDir,
                    (int)($ch['size'] ?? 0),
                    (int)($ch['mtime'] ?? time()),
                    $ch['name'] ?? '',
                    $chLock
                );
            }
        }
    }

    http_response_code(207);
    header('Content-Type: application/xml; charset=utf-8');
    header('DAV: 1, 2');
    echo "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n"
       . "<D:multistatus xmlns:D=\"DAV:\">\n"
       . $entriesXml
       . "</D:multistatus>\n";
    exit;
}

function dav_extract_if_tokens() {
    $hdr = (string)($_SERVER['HTTP_IF'] ?? '');
    if ($hdr === '') return [];
    $out = [];
    if (preg_match_all('/<(opaquelocktoken:[^>]+)>/i', $hdr, $m)) {
        foreach ($m[1] as $tok) $out[] = trim($tok);
    }
    return $out;
}

function dav_assert_not_locked_by_other($path, $currentUser) {
    $lock = dav_locks_get($path);
    if (!$lock) return;
    $uid = (string)($currentUser['id'] ?? '');
    if (($lock['user_id'] ?? '') === $uid) return;
    $ifToks = dav_extract_if_tokens();
    foreach ($ifToks as $t) {
        if (hash_equals((string)($lock['token'] ?? ''), $t)) return;
    }
    http_response_code(423);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Arquivo em edicao por outro usuario (' . ($lock['owner'] ?? '') . ').');
}

if ($method === 'GET' || $method === 'HEAD') {
    if ($davPath === '/') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<h3>ServLynx Drive WebDAV</h3><p>Conecte este endereco como unidade de rede ou WebDAV no Windows/Celular.</p>';
        exit;
    }
    $entry = dav_find_entry($currentUser, $davPath);
    if (!$entry['exists']) {
        dav_exit_missing_or_unavailable($entry);
    }
    $davPath = $entry['canonical_path'] ?? $davPath;
    if ($entry['is_dir']) {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        echo '<h3>Pasta: ' . htmlspecialchars($davPath, ENT_QUOTES, 'UTF-8') . '</h3>';
        exit;
    }
    if (!is_path_allowed($currentUser, $davPath, 'read')) {
        http_response_code(403);
        exit('Acesso negado.');
    }
    $expectedSize = (int)($entry['size'] ?? 0);
    $expectedMtime = (int)($entry['mtime'] ?? 0);
    $fetched = fetch_qnap_file($davPath, true, false, $expectedSize, $expectedMtime > 0 ? $expectedMtime : null);
    if (empty($fetched['ok'])) {
        if (!empty($fetched['bridge_timeout'])) {
            dav_exit_missing_or_unavailable(['bridge_error' => true]);
        }
        http_response_code(404);
        exit('File error');
    }
    $verMtime = $expectedMtime > 0 ? $expectedMtime : (int)($fetched['src_mtime'] ?? time());
    $verEtag = '"' . md5($davPath . ':' . $verMtime . ':' . $expectedSize) . '"';
    serve_file_with_range($fetched['file'], $fetched['mime'], $fetched['filename'], true, !empty($fetched['cleanup']), 'private, no-cache, must-revalidate', $verMtime, $verEtag);
}

if ($method === 'PUT') {
    @set_time_limit(300);
    if ($davPath === '/' || !is_path_allowed($currentUser, $davPath, 'write')) {
        http_response_code(403);
        exit('Sem permissao de escrita nesta pasta.');
    }
    dav_assert_not_locked_by_other($davPath, $currentUser);
    $segs = explode('/', ltrim($davPath, '/'));
    if (count($segs) < 2) {
        http_response_code(403);
        exit('Crie uma pasta dentro de um compartilhamento.');
    }
    $existedEntry = dav_find_entry($currentUser, $davPath);
    $existedBefore = !empty($existedEntry['exists']);

    $parent = normalize_rel_path(dirname($davPath));
    $filename = basename($davPath);
    $upId = 'up_' . bin2hex(random_bytes(8));
    $destTmp = UPLOAD_DIR . '/' . $upId . '_' . preg_replace('/[^a-zA-Z0-9._\-]/', '_', $filename);

    $in = fopen('php://input', 'rb');
    $out = fopen($destTmp, 'wb');
    if (!$in || !$out) {
        http_response_code(500);
        exit;
    }
    stream_copy_to_stream($in, $out);
    fclose($in);
    fclose($out);

    $writtenSize = (int)(@filesize($destTmp) ?: 0);
    $seedTmp = null;
    if ($writtenSize > 0 && $writtenSize <= 8 * 1024 * 1024) {
        $seedTmp = $destTmp . '.seed';
        if (!@copy($destTmp, $seedTmp)) {
            $seedTmp = null;
        }
    }

    if ($writtenSize === 0) {
        @unlink($destTmp);
        $res = call_qnap_bridge('touch', [
            'path' => $parent,
            'name' => $filename,
            'content' => ''
        ], 30);
    } else {
        $res = call_qnap_bridge('upload_pull', [
            'up_id' => $upId,
            'filename' => $filename,
            'target_path' => $parent
        ], 110);
    }

    if (empty($res['ok'])) {
        if (file_exists($destTmp)) @unlink($destTmp);
        if ($seedTmp && file_exists($seedTmp)) @unlink($seedTmp);
        http_response_code(!empty($res['bridge_timeout']) ? 503 : 500);
        if (!empty($res['bridge_timeout'])) header('Retry-After: 2');
        exit($res['error'] ?? 'Upload error');
    }
    $nowTs = time();
    if ($writtenSize === 0) {
        seed_inline_cache($davPath, '', false, $filename, '', $nowTs);
    } elseif ($seedTmp && file_exists($seedTmp)) {
        seed_inline_cache($davPath, $seedTmp, true, $filename, '', $nowTs);
    } else {
        invalidate_inline_cache($davPath);
    }
    upsert_dir_cache_entry($parent, $filename, false, $writtenSize, $nowTs);
    http_response_code($existedBefore ? 204 : 201);
    exit;
}

if ($method === 'MKCOL') {
    if ($davPath === '/') {
        http_response_code(403);
        exit;
    }
    $parent = normalize_rel_path(dirname($davPath));
    $name = basename($davPath);
    if ($parent === '/') {
        if (($currentUser['role'] ?? '') !== 'admin' && !is_master_admin_user($currentUser)) {
            http_response_code(403);
            exit;
        }
    } elseif (!is_path_allowed($currentUser, $parent, 'write')) {
        http_response_code(403);
        exit('Sem permissao de escrita nesta pasta.');
    }
    $res = call_qnap_bridge('mkdir', [
        'path' => $parent,
        'name' => $name,
        'register_share' => ($parent === '/')
    ], 25);
    if (!empty($res['ok'])) {
        upsert_dir_cache_entry($parent, $name, true, 0, time());
        invalidate_dir_cache($davPath);
        http_response_code(201);
    } else {
        http_response_code(!empty($res['bridge_timeout']) ? 503 : 405);
    }
    exit;
}

if ($method === 'DELETE') {
    if ($davPath === '/' || !can_dav_write_delete_item($currentUser, $davPath)) {
        http_response_code(403);
        exit('Sem permissao para excluir este item.');
    }
    dav_assert_not_locked_by_other($davPath, $currentUser);
    $res = call_qnap_bridge('delete', ['paths' => [$davPath]], 35);
    if (!empty($res['ok'])) {
        dav_locks_release($davPath, $currentUser);
        invalidate_inline_cache($davPath);
        remove_dir_cache_entry(dirname($davPath), basename($davPath));
        invalidate_dir_cache($davPath);
        http_response_code(204);
    } else {
        http_response_code(!empty($res['bridge_timeout']) ? 503 : 404);
    }
    exit;
}

if ($method === 'MOVE' || $method === 'COPY') {
    $destPath = dav_resolve_target_path($currentUser, dav_extract_dest_path());
    if (!$destPath || $davPath === '/' || $destPath === '/' || !is_path_allowed($currentUser, $destPath, 'write')) {
        http_response_code(403);
        exit;
    }
    if (user_has_denied_descendant($currentUser, $davPath)) {
        http_response_code(403);
        exit('Pasta contem subpastas com acesso restrito.');
    }
    $srcParent = normalize_rel_path(dirname($davPath));
    $dstParent = normalize_rel_path(dirname($destPath));
    $isSameDirAtomicSwap = ($method === 'MOVE' && $srcParent === $dstParent && (is_transient_office_temp_path($davPath) || is_transient_office_temp_path($destPath)));
    if ($method === 'MOVE') {
        dav_assert_not_locked_by_other($davPath, $currentUser);
        dav_assert_not_locked_by_other($destPath, $currentUser);
        $canMoveSrc = $isSameDirAtomicSwap
            ? (is_path_allowed($currentUser, $davPath, 'write') && is_parent_writable($currentUser, $davPath))
            : (is_path_allowed($currentUser, $davPath, 'delete') && is_parent_writable($currentUser, $davPath));
        if (!$canMoveSrc) {
            http_response_code(403);
            exit;
        }
    } else {
        if (!is_path_allowed($currentUser, $davPath, 'read')) {
            http_response_code(403);
            exit;
        }
    }
    $dstName = basename($destPath);
    $overwrite = strtoupper(trim((string)($_SERVER['HTTP_OVERWRITE'] ?? 'T'))) !== 'F';
    $destEntry = dav_find_entry($currentUser, $destPath);
    $destExists = !empty($destEntry['exists']);

    if ($destExists) {
        if (!$overwrite) {
            http_response_code(412);
            exit('Precondition Failed');
        }
        if ($davPath !== $destPath) {
            $canOverwriteDest = $isSameDirAtomicSwap
                ? (is_path_allowed($currentUser, $destPath, 'write') && is_parent_writable($currentUser, $destPath))
                : (is_path_allowed($currentUser, $destPath, 'delete') && is_parent_writable($currentUser, $destPath));
            if (!$canOverwriteDest) {
                http_response_code(403);
                exit('Sem permissao para sobrescrever o destino.');
            }
            call_qnap_bridge('delete', ['paths' => [$destPath]], 25);
        }
    }

    if ($method === 'MOVE' && $srcParent === $dstParent) {
        $srcEntry = dav_find_entry($currentUser, $davPath);
        $res = call_qnap_bridge('rename', ['path' => $davPath, 'new_name' => $dstName], 25);
        if (!empty($res['ok'])) {
            invalidate_inline_cache($davPath);
            invalidate_inline_cache($destPath);
            remove_dir_cache_entry($srcParent, basename($davPath));
            if (!empty($srcEntry['exists'])) {
                upsert_dir_cache_entry(
                    $dstParent,
                    $dstName,
                    !empty($srcEntry['is_dir']),
                    (int)($srcEntry['size'] ?? 0),
                    (int)($srcEntry['mtime'] ?? time())
                );
            } else {
                invalidate_dir_cache($dstParent);
            }
            invalidate_dir_cache($davPath);
            invalidate_dir_cache($destPath);
            http_response_code($destExists ? 204 : 201);
        } else {
            http_response_code(!empty($res['bridge_timeout']) ? 503 : 400);
        }
        exit;
    }

    $action = ($method === 'MOVE') ? 'move' : 'copy';
    $res = call_qnap_bridge($action, [
        'sources' => [$davPath],
        'dest' => $dstParent,
        'deny_paths' => get_user_denied_descendants($currentUser, '/')
    ], 45);
    if (!empty($res['ok'])) {
        if ($method === 'MOVE') invalidate_inline_cache($davPath);
        invalidate_inline_cache($destPath);
        invalidate_dir_cache($srcParent);
        invalidate_dir_cache($dstParent);
        invalidate_dir_cache($davPath);
        // Caso tenha havido tambem mudanca de nome ao mover/copiar
        $srcBase = basename($davPath);
        if ($srcBase !== $dstName) {
            $movedPath = ($dstParent === '/' ? '' : $dstParent) . '/' . $srcBase;
            call_qnap_bridge('rename', ['path' => $movedPath, 'new_name' => $dstName], 20);
        }
        http_response_code($destExists ? 204 : 201);
    } else {
        http_response_code(400);
    }
    exit;
}

if ($method === 'LOCK') {
    if ($davPath === '/' || !is_path_allowed($currentUser, $davPath, 'write')) {
        http_response_code(403);
        exit('Sem permissao de edicao para travar este arquivo.');
    }
    $ifToks = dav_extract_if_tokens();
    $reqTok = $ifToks[0] ?? '';
    $acq = dav_locks_acquire($davPath, $currentUser, $reqTok, 3600);
    if (empty($acq['ok'])) {
        http_response_code(423);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Arquivo travado em edicao por ' . ($acq['lock']['owner'] ?? 'outro usuario') . '.');
    }
    $token = $acq['token'];
    $ownerEsc = dav_xml_escape($acq['lock']['owner'] ?? ($currentUser['email'] ?? 'ServLynx'));
    http_response_code(200);
    header('Content-Type: application/xml; charset=utf-8');
    header('Lock-Token: <' . $token . '>');
    echo "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n"
       . "<D:prop xmlns:D=\"DAV:\"><D:lockdiscovery><D:activelock>\n"
       . "  <D:locktype><D:write/></D:locktype>\n"
       . "  <D:lockscope><D:exclusive/></D:lockscope>\n"
       . "  <D:depth>0</D:depth>\n"
       . "  <D:owner>{$ownerEsc}</D:owner>\n"
       . "  <D:timeout>Second-3600</D:timeout>\n"
       . "  <D:locktoken><D:href>{$token}</D:href></D:locktoken>\n"
       . "</D:activelock></D:lockdiscovery></D:prop>\n";
    exit;
}

if ($method === 'UNLOCK') {
    $rawTok = trim((string)($_SERVER['HTTP_LOCK_TOKEN'] ?? ''));
    $tok = trim($rawTok, "<> \t\r\n");
    if (!dav_locks_release($davPath, $currentUser, $tok)) {
        http_response_code(403);
        exit('Lock pertence a outro usuario.');
    }
    http_response_code(204);
    exit;
}

if ($method === 'PROPPATCH') {
    $href = dav_xml_escape(dav_href($davPath, false));
    http_response_code(207);
    header('Content-Type: application/xml; charset=utf-8');
    echo "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n"
       . "<D:multistatus xmlns:D=\"DAV:\">\n"
       . "  <D:response><D:href>{$href}</D:href><D:propstat><D:prop/><D:status>HTTP/1.1 200 OK</D:status></D:propstat></D:response>\n"
       . "</D:multistatus>\n";
    exit;
}

http_response_code(405);
header('Allow: OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, MKCOL, COPY, MOVE, LOCK, UNLOCK');
