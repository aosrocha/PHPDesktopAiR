<?php
declare(strict_types=1);

final class MediaAds
{
    public static function load(string $project): array
    {
        $file = $project . '/config/media-ads.json';
        if (!is_file($file)) return [];

        $json = file_get_contents($file);
        $config = $json === false ? null : json_decode($json, true);
        if (!is_array($config)) return [];

        $ads = [];
        $slots = [
            'banner' => ['png', 'jpg', 'jpeg', 'webp'],
            'beforeVideo' => ['mp4', 'webm'],
            'duringVideo' => ['mp4', 'webm'],
        ];
        foreach ($slots as $slot => $extensions) {
            $item = $config[$slot] ?? null;
            if (!is_array($item) || !is_string($item['file'] ?? null)) continue;
            $name = $item['file'];
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $name)
                || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $extensions, true)
                || !is_file($project . '/public/anuncios/' . $name)) {
                continue;
            }
            $ad = ['src' => 'anuncios/' . $name];
            if ($slot === 'duringVideo') {
                $seconds = $item['atSeconds'] ?? null;
                if (!is_int($seconds) || $seconds < 1) continue;
                $ad['atSeconds'] = $seconds;
            }
            $url = $item['link'] ?? null;
            if ($slot === 'banner' && is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
                && strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https') {
                $ad['link'] = $url;
            }
            $ads[$slot] = $ad;
        }
        return $ads;
    }
}
