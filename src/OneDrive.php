<?php
declare(strict_types=1);

final class OneDrive
{
    private const ROOT = '/~onedrive';

    private function __construct(private array $config, private string $token)
    {
    }

    public static function contains(string $path): bool
    {
        return $path === self::ROOT || str_starts_with($path, self::ROOT . '/');
    }

    public static function mount(): array
    {
        return ['id' => substr(self::ROOT, 1), 'name' => 'OneDrive', 'type' => 'onedrive',
            'access' => 'RO', 'supported' => true];
    }

    public static function authorization(int $owner, PDO $db, array $config): ?array
    {
        $auth = $_SESSION['oneDrive'] ?? null;
        if (!$auth || $auth['owner'] !== $owner || $auth['expires'] <= time()
            || $auth['client'] !== $config['client_id']
            || (new MicrosoftIdentity($db))->linked($owner) !== $auth['subject']) {
            unset($_SESSION['oneDrive']);
            return null;
        }
        return $auth;
    }

    public static function open(int $owner, PDO $db): self
    {
        $config = MicrosoftIdentity::config();
        $auth = $config === null ? null : self::authorization($owner, $db, $config);
        if ($auth === null) throw new FileManagerException('Autorize novamente o OneDrive no menu da conta.', 403);
        return new self($config, $auth['token']);
    }

    private static function id(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_.!-]{1,512}$/D', $id) || $id === '.' || $id === '..') {
            throw new FileManagerException('Identificador de item do OneDrive inválido.', 400);
        }
        return rawurlencode($id);
    }

    private static function resource(string $path): string
    {
        if ($path === self::ROOT) return '/me/drive/root';
        $parts = explode('/', substr($path, strlen(self::ROOT) + 1));
        $id = '';
        foreach ($parts as $part) $id = self::id($part);
        return '/me/drive/items/' . $id;
    }

    public function listing(string $path): array
    {
        $next = self::resource($path) . '/children?%24select=id,name,size,lastModifiedDateTime,file,folder,package&%24top=200';
        $items = [];
        for ($page = 0; $next !== '' && $page < 50; $page++) {
            $result = MicrosoftIdentity::graph($this->config, $this->token, $next);
            if (!is_array($result['value'] ?? null)) {
                throw new FileManagerException('O OneDrive não retornou uma lista de arquivos válida.', 502);
            }
            foreach ($result['value'] as $item) {
                $folder = isset($item['folder']);
                self::id($item['id']);
                $items[] = [
                    'name' => $item['name'], 'vpath' => $path . '/' . $item['id'],
                    'isDir' => $folder, 'readable' => true, 'writable' => false,
                    'remote' => true, 'transferSupported' => false, 'canDownload' => isset($item['file']),
                    'size' => !$folder && isset($item['size']) ? (int)$item['size'] : null,
                    'mtime' => strtotime($item['lastModifiedDateTime'] ?? '') ?: null,
                ];
            }
            $next = $result['@odata.nextLink'] ?? '';
            if (!is_string($next)) throw new FileManagerException('Paginação do OneDrive inválida.', 502);
        }
        if ($next !== '') throw new FileManagerException('A pasta excedeu o limite de listagem do OneDrive.', 413);
        usort($items, static fn(array $a, array $b): int =>
            ($b['isDir'] <=> $a['isDir']) ?: strnatcasecmp($a['name'], $b['name']));
        return ['vpath' => $path, 'items' => $items, 'writable' => false];
    }

    public function download(string $path): void
    {
        if ($path === self::ROOT) throw new FileManagerException('Escolha um arquivo do OneDrive.', 400);
        $item = MicrosoftIdentity::graph($this->config, $this->token,
            self::resource($path) . '?%24select=file,%40microsoft.graph.downloadUrl');
        $url = $item['@microsoft.graph.downloadUrl'] ?? null;
        if (!isset($item['file']) || !is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new FileManagerException('Esse item não está disponível para download no OneDrive.', 403);
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port']) || !preg_match('/(?:^|\.)(?:1drv\.com|live\.com|sharepoint\.com|onedrive\.com)$/D', $host)) {
            throw new FileManagerException('O OneDrive retornou um endereço de download inesperado.', 502);
        }
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $url, true, 303);
    }
}
