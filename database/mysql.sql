-- Execute em um banco MySQL previamente selecionado.
CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(255) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    is_admin BOOLEAN NOT NULL DEFAULT FALSE,
    quota_bytes BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS storage_connections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(128) NOT NULL,
    provider VARCHAR(32) NOT NULL,
    endpoint VARCHAR(2048) NULL,
    options JSON NULL,
    credentials_encrypted BLOB NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS locations (
    id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    type VARCHAR(32) NOT NULL DEFAULT 'local',
    path TEXT NOT NULL,
    path_windows TEXT NULL,
    path_unix TEXT NULL,
    access ENUM('RO', 'RW') NOT NULL DEFAULT 'RO',
    shared BOOLEAN NOT NULL DEFAULT FALSE,
    userID BIGINT UNSIGNED NULL,
    limitKB BIGINT UNSIGNED NULL,
    ownerUserID BIGINT UNSIGNED NULL,
    connection_id BIGINT UNSIGNED NULL,
    options_json JSON NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (userID) REFERENCES users(id),
    FOREIGN KEY (ownerUserID) REFERENCES users(id),
    FOREIGN KEY (connection_id) REFERENCES storage_connections(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS folder_recipients (
    owner_id BIGINT UNSIGNED NOT NULL,
    location_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    relative_path VARBINARY(2600) NOT NULL,
    recipient_id BIGINT UNSIGNED NOT NULL,
    real_path TEXT NOT NULL,
    PRIMARY KEY (owner_id, location_id, relative_path, recipient_id),
    INDEX folder_recipients_by_recipient (recipient_id),
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS folder_icons (
    folder_path VARBINARY(3072) PRIMARY KEY,
    icon VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS media_shares (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    owner_id BIGINT UNSIGNED NOT NULL,
    title TEXT NOT NULL,
    items JSON NOT NULL,
    INDEX media_shares_by_owner (owner_id),
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_profiles (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    full_name VARCHAR(160) NOT NULL,
    email VARCHAR(254) NOT NULL,
    mobile VARCHAR(40) NOT NULL,
    whatsapp VARCHAR(40) NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_avatars (
    user_id BIGINT PRIMARY KEY,
    image MEDIUMTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS google_identities (
    user_id BIGINT PRIMARY KEY,
    subject VARCHAR(64) NOT NULL UNIQUE,
    picture VARCHAR(2048),
    use_picture INTEGER NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS microsoft_identities (
    user_id BIGINT PRIMARY KEY,
    subject VARCHAR(128) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cloud_connections (
    user_id BIGINT NOT NULL,
    provider VARCHAR(16) NOT NULL,
    credentials TEXT NOT NULL,
    PRIMARY KEY (user_id, provider)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS access_groups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) COLLATE utf8mb4_bin NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS access_group_users (
    group_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (group_id, user_id),
    INDEX access_memberships_by_user (user_id),
    FOREIGN KEY (group_id) REFERENCES access_groups(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_locations (
    location_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS access_rules (
    subject_type VARCHAR(8) NOT NULL,
    subject_id BIGINT NOT NULL,
    resource_type VARCHAR(8) NOT NULL,
    resource_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    decision VARCHAR(8) NOT NULL,
    PRIMARY KEY (subject_type, subject_id, resource_type, resource_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS access_group_locations (
    group_id BIGINT UNSIGNED NOT NULL,
    location_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (group_id, location_id),
    INDEX access_grants_by_location (location_id),
    FOREIGN KEY (group_id) REFERENCES access_groups(id) ON DELETE CASCADE,
    FOREIGN KEY (location_id) REFERENCES group_locations(location_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS music_tracks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            artist VARCHAR(180) NOT NULL, title VARCHAR(180) NOT NULL, album VARCHAR(180) NOT NULL,
            release_year SMALLINT UNSIGNED NULL, genre VARCHAR(100) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX music_artist_title (artist,title)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS music_assets (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, track_id BIGINT UNSIGNED NOT NULL,
            app VARCHAR(32) NOT NULL, filename VARCHAR(255) NOT NULL, folder TEXT NOT NULL,
            extension VARCHAR(12) NOT NULL, uploaded_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX music_app_track (app,track_id),
            FOREIGN KEY (track_id) REFERENCES music_tracks(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS music_youtube_assets (
    asset_id BIGINT UNSIGNED PRIMARY KEY,
    video_id CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    FOREIGN KEY (asset_id) REFERENCES music_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_totp (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    encrypted_secret VARCHAR(128) NOT NULL,
    last_step BIGINT NOT NULL,
    recovery_hashes JSON NOT NULL,
    failures INT NOT NULL DEFAULT 0,
    blocked_until BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS folder_group_recipients (
    owner_id BIGINT UNSIGNED NOT NULL,
    location_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    relative_path VARBINARY(2600) NOT NULL,
    group_id BIGINT UNSIGNED NOT NULL,
    real_path TEXT NOT NULL,
    PRIMARY KEY (owner_id, location_id, relative_path, group_id),
    INDEX folder_group_recipients_by_group (group_id),
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (group_id) REFERENCES access_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_status (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    deleted_at DATETIME NULL,
    session_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dav_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(100) NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    session_version BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX dav_tokens_by_user (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS remote_dav_mounts (
    id CHAR(31) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    server_id VARCHAR(64) NOT NULL,
    endpoint TEXT NOT NULL,
    credentials TEXT NOT NULL,
    INDEX remote_dav_mounts_by_owner (owner_id),
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


CREATE TABLE IF NOT EXISTS remote_ftp_mounts (
    id VARCHAR(64) PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    server_id VARCHAR(64) NOT NULL,
    endpoint_hash CHAR(64) NOT NULL,
    credentials TEXT NOT NULL,
    INDEX remote_ftp_mounts_by_owner (owner_id),
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
