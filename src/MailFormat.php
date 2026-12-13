<?php
declare(strict_types=1);

final class MailFormat
{
    public static function email(mixed $value): string
    {
        $address = is_string($value) ? trim($value) : '';
        if (strlen($address) > 254 || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new FileManagerException('Informe um endereço de e-mail válido.', 400);
        }
        return $address;
    }

    public static function header(string $value): string
    {
        if (extension_loaded('iconv')) {
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if ($decoded !== false) return $decoded;
        }
        return $value;
    }

    public static function headers(string $raw): array
    {
        $lines = preg_split('/\r?\n/', preg_replace('/\r?\n[ \t]+/', ' ', $raw) ?? '');
        $headers = [];
        foreach ($lines as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            }
        }
        return $headers;
    }

    public static function summary(array $headers): array
    {
        return ['subject' => self::header($headers['subject'] ?? '(Sem assunto)'),
            'from' => self::header($headers['from'] ?? ''), 'to' => self::header($headers['to'] ?? ''),
            'cc'=>self::header($headers['cc'] ?? ''), 'replyTo'=>self::header($headers['reply-to'] ?? ''),
            'messageId'=>$headers['message-id'] ?? '', 'timestamp' => strtotime($headers['date'] ?? '') ?: null];
    }

    public static function message(string $raw): array
    {
        [$header, $body] = preg_split('/\r?\n\r?\n/', $raw, 2) + [1 => ''];
        $headers = self::headers($header);
        $parts = ['text' => '', 'html' => '', 'attachments' => [], 'inline' => []];
        self::body($headers, $body, $parts, 0);
        $parts['html'] = self::sanitize($parts['html'], $parts['inline']);
        $parts['externalImages'] = str_contains($parts['html'], '<img src="https://');
        unset($parts['inline']);
        return self::summary($headers) + $parts;
    }

    private static function body(array $headers, string $body, array &$parts, int $depth): void
    {
        if ($depth > 12 || count($parts['attachments']) > 100) return;
        $type = $headers['content-type'] ?? 'text/plain';
        if (str_starts_with(strtolower($type), 'multipart/')) {
            if (!preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $type, $match)) return;
            $boundary = $match[1] !== '' ? $match[1] : $match[2];
            $chunks = preg_split('/(?:^|\r?\n)--' . preg_quote($boundary, '/') . '(?:--)?[ \t]*(?:\r?\n|$)/', $body);
            foreach (array_slice($chunks ?: [], 1, -1) as $part) {
                [$head, $content] = preg_split('/\r?\n\r?\n/', $part, 2) + [1 => ''];
                self::body(self::headers($head), $content, $parts, $depth + 1);
            }
            return;
        }
        $body = match (strtolower($headers['content-transfer-encoding'] ?? '')) {
            'base64' => base64_decode($body, true) ?: '',
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
        $disposition = $headers['content-disposition'] ?? '';
        $cid = self::contentId($headers['content-id'] ?? '');
        $mime = strtolower(trim(explode(';', $type, 2)[0]));
        $isInlineImage = $cid !== '' && !isset($parts['inline'][$cid])
            && in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)
            && strlen($body) <= 4 * 1024 * 1024
            && (@getimagesizefromstring($body)['mime'] ?? null) === $mime;
        if ($isInlineImage) $parts['inline'][$cid] = [$mime, $body];
        if (preg_match('/(?:filename|name)\*?\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $disposition . '; ' . $type, $match)
            || str_starts_with(strtolower($disposition), 'attachment')) {
            $name = self::header(($match[1] ?? '') ?: ($match[2] ?? 'anexo'));
            if (strncasecmp($name, "UTF-8''", 7) === 0) $name = rawurldecode(substr($name, 7));
            $parts['attachments'][] = ['name' => $name, 'bytes' => strlen($body), 'content' => $body];
            return;
        }
        if (preg_match('/charset\s*=\s*"?([A-Za-z0-9_-]+)/i', $type, $match) && function_exists('iconv')) {
            $body = @iconv($match[1], 'UTF-8//IGNORE', $body) ?: $body;
        }
        if (str_starts_with(strtolower($type), 'text/plain') && $parts['text'] === '') $parts['text'] = $body;
        if (str_starts_with(strtolower($type), 'text/html') && $parts['html'] === '') $parts['html'] = $body;
    }

    private static function contentId(string $value): string
    {
        return trim($value, " <>\t\r\n");
    }

    public static function sanitize(string $html, ?array $inlineImages = null): string
    {
        if ($html === '') return '';
        if (!class_exists('DOMDocument')) {
            return nl2br(htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);
        if ($body === null) return '';
        $tags = ['p','div','br','span','strong','b','em','i','u','s','small','sub','sup','ul','ol','li',
            'blockquote','pre','code','a','font','center','h1','h2','h3','h4','h5','h6','hr','table','caption',
            'colgroup','col','tbody','thead','tfoot','tr','td','th','img'];
        $discard = ['script','style','svg','math','iframe','object','embed','form','template','head','link','meta'];
        $incoming = $inlineImages !== null;
        $styles = '';
        if ($incoming) {
            foreach ($document->getElementsByTagName('style') as $style) {
                $styles .= self::styleSheet($style->textContent);
                if (strlen($styles) >= 16000) break;
            }
        }
        $remainingImageBytes = $incoming ? 8 * 1024 * 1024 : 2 * 1024 * 1024;
        $clean = static function (DOMNode $parent) use (&$clean, $tags, $discard, $inlineImages, $incoming, &$remainingImageBytes): void {
            foreach (iterator_to_array($parent->childNodes) as $node) {
                if ($node instanceof DOMText) continue;
                if (!$node instanceof DOMElement || in_array($node->tagName, $discard, true)) {
                    $parent->removeChild($node);
                    continue;
                }
                $clean($node);
                if (!in_array($node->tagName, $tags, true)) {
                    while ($node->firstChild) $parent->insertBefore($node->firstChild, $node);
                    $parent->removeChild($node);
                    continue;
                }
                $safe = self::visualAttributes($node, $incoming);
                if ($node->tagName === 'img') {
                    $source = $node->getAttribute('src');
                    $src = $incoming ? self::imageSource($source, $inlineImages, $remainingImageBytes)
                        : self::compositionImage($source, $remainingImageBytes);
                    if ($src === null) {
                        $parent->removeChild($node);
                        continue;
                    }
                    $safe = ['src'=>$src, 'alt'=>$node->getAttribute('alt')] + $safe;
                    if ($incoming) $safe['referrerpolicy'] = 'no-referrer';
                } elseif ($node->tagName === 'a') {
                    $href = trim($node->getAttribute('href'));
                    if (preg_match('~^(https?://|mailto:)~i', $href)) {
                        $safe['href'] = $href;
                        if ($incoming) {
                            $safe['target'] = '_blank';
                            $safe['rel'] = 'noopener noreferrer';
                        }
                    }
                }
                foreach (iterator_to_array($node->attributes) as $attribute) $node->removeAttributeNode($attribute);
                foreach ($safe as $name=>$value) $node->setAttribute($name,$value);
            }
        };
        $clean($body);
        $result = $styles === '' ? '' : '<style>' . $styles . '</style>';
        $attributes = self::visualAttributes($body, $incoming);
        $wrapper = $attributes && $incoming ? $document->createElement('div') : null;
        if ($wrapper !== null) {
            foreach ($attributes as $name=>$value) $wrapper->setAttribute($name,$value);
            while ($body->firstChild) $wrapper->appendChild($body->firstChild);
            return $result . $document->saveHTML($wrapper);
        }
        foreach ($body->childNodes as $node) $result .= $document->saveHTML($node);
        return $result;
    }

    private static function visualAttributes(DOMElement $node, bool $incoming): array
    {
        $safe = [];
        $style = self::styleDeclarations($node->getAttribute('style'));
        if ($style !== '') $safe['style'] = $style;
        $patterns = [
            'width'=>'/^[0-9]{1,4}%?$/D', 'height'=>'/^[0-9]{1,4}%?$/D',
            'align'=>'/^(left|center|right|justify)$/iD', 'valign'=>'/^(top|middle|bottom|baseline)$/iD',
            'cellpadding'=>'/^[0-9]{1,2}$/D', 'cellspacing'=>'/^[0-9]{1,2}$/D', 'border'=>'/^[0-9]{1,2}$/D',
            'colspan'=>'/^[1-9][0-9]?$/D', 'rowspan'=>'/^[1-9][0-9]?$/D',
            'bgcolor'=>'/^(?:#[a-f0-9]{3,8}|[a-z]{1,20})$/iD', 'color'=>'/^(?:#[a-f0-9]{3,8}|[a-z]{1,20})$/iD',
            'size'=>'/^[1-7]$/D', 'face'=>"/^[a-z0-9 ,'-]{1,120}$/iD",
        ];
        if ($incoming) {
            $patterns['class'] = '/^[a-z0-9_ -]{1,200}$/iD';
            $patterns['id'] = '/^[a-z0-9_-]{1,100}$/iD';
        }
        foreach ($patterns as $name=>$pattern) {
            $value = trim($node->getAttribute($name));
            if (preg_match($pattern,$value)) $safe[$name] = $value;
        }
        return $safe;
    }

    private static function styleDeclarations(string $style): string
    {
        $properties = [
            'color','background','background-color','display','font-family','font-size','font-weight','font-style','font-variant',
            'text-align','text-decoration','text-transform','text-indent','letter-spacing','line-height','white-space',
            'vertical-align','width','max-width','min-width','height','max-height','padding','padding-top','padding-bottom',
            'padding-left','padding-right','margin','margin-top','margin-bottom','margin-left','margin-right','border',
            'border-top','border-bottom','border-left','border-right','border-width','border-color','border-style',
            'border-collapse','border-spacing','border-radius','table-layout','list-style-type','direction','word-break',
        ];
        $safe = [];
        foreach (explode(';', substr($style, 0, 4000)) as $declaration) {
            [$property,$value] = array_pad(explode(':',$declaration,2),2,'');
            $property = strtolower(trim($property));
            $value = trim($value);
            if (in_array($property,$properties,true)
                && preg_match("~^[a-z0-9#%.,() '\x22+/_!-]{1,180}$~iD",$value)
                && !preg_match('/[a-z-]+\(/i', preg_replace('/\b(?:rgba?|hsla?)\(/i', '(', $value) ?? $value)) {
                $safe[] = $property . ':' . $value;
            }
        }
        return implode(';',$safe);
    }

    private static function styleSheet(string $css, bool $allowMedia = true): string
    {
        $css = preg_replace('~/\*.*?\*/~s', '', substr($css,0,24000)) ?? '';
        $rules = '';
        $depth = 0;
        $start = 0;
        $body = 0;
        $selector = '';
        $nested = false;
        for ($i=0,$length=strlen($css);$i<$length;$i++) {
            if ($css[$i] === '{') {
                if ($depth++ === 0) {
                    $selector = trim(substr($css,$start,$i-$start));
                    $body = $i+1;
                    $nested = false;
                } else $nested = true;
            } elseif ($css[$i] === '}' && $depth > 0 && --$depth === 0) {
                if (!$nested && preg_match('/^[a-z0-9_.*#, >:+~-]{1,180}$/iD',$selector)) {
                    $clean = self::styleDeclarations(substr($css,$body,$i-$body));
                    if ($clean !== '') $rules .= $selector . '{' . $clean . '}';
                } elseif ($nested && $allowMedia && preg_match('/^@media (?:only )?(?:screen and )?\((?:min|max)-width:\s*\d{1,4}px\)$/iD', $selector)) {
                    $clean = self::styleSheet(substr($css,$body,$i-$body), false);
                    if ($clean !== '') $rules .= $selector . '{' . $clean . '}';
                }
                $start = $i+1;
            } elseif ($css[$i] === ';' && $depth === 0) $start = $i+1;
        }
        return $rules;
    }

    private static function compositionImage(string $source, int &$budget): ?string
    {
        if (!preg_match('~^data:(image/(?:png|jpeg|gif|webp));base64,([A-Za-z0-9+/=]+)$~D',$source,$match)) return null;
        $bytes = base64_decode($match[2],true);
        if ($bytes === false || (@getimagesizefromstring($bytes)['mime'] ?? null) !== $match[1]) return null;
        if (strlen($bytes) > min($budget, 1024 * 1024)) {
            throw new FileManagerException('Use imagens de até 1 MB cada e até 2 MB no total.', 400);
        }
        $budget -= strlen($bytes);
        return $source;
    }

    private static function imageSource(string $value, array $inlineImages, int &$budget): ?string
    {
        $value = trim($value);
        if (strncasecmp($value, 'cid:', 4) === 0) {
            $inline = $inlineImages[self::contentId(rawurldecode(substr($value, 4)))] ?? null;
            if ($inline === null || strlen($inline[1]) > $budget) return null;
            $budget -= strlen($inline[1]);
            return 'data:' . $inline[0] . ';base64,' . base64_encode($inline[1]);
        }
        if (strlen($value) > 4000 || !str_starts_with($value, 'https://') || !filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }
        $url = parse_url($value);
        return isset($url['host']) && !isset($url['user']) && !isset($url['pass']) ? $value : null;
    }

    public static function text(string $html): string
    {
        $html = preg_replace('~<(?:br\s*/?|/(?:p|div|li|tr|h[1-3]))>~i', "\n", $html) ?? $html;
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function mime(string $from, array $to, string $subject, string $html, string $id, array $extras = []): string
    {
        $boundary = 'pfm_' . $id;
        preg_match_all('/.{1,10}/us', $subject, $pieces);
        $encoded = implode("\r\n ", array_map(static fn(string $part): string => '=?UTF-8?B?' . base64_encode($part) . '?=', $pieces[0]));
        $embedded = [];
        $html = preg_replace_callback('~(<img src=")data:(image/(?:png|jpeg|gif|webp));base64,([A-Za-z0-9+/=]+)"~',
            static function(array $match) use (&$embedded): string {
                $cid = substr(hash('sha256',$match[3]),0,32) . '@phpfileman';
                $embedded[$cid] = [$match[2],$match[3]];
                return $match[1] . 'cid:' . $cid . '"';
            },$html) ?? $html;
        $headers = ['Date: ' . gmdate('D, d M Y H:i:s +0000'), 'From: <' . $from . '>',
            'To: ' . ($to ? implode(",\r\n ", $to) : 'undisclosed-recipients:;'), 'Subject: ' . $encoded, 'Message-ID: <' . $id . '@' . substr(strrchr($from, '@'), 1) . '>',
            'MIME-Version: 1.0'];
        if (!empty($extras['cc'])) $headers[] = 'Cc: ' . implode(",\r\n ", $extras['cc']);
        if (preg_match('/^<[!-~]{1,240}>$/D', $extras['replyId'] ?? '')) {
            $headers[] = 'In-Reply-To: ' . $extras['replyId'];
            $headers[] = 'References: ' . $extras['replyId'];
        }
        $alternative = ['Content-Type: multipart/alternative; boundary="' . $boundary . '"', '',
            '--' . $boundary, 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', '',
            rtrim(chunk_split(base64_encode(self::text($html) ?: ($embedded ? '[Imagem embutida]' : '')))), '--' . $boundary,
            'Content-Type: text/html; charset=UTF-8', 'Content-Transfer-Encoding: base64', '',
            rtrim(chunk_split(base64_encode($html))), '--' . $boundary . '--'];

        $part = $alternative;
        if ($embedded) {
            $related = 'related_' . $id;
            $part = ['Content-Type: multipart/related; type="multipart/alternative"; boundary="' . $related . '"',
                '', '--' . $related, ...$alternative];
            foreach ($embedded as $cid=>[$type,$data]) {
                array_push($part,'--' . $related,'Content-Type: ' . $type,'Content-ID: <' . $cid . '>',
                    'Content-Disposition: inline','Content-Transfer-Encoding: base64','',rtrim(chunk_split($data)));
            }
            $part[] = '--' . $related . '--';
        }
        $attachments = $extras['attachments'] ?? [];
        if (!$attachments) return implode("\r\n", [...$headers,...$part,'']);
        $mixed = 'mixed_' . $id;
        $lines = [...$headers,'Content-Type: multipart/mixed; boundary="' . $mixed . '"','','--' . $mixed,...$part];
        foreach ($attachments as $file) {
            array_push($lines, '--' . $mixed, 'Content-Type: application/octet-stream',
                "Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($file['name']),
                'Content-Transfer-Encoding: base64', '', rtrim(chunk_split($file['data'])));
        }
        return implode("\r\n", [...$lines,'--' . $mixed . '--','']);
    }
}
