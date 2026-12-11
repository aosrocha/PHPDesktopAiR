<?php
declare(strict_types=1);

require_once __DIR__ . '/Mp3Tags.php';

final class Mp3TagEditor
{
    private const TEXT = ['TIT2'=>'title','TPE1'=>'artist','TALB'=>'album','TPE2'=>'albumArtist',
        'TRCK'=>'trackNumber','TPOS'=>'discNumber','TCON'=>'genre','TYER'=>'year','TDRC'=>'year'];
    private const MAX_TAG = 16 * 1024 * 1024;
    private const MAX_COVER = 2 * 1024 * 1024;

    /** Preserve all untouched frames in their original ID3 version. */
    private static function tag(string $path): array
    {
        $input = @fopen($path, 'rb');
        if ($input === false) throw new FileManagerException('Não foi possível ler o MP3.', 404);
        try {
            $stat = fstat($input);
            $head = fread($input, 10);
            if ($stat === false || $head === false) throw new FileManagerException('Não foi possível ler o MP3.', 500);
            $version = 4;
            $offset = 0;
            $frames = [];
            if (str_starts_with($head, 'ID3')) {
                $version = strlen($head) === 10 ? ord($head[3]) : 0;
                $size = strlen($head) === 10 ? Mp3Tags::syncSize(substr($head, 6, 4)) : -1;
                if (!in_array($version, [3,4], true) || ord($head[5] ?? "\xff") !== 0 ||
                    $size < 0 || $size > self::MAX_TAG || $size + 10 > $stat['size']) {
                    throw new FileManagerException('Esta variante de ID3 só pode ser lida. Use uma tag ID3v2.3 ou ID3v2.4 padrão para editar.', 415);
                }
                $offset = 10 + $size;
                $body = $size ? stream_get_contents($input, $size) : '';
                if ($body === false || strlen($body) !== $size) throw new FileManagerException('Tag ID3 incompleta.', 415);
                for ($cursor = 0; $cursor < $size;) {
                    if ($body[$cursor] === "\0" && trim(substr($body, $cursor), "\0") === '') break;
                    $id = substr($body, $cursor, 4);
                    if ($size - $cursor < 10 || !preg_match('/^[A-Z0-9]{4}$/D', $id)) {
                        throw new FileManagerException('Tag ID3 inválida; o arquivo foi preservado.', 415);
                    }
                    $bytes = substr($body, $cursor + 4, 4);
                    $length = $version === 4 ? Mp3Tags::syncSize($bytes) : unpack('N', $bytes)[1];
                    $cursor += 10;
                    if ($length < 0 || $length > $size - $cursor) throw new FileManagerException('Quadro ID3 inválido.', 415);
                    if (count($frames) >= 4096) throw new FileManagerException('A tag contém quadros demais para edição.', 413);
                    $flags = substr($body, $cursor - 2, 2);
                    $frames[] = [$id, $flags, substr($body, $cursor, $length)];
                    $cursor += $length;
                }
            }
            $tail = '';
            if ($stat['size'] - $offset >= 128 && fseek($input, -128, SEEK_END) === 0) {
                $candidate = fread($input, 128);
                if (is_string($candidate) && strlen($candidate) === 128 && str_starts_with($candidate, 'TAG')) $tail = $candidate;
            }
            $audioLength = $stat['size'] - $offset - strlen($tail);
            $revision = hash('sha256', serialize([$head, $version, $offset, $frames, $tail, $stat['size'], $stat['mtime'], $stat['ino']]));
            return compact('version','offset','frames','tail','audioLength','revision');
        } finally {
            fclose($input);
        }
    }

    private static function textAfterDescription(string $value, int $format): string
    {
        $step = in_array($format, [1,2], true) ? 2 : 1;
        for ($offset = 0; $offset + $step <= strlen($value); $offset += $step) {
            if (substr($value, $offset, $step) === str_repeat("\0", $step)) return substr($value, $offset + $step);
        }
        return '';
    }

    private static function pictureType(string $data): ?int
    {
        $end = strpos($data, "\0", 1);
        return $end === false || !isset($data[$end + 1]) ? null : ord($data[$end + 1]);
    }

    public static function inspect(string $path): array
    {
        $tag = self::tag($path);
        $values = Mp3Tags::read($path);
        $cover = null;
        foreach ($tag['frames'] as [$id, $flags, $data]) {
            if ($data === '' || $flags[1] !== "\0") continue;
            $format = ord($data[0]);
            if (isset(self::TEXT[$id]) && !isset($values[self::TEXT[$id]])) {
                $values[self::TEXT[$id]] = trim(Mp3Tags::decode(substr($data, 1), $format));
            }
            if ($id === 'USLT' && !isset($values['lyrics'])) {
                $values['lyrics'] = Mp3Tags::decode(self::textAfterDescription(substr($data, 4), $format), $format);
            }
            if ($id === 'APIC' && self::pictureType($data) === 3 && $cover === null) {
                $start = strpos($data, "\0", 1) + 2;
                $image = self::textAfterDescription(substr($data, $start), $format);
                $mime = self::imageMime($image);
                if ($mime !== null) $cover = 'data:' . $mime . ';base64,' . base64_encode($image);
            }
        }
        return ['fields'=>$values, 'cover'=>$cover, 'revision'=>$tag['revision']];
    }

    public static function lyrics(string $path): string
    {
        $tag = self::tag($path);
        foreach ($tag['frames'] as [$id, $flags, $data]) {
            if ($id === 'USLT' && $flags[1] === "\0" && strlen($data) > 4) {
                $format = ord($data[0]);
                return Mp3Tags::decode(self::textAfterDescription(substr($data, 4), $format), $format);
            }
        }
        return '';
    }

    private static function imageMime(string $bytes): ?string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_COVER) return null;
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] > 4096 || $info[1] > 4096) return null;
        return match ($info[2]) { IMAGETYPE_JPEG=>'image/jpeg', IMAGETYPE_PNG=>'image/png', default=>null };
    }

    private static function syncBytes(int $length): string
    {
        return chr(($length >> 21) & 127) . chr(($length >> 14) & 127) . chr(($length >> 7) & 127) . chr($length & 127);
    }

    private static function encodedText(string $value, int $version): string
    {
        if ($version === 4) return "\x03" . $value;
        $utf16 = function_exists('iconv') ? @iconv('UTF-8', 'UTF-16LE', $value)
            : (function_exists('mb_convert_encoding') ? mb_convert_encoding($value, 'UTF-16LE', 'UTF-8') : false);
        if ($utf16 === false) throw new FileManagerException('A extensão iconv ou mbstring é necessária para editar texto em ID3v2.3.', 503);
        return "\x01\xff\xfe" . $utf16;
    }

    public static function prepare(string $path, array $data): array
    {
        $tag = self::tag($path);
        $revision = $data['revision'] ?? null;
        if (!is_string($revision) || !hash_equals($tag['revision'], $revision)) {
            throw new FileManagerException('O MP3 mudou desde a abertura. Abra o editor novamente.', 409);
        }
        $action = $data['coverAction'] ?? 'keep';
        if (!in_array($action, ['keep','remove','replace'], true)) throw new FileManagerException('Opção de capa inválida.', 400);
        $version = $tag['version'];
        $untouched = [];
        foreach ($tag['frames'] as [$id,$flags,$bytes]) {
            $editedPicture = $id === 'APIC' && $action !== 'keep' && self::pictureType($bytes) === 3;
            if (($id === 'APIC' && $action !== 'keep' || isset(self::TEXT[$id]) || $id === 'USLT') && $flags[1] !== "\0") {
                throw new FileManagerException('Esta faixa possui tags protegidas ou comprimidas.', 415);
            }
            if (!isset(self::TEXT[$id]) && $id !== 'USLT' && !$editedPicture) $untouched[] = [$id,$flags,$bytes];
        }
        $frames = [];
        foreach (array_unique(self::TEXT + ['USLT'=>'lyrics']) as $id=>$key) {
            if ($key === 'year') $id = $version === 4 ? 'TDRC' : 'TYER';
            $value = $data[$key] ?? '';
            if (!is_string($value) || strlen($value) > ($key === 'lyrics' ? 65536 : 512) ||
                str_contains($value, "\0") || !preg_match('//u', $value) ||
                ($key === 'year' && $value !== '' && !preg_match('/^[0-9]{4}$/D', $value))) {
                throw new FileManagerException('Informe tags de texto válidas. O ano deve ter quatro dígitos.', 400);
            }
            if ($value === '') continue;
            $encoded = self::encodedText($value, $version);
            if ($id === 'USLT') {
                $encoded = $encoded[0] . 'por' . ($version === 4 ? "\0" : "\xff\xfe\0\0") . substr($encoded, 1);
            }
            $frames[] = [$id,"\0\0",$encoded];
        }
        if ($action === 'replace') {
            $cover = $data['cover'] ?? '';
            if (!is_string($cover) || strlen($cover) > self::MAX_COVER * 1.4 ||
                !preg_match('~^data:image/(?:png|jpeg);base64,([a-zA-Z0-9+/=]+)$~D', $cover, $parts)) {
                throw new FileManagerException('Escolha uma capa PNG ou JPEG de até 2 MiB.', 400);
            }
            $image = base64_decode($parts[1], true);
            $mime = $image === false ? null : self::imageMime($image);
            if ($mime === null) throw new FileManagerException('Capa inválida ou maior que 4096 × 4096 pixels.', 400);
            $frames[] = ['APIC',"\0\0","\0" . $mime . "\0\x03\0" . $image];
        }
        $body = '';
        foreach (array_merge($frames, $untouched) as [$id,$flags,$bytes]) {
            $length = strlen($bytes);
            $body .= $id . ($version === 4 ? self::syncBytes($length) : pack('N', $length)) . $flags . $bytes;
        }
        if (strlen($body) > self::MAX_TAG) throw new FileManagerException('A tag resultante é grande demais.', 413);
        $header = $body === '' ? '' : 'ID3' . chr($version) . "\0\0" . self::syncBytes(strlen($body)) . $body;
        // Clear legacy text fields so deleted values cannot reappear from ID3v1.
        $tail = $tag['tail'] === '' ? '' : 'TAG' . str_repeat("\0", 94) . substr($tag['tail'], 97);
        return ['header'=>$header, 'tail'=>$tail, 'offset'=>$tag['offset'], 'audioLength'=>$tag['audioLength'],
            'growth'=>strlen($header) - $tag['offset']];
    }
}
