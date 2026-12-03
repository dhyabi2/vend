"""Write wp-content/db.php (SQLite drop-in) and a test-only wp-config.php into a WordPress directory.

Usage: python3 wp-setup.py /path/to/wordpress
Expects WordPress/sqlite-database-integration cloned to wp-content/plugins/sqlite-database-integration.
The config holds test-only placeholder salts, never a real secret.
"""
import pathlib
import sys

wp = pathlib.Path(sys.argv[1]).resolve()
pkg = wp / "wp-content/plugins/sqlite-database-integration/packages/plugin-sqlite-database-integration"
src = (pkg / "db.copy").read_text()
src = src.replace("{SQLITE_IMPLEMENTATION_FOLDER_PATH}", str(pkg))
src = src.replace("{SQLITE_PLUGIN}", "sqlite-database-integration/packages/plugin-sqlite-database-integration/load.php")
(wp / "wp-content/db.php").write_text(src)
(wp / "wp-content/database").mkdir(exist_ok=True)
salts = "".join(
    "define('%s', 'test-only-%d');\n" % (name, i)
    for i, name in enumerate(
        ["AUTH_KEY", "SECURE_AUTH_KEY", "LOGGED_IN_KEY", "NONCE_KEY",
         "AUTH_SALT", "SECURE_AUTH_SALT", "LOGGED_IN_SALT", "NONCE_SALT"]
    )
)
cfg = (
    "<?php\n"
    "define('DB_NAME', 'wp'); define('DB_USER', ''); define('DB_PASSWORD', ''); define('DB_HOST', '');\n"
    "define('DB_CHARSET', 'utf8mb4'); define('DB_COLLATE', '');\n"
    "define('DB_DIR', __DIR__ . '/wp-content/database/'); define('DB_FILE', 'platform-test.sqlite');\n"
    + salts +
    "$table_prefix = 'wp_';\n"
    "define('WP_DEBUG', true); define('WP_HTTP_BLOCK_EXTERNAL', true); define('DISABLE_WP_CRON', true);\n"
    "define('WP_SITEURL', 'http://localhost'); define('WP_HOME', 'http://localhost');\n"
    "if ( ! defined('ABSPATH') ) define('ABSPATH', __DIR__ . '/');\n"
    "require_once ABSPATH . 'wp-settings.php';\n"
)
(wp / "wp-config.php").write_text(cfg)
print("ok", wp)
