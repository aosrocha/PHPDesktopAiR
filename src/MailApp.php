<?php
declare(strict_types=1);

final class MailApp
{
    private const KEY = __DIR__ . '/../config/mail.key.php';
    private const KEY_PREFIX = '<?php exit; ?>';

    public function __construct(private PDO $db, private int $owner)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS mail_accounts (
            owner_id BIGINT NOT NULL, id CHAR(32) NOT NULL, profile VARCHAR(48) NOT NULL, address VARCHAR(254) NOT NULL,
            encrypted TEXT NOT NULL, PRIMARY KEY(owner_id,id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS mail_snippets (
            owner_id BIGINT NOT NULL, id CHAR(32) NOT NULL, kind VARCHAR(12) NOT NULL, account_id CHAR(32) NOT NULL,
            label VARCHAR(120) NOT NULL, subject VARCHAR(240) NOT NULL, html MEDIUMTEXT NOT NULL, PRIMARY KEY(owner_id,id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS mail_jobs (
            owner_id BIGINT NOT NULL, id CHAR(32) NOT NULL, account_id CHAR(32) NOT NULL, batch_id CHAR(32) NOT NULL,
            send_after BIGINT NOT NULL, attempted BIGINT, rate INTEGER NOT NULL, state VARCHAR(16) NOT NULL,
            subject VARCHAR(240) NOT NULL, recipients TEXT NOT NULL, html MEDIUMTEXT NOT NULL, error VARCHAR(240),
            PRIMARY KEY(owner_id,id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS mail_drafts (
            owner_id BIGINT NOT NULL, id CHAR(32) NOT NULL, changed BIGINT NOT NULL, payload MEDIUMTEXT NOT NULL,
            PRIMARY KEY(owner_id,id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS mail_submissions (
            owner_id BIGINT NOT NULL, id CHAR(32) NOT NULL, queued INTEGER NOT NULL, PRIMARY KEY(owner_id,id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS mail_job_extras (
            owner_id BIGINT NOT NULL, batch_id CHAR(32) NOT NULL, payload MEDIUMTEXT NOT NULL,
            PRIMARY KEY(owner_id,batch_id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS mail_reminders (
            owner_id BIGINT NOT NULL, id CHAR(32) NOT NULL, account_id CHAR(32) NOT NULL, folder VARCHAR(500) NOT NULL,
            uid BIGINT NOT NULL, label VARCHAR(240) NOT NULL, remind_at BIGINT NOT NULL, delivered INTEGER NOT NULL,
            PRIMARY KEY(owner_id,id)
        )');
    }

    private static function id(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/D', $value)) throw new FileManagerException('Identificador de e-mail inválido.', 400);
        return $value;
    }

    private static function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || strlen($value)>$limit || preg_match('/[\x00-\x1f\x7f]/',$value)) {
            throw new FileManagerException('Confira os campos de texto do e-mail.', 400);
        }
        return trim($value);
    }

    private static function html(mixed $value): string
    {
        if (!is_string($value) || strlen($value)>3*1024*1024) throw new FileManagerException('O corpo do e-mail ultrapassa 3 MB.', 400);
        return MailFormat::sanitize($value);
    }

    private static function key(): string
    {
        if (!function_exists('openssl_encrypt')) throw new FileManagerException('Habilite a extensão OpenSSL do PHP.', 503);
        $file = @fopen(self::KEY,'c+b');
        if ($file === false) throw new FileManagerException('O PHP precisa gravar a chave privada na pasta config.', 503);
        try {
            if (!flock($file,LOCK_EX)) throw new FileManagerException('Falha ao acessar a chave de e-mail.', 503);
            $key = stream_get_contents($file);
            if ($key === '') {
                if (PHP_OS_FAMILY !== 'Windows' && !chmod(self::KEY,0600)) throw new FileManagerException('Falha ao proteger a chave de e-mail.', 503);
                $key=self::KEY_PREFIX . base64_encode(random_bytes(32));
                if (fwrite($file,$key)!==strlen($key) || !fflush($file)) {
                    throw new FileManagerException('Falha ao gravar a chave de e-mail.',503);
                }
            }
            $decoded=is_string($key) && str_starts_with($key,self::KEY_PREFIX)
                ? base64_decode(substr($key,strlen(self::KEY_PREFIX)),true) : false;
            if ($decoded===false || strlen($decoded)!==32) throw new FileManagerException('A chave de e-mail está inválida.',503);
            return $decoded;
        } finally { fclose($file); }
    }

    private function seal(string $id, array $data): string
    {
        $iv=random_bytes(12);
        $tag='';
        $payload=openssl_encrypt(json_encode($data,JSON_THROW_ON_ERROR),'aes-256-gcm',self::key(),OPENSSL_RAW_DATA,$iv,$tag,$this->owner.':'.$id);
        if ($payload===false) throw new FileManagerException('Falha ao proteger as credenciais de e-mail.',503);
        return base64_encode($iv.$tag.$payload);
    }

    private function unseal(string $id,string $stored): array
    {
        $bytes=base64_decode($stored,true);
        $data=$bytes===false || strlen($bytes)<=28 ? false : openssl_decrypt(substr($bytes,28),'aes-256-gcm',self::key(),
            OPENSSL_RAW_DATA,substr($bytes,0,12),substr($bytes,12,16),$this->owner.':'.$id);
        $auth=$data===false ? null : json_decode($data,true);
        if (!is_array($auth)) throw new FileManagerException('Reconecte esta conta de e-mail.',503);
        return $auth;
    }

    public function saveAccount(string $profile,string $email,array $credentials): void
    {
        $connection=new MailImap(MailConnection::profile($profile,$credentials['connection'] ?? null),$email,$credentials);
        $connection->folders();
        $id=substr(hash('sha256',$profile.':'.strtolower($email)),0,32);
        $this->db->prepare('REPLACE INTO mail_accounts (owner_id,id,profile,address,encrypted) VALUES (?,?,?,?,?)')
            ->execute([$this->owner,$id,$profile,$email,$this->seal($id,$credentials)]);
    }

    private function account(string $id): array
    {
        $query=$this->db->prepare('SELECT id,profile,address,encrypted FROM mail_accounts WHERE owner_id=? AND id=?');
        $query->execute([$this->owner,self::id($id)]);
        $row=$query->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FileManagerException('Conta de e-mail não encontrada.',404);
        return $row;
    }

    private function credentials(array $account): array
    {
        $id=$account['id'];
        $auth=$this->unseal($id,$account['encrypted']);
        if (!isset($auth['token']) || $auth['expires']>time()) return $auth;

        $lock=@fopen(dirname(self::KEY).'/mail-oauth-'.$this->owner.'-'.$id.'.lock','c');
        if ($lock===false) throw new FileManagerException('Falha ao acessar a renovação de e-mail.',503);
        try {
            if (!flock($lock,LOCK_EX)) throw new FileManagerException('Falha ao bloquear a renovação de e-mail.',503);
            $auth=$this->unseal($id,$this->account($id)['encrypted']);
            if (isset($auth['token']) && $auth['expires']<=time()) {
                $auth=MailOAuth::refresh($account['profile'],$auth);
                $this->db->prepare('UPDATE mail_accounts SET encrypted=? WHERE owner_id=? AND id=?')
                    ->execute([$this->seal($id,$auth),$this->owner,$id]);
            }
            return $auth;
        } finally { fclose($lock); }
    }

    private function imap(string $id): MailImap
    {
        $account=$this->account($id);
        $credentials=$this->credentials($account);
        return new MailImap(MailConnection::profile($account['profile'],$credentials['connection'] ?? null),$account['address'],$credentials);
    }

    public function listAccounts(): array
    {
        $query=$this->db->prepare('SELECT id,profile,address FROM mail_accounts WHERE owner_id=? ORDER BY address,profile');
        $query->execute([$this->owner]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function status(): array
    {
        $profiles=[];
        foreach (MailConnection::profiles() as $id=>$profile) {
            $profiles[$id]=['name'=>$profile['name'],'auth'=>$profile['auth'] ?? 'password','oauth'=>MailOAuth::config($id)!==null];
        }
        return ['profiles'=>$profiles,'accounts'=>$this->listAccounts()];
    }

    private function snippets(): array
    {
        $query=$this->db->prepare('SELECT id,kind,account_id,label,subject,html FROM mail_snippets WHERE owner_id=? ORDER BY label');
        $query->execute([$this->owner]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function saveSnippet(array $data): void
    {
        $kind=$data['kind'] ?? '';
        if (!in_array($kind,['signature','template'],true)) throw new FileManagerException('Tipo de conteúdo inválido.',400);
        $id=empty($data['id']) ? bin2hex(random_bytes(16)) : self::id($data['id']);
        $label=self::text($data['label'] ?? '',120);
        if ($label==='') throw new FileManagerException('Dê um nome à assinatura ou ao modelo.',400);
        $account=$kind==='signature' ? $this->account((string)($data['account'] ?? ''))['id'] : '';
        $this->db->prepare('REPLACE INTO mail_snippets (owner_id,id,kind,account_id,label,subject,html) VALUES (?,?,?,?,?,?,?)')
            ->execute([$this->owner,$id,$kind,$account,$label,self::text($data['subject'] ?? '',240),self::html($data['html'] ?? '')]);
    }

    private static function time(mixed $value): int
    {
        if (!is_int($value) || $value < time()-120 || $value > time()+366*86400) {
            throw new FileManagerException('Escolha uma data futura válida.',400);
        }
        return $value;
    }

    private static function recipientList(mixed $value): array
    {
        if (!is_string($value) || strlen($value)>8000) throw new FileManagerException('Destinatários inválidos.',400);
        $recipients=preg_split('/[,;\s]+/',trim($value),-1,PREG_SPLIT_NO_EMPTY);
        if (!$recipients || count($recipients)>30) throw new FileManagerException('Informe de 1 a 30 destinatários.',400);
        return array_values(array_unique(array_map([MailFormat::class,'email'],$recipients)));
    }

    private static function csv(string $csv): array
    {
        if (strlen($csv)>250000) throw new FileManagerException('O CSV ultrapassa 250 KB.',400);
        $csv=preg_replace('/^\xEF\xBB\xBF/','',$csv);
        if (!preg_match('//u',$csv) && function_exists('iconv')) $csv=@iconv('Windows-1252','UTF-8',$csv) ?: $csv;
        if (!preg_match('//u',$csv)) throw new FileManagerException('Salve o CSV em UTF-8.',400);
        $stream=fopen('php://temp','w+b');
        try {
            fwrite($stream,$csv);
            rewind($stream);
            $first=fgets($stream) ?: '';
            rewind($stream);
            $comma=str_getcsv($first,',','"','');
            $semicolon=str_getcsv($first,';','"','');
            $separator=count($semicolon)>count($comma) ? ';' : ',';
            $header=array_map(static fn($field):string=>strtolower(trim((string)$field)),fgetcsv($stream,0,$separator,'"','') ?: []);
            if (count($header)>40 || count($header)!==count(array_unique($header)) || !in_array('email',$header,true)
                || array_filter($header,static fn(string $field):bool=>!preg_match('/^[a-z][a-z0-9_]{0,49}$/D',$field))) {
                throw new FileManagerException('O CSV precisa ter a coluna email e nomes de coluna únicos, como nome ou empresa.',400);
            }
            $rows=[];
            while (($values=fgetcsv($stream,0,$separator,'"',''))!==false) {
                if ($values===[null]) continue;
                if (count($values)!==count($header) || count($rows)>=500) {
                    throw new FileManagerException('Confira as colunas do CSV e o limite de 500 registros.',400);
                }
                $row=array_combine($header,$values);
                $row['email']=MailFormat::email($row['email']);
                $key=strtolower($row['email']);
                if (isset($rows[$key])) throw new FileManagerException('O CSV contém endereços duplicados.',400);
                $rows[$key]=$row;
            }
            if (!$rows) throw new FileManagerException('O CSV está sem destinatários.',400);
            return array_values($rows);
        } finally { fclose($stream); }
    }

    private static function expand(string $value,array $row,bool $html): string
    {
        return preg_replace_callback('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/i',static function(array $match)use($row,$html):string {
            $key=strtolower($match[1]);
            if (!array_key_exists($key,$row)) throw new FileManagerException('O CSV não tem o campo ' . $key . '.',400);
            $value=(string)$row[$key];
            return $html ? htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') : str_replace(["\r","\n"],' ',$value);
        },$value) ?? $value;
    }

    private static function attachments(mixed $files): array
    {
        if (!is_array($files) || count($files)>10) throw new FileManagerException('Anexe até 10 arquivos.',400);
        $total=0;
        $valid=[];
        foreach ($files as $file) {
            $name = self::text($file['name'] ?? '',180);
            $name = basename(str_replace('\\','/',$name));
            $data = $file['data'] ?? null;
            if ($name==='' || !is_string($data) || strlen($data)>2800000 ||
                ($bytes=base64_decode($data,true))===false) {
                throw new FileManagerException('Um dos anexos está inválido ou é grande demais.',400);
            }
            $total+=strlen($bytes);
            if ($total>2*1024*1024) throw new FileManagerException('Use até 2 MB somando todos os anexos.',400);
            $valid[]=['name'=>$name,'data'=>base64_encode($bytes)];
        }
        return $valid;
    }

    private function drafts(): array
    {
        $query=$this->db->prepare('SELECT id,changed,payload FROM mail_drafts WHERE owner_id=? ORDER BY changed DESC');
        $query->execute([$this->owner]);
        return array_map(static function (array $row): array {
            $payload=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
            return ['id'=>$row['id'],'changed'=>$row['changed'],'subject'=>$payload['subject'],'account'=>$payload['account']];
        },$query->fetchAll(PDO::FETCH_ASSOC));
    }

    private function draft(string $id): array
    {
        $query=$this->db->prepare('SELECT payload FROM mail_drafts WHERE owner_id=? AND id=?');
        $query->execute([$this->owner,self::id($id)]);
        $payload=$query->fetchColumn();
        if ($payload===false) throw new FileManagerException('Rascunho não encontrado.',404);
        return json_decode($payload,true,512,JSON_THROW_ON_ERROR);
    }

    private function submitted(string $id): ?int
    {
        $query=$this->db->prepare('SELECT queued FROM mail_submissions WHERE owner_id=? AND id=?');
        $query->execute([$this->owner,$id]);
        $count=$query->fetchColumn();
        return $count===false ? null : (int)$count;
    }

    private function saveDraft(array $data): void
    {
        $id=self::id($data['id'] ?? null);
        if ($this->submitted($id)!==null) return;
        $account=$this->account((string)($data['account'] ?? ''))['id'];
        $to=self::text($data['to'] ?? '',8000);
        $cc=self::text($data['cc'] ?? '',8000);
        $bcc=self::text($data['bcc'] ?? '',8000);
        $subject=self::text($data['subject'] ?? '',240);
        $html=self::html($data['html'] ?? '');
        $attachments=self::attachments($data['attachments'] ?? []);
        $csv=$data['csv'] ?? '';
        if (!is_string($csv) || strlen($csv)>500000) throw new FileManagerException('O CSV é grande demais.',400);
        $payload=compact('account','to','cc','bcc','subject','html','attachments','csv') + array_intersect_key($data,
            array_flip(['schedule','signature','rate','replyId']));
        $this->db->prepare('REPLACE INTO mail_drafts (owner_id,id,changed,payload) VALUES (?,?,?,?)')
            ->execute([$this->owner,$id,time(),json_encode($payload,JSON_THROW_ON_ERROR)]);
    }

    private function deleteDraft(string $id): void
    {
        $this->db->prepare('DELETE FROM mail_drafts WHERE owner_id=? AND id=?')->execute([$this->owner,self::id($id)]);
    }

    private function extras(array $data): array
    {
        $attachments=self::attachments($data['attachments'] ?? []);
        $replyId=self::text($data['replyId'] ?? '',250);
        return compact('attachments','replyId');
    }

    private function enqueue(array $data): int
    {
        $account=$this->account((string)($data['account'] ?? ''));
        $subject=self::text($data['subject'] ?? '',240);
        $html=self::html($data['html'] ?? '');
        if ($subject==='' || (MailFormat::text($html)==='' && !str_contains($html,'<img src="data:image/'))) throw new FileManagerException('Preencha o assunto e o corpo da mensagem.',400);
        $sendAt=empty($data['sendAt']) ? time() : self::time($data['sendAt']);
        $csv=$data['csv'] ?? '';
        $rate=$csv!=='' ? ($data['rate'] ?? null) : 30;
        if (!is_int($rate) || $rate<1 || $rate>60 || !is_string($csv)) throw new FileManagerException('Informe um limite entre 1 e 60 envios por minuto.',400);
        $extras=$this->extras($data);
        $draftId=empty($data['draftId']) ? null : self::id($data['draftId']);
        $previous=$draftId===null ? null : $this->submitted($draftId);
        if ($previous!==null) return $previous;
        $batch=$draftId ?? bin2hex(random_bytes(16));
        $items=[];
        if ($csv!=='') {
            $volume = 0;
            foreach (self::csv($csv) as $row) {
                $body = self::html(self::expand($html,$row,true));
                $volume += strlen($body);
                if ($volume > 24 * 1024 * 1024) throw new FileManagerException('Divida a mala direta em lotes de até 24 MB.',400);
                $items[] = [[$row['email']], self::text(self::expand($subject,$row,false),240), $body];
            }
        } else {
            $seen=[];
            $recipients=[];
            foreach (['to','cc','bcc'] as $field) {
                $recipients[$field]=[];
                $value=$data[$field] ?? '';
                if (is_string($value) && trim($value)==='') continue;
                foreach (self::recipientList($value) as $address) {
                    $key=strtolower($address);
                    if (isset($seen[$key])) continue;
                    $seen[$key]=true;
                    $recipients[$field][]=$address;
                }
            }
            if (!$seen || count($seen)>30) throw new FileManagerException('Informe de 1 a 30 destinatários no total.',400);
            $extras += ['cc'=>$recipients['cc'],'bcc'=>$recipients['bcc']];
            $items[]=[$recipients['to'],$subject,$html];
        }
        $this->db->beginTransaction();
        try {
            if ($draftId!==null) {
                $this->db->prepare('INSERT INTO mail_submissions (owner_id,id,queued) VALUES (?,?,?)')
                    ->execute([$this->owner,$draftId,count($items)]);
            }
            if ($extras['attachments'] || $extras['replyId']!=='' || !empty($extras['cc']) || !empty($extras['bcc'])) {
                $this->db->prepare('INSERT INTO mail_job_extras (owner_id,batch_id,payload) VALUES (?,?,?)')
                    ->execute([$this->owner,$batch,json_encode($extras,JSON_THROW_ON_ERROR)]);
            }
            $query=$this->db->prepare('INSERT INTO mail_jobs (owner_id,id,account_id,batch_id,send_after,rate,state,subject,recipients,html)
                VALUES (?,?,?,?,?,?,\'pending\',?,?,?)');
            foreach ($items as [$to,$title,$body]) {
                $query->execute([$this->owner,bin2hex(random_bytes(16)),$account['id'],$batch,$sendAt,$rate,$title,
                    json_encode($to,JSON_THROW_ON_ERROR),$body]);
            }
            if ($draftId!==null) $this->deleteDraft($draftId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof PDOException && $e->getCode()==='23000' && $draftId!==null
                && ($previous=$this->submitted($draftId))!==null) return $previous;
            throw $e;
        }
        return count($items);
    }

    private function sendNow(array $data): array
    {
        $batch=self::id($data['draftId'] ?? null);
        $data['sendAt']=null;
        $queued=$this->enqueue($data);
        // The browser and scheduled worker share the same SMTP claim and rate limits.
        $this->work(1,$batch);
        $query=$this->db->prepare('SELECT state,COUNT(*) AS total,MAX(error) AS error FROM mail_jobs
            WHERE owner_id=? AND batch_id=? GROUP BY state');
        $query->execute([$this->owner,$batch]);
        $states=[];
        $error=null;
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $states[$row['state']]=(int)$row['total'];
            if ($row['state']==='failed') $error=$row['error'];
        }
        return compact('queued','states','error');
    }

    private function cleanupExtras(int $owner, ?string $batch = null): void
    {
        $filter = $batch === null ? '' : ' AND batch_id=?';
        $query=$this->db->prepare("DELETE FROM mail_job_extras WHERE owner_id=?$filter AND NOT EXISTS (
            SELECT 1 FROM mail_jobs j WHERE j.owner_id=mail_job_extras.owner_id
            AND j.batch_id=mail_job_extras.batch_id AND j.state IN ('pending','sending'))");
        $query->execute($batch === null ? [$owner] : [$owner,$batch]);
    }

    public function work(int $limit=3, ?string $batch=null): int
    {
        $file=@fopen(dirname(self::KEY).'/mail-queue.lock','c');
        if ($file===false) throw new FileManagerException('Falha ao abrir a fila de e-mail.',503);
        try {
            if (!flock($file,LOCK_EX|LOCK_NB)) return 0;
            $where=$this->owner>0 ? ' AND owner_id=?' : '';
            if ($batch!==null) $where.=' AND batch_id=?';
            $query=$this->db->prepare("SELECT * FROM mail_jobs WHERE state='pending' AND send_after<=?$where
                AND owner_id IN (SELECT u.id FROM users u LEFT JOIN user_status s ON s.user_id=u.id WHERE s.deleted_at IS NULL)
                ORDER BY send_after,id LIMIT 100");
            $parameters=$this->owner>0 ? [time(),$this->owner] : [time()];
            if ($batch!==null) $parameters[]=$batch;
            $query->execute($parameters);
            $rows=$query->fetchAll(PDO::FETCH_ASSOC);
            $recent=$this->db->prepare('SELECT COUNT(*) FROM mail_jobs WHERE owner_id=? AND account_id=? AND attempted>?');
            $recentBatch=$this->db->prepare('SELECT COUNT(*) FROM mail_jobs WHERE owner_id=? AND batch_id=? AND attempted>?');
            $result=$this->db->prepare('UPDATE mail_jobs SET state=?, error=? WHERE owner_id=? AND id=?');
            $count=0;
            foreach ($rows as $row) {
                if ($count >= $limit) break;
                $now=time();
                $recent->execute([$row['owner_id'],$row['account_id'],$now-60]);
                $recentBatch->execute([$row['owner_id'],$row['batch_id'],$now-60]);
                if ((int)$recent->fetchColumn()>=60 || (int)$recentBatch->fetchColumn()>=(int)$row['rate']) continue;
                $claim=$this->db->prepare("UPDATE mail_jobs SET state='sending', attempted=? WHERE owner_id=? AND id=? AND state='pending'");
                $claim->execute([$now,$row['owner_id'],$row['id']]);
                if ($claim->rowCount()!==1) continue;
                $count++;
                $worker=$this->owner===0 ? new self($this->db,(int)$row['owner_id']) : $this;
                try {
                    $account=$worker->account($row['account_id']);
                    $to=json_decode($row['recipients'],true,512,JSON_THROW_ON_ERROR);
                    $extra=$this->db->prepare('SELECT payload FROM mail_job_extras WHERE owner_id=? AND batch_id=?');
                    $extra->execute([$row['owner_id'],$row['batch_id']]);
                    $json=$extra->fetchColumn();
                    $extras=$json===false ? [] : json_decode($json,true,512,JSON_THROW_ON_ERROR);
                    $message=MailFormat::mime($account['address'],$to,$row['subject'],$row['html'],$row['id'],$extras);
                    $recipients=[...$to,...($extras['cc'] ?? []),...($extras['bcc'] ?? [])];
                    $credentials=$worker->credentials($account);
                    MailConnection::send(MailConnection::profile($account['profile'],$credentials['connection'] ?? null),$account['address'],$credentials,$recipients,$message);
                    $result->execute(['sent',null,$row['owner_id'],$row['id']]);
                } catch (Throwable $error) {
                    $message=$error instanceof FileManagerException ? $error->getMessage() : 'O envio não pôde ser confirmado.';
                    $result->execute(['failed',substr($message,0,240),$row['owner_id'],$row['id']]);
                }
                $this->cleanupExtras((int)$row['owner_id'],$row['batch_id']);
            }
            return $count;
        } finally { fclose($file); }
    }

    private function queue(): array
    {
        $query=$this->db->prepare('SELECT id,account_id,send_after,attempted,state,subject,recipients,error FROM mail_jobs
            WHERE owner_id=? ORDER BY send_after DESC,id DESC LIMIT 100');
        $query->execute([$this->owner]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function notify(): array
    {
        $query=$this->db->prepare('SELECT id,account_id,folder,uid,label FROM mail_reminders
            WHERE owner_id=? AND delivered=0 AND remind_at<=? ORDER BY remind_at LIMIT 25');
        $query->execute([$this->owner,time()]);
        $claim=$this->db->prepare('UPDATE mail_reminders SET delivered=1 WHERE owner_id=? AND id=? AND delivered=0');
        $reminders=[];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $entry) {
            $claim->execute([$this->owner,$entry['id']]);
            if ($claim->rowCount()===1) $reminders[]=$entry;
        }
        return $reminders;
    }

    public function dispatch(string $operation,array $data,bool $read): array
    {
        $account=(string)($data['account'] ?? '');
        $folder=(string)($data['folder'] ?? 'INBOX');
        $uid=filter_var($data['uid'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);
        if ($read) {
            return match($operation) {
                'status'=>$this->status(),
                'drafts'=>['drafts'=>$this->drafts()],
                'draft'=>['draft'=>$this->draft((string)($data['id'] ?? ''))],
                'folders'=>['folders'=>$this->imap($account)->folders()],
                'search'=>$this->imap($account)->search($folder,$data,max(0,min(999,(int)($data['page'] ?? 0)))),
                'messages'=>$this->imap($account)->messages($folder,max(0,min(999,(int)($data['page'] ?? 0)))),
                'read'=>$this->read($account,$folder,$uid),
                'unread'=>['uid'=>max([0,...$this->imap($account)->uids('INBOX',true)])],
                'snippets'=>['snippets'=>$this->snippets()],
                'queue'=>['jobs'=>$this->queue()],
                default=>throw new FileManagerException('Operação de consulta inválida.',400),
            };
        }
        switch ($operation) {
            case 'discover':
                return ['servers'=>MailDiscovery::discover((string)($data['email'] ?? ''))];
            case 'connect':
                $profile=(string)($data['profile'] ?? '');
                $connection=$profile==='generic' ? ($data['connection'] ?? null) : null;
                if ($connection!==null && !is_array($connection)) throw new FileManagerException('Configuração de servidor inválida.',400);
                $preset=MailConnection::profile($profile,$connection);
                $email=MailFormat::email($data['email'] ?? '');
                if (($data['auth'] ?? '')==='oauth' && in_array($preset['auth'],['oauth','both'],true)) {
                    return ['url'=>MailOAuth::begin($this->owner,$profile,$email)];
                }
                if ($preset['auth']==='oauth') throw new FileManagerException('Este serviço requer autorização OAuth.',400);
                $password=self::text($data['password'] ?? '',512);
                if ($profile==='google') $password=str_replace(' ','',$password);
                if ($password==='') throw new FileManagerException('Informe a senha de aplicativo.',400);
                $credentials=['password'=>$password];
                if ($connection!==null) {
                    $credentials['connection'] = ['imap'=>$preset['incoming'], 'smtp'=>$preset['outgoing']];
                    $login=self::text($data['serverUser'] ?? '',254);
                    if ($login!=='') $credentials['username']=$login;
                }
                $this->saveAccount($profile,$email,$credentials);
                break;
            case 'disconnect':
                $id=$this->account($account)['id'];
                $this->db->prepare("UPDATE mail_jobs SET state='canceled' WHERE owner_id=? AND account_id=? AND state='pending'")
                    ->execute([$this->owner,$id]);
                $this->db->prepare('DELETE FROM mail_accounts WHERE owner_id=? AND id=?')->execute([$this->owner,$id]);
                $this->cleanupExtras($this->owner);
                break;
            case 'bulk':
                $ids=$data['uids'] ?? [];
                if (!is_array($ids)) throw new FileManagerException('Seleção inválida.',400);
                $this->imap($account)->bulk($folder,$ids,(string)($data['mode'] ?? ''),(string)($data['destination'] ?? ''));
                break;
            case 'seen':
                if (!$uid) throw new FileManagerException('Mensagem inválida.',400);
                $this->imap($account)->seen($folder,$uid,($data['seen'] ?? false)===true);
                break;
            case 'remind':
                if (!$uid) throw new FileManagerException('Mensagem inválida.',400);
                $this->account($account);
                $this->db->prepare('INSERT INTO mail_reminders (owner_id,id,account_id,folder,uid,label,remind_at,delivered)
                    VALUES (?,?,?,?,?,?,?,0)')->execute([$this->owner,bin2hex(random_bytes(16)),$account,self::text($folder,500),$uid,
                    self::text($data['label'] ?? '',240),self::time($data['at'] ?? null)]);
                break;
            case 'notifications': return ['reminders'=>$this->notify()];
            case 'saveSnippet': $this->saveSnippet($data); break;
            case 'deleteSnippet':
                $this->db->prepare('DELETE FROM mail_snippets WHERE owner_id=? AND id=?')->execute([$this->owner,self::id($data['id'] ?? null)]);
                break;
            case 'saveDraft': $this->saveDraft($data); break;
            case 'deleteDraft': $this->deleteDraft((string)($data['id'] ?? '')); break;
            case 'enqueue': return ['queued'=>$this->enqueue($data)];
            case 'sendNow': return $this->sendNow($data);
            case 'work': return ['processed'=>$this->work(2)];
            case 'cancel':
                $this->db->prepare("UPDATE mail_jobs SET state='canceled' WHERE owner_id=? AND id=? AND state='pending'")
                    ->execute([$this->owner,self::id($data['id'] ?? null)]);
                $this->cleanupExtras($this->owner);
                break;
            default: throw new FileManagerException('Operação de e-mail inválida.',400);
        }
        return [];
    }

    private function read(string $account,string $folder,int|false $uid): array
    {
        if (!$uid) throw new FileManagerException('Mensagem inválida.',400);
        $message=$this->imap($account)->read($folder,$uid);
        foreach ($message['attachments'] as &$attachment) unset($attachment['content']);
        return ['message'=>$message];
    }

    public function attachment(string $account,string $folder,int $uid,int $index): array
    {
        if ($uid<1 || $index<0) throw new FileManagerException('Anexo inválido.',400);
        $message=$this->imap($account)->read($folder,$uid);
        if (!isset($message['attachments'][$index])) throw new FileManagerException('Anexo não encontrado.',404);
        return $message['attachments'][$index];
    }
}
