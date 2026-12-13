<?php
declare(strict_types=1);

final class RemotePreview
{
    private const LIMIT = 25 * 1024 * 1024;
    private const TYPES = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif',
        'image/bmp', 'image/x-ms-bmp', 'application/pdf',
    ];

    public static function send(callable $fetch): void
    {
        $stream = tmpfile();
        if ($stream === false) throw new FileManagerException('Não foi possível preparar a prévia remota.', 503);
        try {
            try {
                $fetch($stream, self::LIMIT);
            } catch (FileManagerException $error) {
                if ($error->getCode() !== 413) throw $error;
                throw new FileManagerException('A prévia remota aceita arquivos de até 25 MiB. Use Baixar.', 413);
            }
            $stat = fstat($stream);
            if ($stat === false || !rewind($stream)) {
                throw new FileManagerException('Não foi possível ler a prévia remota.', 503);
            }
            if ($stat['size'] > self::LIMIT) {
                throw new FileManagerException('A prévia remota aceita arquivos de até 25 MiB. Use Baixar.', 413);
            }
            $sample = fread($stream, 16384);
            $mime = is_string($sample) && $sample !== '' ? (new finfo(FILEINFO_MIME_TYPE))->buffer($sample) : null;
            if (!in_array($mime, self::TYPES, true)
                || ($mime === 'application/pdf' && !str_starts_with($sample, '%PDF-'))) {
                throw new FileManagerException('A prévia remota está disponível para imagens compatíveis e PDFs. Use Baixar para este item.', 415);
            }
            if (!rewind($stream)) throw new FileManagerException('Não foi possível ler a prévia remota.', 503);
            header('Content-Type: ' . $mime);
            header('Content-Disposition: attachment');
            header('Content-Length: ' . $stat['size']);
            header('X-Content-Type-Options: nosniff');
            fpassthru($stream);
        } finally {
            fclose($stream);
        }
    }
}
