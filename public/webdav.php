<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/FileManager.php';
require_once dirname(__DIR__) . '/src/DavTokens.php';
require_once dirname(__DIR__) . '/src/PersonalWebDav.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Content-Type: text/plain; charset=utf-8');

try {
    $secure = in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true);
    $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true);
    if (!$secure && !$local) throw new FileManagerException('Use HTTPS para acessar o WebDAV.', 403);

    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    header('Allow: OPTIONS, PROPFIND, GET, HEAD');
    if ($method === 'OPTIONS') {
        header('DAV: 1');
        http_response_code(204);
        exit;
    }
    if (!in_array($method, ['PROPFIND', 'GET', 'HEAD'], true)) {
        throw new FileManagerException('O WebDAV é somente leitura.', 405);
    }

    $username = $_SERVER['PHP_AUTH_USER'] ?? '';
    $password = $_SERVER['PHP_AUTH_PW'] ?? '';
    if ($username === '' && $password === '') {
        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Basic ([A-Za-z0-9+\/=]{1,512})$/iD', $authorization, $parts)) {
            $decoded = base64_decode($parts[1], true);
            if ($decoded !== false && str_contains($decoded, ':')) {
                [$username, $password] = explode(':', $decoded, 2);
            }
        }
    }
    $db = dirname(__DIR__) . '/config/filemanager.sqlite';
    $tokens = new DavTokens($db);
    $user = $tokens->authenticate($username, $password);
    if ($user === null) {
        header('WWW-Authenticate: Basic realm="PHPFileMan WebDAV", charset="UTF-8"');
        throw new FileManagerException('Use seu usuário e uma senha de aplicativo WebDAV.', 401);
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

    header('DAV: 1');
    (new PersonalWebDav($normalized, $match[1]))->serve($method, $match[2] ?? '', $fm);
} catch (FileManagerException $error) {
    $code = $error->getCode();
    http_response_code($code >= 400 && $code <= 599 ? $code : 400);
    echo $error->getMessage();
} catch (Throwable $error) {
    http_response_code(500);
    error_log('PHPFileMan WebDAV: ' . $error->getMessage());
    echo 'Erro interno no serviço WebDAV.';
}
