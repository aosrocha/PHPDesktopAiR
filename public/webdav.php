<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/FileManager.php';
require_once dirname(__DIR__) . '/src/DavTokens.php';
require_once dirname(__DIR__) . '/src/PersonalWebDav.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Content-Type: text/plain; charset=utf-8');

/** @return array{string, string}|null */
function webDavCredentials(): ?array
{
    if (isset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'])) {
        return [$_SERVER['PHP_AUTH_USER'], trim($_SERVER['PHP_AUTH_PW'])];
    }
    $headers = [$_SERVER['HTTP_AUTHORIZATION'] ?? '', $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''];
    if (function_exists('getallheaders')) {
        foreach (getallheaders() ?: [] as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) $headers[] = $value;
        }
    }
    foreach ($headers as $value) {
        if (!preg_match('/^Basic[ \t]+([A-Za-z0-9+\/=]{1,512})$/iD', trim($value), $parts)) continue;

        $decoded = base64_decode($parts[1], true);
        if ($decoded !== false && str_contains($decoded, ':')) {
            [$username, $password] = explode(':', $decoded, 2);
            return [$username, trim($password)];
        }
    }
    return null;
}

function webDavChallenge(string $message): void
{
    header('WWW-Authenticate: Basic realm="PHPDesktopAiR WebDAV", charset="UTF-8"');
    throw new FileManagerException($message, 401);
}

try {
    $secure = in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true);
    $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true);
    if (!$secure && !$local) throw new FileManagerException('Use HTTPS para acessar o WebDAV.', 403);

    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (($_GET['diagnostico'] ?? null) === '1') {
        if ($method !== 'POST' || ($_SERVER['HTTP_X_PHPFILEMAN_DIAGNOSTIC'] ?? '') !== '1') {
            header('Allow: POST');
            throw new FileManagerException('Abra a página webdav-check.html para testar.', 405);
        }

        $credentials = webDavCredentials();
        if ($credentials === null) {
            $result = 'missing';
        } else {
            $tokens = new DavTokens(dirname(__DIR__) . '/config/filemanager.sqlite');
            $result = $tokens->authenticate(...$credentials) === null ? 'invalid' : 'accepted';
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['result' => $result]);
        exit;
    }

    header('Allow: OPTIONS, PROPFIND, GET, HEAD');
    header('DAV: 1');
    if (!in_array($method, ['OPTIONS', 'PROPFIND', 'GET', 'HEAD'], true)) {
        throw new FileManagerException('O WebDAV é somente leitura.', 405);
    }

    $credentials = webDavCredentials();
    if ($credentials === null) {
        webDavChallenge('O PHPDesktopAiR não recebeu autenticação Basic. Confira o cliente e o encaminhamento no Apache.');
    }
    [$username, $password] = $credentials;
    $db = dirname(__DIR__) . '/config/filemanager.sqlite';
    $tokens = new DavTokens($db);
    $user = $tokens->authenticate($username, $password);
    if ($user === null) {
        webDavChallenge('Usuário ou senha de aplicativo WebDAV inválidos.');
    }
    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
    if (!preg_match('#^(.*?/webdav\.php)(/.*)?$#D', $uri, $match)) {
        throw new FileManagerException('Endereço WebDAV inválido.', 400);
    }
    $fm = new FileManager();
    $fm->ensureUserHome($user);
    $project = realpath(dirname(__DIR__));
    $expected = $project . '/data/user/' . $user;
    $actual = realpath($expected);
    $normalized = $actual === false ? '' : str_replace('\\', '/', $actual);
    $expected = str_replace('\\', '/', $expected);
    $matches = PHP_OS_FAMILY === 'Windows' ? strcasecmp($normalized, $expected) === 0 : $normalized === $expected;
    if ($project === false || !$matches || is_link($expected) || !is_dir($actual)) {
        throw new FileManagerException('Pasta pessoal indisponível.', 404);
    }

    $suffix = $match[2] ?? '';
    if ($method === 'GET' && ($suffix === '' || $suffix === '/')) {
        echo 'Autenticação WebDAV confirmada. Abra este endereço no AirLiveDrive para acessar Minha pasta.';
        exit;
    }
    (new PersonalWebDav($normalized, $match[1]))->serve($method, $suffix, $fm);
} catch (FileManagerException $error) {
    $code = $error->getCode();
    http_response_code($code >= 400 && $code <= 599 ? $code : 400);
    echo $error->getMessage();
} catch (Throwable $error) {
    http_response_code(500);
    error_log('PHPDesktopAiR WebDAV: ' . $error->getMessage());
    echo 'Erro interno no serviço WebDAV.';
}
