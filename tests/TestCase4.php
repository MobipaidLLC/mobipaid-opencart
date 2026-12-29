<?php

// phpcs:ignoreFile

namespace Mobipaid\OpenCart\Test;

use Mobipaid\OpenCart\Test\Doubles\FakeAdminModels;
use Mobipaid\OpenCart\Test\Doubles\FakeDb;
use Mobipaid\OpenCart\Test\Doubles\FakeModels4;
use Mobipaid\OpenCart\Test\Stubs\Cache4;
use Mobipaid\OpenCart\Test\Stubs\Cart4;
use Mobipaid\OpenCart\Test\Stubs\Config4;
use Mobipaid\OpenCart\Test\Stubs\Loader4;
use Mobipaid\OpenCart\Test\Stubs\Url4;
use Opencart\System\Library\Extension\Mobipaid\Api;

/** Base test case for src/opencart4. */
abstract class TestCase4 extends \PHPUnit\Framework\TestCase
{
 protected const ROUTE = 'extension/mobipaid/payment/mobipaid';

 protected \Registry $registry;
 protected FakeDb $db;
 protected FakeModels4 $models;
 protected FakeAdminModels $admin;
 protected array $apiCalls = [];

 protected function setUp(): void
 {
  parent::setUp();
  if (is_file(DIR_LOGS . 'mobipaid.log')) {
   unlink(DIR_LOGS . 'mobipaid.log');
  }
  Api::$transport = null;
  Api::$backoff_us = 0;
  Api::configure('');
 }

 protected function boot(string $app): \Registry
 {
  $registry = new \Registry();
  $this->db = new FakeDb();
  $this->models = new FakeModels4();
  $this->admin = new FakeAdminModels();
  $services = [
   'load' => new Loader4($registry, $app),
   'language' => new \Language(''),
   'config' => new Config4(),
   'request' => new \Request(),
   'response' => new \Response(),
   'session' => new \Session(),
   'url' => new Url4(),
   'cache' => new Cache4(),
   'document' => new \Document(),
   'cart' => new Cart4(),
   'currency' => new \Currency(),
   'user' => new \User(),
   'db' => $this->db,
   'model_checkout_order' => $this->models,
   'model_catalog_product' => $this->models,
  ];
  foreach ($services as $key => $service) {
   $registry->set($key, $service);
  }
  $registry->set('model_localisation_geo_zone', 'admin' === $app ? $this->admin : $this->models);
  foreach (['setting_setting', 'setting_event', 'localisation_order_status', 'localisation_currency'] as $model) {
   $registry->set('model_' . $model, $this->admin);
  }
  $registry->get('config')->set('config_language', 'en-gb');

  return $this->registry = $registry;
 }

 /** Answer the next API requests with the given [status, body] pairs (null = network error). */
 protected function apiResponds(?array ...$responses): void
 {
  Api::$transport = function (string $url, string $method, array $headers, string $payload) use (&$responses): ?array {
   $this->apiCalls[] = ['url' => $url, 'method' => $method, 'payload' => $payload];
   $next = array_shift($responses);

   return null === $next ? null : ['status' => $next[0], 'body' => (string)json_encode($next[1])];
  };
 }

 protected function log(): string
 {
  return is_file(DIR_LOGS . 'mobipaid.log') ? (string)file_get_contents(DIR_LOGS . 'mobipaid.log') : '';
 }

 protected function json(): array
 {
  return (array)json_decode($this->registry->get('response')->output, true);
 }
}
