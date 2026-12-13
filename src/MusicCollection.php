<?php
declare(strict_types=1);

final class MusicCollection
{
    public static function change(array $collection, array $data, callable $checkTrack): array
    {
        $operation = $data['operation'] ?? '';
        $id = $data['id'] ?? '';
        if (in_array($operation, ['favorite','addTrack','removeTrack'], true)) {
            $root = $data['root'] ?? null;
            $path = $data['path'] ?? null;
            if (!is_string($root) || !preg_match('/^[a-f0-9]{64}$/D', $root) ||
                !is_string($path) || strlen($path) > 4096 || $path === '') {
                throw new FileManagerException('Faixa inválida.', 400);
            }
            $key = $root . '/' . $path;
            if ($operation === 'favorite') {
                $favorites = $collection['favorites'];
                if (in_array($key, $favorites, true)) {
                    $collection['favorites'] = array_values(array_diff($favorites, [$key]));
                } else {
                    $checkTrack($root, $path);
                    if (count($favorites) >= 2000) throw new FileManagerException('Limite de 2.000 favoritos atingido.', 400);
                    $collection['favorites'][] = $key;
                }
                return $collection;
            }
        }
        if ($operation === 'create') {
            if (count($collection['playlists']) >= 50) throw new FileManagerException('Limite de 50 playlists atingido.', 400);
            $collection['playlists'][] = ['id'=>bin2hex(random_bytes(12)), 'name'=>self::name($data), 'tracks'=>[]];
            return $collection;
        }
        foreach ($collection['playlists'] as $index=>$playlist) {
            if ($playlist['id'] !== $id) continue;
            if ($operation === 'delete') {
                array_splice($collection['playlists'], $index, 1);
            } elseif ($operation === 'rename') {
                $collection['playlists'][$index]['name'] = self::name($data);
            } elseif ($operation === 'addTrack') {
                if (!in_array($key, $playlist['tracks'], true)) {
                    $checkTrack($root, $path);
                    if (count($playlist['tracks']) >= 2000) throw new FileManagerException('Limite de 2.000 faixas por playlist.', 400);
                    $collection['playlists'][$index]['tracks'][] = $key;
                }
            } elseif ($operation === 'removeTrack') {
                $collection['playlists'][$index]['tracks'] = array_values(array_diff($playlist['tracks'], [$key]));
            } else {
                throw new FileManagerException('Ação de playlist inválida.', 400);
            }
            return $collection;
        }
        throw new FileManagerException('Playlist pessoal indisponível.', 404);
    }

    private static function name(array $data): string
    {
        $name = $data['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || strlen($name) > 240 || !preg_match('//u', $name) ||
            preg_match('/[\x00-\x1f]/', $name)) {
            throw new FileManagerException('Informe um nome válido para a playlist.', 400);
        }
        return trim($name);
    }
}
