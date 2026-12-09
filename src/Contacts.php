<?php
declare(strict_types=1);

require_once __DIR__.'/ContactVCard.php';

final class Contacts
{
    public function __construct(private PDO $db, private int $owner)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS contacts (
            owner_id BIGINT NOT NULL, id CHAR(32) NOT NULL, name VARCHAR(160) NOT NULL,
            email VARCHAR(254) NOT NULL, email_key VARCHAR(254) NOT NULL, phone VARCHAR(72) NOT NULL,
            company VARCHAR(160) NOT NULL, PRIMARY KEY(owner_id,id), UNIQUE(owner_id,email_key)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS calendar_shares (
            owner_id BIGINT NOT NULL, recipient_id BIGINT NOT NULL, PRIMARY KEY(owner_id,recipient_id)
        )');
    }

    private static function text(mixed $value,int $max): string
    {
        if (!is_string($value) || strlen($value)>$max || preg_match('/[\x00-\x1f\x7f]/',$value)) {
            throw new FileManagerException('Confira o tamanho e os campos do contato.',400);
        }
        return trim($value);
    }

    private static function record(array $data): array
    {
        $email=MailFormat::email($data['email'] ?? '');
        $name=self::text($data['name'] ?? '',160);
        $phone=self::text($data['phone'] ?? '',72);
        $company=self::text($data['company'] ?? '',160);
        return ['name'=>$name==='' ? $email : $name,'email'=>$email,'key'=>strtolower($email),'phone'=>$phone,'company'=>$company];
    }

    public function listing(): array
    {
        $q=$this->db->prepare('SELECT id,name,email,phone,company FROM contacts WHERE owner_id=? ORDER BY name,email');
        $q->execute([$this->owner]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function put(array $record,string $id): void
    {
        if ($id==='') {
            $q=$this->db->prepare('INSERT INTO contacts(owner_id,id,name,email,email_key,phone,company) VALUES(?,?,?,?,?,?,?)');
            $q->execute([$this->owner,bin2hex(random_bytes(16)),...array_values($record)]);
        } else {
            $q=$this->db->prepare('UPDATE contacts SET name=?,email=?,email_key=?,phone=?,company=? WHERE owner_id=? AND id=?');
            $q->execute([...array_values($record),$this->owner,$id]);
        }
    }

    private function import(array $contacts): array
    {
        $q=$this->db->prepare('SELECT email_key FROM contacts WHERE owner_id=?');
        $q->execute([$this->owner]);
        $known=array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
        $imported=$skipped=0;
        $this->db->beginTransaction();
        try {
            foreach ($contacts as $data) {
                try {
                    $record=self::record($data);
                } catch (FileManagerException) { $skipped++; continue; }
                if (isset($known[$record['key']])) { $skipped++; continue; }
                $this->put($record,'');
                $known[$record['key']]=true;
                $imported++;
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return compact('imported','skipped');
    }

    private static function csv(string $value): array
    {
        if (strlen($value)>500000) throw new FileManagerException('O CSV ultrapassa 500 KB.',400);
        $value=preg_replace('/^\xEF\xBB\xBF/','',$value);
        if (!preg_match('//u',$value) && function_exists('iconv')) $value=@iconv('Windows-1252','UTF-8',$value) ?: $value;
        if (!preg_match('//u',$value)) throw new FileManagerException('Salve o CSV em UTF-8.',400);
        $stream=fopen('php://temp','w+b');
        try {
            fwrite($stream,$value);
            rewind($stream);
            $line=fgets($stream) ?: '';
            rewind($stream);
            $delimiter=count(str_getcsv($line,';','"',''))>count(str_getcsv($line,',','"','')) ? ';' : ',';
            $names=['name'=>'name','nome'=>'name','email'=>'email','e-mail'=>'email','mail'=>'email',
                'telefone'=>'phone','phone'=>'phone','celular'=>'phone','empresa'=>'company','company'=>'company'];
            $columns=array_map(static fn($column):string=>$names[strtolower(trim((string)$column))] ?? '',
                fgetcsv($stream,0,$delimiter,'"','') ?: []);
            if (!in_array('email',$columns,true)) throw new FileManagerException('O CSV precisa de uma coluna email.',400);
            $rows=[];
            while (($items=fgetcsv($stream,0,$delimiter,'"',''))!==false) {
                if ($items===[null]) continue;
                if (count($rows)>=1000) throw new FileManagerException('Importe até 1.000 contatos por arquivo.',400);
                $row=[];
                foreach ($columns as $i=>$name) {
                    if ($name!=='') $row[$name]=(string)($items[$i] ?? '');
                }
                $rows[]=$row;
            }
            return $rows;
        } finally { fclose($stream); }
    }

    private static function ldapProfiles(): array
    {
        $path=__DIR__.'/../config/contacts.local.php';
        return is_file($path) ? (array)require $path : [];
    }

    private static function ldap(string $name): array
    {
        $profile=self::ldapProfiles()[$name] ?? null;
        if (!is_array($profile) || !preg_match('~^ldaps://[a-z0-9.-]+(?::\d{1,5})?$~iD',$profile['uri'] ?? '')) {
            throw new FileManagerException('Selecione um diretório LDAPS configurado pelo administrador.',400);
        }
        if (!function_exists('ldap_connect')) throw new FileManagerException('Habilite a extensão LDAP do PHP.',503);
        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
        $ldap=ldap_connect($profile['uri']);
        if ($ldap===false) throw new FileManagerException('Não foi possível iniciar a conexão LDAP.',502);
        try {
            ldap_set_option($ldap,LDAP_OPT_PROTOCOL_VERSION,3);
            ldap_set_option($ldap,LDAP_OPT_NETWORK_TIMEOUT,5);
            ldap_set_option($ldap,LDAP_OPT_REFERRALS,0);
            if (!@ldap_bind($ldap,$profile['bind_dn'] ?? '',$profile['password'] ?? '')) {
                throw new FileManagerException('O diretório LDAP recusou a conexão.',502);
            }
            $result=@ldap_search($ldap,$profile['base_dn'] ?? '',$profile['filter'] ?? '(mail=*)',
                ['cn','displayName','mail','telephoneNumber','company'],0,1000,10);
            if ($result===false) throw new FileManagerException('Não foi possível consultar o diretório LDAP.',502);
            $entries=ldap_get_entries($ldap,$result);
            $rows=[];
            for ($i=0;$i<($entries['count'] ?? 0);$i++) {
                $entry=$entries[$i];
                $rows[]=['name'=>$entry['displayname'][0] ?? $entry['cn'][0] ?? '',
                    'email'=>$entry['mail'][0] ?? '', 'phone'=>$entry['telephonenumber'][0] ?? '',
                    'company'=>$entry['company'][0] ?? ''];
            }
            return $rows;
        } finally { ldap_unbind($ldap); }
    }

    private function recipient(string $contact): array
    {
        $q=$this->db->prepare('SELECT u.id,u.username FROM contacts c JOIN user_profiles p ON LOWER(p.email)=c.email_key
            JOIN users u ON u.id=p.user_id LEFT JOIN user_status s ON s.user_id=u.id
            WHERE c.owner_id=? AND c.id=? AND u.id<>? AND s.deleted_at IS NULL');
        $q->execute([$this->owner,$contact,$this->owner]);
        $users=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($users)!==1) throw new FileManagerException('O contato precisa corresponder a um único usuário ativo do PHPFileMan.',400);
        return $users[0];
    }

    public function incoming(): array
    {
        $q=$this->db->prepare('SELECT u.id,u.username FROM calendar_shares c JOIN users u ON c.owner_id=u.id
            LEFT JOIN user_status s ON s.user_id=u.id WHERE c.recipient_id=? AND s.deleted_at IS NULL');
        $q->execute([$this->owner]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function dispatch(string $op,array $data,bool $read): array
    {
        $id=(string)($data['id'] ?? '');
        if ($read) {
            if ($op==='recipient') return ['recipient'=>$this->recipient($id)];
            if ($op==='shares') {
                $q=$this->db->prepare('SELECT u.id,u.username FROM calendar_shares c JOIN users u ON u.id=c.recipient_id WHERE c.owner_id=?');
                $q->execute([$this->owner]);
                return ['shares'=>$q->fetchAll(PDO::FETCH_ASSOC)];
            }
            return ['contacts'=>$this->listing(),'ldap'=>array_keys(self::ldapProfiles())];
        }
        switch ($op) {
            case 'save':
                try { $this->put(self::record($data),$id); }
                catch (PDOException $e) {
                    if ($e->getCode()==='23000') throw new FileManagerException('Já existe um contato com este e-mail.',409);
                    throw $e;
                }
                break;
            case 'delete':
                $this->db->prepare('DELETE FROM contacts WHERE owner_id=? AND id=?')->execute([$this->owner,$id]);
                break;
            case 'importCsv': return $this->import(self::csv((string)($data['csv'] ?? '')));
            case 'importVcf': return $this->import(ContactVCard::parse((string)($data['vcf'] ?? '')));
            case 'importLdap': return $this->import(self::ldap((string)($data['profile'] ?? '')));
            case 'share':
                $recipient=$this->recipient($id);
                if ($recipient['username']!==($data['username'] ?? '')) throw new FileManagerException('Confirme o usuário encontrado.',409);
                $this->db->prepare('REPLACE INTO calendar_shares(owner_id,recipient_id) VALUES(?,?)')
                    ->execute([$this->owner,$recipient['id']]);
                break;
            case 'unshare':
                $this->db->prepare('DELETE FROM calendar_shares WHERE owner_id=? AND recipient_id=?')
                    ->execute([$this->owner,(int)($data['recipient'] ?? 0)]);
                break;
            default: throw new FileManagerException('Operação de contatos inválida.',400);
        }
        return [];
    }
}
