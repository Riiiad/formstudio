<?php

//======================================================================================================================
// Seed the instance database from the committed template on first start-up.
//
// The path is recomputed from __DIR__ instead of being taken from "settings.php", so the instance resolves its
// database the same way inside a DDEV container and on a host stack, no matter where the repository is checked out.
//
// The seed is suppressed while the instance is being rebuilt from nothing, because a plain "rm" of the database would
// otherwise just be undone by the next request. Either switch does it, both are git-ignored and never committed:
//
//   * the marker file ".no-database-seed" in the instance directory, written by "composer instance:fresh"
//   * the environment variable "FORMKIT_NO_DATABASE_SEED", set to anything but "" or "0"
//
// Without one of them nothing changes: a missing database is still replaced by the committed template.
//======================================================================================================================
$sqliteDatabaseTemplateFile = __DIR__ . '/../../../sqlite-databases/core-14.sqlite';
$sqliteDatabasePath = __DIR__ . '/../../var/sqlite';
$sqliteDatabaseFile = $sqliteDatabasePath . '/core-14.sqlite';
$sqliteDatabaseSeedMarkerFile = __DIR__ . '/../../.no-database-seed';
$sqliteDatabaseSeedEnvironment = (string)getenv('FORMKIT_NO_DATABASE_SEED');
$sqliteDatabaseSeedSuppressed = file_exists($sqliteDatabaseSeedMarkerFile)
    || ($sqliteDatabaseSeedEnvironment !== '' && $sqliteDatabaseSeedEnvironment !== '0');
$GLOBALS['TYPO3_CONF_VARS']['DB']['Connections']['Default']['path'] = $sqliteDatabaseFile;
if (!$sqliteDatabaseSeedSuppressed && !file_exists($sqliteDatabaseFile)) {
    @mkdir($sqliteDatabasePath, 0775, true);
    @copy($sqliteDatabaseTemplateFile, $sqliteDatabaseFile);
}
//======================================================================================================================

//======================================================================================================================
// The encryption key of this checkout. It is not committed: a copy of this instance - on another machine, or deployed
// by mistake - must not share the secret of every HMAC, session and form token with the repository. It is generated on
// the first start into var/ (git-ignored). settings.php only has a placeholder, which keeps the install tool from
// writing a new key there.
//======================================================================================================================
$encryptionKeyFile = __DIR__ . '/../../var/encryption-key';
if (!is_file($encryptionKeyFile)) {
    @mkdir(dirname($encryptionKeyFile), 0775, true);
    file_put_contents($encryptionKeyFile, bin2hex(random_bytes(48)), LOCK_EX);
}
$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = trim((string)file_get_contents($encryptionKeyFile));
//======================================================================================================================

//======================================================================================================================
// The host names of the instance: DDEV and localhost. Another host - a host stack, "ddev share" - goes into a file in
// `additional/`, which is included below and overrides this. Errors are shown to the addresses of "devIPmask" only:
// loopback and private networks, which includes the DDEV router.
//======================================================================================================================
$GLOBALS['TYPO3_CONF_VARS']['SYS']['trustedHostsPattern'] = '(.+\.ddev\.site|localhost|127\.0\.0\.1)(:\d+)?';
//======================================================================================================================

//======================================================================================================================
// Include additional files from subfolder `additional/`.
//
// The folder is git-ignored and is the place for local-only overrides, for example when the instance is served by a
// host stack instead of DDEV and needs different binary paths or a different mail transport.
//======================================================================================================================
$additionalIncludePath = __DIR__ . '/additional';
if (is_dir($additionalIncludePath)) {
    foreach (glob($additionalIncludePath . '/*.php') as $file) {
        include $file;
    }
}
//======================================================================================================================
