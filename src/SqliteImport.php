<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/TwoFactor.php';
require_once __DIR__ . '/Contacts.php';
require_once __DIR__ . '/DesktopSettings.php';
require_once __DIR__ . '/LocationTypes.php';

final class SqliteImport
{
    private const TABLES = [
        'users' => 'id,username,password,is_admin,created_at',
        'user_password_state' => 'user_id,must_change,changed_at',
        'desktop_settings' => 'user_id,setting,payload',
        'remote_dav_mounts' => 'id,owner_id,name,server_id,endpoint,credentials',
        'remote_ftp_mounts' => 'id,owner_id,name,server_id,endpoint_hash,credentials',
        'dav_tokens' => 'id,user_id,label,token_hash,session_version,created_at',
        'user_status' => 'user_id,deleted_at,session_version',
        'location_types' => 'id,name,icon,rules',
        'location_type_bindings' => 'location_id,type_id',
        'locations' => 'id,name,type,path,access,shared,userID,limitKB,ownerUserID,created_at,options_json',
        'folder_recipients' => 'owner_id,location_id,relative_path,recipient_id,real_path',
        'folder_icons' => 'folder_path,icon',
        'user_totp' => 'user_id,encrypted_secret,last_step,recovery_hashes,failures,blocked_until',
        'user_profiles' => 'user_id,full_name,email,mobile,whatsapp',
        'user_avatars' => 'user_id,image',
        'google_identities' => 'user_id,subject,picture,use_picture',
        'microsoft_identities' => 'user_id,subject',
        'cloud_connections' => 'user_id,provider,credentials',
        'access_groups' => 'id,name',
        'access_group_users' => 'group_id,user_id',
        'group_locations' => 'location_id',
        'access_group_locations' => 'group_id,location_id',
        'access_rules' => 'subject_type,subject_id,resource_type,resource_id,decision',
        'folder_group_recipients' => 'owner_id,location_id,relative_path,group_id,real_path',
        'media_shares' => 'token,owner_id,title,items',
        'contacts' => 'owner_id,id,name,email,email_key,phone,company',
        'contact_details' => 'owner_id,id,details,photo',
        'calendar_shares' => 'owner_id,recipient_id',
    ];

    public static function source(): string
    {
        return Database::sqlitePath(dirname(__DIR__) . '/config/filemanager.sqlite');
    }

    public static function run(string $source, ?array $admin = null): array
    {
        if (!is_file($source)) throw new RuntimeException('O arquivo SQLite de origem não existe.');
        $sqlite = Database::sqlite($source);
        $sqlite->exec('PRAGMA query_only=ON');
        $sqlite->beginTransaction();
        $mysql = null;
        try {
            $existing = $sqlite->query(
                "SELECT name FROM sqlite_master WHERE type = 'table'"
            )->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('users', $existing, true)) {
                throw new RuntimeException('O SQLite de origem não contém a tabela de usuários.');
            }
            if ($admin !== null) {
                $status = in_array('user_status', $existing, true)
                    ? 'AND NOT EXISTS (SELECT 1 FROM user_status WHERE user_id = users.id AND deleted_at IS NOT NULL)'
                    : '';
                $st = $sqlite->prepare("SELECT id, password FROM users WHERE username = ? AND is_admin = 1 $status");
                $st->execute([$admin['username']]);
                $record = $st->fetch(PDO::FETCH_ASSOC);
                if (!$record || !password_verify($admin['password'], $record['password'])) {
                    throw new RuntimeException('Informe as credenciais de um administrador do SQLite.', 403);
                }
                if (in_array('user_totp', $existing, true)) {
                    $check = $sqlite->prepare('SELECT encrypted_secret, last_step FROM user_totp WHERE user_id = ?');
                    $check->execute([$record['id']]);
                    $factor = $check->fetch(PDO::FETCH_ASSOC);
                    if ($factor && !TwoFactor::allowsImport($factor, $admin['code'] ?? '')) {
                        throw new RuntimeException('Informe um código novo do autenticador do administrador.', 403);
                    }
                }
            }

            $mysql = Database::mysql();
            Contacts::initialize($mysql);
            Auth::initializePasswordState($mysql);
            new DesktopSettings($mysql);
            new AccessRules($mysql);
            new LocationTypes($mysql);
            $mysql->beginTransaction();
            foreach (array_keys(self::TABLES) as $table) {
                if ((int)$mysql->query("SELECT COUNT(*) FROM $table")->fetchColumn() !== 0) {
                    throw new RuntimeException(
                        'O banco MySQL de destino já contém dados. Use um banco vazio para importar.',
                        409
                    );
                }
            }

            $totals = [];
            foreach (self::TABLES as $table => $fields) {
                if (!in_array($table, $existing, true)) continue;
                $columns = explode(',', $fields);
                $order = $table === 'media_shares' ? ' ORDER BY rowid' : '';
                $rows = $sqlite->query("SELECT * FROM $table$order");
                $placeholders = implode(',', array_fill(0, count($columns), '?'));
                $insert = $mysql->prepare("INSERT INTO $table ($fields) VALUES ($placeholders)");
                $totals[$table] = 0;
                while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                    $insert->execute(array_map(static fn(string $col) => $row[$col] ?? null, $columns));
                    $totals[$table]++;
                }
                $rows->closeCursor();
            }
            $mysql->commit();
            return $totals;
        } finally {
            if ($mysql !== null && $mysql->inTransaction()) $mysql->rollBack();
            $sqlite->rollBack();
        }
    }
}
