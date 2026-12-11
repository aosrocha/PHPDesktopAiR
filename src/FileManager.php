<?php
/**
 * FileManager.php
 * Núcleo do gerenciador de arquivos com raiz VIRTUAL.
 *
 * Fontes de locais (pastas montadas na raiz virtual):
 *   1) JSON em ../config/locations.json
 *   2) Banco de dados (SQLite via PDO) - tabela `locations`
 * Os dois são mesclados; entradas com o mesmo `id` no JSON têm prioridade sobre o BD.
 *
 * Fase 1: apenas tipo 'local'. Estrutura preparada para webdav/gdrive/etc.
 */
declare(strict_types=1);

require_once __DIR__ . '/FileLocation.php';
require_once __DIR__ . '/AccessDirectory.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/UserStatus.php';
require_once __DIR__ . '/LocationTypes.php';

class FileManagerException extends RuntimeException
{
}

class FileManager
{
    private ?PDO $pdo = null;
    private ?AccessDirectory $directory = null;
    private ?LocationTypes $locationTypes = null;
    private ?array $typeBindings = null;
    private ?string $application = null;
    private bool $selectingLibraryFolders = false;

    public function selectLibraryFolders(string $application): void
    {
        $this->useApplication($application);
        $this->selectingLibraryFolders = true;
    }

    /** Locais autorizados por grupos, com diagnóstico para o seletor administrativo da biblioteca. */
    public function libraryFolderCandidates(): array
    {
        $roots = (new AccessRules($this->db()))->libraryRoots($this->application, null);
        $locations = $this->getLocations();
        $candidates = [];
        foreach ($roots as $id=>$unused) {
            $loc = $locations[$id] ?? null;
            $reason = 'local desativado ou sem caminho configurado.';
            if ($loc !== null) {
                if (!$loc->isSupported() || !$loc->isSystemFolder()) {
                    $reason = 'escolha um local do servidor sem proprietário individual.';
                } elseif (!$this->classify($loc)->allowsApplication($this->application)) {
                    $reason = 'a classificação do local precisa permitir o aplicativo da biblioteca.';
                } else {
                    $reason = 'local indisponível.';
                }
            }
            $candidates[$id] = ['name'=>$loc?->name ?? (string)$id,'reason'=>$reason];
        }
        uasort($candidates,fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
        return $candidates;
    }

    public function permissionLocations(): array
    {
        $items = [];
        foreach ($this->getLocations() as $loc) {
            if ($loc->isSupported() && !str_starts_with($loc->id,'pessoal-')) $items[] = ['id'=>$loc->id,'name'=>$loc->name,'access'=>$loc->access];
        }
        return $items;
    }

    public function useApplication(string $app): void
    {
        $this->application = $app;
    }

    public function locationTypes(): LocationTypes
    {
        return $this->locationTypes ??= new LocationTypes($this->db());
    }

    private function classify(FileLocation $location): FileLocation
    {
        $this->typeBindings ??= $this->locationTypes()->bindings();
        $location->classification = $this->typeBindings[$location->id] ?? null;
        return $location;
    }

    public function assignLocationType(string $id, mixed $type): void
    {
        $known = array_column($this->listLocationSettings(),'id');
        if (!in_array($id,$known,true)) throw new FileManagerException('Local não encontrado.',404);
        $this->locationTypes()->bind($id,$type);
        $this->typeBindings = null;
    }


    /** @var FileLocation[]|null cache de locais indexados por id */
    private ?array $locations = null;

    private string $configDir;
    private string $configJson;
    private string $dbFile;

    public function __construct(?string $configDir = null, ?string $dbFile = null)
    {
        $this->configDir  = realpath($configDir ?? dirname(__DIR__) . '/config') ?: dirname(__DIR__) . '/config';
        $this->configJson = $this->configDir . '/locations.json';
        $this->dbFile     = $dbFile ?? $this->configDir . '/filemanager.sqlite';
        $this->initDb();
    }

    // ------------------------------------------------------------------
    // Banco de dados
    // ------------------------------------------------------------------

    private function db(): PDO
    {
        if ($this->pdo === null) {
            $dir = dirname($this->dbFile);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $this->pdo = Database::connect($this->dbFile);
            if (!$this->usesMysql()) $this->pdo->exec('PRAGMA journal_mode=WAL');
        }
        return $this->pdo;
    }

    public function accessDirectory(): AccessDirectory
    {
        return $this->directory ??= new AccessDirectory($this->db());
    }

    public function groupEligibleLocations(): array
    {
        $json = $this->loadJsonLocations();
        $rows = $this->db()->query("SELECT id, name, type, access, options_json FROM locations WHERE userID IS NULL AND shared = 0 ORDER BY name")
            ->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($rows, static function (array $row) use ($json): bool {
            $options = json_decode($row['options_json'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            return !isset($json[$row['id']]) && empty($options['disabled']) && !isset($options['selectedUsers']);
        }));
    }

    private function usesMysql(): bool
    {
        return $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    private function initDb(): void
    {
        UserStatus::init($this->db());
        if ($this->usesMysql()) return; // Esquema instalado por database/mysql.sql.
        $this->db()->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS locations (
            id           TEXT PRIMARY KEY,
            name         TEXT NOT NULL,
            type         TEXT NOT NULL DEFAULT 'local',
            path         TEXT NOT NULL,
            access       TEXT NOT NULL DEFAULT 'RO',
            shared       INTEGER NOT NULL DEFAULT 0,
            userID       INTEGER,
            limitKB      INTEGER,
            ownerUserID  INTEGER,
            created_at   TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE IF NOT EXISTS folder_recipients (
            owner_id INTEGER NOT NULL,
            location_id TEXT NOT NULL,
            relative_path TEXT NOT NULL,
            recipient_id INTEGER NOT NULL,
            real_path TEXT NOT NULL,
            PRIMARY KEY (owner_id, location_id, relative_path, recipient_id)
        );
        CREATE TABLE IF NOT EXISTS folder_group_recipients (
            owner_id INTEGER NOT NULL,
            location_id TEXT NOT NULL,
            relative_path TEXT NOT NULL,
            group_id INTEGER NOT NULL,
            real_path TEXT NOT NULL,
            PRIMARY KEY (owner_id, location_id, relative_path, group_id)
        );
        CREATE INDEX IF NOT EXISTS folder_group_recipients_by_group ON folder_group_recipients (group_id);
        CREATE INDEX IF NOT EXISTS folder_recipients_by_recipient ON folder_recipients (recipient_id);
        CREATE TABLE IF NOT EXISTS folder_icons (
            folder_path TEXT PRIMARY KEY,
            icon TEXT NOT NULL
        );
        SQL);
        if (!$this->hasLocationOptionsColumn()) {
            try {
                $this->db()->exec("ALTER TABLE locations ADD COLUMN options_json TEXT NOT NULL DEFAULT '{}'");
            } catch (PDOException $e) {
                if (!$this->hasLocationOptionsColumn()) throw $e;
            }
        }
    }

    private function hasLocationOptionsColumn(): bool
    {
        $columns = $this->db()->query('PRAGMA table_info(locations)')->fetchAll(PDO::FETCH_ASSOC);
        return in_array('options_json', array_column($columns, 'name'), true);
    }

    /** Registra o local pessoal depois de criar a estrutura no disco. */
    public function ensureUserHome(int $userId, ?PDO $connection = null): void
    {
        $db = $connection ?? $this->db();
        $id = 'pessoal-' . $userId;
        $path = '../data/user/' . $userId;
        $root = dirname($this->configDir) . '/data/user/' . $userId;
        $find = $db->prepare('SELECT path, userID, type, shared, access FROM locations WHERE id = ?');
        $find->execute([$id]);
        $existing = $find->fetch(PDO::FETCH_ASSOC);
        if ($existing !== false) {
            if ($existing['path'] !== $path || (int)$existing['userID'] !== $userId
                || $existing['type'] !== 'local' || (int)$existing['shared'] !== 0
                || $existing['access'] !== 'RW') {
                throw new FileManagerException('O identificador do local pessoal já está em uso.', 409);
            }
            if (is_dir($root)) return;
        }

        foreach (['Documentos', 'Fotos', 'Músicas', 'Vídeos'] as $folder) {
            $directory = $root . '/' . $folder;
            if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new FileManagerException('Não foi possível criar as pastas pessoais.', 500);
            }
        }

        $conflict = $this->usesMysql() ? 'ON DUPLICATE KEY UPDATE id = id' : 'ON CONFLICT(id) DO NOTHING';
        $insert = $db->prepare(
            "INSERT INTO locations (id, name, type, path, access, shared, userID)
             VALUES (?, 'Minha pasta', 'local', ?, 'RW', 0, ?) $conflict"
        );
        $insert->execute([$id, $path, $userId]);
        $this->locations = null;
    }

    public function purgeDeletedUserHome(int $userId): bool
    {
        if (!UserStatus::deleted($this->db(), $userId)) {
            throw new FileManagerException('Marque a conta como excluída antes de apagar sua pasta.', 409);
        }
        $project = realpath(dirname($this->configDir));
        if ($project === false) throw new FileManagerException('Diretório do projeto indisponível.', 404);
        $expected = $project . '/data/user/' . $userId;
        if (!file_exists($expected) && !is_link($expected)) {
            $this->clearHomeShares($userId);
            return false;
        }
        $real = realpath($expected);
        if ($real === false || !is_dir($real) || is_link($expected) || rtrim($this->iconPath($real), '/') !== rtrim($this->iconPath($expected), '/')) {
            throw new FileManagerException('O caminho da pasta pessoal não é seguro para exclusão.', 409);
        }

        $mounts = array_values($this->loadJsonLocations());
        foreach ($this->db()->query('SELECT * FROM locations')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['id'] !== 'pessoal-' . $userId) $mounts[] = $this->locationFromRow($row);
        }
        foreach ($mounts as $mount) {
            if ($mount->isSupported() && $mount->path !== '' && $this->isInsideMount($mount->path, $real)) {
                throw new FileManagerException('Existe outra montagem dentro da pasta pessoal ou no mesmo caminho.', 409);
            }
        }

        $this->assertPlainMoveTree($real);
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            $resolved = realpath($path);
            if ($entry->isLink() || $resolved === false || $this->iconPath($path) !== $this->iconPath($resolved)) {
                throw new FileManagerException('A pasta mudou durante a exclusão.', 409);
            }
            $removed = $entry->isDir() ? @rmdir($path) : @unlink($path);
            if (!$removed) {
                throw new FileManagerException('A exclusão ficou incompleta. Confira as permissões e tente novamente.', 409);
            }
        }
        if (!@rmdir($real)) {
            throw new FileManagerException('Não foi possível remover a pasta pessoal. Tente novamente.', 409);
        }
        $this->clearHomeShares($userId);
        return true;
    }

    private function clearHomeShares(int $userId): void
    {
        $this->db()->prepare('DELETE FROM folder_recipients WHERE owner_id = ? AND location_id = ?')
            ->execute([$userId, 'pessoal-' . $userId]);
        $this->db()->prepare('DELETE FROM folder_group_recipients WHERE owner_id = ? AND location_id = ?')
            ->execute([$userId, 'pessoal-' . $userId]);
    }

    public function userHomeLimits(): array
    {
        $homeId = $this->usesMysql() ? "CONCAT('pessoal-', userID)" : "'pessoal-' || userID";
        $st = $this->db()->query("SELECT userID, limitKB FROM locations WHERE id = $homeId");
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function setUserHomeLimit(int $userId, ?int $limitKB): void
    {
        $this->ensureUserHome($userId);
        $st = $this->db()->prepare('UPDATE locations SET limitKB = ? WHERE id = ? AND userID = ?');
        $st->execute([$limitKB, 'pessoal-' . $userId, $userId]);
        $this->locations = null;
    }

    // ------------------------------------------------------------------
    // Carregamento / mesclagem das fontes (JSON + BD)
    // ------------------------------------------------------------------

    /**
     * Retorna todos os locais, mesclando JSON (../config/locations.json) e banco.
     * JSON tem prioridade em caso de mesmo id.
     * @return FileLocation[] indexados por id
     */
    public function getLocations(bool $refresh = false): array
    {
        if ($this->locations !== null && !$refresh) {
            return $this->locations;
        }

        $merged = [];

        // 1) Fonte: banco de dados
        try {
            $stmt = $this->db()->query('SELECT * FROM locations ORDER BY name');
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $options = json_decode($row['options_json'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                if (!empty($options['disabled'])) continue;
                $loc = $this->locationFromRow($row);
                if ($loc->id !== '' && $loc->path !== '') $merged[$loc->id] = $loc;
            }
        } catch (Throwable $e) {
            // BD indisponível: segue só com JSON
        }

        // 2) Fonte: JSON (sobrescreve ids iguais do BD)
        foreach ($this->loadJsonLocations() as $loc) {
            $merged[$loc->id] = $loc;
        }

        uasort($merged, fn(FileLocation $a, FileLocation $b) => strcasecmp($a->name, $b->name));
        return $this->locations = $merged;
    }

    /** @return FileLocation[] */
    private function loadJsonLocations(): array
    {
        $out = [];
        if (!is_file($this->configJson)) {
            return $out;
        }
        $data = json_decode((string)file_get_contents($this->configJson), true);
        if (!is_array($data)) {
            throw new FileManagerException('locations.json inválido: JSON malformado.');
        }
        $list = $data['locations'] ?? $data; // aceita array raiz direto também
        if (!is_array($list)) return $out;
        foreach ($list as $cfg) {
            if (!is_array($cfg)) continue;
            $loc = new FileLocation($cfg, $this->configDir);
            if ($loc->id !== '' && $loc->path !== '' && !str_starts_with($loc->id, 'pessoal-') && !str_starts_with($loc->id, 'compartilhado-')) {
                $out[$loc->id] = $loc;
            }
        }
        return $out;
    }

    private function locationFromRow(array $row): FileLocation
    {
        $options = json_decode($row['options_json'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        return new FileLocation([
            'id'          => $row['id'],
            'name'        => $row['name'],
            'type'        => $row['type'],
            'path'        => $row['path'],
            'access'      => $row['access'],
            'shared'      => (bool)$row['shared'],
            'userID'      => $row['userID'],
            'limitKB'     => $row['limitKB'],
            'ownerUserID' => $row['ownerUserID'],
        ] + $options, $this->configDir);
    }

    // ------------------------------------------------------------------
    // CRUD de locais (banco de dados)
    // ------------------------------------------------------------------

    /**
     * Adiciona (ou substitui) um local no banco de dados.
     *
     * @param array $cfg chaves: id, name, type, path, access(RO|RW), shared(bool),
     *                   userID(int|null), limitKB(int|null), ownerUserID(int|null)
     */
    public function addLocation(array $cfg): FileLocation
    {
        $loc = new FileLocation($cfg, $this->configDir);
        if ($loc->id === '') {
            throw new FileManagerException('Local requer um "id" (letras, números, _ ou -).');
        }
        if (str_starts_with($loc->id, 'pessoal-') || str_starts_with($loc->id, 'compartilhado-')) {
            throw new FileManagerException('Esse prefixo de local é reservado.', 400);
        }
        if (!$loc->isSupported()) {
            throw new FileManagerException("Tipo de local '{$loc->type}' ainda não suportado (fase atual: local).");
        }
        if ($loc->path === '') {
            throw new FileManagerException('Local requer um "path" real.');
        }

        $directory = $this->accessDirectory();
        $wasScoped = isset($directory->locationScopes(null)[$loc->id]);
        $scoped = (bool)($cfg['groupOnly'] ?? $wasScoped);
        if ($loc->selectedUsers !== null && ($scoped || !$loc->isSystemFolder() || $loc->shared
            || isset($this->loadJsonLocations()[$loc->id]))) {
            throw new FileManagerException('O acesso individual requer local do banco sem dono, grupo ou acesso geral.', 400);
        }
        if (!$scoped && !$wasScoped) {
            $this->saveLocation($loc, $cfg);
            return $loc;
        }
        if ($scoped && (!$loc->isSystemFolder() || $loc->shared || isset($this->loadJsonLocations()[$loc->id]))) {
            throw new FileManagerException('Crie o local de grupo no banco, sem dono individual e sem acesso geral.', 400);
        }
        $db = $this->db();
        $db->beginTransaction();
        try {
            $this->saveLocation($loc, $cfg);
            if ($scoped) {
                $directory->restrictLocation($loc->id);
            } else {
                $directory->clearLocation($loc->id);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $loc;
    }

    private function saveLocation(FileLocation $loc, array $cfg): void
    {
        $options = array_intersect_key($cfg, array_flip(['pathWindows', 'pathUnix', 'sharedWith', 'selectedUsers']));
        $update = $this->usesMysql()
            ? 'ON DUPLICATE KEY UPDATE name=VALUES(name), type=VALUES(type), path=VALUES(path),
                access=VALUES(access), shared=VALUES(shared), userID=VALUES(userID), limitKB=VALUES(limitKB),
                ownerUserID=VALUES(ownerUserID), options_json=VALUES(options_json)'
            : 'ON CONFLICT(id) DO UPDATE SET name=excluded.name, type=excluded.type, path=excluded.path,
                access=excluded.access, shared=excluded.shared, userID=excluded.userID, limitKB=excluded.limitKB,
                ownerUserID=excluded.ownerUserID, options_json=excluded.options_json';
        $sql = 'INSERT INTO locations (id,name,type,path,access,shared,userID,limitKB,ownerUserID,options_json)
                VALUES (:id,:name,:type,:path,:access,:shared,:userID,:limitKB,:ownerUserID,:options) ' . $update;
        $st = $this->db()->prepare($sql);
        $st->execute([
            ':id'         => $loc->id,
            ':name'       => $loc->name,
            ':type'       => $loc->type,
            ':path'       => (string)($cfg['path'] ?? ''),
            ':access'     => $loc->access,
            ':shared'     => (int)$loc->shared,
            ':userID'     => $loc->userID,
            ':limitKB'    => $loc->limitKB,
            ':ownerUserID'=> $loc->ownerUserID,
            ':options'    => json_encode($options, JSON_THROW_ON_ERROR),
        ]);
        $this->locations = null;
    }

    public function migratePrivateLocations(): int
    {
        if (!is_file($this->configJson)) return 0;
        $original = file_get_contents($this->configJson);
        if ($original === false) {
            throw new FileManagerException('Não foi possível ler locations.json.');
        }
        $config = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($config)) {
            throw new FileManagerException('Formato inválido no locations.json.');
        }
        $wrapped = array_key_exists('locations', $config);
        $list = $wrapped ? $config['locations'] : $config;
        if (!is_array($list)) {
            throw new FileManagerException('A lista de locais é inválida.');
        }

        $public = [];
        $private = [];
        $ids = [];
        foreach ($list as $cfg) {
            if (!is_array($cfg)) {
                $public[] = $cfg;
                continue;
            }
            $loc = new FileLocation($cfg, $this->configDir);
            if ($loc->id === '' || isset($ids[$loc->id])) {
                throw new FileManagerException('A migração requer um ID válido e único para cada local.');
            }
            $ids[$loc->id] = true;
            if ($loc->isSystemFolder() || $loc->shared) {
                $public[] = $cfg;
                continue;
            }
            if (str_starts_with($loc->id, 'pessoal-') || str_starts_with($loc->id, 'compartilhado-')) {
                throw new FileManagerException("ID reservado em locations.json: {$loc->id}.");
            }
            $private[] = [$loc, $cfg];
        }
        if ($private === []) return 0;

        if ($wrapped) {
            $config['locations'] = $public;
        } else {
            $config = $public;
        }
        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        $temp = tempnam($this->configDir, 'locations-');
        if ($temp === false) {
            throw new FileManagerException('Não foi possível preparar o novo locations.json.');
        }
        try {
            if (file_put_contents($temp, $json) !== strlen($json)) {
                throw new FileManagerException('Não foi possível gravar o novo locations.json.');
            }
            if (PHP_OS_FAMILY !== 'Windows') {
                $permissions = fileperms($this->configJson);
                if ($permissions === false || !chmod($temp, $permissions & 0777)) {
                    throw new FileManagerException('Não foi possível preservar as permissões de locations.json.');
                }
            }
            $db = $this->db();
            $db->beginTransaction();
            try {
                foreach ($private as [$loc, $cfg]) {
                    $this->saveLocation($loc, $cfg);
                }
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            if (file_get_contents($this->configJson) !== $original || !@rename($temp, $this->configJson)) {
                throw new FileManagerException(
                    'Os locais foram copiados para o banco, mas o JSON não foi substituído. Confira o arquivo e execute novamente.'
                );
            }
        } finally {
            if (is_file($temp)) unlink($temp);
        }
        return count($private);
    }

    public function listLocationSettings(): array
    {
        $settings = [];
        $scopes = $this->accessDirectory()->locationScopes(null);
        $rows = $this->db()->query('SELECT * FROM locations ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $loc = $this->locationFromRow($row);
            if (str_starts_with($loc->id, 'pessoal-')) continue;
            $options = json_decode($row['options_json'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $settings[] = $this->classify($loc)->toArray() + [
                'source' => 'database',
                'groupOnly' => isset($scopes[$loc->id]),
                'disabled' => !empty($options['disabled']),
                'configuredPath' => $row['path'],
                'pathWindows' => $options['pathWindows'] ?? null,
                'pathUnix' => $options['pathUnix'] ?? null,
                'sharedWith' => $options['sharedWith'] ?? [],
                'selectedUsers' => $loc->selectedUsers,
            ];
        }
        foreach ($this->loadJsonLocations() as $loc) {
            $settings[] = $this->classify($loc)->toArray() + ['source' => 'json', 'groupOnly' => false];
        }
        return $settings;
    }

    public function removeLocation(string $id): bool
    {
        if (str_starts_with(FileLocation::normalizeIdPublic($id), 'pessoal-')) {
            throw new FileManagerException('Locais pessoais não podem ser removidos pelo painel de locais.', 403);
        }
        $id = FileLocation::normalizeIdPublic($id);
        $db = $this->db();
        $st = $db->prepare('SELECT options_json FROM locations WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return false;
        $options = json_decode($row['options_json'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $options['disabled'] = true;
        $st = $db->prepare('UPDATE locations SET options_json = ? WHERE id = ?');
        $st->execute([json_encode($options, JSON_THROW_ON_ERROR), $id]);
        $this->locations = null;
        return true;
    }

    private function assertNotMountedDirectory(string $path): void
    {
        $root = realpath($path);
        if ($root === false || !is_dir($root)) return;

        $homes = realpath(dirname($this->configDir) . '/data/user');
        if ($homes !== false && ($this->isInsideMount($homes, $root)
            || $this->iconPath(dirname($root)) === $this->iconPath($homes))) {
            throw new FileManagerException('Pastas pessoais ativas e sua pasta principal são protegidas.', 403);
        }

        $mounts = array_values($this->loadJsonLocations());
        foreach ($this->db()->query('SELECT * FROM locations')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mounts[] = $this->locationFromRow($row);
        }
        foreach ($mounts as $mount) {
            if ($mount->isSupported() && $mount->path !== '' && $this->isInsideMount($mount->path, $root)) {
                throw new FileManagerException('Esta pasta é uma montagem da raiz virtual ou contém uma montagem.', 403);
            }
        }
    }

    private function ownedFolder(string $path, int $ownerId): array
    {
        [$source, $relative, $real] = $this->resolveVirtualPath($path, $ownerId);
        if ($source->userID !== $ownerId) {
            throw new FileManagerException('Só o dono pode compartilhar esta pasta.', 403);
        }
        $root = realpath($source->path);
        if ($root === false || !is_dir($real) || !$this->isInsideMount($real, $root)) {
            throw new FileManagerException('Pasta indisponível.', 404);
        }
        return [$source->id, $relative, realpath($real)];
    }

    public function folderRecipients(string $path, int $ownerId): array
    {
        [$sourceId, $relative] = $this->ownedFolder($path, $ownerId);
        $st = $this->db()->prepare(
            'SELECT recipient_id FROM folder_recipients
             WHERE owner_id = ? AND location_id = ? AND relative_path = ? ORDER BY recipient_id'
        );
        $st->execute([$ownerId, $sourceId, $relative]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function folderRecipientGroups(string $path, int $ownerId): array
    {
        [$sourceId, $relative] = $this->ownedFolder($path, $ownerId);
        $st = $this->db()->prepare(
            'SELECT group_id FROM folder_group_recipients
             WHERE owner_id = ? AND location_id = ? AND relative_path = ? ORDER BY group_id'
        );
        $st->execute([$ownerId, $sourceId, $relative]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function saveFolderRecipients(string $path, int $ownerId, array $recipients, ?array $groups = null): void
    {
        [$sourceId, $relative, $real] = $this->ownedFolder($path, $ownerId);
        $db = $this->db();
        $db->beginTransaction();
        try {
            $delete = $db->prepare(
                'DELETE FROM folder_recipients WHERE owner_id = ? AND location_id = ? AND relative_path = ?'
            );
            $delete->execute([$ownerId, $sourceId, $relative]);
            $insert = $db->prepare(
                'INSERT INTO folder_recipients (owner_id, location_id, relative_path, recipient_id, real_path)
                 VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($recipients as $recipient) {
                $insert->execute([$ownerId, $sourceId, $relative, $recipient, $real]);
            }
            if ($groups !== null) {
                $deleteGroups = $db->prepare(
                    'DELETE FROM folder_group_recipients WHERE owner_id = ? AND location_id = ? AND relative_path = ?'
                );
                $deleteGroups->execute([$ownerId, $sourceId, $relative]);
                $insertGroup = $db->prepare(
                    'INSERT INTO folder_group_recipients (owner_id, location_id, relative_path, group_id, real_path)
                     VALUES (?, ?, ?, ?, ?)'
                );
                foreach ($groups as $group) $insertGroup->execute([$ownerId, $sourceId, $relative, $group, $real]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    private function receivedFolders(int $recipient): array
    {
        $st = $this->db()->prepare(
            'SELECT owner_id, location_id, relative_path, real_path
             FROM folder_recipients WHERE recipient_id = ?
             UNION
             SELECT fg.owner_id, fg.location_id, fg.relative_path, fg.real_path
             FROM folder_group_recipients fg JOIN access_group_users members ON members.group_id = fg.group_id
             WHERE members.user_id = ? AND fg.owner_id <> ?'
        );
        $st->execute([$recipient, $recipient, $recipient]);
        $mounts = [];
        $deleted = UserStatus::deletedIds($this->db());
        $sources = $this->getLocations();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $share) {
            $source = $sources[$share['location_id']] ?? null;
            if (isset($deleted[$share['owner_id']]) || $source === null || !$source->isSupported()
                || $source->userID !== (int)$share['owner_id']) {
                continue;
            }
            $relative = $share['relative_path'];
            $candidate = $relative === '' ? $source->path : rtrim($source->path, '/') . '/' . $relative;
            $root = realpath($source->path);
            $real = realpath($candidate);
            if ($root === false || $real !== $share['real_path']
                || !is_dir($real) || !$this->isInsideMount($real, $root)) {
                continue;
            }
            $id = 'compartilhado-' . hash('sha256', json_encode([$source->id, $relative, $source->userID], JSON_THROW_ON_ERROR));
            $label = $relative === '' ? $source->name : basename($relative);
            $mounts[$id] = new FileLocation([
                'id' => $id,
                'name' => $label . ' (compartilhada)',
                'path' => $real,
                'userID' => $source->userID,
                'sharedWith' => [$recipient],
            ]);
            $mounts[$id]->classification = $this->classify($source)->classification;
        }
        return $mounts;
    }

    private function assertNoSharedFolders(string $directory): void
    {
        $root = realpath($directory);
        if ($root === false || !is_dir($root)) return;
        $paths = $this->db()->query('SELECT real_path FROM folder_recipients UNION SELECT real_path FROM folder_group_recipients');
        foreach ($paths->fetchAll(PDO::FETCH_COLUMN) as $sharedPath) {
            if ($this->isInsideMount($sharedPath, $root)) {
                throw new FileManagerException('Revogue o compartilhamento antes de mover, renomear ou excluir esta pasta.', 409);
            }
        }
    }

    /**
     * Lista visível para um usuário: sistema + próprios + compartilhados.
     */
    public function getVisibleLocations(?int $userId): array
    {
        $out = [];
        $deleted = UserStatus::deletedIds($this->db());
        if (isset($deleted[$userId])) return $out;
        $scopes = $this->accessDirectory()->locationScopes($userId);
        $rules = new AccessRules($this->db());
        $decisions = $userId === null || $this->selectingLibraryFolders ? [] : $rules->effective($userId,'location');
        $libraryRoots = in_array($this->application, ['karaoke','music','video-library','games'], true)
            ? $rules->libraryRoots($this->application, $this->selectingLibraryFolders ? null : $userId) : null;
        foreach ($this->getLocations() as $loc) {
            $this->classify($loc);
            if (!$loc->isSupported() || !$loc->allowsApplication($this->application) || isset($deleted[$loc->userID])) continue;
            $decision = $decisions[$loc->id] ?? null;
            if ($decision === 'deny') continue;
            if ($this->application === 'music' && !$this->selectingLibraryFolders && $userId !== null &&
                $loc->id === 'pessoal-' . $userId && $loc->userID === $userId) {
                $personal = clone $loc;
                $personal->groupScoped = true;
                $out[$loc->id] = $personal;
                continue;
            }
            if ($libraryRoots !== null && !isset($libraryRoots[$loc->id])) continue;
            if ($this->selectingLibraryFolders || isset($scopes[$loc->id]) || $libraryRoots !== null ||
                ($decision === 'allow' && $loc->isSystemFolder())) {
                if (!$loc->isSystemFolder()) continue;
                $hasGrant = $decision === 'allow' || !empty($scopes[$loc->id]);
                if ($this->selectingLibraryFolders || ($userId !== null && $hasGrant)) {
                    $restricted = clone $loc;
                    $restricted->groupScoped = true;
                    $out[$loc->id] = $restricted;
                }
                continue;
            }
            if ($loc->selectedUsers !== null) {
                if (in_array($userId, $loc->selectedUsers, true)) {
                    $restricted = clone $loc;
                    $restricted->groupScoped = true;
                    $out[$loc->id] = $restricted;
                }
                continue;
            }
            if ($loc->isSystemFolder()) { $out[$loc->id] = $loc; continue; }
            if ($userId !== null && $loc->userID === $userId) { $out[$loc->id] = $loc; continue; }
            if ($loc->shared) { $out[$loc->id] = $loc; continue; }
            if ($loc->grantsReadTo($userId)) {
                $recipientLocation = clone $loc;
                $recipientLocation->access = 'RO';
                $out[$loc->id] = $recipientLocation;
            }
        }
        return $userId === null || $libraryRoots !== null ? $out : $out + array_filter($this->receivedFolders($userId),
            fn(FileLocation $location): bool => $location->allowsApplication($this->application));
    }

    // ------------------------------------------------------------------
    // Caminho virtual -> path real
    // ------------------------------------------------------------------

    /**
     * Converte "/docs/sub/a.txt" em [FileLocation, 'sub/a.txt'].
     * Lança exceção se o local não existir/não for visível ou houver path traversal.
     *
     * @return array{0:FileLocation,1:string}
     */
    public function resolveVirtualPath(string $vpath, ?int $userId = null): array
    {
        $vpath = str_replace('\\', '/', $vpath);
        $parts = explode('/', trim($vpath, '/'));
        $id = array_shift($parts);
        if ($id === null || $id === '') {
            throw new FileManagerException('Caminho virtual vazio.');
        }
        $parts = array_values(array_filter($parts, fn($s) => $s !== '' && $s !== '.'));
        foreach ($parts as $seg) {
            $this->assertValidName($seg);
        }

        $locations = $userId === null ? $this->getLocations() : $this->getVisibleLocations($userId);
        $loc = $locations[$id] ?? null;
        if ($loc === null) {
            throw new FileManagerException("Sem acesso ao local '{$id}'.", 403);
        }
        if (!$loc->isSupported()) {
            throw new FileManagerException("Local '{$id}' ainda não é suportado.");
        }

        $rel = implode('/', $parts);
        $real = $rel === '' ? $loc->path : rtrim($loc->path, '/') . '/' . $rel;
        $real = FileLocation::normalizeRealPathPublic($real);

        // Garantia final: o path resolvido deve estar dentro do path do local
        $base = rtrim($loc->path, '/');
        if ($real !== $loc->path && !str_starts_with($real, $base . '/')) {
            throw new FileManagerException('Caminho fora da raiz do local.');
        }
        if ($loc->groupScoped) {
            $mountRoot = realpath($loc->path);
            $ancestor = $real;
            while (!file_exists($ancestor) && !is_link($ancestor) && $ancestor !== $loc->path) {
                $parent = dirname($ancestor);
                if ($parent === $ancestor) break;
                $ancestor = $parent;
            }
            if ($mountRoot === false || !$this->isInsideMount($ancestor, $mountRoot)) {
                throw new FileManagerException('Item indisponível no local do grupo.', 404);
            }
        }
        if ($loc->grantsReadTo($userId)) {
            $mountRoot = realpath($loc->path);
            if ($mountRoot === false || !$this->isInsideMount($real, $mountRoot)) {
                throw new FileManagerException('Item indisponível no local compartilhado.', 404);
            }
        }
        if ($userId === null) $this->classify($loc);
        if (is_file($real) && !$loc->acceptsFile(basename($real))) {
            throw new FileManagerException('Arquivo indisponível neste local.',404);
        }
        return [$loc, $rel, $real];
    }

    private function isInsideMount(string $path, string $root): bool
    {
        $real = realpath($path);
        if ($real === false) return false;

        $candidate = str_replace('\\', '/', $real);
        $prefix = rtrim(str_replace('\\', '/', $root), '/');
        if (PHP_OS_FAMILY === 'Windows') {
            $candidate = strtolower($candidate);
            $prefix = strtolower($prefix);
        }
        return $candidate === $prefix || str_starts_with($candidate, $prefix . '/');
    }

    /** Retorna o path real já sanitizado para um caminho virtual */
    public function realPathFor(string $vpath, ?int $userId = null): string
    {
        return $this->resolveVirtualPath($vpath, $userId)[2];
    }

    // ------------------------------------------------------------------
    // Operações de filesystem
    // ------------------------------------------------------------------

    /** Listagem de um diretório virtual */
    public function listDir(string $vpath, ?int $userId = null): array
    {
        [$loc, $rel, $real] = $this->resolveVirtualPath($vpath, $userId);
        if (!is_dir($real)) {
            throw new FileManagerException("Diretório não encontrado: {$vpath}", 404);
        }
        $items = [];
        $sharedRoot = ($loc->groupScoped || $loc->grantsReadTo($userId)) ? realpath($loc->path) : null;
        $parent = rtrim($this->iconPath(realpath($real) ?: $real), '/') . '/';
        $st = $this->db()->prepare(
            'SELECT folder_path, icon FROM folder_icons WHERE substr(folder_path, 1, length(:prefix)) = :prefix'
        );
        $st->execute([':prefix' => $parent]);
        $icons = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        $dh = @opendir($real);
        if ($dh === false) {
            throw new FileManagerException('O PHP não conseguiu abrir este diretório.', 403);
        }
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..' || $this->isZipStage($entry)) continue;
            $full = rtrim($real, '/\\') . '/' . $entry;
            if ($sharedRoot !== null && ($sharedRoot === false || !$this->isInsideMount($full, $sharedRoot))) {
                continue;
            }
            $isDir = is_dir($full);
            if (!$isDir && !$loc->acceptsFile($entry)) continue;
            $items[] = [
                'name'      => $entry,
                'vpath'     => rtrim($vpath, '/') . '/' . $entry,
                'isDir'     => $isDir,
                'icon'      => $isDir ? ($icons[$this->iconPath($parent . $entry)] ?? null) : null,
                'canShare'  => $isDir && $userId !== null && $loc->userID === $userId,
                'size'      => $isDir ? null : (@filesize($full) ?: 0),
                'mtime'     => @filemtime($full) ?: null,
                'readable'  => is_readable($full),
                'writable'  => !$loc->isReadOnly() && (!$isDir || is_writable($full)),
            ];
        }
        closedir($dh);
        usort($items, function ($a, $b) {
            if ($a['isDir'] !== $b['isDir']) return $a['isDir'] ? -1 : 1;
            return strcasecmp($a['name'], $b['name']);
        });
        return [
            'vpath'  => $vpath,
            'loc'    => $loc->toArray(),
            'rel'    => $rel,
            'directory' => ['mtime' => @filemtime($real) ?: null],
            'items'  => $items,
            'quota'  => $this->getQuota($loc),
        ];
    }

    /** Estatísticas de cota. A listagem de locais não mede o conteúdo de cada pasta. */
    public function getQuota(FileLocation $loc, bool $measure = true, bool $measureUnlimited = false): array
    {
        $limit = $loc->limitBytes();
        $used = null;
        if ($measure && ($limit !== null || $measureUnlimited) && is_dir($loc->path)) {
            try {
                $used = $this->dirSize($loc->path);
            } catch (RuntimeException $e) {
                // A pasta ainda pode ser navegada quando uma subpasta impede a medição.
            }
        }
        return [
            'limitKB' => $limit === null ? null : (int)($limit / 1024),
            'usedKB' => $used === null ? null : (int)($used / 1024),
            'freeKB' => $used === null || $limit === null ? null : max(0, (int)(($limit - $used) / 1024)),
            'percent' => $used === null || $limit === null ? null : round(min(100, $used / $limit * 100), 1),
        ];
    }

    private function dirSize(string $path): int
    {
        $size = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if ($f->isFile()) $size += $f->getSize();
        }
        return $size;
    }

    private function assertWritable(FileLocation $loc): void
    {
        if ($loc->isReadOnly()) {
            throw new FileManagerException("O local '{$loc->name}' é somente leitura (RO).", 403);
        }
    }

    private function assertQuota(FileLocation $loc, int $extraBytes): void
    {
        $limit = $loc->limitBytes();
        if ($limit === null || $extraBytes <= 0) return;
        try {
            $used = is_dir($loc->path) ? $this->dirSize($loc->path) : 0;
        } catch (RuntimeException $e) {
            throw new FileManagerException('Não foi possível verificar a cota deste local.', 503);
        }
        if ($used + $extraBytes > $limit) {
            throw new FileManagerException(
                'Limite de armazenamento atingido (' .
                number_format((int)(($used + $extraBytes) / 1024)) . ' KB > ' .
                number_format((int)($limit / 1024)) . ' KB).', 507
            );
        }
    }

    private function iconPath(string $path): string
    {
        $path = FileLocation::normalizeRealPathPublic($path);
        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }

    private function validateIcon(?string $icon): void
    {
        if ($icon !== null && !in_array($icon, [
            ...LocationTypes::ICONS,
        ], true)) {
            throw new FileManagerException('Ícone de pasta inválido.', 400);
        }
    }

    private function storeFolderIcon(string $directory, ?string $icon): void
    {
        $path = $this->iconPath($directory);
        if ($icon === null) {
            $st = $this->db()->prepare('DELETE FROM folder_icons WHERE folder_path = ?');
            $st->execute([$path]);
            return;
        }
        $update = $this->usesMysql()
            ? 'ON DUPLICATE KEY UPDATE icon = VALUES(icon)'
            : 'ON CONFLICT(folder_path) DO UPDATE SET icon = excluded.icon';
        $st = $this->db()->prepare("INSERT INTO folder_icons (folder_path, icon) VALUES (?, ?) $update");
        $st->execute([$path, $icon]);
    }

    public function setFolderIcon(string $vpath, ?string $icon, int $userId): void
    {
        $this->validateIcon($icon);
        [$loc, $relative, $path] = $this->resolveVirtualPath($vpath, $userId);
        $this->assertWritable($loc);
        $root = realpath($loc->path);
        if ($relative === '' || $root === false || !is_dir($path) || !$this->isInsideMount($path, $root)) {
            throw new FileManagerException('Pasta indisponível para alterar o ícone.', 404);
        }
        $this->storeFolderIcon(realpath($path), $icon);
    }

    private function moveFolderIcons(string $from, string $to): void
    {
        if ($this->usesMysql()) {
            $source = $this->iconPath($from);
            $target = $this->iconPath($to);
            if ($source === $target) return;
            $db = $this->db();
            $db->beginTransaction();
            try {
                $delete = $db->prepare(
                    "DELETE FROM folder_icons WHERE folder_path = :target
                     OR SUBSTR(folder_path, 1, LENGTH(:target) + 1) = CONCAT(:target, '/')"
                );
                $delete->execute([':target' => $target]);
                $update = $db->prepare(
                    "UPDATE folder_icons SET folder_path = CONCAT(:target, SUBSTR(folder_path, LENGTH(:source) + 1))
                     WHERE folder_path = :source OR SUBSTR(folder_path, 1, LENGTH(:source) + 1) = CONCAT(:source, '/')"
                );
                $update->execute([':source' => $source, ':target' => $target]);
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            return;
        }
        $st = $this->db()->prepare(
            "UPDATE OR REPLACE folder_icons
             SET folder_path = :target || substr(folder_path, length(:source) + 1)
             WHERE folder_path = :source OR substr(folder_path, 1, length(:source) + 1) = :source || '/'"
        );
        $st->execute([':source' => $this->iconPath($from), ':target' => $this->iconPath($to)]);
    }

    public function mkdir(string $vpath, ?int $userId = null, ?string $icon = null): array
    {
        $this->validateIcon($icon);
        [$loc, , $real] = $this->resolveVirtualPath($vpath, $userId);
        $this->assertWritable($loc);
        if (is_dir($real)) throw new FileManagerException('Diretório já existe.', 409);
        if (!mkdir($real, 0775, true)) throw new FileManagerException('Falha ao criar diretório.');
        try {
            $this->storeFolderIcon(realpath($real) ?: $real, $icon);
        } catch (Throwable $e) {
            @rmdir($real);
            throw $e;
        }
        return ['ok' => true, 'vpath' => $vpath];
    }

    public function remove(string $vpath, ?int $userId = null): array
    {
        [$loc, $rel, $real] = $this->resolveVirtualPath($vpath, $userId);
        $this->assertWritable($loc);
        if ($rel === '') throw new FileManagerException('Não é possível remover o local inteiro pela API.', 403);
        $this->assertNotMountedDirectory($real);
        $this->assertNoSharedFolders($real);
        if (is_dir($real)) {
            if (glob($real . '/*') !== [] ) {
                throw new FileManagerException('Diretório não vazio.', 409);
            }
            $directory = realpath($real) ?: $real;
            if (!rmdir($real)) throw new FileManagerException('Falha ao excluir o diretório.');
            $this->storeFolderIcon($directory, null);
        } elseif (file_exists($real)) {
            unlink($real);
        } else {
            throw new FileManagerException('Não encontrado.', 404);
        }
        return ['ok' => true];
    }

    private function isZipStage(string $name): bool
    {
        return preg_match('/^\.pfm-unpack-[a-f0-9]{24}$/iD',$name) === 1;
    }

    private function assertValidName(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, "\0") || $this->isZipStage($name)) {
            throw new FileManagerException('Nome inválido.');
        }
        if (PHP_OS_FAMILY === 'Windows' && (
            preg_match('/[<>:"|?*\x00-\x1F]|[. ]$/D', $name)
            || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³]) *(?:\.|$)/iu', $name)
        )) {
            throw new FileManagerException('Nome incompatível com o Windows.');
        }
    }

    public function rename(string $fromV, string $newName, ?int $userId = null): array
    {
        $newName = basename(str_replace('\\', '/', $newName));
        $this->assertValidName($newName);
        [$loc, $rel, $real] = $this->resolveVirtualPath($fromV, $userId);
        $this->assertWritable($loc);
        if ($rel === '') throw new FileManagerException('Não é possível renomear o local raiz.', 403);
        $this->assertNotMountedDirectory($real);
        $this->assertNoSharedFolders($real);
        if (!is_dir($real)) $loc->requireFile($newName);
        $target = dirname($real) . '/' . $newName;
        if (file_exists($target)) throw new FileManagerException('Já existe item com esse nome.', 409);
        $directory = is_dir($real) && !is_link($real) ? realpath($real) : false;
        if (!rename($real, $target)) {
            throw new FileManagerException('Falha ao renomear o item.');
        }
        if ($directory !== false) {
            $this->moveFolderIcons($directory, realpath($target) ?: $target);
        }
        return ['ok' => true, 'vpath' => dirname($fromV) . '/' . $newName];
    }

    public function move(string $fromV, string $toDirV, ?int $userId = null): array
    {
        [$locF, $relF, $realF] = $this->resolveVirtualPath($fromV, $userId);
        [$locT, , $realT] = $this->resolveVirtualPath($toDirV, $userId);
        $this->assertWritable($locF);
        $this->assertWritable($locT);
        $sourceRoot = realpath($locF->path);
        $targetRoot = realpath($locT->path);
        if ($sourceRoot === false || $targetRoot === false
            || !$this->isInsideMount($realF, $sourceRoot) || !$this->isInsideMount($realT, $targetRoot)) {
            throw new FileManagerException('O caminho está fora do local autorizado.', 403);
        }
        if ($relF === '') throw new FileManagerException('Não é possível mover o local raiz.', 403);
        $this->assertNotMountedDirectory($realF);
        $this->assertNoSharedFolders($realF);
        if (!is_dir($realT)) throw new FileManagerException('Destino não é um diretório.', 404);
        $name = basename($realF);
        $target = $realT . '/' . $name;
        $source = realpath($realF);
        if ($source === false) throw new FileManagerException('Origem inexistente.', 404);
        if (realpath($target) === $source) return ['ok' => true, 'vpath' => $toDirV . '/' . $name];
        if (is_dir($realF) && $this->isInsideMount($realT, $source)) {
            throw new FileManagerException('O destino está dentro da pasta de origem.', 400);
        }
        if (is_link($realF)) {
            throw new FileManagerException('O gerenciador não move links simbólicos.', 409);
        }
        if (is_dir($source)) $this->assertPlainMoveTree($source,$locF,$locT);
        else $locT->requireFile($name);
        $destinationRoot = realpath($locT->path);
        if ($locT->limitBytes() !== null && $destinationRoot !== false
            && !$this->isInsideMount($realF, $destinationRoot)) {
            $bytes = is_dir($realF) ? $this->dirSize($realF) : filesize($realF);
            if ($bytes === false) throw new FileManagerException('Não foi possível medir a origem.');
            $this->assertQuota($locT, $bytes);
        }
        if (file_exists($target) || is_link($target)) {
            throw new FileManagerException('Já existe item com esse nome no destino.', 409);
        }
        $directory = is_dir($realF) ? realpath($realF) : false;
        if (!@rename($realF, $target)) {
            $this->copyToNewPath($realF, $target);
            $this->removeTree($realF);
            clearstatcache(true, $realF);
            if (file_exists($realF) || is_link($realF)) {
                throw new FileManagerException('A cópia foi criada no destino, mas não foi possível remover toda a origem.', 409);
            }
        }
        if ($directory !== false) {
            $this->moveFolderIcons($directory, realpath($target) ?: $target);
        }
        return ['ok' => true, 'vpath' => rtrim($toDirV, '/') . '/' . $name];
    }

    public function transferPath(string $path, int $userId, bool $write = false): string
    {
        [$location, $relative, $candidate] = $this->resolveVirtualPath($path, $userId);
        if ($write) $this->assertWritable($location);
        $root = realpath($location->path);
        $real = realpath($candidate);
        $expected = $root === false ? '' : $root;
        if ($relative !== '') $expected = rtrim($expected, '/' . chr(92)) . '/' . $relative;
        if ($root === false || $real === false || rtrim($this->iconPath($real), '/') !== rtrim($this->iconPath($expected), '/')
            || ($relative !== '' && is_link($candidate))) {
            throw new FileManagerException('O caminho da transferência contém um link ou está inacessível.', 403);
        }
        return $real;
    }

    public function assertTransferRemoval(string $path, int $userId): string
    {
        $real = $this->transferPath($path, $userId, true);
        if (count(explode('/', trim($path, '/'))) < 2) {
            throw new FileManagerException('A raiz da montagem está protegida.', 403);
        }
        $this->assertNotMountedDirectory($real);
        $this->assertNoSharedFolders($real);
        [$location] = $this->resolveVirtualPath($path,$userId);
        if (is_dir($real) && !empty($location->classification['extensions'])) $this->assertPlainMoveTree($real,$location);
        return $real;
    }

    public function removeTransferTree(string $path, int $userId): void
    {
        $real = $this->assertTransferRemoval($path, $userId);
        if (is_dir($real)) $this->assertPlainMoveTree($real);
        $this->removeTree($real);
        clearstatcache(true, $real);
        if (file_exists($real) || is_link($real)) {
            throw new FileManagerException('Não foi possível remover todos os itens da pasta.', 409);
        }
    }

    public function storeTransferFile(string $directory, string $name, $source, int $userId): string
    {
        $this->assertValidName($name);
        if (str_contains($name, '/') || str_contains($name, chr(92))) {
            throw new FileManagerException('Nome inválido para o arquivo de destino.', 400);
        }
        $real = $this->transferPath($directory, $userId, true);
        [$location] = $this->resolveVirtualPath($directory, $userId);
        $location->requireFile($name);
        $stat = fstat($source);
        if ($stat === false || !rewind($source)) throw new FileManagerException('Não foi possível ler o arquivo temporário.', 503);
        $this->assertQuota($location, $stat['size']);
        $target = rtrim($real, '/'.chr(92)) . '/' . $name;
        $output = @fopen($target, 'xb');
        if ($output === false) throw new FileManagerException('O destino já existe ou não pode ser gravado.', 409);
        $copied = false;
        try {
            $copied = stream_copy_to_stream($source, $output) === $stat['size'] && fflush($output);
            if (!$copied) throw new FileManagerException('A gravação do arquivo no destino ficou incompleta.', 503);
        } finally {
            fclose($output);
            if (!$copied) @unlink($target);
        }
        return rtrim($directory, '/') . '/' . $name;
    }

    public function copyItem(string $fromV, string $toDirV, int $userId): array
    {
        [$sourceLocation, $relative, $source] = $this->resolveVirtualPath($fromV, $userId);
        [$destinationLocation, , $directory] = $this->resolveVirtualPath($toDirV, $userId);
        $this->assertWritable($destinationLocation);
        if ($relative === '') throw new FileManagerException('Selecione um item dentro do local.', 400);
        if (!is_dir($directory)) throw new FileManagerException('A pasta de destino não existe.', 404);
        if (!is_readable($source)) throw new FileManagerException('Não foi possível ler a origem.', 403);
        $sourceRoot = realpath($sourceLocation->path);
        $targetRoot = realpath($destinationLocation->path);
        if ($sourceRoot === false || $targetRoot === false
            || is_link($source) || !$this->isInsideMount($source, $sourceRoot)
            || !$this->isInsideMount($directory, $targetRoot)) {
            throw new FileManagerException('A cópia não pode atravessar links ou sair dos locais autorizados.', 409);
        }
        if (is_dir($source)) {
            if ($this->isInsideMount($directory, $source)) {
                throw new FileManagerException('O destino está dentro da pasta de origem.', 400);
            }
            $this->assertPlainMoveTree($source,$sourceLocation,$destinationLocation);
        } elseif (!is_file($source)) {
            throw new FileManagerException('A origem precisa ser um arquivo ou uma pasta.', 400);
        } else {
            $destinationLocation->requireFile(basename($source));
        }
        if ($destinationLocation->limitBytes() !== null) {
            $size = is_dir($source) ? $this->dirSize($source) : filesize($source);
            if ($size === false) throw new FileManagerException('Não foi possível medir a origem.', 409);
            $this->assertQuota($destinationLocation, $size);
        }
        $name = basename($source);
        $this->copyToNewPath($source, rtrim($directory, '/') . '/' . $name);
        return ['ok' => true, 'vpath' => rtrim($toDirV, '/') . '/' . $name];
    }

    private function copyToNewPath(string $source, string $target): void
    {
        if (file_exists($target) || is_link($target)) {
            throw new FileManagerException('Já existe um item com esse nome no destino.', 409);
        }
        $stage = dirname($target) . '/.phpfileman-copy-' . bin2hex(random_bytes(12));
        if (!@mkdir($stage, 0700)) {
            throw new FileManagerException('Não foi possível preparar a pasta de destino.', 503);
        }
        $payload = $stage . '/item';
        try {
            if (!$this->copyTree($source, $payload)) {
                throw new FileManagerException('Não foi possível copiar o conteúdo para o destino.', 503);
            }
            clearstatcache(true, $target);
            if (file_exists($target) || is_link($target)) {
                throw new FileManagerException('Já existe um item com esse nome no destino.', 409);
            }
            if (!@rename($payload, $target)) {
                throw new FileManagerException('Não foi possível concluir a cópia no destino.', 503);
            }
        } finally {
            if (file_exists($payload) || is_link($payload)) $this->removeTree($payload);
            @rmdir($stage);
        }
    }

    private function assertPlainMoveTree(string $source, FileLocation ...$locations): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($entries as $entry) {
            if (!$entry->isDir()) {
                foreach ($locations as $location) $location->requireFile($entry->getFilename());
            }
            $path = $entry->getPathname();
            $resolved = realpath($path);
            if ($entry->isLink() || $resolved === false || $this->iconPath($path) !== $this->iconPath($resolved)) {
                throw new FileManagerException('A operação foi bloqueada porque a pasta contém um link ou ponto de montagem.', 409);
            }
        }
    }

    private function copyTree(string $src, string $dst): bool
    {
        if (is_link($src)) return false;
        if (is_file($src)) return copy($src, $dst);
        if (!is_dir($src)) return false;
        if (!mkdir($dst, 0775, true)) return false;
        foreach (scandir($src) as $e) {
            if ($e === '.' || $e === '..') continue;
            if (!$this->copyTree("$src/$e", "$dst/$e")) return false;
        }
        return true;
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        foreach (scandir($path) as $e) {
            if ($e === '.' || $e === '..') continue;
            $this->removeTree("$path/$e");
        }
        rmdir($path);
    }

    /** Salva upload (multipart) dentro de um diretório virtual, respeitando RO e cota */
    public function upload(string $dirV, array $file, ?int $userId = null, bool $uniqueName = true, int $replacedBytes = 0): array
    {
        [$loc, , $realDir] = $this->resolveVirtualPath($dirV, $userId);
        $this->assertWritable($loc);
        if (!is_dir($realDir)) throw new FileManagerException('Diretório de destino inexistente.', 404);
        if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            // permite também testes via CLI (sem is_uploaded_file)
            if (!isset($file['tmp_name']) || !is_file($file['tmp_name'])) {
                throw new FileManagerException('Arquivo enviado inválido.');
            }
        }
        $size = filesize($file['tmp_name']);
        if ($size === false) throw new FileManagerException('Não foi possível medir o arquivo enviado.');
        $this->assertQuota($loc, $size - $replacedBytes);

        $name = basename(str_replace('\\', '/', (string)($file['name'] ?? 'arquivo')));
        if ($name === '') $name = 'arquivo';
        $this->assertValidName($name);
        $loc->requireFile($name);
        $target = $realDir . '/' . $name;
        // evita sobrescrever silenciosamente
        if ($uniqueName && (file_exists($target) || is_link($target))) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $base = $ext ? substr($name, 0, -strlen($ext) - 1) : $name;
            $i = 1;
            do {
                $name = $base . "({$i})" . ($ext ? ".{$ext}" : '');
                $target = $realDir . '/' . $name;
            } while ((file_exists($target) || is_link($target)) && $i++ < 1000);
        }
        if (file_exists($target) || is_link($target)) {
            throw new FileManagerException('Não foi possível escolher um nome livre para o arquivo.', 409);
        }
        if (!move_uploaded_file($file['tmp_name'], $target) && !rename($file['tmp_name'], $target)) {
            throw new FileManagerException('Falha ao gravar arquivo.');
        }
        return ['ok' => true, 'name' => $name, 'vpath' => rtrim($dirV, '/') . '/' . $name, 'size' => $size];
    }

    public const CODE_LIMIT = 2 * 1024 * 1024;

    public static function codeContent(string $content, bool $writable, bool $legacyCsv = false): array
    {
        if (strlen($content) > self::CODE_LIMIT) {
            throw new FileManagerException('O editor aceita arquivos de até 2 MiB.', 413);
        }
        if ($legacyCsv && function_exists('iconv')) {
            $encoding = match (true) {
                str_starts_with($content, "\xFF\xFE") => 'UTF-16LE',
                str_starts_with($content, "\xFE\xFF") => 'UTF-16BE',
                preg_match('//u', $content) !== 1 &&
                    preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $content) === 0 => 'Windows-1252',
                default => null,
            };
            if ($encoding !== null) {
                $bytes = $encoding === 'Windows-1252' ? $content : substr($content, 2);
                $converted = @iconv($encoding, 'UTF-8', $bytes);
                if ($converted !== false) {
                    return self::codeContent($converted, false) + ['encoding' => $encoding];
                }
            }
        }
        if (str_contains($content, "\0") || preg_match('//u', $content) !== 1) {
            throw new FileManagerException('O editor aceita somente arquivos de texto UTF-8.', 415);
        }
        return ['content' => $content, 'hash' => hash('sha256', $content), 'writable' => $writable];
    }

    public function readCode(string $path, int $userId, bool $legacyCsv = false): array
    {
        $real = $this->transferPath($path, $userId);
        if (!is_file($real)) throw new FileManagerException('Arquivo não encontrado.', 404);
        $content = @file_get_contents($real, false, null, 0, self::CODE_LIMIT + 1);
        if ($content === false) throw new FileManagerException('Não foi possível ler o arquivo.', 403);
        [$location] = $this->resolveVirtualPath($path, $userId);
        return self::codeContent($content, !$location->isReadOnly() && is_writable($real) && is_writable(dirname($real)), $legacyCsv);
    }

    public function writeCode(string $path, string $content, string $expectedHash, int $userId, bool $copy = false): array
    {
        $real = $this->transferPath($path, $userId, true);
        $current = $this->readCode($path, $userId);
        if (!$copy && !hash_equals($current['hash'], $expectedHash)) {
            throw new FileManagerException('O arquivo mudou desde que foi aberto. Copie suas alterações e reabra o arquivo.', 409);
        }
        if (!$current['writable']) throw new FileManagerException('Arquivo somente leitura.', 403);
        $result = self::codeContent($content, true);
        [$location] = $this->resolveVirtualPath($path, $userId);
        if ($copy) {
            $this->assertQuota($location, strlen($content));
            return ['copyName' => $this->writeCodeCopy($real, $content)];
        }
        $growth = strlen($content) - strlen($current['content']);
        if ($growth > 0) $this->assertQuota($location, $growth);

        $this->replaceEditedFile($real, $content);
        return ['hash' => $result['hash']];
    }

    private function writeCodeCopy(string $original, string $content): string
    {
        $directory = dirname($original);
        $filename = basename($original);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        // Dotfiles such as .env keep their leading dot and full base name.
        $hasExtension = $extension !== '' && strlen($filename) > strlen($extension) + 1;
        $base = $hasExtension ? substr($filename, 0, -strlen($extension) - 1) : $filename;
        $suffix = $hasExtension ? '.' . $extension : '';
        $mode = PHP_OS_FAMILY === 'Windows' ? null : fileperms($original);
        if ($mode === false) throw new FileManagerException('Não foi possível ler as permissões do arquivo.', 500);

        for ($index = 0; $index < 1000; $index++) {
            $name = $base . ' - cópia' . ($index ? "($index)" : '') . $suffix;
            $this->assertValidName($name);
            $target = $directory . '/' . $name;
            $stream = @fopen($target, 'xb');
            if ($stream === false) {
                if (!file_exists($target) && !is_link($target)) {
                    throw new FileManagerException('Não foi possível criar a cópia na pasta original.', 500);
                }
                continue;
            }
            $permissions = $mode === null || @chmod($target, $mode & 0777);
            $written = $permissions ? @fwrite($stream, $content) : false;
            $closed = fclose($stream);
            if ($written !== strlen($content) || !$closed) {
                @unlink($target);
                throw new FileManagerException('Não foi possível gravar a cópia por completo.', 500);
            }
            return $name;
        }
        throw new FileManagerException('Não foi possível escolher um nome livre para a cópia.', 409);
    }

    private const EDITOR_UPLOAD_LIMIT = 24 * 1024 * 1024;
    private const OFFICE_EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];

    public function officeVersion(string $path, int $userId): array
    {
        $real = $this->transferPath($path, $userId);
        if (!is_file($real) || !is_readable($real)) {
            throw new FileManagerException('Documento indisponível.', 404);
        }
        [$location] = $this->resolveVirtualPath($path, $userId);
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        $size = @filesize($real);
        if (!in_array($ext, self::OFFICE_EXTENSIONS, true) || !class_exists(ZipArchive::class) ||
            $size === false || $size > self::EDITOR_UPLOAD_LIMIT || $location->isReadOnly() ||
            !is_writable($real) || !is_writable(dirname($real))) {
            return ['hash' => null];
        }
        $hash = @hash_file('sha256', $real);
        if ($hash === false) throw new FileManagerException('Não foi possível ler a versão do documento.', 500);
        return ['hash' => $hash];
    }

    public function writeOffice(string $path, array $file, string $expectedHash, int $userId, bool $copy = false): array
    {
        $real = $this->transferPath($path, $userId, true);
        $current = $this->officeVersion($path, $userId)['hash'];
        if ($current === null) throw new FileManagerException('Documento somente leitura.', 403);
        if (!$copy && !hash_equals($current, $expectedHash)) {
            throw new FileManagerException('O documento mudou desde que foi aberto. Exporte uma cópia das alterações e reabra o original.', 409);
        }
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        $size = $this->validateOfficeUpload($file, $ext);
        $upload = $file['tmp_name'];

        if ($copy) {
            $separator = strrpos($path, '/');
            $directory = substr($path, 0, $separator);
            $file['name'] = pathinfo($real, PATHINFO_FILENAME) . ' - cópia.' . $ext;
            $saved = $this->upload($directory, $file, $userId);
            return ['hash' => $expectedHash, 'copyName' => $saved['name']];
        }

        [$location] = $this->resolveVirtualPath($path, $userId);
        $growth = $size - (filesize($real) ?: 0);
        if ($growth > 0) $this->assertQuota($location, $growth);
        $content = @file_get_contents($upload, false, null, 0, self::EDITOR_UPLOAD_LIMIT + 1);
        if ($content === false || strlen($content) !== $size) {
            throw new FileManagerException('Não foi possível ler o documento recebido.', 500);
        }
        $this->replaceEditedFile($real, $content);
        return ['hash' => hash('sha256', $content)];
    }

    public function validateOfficeUpload(array $file, string $ext): int
    {
        if (!in_array($ext, self::OFFICE_EXTENSIONS, true) || !class_exists(ZipArchive::class)) {
            throw new FileManagerException('Formato Office indisponível. Verifique a extensão ZIP do PHP.', 415);
        }
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            throw new FileManagerException('Não foi possível receber o documento. Confira o limite de upload do PHP.', 400);
        }
        $upload = $file['tmp_name'];
        $size = @filesize($upload);
        if ($size === false || $size > self::EDITOR_UPLOAD_LIMIT) {
            throw new FileManagerException('O limite para salvar documentos é 24 MiB.', 413);
        }
        $signature = match ($ext) {
            'docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml',
            default => 'mimetype',
        };
        $zip = new ZipArchive();
        if ($zip->open($upload, ZipArchive::RDONLY) !== true) {
            throw new FileManagerException('O editor não retornou um documento válido.', 415);
        }
        try {
            $odfType = ['odt' => 'text', 'ods' => 'spreadsheet', 'odp' => 'presentation'][$ext] ?? null;
            if ($zip->locateName($signature) === false ||
                ($odfType !== null && $zip->getFromName('mimetype', 100) !== 'application/vnd.oasis.opendocument.' . $odfType) ||
                ($odfType === null && $zip->locateName('[Content_Types].xml') === false)) {
                throw new FileManagerException('O formato devolvido pelo editor difere do original.', 415);
            }
        } finally {
            $zip->close();
        }

        return $size;
    }

    private const IMAGE_TYPES = [
        'png' => IMAGETYPE_PNG, 'jpg' => IMAGETYPE_JPEG,
        'jpeg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP,
    ];

    public function imageVersion(string $path, int $userId): ?string
    {
        $real = $this->transferPath($path, $userId);
        [$location] = $this->resolveVirtualPath($path, $userId);
        $format = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        $size = is_file($real) ? @filesize($real) : false;
        if (!isset(self::IMAGE_TYPES[$format]) || $size === false || $size > self::EDITOR_UPLOAD_LIMIT ||
            $location->isReadOnly() || !is_readable($real) || !is_writable($real) || !is_writable(dirname($real))) {
            return null;
        }
        $this->validateImageFile($real, $format);
        $hash = @hash_file('sha256', $real);
        return $hash === false ? null : $hash;
    }

    private function validateImageFile(string $path, string $format): void
    {
        $image = @getimagesize($path);
        if (!$image || !isset(self::IMAGE_TYPES[$format]) || $image[2] !== self::IMAGE_TYPES[$format]) {
            throw new FileManagerException('A imagem não corresponde ao formato do arquivo.', 415);
        }
        [$width, $height] = $image;
        if ($width < 1 || $height < 1 || $width > 8192 || $height > 8192 || $width * $height > 32000000) {
            throw new FileManagerException('A imagem excede 8192 px por lado ou 32 milhões de pixels.', 413);
        }
    }

    public function validateImageUpload(array $file, string $format): int
    {
        $path = $file['tmp_name'] ?? null;
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new FileManagerException('Não foi possível receber a imagem. Confira o limite de upload do PHP.', 400);
        }
        $size = @filesize($path);
        if ($size === false || $size > self::EDITOR_UPLOAD_LIMIT) {
            throw new FileManagerException('O limite para salvar uma imagem é 24 MiB.', 413);
        }
        $this->validateImageFile($path, $format);
        return $size;
    }

    public function writeImage(string $path, array $file, string $expectedHash, int $userId, bool $copy): array
    {
        $real = $this->transferPath($path, $userId, true);
        $current = $this->imageVersion($path, $userId);
        if ($current === null) throw new FileManagerException('Imagem somente leitura.', 403);
        if (!$copy && !hash_equals($current, $expectedHash)) {
            throw new FileManagerException('A imagem mudou desde a abertura. Use Salvar como ou Salvar cópia para preservar o original.', 409);
        }
        $format = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        $size = $this->validateImageUpload($file, $format);
        if ($copy) {
            $directory = str_replace(chr(92), '/', dirname($path));
            $file['name'] = pathinfo($real, PATHINFO_FILENAME) . ' - cópia.' . $format;
            $saved = $this->upload($directory, $file, $userId);
            return ['copyName' => $saved['name']];
        }
        [$location] = $this->resolveVirtualPath($path, $userId);
        $growth = $size - (filesize($real) ?: 0);
        if ($growth > 0) $this->assertQuota($location, $growth);
        $contents = @file_get_contents($file['tmp_name'], false, null, 0, self::EDITOR_UPLOAD_LIMIT + 1);
        if ($contents === false || strlen($contents) !== $size) {
            throw new FileManagerException('Não foi possível ler a imagem recebida.', 500);
        }
        $this->replaceEditedFile($real, $contents);
        return ['hash' => hash('sha256', $contents)];
    }

    public function saveMusicTags(string $vpath, int $user, array $data): void
    {
        [$location, , $real] = $this->resolveVirtualPath($vpath, $user);
        $this->assertWritable($location);
        if (!is_writable($real)) throw new FileManagerException('O arquivo não permite gravação.', 403);
        $tag = Mp3TagEditor::prepare($real, $data);
        $this->assertQuota($location, $tag['growth']);
        $this->replaceEditedFile($real, static function (string $temporary) use ($real, $tag): bool {
            $input = @fopen($real, 'rb');
            if ($input === false) return false;
            $output = null;
            try {
                $output = @fopen($temporary, 'wb');
                if ($output === false || fseek($input, $tag['offset']) !== 0) return false;
                return fwrite($output, $tag['header']) === strlen($tag['header']) &&
                    stream_copy_to_stream($input, $output, $tag['audioLength']) === $tag['audioLength'] &&
                    fwrite($output, $tag['tail']) === strlen($tag['tail']) && fflush($output);
            } finally {
                if (is_resource($output)) fclose($output);
                fclose($input);
            }
        });
    }

    private function replaceEditedFile(string $real, string|callable $content): void
    {
        $directory = dirname($real);
        $temporary = @tempnam($directory, '.phpfileman-');
        if ($temporary === false) throw new FileManagerException('Não foi possível preparar a gravação.', 500);
        try {
            if ($this->iconPath(dirname($temporary)) !== $this->iconPath($directory) ||
                (is_string($content) ? @file_put_contents($temporary, $content) !== strlen($content) : !$content($temporary))) {
                throw new FileManagerException('Não foi possível gravar o arquivo temporário.', 500);
            }
            if (PHP_OS_FAMILY !== 'Windows') {
                $mode = fileperms($real);
                if ($mode === false || !@chmod($temporary, $mode & 0777)) {
                    throw new FileManagerException('Não foi possível preservar as permissões do arquivo.', 500);
                }
            }
            if (!@rename($temporary, $real)) {
                throw new FileManagerException('Não foi possível substituir o arquivo. Confira as permissões e se ele está em uso.', 500);
            }
        } finally {
            if (is_file($temporary)) @unlink($temporary);
        }
    }

    /** Conteúdo de arquivo pequeno (para pré-visualização/edição de texto) */
    public function readFile(string $vpath, ?int $userId = null, int $maxBytes = 2 * 1024 * 1024): array
    {
        [$loc, , $real] = $this->resolveVirtualPath($vpath, $userId);
        if (!is_file($real)) throw new FileManagerException('Arquivo não encontrado.', 404);
        $size = filesize($real) ?: 0;
        if ($size > $maxBytes) {
            throw new FileManagerException('Arquivo grande demais para pré-visualização.', 413);
        }
        $content = (string)file_get_contents($real);
        return [
            'vpath'   => $vpath,
            'name'    => basename($real),
            'size'    => $size,
            'mime'    => (new finfo(FILEINFO_MIME_TYPE))->file($real),
            'content' => $content,
            'isText'  => !str_contains((string)substr($content, 0, 8192), "\0"),
            'writable'=> !$loc->isReadOnly(),
        ];
    }

    /** Grava conteúdo de texto num arquivo existente ou novo */
    public function writeFile(string $vpath, string $content, ?int $userId = null): array
    {
        [$loc, $rel, $real] = $this->resolveVirtualPath($vpath, $userId);
        $this->assertWritable($loc);
        if ($rel === '') throw new FileManagerException('Caminho inválido.', 400);
        $loc->requireFile(basename($real));
        $exists = is_file($real);
        $extra = strlen($content) - ($exists ? (filesize($real) ?: 0) : 0);
        if ($extra > 0) $this->assertQuota($loc, $extra);
        if (file_put_contents($real, $content) !== strlen($content)) {
            throw new FileManagerException('Falha ao gravar arquivo.');
        }
        return ['ok' => true, 'size' => strlen($content)];
    }

    public function sendZip(array $paths,int $userId): void
    {
        $temporary = $this->buildZip($paths,$userId);
        try {
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="selecionados.zip"');
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . filesize($temporary));
            readfile($temporary);
        } finally {
            @unlink($temporary);
        }
    }

    public function saveZip(array $paths,string $directory,string $name,int $userId): string
    {
        if (!preg_match('/\.zip$/iD',$name)) throw new FileManagerException('Informe um nome com extensão .zip.',400);
        $temporary = $this->buildZip($paths,$userId);
        try {
            return $this->storeTemporary($temporary,$directory,$name,$userId);
        } finally {
            @unlink($temporary);
        }
    }

    private function storeTemporary(string $temporary,string $directory,string $name,int $userId): string
    {
        $input = @fopen($temporary,'rb');
        if ($input === false) throw new FileManagerException('Não foi possível ler o arquivo temporário.',503);
        try {
            return $this->storeTransferFile($directory,$name,$input,$userId);
        } finally {
            fclose($input);
        }
    }

    public function createTextNote(string $directory,string $name,string $content,int $userId): array
    {
        if (!preg_match('/\.txt$/iD',$name)) throw new FileManagerException('Use a extensão .txt para notas novas.',400);
        $result = self::codeContent($content,true);
        $temporary = tmpfile();
        if ($temporary === false) throw new FileManagerException('Não foi possível preparar o texto.',503);
        try {
            if (fwrite($temporary,$content) !== strlen($content)) throw new FileManagerException('Não foi possível preparar o texto.',503);
            $path = $this->storeTransferFile($directory,$name,$temporary,$userId);
            return ['path'=>$path,'hash'=>$result['hash']];
        } finally {
            fclose($temporary);
        }
    }

    private function openZip(string $path,int $userId): ZipArchive
    {
        if (!class_exists(ZipArchive::class)) throw new FileManagerException('O servidor precisa da extensão PHP zip.',501);
        $source = $this->transferPath($path,$userId);
        if (!is_file($source) || !preg_match('/\.zip$/iD',$source)) throw new FileManagerException('Selecione um arquivo ZIP.',400);
        $zip = new ZipArchive();
        if ($zip->open($source,ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new FileManagerException('Não foi possível abrir este ZIP.',400);
        }
        return $zip;
    }

    public function inspectZip(string $path,int $userId): array
    {
        $zip = $this->openZip($path,$userId);
        try {
            $entries = [];
            for ($index = 0; $index < min($zip->numFiles,300); $index++) {
                $stat = $zip->statIndex($index);
                if ($stat) $entries[] = ['name'=>$stat['name'],'size'=>$stat['size']];
            }
            return ['entries'=>$entries,'total'=>$zip->numFiles];
        } finally {
            $zip->close();
        }
    }

    public function unpackZip(string $path,string $directory,string $name,int $userId): string
    {
        $this->assertValidName($name);
        if (str_contains($name,'/') || str_contains($name,chr(92))) throw new FileManagerException('Nome inválido para a pasta de extração.',400);
        [$location] = $this->resolveVirtualPath($directory,$userId);
        $root = $this->transferPath($directory,$userId,true);
        if (!is_dir($root)) throw new FileManagerException('Pasta de destino indisponível.',404);
        $destination = rtrim($root,'/\\') . '/' . $name;
        if (file_exists($destination) || is_link($destination)) throw new FileManagerException('A pasta de extração já existe.',409);

        $zip = $this->openZip($path,$userId);
        $stage = null;
        try {
            if ($zip->numFiles > 5000) throw new FileManagerException('O ZIP excede 5.000 entradas.',413);
            $total = 0;
            $entries = [];
            $limit = 512 * 1024 * 1024;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if (!$stat || ($stat['encryption_method'] ?? 0) !== 0) {
                    throw new FileManagerException('A extração de entradas criptografadas não está disponível.',400);
                }
                $entry = $stat['name'];
                $folder = str_ends_with($entry,'/');
                $clean = $folder ? substr($entry,0,-1) : $entry;
                if (str_contains($clean,chr(92)) || str_contains($clean,':') || strlen($clean) > 1024) {
                    throw new FileManagerException('O ZIP contém um caminho de entrada inválido.',400);
                }
                foreach (explode('/',$clean) as $part) $this->assertValidName($part);
                if ($zip->getExternalAttributesIndex($index,$os,$attrs) && $os === ZipArchive::OPSYS_UNIX
                    && !in_array(($attrs >> 16) & 0170000,[0,0040000,0100000],true)) {
                    throw new FileManagerException('O ZIP contém um link ou um tipo de arquivo especial.',400);
                }
                if (!$folder) {
                    $location->requireFile(basename($clean));
                    $total += $stat['size'];
                    if ($total > $limit) throw new FileManagerException('O ZIP excede 512 MiB descompactados.',413);
                }
                $entries[] = [$clean,$folder,$stat];
            }
            $this->assertQuota($location,$total);
            $temporaryDir = rtrim($root,'/\\') . '/.pfm-unpack-' . bin2hex(random_bytes(12));
            if (!@mkdir($temporaryDir,0700)) throw new FileManagerException('Não foi possível criar a pasta temporária.',503);
            $stage = $temporaryDir;
            foreach ($entries as [$entry,$folder,$stat]) {
                $target = $stage . '/' . $entry;
                $parent = $folder ? $target : dirname($target);
                if (!is_dir($parent) && !@mkdir($parent,0700,true)) throw new FileManagerException('O ZIP contém caminhos conflitantes ou inválidos.',400);
                if (!$folder) $this->writeZipEntry($zip,$stat,$target);
            }
            if (file_exists($destination) || is_link($destination) || !@rename($stage,$destination)) {
                throw new FileManagerException('Não foi possível concluir a extração. Confira se a pasta de destino já existe.',409);
            }
            $stage = null;
            return rtrim($directory,'/') . '/' . $name;
        } finally {
            $zip->close();
            if ($stage !== null) $this->removeTree($stage);
        }
    }

    private function writeZipEntry(ZipArchive $zip,array $stat,string $target): void
    {
        $input = $zip->getStream($stat['name']);
        if ($input === false) throw new FileManagerException('Não foi possível ler uma entrada do ZIP.',400);
        try {
            $output = @fopen($target,'xb');
            if ($output === false) throw new FileManagerException('O ZIP contém entradas repetidas ou conflitantes.',400);
            try {
                $hash = hash_init('crc32b');
                $remaining = $stat['size'];
                while (($chunk = @fread($input,65536)) !== false && $chunk !== '') {
                    $remaining -= strlen($chunk);
                    if ($remaining < 0 || fwrite($output,$chunk) !== strlen($chunk)) break;
                    hash_update($hash,$chunk);
                }
                if ($chunk === false || $remaining !== 0 || !feof($input) ||
                    hash_final($hash) !== sprintf('%08x',$stat['crc'] & 0xffffffff) || !fflush($output)) {
                    throw new FileManagerException('Uma entrada do ZIP está corrompida ou incompleta.',400);
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
    }

    /** Gera um ZIP preservando os caminhos relativos à raiz virtual. */
    private function buildZip(array $paths, int $userId): string
    {
        if ($paths === [] || count($paths) > 500) {
            throw new FileManagerException('Selecione de 1 a 500 itens.', 400);
        }
        if (!class_exists(ZipArchive::class)) {
            throw new FileManagerException('O servidor precisa da extensão PHP zip.', 501);
        }

        $sources = [];
        foreach ($paths as $path) {
            if (!is_string($path) || str_contains($path, "\0")) {
                throw new FileManagerException('Caminho inválido.', 400);
            }
            [$location, $relative, $real] = $this->resolveVirtualPath($path, $userId);
            $base = realpath($location->path);
            $canonical = realpath($real);
            if ($base === false || $canonical === false || !is_readable($real)) {
                throw new FileManagerException('Item indisponível para download.', 404);
            }
            $expected = rtrim(str_replace('\\', '/', $base), '/') . '/' . $relative;
            $actual = rtrim(str_replace('\\', '/', $canonical), '/');
            $expected = rtrim($expected, '/');
            $matches = PHP_OS_FAMILY === 'Windows'
                ? strcasecmp($actual, $expected) === 0
                : $actual === $expected;
            if (!$matches) {
                throw new FileManagerException('O caminho selecionado contém um link simbólico.', 403);
            }
            $entry = $location->id . ($relative === '' ? '' : '/' . $relative);
            $sources[$entry] = [$canonical,$location];
        }

        $temporary = tempnam(sys_get_temp_dir(), 'phpfileman-');
        if ($temporary === false) {
            throw new FileManagerException('Não foi possível preparar o ZIP.', 500);
        }
        $zip = new ZipArchive();
        try {
            if ($zip->open($temporary, ZipArchive::OVERWRITE) !== true) {
                throw new FileManagerException('Não foi possível abrir o ZIP.', 500);
            }
            $entries = [];
            foreach ($sources as $entry => [$source,$location]) {
                $this->addZipEntry($zip, $source, (string)$entry, $entries,$location);
            }
            if (!$zip->close()) {
                throw new FileManagerException('Não foi possível finalizar o ZIP.', 500);
            }
            return $temporary;
        } catch (Throwable $error) {
            unset($zip);
            @unlink($temporary);
            throw $error;
        }
    }

    private function addZipEntry(ZipArchive $zip, string $source, string $entry, array &$entries, FileLocation $location): void
    {
        if (isset($entries[$entry]) || is_link($source) || $this->isZipStage(basename($source))) {
            return;
        }
        if (str_contains($entry, '\\')) {
            throw new FileManagerException('Um nome de arquivo é incompatível com ZIP.', 400);
        }
        if (is_dir($source)) {
            if (!$zip->addEmptyDir($entry)) {
                throw new FileManagerException('Não foi possível incluir a pasta no ZIP.', 500);
            }
            $entries[$entry] = true;
            foreach (new FilesystemIterator($source) as $child) {
                $this->addZipEntry($zip, $child->getPathname(), $entry . '/' . $child->getFilename(), $entries,$location);
            }
            return;
        }
        if (!$location->acceptsFile(basename($source))) return;
        if (!is_file($source) || !is_readable($source) || !$zip->addFile($source, $entry)) {
            throw new FileManagerException('Não foi possível incluir um arquivo no ZIP.', 500);
        }
        $entries[$entry] = true;
    }

    public function previewFile(string $vpath, int $userId, bool $ownerOnly = false): array
    {
        [$location, , $path] = $this->resolveVirtualPath($vpath, $userId);
        if ($ownerOnly && $location->userID !== $userId) {
            throw new FileManagerException('Compartilhe apenas mídias de locais que lhe pertencem.', 403);
        }
        $root = realpath($location->path);
        if ($root === false || !is_file($path) || !$this->isInsideMount($path, $root)) {
            throw new FileManagerException('Arquivo indisponível para visualização.', 404);
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        $supported = [
            'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp', 'image/x-ms-bmp',
            'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/vnd.wave',
            'audio/flac', 'audio/x-flac', 'audio/aac', 'audio/webm',
            'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime', 'video/x-matroska',
            'application/pdf',
        ];
        if (!in_array($mime, $supported, true)) {
            throw new FileManagerException('O formato não tem visualização integrada.', 415);
        }
        return [realpath($path), $mime, basename($path)];
    }

    public function sendPreview(string $vpath, int $userId, bool $head, ?string $range): void
    {
        [$path, $mime, $name] = $this->previewFile($vpath, $userId);
        $this->streamPreview($path, $mime, $name, $head, $range);
    }

    public function streamPreview(
        string $path,
        string $mime,
        string $name,
        bool $head,
        ?string $range,
        bool $embeddable = false,
        bool $attachment = false
    ): void {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new FileManagerException('Não foi possível abrir o arquivo.', 404);
        }
        try {
            $stat = fstat($stream);
            if ($stat === false) {
                throw new FileManagerException('Não foi possível medir o arquivo.', 500);
            }
            $size = $stat['size'];
            $interval = $range === null ? null : $this->previewRange($range, $size);
            [$start, $end] = $interval ?? [0, $size - 1];
            if ($start !== 0 && !$head && fseek($stream, $start) !== 0) {
                throw new FileManagerException('Não foi possível abrir este trecho do arquivo.', 500);
            }
            $remaining = $end - $start + 1;
            header('Content-Type: ' . $mime);
            $disposition = $attachment ? 'attachment' : 'inline';
            header("Content-Disposition: $disposition; filename*=UTF-8''" . rawurlencode($name));
            header('Content-Length: ' . $remaining);
            header('Accept-Ranges: bytes');
            header('X-Content-Type-Options: nosniff');
            if ($embeddable) {
                header_remove('X-Frame-Options');
                header("Content-Security-Policy: default-src 'none'");
            } else {
                header('X-Frame-Options: SAMEORIGIN');
                header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");
            }
            if ($interval !== null) {
                http_response_code(206);
                header("Content-Range: bytes $start-$end/$size");
            }
            if ($head) return;

            while ($remaining > 0 && !connection_aborted()) {
                $chunk = fread($stream, min($remaining, 65536));
                if ($chunk === false || $chunk === '') break;
                echo $chunk;
                $remaining -= strlen($chunk);
            }
        } finally {
            fclose($stream);
        }
    }

    /** @return array{int, int} */
    private function previewRange(string $header, int $size): array
    {
        if ($size > 0 && preg_match('/^bytes=([0-9]*)-([0-9]*)$/D', trim($header), $match)) {
            if ($match[1] === '' && (int)$match[2] > 0) {
                return [max(0, $size - (int)$match[2]), $size - 1];
            }
            if ($match[1] !== '') {
                $start = (int)$match[1];
                $end = $match[2] === '' ? $size - 1 : min((int)$match[2], $size - 1);
                if ($start <= $end) return [$start, $end];
            }
        }
        header("Content-Range: bytes */$size");
        throw new FileManagerException('Trecho de arquivo inválido.', 416);
    }

    public function sendDownload(string $vpath, ?int $userId = null): void
    {
        [, , $real] = $this->resolveVirtualPath($vpath, $userId);
        if (!is_file($real)) throw new FileManagerException('Arquivo não encontrado.', 404);
        header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file($real));
        header('Content-Length: ' . filesize($real));
        header('Content-Disposition: attachment; filename="' . addslashes(basename($real)) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($real);
        exit;
    }
}
