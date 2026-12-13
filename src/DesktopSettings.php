<?php
declare(strict_types=1);

require_once __DIR__ . '/AccessRules.php';

final class DesktopSettings
{
    public const APPS = [
        'files' => 'Gerenciador de Arquivos',
        'monitor' => 'Monitor do Sistema',
        'terminal' => 'Terminal',
        'web-apps' => 'Aplicativos WEB',
        'mail' => 'E-mail',
        'calendar' => 'Calendário',
        'contacts' => 'Contatos',
        'calculator' => 'Calculadora',
        'karaoke' => 'Karaokê',
        'music' => 'Música',
        'games' => 'Emuladores',
        'lhasa' => 'Aventura do Lhasa no Nepal',
        'video-library' => 'Central de Vídeos',
        'video-vod' => 'VOD da Central de Vídeos',
        'video-tv' => 'TV da Central de Vídeos',
        'office' => 'Office',
        'code' => 'Editor de texto e tabelas CSV',
        'paint' => 'Paint',
        'media' => 'Visualizador de imagens, PDF e mídia',
    ];

    private const ACTIONS = [
        'files' => ['locations','list','download','zip','archiveInspect','archiveCreate','archiveExtract','upload','copy','move','delete','rename','mkdir','setFolderIcon',
            'folderShare','saveFolderShare','listMediaShares','createMediaShare','revokeMediaShare'],
        'monitor' => ['systemMonitor'],
        'games' => ['gamesCatalog','gamesRom','gamesBios','gamesCover'],
        'terminal' => ['terminalConfig','terminalTicket','terminalRenew'],
        'web-apps' => ['webAppsList'],
        'mail' => ['mail'],
        'calculator' => ['calculatorQuote'],
        'karaoke' => ['karaokeLibrary','karaokeTrackDelete','karaokeMedia','karaokeImport','musicLookup','karaokeYoutubePreview','karaokeYoutubeImport','karaokeYoutubeDownload','karaokeYoutubeReplace','karaokeLocalReplace'],
        'music' => ['musicLibrary','musicStream','musicCover','musicDownload','musicTrackTags','musicSaveTrackTags','musicPersonalFolder','musicPersonalFolders','musicCollection','musicLyrics','musicTrackArtwork'],
        'video-library' => ['videoHome','videoCatalog','videoArtwork','videoStream','videoMetadataSave','videoMetadataLookup','videoVodCatalog','videoVodSource','videoTvRelay','videoTvProbe','videoTvSchedule','videoVodArtwork'],
        'calendar' => ['calendar'],
        'contacts' => ['contacts'],
        'office' => ['officeSettings','writeOffice','writeOfficeCopy','writeOfficeAs'],
        'code' => ['read','write','readCode','writeCode','writeCodeCopy','createTextNote'],
        'paint' => ['imageSettings','writeImage','writeImageCopy','writeImageAs'],
        'media' => ['preview'],
    ];

    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS desktop_settings (
            user_id BIGINT NOT NULL, setting VARCHAR(32) NOT NULL, payload MEDIUMTEXT NOT NULL,
            PRIMARY KEY (user_id,setting)
        )');
    }

    public static function applicationFor(string $action): ?string
    {
        foreach (self::ACTIONS as $app => $actions) {
            if (in_array($action, $actions, true)) return $app;
        }
        return null;
    }

    private function load(int $user, string $key): array
    {
        $query = $this->db->prepare('SELECT payload FROM desktop_settings WHERE user_id=? AND setting=?');
        $query->execute([$user,$key]);
        $value = $query->fetchColumn();
        return $value === false ? [] : json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    private function save(int $user, string $key, array $data): void
    {
        $query = $this->db->prepare('REPLACE INTO desktop_settings (user_id,setting,payload) VALUES (?,?,?)');
        $query->execute([$user,$key,json_encode($data,JSON_THROW_ON_ERROR)]);
    }

    public function monitorTargets(): array
    {
        return $this->load(0,'monitorTargets');
    }

    public function saveMonitorTargets(mixed $targets): array
    {
        if (!is_array($targets) || !array_is_list($targets) || count($targets) > 24) {
            throw new FileManagerException('Informe até 24 caminhos para monitorar.',400);
        }
        $clean = [];
        foreach ($targets as $target) {
            if (!is_array($target) || !is_string($target['name'] ?? null) || !is_string($target['path'] ?? null)
                || !is_string($target['aliasOf'] ?? null)) throw new FileManagerException('Caminho de monitoramento inválido.',400);
            $name = trim($target['name']);
            $path = str_replace('\\','/',trim($target['path']));
            $alias = strtoupper(rtrim(trim($target['aliasOf']),'/\\'));
            $absolute = preg_match('~^(?:[A-Z]:/|//[^/]+/[^/]+(?:/|$)|/(?!/))~i',$path);
            if (!$absolute || $name === '' || strlen($name) > 100 || strlen($path) > 1024
                || preg_match('/[\x00-\x1f\x7f]/',$path) || str_contains(substr($path,2),':')
                || ($alias !== '' && (!preg_match('/^[A-Z]:$/D',$alias) || !preg_match('~^[A-Z]:/$~iD',$path)))) {
                throw new FileManagerException('Informe um nome e um caminho absoluto. Para um alias, use a raiz da unidade e a letra de origem.',400);
            }
            $clean[] = ['name'=>$name,'path'=>$path,'aliasOf'=>$alias];
        }
        $this->save(0,'monitorTargets',$clean);
        return $clean;
    }

    public function wallpaperSettings(): array
    {
        return $this->load(0,'wallpapers') + ['folder'=>'','interval'=>30,'login'=>true,'desktop'=>true];
    }

    private static function wallpaperDirectory(string $folder): ?string
    {
        if ($folder !== '' && !preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D',$folder)) return null;
        $root = dirname(__DIR__) . '/data/wallpapers';
        if (is_link($root)) return null;
        $base = realpath($root);
        $path = realpath($root . ($folder === '' ? '' : '/' . $folder));
        if ($base === false || $path === false || !is_dir($path)) return null;
        return $path === $base || str_starts_with($path,$base . DIRECTORY_SEPARATOR) ? $path : null;
    }

    public function saveWallpaperSettings(array $data): array
    {
        $folder = $data['folder'] ?? null;
        $interval = $data['interval'] ?? null;
        $login = $data['login'] ?? null;
        $desktop = $data['desktop'] ?? null;
        if (!is_string($folder) || strlen($folder) > 160 || !is_int($interval) || $interval < 5 || $interval > 3600
            || !is_bool($login) || !is_bool($desktop)) {
            throw new FileManagerException('Informe uma pasta válida e um intervalo entre 5 e 3600 segundos.',400);
        }
        if ($folder !== '' && self::wallpaperDirectory($folder) === null) {
            throw new FileManagerException('A subpasta indicada não existe em data/wallpapers.',400);
        }
        $settings = compact('folder','interval','login','desktop');
        $this->save(0,'wallpapers',$settings);
        return $settings;
    }

    private static function wallpaperFile(string $directory,string $name): ?array
    {
        if (strlen($name) > 255 || strpbrk($name, "/\\:") !== false || preg_match('/[\x00-\x1f\x7f]/',$name) ||
            !preg_match('/^.+\.(?:jpe?g|png|webp)$/iuD',$name)) return null;
        $file = $directory . DIRECTORY_SEPARATOR . $name;
        if (is_link($file) || !is_file($file) || !is_readable($file)) return null;
        $size = @filesize($file);
        if (!$size || $size > 8 * 1024 * 1024) return null;
        $image = @getimagesize($file);
        if (!$image || !in_array($image['mime'],['image/jpeg','image/png','image/webp'],true)
            || $image[0] > 7680 || $image[1] > 7680) return null;
        return ['path'=>$file,'mime'=>$image['mime'],'size'=>$size];
    }

    private static function wallpaperCatalog(array $settings): array
    {
        $directory = self::wallpaperDirectory($settings['folder']);
        $handle = $directory === null ? false : @opendir($directory);
        if ($handle === false) return ['images'=>[],'available'=>false,'skipped'=>0];
        $files = [];
        $skipped = 0;
        try {
            while (($name = readdir($handle)) !== false && count($files) < 100) {
                if ($name === '.' || $name === '..' || is_dir($directory . DIRECTORY_SEPARATOR . $name)) continue;
                if (self::wallpaperFile($directory,$name) === null) $skipped++;
                else $files[] = $name;
            }
        } finally {
            closedir($handle);
        }
        return ['images'=>$files,'available'=>true,'skipped'=>$skipped];
    }

    public function wallpaperStatus(array $settings): array
    {
        $catalog = self::wallpaperCatalog($settings);
        return ['available'=>$catalog['available'],'count'=>count($catalog['images']),'skipped'=>$catalog['skipped']];
    }

    public function publicWallpaperSettings(): array
    {
        $settings = $this->wallpaperSettings();
        $images = $settings['login'] || $settings['desktop'] ? self::wallpaperCatalog($settings)['images'] : [];
        return ['images'=>$images,'interval'=>$settings['interval'],'login'=>$settings['login'],'desktop'=>$settings['desktop']];
    }

    public function wallpaper(string $name): array
    {
        $settings = $this->wallpaperSettings();
        $directory = self::wallpaperDirectory($settings['folder']);
        $file = $directory !== null && ($settings['login'] || $settings['desktop']) ? self::wallpaperFile($directory,$name) : null;
        if ($file === null) throw new FileManagerException('Imagem de fundo indisponível.',404);
        return $file;
    }

    public function karaokeSettings(): array
    {
        return $this->load(0,'karaoke') + ['songs'=>'','images'=>'','waitMinutes'=>5,'difficulty'=>3,'scoreEnabled'=>false,'controlsHideSeconds'=>5,'downloadSite'=>''];
    }

    public function saveKaraokeSettings(array $settings): void
    {
        $this->save(0,'karaoke',$settings);
    }

    public function gamesFolder(): string
    {
        return $this->load(0, 'games')['folder'] ?? '';
    }

    public function saveGamesFolder(string $folder): void
    {
        $this->save(0, 'games', ['folder'=>$folder]);
    }

    public function musicFolders(): array
    {
        $settings = $this->load(0, 'music');
        if (isset($settings['folders'])) return $settings['folders'];
        $legacy = $settings['folder'] ?? '';
        return $legacy === '' ? [] : [$legacy];
    }

    public function saveMusicFolders(array $folders): void
    {
        $this->save(0, 'music', ['folders'=>array_values($folders)]);
    }

    public function personalMusicFolder(int $user): string
    {
        return $this->load($user, 'music-folder')['folder'] ?? '';
    }

    public function savePersonalMusicFolder(int $user, string $folder): void
    {
        $this->save($user, 'music-folder', ['folder'=>$folder]);
    }

    public function musicRoots(int $user): array
    {
        $personal = $this->personalMusicFolder($user);
        return $personal === '' ? $this->musicFolders() : [...$this->musicFolders(), $personal];
    }

    public function musicCollection(int $user): array
    {
        return $this->load($user, 'music-collection') + ['favorites'=>[], 'playlists'=>[]];
    }

    public function saveMusicCollection(int $user, array $collection): void
    {
        $this->save($user, 'music-collection', $collection);
    }

    public function videoFolders(): array
    {
        return $this->load(0, 'video-folders') + array_fill_keys(array_keys(VideoLibrary::KINDS), '');
    }

    public function saveVideoFolders(array $folders): void
    {
        $this->save(0, 'video-folders', $folders);
    }

    public function tvEngine(): string
    {
        return ($this->load(0,'video-tv-engine')['engine'] ?? '') === 'videojs' ? 'videojs' : 'hlsjs';
    }

    public function saveTvEngine(mixed $engine): void
    {
        if (!in_array($engine,['hlsjs','videojs'],true)) {
            throw new FileManagerException('Selecione um motor de reprodução válido.',400);
        }
        $this->save(0,'video-tv-engine',['engine'=>$engine]);
    }

    public function xtreamServers(): array
    {
        return $this->load(0,'xtream-servers');
    }

    public function saveXtreamServers(mixed $input): array
    {
        if (!is_array($input) || count($input) > 20) throw new FileManagerException('Informe até 20 servidores Xtream Codes.',400);
        $servers = [];
        foreach ($input as $server) {
            $name = is_string($server['name'] ?? null) ? trim($server['name']) : '';
            $url = is_string($server['url'] ?? null) ? rtrim(trim($server['url']),'/') : '';
            $parts = parse_url($url);
            if (strlen($name) > 80 || strlen($url) > 300 || !$parts || empty($parts['host']) ||
                !in_array($parts['scheme'] ?? '', ['http','https'],true) ||
                array_intersect(array_keys($parts),['user','pass','query','fragment','path'])) {
                throw new FileManagerException('Informe um endereço HTTP ou HTTPS com porta opcional e um nome de até 80 caracteres.',400);
            }
            VideoVod::pinned($url);
            $servers[hash('sha256',$url)] = ['name'=>$name === '' ? $parts['host'] : $name,'url'=>$url];
        }
        $this->save(0,'xtream-servers',$servers);
        return $servers;
    }

    public function videoVod(): array
    {
        return $this->load(0, 'video-vod') + ['movies'=>[], 'series'=>[], 'channels'=>[], 'links'=>[], 'ignored'=>0, 'source'=>'', 'updated'=>null];
    }

    public function clearLegacyVideoVod(): void
    {
        $stmt = $this->db->prepare('DELETE FROM desktop_settings WHERE user_id=0 AND setting=?');
        $stmt->execute(['video-vod']);
    }

    public function canUseVideoSource(int $user, bool $administrator, string $kind): bool
    {
        $app = match ($kind) {
            'vod'=>'video-vod', 'tv'=>'video-tv',
            default=>throw new FileManagerException('Entrada de vídeo inválida.',400),
        };
        if (in_array($app,$this->blocked($user),true)) return false;
        return $administrator || ((new AccessRules($this->db))->effective($user,'app')[$app] ?? null) === 'allow';
    }

    public function legacyBlocked(int $user): array
    {
        return array_values(array_intersect($this->load($user,'blocked'),array_keys(self::APPS)));
    }

    public function blocked(int $user): array
    {
        $decisions = (new AccessRules($this->db))->effective($user,'app');
        return array_values(array_unique(array_merge($this->legacyBlocked($user),array_keys($decisions,'deny',true))));
    }

    public function requireAccess(int $user, string $app): void
    {
        if (in_array($app,$this->blocked($user),true)) {
            throw new FileManagerException('O administrador bloqueou seu acesso ao aplicativo '.self::APPS[$app].'.',403);
        }
    }

    public function saveBlocked(int $user, mixed $blocked): array
    {
        if (!is_array($blocked) || !array_is_list($blocked) || count($blocked)>count(self::APPS)) {
            throw new FileManagerException('Selecione os aplicativos que deseja bloquear.',400);
        }
        foreach ($blocked as $app) {
            if (!is_string($app) || !isset(self::APPS[$app])) {
                throw new FileManagerException('Aplicativo desconhecido.',400);
            }
        }
        $blocked = array_values(array_unique($blocked));
        $this->save($user,'blocked',$blocked);
        return $blocked;
    }

    private const COLOR_THEMES = [
        'default','mercado-livre','shopee','amazon','nubank','itau','ifood','magalu','whatsapp',
        'youtube','spotify','discord','bradesco','banco-do-brasil','globo','whatsapp-escuro','spotify-escuro',
        'facebook','windows-mce','youtube-escuro','flamengo','palmeiras','corinthians','sao-paulo',
        'atletico-mg', 'botafogo', 'cruzeiro', 'fluminense',
        'gremio', 'internacional', 'santos', 'vasco',
        'boca-juniors', 'celtic', 'fiorentina', 'liverpool',
        'figma-lavanda','figma-lago','figma-oliveiras','figma-melancia',
        'figma-trufa', 'figma-tinta', 'figma-deserto', 'figma-cacto',
        'figma-cerejeira', 'figma-limao', 'figma-manga', 'figma-chiclete',
        'figma-reacao', 'figma-selva-neon', 'figma-arte-pop', 'figma-neon-noir',
        'figma-cobalto', 'figma-joias', 'figma-luxo', 'figma-loft',
        'figma-luar', 'figma-menta', 'figma-mare', 'figma-tropical',
    ];

    public function appearance(int $user): array
    {
        $settings = $this->load($user,'appearance') + ['background'=>'sky','density'=>'comfortable','showCreate'=>true,'wallpaper'=>null,'colorTheme'=>'default'];
        if (!in_array($settings['colorTheme'],self::COLOR_THEMES,true)) {
            $settings['colorTheme'] = 'default';
        }
        return $settings;
    }

    public function saveAppearance(int $user, array $data): array
    {
        if (array_keys($data)===['colorTheme']) {
            if (!in_array($data['colorTheme'],self::COLOR_THEMES,true)) {
                throw new FileManagerException('Escolha um tema de cores válido.',400);
            }
            $settings = $this->appearance($user);
            $settings['colorTheme'] = $data['colorTheme'];
            $this->save($user,'appearance',$settings);
            return $settings;
        }
        $background = $data['background'] ?? null;
        $density = $data['density'] ?? null;
        $showCreate = $data['showCreate'] ?? null;
        $wallpaper = $data['wallpaper'] ?? null;
        $colorTheme = $data['colorTheme'] ?? $this->appearance($user)['colorTheme'];
        if (!in_array($background,['sky','forest','sand','night','custom'],true) ||
            !in_array($density,['comfortable','compact'],true) || !is_bool($showCreate) ||
            !in_array($colorTheme,self::COLOR_THEMES,true)) {
            throw new FileManagerException('Escolha opções válidas para a área de trabalho.',400);
        }
        if ($background === 'custom') {
            if (!is_string($wallpaper) || strlen($wallpaper)>1400000 ||
                !preg_match('~^data:(image/(?:png|jpeg|webp));base64,([A-Za-z0-9+/=]+)$~D',$wallpaper,$matches)) {
                throw new FileManagerException('Escolha uma imagem PNG, JPEG ou WebP de até 1 MiB.',400);
            }
            $bytes = base64_decode($matches[2],true);
            $info = $bytes === false ? false : @getimagesizefromstring($bytes);
            if (!$info || strlen($bytes)>1048576 || $info['mime']!==$matches[1] || max($info[0],$info[1])>4096) {
                throw new FileManagerException('A imagem deve ter até 1 MiB e 4096 pixels por lado.',400);
            }
            $wallpaper = 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
        } else {
            $wallpaper = null;
        }
        $settings = compact('background','density','showCreate','wallpaper','colorTheme');
        $this->save($user,'appearance',$settings);
        return $settings;
    }
}
