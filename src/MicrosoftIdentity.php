<?php
declare(strict_types=1);

require_once __DIR__ . '/Deployment.php';

final class MicrosoftIdentity
{
    private const LOGIN = 'https://login.microsoftonline.com/';
    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    public static function config(): ?array
    {
        return self::configuration()['config'] ?? null;
    }

    public static function configuration(): array
    {
        $file = __DIR__ . '/../config/microsoft.local.php';
        if (!is_file($file)) return ['status' => 'missing_config'];
        if (!function_exists('curl_init')) return ['status' => 'missing_curl'];
        try {
            $config = require $file;
            $callback = Deployment::callback('microsoft');
            if (is_array($config) && $callback !== null) $config['redirect_uri'] = $callback;
        } catch (Throwable) {
            return ['status' => 'invalid_php'];
        }
        if (!is_array($config)) return ['status' => 'invalid_php'];
        if (!is_string($config['client_id'] ?? null)
            || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $config['client_id'])) {
            return ['status' => 'invalid_client_id'];
        }
        if (!is_string($config['client_secret'] ?? null) || trim($config['client_secret']) === '') {
            return ['status' => 'missing_secret'];
        }
        if (!is_string($config['redirect_uri'] ?? null) || !filter_var($config['redirect_uri'], FILTER_VALIDATE_URL)) {
            return ['status' => 'invalid_redirect'];
        }
        $config['authority'] ??= 'consumers';
        if (!in_array($config['authority'], ['consumers', 'common'], true)) return ['status' => 'invalid_authority'];
        $url = parse_url($config['redirect_uri']);
        if (isset($url['query']) || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])
            || !str_ends_with($url['path'] ?? '', '/api/microsoft-callback.php')
            || ($url['scheme'] !== 'https' && !($url['scheme'] === 'http' && $url['host'] === 'localhost'))) {
            return ['status' => 'invalid_redirect'];
        }
        return ['status' => 'ready', 'config' => $config];
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function begin(array $config, ?int $owner, ?string $drive = null): string
    {
        $scope = match ($drive) {
            'CAL' => ' https://graph.microsoft.com/Calendars.ReadWrite',
            'RO' => ' https://graph.microsoft.com/Files.Read',
            'RW' => ' https://graph.microsoft.com/Files.ReadWrite',
            default => '',
        };
        $state = self::base64Url(random_bytes(32));
        $verifier = self::base64Url(random_bytes(32));
        $_SESSION['microsoftFlow'] = ['state' => $state, 'verifier' => $verifier, 'owner' => $owner,
            'drive' => $drive, 'expires' => time() + 300];
        return self::LOGIN . $config['authority'] . '/oauth2/v2.0/authorize?' . http_build_query([
            'client_id' => $config['client_id'],
            'redirect_uri' => $config['redirect_uri'],
            'response_type' => 'code',
            'response_mode' => 'query',
            'scope' => 'https://graph.microsoft.com/User.Read' . $scope . ($drive === null ? '' : ' offline_access'),
            'state' => $state,
            'code_challenge' => self::base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function complete(array $config, ?int $owner, array $query): array
    {
        $flow = $_SESSION['microsoftFlow'] ?? null;
        unset($_SESSION['microsoftFlow']);
        if (!$flow || $flow['owner'] !== $owner || $flow['expires'] < time()
            || !is_string($query['state'] ?? null) || !hash_equals($flow['state'], $query['state'])
            || !is_string($query['code'] ?? null) || $query['code'] === '' || strlen($query['code']) > 8192) {
            throw new FileManagerException('A confirmação da Microsoft foi cancelada, é inválida ou expirou.', 400);
        }
        $tokens = self::request(self::LOGIN . $config['authority'] . '/oauth2/v2.0/token', 'troca do código', $config, [
            CURLOPT_POSTFIELDS => http_build_query([
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'redirect_uri' => $config['redirect_uri'],
                'grant_type' => 'authorization_code',
                'code' => $query['code'],
                'code_verifier' => $flow['verifier'],
            ]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        ]);
        $token = $tokens['access_token'] ?? null;
        if (!is_string($token) || !preg_match('#^[A-Za-z0-9._~+/-]+=*$#D', $token)) {
            throw new FileManagerException('A Microsoft não confirmou a conta.', 502);
        }
        $profile = self::graph($config, $token, $flow['drive'] === 'CAL'
            ? '/me?%24select=id,displayName,mail,userPrincipalName' : '/me?%24select=id');
        $subject = $profile['id'] ?? null;
        if (!is_string($subject) || !preg_match('/^[A-Za-z0-9_.!-]{1,128}$/D', $subject)) {
            throw new FileManagerException('A Microsoft não retornou um identificador de conta válido.', 502);
        }
        $subject = hash('sha256', $subject);
        $result = ['subject' => $subject];
        if ($flow['drive']) {
            $scope = strtolower((string)($tokens['scope'] ?? ''));
            $scopes = array_map(static fn(string $value): string => str_replace('https://graph.microsoft.com/', '', $value), explode(' ', $scope));
            $writable = in_array('files.readwrite', $scopes, true);
            if ($flow['drive'] === 'CAL' ? !in_array('calendars.readwrite', $scopes, true)
                : (($flow['drive'] === 'RW' && !$writable) || (!$writable && !in_array('files.read', $scopes, true)))) {
                throw new FileManagerException('Conceda a permissão solicitada para a integração Microsoft.', 403);
            }
            $result['drive'] = ['owner' => $owner, 'subject' => $subject, 'token' => $token,
                'access' => $flow['drive'],
                'label' => (string)(($profile['mail'] ?? '') ?: ($profile['userPrincipalName'] ?? '') ?: ($profile['displayName'] ?? 'Outlook')),
                'client' => $config['client_id'],
                'authority' => $config['authority'],
                'refresh' => $tokens['refresh_token'] ?? null,
                'expires' => time() + max(0, min(3600, (int)($tokens['expires_in'] ?? 0) - 30))];
        }
        return $result;
    }

    public static function refreshDrive(array $config, array $auth): array
    {
        $scope = match ($auth['access']) {
            'CAL' => 'Calendars.ReadWrite',
            'RW' => 'Files.ReadWrite',
            default => 'Files.Read',
        };
        $tokens = self::request(self::LOGIN . $config['authority'] . '/oauth2/v2.0/token', 'renovação do OneDrive', $config, [
            CURLOPT_POSTFIELDS => http_build_query([
                'client_id' => $config['client_id'], 'client_secret' => $config['client_secret'],
                'grant_type' => 'refresh_token', 'refresh_token' => $auth['refresh'],
                'scope' => 'https://graph.microsoft.com/' . $scope . ' offline_access',
            ]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        ]);
        $token = $tokens['access_token'] ?? null;
        $seconds = (int)($tokens['expires_in'] ?? 0);
        $refresh = $tokens['refresh_token'] ?? $auth['refresh'];
        if (!is_string($token) || !preg_match('#^[A-Za-z0-9._~+/-]+=*$#D', $token)
            || !is_string($refresh) || $refresh === '' || $seconds <= 30) {
            throw new FileManagerException('A Microsoft não retornou um acesso válido ao renovar a conexão.', 502);
        }
        if (isset($tokens['scope'])) {
            $scopes = explode(' ', str_replace('https://graph.microsoft.com/', '', strtolower((string)$tokens['scope'])));
            $write = in_array('files.readwrite', $scopes, true);
            $read = in_array('files.read', $scopes, true);
            if ($auth['access'] === 'CAL' ? !in_array('calendars.readwrite', $scopes, true)
                : (($auth['access'] === 'RW' && !$write) || (!$write && !$read))) {
                throw new CloudAuthorizationExpired('A permissão Microsoft mudou. Autorize novamente.', 403);
            }
        }
        return ['token' => $token, 'refresh' => $refresh, 'expires' => time() + min(3600, $seconds) - 30];
    }

    public static function graph(array $config, string $token, string $resource, array $options = [], bool $download = false): array
    {
        $url = str_starts_with($resource, '/') ? self::GRAPH . $resource : $resource;
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'graph.microsoft.com'
            || !str_starts_with($parts['path'] ?? '', '/v1.0/')
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            throw new FileManagerException('Endereço do Microsoft Graph inválido.', 502);
        }
        $options[CURLOPT_HTTPHEADER] = ['Authorization: Bearer ' . $token, 'Accept: application/json',
            ...($options[CURLOPT_HTTPHEADER] ?? [])];
        $stage = $download ? 'conteúdo do OneDrive' : (str_starts_with($resource, '/me?') ? 'consulta do perfil' : 'Microsoft Graph');
        return self::request($url, $stage, $config, $options, $download);
    }

    private static function request(string $url, string $stage, array $config, array $options, bool $download = false): array
    {
        $ca = $config['ca_file'] ?? '';
        if (!is_string($ca) || ($ca !== '' && (!is_file($ca) || !is_readable($ca)))) {
            throw new FileManagerException('A Microsoft não pôde usar o pacote PEM definido em ca_file.', 502);
        }
        if ($ca !== '') $options[CURLOPT_CAINFO] = $ca;
        $curl = curl_init($url);
        $body = '';
        try {
            curl_setopt_array($curl, $options + [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 2 * 1024 * 1024) return 0;
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if (curl_exec($curl) === false) {
                $code = curl_errno($curl);
                $detail = in_array($code, [60, 77], true)
                    ? 'Confira o pacote de certificados em ca_file ou curl.cainfo.'
                    : 'O PHP não conseguiu se comunicar com a Microsoft.';
                throw new FileManagerException("Microsoft ($stage): $detail (cURL $code)", 502);
            }
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($download && in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
                if (!is_string($location) || $location === '') {
                    throw new FileManagerException('O Microsoft Graph não informou o endereço de download do OneDrive.', 502);
                }
                return ['location' => $location];
            }
            if ($stage === 'Microsoft Graph' && $status === 204) return [];
            $result = json_decode($body, true);
            if (!(($status === 200 || ($stage === 'Microsoft Graph' && $status === 201)) && is_array($result))) {
                if ($stage === 'renovação do OneDrive'
                    && in_array($result['error'] ?? null, ['invalid_grant', 'interaction_required', 'consent_required'], true)) {
                    throw new CloudAuthorizationExpired('A autorização salva do OneDrive expirou ou foi revogada. Autorize novamente.', 403);
                }
                if ($stage === 'troca do código' || $stage === 'renovação do OneDrive') {
                    $codes = $result['error_codes'] ?? [];
                    $code = is_array($codes) ? ($codes[0] ?? null) : null;
                    $code = is_int($code) && $code > 0 && $code < 1000000000 ? $code : null;
                    $detail = match ($code) {
                        7000215, 7000218 => 'Use o Valor de um segredo do mesmo aplicativo em client_secret.',
                        7000222 => 'O segredo expirou. Crie um novo no Microsoft Entra e atualize client_secret.',
                        700016 => 'Confira o ID do aplicativo e o tipo de conta em authority.',
                        50011 => 'Confira a URL de retorno cadastrada para a plataforma Web.',
                        default => match ($result['error'] ?? null) {
                            'invalid_client' => 'Confira o ID e o Valor do segredo do mesmo aplicativo no Microsoft Entra.',
                            'invalid_grant' => 'Inicie um novo vínculo. Se persistir, confira a URL de retorno.',
                            default => 'Confira o registro do aplicativo, o segredo e a URL de retorno.',
                        },
                    };
                    $reference = $code === null ? '' : ", AADSTS$code";
                    throw new FileManagerException("Microsoft ($stage): $detail (HTTP $status$reference)", 502);
                }
                $detail = match ($status) {
                    401 => $download
                        ? 'O Microsoft Graph recusou o acesso ao conteúdo. Autorize o OneDrive novamente.'
                        : 'O Microsoft Graph recusou a autorização. Confira a permissão delegada User.Read e inicie um novo vínculo.',
                    403 => 'A conta ou as permissões delegadas da Microsoft bloqueiam a operação.',
                    404 => 'O item ou o OneDrive da conta não está disponível.',
                    409, 412 => 'O destino já contém um item com esse nome ou mudou durante a operação.',
                    429 => 'A Microsoft limitou as solicitações. Aguarde e tente novamente.',
                    507 => 'O OneDrive não tem espaço disponível para concluir a operação.',
                    default => 'O Microsoft Graph não retornou a resposta esperada.',
                };
                throw new FileManagerException("Microsoft ($stage): $detail (HTTP $status)", 502);
            }
            return $result;
        } finally {
            curl_close($curl);
        }
    }

    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS microsoft_identities (
            user_id BIGINT PRIMARY KEY, subject VARCHAR(128) NOT NULL UNIQUE
        )');
    }

    public function owner(string $subject): ?int
    {
        $st = $this->db->prepare('SELECT user_id FROM microsoft_identities WHERE subject = ?');
        $st->execute([$subject]);
        $owner = $st->fetchColumn();
        return $owner === false ? null : (int)$owner;
    }

    public function linked(int $id): ?string
    {
        $st = $this->db->prepare('SELECT subject FROM microsoft_identities WHERE user_id = ?');
        $st->execute([$id]);
        $subject = $st->fetchColumn();
        return $subject === false ? null : $subject;
    }

    public function link(int $id, string $subject): void
    {
        $this->db->prepare('INSERT INTO microsoft_identities (user_id, subject) VALUES (?, ?)')->execute([$id, $subject]);
    }

    public function unlink(int $id): void
    {
        $this->db->prepare('DELETE FROM microsoft_identities WHERE user_id = ?')->execute([$id]);
    }
}
