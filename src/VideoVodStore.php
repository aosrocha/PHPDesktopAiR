<?php
declare(strict_types=1);

final class VideoVodStore
{
    public const PAGE_SIZE = 100;

    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS video_feed_info (
            id INT PRIMARY KEY, source TEXT NOT NULL, updated BIGINT NOT NULL, ignored INT NOT NULL,
            vod_count INT NOT NULL, tv_count INT NOT NULL
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS video_feed_items (
            id CHAR(64) PRIMARY KEY, parent_id CHAR(64) NOT NULL, section VARCHAR(3) NOT NULL,
            path VARCHAR(200) NOT NULL, title VARCHAR(200) NOT NULL, url TEXT, hls INT NOT NULL
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS video_feed_artwork (
            id CHAR(64) PRIMARY KEY, url TEXT NOT NULL
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS video_feed_tvg (
            id CHAR(64) PRIMARY KEY, tvg_id VARCHAR(200) NOT NULL
        )');
        // Keep the index portable between SQLite and MySQL.
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $db->exec('CREATE INDEX IF NOT EXISTS video_feed_parent ON video_feed_items(parent_id,title)');
        } else {
            $index = $db->query("SHOW INDEX FROM video_feed_items WHERE Key_name='video_feed_parent'");
            $exists = $index->fetch() !== false;
            $index->closeCursor();
            if (!$exists) {
                try { $db->exec('CREATE INDEX video_feed_parent ON video_feed_items(parent_id,title)'); }
                catch (PDOException $error) { if ((int)($error->errorInfo[1] ?? 0) !== 1061) throw $error; }
            }
        }
    }

    public function info(): ?array
    {
        $row = $this->db->query('SELECT source,updated,ignored,vod_count,tv_count FROM video_feed_info WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function refreshSettings(): array
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS video_feed_refresh (
            id INT PRIMARY KEY, interval_days INT NOT NULL, last_attempt BIGINT NOT NULL
        )');
        $row = $this->db->query('SELECT interval_days,last_attempt FROM video_feed_refresh WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        return ['intervalDays'=>(int)($row['interval_days'] ?? 20),'lastAttempt'=>(int)($row['last_attempt'] ?? 0)];
    }

    public function saveRefreshSettings(int $days, int $attempt): void
    {
        if ($days < 1 || $days > 365) throw new FileManagerException('Informe um intervalo de 1 a 365 dias.',400);
        $stmt = $this->db->prepare('REPLACE INTO video_feed_refresh (id,interval_days,last_attempt) VALUES (1,?,?)');
        $stmt->execute([$days,$attempt]);
    }

    public function refreshOnline(string $url): array
    {
        $configFile = dirname(__DIR__) . '/config/video-library.local.php';
        $config = is_file($configFile) ? require $configFile : [];
        $effectiveUrl = null;
        $input = VideoVod::download($url,$config['ca_file'] ?? null,$effectiveUrl);
        try {
            return $this->import($input,$url,$effectiveUrl);
        } finally {
            fclose($input);
        }
    }

    private function deleteCatalogRows(): void
    {
        $this->db->exec('DELETE FROM video_feed_items');
        $this->db->exec('DELETE FROM video_feed_artwork');
        $this->db->exec('DELETE FROM video_feed_tvg');
        $this->db->exec('DELETE FROM video_feed_info WHERE id=1');
    }

    public function clear(DesktopSettings $desktop): void
    {
        $this->db->beginTransaction();
        try {
            $this->deleteCatalogRows();
            $this->db->exec('DELETE FROM video_feed_refresh WHERE id=1');
            $desktop->clearLegacyVideoVod();
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function import($stream, string $source, ?string $base = null): array
    {
        $rows = [];
        $art = [];
        $tvg = [];
        $folders = [];
        $this->db->beginTransaction();
        try {
            $this->deleteCatalogRows();
            $ignored = VideoVod::scan($stream, $base ?? $source, function (
                string $section, string $kind, string $id, string $title, string $url, bool $hls, string $show, string $season, string $group, string $logo, string $tvgId
            ) use (&$rows,&$folders,&$art,&$tvg): void {
                $parent = '';
                $addFolder = static function (string $parent, string $path, string $title) use (&$rows,&$folders,$section): void {
                    $key = self::key($section,$path);
                    if (isset($folders[$key])) return;
                    if (count($folders) >= 20000) $folders = [];
                    $folders[$key] = true;
                    $rows[] = [$key,self::key($section,$parent),$section,$path,$title,null,0];
                };
                if ($kind !== 'tv') {
                    $addFolder('',$kind,$kind === 'movies' ? 'Filmes' : 'Séries');
                    $parent = $kind;
                }
                $category = ($parent === '' ? '' : $parent . '/') . 'g-' . hash('sha256',$group);
                $addFolder($parent,$category,$group);
                $parent = $category;
                if ($kind === 'series') {
                    $series = $category . '/' . hash('sha256',$show);
                    $addFolder($category,$series,$show);
                    $parent = $series . '/' . $season;
                    $addFolder($series,$parent,$season === '0' ? 'Episódios' : 'Temporada '.$season);
                }
                $rows[] = [$id,self::key($section,$parent),$section,$id,$title,$url,(int)$hls];
                if ($logo !== '') {
                    $art[] = [$id,$logo];
                    if ($kind === 'series') {
                        if (!isset($folders['art:'.$series])) {
                            $art[] = [self::key($section,$series),$logo];
                            $folders['art:'.$series] = true;
                        }
                        if (!isset($folders['art:'.$parent])) {
                            $art[] = [self::key($section,$parent),$logo];
                            $folders['art:'.$parent] = true;
                        }
                    }
                }
                if ($section === 'tv' && $tvgId !== '') $tvg[] = [$id,$tvgId];
                if (count($tvg) >= 125) $this->writeTvg($tvg);
                if (count($rows) >= 125) $this->write($rows);
                if (count($art) >= 125) $this->writeArt($art);
            });
            if ($rows) $this->write($rows);
            if ($art) $this->writeArt($art);
            if ($tvg) $this->writeTvg($tvg);
            $counts = $this->db->query('SELECT section,COUNT(*) FROM video_feed_items WHERE url IS NOT NULL GROUP BY section')->fetchAll(PDO::FETCH_KEY_PAIR);
            $info = ['source'=>$source,'updated'=>time(),'ignored'=>$ignored,'vod_count'=>(int)($counts['vod'] ?? 0),'tv_count'=>(int)($counts['tv'] ?? 0)];
            $save = $this->db->prepare('INSERT INTO video_feed_info (id,source,updated,ignored,vod_count,tv_count) VALUES (1,?,?,?,?,?)');
            $save->execute(array_values($info));
            $this->db->commit();
            return $info;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function write(array &$rows): void
    {
        $values = [];
        foreach ($rows as $row) array_push($values,...$row);
        $stmt = $this->db->prepare('REPLACE INTO video_feed_items (id,parent_id,section,path,title,url,hls) VALUES ' .
            implode(',',array_fill(0,count($rows),'(?,?,?,?,?,?,?)')));
        $stmt->execute($values);
        $rows = [];
    }

    private function writeArt(array &$rows): void
    {
        $values = [];
        foreach ($rows as $row) array_push($values,...$row);
        $stmt = $this->db->prepare('REPLACE INTO video_feed_artwork (id,url) VALUES ' .
            implode(',',array_fill(0,count($rows),'(?,?)')));
        $stmt->execute($values);
        $rows = [];
    }

    private function writeTvg(array &$rows): void
    {
        $values = [];
        foreach ($rows as $row) array_push($values,...$row);
        $stmt = $this->db->prepare('REPLACE INTO video_feed_tvg (id,tvg_id) VALUES ' .
            implode(',',array_fill(0,count($rows),'(?,?)')));
        $stmt->execute($values);
        $rows = [];
    }

    public function tvChannel(string $id): ?array
    {
        $stmt = $this->db->prepare("SELECT item.title,tvg.tvg_id FROM video_feed_items item
            LEFT JOIN video_feed_tvg tvg ON tvg.id=item.id WHERE item.id=? AND item.section='tv' AND item.url IS NOT NULL");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function artwork(string $section,string $path): ?string
    {
        $stmt = $this->db->prepare('SELECT art.url FROM video_feed_artwork art JOIN video_feed_items item
            ON item.id=art.id WHERE item.id IN (?,?) AND item.section=?');
        $stmt->execute([$path,self::key($section,$path),$section]);
        $url = $stmt->fetchColumn();
        return $url === false ? null : $url;
    }

    private static function key(string $section,string $path): string
    {
        return hash('sha256','folder:'.$section.':'.$path);
    }

    public function page(string $section,string $path,string $search,int $page): array
    {
        $parent = self::key($section,$path);
        $filter = 'item.parent_id=?';
        $params = [$parent];
        if ($search !== '') {
            $filter .= " AND LOWER(item.title) LIKE LOWER(?) ESCAPE '!'";
            $params[] = '%' . strtr($search,['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
        }
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE + 1;
        $stmt = $this->db->prepare("SELECT item.path,item.title,item.url IS NULL AS folder,art.url AS artwork FROM video_feed_items item
            LEFT JOIN video_feed_artwork art ON art.id=item.id
            WHERE $filter ORDER BY folder DESC,item.title,item.path LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $more = count($items) > self::PAGE_SIZE;
        if ($more) array_pop($items);
        $items = array_map(static function (array $row): array {
            $artwork = $row['artwork'];
            return ['path'=>$row['path'],'name'=>$row['title'],'folder'=>(bool)$row['folder'],
                'artwork'=>$artwork && stripos($artwork,'https://') === 0 ? $artwork : null,
                'relayArtwork'=>$artwork && stripos($artwork,'http://') === 0];
        },$items);
        return compact('items','page','more');
    }

    public function source(string $section,string $id): ?array
    {
        $stmt = $this->db->prepare('SELECT url,hls FROM video_feed_items WHERE id=? AND section=? AND url IS NOT NULL');
        $stmt->execute([$id,$section]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? ['url'=>$row['url'],'hls'=>(bool)$row['hls']] : null;
    }
}
