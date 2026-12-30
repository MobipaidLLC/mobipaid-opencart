<?php

/**
 * Copyright © Mobipaid.
 * Licensed under the GNU General Public License v3.0 or later; see LICENSE.
 */

namespace Opencart\Catalog\Controller\Extension\Mobipaid\Payment;

use Opencart\System\Library\Extension\Mobipaid\Api;
use Opencart\System\Library\Extension\Mobipaid\Security;

/**
 * Catalog controller of the Mobipaid payment method for OpenCart 4.
 *
 * Creates the hosted payment link for the order in the session, applies the
 * signed payment webhook and refunds orders that move to the refund status.
 *
 * @since 1.2.0
 */
class Mobipaid extends \Opencart\System\Engine\Controller
{
 /**
  * Route of this extension, also used for its model, language and templates.
  */
 private const ROUTE = 'extension/mobipaid/payment/mobipaid';

 /**
  * Payment method code OpenCart 4 stores on the order: extension code, dot, option code.
  */
 private const METHOD_CODE = 'mobipaid.mobipaid';

 /**
  * Largest webhook body accepted, in bytes.
  */
 public const MAX_BODY_BYTES = 65536;

 /**
  * Failed webhook attempts allowed per IP within the window.
  */
 public const MAX_FAILURES = 20;

 /**
  * Length of the failure window in seconds.
  */
 public const FAILURE_WINDOW = 900;

 /**
  * Reason phrases of the HTTP statuses the webhook answers with.
  */
 private const STATUS_TEXT = [
  200 => 'OK',
  400 => 'Bad Request',
  403 => 'Forbidden',
  413 => 'Payload Too Large',
  422 => 'Unprocessable Entity',
  429 => 'Too Many Requests',
  500 => 'Internal Server Error',
 ];

 /**
  * Stream the webhook body is read from.
  * Tests point it at a file.
  *
  * @var string
  */
 protected $input_stream = 'php://input';

 /**
  * Error of the refund that was refused in this request; empty when there is none.
  *
  * @var string
  */
 private $refund_error = '';

 /**
  * Render the confirm button of the checkout page.
  *
  * Shows the configured description above a button that asks
  * confirm() for the payment link.
  *
  * @return string Confirm button HTML.
  */
 public function index(): string
 {
  $this->loadLanguage();

  return $this->load->view(self::ROUTE, [
   'button_confirm' => $this->language->get('button_confirm'),
   'description' => (string)$this->config->get('payment_mobipaid_description'),
   'action' => $this->link(self::ROUTE . '.confirm'),
   'error_payment_link' => $this->language->get('ERROR_PAYMENT_LINK'),
  ]);
 }

 /**
  * Answer the confirm button with the Mobipaid payment page URL.
  *
  * The cart and the payment method of the session order are checked first;
  * the JSON answer holds either "redirect" or a translated "error".
  *
  * @return void
  */
 public function confirm(): void
 {
  $this->loadLanguage();
  $hasStock = $this->cart->hasStock() || $this->config->get('config_stock_checkout');

  if (!$this->cart->hasProducts() || !$hasStock || !$this->cart->hasMinimum()) {
   $this->respondJson(['redirect' => $this->link('checkout/cart')]);
   return;
  }

  $orderId = (int)($this->session->data['order_id'] ?? 0);
  $method = (string)($this->session->data['payment_method']['code'] ?? '');
  $link = ($orderId > 0 && self::METHOD_CODE === $method)
   ? $this->createPaymentUrl($orderId)
   : ['url' => null, 'error' => 'ERROR_PAYMENT_LINK'];

  $this->respondJson(
   null === $link['url'] ? ['error' => $this->language->get($link['error'])] : ['redirect' => $link['url']]
  );
 }

 /**
  * Bring the customer back from the Mobipaid payment page.
  *
  * OpenCart's session cookie is SameSite=Strict, so it is missing here; this page keeps
  * that cookie and moves on from the store itself, which makes the browser send it again.
  *
  * @return void
  */
 public function complete(): void
 {
  // OpenCart has just started a new, empty session; its cookie would sign the customer out.
  header_remove('Set-Cookie');

  $isCancelled = 'cancel' === ($this->request->get['status'] ?? '');
  $this->response->setOutput($this->load->view('extension/mobipaid/payment/mobipaid_return', [
   'url' => $this->link($isCancelled ? 'checkout/checkout' : 'checkout/success'),
   'button_continue' => $this->language->get('button_continue'),
  ]));
 }

 /**
  * Authenticate the payment webhook and apply the result.
  *
  * Rate limited per IP and size limited; the order is trusted only after the
  * HMAC token in the URL matches. Mobipaid retries on 500 only.
  *
  * @return void
  */
 public function callback(): void
 {
  $this->loadLanguage();
  $this->load->model(self::ROUTE);
  $this->load->model('checkout/order');
  $log = $this->model_extension_mobipaid_payment_mobipaid;
  $clientIp = (string)($this->request->server['REMOTE_ADDR'] ?? 'unknown');

  if ($this->isRateLimited($clientIp)) {
   $log->warning('Mobipaid webhook rejected: too many failed attempts from ' . $clientIp);
   $this->respond(429);
   return;
  }

  $body = (string)file_get_contents($this->input_stream, false, null, 0, self::MAX_BODY_BYTES + 1);
  if (strlen($body) > self::MAX_BODY_BYTES) {
   $log->warning('Mobipaid webhook rejected: body larger than ' . self::MAX_BODY_BYTES . ' bytes');
   $this->respond(413);
   return;
  }

  $order = $this->authenticate();
  if (null === $order) {
   $this->recordFailure($clientIp);
   $log->warning('Mobipaid webhook rejected from ' . $clientIp . ': unknown order or invalid token');
   $this->respond(403);
   return;
  }

  $payload = $this->parsePayload($body);
  if (null === $payload) {
   $log->warning('Mobipaid webhook rejected for order #' . $order['order_id'] . ': payload is not valid JSON');
   $this->respond(400);
   return;
  }

  $log->log('Mobipaid webhook received for order #' . $order['order_id'], $payload);
  $this->respond($this->applyResult($order, $this->normalisePayload($payload)));
 }

 /**
  * Refund a Mobipaid payment before an admin moves the order to the refund status.
  *
  * Runs before api/order (event mobipaid_refund). When the refund is refused, the API call is
  * blanked, so OpenCart changes nothing and afterOrderApi() can show the reason.
  *
  * @param string $route Route being called; required, so the method is not reachable by URL.
  * @param array $args Route arguments.
  * @return void
  */
 public function beforeOrderApi(string &$route, array &$args): void
 {
  $this->refund_error = '';
  if ('history_add' !== ($this->request->get['call'] ?? '')) {
   return;
  }

  $this->load->model('checkout/order');
  $this->load->model(self::ROUTE);

  $order = $this->model_checkout_order->getOrder((int)($this->request->post['order_id'] ?? 0));
  if (!$order || self::METHOD_CODE !== ($order['payment_method']['code'] ?? '')) {
   return;
  }

  $statusId = (int)($this->request->post['order_status_id'] ?? 0);
  $result = $this->model_extension_mobipaid_payment_mobipaid->refundPayment($order, $statusId);
  if ($result['status']) {
   return;
  }

  $this->loadLanguage();
  $this->refund_error = $this->language->get($result['errorMessage']);
  $this->request->get['call'] = '';
 }

 /**
  * Show why a refund was refused instead of OpenCart's generic API error.
  *
  * Runs after api/order (event mobipaid_refund); it changes the response
  * only when beforeOrderApi() stopped the status change.
  *
  * @param string $route Route that was called; required, so the method is not reachable by URL.
  * @param array $args Route arguments.
  * @param mixed $output Return value of the route.
  * @return void
  */
 public function afterOrderApi(string &$route, array &$args, &$output): void
 {
  if ('' !== $this->refund_error) {
   $this->response->setOutput((string)json_encode(['error' => $this->refund_error]));
  }
 }

 /**
  * Create the Mobipaid payment link of an order.
  *
  * A new reference secret is stored for every attempt, so only the latest
  * link can update the order; the link must be an https URL.
  *
  * @param int $orderId Order ID from the session.
  * @return array{url: ?string, error: string} Payment page URL, or null and the language key of the error.
  */
 private function createPaymentUrl(int $orderId): array
 {
  $this->load->model(self::ROUTE);
  $this->load->model('checkout/order');
  $model = $this->model_extension_mobipaid_payment_mobipaid;
  $order = $this->model_checkout_order->getOrder($orderId);

  if (!$order) {
   return ['url' => null, 'error' => 'ERROR_PAYMENT_LINK'];
  }

  $currency = (string)$order['currency_code'];
  $reference = 'oc-' . $orderId;
  $secret = Security::generateSecret();
  $model->saveTransaction($orderId, $reference, $secret);
  $token = Security::webhookToken((string)$orderId, $currency, $reference, $secret);

  $body = [
   'reference' => $reference,
   'payment_type' => 'DB',
   'currency' => $currency,
   'amount' => $this->orderAmount($order, $order['total']),
   'cart_items' => $this->getCartItems($order),
   'cancel_url' => $this->link(self::ROUTE . '.complete', '&status=cancel'),
   'return_url' => $this->link(self::ROUTE . '.complete'),
   'response_url' => $this->link(self::ROUTE . '.callback', '&mp_token=' . $token . '&order_id=' . $orderId),
  ];

  Api::configure($this->config->get('payment_mobipaid_access_key'));
  $response = Api::generatePosLink($body);
  $model->log('Mobipaid payment link response for order #' . $orderId, $response);
  $url = $response['body']['long_url'] ?? '';

  if ('success' === ($response['body']['result'] ?? '') && Security::isHttpsUrl($url)) {
   return ['url' => $url, 'error' => ''];
  }

  $model->warning('Mobipaid payment link failed for order #' . $orderId, [
   'code' => $response['response']['code'],
   'message' => Security::plainText($response['body']['message'] ?? ''),
  ]);

  $isCurrencyError = 'currency' === ($response['body']['error_field'] ?? '');

  return ['url' => null, 'error' => $isCurrencyError ? 'ERROR_CURRENCY' : 'ERROR_PAYMENT_LINK'];
 }

 /**
  * Build the cart items sent with the payment link.
  *
  * Unit prices include tax and are converted to the order currency;
  * names are decoded from the HTML entities OpenCart stores.
  *
  * @param array $order Order from checkout/order getOrder().
  * @return array Cart items with name, sku, qty and unit_price.
  */
 private function getCartItems(array $order): array
 {
  $items = [];
  foreach ($this->model_checkout_order->getProducts((int)$order['order_id']) as $item) {
   $items[] = [
    'name' => html_entity_decode((string)$item['name'], ENT_QUOTES, 'UTF-8'),
    'sku' => $this->getSku((int)$item['product_id']),
    'qty' => (int)$item['quantity'],
    'unit_price' => $this->orderAmount($order, (float)$item['price'] + (float)$item['tax']),
   ];
  }

  return $items;
 }

 /**
  * Get the SKU of a product.
  *
  * OpenCart 4.1.0.4 keeps it in the product codes, older 4.1 releases
  * in the product itself; a dash is sent when there is none.
  *
  * @param int $productId Product ID.
  * @return string SKU, or "-".
  */
 private function getSku(int $productId): string
 {
  $this->load->model('catalog/product');
  $product = $this->model_catalog_product->getProduct($productId);
  $sku = trim((string)($product['sku'] ?? ''));

  if ('' === $sku && isset($this->model_catalog_product->getCodes)) {
   foreach ($this->model_catalog_product->getCodes($productId) as $code) {
    if ('SKU' === strtoupper((string)$code['code'])) {
     $sku = trim((string)$code['value']);
    }
   }
  }

  return '' !== $sku ? html_entity_decode($sku, ENT_QUOTES, 'UTF-8') : '-';
 }

 /**
  * Convert an amount to the order currency.
  *
  * Uses the currency value saved on the order, so the amount
  * matches what the customer saw at checkout.
  *
  * @param array $order Order from checkout/order getOrder().
  * @param mixed $amount Amount in the store's default currency.
  * @return float Amount in the order currency.
  */
 private function orderAmount(array $order, $amount): float
 {
  $value = (float)$order['currency_value'];

  return (float)$this->currency->format((float)$amount, (string)$order['currency_code'], $value, false);
 }

 /**
  * Build an absolute store URL with plain ampersands.
  *
  * Every OpenCart 4 link carries the customer's language,
  * so the customer keeps it after paying.
  *
  * @param string $route Route.
  * @param string $args Extra query string, starting with &.
  * @return string Absolute URL.
  */
 private function link(string $route, string $args = ''): string
 {
  return $this->url->link($route, 'language=' . $this->config->get('config_language') . $args, true);
 }

 /**
  * Load the Mobipaid texts in the store language.
  *
  * English is loaded first, because OpenCart 4 shows the bare
  * key for a language the extension has no translation for.
  *
  * @return void
  */
 private function loadLanguage(): void
 {
  $this->load->language(self::ROUTE, '', 'en-gb');
  $this->load->language(self::ROUTE);
 }

 /**
  * Load the order a webhook is for and check its token.
  *
  * The order must use this payment method and have a stored attempt;
  * the token is compared in constant time.
  *
  * @return array|null Order, or null when it is unknown or the token is wrong.
  */
 private function authenticate(): ?array
 {
  $orderId = $this->request->get['order_id'] ?? '';
  $order = Security::isValidOrderId($orderId) ? $this->model_checkout_order->getOrder((int)$orderId) : [];

  if (!$order || self::METHOD_CODE !== ($order['payment_method']['code'] ?? '')) {
   return null;
  }

  $attempt = $this->model_extension_mobipaid_payment_mobipaid->getPaymentMobipaidData($order['order_id']);
  if (!$attempt || '' === (string)$attempt['secret_key']) {
   return null;
  }

  $expected = Security::webhookToken(
   (string)$order['order_id'],
   (string)$order['currency_code'],
   (string)$attempt['transaction_id'],
   (string)$attempt['secret_key']
  );

  return Security::verifyWebhookToken($this->request->get['mp_token'] ?? null, $expected) ? $order : null;
 }

 /**
  * Apply an authenticated payment result to its order.
  *
  * Amount (at the currency's decimal places) and currency must match the order,
  * and a paid order is never changed again, so replayed webhooks are safe.
  *
  * @param array $order Order from checkout/order getOrder().
  * @param array $result Normalised payment result.
  * @return int HTTP status: 200, 422 or 500.
  */
 private function applyResult(array $order, array $result): int
 {
  $log = $this->model_extension_mobipaid_payment_mobipaid;
  $orderId = (int)$order['order_id'];
  $decimals = (int)$this->currency->getDecimalPlace((string)$order['currency_code']);
  $isMatch = strtoupper((string)$order['currency_code']) === $result['currency']
   && Security::amountsMatch($result['amount'], $this->orderAmount($order, $order['total']), $decimals);

  if (!$isMatch) {
   $log->warning('Mobipaid webhook rejected for order #' . $orderId . ': amount or currency does not match');
   return 422;
  }

  $previous = $log->getMobipaidOrder($orderId);
  if ($previous && in_array($previous['result'], ['success', 'refunded'], true)) {
   $log->log('Mobipaid webhook ignored for order #' . $orderId . ': order is already paid');
   return 200;
  }

  $isPaid = 'ACK' === $result['status'];
  if ($isPaid && !Security::isValidPaymentId($result['payment_id'])) {
   $log->warning('Mobipaid webhook rejected for order #' . $orderId . ': missing or malformed payment ID');
   return 422;
  }

  $paymentId = Security::isValidPaymentId($result['payment_id']) ? $result['payment_id'] : '';
  $comment = $isPaid
   ? sprintf($this->language->get('TEXT_PAYMENT_SUCCESS'), $paymentId)
   : trim($this->language->get('TEXT_PAYMENT_FAILED') . ' ' . $result['message']);

  try {
   $statusId = $log->getOrderStatusId($isPaid ? 'processing' : 'failed');
   $this->model_checkout_order->addHistory($orderId, $statusId, $comment, false);

   // Saved last: if the order update fails, Mobipaid's retry must not find the payment as already handled.
   $log->saveOrder([
    'order_id' => $orderId,
    'payment_id' => $paymentId,
    'amount' => $result['amount'],
    'currency' => $result['currency'],
    'result' => $isPaid ? 'success' : 'failed',
   ]);
  } catch (\Throwable $e) {
   $log->warning('Mobipaid could not update order #' . $orderId . ': ' . $e->getMessage());
   return 500;
  }

  $log->log('Mobipaid webhook processed for order #' . $orderId . ': payment ' . ($isPaid ? 'successful' : 'failed'));

  return 200;
 }

 /**
  * Read the payment result from the request.
  *
  * Mobipaid posts {"response": "<JSON string>"} as form data or JSON;
  * a body that is the result object itself is accepted too.
  *
  * @param string $body Raw request body.
  * @return array|null Decoded payload, or null when it is not a JSON object.
  */
 private function parsePayload(string $body): ?array
 {
  $response = $this->request->post['response'] ?? null;

  if (is_string($response)) {
   // OpenCart HTML-encodes every POST value; the webhook JSON needs the raw text.
   $response = html_entity_decode($response, ENT_QUOTES, 'UTF-8');
  } elseif ('' !== $body) {
   $decoded = json_decode($body, true, 32);
   $response = is_array($decoded) && array_key_exists('response', $decoded) ? $decoded['response'] : $decoded;
  }

  if (is_string($response)) {
   $response = json_decode($response, true, 32);
  }

  return is_array($response) ? $response : null;
 }

 /**
  * Pick the payment fields out of the webhook payload.
  *
  * Top-level fields win over the nested `response` object; non-scalar values are dropped,
  * status and currency are upper-cased and the message is reduced to plain text.
  *
  * @param array $payload Decoded payload.
  * @return array Normalised result with status, payment_id, currency, amount and message.
  */
 private function normalisePayload(array $payload): array
 {
  $nested = is_array($payload['response'] ?? null) ? $payload['response'] : [];

  return [
   'status' => strtoupper($this->scalar($payload['status'] ?? $payload['result'] ?? '')),
   'payment_id' => $this->scalar($payload['payment_id'] ?? $nested['id'] ?? ''),
   'currency' => strtoupper($this->scalar($payload['currency'] ?? $nested['currency'] ?? '')),
   'amount' => $this->scalar($payload['amount'] ?? $nested['amount'] ?? ''),
   'message' => Security::plainText($payload['message'] ?? $payload['result_description'] ?? ''),
  ];
 }

 /**
  * Turn a payload value into a trimmed string.
  *
  * Arrays and objects become an empty string, so they
  * can never reach the order as data.
  *
  * @param mixed $value Payload value.
  * @return string Trimmed string.
  */
 private function scalar($value): string
 {
  return is_scalar($value) ? trim((string)$value) : '';
 }

 /**
  * Tell whether an IP has reached its webhook failure limit.
  *
  * Failures are counted in the OpenCart cache, so they
  * are shared by every PHP worker of the store.
  *
  * @param string $clientIp Client IP address.
  * @return bool True when the request must be refused.
  */
 private function isRateLimited(string $clientIp): bool
 {
  $entry = $this->cache->get($this->rateLimitKey($clientIp));

  return isset($entry['until'], $entry['count']) && $entry['until'] > time() && $entry['count'] >= self::MAX_FAILURES;
 }

 /**
  * Record one failed webhook attempt for an IP.
  *
  * The window restarts with each failure, so a client that
  * keeps failing stays blocked.
  *
  * @param string $clientIp Client IP address.
  * @return void
  */
 private function recordFailure(string $clientIp): void
 {
  $key = $this->rateLimitKey($clientIp);
  $entry = $this->cache->get($key);
  $count = (isset($entry['until'], $entry['count']) && $entry['until'] > time()) ? $entry['count'] : 0;

  $this->cache->set($key, ['count' => $count + 1, 'until' => time() + self::FAILURE_WINDOW]);
 }

 /**
  * Build the cache key of an IP's failure count.
  *
  * The IP is hashed, so the key only holds characters
  * that every OpenCart cache engine accepts.
  *
  * @param string $clientIp Client IP address.
  * @return string Cache key.
  */
 private function rateLimitKey(string $clientIp): string
 {
  return 'mobipaid.ratelimit.' . hash('sha256', $clientIp);
 }

 /**
  * Answer the webhook with a status and a fixed plain text body.
  *
  * The body is the reason phrase, so no order data
  * is ever echoed back.
  *
  * @param int $status HTTP status code.
  * @return void
  */
 private function respond(int $status): void
 {
  $text = self::STATUS_TEXT[$status];

  $this->response->addHeader('HTTP/1.1 ' . $status . ' ' . $text);
  $this->response->addHeader('Content-Type: text/plain; charset=utf-8');
  $this->response->setOutput($text);
 }

 /**
  * Answer the checkout page with JSON.
  *
  * Follows the OpenCart 4 convention of "redirect"
  * and "error" keys.
  *
  * @param array $data Response data.
  * @return void
  */
 private function respondJson(array $data): void
 {
  $this->response->addHeader('Content-Type: application/json');
  $this->response->setOutput((string)json_encode($data));
 }
}
