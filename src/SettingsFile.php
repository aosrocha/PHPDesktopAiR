<?php
declare(strict_types=1);

final class SettingsFile
{
    public static function read(string $file): array
    {
        if (!is_file($file)) return [];
        $json = file_get_contents($file);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data)) throw new FileManagerException('Arquivo de configuração JSON inválido.', 400);
        return $data;
    }

    public static function save(string $file, array $data): void
    {
        $json = json_encode((object)$data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $directory = realpath(dirname($file));
        if ($directory === false || !is_writable($directory)) {
            throw new FileManagerException('O PHP precisa de permissão de escrita na pasta config.', 503);
        }
        $temp = tempnam($directory, '.settings-');
        if ($temp === false) throw new FileManagerException('O PHP não conseguiu criar o arquivo de configuração.', 503);
        try {
            $contents = $json . PHP_EOL;
            if (file_put_contents($temp, $contents) !== strlen($contents) || !rename($temp, $file)) {
                throw new FileManagerException('O PHP não conseguiu salvar a configuração. Confira as permissões da pasta config.', 503);
            }
        } finally {
            if (is_file($temp)) unlink($temp);
        }
    }
}
