<?php
declare(strict_types=1);

final class MusicCatalog
{
    public function __construct(private PDO $db)
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new FileManagerException('A importação de músicas exige o banco MySQL configurado.',503);
        }
        $db->exec("CREATE TABLE IF NOT EXISTS music_tracks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            artist VARCHAR(180) NOT NULL, title VARCHAR(180) NOT NULL, album VARCHAR(180) NOT NULL,
            release_year SMALLINT UNSIGNED NULL, genre VARCHAR(100) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX music_artist_title (artist,title)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS music_assets (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, track_id BIGINT UNSIGNED NOT NULL,
            app VARCHAR(32) NOT NULL, filename VARCHAR(255) NOT NULL, folder TEXT NOT NULL,
            extension VARCHAR(12) NOT NULL, uploaded_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX music_app_track (app,track_id),
            FOREIGN KEY (track_id) REFERENCES music_tracks(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function tracksForFolder(PDO $db, string $app, string $folder, array $filenames): array
    {
        if (!$filenames || $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return [];
        try {
            $query = $db->prepare('SELECT a.filename,a.id AS asset_id,t.id,t.artist,t.title,t.album,t.genre,t.release_year AS year
                FROM music_assets a JOIN music_tracks t ON t.id=a.track_id
                WHERE a.app=? AND BINARY a.folder=BINARY ?');
            $query->execute([$app,$folder]);
            $allowed = array_fill_keys($filenames,true);
            $tracks = [];
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                $name = $row['filename'];
                if (isset($allowed[$name])) {
                    $assetId = (string)$row['asset_id'];
                    $row['code'] = preg_match('/^[1-9]\d{0,5}$/D',$assetId) ? str_pad($assetId,6,'0',STR_PAD_LEFT) : null;
                    $tracks[$name] = $row;
                }
            }
            return $tracks;
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') return [];
            throw $error;
        }
    }

    public static function fields(array $input): array
    {
        $result = [];
        foreach (['artist'=>180,'title'=>180,'album'=>180,'genre'=>100] as $key=>$limit) {
            $value = $input[$key] ?? '';
            if (!is_string($value) || !preg_match('//u',$value)) {
                throw new FileManagerException('Informe dados válidos para a música.',400);
            }
            $value = trim($value);
            if (strlen($value)>$limit || preg_match('/[\x00-\x1f\x7f]/',$value)) {
                throw new FileManagerException('Os dados da música são longos ou contêm caracteres inválidos.',400);
            }
            $result[$key] = $value;
        }
        if ($result['artist']==='' || $result['title']==='') {
            throw new FileManagerException('Informe o artista e o nome da música.',400);
        }
        $year = $input['year'] ?? '';
        if ($year !== '' && (!is_string($year) || !preg_match('/^\d{4}$/D',$year) || (int)$year<1000)) {
            throw new FileManagerException('Informe o ano com quatro dígitos.',400);
        }
        $result['year']=$year==='' ? null : (int)$year;
        return $result;
    }

    private static function filenamePart(string $value, string $fallback): string
    {
        $value = preg_replace('~[<>:"/\\\\|?*]+~u','-',$value);
        $value = trim($value," .-");
        $value = substr($value,0,88);
        while (!preg_match('//u',$value)) $value=substr($value,0,-1);
        return trim($value," .-") ?: $fallback;
    }

    public function importKaraoke(FileManager $files, int $user, string $folder, array $data, array $file): array
    {
        $metadata = self::fields($data);
        $directory = $files->transferPath($folder,$user,true);
        $extension = KaraokeLibrary::validateImport($file);
        $this->db->beginTransaction();
        $target = null;
        try {
            $this->db->prepare('INSERT INTO music_tracks (artist,title,album,genre,release_year) VALUES (?,?,?,?,?)')
                ->execute([$metadata['artist'],$metadata['title'],$metadata['album'],$metadata['genre'],$metadata['year']]);
            $track = $this->db->lastInsertId();
            $this->db->prepare('INSERT INTO music_assets (track_id,app,filename,folder,extension,uploaded_by) VALUES (?,?,?,?,?,?)')
                ->execute([$track,'karaoke','',$folder,$extension,$user]);
            $id = $this->db->lastInsertId();
            if (!preg_match('/^[1-9]\d{0,5}$/D',$id)) {
                throw new FileManagerException('O catálogo atingiu o limite de códigos de seis algarismos.',409);
            }
            $code = str_pad($id,6,'0',STR_PAD_LEFT);
            $file['name'] = $code.'-'.self::filenamePart($metadata['artist'],'Artista').'-'.
                self::filenamePart($metadata['title'],'Faixa').'.'.$extension;
            $this->db->prepare('UPDATE music_assets SET filename=? WHERE id=?')->execute([$file['name'],$id]);
            $upload = $files->upload($folder,$file,$user,false);
            $target = rtrim($directory,'/\\').DIRECTORY_SEPARATOR.$upload['name'];
            $this->db->commit();
            return ['id'=>$id,'code'=>$code,'trackId'=>$track,'name'=>$upload['name']];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($target !== null && is_file($target) && !unlink($target)) {
                error_log('PHPFileMan: não foi possível remover o arquivo de uma importação musical interrompida.');
            }
            throw $error;
        }
    }
}
