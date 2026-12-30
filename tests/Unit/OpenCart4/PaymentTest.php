<?php

// phpcs:ignoreFile

namespace Mobipaid\OpenCart\Test\Unit\OpenCart4;

use Mobipaid\OpenCart\Test\TestCase4;
use Opencart\Catalog\Controller\Extension\Mobipaid\Payment\Mobipaid;
use Opencart\Catalog\Model\Extension\Mobipaid\Payment\Mobipaid as Model;
use Opencart\System\Library\Extension\Mobipaid\Security;

final class PaymentTest extends TestCase4
{
 private const SECRET = '0123456789abcdef0123456789abcdef';
 private const PAID = ['result' => 'ACK', 'payment_id' => 'pay_9', 'amount' => '25.00', 'currency' => 'USD'];
 private const STORED = ['id' => '7', 'order_id' => '42', 'payment_id' => 'pay_9', 'amount' => '25.0000', 'result' => 'success'];

 protected function setUp(): void
 {
  parent::setUp();
  $this->boot('catalog');
  $this->registry->get('config')->set('payment_mobipaid_access_key', 'mp_test_validkey');
  $this->registry->get('cart')->products = [['product_id' => 1]];
  $this->registry->get('session')->data = ['order_id' => 42, 'payment_method' => ['code' => 'mobipaid.mobipaid']];
  $this->models->orders[42] = [
   'order_id' => '42',
   'payment_method' => ['code' => 'mobipaid.mobipaid', 'name' => 'Mobipaid'],
   'currency_code' => 'USD',
   'currency_value' => '1.00000000',
   'total' => '25.0000',
   'email' => 'buyer@example.com',
  ];
  $this->db->on('/FROM `oc_payment_mobipaid_data`/', [['transaction_id' => 'oc-42', 'secret_key' => self::SECRET]]);
 }

 public function test_method_is_offered_with_the_configured_title(): void
 {
  $model = new Model($this->registry);
  $this->assertSame('Mobipaid', $model->getMethods()['name']);

  $this->registry->get('config')->set('payment_mobipaid_title', 'Card');
  $this->registry->get('config')->set('payment_mobipaid_sort_order', '3');
  $this->assertSame([
   'code' => 'mobipaid',
   'name' => 'Card',
   'option' => ['mobipaid' => ['code' => 'mobipaid.mobipaid', 'name' => 'Card']],
   'sort_order' => 3,
  ], $model->getMethods(['country_id' => '1']));
 }

 public function test_method_is_hidden_outside_the_geo_zone_and_for_subscriptions(): void
 {
  $model = new Model($this->registry);
  $this->registry->get('config')->set('payment_mobipaid_geo_zone_id', '3');

  $this->assertNotSame([], $model->getMethods(['country_id' => '222', 'zone_id' => '7']));
  $this->assertSame([], $model->getMethods(['country_id' => '1', 'zone_id' => '7']));
  $this->assertNotSame([], $model->getMethods(), 'A store that asks for no address cannot be limited by zone.');

  $this->registry->get('cart')->subscription = true;
  $this->assertSame([], $model->getMethods());
 }

 public function test_confirm_button_posts_to_confirm(): void
 {
  $this->registry->get('config')->set('payment_mobipaid_description', 'Pay safely');

  $this->assertSame('view:' . self::ROUTE, (new Mobipaid($this->registry))->index());
  $data = $this->registry->get('load')->views[0]['data'];
  $this->assertSame('Pay safely', $data['description']);
  $this->assertSame('https://shop.test/index.php?route=' . self::ROUTE . '.confirm&language=en-gb', $data['action']);
 }

 public function test_confirm_returns_the_payment_page(): void
 {
  $this->models->orderProducts = [
   ['product_id' => '1', 'name' => 'Caf&eacute;', 'quantity' => '2', 'price' => '10.0000', 'tax' => '2.0000'],
   ['product_id' => '2', 'name' => 'Old', 'quantity' => '1', 'price' => '1.0000', 'tax' => '0.0000'],
   ['product_id' => '3', 'name' => 'Gone', 'quantity' => '1', 'price' => '0.0000', 'tax' => '0.0000'],
  ];
  $this->models->codes[1] = [['code' => 'UPC', 'value' => 'x'], ['code' => 'SKU', 'value' => 'A&amp;1']];
  $this->models->products[2] = ['sku' => 'OLD-2'];
  $this->apiResponds([200, ['result' => 'success', 'long_url' => 'https://pay.mobipaid.io/x']]);

  $this->assertSame(['redirect' => 'https://pay.mobipaid.io/x'], $this->confirm());

  $body = json_decode($this->apiCalls[0]['payload'], true);
  $this->assertSame('https://test.mobipaid.io/v2/pos/generate-link', $this->apiCalls[0]['url']);
  $this->assertSame('oc-42', $body['reference']);
  $this->assertEquals(25, $body['amount']);
  $this->assertSame(['A&1', 'OLD-2', '-'], array_column($body['cart_items'], 'sku'));
  $this->assertSame('Café', $body['cart_items'][0]['name']);
  $this->assertEquals(12, $body['cart_items'][0]['unit_price']);
  $this->assertStringContainsString(self::ROUTE . '.callback&language=en-gb&mp_token=', $body['response_url']);
  $this->assertStringEndsWith('.complete&language=en-gb&status=cancel', $body['cancel_url']);
 }

 public function test_sku_is_a_dash_on_releases_without_product_codes(): void
 {
  $this->models->getCodes = null;
  $this->models->orderProducts = [['product_id' => '1', 'name' => 'A', 'quantity' => '1', 'price' => '1', 'tax' => '0']];
  $this->db->on('/FROM `oc_payment_mobipaid_data`/', []);
  $this->apiResponds([200, ['result' => 'success', 'long_url' => 'https://pay.mobipaid.io/x']]);
  $this->confirm();

  $this->assertSame('-', json_decode($this->apiCalls[0]['payload'], true)['cart_items'][0]['sku']);
  $this->assertStringStartsWith('INSERT INTO `oc_payment_mobipaid_data`', $this->db->lastQuery(), 'first attempt of an order');
 }

 public function test_confirm_explains_why_there_is_no_payment_page(): void
 {
  $this->apiResponds([422, ['error_field' => 'currency']], [200, ['result' => 'success', 'long_url' => 'http://insecure.test']]);
  $this->assertStringStartsWith('We are sorry, this currency is not supported.', $this->confirm()['error']);
  $this->assertStringStartsWith('We could not start your Mobipaid payment.', $this->confirm()['error']);

  $this->registry->get('session')->data['order_id'] = 99;
  $this->assertArrayHasKey('error', $this->confirm(), 'unknown order');

  $this->registry->get('session')->data = ['order_id' => 42, 'payment_method' => ['code' => 'cod.cod']];
  $this->assertArrayHasKey('error', $this->confirm(), 'other payment method');
  $this->assertCount(2, $this->apiCalls);
 }

 public function test_confirm_sends_an_unpayable_cart_back_to_the_cart(): void
 {
  $cart = $this->registry->get('cart');
  $toCart = ['redirect' => 'https://shop.test/index.php?route=checkout/cart&language=en-gb'];

  $cart->minimum = false;
  $this->assertSame($toCart, $this->confirm());

  $cart->minimum = true;
  $cart->stock = false;
  $this->assertSame($toCart, $this->confirm());

  $cart->products = [];
  $this->assertSame($toCart, $this->confirm());
 }

 public function test_return_page_only_leads_to_the_store(): void
 {
  foreach (['cancel' => 'checkout/checkout', 'https://evil.test' => 'checkout/success'] as $status => $route) {
   $this->registry->get('request')->get = ['status' => $status];
   (new Mobipaid($this->registry))->complete();
   $views = $this->registry->get('load')->views;
   $this->assertSame('https://shop.test/index.php?route=' . $route . '&language=en-gb', end($views)['data']['url']);
  }
 }

 public function test_paid_and_failed_webhooks_update_the_order(): void
 {
  $this->assertSame('OK', $this->webhook(['response' => json_encode(self::PAID)]));
  $this->assertSame(
   ['order_id' => 42, 'status_id' => 2, 'comment' => 'Mobipaid payment successful (payment ID: pay_9).', 'notify' => false],
   $this->models->history[0]
  );
  $this->assertStringContainsString("payment_id = 'pay_9', amount = '25', currency = 'USD', result = 'success'", $this->db->lastQuery());

  $this->assertSame('OK', $this->webhook(['result' => 'NOK', 'message' => '<i>Declined</i>'] + self::PAID));
  $this->assertSame(10, $this->models->history[1]['status_id']);
  $this->assertSame('Mobipaid payment failed. Declined', $this->models->history[1]['comment']);
 }

 public function test_form_post_is_decoded(): void
 {
  $this->registry->get('request')->post['response'] = htmlspecialchars((string)json_encode(self::PAID), ENT_COMPAT, 'UTF-8');

  $this->assertSame('OK', $this->webhook(null));
 }

 public function test_paid_order_is_never_changed_again(): void
 {
  $this->db->on('/FROM `oc_payment_mobipaid_orders`/', [self::STORED]);

  $this->assertSame('OK', $this->webhook(['result' => 'NOK'] + self::PAID));
  $this->assertSame([], $this->models->history);
 }

 public function test_untrusted_webhooks_are_rejected(): void
 {
  $this->assertSame('Unprocessable Entity', $this->webhook(['amount' => '1'] + self::PAID));
  $this->assertSame('Unprocessable Entity', $this->webhook(['payment_id' => "x'"] + self::PAID));
  $this->assertSame('Bad Request', $this->webhook(null));
  $this->assertSame('Payload Too Large', $this->webhook([str_repeat('a', 65537)]));
  $this->assertSame('Forbidden', $this->webhook(self::PAID, ['order_id' => '42', 'mp_token' => str_repeat('0', 64)]));
  $this->assertSame('Forbidden', $this->webhook(self::PAID, ['order_id' => 'x']));

  $this->db->on('/FROM `oc_payment_mobipaid_data`/', []);
  $this->assertSame('Forbidden', $this->webhook(self::PAID));

  $this->models->orders[42]['payment_method'] = null;
  $this->assertSame('Forbidden', $this->webhook(self::PAID));
  $this->assertSame([], $this->models->history);
 }

 public function test_repeated_failures_are_rate_limited(): void
 {
  for ($i = 0; $i < 20; $i++) {
   $this->webhook(self::PAID, ['order_id' => '42', 'mp_token' => 'bad']);
  }

  $this->assertSame('Too Many Requests', $this->webhook(self::PAID));
 }

 public function test_failed_order_update_is_retried_and_not_recorded_as_paid(): void
 {
  $this->models->historyError = new \TypeError('Broken extension');

  $this->assertSame('Internal Server Error', $this->webhook(self::PAID));
  $this->assertStringNotContainsString('INSERT', implode("\n", $this->db->queries));

  $this->models->historyError = null;
  $this->assertSame('OK', $this->webhook(self::PAID));
  $this->assertSame(2, $this->models->history[0]['status_id']);
 }

 public function test_refund_status_refunds_the_payment(): void
 {
  $this->db->on('/FROM `oc_payment_mobipaid_orders`/', [self::STORED]);
  $this->apiResponds([200, ['status' => 'refund']]);

  $this->assertSame('history_add', $this->moveTo(11));
  $this->assertSame('core', $this->registry->get('response')->output);
  $this->assertSame('https://test.mobipaid.io/v2/refunds/pay_9', $this->apiCalls[0]['url']);
  $this->assertStringContainsString("SET result = 'refunded' WHERE id = '7'", $this->db->lastQuery());
 }

 public function test_refused_refund_blocks_the_status_change_and_shows_the_reason(): void
 {
  $this->db->on('/FROM `oc_payment_mobipaid_orders`/', [self::STORED]);
  $this->apiResponds([422, ['status' => 'failed']]);

  $this->assertSame('', $this->moveTo(11), 'OpenCart must not run history_add.');
  $this->assertSame(['error' => 'Mobipaid could not refund the payment. Please check the Mobipaid log and try again.'], $this->json());
 }

 public function test_unpaid_and_already_refunded_orders(): void
 {
  $this->apiResponds();
  $this->assertSame('', $this->moveTo(11));
  $this->assertSame(['error' => 'No successful Mobipaid payment was found to refund for this order.'], $this->json());

  $this->db->on('/FROM `oc_payment_mobipaid_orders`/', [['result' => 'refunded'] + self::STORED]);
  $this->assertSame('history_add', $this->moveTo(11));
  $this->assertSame([], $this->apiCalls);
 }

 public function test_other_api_calls_are_left_to_opencart(): void
 {
  $this->apiResponds();
  $this->db->on('/FROM `oc_payment_mobipaid_orders`/', [self::STORED]);

  $this->assertSame('history_add', $this->moveTo(3), 'other status');
  $this->assertSame('confirm', $this->moveTo(11, 'confirm'), 'other call');
  $this->models->orders[42]['payment_method']['code'] = 'cod.cod';
  $this->assertSame('history_add', $this->moveTo(11), 'other payment method');
  $this->assertSame([], $this->apiCalls);
 }

 public function test_debug_log_is_redacted(): void
 {
  $this->registry->get('config')->set('payment_mobipaid_debug', '1');
  $this->webhook(['email' => 'buyer@example.com'] + self::PAID);

  $this->assertStringContainsString('payment successful', $this->log());
  $this->assertStringNotContainsString('buyer@example.com', $this->log());
 }

 private function confirm(): array
 {
  (new Mobipaid($this->registry))->confirm();

  return $this->json();
 }

 /** Fire the refund events around api/order as OpenCart does; returns the call OpenCart is left with. */
 private function moveTo(int $statusId, string $call = 'history_add'): string
 {
  $request = $this->registry->get('request');
  $request->get = ['call' => $call];
  $request->post = ['order_id' => '42', 'order_status_id' => (string)$statusId];
  $route = 'api/order';
  $args = [];
  $output = null;

  $controller = new Mobipaid($this->registry);
  $controller->beforeOrderApi($route, $args);
  $this->registry->get('response')->setOutput('core');
  $controller->afterOrderApi($route, $args, $output);

  return $request->get['call'];
 }

 private function webhook(?array $body, ?array $get = null): string
 {
  $request = $this->registry->get('request');
  $request->get = $get ?? ['order_id' => '42', 'mp_token' => Security::webhookToken('42', 'USD', 'oc-42', self::SECRET)];
  $request->server = ['REMOTE_ADDR' => '203.0.113.9'];
  $file = (string)tempnam(sys_get_temp_dir(), 'mpbody');
  file_put_contents($file, null === $body ? '' : json_encode($body));

  $controller = new Mobipaid($this->registry);
  (new \ReflectionProperty($controller, 'input_stream'))->setValue($controller, $file);
  $controller->callback();
  unlink($file);

  return $this->registry->get('response')->output;
 }
}
