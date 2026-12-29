<?php

/**
 * OpenCart 4 base classes, on top of the doubles in opencart.php.
 *
 * As in OpenCart 4, a service that was never registered throws, and
 * the models of the extension are loaded by namespace.
 */

// phpcs:ignoreFile

namespace Opencart\System\Engine {

 class Controller
 {
  public function __construct(protected object $registry) {}

  public function __get(string $key): object
  {
   return $this->registry->get($key) ?? throw new \Exception('Error: Could not call registry key ' . $key . '!');
  }

  public function __set(string $key, object $value): void
  {
   $this->registry->set($key, $value);
  }
 }

 class Model extends Controller {}
}

namespace Mobipaid\OpenCart\Test\Stubs {

 /** Loads the extension's own models by namespace and its language files from src/opencart4. */
 final class Loader4 extends \Loader
 {
  public array $languages = [];

  public function __construct(private \Registry $services, private string $app)
  {
   parent::__construct($services, '');
  }

  public function model(string $route): void
  {
   $key = 'model_' . str_replace('/', '_', $route);
   if ($this->services->has($key)) {
    return;
   }
   $class = 'Opencart\\' . ucfirst($this->app) . '\\Model\\Extension\\Mobipaid\\Payment\\Mobipaid';
   $this->services->set($key, new $class($this->services));
  }

  public function language(string $route, string $prefix = '', string $code = ''): array
  {
   $this->languages[] = [$route, $code];
   $_ = [];
   require MOBIPAID_SRC4 . '/' . $this->app . '/language/en-gb/payment/mobipaid.php';
   foreach ($_ as $name => $value) {
    $this->services->get('language')->set($name, $value);
   }

   return $_;
  }
 }

 /** OpenCart 4 returns '' for a setting that does not exist. */
 final class Config4 extends \Config
 {
  public function get(string $key)
  {
   return parent::get($key) ?? '';
  }
 }

 /** OpenCart 4 returns an empty array for a cache miss. */
 final class Cache4 extends \Cache
 {
  public function get(string $key)
  {
   return parent::get($key) ?: [];
  }
 }

 final class Cart4 extends \Cart
 {
  public bool $minimum = true;
  public bool $subscription = false;

  public function hasMinimum(): bool
  {
   return $this->minimum;
  }

  public function hasSubscription(): bool
  {
   return $this->subscription;
  }
 }

 final class Url4 extends \Url
 {
  public function link(string $route, $args = '', bool $js = false): string
  {
   $url = 'https://shop.test/index.php?route=' . $route . ('' !== $args ? '&' . trim($args, '&') : '');

   return $js ? $url : str_replace('&', '&amp;', $url);
  }
 }
}
