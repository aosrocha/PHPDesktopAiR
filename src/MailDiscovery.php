<?php
declare(strict_types=1);

final class MailDiscovery
{
    private const SERVICES = [
        'imap' => ['imaps' => ['tls', 993], 'imap' => ['starttls', 143]],
        'smtp' => ['submissions' => ['tls', 465], 'submission' => ['starttls', 587]],
    ];

    public static function endpoint(array $input): array
    {
        $host = strtolower(rtrim(trim((string)($input['host'] ?? '')), '.'));
        $port = filter_var($input['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $security = $input['security'] ?? null;
        if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host)
            || $port === false || !in_array($security, ['tls', 'starttls'], true)) {
            throw new FileManagerException('Informe o nome DNS do servidor, a porta e o modo TLS.', 400);
        }
        return compact('host', 'port', 'security');
    }

    public static function address(string $host): string
    {
        $record = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = [];
        foreach ($record as $row) {
            $ip = $row['ip'] ?? $row['ipv6'] ?? '';
            $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
            if (str_starts_with(strtolower($ip), '::ffff:') || !filter_var($ip, FILTER_VALIDATE_IP, $flags)) continue;
            $ips[] = $ip;
        }
        if (!$ips) throw new FileManagerException('O servidor de e-mail não tem um endereço público válido no DNS.', 400);
        usort($ips, static fn(string $a, string $b): int => (int)str_contains($a, ':') <=> (int)str_contains($b, ':'));
        return $ips[0];
    }

    public static function open(array $endpoint, bool $pinned, float $timeout)
    {
        $host = $endpoint['host'];
        $ip = $pinned ? self::address($host) : $host;
        $target = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true];
        $ca = MailConnection::caFile();
        if ($ca !== '') $ssl['cafile'] = $ca;
        $scheme = $endpoint['security'] === 'tls' ? 'tls' : 'tcp';
        $socket = @stream_socket_client("$scheme://$target:" . $endpoint['port'], $errno, $error, $timeout,
            STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $ssl]));
        if ($socket === false) throw new FileManagerException('Não foi possível conectar ao servidor de e-mail. Confira a porta e a segurança TLS.', 502);
        $seconds = (int)$timeout;
        stream_set_timeout($socket, $seconds, (int)(($timeout - $seconds) * 1000000));
        return $socket;
    }

    public static function upgrade($socket): void
    {
        if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
            throw new FileManagerException('O servidor não concluiu o STARTTLS com certificado válido.', 502);
        }
    }

    public static function discover(string $email): array
    {
        $domain = substr(strrchr(MailFormat::email($email), '@'), 1);
        $found = [];
        foreach (self::SERVICES as $protocol => $services) {
            $deadline = microtime(true) + 6;
            foreach (self::candidates(strtolower($domain), $protocol, $services) as $endpoint) {
                if (microtime(true) >= $deadline) break;
                if (self::probe($protocol, $endpoint)) {
                    $found[$protocol] = $endpoint;
                    break;
                }
            }
        }
        return $found;
    }

    private static function candidates(string $domain, string $protocol, array $services): array
    {
        $candidates = [];
        foreach ($services as $service => [$security, $port]) {
            $records = @dns_get_record("_$service._tcp.$domain", DNS_SRV) ?: [];
            usort($records, static fn(array $a, array $b): int => [$a['pri'], -$a['weight']] <=> [$b['pri'], -$b['weight']]);
            foreach (array_slice($records, 0, 3) as $record) {
                try {
                    $candidate = self::endpoint(['host' => $record['target'], 'port' => $record['port'], 'security' => $security]);
                    $candidates[implode(':', $candidate)] = $candidate;
                } catch (FileManagerException) {}
            }
        }
        foreach (["$protocol.$domain", "mail.$domain", $domain] as $host) {
            foreach ($services as [$security, $port]) {
                $candidate = compact('host', 'port', 'security');
                $candidates[implode(':', $candidate)] = $candidate;
            }
        }
        return array_values($candidates);
    }

    private static function probe(string $protocol, array $endpoint): bool
    {
        $socket = null;
        try {
            $socket = self::open($endpoint, true, 1.25);
            if ($protocol === 'imap') {
                if (!str_starts_with((string)fgets($socket, 2048), '* OK')) return false;
                if ($endpoint['security'] === 'tls') return true;
                fwrite($socket, "PFM1 STARTTLS\r\n");
                // A server may send unrelated untagged status lines before its tagged answer.
                for ($i = 0; $i < 8; $i++) {
                    $line = fgets($socket, 2048);
                    if ($line === false) return false;
                    if (str_starts_with($line, 'PFM1 ')) {
                        if (!str_starts_with($line, 'PFM1 OK')) return false;
                        self::upgrade($socket);
                        return true;
                    }
                }
                return false;
            }
            if (!self::smtpReply($socket, 220)) return false;
            fwrite($socket, "EHLO phpfileman.invalid\r\n");
            if (!self::smtpReply($socket, 250)) return false;
            if ($endpoint['security'] === 'tls') return true;
            fwrite($socket, "STARTTLS\r\n");
            if (!self::smtpReply($socket, 220)) return false;
            self::upgrade($socket);
            return true;
        } catch (FileManagerException) {
            return false;
        } finally {
            if (is_resource($socket)) fclose($socket);
        }
    }

    private static function smtpReply($socket, int $code): bool
    {
        for ($i = 0; $i < 20; $i++) {
            $line = fgets($socket, 2048);
            if ($line === false || !str_starts_with($line, (string)$code)) return false;
            if (($line[3] ?? '') !== '-') return true;
        }
        return false;
    }
}
