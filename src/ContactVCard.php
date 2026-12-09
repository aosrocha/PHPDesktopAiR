<?php
declare(strict_types=1);

final class ContactVCard
{
    public static function parse(string $encoded): array
    {
        $value = strlen($encoded) <= 666668 ? base64_decode($encoded, true) : false;
        if ($value === false || strlen($value) > 500000) {
            throw new FileManagerException('Selecione um VCF válido de até 500 KB.', 400);
        }
        $value = preg_replace('/^\xEF\xBB\xBF/', '', $value);
        $value = preg_replace("/\r\n|\r/", "\n", $value);
        $lines = explode("\n", $value);
        $contacts = [];
        $fields = null;
        $previous = null;
        foreach ($lines as $line) {
            if (strcasecmp($line, 'BEGIN:VCARD') === 0) {
                $fields = [];
                $previous = null;
                continue;
            }
            if ($fields === null) {
                continue;
            }
            if (strcasecmp($line, 'END:VCARD') === 0) {
                if (count($contacts) >= 1000) {
                    throw new FileManagerException('Importe até 1.000 contatos por arquivo.', 400);
                }
                $contacts[] = self::contact($fields);
                $fields = null;
                continue;
            }
            if ($previous !== null) {
                $folded = isset($line[0]) && ($line[0] === ' ' || $line[0] === "\t");
                $softBreak = str_ends_with($fields[$previous][2], '=')
                    && preg_match('/;ENCODING="?QUOTED-PRINTABLE"?(?:;|$)/i', $fields[$previous][1]);
                if ($softBreak) {
                    $fields[$previous][2] = substr($fields[$previous][2], 0, -1);
                }
                if ($folded || $softBreak) {
                    $fields[$previous][2] .= $folded ? substr($line, 1) : $line;
                    continue;
                }
            }
            $previous = null;
            if (preg_match('/^(?:[A-Z0-9-]+\.)?(FN|N|EMAIL|TEL|ORG)((?:;(?:"[^"]*"|[^:;"]++)*+)*+):(.*)$/iD', $line, $match)) {
                $previous = count($fields);
                $fields[] = [strtoupper($match[1]), $match[2], $match[3]];
            }
        }
        if (!$contacts || $fields !== null) {
            throw new FileManagerException('O arquivo precisa conter cartões vCard completos.', 400);
        }
        return $contacts;
    }

    private static function contact(array $fields): array
    {
        $selected = [];
        $preferences = [];
        foreach ($fields as [$field, $params, $value]) {
            if (preg_match('/;ENCODING="?QUOTED-PRINTABLE"?(?:;|$)/i', $params)) {
                $value = quoted_printable_decode($value);
            }
            if (preg_match('/;CHARSET="?([a-z0-9_-]+)"?(?:;|$)/i', $params, $charset)
                && strcasecmp($charset[1], 'UTF-8') !== 0 && function_exists('iconv')) {
                $value = @iconv($charset[1], 'UTF-8', $value) ?: $value;
            }
            if (!preg_match('//u', $value)) {
                continue;
            }
            if ($field === 'N' || $field === 'ORG') {
                // Consume escaped characters as part of the component.
                preg_match_all('~(?:^|;)((?:\\\\.|[^;\\\\])*+)~', $value, $parts);
                $parts = array_map(self::unescape(...), $parts[1]);
                $value = $field === 'ORG' ? ($parts[0] ?? '') :
                    implode(' ', array_filter([$parts[3] ?? '', $parts[1] ?? '', $parts[2] ?? '', $parts[0] ?? '', $parts[4] ?? '']));
            } else {
                $value = self::unescape($value);
            }
            if ($field === 'EMAIL') {
                if (strncasecmp($value, 'mailto:', 7) === 0) {
                    $value = rawurldecode(substr($value, 7));
                }
                if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
            }
            if ($field === 'TEL' && strncasecmp($value, 'tel:', 4) === 0) {
                $value = rawurldecode(substr($value, 4));
            }
            $preference = 101;
            if (preg_match('/;PREF="?([1-9]\d?|100)"?(?:;|$)/i', $params, $rank)) {
                $preference = (int) $rank[1];
            } elseif (preg_match('/[;,="]PREF(?=[;," ]|$)/i', $params)) {
                $preference = 1;
            }
            if ($value !== '' && $preference < ($preferences[$field] ?? 102)) {
                $selected[$field] = $value;
                $preferences[$field] = $preference;
            }
        }

        return [
            'name' => $selected['FN'] ?? $selected['N'] ?? '',
            'email' => $selected['EMAIL'] ?? '',
            'phone' => $selected['TEL'] ?? '',
            'company' => $selected['ORG'] ?? '',
        ];
    }

    private static function unescape(string $value): string
    {
        return trim(preg_replace_callback('~\\\\([nN;,\\\\])~',
            static fn(array $match): string => strtolower($match[1]) === 'n' ? ' ' : $match[1], $value));
    }
}
