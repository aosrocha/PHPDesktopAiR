<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/UserStatus.php';

final class MediaShares
{
    private PDO $db;
    private FileManager $files;

    public function __construct(string $dbFile, FileManager $files)
    {
        $this->files = $files;
        $this->db = Database::connect($dbFile);
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS media_shares (
                    token TEXT PRIMARY KEY,
                    owner_id INTEGER NOT NULL,
                    title TEXT NOT NULL,
                    items TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS media_shares_by_owner ON media_shares (owner_id)'
            );
        }
    }

    public function create(int $owner, array $paths): array
    {
        if ($paths === [] || count($paths) > 100) {
            throw new FileManagerException('Selecione de 1 a 100 arquivos de mídia.', 400);
        }

        $items = [];
        foreach ($paths as $virtual) {
            if (!is_string($virtual) || str_contains($virtual, "\0")) {
                throw new FileManagerException('Caminho inválido.', 400);
            }
            [$path, $mime, $name] = $this->files->previewFile($virtual, $owner, true);
            if ($mime === 'application/pdf') {
                throw new FileManagerException('Selecione somente imagens, áudios e vídeos.', 415);
            }
            $stat = stat($path);
            if ($stat === false) {
                throw new FileManagerException('Arquivo indisponível.', 404);
            }
            $items[$path] = [
                'virtual' => $virtual, 'path' => $path, 'name' => $name,
                'mime' => $mime, 'mtime' => $stat['mtime'], 'size' => $stat['size'], 'ino' => $stat['ino'],
            ];
        }

        $items = array_values($items);
        $token = bin2hex(random_bytes(32));
        $title = $items[0]['name'] . (count($items) > 1 ? ' +' . (count($items) - 1) : '');
        $st = $this->db->prepare('INSERT INTO media_shares (token, owner_id, title, items) VALUES (?, ?, ?, ?)');
        $st->execute([$token, $owner, $title, json_encode($items, JSON_THROW_ON_ERROR)]);
        return ['token' => $token, 'title' => $title];
    }

    public function list(int $owner): array
    {
        $order = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'id' : 'rowid';
        $st = $this->db->prepare("SELECT token, title FROM media_shares WHERE owner_id = ? ORDER BY $order DESC");
        $st->execute([$owner]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function revoke(int $owner, string $token): void
    {
        $st = $this->db->prepare('DELETE FROM media_shares WHERE owner_id = ? AND token = ?');
        $st->execute([$owner, $token]);
        if ($st->rowCount() === 0) {
            throw new FileManagerException('Link não encontrado.', 404);
        }
    }

    public function revokeHomeLinks(int $owner): void
    {
        $st = $this->db->prepare('SELECT token, items FROM media_shares WHERE owner_id = ?');
        $st->execute([$owner]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $delete = $this->db->prepare('DELETE FROM media_shares WHERE token = ? AND owner_id = ?');
        foreach ($rows as $row) {
            $items = json_decode($row['items'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($items as $item) {
                $virtual = trim(str_replace('\\', '/', $item['virtual']), '/');
                if (explode('/', $virtual, 2)[0] === 'pessoal-' . $owner) {
                    $delete->execute([$row['token'], $owner]);
                    break;
                }
            }
        }
    }

    private function get(string $token): array
    {
        $st = $this->db->prepare('SELECT owner_id, title, items FROM media_shares WHERE token = ?');
        $st->execute([$token]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || UserStatus::deleted($this->db, (int)$row['owner_id'])) {
            throw new FileManagerException('Link indisponível ou revogado.', 404);
        }
        $row['items'] = json_decode($row['items'], true, 512, JSON_THROW_ON_ERROR);
        return $row;
    }

    public function describe(string $token): array
    {
        $share = $this->get($token);
        return [
            'title' => $share['title'],
            'items' => array_map(static fn(array $item): array => [
                'name' => $item['name'],
                'kind' => explode('/', $item['mime'], 2)[0],
            ], $share['items']),
        ];
    }

    public function stream(string $token, int $index, bool $head, ?string $range): void
    {
        $share = $this->get($token);
        $item = $share['items'][$index] ?? null;
        if ($item === null) {
            throw new FileManagerException('Mídia indisponível.', 404);
        }
        try {
            [$path, $mime] = $this->files->previewFile($item['virtual'], (int)$share['owner_id'], true);
        } catch (FileManagerException $e) {
            throw new FileManagerException('Mídia indisponível.', 404);
        }
        $stat = stat($path);
        if ($path !== $item['path'] || $mime !== $item['mime'] || $stat === false
            || $stat['size'] !== $item['size'] || $stat['mtime'] !== $item['mtime'] || $stat['ino'] !== $item['ino']) {
            throw new FileManagerException('O arquivo foi alterado. Peça um novo link.', 404);
        }
        $this->files->streamPreview($path, $mime, $item['name'], $head, $range, true);
    }
}
