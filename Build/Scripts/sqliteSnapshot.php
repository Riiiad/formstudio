<?php

declare(strict_types=1);

/**
 * Copies the SQLite database of the local dev instance to or from its
 * committed template.
 *
 * Invoked through the "dev:db:backup" and "dev:db:restore" composer scripts:
 *
 *   php Build/Scripts/sqliteSnapshot.php backup  .Build/Web/var/sqlite/formkit-dev.sqlite Build/dev-database/formkit-dev.sqlite
 *   php Build/Scripts/sqliteSnapshot.php restore Build/dev-database/formkit-dev.sqlite .Build/Web/var/sqlite/formkit-dev.sqlite
 *
 * Why this is not a plain "cp".
 *
 * SQLite may run in write ahead logging mode, and then the database file on
 * disk is not the database: the most recent transactions live in a "-wal"
 * sidecar until a checkpoint folds them back in. That checkpoint happens when
 * the last connection closes - and a backup is taken while the instance is
 * running, so there usually is one. Copying the main file alone then produces
 * a template that is silently missing the newest writes, or one that cannot
 * be opened at all.
 *
 * So a backup checkpoints first, and both directions remove the sidecars of
 * the target, which belong to the database being replaced and never to its
 * replacement. The checkpoint is harmless when the database is in any other
 * journal mode; the pragma then simply reports that there was nothing to do.
 *
 * The copy is verified by opening it and counting its tables, because a
 * truncated or half written template is worth less than no template at all.
 *
 * A backup then empties the transient tables of the copy and vacuums it. That
 * is not tidiness: caches and sessions are rebuilt by the next request, and
 * committing them would bloat a binary that git cannot delta compress.
 *
 * Only the copy is ever written to. The live database is read and nothing
 * else.
 *
 * Requires nothing but PHP with pdo_sqlite.
 */
const SIDECAR_SUFFIXES = ['-wal', '-shm'];

/**
 * Tables whose name matches one of these is emptied in a snapshot.
 *
 * "cache_" is every database backed cache TYPO3 registers.
 */
const TRANSIENT_TABLE_PATTERNS = ['cache\\_%'];

/**
 * Tables that are emptied by name.
 *
 * Sessions belong to whoever was logged in when the backup was taken, locked
 * records to whatever they had open, and a processed file is a derivative
 * that lives in the git ignored "public/" tree and is regenerated on demand.
 */
const TRANSIENT_TABLES = [
    'be_sessions',
    'fe_sessions',
    'sys_file_processedfile',
    'sys_lockedrecords',
];

/**
 * @param string[] $argv
 */
function main(array $argv): int
{
    $mode = $argv[1] ?? '';
    $source = $argv[2] ?? '';
    $target = $argv[3] ?? '';

    if (!in_array($mode, ['backup', 'restore'], true) || $source === '' || $target === '') {
        fwrite(STDERR, "Usage: sqliteSnapshot.php <backup|restore> <source> <target>\n");
        return 1;
    }

    if (!extension_loaded('pdo_sqlite')) {
        fwrite(STDERR, "The pdo_sqlite extension is not available.\n");
        return 1;
    }

    if (!is_file($source)) {
        fwrite(STDERR, sprintf(
            "There is no database at \"%s\".\n%s\n",
            $source,
            $mode === 'restore'
                ? 'Nothing has been committed as a template yet, so there is nothing to restore from.'
                : 'Start the instance and set it up before backing it up.',
        ));
        return 1;
    }

    // Only a backup reads a live database. A restore reads a template that
    // nothing is writing to, and checkpointing it would only touch a file
    // that is about to be copied verbatim anyway.
    if ($mode === 'backup' && !checkpoint($source)) {
        return 1;
    }

    $targetDirectory = dirname($target);
    if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0775, true) && !is_dir($targetDirectory)) {
        fwrite(STDERR, sprintf("Could not create \"%s\".\n", $targetDirectory));
        return 1;
    }

    foreach (SIDECAR_SUFFIXES as $suffix) {
        $sidecar = $target . $suffix;
        if (is_file($sidecar) && !unlink($sidecar)) {
            fwrite(STDERR, sprintf("Could not remove the stale sidecar \"%s\".\n", $sidecar));
            return 1;
        }
    }

    if (!copy($source, $target)) {
        fwrite(STDERR, sprintf("Could not copy \"%s\" to \"%s\".\n", $source, $target));
        return 1;
    }

    $tables = countTables($target);
    if ($tables === null) {
        fwrite(STDERR, sprintf("The copy at \"%s\" could not be opened as a database.\n", $target));
        return 1;
    }

    // Only a backup produces an artifact that is committed. A restore writes
    // the instance, which is allowed to hold caches - it is going to build
    // them again on the next request either way.
    $removed = 0;
    if ($mode === 'backup') {
        $removed = removeTransientRows($target);
        if ($removed === null) {
            return 1;
        }
        clearstatcache(true, $target);
    }

    printf(
        "%s %s -> %s (%d tables, %s%s)\n",
        $mode === 'backup' ? 'Backed up' : 'Restored',
        $source,
        $target,
        $tables,
        formatSize((int)filesize($target)),
        $mode === 'backup' ? sprintf(', %d transient rows removed', $removed) : '',
    );

    return 0;
}

/**
 * Empties the transient tables of a snapshot and reclaims the space.
 *
 * @return int|null the number of rows removed, or null when it could not be done
 */
function removeTransientRows(string $database): ?int
{
    try {
        $connection = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $conditions = array_fill(0, count(TRANSIENT_TABLE_PATTERNS), "name LIKE ? ESCAPE '\\'");
        $conditions[] = 'name IN (' . implode(', ', array_fill(0, count(TRANSIENT_TABLES), '?')) . ')';
        $statement = $connection->prepare(sprintf(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND (%s) ORDER BY name",
            implode(' OR ', $conditions),
        ));
        $statement->execute([...TRANSIENT_TABLE_PATTERNS, ...TRANSIENT_TABLES]);

        $removed = 0;
        $emptied = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $removed += (int)$connection->exec(sprintf('DELETE FROM "%s"', $table));
            $emptied[] = $table;
        }

        forgetAutoincrementCounters($connection, $emptied);

        // VACUUM rewrites the file without the pages the deletes freed. It cannot
        // run inside a transaction, and PDO opens none for this.
        $connection->exec('VACUUM');
        unset($connection);
    } catch (PDOException $exception) {
        fwrite(STDERR, sprintf(
            "Could not empty the transient tables of \"%s\": %s\n",
            $database,
            $exception->getMessage(),
        ));
        return null;
    }

    return $removed;
}

/**
 * Drops the autoincrement high water marks of the tables that were emptied,
 * so a snapshot taken from a browsed instance does not differ from one taken
 * right after a seed in a table nobody thinks to look at.
 *
 * @param list<string> $tables
 */
function forgetAutoincrementCounters(PDO $connection, array $tables): void
{
    if ($tables === [] || countRows($connection, 'sqlite_sequence') === null) {
        return;
    }

    $statement = $connection->prepare('DELETE FROM sqlite_sequence WHERE name = ?');
    foreach ($tables as $table) {
        $statement->execute([$table]);
    }
}

/**
 * @return int|null null when the table does not exist
 */
function countRows(PDO $connection, string $table): ?int
{
    try {
        $count = $connection->query(sprintf('SELECT COUNT(*) FROM "%s"', $table))?->fetchColumn();
    } catch (PDOException) {
        return null;
    }

    return is_numeric($count) ? (int)$count : null;
}

function checkpoint(string $database): bool
{
    try {
        $connection = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // TRUNCATE folds the write ahead log back into the database and empties
        // it, so the file that is copied afterwards is complete on its own.
        $connection->query('PRAGMA wal_checkpoint(TRUNCATE)');
        unset($connection);
    } catch (PDOException $exception) {
        fwrite(STDERR, sprintf("Could not checkpoint \"%s\": %s\n", $database, $exception->getMessage()));
        return false;
    }

    return true;
}

function countTables(string $database): ?int
{
    try {
        $connection = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $count = $connection->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")?->fetchColumn();
        unset($connection);
    } catch (PDOException) {
        return null;
    }

    return is_numeric($count) ? (int)$count : null;
}

function formatSize(int $bytes): string
{
    if ($bytes >= 1048576) {
        return sprintf('%.1f MB', $bytes / 1048576);
    }

    return sprintf('%.1f kB', $bytes / 1024);
}

exit(main($argv));
