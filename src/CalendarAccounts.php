<?php
declare(strict_types=1);

final class CalendarAccounts
{
    private const PROVIDERS = ['google' => 'Google', 'microsoft' => 'Outlook'];

    public function __construct(private PDO $db, private int $owner)
    {
    }

    private function config(string $provider): ?array
    {
        return match ($provider) {
            'google' => GoogleIdentity::config(),
            'microsoft' => MicrosoftIdentity::config(),
            default => throw new FileManagerException('Serviço de calendário inválido.', 400),
        };
    }

    private function connection(string $provider, ?string $account = null): CloudConnection
    {
        return new CloudConnection($this->db, $this->owner, $provider, true, $account);
    }

    public function save(string $provider, array $auth): void
    {
        $id = hash('sha256', $auth['subject']);
        $this->connection($provider, $id)->save($auth);
    }

    public function authorize(string $provider, string $operation, string $account): ?string
    {
        $config = $this->config($provider);
        if ($config === null) throw new FileManagerException('Configure a integração OAuth do calendário.', 404);
        if ($operation === 'connect') {
            return $provider === 'google' ? GoogleIdentity::begin($config, $this->owner, 'CAL')
                : MicrosoftIdentity::begin($config, $this->owner, 'CAL');
        }
        if ($operation !== 'disconnect' || !preg_match('/^[a-f0-9]{64}$/D', $account)) {
            throw new FileManagerException('Conta de calendário inválida.', 400);
        }
        $legacy = $this->connection($provider);
        try {
            if ($legacy->calendarAccountId($config) === $account) $legacy->forget();
        } catch (CloudConnectionUnavailable) {
            // A damaged legacy record must not prevent disconnecting a separate account.
        }
        $this->connection($provider, $account)->forget();
        return null;
    }

    private function authorization(string $provider, string $account, array $config): ?array
    {
        $auth = $this->connection($provider, $account)->access($config);
        if ($auth !== null) return $auth;
        $legacy = $this->connection($provider);
        return $legacy->calendarAccountId($config) === $account ? $legacy->access($config) : null;
    }

    public function status(): array
    {
        $providers = $accounts = $calendars = [];
        foreach (self::PROVIDERS as $provider => $service) {
            $config = $this->config($provider);
            $providers[$provider] = ['enabled' => $config !== null];
            if ($config === null) continue;

            $ids = CloudConnection::calendarAccounts($this->db, $this->owner, $provider);
            try {
                $legacy = $this->connection($provider)->calendarAccountId($config);
                if ($legacy !== null && !in_array($legacy, $ids, true)) $ids[] = $legacy;
            } catch (CloudConnectionUnavailable) {
                $providers[$provider]['error'] = 'Reconecte a conta para recuperar as agendas.';
            }
            foreach ($ids as $index => $id) {
                $account = ['id' => $id, 'provider' => $provider, 'label' => $service . ' ' . ($index + 1)];
                try {
                    $auth = $this->authorization($provider, $id, $config);
                    if ($auth === null) throw new FileManagerException('Reconecte esta conta.', 403);
                    $account['label'] = substr($auth['label'] ?? $account['label'], 0, 240);
                    if ($provider === 'google' && empty($auth['calendarList'])) {
                        $account['notice'] = 'Reconecte esta conta para listar as agendas adicionais.';
                        $calendars[] = self::calendar($provider, $id, 'primary', 'Agenda principal', true);
                    } else {
                        $calendars = [...$calendars, ...$this->discover($provider, $id, self::request($provider, $config, $auth))];
                    }
                } catch (FileManagerException $error) {
                    $account['notice'] = $error->getMessage();
                }
                $accounts[] = $account;
            }
        }
        return ['providers' => $providers, 'accounts' => $accounts, 'calendars' => $calendars];
    }

    private function discover(string $provider, string $account, Closure $request): array
    {
        $google = $provider === 'google';
        $outlookPath = '/me/calendars';
        $googlePath = '/users/me/calendarList';
        $query = ['maxResults' => 250];
        $next = $outlookPath . '?%24select=id,name,canEdit,isDefaultCalendar&%24top=100';
        $calendars = [];
        for ($page = 0; $page < 20; $page++) {
            $result = $request($google ? $googlePath . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $next);
            foreach ($result[$google ? 'items' : 'value'] ?? [] as $row) {
                if (!is_string($row['id'] ?? null) || $row['id'] === '' || strlen($row['id']) > 1024) continue;
                if ($google && !in_array($row['accessRole'] ?? '', ['reader', 'writer', 'owner'], true)) continue;
                $primary = $google ? ($row['primary'] ?? false) : ($row['isDefaultCalendar'] ?? false);
                $name = $google ? ($row['summaryOverride'] ?? $row['summary'] ?? 'Agenda') : ($row['name'] ?? 'Calendário');
                $writable = $google ? in_array($row['accessRole'], ['writer', 'owner'], true) : ($row['canEdit'] ?? false) === true;
                $calendars[] = self::calendar($provider, $account, $primary ? 'primary' : $row['id'], $name, $writable);
            }
            if ($google) {
                $query['pageToken'] = $result['nextPageToken'] ?? '';
                if ($query['pageToken'] === '') return $calendars;
            } else {
                $next = $result['@odata.nextLink'] ?? '';
                if ($next === '') return $calendars;
                if (!self::graphPage($next, $outlookPath)) break;
            }
        }
        throw new FileManagerException('Não foi possível concluir a lista de agendas desta conta.', 502);
    }

    private static function calendar(string $provider, string $account, string $id, string $name, bool $writable): array
    {
        return ['id' => $provider . '~' . $account . '~' . bin2hex($id), 'account' => $account,
            'provider' => $provider, 'name' => substr($name, 0, 240), 'writable' => $writable];
    }

    public function target(string $target): array
    {
        if (!preg_match('/^(google|microsoft)~([a-f0-9]{64})~((?:[a-f0-9]{2}){1,1024})$/D', $target, $parts)) {
            throw new FileManagerException('Identificador de agenda inválido.', 400);
        }
        [, $provider, $account, $encoded] = $parts;
        $id = hex2bin($encoded);
        if ($id === '.' || $id === '..' || preg_match('/[\x00-\x1f\x7f]/', $id)) {
            throw new FileManagerException('Identificador de agenda inválido.', 400);
        }
        $config = $this->config($provider);
        $auth = $config === null ? null : $this->authorization($provider, $account, $config);
        if ($auth === null) throw new FileManagerException('Autorize esta agenda para continuar.', 403);
        $legacyExists = false;
        try {
            $legacyExists = $id === 'primary' && $this->connection($provider)->calendarAccountId($config) === $account;
        } catch (CloudConnectionUnavailable) {
            // Existing independent connections remain available.
        }
        $path = $provider === 'google' ? '/calendars/' . rawurlencode($id)
            : ($id === 'primary' ? '/me/calendar' : '/me/calendars/' . rawurlencode($id));
        return [$provider, $path, self::request($provider, $config, $auth), $legacyExists];
    }

    public static function graphPage(string $link, string $path): bool
    {
        $parts = parse_url($link);
        return ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') === 'graph.microsoft.com'
            && rawurldecode($parts['path'] ?? '') === '/v1.0' . rawurldecode($path)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']) && !isset($parts['fragment']);
    }

    private static function request(string $provider, array $config, array $auth): Closure
    {
        return static function (string $resource, string $method = 'GET', ?array $payload = null) use ($provider, $config, $auth): array {
            $options = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $provider === 'microsoft'
                ? ['Prefer: outlook.timezone="UTC", outlook.body-content-type="text"'] : []];
            if ($payload !== null) {
                $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
                $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
            }
            return $provider === 'google' ? GoogleIdentity::calendar($config, $auth['token'], $resource, $options)
                : MicrosoftIdentity::graph($config, $auth['token'], $resource, $options);
        };
    }
}
