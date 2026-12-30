<?php

/**
 * PHPUnit bootstrap.
 *
 * Defines the OpenCart constants the extension reads, loads Composer's autoloader
 * (test classes are PSR-4 mapped in composer.json) and the OpenCart doubles.
 */

// phpcs:ignoreFile

define('MOBIPAID_SRC', dirname(__DIR__) . '/src/opencart3');
define('MOBIPAID_SRC4', dirname(__DIR__) . '/src/opencart4');
define('DB_PREFIX', 'oc_');
define('DIR_CATALOG', MOBIPAID_SRC . '/catalog/');
define('DIR_APPLICATION', MOBIPAID_SRC . '/catalog/');
define('DIR_LOGS', sys_get_temp_dir() . '/mobipaid-opencart-tests-' . getmypid() . '/');

if (!is_dir(DIR_LOGS)) {
 mkdir(DIR_LOGS, 0700, true);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/stubs/opencart.php';
require_once __DIR__ . '/stubs/opencart4.php';

// Same class-to-file rule as OpenCart 4: Library\Extension\Mobipaid\PosLink is system/library/pos_link.php.
spl_autoload_register(static function (string $class): void {
 $roots = [
  'Opencart\\Admin\\Controller\\Extension\\Mobipaid\\' => '/admin/controller/',
  'Opencart\\Admin\\Model\\Extension\\Mobipaid\\' => '/admin/model/',
  'Opencart\\Catalog\\Controller\\Extension\\Mobipaid\\' => '/catalog/controller/',
  'Opencart\\Catalog\\Model\\Extension\\Mobipaid\\' => '/catalog/model/',
  'Opencart\\System\\Library\\Extension\\Mobipaid\\' => '/system/library/',
 ];
 foreach ($roots as $namespace => $folder) {
  if (str_starts_with($class, $namespace)) {
   $name = (string)preg_replace('~([a-z])([A-Z]|[0-9])~', '\\1_\\2', substr($class, strlen($namespace)));
   require_once MOBIPAID_SRC4 . $folder . strtolower(str_replace('\\', '/', $name)) . '.php';
  }
 }
});
