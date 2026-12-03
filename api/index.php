<?php
/**
 * api/index.php - Endpoint único (dispatch por ?action=).
 * Respostas JSON; download via action=download.
 */
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once dirname(__DIR__) . '/src/FileManager.php';
require_once dirname(__DIR__) . '/src/Auth.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

Auth::startSession();

$DB = dirname(__DIR__) . '/config/filemanager.sqlite';
$auth = new Auth($DB);
$fm   = new FileManager();

$action = $_GET['action'] ?? $_POST['action'] ?? '';

/**
 * Em servidores embutidos (php -S) o docroot é único; este router roteia
 * /index.html, /css/* e /js/* para a pasta public/. Se usar Apache/Nginx com
 * docroot = public/, nada disso é necessário.
 */
if (PHP_SAPI === 'cli-server' && $action === '') {
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    if ($reqPath === '/') $reqPath = '/index.html';
    $candidate = realpath(dirname(__DIR__) . '/public' . $reqPath);
    $pubRoot   = realpath(dirname(__DIR__) . '/public');
    if ($candidate !== false && $pubRoot !== false && str_starts_with($candidate, $pubRoot) && is_file($candidate)) {
        if (str_ends_with($candidate, '.php')) {
            chdir(dirname($candidate));
            include $candidate;
            exit;
        }
        $mimes = [
            'html' => 'text/html; charset=utf-8',
            'css'  => 'text/css; charset=utf-8',
            'js'   => 'application/javascript; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'svg'  => 'image/svg+xml',
            'png'  => 'image/png',
            'ico'  => 'image/x-icon',
        ];
        header('Content-Type: ' . ($mimes[strtolower(pathinfo($candidate, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
        readfile($candidate);
        exit;
    }
}

$userId = Auth::userID();

function body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw !== false && $raw !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) return $j;
    }
    return $_POST;
}

function needLogin(): void
{
    if (Auth::userID() === null) {
        throw new FileManagerException('Não autenticado.', 401);
    }
}

try {
    switch ($action) {

        // ---------------- sessão ----------------
        case 'login': {
            $b = body();
            if (!$auth->attempt((string)($b['username'] ?? ''), (string)($b['password'] ?? ''))) {
                throw new FileManagerException('Usuário ou senha inválidos.', 401);
            }
            echo json_encode(['ok' => true, 'user' => Auth::username(), 'isAdmin' => Auth::isAdmin()]);
            break;
        }

        case 'logout': {
            $auth->logout();
            echo json_encode(['ok' => true]);
            break;
        }

        case 'me': {
            echo json_encode([
                'ok'    => true,
                'user'  => Auth::username(),
                'isAdmin' => Auth::isAdmin(),
            ]);
            break;
        }

        // ---------------- raiz virtual ----------------
        case 'locations': {
            needLogin();
            $locs = [];
            foreach ($fm->getVisibleLocations($userId) as $l) {
                $locs[] = $l->toArray() + ['quota' => $fm->getQuota($l)];
            }
            echo json_encode(['ok' => true, 'locations' => $locs]);
            break;
        }

        case 'list': {
            needLogin();
            $vpath = (string)($_GET['path'] ?? '/');
            if ($vpath === '/') {
                // raiz virtual: lista os locais como "pastas"
                $items = [];
                foreach ($fm->getVisibleLocations($userId) as $l) {
                    $items[] = [
                        'name'     => $l->name,
                        'vpath'    => '/' . $l->id,
                        'isDir'    => true,
                        'size'     => null,
                        'mtime'    => null,
                        'readable' => true,
                        'writable' => !$l->isReadOnly(),
                        'mount'    => $l->toArray(),
                        'quota'    => $fm->getQuota($l),
                    ];
                }
                echo json_encode(['ok' => true, 'vpath' => '/', 'items' => $items, 'virtualRoot' => true]);
                break;
            }
            echo json_encode(['ok' => true] + $fm->listDir($vpath, $userId));
            break;
        }

        // ---------------- operações ----------------
        case 'mkdir': {
            needLogin();
            $b = body();
            echo json_encode(['ok' => true] + $fm->mkdir((string)($b['path'] ?? ''), $userId));
            break;
        }

        case 'delete': {
            needLogin();
            $b = body();
            echo json_encode($fm->remove((string)($b['path'] ?? ''), $userId));
            break;
        }

        case 'rename': {
            needLogin();
            $b = body();
            echo json_encode($fm->rename((string)($b['path'] ?? ''), (string)($b['name'] ?? ''), $userId));
            break;
        }

        case 'move': {
            needLogin();
            $b = body();
            echo json_encode($fm->move((string)($b['path'] ?? ''), (string)($b['to'] ?? ''), $userId));
            break;
        }

        case 'upload': {
            needLogin();
            $dir = (string)($_GET['path'] ?? $_POST['path'] ?? '/');
            if (!isset($_FILES['file'])) {
                // detecta upload abortado por limites do PHP (upload_max_filesize/post_max_size)
                if (isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 0
                    && empty($_POST) && empty($_FILES)) {
                    throw new FileManagerException(
                        'Arquivo maior que o limite do servidor (upload_max_filesize=' .
                        ini_get('upload_max_filesize') . ', post_max_size=' . ini_get('post_max_size') . ').', 413);
                }
                throw new FileManagerException('Nenhum arquivo enviado (campo "file").', 400);
            }
            if (($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $msgs = [
                    UPLOAD_ERR_INI_SIZE   => 'Arquivo excede upload_max_filesize (' . ini_get('upload_max_filesize') . ').',
                    UPLOAD_ERR_FORM_SIZE  => 'Arquivo excede o limite do formulário.',
                    UPLOAD_ERR_PARTIAL    => 'Upload incompleto, tente novamente.',
                    UPLOAD_ERR_NO_FILE    => 'Nenhum arquivo enviado.',
                    UPLOAD_ERR_NO_TMP_DIR => 'Diretório temporário ausente no servidor.',
                    UPLOAD_ERR_CANT_WRITE => 'Falha ao gravar no disco.',
                    UPLOAD_ERR_EXTENSION  => 'Upload bloqueado por extensão PHP.',
                ];
                $code = (int)$_FILES['file']['error'];
                throw new FileManagerException($msgs[$code] ?? ('Erro de upload (código ' . $code . ').'),
                    $code === UPLOAD_ERR_INI_SIZE ? 413 : 400);
            }
            echo json_encode(['ok' => true] + $fm->upload($dir, $_FILES['file'], $userId));
            break;
        }

        case 'read': {
            needLogin();
            echo json_encode(['ok' => true] + $fm->readFile((string)($_GET['path'] ?? ''), $userId));
            break;
        }

        case 'write': {
            needLogin();
            $b = body();
            echo json_encode($fm->writeFile((string)($b['path'] ?? ''), (string)($b['content'] ?? ''), $userId));
            break;
        }

        case 'zip': {
            needLogin();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                header('Allow: POST');
                throw new FileManagerException('Use POST para solicitar um ZIP.', 405);
            }
            $paths = body()['paths'] ?? null;
            if (!is_array($paths)) {
                throw new FileManagerException('Seleção inválida.', 400);
            }
            session_write_close();
            $fm->sendZip($paths, $userId);
            break;
        }

        case 'download': {
            needLogin();
            header('Content-Type: application/octet-stream'); // sobrescrito dentro de sendDownload
            $fm->sendDownload((string)($_GET['path'] ?? ''), $userId);
            break;
        }

        // ---------------- administração de locais ----------------
        case 'addLocation': {
            needLogin();
            if (!Auth::isAdmin()) throw new FileManagerException('Apenas administradores.', 403);
            $b = body();
            $loc = $fm->addLocation([
                'id'          => $b['id'] ?? '',
                'name'        => $b['name'] ?? ($b['id'] ?? ''),
                'type'        => $b['type'] ?? 'local',
                'path'        => $b['path'] ?? '',
                'access'      => $b['access'] ?? 'RO',
                'shared'      => !empty($b['shared']),
                'userID'      => $b['userID'] ?? null,
                'limitKB'     => $b['limitKB'] ?? null,
                'ownerUserID' => $b['ownerUserID'] ?? null,
            ]);
            echo json_encode(['ok' => true, 'location' => $loc->toArray()]);
            break;
        }

        case 'removeLocation': {
            needLogin();
            if (!Auth::isAdmin()) throw new FileManagerException('Apenas administradores.', 403);
            $b = body();
            $ok = $fm->removeLocation((string)($b['id'] ?? ''));
            echo json_encode(['ok' => $ok]);
            break;
        }

        default:
            throw new FileManagerException('Ação desconhecida: ' . $action, 404);
    }
} catch (FileManagerException $e) {
    http_response_code($e->getCode() >= 400 && $e->getCode() < 600 ? (int)$e->getCode() : 400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Erro interno: ' . $e->getMessage()]);
}
