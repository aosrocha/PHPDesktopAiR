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

    public static function youtubeForFolder(PDO $db,string $folder): array
    {
        if ($folder==='' || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql') return [];
        try {
            $query=$db->prepare("SELECT a.filename,y.video_id AS videoId,t.artist,t.title
                FROM music_youtube_assets y JOIN music_assets a ON a.id=y.asset_id
                JOIN music_tracks t ON t.id=a.track_id WHERE a.app='karaoke' AND BINARY a.folder=BINARY ?");
            $query->execute([$folder]);
            return $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') return [];
            throw $error;
        }
    }

    public static function removeKaraoke(PDO $db,FileManager $files,int $user,string $folder,string $name,bool $youtube): void
    {
        $directory=$files->transferPath($folder,$user,true);
        $original=null;
        $staged=null;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if ($youtube && !$mysql) throw new FileManagerException('Faixa do YouTube indisponível.',404);
        if (!$youtube) {
            $virtual=KaraokeLibrary::media($files,$user,['songs'=>$folder],'songs',$name);
            $original=$files->transferPath($virtual,$user,true);
        } elseif (!preg_match('/^[0-9]{6}-.+\.youtube$/D',$name)) {
            throw new FileManagerException('Selecione uma faixa válida do YouTube.',400);
        }
        if ($mysql) $db->beginTransaction();
        try {
            if ($mysql) {
                try {
                    $query=$db->prepare("SELECT id FROM music_assets WHERE app='karaoke' AND BINARY folder=BINARY ?
                        AND BINARY filename=BINARY ? AND ".($youtube ? "extension='youtube'" : "extension<>'youtube'")." FOR UPDATE");
                    $query->execute([$folder,$name]);
                    $id=$query->fetchColumn();
                } catch (PDOException $error) {
                    if ($error->getCode()!=='42S02') throw $error;
                    $id=false;
                }
                if ($youtube) {
                    if ($id===false) throw new FileManagerException('Faixa do YouTube indisponível.',404);
                    $link=$db->prepare('DELETE FROM music_youtube_assets WHERE asset_id=?');
                    $link->execute([$id]);
                    if (!$link->rowCount()) throw new FileManagerException('Faixa do YouTube indisponível.',404);
                }
                if ($id!==false) $db->prepare('DELETE FROM music_assets WHERE id=?')->execute([$id]);
            }
            if ($original!==null) {
                $temp=rtrim($directory,'/\\').DIRECTORY_SEPARATOR.'.pfm-delete-'.bin2hex(random_bytes(16));
                if (!@rename($original,$temp)) throw new FileManagerException('Não foi possível excluir o arquivo local.',500);
                $staged=$temp;
            }
            if ($mysql) $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            if ($staged!==null && !@rename($staged,$original)) error_log('PHPFileMan: falha ao restaurar arquivo de uma exclusão interrompida.');
            throw $error;
        }
        if ($staged!==null && !@unlink($staged)) error_log('PHPFileMan: falha ao limpar arquivo de exclusão temporária.');
    }

    public static function replaceLocal(PDO $db,FileManager $files,int $user,string $folder,mixed $source,array $file): array
    {
        if (!is_string($source) || !preg_match('/^[0-9]{6}-.+\.[a-z0-9]+$/iD',$source)) {
            throw new FileManagerException('Selecione um arquivo local do Karaokê.',400);
        }
        $extension=KaraokeLibrary::validateImport($file);
        $virtual=KaraokeLibrary::media($files,$user,['songs'=>$folder],'songs',$source);
        $original=$files->transferPath($virtual,$user,true);
        $directory=dirname($original);
        $oldSize=filesize($original);
        if ($oldSize===false) throw new FileManagerException('Não foi possível medir o arquivo atual.',500);
        $file['name']=pathinfo($source,PATHINFO_FILENAME).'.'.$extension;
        $temp=$directory.DIRECTORY_SEPARATOR.'.pfm-replace-'.bin2hex(random_bytes(16));
        $staged=false;
        $target=null;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if ($mysql) $db->beginTransaction();
        try {
            if ($mysql) {
                try {
                    $update=$db->prepare("UPDATE music_assets SET filename=?,extension=?
                        WHERE app='karaoke' AND BINARY folder=BINARY ? AND BINARY filename=BINARY ? AND extension<>'youtube'");
                    $update->execute([$file['name'],$extension,$folder,$source]);
                } catch (PDOException $error) {
                    if ($error->getCode()!=='42S02') throw $error;
                }
            }
            if (!@rename($original,$temp)) throw new FileManagerException('Não foi possível liberar o arquivo atual para substituição.',409);
            $staged=true;
            $upload=$files->upload($folder,$file,$user,false,$oldSize);
            $target=$directory.DIRECTORY_SEPARATOR.$upload['name'];
            if ($mysql) $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            if ($target!==null) @unlink($target);
            if ($staged && !@rename($temp,$original)) error_log('PHPFileMan: falha ao restaurar arquivo após substituição.');
            throw $error;
        }
        if (!@unlink($temp)) error_log('PHPFileMan: falha ao limpar cópia temporária da faixa substituída.');
        return ['name'=>$upload['name']];
    }

    public function replaceYoutube(FileManager $files,int $user,string $folder,mixed $source,array $file): array
    {
        if (!is_string($source) || !preg_match('/^[0-9]{6}-.+\.youtube$/D',$source)) {
            throw new FileManagerException('Selecione uma faixa do YouTube.',400);
        }
        $extension=KaraokeLibrary::validateImport($file);
        $directory=$files->transferPath($folder,$user,true);
        $this->db->beginTransaction();
        $target=null;
        try {
            $query=$this->db->prepare("SELECT a.id FROM music_assets a JOIN music_youtube_assets y ON y.asset_id=a.id
                WHERE a.app='karaoke' AND BINARY a.folder=BINARY ? AND BINARY a.filename=BINARY ? FOR UPDATE");
            $query->execute([$folder,$source]);
            $id=$query->fetchColumn();
            if ($id===false) throw new FileManagerException('A faixa do YouTube já foi substituída ou está indisponível.',404);
            $file['name']=substr($source,0,-strlen('.youtube')).'.'.$extension;
            $upload=$files->upload($folder,$file,$user,false);
            $target=rtrim($directory,'/\\').DIRECTORY_SEPARATOR.$upload['name'];
            $this->db->prepare('UPDATE music_assets SET filename=?,extension=? WHERE id=?')->execute([$upload['name'],$extension,$id]);
            $this->db->prepare('DELETE FROM music_youtube_assets WHERE asset_id=?')->execute([$id]);
            $this->db->commit();
            return ['name'=>$upload['name']];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($target!==null && is_file($target) && !unlink($target)) {
                error_log('PHPFileMan: não foi possível remover o arquivo após falha na substituição da faixa.');
            }
            throw $error;
        }
    }

    public function importYoutube(FileManager $files,int $user,string $folder,mixed $entries): array
    {
        if (!is_array($entries) || !array_is_list($entries) || !$entries || count($entries)>150) {
            throw new FileManagerException('Selecione de 1 a 150 vídeos para importar.',400);
        }
        $files->transferPath($folder,$user,true);
        $rows=[];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !KaraokeYoutube::isVideoId($entry['id'] ?? null)) {
                throw new FileManagerException('A seleção contém um código de vídeo inválido.',400);
            }
            $rows[]=[$entry['id'],self::fields($entry)];
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS music_youtube_assets (
            asset_id BIGINT UNSIGNED PRIMARY KEY, video_id CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            FOREIGN KEY (asset_id) REFERENCES music_assets(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->beginTransaction();
        try {
            foreach ($rows as [$video,$metadata]) {
                [$id,$track,$code,$name]=$this->reserve($metadata,$folder,$user,'youtube');
                $this->db->prepare('INSERT INTO music_youtube_assets (asset_id,video_id) VALUES (?,?)')->execute([$id,$video]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return ['count'=>count($rows)];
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

    private static function capitalizeWords(string $value): string
    {
        return preg_replace_callback('/(\p{L})([\p{L}\p{M}]*)/u',static function (array $word): string {
            if (function_exists('mb_strtoupper') && function_exists('mb_strtolower')) {
                return mb_strtoupper($word[1],'UTF-8').mb_strtolower($word[2],'UTF-8');
            }
            // Latin-1 includes the accented letters used in Portuguese.
            $lower=preg_split('//u','àáâãäåæçèéêëìíîïðñòóôõöøùúûüýþÿ',-1,PREG_SPLIT_NO_EMPTY);
            $upper=preg_split('//u','ÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖØÙÚÛÜÝÞŸ',-1,PREG_SPLIT_NO_EMPTY);
            return strtr(strtoupper($word[1]),array_combine($lower,$upper)).
                strtr(strtolower($word[2]),array_combine($upper,$lower));
        },$value) ?? $value;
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
            if ($key==='artist' || $key==='title') $value=self::capitalizeWords($value);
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

    private function reserve(array $metadata,string $folder,int $user,string $extension): array
    {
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
        $name = $code.'-'.self::filenamePart($metadata['artist'],'Artista').'-'.
            self::filenamePart($metadata['title'],'Faixa').'.'.$extension;
        $this->db->prepare('UPDATE music_assets SET filename=? WHERE id=?')->execute([$name,$id]);
        return [$id,$track,$code,$name];
    }

    public function importKaraoke(FileManager $files, int $user, string $folder, array $data, array $file): array
    {
        $extension = KaraokeLibrary::validateImport($file);
        return $this->storeLocal($files,$user,$folder,self::fields($data),$file,$extension);
    }

    public function importDownloadedYoutube(FileManager $files,int $user,string $folder,array $metadata,string $path): array
    {
        if (!is_file($path) || (new finfo(FILEINFO_MIME_TYPE))->file($path)!=='video/mp4') {
            throw new FileManagerException('O download não forneceu um vídeo MP4 válido.',415);
        }
        return $this->storeLocal($files,$user,$folder,$metadata,['tmp_name'=>$path],'mp4');
    }

    private function storeLocal(FileManager $files,int $user,string $folder,array $metadata,array $file,string $extension): array
    {
        $directory = $files->transferPath($folder,$user,true);
        $this->db->beginTransaction();
        $target = null;
        try {
            [$id,$track,$code,$file['name']]=$this->reserve($metadata,$folder,$user,$extension);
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
