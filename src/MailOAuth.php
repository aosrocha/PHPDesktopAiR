<?php
declare(strict_types=1);

final class MailOAuth
{
    public static function config(string $profile): ?array
    {
        if ($profile === 'google') {
            $config = GoogleIdentity::config();
            return $config === null ? null : $config + [
                'authorize'=>'https://accounts.google.com/o/oauth2/v2/auth',
                'token'=>'https://oauth2.googleapis.com/token', 'scope'=>'https://mail.google.com/',
            ];
        }
        if (!in_array($profile, ['microsoft','microsoft365'], true)) return null;
        $config = MicrosoftIdentity::config();
        if ($config === null) return null;
        $base = 'https://login.microsoftonline.com/' . $config['authority'] . '/oauth2/v2.0/';
        return $config + ['authorize'=>$base . 'authorize', 'token'=>$base . 'token',
            'scope'=>'https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send offline_access'];
    }

    public static function begin(int $owner, string $profile, string $email): string
    {
        $config = self::config($profile);
        if ($config === null) throw new FileManagerException('Configure o aplicativo OAuth deste serviço no PHPDesktopAiR.', 503);
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $_SESSION['mailOAuth'] = compact('owner','profile','email','state','verifier') + ['expires'=>time()+300];
        $query = ['client_id'=>$config['client_id'], 'redirect_uri'=>$config['redirect_uri'], 'response_type'=>'code',
            'login_hint'=>$email, 'scope'=>$config['scope'], 'state'=>$state, 'code_challenge_method'=>'S256',
            'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=')];
        $query += $profile === 'google' ? ['access_type'=>'offline','prompt'=>'consent select_account'] : ['prompt'=>'select_account'];
        return $config['authorize'] . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public static function matches(string $provider, array $query): bool
    {
        $flow = $_SESSION['mailOAuth'] ?? [];
        return is_string($query['state'] ?? null) && isset($flow['state'], $flow['profile'])
            && ($provider === 'google' ? $flow['profile'] === 'google' : $flow['profile'] !== 'google')
            && hash_equals($flow['state'], $query['state']);
    }

    public static function complete(int $owner, array $query): array
    {
        $flow = $_SESSION['mailOAuth'] ?? [];
        unset($_SESSION['mailOAuth']);
        $code = $query['code'] ?? null;
        if (($flow['owner'] ?? null) !== $owner || ($flow['expires'] ?? 0) < time()
            || !is_string($code) || $code === '' || strlen($code)>8192
            || !is_string($query['state'] ?? null) || !hash_equals($flow['state'], $query['state'])) {
            throw new FileManagerException('A autorização de e-mail foi cancelada ou expirou.', 403);
        }
        $config = self::config($flow['profile']);
        if ($config === null) throw new FileManagerException('A configuração OAuth de e-mail mudou.', 503);
        $auth = self::tokens($config, ['grant_type'=>'authorization_code','code'=>$code,
            'code_verifier'=>$flow['verifier'],'redirect_uri'=>$config['redirect_uri']]);
        return [$flow['profile'], $flow['email'], $auth];
    }

    public static function refresh(string $profile, array $credentials): array
    {
        $config = self::config($profile);
        if ($config === null) throw new FileManagerException('A configuração OAuth de e-mail mudou.', 503);
        $data = ['grant_type'=>'refresh_token','refresh_token'=>$credentials['refresh']];
        if ($profile !== 'google') $data['scope'] = $config['scope'];
        return self::tokens($config, $data, $credentials['refresh']);
    }

    private static function tokens(array $config, array $data, ?string $fallback = null): array
    {
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite a extensão cURL do PHP.', 503);
        $ca = ($config['ca_file'] ?? '') ?: MailConnection::caFile();
        $curl = curl_init($config['token']);
        try {
            curl_setopt_array($curl, [
                CURLOPT_POSTFIELDS=>http_build_query($data + ['client_id'=>$config['client_id'],'client_secret'=>$config['client_secret']]),
                CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
                CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>15,CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            ] + ($ca === '' ? [] : [CURLOPT_CAINFO=>$ca]));
            $body = curl_exec($curl);
            $result = $body === false ? [] : json_decode($body, true);
            $token = $result['access_token'] ?? null;
            $refresh = $result['refresh_token'] ?? $fallback;
            if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || !is_string($token) || !is_string($refresh)
                || strlen($token)>16000 || strlen($refresh)>16000 || !preg_match('#^[A-Za-z0-9._~+/=-]+$#D', $token)) {
                throw new FileManagerException('O provedor não confirmou a autorização IMAP/SMTP. Confira as permissões e reconecte a conta.', 502);
            }
            return ['token'=>$token, 'refresh'=>$refresh, 'expires'=>time()+max(0,min(7200,(int)($result['expires_in'] ?? 0))-60)];
        } finally {
            curl_close($curl);
        }
    }
}
