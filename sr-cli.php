<?php

declare(strict_types=1);

/**
 * DB Search & Replace — by Astral360 (Astral Internet inc.), MIT licence.
 * https://github.com/AstralInternet/db-search-replace
 *
 * The command line. A DRY RUN unless --run is given:
 *
 *   php sr-cli.php --help
 *   php sr-cli.php --name=wp_db --user=wp_user --domain-from=old.com --domain-to=new.com
 *   php sr-cli.php --name=wp_db --user=wp_user --search=old --replace=new --run
 *
 * The password: SRDB_PASS in the environment, or asked on the terminal
 * (--pass works too, but other users of the server see it in the process list).
 */

if (\PHP_SAPI !== 'cli') {
    \http_response_code(403);
    exit('The command line only.');
}

require __DIR__ . '/lib/autoload.php';

exit(\Astral360\SearchReplace\Cli::main($argv));
