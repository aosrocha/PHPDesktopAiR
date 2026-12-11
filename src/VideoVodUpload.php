<?php
declare(strict_types=1);

final class VideoVodUpload
{
    private const SESSION_KEY = 'videoVodUpload';
    private const CHUNK = 512 * 1024;

    public static function start(int $user, mixed $size): array
    {
        if (!is_int($size) || $size < 1 || $size > VideoVod::MAX_BYTES) {
            throw new FileManagerException('Escolha uma lista M3U/M3U8 de até 128 MiB.',413);
        }
        $previous = $_SESSION[self::SESSION_KEY] ?? null;
        if ($previous && $previous['user'] === $user) @unlink($previous['path']);
        $file = tempnam(sys_get_temp_dir(), 'pfmvod-');
        if ($file === false) throw new FileManagerException('Não foi possível iniciar o upload.',503);
        $token = bin2hex(random_bytes(16));
        $_SESSION[self::SESSION_KEY] = ['user'=>$user,'path'=>$file,'token'=>$token,'size'=>$size,'offset'=>0,'started'=>time()];
        return ['token'=>$token,'chunkSize'=>self::CHUNK];
    }

    private static function state(int $user, mixed $token): array
    {
        $state = $_SESSION[self::SESSION_KEY] ?? null;
        if (!$state || $state['user'] !== $user || !is_string($token) || !hash_equals($state['token'],$token)) {
            throw new FileManagerException('O envio não está ativo. Selecione o arquivo novamente.',409);
        }
        if ($state['started'] < time() - 7200) {
            self::cancel($user,$token,false);
            throw new FileManagerException('O envio expirou. Selecione o arquivo novamente.',409);
        }
        return $state;
    }

    public static function chunk(int $user, array $data, array $file): int
    {
        $state = self::state($user,$data['token'] ?? null);
        $offset = $data['offset'] ?? null;
        if (!is_string($offset) || !ctype_digit($offset) || (int)$offset !== $state['offset']) {
            throw new FileManagerException('O bloco chegou fora de ordem. Inicie o envio novamente.',409);
        }
        $temporary = $file['tmp_name'] ?? '';
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($temporary) || !is_uploaded_file($temporary)) {
            throw new FileManagerException('O PHP recusou um bloco do upload.',400);
        }
        $length = min(self::CHUNK,$state['size']-$state['offset']);
        $contents = file_get_contents($temporary,false,null,0,self::CHUNK+1);
        if ($length <= 0 || $contents === false || strlen($contents) !== $length) {
            throw new FileManagerException('O tamanho do bloco recebido está incorreto.',400);
        }
        $output = @fopen($state['path'],'r+b');
        if ($output === false) throw new FileManagerException('O arquivo temporário de upload não está disponível.',503);
        try {
            if (fseek($output,$state['offset']) !== 0 || fwrite($output,$contents) !== $length || !fflush($output)) {
                throw new FileManagerException('Não foi possível gravar um bloco da lista.',503);
            }
        } finally {
            fclose($output);
        }
        return $_SESSION[self::SESSION_KEY]['offset'] = $state['offset'] + $length;
    }

    public static function finish(int $user, mixed $token): string
    {
        $state = self::state($user,$token);
        if ($state['offset'] !== $state['size']) throw new FileManagerException('O upload está incompleto.',409);
        unset($_SESSION[self::SESSION_KEY]);
        return $state['path'];
    }

    public static function cancel(int $user, mixed $token, bool $validate = true): void
    {
        $state = $validate ? self::state($user,$token) : $_SESSION[self::SESSION_KEY];
        @unlink($state['path']);
        unset($_SESSION[self::SESSION_KEY]);
    }
}
