<?php

declare(strict_types=1);

define('BVLOG_ROOT', dirname(__DIR__));
require_once BVLOG_ROOT . '/core/Autoloader.php';
Core\Autoloader::register();
require_once BVLOG_ROOT . '/core/Helpers.php';

use App\Models\Setting;
use Core\Migrator;

$failed = 0;

function check(bool $ok, string $label): void
{
    global $failed;
    if ($ok) {
        echo "ok  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL {$label}\n";
}

// 1. Sürüm tutarlılığı (config/app.php, package.json, README.md, index.php, cron.php, Migrator::SCHEMA_REVISION)
$expectedVersion = '1.3.4';
$appConfig = require BVLOG_ROOT . '/config/app.php';
check(($appConfig['version'] ?? null) === $expectedVersion, 'config/app.php version is 1.3.4');

$packageJson = json_decode((string) file_get_contents(BVLOG_ROOT . '/package.json'), true);
check(is_array($packageJson) && ($packageJson['version'] ?? null) === $expectedVersion, 'package.json version is 1.3.4');

$readme = (string) file_get_contents(BVLOG_ROOT . '/README.md');
check(str_contains($readme, 'S%C3%BCr%C3%BCm-v' . $expectedVersion) && !str_contains($readme, '1.3.3'), 'README.md version badge is 1.3.4');

$indexSrc = (string) file_get_contents(BVLOG_ROOT . '/index.php');
check(str_contains($indexSrc, "'" . $expectedVersion . "'") && !str_contains($indexSrc, "'1.3.3'"), 'index.php fallback version is 1.3.4');

$cronSrc = (string) file_get_contents(BVLOG_ROOT . '/cron.php');
check(str_contains($cronSrc, "'" . $expectedVersion . "'") && !str_contains($cronSrc, "'1.3.3'"), 'cron.php fallback version is 1.3.4');

$schemaRevision = defined(Migrator::class . '::SCHEMA_REVISION')
    ? constant(Migrator::class . '::SCHEMA_REVISION')
    : null;
check($schemaRevision === $expectedVersion, 'Core\\Migrator::SCHEMA_REVISION is 1.3.4');

// 2. Migrator::splitSqlStatements() davranışı
$hasSplitter = method_exists(Migrator::class, 'splitSqlStatements');
check($hasSplitter, 'Core\\Migrator::splitSqlStatements() method exists');

if ($hasSplitter) {
    $schemaSql = (string) file_get_contents(BVLOG_ROOT . '/schema.sql');
    /** @var callable $splitter */
    $splitter = [Migrator::class, 'splitSqlStatements'];
    $statements = $splitter($schemaSql);

    check(is_array($statements) && count($statements) > 10, 'splitSqlStatements() splits schema.sql into > 10 statements');

    $lastStatement = is_array($statements) && $statements !== [] ? (string) end($statements) : '';
    check(
        preg_match('/SET\s+FOREIGN_KEY_CHECKS\s*=\s*1/i', $lastStatement) === 1,
        'splitSqlStatements() preserves trailing SET FOREIGN_KEY_CHECKS = 1'
    );

    $syntheticSql = <<<'SQL'
-- yorum; icinde noktali virgul
# diyez yorum; noktali virgul
INSERT INTO `settings` (`key_name`, `value`) VALUES ('a;b', 'x\'y;z');
/* blok ; yorum
   devam ; */
SELECT "foo;bar\"baz" AS v;
SQL;
    $syntheticStatements = $splitter($syntheticSql);
    check(
        is_array($syntheticStatements) && count($syntheticStatements) === 2,
        'splitSqlStatements() ignores semicolons inside quotes and comments'
    );
    check(
        isset($syntheticStatements[0], $syntheticStatements[1])
        && str_contains((string) $syntheticStatements[0], "'a;b'")
        && str_contains((string) $syntheticStatements[0], "'x\\'y;z'")
        && str_contains((string) $syntheticStatements[1], '"foo;bar\\"baz"'),
        'splitSqlStatements() preserves quoted literals with semicolons intact'
    );
}

// 3. Migrator idempotent şema kontrolleri ve db_schema_revision
$migratorSrc = (string) file_get_contents(BVLOG_ROOT . '/core/Migrator.php');
$requiredSchemaTokens = [
    'posts'                      => 'reading_minutes',
    'password_resets'            => 'password_resets',
    'post_categories'            => 'post_categories',
    'cache_ttl'                  => 'cache_ttl',
    'idx_posts_status_published' => 'idx_posts_status_published',
    'idx_cv_skills_category_id'  => 'idx_cv_skills_category_id',
    'idx_media_created'          => 'idx_media_created',
    'idx_comments_post'          => 'idx_comments_post',
];

foreach ($requiredSchemaTokens as $label => $token) {
    $ok = $label === 'posts'
        ? (str_contains($migratorSrc, 'posts') && str_contains($migratorSrc, $token))
        : str_contains($migratorSrc, $token);
    check($ok, "Core\\Migrator checks/repairs {$token}");
}

check(
    str_contains($migratorSrc, 'db_schema_revision') && str_contains($migratorSrc, 'SCHEMA_REVISION'),
    'Core\\Migrator tracks db_schema_revision independently of db_version'
);

// 4. index.php ve Core\Updater güncelleme güvenliği kontrolleri
$applyRoutePos = strpos($indexSrc, '/admin/updates/apply');
$migratorCallPos = strpos($indexSrc, 'Migrator::checkAndUpgrade');
check(
    $applyRoutePos !== false && $migratorCallPos !== false && $applyRoutePos < $migratorCallPos,
    'index.php skips Migrator::checkAndUpgrade on /admin/updates/apply'
);

$updaterSrc = (string) file_get_contents(BVLOG_ROOT . '/core/Updater.php');
check(
    str_contains($updaterSrc, 'class_exists(Migrator::class, false)'),
    'Core\\Updater guards Migrator autoload with class_exists(Migrator::class, false)'
);

$flushPos = strpos($updaterSrc, 'Cache::flushAll');
$opcachePos = strpos($updaterSrc, 'opcache_reset');
$updaterMigratorPos = strpos($updaterSrc, 'Migrator::checkAndUpgrade');
check(
    $flushPos !== false
    && $opcachePos !== false
    && $updaterMigratorPos !== false
    && $flushPos < $updaterMigratorPos
    && $opcachePos < $updaterMigratorPos,
    'Core\\Updater clears caches and OPcache before invoking Migrator'
);

// 5. Setting::INTERNAL_STATE_KEYS içinde db_schema_revision ve db_version bulunmalı
$settingRef = new ReflectionClass(Setting::class);
$internalKeys = $settingRef->getConstant('INTERNAL_STATE_KEYS');
check(
    is_array($internalKeys)
    && in_array('db_version', $internalKeys, true)
    && in_array('db_schema_revision', $internalKeys, true),
    'Setting::INTERNAL_STATE_KEYS includes db_version and db_schema_revision'
);

// 6. Paper teması kategori sayacı anahtarı (post_count)
$paperBlogIndex = (string) file_get_contents(BVLOG_ROOT . '/themes/paper/views/blog/index.php');
check(
    str_contains($paperBlogIndex, "['post_count']") && !str_contains($paperBlogIndex, 'posts_count'),
    'themes/paper/views/blog/index.php uses post_count instead of posts_count'
);

echo $failed === 0 ? "ALL PASSED\n" : "{$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
