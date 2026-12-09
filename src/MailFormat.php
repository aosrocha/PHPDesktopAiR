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
            'timestamp' => strtotime($headers['date'] ?? '') ?: null];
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
        $tags = ['p','div','br','span','strong','b','em','i','u','s','ul','ol','li','blockquote','pre','code','a',
            'h1','h2','h3','hr','table','tbody','thead','tr','td','th'];
        $discard = ['script','style','svg','math','iframe','object','embed','form','template','head','link','meta'];
        $remainingImageBytes = 8 * 1024 * 1024;
        $clean = static function (DOMNode $parent) use (&$clean, $tags, $discard, $inlineImages, &$remainingImageBytes): void {
            foreach (iterator_to_array($parent->childNodes) as $node) {
                if ($node instanceof DOMText) continue;
                if (!$node instanceof DOMElement || in_array($node->tagName, $discard, true)) {
                    $parent->removeChild($node);
                    continue;
                }
                if ($node->tagName === 'img') {
                    $src = $inlineImages === null ? null : self::imageSource($node->getAttribute('src'), $inlineImages, $remainingImageBytes);
                    if ($src === null) {
                        $parent->removeChild($node);
                        continue;
                    }
                    $alt = $node->getAttribute('alt');
                    foreach (iterator_to_array($node->attributes) as $attribute) $node->removeAttributeNode($attribute);
                    $node->setAttribute('src', $src);
                    $node->setAttribute('alt', $alt);
                    $node->setAttribute('referrerpolicy', 'no-referrer');
                    continue;
                }
                $clean($node);
                if (!in_array($node->tagName, $tags, true)) {
                    while ($node->firstChild) $parent->insertBefore($node->firstChild, $node);
                    $parent->removeChild($node);
                    continue;
                }
                $href = $node->tagName === 'a' ? trim($node->getAttribute('href')) : '';
                foreach (iterator_to_array($node->attributes) as $attribute) $node->removeAttributeNode($attribute);
                if (preg_match('~^(https?://|mailto:)~i', $href)) {
                    $node->setAttribute('href', $href);
                    if ($inlineImages !== null) {
                        $node->setAttribute('target', '_blank');
                        $node->setAttribute('rel', 'noopener noreferrer');
                    }
                }
            }
        };
        $clean($body);
        $result = '';
        foreach ($body->childNodes as $node) $result .= $document->saveHTML($node);
        return $result;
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

    public static function mime(string $from, array $to, string $subject, string $html, string $id): string
    {
        $boundary = 'pfm_' . $id;
        preg_match_all('/.{1,10}/us', $subject, $pieces);
        $encoded = implode("\r\n ", array_map(static fn(string $part): string => '=?UTF-8?B?' . base64_encode($part) . '?=', $pieces[0]));
        return implode("\r\n", ['Date: ' . gmdate('D, d M Y H:i:s +0000'), 'From: <' . $from . '>',
            'To: ' . implode(",\r\n ", $to), 'Subject: ' . $encoded, 'Message-ID: <' . $id . '@' . substr(strrchr($from, '@'), 1) . '>',
            'MIME-Version: 1.0', 'Content-Type: multipart/alternative; boundary="' . $boundary . '"', '',
            '--' . $boundary, 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', '',
            rtrim(chunk_split(base64_encode(self::text($html)))), '--' . $boundary,
            'Content-Type: text/html; charset=UTF-8', 'Content-Transfer-Encoding: base64', '',
            rtrim(chunk_split(base64_encode($html))), '--' . $boundary . '--', '']);
    }
}
