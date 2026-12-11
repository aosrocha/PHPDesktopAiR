<?php
declare(strict_types=1);

final class AccessRules
{
    private static ?WeakMap $initialized = null;

    public function __construct(private PDO $db)
    {
        self::$initialized ??= new WeakMap();
        if (isset(self::$initialized[$db])) return;
        $collation = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' CHARACTER SET ascii COLLATE ascii_bin' : '';
        $db->exec("CREATE TABLE IF NOT EXISTS access_rules (
            subject_type VARCHAR(8) NOT NULL, subject_id BIGINT NOT NULL,
            resource_type VARCHAR(8) NOT NULL, resource_id VARCHAR(128){$collation} NOT NULL,
            decision VARCHAR(8) NOT NULL,
            PRIMARY KEY (subject_type,subject_id,resource_type,resource_id)
        )");
        self::$initialized[$db] = true;
    }

    public function configured(string $subject, int $id): array
    {
        $st=$this->db->prepare('SELECT resource_type,resource_id,decision FROM access_rules WHERE subject_type=? AND subject_id=?');
        $st->execute([$subject,$id]);
        $rules=['app'=>[],'location'=>[]];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rules[$row['resource_type']][$row['resource_id']]=$row['decision'];
        }
        if ($subject==='group') {
            $st=$this->db->prepare('SELECT location_id FROM access_group_locations WHERE group_id=?');
            $st->execute([$id]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $location) $rules['location'][$location] ??= 'allow';
        }
        return $rules;
    }

    public function effective(int $user, string $kind): array
    {
        $st=$this->db->prepare("SELECT resource_id, MAX(CASE WHEN decision='deny' THEN 2 ELSE 1 END) AS priority
            FROM access_rules WHERE resource_type=? AND (
                (subject_type='user' AND subject_id=?) OR (subject_type='group' AND
                    subject_id IN (SELECT group_id FROM access_group_users WHERE user_id=?))
            ) GROUP BY resource_id");
        $st->execute([$kind,$user,$user]);
        return array_map(static fn($priority)=> (int)$priority===2 ? 'deny' : 'allow',$st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    public function libraryRoots(string $application, ?int $user): array
    {
        $filter=" WHERE app.subject_type='group' AND app.resource_type='app' AND app.resource_id=?
            AND app.decision='allow'";
        if ($user !== null) $filter.=' AND app.subject_id IN (SELECT group_id FROM access_group_users WHERE user_id=?)';
        $st=$this->db->prepare("SELECT loc.resource_id FROM access_rules app
            JOIN access_rules loc ON loc.subject_type='group' AND loc.subject_id=app.subject_id
                AND loc.resource_type='location' AND loc.decision='allow'".$filter."
            UNION
            SELECT loc.location_id FROM access_rules app
            JOIN access_group_locations loc ON loc.group_id=app.subject_id".$filter);
        $st->execute($user===null ? [$application,$application] : [$application,$user,$application,$user]);
        return array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN),true);
    }

    public function save(string $subject,int $id,array $data,array $locations): void
    {
        $known=['app'=>array_keys(DesktopSettings::APPS),'location'=>$locations];
        foreach ($known as $type=>$keys) {
            if (!is_array($data[$type] ?? null)) throw new FileManagerException('Envie as permissões de aplicativos e locais.',400);
            foreach ($data[$type] as $key=>$value) {
                if (!in_array((string)$key,$keys,true) || !in_array($value,['allow','deny'],true)) {
                    throw new FileManagerException('Permissão inválida.',400);
                }
            }
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM access_rules WHERE subject_type=? AND subject_id=?')->execute([$subject,$id]);
            if ($subject==='group') {
                $this->db->prepare('DELETE FROM access_group_locations WHERE group_id=?')->execute([$id]);
            } else {
                $this->db->prepare("DELETE FROM desktop_settings WHERE user_id=? AND setting='blocked'")->execute([$id]);
            }
            $st=$this->db->prepare('INSERT INTO access_rules (subject_type,subject_id,resource_type,resource_id,decision) VALUES (?,?,?,?,?)');
            foreach ($known as $type=>$unused) {
                foreach ($data[$type] as $key=>$value) $st->execute([$subject,$id,$type,$key,$value]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }
}
