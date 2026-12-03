<?php
/**
 * Test stand-in for wp-admin/includes/upgrade.php: just dbDelta(), and only
 * the part Copydesk relies on — a missing column of the CREATE TABLE
 * statement is added to the existing table (SQLite mode, cd_sql()). Keys are
 * ignored. $GLOBALS['cd_dbdelta_off'] makes it change nothing, as when a
 * host refuses ALTER TABLE.
 */
function dbDelta($sql) {
    $db = $GLOBALS['wpdb'];
    $GLOBALS['cd_dbdelta_calls'] = ($GLOBALS['cd_dbdelta_calls'] ?? 0) + 1;
    if (!empty($GLOBALS['cd_dbdelta_off']) || !$db->pdo) return [];
    if (!preg_match('/CREATE TABLE (\w+) \((.*)\)/s', $sql, $m)) return [];
    $have = array_map(function ($r) { return $r['name']; }, $db->pdo->query("PRAGMA table_info({$m[1]})")->fetchAll(PDO::FETCH_ASSOC));
    $done = [];
    if (!$have) { // a fresh install: the table, then its columns one by one
        $db->pdo->exec("CREATE TABLE {$m[1]} (id INTEGER PRIMARY KEY AUTOINCREMENT)");
        $have = ['id'];
        $done[] = "Created table {$m[1]}";
    }
    foreach (preg_split('/,\s*\n/', trim($m[2])) as $line) {
        $line = trim($line);
        if (!preg_match('/^([a-z_]+) (.+)$/', $line, $c) || in_array($c[1], ['PRIMARY', 'KEY'], true) || preg_match('/^(PRIMARY|KEY)\b/', $line)) continue;
        if (in_array($c[1], $have, true)) continue;
        $type = str_replace([' unsigned', ' AUTO_INCREMENT'], '', $c[2]);
        if (strpos($type, 'DEFAULT') === false) $type = str_replace(' NOT NULL', '', $type); // SQLite can't add one without a default
        $db->pdo->exec("ALTER TABLE {$m[1]} ADD COLUMN {$c[1]} $type");
        $done[] = "Added column {$m[1]}.{$c[1]}";
    }
    return $done;
}
