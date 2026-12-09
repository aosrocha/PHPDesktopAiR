<?php
declare(strict_types=1);

require_once __DIR__ . '/Deployment.php';

final class GoogleIdentity
{
    public static function config(): ?array
    {
        return self::configuration()['config'] ?? null;
    }

    public static function configuration(): array
    {
        $file = __DIR__ . '/../config/google.local.php';
        if (!is_file($file)) return ['status' => 'missing_config'];
        if (!function_exists('curl_init')) return ['status' => 'missing_curl'];
        try {
            $config = require $file;
            $callback = Deployment::callback('google');
            if (is_array($config) && $callback !== null) $config['redirect_uri'] = $callback;
        } catch (Throwable) {
            return ['status' => 'invalid_config'];
        }
        if (!is_array($config) || !is_string($config['client_id'] ?? null)
            || !str_ends_with($config['client_id'], '.apps.googleusercontent.com')
            || !is_string($config['client_secret'] ?? null) || trim($config['client_secret']) === ''
            || !is_string($config['redirect_uri'] ?? null)
            || !filter_var($config['redirect_uri'], FILTER_VALIDATE_URL)) return ['status' => 'invalid_config'];
        $url = parse_url($config['redirect_uri']);
        if (isset($url['user']) || isset($url['pass']) || isset($url['fragment'])
            || ($url['query'] ?? '') !== 'action=googleCallback'
            || !str_ends_with($url['path'] ?? '', '/api/index.php')
            || ($url['scheme'] !== 'https'
                && !($url['scheme'] === 'http' && in_array($url['host'], ['localhost', '127.0.0.1', '[::1]'], true)))) return ['status' => 'invalid_redirect'];
        return ['status' => 'ready', 'config' => $config];
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function begin(array $config, ?int $owner, ?string $drive = null): string
    {
        $scope = match ($drive) {
            'CAL' => ' email https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.calendarlist.readonly',
            'RO' => ' https://www.googleapis.com/auth/drive.readonly',
            'RW' => ' https://www.googleapis.com/auth/drive',
            default => '',
        };
        $flow = [
            'state' => self::base64Url(random_bytes(32)),
            'verifier' => self::base64Url(random_bytes(32)),
            'owner' => $owner,
            'drive' => $drive,
            'expires' => time() + 300,
        ];
        $_SESSION['googleFlow'] = $flow;
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $config['client_id'],
            'redirect_uri' => $config['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid profile' . $scope,
            'state' => $flow['state'],
            'code_challenge' => self::base64Url(hash('sha256', $flow['verifier'], true)),
            'code_challenge_method' => 'S256',
            'prompt' => $drive === null ? 'select_account' : 'consent select_account',
        ] + ($drive === null ? [] : ['access_type' => 'offline']), '', '&', PHP_QUERY_RFC3986);
    }

    public static function complete(array $config, ?int $owner, array $query): array
    {
        $flow = $_SESSION['googleFlow'] ?? null;
        unset($_SESSION['googleFlow']);
        if (!$flow || $flow['expires'] < time() || $flow['owner'] !== $owner
            || !is_string($query['state'] ?? null) || !hash_equals($flow['state'], $query['state'])
            || !is_string($query['code'] ?? null) || $query['code'] === '' || strlen($query['code']) > 4096) {
            throw new FileManagerException('Confirmação do Google inválida, cancelada ou expirada.', 400);
        }
        $tls = self::tlsOptions($config);
        $tokens = self::request('https://oauth2.googleapis.com/token', 'troca do código', $tls + [
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => http_build_query([
                'client_id' => $config['client_id'], 'client_secret' => $config['client_secret'],
                'redirect_uri' => $config['redirect_uri'], 'grant_type' => 'authorization_code',
                'code' => $query['code'], 'code_verifier' => $flow['verifier'],
            ]),
        ]);
        $access = $tokens['access_token'] ?? null;
        if (!is_string($access) || !preg_match('~^[A-Za-z0-9._+/=\-]+$~D', $access)) {
            throw new FileManagerException('O Google não confirmou a conta.', 502);
        }
        $profile = self::request('https://openidconnect.googleapis.com/v1/userinfo', 'consulta do perfil', $tls + [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $access, 'Accept: application/json'],
        ]);
        if (!is_string($profile['sub'] ?? null) || !preg_match('/^[0-9]{1,64}$/D', $profile['sub'])) {
            throw new FileManagerException('O Google não confirmou o identificador da conta.', 502);
        }
        $identity = ['sub' => $profile['sub'], 'picture' => self::picture($profile['picture'] ?? null)];
        if ($flow['drive'] ?? false) {
            $scopes = explode(' ', (string)($tokens['scope'] ?? ''));
            $write = in_array('https://www.googleapis.com/auth/drive', $scopes, true);
            $read = in_array('https://www.googleapis.com/auth/drive.readonly', $scopes, true);
            if ($flow['drive'] === 'CAL' ? !in_array('https://www.googleapis.com/auth/calendar.events', $scopes, true)
                : (($flow['drive'] === 'RW' && !$write) || (!$write && !$read))) {
                throw new FileManagerException('Conceda a permissão solicitada para a integração Google.', 403);
            }
            $identity['drive'] = [
                'token' => $access,
                'refresh' => $tokens['refresh_token'] ?? null,
                'client' => $config['client_id'],
                'expires' => time() + max(0, min(3600, (int)($tokens['expires_in'] ?? 0) - 30)),
                'owner' => $owner,
                'subject' => $profile['sub'],
                'access' => $flow['drive'],
                'calendarList' => in_array('https://www.googleapis.com/auth/calendar.calendarlist.readonly', $scopes, true),
                'label' => (string)($profile['email'] ?? $profile['name'] ?? 'Google'),
            ];
        }
        return $identity;
    }

    public static function refreshDrive(array $config, array $auth): array
    {
        $tokens = self::request('https://oauth2.googleapis.com/token', 'renovação do Drive', self::tlsOptions($config) + [
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => http_build_query([
                'client_id' => $config['client_id'], 'client_secret' => $config['client_secret'],
                'grant_type' => 'refresh_token', 'refresh_token' => $auth['refresh'],
            ]),
        ]);
        $token = $tokens['access_token'] ?? null;
        $seconds = (int)($tokens['expires_in'] ?? 0);
        if (!is_string($token) || !preg_match('~^[A-Za-z0-9._+/=-]+$~D', $token) || $seconds <= 30) {
            throw new FileManagerException('O Google não retornou um acesso válido ao renovar a conexão.', 502);
        }
        if (isset($tokens['scope'])) {
            $scopes = explode(' ', (string)$tokens['scope']);
            $write = in_array('https://www.googleapis.com/auth/drive', $scopes, true);
            $read = in_array('https://www.googleapis.com/auth/drive.readonly', $scopes, true);
            if ($auth['access'] === 'CAL' ? !in_array('https://www.googleapis.com/auth/calendar.events', $scopes, true)
                : (($auth['access'] === 'RW' && !$write) || (!$write && !$read))) {
                throw new CloudAuthorizationExpired('A permissão Google mudou. Autorize novamente.', 403);
            }
        }
        $refresh = $tokens['refresh_token'] ?? $auth['refresh'];
        if (!is_string($refresh) || $refresh === '') {
            throw new FileManagerException('O Google retornou uma credencial de renovação inválida.', 502);
        }
        return ['token' => $token, 'refresh' => $refresh, 'expires' => time() + min(3600, $seconds) - 30];
    }

    private static function tlsOptions(array $config): array
    {
        $caFile = $config['ca_file'] ?? '';
        if (!is_string($caFile) || ($caFile !== '' && (!is_file($caFile) || !is_readable($caFile)))) {
            throw new FileManagerException('Google: o PHP não conseguiu ler o arquivo PEM indicado em ca_file.', 502);
        }
        return $caFile === '' ? [] : [CURLOPT_CAINFO => $caFile];
    }

    public static function driveRequest(array $config, string $token, string $resource, array $query, mixed $stream = null, array $options = [], bool $upload = false, ?int $limit = null): array
    {
        $headers = ['Authorization: Bearer ' . $token, ...($options[CURLOPT_HTTPHEADER] ?? [])];
        $options[CURLOPT_HTTPHEADER] = $headers;
        return self::request(
            'https://www.googleapis.com' . ($upload ? '/upload' : '') . '/drive/v3/files' . $resource . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            'Drive',
            self::tlsOptions($config) + $options,
            $stream,
            $limit
        );
    }

    public static function calendar(array $config, string $token, string $resource, array $options): array
    {
        $options[CURLOPT_HTTPHEADER] = ['Authorization: Bearer ' . $token,
            ...($options[CURLOPT_HTTPHEADER] ?? [])];
        return self::request('https://www.googleapis.com/calendar/v3' . $resource,
            'Agenda', self::tlsOptions($config) + $options);
    }

    private static function request(string $url, string $stage, array $options, mixed $stream = null, ?int $limit = null): array
    {
        $curl = curl_init($url);
        $body = '';
        $bytes = 0;
        $limitReached = false;
        try {
            curl_setopt_array($curl, $options + [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => $stream === null ? 15 : ($limit === null ? 180 : 45),
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$bytes, &$limitReached, $stream, $limit): int {
                    $bytes += strlen($chunk);
                    if ($bytes > ($limit ?? ($stream === null ? 4 * 1024 * 1024 : 256 * 1024 * 1024))) {
                        $limitReached = true;
                        return 0;
                    }
                    if ($stream !== null) return fwrite($stream, $chunk) ?: 0;
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if (curl_exec($curl) === false) {
                if ($limitReached) throw new FileManagerException('A resposta do Google ultrapassou o limite permitido.', 413);
                $code = curl_errno($curl);
                $detail = match ($code) {
                    60, 77 => 'Falha na validação do certificado TLS. Confira curl.cainfo no PHP ou ca_file em config/google.local.php',
                    6 => 'O servidor não conseguiu resolver o endereço do Google',
                    7 => 'O servidor não conseguiu se conectar ao Google',
                    28 => 'O Google excedeu o tempo de resposta',
                    35 => 'A conexão TLS com o Google falhou',
                    default => 'A conexão com o Google falhou',
                };
                throw new FileManagerException("Google ($stage): $detail (cURL $code).", 502);
            }
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($stream !== null) {
                if ($status === 200) return [];
                rewind($stream);
                $body = stream_get_contents($stream, 65536) ?: '';
            }
            if ($stage === 'Agenda' && $status === 204) return [];
            $data = json_decode($body, true);
            if ($status !== 200 && !(in_array($stage, ['Drive', 'Agenda'], true) && $stream === null && $status === 201)) {
                if ($stage === 'renovação do Drive' && ($data['error'] ?? null) === 'invalid_grant') {
                    throw new CloudAuthorizationExpired('A autorização salva do Google Drive expirou ou foi revogada. Autorize novamente.', 403);
                }
                if ($stage === 'Drive') {
                    throw new FileManagerException(self::driveError($data['error'] ?? null, $status), 502);
                }
                if ($stage === 'Agenda') {
                    throw new FileManagerException('O Google recusou a solicitação da agenda (HTTP ' . $status . '). Confira a API e a autorização da agenda.', 502);
                }
                $detail = match ($data['error'] ?? null) {
                    'invalid_client' => 'Confira o ID e o segredo do mesmo cliente OAuth em config/google.local.php',
                    'invalid_grant' => 'O Google recusou o código. Inicie um novo login e confira a URL de retorno se persistir',
                    'redirect_uri_mismatch' => 'Confira a URI de retorno autorizada no cliente OAuth',
                    'unauthorized_client' => 'Confira se o cliente OAuth é do tipo Aplicativo da Web',
                    default => 'O Google recusou a solicitação',
                };
                throw new FileManagerException("Google ($stage): $detail (HTTP $status).", 502);
            }
            if (!is_array($data)) throw new FileManagerException('Resposta inválida do Google.', 502);
            return $data;
        } finally {
            curl_close($curl);
        }
    }

    private static function driveError(mixed $error, int $status): string
    {
        $reasons = [];
        if (is_array($error)) {
            foreach (['details', 'errors'] as $key) {
                $entries = $error[$key] ?? [];
                if (!is_array($entries)) continue;
                foreach ($entries as $entry) {
                    if (is_array($entry) && is_string($entry['reason'] ?? null)) $reasons[] = $entry['reason'];
                }
            }
        }

        $messages = [
            'SERVICE_DISABLED' => 'Habilite a Google Drive API no projeto do cliente OAuth, aguarde alguns minutos e tente abrir a pasta Google novamente.',
            'accessNotConfigured' => 'Habilite a Google Drive API no projeto do cliente OAuth, aguarde alguns minutos e tente abrir a pasta Google novamente.',
            'ACCESS_TOKEN_SCOPE_INSUFFICIENT' => 'Confira a permissão drive.readonly e autorize novamente em Menu da conta → Google Drive.',
            'insufficientPermissions' => 'Confira a permissão drive.readonly e autorize novamente em Menu da conta → Google Drive.',
            'domainPolicy' => 'A política do Google Workspace bloqueou o acesso ao Drive. Consulte o administrador da organização.',
            'insufficientFilePermissions' => 'A conta vinculada não tem permissão para acessar este item.',
            'downloadRestrictedForRevision' => 'O Google Drive bloqueou o download desta versão.',
            'rateLimitExceeded' => 'O Drive atingiu o limite de solicitações. Aguarde e tente novamente.',
            'userRateLimitExceeded' => 'O Drive atingiu o limite de solicitações. Aguarde e tente novamente.',
            'dailyLimitExceeded' => 'O projeto atingiu o limite diário da API do Drive.',
        ];
        foreach ($reasons as $reason) {
            if (isset($messages[$reason])) return "Google Drive (HTTP $status, $reason): " . $messages[$reason];
        }
        return match ($status) {
            401 => 'Google Drive (HTTP 401): autorize novamente em Menu da conta → Google Drive.',
            403 => 'Google Drive (HTTP 403): confira se a Google Drive API está habilitada no projeto do cliente OAuth e se a conta vinculada tem acesso.',
            404 => 'Google Drive (HTTP 404): item indisponível para a conta vinculada.',
            429 => 'Google Drive (HTTP 429): aguarde e tente novamente.',
            default => "Google Drive (HTTP $status): a API recusou a solicitação.",
        };
    }

    private static function picture(mixed $url): ?string
    {
        if (!is_string($url) || strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)) return null;
        $parts = parse_url($url);
        return $parts['scheme'] === 'https'
            && preg_match('/^lh[0-9]+\.googleusercontent\.com$/D', $parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']) ? $url : null;
    }

    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS google_identities (
            user_id BIGINT PRIMARY KEY, subject VARCHAR(64) NOT NULL UNIQUE,
            picture VARCHAR(2048), use_picture INTEGER NOT NULL DEFAULT 0
        )');
    }

    public function linked(int $id): ?array
    {
        $st = $this->db->prepare('SELECT picture, use_picture FROM google_identities WHERE user_id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? ['picture' => self::picture($row['picture']), 'usePicture' => (bool)$row['use_picture']] : null;
    }

    public function owner(array $profile): ?int
    {
        $st = $this->db->prepare('SELECT user_id FROM google_identities WHERE subject = ?');
        $st->execute([$profile['sub']]);
        $owner = $st->fetchColumn();
        if ($owner === false) return null;
        $this->db->prepare('UPDATE google_identities SET picture = ? WHERE user_id = ? AND subject = ?')
            ->execute([$profile['picture'], $owner, $profile['sub']]);
        return (int)$owner;
    }

    public function matches(int $id, string $subject): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM google_identities WHERE user_id = ? AND subject = ?');
        $st->execute([$id, $subject]);
        return $st->fetchColumn() !== false;
    }

    public function link(int $id, array $profile): void
    {
        $this->db->prepare('INSERT INTO google_identities (user_id, subject, picture) VALUES (?, ?, ?)')
            ->execute([$id, $profile['sub'], $profile['picture']]);
    }

    public function unlink(int $id): void
    {
        $this->db->prepare('DELETE FROM google_identities WHERE user_id = ?')->execute([$id]);
    }

    public function selectPicture(int $id, bool $use): void
    {
        $this->db->prepare('UPDATE google_identities SET use_picture = ? WHERE user_id = ?')->execute([(int)$use, $id]);
    }
}
