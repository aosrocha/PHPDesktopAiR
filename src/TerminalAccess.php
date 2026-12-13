<?php
declare(strict_types=1);

final class TerminalAccess
{
    private const DURATION = 3600;
    private const TICKET_TTL = 25;

    public static function settings(): array
    {
        $path = dirname(__DIR__) . '/config/terminal.local.json';
        $raw = is_readable($path) ? @file_get_contents($path) : false;
        $data = $raw === false ? null : json_decode($raw,true);
        if (!is_array($data) || ($data['enabled'] ?? false) !== true) return [];

        $origin = $data['origin'] ?? '';
        $socket = $data['webSocketPath'] ?? '/terminal/';
        if (!is_string($origin) || !preg_match('~^(?:https://[a-zA-Z0-9.-]+|http://(?:localhost|127\.0\.0\.1))(?::\d{1,5})?$~D',$origin) ||
            !is_string($socket) || !preg_match('~^/(?:[a-zA-Z0-9_-]+/)+$~D',$socket)) {
            throw new FileManagerException('Confira origin e webSocketPath em config/terminal.local.json.',503);
        }
        $data['webSocketPath'] = $socket;
        return $data;
    }

    public static function targets(array $settings): array
    {
        $targets = [];
        if (($settings['enableLocal'] ?? false) === true) $targets['local'] = 'Terminal local';
        foreach ((array)($settings['sshTargets'] ?? []) as $id => $target) {
            if (is_string($id) && $id !== 'local' && preg_match('/^[a-zA-Z0-9_-]{1,32}$/D',$id)
                && is_array($target) && is_string($target['label'] ?? null)) {
                $targets[$id] = $target['label'];
            }
        }
        return $targets;
    }

    public static function requireOrigin(array $settings): void
    {
        if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $settings['origin']) {
            throw new FileManagerException('Origem do terminal não autorizada.',403);
        }
    }

    public static function issue(array $settings,int $user,string $target): array
    {
        if (!array_key_exists($target,self::targets($settings))) {
            throw new FileManagerException('Destino do terminal indisponível.',400);
        }
        $now = time();
        $grants = array_filter($_SESSION['terminalGrants'] ?? [],static fn(array $grant): bool => $grant['until'] > $now);
        if (count($grants) >= 6) $grants = array_slice($grants,-5,null,true);
        $id = bin2hex(random_bytes(24));
        $grant = ['user'=>$user,'target'=>$target,'until'=>$now+self::DURATION];
        $ticket = self::sign($settings,$grant + ['grant'=>$id,'type'=>'start']);
        $grants[$id] = $grant;
        $_SESSION['terminalGrants'] = $grants;
        return ['ticket'=>$ticket,'grant'=>$id];
    }

    public static function renew(array $settings,int $user,string $id): array
    {
        if (!preg_match('/^[a-f0-9]{48}$/D',$id)) throw new FileManagerException('Sessão do terminal inválida.',400);
        $grant = $_SESSION['terminalGrants'][$id] ?? null;
        if (!$grant || $grant['user'] !== $user || $grant['until'] <= time() || !array_key_exists($grant['target'],self::targets($settings))) {
            throw new FileManagerException('Sessão do terminal encerrada.',403);
        }
        return ['ticket'=>self::sign($settings,$grant + ['grant'=>$id,'type'=>'renew'])];
    }

    private static function sign(array $settings,array $claims): string
    {
        $filename = $settings['privateKey'] ?? '';
        if (!is_string($filename) || !preg_match('~^(?:[A-Za-z]:[\\\\/]|/)[^\x00-\x1f]+\.pem$~D',$filename)
            || !function_exists('openssl_sign')) {
            throw new FileManagerException('Configure o caminho absoluto da chave privada do terminal e ative OpenSSL.',503);
        }
        $path = realpath($filename);
        $documentRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($path === false || $documentRoot === false || is_link($filename)) {
            throw new FileManagerException('A chave privada precisa estar acessível fora da raiz pública.',503);
        }
        $canonical = str_replace(chr(92),'/',$path);
        $webRoot = rtrim(str_replace(chr(92),'/',$documentRoot),'/') . '/';
        if (PHP_OS_FAMILY === 'Windows') {
            $canonical = strtolower($canonical);
            $webRoot = strtolower($webRoot);
        }
        if (str_starts_with($canonical,$webRoot)) {
            throw new FileManagerException('A chave privada do terminal está dentro da raiz pública.',503);
        }
        $key = @file_get_contents($path,false,null,0,8192);
        $claims += ['origin'=>$settings['origin'],'expires'=>time()+self::TICKET_TTL];
        $encoded = self::encode(json_encode($claims,JSON_THROW_ON_ERROR));
        if ($key === false || !@openssl_sign($encoded,$signature,$key,OPENSSL_ALGO_SHA256)) {
            throw new FileManagerException('Não foi possível assinar a sessão do terminal.',503);
        }
        return $encoded . '.' . self::encode($signature);
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value),'+/','-_'),'=');
    }
}
