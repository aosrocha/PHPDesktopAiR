<?php
declare(strict_types=1);

final class Deployment
{
    public static function publicUrl(string $value): string
    {
        $url = rtrim(trim($value), '/');
        $parts = parse_url($url);
        if (!filter_var($url,FILTER_VALIDATE_URL) || !$parts || !isset($parts['host'])
            || array_intersect(['user','pass','query','fragment'],array_keys($parts))
            || !preg_match('~^(?:/[a-zA-Z0-9._-]+)*$~D', $parts['path'] ?? '')
            || preg_match('~/(?:\.|\.\.)(?:/|$)~D',$parts['path'] ?? '')
            || ($parts['scheme'] !== 'https' && !($parts['scheme'] === 'http' &&
                in_array($parts['host'],['localhost','127.0.0.1','[::1]'],true)))) {
            throw new InvalidArgumentException('Informe a URL pública HTTPS, sem parâmetros. HTTP é aceito em loopback.');
        }
        return $url;
    }

    public static function callback(string $provider): ?string
    {
        $file = __DIR__.'/../config/installation.local.php';
        if (!is_file($file)) return null;
        $settings = require $file;
        if (!is_array($settings) || !isset($settings['public_url'])) return null;
        $url = self::publicUrl($settings['public_url']);
        return $url . match ($provider) {
            'google' => '/api/index.php?action=googleCallback',
            'microsoft' => '/api/microsoft-callback.php',
        };
    }
}
