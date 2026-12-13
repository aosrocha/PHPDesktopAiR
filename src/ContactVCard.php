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
                $base64Photo = $fields[$previous][0] === 'PHOTO'
                    && preg_match('/;ENCODING="?(?:B|BASE64)"?(?:;|$)/i', $fields[$previous][1])
                    && preg_match('~^[A-Za-z0-9+/]+=*$~D', $line);
                if ($folded || $softBreak || $base64Photo) {
                    $fields[$previous][2] .= $folded ? substr($line, 1) : $line;
                    continue;
                }
            }
            $previous = null;
            if (preg_match('/^(?:[A-Z0-9-]+\.)?(FN|N|EMAIL|TEL|ORG|NICKNAME|PHOTO|ADR|URL|TITLE|BDAY|NOTE|REV)((?:;(?:"[^"]*"|[^:;"]++)*+)*+):(.*)$/iD', $line, $match)) {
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
        $channels = [];
        $addresses = [];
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
            if (in_array($field, ['N','ORG','ADR'], true)) {
                // Consume escaped characters as part of the component.
                preg_match_all('~(?:^|;)((?:\\\\.|[^;\\\\])*+)~', $value, $parts);
                $parts = array_map(self::unescape(...), $parts[1]);
                if ($field === 'ADR') {
                    $type = self::type($params);
                    $type = str_contains($type,'WORK') ? 'WORK' : 'HOME';
                    $addresses[$type] ??= array_combine(['box','extra','street','city','state','postal','country'],
                        array_slice(array_pad($parts,7,''),0,7));
                    continue;
                }
                $value = $field === 'ORG' ? implode(' / ',array_filter($parts)) :
                    implode(' ', array_filter([$parts[3] ?? '', $parts[1] ?? '', $parts[2] ?? '', $parts[0] ?? '', $parts[4] ?? '']));
            } else {
                $value = self::unescape($value, $field === 'NOTE' ? "\n" : ' ');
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
            if (($field === 'EMAIL' || $field === 'TEL') && $value !== '') {
                $channels[$field][] = ['value'=>$value,'type'=>self::type($params),'rank'=>$preference];
                continue;
            }
            if ($field === 'PHOTO' && preg_match('/;ENCODING="?(?:B|BASE64)"?(?:;|$)/i',$params)) {
                $value = 'data:image/jpeg;base64,'.$value;
            }
            if ($value !== '' && $preference < ($preferences[$field] ?? 102)) {
                $selected[$field] = $value;
                $preferences[$field] = $preference;
            }
        }

        $emails = self::preferred($channels['EMAIL'] ?? [],3);
        $phones = self::preferred($channels['TEL'] ?? [],30);
        $birthday = $selected['BDAY'] ?? '';
        $birthday = preg_replace('/^(\d{4})(\d{2})(\d{2})$/D','$1-$2-$3',$birthday);
        return [
            'name' => $selected['FN'] ?? $selected['N'] ?? '',
            'emails' => $emails,
            'phones' => $phones,
            'nickname' => $selected['NICKNAME'] ?? '',
            'photo' => $selected['PHOTO'] ?? '',
            'addresses' => $addresses,
            'url' => $selected['URL'] ?? '',
            'title' => $selected['TITLE'] ?? '',
            'birthday' => preg_match('/^\d{4}-\d{2}-\d{2}$/D',$birthday) ? $birthday : '',
            'note' => $selected['NOTE'] ?? '',
            'revision' => $selected['REV'] ?? '',
            'company' => $selected['ORG'] ?? '',
        ];
    }

    private static function type(string $params): string
    {
        preg_match_all('/;(?:TYPE="([^"]+)"|TYPE=([A-Z0-9,-]+)|(HOME|WORK|CELL|VOICE|FAX|PAGER)(?=;|$))/i',
            $params,$types,PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        return implode(',',array_map(static fn(array $type): string => strtoupper($type[1] ?? $type[2] ?? $type[3]),$types));
    }

    private static function preferred(array $items, int $limit): array
    {
        usort($items,static fn(array $a,array $b): int => $a['rank'] <=> $b['rank']);
        $unique = [];
        foreach ($items as $item) {
            unset($item['rank']);
            $unique[strtolower($item['value'])] ??= $item;
        }
        return array_slice(array_values($unique),0,$limit);
    }

    private static function unescape(string $value, string $newline = ' '): string
    {
        return trim(preg_replace_callback('~\\\\([nN;,\\\\])~',
            static fn(array $match): string => strtolower($match[1]) === 'n' ? $newline : $match[1], $value));
    }
}
