<?php
declare(strict_types=1);

final class Mp3Tags
{
    private const FIELDS = [
        'TT2'=>'title', 'TIT2'=>'title', 'TP1'=>'artist', 'TPE1'=>'artist',
        'TAL'=>'album', 'TALB'=>'album', 'TYE'=>'year', 'TYER'=>'year', 'TDRC'=>'year',
    ];

    public static function read(string $path): array
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) return [];
        try {
            $header = fread($stream, 10);
            $tags = is_string($header) && strlen($header) === 10 && substr($header, 0, 3) === 'ID3'
                ? self::readFrames($stream, $header) : [];
            if (count($tags) < 4 && fseek($stream, -128, SEEK_END) === 0) {
                $tail = fread($stream, 128);
                if (is_string($tail) && strlen($tail) === 128 && str_starts_with($tail, 'TAG')) {
                    foreach (['title'=>[3,30], 'artist'=>[33,30], 'album'=>[63,30], 'year'=>[93,4]] as $key=>[$offset,$size]) {
                        self::put($tags, $key, self::decode(substr($tail, $offset, $size), 0));
                    }
                }
            }
            return $tags;
        } finally {
            fclose($stream);
        }
    }

    public static function artwork(string $path): ?array
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) return null;
        try {
            $header = fread($stream, 10);
            if (!is_string($header) || strlen($header) !== 10 || !str_starts_with($header, 'ID3')) return null;
            $pictures = self::readFrames($stream, $header, true);
            return $pictures['front'] ?? $pictures['other'] ?? null;
        } finally {
            fclose($stream);
        }
    }

    private static function picture(string $data, int $version): ?array
    {
        if (strlen($data) < 6) return null;
        $end = $version === 2 ? 3 : strpos($data, "\0", 1);
        if ($end === false || !isset($data[$end + 1])) return null;
        $type = ord($data[$end + 1]);
        $step = in_array(ord($data[0]), [1,2], true) ? 2 : 1;
        $start = $end + 2;
        $length = strlen($data);
        for ($cursor = $start; $cursor + $step < $length; $cursor += $step) {
            if (substr($data, $cursor, $step) !== str_repeat("\0", $step)) continue;
            $bytes = substr($data, $cursor + $step);
            $info = @getimagesizefromstring($bytes);
            if ($info === false || $info[0] > 4096 || $info[1] > 4096) return null;
            $mime = match ($info[2]) {
                IMAGETYPE_JPEG=>'image/jpeg', IMAGETYPE_PNG=>'image/png',
                IMAGETYPE_GIF=>'image/gif', IMAGETYPE_WEBP=>'image/webp', default=>null,
            };
            return $mime === null ? null : compact('bytes','mime','type');
        }
        return null;
    }

    public static function syncSize(string $bytes): int
    {
        $size = 0;
        foreach (str_split($bytes) as $byte) {
            $value = ord($byte);
            if ($value >= 128) return -1;
            $size = ($size << 7) | $value;
        }
        return $size;
    }

    private static function readFrames($stream, string $header, bool $artwork = false): array
    {
        $version = ord($header[3]);
        $flags = ord($header[5]);
        $length = self::syncSize(substr($header, 6, 4));
        if ($length <= 0 || !in_array($version, [2,3,4], true) || ($version === 2 && ($flags & 0x40))) return [];
        $body = fread($stream, min($length, ($artwork ? 8 : 2) * 1024 * 1024));
        if ($body === false) return [];
        if ($version < 4 && ($flags & 0x80)) $body = str_replace("\xff\0", "\xff", $body);
        $end = strlen($body);
        $offset = 0;
        if ($version >= 3 && ($flags & 0x40)) {
            if ($end < 4) return [];
            $offset = $version === 3 ? unpack('N', substr($body, 0, 4))[1] + 4
                : self::syncSize(substr($body, 0, 4));
            if ($offset < 4) return [];
        }
        $headerSize = $version === 2 ? 6 : 10;
        $idSize = $version === 2 ? 3 : 4;
        $tags = [];
        while ($offset + $headerSize <= $end && ($artwork ? !isset($tags['front']) : count($tags) < 4)) {
            $id = substr($body, $offset, $idSize);
            if (!preg_match('/^[A-Z0-9]+$/D', $id)) break;
            $sizeBytes = substr($body, $offset + $idSize, $idSize);
            $size = match ($version) {
                2 => unpack('N', "\0" . $sizeBytes)[1],
                3 => unpack('N', $sizeBytes)[1],
                4 => self::syncSize($sizeBytes),
            };
            $frameFlags = $version === 2 ? 0 : ord($body[$offset + 9]);
            $offset += $headerSize;
            if ($size < 0 || $size > $end - $offset) break;
            $compressedOrEncrypted = $version === 3 ? ($frameFlags & 0xc0) : ($frameFlags & 0x0c);
            $wanted = $artwork ? in_array($id, ['APIC','PIC'], true) : ($size <= 4096 && isset(self::FIELDS[$id]));
            if ($size > 1 && $wanted && !$compressedOrEncrypted) {
                $data = substr($body, $offset, $size);
                if ($version === 3 && ($frameFlags & 0x20)) $data = substr($data, 1);
                if ($version === 4) {
                    if (($flags & 0x80) || ($frameFlags & 0x02)) $data = str_replace("\xff\0", "\xff", $data);
                    if ($frameFlags & 0x40) $data = substr($data, 1);
                    if ($frameFlags & 0x01) $data = substr($data, 4);
                }
                if ($artwork) {
                    $picture = self::picture($data, $version);
                    if ($picture !== null) {
                        $key = $picture['type'] === 3 ? 'front' : 'other';
                        $tags[$key] ??= $picture;
                    }
                } elseif ($data !== '') {
                    self::put($tags, self::FIELDS[$id], self::decode(substr($data, 1), ord($data[0])));
                }
            }
            $offset += $size;
        }
        return $tags;
    }

    public static function decode(string $bytes, int $format): string
    {
        if ($format === 3) return preg_match('//u', $bytes) ? $bytes : '';
        if ($format === 0) return preg_replace_callback('/[\x80-\xff]/', static function (array $match): string {
            $byte = ord($match[0]);
            return chr(0xc0 | ($byte >> 6)) . chr(0x80 | ($byte & 0x3f));
        }, $bytes);
        if (!in_array($format, [1,2], true)) return '';
        $encoding = $format === 1 ? 'UTF-16' : 'UTF-16BE';
        if (function_exists('mb_convert_encoding')) return mb_convert_encoding($bytes, 'UTF-8', $encoding);
        return function_exists('iconv') ? (@iconv($encoding, 'UTF-8', $bytes) ?: '') : '';
    }

    private static function put(array &$tags, string $key, string $value): void
    {
        if (isset($tags[$key])) return;
        $parts = explode("\0", trim($value));
        $value = trim(implode(' / ', array_filter($parts, static fn(string $part): bool => trim($part) !== '')));
        if ($key === 'year') $value = preg_match('/^[0-9]{4}/', $value) ? substr($value, 0, 4) : '';
        if ($value !== '') $tags[$key] = $value;
    }
}
