<?php

namespace Core;

use App\Models\Setting;

class Migrator
{
    public const SCHEMA_REVISION = '1.3.4';

    /**
     * FTP / ZIP ile yeni sürüm dosyaları üzerine yazıldığında
     * veritabanı şemasını ve yeni ayar anahtarlarını veri kaybı olmadan
     * otomatik olarak yükseltir.
     */
    public static function checkAndUpgrade(string $targetVersion, bool $force = false, bool $throwOnError = false): bool
    {
        $cachedVersion = trim((string) setting('db_version', '0.0.0'));
        if ($cachedVersion === '') {
            $cachedVersion = '0.0.0';
        }
        $cachedRevision = trim((string) setting('db_schema_revision', ''));

        if (!$force && version_compare($cachedVersion, $targetVersion, '>=') && $cachedRevision === self::SCHEMA_REVISION) {
            return true;
        }

        $lockDir = BVLOG_ROOT . '/storage/cache';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }

        $lockHandle = @fopen($lockDir . '/migrator.lock', 'c+');
        if (is_resource($lockHandle)) {
            @flock($lockHandle, LOCK_EX);
        }

        try {
            $pdo = Database::getInstance();

            // Önbelleği atlayarak doğrudan veritabanından güncel sürüm ve şema revizyonunu oku
            $liveVersion = '0.0.0';
            $liveRevision = '';
            try {
                $stmt = $pdo->query("SELECT key_name, value FROM settings WHERE key_name IN ('db_version', 'db_schema_revision')");
                if ($stmt !== false) {
                    while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                        $key = (string) ($row['key_name'] ?? '');
                        $val = trim((string) ($row['value'] ?? ''));
                        if ($key === 'db_version' && $val !== '') {
                            $liveVersion = $val;
                        } elseif ($key === 'db_schema_revision') {
                            $liveRevision = $val;
                        }
                    }
                }
            } catch (\PDOException $e) {
                if ($e->getCode() !== '42S02') {
                    throw $e;
                }
            }

            if (!$force && version_compare($liveVersion, $targetVersion, '>=') && $liveRevision === self::SCHEMA_REVISION) {
                if ($cachedVersion !== $liveVersion || $cachedRevision !== $liveRevision) {
                    Setting::clearCache();
                }
                return true;
            }

            // 1. Yeni eklenen tablolar varsa idempotent olarak (CREATE TABLE IF NOT EXISTS) oluştur
            $schemaFile = BVLOG_ROOT . '/schema.sql';
            if (is_file($schemaFile)) {
                $sql = (string) file_get_contents($schemaFile);
                $statements = self::splitSqlStatements($sql);
                if ($statements !== []) {
                    try {
                        foreach ($statements as $statement) {
                            $pdo->exec($statement);
                        }
                    } finally {
                        try {
                            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                        } catch (\Throwable $ignore) {
                        }
                    }
                }
            }

            // 2. Kademeli sürüm göçleri ve şema bütünlüğü onarımı
            $repairSchema = $force || ($liveRevision !== self::SCHEMA_REVISION);
            self::runVersionedMigrations($pdo, $liveVersion, $repairSchema);

            // 3. Yalnızca tüm adımlar hatasız tamamlandığında sürüm ve revizyonu kaydet
            $upsert = $pdo->prepare('INSERT INTO settings (key_name, value) VALUES (:k, :v) ON DUPLICATE KEY UPDATE value = :v2');
            $upsert->execute(['k' => 'db_version', 'v' => $targetVersion, 'v2' => $targetVersion]);
            $upsert->execute(['k' => 'db_schema_revision', 'v' => self::SCHEMA_REVISION, 'v2' => self::SCHEMA_REVISION]);

            Setting::clearCache();
            if (class_exists(Cache::class)) {
                Cache::flushAll(true);
            }

            return true;
        } catch (\Throwable $e) {
            self::logUpgradeError($e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            if ($throwOnError) {
                throw $e;
            }
            return false;
        } finally {
            if (is_resource($lockHandle)) {
                @flock($lockHandle, LOCK_UN);
                @fclose($lockHandle);
            }
        }
    }

    /**
     * SQL metnini tek tırnaklı string, çift tırnaklı string, backtick tanımlayıcı
     * ve yorum blokları dışındaki noktalı virgüllere göre güvenli biçimde böler.
     *
     * @return string[]
     */
    public static function splitSqlStatements(string $sql): array
    {
        if (str_starts_with($sql, "\xEF\xBB\xBF")) {
            $sql = substr($sql, 3);
        }

        $statements = [];
        $buffer = '';
        $length = strlen($sql);
        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inBacktick = false;

        for ($i = 0; $i < $length; $i++) {
            $ch = $sql[$i];
            $next = ($i + 1 < $length) ? $sql[$i + 1] : '';

            if ($inSingleQuote) {
                $buffer .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $buffer .= $next;
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($next === "'") {
                        $buffer .= $next;
                        $i++;
                    } else {
                        $inSingleQuote = false;
                    }
                }
                continue;
            }

            if ($inDoubleQuote) {
                $buffer .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $buffer .= $next;
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($next === '"') {
                        $buffer .= $next;
                        $i++;
                    } else {
                        $inDoubleQuote = false;
                    }
                }
                continue;
            }

            if ($inBacktick) {
                $buffer .= $ch;
                if ($ch === '`') {
                    if ($next === '`') {
                        $buffer .= $next;
                        $i++;
                    } else {
                        $inBacktick = false;
                    }
                }
                continue;
            }

            if ($ch === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }

            if ($ch === '#') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }

            if ($ch === '/' && $next === '*') {
                $i += 2;
                while ($i < $length) {
                    if ($sql[$i] === '*' && ($i + 1 < $length) && $sql[$i + 1] === '/') {
                        $i++;
                        break;
                    }
                    $i++;
                }
                if ($buffer !== '' && !ctype_space(substr($buffer, -1))) {
                    $buffer .= ' ';
                }
                continue;
            }

            if ($ch === "'") {
                $inSingleQuote = true;
                $buffer .= $ch;
                continue;
            }

            if ($ch === '"') {
                $inDoubleQuote = true;
                $buffer .= $ch;
                continue;
            }

            if ($ch === '`') {
                $inBacktick = true;
                $buffer .= $ch;
                continue;
            }

            if ($ch === ';') {
                $trimmed = trim($buffer);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        $trimmed = trim($buffer);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }

    private static function runVersionedMigrations(\PDO $pdo, string $fromVersion, bool $repairSchema = false): void
    {
        $runIntegrityPass = $repairSchema || version_compare($fromVersion, '1.3.4', '<');

        // 1.2.0: CV yetenek kategorileri ve eski category sütunundan aktarım
        if ($runIntegrityPass || version_compare($fromVersion, '1.2.0', '<')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `cv_skill_categories` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `name` VARCHAR(100) NOT NULL,
                `display_order` INT DEFAULT 0,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            self::addColumnIfNotExists($pdo, 'cv_skills', 'category_id', 'INT NULL AFTER id');
            self::addIndexIfNotExists($pdo, 'cv_skills', 'idx_cv_skills_category_id', 'category_id');

            try {
                $stmt = $pdo->query("SELECT DISTINCT category FROM cv_skills WHERE category IS NOT NULL AND category != '' AND (category_id IS NULL OR category_id = 0)");
                $distinct = $stmt ? $stmt->fetchAll(\PDO::FETCH_COLUMN) : [];
                $order = 1;
                foreach ($distinct as $catName) {
                    $catName = trim((string) $catName);
                    if ($catName === '') {
                        continue;
                    }
                    $find = $pdo->prepare("SELECT id FROM cv_skill_categories WHERE name = :name LIMIT 1");
                    $find->execute(['name' => $catName]);
                    $catId = $find->fetchColumn();
                    if (!$catId) {
                        $ins = $pdo->prepare("INSERT INTO cv_skill_categories (name, display_order) VALUES (:name, :ord)");
                        $ins->execute(['name' => $catName, 'ord' => $order++]);
                        $catId = $pdo->lastInsertId();
                    }
                    $upd = $pdo->prepare("UPDATE cv_skills SET category_id = :cid WHERE category = :cname AND (category_id IS NULL OR category_id = 0)");
                    $upd->execute(['cid' => $catId, 'cname' => $catName]);
                }
            } catch (\PDOException $e) {
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                if ($e->getCode() !== '42S22' && $driverCode !== 1054) {
                    throw $e;
                }
            }
        }

        // 1.3.0: Zamanlanmış yazılar, cron_token ve çoklu kategori tablosu
        if ($runIntegrityPass || version_compare($fromVersion, '1.3.0', '<')) {
            $colStmt = $pdo->prepare(
                "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'status' LIMIT 1"
            );
            $colStmt->execute();
            $colType = strtolower((string) $colStmt->fetchColumn());
            if ($colType !== '' && !str_contains($colType, "'scheduled'")) {
                $pdo->exec("ALTER TABLE `posts` MODIFY COLUMN `status` ENUM('published', 'draft', 'scheduled') DEFAULT 'published'");
            }

            $stmtToken = $pdo->prepare("SELECT value FROM settings WHERE key_name = 'cron_token' LIMIT 1");
            $stmtToken->execute();
            $existingToken = $stmtToken->fetchColumn();
            if ($existingToken === false || trim((string) $existingToken) === '') {
                $newToken = bin2hex(random_bytes(24));
                $insToken = $pdo->prepare("INSERT INTO settings (key_name, value) VALUES ('cron_token', :val) ON DUPLICATE KEY UPDATE value = :val2");
                $insToken->execute(['val' => $newToken, 'val2' => $newToken]);
            }

            $pdo->exec("CREATE TABLE IF NOT EXISTS `post_categories` (
                `post_id` INT NOT NULL,
                `category_id` INT NOT NULL,
                `sort_order` INT DEFAULT 1,
                PRIMARY KEY (`post_id`, `category_id`),
                FOREIGN KEY (`post_id`) REFERENCES `posts`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`category_id`) REFERENCES `categories`(`id`) ON DELETE CASCADE,
                INDEX `idx_post_categories_cat` (`category_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("INSERT IGNORE INTO `post_categories` (`post_id`, `category_id`, `sort_order`)
                        SELECT p.`id`, p.`category_id`, 1
                        FROM `posts` p
                        INNER JOIN `categories` c ON c.`id` = p.`category_id`
                        WHERE p.`category_id` IS NOT NULL AND p.`category_id` > 0");
        }

        // 1.3.1: Önbellek ayarları (cache_default_ttl yazım hatası düzeltmesi dahil)
        if ($runIntegrityPass || version_compare($fromVersion, '1.3.1', '<')) {
            $pdo->exec("INSERT IGNORE INTO `settings` (`key_name`, `value`) VALUES ('cache_enabled', '1')");

            $ttlCheck = $pdo->prepare("SELECT value FROM settings WHERE key_name = 'cache_ttl' LIMIT 1");
            $ttlCheck->execute();
            if ($ttlCheck->fetchColumn() === false) {
                $legacyTtlStmt = $pdo->prepare("SELECT value FROM settings WHERE key_name = 'cache_default_ttl' LIMIT 1");
                $legacyTtlStmt->execute();
                $legacyTtl = $legacyTtlStmt->fetchColumn();
                $seedTtl = ($legacyTtl !== false && is_numeric($legacyTtl) && (int) $legacyTtl > 0)
                    ? (string) (int) $legacyTtl
                    : '3600';
                $insTtl = $pdo->prepare("INSERT IGNORE INTO `settings` (`key_name`, `value`) VALUES ('cache_ttl', :ttl)");
                $insTtl->execute(['ttl' => $seedTtl]);
            }
        }

        // 1.3.2+: Şifre sıfırlama tablosu, okuma süresi ve tam metin indeksi
        if ($runIntegrityPass || version_compare($fromVersion, '1.3.2', '<')) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `password_resets` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL,
                `token_hash` CHAR(64) NOT NULL,
                `expires_at` DATETIME NOT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_password_resets_hash` (`token_hash`),
                KEY `idx_password_resets_user` (`user_id`),
                CONSTRAINT `fk_password_resets_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $readingAdded = self::addColumnIfNotExists($pdo, 'posts', 'reading_minutes', 'SMALLINT UNSIGNED NOT NULL DEFAULT 1');
            if ($readingAdded || version_compare($fromVersion, '1.3.2', '<')) {
                $pdo->exec('UPDATE posts SET reading_minutes = GREATEST(1, CEILING(CHAR_LENGTH(`content`) / 1200)), updated_at = updated_at');
            }

            self::addFulltextIfNotExists($pdo, 'posts', 'ft_posts_search', 'title, summary, content');
        }

        // 1.3.4: schema.sql içindeki eksik performans indekslerini idempotent olarak tamamla
        if ($runIntegrityPass) {
            self::addIndexIfNotExists($pdo, 'posts', 'idx_posts_status_published', 'status, published_at');
            self::addIndexIfNotExists($pdo, 'media', 'idx_media_created', 'created_at');
            self::addIndexIfNotExists($pdo, 'comments', 'idx_comments_post', 'post_id, status');
        }
    }

    public static function addColumnIfNotExists(\PDO $pdo, string $table, string $column, string $definition): bool
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            throw new \InvalidArgumentException('Invalid table or column identifier.');
        }

        $stmt = $pdo->prepare(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col LIMIT 1"
        );
        $stmt->execute(['tbl' => $table, 'col' => $column]);
        if ($stmt->fetch()) {
            return false;
        }

        try {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            return true;
        } catch (\PDOException $e) {
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($e->getCode() === '42S21' || $driverCode === 1060) {
                return false;
            }
            throw $e;
        }
    }

    public static function addIndexIfNotExists(\PDO $pdo, string $table, string $indexName, string $columnsSql): bool
    {
        $safeColumnsSql = self::parseIndexColumns($columnsSql);
        if (self::indexExists($pdo, $table, $indexName)) {
            return false;
        }

        try {
            $pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$safeColumnsSql})");
            return true;
        } catch (\PDOException $e) {
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if (
                $driverCode === 1061
                || ($e->getCode() === '42000' && ($driverCode === 1061 || str_contains(strtolower($e->getMessage()), 'duplicate key')))
            ) {
                return false;
            }
            throw $e;
        }
    }

    private static function addFulltextIfNotExists(\PDO $pdo, string $table, string $indexName, string $columnsSql): bool
    {
        $safeColumnsSql = self::parseIndexColumns($columnsSql);
        if (self::indexExists($pdo, $table, $indexName)) {
            return false;
        }

        try {
            $pdo->exec("ALTER TABLE `{$table}` ADD FULLTEXT INDEX `{$indexName}` ({$safeColumnsSql})");
            return true;
        } catch (\PDOException $e) {
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            // Motor FULLTEXT desteklemiyorsa (1214) veya eşzamanlı istek zaten eklediyse (1061) LIKE yedeğiyle devam et
            if ($driverCode === 1061 || $driverCode === 1214) {
                return false;
            }
            self::logUpgradeError('FULLTEXT index creation skipped (' . $indexName . '): ' . $e->getMessage());
            return false;
        }
    }

    private static function indexExists(\PDO $pdo, string $table, string $indexName): bool
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $indexName)) {
            throw new \InvalidArgumentException('Invalid table or index identifier.');
        }

        $stmt = $pdo->prepare(
            "SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND INDEX_NAME = :idx LIMIT 1"
        );
        $stmt->execute(['tbl' => $table, 'idx' => $indexName]);
        return (bool) $stmt->fetch();
    }

    private static function parseIndexColumns(string $columnsSql): string
    {
        $cols = array_map(static function (string $part): string {
            $part = trim($part);
            if (preg_match('/^`?([A-Za-z0-9_]+)`?(\(\d+\))?$/', $part, $m)) {
                return '`' . $m[1] . '`' . ($m[2] ?? '');
            }
            throw new \InvalidArgumentException('Invalid index column specification.');
        }, explode(',', $columnsSql));

        return implode(', ', $cols);
    }

    private static function logUpgradeError(string $message): void
    {
        $logDir = BVLOG_ROOT . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }

        $line = '[' . date('Y-m-d H:i:s') . '] Upgrade Error: ' . $message . PHP_EOL;
        $written = @file_put_contents($logDir . '/upgrade.log', $line, FILE_APPEND);
        if ($written === false) {
            @error_log(trim($line));
        }
    }
}
