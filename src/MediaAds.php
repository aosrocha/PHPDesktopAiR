<?php
declare(strict_types=1);

require_once __DIR__ . '/SettingsFile.php';

final class MediaAds
{
    private const SLOTS = [
        'banner' => ['png', 'jpg', 'jpeg', 'webp'],
        'beforeVideo' => ['mp4', 'webm'],
        'duringVideo' => ['mp4', 'webm'],
    ];

    public static function settings(string $project): array
    {
        return SettingsFile::read($project . '/config/media-ads.json');
    }

    public static function saveSettings(string $project, array $config): void
    {
        foreach ($config as $slot => $item) {
            if (!isset(self::SLOTS[$slot]) || !self::validItem($project, $slot, $item)
                || (isset($item['link']) && ($slot !== 'banner' || !self::validLink($item['link'])))) {
                throw new FileManagerException('Anúncio inválido. Confira o arquivo em public/anuncios, o link HTTPS e o tempo em segundos.', 400);
            }
        }
        SettingsFile::save($project . '/config/media-ads.json', $config);
    }

    private static function validItem(string $project, string $slot, mixed $item): bool
    {
        if (!is_array($item) || !is_string($item['file'] ?? null)) return false;
        $name = $item['file'];
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $name)
            && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::SLOTS[$slot], true)
            && is_file($project . '/public/anuncios/' . $name)
            && ($slot !== 'duringVideo' || (is_int($item['atSeconds'] ?? null) && $item['atSeconds'] > 0));
    }

    private static function validLink(mixed $url): bool
    {
        return is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
            && strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    public static function load(string $project): array
    {
        try {
            $config = self::settings($project);
        } catch (FileManagerException) {
            return [];
        }
        $ads = [];
        foreach (array_keys(self::SLOTS) as $slot) {
            $item = $config[$slot] ?? null;
            if (!self::validItem($project, $slot, $item)) continue;
            $ad = ['src' => 'anuncios/' . $item['file']];
            if ($slot === 'duringVideo') $ad['atSeconds'] = $item['atSeconds'];
            if ($slot === 'banner' && self::validLink($item['link'] ?? null)) $ad['link'] = $item['link'];
            $ads[$slot] = $ad;
        }
        return $ads;
    }
}
