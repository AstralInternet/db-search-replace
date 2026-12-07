<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 * https://github.com/AstralInternet/db-search-replace
 *
 * Loads every class of lib/, in the order they need each other. The entry
 * points (index.php, sr-cli.php) require this file; the single-file build
 * (build/build.php) reads LIB_FILES to know what to bundle, in this order.
 */

namespace Astral360\SearchReplace;

if (!\defined('ASTRAL360_SRDB')) {
    \define('ASTRAL360_SRDB', true);
}

/** The class files of lib/, in load order. « Delete this tool » removes them too. */
const LIB_FILES = [
    'db_exception.class.php',
    'connector.interface.php',
    'mysqli_connector.class.php',
    'pdo_connector.class.php',
    'database.class.php',
    'pairs.class.php',
    'domain_variants.class.php',
    'serialized_value.class.php',
    'json_value.class.php',
    'value_replacer.class.php',
    'preview.class.php',
    'report.class.php',
    'search_replace.class.php',
    'web_app.class.php',
    'cli.class.php',
];

foreach (LIB_FILES as $srdbFile) {
    require_once __DIR__ . '/' . $srdbFile;
}
unset($srdbFile);
