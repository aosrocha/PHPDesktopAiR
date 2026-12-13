<?php
/**
 * FileLocation.php
 * Representa um "local" (mount) da raiz virtual do gerenciador de arquivos.
 *
 * Configuração de um local:
 *  - id          : identificador único (usado no caminho virtual: /{id}/...)
 *  - name        : nome exibido na árvore
 *  - type        : 'local' (fase 1) | futuramente 'webdav', 'gdrive', 's3', ...
 *  - path        : caminho padrão (relativo a config/ ou absoluto)
 *  - pathWindows : caminho específico para Windows
 *  - pathUnix    : caminho específico para Linux, FreeBSD e outros sistemas Unix
 *  - access      : 'RO' (somente leitura) ou 'RW' (leitura e escrita)
 *  - shared      : bool - pasta compartilhada entre todos os usuários?
 *  - sharedWith  : IDs de usuários com acesso de leitura a um local privado
 *  - userID      : dono do local; 0 ou null = pasta do sistema
 *  - limitKB     : limite de armazenamento em KB; 0 ou null = livre (ilimitado)
 *  - ownerUserID : quando shared, usuário dono real da pasta compartilhada
 */
declare(strict_types=1);

class FileLocation
{
    public string $id;
    public string $name;
    public string $type;      // local | webdav | gdrive | ...
    public string $path;      // path REAL resolvido (absoluto)
    public string $rawPath;   // path como configurado (pode ser relativo)
    public string $access;    // RO | RW
    /** @var list<int> */
    public array $sharedWith;
    public bool $shared;
    public bool $groupScoped = false;
    public ?array $classification = null;
    public ?array $selectedUsers;
    public ?int $userID;      // null/0 => pasta do sistema
    public ?int $limitKB;     // null/0 => livre
    public ?int $ownerUserID; // dono real quando shared

    /** Locais de tipo ainda não implementado são marcados como não suportados */
    private const SUPPORTED_TYPES = ['local'];

    public function __construct(array $cfg, string $basePath = '')
    {
        $this->id          = isset($cfg['id']) ? self::normalizeId((string)$cfg['id']) : '';
        $this->name        = (string)($cfg['name'] ?? $this->id);
        $this->type        = strtolower((string)($cfg['type'] ?? 'local'));
        $platformPath = $cfg[PHP_OS_FAMILY === 'Windows' ? 'pathWindows' : 'pathUnix'] ?? null;
        $this->rawPath     = is_string($platformPath) && $platformPath !== ''
            ? $platformPath
            : (string)($cfg['path'] ?? '');
        $this->access      = strtoupper((string)($cfg['access'] ?? 'RO'));
        $selected = $cfg['selectedUsers'] ?? null;
        $this->selectedUsers = is_array($selected)
            ? array_values(array_filter($selected, static fn($id): bool => is_int($id) && $id > 0))
            : null;
        $this->shared      = (bool)($cfg['shared'] ?? false);
        $recipients = $cfg['sharedWith'] ?? [];
        $this->sharedWith = is_array($recipients) ? array_values(array_filter(
            $recipients,
            static fn($id): bool => is_int($id) && $id > 0
        )) : [];
        $this->userID      = self::normalizeInt($cfg['userID'] ?? null);
        $this->limitKB     = self::normalizeInt($cfg['limitKB'] ?? null);
        $this->ownerUserID = self::normalizeInt($cfg['ownerUserID'] ?? null);

        if (!in_array($this->access, ['RO', 'RW'], true)) {
            $this->access = 'RO';
        }

        $candidate = str_replace('\\', '/', $this->rawPath);
        if ($candidate !== '' && $basePath !== '' && !self::isAbsolutePath($candidate)) {
            $candidate = $basePath . '/' . $candidate;
            $candidate = realpath($candidate) ?: $candidate;
        }
        $this->path = self::normalizeRealPath($candidate);
    }

    /** Wrapper público para normalização de path (usado pelo FileManager) */
    public static function normalizeRealPathPublic(string $path): string
    {
        return self::normalizeRealPath($path);
    }

    /** Wrapper público para normalização de id (usado pelo FileManager) */
    public static function normalizeIdPublic(string $id): string
    {
        return self::normalizeId($id);
    }

    /** Normaliza/cria o path absoluto sem trechos "..", mesmo se não existir ainda */
    private static function normalizeRealPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $root = '';
        if (preg_match('#^(?:[A-Za-z]:/|//[^/]+/[^/]+(?:/|$))#', $path, $match)) {
            $root = rtrim($match[0], '/') . '/';
            $path = substr($path, strlen($match[0]));
        } elseif (str_starts_with($path, '/')) {
            $root = '/';
        }

        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') continue;
            if ($seg === '..') {
                if ($parts !== [] && end($parts) !== '..') {
                    array_pop($parts);
                } elseif ($root === '') {
                    $parts[] = $seg;
                }
            } else {
                $parts[] = $seg;
            }
        }
        return $root . implode('/', $parts);
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:/#', $path) === 1;
    }

    private static function normalizeId(string $id): string
    {
        // id só pode conter letras, números, _ e - (vira segmento de caminho virtual)
        return preg_replace('/[^A-Za-z0-9_\-]/', '', $id) ?? '';
    }

    private static function normalizeInt(mixed $v): ?int
    {
        if ($v === null || $v === '' || $v === false) return null;
        $i = (int)$v;
        return $i > 0 ? $i : null; // 0 vira null (sistema / limite livre)
    }

    public function isSupported(): bool
    {
        return in_array($this->type, self::SUPPORTED_TYPES, true);
    }

    public function isReadOnly(): bool
    {
        return $this->access === 'RO';
    }

    public function isSystemFolder(): bool
    {
        return $this->userID === null;
    }

    public function grantsReadTo(?int $userId): bool
    {
        return !$this->isSystemFolder() && !$this->shared && $this->userID !== $userId
            && in_array($userId, $this->sharedWith, true);
    }

    /** Limite em bytes; null = livre */
    public function limitBytes(): ?int
    {
        return ($this->limitKB === null || $this->limitKB <= 0) ? null : $this->limitKB * 1024;
    }

    public function allowsApplication(?string $application): bool
    {
        return $application===null || $this->classification===null ||
            in_array($application,$this->classification['apps'],true);
    }

    public function acceptsFile(string $name): bool
    {
        $extensions=$this->classification['extensions'] ?? [];
        return !$extensions || in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),$extensions,true);
    }

    public function requireFile(string $name): void
    {
        if (!$this->acceptsFile($name)) {
            throw new FileManagerException('A extensão do arquivo não é permitida neste local.',415);
        }
    }

    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'type'        => $this->type,
            'path'        => $this->path,
            'access'      => $this->access,
            'shared'      => $this->shared,
            'userID'      => $this->userID,
            'limitKB'     => $this->limitKB,
            'limitBytes'  => $this->limitBytes(),
            'ownerUserID' => $this->ownerUserID,
            'supported'   => $this->isSupported(),
            'classification' => $this->classification,
        ];
    }
}
