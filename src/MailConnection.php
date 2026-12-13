<?php
declare(strict_types=1);

final class MailConnection
{
    public static function settings(): array
    {
        $file = __DIR__ . '/../config/mail.local.php';
        return is_file($file) ? (array)require $file : [];
    }

    public static function profiles(): array
    {
        return [
            'generic' => ['name'=>'Servidor IMAP genérico', 'auth'=>'password'],
            'google' => ['name'=>'Gmail', 'imap'=>'imap.gmail.com', 'smtp'=>'smtp.gmail.com', 'smtpPort'=>465, 'auth'=>'both'],
            'microsoft' => ['name'=>'Outlook.com', 'imap'=>'outlook.office365.com', 'smtp'=>'smtp-mail.outlook.com', 'smtpPort'=>587, 'auth'=>'oauth'],
            'microsoft365' => ['name'=>'Microsoft 365', 'imap'=>'outlook.office365.com', 'smtp'=>'smtp.office365.com', 'smtpPort'=>587, 'auth'=>'oauth'],
            'uol' => ['name'=>'UOL Host · E-mail Profissional', 'imap'=>'imap.uhserver.com', 'smtp'=>'smtps.uhserver.com', 'smtpPort'=>465, 'auth'=>'password'],
            'bol' => ['name'=>'BOL Completo', 'imap'=>'imap.bol.com.br', 'smtp'=>'smtps.bol.com.br', 'smtpPort'=>465, 'auth'=>'password'],
            'locaweb' => ['name'=>'Locaweb', 'imap'=>'email-ssl.com.br', 'smtp'=>'email-ssl.com.br', 'smtpPort'=>465, 'auth'=>'password'],
        ] + (array)(self::settings()['profiles'] ?? []);
    }

    public static function profile(string $id, ?array $connection = null): array
    {
        if ($id === 'generic') {
            if (!is_array($connection['imap'] ?? null) || !is_array($connection['smtp'] ?? null)) {
                throw new FileManagerException('Preencha os servidores IMAP e SMTP da conta.', 400);
            }
            return ['auth'=>'password', 'generic'=>true,
                'incoming'=>MailDiscovery::endpoint($connection['imap']), 'outgoing'=>MailDiscovery::endpoint($connection['smtp'])];
        }
        $profile = self::profiles()[$id] ?? null;
        if (!is_array($profile)) throw new FileManagerException('Selecione um serviço de e-mail.', 400);
        foreach (['imap','smtp'] as $key) {
            if (!preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $profile[$key] ?? '')) {
                throw new FileManagerException('Confira os servidores configurados para este serviço.', 503);
            }
        }
        $profile['incoming'] = MailDiscovery::endpoint(['host'=>$profile['imap'], 'port'=>$profile['imapPort'] ?? 993,
            'security'=>$profile['imapSecurity'] ?? 'tls']);
        $profile['outgoing'] = MailDiscovery::endpoint(['host'=>$profile['smtp'], 'port'=>$profile['smtpPort'] ?? 465,
            'security'=>$profile['smtpSecurity'] ?? (($profile['smtpPort'] ?? 465) === 587 ? 'starttls' : 'tls')]);
        return $profile;
    }

    public static function caFile(): string
    {
        $file = (string)(self::settings()['ca_file'] ?? ini_get('curl.cainfo'));
        if ($file !== '' && !is_readable($file)) throw new FileManagerException('O PHP não conseguiu ler o arquivo de certificados do e-mail.', 503);
        return $file;
    }

    public static function send(array $profile, string $email, array $credentials, array $to, string $message): void
    {
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite a extensão cURL do PHP para enviar e-mails.', 503);
        $endpoint = $profile['outgoing'] ?? ['host'=>$profile['smtp'], 'port'=>$profile['smtpPort'],
            'security'=>$profile['smtpPort'] === 465 ? 'tls' : 'starttls'];
        $scheme = $endpoint['security'] === 'tls' ? 'smtps' : 'smtp';
        $host = $endpoint['host'];
        $port = $endpoint['port'];
        $pinned = [];
        if (!empty($profile['generic'])) {
            $ip = MailDiscovery::address($host);
            $pinned = [CURLOPT_RESOLVE => ["$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)],
                CURLOPT_PROXY => ''];
        }
        $curl = curl_init("$scheme://$host:$port");
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $message);
            rewind($stream);
            $auth = isset($credentials['token']) ? [CURLOPT_XOAUTH2_BEARER => $credentials['token'], CURLOPT_LOGIN_OPTIONS => 'AUTH=XOAUTH2']
                : [CURLOPT_PASSWORD => $credentials['password']];
            $ca = self::caFile();
            curl_setopt_array($curl, $auth + $pinned + [
                CURLOPT_USERNAME=>$credentials['username'] ?? $email, CURLOPT_USE_SSL=>CURLUSESSL_ALL,
                CURLOPT_MAIL_FROM=>'<'.$email.'>', CURLOPT_MAIL_RCPT=>array_map(static fn(string $address): string=>'<'.$address.'>', $to),
                CURLOPT_UPLOAD=>true, CURLOPT_INFILE=>$stream, CURLOPT_INFILESIZE=>strlen($message), CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>22, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            ] + ($ca === '' ? [] : [CURLOPT_CAINFO=>$ca]));
            if (curl_exec($curl) === false) {
                throw new FileManagerException('O SMTP não confirmou o envio (cURL ' . curl_errno($curl) . ').', 502);
            }
        } finally {
            fclose($stream);
            curl_close($curl);
        }
    }
}

final class MailImap
{
    private int $tag = 0;
    private array $specialFolders = [];
    private $socket;

    public function __construct(array $profile, string $email, array $credentials)
    {
        $endpoint = $profile['incoming'] ?? ['host'=>$profile['imap'], 'port'=>993, 'security'=>'tls'];
        $this->socket = MailDiscovery::open($endpoint, !empty($profile['generic']), 8);
        if (!str_starts_with($this->line(), '* OK')) throw new FileManagerException('O servidor IMAP não disponibilizou a caixa de e-mail.', 502);
        if ($endpoint['security'] === 'starttls') {
            $this->command('STARTTLS');
            MailDiscovery::upgrade($this->socket);
        }
        if (isset($credentials['token'])) {
            $this->command('AUTHENTICATE XOAUTH2', base64_encode("user=$email\x01auth=Bearer " . $credentials['token'] . "\x01\x01"));
        } else {
            $this->command('LOGIN ' . self::quote($credentials['username'] ?? $email) . ' ' . self::quote($credentials['password']));
        }
    }

    public function __destruct()
    {
        if (is_resource($this->socket)) fclose($this->socket);
    }

    private static function quote(string $value): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $value)) throw new FileManagerException('Valor IMAP inválido.', 400);
        return '"' . addcslashes($value, "\\\x22") . '"';
    }

    private function line(): string
    {
        $line = fgets($this->socket, 1048576);
        if ($line === false || !str_ends_with($line, "\n")) throw new FileManagerException('O servidor IMAP não concluiu a resposta.', 502);
        return rtrim($line, "\r\n");
    }

    private function write(string $data): void
    {
        if (fwrite($this->socket, $data . "\r\n") !== strlen($data) + 2) {
            throw new FileManagerException('Falha ao enviar comando ao servidor IMAP.', 502);
        }
    }

    private function command(string $command, ?string $challenge = null): array
    {
        $tag = 'PFM' . (++$this->tag);
        $this->write($tag . ' ' . $command);
        $lines = $literals = [];
        $bytes = 0;
        for ($i = 0; $i < 6000; $i++) {
            $line = $this->line();
            if (str_starts_with($line, $tag . ' ')) {
                if (!str_starts_with($line, $tag . ' OK')) {
                    throw new FileManagerException('O servidor IMAP recusou a operação. Confira a autorização, a senha e a pasta.', 502);
                }
                return [$lines, $literals];
            }
            if (str_starts_with($line, '+')) {
                $this->write($challenge ?? '');
                $challenge = null;
                continue;
            }
            $lines[] = $line;
            $bytes += strlen($line);
            if (preg_match('/\{(\d+)\}$/D', $line, $match)) {
                $left = (int)$match[1];
                $literal = '';
                $bytes += $left;
                if ($bytes > 12 * 1024 * 1024) throw new FileManagerException('O e-mail ultrapassa o limite de leitura deste cliente.', 413);
                while ($left > 0) {
                    $chunk = fread($this->socket, min($left, 65536));
                    if ($chunk === false || $chunk === '') throw new FileManagerException('O servidor interrompeu a leitura do e-mail.', 502);
                    $literal .= $chunk;
                    $left -= strlen($chunk);
                }
                $literals[] = $literal;
            }
            if ($bytes > 12 * 1024 * 1024) break;
        }
        throw new FileManagerException('Resposta IMAP muito extensa.', 502);
    }

    public function folders(): array
    {
        [$lines, $literals] = $this->command('LIST "" "*"');
        $folders = ['INBOX'=>'Caixa de entrada'];
        $this->specialFolders = [];
        foreach ($lines as $line) {
            if (!preg_match('/^\* LIST \(([^)]*)\) (?:"(?:[^"\\\\]|\\\\.)*"|NIL) (.+)$/iD', $line, $match)) continue;
            $literal = preg_match('/^\{\d+\}$/D', $match[2]) ? array_shift($literals) : null;
            if (stripos($match[1], '\\Noselect') !== false) continue;
            $name = $literal ?? (str_starts_with($match[2], '"') ? preg_replace('/\\\\(["\\\\])/', '$1', substr($match[2], 1, -1)) : $match[2]);
            if (!is_string($name) || $name === '' || strlen($name)>500 || strcasecmp($name,'INBOX')===0) continue;
            $label = function_exists('iconv') ? @iconv('UTF-7-IMAP', 'UTF-8', $name) : false;
            $folders[$name] = $label ?: $name;
            foreach (['Archive'=>'Arquivo','Trash'=>'Lixeira','Sent'=>'Enviados'] as $role=>$display) {
                if (in_array('\\'.strtolower($role), explode(' ', strtolower($match[1])), true)) {
                    $this->specialFolders[strtolower($role)] = $name;
                    $folders[$name] = $display;
                }
            }
        }
        return $folders;
    }

    private function select(string $folder, bool $write = false): int
    {
        [$lines] = $this->command(($write ? 'SELECT ' : 'EXAMINE ') . self::quote($folder));
        foreach ($lines as $line) {
            if (preg_match('/^\* (\d+) EXISTS$/D', $line, $match)) return (int)$match[1];
        }
        return 0;
    }

    public function uids(string $folder, bool $unseen = false): array
    {
        $this->select($folder);
        [$lines] = $this->command('UID SEARCH ' . ($unseen ? 'UNSEEN' : 'ALL'));
        return self::searchIds($lines);
    }

    private static function searchIds(array $lines): array
    {
        foreach ($lines as $line) {
            if (preg_match('/^\* SEARCH(?: ([0-9 ]+))?$/iD',$line,$match)) {
                $ids=isset($match[1]) ? array_filter(array_map('intval',explode(' ',trim($match[1])))) : [];
                rsort($ids,SORT_NUMERIC);
                return $ids;
            }
            if (preg_match('/^\* ESEARCH .*\bALL ([0-9,:]+)/i',$line,$match)) {
                $ranges=[];
                foreach (explode(',',$match[1]) as $range) {
                    $pair=array_map('intval',explode(':',$range,2));
                    $ranges[]=[max($pair),min($pair)];
                }
                rsort($ranges);
                $ids=[];
                foreach ($ranges as [$high,$low]) {
                    for ($id=$high;$id>=$low && $id>0;$id--) {
                        $ids[]=$id;
                        if (count($ids)>=25001) return $ids;
                    }
                }
                return $ids;
            }
        }
        return [];
    }

    public function messages(string $folder, int $page): array
    {
        $count = $this->select($folder);
        $last = $count - $page * 25;
        if ($last < 1) return ['messages'=>[], 'more'=>false];
        $first = max(1, $last - 24);
        return ['messages'=>$this->headersFor("FETCH $first:$last"),'more'=>$first>1];
    }

    private function headersFor(string $fetch): array
    {
        [$lines, $literals] = $this->command($fetch . ' (UID FLAGS BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE)])');
        $list = [];
        $current = '';
        foreach ($lines as $line) {
            if (preg_match('/^\* \d+ FETCH \(/', $line)) $current = $line;
            elseif ($current !== '' && !str_starts_with($line, '*')) $current .= ' ' . $line;
            if ($current !== '' && str_contains($current, '{') && str_ends_with($line, ')') && !preg_match('/\{\d+\}$/D', $line)) {
                preg_match('/\bUID (\d+)/', $current, $match);
                $literal = array_shift($literals) ?? '';
                if (isset($match[1])) $list[] = MailFormat::summary(MailFormat::headers($literal))
                    + ['uid'=>(int)$match[1], 'unread'=>stripos($current,'\\Seen')===false];
                $current = '';
            }
        }
        usort($list, static fn(array $a,array $b): int => $b['uid'] <=> $a['uid']);
        return $list;
    }

    public function search(string $folder, array $query, int $page): array
    {
        $criteria = [];
        if (!empty($query['since']) && !empty($query['until']) && $query['since']>$query['until']) {
            throw new FileManagerException('A data inicial deve ser anterior ou igual à data final.',400);
        }
        $utf8 = false;
        foreach (['from'=>'FROM','subject'=>'SUBJECT','text'=>'BODY'] as $key=>$item) {
            $term = trim((string)($query[$key] ?? ''));
            if ($term==='') continue;
            if (strlen($term)>240) throw new FileManagerException('Termo de busca muito longo.',400);
            $utf8 = $utf8 || preg_match('/[^\x20-\x7e]/', $term);
            $criteria[] = $item . ' ' . self::quote($term);
        }
        foreach (['since'=>'SINCE','until'=>'BEFORE'] as $key=>$item) {
            $value = (string)($query[$key] ?? '');
            if ($value==='') continue;
            $date = DateTimeImmutable::createFromFormat('!Y-m-d',$value);
            if (!$date || $date->format('Y-m-d')!==$value) throw new FileManagerException('Data de busca inválida.',400);
            if ($key==='until') $date=$date->modify('+1 day');
            $criteria[] = $item . ' ' . $date->format('d-M-Y');
        }
        if (!$criteria) throw new FileManagerException('Preencha pelo menos um filtro.',400);
        $this->select($folder);
        [$lines] = $this->command('UID SEARCH ' . ($utf8?'CHARSET UTF-8 ':'') . implode(' ', $criteria));
        $ids = self::searchIds($lines);
        $slice=array_slice($ids,$page*25,25);
        return ['messages'=>$slice ? $this->headersFor('UID FETCH '.implode(',',$slice)) : [],'more'=>count($ids)>($page+1)*25];
    }

    public function bulk(string $folder, array $uids, string $operation, string $destination=''): void
    {
        if (!$uids || count($uids)>100) throw new FileManagerException('Selecione de 1 a 100 mensagens.',400);
        foreach ($uids as $uid) {
            if (!is_int($uid) || $uid<1 || $uid>4294967295) throw new FileManagerException('Mensagem inválida.',400);
        }
        $sequence=implode(',',array_unique($uids));
        if (in_array($operation,['seen','unseen'],true)) {
            $this->select($folder,true);
            $this->command('UID STORE '.$sequence.($operation==='seen'?' +FLAGS.SILENT':' -FLAGS.SILENT').' (\\Seen)');
            return;
        }
        $folders=$this->folders();
        if ($operation==='archive') $destination=$this->specialFolders['archive'] ?? '';
        if ($operation==='trash') $destination=$this->specialFolders['trash'] ?? '';
        if (!in_array($operation,['move','archive','trash'],true) || !isset($folders[$destination]) || $destination===$folder) {
            throw new FileManagerException('Escolha uma pasta de destino diferente da atual. O servidor pode não anunciar Arquivo ou Lixeira.',400);
        }
        $this->select($folder,true);
        $this->command('UID MOVE '.$sequence.' '.self::quote($destination));
    }

    public function read(string $folder, int $uid): array
    {
        $this->select($folder);
        [, $literals] = $this->command('UID FETCH ' . $uid . ' (BODY.PEEK[])');
        if (!$literals) throw new FileManagerException('Mensagem não encontrada na pasta.', 404);
        return MailFormat::message($literals[0]);
    }

    public function seen(string $folder, int $uid, bool $seen): void
    {
        $this->select($folder, true);
        $this->command('UID STORE ' . $uid . ($seen ? ' +FLAGS.SILENT' : ' -FLAGS.SILENT') . ' (\\Seen)');
    }
}
