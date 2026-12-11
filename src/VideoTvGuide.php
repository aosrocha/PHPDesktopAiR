<?php
declare(strict_types=1);

final class VideoTvGuide
{
    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS video_tv_guide (
            channel_id CHAR(64) NOT NULL, starts BIGINT NOT NULL, ends BIGINT,
            title VARCHAR(240) NOT NULL, description TEXT NOT NULL, category VARCHAR(160) NOT NULL,
            PRIMARY KEY(channel_id,starts)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS video_tv_guide_alias (
            alias_id CHAR(64) NOT NULL, channel_id CHAR(64) NOT NULL, PRIMARY KEY(alias_id,channel_id)
        )');
    }

    public static function timestamp(string $input): ?int
    {
        if (!preg_match('/^(\d{12}|\d{14})(?:\s+([+-]\d{4}|Z|UTC))?$/D',trim($input),$parts)) return null;
        $time = strlen($parts[1]) === 12 ? $parts[1].'00' : $parts[1];
        $zone = $parts[2] ?? '+0000';
        if ($zone === 'Z' || $zone === 'UTC') $zone = '+0000';
        if ((int)substr($zone,1,2) > 23 || (int)substr($zone,3,2) > 59) return null;
        $date = DateTimeImmutable::createFromFormat('!YmdHis O',$time.' '.$zone);
        if (!$date || $date->format('YmdHis') !== $time) return null;
        return $date->getTimestamp();
    }

    private static function text(string $value,int $length): string
    {
        return preg_match('/^.{0,'.$length.'}/us',trim($value),$match) ? $match[0] : '';
    }

    private static function normalized(string $name): string
    {
        if (function_exists('iconv')) $name = @iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name) ?: $name;
        $name = preg_replace('/\b(?:2160p|1080p|720p|4k|uhd|fhd|hd|sd|hevc|h265|h264)\b/i',' ',$name) ?? $name;
        return strtolower(preg_replace('/[^\p{L}\p{N}]+/u','',$name) ?? '');
    }

    private static function id(string $kind,string $value): string
    {
        return hash('sha256',$kind.':'.$value);
    }

    public function import(string $file): array
    {
        if (!class_exists(XMLReader::class) || !function_exists('simplexml_load_string')) {
            throw new FileManagerException('Ative XMLReader e SimpleXML no PHP para importar o guia.',503);
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader();
        $programs = $channels = 0;
        try {
            if (!$reader->open($file,null,LIBXML_NONET | LIBXML_COMPACT)) {
                throw new FileManagerException('Não foi possível abrir o XMLTV.',400);
            }
            $this->db->beginTransaction();
            $this->db->exec('DELETE FROM video_tv_guide');
            $this->db->exec('DELETE FROM video_tv_guide_alias');
            $program = $this->db->prepare('REPLACE INTO video_tv_guide (channel_id,starts,ends,title,description,category) VALUES (?,?,?,?,?,?)');
            $alias = $this->db->prepare('REPLACE INTO video_tv_guide_alias (alias_id,channel_id) VALUES (?,?)');
            $valid = false;
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT) continue;
                if ($reader->depth === 0) {
                    if ($reader->localName !== 'tv') throw new FileManagerException('O guia precisa ter a raiz <tv> do XMLTV.',400);
                    $valid = true;
                }
                if ($reader->depth !== 1 || !in_array($reader->localName,['channel','programme'],true)) continue;
                $kind = $reader->localName;
                $id = trim($reader->getAttribute($kind === 'channel' ? 'id' : 'channel') ?? '');
                if ($id === '' || strlen($id) > 512) continue;
                $key = self::id('channel',$id);
                $xml = $reader->readOuterXml();
                if ($xml === '' || strlen($xml) > 256 * 1024) continue;
                $item = simplexml_load_string($xml,'SimpleXMLElement',LIBXML_NONET);
                if ($item === false) continue;
                if ($kind === 'channel') {
                    $channels++;
                    foreach ($item->{'display-name'} as $display) {
                        $normalized = self::normalized((string)$display);
                        if ($normalized !== '') $alias->execute([self::id('name',$normalized),$key]);
                    }
                    continue;
                }
                $starts = self::timestamp((string)$item['start']);
                $ends = self::timestamp((string)$item['stop']);
                if ($starts === null) continue;
                if ($ends !== null && $ends <= $starts) $ends = null;
                $title = self::text((string)$item->title,240);
                if ($title === '') continue;
                $program->execute([$key,$starts,$ends,$title,self::text((string)$item->desc,5000),self::text((string)$item->category,160)]);
                $programs++;
            }
            foreach (libxml_get_errors() as $problem) {
                if ($problem->level >= LIBXML_ERR_ERROR) throw new FileManagerException('O XMLTV contém marcação inválida.',400);
            }
            if (!$valid || !$programs) throw new FileManagerException('O XMLTV não contém programas válidos.',400);
            $this->db->commit();
            return compact('channels','programs');
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function schedule(string $tvgId,string $name,int $now): array
    {
        if ($tvgId !== '') {
            $key = self::id('channel',$tvgId);
            $found = $this->db->prepare('SELECT 1 FROM video_tv_guide WHERE channel_id=? LIMIT 1');
            $found->execute([$key]);
            $exists = $found->fetchColumn() !== false;
            if ($exists) return $this->programs($key,$now);
        }
        $normalized = self::normalized($name);
        $matches = $this->db->prepare('SELECT channel_id FROM video_tv_guide_alias WHERE alias_id=? LIMIT 2');
        $matches->execute([self::id('name',$normalized)]);
        $keys = $matches->fetchAll(PDO::FETCH_COLUMN);
        return count($keys) === 1 ? $this->programs($keys[0],$now) : ['current'=>null,'next'=>null];
    }

    private function programs(string $key,int $now): array
    {
        $current = $this->db->prepare('SELECT starts,ends,title,description,category FROM video_tv_guide
            WHERE channel_id=? AND starts<=? AND (ends>? OR (ends IS NULL AND starts>?)) ORDER BY starts DESC LIMIT 1');
        $current->execute([$key,$now,$now,$now-21600]);
        $next = $this->db->prepare('SELECT starts,ends,title,description,category FROM video_tv_guide
            WHERE channel_id=? AND starts>? ORDER BY starts LIMIT 1');
        $next->execute([$key,$now]);
        return ['current'=>$current->fetch(PDO::FETCH_ASSOC) ?: null,'next'=>$next->fetch(PDO::FETCH_ASSOC) ?: null];
    }
}
