<?php
/**
 * ServLynx Explorer & QNAP Manager - Backend Gateway (Hostinger PHP 8.3)
 * Hospedado em: https://servlynx.lynxems.com.br
 * Comunica-se com o QNAP NAS (TS-231P) atraves da ponte segura em tempo real.
 */

require_once __DIR__ . '/bridge_lib.php';

// ==================== AUTENTICACAO DA API WEB ====================
function get_request_token() {
    $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/Bearer\s+(.+)/i', $hdr, $m)) {
        return trim($m[1]);
    }
    if (!empty($_SERVER['HTTP_X_AUTH_TOKEN'])) {
        return trim($_SERVER['HTTP_X_AUTH_TOKEN']);
    }
    if (!empty($_GET['token'])) {
        return trim($_GET['token']);
    }
    if (!empty($_COOKIE['servlynx_token'])) {
        return trim($_COOKIE['servlynx_token']);
    }
    return '';
}

function require_auth() {
    $token = get_request_token();
    if (!$token) {
        json_out(['ok' => false, 'error' => 'Sessao nao autenticada.'], 401);
    }
    $sessions = read_json_file(SESSIONS_FILE, []);
    if (!isset($sessions[$token])) {
        json_out(['ok' => false, 'error' => 'Sessao expirada ou invalida.'], 401);
    }
    $sess = $sessions[$token];
    if (($sess['expires_at'] ?? 0) < time()) {
        slx_sessions_remove($token);
        json_out(['ok' => false, 'error' => 'Sessao expirada ou invalida.'], 401);
    }
    $users = init_users_if_empty();
    foreach ($users as $u) {
        if ($u['id'] === $sess['user_id']) {
            if (empty($u['active'])) {
                json_out(['ok' => false, 'error' => 'Usuario desativado pelo administrador.'], 403);
            }
            return ['token' => $token, 'user' => $u];
        }
    }
    json_out(['ok' => false, 'error' => 'Usuario nao encontrado.'], 401);
}

function assert_private_folder_unlocked($user, $token, $path) {
    $pf = slx_find_private_folder_for_path($path);
    if ($pf === null) return;
    if (($user['id'] ?? '') !== ($pf['owner_user_id'] ?? '')) {
        json_out(['ok' => false, 'error' => 'Acesso negado: pasta privada de outro usuario.'], 403);
    }
    if (!slx_is_private_folder_unlocked($token, $pf['id'] ?? '')) {
        json_out([
            'ok' => false,
            'private_locked' => true,
            'private_id' => (string)($pf['id'] ?? ''),
            'share_name' => (string)($pf['share_name'] ?? ''),
            'masked_email' => slx_mask_email($pf['email'] ?? get_user_contact_email($user)),
            'error' => 'Esta pasta privada esta bloqueada. Digite a senha da pasta para abrir.'
        ], 423);
    }
}

function slx_format_private_folder_public(array $pf, string $token, array $user): array {
    $share = (string)($pf['share_name'] ?? '');
    return [
        'id' => (string)($pf['id'] ?? ''),
        'share_name' => $share,
        'path' => '/' . $share,
        'locked' => !slx_is_private_folder_unlocked($token, $pf['id'] ?? ''),
        'masked_email' => slx_mask_email($pf['email'] ?? get_user_contact_email($user)),
        'created_at' => (string)($pf['created_at'] ?? '')
    ];
}

// ==================== COMUNICACAO COM A PONTE QNAP ====================
function verify_bridge_secret() {
    $sec = $_SERVER['HTTP_X_BRIDGE_SECRET'] ?? ($_GET['secret'] ?? '');
    if (BRIDGE_SECRET === '' || !hash_equals(BRIDGE_SECRET, (string)$sec)) {
        json_out(['ok' => false, 'error' => 'Unauthorized bridge'], 403);
    }
}

// ==================== ROTEAMENTO ====================
$route = $_GET['route'] ?? ($_POST['route'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

init_users_if_empty();

// 1. Rotas da Ponte QNAP (Bridge Agent -> Hostinger)
if ($route === 'bridge_poll') {
    verify_bridge_secret();
    $agentId = $_GET['agent'] ?? 'qnap';
    $state = read_json_file(STATE_FILE, []);
    $state['last_heartbeat'] = time();
    $state['last_agent'] = $agentId;
    write_json_file(STATE_FILE, $state);

    if (mt_rand(1, 20) === 1) {
        cleanup_old_bridge_files();
    }

    $wait = min(14, max(1, (int)($_GET['wait'] ?? 12)));
    $deadline = microtime(true) + $wait;
    while (microtime(true) < $deadline) {
        $pending = @glob(QUEUE_DIR . '/*.json');
        if ($pending && count($pending) > 0) {
            sort($pending);
            $tasks = [];
            foreach ($pending as $file) {
                $claimed = $file . '.claimed';
                if (@rename($file, $claimed)) {
                    $task = read_json_file($claimed, null);
                    @unlink($claimed);
                    if (is_array($task)) {
                        $tasks[] = $task;
                    }
                    if (count($tasks) >= 8) break;
                }
            }
            if (count($tasks) > 0) {
                json_out(['ok' => true, 'tasks' => $tasks]);
            }
        }
        usleep(40000);
    }
    json_out(['ok' => true, 'tasks' => []]);
}

if ($route === 'bridge_reply') {
    verify_bridge_secret();
    $body = get_json_body();
    $req_id = basename((string)($body['id'] ?? ''));
    if (!$req_id) json_out(['ok' => false, 'error' => 'Missing id'], 400);
    write_json_file(RESP_DIR . '/' . $req_id . '.json', $body['result'] ?? ['ok' => false]);
    json_out(['ok' => true]);
}

if ($route === 'bridge_push_state') {
    verify_bridge_secret();
    $body = get_json_body();
    $state = read_json_file(STATE_FILE, []);
    $state['last_heartbeat'] = time();
    if (isset($body['agent'])) $state['last_agent'] = $body['agent'];
    if (isset($body['qnap_status'])) $state['qnap_status'] = $body['qnap_status'];
    if (isset($body['root_items'])) $state['root_items'] = $body['root_items'];
    if (isset($body['shares'])) $state['shares'] = $body['shares'];
    if (isset($body['qnap_users'])) $state['qnap_users'] = $body['qnap_users'];
    write_json_file(STATE_FILE, $state);
    json_out(['ok' => true]);
}

if ($route === 'bridge_get_upload') {
    verify_bridge_secret();
    $upId = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($_GET['id'] ?? ''));
    $matches = @glob(UPLOAD_DIR . '/' . $upId . '_*');
    if (!$upId || !$matches || !file_exists($matches[0])) {
        http_response_code(404);
        exit('Not found');
    }
    $f = $matches[0];
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    @unlink($f);
    exit;
}

if ($route === 'bridge_put_download') {
    verify_bridge_secret();
    $dlId = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($_GET['id'] ?? ''));
    if (!$dlId) json_out(['ok' => false, 'error' => 'Missing id'], 400);
    $dest = DOWNLOAD_DIR . '/' . $dlId . '.bin';
    $in = fopen('php://input', 'rb');
    $out = fopen($dest, 'wb');
    if (!$in || !$out) json_out(['ok' => false, 'error' => 'Stream open failed'], 500);
    stream_copy_to_stream($in, $out);
    fclose($in);
    fclose($out);
    json_out(['ok' => true, 'size' => filesize($dest)]);
}

// 2. Autenticacao Web
if ($route === 'login' && $method === 'POST') {
    $body = get_json_body();
    $login = trim((string)($body['email'] ?? ($body['username'] ?? '')));
    $pass = (string)($body['password'] ?? '');
    if (!$login || !$pass) {
        json_out(['ok' => false, 'error' => 'Informe usuario/e-mail e senha.'], 400);
    }
    $ip = get_client_ip();
    $rlKey = $ip . '|' . strtolower($login);
    $rl = check_rate_limit('login', $rlKey, 8, 900);
    $rlIp = check_rate_limit('login_ip', $ip, 40, 900);
    if (!$rl['allowed'] || !$rlIp['allowed']) {
        $retry = max((int)($rl['retry_after'] ?? 0), (int)($rlIp['retry_after'] ?? 0));
        header('Retry-After: ' . max(1, $retry));
        json_out(['ok' => false, 'error' => 'Muitas tentativas de login. Aguarde alguns minutos e tente novamente.'], 429);
    }
    $authRes = find_authenticated_user($login, $pass);
    if (!$authRes || empty($authRes['user'])) {
        if (($authRes['code'] ?? 401) === 401) {
            record_rate_limit_hit('login', $rlKey, 900);
            record_rate_limit_hit('login_ip', $ip, 900);
        }
        json_out(['ok' => false, 'error' => $authRes['error'] ?? 'E-mail/usuario ou senha incorretos.'], $authRes['code'] ?? 401);
    }
    clear_rate_limit('login', $rlKey);
    $found = $authRes['user'];
    $needsRehash = is_legacy_password_hash($found['password_hash'] ?? '');
    $needsEnc = (decrypt_password_reversible($found['password_enc'] ?? '') !== $pass);
    if ($needsRehash || $needsEnc) {
        $found = slx_with_json_lock(USERS_FILE, function () use ($found, $needsRehash, $pass) {
            $allUsers = init_users_if_empty();
            foreach ($allUsers as &$au) {
                if ($au['id'] === $found['id']) {
                    if ($needsRehash) {
                        $au['password_hash'] = hash_password_portable($pass);
                    }
                    $au['password_enc'] = encrypt_password_reversible($pass);
                    $found = $au;
                    break;
                }
            }
            unset($au);
            write_json_file(USERS_FILE, $allUsers);
            return $found;
        });
    }
    $token = 'slx_' . bin2hex(random_bytes(24));
    $now = time();
    slx_sessions_set($token, [
        'user_id' => $found['id'],
        'created_at' => $now,
        'expires_at' => $now + (86400 * 7)
    ]);
    @setcookie('servlynx_token', $token, [
        'expires' => $now + (86400 * 7),
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    json_out([
        'ok' => true,
        'token' => $token,
        'user' => sanitize_user_public($found),
        'bridge_online' => is_bridge_online()
    ]);
}

if ($route === 'register_personal' && $method === 'POST') {
    $ip = get_client_ip();
    $rl = check_rate_limit('register_personal_ip', $ip, 25, 3600);
    if (!$rl['allowed']) {
        header('Retry-After: ' . max(1, (int)($rl['retry_after'] ?? 60)));
        json_out(['ok' => false, 'error' => 'Limite de cadastros atingido neste endereco IP. Tente novamente mais tarde.'], 429);
    }

    $body = get_json_body();
    $name = trim((string)($body['name'] ?? ''));
    $email = trim((string)($body['email'] ?? ''));
    $phone = trim((string)($body['phone'] ?? ''));
    $folderName = trim((string)($body['folder_name'] ?? ''));
    $accPass = (string)($body['account_password'] ?? '');
    $accConfirm = (string)($body['account_password_confirm'] ?? '');
    $sameFolderPass = !empty($body['same_folder_password']);
    $folderPass = $sameFolderPass ? $accPass : (string)($body['folder_password'] ?? '');
    $folderConfirm = $sameFolderPass ? $accPass : (string)($body['folder_password_confirm'] ?? '');

    if (strlen($name) < 2 || strlen($name) > 60) {
        json_out(['ok' => false, 'error' => 'Informe seu nome completo (2 a 60 caracteres).'], 400);
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_out(['ok' => false, 'error' => 'Informe um e-mail valido obrigatorio (usado para login e recuperacao da senha da pasta).'], 400);
    }
    $emailRlKey = strtolower($email);
    $rlEmail = check_rate_limit('register_personal_email', $emailRlKey, 3, 3600);
    if (!$rlEmail['allowed']) {
        header('Retry-After: ' . max(1, (int)($rlEmail['retry_after'] ?? 60)));
        json_out(['ok' => false, 'error' => 'Muitas tentativas para este e-mail. Aguarde alguns minutos.'], 429);
    }
    if (!$folderName || !preg_match('/^[a-zA-Z0-9_\-\s]{2,40}$/', $folderName)) {
        json_out(['ok' => false, 'error' => 'Nome da pasta particular invalido. Use letras, numeros, espacos, - ou _ (2 a 40 caracteres).'], 400);
    }
    if (slx_is_reserved_private_share_name($folderName)) {
        json_out(['ok' => false, 'error' => 'Este nome de pasta e reservado pelo sistema. Escolha outro nome.'], 400);
    }
    if (slx_find_private_folder_by_share($folderName) !== null) {
        json_out(['ok' => false, 'error' => 'Ja existe uma pasta com este nome no servidor. Escolha outro nome.'], 409);
    }
    if (strlen($accPass) < 8) {
        json_out(['ok' => false, 'error' => 'A senha de acesso da conta deve ter no minimo 8 caracteres.'], 400);
    }
    if ($accConfirm !== $accPass) {
        json_out(['ok' => false, 'error' => 'A confirmacao da senha de acesso nao confere.'], 400);
    }
    if (strlen($folderPass) < 6) {
        json_out(['ok' => false, 'error' => 'A senha da pasta particular deve ter no minimo 6 caracteres.'], 400);
    }
    if ($folderConfirm !== $folderPass) {
        json_out(['ok' => false, 'error' => 'A confirmacao da senha da pasta particular nao confere.'], 400);
    }
    if (empty($body['terms_accepted'])) {
        json_out(['ok' => false, 'error' => 'Voce precisa ler e aceitar o Termo de Uso da Pasta Particular para continuar.'], 400);
    }
    $termsAcceptedAt = date('c');
    $termsVersion = 'v1.0-2026';

    $users = init_users_if_empty();
    $existingNas = [];
    foreach ($users as $u) {
        if (strcasecmp((string)($u['email'] ?? ''), $email) === 0 || strcasecmp((string)($u['username'] ?? ''), $email) === 0) {
            json_out(['ok' => false, 'error' => 'Ja existe uma conta cadastrada com este e-mail. Use a opcao Entrar.'], 409);
        }
        if (!empty($u['nas_username'])) {
            $existingNas[strtolower((string)$u['nas_username'])] = true;
        }
    }

    $nasUser = derive_qnap_username('', $email, $name, false);
    if ($nasUser === '') {
        $nasUser = 'p_' . bin2hex(random_bytes(4));
    }
    if (isset($existingNas[strtolower($nasUser)])) {
        $nasUser = substr($nasUser, 0, 22) . '_' . bin2hex(random_bytes(2));
    }

    // 1. Criar usuario QNAP isolado (sem acesso a shares da empresa)
    $uRes = call_qnap_bridge('create_qnap_user', [
        'username' => $nasUser,
        'password' => $accPass,
        'is_admin' => false
    ], 20);
    if (empty($uRes['ok'])) {
        json_out(['ok' => false, 'error' => $uRes['error'] ?? 'Falha ao provisionar conta particular no servidor.'], 502);
    }

    // 2. Criar compartilhamento privado exclusivo na raiz do QNAP
    $shRes = call_qnap_bridge('create_private_share', [
        'name' => $folderName,
        'nas_username' => $nasUser,
        'comment' => 'Pasta Particular - ' . $name
    ], 25);
    if (empty($shRes['ok'])) {
        call_qnap_bridge('delete_qnap_user', ['username' => $nasUser], 15);
        json_out(['ok' => false, 'error' => $shRes['error'] ?? 'Falha ao criar sua pasta particular no servidor.'], 400);
    }

    record_rate_limit_hit('register_personal_ip', $ip, 3600);
    record_rate_limit_hit('register_personal_email', $emailRlKey, 3600);

    $newUser = [
        'id' => 'usr_' . bin2hex(random_bytes(6)),
        'name' => $name,
        'email' => $email,
        'username' => $email,
        'phone' => $phone,
        'notify_email' => $email,
        'password_hash' => hash_password_portable($accPass),
        'password_enc' => encrypt_password_reversible($accPass),
        'role' => 'user',
        'account_type' => 'personal',
        'active' => true,
        'allowed_shares' => [],
        'path_access' => [],
        'permissions' => [
            'read' => true,
            'write' => true,
            'delete' => true,
            'manage_users' => false,
            'manage_shares' => false,
            'manage_qnap' => false
        ],
        'nas_username' => $nasUser,
        'dav_key' => 'slxdav_' . bin2hex(random_bytes(12)),
        'terms_accepted' => true,
        'terms_version' => $termsVersion,
        'terms_accepted_at' => $termsAcceptedAt,
        'terms_accepted_ip' => $ip,
        'created_at' => $termsAcceptedAt
    ];
    $dupEmail = slx_with_json_lock(USERS_FILE, function () use ($newUser, $email) {
        $lockedUsers = init_users_if_empty();
        foreach ($lockedUsers as $lu) {
            if (strcasecmp((string)($lu['email'] ?? ''), $email) === 0 || strcasecmp((string)($lu['username'] ?? ''), $email) === 0) {
                return true;
            }
        }
        $lockedUsers[] = $newUser;
        write_json_file(USERS_FILE, $lockedUsers);
        return false;
    });
    if ($dupEmail) {
        call_qnap_bridge('delete_qnap_user', ['username' => $nasUser], 15);
        json_out(['ok' => false, 'error' => 'Ja existe uma conta cadastrada com este e-mail. Use a opcao Entrar.'], 409);
    }

    $pf = [
        'id' => 'pf_' . bin2hex(random_bytes(8)),
        'owner_user_id' => $newUser['id'],
        'owner_name' => $name,
        'nas_username' => $nasUser,
        'share_name' => $folderName,
        'email' => $email,
        'password_hash' => hash_password_portable($folderPass),
        'temp_password_hash' => '',
        'temp_expires_at' => 0,
        'temp_change_token' => '',
        'temp_change_expires_at' => 0,
        'terms_accepted' => true,
        'terms_version' => $termsVersion,
        'terms_accepted_at' => $termsAcceptedAt,
        'terms_accepted_ip' => $ip,
        'created_at' => $termsAcceptedAt,
        'updated_at' => $termsAcceptedAt
    ];
    slx_with_json_lock(PRIVATE_FOLDERS_FILE, function () use ($pf) {
        $allPf = slx_get_private_folders();
        $allPf[] = $pf;
        slx_save_private_folders($allPf);
    });

    $token = 'slx_' . bin2hex(random_bytes(24));
    $now = time();
    slx_sessions_set($token, [
        'user_id' => $newUser['id'],
        'created_at' => $now,
        'expires_at' => $now + (86400 * 7),
        'unlocked_vaults' => [$pf['id'] => $now]
    ]);
    @setcookie('servlynx_token', $token, [
        'expires' => $now + (86400 * 7),
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    invalidate_dir_cache('/');

    json_out([
        'ok' => true,
        'token' => $token,
        'user' => sanitize_user_public($newUser),
        'folder' => slx_format_private_folder_public($pf, $token, $newUser),
        'bridge_online' => is_bridge_online(),
        'message' => 'Conta e Pasta Particular criadas com sucesso! Voce ja esta conectado.'
    ]);
}

if ($route === 'logout') {
    $token = get_request_token();
    if ($token) {
        slx_sessions_remove($token);
    }
    @setcookie('servlynx_token', '', time() - 3600, '/');
    json_out(['ok' => true]);
}

if ($route === 'health') {
    $state = read_json_file(STATE_FILE, []);
    json_out([
        'ok' => true,
        'service' => 'ServLynx Explorer Gateway',
        'bridge_online' => is_bridge_online(),
        'last_heartbeat' => $state['last_heartbeat'] ?? null,
        'last_agent' => $state['last_agent'] ?? null
    ]);
}

function find_user_for_recovery($loginRaw) {
    $login = trim((string)$loginRaw);
    if ($login === '') return null;
    $users = init_users_if_empty();
    foreach ($users as $u) {
        if (user_matches_login($u, $login)) {
            return $u;
        }
    }
    $waNorm = normalize_whatsapp_number($login);
    if (strlen($waNorm) >= 10) {
        foreach ($users as $u) {
            $uWa = normalize_whatsapp_number($u['phone'] ?? '');
            if ($uWa !== '' && $uWa === $waNorm) {
                return $u;
            }
        }
    }
    return null;
}

if ($route === 'forgot_password' && $method === 'POST') {
    $body = get_json_body();
    $login = trim((string)($body['login'] ?? ($body['email'] ?? '')));
    $channel = strtolower(trim((string)($body['channel'] ?? 'both')));
    if (!in_array($channel, ['both', 'email', 'whatsapp'], true)) $channel = 'both';
    if ($login === '') {
        json_out(['ok' => false, 'error' => 'Informe seu usuario, e-mail ou WhatsApp cadastrado.'], 400);
    }
    $ip = get_client_ip();
    $rl = check_rate_limit('forgot_ip', $ip, 5, 900);
    if (!$rl['allowed']) {
        header('Retry-After: ' . max(1, (int)$rl['retry_after']));
        json_out(['ok' => false, 'error' => 'Muitas solicitacoes de recuperacao. Aguarde alguns minutos e tente novamente.'], 429);
    }
    record_rate_limit_hit('forgot_ip', $ip, 900);
    $found = find_user_for_recovery($login);
    if (!$found) {
        json_out(['ok' => false, 'error' => 'Nenhum usuario encontrado com este login, e-mail ou WhatsApp.'], 404);
    }
    if (empty($found['active'])) {
        json_out(['ok' => false, 'error' => 'Esta conta esta desativada. Contate o administrador.'], 403);
    }

    $code = (string)random_int(100000, 999999);
    $tokens = read_json_file(RESET_TOKENS_FILE, []);
    $now = time();
    foreach ($tokens as $tk => $tv) {
        if (($tv['expires_at'] ?? 0) < $now) unset($tokens[$tk]);
    }
    $tokens[$found['id']] = [
        'code' => $code,
        'expires_at' => $now + 900,
        'attempts' => 0
    ];
    write_json_file(RESET_TOKENS_FILE, $tokens);

    $userName = $found['name'] ?? 'Usuario';
    $userLogin = $found['email'] ?? ($found['username'] ?? '');
    $targetEmail = get_user_contact_email($found);
    $targetPhone = trim((string)($found['phone'] ?? ''));

    $waMsg = "🔐 *Recuperação de Senha — ServLynx Explorer*\n\n"
        . "Olá, *{$userName}*!\n"
        . "👤 *Usuário / Login:* {$userLogin}\n"
        . "🔢 *Código de Recuperação (6 dígitos):* *{$code}* _(válido por 15 min)_\n\n"
        . "Digite este código na tela \"Esqueci minha senha\" em https://servlynx.lynxems.com.br para definir uma nova senha.";

    $htmlMsg = '<div style="font-family:Segoe UI,Arial,sans-serif;background:#f3f4f8;padding:24px;color:#0f172a">'
        . '<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:12px;border:1px solid #e2e8f0;overflow:hidden">'
        . '<div style="background:#0067c0;color:#fff;padding:16px 22px"><h2 style="margin:0;font-size:18px">Recuperação de Acesso — ServLynx</h2></div>'
        . '<div style="padding:20px 22px;font-size:14px;line-height:1.5">'
        . '<p style="margin-top:0">Olá, <strong>' . htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') . '</strong>!</p>'
        . '<p>Recebemos uma solicitação de recuperação de senha para sua conta:</p>'
        . '<table style="width:100%;border-collapse:collapse;background:#f8fafc;border:1px solid #cbd5e1">'
        . '<tr><td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;color:#475569">Usuário / Login</td><td style="padding:8px 12px;border-bottom:1px solid #e2e8f0"><strong>' . htmlspecialchars($userLogin, ENT_QUOTES, 'UTF-8') . '</strong></td></tr>'
        . '<tr><td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;color:#475569">Código de Recuperação</td><td style="padding:8px 12px;border-bottom:1px solid #e2e8f0"><span style="font-size:20px;font-weight:700;letter-spacing:3px;color:#0067c0">' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</span> <span style="font-size:12px;color:#64748b">(15 min)</span></td></tr>'
        . '</table>'
        . '<p style="margin:16px 0 0;font-size:12.5px;color:#64748b">Informe este código na tela "Esqueci minha senha" em https://servlynx.lynxems.com.br para definir uma nova senha.</p>'
        . '</div></div></div>';

    if ($targetEmail === '' && $targetPhone === '') {
        $cfg = get_notify_config();
        $supEmail = $cfg['smtp_user'] ?? 'suporte@lynxems.com.br';
        $supWa = $cfg['support_whatsapp'] ?? '553171094030';
        $supText = "⚠️ *Solicitação de Recuperação de Senha (ServLynx)*\n\nO usuário *{$userName}* (`{$userLogin}`) solicitou recuperação de senha, porém não possui e-mail/WhatsApp cadastrado.\n🔢 Código gerado: *{$code}*";
        @send_servlynx_email($supEmail, "Recuperacao de senha solicitada: {$userName}", '<p>' . nl2br(htmlspecialchars($supText, ENT_QUOTES, 'UTF-8')) . '</p>');
        @send_servlynx_whatsapp($supWa, $supText);
        json_out([
            'ok' => true,
            'notified_support' => true,
            'sent_email' => false,
            'sent_whatsapp' => false,
            'message' => 'Sua conta nao possui e-mail ou WhatsApp cadastrado. O suporte Lynx foi notificado automaticamente com seu codigo de recuperacao.'
        ]);
    }

    $sentEmail = false;
    $sentWa = false;
    $errors = [];

    if ($targetEmail !== '' && $channel !== 'whatsapp') {
        $er = send_servlynx_email($targetEmail, 'Recuperacao de Senha — ServLynx Explorer', $htmlMsg);
        if (!empty($er['ok'])) $sentEmail = true;
        else $errors[] = 'E-mail: ' . ($er['error'] ?? 'falha');
    }
    if ($targetPhone !== '' && $channel !== 'email') {
        $wr = send_servlynx_whatsapp($targetPhone, $waMsg);
        if (!empty($wr['ok'])) $sentWa = true;
        else $errors[] = 'WhatsApp: ' . ($wr['error'] ?? 'falha');
    }

    if (!$sentEmail && !$sentWa) {
        $errDetail = count($errors) ? implode(' | ', $errors) : 'Nenhum canal compativel cadastrado nesta conta.';
        json_out(['ok' => false, 'error' => 'Nao foi possivel enviar a recuperacao: ' . $errDetail], 502);
    }

    $via = [];
    if ($sentEmail) $via[] = 'E-mail';
    if ($sentWa) $via[] = 'WhatsApp';
    json_out([
        'ok' => true,
        'sent_email' => $sentEmail,
        'sent_whatsapp' => $sentWa,
        'message' => 'Codigo e dados de acesso enviados via ' . implode(' e ', $via) . '!'
    ]);
}

if ($route === 'reset_password' && $method === 'POST') {
    $body = get_json_body();
    $login = trim((string)($body['login'] ?? ($body['email'] ?? '')));
    $code = trim((string)($body['code'] ?? ''));
    $newPass = (string)($body['new_password'] ?? '');

    if (!$login || !$code || strlen($newPass) < 8) {
        json_out(['ok' => false, 'error' => 'Informe usuario/login, o codigo de 6 digitos e a nova senha (min. 8 caracteres).'], 400);
    }
    $found = find_user_for_recovery($login);
    if (!$found) {
        json_out(['ok' => false, 'error' => 'Usuario nao encontrado.'], 404);
    }

    $tokens = read_json_file(RESET_TOKENS_FILE, []);
    $tok = $tokens[$found['id']] ?? null;
    if (!is_array($tok) || ($tok['expires_at'] ?? 0) < time()) {
        unset($tokens[$found['id']]);
        write_json_file(RESET_TOKENS_FILE, $tokens);
        json_out(['ok' => false, 'error' => 'Codigo expirado ou nao solicitado. Solicite um novo codigo.'], 400);
    }
    $tok['attempts'] = (int)($tok['attempts'] ?? 0) + 1;
    if ($tok['attempts'] > 5) {
        unset($tokens[$found['id']]);
        write_json_file(RESET_TOKENS_FILE, $tokens);
        json_out(['ok' => false, 'error' => 'Muitas tentativas incorretas. Solicite um novo codigo.'], 429);
    }
    if (!hash_equals((string)$tok['code'], $code)) {
        $tokens[$found['id']] = $tok;
        write_json_file(RESET_TOKENS_FILE, $tokens);
        json_out(['ok' => false, 'error' => 'Codigo de recuperacao incorreto.'], 400);
    }

    unset($tokens[$found['id']]);
    write_json_file(RESET_TOKENS_FILE, $tokens);

    $users = init_users_if_empty();
    $updated = null;
    foreach ($users as &$u) {
        if ($u['id'] === $found['id']) {
            $u['password_hash'] = hash_password_portable($newPass);
            $u['password_enc'] = encrypt_password_reversible($newPass);
            $u['updated_at'] = date('c');
            $updated = $u;
            break;
        }
    }
    unset($u);
    write_json_file(USERS_FILE, $users);
    revoke_user_sessions($found['id']);
    ensure_user_dav_key($found['id'], true);

    if ($updated && !empty($updated['nas_username'])) {
        call_qnap_bridge('change_qnap_password', [
            'username' => $updated['nas_username'],
            'password' => $newPass
        ], 15);
    }
    json_out(['ok' => true, 'message' => 'Senha redefinida com sucesso! Voce ja pode fazer login.']);
}

if ($route === 'change_password_public' && $method === 'POST') {
    $body = get_json_body();
    $login = trim((string)($body['login'] ?? ($body['email'] ?? '')));
    $currentPass = (string)($body['current_password'] ?? '');
    $newPass = (string)($body['new_password'] ?? '');
    if (!$login || !$currentPass) {
        json_out(['ok' => false, 'error' => 'Informe usuario/e-mail e sua senha atual.'], 400);
    }
    if (strlen($newPass) < 8) {
        json_out(['ok' => false, 'error' => 'A nova senha deve ter no minimo 8 caracteres.'], 400);
    }
    $ip = get_client_ip();
    $rlKey = $ip . '|' . strtolower($login);
    $rl = check_rate_limit('change_pw', $rlKey, 6, 900);
    $rlIp = check_rate_limit('change_pw_ip', $ip, 40, 900);
    if (!$rl['allowed'] || !$rlIp['allowed']) {
        $retry = max((int)($rl['retry_after'] ?? 0), (int)($rlIp['retry_after'] ?? 0));
        header('Retry-After: ' . max(1, $retry));
        json_out(['ok' => false, 'error' => 'Muitas tentativas de alteracao de senha. Aguarde alguns minutos.'], 429);
    }
    $authRes = find_authenticated_user($login, $currentPass);
    if (!$authRes || empty($authRes['user'])) {
        if (($authRes['code'] ?? 401) === 401) {
            record_rate_limit_hit('change_pw', $rlKey, 900);
            record_rate_limit_hit('change_pw_ip', $ip, 900);
        }
        json_out(['ok' => false, 'error' => $authRes['error'] ?? 'Usuario ou senha atual incorretos.'], $authRes['code'] ?? 401);
    }
    clear_rate_limit('change_pw', $rlKey);
    $targetUser = $authRes['user'];
    $users = init_users_if_empty();
    $updated = null;
    foreach ($users as &$u) {
        if ($u['id'] === $targetUser['id']) {
            $u['password_hash'] = hash_password_portable($newPass);
            $u['password_enc'] = encrypt_password_reversible($newPass);
            $u['updated_at'] = date('c');
            $updated = $u;
            break;
        }
    }
    unset($u);
    write_json_file(USERS_FILE, $users);
    revoke_user_sessions($targetUser['id']);
    ensure_user_dav_key($targetUser['id'], true);

    if ($updated && !empty($updated['nas_username'])) {
        call_qnap_bridge('change_qnap_password', [
            'username' => $updated['nas_username'],
            'password' => $newPass
        ], 15);
    }
    json_out(['ok' => true, 'message' => 'Senha alterada com sucesso no ServLynx e no QNAP!']);
}

function slx_validate_sync_folders(array $user, array $rawPaths): array {
    $out = [];
    $seen = [];
    foreach ($rawPaths as $rp) {
        $norm = normalize_rel_path((string)$rp);
        if ($norm === '/' || $norm === '') {
            continue;
        }
        if (isset($seen[$norm])) {
            continue;
        }
        $seen[$norm] = true;
        $norm = assert_path_allowed($user, $norm, 'list');
        if (user_has_denied_descendant($user, $norm)) {
            json_out([
                'ok' => false,
                'error' => "A pasta '{$norm}' contem subpastas restritas para seu usuario. Selecione apenas as subpastas especificas liberadas."
            ], 403);
        }
        $eff = get_effective_path_mode($user, $norm);
        if ($eff !== 'rw' && $eff !== 'ro') {
            json_out([
                'ok' => false,
                'error' => "Sem permissao direta na pasta '{$norm}'. Selecione a subpasta especifica liberada."
            ], 403);
        }
        $out[] = ['path' => $norm, 'mode' => $eff];
    }
    if (count($out) === 0) {
        json_out(['ok' => false, 'error' => 'Selecione pelo menos uma pasta valida para sincronizar (nao pode ser a raiz /).'], 400);
    }
    return $out;
}

function slx_parse_sync_paths_input($raw): array {
    if (is_array($raw)) {
        return array_values(array_filter(array_map('strval', $raw), fn($v) => trim($v) !== ''));
    }
    $s = trim((string)$raw);
    if ($s === '') return [];
    if ($s[0] === '[') {
        $dec = json_decode($s, true);
        if (is_array($dec)) {
            return array_values(array_filter(array_map('strval', $dec), fn($v) => trim($v) !== ''));
        }
    }
    return array_values(array_filter(array_map('trim', explode('|', $s)), fn($v) => $v !== ''));
}

// Endpoint publico por ticket temporario (uso unico, 30 min) para o instalador Syncthing PC parear sozinho
if ($route === 'sync_pair_device' && $method === 'POST') {
    $body = get_json_body();
    $ticketStr = trim((string)($body['ticket'] ?? ''));
    $pairUser = null;
    $folders = null;
    $tokenUsed = '';

    if ($ticketStr !== '') {
        $tickets = read_json_file(SYNC_TICKETS_FILE, []);
        $now = time();
        foreach ($tickets as $tk => $tv) {
            if (($tv['expires_at'] ?? 0) < $now) unset($tickets[$tk]);
        }
        $tRow = $tickets[$ticketStr] ?? null;
        if (!is_array($tRow) || ($tRow['expires_at'] ?? 0) < $now) {
            write_json_file(SYNC_TICKETS_FILE, $tickets);
            json_out(['ok' => false, 'error' => 'Ticket de pareamento expirado ou invalido. Gere um novo instalador no portal.'], 403);
        }
        $users = init_users_if_empty();
        foreach ($users as $uRow) {
            if (($uRow['id'] ?? '') === ($tRow['user_id'] ?? '') && !empty($uRow['active'])) {
                $pairUser = $uRow;
                break;
            }
        }
        if (!$pairUser) {
            unset($tickets[$ticketStr]);
            write_json_file(SYNC_TICKETS_FILE, $tickets);
            json_out(['ok' => false, 'error' => 'Usuario do ticket nao encontrado ou desativado.'], 403);
        }
        $rawPaths = is_array($tRow['paths'] ?? null) ? $tRow['paths'] : [];
        $folders = slx_validate_sync_folders($pairUser, $rawPaths);
        unset($tickets[$ticketStr]);
        write_json_file(SYNC_TICKETS_FILE, $tickets);
    } else {
        $authCtx = require_auth();
        $pairUser = $authCtx['user'];
        $tokenUsed = $authCtx['token'];
        $rawPaths = slx_parse_sync_paths_input($body['paths'] ?? []);
        $folders = slx_validate_sync_folders($pairUser, $rawPaths);
        foreach ($folders as $vf) {
            assert_private_folder_unlocked($pairUser, $tokenUsed, $vf['path']);
        }
    }

    $devId = strtoupper(trim((string)($body['device_id'] ?? '')));
    $devName = trim((string)($body['device_name'] ?? 'Dispositivo'));
    if ($devId === '') {
        json_out(['ok' => false, 'error' => 'Informe o ID do dispositivo (Device ID) do Syncthing.'], 400);
    }
    $pairRes = call_qnap_bridge('syncthing_pair_device', [
        'device_id' => $devId,
        'device_name' => $devName,
        'owner_user' => $pairUser['name'] ?? ($pairUser['email'] ?? ''),
        'folders' => $folders
    ], 25);
    if (empty($pairRes['ok'])) {
        json_out(['ok' => false, 'error' => $pairRes['error'] ?? 'Falha ao parear dispositivo no QNAP.'], 502);
    }

    $normDevId = (string)($pairRes['device_id'] ?? $devId);
    $devices = read_json_file(SYNC_DEVICES_FILE, []);
    $foundIdx = -1;
    foreach ($devices as $idx => $dv) {
        if (strcasecmp((string)($dv['device_id'] ?? ''), $normDevId) === 0 && ($dv['user_id'] ?? '') === $pairUser['id']) {
            $foundIdx = $idx;
            break;
        }
    }
    $record = [
        'device_id' => $normDevId,
        'device_name' => (string)($pairRes['device_name'] ?? $devName),
        'user_id' => $pairUser['id'],
        'user_name' => $pairUser['name'] ?? '',
        'kind' => (string)($body['kind'] ?? ($ticketStr !== '' ? 'pc' : 'mobile')),
        'folders' => $pairRes['folders'] ?? [],
        'paired_at' => date('c')
    ];
    if ($foundIdx >= 0) {
        $devices[$foundIdx] = $record;
    } else {
        $devices[] = $record;
    }
    write_json_file(SYNC_DEVICES_FILE, $devices);
    json_out([
        'ok' => true,
        'qnap_device_id' => $pairRes['qnap_device_id'] ?? '',
        'device_id' => $normDevId,
        'device_name' => $record['device_name'],
        'folders' => $pairRes['folders'] ?? []
    ]);
}

// A partir daqui todas as rotas exigem autenticacao
$auth = require_auth();
$currentUser = $auth['user'];

if ($route === 'me') {
    json_out([
        'ok' => true,
        'user' => sanitize_user_public($currentUser),
        'bridge_online' => is_bridge_online()
    ]);
}

if ($route === 'update_profile' && $method === 'POST') {
    $body = get_json_body();
    $currentPass = (string)($body['current_password'] ?? '');
    $newName = trim((string)($body['name'] ?? ($currentUser['name'] ?? '')));
    $newEmail = trim((string)($body['email'] ?? ($body['username'] ?? ($currentUser['email'] ?? ''))));
    $newPass = (string)($body['new_password'] ?? '');

    if (!$currentPass || !verify_password_portable($currentPass, $currentUser['password_hash'] ?? '')) {
        json_out(['ok' => false, 'error' => 'Senha atual incorreta.'], 403);
    }
    if (!$newName || !$newEmail) {
        json_out(['ok' => false, 'error' => 'Nome e login/e-mail nao podem ficar vazios.'], 400);
    }
    if ($newPass !== '' && strlen($newPass) < 8) {
        json_out(['ok' => false, 'error' => 'A nova senha deve ter no minimo 8 caracteres.'], 400);
    }

    $users = init_users_if_empty();
    foreach ($users as $other) {
        if ($other['id'] !== $currentUser['id']) {
            if (strcasecmp($other['email'] ?? '', $newEmail) === 0 || strcasecmp($other['username'] ?? '', $newEmail) === 0) {
                json_out(['ok' => false, 'error' => 'Este login/e-mail ja esta em uso por outro usuario.'], 409);
            }
        }
    }

    $updated = null;
    foreach ($users as &$u) {
        if ($u['id'] === $currentUser['id']) {
            $u['name'] = $newName;
            $u['email'] = $newEmail;
            $u['username'] = $newEmail;
            if (array_key_exists('phone', $body)) {
                $u['phone'] = trim((string)$body['phone']);
            }
            if (array_key_exists('notify_email', $body)) {
                $candNotify = trim((string)$body['notify_email']);
                if ($candNotify !== '' && !filter_var($candNotify, FILTER_VALIDATE_EMAIL)) {
                    json_out(['ok' => false, 'error' => 'Informe um e-mail de notificacao valido.'], 400);
                }
                $u['notify_email'] = $candNotify;
            }
            if ($newPass !== '') {
                $u['password_hash'] = hash_password_portable($newPass);
                $u['password_enc'] = encrypt_password_reversible($newPass);
            } else {
                $u['password_enc'] = encrypt_password_reversible($currentPass);
            }
            $u['updated_at'] = date('c');
            $updated = $u;
            break;
        }
    }
    unset($u);

    if (!$updated) {
        json_out(['ok' => false, 'error' => 'Usuario nao encontrado.'], 404);
    }
    write_json_file(USERS_FILE, $users);

    if ($newPass !== '') {
        revoke_user_sessions($updated['id'], $auth['token'] ?? '');
        ensure_user_dav_key($updated['id'], true);
    }
    if ($newPass !== '' && !empty($updated['nas_username'])) {
        call_qnap_bridge('change_qnap_password', [
            'username' => $updated['nas_username'],
            'password' => $newPass
        ], 15);
    }

    json_out([
        'ok' => true,
        'user' => sanitize_user_public($updated)
    ]);
}

if ($route === 'connect_qnap') {
    $t0 = microtime(true);
    $dirRes = call_qnap_bridge('list_dir', ['path' => '/', 'show_hidden' => false], 18);
    $stRes = !empty($dirRes['ok']) ? call_qnap_bridge('qnap_status', [], 18) : ['ok' => false];
    $latencyMs = (int)round((microtime(true) - $t0) * 1000);
    $state = read_json_file(STATE_FILE, []);
    $shares = [];
    if (!empty($dirRes['ok'])) {
        $shares = filter_items_for_user($currentUser, '/', $dirRes['items'] ?? [], $auth['token'] ?? '');
        $state['last_heartbeat'] = time();
        $state['root_items'] = $dirRes['items'] ?? ($state['root_items'] ?? []);
        if (!empty($stRes['ok']) && !empty($stRes['status'])) {
            $state['qnap_status'] = $stRes['status'];
        }
        write_json_file(STATE_FILE, $state);
    }
    $qStatus = !empty($stRes['ok']) ? ($stRes['status'] ?? null) : ($state['qnap_status'] ?? null);
    if (($currentUser['role'] ?? '') !== 'admin' && empty($currentUser['permissions']['manage_qnap'])) {
        $qStatus = $qStatus ? [
            'model' => $qStatus['model'] ?? 'TS-231P',
            'hostname' => $qStatus['hostname'] ?? 'NAS09534B',
            'disk' => $qStatus['disk'] ?? null
        ] : null;
    }
    json_out([
        'ok' => !empty($dirRes['ok']),
        'bridge_online' => !empty($dirRes['ok']) || is_bridge_online(),
        'latency_ms' => $latencyMs,
        'shares_count' => count($shares),
        'shares' => $shares,
        'status' => $qStatus,
        'error' => $dirRes['error'] ?? null
    ], !empty($dirRes['ok']) ? 200 : 502);
}

if ($route === 'tutorial_video') {
    $videoPath = DATA_DIR . '/tutorial_instalar_drive.mp4';
    if (!file_exists($videoPath)) {
        json_out(['ok' => false, 'error' => 'Video tutorial ainda nao publicado.'], 404);
    }
    $inline = empty($_GET['download']);
    serve_file_with_range($videoPath, 'video/mp4', 'Tutorial_Instalar_Drive_ServLynx.mp4', $inline, false);
}

if ($route === 'user_manual_pdf') {
    $pdfPath = DATA_DIR . '/Manual_Usuario_Drive_Y_ServLynx.pdf';
    if (!file_exists($pdfPath)) {
        json_out(['ok' => false, 'error' => 'Manual em PDF ainda nao publicado.'], 404);
    }
    $inline = empty($_GET['download']);
    serve_file_with_range($pdfPath, 'application/pdf', 'Manual_Usuario_Drive_Y_ServLynx.pdf', $inline, false);
}

// ==================== PASTA PRIVADA DO USUARIO (RAIZ DO QNAP, COM SENHA) ====================
if ($route === 'private_folder_status') {
    $pf = slx_get_user_private_folder($currentUser['id']);
    json_out([
        'ok' => true,
        'has_folder' => ($pf !== null),
        'folder' => ($pf !== null) ? slx_format_private_folder_public($pf, $auth['token'] ?? '', $currentUser) : null,
        'user_contact_email' => get_user_contact_email($currentUser)
    ]);
}

if ($route === 'private_folder_create' && $method === 'POST') {
    $existing = slx_get_user_private_folder($currentUser['id']);
    if ($existing !== null) {
        json_out(['ok' => false, 'error' => 'Voce ja possui uma pasta privada criada (' . ($existing['share_name'] ?? '') . '). Voce pode criar quantas subpastas quiser dentro dela!'], 409);
    }
    $body = get_json_body();
    $name = trim((string)($body['name'] ?? ''));
    $email = trim((string)($body['email'] ?? get_user_contact_email($currentUser)));
    $password = (string)($body['password'] ?? '');
    $confirm = (string)($body['confirm_password'] ?? '');

    if (!$name || !preg_match('/^[a-zA-Z0-9_\-\s]{2,40}$/', $name)) {
        json_out(['ok' => false, 'error' => 'Nome da pasta invalido. Use apenas letras, numeros, espacos, - ou _ (2 a 40 caracteres).'], 400);
    }
    if (slx_is_reserved_private_share_name($name)) {
        json_out(['ok' => false, 'error' => 'Este nome de pasta e reservado pelo sistema. Escolha outro nome.'], 400);
    }
    if (slx_find_private_folder_by_share($name) !== null) {
        json_out(['ok' => false, 'error' => 'Ja existe uma pasta com este nome na raiz do QNAP. Escolha outro nome.'], 409);
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_out(['ok' => false, 'error' => 'Informe um e-mail valido obrigatorio (usado para enviar senha temporaria se voce esquecer a senha da pasta).'], 400);
    }
    if (strlen($password) < 6) {
        json_out(['ok' => false, 'error' => 'A senha da pasta privada deve ter no minimo 6 caracteres.'], 400);
    }
    if ($confirm !== $password) {
        json_out(['ok' => false, 'error' => 'A confirmacao da senha nao confere.'], 400);
    }
    if (empty($body['terms_accepted'])) {
        json_out(['ok' => false, 'error' => 'Voce precisa ler e aceitar o Termo de Uso da Pasta Particular para continuar.'], 400);
    }
    $termsAcceptedAt = date('c');
    $termsVersion = 'v1.0-2026';
    $termsAcceptedIp = get_client_ip();

    $nasUser = trim((string)($currentUser['nas_username'] ?? ''));
    if ($nasUser === '') {
        $nasUser = derive_qnap_username('', (string)($currentUser['email'] ?? ''), (string)($currentUser['name'] ?? ''), is_master_admin_user($currentUser));
    }
    if ($nasUser === '') {
        $nasUser = 'usr_' . substr(preg_replace('/[^a-z0-9]/i', '', (string)$currentUser['id']), -8);
    }

    $qnapRes = call_qnap_bridge('create_private_share', [
        'name' => $name,
        'nas_username' => $nasUser,
        'comment' => 'Pasta Privada - ' . ($currentUser['name'] ?? $nasUser)
    ], 25);
    if (empty($qnapRes['ok'])) {
        json_out(['ok' => false, 'error' => $qnapRes['error'] ?? 'Falha ao criar pasta privada no QNAP.'], 400);
    }

    $pf = [
        'id' => 'pf_' . bin2hex(random_bytes(8)),
        'owner_user_id' => (string)$currentUser['id'],
        'owner_name' => (string)($currentUser['name'] ?? ''),
        'nas_username' => $nasUser,
        'share_name' => $name,
        'email' => $email,
        'password_hash' => hash_password_portable($password),
        'temp_password_hash' => '',
        'temp_expires_at' => 0,
        'temp_change_token' => '',
        'temp_change_expires_at' => 0,
        'terms_accepted' => true,
        'terms_version' => $termsVersion,
        'terms_accepted_at' => $termsAcceptedAt,
        'terms_accepted_ip' => $termsAcceptedIp,
        'created_at' => $termsAcceptedAt,
        'updated_at' => $termsAcceptedAt
    ];
    slx_with_json_lock(PRIVATE_FOLDERS_FILE, function () use ($pf) {
        $allPf = slx_get_private_folders();
        $allPf[] = $pf;
        slx_save_private_folders($allPf);
    });

    if (get_user_contact_email($currentUser) === '') {
        slx_with_json_lock(USERS_FILE, function () use ($currentUser, $email) {
            $allUsers = init_users_if_empty();
            foreach ($allUsers as &$au) {
                if (($au['id'] ?? '') === $currentUser['id']) {
                    $au['notify_email'] = $email;
                    $au['updated_at'] = date('c');
                    break;
                }
            }
            unset($au);
            write_json_file(USERS_FILE, $allUsers);
        });
    }

    slx_set_private_folder_unlocked($auth['token'] ?? '', $pf['id'], true);
    invalidate_dir_cache('/');
    json_out([
        'ok' => true,
        'folder' => slx_format_private_folder_public($pf, $auth['token'] ?? '', $currentUser),
        'message' => 'Pasta privada criada com sucesso! Somente voce tem acesso.'
    ]);
}

if ($route === 'private_folder_unlock' && $method === 'POST') {
    $ip = get_client_ip();
    $rlKey = $ip . '|' . (string)$currentUser['id'];
    $rl = check_rate_limit('private_unlock', $rlKey, 10, 900);
    if (!$rl['allowed']) {
        header('Retry-After: ' . max(1, (int)$rl['retry_after']));
        json_out(['ok' => false, 'error' => 'Muitas tentativas na pasta privada. Aguarde alguns minutos.'], 429);
    }
    $body = get_json_body();
    $password = (string)($body['password'] ?? '');
    if ($password === '') {
        json_out(['ok' => false, 'error' => 'Digite a senha da pasta privada.'], 400);
    }
    $pf = slx_get_user_private_folder($currentUser['id']);
    if ($pf === null) {
        json_out(['ok' => false, 'error' => 'Voce ainda nao possui pasta privada cadastrada.'], 404);
    }
    $reqShare = trim((string)($body['share_name'] ?? ''));
    if ($reqShare !== '' && strcasecmp($reqShare, (string)($pf['share_name'] ?? '')) !== 0) {
        json_out(['ok' => false, 'error' => 'Acesso negado: pasta privada de outro usuario.'], 403);
    }

    if (verify_password_portable($password, $pf['password_hash'] ?? '')) {
        clear_rate_limit('private_unlock', $rlKey);
        slx_set_private_folder_unlocked($auth['token'] ?? '', $pf['id'], true);
        json_out([
            'ok' => true,
            'unlocked' => true,
            'path' => '/' . ($pf['share_name'] ?? ''),
            'folder' => slx_format_private_folder_public($pf, $auth['token'] ?? '', $currentUser)
        ]);
    }

    $tempHash = (string)($pf['temp_password_hash'] ?? '');
    $tempExp = (int)($pf['temp_expires_at'] ?? 0);
    if ($tempHash !== '' && time() <= $tempExp && verify_password_portable($password, $tempHash)) {
        clear_rate_limit('private_unlock', $rlKey);
        $changeToken = 'pfchg_' . bin2hex(random_bytes(16));
        slx_with_json_lock(PRIVATE_FOLDERS_FILE, function () use ($pf, $changeToken) {
            $allPf = slx_get_private_folders();
            foreach ($allPf as &$row) {
                if (($row['id'] ?? '') === $pf['id']) {
                    $row['temp_change_token'] = $changeToken;
                    $row['temp_change_expires_at'] = time() + 900;
                    $row['updated_at'] = date('c');
                    break;
                }
            }
            unset($row);
            slx_save_private_folders($allPf);
        });
        json_out([
            'ok' => true,
            'must_change_password' => true,
            'change_token' => $changeToken,
            'share_name' => (string)($pf['share_name'] ?? ''),
            'message' => 'Senha temporaria aceita! Defina agora sua nova senha definitiva para continuar.'
        ]);
    }

    record_rate_limit_hit('private_unlock', $rlKey, 900);
    json_out(['ok' => false, 'error' => 'Senha da pasta privada incorreta.'], 401);
}

if ($route === 'private_folder_forgot' && $method === 'POST') {
    $ip = get_client_ip();
    $rlKey = $ip . '|' . (string)$currentUser['id'];
    $rl = check_rate_limit('private_forgot', $rlKey, 4, 900);
    if (!$rl['allowed']) {
        header('Retry-After: ' . max(1, (int)$rl['retry_after']));
        json_out(['ok' => false, 'error' => 'Muitas solicitacoes de senha temporaria. Aguarde alguns minutos.'], 429);
    }
    $pf = slx_get_user_private_folder($currentUser['id']);
    if ($pf === null) {
        json_out(['ok' => false, 'error' => 'Voce ainda nao possui pasta privada cadastrada.'], 404);
    }
    $toEmail = trim((string)($pf['email'] ?? ''));
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        $toEmail = get_user_contact_email($currentUser);
    }
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        json_out(['ok' => false, 'error' => 'Nenhum e-mail valido cadastrado para recuperacao. Contate o administrador.'], 400);
    }

    record_rate_limit_hit('private_forgot', $rlKey, 900);
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $randCode = '';
    for ($i = 0; $i < 6; $i++) {
        $randCode .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    $tempPass = 'SLX-' . $randCode;

    $userName = htmlspecialchars((string)($currentUser['name'] ?? 'Usuario'), ENT_QUOTES, 'UTF-8');
    $shareEsc = htmlspecialchars((string)($pf['share_name'] ?? 'Pasta Privada'), ENT_QUOTES, 'UTF-8');
    $passEsc = htmlspecialchars($tempPass, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Segoe UI,Arial,sans-serif;background:#f3f4f8;padding:24px;color:#0f172a">'
        . '<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:12px;border:1px solid #e2e8f0;overflow:hidden">'
        . '<div style="background:#0067c0;color:#fff;padding:16px 22px"><h2 style="margin:0;font-size:18px">🔒 Senha Temporária — Pasta Privada ServLynx</h2></div>'
        . '<div style="padding:20px 22px;font-size:14px;line-height:1.55">'
        . "<p style=\"margin-top:0\">Olá, <strong>{$userName}</strong>!</p>"
        . "<p>Você solicitou a redefinição de senha da sua pasta privada <strong>{$shareEsc}</strong>.</p>"
        . '<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:14px;text-align:center;margin:16px 0">'
        . '<div style="font-size:12px;color:#1e40af;margin-bottom:4px">Sua senha temporária (válida por 30 minutos):</div>'
        . "<div style=\"font-size:24px;font-weight:800;letter-spacing:2px;font-family:Consolas,monospace;color:#0f172a\">{$passEsc}</div>"
        . '</div>'
        . '<p style="font-size:13px;color:#334155"><strong>Como usar:</strong> volte ao ServLynx (você continua logado), clique na sua pasta privada e digite essa senha temporária. O app vai abrir <strong>somente a tela para criar sua nova senha definitiva</strong> e liberar sua pasta imediatamente.</p>'
        . '<p style="margin:14px 0 0;font-size:12px;color:#64748b">Se você não pediu essa redefinição, ignore este e-mail: sua senha atual continua valendo.</p>'
        . '</div></div></div>';

    $mailRes = send_servlynx_email($toEmail, 'Senha Temporária da Pasta Privada — ServLynx', $html);
    if (empty($mailRes['ok'])) {
        json_out(['ok' => false, 'error' => 'Nao foi possivel enviar o e-mail no momento: ' . ($mailRes['error'] ?? 'erro SMTP')], 502);
    }

    slx_with_json_lock(PRIVATE_FOLDERS_FILE, function () use ($pf, $tempPass) {
        $allPf = slx_get_private_folders();
        foreach ($allPf as &$row) {
            if (($row['id'] ?? '') === $pf['id']) {
                $row['temp_password_hash'] = hash_password_portable($tempPass);
                $row['temp_expires_at'] = time() + 1800;
                $row['temp_change_token'] = '';
                $row['temp_change_expires_at'] = 0;
                $row['updated_at'] = date('c');
                break;
            }
        }
        unset($row);
        slx_save_private_folders($allPf);
    });

    json_out([
        'ok' => true,
        'masked_email' => slx_mask_email($toEmail),
        'message' => 'Senha temporaria enviada para ' . slx_mask_email($toEmail) . '! Digite-a no campo de senha da pasta.'
    ]);
}

if ($route === 'private_folder_change_password' && $method === 'POST') {
    $body = get_json_body();
    $newPass = (string)($body['new_password'] ?? '');
    $confirm = (string)($body['confirm_password'] ?? '');
    $changeToken = trim((string)($body['change_token'] ?? ''));
    $currentPass = (string)($body['current_password'] ?? '');

    if (strlen($newPass) < 6) {
        json_out(['ok' => false, 'error' => 'A nova senha da pasta privada deve ter no minimo 6 caracteres.'], 400);
    }
    if ($confirm !== $newPass) {
        json_out(['ok' => false, 'error' => 'A confirmacao da nova senha nao confere.'], 400);
    }
    $pf = slx_get_user_private_folder($currentUser['id']);
    if ($pf === null) {
        json_out(['ok' => false, 'error' => 'Pasta privada nao encontrada.'], 404);
    }

    $authorized = false;
    if ($changeToken !== '') {
        $storedTok = (string)($pf['temp_change_token'] ?? '');
        $storedExp = (int)($pf['temp_change_expires_at'] ?? 0);
        if ($storedTok !== '' && time() <= $storedExp && hash_equals($storedTok, $changeToken)) {
            $authorized = true;
        } else {
            json_out(['ok' => false, 'error' => 'Sessao de troca de senha expirada. Solicite uma nova senha temporaria.'], 403);
        }
    } else {
        if ($currentPass === '' || !verify_password_portable($currentPass, $pf['password_hash'] ?? '')) {
            json_out(['ok' => false, 'error' => 'Senha atual da pasta privada incorreta.'], 401);
        }
        $authorized = true;
    }

    if (!$authorized) {
        json_out(['ok' => false, 'error' => 'Autorizacao invalida para alterar a senha.'], 403);
    }

    $pf = slx_with_json_lock(PRIVATE_FOLDERS_FILE, function () use ($pf, $newPass) {
        $allPf = slx_get_private_folders();
        foreach ($allPf as &$row) {
            if (($row['id'] ?? '') === $pf['id']) {
                $row['password_hash'] = hash_password_portable($newPass);
                $row['temp_password_hash'] = '';
                $row['temp_expires_at'] = 0;
                $row['temp_change_token'] = '';
                $row['temp_change_expires_at'] = 0;
                $row['updated_at'] = date('c');
                $pf = $row;
                break;
            }
        }
        unset($row);
        slx_save_private_folders($allPf);
        return $pf;
    });
    slx_set_private_folder_unlocked($auth['token'] ?? '', $pf['id'], true);

    json_out([
        'ok' => true,
        'unlocked' => true,
        'path' => '/' . ($pf['share_name'] ?? ''),
        'folder' => slx_format_private_folder_public($pf, $auth['token'] ?? '', $currentUser),
        'message' => 'Nova senha salva com sucesso! Sua pasta privada esta aberta.'
    ]);
}

if ($route === 'private_folder_lock' && $method === 'POST') {
    $pf = slx_get_user_private_folder($currentUser['id']);
    if ($pf !== null) {
        slx_set_private_folder_unlocked($auth['token'] ?? '', $pf['id'], false);
    }
    json_out(['ok' => true, 'locked' => true]);
}

if ($route === 'rotate_dav_key' && $method === 'POST') {
    require_permission($currentUser, 'read');
    $newKey = ensure_user_dav_key($currentUser['id'], true);
    json_out([
        'ok' => true,
        'dav_key' => $newKey
    ]);
}

function slx_bat_escape($str) {
    $s = str_replace(["\r", "\n", '"', '^', '&', '|', '<', '>', '`', '(', ')'], '', (string)$str);
    return str_replace('%', '%%', $s);
}

function slx_utf16le_base64(string $utf8): string {
    if (function_exists('mb_convert_encoding')) {
        return base64_encode(mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8'));
    }
    if (function_exists('iconv')) {
        $bin = iconv('UTF-8', 'UTF-16LE//IGNORE', $utf8);
        if ($bin !== false) return base64_encode($bin);
    }
    $out = '';
    $len = strlen($utf8);
    for ($i = 0; $i < $len; $i++) {
        $out .= $utf8[$i] . "\x00";
    }
    return base64_encode($out);
}

function slx_open_local_ps_script(): string {
    return <<<'PSCODE'
$ProgressPreference = "SilentlyContinue"
Add-Type -AssemblyName System.Windows.Forms | Out-Null

function Show-SlxMsg([string]$msg, [bool]$isErr = $true) {
  $icon = if ($isErr) { [System.Windows.Forms.MessageBoxIcon]::Warning } else { [System.Windows.Forms.MessageBoxIcon]::Information }
  [System.Windows.Forms.MessageBox]::Show($msg, "ServLynx Explorer - Abrir no Drive Local", [System.Windows.Forms.MessageBoxButtons]::OK, $icon) | Out-Null
}

$rawArg = if ($args.Count -gt 0) { [string]$args[0] } else { "" }
if (-not $rawArg) { exit 0 }

$qPart = ""
$qIdx = $rawArg.IndexOf('?')
if ($qIdx -ge 0) { $qPart = $rawArg.Substring($qIdx + 1) }
$qPart = $qPart.TrimEnd('/')

$reqPath = ""
$prefLtr = ""
foreach ($pair in ($qPart -split '&')) {
  if (-not $pair) { continue }
  $kv = $pair.Split('=', 2)
  $k = [System.Uri]::UnescapeDataString($kv[0]).ToLowerInvariant()
  $v = if ($kv.Count -gt 1) { [System.Uri]::UnescapeDataString($kv[1]) } else { "" }
  if ($k -eq "path") { $reqPath = $v }
  elseif ($k -eq "letter") { $prefLtr = $v.ToUpperInvariant() }
}

if (-not $reqPath) { Show-SlxMsg "Caminho do arquivo nao informado no link ServLynx."; exit 1 }
if ($reqPath -match '[\:\|\&\;\`\$<>"''\\]' -or $reqPath -match '(^|/)\.\.(/|$)') {
  Show-SlxMsg "Caminho bloqueado por seguranca: $reqPath"; exit 1
}
$reqPath = "/" + (($reqPath -replace '/+', '/').Trim('/'))

$dir = Join-Path $env:LOCALAPPDATA "ServLynxDrive"
$mountsFile = Join-Path $dir "mounts.json"
$mounts = @{}
if (Test-Path -LiteralPath $mountsFile) {
  try {
    $rawJson = Get-Content -LiteralPath $mountsFile -Raw -Encoding UTF8
    if ($rawJson) {
      $obj = $rawJson | ConvertFrom-Json
      foreach ($p in $obj.PSObject.Properties) {
        $mounts[$p.Name.ToUpperInvariant()] = [string]$p.Value
      }
    }
  } catch {}
}

$chosenLtr = ""
$bestPrefix = ""
$bestLen = -1
foreach ($k in $mounts.Keys) {
  if ($k -notmatch '^[E-Z]$') { continue }
  $pfx = "/" + (($mounts[$k] -replace '\\', '/' -replace '/+', '/').Trim('/'))
  $isMatch = ($pfx -eq "/") -or $reqPath.Equals($pfx, [System.StringComparison]::OrdinalIgnoreCase) -or $reqPath.StartsWith(($pfx + "/"), [System.StringComparison]::OrdinalIgnoreCase)
  if ($isMatch -and $pfx.Length -gt $bestLen) {
    $chosenLtr = $k
    $bestPrefix = $pfx
    $bestLen = $pfx.Length
  }
}

$relSub = ""
if ($chosenLtr) {
  if ($bestPrefix -eq "/") {
    $relSub = $reqPath.TrimStart('/')
  } elseif ($reqPath.Equals($bestPrefix, [System.StringComparison]::OrdinalIgnoreCase)) {
    $relSub = ""
  } else {
    $relSub = $reqPath.Substring($bestPrefix.Length).TrimStart('/')
  }
} elseif ($prefLtr -match '^[E-Z]$' -and ((Test-Path -LiteralPath ($prefLtr + ":\")) -or (Test-Path -LiteralPath (Join-Path $dir ("reconectar_" + $prefLtr + ".cmd"))))) {
  $chosenLtr = $prefLtr
  $relSub = $reqPath.TrimStart('/')
} else {
  Show-SlxMsg ("Nenhum drive ServLynx mapeado nesta maquina cobre a pasta '" + $reqPath + "'." + "`r`n`r`nNo portal web, clique em 'Instalar Drive (PC)' para mapear a pasta uma unica vez.")
  exit 1
}

$driveRoot = $chosenLtr + ":\"
if (-not (Test-Path -LiteralPath $driveRoot)) {
  $reCmd = Join-Path $dir ("reconectar_" + $chosenLtr + ".cmd")
  if (Test-Path -LiteralPath $reCmd) {
    Start-Process -FilePath "cmd.exe" -ArgumentList @('/c', $reCmd) -WindowStyle Hidden -Wait
    $tries = 0
    while (-not (Test-Path -LiteralPath $driveRoot) -and $tries -lt 6) {
      Start-Sleep -Milliseconds 500
      $tries++
    }
  }
}

if (-not (Test-Path -LiteralPath $driveRoot)) {
  Show-SlxMsg ("A unidade " + $driveRoot + " nao esta acessivel no momento. Verifique sua internet e execute o instalador do Drive pelo portal.")
  exit 1
}

$winSub = ($relSub -replace '/', '\').TrimStart('\')
$fullPath = if ($winSub) { Join-Path $driveRoot $winSub } else { $driveRoot }
$resolved = [System.IO.Path]::GetFullPath($fullPath)
if (-not $resolved.StartsWith($driveRoot, [System.StringComparison]::OrdinalIgnoreCase)) {
  Show-SlxMsg "Caminho invalido fora da unidade mapeada."; exit 1
}

if (-not (Test-Path -LiteralPath $resolved)) {
  Start-Sleep -Milliseconds 700
}
if (-not (Test-Path -LiteralPath $resolved)) {
  Show-SlxMsg ("Item nao encontrado em " + $driveRoot + ":" + "`r`n" + $resolved + "`r`n`r`nDica: confira se o drive " + $chosenLtr + ": foi mapeado para a pasta correta.")
  exit 1
}

Start-Process -FilePath $resolved
PSCODE;
}

function slx_ps_postmount_code(string $psPayload): string {
    $openLocalPsB64 = slx_utf16le_base64(slx_open_local_ps_script());
    return implode("\r\n", [
        '$ProgressPreference = "SilentlyContinue"',
        "\$d = [System.Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{$psPayload}')) | ConvertFrom-Json",
        '$ltr = $d.letter',
        '$prov = (Get-CimInstance Win32_LogicalDisk -Filter ("DeviceID=\'" + $ltr + ":\'") -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty ProviderName)',
        '$mpKeys = New-Object System.Collections.Generic.List[string]',
        'if ($prov) {',
        '  $mpKeys.Add(($prov -replace "\\\\", "#"))',
        '  $mpKeys.Add((($prov -replace "\\\\DavWWWRoot", "") -replace "\\\\", "#"))',
        '}',
        'if ($d.mode -eq "webdav" -and $d.unc) {',
        '  $mpKeys.Add(($d.unc -replace "\\\\", "#"))',
        '  $mpKeys.Add((($d.unc -replace "\\\\DavWWWRoot", "") -replace "\\\\", "#"))',
        '}',
        'foreach ($mk in ($mpKeys | Select-Object -Unique)) {',
        '  if ($mk) {',
        '    $mpPath = "HKCU:\Software\Microsoft\Windows\CurrentVersion\Explorer\MountPoints2\" + $mk',
        '    if (-not (Test-Path $mpPath)) { New-Item -Path $mpPath -Force -ErrorAction SilentlyContinue | Out-Null }',
        '    Set-ItemProperty -Path $mpPath -Name "_LabelFromReg" -Value $d.label -Type String -Force -ErrorAction SilentlyContinue',
        '  }',
        '}',
        '$dir = Join-Path $env:LOCALAPPDATA "ServLynxDrive"',
        'New-Item -ItemType Directory -Path $dir -Force | Out-Null',
        '$mountsFile = Join-Path $dir "mounts.json"',
        '$mounts = @{}',
        'if (Test-Path -LiteralPath $mountsFile) {',
        '  try {',
        '    $mObj = Get-Content -LiteralPath $mountsFile -Raw -Encoding UTF8 | ConvertFrom-Json',
        '    foreach ($p in $mObj.PSObject.Properties) { $mounts[$p.Name.ToUpperInvariant()] = [string]$p.Value }',
        '  } catch {}',
        '}',
        '$mounts[$ltr] = [string]$d.target_path',
        '[System.IO.File]::WriteAllText($mountsFile, ($mounts | ConvertTo-Json -Depth 3), [System.Text.Encoding]::UTF8)',
        '$openPsPath = Join-Path $dir "abrir_local.ps1"',
        "\$openPsTxt = [System.Text.Encoding]::Unicode.GetString([Convert]::FromBase64String('{$openLocalPsB64}'))",
        '[System.IO.File]::WriteAllText($openPsPath, $openPsTxt, [System.Text.Encoding]::UTF8)',
        '$openVbsPath = Join-Path $dir "abrir_local.vbs"',
        '$openVbsTxt = "Set args = WScript.Arguments" + "`r`n" + "u = """"" + "`r`n" + "If args.Count > 0 Then u = args(0)" + "`r`n" + "cmd = ""powershell.exe -NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File """"" + $openPsPath + """"" """""" & u & """"""""" + "`r`n" + "CreateObject(""WScript.Shell"").Run cmd, 0, False"',
        '[System.IO.File]::WriteAllText($openVbsPath, $openVbsTxt, [System.Text.Encoding]::ASCII)',
        '$protoKey = "HKCU:\Software\Classes\servlynx"',
        'foreach ($rk in @($protoKey, ($protoKey + "\DefaultIcon"), ($protoKey + "\shell\open\command"))) { if (-not (Test-Path -LiteralPath $rk)) { New-Item -Path $rk -Force -ErrorAction SilentlyContinue | Out-Null } }',
        'Set-ItemProperty -LiteralPath $protoKey -Name "(default)" -Value "URL:ServLynx Local Drive Protocol" -Force -ErrorAction SilentlyContinue',
        'Set-ItemProperty -LiteralPath $protoKey -Name "URL Protocol" -Value "" -Force -ErrorAction SilentlyContinue',
        'Set-ItemProperty -LiteralPath ($protoKey + "\DefaultIcon") -Name "(default)" -Value "imageres.dll,-27" -Force -ErrorAction SilentlyContinue',
        'Set-ItemProperty -LiteralPath ($protoKey + "\shell\open\command") -Name "(default)" -Value (\'wscript.exe "\' + $openVbsPath + \'" "%1"\') -Force -ErrorAction SilentlyContinue',
        '$unBat = Join-Path $dir ("desinstalar_" + $ltr + ".bat")',
        '$startVbs = Join-Path ([Environment]::GetFolderPath("Startup")) ("ServLynx_Drive_" + $ltr + ".vbs")',
        '$reCmd = Join-Path $dir ("reconectar_" + $ltr + ".cmd")',
        '$deskDir = [Environment]::GetFolderPath("Desktop")',
        '$unLnkGlob = Join-Path $deskDir ("* (" + $ltr + ").lnk")',
        '$uLines = @(',
        '  "@echo off",',
        '  "chcp 65001 >nul",',
        '  ("net use " + $ltr + ": /delete /y"),',
        '  ("del /q """ + $startVbs + """ >nul 2>&1"),',
        '  ("del /q """ + $reCmd + """ >nul 2>&1"),',
        '  ("del /q """ + $unLnkGlob + """ >nul 2>&1"),',
        '  ("echo Drive " + $ltr + ": desinstalado com sucesso."),',
        '  "if /i not ""%SLX_NO_PAUSE%""==""1"" pause"',
        ')',
        '[System.IO.File]::WriteAllLines($unBat, $uLines, [System.Text.Encoding]::ASCII)',
        'if ($d.mode -eq "tailscale") {',
        '  $localUrlFile = Join-Path $dir ("local_url_" + $ltr + ".txt")',
        '  Remove-Item -LiteralPath $localUrlFile -Force -ErrorAction SilentlyContinue',
        '  Get-Process ServLynxLocalDav -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue',
        '  $mountLines = @(',
        '    "@echo off",',
        '    ("if exist " + $ltr + ":\ goto :eof"),',
        '    "timeout /t 15 /nobreak >nul",',
        '    ("net use " + $ltr + ": """ + $d.ts_smb + """ /persistent:yes >nul 2>&1")',
        '  )',
        '} elseif ($d.mode -eq "smb") {',
        '  $mountLines = @(',
        '    "@echo off",',
        '    ("net use " + $ltr + ": /delete /y >nul 2>&1"),',
        '    ("net use " + $ltr + ": """ + $d.smb + """ /persistent:yes >nul 2>&1")',
        '  )',
        '} else {',
        '  $localUrlFile = Join-Path $dir ("local_url_" + $ltr + ".txt")',
        '  $localUrl = ""',
        '  if (Test-Path -LiteralPath $localUrlFile) { $localUrl = (Get-Content -LiteralPath $localUrlFile -Raw -Encoding ASCII).Trim() }',
        '  $exePath = Join-Path $dir "ServLynxLocalDav.exe"',
        '  if ($localUrl -and (Test-Path -LiteralPath $exePath)) {',
        '    $mountLines = @(',
        '      "@echo off",',
        '      ("net use " + $ltr + ": /delete /y >nul 2>&1"),',
        '      (\'start "" /B "\' + $exePath + \'"\'),',
        '      (\'"\' + $exePath + \'" --wait >nul 2>&1\'),',
        '      (\'net use \' + $ltr + \': "\' + ($localUrl -replace "%", "%%") + \'" /persistent:yes >nul 2>&1\')',
        '    )',
        '  } else {',
        '    $uBat = ($d.url -replace "%", "%%")',
        '    $mountLines = @(',
        '      "@echo off",',
        '      ("net use " + $ltr + ": /delete /y >nul 2>&1"),',
        '      "cmdkey /delete:servlynx.lynxems.com.br >nul 2>&1",',
        '      ("cmdkey /add:servlynx.lynxems.com.br /user:""" + $d.login + """ /pass:""" + $d.key + """ >nul 2>&1"),',
        '      ("net use " + $ltr + ": """ + $uBat + """ /user:""" + $d.login + """ """ + $d.key + """ /persistent:yes >nul 2>&1"),',
        '      "if not errorlevel 1 goto SLX_RECONN_END",',
        '      ("net use " + $ltr + ": """ + $d.unc + """ /user:""" + $d.login + """ """ + $d.key + """ /persistent:yes >nul 2>&1"),',
        '      ":SLX_RECONN_END"',
        '    )',
        '  }',
        '}',
        'if ($d.autostart) {',
        '  [System.IO.File]::WriteAllLines($reCmd, $mountLines, [System.Text.Encoding]::ASCII)',
        '  $vbsTxt = "CreateObject(""WScript.Shell"").Run """"""" + $reCmd + """"""", 0, False"',
        '  [System.IO.File]::WriteAllText($startVbs, $vbsTxt, [System.Text.Encoding]::ASCII)',
        '} else {',
        '  Remove-Item -Path $startVbs, $reCmd -Force -ErrorAction SilentlyContinue',
        '}',
        '$isAdmin = ([Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)',
        'if ($isAdmin) {',
        '  $onceCmd = Join-Path $dir ("_mount_once_" + $ltr + ".cmd")',
        '  $onceVbs = Join-Path $dir ("_mount_once_" + $ltr + ".vbs")',
        '  [System.IO.File]::WriteAllLines($onceCmd, $mountLines, [System.Text.Encoding]::ASCII)',
        '  $ovTxt = "CreateObject(""WScript.Shell"").Run """"""" + $onceCmd + """"""", 0, True"',
        '  [System.IO.File]::WriteAllText($onceVbs, $ovTxt, [System.Text.Encoding]::ASCII)',
        '  $tn = "ServLynxMountOnce_" + $ltr',
        '  & schtasks.exe /Create /TN $tn /SC ONCE /ST 00:00 /TR ("wscript.exe """ + $onceVbs + """") /F 2>&1 | Out-Null',
        '  & schtasks.exe /Run /TN $tn 2>&1 | Out-Null',
        '  Start-Sleep -Seconds 3',
        '  & schtasks.exe /Delete /TN $tn /F 2>&1 | Out-Null',
        '  Remove-Item -Path $onceVbs, $onceCmd -Force -ErrorAction SilentlyContinue',
        '}',
        'if ($d.shortcut) {',
        '  $lnk = Join-Path $deskDir ($d.file_label + " (" + $ltr + ").lnk")',
        '  $ws = New-Object -ComObject WScript.Shell',
        '  $sc = $ws.CreateShortcut($lnk)',
        '  $sc.TargetPath = ($ltr + ":\\")',
        '  $sc.Description = $d.label',
        '  $sc.IconLocation = "imageres.dll,-27"',
        '  $sc.Save()',
        '}'
    ]);
}

if ($route === 'drive_installer') {
    require_permission($currentUser, 'read');

    $rawPath = trim((string)($_GET['path'] ?? ''));
    if ($rawPath === '' && !empty($_GET['share'])) {
        $legacyShare = preg_replace('/[^a-zA-Z0-9_\-\s]/', '', trim((string)$_GET['share']));
        $rawPath = $legacyShare !== '' ? '/' . $legacyShare : '/';
    }
    $targetUser = $currentUser;
    if (($currentUser['role'] ?? '') === 'admin' && !empty($_GET['user_id'])) {
        $reqUid = trim((string)$_GET['user_id']);
        $allUsers = init_users_if_empty();
        $foundUser = null;
        foreach ($allUsers as $uRow) {
            if (($uRow['id'] ?? '') === $reqUid) {
                $foundUser = $uRow;
                break;
            }
        }
        if (!$foundUser) {
            json_out(['ok' => false, 'error' => 'Usuario alvo nao encontrado.'], 404);
        }
        $targetUser = $foundUser;
    }

    $targetPath = normalize_rel_path($rawPath !== '' ? $rawPath : '/');
    $targetPath = assert_path_allowed($targetUser, $targetPath, 'list');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $targetPath);

    $letter = strtoupper(preg_replace('/[^a-zA-Z]/', '', (string)($_GET['letter'] ?? 'L')));
    if (!preg_match('/^[E-Z]$/', $letter)) {
        $letter = 'L';
    }

    $action = strtolower(trim((string)($_GET['action'] ?? 'mount')));
    if (!in_array($action, ['mount', 'unmount'], true)) {
        $action = 'mount';
    }

    $mode = strtolower(trim((string)($_GET['mode'] ?? 'webdav')));
    if (!in_array($mode, ['tailscale', 'webdav', 'smb'], true)) {
        $mode = 'webdav';
    }

    $format = strtolower(trim((string)($_GET['format'] ?? 'bat')));
    if (!in_array($format, ['bat', 'ps1'], true)) {
        $format = 'bat';
    }

    $desktopShortcut = !isset($_GET['desktop_shortcut']) || !in_array(strtolower((string)$_GET['desktop_shortcut']), ['0', 'false', 'no'], true);
    $autostart = !isset($_GET['autostart']) || !in_array(strtolower((string)$_GET['autostart']), ['0', 'false', 'no'], true);

    $rawLabel = trim((string)($_GET['label'] ?? ''));
    if ($rawLabel === '') {
        $rawLabel = ($targetPath === '/') ? 'ServLynx NAS' : ('ServLynx - ' . basename($targetPath));
    }
    $cleanLabel = trim(preg_replace('/[\r\n"<>|]+/', '', $rawLabel));
    if ($cleanLabel === '') {
        $cleanLabel = 'ServLynx Drive';
    }

    $slugBase = ($targetPath === '/') ? 'Raiz' : basename($targetPath);
    $slug = trim((string)preg_replace('/[^a-zA-Z0-9_\-]+/', '_', $slugBase), '_');
    if ($slug === '') $slug = 'Pasta';

    if ($action === 'unmount') {
        $psPayload = base64_encode(json_encode([
            'letter' => $letter,
            'label' => $cleanLabel
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $unmountPs = implode("\r\n", [
            '$ProgressPreference = "SilentlyContinue"',
            "\$d = [System.Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{$psPayload}')) | ConvertFrom-Json",
            '$l = $d.letter',
            '$desk = [Environment]::GetFolderPath("Desktop")',
            'Get-ChildItem -Path $desk -Filter ("*(" + $l + ").lnk") -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue',
            '$st = Join-Path ([Environment]::GetFolderPath("Startup")) ("ServLynx_Drive_" + $l + ".vbs")',
            '$dir = Join-Path $env:LOCALAPPDATA "ServLynxDrive"',
            '$mf = Join-Path $dir "mounts.json"',
            'if (Test-Path -LiteralPath $mf) { try { $o = Get-Content -LiteralPath $mf -Raw -Encoding UTF8 | ConvertFrom-Json; $m = @{}; foreach ($p in $o.PSObject.Properties) { if ($p.Name -ne $l) { $m[$p.Name] = [string]$p.Value } }; [System.IO.File]::WriteAllText($mf, ($m | ConvertTo-Json -Depth 3), [System.Text.Encoding]::UTF8) } catch {} }',
            'Remove-Item -Path $st, (Join-Path $dir ("reconectar_" + $l + ".cmd")), (Join-Path $dir ("desinstalar_" + $l + ".bat")) -Force -ErrorAction SilentlyContinue'
        ]);
        $unmountB64 = slx_utf16le_base64($unmountPs);

        $batLines = [
            '@echo off',
            'chcp 65001 >nul',
            "title ServLynx Explorer - Desinstalar Drive {$letter}:",
            'echo =======================================================',
            "echo   ServLynx Explorer - Remover Drive e Inicializacao {$letter}:",
            'echo =======================================================',
            "net use {$letter}: /delete /y >nul 2>&1",
            "powershell -NoProfile -ExecutionPolicy Bypass -EncodedCommand {$unmountB64}",
            'echo.',
            "echo Unidade {$letter}: e atalho de inicializacao removidos com sucesso.",
            'if /i not "%SLX_NO_PAUSE%"=="1" pause',
            'exit /b 0'
        ];
        $bat = implode("\r\n", $batLines) . "\r\n";
        header('Content-Type: application/octet-stream');
        header("Content-Disposition: attachment; filename=\"Desinstalar_Drive_{$letter}.bat\"");
        header('Content-Length: ' . strlen($bat));
        header('Cache-Control: no-store');
        echo $bat;
        exit;
    }

    $davKey = ensure_user_dav_key($targetUser['id'], false);
    $loginUser = (string)($targetUser['email'] ?? ($targetUser['username'] ?? ''));
    $nasUser = (string)($targetUser['nas_username'] ?? '');

    $tsHost = trim((string)slx_secret('tailscale_host', 'SERVLYNX_TAILSCALE_HOST'));
    if ($tsHost === '' || strtoupper($tsHost) === 'CHANGE_ME') {
        $tsHost = 'servidor-eco';
    }
    $tsAuthKey = trim((string)slx_secret('tailscale_auth_key', 'SERVLYNX_TAILSCALE_AUTH_KEY'));
    if (strtoupper($tsAuthKey) === 'CHANGE_ME') {
        $tsAuthKey = '';
    }

    $segs = ($targetPath === '/') ? [] : explode('/', ltrim($targetPath, '/'));
    $encSegs = array_map('rawurlencode', $segs);
    $davSuffix = count($encSegs) ? ('/' . implode('/', $encSegs)) : '';
    $webdavUrl = 'https://servlynx.lynxems.com.br/dav' . $davSuffix;
    $uncSuffix = count($segs) ? ('\\' . implode('\\', $segs)) : '';
    $webdavUnc = '\\\\servlynx.lynxems.com.br@SSL\\DavWWWRoot\\dav' . $uncSuffix;

    if (count($segs) === 0) {
        $smbShare = 'Public';
        $tAllowed = is_array($targetUser['allowed_shares'] ?? null) ? $targetUser['allowed_shares'] : [];
        if (in_array('*', $tAllowed, true) || in_array('Servidor Eco', $tAllowed, true)) {
            $smbShare = 'Servidor Eco';
        } elseif (!empty($tAllowed[0])) {
            $smbShare = (string)$tAllowed[0];
        }
        $smbTarget = '\\\\192.168.15.44\\' . $smbShare;
        $tsTarget = '\\\\' . $tsHost . '\\' . $smbShare;
    } else {
        $smbTarget = '\\\\192.168.15.44\\' . implode('\\', $segs);
        $tsTarget = '\\\\' . $tsHost . '\\' . implode('\\', $segs);
    }

    $davUrlBat = slx_bat_escape($webdavUrl);
    $davUncBat = slx_bat_escape($webdavUnc);
    $smbBat = slx_bat_escape($smbTarget);
    $tsHostBat = slx_bat_escape($tsHost);
    $tsSmbBat = slx_bat_escape($tsTarget);
    $loginBat = slx_bat_escape($loginUser);
    $nasBat = slx_bat_escape($nasUser);
    $targetDisplayBat = slx_bat_escape($targetPath);

    $psPayload = base64_encode(json_encode([
        'letter' => $letter,
        'mode' => $mode,
        'target_path' => $targetPath,
        'label' => $cleanLabel,
        'file_label' => trim((string)preg_replace('/[\\\\\/:\*\?"<>\|]+/', '_', $cleanLabel)),
        'shortcut' => $desktopShortcut,
        'autostart' => $autostart,
        'url' => $webdavUrl,
        'dav_suffix' => $davSuffix,
        'unc' => $webdavUnc,
        'smb' => $smbTarget,
        'ts_host' => $tsHost,
        'ts_smb' => $tsTarget,
        'ts_auth_key' => ($mode === 'tailscale') ? $tsAuthKey : '',
        'login' => $loginUser,
        'key' => ($mode === 'webdav') ? $davKey : '',
        'nas_user' => $nasUser
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $csPath = __DIR__ . '/ServLynxLocalDav.cs';
    $csRaw = file_exists($csPath) ? (string)@file_get_contents($csPath) : '';
    $csB64 = $csRaw !== '' ? base64_encode($csRaw) : '';

    $buildPrepCode = function (string $csB64SourceCode) use ($psPayload): string {
        return implode("\r\n", [
            '$ErrorActionPreference = "SilentlyContinue"',
            '$ProgressPreference = "SilentlyContinue"',
            "\$d = [System.Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{$psPayload}')) | ConvertFrom-Json",
            '$dir = Join-Path $env:LOCALAPPDATA "ServLynxDrive"',
            'New-Item -ItemType Directory -Path $dir -Force | Out-Null',
            '$urlOut = Join-Path $dir ("local_url_" + $d.letter + ".txt")',
            'Remove-Item -LiteralPath $urlOut -Force -ErrorAction SilentlyContinue',
            $csB64SourceCode,
            'if (-not $csB64) { exit 0 }',
            '$csTxt = [System.Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($csB64))',
            '$csFile = Join-Path $dir "ServLynxLocalDav.cs"',
            '$exeFile = Join-Path $dir "ServLynxLocalDav.exe"',
            '$cfgFile = Join-Path $dir "agent_config.json"',
            '$hashFile = Join-Path $dir "ServLynxLocalDav.sha256"',
            '$sha = [System.Security.Cryptography.SHA256]::Create()',
            '$newHash = [BitConverter]::ToString($sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($csTxt))).Replace("-", "").ToLowerInvariant()',
            '$oldHash = if (Test-Path -LiteralPath $hashFile) { (Get-Content -LiteralPath $hashFile -Raw).Trim() } else { "" }',
            '$sec = ""',
            '$oldCfgTxt = ""',
            'if (Test-Path -LiteralPath $cfgFile) {',
            '  try {',
            '    $oldCfgTxt = Get-Content -LiteralPath $cfgFile -Raw -Encoding UTF8',
            '    $oc = $oldCfgTxt | ConvertFrom-Json',
            '    if ($oc.local_secret -match "^slx_[0-9a-f]{32}$") { $sec = [string]$oc.local_secret }',
            '  } catch {}',
            '}',
            'if (-not $sec) { $sec = "slx_" + [Guid]::NewGuid().ToString("N") }',
            '$cfgObj = [ordered]@{ remote_dav_base = "https://servlynx.lynxems.com.br/dav.php"; login = [string]$d.login; dav_key = [string]$d.key; local_secret = $sec; port = 18745 }',
            '$newCfgTxt = $cfgObj | ConvertTo-Json -Depth 3',
            '$cfgChanged = ($oldCfgTxt.Trim() -ne $newCfgTxt.Trim())',
            '$needCompile = (-not (Test-Path -LiteralPath $exeFile)) -or ($newHash -ne $oldHash)',
            'if ($needCompile -or $cfgChanged) {',
            '  Get-Process ServLynxLocalDav -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue',
            '  Start-Sleep -Milliseconds 350',
            '}',
            '[System.IO.File]::WriteAllText($cfgFile, $newCfgTxt, [System.Text.UTF8Encoding]::new($false))',
            'if ($needCompile) {',
            '  [System.IO.File]::WriteAllText($csFile, $csTxt, [System.Text.UTF8Encoding]::new($false))',
            '  $fw64 = Join-Path $env:WINDIR "Microsoft.NET\Framework64\v4.0.30319"',
            '  $fw32 = Join-Path $env:WINDIR "Microsoft.NET\Framework\v4.0.30319"',
            '  $fw = if (Test-Path (Join-Path $fw64 "csc.exe")) { $fw64 } elseif (Test-Path (Join-Path $fw32 "csc.exe")) { $fw32 } else { "" }',
            '  if ($fw) {',
            '    $csc = Join-Path $fw "csc.exe"',
            '    $tmpExe = Join-Path $dir "ServLynxLocalDav.tmp.exe"',
            '    & $csc /nologo /optimize /target:winexe ("/out:" + $tmpExe) ("/r:" + (Join-Path $fw "System.Web.Extensions.dll")) ("/r:" + (Join-Path $fw "System.IO.Compression.dll")) ("/r:" + (Join-Path $fw "System.IO.Compression.FileSystem.dll")) ("/r:" + (Join-Path $fw "System.Xml.dll")) $csFile 2>&1 | Out-Null',
            '    if (Test-Path -LiteralPath $tmpExe) {',
            '      Move-Item -LiteralPath $tmpExe -Destination $exeFile -Force',
            '      [System.IO.File]::WriteAllText($hashFile, $newHash, [System.Text.Encoding]::ASCII)',
            '    }',
            '  }',
            '}',
            'if (-not (Test-Path -LiteralPath $exeFile)) { exit 0 }',
            '$checkHealth = { try { $wr = [System.Net.HttpWebRequest]::Create("http://127.0.0.1:18745/health"); $wr.Proxy = $null; $wr.Timeout = 1500; $rp = $wr.GetResponse(); $ok = ([int]$rp.StatusCode -eq 200); $rp.Close(); return $ok } catch { return $false } }',
            '$healthy = $false',
            'if (-not $needCompile -and -not $cfgChanged) { $healthy = (& $checkHealth) }',
            'if (-not $healthy) {',
            '  Get-Process ServLynxLocalDav -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue',
            '  Start-Sleep -Milliseconds 250',
            '  $startedDetached = $false',
            '  try {',
            '    $tnL = "ServLynxLocalDavStart"',
            '    & schtasks.exe /Create /TN $tnL /SC ONCE /ST 00:00 /TR (\'"\' + $exeFile + \'"\') /F 2>&1 | Out-Null',
            '    if ($LASTEXITCODE -eq 0) {',
            '      & schtasks.exe /Run /TN $tnL 2>&1 | Out-Null',
            '      Start-Sleep -Milliseconds 400',
            '      & schtasks.exe /Delete /TN $tnL /F 2>&1 | Out-Null',
            '      $startedDetached = $true',
            '    }',
            '  } catch {}',
            '  if (-not $startedDetached) {',
            '    try { $wsh = New-Object -ComObject WScript.Shell; $wsh.Run(\'"\' + $exeFile + \'"\', 0, $false) | Out-Null } catch { Start-Process -FilePath $exeFile -WindowStyle Hidden }',
            '  }',
            '  for ($i = 0; $i -lt 30; $i++) {',
            '    Start-Sleep -Milliseconds 200',
            '    if (& $checkHealth) { $healthy = $true; break }',
            '  }',
            '}',
            'if ($healthy) {',
            '  $localUrl = "http://localhost:18745/" + $sec + "/dav" + [string]$d.dav_suffix',
            '  [System.IO.File]::WriteAllText($urlOut, $localUrl, [System.Text.Encoding]::ASCII)',
            '}'
        ]);
    };

    $psPrepFromMarker = $buildPrepCode(
        "\$rawBat=[System.IO.File]::ReadAllText(\$env:SLX_BAT_SELF,[System.Text.Encoding]::UTF8);\$ms='###SLX_'+'CS_B64###';\$me='###SLX_'+'END_CS###';\$mi=\$rawBat.IndexOf(\$ms)+\$ms.Length;\$mj=\$rawBat.IndexOf(\$me,\$mi);\$csB64=\$rawBat.Substring(\$mi,\$mj-\$mi).Trim()"
    );
    $psPrepB64 = slx_utf16le_base64($psPrepFromMarker);
    $psPrepInline = ($csB64 !== '') ? $buildPrepCode("\$csB64 = @'\r\n{$csB64}\r\n'@") : '';

    $psPostMount = slx_ps_postmount_code($psPayload);
    $psPostMountB64 = slx_utf16le_base64($psPostMount);

    $tsInstallElevatedCmd = implode("\r\n", [
        '$ErrorActionPreference = "SilentlyContinue"',
        '$ProgressPreference = "SilentlyContinue"',
        '$tsExe = "C:\\Program Files\\Tailscale\\tailscale.exe"',
        'if (-not (Test-Path -LiteralPath $tsExe)) {',
        '  if (Get-Command winget -ErrorAction SilentlyContinue) {',
        '    & winget install --id Tailscale.Tailscale -e --silent --accept-package-agreements --accept-source-agreements 2>&1 | Out-Null',
        '  }',
        '}',
        'if (-not (Test-Path -LiteralPath $tsExe)) {',
        '  $msi = Join-Path $env:TEMP "tailscale-setup-latest-amd64.msi"',
        '  try { Invoke-WebRequest -UseBasicParsing -Uri "https://pkgs.tailscale.com/stable/tailscale-setup-latest-amd64.msi" -OutFile $msi -TimeoutSec 180 } catch {}',
        '  if (Test-Path -LiteralPath $msi) {',
        '    Start-Process msiexec.exe -Wait -ArgumentList "/i",("`"" + $msi + "`""),"/qn","/norestart" | Out-Null',
        '    Remove-Item -LiteralPath $msi -Force -ErrorAction SilentlyContinue',
        '  }',
        '}',
        'Start-Service Tailscale -ErrorAction SilentlyContinue'
    ]);
    $tsInstallElevatedB64 = slx_utf16le_base64($tsInstallElevatedCmd);

    $tsPrepPs = implode("\r\n", [
        '$ErrorActionPreference = "Continue"',
        '$ProgressPreference = "SilentlyContinue"',
        "\$d = [System.Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{$psPayload}')) | ConvertFrom-Json",
        '$tsExe = "C:\\Program Files\\Tailscale\\tailscale.exe"',
        '$ovpnFiles = Get-ChildItem -Path "C:\\Users\\*\\OpenVPN\\config\\*.ovpn" -ErrorAction SilentlyContinue',
        'foreach ($ov in $ovpnFiles) {',
        '  try {',
        '    $txt = Get-Content -LiteralPath $ov.FullName -Raw -Encoding UTF8',
        '    if ($txt -match "(?m)^windows-driver\\s+wintun\\b") {',
        '      $bak = $ov.FullName + ".bak-antes-tailscale"',
        '      if (-not (Test-Path -LiteralPath $bak)) { Copy-Item -LiteralPath $ov.FullName -Destination $bak -Force }',
        '      $newTxt = [regex]::Replace($txt, "(?m)^windows-driver\\s+wintun\\b", "windows-driver tap-windows6")',
        '      [System.IO.File]::WriteAllText($ov.FullName, $newTxt, [System.Text.UTF8Encoding]::new($false))',
        '      Write-Host "[OK] Perfil OpenVPN ajustado para conviver com o Tailscale: $($ov.Name)" -ForegroundColor Yellow',
        '    }',
        '  } catch {}',
        '}',
        'if (-not (Test-Path -LiteralPath $tsExe)) {',
        '  Write-Host "Instalando Tailscale (confirme o UAC clicando em Sim)..." -ForegroundColor Cyan',
        '  try {',
        "    Start-Process powershell -Verb RunAs -Wait -ArgumentList '-NoProfile','-ExecutionPolicy','Bypass','-EncodedCommand','{$tsInstallElevatedB64}' | Out-Null",
        '  } catch {',
        '    Write-Host "[Erro] Permissao de administrador cancelada." -ForegroundColor Red; exit 1',
        '  }',
        '  for ($i = 0; $i -lt 30; $i++) {',
        '    if (Test-Path -LiteralPath $tsExe) { $svc = Get-Service Tailscale -ErrorAction SilentlyContinue; if ($svc -and $svc.Status -eq "Running") { break } }',
        '    Start-Sleep -Seconds 2',
        '  }',
        '}',
        'if (-not (Test-Path -LiteralPath $tsExe)) {',
        '  Write-Host "[Erro] Nao foi possivel instalar o Tailscale. Verifique sua internet." -ForegroundColor Red; exit 1',
        '}',
        '$getTsState = { try { $j = (& $tsExe status --json 2>$null) | ConvertFrom-Json; return [string]$j.BackendState } catch { return "" } }',
        '$st = & $getTsState',
        'if ($st -ne "Running") {',
        '  if ($d.ts_auth_key) {',
        '    Write-Host "Conectando este PC na rede segura ServLynx..." -ForegroundColor Cyan',
        '    $ak = [string]$d.ts_auth_key',
        '    $upScript = "& `"$tsExe`" up `"--auth-key=$ak`" --accept-dns=true --unattended --timeout=15s"',
        '    $upB64 = [Convert]::ToBase64String([System.Text.Encoding]::Unicode.GetBytes($upScript))',
        '    Start-Process powershell -Verb RunAs -WindowStyle Hidden -Wait -ArgumentList "-NoProfile","-ExecutionPolicy","Bypass","-EncodedCommand",$upB64 | Out-Null',
        '  } else {',
        '    Write-Host "Abrindo login do Tailscale no navegador - conclua o login e aguarde..." -ForegroundColor Yellow',
        '    Start-Process -FilePath $tsExe -ArgumentList "up","--accept-dns=true" -NoNewWindow | Out-Null',
        '  }',
        '  $warnedAuth = $false',
        '  for ($i = 0; $i -lt 120; $i++) {',
        '    Start-Sleep -Seconds 5',
        '    $st = & $getTsState',
        '    if ($st -eq "Running") { break }',
        '    if ($st -eq "NeedsMachineAuth" -and -not $warnedAuth) {',
        '      Write-Host ""',
        '      Write-Host ">>> AGUARDANDO APROVACAO DO ADMINISTRADOR <<<" -ForegroundColor Yellow',
        '      Write-Host ("Peca ao administrador para aprovar o PC [" + $env:COMPUTERNAME + "] no painel do Tailscale.") -ForegroundColor Yellow',
        '      Write-Host "Esta janela continua sozinha assim que for aprovado..." -ForegroundColor Yellow',
        '      $warnedAuth = $true',
        '    }',
        '  }',
        '}',
        'if ((& $getTsState) -ne "Running") {',
        '  Write-Host "[Erro] Tailscale nao conectou a tempo. Verifique a aprovacao do PC e tente novamente." -ForegroundColor Red; exit 1',
        '}',
        '$okPort = $false',
        'for ($i = 0; $i -lt 6; $i++) {',
        '  try {',
        '    $tc = New-Object System.Net.Sockets.TcpClient',
        '    $ar = $tc.BeginConnect([string]$d.ts_host, 445, $null, $null)',
        '    if ($ar.AsyncWaitHandle.WaitOne(4000, $false) -and $tc.Connected) { $okPort = $true; $tc.Close(); break }',
        '    $tc.Close()',
        '  } catch {}',
        '  Start-Sleep -Seconds 5',
        '}',
        'if (-not $okPort) {',
        '  Write-Host ("[Erro] Servidor " + $d.ts_host + " nao respondeu na porta 445 via Tailscale.") -ForegroundColor Red; exit 2',
        '}',
        '$global:LASTEXITCODE = 0',
        'Write-Host ("[OK] Conexao segura direta com " + $d.ts_host + " pronta!") -ForegroundColor Green'
    ]);
    $tsPrepB64 = slx_utf16le_base64($tsPrepPs);

    $regKey = 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\WebClient\\Parameters';
    $elevatedWebClientCmd = implode("\r\n", [
        '$ErrorActionPreference = "SilentlyContinue"',
        '$ProgressPreference = "SilentlyContinue"',
        "\$rk = \"{$regKey}\"",
        '& reg.exe add $rk /v ServiceDll /t REG_EXPAND_SZ /d "%SystemRoot%\\System32\\webclnt.dll" /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v ServiceDllUnloadOnStop /t REG_DWORD /d 1 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v AcceptOfficeAndTahoeServers /t REG_DWORD /d 1 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v SupportLocking /t REG_DWORD /d 1 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v LocalServerTimeoutInSec /t REG_DWORD /d 15 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v ServerNotFoundCacheLifeTimeInSec /t REG_DWORD /d 5 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v ClientDebug /t REG_DWORD /d 0 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v ServiceDebug /t REG_DWORD /d 0 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v BasicAuthLevel /t REG_DWORD /d 1 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v FileSizeLimitInBytes /t REG_DWORD /d 4294967295 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v FileAttributesLimitInBytes /t REG_DWORD /d 67108864 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v SendReceiveTimeoutInSec /t REG_DWORD /d 300 /f 2>&1 | Out-Null',
        '& reg.exe add $rk /v InternetServerTimeoutInSec /t REG_DWORD /d 300 /f 2>&1 | Out-Null',
        '& sc.exe config WebClient start= auto 2>&1 | Out-Null',
        '& net.exe stop WebClient /y 2>&1 | Out-Null',
        '& net.exe start WebClient 2>&1 | Out-Null',
        'Start-Sleep -Seconds 2'
    ]);
    $elevatedWebClientB64 = slx_utf16le_base64($elevatedWebClientCmd);
    $uacWrapperPs = implode("\r\n", [
        '$ProgressPreference = "SilentlyContinue"',
        'try {',
        "  Start-Process powershell -Verb RunAs -Wait -PassThru -ArgumentList '-NoProfile','-ExecutionPolicy','Bypass','-EncodedCommand','{$elevatedWebClientB64}' | Out-Null",
        '} catch {',
        '  exit 0',
        '}'
    ]);
    $uacWrapperB64 = slx_utf16le_base64($uacWrapperPs);

    if ($format === 'ps1') {
        $psLines = [
            '$ErrorActionPreference = "Continue"',
            "\$d = [System.Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{$psPayload}')) | ConvertFrom-Json",
            '$ltr = $d.letter',
            'Write-Host "==============================================================" -ForegroundColor Cyan',
            'Write-Host "  ServLynx Explorer - Instalando Drive ${ltr}: ($($d.label))" -ForegroundColor Cyan',
            'Write-Host "==============================================================" -ForegroundColor Cyan',
            'if ($d.mode -eq "tailscale") {',
            $tsPrepPs,
            '  & net use "${ltr}:" /delete /y 2>$null | Out-Null',
            '  Get-Process ServLynxLocalDav -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue',
            '  $u = [string]$d.nas_user',
            '  if (-not $u) { $u = Read-Host "Digite seu usuario QNAP" }',
            '  $okM = $false',
            '  for ($t = 1; $t -le 3; $t++) {',
            '    Write-Host ("Digite a senha do usuario [" + $u + "] (mesma do portal ServLynx; nada aparece enquanto digita):") -ForegroundColor Yellow',
            '    & net use ("\\\\" + $d.ts_host + "\\IPC$") /delete /y 2>$null | Out-Null',
            '    & net use "${ltr}:" /delete /y 2>$null | Out-Null',
            '    & cmdkey /delete:$($d.ts_host) 2>$null | Out-Null',
            '    & cmdkey /add:$($d.ts_host) ("/user:" + $d.ts_host + "\\" + $u) /pass',
            '    & net use "${ltr}:" "$($d.ts_smb)" /persistent:yes',
            '    if ($LASTEXITCODE -eq 0) { $okM = $true; break }',
            '    Write-Host "[Aviso] Senha incorreta ou sem permissao nesta pasta. Tente novamente." -ForegroundColor Red',
            '  }',
            '  if (-not $okM) { exit 1 }',
            '} elseif ($d.mode -eq "webdav") {',
            '  $svc = Get-Service WebClient -ErrorAction SilentlyContinue',
            '  $regP = Get-ItemProperty "HKLM:\SYSTEM\CurrentControlSet\Services\WebClient\Parameters" -ErrorAction SilentlyContinue',
            '  $needUac = (-not $svc) -or ($svc.Status -ne "Running") -or (-not $regP.ServiceDll) -or ([uint32]$regP.FileSizeLimitInBytes -ne 4294967295) -or ([int]$regP.SendReceiveTimeoutInSec -lt 300) -or ([int]$regP.InternetServerTimeoutInSec -lt 300) -or ([int]$regP.ServerNotFoundCacheLifeTimeInSec -gt 10)',
            '  if ($needUac -and $env:SLX_SKIP_UAC -ne "1") {',
            '    Write-Host "Configurando servico WebClient (4 GB + timeout 5 min)... Confirme o UAC se solicitado." -ForegroundColor Yellow',
            '    try {',
            '      Start-Process powershell -Verb RunAs -Wait -PassThru -ArgumentList \'-NoProfile\',\'-ExecutionPolicy\',\'Bypass\',\'-EncodedCommand\',\'' . $elevatedWebClientB64 . '\' | Out-Null',
            '      Start-Sleep -Seconds 4',
            '    } catch {',
            '      Write-Host "Aviso: UAC nao confirmado; tentando montar com configuracao atual." -ForegroundColor Yellow',
            '    }',
            '  }',
            '  & net use "${ltr}:" /delete /y 2>$null | Out-Null',
            ($psPrepInline !== '' ? "  Write-Host \"Preparando Conector Local com Cache CAD ServLynx...\"\r\n" . $psPrepInline : ''),
            '  $localUrlFile = Join-Path (Join-Path $env:LOCALAPPDATA "ServLynxDrive") ("local_url_" + $ltr + ".txt")',
            '  $localMountUrl = if (Test-Path -LiteralPath $localUrlFile) { (Get-Content -LiteralPath $localUrlFile -Raw -Encoding ASCII).Trim() } else { "" }',
            '  if ($localMountUrl) {',
            '    Write-Host "Conectando unidade ${ltr}: via Conector Local com Cache CAD..."',
            '    & net use "${ltr}:" "$localMountUrl" /persistent:yes',
            '    if ($LASTEXITCODE -ne 0) { Start-Sleep -Seconds 2; & net use "${ltr}:" "$localMountUrl" /persistent:yes }',
            '  }',
            '  if (-not $localMountUrl -or $LASTEXITCODE -ne 0) {',
            '    & cmdkey /delete:servlynx.lynxems.com.br 2>$null | Out-Null',
            '    & cmdkey /add:servlynx.lynxems.com.br ("/user:" + $d.login) ("/pass:" + $d.key) 2>$null | Out-Null',
            '    Write-Host "Conectando via WebDAV Seguro HTTPS..."',
            '    & net use "${ltr}:" "$($d.url)" ("/user:" + $d.login) "$($d.key)" /persistent:yes',
            '    if ($LASTEXITCODE -ne 0) { Start-Sleep -Seconds 3; & net use "${ltr}:" "$($d.url)" ("/user:" + $d.login) "$($d.key)" /persistent:yes }',
            '    if ($LASTEXITCODE -ne 0) { Write-Host "Tentando caminho UNC SSL alternativo..." -ForegroundColor Yellow; & net use "${ltr}:" "$($d.unc)" ("/user:" + $d.login) "$($d.key)" /persistent:yes }',
            '  }',
            '} else {',
            '  & net use "${ltr}:" /delete /y 2>$null | Out-Null',
            '  if ($d.nas_user) { Write-Host "Se o Windows pedir usuario SMB local, use: $($d.nas_user)" -ForegroundColor Yellow }',
            '  & net use "${ltr}:" "$($d.smb)" /persistent:yes',
            '}',
            'if ($LASTEXITCODE -ne 0) { Write-Host "Falha ao mapear unidade ${ltr}:." -ForegroundColor Red; exit 1 }',
            $psPostMount,
            'Write-Host "[OK] Drive ${ltr}: instalado com sucesso! Agora aparece em Este Computador e Abrir/Salvar." -ForegroundColor Green',
            'if ($env:SLX_NO_OPEN_EXPLORER -ne "1") { Start-Process explorer.exe ($ltr + ":\\") }'
        ];
        $psScript = implode("\r\n", $psLines) . "\r\n";
        header('Content-Type: text/plain; charset=utf-8');
        header("Content-Disposition: inline; filename=\"Instalar_Drive_ServLynx_{$letter}_{$slug}.ps1\"");
        header('Content-Length: ' . strlen($psScript));
        header('Cache-Control: no-store');
        echo $psScript;
        exit;
    }

    $slxBatMarkerCmd = function (string $tag): string {
        $ps = "\$c=[System.IO.File]::ReadAllText(\$env:SLX_BAT_SELF,[System.Text.Encoding]::UTF8);\$s='###SLX_'+'{$tag}_B64###';\$e='###SLX_'+'END_{$tag}###';\$i=\$c.IndexOf(\$s)+\$s.Length;\$j=\$c.IndexOf(\$e,\$i);\$b=\$c.Substring(\$i,\$j-\$i).Trim();Invoke-Expression([System.Text.Encoding]::Unicode.GetString([Convert]::FromBase64String(\$b)))";
        return "powershell -NoProfile -ExecutionPolicy Bypass -Command \"{$ps}\"";
    };

    $batLines = [
        '@echo off',
        'chcp 65001 >nul',
        'set "SLX_BAT_SELF=%~f0"',
        "title ServLynx Explorer - Instalar Drive {$letter}:",
        'echo ==============================================================',
        "echo   ServLynx Explorer - Instalador do Drive {$letter}: no Windows",
        "echo   Pasta QNAP: {$targetDisplayBat}",
        'echo ==============================================================',
        'echo.',
        "net use {$letter}: /delete /y >nul 2>&1"
    ];

    if ($mode === 'tailscale') {
        $batLines[] = 'echo Preparando conexao direta segura (Tailscale + SMB3)...';
        $batLines[] = $slxBatMarkerCmd('TS');
        $batLines[] = 'if errorlevel 1 (';
        $batLines[] = '  if /i not "%SLX_NO_PAUSE%"=="1" pause';
        $batLines[] = '  exit /b 1';
        $batLines[] = ')';
        $batLines[] = 'taskkill /IM ServLynxLocalDav.exe /F >nul 2>&1';
        $batLines[] = "del /q \"%LOCALAPPDATA%\\ServLynxDrive\\local_url_{$letter}.txt\" >nul 2>&1";
        $batLines[] = 'set "SLX_TRY=0"';
        if ($nasBat !== '') {
            $batLines[] = "set \"SLX_U={$nasBat}\"";
        } else {
            $batLines[] = 'set "SLX_U="';
            $batLines[] = 'set /p SLX_U=Digite seu usuario QNAP (ex: Edson, Saulo, Carlos): ';
        }
        $batLines[] = 'if "%SLX_U%"=="" (';
        $batLines[] = '  echo [Erro] Usuario QNAP obrigatorio.';
        $batLines[] = '  if /i not "%SLX_NO_PAUSE%"=="1" pause';
        $batLines[] = '  exit /b 1';
        $batLines[] = ')';
        $batLines[] = ':TS_MOUNT_LOOP';
        $batLines[] = 'set /a SLX_TRY+=1';
        $batLines[] = 'echo.';
        $batLines[] = "echo Digite a senha do usuario [%SLX_U%] (mesma senha do portal ServLynx - nada aparece enquanto digita) e tecle Enter:";
        $batLines[] = "net use \\\\{$tsHostBat}\\IPC$ /delete /y >nul 2>&1";
        $batLines[] = "cmdkey /delete:{$tsHostBat} >nul 2>&1";
        $batLines[] = "cmdkey /add:{$tsHostBat} /user:{$tsHostBat}\\%SLX_U% /pass";
        $batLines[] = "net use {$letter}: /delete /y >nul 2>&1";
        $batLines[] = "net use {$letter}: \"{$tsSmbBat}\" /persistent:yes";
        $batLines[] = 'if not errorlevel 1 goto MOUNT_OK';
        $batLines[] = 'echo.';
        $batLines[] = 'echo [Aviso] Senha incorreta ou usuario sem permissao nesta pasta.';
        $batLines[] = 'if %SLX_TRY% LSS 3 goto TS_MOUNT_LOOP';
        $batLines[] = 'echo [Erro] Nao foi possivel conectar apos 3 tentativas.';
        $batLines[] = 'if /i not "%SLX_NO_PAUSE%"=="1" pause';
        $batLines[] = 'exit /b 1';
    } elseif ($mode === 'smb') {
        $batLines[] = "echo Conectando na rede local da empresa - QNAP SMB: {$smbBat}";
        $batLines[] = 'net use \\\\192.168.15.44\\IPC$ /delete /y >nul 2>&1';
        if ($nasBat !== '') {
            $batLines[] = "echo Digite a senha do QNAP do usuario {$nasBat} (nada aparece enquanto digita) e tecle Enter:";
            $batLines[] = "cmdkey /add:192.168.15.44 /user:192.168.15.44\\{$nasBat} /pass";
            $batLines[] = "net use {$letter}: \"{$smbBat}\" /persistent:yes";
        } else {
            $batLines[] = 'echo Quando pedir, informe seu usuario do QNAP no formato 192.168.15.44\\USUARIO e a senha do QNAP.';
            $batLines[] = "net use {$letter}: \"{$smbBat}\" /persistent:yes";
        }
        $batLines[] = 'if not errorlevel 1 goto MOUNT_OK';
        $batLines[] = 'echo.';
        $batLines[] = 'echo [Aviso] Falha na conexao SMB local. Verifique se voce esta na mesma rede do QNAP ou use o modo WebDAV HTTPS.';
        $batLines[] = 'if /i not "%SLX_NO_PAUSE%"=="1" pause';
        $batLines[] = 'exit /b 1';
    } else {
        $batLines[] = 'set "SLX_NEED_UAC=0"';
        $batLines[] = 'sc query WebClient | find /i "RUNNING" >nul 2>&1';
        $batLines[] = 'if errorlevel 1 set "SLX_NEED_UAC=1"';
        $batLines[] = 'reg query "HKLM\\SYSTEM\\CurrentControlSet\\Services\\WebClient\\Parameters" /v ServiceDll 2>nul | find /i "webclnt.dll" >nul 2>&1';
        $batLines[] = 'if errorlevel 1 set "SLX_NEED_UAC=1"';
        $batLines[] = 'reg query "HKLM\\SYSTEM\\CurrentControlSet\\Services\\WebClient\\Parameters" /v FileSizeLimitInBytes 2>nul | find /i "0xffffffff" >nul 2>&1';
        $batLines[] = 'if errorlevel 1 set "SLX_NEED_UAC=1"';
        $batLines[] = 'reg query "HKLM\\SYSTEM\\CurrentControlSet\\Services\\WebClient\\Parameters" /v SendReceiveTimeoutInSec 2>nul | find /i "0x12c" >nul 2>&1';
        $batLines[] = 'if errorlevel 1 set "SLX_NEED_UAC=1"';
        $batLines[] = 'reg query "HKLM\\SYSTEM\\CurrentControlSet\\Services\\WebClient\\Parameters" /v InternetServerTimeoutInSec 2>nul | find /i "0x12c" >nul 2>&1';
        $batLines[] = 'if errorlevel 1 set "SLX_NEED_UAC=1"';
        $batLines[] = 'reg query "HKLM\\SYSTEM\\CurrentControlSet\\Services\\WebClient\\Parameters" /v ServerNotFoundCacheLifeTimeInSec 2>nul | find /i "0x5" >nul 2>&1';
        $batLines[] = 'if errorlevel 1 set "SLX_NEED_UAC=1"';
        $batLines[] = 'if /i "%SLX_SKIP_UAC%"=="1" set "SLX_NEED_UAC=0"';
        $batLines[] = 'if not "%SLX_NEED_UAC%"=="1" goto AFTER_UAC';
        $batLines[] = 'echo Configurando WebClient para 4 GB, pastas grandes e timeout de 5 min - confirme o UAC se solicitado...';
        $batLines[] = $slxBatMarkerCmd('UAC');
        $batLines[] = 'timeout /t 4 /nobreak >nul';
        $batLines[] = ':AFTER_UAC';
        if ($csB64 !== '') {
            $batLines[] = 'echo Preparando Conector Local com Cache CAD ServLynx...';
            $batLines[] = $slxBatMarkerCmd('PREP');
            $batLines[] = 'set "SLX_LOCAL_URL="';
            $batLines[] = "if exist \"%LOCALAPPDATA%\\ServLynxDrive\\local_url_{$letter}.txt\" set /p SLX_LOCAL_URL=<\"%LOCALAPPDATA%\\ServLynxDrive\\local_url_{$letter}.txt\"";
            $batLines[] = 'if not defined SLX_LOCAL_URL goto TRY_REMOTE_WEBDAV';
            $batLines[] = "echo Conectando unidade {$letter}: via Conector Local com Cache CAD...";
            $batLines[] = "net use {$letter}: \"%SLX_LOCAL_URL%\" /persistent:yes";
            $batLines[] = 'if not errorlevel 1 goto MOUNT_OK';
            $batLines[] = 'timeout /t 2 /nobreak >nul';
            $batLines[] = "net use {$letter}: \"%SLX_LOCAL_URL%\" /persistent:yes";
            $batLines[] = 'if not errorlevel 1 goto MOUNT_OK';
        }
        $batLines[] = ':TRY_REMOTE_WEBDAV';
        $batLines[] = 'cmdkey /delete:servlynx.lynxems.com.br >nul 2>&1';
        $batLines[] = "cmdkey /add:servlynx.lynxems.com.br /user:\"{$loginBat}\" /pass:\"{$davKey}\" >nul 2>&1";
        $batLines[] = "echo Conectando unidade {$letter}: via WebDAV Seguro HTTPS...";
        $batLines[] = "net use {$letter}: \"{$davUrlBat}\" /user:\"{$loginBat}\" \"{$davKey}\" /persistent:yes";
        $batLines[] = 'if not errorlevel 1 goto MOUNT_OK';
        $batLines[] = 'timeout /t 3 /nobreak >nul';
        $batLines[] = "net use {$letter}: \"{$davUrlBat}\" /user:\"{$loginBat}\" \"{$davKey}\" /persistent:yes";
        $batLines[] = 'if not errorlevel 1 goto MOUNT_OK';
        $batLines[] = 'echo Tentando endereco UNC SSL alternativo...';
        $batLines[] = "net use {$letter}: \"{$davUncBat}\" /user:\"{$loginBat}\" \"{$davKey}\" /persistent:yes";
        $batLines[] = 'if not errorlevel 1 goto MOUNT_OK';
        $batLines[] = 'echo.';
        $batLines[] = "echo [Erro] Nao foi possivel mapear {$letter}:.";
        $batLines[] = 'echo Verifique sua internet e se o servico WebClient do Windows esta ativo.';
        $batLines[] = 'if /i not "%SLX_NO_PAUSE%"=="1" pause';
        $batLines[] = 'exit /b 1';
    }

    $batLines[] = ':MOUNT_OK';
    $batLines[] = $slxBatMarkerCmd('PM');
    $batLines[] = "dir {$letter}:\\ >nul 2>&1";
    $batLines[] = 'echo.';
    $batLines[] = "echo [OK] Drive {$letter}: instalado com sucesso! Agora ele aparece em Este Computador e em Abrir / Salvar como.";
    $batLines[] = "if /i not \"%SLX_NO_OPEN_EXPLORER%\"==\"1\" start \"\" explorer.exe {$letter}:\\";
    $batLines[] = 'if /i not "%SLX_NO_PAUSE%"=="1" pause';
    $batLines[] = 'exit /b 0';
    if ($mode === 'tailscale') {
        $batLines[] = '###SLX_TS_B64###';
        $batLines[] = $tsPrepB64;
        $batLines[] = '###SLX_END_TS###';
    } else {
        $batLines[] = '###SLX_UAC_B64###';
        $batLines[] = $uacWrapperB64;
        $batLines[] = '###SLX_END_UAC###';
        if ($csB64 !== '') {
            $batLines[] = '###SLX_PREP_B64###';
            $batLines[] = $psPrepB64;
            $batLines[] = '###SLX_END_PREP###';
            $batLines[] = '###SLX_CS_B64###';
            $batLines[] = $csB64;
            $batLines[] = '###SLX_END_CS###';
        }
    }
    $batLines[] = '###SLX_PM_B64###';
    $batLines[] = $psPostMountB64;
    $batLines[] = '###SLX_END_PM###';

    $bat = implode("\r\n", $batLines) . "\r\n";
    header('Content-Type: application/octet-stream');
    header("Content-Disposition: attachment; filename=\"Instalar_Drive_ServLynx_{$letter}_{$slug}.bat\"");
    header('Content-Length: ' . strlen($bat));
    header('Cache-Control: no-store');
    echo $bat;
    exit;
}

// ==================== SINCRONIZACAO BIDIRECIONAL (DRIVE Y: + SYNCTHING PC/CELULAR) ====================
if ($route === 'sync_info') {
    require_permission($currentUser, 'read');
    $stRes = call_qnap_bridge('syncthing_status', [], 12);
    $allDevs = read_json_file(SYNC_DEVICES_FILE, []);
    $isAdm = (($currentUser['role'] ?? '') === 'admin');
    $visibleDevs = [];
    foreach ($allDevs as $dv) {
        if ($isAdm || (($dv['user_id'] ?? '') === ($currentUser['id'] ?? ''))) {
            $visibleDevs[] = $dv;
        }
    }
    json_out([
        'ok' => true,
        'syncthing' => [
            'online' => !empty($stRes['online']),
            'device_id' => (string)($stRes['device_id'] ?? ''),
            'version' => (string)($stRes['version'] ?? ''),
            'folders_count' => (int)($stRes['folders_count'] ?? 0),
            'devices_count' => (int)($stRes['devices_count'] ?? 0),
            'error' => (string)($stRes['error'] ?? '')
        ],
        'devices' => $visibleDevs
    ]);
}

if ($route === 'sync_unpair_device' && $method === 'POST') {
    require_permission($currentUser, 'read');
    $body = get_json_body();
    $devId = strtoupper(trim((string)($body['device_id'] ?? '')));
    if ($devId === '') json_out(['ok' => false, 'error' => 'ID do dispositivo obrigatorio.'], 400);
    $allDevs = read_json_file(SYNC_DEVICES_FILE, []);
    $isAdm = (($currentUser['role'] ?? '') === 'admin');
    $targetDev = null;
    $keep = [];
    foreach ($allDevs as $dv) {
        if (strcasecmp((string)($dv['device_id'] ?? ''), $devId) === 0 && ($isAdm || ($dv['user_id'] ?? '') === $currentUser['id'])) {
            $targetDev = $dv;
            continue;
        }
        $keep[] = $dv;
    }
    if (!$targetDev) {
        json_out(['ok' => false, 'error' => 'Dispositivo nao encontrado ou sem permissao.'], 404);
    }
    $stillUsed = false;
    foreach ($keep as $kdv) {
        if (strcasecmp((string)($kdv['device_id'] ?? ''), $devId) === 0) {
            $stillUsed = true;
            break;
        }
    }
    $res = call_qnap_bridge('syncthing_unpair_device', [
        'device_id' => $devId,
        'remove_device' => !$stillUsed
    ], 20);
    if (empty($res['ok'])) {
        json_out(['ok' => false, 'error' => $res['error'] ?? 'Falha ao remover dispositivo no Syncthing.'], 502);
    }
    write_json_file(SYNC_DEVICES_FILE, $keep);
    json_out(['ok' => true, 'device_id' => $devId]);
}

if ($route === 'sync_installer') {
    require_permission($currentUser, 'read');
    $engine = strtolower(trim((string)($_GET['engine'] ?? 'drive_y')));
    if (!in_array($engine, ['drive_y', 'syncthing'], true)) {
        $engine = 'drive_y';
    }
    $direction = strtolower(trim((string)($_GET['direction'] ?? 'two_way')));
    if (!in_array($direction, ['two_way', 'qnap_to_pc'], true)) {
        $direction = 'two_way';
    }
    $letter = strtoupper(preg_replace('/[^a-zA-Z]/', '', (string)($_GET['letter'] ?? 'Y')));
    if (!preg_match('/^[E-Z]$/', $letter)) $letter = 'Y';

    $rawPaths = slx_parse_sync_paths_input($_GET['paths'] ?? '');
    $validated = slx_validate_sync_folders($currentUser, $rawPaths);
    foreach ($validated as $vf) {
        assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $vf['path']);
    }

    if ($engine === 'drive_y') {
        $pairsSeed = [];
        foreach ($validated as $vf) {
            $rel = $vf['path'];
            $segs = explode('/', ltrim($rel, '/'));
            // Remote relative to Servidor Eco (root mapped at Y:)
            $subSegs = (strcasecmp($segs[0] ?? '', 'Servidor Eco') === 0) ? array_slice($segs, 1) : $segs;
            $remoteWin = $letter . ':\\' . implode('\\', $subSegs);
            $folderBase = end($segs) ?: 'Pasta';
            $safeName = trim((string)preg_replace('/[\\\\\/:\*\?"<>\|]+/', '_', $folderBase));
            $effDir = ($vf['mode'] === 'ro') ? 'qnap_to_pc' : $direction;
            $pairsSeed[] = [
                'id' => 'p_' . substr(sha1($rel), 0, 10),
                'label' => $folderBase,
                'qnap_path' => $rel,
                'remote' => $remoteWin,
                'default_local' => 'C:\\ServLynx_Sync\\' . $safeName,
                'direction' => $effDir
            ];
        }
        $payloadB64 = base64_encode(json_encode(['pairs' => $pairsSeed, 'letter' => $letter], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $workerPs = implode("\r\n", [
            'param([switch]$Once)',
            '$ErrorActionPreference = "Continue"',
            '$base = Join-Path $env:LOCALAPPDATA "ServLynxSync"',
            '$pairsFile = Join-Path $base "pairs.json"',
            '$logFile = Join-Path $base "sync.log"',
            '$mtx = New-Object System.Threading.Mutex($false, "Global\\ServLynxSyncWorker")',
            '$hasLock = $false',
            'try { $hasLock = $mtx.WaitOne(0, $false) } catch { $hasLock = $false }',
            'if (-not $hasLock) { exit 0 }',
            'function Write-SyncLog($msg) {',
            '  $line = "[" + (Get-Date -Format "yyyy-MM-dd HH:mm:ss") + "] " + $msg',
            '  try { Add-Content -LiteralPath $logFile -Value $line -Encoding UTF8 } catch {}',
            '}',
            'function Is-Ignored($rel) {',
            '  $leaf = Split-Path -Leaf $rel',
            '  if ($leaf -like "~$*" -or $leaf -eq "Thumbs.db" -or $leaf -eq "desktop.ini" -or $leaf -eq ".DS_Store" -or $leaf -like ".st*") { return $true }',
            '  if ($rel -match "(^|[\\\\/])(_Historico_Sync|\.stfolder)([\\\\/]|$)") { return $true }',
            '  return $false',
            '}',
            'function Backup-Copy($rootDir, $fullFile, $rel) {',
            '  try {',
            '    $stamp = Get-Date -Format "yyyyMMdd_HHmmss"',
            '    $dst = Join-Path (Join-Path (Join-Path $rootDir "_Historico_Sync") $stamp) $rel',
            '    $pd = Split-Path -Parent $dst',
            '    if (-not (Test-Path -LiteralPath $pd)) { New-Item -ItemType Directory -Path $pd -Force | Out-Null }',
            '    Copy-Item -LiteralPath $fullFile -Destination $dst -Force -ErrorAction SilentlyContinue',
            '  } catch {}',
            '}',
            'function Get-FileMap($root) {',
            '  $map = @{}',
            '  if (-not (Test-Path -LiteralPath $root)) { return $map }',
            '  $len = $root.TrimEnd("\\").Length + 1',
            '  Get-ChildItem -LiteralPath $root -Recurse -File -Force -ErrorAction SilentlyContinue | ForEach-Object {',
            '    $rel = $_.FullName.Substring($len)',
            '    if (-not (Is-Ignored $rel)) {',
            '      $map[$rel.ToLowerInvariant()] = @{ rel = $rel; full = $_.FullName; t = $_.LastWriteTimeUtc; sz = $_.Length }',
            '    }',
            '  }',
            '  return $map',
            '}',
            'function Sync-OnePair($p) {',
            '  $loc = [string]$p.local',
            '  $rem = [string]$p.remote',
            '  $dir = [string]$p.direction',
            '  if (-not $loc -or -not $rem) { return }',
            '  if (-not (Test-Path -LiteralPath $loc)) { New-Item -ItemType Directory -Path $loc -Force | Out-Null }',
            '  if (-not (Test-Path -LiteralPath $rem)) { return }',
            '  $lMap = Get-FileMap $loc',
            '  $rMap = Get-FileMap $rem',
            '  $keys = New-Object System.Collections.Generic.HashSet[string]',
            '  foreach ($k in $lMap.Keys) { [void]$keys.Add($k) }',
            '  foreach ($k in $rMap.Keys) { [void]$keys.Add($k) }',
            '  $copied = 0',
            '  foreach ($k in $keys) {',
            '    $li = $lMap[$k]; $ri = $rMap[$k]',
            '    if ($li -and -not $ri) {',
            '      if ($dir -eq "two_way") {',
            '        $dst = Join-Path $rem $li.rel',
            '        $pd = Split-Path -Parent $dst',
            '        if (-not (Test-Path -LiteralPath $pd)) { New-Item -ItemType Directory -Path $pd -Force | Out-Null }',
            '        try { Copy-Item -LiteralPath $li.full -Destination $dst -Force; (Get-Item -LiteralPath $dst).LastWriteTimeUtc = $li.t; $copied++ } catch { Write-SyncLog ("ERR up " + $li.rel) }',
            '      }',
            '    } elseif ($ri -and -not $li) {',
            '      $dst = Join-Path $loc $ri.rel',
            '      $pd = Split-Path -Parent $dst',
            '      if (-not (Test-Path -LiteralPath $pd)) { New-Item -ItemType Directory -Path $pd -Force | Out-Null }',
            '      try { Copy-Item -LiteralPath $ri.full -Destination $dst -Force; (Get-Item -LiteralPath $dst).LastWriteTimeUtc = $ri.t; $copied++ } catch { Write-SyncLog ("ERR dn " + $ri.rel) }',
            '    } else {',
            '      $diff = ($li.t - $ri.t).TotalSeconds',
            '      if ([math]::Abs($diff) -le 2 -and $li.sz -eq $ri.sz) { continue }',
            '      if ($diff -gt 2 -and $dir -eq "two_way") {',
            '        Backup-Copy $rem $ri.full $ri.rel',
            '        try { Copy-Item -LiteralPath $li.full -Destination $ri.full -Force; (Get-Item -LiteralPath $ri.full).LastWriteTimeUtc = $li.t; $copied++ } catch { Write-SyncLog ("ERR upd-rem " + $li.rel) }',
            '      } elseif ($diff -lt -2 -or ($dir -ne "two_way" -and ($li.sz -ne $ri.sz -or [math]::Abs($diff) -gt 2))) {',
            '        Backup-Copy $loc $li.full $li.rel',
            '        try { Copy-Item -LiteralPath $ri.full -Destination $li.full -Force; (Get-Item -LiteralPath $li.full).LastWriteTimeUtc = $ri.t; $copied++ } catch { Write-SyncLog ("ERR upd-loc " + $ri.rel) }',
            '      }',
            '    }',
            '  }',
            '  if ($copied -gt 0) { Write-SyncLog ("OK " + $p.label + ": " + $copied + " arquivo(s) sincronizado(s)") }',
            '}',
            'function Run-AllPairs() {',
            '  if (-not (Test-Path -LiteralPath $pairsFile)) { return }',
            '  $list = Get-Content -LiteralPath $pairsFile -Raw -Encoding UTF8 | ConvertFrom-Json',
            '  if ($list -isnot [System.Array]) { $list = @($list) }',
            '  foreach ($p in $list) { Sync-OnePair $p }',
            '}',
            'try {',
            '  Write-SyncLog "Sync worker iniciado"',
            '  Run-AllPairs',
            '  if ($Once) { exit 0 }',
            '  while ($true) {',
            '    Start-Sleep -Seconds 45',
            '    Run-AllPairs',
            '  }',
            '} finally {',
            '  if ($hasLock) { $mtx.ReleaseMutex() }',
            '}'
        ]);
        $workerB64 = slx_utf16le_base64($workerPs);

        $setupPs = implode("\r\n", [
            '$ErrorActionPreference = "Continue"',
            'Add-Type -AssemblyName System.Windows.Forms',
            "\$cfg = [System.Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{$payloadB64}')) | ConvertFrom-Json",
            '$base = Join-Path $env:LOCALAPPDATA "ServLynxSync"',
            'New-Item -ItemType Directory -Path $base -Force | Out-Null',
            '$pairsFile = Join-Path $base "pairs.json"',
            '$workerFile = Join-Path $base "sync_worker.ps1"',
            "\$workerTxt = [System.Text.Encoding]::Unicode.GetString([Convert]::FromBase64String('{$workerB64}'))",
            '[System.IO.File]::WriteAllText($workerFile, $workerTxt, [System.Text.UTF8Encoding]::new($false))',
            '$existing = @()',
            'if (Test-Path -LiteralPath $pairsFile) {',
            '  try { $old = Get-Content -LiteralPath $pairsFile -Raw -Encoding UTF8 | ConvertFrom-Json; if ($old -is [System.Array]) { $existing = @($old) } elseif ($old) { $existing = @($old) } } catch {}',
            '}',
            '$byId = @{}',
            'foreach ($e in $existing) { if ($e.id) { $byId[[string]$e.id] = $e } }',
            'foreach ($p in $cfg.pairs) {',
            '  Write-Host ""',
            '  Write-Host ("Pasta QNAP: " + $p.qnap_path + " (" + $p.remote + ")") -ForegroundColor Cyan',
            '  Write-Host ("Pasta local padrao: " + $p.default_local)',
            '  $ans = Read-Host "Enter para usar a padrao, ou digite M para escolher outra pasta no PC"',
            '  $chosen = [string]$p.default_local',
            '  if ($ans -eq "M" -or $ans -eq "m") {',
            '    $dlg = New-Object System.Windows.Forms.FolderBrowserDialog',
            '    $dlg.Description = ("Escolha a pasta no seu PC para sincronizar com " + $p.label)',
            '    $dlg.SelectedPath = "C:\\"',
            '    if ($dlg.ShowDialog() -eq [System.Windows.Forms.DialogResult]::OK) { $chosen = $dlg.SelectedPath }',
            '  }',
            '  if (-not (Test-Path -LiteralPath $chosen)) { New-Item -ItemType Directory -Path $chosen -Force | Out-Null }',
            '  $byId[[string]$p.id] = [ordered]@{ id = [string]$p.id; label = [string]$p.label; qnap_path = [string]$p.qnap_path; remote = [string]$p.remote; local = $chosen; direction = [string]$p.direction }',
            '  Write-Host ("[OK] " + $chosen + " <-> " + $p.remote + " (" + $p.direction + ")") -ForegroundColor Green',
            '}',
            '$finalList = @($byId.Values)',
            '[System.IO.File]::WriteAllText($pairsFile, (ConvertTo-Json -InputObject $finalList -Depth 4), [System.Text.UTF8Encoding]::new($false))',
            '$startVbs = Join-Path ([Environment]::GetFolderPath("Startup")) "ServLynx_Sync.vbs"',
            '$vbsTxt = \'CreateObject("WScript.Shell").Run "powershell.exe -NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File """\' + $workerFile + \'"""", 0, False\'',
            '[System.IO.File]::WriteAllText($startVbs, $vbsTxt, [System.Text.Encoding]::ASCII)',
            '$unBat = Join-Path $base "desinstalar_sync.bat"',
            '$unLines = @("@echo off", "taskkill /F /FI ""WINDOWTITLE eq ServLynxSync*"" >nul 2>&1", ("del /q """ + $startVbs + """ >nul 2>&1"), ("del /q """ + $pairsFile + """ >nul 2>&1"), "echo Sincronizacao ServLynx removida (seus arquivos foram preservados).", "pause")',
            '[System.IO.File]::WriteAllLines($unBat, $unLines, [System.Text.Encoding]::ASCII)',
            '$deskLnk = Join-Path ([Environment]::GetFolderPath("Desktop")) "Sincronizar Agora (ServLynx).lnk"',
            '$ws = New-Object -ComObject WScript.Shell',
            '$sc = $ws.CreateShortcut($deskLnk)',
            '$sc.TargetPath = "powershell.exe"',
            '$sc.Arguments = ("-NoProfile -ExecutionPolicy Bypass -File """ + $workerFile + """ -Once")',
            '$sc.Description = "Sincronizar pastas ServLynx agora"',
            '$sc.IconLocation = "imageres.dll,-230"',
            '$sc.Save()',
            'Write-Host ""',
            'Write-Host "Executando primeira sincronizacao agora (aguarde)..." -ForegroundColor Cyan',
            '& powershell.exe -NoProfile -ExecutionPolicy Bypass -File $workerFile -Once',
            'Start-Process wscript.exe -ArgumentList ("`"" + $startVbs + "`"") | Out-Null',
            'Write-Host ""',
            'Write-Host "[OK] Sincronizacao bidirecional ativada! Mantem sempre os arquivos mais recentes." -ForegroundColor Green'
        ]);
        $setupB64 = slx_utf16le_base64($setupPs);
        $psCmd = "\$c=[System.IO.File]::ReadAllText(\$env:SLX_BAT_SELF,[System.Text.Encoding]::UTF8);\$s='###SLX_'+'SYNC_B64###';\$e='###SLX_'+'END_SYNC###';\$i=\$c.IndexOf(\$s)+\$s.Length;\$j=\$c.IndexOf(\$e,\$i);\$b=\$c.Substring(\$i,\$j-\$i).Trim();Invoke-Expression([System.Text.Encoding]::Unicode.GetString([Convert]::FromBase64String(\$b)))";
        $bat = implode("\r\n", [
            '@echo off',
            'chcp 65001 >nul',
            'set "SLX_BAT_SELF=%~f0"',
            'title ServLynx - Sincronizacao Bidirecional (Drive Y:)',
            'echo ==============================================================',
            'echo   ServLynx - Sincronizacao de Pastas (Drive Y: / Mais Recente)',
            'echo   Zero peso extra no QNAP - Historico em _Historico_Sync',
            'echo ==============================================================',
            "powershell -NoProfile -ExecutionPolicy Bypass -Command \"{$psCmd}\"",
            'if /i not "%SLX_NO_PAUSE%"=="1" pause',
            'exit /b 0',
            '###SLX_SYNC_B64###',
            $setupB64,
            '###SLX_END_SYNC###'
        ]) . "\r\n";
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="Instalar_Sincronizacao_Y_ServLynx.bat"');
        header('Content-Length: ' . strlen($bat));
        header('Cache-Control: no-store');
        echo $bat;
        exit;
    }

    // Engine 2: Syncthing (PC <-> QNAP <-> Celular em tempo real)
    $ticket = 'slxsync_' . bin2hex(random_bytes(16));
    $tickets = read_json_file(SYNC_TICKETS_FILE, []);
    $now = time();
    foreach ($tickets as $tk => $tv) {
        if (($tv['expires_at'] ?? 0) < $now) unset($tickets[$tk]);
    }
    $ticketPaths = array_map(fn($vf) => $vf['path'], $validated);
    $tickets[$ticket] = [
        'user_id' => $currentUser['id'],
        'paths' => $ticketPaths,
        'expires_at' => $now + 1800
    ];
    write_json_file(SYNC_TICKETS_FILE, $tickets);

    $seedFolders = [];
    foreach ($validated as $vf) {
        $rel = $vf['path'];
        $segs = explode('/', ltrim($rel, '/'));
        $folderBase = end($segs) ?: 'Pasta';
        $safeName = trim((string)preg_replace('/[\\\\\/:\*\?"<>\|]+/', '_', $folderBase));
        $seedFolders[] = [
            'path' => $rel,
            'label' => $folderBase,
            'mode' => ($vf['mode'] === 'ro') ? 'ro' : ($direction === 'qnap_to_pc' ? 'ro' : 'rw'),
            'default_local' => 'C:\\ServLynx_Sync\\' . $safeName
        ];
    }
    $stPayloadB64 = base64_encode(json_encode([
        'ticket' => $ticket,
        'api_url' => 'https://servlynx.lynxems.com.br/api.php?route=sync_pair_device',
        'folders' => $seedFolders
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $stSetupPs = implode("\r\n", [
        '$ErrorActionPreference = "Continue"',
        '$ProgressPreference = "SilentlyContinue"',
        'Add-Type -AssemblyName System.Windows.Forms',
        "\$d = [System.Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('{$stPayloadB64}')) | ConvertFrom-Json",
        '$stDir = Join-Path $env:LOCALAPPDATA "ServLynxSyncthing"',
        '$stCfg = Join-Path $stDir "config"',
        'New-Item -ItemType Directory -Path $stCfg -Force | Out-Null',
        '$stExe = Join-Path $stDir "syncthing.exe"',
        'if (-not (Test-Path -LiteralPath $stExe)) {',
        '  Write-Host "Baixando Syncthing v2.2.0 oficial para Windows..." -ForegroundColor Cyan',
        '  $zip = Join-Path $env:TEMP "syncthing-win-amd64.zip"',
        '  $ext = Join-Path $env:TEMP "slx_st_win"',
        '  try {',
        '    Invoke-WebRequest -UseBasicParsing -Uri "https://github.com/syncthing/syncthing/releases/download/v2.2.0/syncthing-windows-amd64-v2.2.0.zip" -OutFile $zip -TimeoutSec 180',
        '    if (Test-Path -LiteralPath $ext) { Remove-Item -LiteralPath $ext -Recurse -Force }',
        '    Expand-Archive -LiteralPath $zip -DestinationPath $ext -Force',
        '    $found = Get-ChildItem -Path $ext -Recurse -Filter "syncthing.exe" | Select-Object -First 1',
        '    if ($found) { Copy-Item -LiteralPath $found.FullName -Destination $stExe -Force }',
        '    Remove-Item -LiteralPath $zip -Force -ErrorAction SilentlyContinue',
        '    Remove-Item -LiteralPath $ext -Recurse -Force -ErrorAction SilentlyContinue',
        '  } catch { Write-Host ("[Erro] Falha ao baixar Syncthing: " + $_.Exception.Message) -ForegroundColor Red; exit 1 }',
        '}',
        'if (-not (Test-Path -LiteralPath $stExe)) { Write-Host "[Erro] syncthing.exe nao encontrado." -ForegroundColor Red; exit 1 }',
        '$cfgXml = Join-Path $stCfg "config.xml"',
        'if (-not (Test-Path -LiteralPath $cfgXml)) { & $stExe generate ("--home=" + $stCfg) 2>&1 | Out-Null }',
        '[xml]$xml = Get-Content -LiteralPath $cfgXml -Encoding UTF8',
        '$apiKey = [string]$xml.configuration.gui.apikey',
        'if (-not $apiKey) { $apiKey = [Guid]::NewGuid().ToString("N"); $xml.configuration.gui.apikey = $apiKey }',
        '$xml.configuration.gui.address = "127.0.0.1:8384"',
        '$xml.configuration.options.startBrowser = "false"',
        '$xml.configuration.options.urAccepted = "-1"',
        '$xml.Save($cfgXml)',
        '$startVbs = Join-Path ([Environment]::GetFolderPath("Startup")) "ServLynx_Syncthing.vbs"',
        '$vbs = \'CreateObject("WScript.Shell").Run """\' + $stExe + \'""" serve --home="""\' + $stCfg + \'""" --no-browser", 0, False\'',
        '[System.IO.File]::WriteAllText($startVbs, $vbs, [System.Text.Encoding]::ASCII)',
        'if (-not (Get-Process syncthing -ErrorAction SilentlyContinue)) { Start-Process -FilePath $stExe -ArgumentList "serve",("--home=" + $stCfg),"--no-browser" -WindowStyle Hidden }',
        '$hdr = @{ "X-API-Key" = $apiKey }',
        '$myId = ""',
        'for ($i = 0; $i -lt 30; $i++) {',
        '  try { $st = Invoke-RestMethod -Uri "http://127.0.0.1:8384/rest/system/status" -Headers $hdr -TimeoutSec 3; if ($st.myID) { $myId = [string]$st.myID; break } } catch {}',
        '  Start-Sleep -Milliseconds 700',
        '}',
        'if (-not $myId) { Write-Host "[Erro] Syncthing local nao respondeu em 127.0.0.1:8384." -ForegroundColor Red; exit 2 }',
        '$localMap = @{}',
        'foreach ($f in $d.folders) {',
        '  Write-Host ""',
        '  Write-Host ("Pasta QNAP: " + $f.path) -ForegroundColor Cyan',
        '  Write-Host ("Pasta local padrao: " + $f.default_local)',
        '  $ans = Read-Host "Enter para usar a padrao, ou digite M para escolher outra pasta no PC"',
        '  $chosen = [string]$f.default_local',
        '  if ($ans -eq "M" -or $ans -eq "m") {',
        '    $dlg = New-Object System.Windows.Forms.FolderBrowserDialog',
        '    $dlg.Description = ("Escolha a pasta no PC para sincronizar com " + $f.label)',
        '    $dlg.SelectedPath = "C:\\"',
        '    if ($dlg.ShowDialog() -eq [System.Windows.Forms.DialogResult]::OK) { $chosen = $dlg.SelectedPath }',
        '  }',
        '  if (-not (Test-Path -LiteralPath $chosen)) { New-Item -ItemType Directory -Path $chosen -Force | Out-Null }',
        '  $localMap[[string]$f.path] = $chosen',
        '}',
        'Write-Host ""',
        'Write-Host "Pareando automaticamente com o QNAP (Servidor Eco)..." -ForegroundColor Cyan',
        '$pairBody = @{ ticket = [string]$d.ticket; device_id = $myId; device_name = $env:COMPUTERNAME; kind = "pc" } | ConvertTo-Json',
        'try { $pairRes = Invoke-RestMethod -Method Post -Uri ([string]$d.api_url) -ContentType "application/json" -Body $pairBody -TimeoutSec 30 } catch { Write-Host ("[Erro] Falha ao parear no portal: " + $_.Exception.Message) -ForegroundColor Red; exit 3 }',
        'if (-not $pairRes.ok) { Write-Host ("[Erro] " + $pairRes.error) -ForegroundColor Red; exit 3 }',
        '$qnapId = [string]$pairRes.qnap_device_id',
        '$cfgObj = Invoke-RestMethod -Uri "http://127.0.0.1:8384/rest/config" -Headers $hdr -TimeoutSec 10',
        '$devs = New-Object System.Collections.Generic.List[object]',
        '$hasQnap = $false',
        'foreach ($dv in $cfgObj.devices) { if ($dv.deviceID -eq $qnapId) { $hasQnap = $true }; $devs.Add($dv) }',
        'if (-not $hasQnap) { $devs.Add(@{ deviceID = $qnapId; name = "Servidor Eco (QNAP)"; addresses = @("dynamic"); compression = "metadata"; introducer = $false; autoAcceptFolders = $false }) }',
        '$cfgObj.devices = $devs.ToArray()',
        '$fls = New-Object System.Collections.Generic.List[object]',
        '$existingIds = @{}',
        'foreach ($fl in $cfgObj.folders) { if ($fl.id -ne "default") { $fls.Add($fl); $existingIds[[string]$fl.id] = $true } }',
        '$ig = "~$*`nThumbs.db`ndesktop.ini`n.DS_Store`n_Historico_Sync`n"',
        'foreach ($pf in $pairRes.folders) {',
        '  $lp = $localMap[[string]$pf.path]',
        '  if (-not $lp) { continue }',
        '  $igFile = Join-Path $lp ".stignore"',
        '  if (-not (Test-Path -LiteralPath $igFile)) { [System.IO.File]::WriteAllText($igFile, $ig, [System.Text.UTF8Encoding]::new($false)) }',
        '  $ftype = if ($pf.mode -eq "ro") { "receiveonly" } else { "sendreceive" }',
        '  if (-not $existingIds[[string]$pf.id]) {',
        '    $fls.Add(@{ id = [string]$pf.id; label = [string]$pf.label; path = $lp; type = $ftype; rescanIntervalS = 3600; fsWatcherEnabled = $true; fsWatcherDelayS = 10; ignorePerms = $true; versioning = @{ type = "trashcan"; params = @{ cleanoutDays = "30" } }; devices = @(@{ deviceID = $myId }, @{ deviceID = $qnapId }) })',
        '  }',
        '}',
        '$cfgObj.folders = $fls.ToArray()',
        '$cfgJson = ConvertTo-Json -InputObject $cfgObj -Depth 12',
        'Invoke-RestMethod -Method Put -Uri "http://127.0.0.1:8384/rest/config" -Headers $hdr -ContentType "application/json" -Body $cfgJson -TimeoutSec 15 | Out-Null',
        'Write-Host ""',
        'Write-Host "[OK] Syncthing configurado e pareado com o QNAP!" -ForegroundColor Green',
        'Write-Host "Painel local (opcional): http://127.0.0.1:8384" -ForegroundColor Cyan'
    ]);
    $stSetupB64 = slx_utf16le_base64($stSetupPs);
    $psCmd = "\$c=[System.IO.File]::ReadAllText(\$env:SLX_BAT_SELF,[System.Text.Encoding]::UTF8);\$s='###SLX_'+'ST_B64###';\$e='###SLX_'+'END_ST###';\$i=\$c.IndexOf(\$s)+\$s.Length;\$j=\$c.IndexOf(\$e,\$i);\$b=\$c.Substring(\$i,\$j-\$i).Trim();Invoke-Expression([System.Text.Encoding]::Unicode.GetString([Convert]::FromBase64String(\$b)))";
    $bat = implode("\r\n", [
        '@echo off',
        'chcp 65001 >nul',
        'set "SLX_BAT_SELF=%~f0"',
        'title ServLynx - Sincronizacao Continua PC + Celular (Syncthing)',
        'echo ==============================================================',
        'echo   ServLynx - Instalador Syncthing (PC ^<-^> QNAP ^<-^> Celular)',
        'echo   Sempre mantem os arquivos mais recentes automaticamente',
        'echo ==============================================================',
        "powershell -NoProfile -ExecutionPolicy Bypass -Command \"{$psCmd}\"",
        'if /i not "%SLX_NO_PAUSE%"=="1" pause',
        'exit /b 0',
        '###SLX_ST_B64###',
        $stSetupB64,
        '###SLX_END_ST###'
    ]) . "\r\n";
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="Instalar_Syncthing_ServLynx.bat"');
    header('Content-Length: ' . strlen($bat));
    header('Cache-Control: no-store');
    echo $bat;
    exit;
}

// ==================== ARQUIVOS & PASTAS (WINDOWS EXPLORER) ====================
if ($route === 'files') {
    $path = assert_path_allowed($currentUser, $_GET['path'] ?? '/', 'list');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    $showHidden = !empty($_GET['hidden']) && (($currentUser['role'] ?? '') === 'admin');
    $dirCacheFile = DATA_DIR . '/dir_cache_' . md5($path . ($showHidden ? '|hidden' : '')) . '.json';
    $effMode = get_effective_path_mode($currentUser, $path);

    $res = call_qnap_bridge('list_dir', [
        'path' => $path,
        'show_hidden' => $showHidden
    ], 18);

    if (empty($res['ok'])) {
        $res = call_qnap_bridge('list_dir', [
            'path' => $path,
            'show_hidden' => $showHidden
        ], 12);
    }

    if (!empty($res['ok'])) {
        write_json_file($dirCacheFile, [
            'path' => $path,
            'items' => $res['items'] ?? [],
            'updated_at' => time()
        ]);
        $res['items'] = filter_items_for_user($currentUser, $path, $res['items'] ?? [], $auth['token'] ?? '');
        $res['path'] = $path;
        $res['access_mode'] = $effMode;
        $res['bridge_online'] = true;
        json_out($res);
    }

    // Fallback para snapshot do diretorio caso o bridge esteja reconectando
    $cachedDir = read_json_file($dirCacheFile, null);
    if (is_array($cachedDir) && isset($cachedDir['items'])) {
        json_out([
            'ok' => true,
            'path' => $path,
            'access_mode' => $effMode,
            'items' => filter_items_for_user($currentUser, $path, $cachedDir['items'], $auth['token'] ?? ''),
            'bridge_online' => is_bridge_online(),
            'cached' => true,
            'warning' => $res['error'] ?? null
        ]);
    }
    if ($path === '/') {
        $state = read_json_file(STATE_FILE, []);
        if (!empty($state['root_items'])) {
            json_out([
                'ok' => true,
                'path' => '/',
                'access_mode' => $effMode,
                'items' => filter_items_for_user($currentUser, '/', $state['root_items'], $auth['token'] ?? ''),
                'bridge_online' => is_bridge_online(),
                'cached' => true,
                'warning' => $res['error'] ?? null
            ]);
        }
    }
    json_out($res, 502);
}

if ($route === 'mkdir' && $method === 'POST') {
    $body = get_json_body();
    $rawParent = normalize_rel_path($body['path'] ?? '/');
    if ($rawParent === '/') {
        if (($currentUser['role'] ?? '') !== 'admin') {
            json_out(['ok' => false, 'error' => 'Somente administradores podem criar pastas compartilhadas na raiz.'], 403);
        }
        $parent = '/';
    } else {
        $parent = assert_path_allowed($currentUser, $rawParent, 'write');
        assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $parent);
    }
    $name = trim((string)($body['name'] ?? ''));
    if (!$name || preg_match('/[\/\\\\:*?"<>|]/', $name)) {
        json_out(['ok' => false, 'error' => 'Nome de pasta invalido.'], 400);
    }
    $res = call_qnap_bridge('mkdir', [
        'path' => $parent,
        'name' => $name,
        'register_share' => ($parent === '/')
    ]);
    if (!empty($res['ok'])) {
        invalidate_dir_cache($parent);
    }
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

if ($route === 'touch' && $method === 'POST') {
    $body = get_json_body();
    $rawParent = normalize_rel_path($body['path'] ?? '/');
    if ($rawParent === '/') {
        json_out(['ok' => false, 'error' => 'Selecione uma pasta compartilhada antes de criar um arquivo.'], 400);
    }
    $parent = assert_path_allowed($currentUser, $rawParent, 'write');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $parent);
    $name = trim((string)($body['name'] ?? 'Novo Documento.txt'));
    $content = (string)($body['content'] ?? '');
    if (!$name || preg_match('/[\/\\\\:*?"<>|]/', $name)) {
        json_out(['ok' => false, 'error' => 'Nome de arquivo invalido.'], 400);
    }
    $res = call_qnap_bridge('touch', ['path' => $parent, 'name' => $name, 'content' => $content]);
    if (!empty($res['ok'])) invalidate_dir_cache($parent);
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

if ($route === 'rename' && $method === 'POST') {
    $body = get_json_body();
    $path = assert_path_allowed($currentUser, $body['path'] ?? '', 'write');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    if ($path !== '/' && !is_parent_writable($currentUser, $path)) {
        json_out(['ok' => false, 'error' => 'Nao e permitido renomear a pasta raiz de um compartilhamento.'], 403);
    }
    $newName = trim((string)($body['new_name'] ?? ''));
    if ($path === '/' || !$newName || preg_match('/[\/\\\\:*?"<>|]/', $newName)) {
        json_out(['ok' => false, 'error' => 'Caminho ou novo nome invalido.'], 400);
    }
    $res = call_qnap_bridge('rename', ['path' => $path, 'new_name' => $newName]);
    if (!empty($res['ok'])) {
        invalidate_inline_cache($path);
        invalidate_dir_cache(normalize_rel_path(dirname($path)));
    }
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

if (($route === 'copy' || $route === 'move') && $method === 'POST') {
    $body = get_json_body();
    $sources = $body['sources'] ?? [];
    $dest = assert_path_allowed($currentUser, $body['dest'] ?? '/', 'write');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $dest);
    if (!is_array($sources) || count($sources) === 0 || $dest === '/') {
        json_out(['ok' => false, 'error' => 'Selecione itens e uma pasta de destino valida.'], 400);
    }
    $cleanSources = [];
    foreach ($sources as $s) {
        if ($route === 'move') {
            $normS = assert_path_allowed($currentUser, $s, 'delete');
            assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $normS);
            if ($normS !== '/' && !is_parent_writable($currentUser, $normS)) {
                json_out(['ok' => false, 'error' => "Nao e permitido mover a pasta raiz '$normS'."], 403);
            }
        } else {
            $normS = assert_path_allowed($currentUser, $s, 'read');
            assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $normS);
        }
        if ($normS !== '/' && user_has_denied_descendant($currentUser, $normS)) {
            json_out(['ok' => false, 'error' => "A pasta '$normS' contem subpastas com acesso restrito."], 403);
        }
        if ($normS !== '/') $cleanSources[] = $normS;
    }
    if (empty($cleanSources)) {
        json_out(['ok' => false, 'error' => 'Nenhuma origem valida informada.'], 400);
    }
    $res = call_qnap_bridge($route, [
        'sources' => $cleanSources,
        'dest' => $dest,
        'deny_paths' => get_user_denied_descendants($currentUser, '/')
    ], 45);
    if (!empty($res['ok'])) {
        invalidate_dir_cache($dest);
        if ($route === 'move') {
            foreach ($cleanSources as $cs) {
                invalidate_inline_cache($cs);
                invalidate_dir_cache(normalize_rel_path(dirname($cs)));
            }
        }
    }
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

if ($route === 'delete' && $method === 'POST') {
    $body = get_json_body();
    $paths = $body['paths'] ?? [];
    if (!is_array($paths) || count($paths) === 0) {
        json_out(['ok' => false, 'error' => 'Nenhum item selecionado para excluir.'], 400);
    }
    $cleanPaths = [];
    foreach ($paths as $p) {
        $normP = assert_path_allowed($currentUser, $p, 'delete');
        assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $normP);
        if ($normP === '/') continue;
        if (!is_parent_writable($currentUser, $normP)) {
            json_out(['ok' => false, 'error' => 'Nao e permitido excluir a pasta principal do subdiretorio compartilhado.'], 403);
        }
        $cleanPaths[] = $normP;
    }
    $res = call_qnap_bridge('delete', ['paths' => $cleanPaths], 35);
    if (!empty($res['ok'])) {
        foreach ($cleanPaths as $cp) {
            invalidate_inline_cache($cp);
            invalidate_dir_cache(normalize_rel_path(dirname($cp)));
        }
    }
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

if ($route === 'compress' && $method === 'POST') {
    @set_time_limit(300);
    $body = get_json_body();
    $sources = $body['sources'] ?? [];
    if (!is_array($sources) || count($sources) === 0) {
        json_out(['ok' => false, 'error' => 'Selecione ao menos um arquivo ou pasta para compactar.'], 400);
    }

    $rawDest = trim((string)($body['dest_dir'] ?? ''));
    if ($rawDest === '') {
        $rawDest = normalize_rel_path(dirname(normalize_rel_path($sources[0])));
    }
    $destDir = assert_path_allowed($currentUser, $rawDest, 'write');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $destDir);
    if ($destDir === '/') {
        json_out(['ok' => false, 'error' => 'Abra uma pasta compartilhada antes de compactar arquivos.'], 400);
    }

    $format = strtolower(trim((string)($body['format'] ?? 'zip')));
    if (!in_array($format, ['zip', 'tar.gz', 'tgz', '7z'], true)) {
        $format = 'zip';
    }
    if ($format === 'tgz') $format = 'tar.gz';

    $rawName = trim((string)($body['archive_name'] ?? ''));
    if ($rawName === '') {
        $baseFirst = basename(normalize_rel_path($sources[0]));
        $rawName = (count($sources) === 1) ? $baseFirst : 'arquivos_compactados';
    }
    $rawName = trim((string)preg_replace('/[\/\\\\:*?"<>|]+/', '_', $rawName));
    if ($rawName === '' || $rawName === '.' || $rawName === '..') {
        json_out(['ok' => false, 'error' => 'Nome do arquivo compactado invalido.'], 400);
    }
    $extSuffix = ($format === 'tar.gz') ? '.tar.gz' : ('.' . $format);
    if (substr(strtolower($rawName), -strlen($extSuffix)) !== $extSuffix && !($format === 'tar.gz' && substr(strtolower($rawName), -4) === '.tgz')) {
        $rawName .= $extSuffix;
    }

    $outRel = rtrim($destDir, '/') . '/' . $rawName;
    assert_path_allowed($currentUser, $outRel, 'write');
    if (user_has_denied_descendant($currentUser, $outRel)) {
        json_out(['ok' => false, 'error' => 'Destino com acesso restrito.'], 403);
    }

    $cleanSources = [];
    foreach ($sources as $s) {
        $normS = assert_path_allowed($currentUser, $s, 'read');
        assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $normS);
        if ($normS === '/') {
            json_out(['ok' => false, 'error' => 'Nao e permitido compactar a raiz inteira.'], 403);
        }
        if (user_has_denied_descendant($currentUser, $normS)) {
            json_out(['ok' => false, 'error' => "O item '$normS' contem subpastas com acesso restrito."], 403);
        }
        $cleanSources[] = $normS;
    }

    $overwrite = !empty($body['overwrite']);
    $denyList = get_user_denied_descendants($currentUser, '/');
    $res = call_qnap_bridge('compress_archive', [
        'sources' => $cleanSources,
        'dest_dir' => $destDir,
        'archive_name' => $rawName,
        'format' => $format,
        'overwrite' => $overwrite,
        'deny_paths' => $denyList
    ], 110);

    if (!empty($res['ok'])) {
        invalidate_dir_cache($destDir);
        invalidate_inline_cache($outRel);
        json_out($res);
    }

    $errStr = (string)($res['error'] ?? '');
    if (strpos($errStr, 'Acao nao suportada') !== false || !empty($res['needs_gateway_fallback'])) {
        if ($format === '7z') {
            json_out(['ok' => false, 'error' => 'Compactacao .7z requer o agente QNAP atualizado; selecione .zip ou .tar.gz.'], 422);
        }
        $fb = slx_gateway_compress_fallback($cleanSources, $destDir, $rawName, $format, $overwrite, $denyList);
        $code = (int)($fb['code'] ?? (!empty($fb['ok']) ? 200 : 400));
        unset($fb['code']);
        json_out($fb, $code);
    }

    json_out($res, 400);
}

if ($route === 'extract' && $method === 'POST') {
    @set_time_limit(300);
    $body = get_json_body();
    $archivePath = assert_path_allowed($currentUser, $body['path'] ?? '', 'read');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $archivePath);
    if ($archivePath === '/' || !$archivePath) {
        json_out(['ok' => false, 'error' => 'Informe um arquivo compactado valido.'], 400);
    }

    $archName = basename($archivePath);
    $ext = slx_archive_ext($archName);
    if (!in_array($ext, ['zip', 'rar', '7z', 'tar', 'tar.gz', 'tgz', 'tar.bz2', 'tbz2', 'tar.xz', 'txz', 'gz', 'bz2', 'xz'], true)) {
        json_out(['ok' => false, 'error' => 'Formato de arquivo compactado nao suportado para extracao.'], 400);
    }

    $mode = strtolower(trim((string)($body['mode'] ?? 'subfolder')));
    if (!in_array($mode, ['subfolder', 'here'], true)) $mode = 'subfolder';
    $overwrite = array_key_exists('overwrite', $body) ? (bool)$body['overwrite'] : true;

    $rawDest = trim((string)($body['dest_dir'] ?? ''));
    if ($rawDest === '') {
        $rawDest = normalize_rel_path(dirname($archivePath));
    }
    $baseDest = assert_path_allowed($currentUser, $rawDest, 'write');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $baseDest);
    if ($baseDest === '/') {
        json_out(['ok' => false, 'error' => 'Selecione uma pasta compartilhada para descompactar.'], 400);
    }

    $subName = '';
    $targetCheckDir = $baseDest;
    if ($mode === 'subfolder') {
        $subName = trim((string)($body['subfolder_name'] ?? slx_archive_stem($archName)));
        $subName = trim((string)preg_replace('/[\/\\\\:*?"<>|]+/', '_', $subName));
        if ($subName === '' || $subName === '.' || $subName === '..') {
            json_out(['ok' => false, 'error' => 'Nome de subpasta de destino invalido.'], 400);
        }
        $targetCheckDir = rtrim($baseDest, '/') . '/' . $subName;
        assert_path_allowed($currentUser, $targetCheckDir, 'write');
    }
    if (user_has_denied_descendant($currentUser, $targetCheckDir)) {
        json_out(['ok' => false, 'error' => "A pasta de destino '$targetCheckDir' contem subpastas com acesso restrito."], 403);
    }

    $denyList = get_user_denied_descendants($currentUser, '/');
    $res = call_qnap_bridge('extract_archive', [
        'path' => $archivePath,
        'dest_dir' => $baseDest,
        'mode' => $mode,
        'subfolder_name' => $subName,
        'overwrite' => $overwrite,
        'deny_paths' => $denyList
    ], 110);

    if (!empty($res['ok'])) {
        invalidate_dir_cache($baseDest);
        invalidate_dir_cache($targetCheckDir);
        json_out($res);
    }

    $errStr = (string)($res['error'] ?? '');
    if (strpos($errStr, 'Acao nao suportada') !== false || !empty($res['needs_gateway_fallback'])) {
        $fb = slx_gateway_extract_fallback($archivePath, $baseDest, $mode, $subName, $overwrite, $denyList);
        $code = (int)($fb['code'] ?? (!empty($fb['ok']) ? 200 : 400));
        unset($fb['code']);
        json_out($fb, $code);
    }

    json_out($res, 400);
}

if ($route === 'upload' && $method === 'POST') {
    $rawTarget = normalize_rel_path($_POST['path'] ?? '/');
    if ($rawTarget === '/') {
        json_out(['ok' => false, 'error' => 'Abra uma pasta compartilhada antes de enviar arquivos.'], 400);
    }
    $targetPath = assert_path_allowed($currentUser, $rawTarget, 'write');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $targetPath);
    if (empty($_FILES['files']) && empty($_FILES['file'])) {
        json_out(['ok' => false, 'error' => 'Nenhum arquivo recebido.'], 400);
    }

    $uploaded = [];
    $filesList = [];
    if (!empty($_FILES['file'])) {
        $filesList[] = $_FILES['file'];
    } else {
        $f = $_FILES['files'];
        if (is_array($f['name'])) {
            for ($i = 0; $i < count($f['name']); $i++) {
                $filesList[] = [
                    'name' => $f['name'][$i],
                    'tmp_name' => $f['tmp_name'][$i],
                    'error' => $f['error'][$i],
                    'size' => $f['size'][$i]
                ];
            }
        } else {
            $filesList[] = $f;
        }
    }

    $errors = [];
    foreach ($filesList as $item) {
        if ($item['error'] !== UPLOAD_ERR_OK) {
            $errors[] = $item['name'] . ' (erro de upload ' . $item['error'] . ')';
            continue;
        }
        $origName = basename(str_replace('\\', '/', $item['name']));
        $upId = 'up_' . bin2hex(random_bytes(8));
        $destTmp = UPLOAD_DIR . '/' . $upId . '_' . preg_replace('/[^a-zA-Z0-9._\-]/', '_', $origName);
        if (!move_uploaded_file($item['tmp_name'], $destTmp)) {
            $errors[] = $origName . ' (falha ao mover arquivo temporario)';
            continue;
        }
        $res = call_qnap_bridge('upload_pull', [
            'up_id' => $upId,
            'filename' => $origName,
            'target_path' => $targetPath
        ], 50);
        if (!empty($res['ok'])) {
            $uploaded[] = $origName;
            invalidate_inline_cache(rtrim($targetPath, '/') . '/' . $origName);
        } else {
            @unlink($destTmp);
            $errors[] = $origName . ': ' . ($res['error'] ?? 'falha na transferencia ao QNAP');
        }
    }
    if (count($uploaded) > 0) {
        invalidate_dir_cache($targetPath);
    }
    json_out([
        'ok' => count($uploaded) > 0 && count($errors) === 0,
        'uploaded' => $uploaded,
        'errors' => $errors
    ], (count($uploaded) > 0 ? 200 : 400));
}

if ($route === 'download') {
    $path = assert_path_allowed($currentUser, $_GET['path'] ?? '', 'read');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    if ($path === '/' || !$path) {
        json_out(['ok' => false, 'error' => 'Caminho invalido para download.'], 400);
    }
    if (user_has_denied_descendant($currentUser, $path)) {
        json_out(['ok' => false, 'error' => "A pasta '$path' contem subpastas com acesso restrito."], 403);
    }
    $inline = !empty($_GET['inline']);
    $forceRefresh = !empty($_GET['refresh']);
    $fetched = fetch_qnap_file($path, $inline, $forceRefresh);
    if (empty($fetched['ok'])) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $fetched['error'] ?? 'Arquivo nao encontrado.']);
        exit;
    }
    serve_file_with_range(
        $fetched['file'],
        $fetched['mime'],
        $fetched['filename'],
        $inline,
        !empty($fetched['cleanup'])
    );
}

// ==================== MINIATURAS (FOTOS & PDF) + LEITOR PDF MOBILE ====================
function slx_serve_jpeg_cached(string $filePath, string $nameForHdr): void {
    $size = @filesize($filePath);
    if ($size === false || $size === 0) {
        http_response_code(404);
        exit;
    }
    $mtime = (int)(@filemtime($filePath) ?: time());
    $etag = '"' . md5($nameForHdr . ':' . $mtime . ':' . $size) . '"';
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . $size);
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
        http_response_code(304);
        exit;
    }
    readfile($filePath);
    exit;
}

function slx_render_thumb_jpeg(string $srcFile, string $ext, int $maxW, string $destFile, int $pageIdx = 0, int $resDpi = 96, int $quality = 78): bool {
    $tmp = $destFile . '.tmp.' . bin2hex(random_bytes(4));
    $extLow = strtolower($ext);
    $ok = false;

    if (class_exists('Imagick')) {
        try {
            $im = new Imagick();
            if ($extLow === 'pdf') {
                $im->setResolution($resDpi, $resDpi);
                $im->readImage($srcFile . '[' . max(0, $pageIdx) . ']');
            } else {
                $im->readImage($srcFile . '[0]');
                if (method_exists($im, 'autoOrient')) {
                    $im->autoOrient();
                }
            }
            $im->setImageBackgroundColor('white');
            if (defined('Imagick::ALPHACHANNEL_REMOVE')) {
                $im->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
            }
            if (defined('Imagick::LAYERMETHOD_FLATTEN')) {
                $im = $im->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            }
            $iw = $im->getImageWidth();
            if ($iw > $maxW) {
                $im->thumbnailImage($maxW, 0);
            }
            $im->setImageFormat('jpeg');
            $im->setImageCompressionQuality($quality);
            $im->stripImage();
            $ok = $im->writeImage($tmp);
            $im->clear();
            $im->destroy();
        } catch (Throwable $e) {
            $ok = false;
        }
    }

    if (!$ok && $extLow !== 'pdf' && function_exists('imagecreatefromstring')) {
        try {
            $raw = @file_get_contents($srcFile);
            if ($raw !== false) {
                $srcImg = @imagecreatefromstring($raw);
                if ($srcImg !== false) {
                    if (in_array($extLow, ['jpg', 'jpeg'], true) && function_exists('exif_read_data')) {
                        $exif = @exif_read_data($srcFile);
                        $ori = (int)($exif['Orientation'] ?? 1);
                        if ($ori === 3) $srcImg = imagerotate($srcImg, 180, 0);
                        elseif ($ori === 6) $srcImg = imagerotate($srcImg, -90, 0);
                        elseif ($ori === 8) $srcImg = imagerotate($srcImg, 90, 0);
                    }
                    $sw = imagesx($srcImg);
                    $sh = imagesy($srcImg);
                    if ($sw > 0 && $sh > 0) {
                        $tw = min($sw, $maxW);
                        $th = max(1, (int)round($sh * ($tw / $sw)));
                        $dstImg = imagecreatetruecolor($tw, $th);
                        $white = imagecolorallocate($dstImg, 255, 255, 255);
                        imagefill($dstImg, 0, 0, $white);
                        imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $tw, $th, $sw, $sh);
                        $ok = @imagejpeg($dstImg, $tmp, $quality);
                        imagedestroy($dstImg);
                    }
                    imagedestroy($srcImg);
                }
            }
        } catch (Throwable $e) {
            $ok = false;
        }
    }

    if ($ok && file_exists($tmp) && filesize($tmp) > 0) {
        @rename($tmp, $destFile);
        return true;
    }
    if (file_exists($tmp)) @unlink($tmp);
    return false;
}

if ($route === 'thumb') {
    $path = assert_path_allowed($currentUser, $_GET['path'] ?? '', 'read');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    if ($path === '/' || !$path) {
        http_response_code(400);
        exit;
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $allowedThumbExts = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'heic', 'heif', 'avif', 'pdf'];
    if (!in_array($ext, $allowedThumbExts, true)) {
        http_response_code(415);
        exit;
    }
    $w = max(80, min(600, (int)($_GET['w'] ?? 320)));
    $fetched = fetch_qnap_file($path, true, false);
    if (empty($fetched['ok']) || empty($fetched['file']) || !file_exists($fetched['file'])) {
        http_response_code(404);
        exit;
    }
    $srcFile = $fetched['file'];
    $srcSig = (string)(@filesize($srcFile) ?: 0) . '_' . (string)(@filemtime($srcFile) ?: 0);
    $cachePath = DOWNLOAD_DIR . '/thumb_' . md5($path . '|' . $w . '|' . $srcSig) . '.jpg';
    if (!file_exists($cachePath) || filesize($cachePath) === 0) {
        $ok = slx_render_thumb_jpeg($srcFile, $ext, $w, $cachePath, 0, ($ext === 'pdf' ? 96 : 72), 78);
        if (!empty($fetched['cleanup'])) @unlink($srcFile);
        if (!$ok) {
            http_response_code(422);
            exit;
        }
    } elseif (!empty($fetched['cleanup'])) {
        @unlink($srcFile);
    }
    slx_serve_jpeg_cached($cachePath, basename($path) . '.jpg');
}

if ($route === 'pdf_info') {
    $path = assert_path_allowed($currentUser, $_GET['path'] ?? '', 'read');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    if ($path === '/' || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') {
        json_out(['ok' => false, 'error' => 'Arquivo PDF invalido.'], 400);
    }
    $fetched = fetch_qnap_file($path, true, false);
    if (empty($fetched['ok']) || empty($fetched['file']) || !file_exists($fetched['file'])) {
        json_out(['ok' => false, 'error' => $fetched['error'] ?? 'PDF nao encontrado.'], 404);
    }
    $srcFile = $fetched['file'];
    $pages = 0;
    if (class_exists('Imagick')) {
        try {
            $im = new Imagick();
            $im->pingImage($srcFile);
            $pages = (int)$im->getNumberImages();
            $im->clear();
            $im->destroy();
        } catch (Throwable $e) {
            $pages = 0;
        }
    }
    if ($pages < 1) {
        $data = @file_get_contents($srcFile, false, null, 0, 8 * 1024 * 1024);
        if ($data !== false) {
            $pages = max(1, (int)preg_match_all('/\/Type\s*\/Page(?![s\w])/i', $data));
        } else {
            $pages = 1;
        }
    }
    if (!empty($fetched['cleanup'])) @unlink($srcFile);
    json_out([
        'ok' => true,
        'pages' => max(1, $pages),
        'name' => basename($path)
    ]);
}

if ($route === 'pdf_page') {
    $path = assert_path_allowed($currentUser, $_GET['path'] ?? '', 'read');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    if ($path === '/' || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'pdf') {
        http_response_code(400);
        exit;
    }
    $page = max(1, (int)($_GET['page'] ?? 1));
    $fetched = fetch_qnap_file($path, true, false);
    if (empty($fetched['ok']) || empty($fetched['file']) || !file_exists($fetched['file'])) {
        http_response_code(404);
        exit;
    }
    $srcFile = $fetched['file'];
    $srcSig = (string)(@filesize($srcFile) ?: 0) . '_' . (string)(@filemtime($srcFile) ?: 0);
    $cachePath = DOWNLOAD_DIR . '/pdfpage_' . md5($path . '|' . $page . '|' . $srcSig) . '.jpg';
    if (!file_exists($cachePath) || filesize($cachePath) === 0) {
        $ok = slx_render_thumb_jpeg($srcFile, 'pdf', 1280, $cachePath, $page - 1, 140, 84);
        if (!empty($fetched['cleanup'])) @unlink($srcFile);
        if (!$ok) {
            http_response_code(422);
            exit;
        }
    } elseif (!empty($fetched['cleanup'])) {
        @unlink($srcFile);
    }
    slx_serve_jpeg_cached($cachePath, basename($path) . '_p' . $page . '.jpg');
}

if ($route === 'preview') {
    $path = assert_path_allowed($currentUser, $_GET['path'] ?? '', 'read');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    if ($path === '/') json_out(['ok' => false, 'error' => 'Caminho invalido.'], 400);
    $res = call_qnap_bridge('read_text', ['path' => $path], 20);
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

if ($route === 'save_text' && $method === 'POST') {
    $body = get_json_body();
    $path = assert_path_allowed($currentUser, $body['path'] ?? '', 'write');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    $content = (string)($body['content'] ?? '');
    if ($path === '/') json_out(['ok' => false, 'error' => 'Caminho invalido.'], 400);
    $res = call_qnap_bridge('write_text', ['path' => $path, 'content' => $content], 25);
    if (!empty($res['ok'])) invalidate_inline_cache($path);
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

if ($route === 'search') {
    $path = assert_path_allowed($currentUser, $_GET['path'] ?? '/', 'list');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    $q = trim((string)($_GET['q'] ?? ''));
    if (strlen($q) < 1) json_out(['ok' => true, 'items' => []]);
    $res = call_qnap_bridge('search', ['path' => $path, 'query' => $q], 25);
    if (!empty($res['ok'])) {
        $tok = $auth['token'] ?? '';
        $isAdm = (($currentUser['role'] ?? '') === 'admin' || is_master_admin_user($currentUser));
        $res['items'] = array_values(array_filter($res['items'] ?? [], function($it) use ($currentUser, $tok, $isAdm) {
            $ip = (string)($it['path'] ?? '');
            $pf = slx_find_private_folder_for_path($ip);
            if ($pf !== null) {
                if (($currentUser['id'] ?? '') !== ($pf['owner_user_id'] ?? '')) return false;
                if (!slx_is_private_folder_unlocked($tok, $pf['id'] ?? '')) return false;
                return true;
            }
            if ($isAdm) return true;
            return in_array(get_direct_path_mode($currentUser, $ip), ['rw', 'ro'], true);
        }));
    }
    json_out($res, !empty($res['ok']) ? 200 : 502);
}

if ($route === 'properties') {
    $path = assert_path_allowed($currentUser, $_GET['path'] ?? '/', 'read');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    $isAdmin = (($currentUser['role'] ?? '') === 'admin') || is_master_admin_user($currentUser);
    if (!$isAdmin && $path === '/') {
        json_out(['ok' => false, 'error' => 'Acesso restrito as propriedades da raiz.'], 403);
    }
    if (user_has_denied_descendant($currentUser, $path)) {
        json_out(['ok' => false, 'error' => "A pasta '$path' contem subpastas com acesso restrito."], 403);
    }
    $res = call_qnap_bridge('properties', ['path' => $path], 25);
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

// ==================== GERENCIAMENTO DO QNAP (ADMIN) ====================
if ($route === 'qnap_status') {
    require_permission($currentUser, 'manage_qnap');
    $res = call_qnap_bridge('qnap_status', [], 18);
    if (!empty($res['ok'])) {
        $state = read_json_file(STATE_FILE, []);
        $state['qnap_status'] = $res['status'] ?? $res;
        write_json_file(STATE_FILE, $state);
        $res['bridge_online'] = true;
        json_out($res);
    }
    $state = read_json_file(STATE_FILE, []);
    if (!empty($state['qnap_status'])) {
        json_out([
            'ok' => true,
            'status' => $state['qnap_status'],
            'bridge_online' => is_bridge_online(),
            'cached' => true,
            'warning' => $res['error'] ?? null
        ]);
    }
    json_out($res, 502);
}

if ($route === 'shares') {
    if ($method === 'GET') {
        if (!user_has_permission($currentUser, 'read') && !is_path_allowed($currentUser, '/', 'list')) {
            json_out(['ok' => false, 'error' => 'Permissao insuficiente.'], 403);
        }
        $res = call_qnap_bridge('list_shares', [], 18);
        $tok = $auth['token'] ?? '';
        $filterSharesFn = function($shares) use ($currentUser, $tok) {
            $out = [];
            foreach ($shares as $s) {
                $sn = (string)($s['name'] ?? '');
                $pf = slx_find_private_folder_by_share($sn);
                if ($pf !== null) {
                    if (($currentUser['id'] ?? '') !== ($pf['owner_user_id'] ?? '')) continue;
                    $s['is_private'] = true;
                    $s['private_id'] = (string)($pf['id'] ?? '');
                    $s['private_locked'] = !slx_is_private_folder_unlocked($tok, $pf['id'] ?? '');
                    $out[] = $s;
                    continue;
                }
                if (($currentUser['role'] ?? '') === 'admin' || is_master_admin_user($currentUser) || is_path_allowed($currentUser, '/' . $sn, 'list')) {
                    $out[] = $s;
                }
            }
            return $out;
        };
        if (!empty($res['ok'])) {
            $shares = $filterSharesFn($res['shares'] ?? []);
            json_out(['ok' => true, 'shares' => $shares]);
        }
        $state = read_json_file(STATE_FILE, []);
        if (!empty($state['shares'])) {
            $shares = $filterSharesFn($state['shares']);
            json_out(['ok' => true, 'shares' => $shares, 'cached' => true]);
        }
        json_out($res, 502);
    }
    if ($method === 'POST') {
        $body = get_json_body();
        if (($body['op'] ?? '') === 'set_access') {
            if (!user_has_permission($currentUser, 'manage_shares') && !user_has_permission($currentUser, 'manage_users')) {
                json_out(['ok' => false, 'error' => 'Permissao insuficiente para controlar acesso as pastas.'], 403);
            }
            $name = trim((string)($body['name'] ?? ''));
            if (!$name) {
                json_out(['ok' => false, 'error' => 'Informe o nome da pasta compartilhada.'], 400);
            }

            $qnapAccess = is_array($body['qnap_access'] ?? null) ? $body['qnap_access'] : [];
            $users = init_users_if_empty();
            $hasUnified = isset($body['user_access']) && is_array($body['user_access']);
            $allShareNames = is_array($body['all_shares'] ?? null) ? $body['all_shares'] : [];

            if ($hasUnified) {
                foreach ($users as &$u) {
                    if (($u['role'] ?? '') === 'admin' || is_master_admin_user($u)) continue;
                    $uid = $u['id'];
                    if (!array_key_exists($uid, $body['user_access'])) continue;
                    $mode = strtolower(trim((string)$body['user_access'][$uid]));
                    if (!in_array($mode, ['rw', 'ro', 'none'], true)) $mode = 'none';

                    $curShares = is_array($u['allowed_shares'] ?? null) ? $u['allowed_shares'] : [];
                    if (in_array('*', $curShares, true)) {
                        if ($mode === 'none') {
                            $curShares = array_values(array_filter($allShareNames, fn($sn) => $sn !== $name));
                        }
                    } else {
                        $curShares = array_values(array_filter($curShares, fn($sn) => $sn !== $name));
                        if ($mode === 'rw' || $mode === 'ro') {
                            $curShares[] = $name;
                        }
                    }
                    $u['allowed_shares'] = array_values(array_unique($curShares));

                    $pa = normalize_user_path_access($u['path_access'] ?? []);
                    if ($mode === 'rw' || $mode === 'ro') {
                        $pa['/' . $name] = $mode;
                    } else {
                        unset($pa['/' . $name]);
                    }
                    $u['path_access'] = $pa;
                    $u['updated_at'] = date('c');

                    if (!empty($u['nas_username'])) {
                        $qnapAccess[$u['nas_username']] = $mode;
                    }
                }
                unset($u);
            }

            $qnapRes = call_qnap_bridge('set_share_access', [
                'name' => $name,
                'comment' => $body['comment'] ?? null,
                'qnap_access' => $qnapAccess,
                'everyone_access' => $body['everyone_access'] ?? null
            ], 25);

            if (!empty($qnapRes['ok'])) {
                if ($hasUnified) {
                    write_json_file(USERS_FILE, $users);
                } elseif (isset($body['portal_users']) && is_array($body['portal_users'])) {
                    foreach ($users as &$u) {
                        if (($u['role'] ?? '') === 'admin' || is_master_admin_user($u)) continue;
                        $uid = $u['id'];
                        if (!array_key_exists($uid, $body['portal_users'])) continue;
                        $allow = (bool)$body['portal_users'][$uid];
                        $curShares = $u['allowed_shares'] ?? [];
                        if (in_array('*', $curShares, true)) {
                            if ($allow) continue;
                            $curShares = array_values(array_filter($allShareNames, fn($sn) => $sn !== $name));
                        } else {
                            $curShares = array_values(array_filter($curShares, fn($sn) => $sn !== $name));
                            if ($allow) $curShares[] = $name;
                        }
                        $u['allowed_shares'] = array_values(array_unique($curShares));
                        $u['updated_at'] = date('c');
                    }
                    unset($u);
                    write_json_file(USERS_FILE, $users);
                }
            }
            json_out($qnapRes, !empty($qnapRes['ok']) ? 200 : 400);
        }

        require_permission($currentUser, 'manage_shares');
        $name = trim((string)($body['name'] ?? ''));
        $comment = trim((string)($body['comment'] ?? 'Pasta criada pelo ServLynx'));
        if (!$name || !preg_match('/^[a-zA-Z0-9_\-\s]{2,40}$/', $name)) {
            json_out(['ok' => false, 'error' => 'Use apenas letras, numeros, espacos, - ou _ (2 a 40 caracteres).'], 400);
        }
        $res = call_qnap_bridge('create_share', ['name' => $name, 'comment' => $comment], 25);
        json_out($res, !empty($res['ok']) ? 200 : 400);
    }
    if ($method === 'DELETE') {
        require_permission($currentUser, 'manage_shares');
        $body = get_json_body();
        $name = trim((string)($body['name'] ?? ($_GET['name'] ?? '')));
        $deleteData = !empty($body['delete_data']);
        if (!$name) json_out(['ok' => false, 'error' => 'Informe o nome do compartilhamento.'], 400);
        $res = call_qnap_bridge('delete_share', ['name' => $name, 'delete_data' => $deleteData], 25);
        json_out($res, !empty($res['ok']) ? 200 : 400);
    }
}

function ensure_qnap_subdir_exists(string $normPath): array {
    $norm = normalize_rel_path($normPath);
    $segs = array_values(array_filter(explode('/', ltrim($norm, '/')), fn($s) => $s !== ''));
    if (count($segs) < 2) {
        return ['ok' => false, 'error' => 'Informe um subdiretorio dentro de uma pasta compartilhada.'];
    }
    $curr = '/' . $segs[0];
    for ($i = 1; $i < count($segs); $i++) {
        $seg = $segs[$i];
        if (preg_match('/[\/\\\\:*?"<>|]/', $seg)) {
            return ['ok' => false, 'error' => 'Nome de subdiretorio invalido: ' . $seg];
        }
        $res = call_qnap_bridge('mkdir', [
            'path' => $curr,
            'name' => $seg,
            'register_share' => false
        ], 18);
        if (empty($res['ok'])) {
            $err = (string)($res['error'] ?? '');
            if (stripos($err, 'existe') === false) {
                return ['ok' => false, 'error' => $err ?: ('Falha ao criar subdiretorio: ' . $curr . '/' . $seg)];
            }
        }
        invalidate_dir_cache($curr);
        $curr .= '/' . $seg;
    }
    invalidate_dir_cache($curr);
    return ['ok' => true, 'path' => $norm];
}

if ($route === 'subdir_access') {
    if (!user_has_permission($currentUser, 'manage_shares') && !user_has_permission($currentUser, 'manage_users')) {
        json_out(['ok' => false, 'error' => 'Permissao insuficiente.'], 403);
    }
    $users = init_users_if_empty();

    if ($method === 'GET') {
        $subdirsMap = [];
        foreach ($users as $u) {
            if (($u['role'] ?? '') === 'admin' || is_master_admin_user($u)) continue;
            $pa = normalize_user_path_access($u['path_access'] ?? []);
            foreach ($pa as $p => $mode) {
                if (!isset($subdirsMap[$p])) {
                    $segs = array_values(array_filter(explode('/', ltrim($p, '/')), fn($s) => $s !== ''));
                    $subdirsMap[$p] = [
                        'path' => $p,
                        'name' => basename($p),
                        'parent_share' => $segs[0] ?? '',
                        'users' => []
                    ];
                }
                $subdirsMap[$p]['users'][] = [
                    'id' => $u['id'],
                    'name' => $u['name'] ?? '',
                    'email' => $u['email'] ?? '',
                    'nas_username' => $u['nas_username'] ?? '',
                    'mode' => $mode
                ];
            }
        }
        ksort($subdirsMap);

        $qPath = null;
        $matrix = null;
        if (!empty($_GET['path'])) {
            $qPath = normalize_rel_path($_GET['path']);
            $matrix = [];
            foreach ($users as $u) {
                $isAdm = (($u['role'] ?? '') === 'admin' || is_master_admin_user($u));
                $pa = normalize_user_path_access($u['path_access'] ?? []);
                $matrix[] = [
                    'id' => $u['id'],
                    'name' => $u['name'] ?? '',
                    'email' => $u['email'] ?? '',
                    'role' => $u['role'] ?? 'user',
                    'nas_username' => $u['nas_username'] ?? '',
                    'is_admin' => $isAdm,
                    'explicit_mode' => $isAdm ? 'rw' : ($pa[$qPath] ?? 'inherit'),
                    'inherited_mode' => get_inherited_path_mode($u, $qPath),
                    'effective_mode' => get_effective_path_mode($u, $qPath)
                ];
            }
        }

        json_out([
            'ok' => true,
            'subdirs' => array_values($subdirsMap),
            'path' => $qPath,
            'users_matrix' => $matrix
        ]);
    }

    if ($method === 'POST') {
        $body = get_json_body();
        $normPath = normalize_rel_path($body['path'] ?? '');
        $segs = array_values(array_filter(explode('/', ltrim($normPath, '/')), fn($s) => $s !== ''));
        if (count($segs) < 2) {
            json_out(['ok' => false, 'error' => 'Selecione ou informe um subdiretorio dentro de uma pasta raiz (ex: /Public/Projetos).'], 400);
        }
        if (!empty($body['create_if_missing'])) {
            $mk = ensure_qnap_subdir_exists($normPath);
            if (empty($mk['ok'])) {
                json_out(['ok' => false, 'error' => $mk['error'] ?? 'Falha ao criar subdiretorio no QNAP.'], 400);
            }
        }

        $portalAccess = is_array($body['portal_access'] ?? null) ? $body['portal_access'] : [];
        foreach ($users as &$u) {
            if (($u['role'] ?? '') === 'admin' || is_master_admin_user($u)) continue;
            $uid = $u['id'] ?? '';
            if ($uid === '' || !array_key_exists($uid, $portalAccess)) continue;
            $m = strtolower(trim((string)$portalAccess[$uid]));
            $pa = normalize_user_path_access($u['path_access'] ?? []);
            if (in_array($m, ['rw', 'ro', 'none'], true)) {
                $pa[$normPath] = $m;
            } else {
                unset($pa[$normPath]);
            }
            $u['path_access'] = $pa;
            $u['updated_at'] = date('c');
        }
        unset($u);
        write_json_file(USERS_FILE, $users);

        json_out([
            'ok' => true,
            'path' => $normPath,
            'users' => array_map('sanitize_user_public', $users)
        ]);
    }

    if ($method === 'DELETE') {
        $body = get_json_body();
        $normPath = normalize_rel_path($body['path'] ?? ($_GET['path'] ?? ''));
        if ($normPath !== '/') {
            foreach ($users as &$u) {
                $pa = normalize_user_path_access($u['path_access'] ?? []);
                if (isset($pa[$normPath])) {
                    unset($pa[$normPath]);
                    $u['path_access'] = $pa;
                    $u['updated_at'] = date('c');
                }
            }
            unset($u);
            write_json_file(USERS_FILE, $users);
        }
        json_out(['ok' => true, 'path' => $normPath]);
    }
}

if ($route === 'qnap_action' && $method === 'POST') {
    require_permission($currentUser, 'manage_qnap');
    $body = get_json_body();
    $actionName = (string)($body['action'] ?? '');
    $res = call_qnap_bridge('qnap_action', ['action' => $actionName, 'params' => $body['params'] ?? []], 25);
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

// ==================== GERENCIAMENTO DE USUARIOS ====================
function derive_qnap_username(string $explicitNas, string $email, string $name, bool $isMaster = false): string {
    $raw = trim($explicitNas);
    if ($raw === '') {
        if ($isMaster) {
            return 'Lynx';
        }
        $raw = str_contains($email, '@') ? explode('@', $email)[0] : ($email !== '' ? $email : $name);
    }
    if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $raw);
        if ($ascii !== false) $raw = $ascii;
    }
    $raw = preg_replace('/[.\-\s]+/', '_', $raw);
    $clean = preg_replace('/[^a-zA-Z0-9_]/', '', $raw);
    $clean = trim($clean, '_');
    if ($clean !== '' && ctype_digit($clean[0])) {
        $clean = 'u_' . $clean;
    }
    $clean = substr($clean, 0, 28);
    if (in_array(strtolower($clean), ['admin', 'root', 'guest', 'httpdusr'], true)) {
        $clean = 'usr_' . strtolower($clean);
    }
    return $clean;
}

function build_auto_qnap_share_root_modes(array $userRecord): array {
    $sharesRes = call_qnap_bridge('list_shares', [], 12);
    $sharesList = !empty($sharesRes['ok']) ? ($sharesRes['shares'] ?? []) : (read_json_file(STATE_FILE, [])['shares'] ?? []);
    if (!is_array($sharesList) || count($sharesList) === 0) {
        return [];
    }
    $isAdmin = (($userRecord['role'] ?? 'user') === 'admin');
    $allowedShares = is_array($userRecord['allowed_shares'] ?? null) ? $userRecord['allowed_shares'] : [];
    $allAllowed = $isAdmin || in_array('*', $allowedShares, true);
    $pa = normalize_user_path_access($userRecord['path_access'] ?? []);
    $perms = is_array($userRecord['permissions'] ?? null) ? $userRecord['permissions'] : [];
    $canWrite = $isAdmin || !empty($perms['write']);
    $canRead = $isAdmin || !empty($perms['read']) || $canWrite;

    $map = [];
    foreach ($sharesList as $sh) {
        $shName = trim((string)($sh['name'] ?? ''));
        if ($shName === '') continue;
        $pf = slx_find_private_folder_by_share($shName);
        if ($pf !== null) {
            if (($userRecord['id'] ?? '') === ($pf['owner_user_id'] ?? '')) {
                $map[$shName] = 'rw';
            }
            continue;
        }
        $rootKey = '/' . $shName;
        if (isset($pa[$rootKey])) {
            $rootMode = $pa[$rootKey];
        } elseif ($allAllowed || in_array($shName, $allowedShares, true)) {
            $rootMode = $canWrite ? 'rw' : ($canRead ? 'ro' : 'none');
        } else {
            $rootMode = 'none';
        }
        if ($rootMode === 'none') {
            $prefix = $rootKey . '/';
            foreach ($pa as $rp => $rm) {
                if (strpos($rp, $prefix) === 0 && ($rm === 'rw' || $rm === 'ro')) {
                    $rootMode = 'traverse';
                    break;
                }
            }
        }
        $map[$shName] = $rootMode;
    }
    return $map;
}

function build_auto_qnap_share_access(array $userRecord): array {
    $sharesRes = call_qnap_bridge('list_shares', [], 12);
    $sharesList = !empty($sharesRes['ok']) ? ($sharesRes['shares'] ?? []) : (read_json_file(STATE_FILE, [])['shares'] ?? []);
    if (!is_array($sharesList) || count($sharesList) === 0) {
        return [];
    }
    $isAdmin = (($userRecord['role'] ?? 'user') === 'admin');
    $allowedShares = is_array($userRecord['allowed_shares'] ?? null) ? $userRecord['allowed_shares'] : [];
    $allAllowed = $isAdmin || in_array('*', $allowedShares, true);
    $pa = normalize_user_path_access($userRecord['path_access'] ?? []);
    $perms = is_array($userRecord['permissions'] ?? null) ? $userRecord['permissions'] : [];
    $canWrite = $isAdmin || !empty($perms['write']);
    $canRead = $isAdmin || !empty($perms['read']) || $canWrite;

    $map = [];
    foreach ($sharesList as $sh) {
        $shName = trim((string)($sh['name'] ?? ''));
        if ($shName === '') continue;
        $pf = slx_find_private_folder_by_share($shName);
        if ($pf !== null) {
            if (($userRecord['id'] ?? '') === ($pf['owner_user_id'] ?? '')) {
                $map[$shName] = 'rw';
            }
            continue;
        }
        $rootKey = '/' . $shName;
        if (isset($pa[$rootKey])) {
            $mode = $pa[$rootKey];
        } elseif ($allAllowed || in_array($shName, $allowedShares, true)) {
            $mode = $canWrite ? 'rw' : ($canRead ? 'ro' : 'none');
        } else {
            $mode = 'none';
        }
        // Eleva nivel do share no smb.conf se alguma subpasta permitir rw/ro;
        // o bloqueio/leitura da raiz e das demais subpastas fica nas ACLs POSIX (setfacl).
        $prefix = $rootKey . '/';
        foreach ($pa as $rp => $rm) {
            if (strpos($rp, $prefix) === 0) {
                if ($rm === 'rw') {
                    $mode = 'rw';
                    break;
                }
                if ($rm === 'ro' && $mode === 'none') {
                    $mode = 'ro';
                }
            }
        }
        $map[$shName] = $mode;
    }
    return $map;
}

if ($route === 'users') {
    require_permission($currentUser, 'manage_users');
    $users = init_users_if_empty();

    if ($method === 'GET') {
        $list = array_map(fn($u) => sanitize_user_public($u, true), $users);
        $qnapUsersRes = call_qnap_bridge('list_qnap_users', [], 14);
        $sharesRes = call_qnap_bridge('list_shares', [], 14);
        $sharesList = !empty($sharesRes['ok']) ? ($sharesRes['shares'] ?? []) : (read_json_file(STATE_FILE, [])['shares'] ?? []);
        json_out([
            'ok' => true,
            'users' => $list,
            'qnap_users' => !empty($qnapUsersRes['ok']) ? ($qnapUsersRes['users'] ?? []) : [],
            'shares' => $sharesList
        ]);
    }

    if ($method === 'POST') {
        $body = get_json_body();
        $name = trim((string)($body['name'] ?? ''));
        $email = trim((string)($body['email'] ?? ($body['username'] ?? '')));
        $password = (string)($body['password'] ?? '');
        $phone = trim((string)($body['phone'] ?? ''));
        $notifyEmail = trim((string)($body['notify_email'] ?? ''));
        $role = (($body['role'] ?? 'user') === 'admin') ? 'admin' : 'user';
        $allowedShares = (isset($body['allowed_shares']) && is_array($body['allowed_shares'])) ? $body['allowed_shares'] : [];
        $perms = $body['permissions'] ?? [
            'read' => true,
            'write' => true,
            'delete' => ($role === 'admin'),
            'manage_users' => ($role === 'admin'),
            'manage_shares' => ($role === 'admin'),
            'manage_qnap' => ($role === 'admin')
        ];
        if ($role === 'admin') {
            $allowedShares = ['*'];
            $perms = full_admin_permissions();
        }
        if (!$name || !$email || strlen($password) < 8) {
            json_out(['ok' => false, 'error' => 'Preencha nome, usuario/e-mail e senha (min. 8 caracteres).'], 400);
        }
        if ($notifyEmail !== '' && !filter_var($notifyEmail, FILTER_VALIDATE_EMAIL)) {
            json_out(['ok' => false, 'error' => 'Informe um e-mail de notificacao valido.'], 400);
        }
        if (get_user_contact_email(['email' => $email, 'notify_email' => $notifyEmail]) === '') {
            json_out(['ok' => false, 'error' => 'Informe um e-mail valido (no campo Login/E-mail ou E-mail de Notificacao) para recuperacao de senha.'], 400);
        }
        foreach ($users as $u) {
            if (strcasecmp($u['email'] ?? '', $email) === 0 || strcasecmp($u['username'] ?? '', $email) === 0) {
                json_out(['ok' => false, 'error' => 'Ja existe um usuario com este e-mail/login.'], 409);
            }
        }
        $syncToQnap = array_key_exists('sync_to_qnap', $body) ? (bool)$body['sync_to_qnap'] : true;
        $nasUsername = derive_qnap_username((string)($body['nas_username'] ?? ''), $email, $name, false);

        $newUser = [
            'id' => 'usr_' . bin2hex(random_bytes(6)),
            'name' => $name,
            'email' => $email,
            'username' => $email,
            'phone' => $phone,
            'notify_email' => $notifyEmail,
            'password_hash' => hash_password_portable($password),
            'password_enc' => encrypt_password_reversible($password),
            'role' => $role,
            'active' => true,
            'allowed_shares' => is_array($allowedShares) ? $allowedShares : ['*'],
            'path_access' => ($role === 'admin') ? [] : normalize_user_path_access($body['path_access'] ?? []),
            'permissions' => $perms,
            'nas_username' => $nasUsername,
            'dav_key' => 'slxdav_' . bin2hex(random_bytes(12)),
            'created_at' => date('c')
        ];

        $qnapSyncResult = null;
        $qnapAccessResult = null;
        if ($syncToQnap && $nasUsername !== '') {
            $qnapSyncResult = call_qnap_bridge('create_qnap_user', [
                'username' => $nasUsername,
                'password' => $password,
                'is_admin' => ($role === 'admin')
            ], 20);

            $shareAccessMap = (is_array($body['qnap_share_access'] ?? null) && count($body['qnap_share_access']) > 0)
                ? $body['qnap_share_access']
                : build_auto_qnap_share_access($newUser);
            if (!empty($qnapSyncResult['ok']) && count($shareAccessMap) > 0) {
                $qnapAccessResult = call_qnap_bridge('set_qnap_user_access', [
                    'username' => $nasUsername,
                    'share_access' => $shareAccessMap,
                    'share_root_modes' => build_auto_qnap_share_root_modes($newUser),
                    'path_access' => $newUser['path_access'] ?? [],
                    'is_admin' => ($role === 'admin')
                ], 45);
            }
        }

        $users[] = $newUser;
        write_json_file(USERS_FILE, $users);

        $notifyResult = null;
        if (!empty($body['send_email']) || !empty($body['send_whatsapp'])) {
            $msgs = build_user_credentials_messages($newUser, $password, (string)($body['custom_note'] ?? ''));
            $notifyResult = [];
            if (!empty($body['send_email'])) {
                $eTo = get_user_contact_email($newUser);
                $notifyResult['email'] = $eTo !== ''
                    ? send_servlynx_email($eTo, $msgs['subject'], $msgs['html'])
                    : ['ok' => false, 'error' => 'E-mail de contato nao informado.'];
            }
            if (!empty($body['send_whatsapp'])) {
                $notifyResult['whatsapp'] = !empty($newUser['phone'])
                    ? send_servlynx_whatsapp($newUser['phone'], $msgs['whatsapp'])
                    : ['ok' => false, 'error' => 'WhatsApp nao informado.'];
            }
        }

        json_out([
            'ok' => true,
            'user' => sanitize_user_public($newUser, true),
            'qnap_sync' => $qnapSyncResult,
            'qnap_access_sync' => $qnapAccessResult,
            'notify_result' => $notifyResult
        ]);
    }

    if ($method === 'PUT') {
        $body = get_json_body();
        $id = (string)($body['id'] ?? '');
        if (!$id) json_out(['ok' => false, 'error' => 'ID do usuario obrigatorio.'], 400);
        $updated = null;
        if (!empty($body['password']) && strlen((string)$body['password']) < 8) {
            json_out(['ok' => false, 'error' => 'A nova senha deve ter no minimo 8 caracteres.'], 400);
        }
        $passwordChanged = false;
        $deactivated = false;
        foreach ($users as &$u) {
            if ($u['id'] === $id) {
                $isMaster = is_master_admin_user($u);
                if (isset($body['name']) && trim($body['name']) !== '') $u['name'] = trim($body['name']);
                if (isset($body['email']) && trim($body['email']) !== '') {
                    $u['email'] = trim($body['email']);
                    $u['username'] = trim($body['email']);
                }
                if (array_key_exists('phone', $body)) {
                    $u['phone'] = trim((string)$body['phone']);
                }
                if (array_key_exists('notify_email', $body)) {
                    $u['notify_email'] = trim((string)$body['notify_email']);
                }
                if (!empty($body['password'])) {
                    $u['password_hash'] = hash_password_portable((string)$body['password']);
                    $u['password_enc'] = encrypt_password_reversible((string)$body['password']);
                    $passwordChanged = true;
                }
                if (isset($body['role'])) {
                    $u['role'] = ($isMaster || $body['role'] === 'admin') ? 'admin' : 'user';
                }
                if (isset($body['active'])) {
                    $newActive = $isMaster ? true : (bool)$body['active'];
                    if (!$newActive && !empty($u['active'])) {
                        $deactivated = true;
                    }
                    $u['active'] = $newActive;
                }
                if (isset($body['allowed_shares']) && is_array($body['allowed_shares'])) {
                    $u['allowed_shares'] = ($u['role'] === 'admin' || $isMaster) ? ['*'] : $body['allowed_shares'];
                }
                if (isset($body['path_access']) && is_array($body['path_access'])) {
                    $u['path_access'] = ($u['role'] === 'admin' || $isMaster) ? [] : normalize_user_path_access($body['path_access']);
                }
                if (isset($body['permissions']) && is_array($body['permissions'])) {
                    $u['permissions'] = ($u['role'] === 'admin' || $isMaster) ? full_admin_permissions() : $body['permissions'];
                }
                if ($u['role'] === 'admin' || $isMaster) {
                    $u['role'] = 'admin';
                    $u['active'] = true;
                    $u['allowed_shares'] = ['*'];
                    $u['path_access'] = [];
                    $u['permissions'] = full_admin_permissions();
                }
                $explicitNas = isset($body['nas_username']) ? (string)$body['nas_username'] : (string)($u['nas_username'] ?? '');
                $u['nas_username'] = derive_qnap_username($explicitNas, (string)($u['email'] ?? ''), (string)($u['name'] ?? ''), $isMaster);
                $u['updated_at'] = date('c');
                $updated = $u;
                break;
            }
        }
        unset($u);
        if (!$updated) json_out(['ok' => false, 'error' => 'Usuario nao encontrado.'], 404);
        write_json_file(USERS_FILE, $users);
        if ($passwordChanged || $deactivated) {
            $keepTok = (!$deactivated && $id === ($currentUser['id'] ?? '')) ? ($auth['token'] ?? '') : '';
            revoke_user_sessions($id, $keepTok);
            ensure_user_dav_key($id, true);
        }

        $nasU = $updated['nas_username'] ?? '';
        $qnapSyncResult = null;
        $qnapAccessResult = null;
        $syncOnUpdate = array_key_exists('sync_to_qnap', $body) ? (bool)$body['sync_to_qnap'] : true;
        if ($syncOnUpdate && $nasU !== '') {
            $newPass = (string)($body['password'] ?? '');
            $qnapSyncResult = call_qnap_bridge('create_qnap_user', [
                'username' => $nasU,
                'password' => $newPass,
                'is_admin' => ($updated['role'] === 'admin'),
                'ensure_only' => ($newPass === '')
            ], 20);

            $shareAccessMap = (is_array($body['qnap_share_access'] ?? null) && count($body['qnap_share_access']) > 0)
                ? $body['qnap_share_access']
                : build_auto_qnap_share_access($updated);
            if (!empty($qnapSyncResult['ok']) && count($shareAccessMap) > 0) {
                $qnapAccessResult = call_qnap_bridge('set_qnap_user_access', [
                    'username' => $nasU,
                    'share_access' => $shareAccessMap,
                    'share_root_modes' => build_auto_qnap_share_root_modes($updated),
                    'path_access' => $updated['path_access'] ?? [],
                    'is_admin' => ($updated['role'] === 'admin')
                ], 45);
            }
        }
        json_out([
            'ok' => true,
            'user' => sanitize_user_public($updated, true),
            'qnap_sync' => $qnapSyncResult,
            'qnap_access_sync' => $qnapAccessResult
        ]);
    }

    if ($method === 'DELETE') {
        $body = get_json_body();
        $id = (string)($body['id'] ?? ($_GET['id'] ?? ''));
        if (!$id) json_out(['ok' => false, 'error' => 'ID do usuario obrigatorio.'], 400);
        if ($id === $currentUser['id']) {
            json_out(['ok' => false, 'error' => 'Voce nao pode excluir sua propria conta ativa.'], 400);
        }
        $filtered = [];
        $deletedUser = null;
        foreach ($users as $u) {
            if ($u['id'] === $id) {
                if (is_master_admin_user($u)) {
                    json_out(['ok' => false, 'error' => 'Nao e possivel excluir o administrador principal do sistema.'], 403);
                }
                $deletedUser = $u;
            } else {
                $filtered[] = $u;
            }
        }
        if (!$deletedUser) json_out(['ok' => false, 'error' => 'Usuario nao encontrado.'], 404);
        write_json_file(USERS_FILE, $filtered);
        revoke_user_sessions($id);
        if (!empty($body['delete_qnap_user']) && !empty($deletedUser['nas_username'])) {
            call_qnap_bridge('delete_qnap_user', ['username' => $deletedUser['nas_username']], 15);
        }
        json_out(['ok' => true]);
    }
}

// Acoes extras no usuario nativo do QNAP (criar/remover/trocar senha/controlar acesso do QNAP diretamente)
if ($route === 'qnap_user' && $method === 'POST') {
    require_permission($currentUser, 'manage_users');
    $body = get_json_body();
    $op = $body['op'] ?? 'create';
    if ($op === 'create') {
        $uname = trim((string)($body['username'] ?? ''));
        $res = call_qnap_bridge('create_qnap_user', [
            'username' => $uname,
            'password' => (string)($body['password'] ?? ''),
            'is_admin' => !empty($body['is_admin'])
        ], 20);
        if (!empty($res['ok']) && is_array($body['share_access'] ?? null) && count($body['share_access']) > 0) {
            call_qnap_bridge('set_qnap_user_access', [
                'username' => $res['username'] ?? $uname,
                'share_access' => $body['share_access'],
                'is_admin' => !empty($body['is_admin'])
            ], 20);
        }
        json_out($res, !empty($res['ok']) ? 200 : 400);
    } elseif ($op === 'password') {
        $res = call_qnap_bridge('change_qnap_password', [
            'username' => trim((string)($body['username'] ?? '')),
            'password' => (string)($body['password'] ?? '')
        ], 20);
        json_out($res, !empty($res['ok']) ? 200 : 400);
    } elseif ($op === 'set_access') {
        $uname = trim((string)($body['username'] ?? ''));
        $shareAccess = is_array($body['share_access'] ?? null) ? $body['share_access'] : [];
        $res = call_qnap_bridge('set_qnap_user_access', [
            'username' => $uname,
            'share_access' => $shareAccess,
            'is_admin' => array_key_exists('is_admin', $body) ? (bool)$body['is_admin'] : null
        ], 25);
        if (!empty($res['ok']) && $uname !== '' && count($shareAccess) > 0) {
            $users = init_users_if_empty();
            $changed = false;
            foreach ($users as &$u) {
                if (($u['role'] ?? '') === 'admin' || is_master_admin_user($u)) continue;
                if (strcasecmp((string)($u['nas_username'] ?? ''), $uname) !== 0) continue;
                $curShares = is_array($u['allowed_shares'] ?? null) ? $u['allowed_shares'] : [];
                if (in_array('*', $curShares, true)) {
                    $curShares = array_keys($shareAccess);
                }
                $pa = normalize_user_path_access($u['path_access'] ?? []);
                foreach ($shareAccess as $shName => $rawMode) {
                    $m = strtolower(trim((string)$rawMode));
                    $curShares = array_values(array_filter($curShares, fn($sn) => $sn !== $shName));
                    if ($m === 'rw' || $m === 'ro') {
                        $curShares[] = $shName;
                        $pa['/' . $shName] = $m;
                    } else {
                        unset($pa['/' . $shName]);
                    }
                }
                $u['allowed_shares'] = array_values(array_unique($curShares));
                $u['path_access'] = $pa;
                $u['updated_at'] = date('c');
                $changed = true;
            }
            unset($u);
            if ($changed) {
                write_json_file(USERS_FILE, $users);
            }
        }
        json_out($res, !empty($res['ok']) ? 200 : 400);
    } elseif ($op === 'delete') {
        $res = call_qnap_bridge('delete_qnap_user', [
            'username' => trim((string)($body['username'] ?? ''))
        ], 20);
        json_out($res, !empty($res['ok']) ? 200 : 400);
    }
}

if ($route === 'send_user_credentials' && $method === 'POST') {
    require_permission($currentUser, 'manage_users');
    $body = get_json_body();
    $userId = trim((string)($body['user_id'] ?? ''));
    $sendEmail = !empty($body['send_email']);
    $sendWa = !empty($body['send_whatsapp']);
    $emailTo = trim((string)($body['email_to'] ?? ''));
    $waTo = trim((string)($body['whatsapp_to'] ?? ''));
    $passOverride = (string)($body['password_override'] ?? '');
    $customNote = (string)($body['custom_note'] ?? '');

    if (!$userId) {
        json_out(['ok' => false, 'error' => 'Usuario nao informado.'], 400);
    }
    if (!$sendEmail && !$sendWa) {
        json_out(['ok' => false, 'error' => 'Selecione ao menos um canal (E-mail ou WhatsApp).'], 400);
    }

    $users = init_users_if_empty();
    $targetUser = null;
    foreach ($users as &$u) {
        if ($u['id'] === $userId) {
            if ($waTo !== '') {
                $u['phone'] = $waTo;
            }
            if ($emailTo !== '' && filter_var($emailTo, FILTER_VALIDATE_EMAIL)) {
                $u['notify_email'] = $emailTo;
            }
            if ($passOverride !== '') {
                if (strlen($passOverride) < 4) {
                    json_out(['ok' => false, 'error' => 'A senha deve ter no minimo 4 caracteres.'], 400);
                }
                $u['password_hash'] = hash_password_portable($passOverride);
                $u['password_enc'] = encrypt_password_reversible($passOverride);
            }
            $u['updated_at'] = date('c');
            $targetUser = $u;
            break;
        }
    }
    unset($u);

    if (!$targetUser) {
        json_out(['ok' => false, 'error' => 'Usuario nao encontrado.'], 404);
    }

    $plainPass = $passOverride !== '' ? $passOverride : decrypt_password_reversible($targetUser['password_enc'] ?? '');
    if ($plainPass === '') {
        json_out([
            'ok' => false,
            'need_password' => true,
            'error' => 'Informe ou gere a senha do usuario no campo de senha para sincronizar e enviar os dados de acesso.'
        ], 400);
    }

    write_json_file(USERS_FILE, $users);

    if ($passOverride !== '' && !empty($targetUser['nas_username'])) {
        call_qnap_bridge('change_qnap_password', [
            'username' => $targetUser['nas_username'],
            'password' => $passOverride
        ], 15);
    }

    $msgs = build_user_credentials_messages($targetUser, $plainPass, $customNote);
    $emailRes = null;
    $waRes = null;
    if ($sendEmail) {
        $destEmail = $emailTo ?: get_user_contact_email($targetUser);
        $emailRes = send_servlynx_email($destEmail, $msgs['subject'], $msgs['html']);
    }
    if ($sendWa) {
        $destPhone = $waTo ?: ($targetUser['phone'] ?? '');
        $waRes = send_servlynx_whatsapp($destPhone, $msgs['whatsapp']);
    }

    $anyOk = ($sendEmail && !empty($emailRes['ok'])) || ($sendWa && !empty($waRes['ok']));
    if (!$anyOk) {
        $errs = [];
        if ($sendEmail) $errs[] = 'E-mail: ' . ($emailRes['error'] ?? 'falha');
        if ($sendWa) $errs[] = 'WhatsApp: ' . ($waRes['error'] ?? 'falha');
        json_out([
            'ok' => false,
            'error' => implode(' | ', $errs),
            'email_result' => $emailRes,
            'whatsapp_result' => $waRes
        ], 502);
    }

    json_out([
        'ok' => true,
        'email_result' => $emailRes,
        'whatsapp_result' => $waRes,
        'user' => sanitize_user_public($targetUser, true)
    ]);
}

if ($route === 'notify_config') {
    require_permission($currentUser, 'manage_users');
    if ($method === 'GET') {
        json_out(['ok' => true, 'config' => get_notify_config()]);
    }
    if ($method === 'POST') {
        $body = get_json_body();
        $op = (string)($body['op'] ?? 'save');
        $cur = get_notify_config();
        $allowedKeys = [
            'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass', 'smtp_from_name',
            'evolution_url', 'evolution_instance', 'evolution_apikey', 'evolution_webhook', 'support_whatsapp'
        ];
        foreach ($allowedKeys as $k) {
            if (array_key_exists($k, $body)) {
                $cur[$k] = ($k === 'smtp_port') ? (int)$body[$k] : trim((string)$body[$k]);
            }
        }
        write_json_file(NOTIFY_CONFIG_FILE, $cur);

        if ($op === 'test_email') {
            $to = trim((string)($body['test_to'] ?? ($cur['smtp_user'] ?? '')));
            $res = send_servlynx_email(
                $to,
                'Teste SMTP ServLynx — Configuracao Validada',
                '<p>Ola! Este e um e-mail de teste enviado pelo <strong>ServLynx Explorer</strong> via <code>' . htmlspecialchars((string)$cur['smtp_host'], ENT_QUOTES, 'UTF-8') . '</code>.</p>'
            );
            json_out($res, !empty($res['ok']) ? 200 : 502);
        }
        if ($op === 'test_whatsapp') {
            $to = trim((string)($body['test_to'] ?? ($cur['support_whatsapp'] ?? '')));
            $res = send_servlynx_whatsapp(
                $to,
                "✅ *Teste ServLynx Explorer*\nConexao com a Evolution API (*{$cur['evolution_instance']}*) funcionando corretamente!"
            );
            json_out($res, !empty($res['ok']) ? 200 : 502);
        }
        if ($op === 'sync_webhook') {
            $evoUrl = rtrim((string)$cur['evolution_url'], '/');
            $inst = rawurlencode((string)$cur['evolution_instance']);
            $hookUrl = (string)$cur['evolution_webhook'];
            $payload = json_encode([
                'webhook' => [
                    'enabled' => true,
                    'url' => $hookUrl,
                    'webhookByEvents' => false,
                    'webhookBase64' => false,
                    'events' => ['MESSAGES_UPSERT', 'CONNECTION_UPDATE']
                ]
            ], JSON_UNESCAPED_SLASHES);
            $ch = curl_init("{$evoUrl}/webhook/set/{$inst}");
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'apikey: ' . (string)$cur['evolution_apikey']
                ]
            ]);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            json_out([
                'ok' => ($code >= 200 && $code < 300),
                'http_code' => $code,
                'webhook_url' => $hookUrl,
                'response' => json_decode((string)$resp, true)
            ], ($code >= 200 && $code < 300) ? 200 : 502);
        }

        json_out(['ok' => true, 'config' => $cur]);
    }
}

if ($route === 'cad_prewarm') {
    @set_time_limit(180);
    $body = ($method === 'POST') ? get_json_body() : $_GET;
    $path = assert_path_allowed($currentUser, $body['path'] ?? '/', 'read');
    assert_private_folder_unlocked($currentUser, $auth['token'] ?? '', $path);
    $limit = max(1, min(12, (int)($body['limit'] ?? 8)));
    $cadExts = ['sldasm', 'slddrw', 'sldprt', 'easm', 'edrw', 'eprt', 'step', 'stp', 'iges', 'igs', 'dxf', 'dwg'];

    $dirCacheFile = slx_dir_cache_file($path, false);
    $items = null;
    if (file_exists($dirCacheFile)) {
        $cd = read_json_file($dirCacheFile, null);
        if (is_array($cd) && isset($cd['items']) && ($cd['updated_at'] ?? 0) >= time() - 45) {
            $items = $cd['items'];
        }
    }
    if ($items === null) {
        $lres = call_qnap_bridge('list_dir', ['path' => $path, 'show_hidden' => false], 20);
        if (!empty($lres['ok'])) {
            $items = $lres['items'] ?? [];
            write_json_file($dirCacheFile, ['path' => $path, 'items' => $items, 'updated_at' => time()]);
        } elseif (file_exists($dirCacheFile)) {
            $cd = read_json_file($dirCacheFile, null);
            if (is_array($cd) && isset($cd['items'])) $items = $cd['items'];
        }
    }
    if (!is_array($items)) {
        json_out(['ok' => false, 'error' => 'Nao foi possivel listar a pasta CAD no QNAP.'], 502);
    }

    $visible = filter_items_for_user($currentUser, $path, $items);
    $cadItems = [];
    foreach ($visible as $it) {
        if (!empty($it['is_dir'])) continue;
        $name = (string)($it['name'] ?? '');
        if ($name === '' || strpos($name, '~$') === 0) continue;
        $ext = strtolower((string)($it['ext'] ?? pathinfo($name, PATHINFO_EXTENSION)));
        if (!in_array($ext, $cadExts, true)) continue;
        $size = (int)($it['size'] ?? 0);
        if ($size <= 0 || $size > 64 * 1024 * 1024) continue;
        $itemPath = ($path === '/' ? '' : $path) . '/' . $name;
        if (!is_path_allowed($currentUser, $itemPath, 'read')) continue;
        $cadItems[] = [
            'name' => $name,
            'path' => $itemPath,
            'ext' => $ext,
            'size' => $size,
            'mtime' => (int)($it['mtime'] ?? 0)
        ];
    }

    $prioMap = ['sldasm' => 0, 'slddrw' => 1, 'sldprt' => 2];
    usort($cadItems, function ($a, $b) use ($prioMap) {
        $pa = $prioMap[$a['ext']] ?? 5;
        $pb = $prioMap[$b['ext']] ?? 5;
        if ($pa !== $pb) return $pa - $pb;
        return $a['size'] <=> $b['size'];
    });

    $cachedCount = 0;
    $uncached = [];
    foreach ($cadItems as $ci) {
        list($cBin, $cMeta) = inline_cache_paths($ci['path']);
        $fresh = slx_is_inline_cache_fresh($cBin, $cMeta, 21600, $ci['size'], $ci['mtime'] > 0 ? $ci['mtime'] : null);
        if (is_array($fresh)) {
            $cachedCount++;
        } else {
            $uncached[] = $ci;
        }
    }

    $batchReqs = [];
    $batchMeta = [];
    $batchBytes = 0;
    foreach ($uncached as $ci) {
        if (count($batchReqs) >= $limit) break;
        if (count($batchReqs) > 0 && ($batchBytes + $ci['size']) > 40 * 1024 * 1024) break;
        $dlId = 'dl_' . bin2hex(random_bytes(8));
        $idx = count($batchReqs);
        $batchReqs[$idx] = ['action' => 'download_push', 'payload' => ['dl_id' => $dlId, 'path' => $ci['path']]];
        $batchMeta[$idx] = array_merge($ci, ['dl_id' => $dlId]);
        $batchBytes += $ci['size'];
    }

    $fetchedNow = 0;
    $failedNow = 0;
    if (count($batchReqs) > 0) {
        $batchRes = call_qnap_bridge_batch($batchReqs, 45);
        foreach ($batchMeta as $idx => $ci) {
            $res = $batchRes[$idx] ?? null;
            $tmpBin = DOWNLOAD_DIR . '/' . $ci['dl_id'] . '.bin';
            if (!empty($res['ok']) && file_exists($tmpBin)) {
                $srcMtime = (int)($res['mtime'] ?? ($ci['mtime'] > 0 ? $ci['mtime'] : time()));
                if (seed_inline_cache($ci['path'], $tmpBin, true, $res['filename'] ?? $ci['name'], $res['mime'] ?? '', $srcMtime)) {
                    $fetchedNow++;
                } else {
                    if (file_exists($tmpBin)) @unlink($tmpBin);
                    $failedNow++;
                }
            } else {
                if (file_exists($tmpBin)) @unlink($tmpBin);
                $failedNow++;
            }
        }
    }

    $totalCad = count($cadItems);
    $cachedTotal = min($totalCad, $cachedCount + $fetchedNow);
    $remaining = max(0, $totalCad - $cachedTotal);
    json_out([
        'ok' => true,
        'path' => $path,
        'total_cad' => $totalCad,
        'cached' => $cachedTotal,
        'remaining' => $remaining,
        'fetched_now' => $fetchedNow,
        'failed_now' => $failedNow,
        'done' => ($remaining === 0)
    ]);
}

json_out(['ok' => false, 'error' => 'Rota nao encontrada: ' . $route], 404);
