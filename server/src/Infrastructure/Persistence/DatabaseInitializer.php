<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Defaults;

class DatabaseInitializer
{
    /** Every table initialize() creates; `bin/migrate.php --check` verifies they exist. */
    public const TABLES = [
        'users', 'classes', 'activity', 'classification', 'limits', 'mappings', 'limit_config',
        'user_config', 'global_config', 'overrides', 'parents', 'parent_tokens', 'devices',
        'enrollment_tokens', 'uninstall_codes', 'device_accounts', 'request_nonces', 'rx_batches', 'login_attempts',
        'audit_log', 'sessions', 'alerts', 'metrics_http', 'metrics_events',
    ];

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function initialize(): void
    {
        $this->connection->rawQuery('SET default_storage_engine=INNODB');
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS users ('
            . 'id VARCHAR(32) NOT NULL, '
            . 'total_limit_id INT DEFAULT NULL, '
            . 'last_error VARCHAR(10240) DEFAULT "", '
            . 'acked_error CHAR(15) DEFAULT "", '
            . 'PRIMARY KEY (id) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS classes ('
            . 'id INT NOT NULL AUTO_INCREMENT, '
            . 'name VARCHAR(256) NOT NULL, '
            . 'PRIMARY KEY (id) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS activity ('
            . 'user VARCHAR(32) NOT NULL, '
            . 'seq INT UNSIGNED NOT NULL, '
            . 'from_ts BIGINT NOT NULL, '
            . 'to_ts BIGINT NOT NULL, '
            . 'class_id INT NOT NULL, '
            . 'title VARCHAR(256) NOT NULL, '
            . 'hostname VARCHAR(256) DEFAULT NULL, '
            . 'device_id INT DEFAULT NULL, '
            . 'process VARCHAR(128) DEFAULT NULL, '
            . 'path VARCHAR(512) DEFAULT NULL, '
            . 'url VARCHAR(2048) DEFAULT NULL, '
            . 'PRIMARY KEY (user, title, from_ts), '
            . 'FOREIGN KEY (user) REFERENCES users(id) ON DELETE CASCADE, '
            . 'FOREIGN KEY (class_id) REFERENCES classes(id) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        if ($this->connection->queryFirstRow(
            'SELECT 1 FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'activity\' AND COLUMN_NAME = \'hostname\''
        ) === null) {
            $this->connection->rawQuery('ALTER TABLE activity ADD COLUMN hostname VARCHAR(256) DEFAULT NULL');
        }
        // The PC a window was seen on. No foreign key: history outlives a removed device.
        if ($this->connection->queryFirstRow(
            'SELECT 1 FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'activity\' AND COLUMN_NAME = \'device_id\''
        ) === null) {
            $this->connection->rawQuery('ALTER TABLE activity ADD COLUMN device_id INT DEFAULT NULL');
        }
        // The program a window belongs to and, for a browser, the page it showed.
        foreach (['process' => 128, 'path' => 512, 'url' => 2048] as $column => $size) {
            if ($this->connection->queryFirstRow(
                'SELECT 1 FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'activity\' AND COLUMN_NAME = %s',
                $column
            ) === null) {
                $this->connection->rawQuery("ALTER TABLE activity ADD COLUMN $column VARCHAR($size) DEFAULT NULL");
            }
        }
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS classification ('
            . 'id INT NOT NULL AUTO_INCREMENT, '
            . 'class_id INT NOT NULL, '
            . 'priority INT NOT NULL, '
            . 're VARCHAR(1024) NOT NULL, '
            . 'kind VARCHAR(8) NOT NULL DEFAULT \'title\', '
            . 'PRIMARY KEY (id), '
            . 'FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        if ($this->connection->queryFirstRow(
            'SELECT 1 FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'classification\' AND COLUMN_NAME = \'kind\''
        ) === null) {
            $this->connection->rawQuery("ALTER TABLE classification ADD COLUMN kind VARCHAR(8) NOT NULL DEFAULT 'title'");
        }
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS limits ('
            . 'id INT NOT NULL AUTO_INCREMENT, '
            . 'user VARCHAR(32) NOT NULL, '
            . 'name VARCHAR(256) NOT NULL, '
            . 'PRIMARY KEY (id), '
            . 'FOREIGN KEY (user) REFERENCES users(id) ON DELETE CASCADE '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS mappings ('
            . 'class_id INT NOT NULL, '
            . 'limit_id INT NOT NULL, '
            . 'PRIMARY KEY (class_id, limit_id), '
            . 'FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE, '
            . 'FOREIGN KEY (limit_id) REFERENCES limits(id) ON DELETE CASCADE '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS limit_config ('
            . 'limit_id INT NOT NULL, '
            . 'k VARCHAR(100) NOT NULL, '
            . 'v VARCHAR(200) NOT NULL, '
            . 'PRIMARY KEY (limit_id, k), '
            . 'FOREIGN KEY (limit_id) REFERENCES limits(id) ON DELETE CASCADE '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS user_config ('
            . 'user VARCHAR(32) NOT NULL, '
            . 'k VARCHAR(100) NOT NULL, '
            . 'v VARCHAR(200) NOT NULL, '
            . 'PRIMARY KEY (user, k), '
            . 'FOREIGN KEY (user) REFERENCES users(id) ON DELETE CASCADE '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS global_config ('
            . 'k VARCHAR(100) NOT NULL, '
            . 'v VARCHAR(200) NOT NULL, '
            . 'PRIMARY KEY (k) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS overrides ('
            . 'user VARCHAR(32) NOT NULL, '
            . 'date DATE NOT NULL, '
            . 'limit_id INT NOT NULL, '
            . 'unlocked BOOL, '
            . 'minutes INT, '
            . 'slots VARCHAR(200), '
            . 'PRIMARY KEY (user, date, limit_id), '
            . 'FOREIGN KEY (user) REFERENCES users(id) ON DELETE CASCADE, '
            . 'FOREIGN KEY (limit_id) REFERENCES limits(id) ON DELETE CASCADE '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS parents ('
            . 'id INT NOT NULL AUTO_INCREMENT, '
            . 'username VARCHAR(64) NOT NULL, '
            . 'password_hash VARCHAR(255) NOT NULL, '
            . 'created_at BIGINT NOT NULL, '
            . 'PRIMARY KEY (id), '
            . 'UNIQUE KEY parents_username (username) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // Parent access tokens for the API: only the SHA-256 hash of the secret is stored.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS parent_tokens ('
            . 'id INT NOT NULL AUTO_INCREMENT, '
            . 'parent_id INT NOT NULL, '
            . 'name VARCHAR(64) NOT NULL, '
            . 'level VARCHAR(8) NOT NULL, '
            . 'token_hash CHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL, '
            . 'created_at BIGINT NOT NULL, '
            . 'expires_at BIGINT NOT NULL, '
            . 'last_used_at BIGINT DEFAULT NULL, '
            . 'revoked_at BIGINT DEFAULT NULL, '
            . 'PRIMARY KEY (id), '
            . 'UNIQUE KEY parent_tokens_hash (token_hash), '
            . 'FOREIGN KEY (parent_id) REFERENCES parents(id) ON DELETE CASCADE '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // Household-level devices (docs/api/v1.md section 2). A row is created when a parent adds a
        // device (public_key NULL = pending); /v1/enroll fills the key. Keys are case-sensitive
        // base64url, hence the binary collation. default_user_id is the interim child mapping
        // used until P1-6 (account mapping) exists.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS devices ('
            . 'id INT NOT NULL AUTO_INCREMENT, '
            . 'name VARCHAR(100) NOT NULL, '
            . 'public_key VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_bin DEFAULT NULL, '
            . 'default_user_id VARCHAR(32) DEFAULT NULL, '
            . 'created_at BIGINT NOT NULL, '
            . 'enrolled_at BIGINT DEFAULT NULL, '
            . 'last_seen_at BIGINT DEFAULT NULL, '
            . 'revoked_at BIGINT DEFAULT NULL, '
            . 'PRIMARY KEY (id), '
            . 'UNIQUE KEY devices_public_key (public_key), '
            . 'FOREIGN KEY (default_user_id) REFERENCES users(id) ON DELETE SET NULL '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // The client reports its version with every request (X-WYT-Client-Version); older databases get the column here.
        if ($this->connection->queryFirstRow(
            'SELECT 1 FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'devices\' AND COLUMN_NAME = \'client_version\''
        ) === null) {
            $this->connection->rawQuery('ALTER TABLE devices ADD COLUMN client_version VARCHAR(32) DEFAULT NULL');
        }
        // The version a parent approved for the PC to install by itself.
        if ($this->connection->queryFirstRow(
            'SELECT 1 FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'devices\' AND COLUMN_NAME = \'update_version\''
        ) === null) {
            $this->connection->rawQuery('ALTER TABLE devices ADD COLUMN update_version VARCHAR(32) DEFAULT NULL');
        }
        // One-time enrollment tokens: only the SHA-256 hash is stored; used_at burns the token.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS enrollment_tokens ('
            . 'token_hash CHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL, '
            . 'device_id INT NOT NULL, '
            . 'created_at BIGINT NOT NULL, '
            . 'expires_at BIGINT NOT NULL, '
            . 'used_at BIGINT DEFAULT NULL, '
            . 'PRIMARY KEY (token_hash), '
            . 'FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // Parent-issued uninstall codes (P3-12.6): one row per device, only the hash is stored.
        // Redeeming one revokes the device; failed_attempts burns the code after too many guesses.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS uninstall_codes ('
            . 'device_id INT NOT NULL, '
            . 'code_hash CHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL, '
            . 'created_at BIGINT NOT NULL, '
            . 'expires_at BIGINT NOT NULL, '
            . 'failed_attempts INT NOT NULL DEFAULT 0, '
            . 'used_at BIGINT DEFAULT NULL, '
            . 'PRIMARY KEY (device_id), '
            . 'FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // Windows accounts seen on a device (docs/api/v1.md section 2). The child is resolved from
        // (device, SID); user_id is NULL until a parent decides. mode: tracked (user_id set),
        // untracked (parent, not recorded) or unassigned (new, waiting for a decision). SIDs are
        // stored exactly as sent (binary collation). Removing a child sets user_id to NULL, which
        // the entity then treats as unassigned. CREATE IF NOT EXISTS is also the upgrade path.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS device_accounts ('
            . 'id INT NOT NULL AUTO_INCREMENT, '
            . 'device_id INT NOT NULL, '
            . 'windows_sid VARCHAR(184) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL, '
            . 'windows_name VARCHAR(256) CHARACTER SET utf8mb4 NOT NULL DEFAULT \'\', '
            . 'user_id VARCHAR(32) DEFAULT NULL, '
            . 'mode ENUM(\'tracked\', \'untracked\', \'unassigned\') NOT NULL DEFAULT \'unassigned\', '
            . 'first_seen_at BIGINT NOT NULL, '
            . 'last_seen_at BIGINT NOT NULL, '
            . 'PRIMARY KEY (id), '
            . 'UNIQUE KEY device_accounts_device_sid (device_id, windows_sid), '
            . 'KEY device_accounts_user (user_id), '
            . 'KEY device_accounts_mode (mode, first_seen_at), '
            . 'FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE, '
            . 'FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // Request nonces seen inside the 5 minute window (docs/api/v1.md section 3.3 step 5).
        // device_id 0 is used for /v1/enroll, which has no device yet. No foreign key on purpose:
        // rows expire on their own and must not block device deletion or slow the hot path.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS request_nonces ('
            . 'device_id INT NOT NULL, '
            . 'nonce VARCHAR(86) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL, '
            . 'expires_at BIGINT NOT NULL, '
            . 'PRIMARY KEY (device_id, nonce), '
            . 'KEY request_nonces_expires (expires_at) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // Idempotency keys of /v1/rx batches (docs/api/v1.md section 4.3): a replayed batch is
        // recognised and not recorded twice. Scoped per device; pruned after the retention window.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS rx_batches ('
            . 'device_id INT NOT NULL, '
            . 'idempotency_key VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL, '
            . 'expires_at BIGINT NOT NULL, '
            . 'PRIMARY KEY (device_id, idempotency_key), '
            . 'KEY rx_batches_expires (expires_at) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // Failed sign-ins, for the login lockout. CREATE IF NOT EXISTS is also the upgrade path.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS login_attempts ('
            . 'id BIGINT NOT NULL AUTO_INCREMENT, '
            . 'username VARCHAR(64) NOT NULL, '
            . 'ip VARCHAR(45) NOT NULL, '
            . 'attempted_at BIGINT NOT NULL, '
            . 'PRIMARY KEY (id), '
            . 'KEY login_attempts_lookup (username, ip, attempted_at), '
            . 'KEY login_attempts_time (attempted_at) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // Parent activity log. No foreign key: entries must outlive a removed parent.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS audit_log ('
            . 'id BIGINT NOT NULL AUTO_INCREMENT, '
            . 'parent_id INT DEFAULT NULL, '
            . 'action VARCHAR(64) NOT NULL, '
            . 'subject VARCHAR(255) NOT NULL DEFAULT "", '
            . 'detail TEXT NOT NULL, '
            . 'created_at BIGINT NOT NULL, '
            . 'PRIMARY KEY (id), '
            . 'KEY audit_log_created (created_at) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // The access token that acted (NULL = web UI). No foreign key, for the same reason.
        if ($this->connection->queryFirstRow(
            'SELECT 1 FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'audit_log\' AND COLUMN_NAME = \'token_id\''
        ) === null) {
            $this->connection->rawQuery('ALTER TABLE audit_log ADD COLUMN token_id INT DEFAULT NULL');
        }
        // PHP sessions for SESSION_DRIVER=database (stateless replicas). id is the PHP session id
        // (case-sensitive); expired rows are removed by the prune job.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS sessions ('
            . 'id VARCHAR(128) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL, '
            . 'data MEDIUMBLOB NOT NULL, '
            . 'expires_at BIGINT NOT NULL, '
            . 'PRIMARY KEY (id), '
            . 'KEY sessions_expires (expires_at) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // Raised alerts. condition_key is unique: re-evaluating a condition that already raised an
        // alert (same limit and day, same device outage) is a no-op, so evaluation is idempotent
        // and cheap (one INSERT IGNORE). emailed_at NULL = still to be sent by bin/evaluate-alerts.php.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS alerts ('
            . 'id BIGINT NOT NULL AUTO_INCREMENT, '
            . 'type VARCHAR(32) NOT NULL, '
            . 'condition_key VARCHAR(190) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL, '
            . 'message VARCHAR(512) NOT NULL, '
            . 'created_at BIGINT NOT NULL, '
            . 'acknowledged_at BIGINT DEFAULT NULL, '
            . 'emailed_at BIGINT DEFAULT NULL, '
            . 'PRIMARY KEY (id), '
            . 'UNIQUE KEY alerts_condition (condition_key), '
            . 'KEY alerts_created (created_at) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        // ntfy channel marker, independent of emailed_at (NULL = still to be pushed). Existing rows
        // get NULL, which is harmless: only alerts younger than 24 h are ever pushed.
        if ($this->connection->queryFirstRow(
            'SELECT 1 FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'alerts\' AND COLUMN_NAME = \'pushed_at\''
        ) === null) {
            $this->connection->rawQuery('ALTER TABLE alerts ADD COLUMN pushed_at BIGINT DEFAULT NULL');
        }
        // P5-1 metrics, shared by every replica (see MetricsStore). Bounded size, no personal data.
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS metrics_http ('
            . 'route_group VARCHAR(32) NOT NULL, '
            . 'status_class CHAR(3) NOT NULL, '
            . 'bucket TINYINT UNSIGNED NOT NULL, '
            . 'hits BIGINT UNSIGNED NOT NULL DEFAULT 0, '
            . 'sum_us BIGINT UNSIGNED NOT NULL DEFAULT 0, '
            . 'PRIMARY KEY (route_group, status_class, bucket) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->connection->rawQuery(
            'CREATE TABLE IF NOT EXISTS metrics_events ('
            . 'name VARCHAR(32) NOT NULL, '
            . 'hits BIGINT UNSIGNED NOT NULL DEFAULT 0, '
            . 'PRIMARY KEY (name) '
            . ') '
            . SchemaDefaults::TABLE_SUFFIX);
        $this->removeLegacyTotalLimitTriggers();
        $this->insertDefaultRows();
    }

    /**
     * Tables from self::TABLES that do not exist yet (read-only; used by `migrate.php --check`).
     *
     * @return string[]
     */
    public function missingTables(): array
    {
        $existing = array_map('strtolower', $this->connection->tableList());
        return array_values(array_diff(self::TABLES, $existing));
    }

    private function removeLegacyTotalLimitTriggers(): void
    {
        $triggers = $this->connection->query(
            "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS "
            . "WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'total_limit_%'"
        );
        foreach ($triggers as $row) {
            $triggerName = str_replace('`', '``', $row['TRIGGER_NAME']);
            $this->connection->rawQuery('DROP TRIGGER IF EXISTS `' . $triggerName . '`');
        }
    }

    private function insertDefaultRows(): void
    {
        $this->connection->insertIgnore('classes', [
            'id' => Defaults::DEFAULT_CLASS_ID,
            'name' => Defaults::DEFAULT_CLASS_NAME,
        ]);
        $this->connection->insertIgnore('global_config', [
            'k' => Defaults::TOTAL_LIMIT_NAME_CONFIG_KEY,
            'v' => Defaults::TOTAL_LIMIT_NAME,
        ]);
        $this->connection->insertIgnore('global_config', [
            'k' => Defaults::TOTAL_LIMIT_MINUTES_DAY_CONFIG_KEY,
            'v' => Defaults::DEFAULT_TOTAL_LIMIT_MINUTES_DAY,
        ]);
        $this->connection->insertIgnore('classification', [
            'id' => Defaults::DEFAULT_CLASSIFICATION_ID,
            'class_id' => Defaults::DEFAULT_CLASS_ID,
            'priority' => SchemaDefaults::MIN_SIGNED_INT,
            're' => '()',
        ]);
    }
}
