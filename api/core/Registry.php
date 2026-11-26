<?php
/**
 * Values of the current request, set once and read in few places:
 *  - bootstrap.php: db (PDO), auth (Auth), db_file (path of the database),
 *    migrations (MigrationManager), is_new_version and previous_version
 *  - AuthMiddleware: currentUser (signed-in user, array)
 * Read by api/index.php (migrations), Router (db, auth for the controller),
 * AuthMiddleware and BaseController (currentUser(), databaseFile(),
 * migrationManager(), versionChange()). Services get their dependencies as
 * constructor or method parameters, never from here. Tests set db, auth and
 * currentUser.
 */
class Registry {
    private static $instances = [];

    public static function set($key, $instance) {
        self::$instances[$key] = $instance;
    }

    public static function get($key) {
        // array_key_exists instead of isset: values set to null exist as well
        if (!array_key_exists($key, self::$instances)) {
            throw new Exception("No instance found for key: $key");
        }
        return self::$instances[$key];
    }

    public static function has($key) {
        return array_key_exists($key, self::$instances);
    }
}
