<?php

// phpcs:ignoreFile

namespace Mobipaid\OpenCart\Test\Unit\OpenCart4;

use Mobipaid\OpenCart\Test\TestCase4;
use Opencart\Admin\Controller\Extension\Mobipaid\Payment\Mobipaid;

final class SettingsTest extends TestCase4
{
 protected function setUp(): void
 {
  parent::setUp();
  $this->boot('admin');
  $this->registry->get('session')->data['user_token'] = 'tok';
 }

 public function test_form_preselects_statuses_and_never_holds_the_access_key(): void
 {
  $config = $this->registry->get('config');
  $config->set('payment_mobipaid_access_key', 'mp_live_savedkey');
  $config->set('payment_mobipaid_failed_status_id', '1');

  (new Mobipaid($this->registry))->index();

  $view = $this->registry->get('load')->views[0];
  $this->assertSame(self::ROUTE, $view['route']);
  $this->assertTrue($view['data']['access_key_saved']);
  $this->assertStringNotContainsString('mp_live_savedkey', (string)json_encode($view['data']));
  $this->assertSame(2, $view['data']['payment_mobipaid_processing_status_id']);
  $this->assertSame('1', $view['data']['payment_mobipaid_failed_status_id']);
  $this->assertSame('https://shop.test/index.php?route=' . self::ROUTE . '.save&amp;user_token=tok', $view['data']['save']);
  $this->assertSame([[self::ROUTE, 'en-gb'], [self::ROUTE, '']], $this->registry->get('load')->languages);
 }

 public function test_valid_settings_are_saved_without_unknown_fields(): void
 {
  $this->apiResponds([200, ['currency' => ['ZAR']]]);
  $this->save(['payment_mobipaid_status' => '1', 'config_admin_password' => 'evil']);

  $this->assertSame(['success' => 'Success: You have modified the Mobipaid settings.'], $this->json());
  $saved = $this->admin->saved['payment_mobipaid'];
  $this->assertSame('mp_live_validkey', $saved['payment_mobipaid_access_key']);
  $this->assertSame(1, $saved['payment_mobipaid_status']);
  $this->assertCount(10, $saved);
  $this->assertCount(2, $this->admin->events['mobipaid_refund']);
 }

 public function test_empty_key_keeps_the_saved_key(): void
 {
  $this->registry->get('config')->set('payment_mobipaid_access_key', 'mp_live_savedkey');
  $this->apiResponds([200, ['currency' => ['ZAR']]]);
  $this->save(['payment_mobipaid_access_key' => '']);

  $this->assertSame('mp_live_savedkey', $this->admin->saved['payment_mobipaid']['payment_mobipaid_access_key']);
 }

 public function test_invalid_fields_are_reported_by_field_and_nothing_is_saved(): void
 {
  $this->save(['payment_mobipaid_access_key' => '', 'payment_mobipaid_refund_status_id' => '99']);
  $this->assertSame(['access_key', 'order_status', 'warning'], array_keys($this->json()['error']));

  $this->save(['payment_mobipaid_access_key' => "bad\nkey"]);
  $this->assertSame('The access key is not a valid Mobipaid access key.', $this->json()['error']['access_key']);

  $this->save(['payment_mobipaid_geo_zone_id' => '8']);
  $this->assertSame(['warning'], array_keys($this->json()['error']));

  $this->assertSame([], $this->admin->saved);
  $this->assertSame([], $this->apiCalls);
 }

 public function test_key_and_pos_link_are_checked_with_the_api(): void
 {
  $cases = [
   'Mobipaid rejected the access key: Key not found' => [[401, ['message' => '<b>Key</b> not found']]],
   'Mobipaid rejected the access key: Refused' => [[404, []], [422, ['error_message' => 'Refused']]],
   'The access key could not be checked with Mobipaid. Please try again later or contact Mobipaid support.' => [null, null, null],
  ];
  foreach ($cases as $message => $responses) {
   $this->apiResponds(...$responses);
   $this->save([]);
   $this->assertSame($message, $this->json()['error']['access_key']);
  }

  $this->apiResponds([404, []], [200, []]);
  $this->save([]);
  $this->assertArrayHasKey('success', $this->json());
 }

 public function test_missing_currencies_are_added_to_the_pos_link(): void
 {
  $this->admin->currencies['USD']['status'] = '1';

  $this->apiResponds([200, ['currency' => ['ZAR']]], [200, []]);
  $this->save([]);
  $this->assertArrayHasKey('success', $this->json());
  $this->assertSame(['currency' => ['ZAR', 'USD']], json_decode(end($this->apiCalls)['payload'], true));

  $this->apiResponds([200, ['currency' => ['ZAR'], 'additional_info' => ['a']]]);
  $this->save([]);
  $this->assertStringStartsWith('Your Mobipaid POS link does not accept USD.', $this->json()['error']['warning']);

  $this->apiResponds([200, ['currency' => ['ZAR']]], [422, ['message' => 'No access']]);
  $this->save([]);
  $this->assertSame('Mobipaid could not add USD to your POS link: No access', $this->json()['error']['warning']);

  $this->apiResponds([200, ['currency' => ['ZAR']]], [500, []]);
  $this->save([]);
  $this->assertStringStartsWith('Your Mobipaid POS link does not accept USD.', $this->json()['error']['warning']);
 }

 public function test_users_without_permission_cannot_save(): void
 {
  $this->registry->get('user')->canModify = false;
  $this->save([]);

  $this->assertSame(['warning' => 'Warning: You do not have permission to modify Mobipaid.'], $this->json()['error']);
  $this->assertSame([], $this->admin->saved);
 }

 public function test_install_and_uninstall(): void
 {
  $controller = new Mobipaid($this->registry);
  $controller->install();

  $this->assertCount(3, $this->db->queries);
  $this->assertSame(['mobipaid_refund' => [
   'catalog/controller/api/order/before' => self::ROUTE . '.beforeOrderApi',
   'catalog/controller/api/order/after' => self::ROUTE . '.afterOrderApi',
  ]], $this->admin->events);

  $controller->uninstall();
  $this->assertSame([], $this->admin->events);
 }

 private function save(array $fields): void
 {
  $this->registry->get('request')->post = array_merge([
   'payment_mobipaid_access_key' => 'mp_live_validkey',
   'payment_mobipaid_processing_status_id' => '2',
   'payment_mobipaid_failed_status_id' => '10',
   'payment_mobipaid_refund_status_id' => '11',
  ], $fields);
  (new Mobipaid($this->registry))->save();
 }
}
