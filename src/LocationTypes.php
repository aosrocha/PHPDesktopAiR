<?php
declare(strict_types=1);

require_once __DIR__ . '/DesktopSettings.php';

final class LocationTypes
{
    public const APPS = DesktopSettings::APPS + [
        'music'=>'Música (futuro)', 'videos'=>'Vídeos (futuro)', 'series'=>'Séries (futuro)', 'games'=>'Jogos e emulador (futuro)',
    ];
    public const ICONS = ['folder','documents','photos','music','videos','projects','work','archive','movies','series','karaoke','games'];

    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS location_types (
            id CHAR(32) PRIMARY KEY, name VARCHAR(120) NOT NULL, icon VARCHAR(32) NOT NULL, rules TEXT NOT NULL
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS location_type_bindings (
            location_id VARCHAR(128) PRIMARY KEY, type_id CHAR(32) NOT NULL
        )');
    }

    private static function decode(array $row): array
    {
        return ['id'=>$row['id'],'name'=>$row['name'],'icon'=>$row['icon']] +
            json_decode($row['rules'],true,512,JSON_THROW_ON_ERROR);
    }

    public function list(): array
    {
        return array_map(self::decode(...),$this->db->query('SELECT * FROM location_types ORDER BY name,id')->fetchAll(PDO::FETCH_ASSOC));
    }

    public function bindings(): array
    {
        $rows=$this->db->query('SELECT b.location_id,t.* FROM location_type_bindings b JOIN location_types t ON t.id=b.type_id');
        $result=[];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) $result[$row['location_id']]=self::decode($row);
        return $result;
    }

    public function save(array $data): void
    {
        $id=$data['id'] ?? '';
        $name=trim(is_string($data['name'] ?? null) ? $data['name'] : '');
        $icon=$data['icon'] ?? '';
        $apps=$data['apps'] ?? null;
        $input=$data['extensions'] ?? null;
        if ($name==='' || strlen($name)>120 || !in_array($icon,self::ICONS,true) ||
            !is_array($apps) || !array_is_list($apps) || count($apps)>count(self::APPS) ||
            !is_string($input) || strlen($input)>1600) {
            throw new FileManagerException('Confira o nome, ícone, aplicativos e extensões do tipo.',400);
        }
        foreach ($apps as $app) {
            if (!is_string($app) || !isset(self::APPS[$app])) throw new FileManagerException('Aplicativo desconhecido.',400);
        }
        $extensions=[];
        foreach (explode(',',$input) as $value) {
            $ext=strtolower(trim($value));
            if (str_starts_with($ext,'.')) $ext=substr($ext,1);
            if ($ext==='' && trim($value)==='') continue;
            if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,15}$/D',$ext)) {
                throw new FileManagerException('Use extensões simples separadas por vírgulas, por exemplo mp3, flac, ogg.',400);
            }
            $extensions[$ext]=true;
        }
        $rules=json_encode(['apps'=>array_values(array_unique($apps)),'extensions'=>array_map('strval',array_keys($extensions))],JSON_THROW_ON_ERROR);
        if ($id==='') {
            $this->db->prepare('INSERT INTO location_types (id,name,icon,rules) VALUES (?,?,?,?)')
                ->execute([bin2hex(random_bytes(16)),$name,$icon,$rules]);
        } else {
            $this->requireType($id);
            $this->db->prepare('UPDATE location_types SET name=?,icon=?,rules=? WHERE id=?')->execute([$name,$icon,$rules,$id]);
        }
    }

    private function requireType(mixed $id): void
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)) {
            throw new FileManagerException('Tipo de local inválido.',400);
        }
        $query=$this->db->prepare('SELECT id FROM location_types WHERE id=?');
        $query->execute([$id]);
        if ($query->fetchColumn()===false) throw new FileManagerException('Tipo de local não encontrado.',404);
    }

    public function bind(string $location, mixed $type): void
    {
        if ($type===null) {
            $this->db->prepare('DELETE FROM location_type_bindings WHERE location_id=?')->execute([$location]);
        } else {
            $this->requireType($type);
            $this->db->prepare('REPLACE INTO location_type_bindings (location_id,type_id) VALUES (?,?)')->execute([$location,$type]);
        }
    }

    public function remove(mixed $id): void
    {
        $this->requireType($id);
        $query=$this->db->prepare('SELECT location_id FROM location_type_bindings WHERE type_id=? LIMIT 1');
        $query->execute([$id]);
        if ($query->fetchColumn()!==false) throw new FileManagerException('Desvincule o tipo de todos os locais antes de excluir.',409);
        $this->db->prepare('DELETE FROM location_types WHERE id=?')->execute([$id]);
    }
}
