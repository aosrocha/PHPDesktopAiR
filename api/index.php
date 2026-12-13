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
require_once dirname(__DIR__) . '/src/TwoFactor.php';
require_once dirname(__DIR__) . '/src/DavTokens.php';
require_once dirname(__DIR__) . '/src/RemoteDav.php';
require_once dirname(__DIR__) . '/src/RemoteFtp.php';
require_once dirname(__DIR__) . '/src/RemotePreview.php';
require_once dirname(__DIR__) . '/src/MediaShares.php';
require_once dirname(__DIR__) . '/src/MediaAds.php';
require_once dirname(__DIR__) . '/src/GoogleIdentity.php';
require_once dirname(__DIR__) . '/src/GoogleDrive.php';
require_once dirname(__DIR__) . '/src/MicrosoftIdentity.php';
require_once dirname(__DIR__) . '/src/OneDrive.php';
require_once dirname(__DIR__) . '/src/CloudConnection.php';
require_once dirname(__DIR__) . '/src/CrossLocationTransfer.php';
require_once dirname(__DIR__) . '/src/CalendarAccounts.php';
require_once dirname(__DIR__) . '/src/CalendarSeries.php';
require_once dirname(__DIR__) . '/src/CalendarRemoteSeries.php';
require_once dirname(__DIR__) . '/src/Calendar.php';
require_once dirname(__DIR__) . '/src/MailFormat.php';
require_once dirname(__DIR__) . '/src/MailConnection.php';
require_once dirname(__DIR__) . '/src/MailDiscovery.php';
require_once dirname(__DIR__) . '/src/MailOAuth.php';
require_once dirname(__DIR__) . '/src/MailApp.php';
require_once dirname(__DIR__) . '/src/Contacts.php';
require_once dirname(__DIR__) . '/src/DesktopSettings.php';
require_once dirname(__DIR__) . '/src/AppLibraryFolders.php';
require_once dirname(__DIR__) . '/src/GameLibrary.php';
require_once dirname(__DIR__) . '/src/MusicLibrary.php';
require_once dirname(__DIR__) . '/src/MusicCollection.php';
require_once dirname(__DIR__) . '/src/VideoLibrary.php';
require_once dirname(__DIR__) . '/src/VideoMetadata.php';
require_once dirname(__DIR__) . '/src/VideoVod.php';
require_once dirname(__DIR__) . '/src/VideoVodStore.php';
require_once dirname(__DIR__) . '/src/VideoVodUpload.php';
require_once dirname(__DIR__) . '/src/VideoVodImportJob.php';
require_once dirname(__DIR__) . '/src/VideoTvRelay.php';
require_once dirname(__DIR__) . '/src/VideoTvGuide.php';
require_once dirname(__DIR__) . '/src/KaraokeLibrary.php';
require_once dirname(__DIR__) . '/src/MusicCatalog.php';
require_once dirname(__DIR__) . '/src/KaraokeYoutube.php';
require_once dirname(__DIR__) . '/src/KaraokeYoutubeDownload.php';
require_once dirname(__DIR__) . '/src/MusicLookup.php';
require_once dirname(__DIR__) . '/src/CalculatorRates.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

$DB = dirname(__DIR__) . '/config/filemanager.sqlite';

$action = $_GET['action'] ?? $_POST['action'] ?? '';

/**
 * Em servidores embutidos (php -S) o docroot é único; este router roteia
 * /index.html, /css/* e /js/* para a pasta public/. Com docroot = public/,
 * public/api/index.php encaminha as chamadas para esta API.
 */
if (PHP_SAPI === 'cli-server' && $action === '') {
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    if (preg_match('#^/webdav\.php(?:/|$)#', $reqPath)) {
        require dirname(__DIR__) . '/public/webdav.php';
        exit;
    }
    if ($reqPath === '/') $reqPath = '/index.html';
    $candidate = realpath(dirname(__DIR__) . '/public' . $reqPath);
    $pubRoot   = realpath(dirname(__DIR__) . '/public');
    if ($candidate !== false && $pubRoot !== false
        && str_starts_with($candidate, $pubRoot . DIRECTORY_SEPARATOR)
        && is_file($candidate) && !str_ends_with(strtolower($candidate), '.php')) {
        $mimes = [
            'html' => 'text/html; charset=utf-8',
            'css'  => 'text/css; charset=utf-8',
            'js'   => 'application/javascript; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'svg'  => 'image/svg+xml',
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'mp4'  => 'video/mp4',
            'webm' => 'video/webm',
            'ico'  => 'image/x-icon',
        ];
        header('Content-Type: ' . ($mimes[strtolower(pathinfo($candidate, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
        if ($reqPath === '/share.html') header_remove('X-Frame-Options');
        readfile($candidate);
        exit;
    }
}

$publicShare = $action === 'publicShare' || $action === 'publicMedia';
$userId = null;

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

function needAdmin(): void
{
    needLogin();
    if (!Auth::isAdmin()) {
        throw new FileManagerException('Apenas administradores.', 403);
    }
}

function jsonPost(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new FileManagerException('Use POST para salvar.', 405);
    }
    $mime = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($mime !== 'application/json') {
        throw new FileManagerException('Envie os dados em JSON.', 415);
    }
    return body();
}

function adminJson(): array
{
    needAdmin();
    return jsonPost();
}

function beginSignIn(Auth $auth, string $db, array $user): bool
{
    unset($_SESSION['mailOAuth'], $_SESSION['googleFlow'], $_SESSION['googleDrive'], $_SESSION['microsoftFlow'], $_SESSION['oneDrive'], $_SESSION['totpAuth'], $_SESSION['passwordChange']);
    if (!(new TwoFactor(Database::connect($db)))->enabled((int)$user['id'])) {
        $auth->signIn($user);
        return false;
    }
    session_regenerate_id(true);
    unset($_SESSION['userID'], $_SESSION['username'], $_SESSION['isAdmin'], $_SESSION['userVersion'], $_SESSION['totpSetup']);
    $_SESSION['totpAuth'] = ['user' => $user, 'expires' => time() + 300];
    return true;
}

function confirmAccountPassword(Auth $auth, ?int $id, array $data): void
{
    needLogin();
    $password = $data['password'] ?? null;
    $identity = is_string($password) ? $auth->credentials(Auth::username(), $password) : null;
    if (!$identity || (int)$identity['id'] !== $id) {
        throw new FileManagerException('Confirme sua senha atual do PHPDesktopAiR.', 401);
    }
}

function contactFields(array $data): array
{
    $profile = [];
    foreach (['full_name' => 160, 'email' => 254, 'mobile' => 40, 'whatsapp' => 40] as $key => $max) {
        $value = $data[$key] ?? '';
        if (!is_string($value) || strlen(trim($value)) > $max) {
            throw new FileManagerException('Dados de contato inválidos.', 400);
        }
        $profile[$key] = trim($value);
    }
    if ($profile['email'] !== '' && !filter_var($profile['email'], FILTER_VALIDATE_EMAIL)) {
        throw new FileManagerException('Informe um e-mail válido.', 400);
    }
    return $profile;
}

function avatarData(mixed $data): ?string
{
    if ($data === null) return null;
    if (!is_string($data) || strlen($data) > 350000
        || !preg_match('~^data:(image/(?:png|jpeg|webp));base64,([A-Za-z0-9+/=]+)$~D', $data, $parts)) {
        throw new FileManagerException('Escolha uma imagem PNG, JPEG ou WebP de até 256 KiB.', 400);
    }
    $bytes = base64_decode($parts[2], true);
    $info = $bytes === false ? false : @getimagesizefromstring($bytes);
    if ($info === false || strlen($bytes) > 256 * 1024 || $info['mime'] !== $parts[1]
        || $info[0] > 1024 || $info[1] > 1024 || $info[0] < 1 || $info[1] < 1) {
        throw new FileManagerException('Imagem inválida. O avatar pode ter até 1024 × 1024 pixels e 256 KiB.', 400);
    }
    return 'data:' . $info['mime'] . ';base64,' . base64_encode($bytes);
}

$storageLock = null;
try {
    $auth = new Auth($DB);
    $fm = new FileManager();
    if (!$publicShare) {
        Auth::startSession();
        $databaseKey = Database::sessionKey($DB);
        if (($_SESSION['databaseKey'] ?? null) !== $databaseKey) {
            $_SESSION = ['databaseKey' => $databaseKey];
        }
        $userId = $auth->validateSession();
    }
    // Mantém a medição da cota e as atualizações da coleção na mesma seção crítica das respectivas gravações.
    $writesMusicCollection = $userId !== null && $action === 'musicCollection' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($writesMusicCollection || (($userId !== null || ($action === 'loginSecondFactor' && isset($_SESSION['totpAuth']))
        || ($action === 'completePasswordChange' && isset($_SESSION['passwordChange'])))
        && in_array($action, [
        'upload', 'musicSaveTrackTags', 'karaokeImport', 'karaokeTrackDelete', 'karaokeYoutubeReplace', 'karaokeLocalReplace', 'write', 'writeCode', 'writeCodeCopy', 'createTextNote', 'archiveCreate', 'archiveExtract', 'writeOffice', 'writeOfficeCopy', 'writeOfficeAs', 'writeImageAs', 'writeImage', 'writeImageCopy', 'copy', 'move', 'delete', 'rename', 'mkdir',
        'addLocation', 'removeLocation', 'saveLocationType', 'deleteLocationType', 'assignLocationType', 'setUserQuota', 'saveGroupLocations', 'saveAccessGroup', 'saveUserProfile', 'saveOwnProfile',
        'loginSecondFactor', 'resetUserPassword', 'completePasswordChange', 'googleAccount', 'saveOwnAvatar', 'confirmTwoFactor', 'disableTwoFactor', 'setUserDeleted', 'purgeUserHome',
    ], true))) {
        $storageLock = fopen($DB . '.storage.lock', 'c');
        if ($storageLock === false || !flock($storageLock, LOCK_EX)) {
            throw new FileManagerException('Não foi possível bloquear o armazenamento.', 503);
        }
    }
    if ($userId !== null) {
        $userId = $auth->validateSession();
        if ($userId !== null) $fm->ensureUserHome($userId);
    }
    $application = DesktopSettings::applicationFor(is_string($action) ? $action : '');
    if ($application !== null) {
        needLogin();
        $scopedApps = match ($action) {
            'list','locations' => ['office','paint','mail','code'],
            'download' => ['office','mail'],
            'preview' => ['paint'],
            default => [],
        };
        $requested = $_GET['app'] ?? '';
        if (in_array($requested,$scopedApps,true)) $application = $requested;
        $desktopAccess = new DesktopSettings(Database::connect($DB));
        $desktopAccess->requireAccess($userId, $application);
        if ($action === 'createMediaShare') {
            $desktopAccess->requireAccess($userId, 'media');
            $application = 'media';
        }
        $fm->useApplication($application);
    }
    if ($publicShare) $fm->useApplication('media');
    switch ($action) {
        case 'videoSettings': {
            needAdmin();
            $desktop = new DesktopSettings(Database::connect($DB));
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                $data = adminJson();
                if (!is_array($data['folders'] ?? null)) throw new FileManagerException('Informe as pastas da Central de Vídeos.',400);
                $fm->selectLibraryFolders('video-library');
                $folders = [];
                foreach (VideoLibrary::KINDS as $kind=>$label) {
                    $folders[$kind] = AppLibraryFolders::setting($fm, $userId, $data['folders'][$kind] ?? '');
                }
                $configured = array_filter(array_map([AppLibraryFolders::class,'comparable'], $folders));
                if (count($configured) !== count(array_unique($configured))) {
                    throw new FileManagerException('Escolha uma pasta diferente para cada biblioteca.',400);
                }
                $desktop->saveVideoFolders($folders);
            }
            echo json_encode(['ok'=>true,'folders'=>$desktop->videoFolders()],JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoFolders': {
            needAdmin();
            $fm->selectLibraryFolders('video-library');
            echo json_encode(['ok'=>true] + AppLibraryFolders::folders($fm,$userId,(string)($_GET['path'] ?? '')),
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'videoVodUploadStart':
        case 'videoVodUploadCancel': {
            $data = adminJson();
            if ($action === 'videoVodUploadCancel') {
                VideoVodUpload::cancel($userId,$data['token'] ?? null);
                $result = [];
            } else {
                $result = VideoVodUpload::start($userId,$data['size'] ?? null);
            }
            echo json_encode(['ok'=>true] + $result,JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoVodUploadChunk': {
            needAdmin();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_PHPFILEMAN'] ?? '') !== 'upload') {
                throw new FileManagerException('Envie a lista pelo formulário.',415);
            }
            $offset = VideoVodUpload::chunk($userId,$_POST,$_FILES['file'] ?? []);
            echo json_encode(['ok'=>true,'offset'=>$offset],JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoTvGuideSource':
        case 'videoTvGuideImport': {
            needAdmin();
            require_once dirname(__DIR__) . '/src/VideoTvGuideSource.php';
            $db = Database::connect($DB);
            $source = new VideoTvGuideSource($db,$DB);
            if ($action === 'videoTvGuideSource' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                echo json_encode(['ok'=>true,'settings'=>$source->settings()],JSON_THROW_ON_ERROR);
                break;
            }
            $data = adminJson();
            @set_time_limit(300);
            if ($action === 'videoTvGuideImport') {
                $result = $source->withLock(static function () use ($db,$userId,$data): array {
                    $file = VideoVodUpload::finish($userId,$data['upload'] ?? null);
                    try {
                        session_write_close();
                        return (new VideoTvGuide($db))->import($file);
                    } finally {
                        @unlink($file);
                    }
                });
            } else {
                session_write_close();
                if (($data['refresh'] ?? false) === true) {
                    $result = $source->refresh(true);
                } else {
                    $url = $data['url'] ?? null;
                    $days = $data['intervalDays'] ?? null;
                    if (!is_string($url) || !is_int($days)) throw new FileManagerException('Configuração do guia inválida.',400);
                    $result = $source->configure($url,$days);
                }
            }
            echo json_encode(['ok'=>true] + $result,JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoTvSchedule': {
            if (!$desktopAccess->canUseVideoSource($userId,Auth::isAdmin(),'tv')) {
                throw new FileManagerException('A programação não foi liberada para sua conta.',403);
            }
            $id = $_GET['id'] ?? '';
            if (!is_string($id) || !preg_match('/^[a-f0-9]{64}$/D',$id)) {
                throw new FileManagerException('Canal inválido.',400);
            }
            session_write_close();
            $db = Database::connect($DB);
            $channel = (new VideoVodStore($db))->tvChannel($id);
            if ($channel === null) {
                foreach ($desktopAccess->videoVod()['channels'] as $legacy) {
                    if ($legacy['id'] === $id) { $channel = ['title'=>$legacy['name']]; break; }
                }
            }
            if ($channel === null) throw new FileManagerException('Canal indisponível.',404);
            $result = (new VideoTvGuide($db))->schedule($channel['tvg_id'] ?? '',$channel['title'],time());
            echo json_encode(['ok'=>true] + $result,JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoTvEngine': {
            $data = adminJson();
            $desktop = new DesktopSettings(Database::connect($DB));
            $desktop->saveTvEngine($data['engine'] ?? null);
            echo json_encode(['ok'=>true,'tvEngine'=>$desktop->tvEngine()],JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoXtreamServers': {
            needAdmin();
            $desktop = new DesktopSettings(Database::connect($DB));
            $servers = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' ? $desktop->xtreamServers()
                : $desktop->saveXtreamServers(adminJson()['servers'] ?? null);
            echo json_encode(['ok'=>true,'servers'=>(object)$servers],JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoXtreamImport': {
            $data = adminJson();
            $server = $data['server'] ?? null;
            $username = $data['username'] ?? null;
            $password = $data['password'] ?? null;
            $servers = (new DesktopSettings(Database::connect($DB)))->xtreamServers();
            if (!is_string($server) || !isset($servers[$server]) || !is_string($username) || !is_string($password) ||
                $username === '' || $password === '' || strlen($username) > 256 || strlen($password) > 256) {
                throw new FileManagerException('Selecione um servidor e informe o usuário e a senha.',400);
            }
            $query = http_build_query(['username'=>$username,'password'=>$password,'type'=>'m3u_plus','output'=>'m3u8'],'','&',PHP_QUERY_RFC3986);
            $url = $servers[$server]['url'] . '/get.php?' . $query;
            echo json_encode(['ok'=>true] + VideoVodImportJob::start($userId,$DB,null,$url),JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoVodImportStatus': {
            $data = adminJson();
            echo json_encode(['ok'=>true] + VideoVodImportJob::status($userId,$data['job'] ?? null),JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoVodSettings': {
            needAdmin();
            $db = Database::connect($DB);
            $desktop = new DesktopSettings($db);
            $feed = new VideoVodStore($db);
            $info = $feed->info();
            $refreshSettings = $feed->refreshSettings();
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
                $data = adminJson();
                if (array_key_exists('upload',$data)) {
                    echo json_encode(['ok'=>true] + VideoVodImportJob::start($userId,$DB,$data['upload']),JSON_THROW_ON_ERROR);
                    break;
                }
                $days = $data['intervalDays'] ?? $refreshSettings['intervalDays'];
                if (!is_int($days) || $days < 1 || $days > 365) throw new FileManagerException('Informe um intervalo de 1 a 365 dias.',400);
                $source = '';
                $lock = fopen($DB . '.vod-import.lock','c');
                if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                    if (is_resource($lock)) fclose($lock);
                    throw new FileManagerException('Já existe uma importação de lista em andamento.',409);
                }
                try {
                    @set_time_limit(240);
                    $info = $feed->info();
                    $refreshSettings = $feed->refreshSettings();
                    if (($data['clear'] ?? false) === true) {
                        $feed->clear($desktop);
                        $info = null;
                    } elseif (($data['saveInterval'] ?? false) === true) {
                        $feed->saveRefreshSettings($days,$refreshSettings['lastAttempt']);
                    } else {
                        $source = ($data['refresh'] ?? false) === true ? ($info['source'] ?? $desktop->videoVod()['source']) : ($data['url'] ?? '');
                        if (!is_string($source)) throw new FileManagerException('Informe uma URL de catálogo válida.',400);
                        $source = trim($source);
                        session_write_close();
                        $info = $feed->refreshOnline($source);
                        $feed->saveRefreshSettings($days,time());
                    }
                    $refreshSettings = $feed->refreshSettings();
                } finally {
                    fclose($lock);
                }
            } elseif (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                throw new FileManagerException('Método não permitido.',405);
            }
            if ($info === null) {
                $legacy = $desktop->videoVod();
                $info = ['vod_count'=>count($legacy['links'])-count($legacy['channels']),
                    'tv_count'=>count($legacy['channels']),'ignored'=>$legacy['ignored'],'source'=>$legacy['source'],'updated'=>$legacy['updated']];
            }
            echo json_encode(['ok'=>true,'count'=>(int)$info['vod_count'],'channels'=>(int)$info['tv_count'],
                'ignored'=>(int)$info['ignored'],'online'=>$info['source'] !== '', 'updated'=>$info['updated'],'intervalDays'=>$refreshSettings['intervalDays'],'tvEngine'=>$desktop->tvEngine()],JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoVodCatalog':
        case 'videoVodArtwork':
        case 'videoVodSource': {
            $section = $_GET['kind'] ?? 'vod';
            if (!is_string($section)) throw new FileManagerException('Entrada de vídeo inválida.',400);
            if (!$desktopAccess->canUseVideoSource($userId,Auth::isAdmin(),$section)) {
                throw new FileManagerException('Esta entrada não foi liberada para sua conta.',403);
            }
            $feed = new VideoVodStore(Database::connect($DB));
            $info = $feed->info();
            $catalog = $info === null ? $desktopAccess->videoVod() : null;
            $path = $_GET['path'] ?? '';
            if (!is_string($path) || strlen($path) > 200) throw new FileManagerException('Item VOD inválido.',400);
            if ($action === 'videoVodCatalog') {
                $search = $_GET['q'] ?? '';
                $page = $_GET['page'] ?? '1';
                if (!is_string($search) || strlen($search) > 240 || !is_string($page) ||
                    !ctype_digit($page) || (int)$page < 1 || (int)$page > 5001) {
                    throw new FileManagerException('Busca ou página inválida.',400);
                }
                if ($info !== null) {
                    $result = $feed->page($section,$path,trim($search),(int)$page);
                } else {
                    $items = VideoVod::items($catalog,$path,$section);
                    $items = array_values(array_filter($items, static fn(array $item): bool => stripos($item['name'],trim($search)) !== false));
                    $offset = ((int)$page - 1) * VideoVodStore::PAGE_SIZE;
                    $result = ['items'=>array_slice($items,$offset,VideoVodStore::PAGE_SIZE),
                        'page'=>(int)$page,'more'=>count($items)>$offset+VideoVodStore::PAGE_SIZE];
                }
                echo json_encode(['ok'=>true] + $result,JSON_THROW_ON_ERROR);
            } elseif ($action === 'videoVodArtwork') {
                $art = $feed->artwork($section,$path);
                if ($art === null || stripos($art,'http://') !== 0) {
                    http_response_code(204);
                } else {
                    session_write_close();
                    $configFile = dirname(__DIR__) . '/config/video-library.local.php';
                    $config = is_file($configFile) ? require $configFile : [];
                    VideoTvRelay::image($art,$config['ca_file'] ?? null);
                }
            } else {
                $link = $info !== null ? $feed->source($section,$path) : ($catalog['links'][$path] ?? null);
                if ($link === null || ($info === null && ($link['section'] ?? 'vod') !== $section)) {
                    throw new FileManagerException('Vídeo indisponível nesta entrada da lista.',404);
                }
                if ($section === 'tv') {
                    $key = $_SESSION['videoTvRelayKey'] ??= bin2hex(random_bytes(32));
                    $extension = strtolower(pathinfo(parse_url($link['url'],PHP_URL_PATH) ?? '',PATHINFO_EXTENSION));
                    $transport = $link['hls'] || $extension === 'm3u8' || $extension === '' ? 'hls'
                        : (in_array($extension,['ts','m2ts'],true) ? 'mpegts' : 'native');
                    $sources = VideoTvRelay::alternatives($link['url'],$transport,$key);
                    $scheme = strtolower((string)parse_url($link['url'],PHP_URL_SCHEME));
                    if ($scheme === 'https' || ($scheme === 'http' && ($_GET['directHttp'] ?? '') === '1')) {
                        array_unshift($sources,['direct'=>$link['url'],'transport'=>$transport]);
                    }
                    echo json_encode(['ok'=>true,'sources'=>$sources],JSON_THROW_ON_ERROR);
                } else {
                    echo json_encode(['ok'=>true,'url'=>$link['url'],'hls'=>$link['hls']],JSON_THROW_ON_ERROR);
                }
            }
            break;
        }

        case 'videoTvProbe':
        case 'videoTvRelay': {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !$desktopAccess->canUseVideoSource($userId,Auth::isAdmin(),'tv')) {
                throw new FileManagerException('Este fluxo de TV não está disponível para sua conta.',403);
            }
            $key = $_SESSION['videoTvRelayKey'] ?? null;
            if (!is_string($key)) throw new FileManagerException('Abra o canal novamente para continuar.',403);
            $url = VideoTvRelay::authorizedUrl($_GET,$key);
            session_write_close();
            $configFile = dirname(__DIR__) . '/config/video-library.local.php';
            $config = is_file($configFile) ? require $configFile : [];
            if ($action === 'videoTvProbe') {
                echo json_encode(['ok'=>true] + VideoTvRelay::probe($url,$config['ca_file'] ?? null),JSON_THROW_ON_ERROR);
            } else {
                VideoTvRelay::send($url,$key,$_SERVER['HTTP_RANGE'] ?? null,$config['ca_file'] ?? null);
            }
            break;
        }

        case 'videoHome': {
            $folders = $desktopAccess->videoFolders();
            $categories = [];
            foreach (VideoLibrary::KINDS as $kind=>$label) {
                $available = false;
                $cover = false;
                if ($folders[$kind] !== '') {
                    try {
                        [, $root] = VideoLibrary::item($fm,$userId,$folders[$kind],'');
                        $available = is_dir($root);
                        $cover = $available && VideoLibrary::artwork($root) !== null;
                    } catch (FileManagerException) {
                        // A user may have access to only some of the configured libraries.
                    }
                }
                if ($available) $categories[] = compact('kind','label','available','cover');
            }
            $info = (new VideoVodStore(Database::connect($DB)))->info();
            $legacy = $info === null ? $desktopAccess->videoVod() : [];
            $hasVod = $info === null ? (!empty($legacy['movies']) || !empty($legacy['series'])) : (int)$info['vod_count'] > 0;
            $hasTv = $info === null ? !empty($legacy['channels']) : (int)$info['tv_count'] > 0;
            $administrator = Auth::isAdmin();
            if ($hasVod && $desktopAccess->canUseVideoSource($userId,$administrator,'vod')) {
                $categories[] = ['kind'=>'vod','label'=>'VOD','available'=>true,'cover'=>false];
            }
            if ($hasTv && $desktopAccess->canUseVideoSource($userId,$administrator,'tv')) {
                $categories[] = ['kind'=>'tv','label'=>'TV','available'=>true,'cover'=>false];
            }
            echo json_encode(['ok'=>true,'categories'=>$categories,'tvEngine'=>$desktopAccess->tvEngine()],JSON_THROW_ON_ERROR);
            break;
        }

        case 'videoCatalog':
        case 'videoArtwork':
        case 'videoStream':
        case 'videoMetadataSave':
        case 'videoMetadataLookup': {
            $write = in_array($action,['videoMetadataSave','videoMetadataLookup'],true);
            $data = $write ? jsonPost() : $_GET;
            $kind = VideoLibrary::kind($data['kind'] ?? null);
            if (!is_string($data['path'] ?? null)) throw new FileManagerException('Informe um caminho de vídeo válido.',400);
            $relative = $data['path'];
            $folders = $desktopAccess->videoFolders();
            [$location,$file,$vpath] = VideoLibrary::item($fm,$userId,$folders[$kind],$relative);
            $administrator = Auth::isAdmin();
            if ($write && $location->isReadOnly() && !$administrator) {
                throw new FileManagerException('O local é somente leitura.',403);
            }
            session_write_close();
            if ($action === 'videoCatalog') {
                if (!is_dir($file)) throw new FileManagerException('Pasta indisponível.',404);
                $result = (new VideoLibrary(Database::connect($DB)))->listing($kind,$location,$file,$vpath,$relative);
                if ($administrator && $location->isReadOnly()) {
                    foreach ($result['items'] as &$item) $item['canEdit'] = true;
                    unset($item);
                }
                echo json_encode(['ok'=>true] + $result,JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            } elseif ($action === 'videoArtwork') {
                $art = VideoLibrary::artwork($file);
                if ($art === null) http_response_code(204);
                else $fm->streamPreview($art[0],$art[1],basename($art[0]),($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD',null);
            } elseif ($action === 'videoStream') {
                if (!is_file($file)) throw new FileManagerException('Selecione um vídeo.',404);
                [$real,$mime,$name] = $fm->previewFile($vpath,$userId);
                if (!str_starts_with($mime, 'video/') || $real !== $file) {
                    throw new FileManagerException('Formato de vídeo indisponível.',415);
                }
                $fm->streamPreview($real,$mime,$name,($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD',$_SERVER['HTTP_RANGE'] ?? null);
            } else {
                if ($relative === '') throw new FileManagerException('Escolha um item do catálogo.',400);
                $db = Database::connect($DB);
                $details = $action === 'videoMetadataSave' ? (new VideoLibrary($db))->save($kind,$vpath,$data)
                    : VideoMetadata::lookup($kind,$data,$db,$DB . '.anidb.lock');
                echo json_encode(['ok'=>true,'details'=>$details],JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            break;
        }

        case 'gamesSettings':
        case 'gamesFolders': {
            needAdmin();
            $fm->selectLibraryFolders('games');
            if ($action === 'gamesFolders') {
                $result = AppLibraryFolders::folders($fm, $userId, (string)($_GET['path'] ?? ''));
            } else {
                $desktop = new DesktopSettings(Database::connect($DB));
                if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                    $data = adminJson();
                    $desktop->saveGamesFolder(AppLibraryFolders::setting($fm, $userId, $data['folder'] ?? null));
                }
                $result = ['folder'=>$desktop->gamesFolder()];
            }
            echo json_encode(['ok'=>true] + $result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'gamesCatalog': {
            $root = $desktopAccess->gamesFolder();
            $systems = GameLibrary::catalog($fm, $userId, $root);
            echo json_encode(['ok'=>true, 'systems'=>$systems], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'gamesCover': {
            $rom = GameLibrary::rom($fm, $userId, $desktopAccess->gamesFolder(), $_GET['folder'] ?? null, $_GET['file'] ?? null);
            $cover = GameLibrary::cover($rom);
            header('Cache-Control: private, no-store');
            session_write_close();
            $fm->streamPreview($cover, 'image/png', basename($cover), ($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD', null);
            break;
        }

        case 'gamesBios':
        case 'gamesRom': {
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            if (!in_array($method, ['GET','HEAD'], true)) {
                header('Allow: GET, HEAD');
                throw new FileManagerException('Método não permitido.', 405);
            }
            $path = GameLibrary::rom($fm, $userId, $desktopAccess->gamesFolder(), $_GET['folder'] ?? null, $_GET['file'] ?? null, $action === 'gamesBios');
            session_write_close();
            header('Cache-Control: private, no-store');
            $fm->streamPreview($path, 'application/octet-stream', basename($path), $method === 'HEAD',
                $_SERVER['HTTP_RANGE'] ?? null, attachment: true);
            break;
        }

        case 'musicSettings': {
            needAdmin();
            $desktop = new DesktopSettings(Database::connect($DB));
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                $data = adminJson();
                $fm->selectLibraryFolders('music');
                $requested = $data['folders'] ?? null;
                if (!is_array($requested) || !array_is_list($requested) || count($requested) > 20) {
                    throw new FileManagerException('Escolha até 20 pastas para a biblioteca de Música.', 400);
                }
                $folders = [];
                $karaoke = $desktop->karaokeSettings()['songs'];
                foreach ($requested as $path) {
                    $folder = AppLibraryFolders::setting($fm, $userId, $path);
                    if ($folder === '') continue;
                    if (AppLibraryFolders::comparable($folder) === AppLibraryFolders::comparable($karaoke)) {
                        throw new FileManagerException('Escolha uma pasta diferente da biblioteca do Karaokê.', 400);
                    }
                    $folders[AppLibraryFolders::comparable($folder)] = $folder;
                }
                $desktop->saveMusicFolders($folders);
            }
            echo json_encode(['ok'=>true, 'folders'=>$desktop->musicFolders()], JSON_THROW_ON_ERROR);
            break;
        }

        case 'musicFolders': {
            needAdmin();
            $fm->selectLibraryFolders('music');
            echo json_encode(['ok'=>true] + AppLibraryFolders::folders($fm, $userId, (string)($_GET['path'] ?? '')),
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'musicPersonalFolder': {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                $data = jsonPost();
                $folder = MusicLibrary::personalFolder($fm, $userId, $data['folder'] ?? null);
                $desktopAccess->savePersonalMusicFolder($userId, $folder);
            }
            echo json_encode(['ok'=>true,'folder'=>$desktopAccess->personalMusicFolder($userId)], JSON_THROW_ON_ERROR);
            break;
        }

        case 'musicPersonalFolders': {
            $path = MusicLibrary::personalFolder($fm, $userId, $_GET['path'] ?? '', true);
            $home = '/pessoal-' . $userId;
            if ($path === '') {
                AppLibraryFolders::directory($fm, $userId, $home);
                $folders = [['name'=>'Minha pasta','path'=>$home]];
            } else {
                $folders = AppLibraryFolders::folders($fm, $userId, $path)['folders'];
            }
            echo json_encode(['ok'=>true,'folders'=>$folders], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'musicCollection': {
            $collection = $desktopAccess->musicCollection($userId);
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                $data = jsonPost();
                $roots = $desktopAccess->musicRoots($userId);
                $collection = MusicCollection::change($collection, $data, static function (string $id, string $path) use ($fm, $userId, $roots): void {
                    MusicLibrary::track($fm, $userId, MusicLibrary::requestedRoot($roots, $id), $path);
                });
                $desktopAccess->saveMusicCollection($userId, $collection);
            }
            echo json_encode(['ok'=>true] + $collection, JSON_THROW_ON_ERROR);
            break;
        }

        case 'musicLyrics': {
            $root = MusicLibrary::requestedRoot($desktopAccess->musicRoots($userId), (string)($_GET['root'] ?? ''));
            [$path] = MusicLibrary::track($fm, $userId, $root, (string)($_GET['path'] ?? ''));
            session_write_close();
            echo json_encode(['ok'=>true] + MusicLibrary::lyrics($path), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'musicLibrary': {
            $folders = $desktopAccess->musicRoots($userId);
            session_write_close();
            echo json_encode(['ok'=>true] + MusicLibrary::listing($fm, $userId, $folders), JSON_THROW_ON_ERROR);
            break;
        }

        case 'musicCover': {
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            if (!in_array($method, ['GET','HEAD'], true)) {
                header('Allow: GET, HEAD');
                throw new FileManagerException('Método não permitido.', 405);
            }
            $root = MusicLibrary::requestedRoot($desktopAccess->musicRoots($userId), (string)($_GET['root'] ?? ''));
            $path = MusicLibrary::cover($fm, $userId, $root, (string)($_GET['path'] ?? ''));
            session_write_close();
            if ($path === null) {
                http_response_code(204);
            } else {
                $fm->streamPreview($path, 'image/png', 'cover.png', $method === 'HEAD', null);
            }
            break;
        }

        case 'musicTrackArtwork': {
            $root = MusicLibrary::requestedRoot($desktopAccess->musicRoots($userId), (string)($_GET['root'] ?? ''));
            [$path, $mime] = MusicLibrary::track($fm, $userId, $root, (string)($_GET['path'] ?? ''));
            session_write_close();
            $art = $mime === 'audio/mpeg' && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'mp3'
                ? Mp3Tags::artwork($path) : null;
            if ($art === null) {
                http_response_code(204);
                break;
            }
            header('Content-Type: ' . $art['mime']);
            header('Content-Length: ' . strlen($art['bytes']));
            header('X-Content-Type-Options: nosniff');
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') echo $art['bytes'];
            break;
        }

        case 'musicTrackTags':
        case 'musicSaveTrackTags': {
            $save = $action === 'musicSaveTrackTags';
            $data = $save ? jsonPost() : $_GET;
            if (!is_string($data['root'] ?? null) || !is_string($data['path'] ?? null)) {
                throw new FileManagerException('Escolha uma faixa MP3.', 400);
            }
            $root = MusicLibrary::requestedRoot($desktopAccess->musicRoots($userId), $data['root']);
            [$path, $mime] = MusicLibrary::track($fm, $userId, $root, $data['path']);
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'mp3' || $mime !== 'audio/mpeg') {
                throw new FileManagerException('A edição de tags está disponível para MP3.', 415);
            }
            if ($save) {
                $fm->saveMusicTags($root . '/' . $data['path'], $userId, $data);
                echo json_encode(['ok'=>true], JSON_THROW_ON_ERROR);
            } else {
                session_write_close();
                echo json_encode(['ok'=>true] + Mp3TagEditor::inspect($path), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            break;
        }

        case 'musicDownload':
        case 'musicStream': {
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            if (!in_array($method, ['GET','HEAD'], true)) {
                header('Allow: GET, HEAD');
                throw new FileManagerException('Método não permitido.', 405);
            }
            $root = MusicLibrary::requestedRoot($desktopAccess->musicRoots($userId), (string)($_GET['root'] ?? ''));
            [$path, $mime, $name] = MusicLibrary::track($fm, $userId, $root, (string)($_GET['path'] ?? ''));
            session_write_close();
            $fm->streamPreview($path, $mime, $name, $method === 'HEAD', $_SERVER['HTTP_RANGE'] ?? null,
                attachment: $action === 'musicDownload');
            break;
        }

        case 'karaokeSettings': {
            needAdmin();
            $desktop = new DesktopSettings(Database::connect($DB));
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                $settings = $desktop->karaokeSettings();
            } else {
                $fm->selectLibraryFolders('karaoke');
                $data = adminJson();
                $previous = $desktop->karaokeSettings();
                $settings = array_intersect_key($previous,array_flip(['songs','images']));
                if (array_key_exists('songs',$data) || array_key_exists('images',$data)) {
                    $settings = KaraokeLibrary::settings($fm,$userId,$data + $previous);
                }
                $playback = array_intersect_key($data,array_flip(['waitMinutes','difficulty','scoreEnabled','controlsHideSeconds']))
                    + $previous;
                if (!is_int($playback['waitMinutes']) || $playback['waitMinutes'] < 0 || $playback['waitMinutes'] > 120 ||
                    !is_int($playback['difficulty']) || $playback['difficulty'] < 1 || $playback['difficulty'] > 5 ||
                    !is_bool($playback['scoreEnabled']) || !is_int($playback['controlsHideSeconds']) ||
                    $playback['controlsHideSeconds'] < 0 || $playback['controlsHideSeconds'] > 120) {
                    throw new FileManagerException('Informe opções válidas de espera e pontuação.',400);
                }
                $settings += array_intersect_key($playback,array_flip(['waitMinutes','difficulty','scoreEnabled','controlsHideSeconds']));
                $settings['downloadSite'] = KaraokeLibrary::downloadSite($data['downloadSite'] ?? $previous['downloadSite']);
                $desktop->saveKaraokeSettings($settings);
            }
            echo json_encode(['ok'=>true,'settings'=>$settings],JSON_THROW_ON_ERROR);
            break;
        }

        case 'karaokeFolders': {
            needAdmin();
            $fm->selectLibraryFolders('karaoke');
            $path = (string)($_GET['path'] ?? '');
            echo json_encode(['ok'=>true] + AppLibraryFolders::folders($fm,$userId,$path),
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'karaokeLibrary': {
            $settings = $desktopAccess->karaokeSettings();
            $library = KaraokeLibrary::listing($fm,$userId,$settings);
            $library['playback'] = array_intersect_key($settings,array_flip(['waitMinutes','difficulty','scoreEnabled','controlsHideSeconds']));
            $library['catalog'] = (object)MusicCatalog::tracksForFolder(Database::connect($DB),'karaoke',
                $library['songInfo']['path'] ?? '',$library['songs']);
            $library['downloadSite'] = $settings['downloadSite'];
            $library['youtube'] = MusicCatalog::youtubeForFolder(Database::connect($DB),$library['songInfo']['path'] ?? '');
            echo json_encode(['ok'=>true] + $library,JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'musicLookup': {
            $metadata = MusicCatalog::fields(jsonPost());
            session_write_close();
            echo json_encode(['ok'=>true] + MusicLookup::discogs($metadata['artist'],$metadata['title']),
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'karaokeYoutubePreview': {
            $data=jsonPost();
            session_write_close();
            echo json_encode(['ok'=>true,'downloadEnabled'=>KaraokeYoutubeDownload::available()] + KaraokeYoutube::preview($data['url'] ?? null),
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'karaokeYoutubeDownload': {
            $data=jsonPost();
            if (($data['authorized'] ?? false)!==true) {
                throw new FileManagerException('Confirme a autorização para baixar e armazenar este vídeo.',403);
            }
            $metadata=MusicCatalog::fields($data);
            $folder=$desktopAccess->karaokeSettings()['songs'];
            if ($folder==='') throw new FileManagerException('Configure a pasta de músicas do Karaokê.',400);
            $fm->transferPath($folder,$userId,true);
            $catalog=new MusicCatalog(Database::connect($DB));
            session_write_close();
            $result=KaraokeYoutubeDownload::store((string)($data['id'] ?? ''),function (string $path) use ($DB,$catalog,$fm,$userId,$folder,$metadata,&$storageLock): array {
                $storageLock=fopen($DB.'.storage.lock','c');
                if ($storageLock===false || !flock($storageLock,LOCK_EX)) {
                    throw new FileManagerException('Não foi possível bloquear o armazenamento.',503);
                }
                return $catalog->importDownloadedYoutube($fm,$userId,$folder,$metadata,$path);
            });
            echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
            break;
        }

        case 'karaokeYoutubeImport': {
            $data=jsonPost();
            $folder=$desktopAccess->karaokeSettings()['songs'];
            if ($folder==='') throw new FileManagerException('Configure a pasta de músicas do Karaokê.',400);
            $catalog=new MusicCatalog(Database::connect($DB));
            echo json_encode(['ok'=>true] + $catalog->importYoutube($fm,$userId,$folder,$data['items'] ?? null),JSON_THROW_ON_ERROR);
            break;
        }

        case 'karaokeLocalReplace':
        case 'karaokeYoutubeReplace': {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
                ($_SERVER['HTTP_X_PHPFILEMAN'] ?? '') !== 'upload' ||
                !str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''),'multipart/form-data;')) {
                throw new FileManagerException('Envie um arquivo pelo formulário de substituição.',415);
            }
            $folder=$desktopAccess->karaokeSettings()['songs'];
            if ($folder==='') throw new FileManagerException('Configure a pasta de músicas do Karaokê.',400);
            $db=Database::connect($DB);
            if ($action==='karaokeLocalReplace') {
                needAdmin();
                if (($_POST['confirmed'] ?? '') !== 'yes') {
                    throw new FileManagerException('Confirme a substituição do arquivo local.',400);
                }
                $saved=MusicCatalog::replaceLocal($db,$fm,$userId,$folder,$_POST['source'] ?? null,$_FILES['file'] ?? []);
            } else {
                $catalog=new MusicCatalog($db);
                $saved=$catalog->replaceYoutube($fm,$userId,$folder,$_POST['source'] ?? null,$_FILES['file'] ?? []);
            }
            echo json_encode(['ok'=>true]+$saved,JSON_THROW_ON_ERROR);
            break;
        }

        case 'karaokeTrackDelete': {
            $data=adminJson();
            $name=$data['name'] ?? null;
            $code=$data['code'] ?? null;
            if (!is_string($name) || !is_bool($data['youtube'] ?? null) ||
                !is_string($code) || !preg_match('/^([0-9]{6})-/D',$name,$matches) ||
                $matches[1]!==$code || ($data['confirmed'] ?? null)!==true) {
                throw new FileManagerException('Confirme a exclusão com o código da faixa.',400);
            }
            $folder=$desktopAccess->karaokeSettings()['songs'];
            if ($folder==='') throw new FileManagerException('Configure a pasta de músicas do Karaokê.',400);
            MusicCatalog::removeKaraoke(Database::connect($DB),$fm,$userId,$folder,$name,$data['youtube']);
            echo json_encode(['ok'=>true],JSON_THROW_ON_ERROR);
            break;
        }

        case 'karaokeImport': {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
                ($_SERVER['HTTP_X_PHPFILEMAN'] ?? '') !== 'upload' ||
                !str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''),'multipart/form-data;')) {
                throw new FileManagerException('Envie o arquivo e os dados da música pelo formulário de importação.',415);
            }
            $folder = $desktopAccess->karaokeSettings()['songs'];
            if ($folder === '') throw new FileManagerException('Configure a pasta de músicas do Karaokê.',400);
            $catalog = new MusicCatalog(Database::connect($DB));
            $saved = $catalog->importKaraoke($fm,$userId,$folder,$_POST,$_FILES['file'] ?? []);
            echo json_encode(['ok'=>true] + $saved,JSON_THROW_ON_ERROR);
            break;
        }

        case 'karaokeMedia': {
            $kind = (string)($_GET['kind'] ?? '');
            $path = KaraokeLibrary::media($fm,$userId,$desktopAccess->karaokeSettings(),$kind,(string)($_GET['name'] ?? ''));
            session_write_close();
            $extension = strtolower(pathinfo($path,PATHINFO_EXTENSION));
            if ($kind === 'images' || $extension === 'mp4') {
                $fm->sendPreview($path,$userId,($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD',$_SERVER['HTTP_RANGE'] ?? null);
            } elseif (in_array($extension,['mk1','st3'],true)) {
                KaraokeLibrary::sendLegacyMidi($fm->realPathFor($path,$userId));
            } else {
                $fm->sendDownload($path,$userId);
            }
            break;
        }

        case 'calculatorQuote': {
            session_write_close();
            $quote = CalculatorRates::quote((string)($_GET['from'] ?? ''),(string)($_GET['to'] ?? ''));
            echo json_encode(['ok'=>true] + $quote);
            break;
        }

        case 'webAppsList':
        case 'webAppsAdmin':
        case 'webAppsDiscover': {
            require_once dirname(__DIR__) . '/src/WebAppCatalog.php';
            if ($action === 'webAppsList') {
                needLogin();
                if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') throw new FileManagerException('Método inválido.',405);
                $catalog = new WebAppCatalog(Database::connect($DB));
                $result = ['apps'=>$catalog->apps()];
            } elseif ($action === 'webAppsDiscover') {
                $data = adminJson();
                session_write_close();
                $result = ['suggestion'=>WebAppCatalog::discover($data['url'] ?? null)];
            } else {
                needAdmin();
                $catalog = new WebAppCatalog(Database::connect($DB));
                if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                    $data = adminJson();
                    if (($data['mode'] ?? '') === 'delete') $catalog->remove($data['id'] ?? null);
                    else $catalog->save($data);
                }
                $result = ['apps'=>$catalog->apps()];
            }
            echo json_encode(['ok'=>true] + $result,JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'terminalConfig':
        case 'terminalTicket':
        case 'terminalRenew': {
            needAdmin();
            require_once dirname(__DIR__) . '/src/TerminalAccess.php';
            $settings = TerminalAccess::settings();
            if ($action === 'terminalConfig') {
                echo json_encode(['ok'=>true,'enabled'=>$settings !== [],
                    'socketPath'=>$settings['webSocketPath'] ?? null,'targets'=>(object)TerminalAccess::targets($settings)],JSON_THROW_ON_ERROR);
                break;
            }
            $data = adminJson();
            if ($settings === []) throw new FileManagerException('O terminal está desativado no servidor.',503);
            TerminalAccess::requireOrigin($settings);
            if ($action === 'terminalTicket') {
                if (!is_string($data['target'] ?? null)) throw new FileManagerException('Escolha um destino.',400);
                confirmAccountPassword($auth,$userId,$data);
                if (($data['password'] ?? '') === 'admin123') throw new FileManagerException('Altere a senha padrão do administrador antes de usar o terminal.',403);
                $result = TerminalAccess::issue($settings,$userId,$data['target']);
            } else {
                if (!is_string($data['grant'] ?? null)) throw new FileManagerException('Sessão do terminal inválida.',400);
                $result = TerminalAccess::renew($settings,$userId,$data['grant']);
            }
            echo json_encode(['ok'=>true] + $result,JSON_THROW_ON_ERROR);
            break;
        }

        case 'systemMonitorSettings': {
            needAdmin();
            $desktop = new DesktopSettings(Database::connect($DB));
            $targets = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
                ? $desktop->monitorTargets() : $desktop->saveMonitorTargets(adminJson()['targets'] ?? null);
            echo json_encode(['ok'=>true,'targets'=>$targets],JSON_THROW_ON_ERROR);
            break;
        }

        case 'systemMonitor': {
            needLogin();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') throw new FileManagerException('Método não permitido.',405);
            $view = $_GET['view'] ?? 'overview';
            if (!in_array($view,['overview','quotas','storage'],true)) throw new FileManagerException('Visão inválida.',400);
            $admin = Auth::isAdmin();
            if ($view === 'storage') needAdmin();
            $username = Auth::username();
            session_write_close();
            require_once dirname(__DIR__) . '/src/SystemMonitor.php';
            $monitor = new SystemMonitor($fm,Database::connect($DB));
            $result = ['admin'=>$admin];
            if ($view === 'overview') {
                $result['metrics'] = $monitor->overview($admin);
            } elseif ($view === 'storage') {
                $result += $monitor->storage((new DesktopSettings(Database::connect($DB)))->monitorTargets());
            } else {
                $page = 1;
                $pages = 1;
                if ($admin) {
                    $query = $_GET['q'] ?? '';
                    if (!is_string($query) || strlen($query) > 160) throw new FileManagerException('Busca inválida.',400);
                    $page = filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    if ($page === false) throw new FileManagerException('Página inválida.',400);
                    $users = array_values(array_filter($auth->listUsers(true),static fn(array $user): bool =>
                        stripos($user['username'],trim($query)) !== false));
                    $pages = max(1,(int)ceil(count($users)/10));
                    $page = min($page,$pages);
                    $users = array_slice($users,($page-1)*10,10);
                } else {
                    $users = [['id'=>$userId,'username'=>$username,'deleted'=>false]];
                }
                $result += ['users'=>$monitor->userQuotas($users),'page'=>$page,'pages'=>$pages];
            }
            echo json_encode(['ok'=>true] + $result,JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'desktopWallpaperPublic':
        case 'desktopWallpaperImage': {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') throw new FileManagerException('Método não permitido.',405);
            session_write_close();
            $desktop = new DesktopSettings(Database::connect($DB));
            if ($action === 'desktopWallpaperPublic') {
                echo json_encode(['ok'=>true] + $desktop->publicWallpaperSettings(),JSON_THROW_ON_ERROR);
            } else {
                $name = $_GET['name'] ?? null;
                if (!is_string($name)) throw new FileManagerException('Imagem de fundo indisponível.',404);
                $file = $desktop->wallpaper($name);
                header('Content-Type: ' . $file['mime']);
                header('Content-Length: ' . $file['size']);
                header('X-Content-Type-Options: nosniff');
                readfile($file['path']);
            }
            break;
        }

        case 'desktopWallpaperSettings': {
            needAdmin();
            $desktop = new DesktopSettings(Database::connect($DB));
            $settings = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
                ? $desktop->wallpaperSettings() : $desktop->saveWallpaperSettings(adminJson());
            echo json_encode(['ok'=>true,'settings'=>$settings,'status'=>$desktop->wallpaperStatus($settings)],JSON_THROW_ON_ERROR);
            break;
        }

        case 'desktopAppearance': {
            needLogin();
            $desktop = new DesktopSettings(Database::connect($DB));
            $settings = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
                ? $desktop->appearance($userId)
                : $desktop->saveAppearance($userId, jsonPost());
            echo json_encode(['ok'=>true,'settings'=>$settings]);
            break;
        }

        case 'desktopPermissions': {
            needAdmin();
            $read = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
            $data = $read ? $_GET : jsonPost();
            $target = filter_var($data['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$target || $auth->activeIdentity($target) === null) {
                throw new FileManagerException('Usuário ativo não encontrado.',404);
            }
            $desktop = new DesktopSettings(Database::connect($DB));
            $blocked = $read ? $desktop->blocked($target) : $desktop->saveBlocked($target,$data['blocked'] ?? null);
            echo json_encode(['ok'=>true,'apps'=>DesktopSettings::APPS,'blocked'=>$blocked,'own'=>$target===$userId]);
            break;
        }


        // ---------------- sessão ----------------
        case 'login': {
            $b = body();
            $user = $auth->credentials((string)($b['username'] ?? ''), (string)($b['password'] ?? ''));
            unset($_SESSION['totpAuth']);
            if ($user === null) {
                throw new FileManagerException('Usuário ou senha inválidos.', 401);
            }
            if (beginSignIn($auth, $DB, $user)) {
                echo json_encode(['ok' => true, 'requiresSecondFactor' => true]);
                break;
            }
            echo json_encode(['ok' => true, 'user' => Auth::username(), 'isAdmin' => Auth::isAdmin(),
                'requiresPasswordChange' => $auth->pendingPasswordChange()]);
            break;
        }

        case 'resetUserPassword': {
            needAdmin();
            $data = jsonPost();
            $target = filter_var($data['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$target) throw new FileManagerException('Selecione um usuário.',400);
            confirmAccountPassword($auth,$userId,$data);
            $auth->resetPassword($target);
            if ($target === $userId) $auth->logout();
            echo json_encode(['ok'=>true,'own'=>$target===$userId]);
            break;
        }

        case 'completePasswordChange': {
            $data = jsonPost();
            $auth->completePasswordChange($data['password'] ?? null);
            echo json_encode(['ok'=>true,'user'=>Auth::username(),'isAdmin'=>Auth::isAdmin()]);
            break;
        }

        case 'contacts': {
            needLogin();
            $read = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
            $data = $read ? $_GET : jsonPost();
            session_write_close();
            $db = Database::connect($DB);
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                throw new FileManagerException('Ative o MySQL como banco do PHPDesktopAiR para usar Contatos.', 503);
            }
            $contacts = new Contacts($db, $userId);
            echo json_encode(['ok'=>true] + $contacts->dispatch((string)($data['operation'] ?? ''),$data,$read), JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'mail': {
            needLogin();
            $read = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
            $data = $read ? $_GET : jsonPost();
            $operation = (string)($data['operation'] ?? 'status');
            if ($read || $operation !== 'connect') session_write_close();
            $mail = new MailApp(Database::connect($DB), $userId);
            if ($read && $operation === 'attachment') {
                $attachment = $mail->attachment((string)($data['account'] ?? ''), (string)($data['folder'] ?? 'INBOX'),
                    (int)($data['uid'] ?? 0), (int)($data['index'] ?? -1));
                $filename = rawurlencode(substr(str_replace(["\r","\n","/", "\\"], '_', $attachment['name']), 0, 240));
                header('Content-Type: application/octet-stream');
                header('X-Content-Type-Options: nosniff');
                header("Content-Disposition: attachment; filename=anexo; filename*=UTF-8''" . $filename);
                echo $attachment['content'];
                break;
            }
            echo json_encode(['ok'=>true] + $mail->dispatch($operation, $data, $read), JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'calendar': {
            needLogin();
            $data = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' ? $_GET : jsonPost();
            $calendar = new Calendar(Database::connect($DB), $userId);
            $provider = (string)($data['provider'] ?? 'local');
            $operation = $data['operation'] ?? 'status';
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                session_write_close();
                $result = $operation === 'list'
                    ? ['events' => $calendar->listing($provider, $data)]
                    : $calendar->status();
            } elseif (in_array($operation, ['connect', 'disconnect'], true)) {
                $result = ['url' => $calendar->authorize($provider, $operation, (string)($data['account'] ?? ''))];
            } else {
                $calendar->mutate($provider, $data);
                $result = [];
            }
            echo json_encode(['ok' => true] + $result, JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'googleStart': {
            $config = GoogleIdentity::config();
            if ($config === null) throw new FileManagerException('O login com Google ainda não foi configurado.', 404);
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
                confirmAccountPassword($auth, $userId, jsonPost());
                if ((new GoogleIdentity(Database::connect($DB)))->linked($userId)) {
                    throw new FileManagerException('Já existe uma conta Google vinculada.', 409);
                }
                echo json_encode(['ok' => true, 'url' => GoogleIdentity::begin($config, $userId)]);
                break;
            }
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || $userId !== null) {
                throw new FileManagerException('Use o menu da conta para vincular o Google.', 400);
            }
            unset($_SESSION['totpAuth']);
            header('Location: ' . GoogleIdentity::begin($config, null), true, 303);
            break;
        }

        case 'googleDriveAccess': {
            needLogin();
            $config = GoogleIdentity::config();
            if ($config === null) throw new FileManagerException('Configure a integração com Google primeiro.', 404);
            $db = Database::connect($DB);
            $linked = (new GoogleIdentity($db))->linked($userId) !== null;
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                $authorization = GoogleDrive::authorization($userId, $db);
                echo json_encode(['ok' => true, 'linked' => $linked, 'connected' => $authorization !== null,
                    'access' => $authorization === null ? null : ($authorization['access'] ?? 'RO')]);
                break;
            }
            $data = jsonPost();
            if (($data['operation'] ?? null) === 'disconnect') {
                (new CloudConnection($db, $userId, 'google'))->forget();
                unset($_SESSION['googleDrive'], $_SESSION['googleFlow']);
                echo json_encode(['ok' => true]);
                break;
            }
            if (!$linked || ($data['operation'] ?? null) !== 'connect') {
                throw new FileManagerException('Vincule a conta Google antes de autorizar o Drive.', 403);
            }
            $access = $data['access'] ?? 'RO';
            if (!in_array($access, ['RO', 'RW'], true)) {
                throw new FileManagerException('Escolha o nível de acesso ao Drive.', 400);
            }
            echo json_encode(['ok' => true, 'url' => GoogleIdentity::begin($config, $userId, $access)]);
            break;
        }

        case 'googleCallback': {
            header('Referrer-Policy: no-referrer');
            if (MailOAuth::matches('google', $_GET)) {
                try {
                    needLogin();
                    (new DesktopSettings(Database::connect($DB)))->requireAccess($userId, 'mail');
                    [$profile, $email, $credentials] = MailOAuth::complete($userId, $_GET);
                    (new MailApp(Database::connect($DB), $userId))->saveAccount($profile, $email, $credentials);
                    $_SESSION['mailNotice'] = ['text'=>'Conta de e-mail conectada.', 'error'=>false];
                } catch (Throwable $error) {
                    $_SESSION['mailNotice'] = ['text'=>$error instanceof FileManagerException
                        ? $error->getMessage() : 'Falha ao conectar a conta de e-mail.', 'error'=>true];
                }
                header('Location: ../index.html#mail', true, 303);
                break;
            }
            $calendarFlow = ($_SESSION['googleFlow']['drive'] ?? null) === 'CAL';
            try {
                $config = GoogleIdentity::config();
                if ($config === null) throw new FileManagerException('O login com Google ainda não foi configurado.', 404);
                $profile = GoogleIdentity::complete($config, $userId, $_GET);
                $google = new GoogleIdentity(Database::connect($DB));
                if ($calendarFlow && isset($profile['drive'])) {
                    if ($userId === null || $auth->validateSession() !== $userId) {
                        throw new FileManagerException('A sessão expirou. Entre novamente.', 401);
                    }
                    (new DesktopSettings(Database::connect($DB)))->requireAccess($userId, 'calendar');
                    (new CalendarAccounts(Database::connect($DB), $userId))->save('google', $profile['drive']);
                    $_SESSION['googleNotice'] = ['text' => 'Conta de calendário conectada.', 'error' => false];
                } elseif (isset($profile['drive'])) {
                    if ($userId === null || $auth->validateSession() !== $userId
                        || !$google->matches($userId, $profile['sub'])) {
                        throw new FileManagerException('Autorize o Drive usando a conta Google já vinculada.', 403);
                    }
                    (new CloudConnection(Database::connect($DB), $userId, 'google'))->save($profile['drive']);
                    unset($_SESSION['googleDrive']);
                    $_SESSION['googleNotice'] = ['text' => 'Google Drive disponível na raiz virtual.', 'error' => false];
                } elseif ($userId !== null) {
                    if ($auth->validateSession() !== $userId) {
                        throw new FileManagerException('A sessão expirou. Entre novamente.', 401);
                    }
                    try {
                        $google->link($userId, $profile);
                    } catch (PDOException $e) {
                        if ($e->getCode() !== '23000') throw $e;
                        throw new FileManagerException('Uma das contas já está vinculada.', 409);
                    }
                    $_SESSION['googleNotice'] = ['text' => 'Conta Google vinculada.', 'error' => false];
                } else {
                    $owner = $google->owner($profile);
                    $identity = $owner === null ? null : $auth->activeIdentity($owner);
                    if ($identity === null) {
                        throw new FileManagerException('Entre com sua conta local e vincule o Google no menu da conta.', 403);
                    }
                    if (beginSignIn($auth, $DB, $identity)) {
                        $_SESSION['totpAuth']['googleSubject'] = $profile['sub'];
                    }
                }
            } catch (Throwable $e) {
                $_SESSION['googleNotice'] = [
                    'text' => $e instanceof FileManagerException ? $e->getMessage() : 'Falha ao confirmar a conta Google.',
                    'error' => true,
                ];
            }
            header('Location: ../index.html' . ($calendarFlow ? '#calendar' : ''), true, 303);
            break;
        }

        case 'googleAccount': {
            needLogin();
            $google = new GoogleIdentity(Database::connect($DB));
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                echo json_encode(['ok' => true, 'linked' => $google->linked($userId) !== null,
                    'enabled' => GoogleIdentity::config() !== null]);
                break;
            }
            confirmAccountPassword($auth, $userId, jsonPost());
            $google->unlink($userId);
            (new CloudConnection(Database::connect($DB), $userId, 'google', true))->forget();
            (new CloudConnection(Database::connect($DB), $userId, 'google'))->forget();
            unset($_SESSION['googleFlow'], $_SESSION['googleDrive']);
            echo json_encode(['ok' => true]);
            break;
        }

        case 'microsoftStart': {
            $config = MicrosoftIdentity::config();
            if ($config === null) throw new FileManagerException('Configure o login da Microsoft primeiro.', 404);
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || $userId !== null) {
                throw new FileManagerException('Use o menu da conta para vincular a Microsoft.', 400);
            }
            unset($_SESSION['totpAuth']);
            header('Location: ' . MicrosoftIdentity::begin($config, null), true, 303);
            break;
        }

        case 'microsoftAccount':
        case 'oneDriveAccess': {
            needLogin();
            $config = MicrosoftIdentity::config();
            if ($config === null) throw new FileManagerException('Configure a integração com Microsoft primeiro.', 404);
            $db = Database::connect($DB);
            $microsoft = new MicrosoftIdentity($db);
            $linked = $microsoft->linked($userId) !== null;
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                $authorization = $linked ? OneDrive::authorization($userId, $db, $config) : null;
                echo json_encode(['ok' => true, 'linked' => $linked, 'connected' => $authorization !== null,
                    'access' => $authorization === null ? null : ($authorization['access'] ?? 'RO')]);
                break;
            }
            $data = jsonPost();
            $operation = $data['operation'] ?? null;
            if ($action === 'microsoftAccount') {
                confirmAccountPassword($auth, $userId, $data);
                if ($operation === 'unlink' && $linked) {
                    $microsoft->unlink($userId);
                    (new CloudConnection($db, $userId, 'microsoft', true))->forget();
                    (new CloudConnection($db, $userId, 'microsoft'))->forget();
                    unset($_SESSION['oneDrive'], $_SESSION['microsoftFlow']);
                    echo json_encode(['ok' => true]);
                    break;
                }
                if ($operation === 'link' && !$linked) {
                    echo json_encode(['ok' => true, 'url' => MicrosoftIdentity::begin($config, $userId)]);
                    break;
                }
            } else {
                if ($operation === 'disconnect') {
                    (new CloudConnection($db, $userId, 'microsoft'))->forget();
                    unset($_SESSION['oneDrive'], $_SESSION['microsoftFlow']);
                    echo json_encode(['ok' => true]);
                    break;
                }
                if ($operation === 'connect' && $linked) {
                    $access = $data['access'] ?? 'RO';
                    if (!in_array($access, ['RO', 'RW'], true)) {
                        throw new FileManagerException('Escolha o nível de acesso ao OneDrive.', 400);
                    }
                    echo json_encode(['ok' => true, 'url' => MicrosoftIdentity::begin($config, $userId, $access)]);
                    break;
                }
            }
            throw new FileManagerException('A operação não está disponível para o estado atual da conta Microsoft.', 409);
        }

        case 'microsoftCallback': {
            header('Referrer-Policy: no-referrer');
            if (MailOAuth::matches('microsoft', $_GET)) {
                try {
                    needLogin();
                    (new DesktopSettings(Database::connect($DB)))->requireAccess($userId, 'mail');
                    [$profile, $email, $credentials] = MailOAuth::complete($userId, $_GET);
                    (new MailApp(Database::connect($DB), $userId))->saveAccount($profile, $email, $credentials);
                    $_SESSION['mailNotice'] = ['text'=>'Conta de e-mail conectada.', 'error'=>false];
                } catch (Throwable $error) {
                    $_SESSION['mailNotice'] = ['text'=>$error instanceof FileManagerException
                        ? $error->getMessage() : 'Falha ao conectar a conta de e-mail.', 'error'=>true];
                }
                header('Location: ../index.html#mail', true, 303);
                break;
            }
            $calendarFlow = ($_SESSION['microsoftFlow']['drive'] ?? null) === 'CAL';
            try {
                $config = MicrosoftIdentity::config();
                if ($config === null) throw new FileManagerException('O login da Microsoft ainda não foi configurado.', 404);
                $identity = MicrosoftIdentity::complete($config, $userId, $_GET);
                $microsoft = new MicrosoftIdentity(Database::connect($DB));
                $subject = $identity['subject'];
                if ($userId !== null && $auth->validateSession() !== $userId) {
                    throw new FileManagerException('A sessão expirou. Entre novamente.', 401);
                }
                if ($calendarFlow && isset($identity['drive'])) {
                    if ($userId === null || $auth->validateSession() !== $userId) {
                        throw new FileManagerException('A sessão expirou. Entre novamente.', 401);
                    }
                    (new DesktopSettings(Database::connect($DB)))->requireAccess($userId, 'calendar');
                    (new CalendarAccounts(Database::connect($DB), $userId))->save('microsoft', $identity['drive']);
                    $_SESSION['microsoftNotice'] = ['text' => 'Conta de calendário conectada.', 'error' => false];
                } elseif (isset($identity['drive'])) {
                    if ($userId === null || $microsoft->linked($userId) !== $subject) {
                        throw new FileManagerException('Autorize o OneDrive com a conta Microsoft já vinculada.', 403);
                    }
                    (new CloudConnection(Database::connect($DB), $userId, 'microsoft'))->save($identity['drive']);
                    unset($_SESSION['oneDrive']);
                    $_SESSION['microsoftNotice'] = ['text' => 'OneDrive disponível na raiz virtual.', 'error' => false];
                } elseif ($userId !== null) {
                    try {
                        $microsoft->link($userId, $subject);
                    } catch (PDOException $e) {
                        if ((string)$e->getCode() !== '23000') throw $e;
                        throw new FileManagerException('Uma das contas já está vinculada.', 409);
                    }
                    $_SESSION['microsoftNotice'] = ['text' => 'Conta Microsoft vinculada.', 'error' => false];
                } else {
                    $owner = $microsoft->owner($subject);
                    $account = $owner === null ? null : $auth->activeIdentity($owner);
                    if ($account === null) {
                        throw new FileManagerException('Entre com sua conta local e vincule a Microsoft no menu da conta.', 403);
                    }
                    if (beginSignIn($auth, $DB, $account)) {
                        $_SESSION['totpAuth']['microsoftSubject'] = $subject;
                    }
                }
            } catch (Throwable $e) {
                $_SESSION['microsoftNotice'] = [
                    'text' => $e instanceof FileManagerException ? $e->getMessage() : 'Falha ao confirmar a conta Microsoft.',
                    'error' => true,
                ];
            }
            header('Location: ../index.html' . ($calendarFlow ? '#calendar' : ''), true, 303);
            break;
        }

        case 'loginSecondFactor': {
            $data = jsonPost();
            $pending = $_SESSION['totpAuth'] ?? null;
            if ($pending === null || $pending['expires'] < time()) {
                unset($_SESSION['totpAuth']);
                throw new FileManagerException('A confirmação expirou. Entre novamente.', 401);
            }
            $identity = $auth->activeIdentity((int)$pending['user']['id']);
            if ($identity === null || (int)$identity['session_version'] !== (int)$pending['user']['session_version']) {
                unset($_SESSION['totpAuth']);
                throw new FileManagerException('A sessão expirou. Entre novamente.', 401);
            }
            if (isset($pending['googleSubject'])
                && !(new GoogleIdentity(Database::connect($DB)))->matches((int)$identity['id'], $pending['googleSubject'])) {
                unset($_SESSION['totpAuth']);
                throw new FileManagerException('O vínculo com o Google foi removido. Entre novamente.', 401);
            }
            if (isset($pending['microsoftSubject'])
                && (new MicrosoftIdentity(Database::connect($DB)))->linked((int)$identity['id']) !== $pending['microsoftSubject']) {
                unset($_SESSION['totpAuth']);
                throw new FileManagerException('O vínculo com a Microsoft foi removido. Entre novamente.', 401);
            }
            $totp = new TwoFactor(Database::connect($DB));
            $code = is_string($data['code'] ?? null) ? $data['code'] : '';
            if (!$totp->verify((int)$identity['id'], $code)) {
                throw new FileManagerException('Código inválido ou já utilizado.', 401);
            }
            $auth->signIn($identity);
            echo json_encode(['ok' => true, 'user' => Auth::username(), 'isAdmin' => Auth::isAdmin(),
                'requiresPasswordChange' => $auth->pendingPasswordChange()]);
            break;
        }

        case 'listDavTokens': {
            needLogin();
            $tokens = new DavTokens($DB);
            echo json_encode(['ok' => true, 'tokens' => $tokens->list($userId)]);
            break;
        }

        case 'createDavToken': {
            needLogin();
            $data = jsonPost();
            $password = is_string($data['password'] ?? null) ? $data['password'] : '';
            $label = is_string($data['label'] ?? null) ? trim($data['label']) : '';
            if ($label === '' || strlen($label) > 100) {
                throw new FileManagerException('Informe um nome de até 100 bytes para a senha de aplicativo.', 400);
            }
            $identity = $auth->credentials(Auth::username(), $password);
            if ($identity === null) throw new FileManagerException('Senha atual inválida.', 401);
            $tokens = new DavTokens($DB);
            $secret = $tokens->create($identity, $label);
            http_response_code(201);
            echo json_encode(['ok' => true, 'secret' => $secret, 'username' => $identity['username']]);
            break;
        }

        case 'revokeDavToken': {
            needLogin();
            $data = jsonPost();
            $id = $data['id'] ?? null;
            $tokens = new DavTokens($DB);
            if (!is_int($id) || !$tokens->revoke($userId, $id)) {
                throw new FileManagerException('Senha de aplicativo não encontrada.', 404);
            }
            echo json_encode(['ok' => true]);
            break;
        }

        case 'twoFactorStatus': {
            needLogin();
            $totp = new TwoFactor(Database::connect($DB));
            echo json_encode(['ok' => true, 'enabled' => $totp->enabled($userId)]);
            break;
        }

        case 'beginTwoFactor':
        case 'disableTwoFactor': {
            needLogin();
            $data = jsonPost();
            $password = is_string($data['password'] ?? null) ? $data['password'] : '';
            if ($auth->credentials(Auth::username(), $password) === null) {
                throw new FileManagerException('Senha atual inválida.', 401);
            }
            $totp = new TwoFactor(Database::connect($DB));
            if ($action === 'disableTwoFactor') {
                $code = is_string($data['code'] ?? null) ? $data['code'] : '';
                if (!$totp->verify($userId, $code)) {
                    throw new FileManagerException('Código inválido ou já utilizado.', 401);
                }
                $totp->disable($userId);
                echo json_encode(['ok' => true]);
                break;
            }
            if ($totp->enabled($userId)) {
                throw new FileManagerException('O autenticador já está ativo.', 409);
            }
            $secret = TwoFactor::newSecret();
            $_SESSION['totpSetup'] = ['secret' => $secret, 'expires' => time() + 300, 'attempts' => 0];
            $text = TwoFactor::base32($secret);
            $uri = 'otpauth://totp/PHPDesktopAiR:' . rawurlencode(Auth::username())
                . '?secret=' . $text . '&issuer=PHPDesktopAiR&algorithm=SHA1&digits=6&period=30';
            echo json_encode(['ok' => true, 'secret' => $text, 'uri' => $uri]);
            break;
        }

        case 'confirmTwoFactor': {
            needLogin();
            $data = jsonPost();
            $pending = $_SESSION['totpSetup'] ?? null;
            if ($pending === null || $pending['expires'] < time() || $pending['attempts'] >= 5) {
                unset($_SESSION['totpSetup']);
                throw new FileManagerException('Cadastro expirado. Gere um novo QR Code.', 401);
            }
            $_SESSION['totpSetup']['attempts']++;
            $code = is_string($data['code'] ?? null) ? trim($data['code']) : '';
            $step = TwoFactor::matchStep($pending['secret'], $code);
            if ($step === null) throw new FileManagerException('Código do autenticador inválido.', 401);
            $totp = new TwoFactor(Database::connect($DB));
            if ($totp->enabled($userId)) throw new FileManagerException('O autenticador já está ativo.', 409);
            $codes = $totp->enable($userId, $pending['secret'], $step);
            unset($_SESSION['totpSetup']);
            echo json_encode(['ok' => true, 'recoveryCodes' => $codes]);
            break;
        }

        case 'logout': {
            $auth->logout();
            echo json_encode(['ok' => true]);
            break;
        }

        case 'me': {
            $googleStatus = GoogleIdentity::configuration()['status'];
            $microsoftStatus = MicrosoftIdentity::configuration()['status'];
            $notice = $_SESSION['googleNotice'] ?? null;
            $microsoftNotice = $_SESSION['microsoftNotice'] ?? null;
            $mailNotice = $_SESSION['mailNotice'] ?? null;
            unset($_SESSION['googleNotice'], $_SESSION['microsoftNotice'], $_SESSION['mailNotice']);
            echo json_encode([
                'ok'    => true,
                'user'  => Auth::username(),
                'isAdmin' => Auth::isAdmin(),
                'blockedApps' => $userId === null ? [] : (new DesktopSettings(Database::connect($DB)))->blocked($userId),
                'googleEnabled' => $googleStatus === 'ready',
                'googleStatus' => $googleStatus,
                'googleNotice' => $notice,
                'microsoftEnabled' => $microsoftStatus === 'ready',
                'microsoftStatus' => $microsoftStatus,
                'microsoftNotice' => $microsoftNotice,
                'mailNotice' => $mailNotice,
                'requiresSecondFactor' => ($_SESSION['totpAuth']['expires'] ?? 0) >= time(),
                'requiresPasswordChange' => $auth->pendingPasswordChange(),
            ]);
            break;
        }

        case 'ownProfile': {
            needLogin();
            $directory = $fm->accessDirectory();
            $google = GoogleIdentity::config() !== null
                ? (new GoogleIdentity(Database::connect($DB)))->linked($userId) : null;
            echo json_encode(['ok' => true, 'profile' => $directory->profile($userId),
                'avatar' => $directory->avatar($userId), 'google' => $google]);
            break;
        }

        case 'saveOwnProfile': {
            needLogin();
            $fm->accessDirectory()->saveContact($userId, contactFields(jsonPost()));
            echo json_encode(['ok' => true]);
            break;
        }

        case 'saveOwnAvatar': {
            needLogin();
            $data = jsonPost();
            if (!array_key_exists('avatar', $data)) throw new FileManagerException('Informe o avatar.', 400);
            if (($data['source'] ?? null) === 'google') {
                $google = new GoogleIdentity(Database::connect($DB));
                if (GoogleIdentity::config() === null || empty($google->linked($userId)['picture'])) {
                    throw new FileManagerException('A conta Google vinculada não tem uma foto disponível.', 400);
                }
                $google->selectPicture($userId, true);
                echo json_encode(['ok' => true]);
                break;
            }
            $avatar = avatarData($data['avatar']);
            $fm->accessDirectory()->saveAvatar($userId, $avatar);
            if (GoogleIdentity::config() !== null) {
                (new GoogleIdentity(Database::connect($DB)))->selectPicture($userId, false);
            }
            echo json_encode(['ok' => true, 'avatar' => $avatar]);
            break;
        }

        case 'adminWebDavSettings':
        case 'adminFtpSettings':
        case 'adminAdSettings': {
            needAdmin();
            $project = dirname(__DIR__);
            $remote = match ($action) {
                'adminWebDavSettings' => new RemoteDav($DB),
                'adminFtpSettings' => new RemoteFtp($DB),
                default => null,
            };
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                $config = $remote ? $remote->settings() : MediaAds::settings($project);
                echo json_encode(['ok' => true, 'config' => (object)$config]);
                break;
            }
            $data = jsonPost();
            if (!is_array($data['config'] ?? null) || count($data['config']) > 100) {
                throw new FileManagerException('Informe um objeto JSON de configuração válido.', 400);
            }
            if ($remote) $remote->saveSettings($data['config']);
            else MediaAds::saveSettings($project, $data['config']);
            echo json_encode(['ok' => true]);
            break;
        }

        case 'folderShare': {
            needLogin();
            $selected = $fm->folderRecipients((string)($_GET['path'] ?? ''), $userId);
            $users = [];
            foreach ($auth->listUsers() as $user) {
                if ($user['id'] !== $userId) {
                    $users[] = ['id' => $user['id'], 'username' => $user['username']];
                }
            }
            echo json_encode([
                'ok' => true, 'users' => $users, 'selected' => $selected,
                'groups' => $fm->accessDirectory()->groups(),
                'selectedGroups' => $fm->folderRecipientGroups((string)($_GET['path'] ?? ''), $userId),
            ]);
            break;
        }

        case 'saveFolderShare': {
            needLogin();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                header('Allow: POST');
                throw new FileManagerException('Use POST para salvar o compartilhamento.', 405);
            }
            $mime = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            if ($mime !== 'application/json') {
                throw new FileManagerException('Envie os dados em JSON.', 415);
            }
            $data = body();
            $recipients = $data['recipients'] ?? null;
            if (!is_array($recipients) || !is_string($data['path'] ?? null)) {
                throw new FileManagerException('Compartilhamento inválido.', 400);
            }
            $known = array_column($auth->listUsers(), 'id');
            foreach ($recipients as $id) {
                if ($id === $userId || !in_array($id, $known, true)) {
                    throw new FileManagerException('Destinatário inválido.', 400);
                }
            }
            $groups = $data['groups'] ?? null;
            if ($groups !== null) {
                if (!is_array($groups)) throw new FileManagerException('Seleção de grupos inválida.', 400);
                $known = array_column($fm->accessDirectory()->groups(), 'id');
                foreach ($groups as $group) {
                    if (!in_array($group, $known, true)) {
                        throw new FileManagerException('Grupo destinatário inválido.', 400);
                    }
                }
            }
            $fm->saveFolderRecipients($data['path'], $userId, array_unique($recipients),
                $groups === null ? null : array_unique($groups));
            echo json_encode(['ok' => true]);
            break;
        }

        case 'accessRules': {
            needAdmin();
            $read = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
            $data = $read ? $_GET : jsonPost();
            $id = filter_var($data['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $subject = $data['subject'] ?? '';
            if (!$id || !in_array($subject,['group','user'],true) ||
                ($subject==='group' && !in_array($id,array_column($fm->accessDirectory()->groups(),'id'),true)) ||
                ($subject==='user' && $auth->activeIdentity($id)===null)) {
                throw new FileManagerException('Grupo ou usuário ativo não encontrado.',404);
            }
            $db = Database::connect($DB);
            $desktop = new DesktopSettings($db);
            $rules = new AccessRules($db);
            $locations = $fm->permissionLocations();
            if (!$read) {
                if (!is_array($data['rules'] ?? null)) throw new FileManagerException('Permissões inválidas.',400);
                $rules->save($subject,$id,$data['rules'],array_column($locations,'id'));
            }
            $configured = $rules->configured($subject,$id);
            if ($subject==='user') $configured['app'] += array_fill_keys($desktop->legacyBlocked($id),'deny');
            echo json_encode(['ok'=>true,'apps'=>DesktopSettings::APPS,'locations'=>$locations,
                'rules'=>$configured,'blocked'=>$desktop->blocked($userId)],JSON_THROW_ON_ERROR);
            break;
        }

        case 'accessGroups': {
            needAdmin();
            $directory = $fm->accessDirectory();
            echo json_encode([
                'ok' => true, 'groups' => $directory->groups(),
                'locations' => $fm->groupEligibleLocations(), 'grants' => $directory->groupGrants(),
            ]);
            break;
        }

        case 'saveAccessGroup': {
            $data = adminJson();
            $directory = $fm->accessDirectory();
            $id = $data['id'] ?? null;
            if ($id !== null && !in_array($id, array_column($directory->groups(), 'id'), true)) {
                throw new FileManagerException('Grupo não encontrado.', 404);
            }
            $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
            $directory->saveGroup($id, $name);
            echo json_encode(['ok' => true]);
            break;
        }

        case 'saveGroupLocations': {
            $data = adminJson();
            $directory = $fm->accessDirectory();
            $id = $data['id'] ?? null;
            if (!in_array($id, array_column($directory->groups(), 'id'), true)) {
                throw new FileManagerException('Grupo não encontrado.', 404);
            }
            $locations = $data['locations'] ?? null;
            if (!is_array($locations)) throw new FileManagerException('Seleção inválida.', 400);
            $allowed = array_column($fm->groupEligibleLocations(), 'id');
            foreach ($locations as $location) {
                if (!is_string($location) || !in_array($location, $allowed, true)) {
                    throw new FileManagerException('Escolha apenas locais de grupo cadastrados no banco.', 400);
                }
            }
            $directory->setGroupLocations($id, array_unique($locations));
            echo json_encode(['ok' => true]);
            break;
        }

        case 'saveUserProfile': {
            $data = adminJson();
            $id = $data['id'] ?? null;
            if (!in_array($id, array_column($auth->listUsers(), 'id'), true)) {
                throw new FileManagerException('Usuário não encontrado.', 404);
            }
            $profile = contactFields($data);
            $directory = $fm->accessDirectory();
            $groups = $data['groupIds'] ?? null;
            if (!is_array($groups)) throw new FileManagerException('Seleção de grupos inválida.', 400);
            $allowed = array_column($directory->groups(), 'id');
            foreach ($groups as $group) {
                if (!in_array($group, $allowed, true)) throw new FileManagerException('Grupo não encontrado.', 400);
            }
            $directory->saveProfile($id, $profile, array_unique($groups));
            echo json_encode(['ok' => true]);
            break;
        }

        case 'setUserDeleted':
        case 'purgeUserHome': {
            $data = adminJson();
            $id = $data['id'] ?? null;
            $target = null;
            foreach ($auth->listUsers(true) as $user) {
                if ($user['id'] === $id) $target = $user;
            }
            if ($target === null) throw new FileManagerException('Conta não encontrada.', 404);
            if ($id === $userId) throw new FileManagerException('Você não pode marcar sua própria conta como excluída.', 403);
            if ($action === 'purgeUserHome') {
                $password = is_string($data['password'] ?? null) ? $data['password'] : '';
                if ($auth->credentials(Auth::username(), $password) === null
                    || ($data['confirmation'] ?? null) !== $target['username']) {
                    throw new FileManagerException('Confira a senha de administrador e o nome da conta.', 403);
                }
                $removed = $fm->purgeDeletedUserHome($id);
                (new MediaShares($DB, $fm))->revokeHomeLinks($id);
                echo json_encode(['ok' => true, 'removed' => $removed]);
                break;
            }
            if (!is_bool($data['deleted'] ?? null)) {
                throw new FileManagerException('Informe a situação da conta.', 400);
            }
            $auth->setDeleted($id, $data['deleted']);
            echo json_encode(['ok' => true]);
            break;
        }

        case 'listUsers': {
            needAdmin();
            $limits = $fm->userHomeLimits();
            $directory = $fm->accessDirectory();
            $profiles = $directory->profiles();
            $users = [];
            foreach ($auth->listUsers(true) as $user) {
                $limit = $limits[$user['id']] ?? null;
                $users[] = $user + ['quotaKB' => $limit === null ? null : (int)$limit]
                    + ($profiles[$user['id']] ?? []) + ['groupIds' => []];
            }
            echo json_encode(['ok' => true, 'users' => $users, 'groups' => $directory->groups()]);
            break;
        }

        case 'setUserQuota': {
            needAdmin();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                header('Allow: POST');
                throw new FileManagerException('Use POST para atualizar a cota.', 405);
            }
            $mime = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            if ($mime !== 'application/json') {
                throw new FileManagerException('Envie os dados em JSON.', 415);
            }
            $data = body();
            $id = $data['id'] ?? null;
            $limit = $data['quotaKB'] ?? null;
            if (!is_int($id) || !in_array($id, array_column($auth->listUsers(), 'id'), true)) {
                throw new FileManagerException('Usuário não encontrado.', 404);
            }
            if (!array_key_exists('quotaKB', $data) || ($limit !== null &&
                (!is_int($limit) || $limit < 1 || $limit > intdiv(PHP_INT_MAX, 1024)))) {
                throw new FileManagerException('Informe uma cota válida em KiB ou use ilimitada.', 400);
            }
            $fm->setUserHomeLimit($id, $limit);
            echo json_encode(['ok' => true]);
            break;
        }

        case 'createUser': {
            needAdmin();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                header('Allow: POST');
                throw new FileManagerException('Use POST para cadastrar usuários.', 405);
            }
            $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            if ($contentType !== 'application/json') {
                throw new FileManagerException('Envie os dados em JSON.', 415);
            }

            $data = body();
            $username = is_string($data['username'] ?? null) ? trim($data['username']) : '';
            $password = $data['password'] ?? null;
            $isAdmin = $data['isAdmin'] ?? false;
            if (!preg_match('/^[\p{L}\p{N}_.@-]{1,64}$/uD', $username)) {
                throw new FileManagerException('Use até 64 letras, números ou caracteres _.@- no usuário.', 400);
            }
            if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72
                || str_contains($password, "\0")) {
                throw new FileManagerException('A senha deve ter de 8 a 72 bytes e ser válida.', 400);
            }
            if (!is_bool($isAdmin)) {
                throw new FileManagerException('Perfil inválido.', 400);
            }

            try {
                $id = $auth->createUser($username, $password, $isAdmin, [$fm, 'ensureUserHome']);
            } catch (PDOException $e) {
                if (in_array((int)($e->errorInfo[1] ?? 0), [19, 1062], true)) {
                    throw new FileManagerException('Esse nome de usuário já está em uso.', 409);
                }
                throw $e;
            }
            http_response_code(201);
            echo json_encode(['ok' => true, 'user' => [
                'id' => $id,
                'username' => $username,
                'isAdmin' => $isAdmin,
            ]]);
            break;
        }

        // ---------------- raiz virtual ----------------
        case 'remoteDavMounts':
        case 'remoteFtpMounts': {
            needLogin();
            $remote = $action === 'remoteFtpMounts' ? new RemoteFtp($DB) : new RemoteDav($DB);
            echo json_encode(['ok' => true, 'servers' => $remote->availableServers(), 'mounts' => $remote->mounts($userId)]);
            break;
        }

        case 'addRemoteDav':
        case 'removeRemoteDav':
        case 'addRemoteFtp':
        case 'removeRemoteFtp': {
            needLogin();
            $data = jsonPost();
            $remote = str_ends_with($action, 'Ftp') ? new RemoteFtp($DB) : new RemoteDav($DB);
            if (str_starts_with($action, 'remove')) {
                if (!is_string($data['id'] ?? null)) throw new FileManagerException('Conexão inválida.', 400);
                $remote->remove($userId, $data['id']);
            } else {
                foreach (['server', 'name', 'username', 'password'] as $field) {
                    if (!is_string($data[$field] ?? null)) throw new FileManagerException('Conexão inválida.', 400);
                }
                $remote->add($userId, $data['server'], trim($data['name']), $data['username'], $data['password']);
            }
            echo json_encode(['ok' => true]);
            break;
        }

        case 'locations': {
            needLogin();
            $locs = [];
            foreach ($fm->getVisibleLocations($userId) as $l) {
                $locs[] = $l->toArray() + [
                    'quota' => $fm->getQuota($l, false),
                    'receivedShare' => $l->userID !== null && $l->userID !== $userId,
                ];
            }
            $dav = new RemoteDav($DB);
            $locs = array_merge($locs, $dav->mounts($userId), (new RemoteFtp($DB))->mounts($userId));
            if (GoogleIdentity::config() !== null && ($authorization = GoogleDrive::authorization($userId, Database::connect($DB))) !== null) {
                $locs[] = GoogleDrive::mount($authorization);
            }
            $microsoftConfig = MicrosoftIdentity::config();
            if ($microsoftConfig !== null && ($authorization = OneDrive::authorization($userId, Database::connect($DB), $microsoftConfig)) !== null) {
                $locs[] = OneDrive::mount($authorization);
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
                        'receivedShare' => $l->userID !== null && $l->userID !== $userId,
                        'canShare' => $l->userID === $userId,
                        'quota'    => $fm->getQuota($l, false),
                    ];
                }
                $dav = new RemoteDav($DB);
                $mounts = array_merge($dav->mounts($userId), (new RemoteFtp($DB))->mounts($userId));
                if (GoogleIdentity::config() !== null && ($authorization = GoogleDrive::authorization($userId, Database::connect($DB))) !== null) {
                    $mounts[] = GoogleDrive::mount($authorization);
                }
                $microsoftConfig = MicrosoftIdentity::config();
                if ($microsoftConfig !== null && ($authorization = OneDrive::authorization($userId, Database::connect($DB), $microsoftConfig)) !== null) {
                    $mounts[] = OneDrive::mount($authorization);
                }
                foreach ($mounts as $mount) {
                    $items[] = [
                        'name' => $mount['name'], 'vpath' => '/' . $mount['id'], 'isDir' => true,
                        'size' => null, 'mtime' => null, 'readable' => true, 'writable' => $mount['access'] === 'RW',
                        'remote' => true, 'mount' => $mount,
                    ];
                }
                echo json_encode(['ok' => true, 'vpath' => '/', 'items' => $items, 'virtualRoot' => true]);
                break;
            }
            if (RemoteFtp::contains($vpath)) {
                session_write_close();
                echo json_encode(['ok' => true, 'remote' => true] + (new RemoteFtp($DB))->listing($userId, $vpath));
            } elseif (OneDrive::contains($vpath)) {
                $oneDrive = OneDrive::open($userId, Database::connect($DB));
                session_write_close();
                echo json_encode(['ok' => true, 'remote' => true] + $oneDrive->listing($vpath));
            } elseif (GoogleDrive::contains($vpath)) {
                $drive = GoogleDrive::open($userId, Database::connect($DB));
                session_write_close();
                echo json_encode(['ok' => true, 'remote' => true] + $drive->listing($vpath));
            } elseif (RemoteDav::isRemotePath($vpath)) {
                session_write_close();
                echo json_encode(['ok' => true, 'remote' => true] + (new RemoteDav($DB))->listing($userId, $vpath));
            } else {
                echo json_encode(['ok' => true] + $fm->listDir($vpath, $userId));
            }
            break;
        }

        // ---------------- operações ----------------
        case 'setFolderIcon':
        case 'mkdir': {
            needLogin();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                header('Allow: POST');
                throw new FileManagerException('Use POST para atualizar a pasta.', 405);
            }
            $mime = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            // Requer JSON quando a operação inclui alterações no ícone.
            $b = body();
            $icon = $b['icon'] ?? null;
            if (($action === 'setFolderIcon' || array_key_exists('icon', $b)) && $mime !== 'application/json') {
                throw new FileManagerException('Envie os dados em JSON.', 415);
            }
            if (!is_string($b['path'] ?? null) || ($icon !== null && !is_string($icon))) {
                throw new FileManagerException('Dados da pasta inválidos.', 400);
            }
            if ($action === 'mkdir' && (OneDrive::contains($b['path']) || GoogleDrive::contains($b['path']) || RemoteDav::isRemotePath($b['path']))) {
                jsonPost();
                if (is_resource($storageLock)) {
                    fclose($storageLock);
                    $storageLock = null;
                }
                if (OneDrive::contains($b['path'])) {
                    $drive = OneDrive::open($userId, Database::connect($DB));
                    session_write_close();
                    $drive->makeDirectory($b['path']);
                } elseif (GoogleDrive::contains($b['path'])) {
                    $drive = GoogleDrive::open($userId, Database::connect($DB));
                    session_write_close();
                    $drive->makeDirectory($b['path']);
                } else {
                    session_write_close();
                    (new RemoteDav($DB))->makeDirectory($userId, $b['path']);
                }
                echo json_encode(['ok' => true]);
                break;
            }
            if ($action === 'setFolderIcon') {
                $fm->setFolderIcon($b['path'], $icon, $userId);
                echo json_encode(['ok' => true]);
            } else {
                echo json_encode($fm->mkdir($b['path'], $userId, $icon));
            }
            break;
        }

        case 'delete':
        case 'rename': {
            needLogin();
            $b = body();
            $path = (string)($b['path'] ?? '');
            $name = (string)($b['name'] ?? '');
            $rename = $action === 'rename';
            if (OneDrive::contains($path) || GoogleDrive::contains($path) || RemoteDav::isRemotePath($path)) {
                jsonPost();
                if (is_resource($storageLock)) {
                    fclose($storageLock);
                    $storageLock = null;
                }
                if (OneDrive::contains($path)) {
                    $drive = OneDrive::open($userId, Database::connect($DB));
                    session_write_close();
                    if ($rename) $drive->renameItem($path, $name);
                    else $drive->deleteItem($path);
                } elseif (GoogleDrive::contains($path)) {
                    $drive = GoogleDrive::open($userId, Database::connect($DB));
                    session_write_close();
                    if ($rename) $drive->renameItem($path, $name);
                    else $drive->deleteItem($path);
                } else {
                    session_write_close();
                    $dav = new RemoteDav($DB);
                    if ($rename) $dav->renameItem($userId, $path, $name);
                    else $dav->deleteItem($userId, $path);
                }
                echo json_encode(['ok' => true]);
                break;
            }
            echo json_encode($rename ? $fm->rename($path, $name, $userId) : $fm->remove($path, $userId));
            break;
        }

        case 'copy':
        case 'move': {
            needLogin();
            $data = jsonPost();
            $from = $data['path'] ?? null;
            $to = $data['to'] ?? null;
            if (!is_string($from) || !is_string($to) || $from === '' || $to === '') {
                throw new FileManagerException('Informe a origem e a pasta de destino.', 400);
            }
            $fromFtp = RemoteFtp::contains($from);
            if (RemoteFtp::contains($to) || ($fromFtp && $action === 'move')) {
                throw new FileManagerException('As conexões FTP/SFTP estão disponíveis para leitura e cópia de saída.', 403);
            }
            $fromOneDrive = OneDrive::contains($from);
            $toOneDrive = OneDrive::contains($to);
            $fromDrive = GoogleDrive::contains($from);
            $toDrive = GoogleDrive::contains($to);
            $fromDav = RemoteDav::isRemotePath($from);
            $toDav = RemoteDav::isRemotePath($to);
            if ($fromDrive || $toDrive || $fromDav || $toDav || $fromOneDrive || $toOneDrive || $fromFtp) {
                $sameDrive = $fromDrive && $toDrive;
                $sameDav = $fromDav && $toDav && explode('/', $from)[1] === explode('/', $to)[1];
                $bothRemote = ($fromDrive || $fromDav || $fromOneDrive || $fromFtp) && ($toDrive || $toDav || $toOneDrive);
                if ($bothRemote && is_resource($storageLock)) {
                    fclose($storageLock);
                    $storageLock = null;
                }
                $drive = ($fromDrive || $toDrive) ? GoogleDrive::open($userId, Database::connect($DB)) : null;
                $oneDrive = ($fromOneDrive || $toOneDrive) ? OneDrive::open($userId, Database::connect($DB)) : null;
                $ftp = $fromFtp ? new RemoteFtp($DB) : null;
                session_write_close();
                @set_time_limit(240);
                $move = $action === 'move';
                if ($sameDrive) {
                    $result = $drive->transferItem($from, $to, $move);
                } elseif ($move && $fromOneDrive && $toOneDrive) {
                    $result = $oneDrive->moveItem($from, $to);
                } else {
                    $dav = new RemoteDav($DB);
                    $result = $sameDav ? $dav->transferItem($userId, $from, $to, $move)
                        : (new CrossLocationTransfer($fm, $dav, $drive, $userId, $oneDrive, $ftp))->run($from, $to, $move);
                }
                echo json_encode($result);
                break;
            }
            $result = $action === 'copy' ? $fm->copyItem($from, $to, $userId) : $fm->move($from, $to, $userId);
            echo json_encode($result);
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
            if (OneDrive::contains($dir) || GoogleDrive::contains($dir) || RemoteDav::isRemotePath($dir)) {
                if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_PHPFILEMAN'] ?? '') !== 'upload') {
                    throw new FileManagerException('Use o formulário do PHPDesktopAiR para enviar arquivos ao local remoto.', 403);
                }
                if (is_resource($storageLock)) {
                    fclose($storageLock);
                    $storageLock = null;
                }
                if (OneDrive::contains($dir)) {
                    $drive = OneDrive::open($userId, Database::connect($DB));
                    session_write_close();
                    @set_time_limit(150);
                    $result = $drive->upload($dir, $_FILES['file']);
                } elseif (GoogleDrive::contains($dir)) {
                    $drive = GoogleDrive::open($userId, Database::connect($DB));
                    session_write_close();
                    $result = $drive->upload($dir, $_FILES['file']);
                } else {
                    session_write_close();
                    $result = (new RemoteDav($DB))->upload($userId, $dir, $_FILES['file']);
                }
                echo json_encode(['ok' => true] + $result);
                break;
            }
            echo json_encode(['ok' => true] + $fm->upload($dir, $_FILES['file'], $userId));
            break;
        }

        case 'officeSettings': {
            needLogin();
            $file = dirname(__DIR__) . '/config/office.local.json';
            $settings = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
            $editorPath = $settings['editor_path'] ?? '';
            if (!is_string($editorPath) || ($editorPath !== '' &&
                preg_match('~^/[A-Za-z0-9_/-]+$~D', $editorPath) !== 1) ||
                str_contains($editorPath, '//')) {
                throw new FileManagerException('Caminho do editor inválido em config/office.local.json.', 500);
            }
            $portable = is_file(dirname(__DIR__) . '/public/vendor/office/phpfileman-office.html');
            if ($portable) $editorPath = 'vendor/office/phpfileman-office.html';
            $path = (string)($_GET['path'] ?? '');
            $local = $path !== '' && !OneDrive::contains($path) && !GoogleDrive::contains($path)
                && !RemoteDav::isRemotePath($path) && !RemoteFtp::contains($path);
            $version = $editorPath !== '' && $local
                ? $fm->officeVersion($path, $userId)
                : ['hash' => null];
            echo json_encode(['ok' => true, 'editorPath' => $editorPath] + $version);
            break;
        }

        case 'imageSettings': {
            needLogin();
            $path = (string)($_GET['path'] ?? '');
            $local = $path !== '' && !OneDrive::contains($path) && !GoogleDrive::contains($path)
                && !RemoteDav::isRemotePath($path) && !RemoteFtp::contains($path);
            $editorPath = is_file(dirname(__DIR__) . '/public/vendor/minipaint/index.html')
                ? 'vendor/minipaint/index.html' : '';
            $hash = $editorPath && $local ? $fm->imageVersion($path, $userId) : null;
            echo json_encode(['ok' => true, 'editorPath' => $editorPath, 'hash' => $hash]);
            break;
        }

        case 'writeImageCopy':
        case 'writeImage': {
            needLogin();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
                ($_SERVER['HTTP_X_PHPFILEMAN'] ?? '') !== 'image-save') {
                throw new FileManagerException('Use o editor integrado para salvar imagens.', 403);
            }
            $path = $_POST['path'] ?? null;
            $hash = $_POST['hash'] ?? null;
            if (!is_string($path) || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                throw new FileManagerException('Envio inválido. Confira o limite de upload do PHP.', 400);
            }
            echo json_encode(['ok' => true] + $fm->writeImage($path, $_FILES['document'] ?? [], $hash, $userId, $action === 'writeImageCopy'));
            break;
        }

        case 'writeImageAs':
        case 'writeOfficeAs': {
            needLogin();
            $image = $action === 'writeImageAs';
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
                ($_SERVER['HTTP_X_PHPFILEMAN'] ?? '') !== ($image ? 'image-save' : 'office-save')) {
                throw new FileManagerException('Use o editor integrado para salvar o arquivo.', 403);
            }
            $dir = $_POST['directory'] ?? null;
            $name = $_POST['name'] ?? null;
            $format = $_POST['format'] ?? null;
            if (!is_string($dir) || $dir === '/' || !is_string($name) || !is_string($format) ||
                !str_starts_with($dir, '/') || $name === '' || str_contains($name, '/') ||
                str_contains($name, chr(92)) || preg_match('/[\x00-\x1F]/', $name) ||
                strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $format) {
                throw new FileManagerException('Informe uma pasta e um nome compatível com o formato do arquivo.', 400);
            }
            $file = $_FILES['document'] ?? [];
            if ($image) $fm->validateImageUpload($file, $format);
            else $fm->validateOfficeUpload($file, $format);
            $file['name'] = $name;
            $hash = hash_file('sha256', $file['tmp_name']);
            if ($hash === false) throw new FileManagerException('Não foi possível identificar a versão do arquivo.', 500);

            if (RemoteFtp::contains($dir)) {
                throw new FileManagerException('Este local não recebe arquivos pelo editor.', 403);
            }
            $remote = OneDrive::contains($dir) || GoogleDrive::contains($dir) || RemoteDav::isRemotePath($dir);
            if ($remote) {
                if (is_resource($storageLock)) {
                    fclose($storageLock);
                    $storageLock = null;
                }
                if (OneDrive::contains($dir)) {
                    $drive = OneDrive::open($userId, Database::connect($DB));
                    session_write_close();
                    $saved = $drive->upload($dir, $file);
                } elseif (GoogleDrive::contains($dir)) {
                    $drive = GoogleDrive::open($userId, Database::connect($DB));
                    session_write_close();
                    $saved = $drive->upload($dir, $file);
                } else {
                    session_write_close();
                    $saved = (new RemoteDav($DB))->upload($userId, $dir, $file);
                }
            } else {
                $fm->transferPath($dir, $userId, true);
                $saved = $fm->upload($dir, $file, $userId);
            }
            echo json_encode(['ok' => true, 'hash' => $hash, 'remote' => $remote] + $saved);
            break;
        }

        case 'writeOfficeCopy':
        case 'writeOffice': {
            needLogin();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
                ($_SERVER['HTTP_X_PHPFILEMAN'] ?? '') !== 'office-save') {
                throw new FileManagerException('Use o editor integrado para salvar documentos.', 403);
            }
            $path = $_POST['path'] ?? null;
            $hash = $_POST['hash'] ?? null;
            if (!is_string($path) || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                throw new FileManagerException('Envio inválido. Confira o limite de upload do PHP.', 400);
            }
            $copy = $action === 'writeOfficeCopy';
            echo json_encode(['ok' => true] + $fm->writeOffice($path, $_FILES['document'] ?? [], $hash, $userId, $copy));
            break;
        }

        case 'readCode': {
            needLogin();
            $legacyCsv = ($_GET['legacyCsv'] ?? '') === '1';
            $path = (string)($_GET['path'] ?? '');
            if (!GoogleDrive::contains($path) && !OneDrive::contains($path)
                && !RemoteDav::isRemotePath($path) && !RemoteFtp::contains($path)) {
                echo json_encode(['ok' => true] + $fm->readCode($path, $userId, $legacyCsv));
                break;
            }
            $drive = GoogleDrive::contains($path) ? GoogleDrive::open($userId, Database::connect($DB)) : null;
            $oneDrive = OneDrive::contains($path) ? OneDrive::open($userId, Database::connect($DB)) : null;
            session_write_close();
            $output = tmpfile();
            if ($output === false) throw new FileManagerException('Não foi possível preparar a leitura remota.', 500);
            try {
                $limit = FileManager::CODE_LIMIT;
                if ($drive !== null) $drive->fetchTransferFile($path, $output, $limit);
                elseif ($oneDrive !== null) $oneDrive->fetchTransferFile($path, $output, $limit);
                elseif (RemoteDav::isRemotePath($path)) (new RemoteDav($DB))->fetchTransferFile($userId, $path, $output, $limit);
                else (new RemoteFtp($DB))->fetchTransferFile($userId, $path, $output, $limit);
                rewind($output);
                $content = stream_get_contents($output, $limit + 1);
                if ($content === false) throw new FileManagerException('Não foi possível ler o arquivo remoto.', 500);
                echo json_encode(['ok' => true] + FileManager::codeContent($content, false, $legacyCsv));
            } finally {
                fclose($output);
            }
            break;
        }

        case 'writeCodeCopy':
        case 'writeCode': {
            needLogin();
            $input = jsonPost();
            if (!is_string($input['path'] ?? null) || !is_string($input['content'] ?? null)
                || !is_string($input['hash'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $input['hash']) !== 1) {
                throw new FileManagerException('Dados de edição inválidos.', 400);
            }
            echo json_encode(['ok' => true] + $fm->writeCode($input['path'], $input['content'], $input['hash'], $userId, $action === 'writeCodeCopy'));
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

        case 'archiveInspect': {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !is_string($_GET['path'] ?? null)) {
                throw new FileManagerException('Informe o arquivo ZIP.',400);
            }
            session_write_close();
            echo json_encode(['ok'=>true] + $fm->inspectZip($_GET['path'],$userId),JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            break;
        }

        case 'archiveCreate':
        case 'archiveExtract':
        case 'createTextNote': {
            $data = jsonPost();
            $directory = $data['directory'] ?? null;
            $name = $data['name'] ?? null;
            if (!is_string($directory) || !is_string($name) || strlen($name) > 240) {
                throw new FileManagerException('Informe a pasta e o nome de destino.',400);
            }
            session_write_close();
            if ($action === 'archiveCreate' && is_array($data['paths'] ?? null)) {
                $result = ['path'=>$fm->saveZip($data['paths'],$directory,$name,$userId)];
            } elseif ($action === 'archiveExtract' && is_string($data['path'] ?? null)) {
                $result = ['path'=>$fm->unpackZip($data['path'],$directory,$name,$userId)];
            } elseif ($action === 'createTextNote' && is_string($data['content'] ?? null)) {
                $result = $fm->createTextNote($directory,$name,$data['content'],$userId);
            } else {
                throw new FileManagerException('Dados de origem inválidos.',400);
            }
            echo json_encode(['ok'=>true] + $result,JSON_THROW_ON_ERROR);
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

        case 'listMediaShares':
        case 'createMediaShare':
        case 'revokeMediaShare': {
            needLogin();
            $shares = new MediaShares($DB, $fm);
            if ($action === 'listMediaShares') {
                echo json_encode(['ok' => true, 'shares' => $shares->list($userId)]);
                break;
            }
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                header('Allow: POST');
                throw new FileManagerException('Use POST para alterar links.', 405);
            }
            $mime = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            if ($mime !== 'application/json') {
                throw new FileManagerException('Envie os dados em JSON.', 415);
            }
            $b = body();
            if ($action === 'revokeMediaShare') {
                $shares->revoke($userId, (string)($b['token'] ?? ''));
                echo json_encode(['ok' => true]);
                break;
            }
            if (!is_array($b['paths'] ?? null)) {
                throw new FileManagerException('Seleção inválida.', 400);
            }
            http_response_code(201);
            echo json_encode(['ok' => true, 'share' => $shares->create($userId, $b['paths'])]);
            break;
        }

        case 'publicShare':
        case 'publicMedia': {
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            if ($method !== 'GET' && $method !== 'HEAD') {
                header('Allow: GET, HEAD');
                throw new FileManagerException('Método inválido para este link.', 405);
            }
            header('Referrer-Policy: no-referrer');
            $token = $_GET['key'] ?? '';
            if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
                throw new FileManagerException('Link indisponível ou revogado.', 404);
            }
            $shares = new MediaShares($DB, $fm);
            if ($action === 'publicShare') {
                echo json_encode(['ok' => true, 'ads' => (object)MediaAds::load(dirname(__DIR__))] + $shares->describe($token));
                break;
            }
            $index = filter_var($_GET['item'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($index === false) {
                throw new FileManagerException('Mídia indisponível.', 404);
            }
            $range = $method === 'HEAD' || isset($_SERVER['HTTP_IF_RANGE'])
                ? null : ($_SERVER['HTTP_RANGE'] ?? null);
            $shares->stream($token, $index, $method === 'HEAD', $range);
            break;
        }

        case 'preview': {
            needLogin();
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            if ($method !== 'GET' && $method !== 'HEAD') {
                header('Allow: GET, HEAD');
                throw new FileManagerException('Método inválido para visualizar arquivos.', 405);
            }
            $path = (string)($_GET['path'] ?? '');
            if (OneDrive::contains($path) || GoogleDrive::contains($path)
                || RemoteDav::isRemotePath($path) || RemoteFtp::contains($path)) {
                if ($method !== 'GET') {
                    header('Allow: GET');
                    throw new FileManagerException('Use GET para solicitar uma prévia remota.', 405);
                }
                $drive = GoogleDrive::contains($path) ? GoogleDrive::open($userId, Database::connect($DB)) : null;
                $oneDrive = OneDrive::contains($path) ? OneDrive::open($userId, Database::connect($DB)) : null;
                session_write_close();
                @set_time_limit(100);
                RemotePreview::send(static function ($output, int $limit) use ($drive, $oneDrive, $DB, $userId, $path): void {
                    if ($drive !== null) $drive->fetchPreviewFile($path, $output, $limit);
                    elseif ($oneDrive !== null) $oneDrive->fetchTransferFile($path, $output, $limit);
                    elseif (RemoteDav::isRemotePath($path)) (new RemoteDav($DB))->fetchTransferFile($userId, $path, $output, $limit);
                    else (new RemoteFtp($DB))->fetchTransferFile($userId, $path, $output, $limit);
                });
                break;
            }
            $range = $method === 'HEAD' || isset($_SERVER['HTTP_IF_RANGE'])
                ? null : ($_SERVER['HTTP_RANGE'] ?? null);
            session_write_close();
            $fm->sendPreview($path, $userId, $method === 'HEAD', $range);
            break;
        }

        case 'download': {
            needLogin();
            $path = (string)($_GET['path'] ?? '');
            if (RemoteFtp::contains($path)) {
                session_write_close();
                (new RemoteFtp($DB))->download($userId, $path);
            } elseif (OneDrive::contains($path)) {
                $oneDrive = OneDrive::open($userId, Database::connect($DB));
                session_write_close();
                $oneDrive->download($path);
            } elseif (GoogleDrive::contains($path)) {
                $drive = GoogleDrive::open($userId, Database::connect($DB));
                session_write_close();
                $drive->download($path);
            } elseif (RemoteDav::isRemotePath($path)) {
                session_write_close();
                (new RemoteDav($DB))->download($userId, $path);
            } else {
                $fm->sendDownload($path, $userId);
            }
            break;
        }

        // ---------------- administração de locais ----------------
        case 'locationSettings': {
            needAdmin();
            echo json_encode(['ok' => true, 'locations' => $fm->listLocationSettings(),
                'users' => $auth->listUsers(), 'types' => $fm->locationTypes()->list(), 'typeApps' => LocationTypes::APPS]);
            break;
        }

        case 'saveLocationType':
        case 'deleteLocationType':
        case 'assignLocationType': {
            $input = adminJson();
            if ($action === 'saveLocationType') $fm->locationTypes()->save($input);
            elseif ($action === 'deleteLocationType') $fm->locationTypes()->remove($input['id'] ?? null);
            else $fm->assignLocationType(is_string($input['id'] ?? null) ? $input['id'] : '',$input['type'] ?? null);
            echo json_encode(['ok'=>true]);
            break;
        }

        case 'addLocation': {
            needAdmin();
            $b = body();
            $selected = $b['selectedUsers'] ?? null;
            if ($selected !== null) {
                if (!is_array($selected)) throw new FileManagerException('Usuários selecionados inválidos.', 400);
                $known = array_column($auth->listUsers(), 'id');
                foreach ($selected as $id) {
                    if (!in_array($id, $known, true)) throw new FileManagerException('Usuário não encontrado.', 400);
                }
            }
            $loc = $fm->addLocation([
                'id'          => $b['id'] ?? '',
                'name'        => $b['name'] ?? ($b['id'] ?? ''),
                'type'        => $b['type'] ?? 'local',
                'path'        => $b['path'] ?? '',
                'pathWindows' => $b['pathWindows'] ?? null,
                'pathUnix'    => $b['pathUnix'] ?? null,
                'sharedWith'  => $b['sharedWith'] ?? [],
                'selectedUsers' => $selected === null ? null : array_values(array_unique($selected)),
                'access'      => $b['access'] ?? 'RO',
                'shared'      => !empty($b['shared']),
                'groupOnly'   => isset($b['groupOnly']) ? (bool)$b['groupOnly'] : null,
                'userID'      => $b['userID'] ?? null,
                'limitKB'     => $b['limitKB'] ?? null,
                'ownerUserID' => $b['ownerUserID'] ?? null,
            ]);
            echo json_encode(['ok' => true, 'location' => $loc->toArray()]);
            break;
        }

        case 'removeLocation': {
            needAdmin();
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
    $throttled = $e instanceof RuntimeException && $e->getCode() === 429;
    http_response_code($throttled ? 429 : 500);
    $message = $publicShare ? 'Erro interno.' : 'Erro interno: ' . $e->getMessage();
    echo json_encode(['ok' => false, 'error' => $throttled ? $e->getMessage() : $message]);
} finally {
    if (is_resource($storageLock)) fclose($storageLock);
}
