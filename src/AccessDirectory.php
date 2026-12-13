<?php
declare(strict_types=1);

final class AccessDirectory
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') return;

        $db->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS user_profiles (
                user_id INTEGER PRIMARY KEY, full_name TEXT NOT NULL,
                email TEXT NOT NULL, mobile TEXT NOT NULL, whatsapp TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS access_groups (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE
            );
            CREATE TABLE IF NOT EXISTS access_group_users (
                group_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
                PRIMARY KEY (group_id, user_id)
            );
            CREATE TABLE IF NOT EXISTS group_locations (location_id TEXT PRIMARY KEY);
            CREATE TABLE IF NOT EXISTS access_group_locations (
                group_id INTEGER NOT NULL, location_id TEXT NOT NULL,
                PRIMARY KEY (group_id, location_id)
            );
            CREATE INDEX IF NOT EXISTS access_memberships_by_user ON access_group_users(user_id);
            CREATE INDEX IF NOT EXISTS access_grants_by_location ON access_group_locations(location_id);
            SQL);
    }

    public function groups(): array
    {
        $rows = $this->db->query('SELECT id, name FROM access_groups ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'name' => $row['name']], $rows);
    }

    public function saveGroup(?int $id, string $name): void
    {
        if ($name === '' || strlen($name) > 100) {
            throw new FileManagerException('Informe um nome de grupo de até 100 bytes.', 400);
        }
        try {
            if ($id === null) {
                $this->db->prepare('INSERT INTO access_groups (name) VALUES (?)')->execute([$name]);
            } else {
                $this->db->prepare('UPDATE access_groups SET name = ? WHERE id = ?')->execute([$name, $id]);
            }
        } catch (PDOException $e) {
            if (in_array((int)($e->errorInfo[1] ?? 0), [19, 1062], true)) {
                throw new FileManagerException('Já existe um grupo com esse nome.', 409);
            }
            throw $e;
        }
    }

    public function profiles(): array
    {
        $profiles = [];
        $rows = $this->db->query('SELECT * FROM user_profiles')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $profiles[$row['user_id']] = array_intersect_key($row, array_flip(['full_name', 'email', 'mobile', 'whatsapp']));
        }
        foreach ($this->db->query('SELECT group_id, user_id FROM access_group_users')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $profiles[$row['user_id']]['groupIds'][] = (int)$row['group_id'];
        }
        return $profiles;
    }

    public function profile(int $user): array
    {
        $st = $this->db->prepare('SELECT full_name, email, mobile, whatsapp FROM user_profiles WHERE user_id = ?');
        $st->execute([$user]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function saveContact(int $user, array $profile): void
    {
        $this->db->beginTransaction();
        try {
            $this->replaceContact($user, $profile);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function replaceContact(int $user, array $profile): void
    {
        $this->db->prepare('DELETE FROM user_profiles WHERE user_id = ?')->execute([$user]);
        $this->db->prepare('INSERT INTO user_profiles (user_id, full_name, email, mobile, whatsapp) VALUES (?, ?, ?, ?, ?)')
            ->execute([$user, $profile['full_name'], $profile['email'], $profile['mobile'], $profile['whatsapp']]);
    }

    private function ensureAvatarTable(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS user_avatars (user_id BIGINT PRIMARY KEY, image MEDIUMTEXT NOT NULL)'
        );
    }

    public function avatar(int $user): ?string
    {
        $this->ensureAvatarTable();
        $st = $this->db->prepare('SELECT image FROM user_avatars WHERE user_id = ?');
        $st->execute([$user]);
        $image = $st->fetchColumn();
        return $image === false ? null : $image;
    }

    public function saveAvatar(int $user, ?string $image): void
    {
        $this->ensureAvatarTable();
        if ($image === null) {
            $this->db->prepare('DELETE FROM user_avatars WHERE user_id = ?')->execute([$user]);
            return;
        }
        // REPLACE é compatível com SQLite e MySQL e atualiza a imagem em uma operação.
        $this->db->prepare('REPLACE INTO user_avatars (user_id, image) VALUES (?, ?)')->execute([$user, $image]);
    }

    public function saveProfile(int $user, array $profile, array $groups): void
    {
        $this->db->beginTransaction();
        try {
            $this->replaceContact($user, $profile);
            $this->db->prepare('DELETE FROM access_group_users WHERE user_id = ?')->execute([$user]);
            $insert = $this->db->prepare('INSERT INTO access_group_users (group_id, user_id) VALUES (?, ?)');
            foreach ($groups as $group) $insert->execute([$group, $user]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function locationScopes(?int $user): array
    {
        $st = $this->db->prepare(
            'SELECT scoped.location_id, MAX(CASE WHEN membership.user_id IS NULL THEN 0 ELSE 1 END) AS allowed
             FROM group_locations scoped
             LEFT JOIN access_group_locations grant_row ON grant_row.location_id = scoped.location_id
             LEFT JOIN access_group_users membership ON membership.group_id = grant_row.group_id
                 AND membership.user_id = ?
             GROUP BY scoped.location_id'
        );
        $st->execute([$user]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function groupGrants(): array
    {
        return $this->db->query('SELECT group_id, location_id FROM access_group_locations')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function restrictLocation(string $location): void
    {
        $scope = $this->db->prepare(
            'INSERT INTO group_locations (location_id)
             SELECT ? WHERE NOT EXISTS (SELECT 1 FROM group_locations WHERE location_id = ?)'
        );
        $scope->execute([$location, $location]);
    }

    public function clearLocation(string $location): void
    {
        $this->db->prepare('DELETE FROM access_group_locations WHERE location_id = ?')->execute([$location]);
        $this->db->prepare('DELETE FROM group_locations WHERE location_id = ?')->execute([$location]);
    }

    public function setGroupLocations(int $group, array $locations): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM access_group_locations WHERE group_id = ?')->execute([$group]);
            $grant = $this->db->prepare('INSERT INTO access_group_locations (group_id, location_id) VALUES (?, ?)');
            foreach ($locations as $location) {
                $this->restrictLocation($location);
                $grant->execute([$group, $location]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
