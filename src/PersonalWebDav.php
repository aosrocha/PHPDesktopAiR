<?php
declare(strict_types=1);

final class PersonalWebDav
{
    private string $root;
    private string $base;

    public function __construct(string $root, string $base)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->base = $base;
    }

    private static function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function samePath(string $a, string $b): bool
    {
        $a = str_replace('\\', '/', $a);
        $b = str_replace('\\', '/', $b);
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($a, $b) === 0 : $a === $b;
    }

    private static function validName(string $name): bool
    {
        return $name !== '.' && $name !== '..' && $name !== ''
            && !preg_match('/[\\\\\/:*?"<>|\x00-\x1F]|[. ]$/D', $name)
            && !(PHP_OS_FAMILY === 'Windows'
                && preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³]) *(?:\.|$)/iu', $name));
    }

    private function resolve(string $suffix): array
    {
        $chunks = explode('/', trim($suffix, '/'));
        $parts = $chunks === [''] ? [] : array_map('rawurldecode', $chunks);
        $path = $this->root;
        foreach ($parts as $part) {
            if (!self::validName($part)) throw new FileManagerException('Caminho WebDAV inválido.', 400);
            $path .= '/' . $part;
            $canonical = realpath($path);
            if ($canonical === false || is_link($path) || !self::samePath($canonical, $path)) {
                throw new FileManagerException('Caminho indisponível.', 404);
            }
        }
        if ((!is_file($path) && !is_dir($path)) || !is_readable($path)) {
            throw new FileManagerException('Caminho indisponível.', 404);
        }
        return [$path, $parts];
    }

    private function href(array $parts, bool $directory): string
    {
        return $this->base . '/' . implode('/', array_map('rawurlencode', $parts))
            . ($directory && $parts !== [] ? '/' : '');
    }

    private function requestedProperties(): array
    {
        $body = file_get_contents('php://input', false, null, 0, 65537);
        if ($body === false || strlen($body) > 65536) {
            throw new FileManagerException('Pedido WebDAV muito grande.', 413);
        }
        if (trim($body) === '') return ['allprop', []];
        if (!class_exists(DOMDocument::class)) {
            throw new FileManagerException('Habilite a extensão DOM no PHP para usar PROPFIND.', 501);
        }
        $dom = new DOMDocument();
        if (!@$dom->loadXML($body, LIBXML_NONET) || $dom->doctype !== null
            || $dom->documentElement?->namespaceURI !== 'DAV:' || $dom->documentElement?->localName !== 'propfind') {
            throw new FileManagerException('Pedido PROPFIND inválido.', 400);
        }
        foreach ($dom->documentElement->childNodes as $node) {
            if (!$node instanceof DOMElement || $node->namespaceURI !== 'DAV:') continue;
            if ($node->localName === 'allprop' || $node->localName === 'propname') {
                return [$node->localName, []];
            }
            if ($node->localName === 'prop') {
                $properties = [];
                foreach ($node->childNodes as $property) {
                    if ($property instanceof DOMElement) $properties[] = [$property->namespaceURI, $property->localName];
                }
                return ['prop', $properties];
            }
        }
        throw new FileManagerException('Pedido PROPFIND inválido.', 400);
    }

    private function properties(string $path, array $parts, string $mode, array $requested): string
    {
        $directory = is_dir($path);
        $name = $parts === [] ? 'Minha pasta' : end($parts);
        $modified = @filemtime($path);
        $modified = $modified === false ? 0 : $modified;
        $size = $directory ? 0 : (@filesize($path) ?: 0);
        $values = [
            'displayname' => self::xml($name),
            'resourcetype' => $directory ? '<D:collection/>' : '',
            'getlastmodified' => gmdate('D, d M Y H:i:s', $modified) . ' GMT',
            'creationdate' => gmdate('Y-m-d\TH:i:s\Z', $modified),
            'getcontentlength' => (string)$size,
            'getcontenttype' => $directory ? 'httpd/unix-directory' : 'application/octet-stream',
            'getetag' => '&quot;' . hash('sha256', $modified . ':' . $size) . '&quot;',
            'supportedlock' => '',
            'lockdiscovery' => '',
        ];
        if ($mode !== 'prop') {
            $requested = array_map(static fn(string $name): array => ['DAV:', $name], array_keys($values));
        }
        $found = '';
        $missing = '';
        foreach ($requested as [$ns, $key]) {
            if ($ns === 'DAV:' && array_key_exists($key, $values)) {
                $found .= '<D:' . $key . '>' . ($mode === 'propname' ? '' : $values[$key]) . '</D:' . $key . '>';
            } elseif ($ns === null) {
                $missing .= '<' . $key . '/>';
            } else {
                $missing .= '<P:' . $key . ' xmlns:P="' . self::xml($ns) . '"/>';
            }
        }
        $result = '<D:response><D:href>' . self::xml($this->href($parts, $directory)) . '</D:href>';
        foreach ([[200, 'OK', $found], [404, 'Not Found', $missing]] as [$code, $description, $xml]) {
            if ($xml !== '') $result .= "<D:propstat><D:prop>$xml</D:prop><D:status>HTTP/1.1 $code $description</D:status></D:propstat>";
        }
        return $result . '</D:response>';
    }

    public function serve(string $method, string $suffix, FileManager $files): void
    {
        [$path, $parts] = $this->resolve($suffix);
        if ($method === 'PROPFIND') {
            $depth = $_SERVER['HTTP_DEPTH'] ?? 'infinity';
            if ($depth !== '0' && $depth !== '1') {
                http_response_code(403);
                header('Content-Type: application/xml; charset=utf-8');
                echo '<D:error xmlns:D="DAV:"><D:propfind-finite-depth/></D:error>';
                return;
            }
            [$mode, $requested] = $this->requestedProperties();
            $children = [];
            if ($depth === '1' && is_dir($path)) {
                $children = @scandir($path);
                if ($children === false) throw new FileManagerException('Pasta indisponível.', 403);
            }
            http_response_code(207);
            header('Content-Type: application/xml; charset=utf-8');
            echo '<?xml version="1.0" encoding="utf-8"?><D:multistatus xmlns:D="DAV:">';
            echo $this->properties($path, $parts, $mode, $requested);
            foreach ($children as $child) {
                if (!self::validName($child)) continue;
                $full = $path . '/' . $child;
                $canonical = realpath($full);
                if ($canonical === false || is_link($full) || !self::samePath($canonical, $full)
                    || (!is_file($full) && !is_dir($full))) continue;
                echo $this->properties($full, [...$parts, $child], $mode, $requested);
            }
            echo '</D:multistatus>';
            return;
        }
        if (is_dir($path)) throw new FileManagerException('Use PROPFIND para abrir uma pasta.', 405);
        $range = $method === 'HEAD' || isset($_SERVER['HTTP_IF_RANGE']) ? null : ($_SERVER['HTTP_RANGE'] ?? null);
        $files->streamPreview($path, 'application/octet-stream', basename($path), $method === 'HEAD', $range);
    }
}
