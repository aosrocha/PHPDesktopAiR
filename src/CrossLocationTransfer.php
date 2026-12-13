<?php
declare(strict_types=1);

final class CrossLocationTransfer
{
    private const MAX_ITEMS = 200;
    private const MAX_DEPTH = 20;
    private const MAX_BYTES = 256 * 1024 * 1024;
    private const DRIVE_FILE_LIMIT = 5 * 1024 * 1024;

    private float $deadline;
    private int $fileLimit;

    public function __construct(
        private FileManager $local,
        private RemoteDav $dav,
        private ?GoogleDrive $drive,
        private int $owner,
        private ?OneDrive $oneDrive = null,
        private ?RemoteFtp $ftp = null,
    ) {
    }

    public function run(string $from, string $to, bool $move): array
    {
        $this->deadline = microtime(true) + 120;
        $this->fileLimit = match ($this->kind($to)) {
            'drive' => self::DRIVE_FILE_LIMIT,
            'onedrive' => OneDrive::MAX_UPLOAD_BYTES,
            default => self::MAX_BYTES,
        };
        if ($to === '/' || count(explode('/', trim($from, '/'))) < 2) {
            throw new FileManagerException('Selecione um item e uma pasta de destino gravável.', 400);
        }
        if ($move && $this->kind($from) === 'local') $this->local->assertTransferRemoval($from, $this->owner);

        $plan = $this->manifest($from, $move);
        $destination = $this->listing($to);
        foreach ($destination['items'] as $file) {
            if ($file['name'] === $plan['name']) {
                throw new FileManagerException('Já existe um item com esse nome na pasta de destino.', 409);
            }
        }
        $this->checkTime();
        $stage = $this->makeDirectory($to, 'phpfileman-transfer-' . bin2hex(random_bytes(12)));
        $remaining = self::MAX_BYTES;
        try {
            $copy = $this->copyNode($plan, $stage, $remaining);
            $this->checkTime();
            $result = $this->publish($copy, $to);
        } catch (Throwable $error) {
            try {
                $this->remove($stage);
            } catch (Throwable) {
                throw new FileManagerException('A cópia falhou e a pasta temporária pode ter ficado no destino. A origem foi preservada.', 502);
            }
            throw $error;
        }
        try {
            $this->remove($stage);
        } catch (Throwable) {
            $result['warning'] = 'A cópia foi concluída, mas sobrou uma pasta temporária no destino.';
        }
        if ($move) {
            try {
                $this->checkTime();
                if ($this->manifest($from, true) !== $plan) {
                    $result['warning'] = 'A origem mudou durante a transferência. A cópia foi salva e a origem foi preservada.';
                    return $result;
                }
            } catch (Throwable) {
                $result['warning'] = 'A cópia foi salva, mas não foi possível confirmar a origem. Ela foi preservada.';
                return $result;
            }
            try {
                $this->remove($from, is_string($plan['version']) ? $plan['version'] : null);
            } catch (Throwable) {
                $result['warning'] = 'A cópia foi salva, mas a remoção da origem não foi confirmada. Confira a pasta de origem.';
            }
        }
        return $result;
    }

    private function kind(string $path): string
    {
        if (OneDrive::contains($path)) return 'onedrive';
        if (RemoteFtp::contains($path)) return 'ftp';
        if (GoogleDrive::contains($path)) return 'drive';
        return RemoteDav::isRemotePath($path) ? 'dav' : 'local';
    }

    private function checkTime(): void
    {
        if (microtime(true) >= $this->deadline) {
            throw new FileManagerException('A transferência excedeu o tempo disponível. Tente com menos itens.', 504);
        }
    }

    private function listing(string $path): array
    {
        $this->checkTime();
        return match ($this->kind($path)) {
            'onedrive' => $this->oneDrive->listing($path),
            'ftp' => $this->ftp->listing($this->owner, $path),
            'drive' => $this->drive->listing($path),
            'dav' => $this->dav->listing($this->owner, $path),
            default => $this->local->listDir($path, $this->owner),
        };
    }

    private function manifest(string $path, bool $move): array
    {
        $parent = substr($path, 0, strrpos($path, '/'));
        $count = self::MAX_ITEMS;
        $bytes = self::MAX_BYTES;
        foreach ($this->listing($parent)['items'] as $item) {
            if ($item['vpath'] === $path) return $this->plan($item, $move, 0, $count, $bytes);
        }
        throw new FileManagerException('O item de origem não foi encontrado.', 404);
    }

    private function plan(array $item, bool $move, int $depth, int &$count, int &$bytes): array
    {
        $this->checkTime();
        if (--$count < 0 || $depth > self::MAX_DEPTH) {
            throw new FileManagerException('A transferência entre locais aceita até 200 itens e 20 níveis de pastas.', 413);
        }
        $path = $item['vpath'];
        $name = $item['name'];
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/')
            || str_contains($name, chr(92)) || preg_match('/[[:cntrl:]]/', $name)) {
            throw new FileManagerException('A origem contém um nome incompatível com a transferência.', 400);
        }
        if (($item['readable'] ?? true) === false || ($move && $depth === 0
            && (($item['writable'] ?? true) === false || ($item['canDelete'] ?? true) === false))) {
            throw new FileManagerException('As permissões da origem bloqueiam a transferência.', 403);
        }
        if (!empty($item['nativeDocument'])) {
            throw new FileManagerException('Documentos nativos do Google não podem ser transferidos para outro local mantendo o formato original.', 415);
        }
        $version = $item['version'] ?? null;
        if ($this->kind($path) === 'onedrive') {
            if (empty($item['transferSupported'])) {
                throw new FileManagerException('A origem contém um item que não pode ser transferido pelo OneDrive.', 403);
            }
            if ($move && $depth === 0 && (!is_string($version) || $version === '')) {
                throw new FileManagerException('O OneDrive não confirmou a versão da origem. Tente copiar o item.', 409);
            }
        }
        if ($this->kind($path) === 'local') {
            $real = $this->local->transferPath($path, $this->owner);
            clearstatcache(true, $real);
            $stat = @stat($real);
            if ($stat === false || (!is_file($real) && !is_dir($real))) {
                throw new FileManagerException('A origem contém um item que não é arquivo ou pasta.', 400);
            }
            $version = [$stat['ino'], $stat['ctime'], $stat['mtime']];
        }
        $size = $item['size'] ?? null;
        $node = ['path' => $path, 'name' => $name, 'isDir' => $item['isDir'],
            'size' => $size, 'mtime' => $item['mtime'] ?? null, 'version' => $version, 'children' => []];
        if (!$item['isDir']) {
            if (($item['canStream'] ?? true) === false) {
                throw new FileManagerException('A origem contém um arquivo que não pode ser baixado.', 403);
            }
            if (($size ?? 0) > $this->fileLimit || ($bytes -= $size ?? 0) < 0) {
                throw new FileManagerException('Os arquivos excedem o limite da transferência entre locais.', 413);
            }
            return $node;
        }
        $names = [];
        foreach ($this->listing($path)['items'] as $child) {
            if (isset($names[$child['name']])) {
                throw new FileManagerException('A origem contém nomes duplicados na mesma pasta.', 409);
            }
            $names[$child['name']] = true;
            $node['children'][] = $this->plan($child, $move, $depth + 1, $count, $bytes);
        }
        usort($node['children'], static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
        return $node;
    }

    private function copyNode(array $node, string $directory, int &$remaining): string
    {
        $this->checkTime();
        $name = $node['name'];
        if ($node['isDir']) {
            $path = $this->makeDirectory($directory, $name);
            foreach ($node['children'] as $child) $this->copyNode($child, $path, $remaining);
            return $path;
        }
        $stream = tmpfile();
        if ($stream === false) throw new FileManagerException('Não foi possível preparar o arquivo temporário.', 503);
        try {
            $limit = min($this->fileLimit, $remaining);
            $this->fetch($node['path'], $stream, $limit);
            $stat = fstat($stream);
            if ($stat === false || $stat['size'] > $limit
                || ($node['size'] !== null && $stat['size'] !== $node['size'])) {
                throw new FileManagerException('O arquivo mudou ou excedeu o limite durante a transferência.', 409);
            }
            $remaining -= $stat['size'];
            $this->checkTime();
            return match ($this->kind($directory)) {
                'onedrive' => $this->oneDrive->storeTransferFile($directory, $name, $stream, 45),
                'drive' => $this->drive->storeTransferFile($directory, $name, $stream),
                'dav' => $this->dav->storeTransferFile($this->owner, $directory, $name, $stream, 45),
                default => $this->local->storeTransferFile($directory, $name, $stream, $this->owner),
            };
        } finally {
            fclose($stream);
        }
    }

    private function fetch(string $path, $output, int $limit): void
    {
        switch ($this->kind($path)) {
            case 'ftp':
                $this->ftp->fetchTransferFile($this->owner, $path, $output, $limit);
                return;
            case 'onedrive':
                $this->oneDrive->fetchTransferFile($path, $output, $limit);
                return;
            case 'drive':
                $this->drive->fetchTransferFile($path, $output);
                return;
            case 'dav':
                $this->dav->fetchTransferFile($this->owner, $path, $output, $limit);
                return;
        }
        $source = @fopen($this->local->transferPath($path, $this->owner), 'rb');
        if ($source === false) throw new FileManagerException('Não foi possível abrir a origem local.', 403);
        try {
            $size = stream_copy_to_stream($source, $output, $limit + 1);
            if ($size === false || $size > $limit) {
                throw new FileManagerException('O arquivo local excede o limite ou não pôde ser lido.', 413);
            }
        } finally {
            fclose($source);
        }
    }

    private function makeDirectory(string $parent, string $name): string
    {
        $path = rtrim($parent, '/') . '/' . $name;
        switch ($this->kind($parent)) {
            case 'onedrive': return $this->oneDrive->createTransferFolder($parent, $name);
            case 'drive': return $this->drive->createTransferFolder($parent, $name);
            case 'dav': $this->dav->makeDirectory($this->owner, $path); break;
            default:
                $this->local->transferPath($parent, $this->owner, true);
                $this->local->mkdir($path, $this->owner);
        }
        return $path;
    }

    private function publish(string $path, string $directory): array
    {
        return match ($this->kind($path)) {
            'onedrive' => $this->oneDrive->moveItem($path, $directory),
            'drive' => $this->drive->transferItem($path, $directory, true),
            'dav' => $this->dav->transferItem($this->owner, $path, $directory, true),
            default => $this->local->move($path, $directory, $this->owner),
        };
    }

    private function remove(string $path, ?string $version = null): void
    {
        switch ($this->kind($path)) {
            case 'onedrive': $this->oneDrive->deleteItem($path, $version); break;
            case 'drive': $this->drive->deleteItem($path); break;
            case 'dav': $this->dav->deleteItem($this->owner, $path); break;
            default: $this->local->removeTransferTree($path, $this->owner);
        }
    }
}
