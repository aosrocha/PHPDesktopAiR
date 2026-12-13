<?php
declare(strict_types=1);

require_once __DIR__.'/ContactVCard.php';

final class Contacts
{
    public function __construct(private PDO $db, private int $owner)
    {
        self::initialize($db);
    }

    public static function initialize(PDO $db): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS contacts (
            owner_id BIGINT NOT NULL, id CHAR(32) NOT NULL, name VARCHAR(160) NOT NULL,
            email VARCHAR(254) NOT NULL, email_key VARCHAR(254) NOT NULL, phone VARCHAR(72) NOT NULL,
            company VARCHAR(160) NOT NULL, PRIMARY KEY(owner_id,id), UNIQUE(owner_id,email_key)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS contact_details (
            owner_id BIGINT NOT NULL, id CHAR(32) NOT NULL, details TEXT NOT NULL,
            photo MEDIUMTEXT NOT NULL, PRIMARY KEY(owner_id,id),
            FOREIGN KEY(owner_id,id) REFERENCES contacts(owner_id,id) ON DELETE CASCADE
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

    private static function record(array $data, bool $import = false): array
    {
        $emails = self::channels($data['emails'] ?? [['value'=>$data['email'] ?? '']], 3, true);
        $phones = self::channels($data['phones'] ?? [['value'=>$data['phone'] ?? '']], 30, false);
        $email = $emails[0]['value'] ?? '';
        $phone = $phones[0]['value'] ?? '';
        $name = self::text($data['name'] ?? '',160);
        $company = self::text($data['company'] ?? '',160);
        $nickname = self::text($data['nickname'] ?? '',160);
        if ($name === '' && $nickname === '' && $email === '' && $phone === '' && $company === '') {
            throw new FileManagerException('Informe nome, apelido, e-mail, telefone ou empresa.',400);
        }
        $addresses = [];
        foreach (['HOME','WORK'] as $type) {
            foreach (['box','street','extra','neighborhood','city','state','postal','country'] as $field) {
                $addresses[$type][$field] = self::text($data['addresses'][$type][$field] ?? '',240);
            }
        }
        $birthday = self::text($data['birthday'] ?? '',10);
        if ($birthday !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $birthday, $date)
            || !checkdate((int)$date[2], (int)$date[3], (int)$date[1]))) {
            throw new FileManagerException('Informe uma data de nascimento válida.',400);
        }
        $note = $data['note'] ?? '';
        if (!is_string($note) || strlen($note)>8000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $note)) {
            throw new FileManagerException('A observação deve ter até 8.000 bytes.',400);
        }
        $revision = gmdate('Y-m-d\TH:i:s\Z');
        if ($import && !empty($data['revision']) && preg_match('/^\d{4}-?\d{2}-?\d{2}T\d{2}:?\d{2}:?\d{2}(?:Z|[+-]\d{2}:?\d{2})?$/iD',$data['revision'])) {
            $timestamp = strtotime($data['revision'].(preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/iD',$data['revision']) ? '' : 'Z'), 0);
            if ($timestamp !== false) {
                $revision = gmdate('Y-m-d\TH:i:s\Z', $timestamp);
            }
        }
        $url = self::url($data['url'] ?? '');
        $title = self::text($data['title'] ?? '',160);
        $photo = self::photo($data['photo'] ?? '');
        $details = compact('nickname','emails','phones','addresses','birthday','note','revision','url','title');
        $name = $name ?: ($nickname ?: ($email ?: ($phone ?: $company)));
        return compact('name','email','phone','company','details','photo');
    }

    private static function channels(mixed $items, int $limit, bool $email): array
    {
        if (!is_array($items) || count($items) > $limit) {
            throw new FileManagerException("Informe até $limit valores por tipo de contato.",400);
        }
        $result = [];
        foreach ($items as $item) {
            $value = self::text($item['value'] ?? '',$email ? 254 : 72);
            if ($value === '') continue;
            if ($email) $value = MailFormat::email($value);
            $key = strtolower($value);
            $result[$key] ??= ['value'=>$value,'type'=>self::text($item['type'] ?? '',48)];
        }
        return array_values($result);
    }

    private static function url(mixed $value): string
    {
        $value = self::text($value,2048);
        if ($value !== '' && (!preg_match('~^https?://~i',$value) || !filter_var($value,FILTER_VALIDATE_URL))) {
            throw new FileManagerException('Informe uma URL HTTP ou HTTPS válida.',400);
        }
        return $value;
    }

    private static function photo(mixed $value): string
    {
        if (is_string($value) && strlen($value) <= 666700
            && preg_match('~^data:image/(?:jpeg|png|gif|webp);base64,~i',$value,$header)) {
            $bytes = base64_decode(substr($value,strlen($header[0])),true);
            $info = $bytes === false ? false : @getimagesizefromstring($bytes);
            if ($info && strlen($bytes) <= 500000 && in_array($info['mime'],['image/jpeg','image/png','image/gif','image/webp'],true)) {
                return 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
            }
            throw new FileManagerException('Selecione uma foto JPEG, PNG, GIF ou WebP de até 500 KB.',400);
        }
        return self::url($value);
    }

    public function listing(): array
    {
        $q=$this->db->prepare('SELECT c.id,c.name,c.email,c.phone,c.company,d.details FROM contacts c
            LEFT JOIN contact_details d ON d.owner_id=c.owner_id AND d.id=c.id WHERE c.owner_id=? ORDER BY c.name,c.email');
        $q->execute([$this->owner]);
        return array_map(static function (array $row): array {
            $details = json_decode($row['details'] ?? '{}',true);
            unset($row['details']);
            return $row + ['nickname'=>$details['nickname'] ?? '', 'emails'=>$details['emails'] ??
                ($row['email'] === '' ? [] : [['value'=>$row['email'],'type'=>'']])];
        }, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    private function detail(string $id): array
    {
        $q=$this->db->prepare('SELECT c.id,c.name,c.email,c.phone,c.company,d.details,d.photo FROM contacts c
            LEFT JOIN contact_details d ON d.owner_id=c.owner_id AND d.id=c.id WHERE c.owner_id=? AND c.id=?');
        $q->execute([$this->owner,$id]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FileManagerException('Contato não encontrado.',404);
        $details=json_decode($row['details'] ?? '{}',true);
        unset($row['details']);
        return $row + $details;
    }

    private function put(array $record,string $id): string
    {
        $creating = $id === '';
        if ($creating) $id = bin2hex(random_bytes(16));
        $values = [$record['name'],$record['email'],$record['email'] === '' ? '#'.$id : strtolower($record['email']),
            $record['phone'],$record['company'],$this->owner,$id];
        if ($creating) {
            $q=$this->db->prepare('INSERT INTO contacts(name,email,email_key,phone,company,owner_id,id) VALUES(?,?,?,?,?,?,?)');
        } else {
            $this->detail($id);
            $q=$this->db->prepare('UPDATE contacts SET name=?,email=?,email_key=?,phone=?,company=? WHERE owner_id=? AND id=?');
        }
        $q->execute($values);
        $q=$this->db->prepare('REPLACE INTO contact_details(owner_id,id,details,photo) VALUES(?,?,?,?)');
        $q->execute([$this->owner,$id,json_encode($record['details'],JSON_THROW_ON_ERROR),$record['photo']]);
        return $id;
    }

    private function import(array $contacts): array
    {
        $known = [];
        foreach ($this->listing() as $item) {
            foreach ($item['emails'] as $email) $known[strtolower($email['value'])] = true;
        }
        $imported=$skipped=0;
        $this->db->beginTransaction();
        try {
            foreach ($contacts as $data) {
                try {
                    $record=self::record($data,true);
                    $keys=array_map('strtolower',array_column($record['details']['emails'],'value'));
                    if (array_intersect_key($known,array_fill_keys($keys,true))) { $skipped++; continue; }
                    $this->put($record,'');
                } catch (FileManagerException) { $skipped++; continue; }
                catch (PDOException $e) {
                    if ($e->getCode()!=='23000') throw $e;
                    $skipped++;
                    continue;
                }
                foreach ($keys as $key) $known[$key]=true;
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

    private function matchingUsers(array $item, bool $excludeOwner = false): array
    {
        $emails = array_column($item['emails'] ?? [['value'=>$item['email']]], 'value');
        $emails = array_values(array_filter(array_map('strtolower', $emails)));
        if (!$emails) return [];

        $placeholders = implode(',', array_fill(0, count($emails), '?'));
        $recipientFilter = $excludeOwner ? ' AND u.id<>?' : '';
        $q = $this->db->prepare("SELECT DISTINCT u.id,u.username FROM user_profiles p
            JOIN users u ON u.id=p.user_id LEFT JOIN user_status s ON s.user_id=u.id
            WHERE LOWER(p.email) IN ($placeholders) AND s.deleted_at IS NULL$recipientFilter");
        $q->execute($excludeOwner ? [...$emails,$this->owner] : $emails);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function recipient(string $contact): array
    {
        $item = $this->detail($contact);
        if ($item['email'] === '') throw new FileManagerException('O contato precisa ter um e-mail para compartilhar a agenda.',400);
        $users = $this->matchingUsers($item, true);
        if (count($users)!==1) throw new FileManagerException('O contato precisa corresponder a um único usuário ativo do PHPDesktopAiR.',400);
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
            if ($op==='detail') {
                $contact = $this->detail($id);
                $contact['registered_user'] = $this->matchingUsers($contact) !== [];
                return ['contact'=>$contact];
            }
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
                $record=self::record($data);
                $this->db->beginTransaction();
                try {
                    $id=$this->put($record,$id);
                    $this->db->commit();
                    return ['id'=>$id];
                }
                catch (PDOException $e) {
                    $this->db->rollBack();
                    if ($e->getCode()==='23000') throw new FileManagerException('Já existe um contato com este e-mail.',409);
                    throw $e;
                } catch (Throwable $e) {
                    $this->db->rollBack();
                    throw $e;
                }
            case 'delete':
                $this->db->beginTransaction();
                try {
                    foreach (['contacts','contact_details'] as $table) {
                        $this->db->prepare("DELETE FROM $table WHERE owner_id=? AND id=?")->execute([$this->owner,$id]);
                    }
                    $this->db->commit();
                } catch (Throwable $e) {
                    $this->db->rollBack();
                    throw $e;
                }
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
