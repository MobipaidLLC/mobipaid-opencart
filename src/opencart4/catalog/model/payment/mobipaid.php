<?php

/**
 * Copyright © Mobipaid.
 * Licensed under the GNU General Public License v3.0 or later; see LICENSE.
 */

namespace Opencart\Catalog\Model\Extension\Mobipaid\Payment;

use Opencart\System\Library\Extension\Mobipaid\Api;
use Opencart\System\Library\Extension\Mobipaid\Security;

/**
 * Catalog model of the Mobipaid payment method for OpenCart 4.
 *
 * Offers the method at checkout, stores payment attempts and results,
 * runs refunds and writes the redacted Mobipaid log.
 *
 * @since 1.2.0
 */
class Mobipaid extends \Opencart\System\Engine\Model
{
 /**
  * Order status used for paid orders when none is configured (OpenCart "Processing").
  */
 public const DEFAULT_PROCESSING_STATUS_ID = 2;

 /**
  * Order status used for failed payments when none is configured (OpenCart "Failed").
  */
 public const DEFAULT_FAILED_STATUS_ID = 10;

 /**
  * Order status that triggers a refund when none is configured (OpenCart "Refunded").
  */
 public const DEFAULT_REFUND_STATUS_ID = 11;

 /**
  * Log file written in the OpenCart logs folder.
  */
 public const LOG_FILE = 'mobipaid.log';

 /**
  * Offer the payment method at checkout.
  *
  * Shown when it is enabled for the address geo zone and the cart has no subscription, which
  * Mobipaid links cannot renew; the configured title wins over the translated name.
  *
  * @param array $address Payment address; empty when the store does not ask for one.
  * @return array Method data, or an empty array when not available.
  */
 public function getMethods(array $address = []): array
 {
  $this->load->language('extension/mobipaid/payment/mobipaid', '', 'en-gb');
  $this->load->language('extension/mobipaid/payment/mobipaid');

  if ($this->cart->hasSubscription() || !$this->isInGeoZone($address)) {
   return [];
  }

  $title = trim((string)$this->config->get('payment_mobipaid_title'));
  $name = '' !== $title ? $title : $this->language->get('FRONTEND_PM_MOBIPAID');

  return [
   'code' => 'mobipaid',
   'name' => $name,
   'option' => ['mobipaid' => ['code' => 'mobipaid.mobipaid', 'name' => $name]],
   'sort_order' => (int)$this->config->get('payment_mobipaid_sort_order'),
  ];
 }

 /**
  * Get the configured order status of a payment outcome.
  *
  * Falls back to the OpenCart default status of the same name
  * when the merchant has not chosen one yet.
  *
  * @param string $type processing, failed or refund.
  * @return int Order status ID.
  */
 public function getOrderStatusId(string $type): int
 {
  $defaults = [
   'processing' => self::DEFAULT_PROCESSING_STATUS_ID,
   'failed' => self::DEFAULT_FAILED_STATUS_ID,
   'refund' => self::DEFAULT_REFUND_STATUS_ID,
  ];
  $configured = (int)$this->config->get('payment_mobipaid_' . $type . '_status_id');

  return $configured > 0 ? $configured : $defaults[$type];
 }

 /**
  * Write an informational message when the debug log is enabled.
  *
  * Used for the normal payment flow; the message and context
  * are redacted before they are written.
  *
  * @param string $message Message text.
  * @param array $context Extra data, redacted before writing.
  * @return void
  */
 public function log($message, array $context = []): void
 {
  if ($this->config->get('payment_mobipaid_debug')) {
   $this->writeLog('INFO', (string)$message, $context);
  }
 }

 /**
  * Write a warning, whether or not the debug log is enabled.
  *
  * Used for rejected webhooks and failed API calls, which
  * the merchant must be able to see after the fact.
  *
  * @param string $message Message text.
  * @param array $context Extra data, redacted before writing.
  * @return void
  */
 public function warning($message, array $context = []): void
 {
  $this->writeLog('WARNING', (string)$message, $context);
 }

 /**
  * Get the stored payment attempt of an order.
  *
  * Holds the Mobipaid reference and the secret that signs
  * the webhook token of the latest attempt.
  *
  * @param int $orderId Order ID.
  * @return array|false Row with transaction_id and secret_key, or false.
  */
 public function getPaymentMobipaidData($orderId)
 {
  $query = $this->db->query(
   "SELECT * FROM `" . DB_PREFIX . "payment_mobipaid_data` WHERE order_id = '" . (int)$orderId
    . "' ORDER BY id DESC LIMIT 1"
  );

  return $query->num_rows ? $query->row : false;
 }

 /**
  * Store a new payment attempt of an order.
  *
  * The reference and secret replace those of an earlier attempt,
  * so only the latest payment link can update the order.
  *
  * @param int $orderId Order ID.
  * @param string $transactionId Mobipaid reference.
  * @param string $secretKey Per-order webhook secret.
  * @return void
  */
 public function saveTransaction($orderId, $transactionId, $secretKey): void
 {
  $orderId = (int)$orderId;
  $transactionId = $this->db->escape((string)$transactionId);
  $secretKey = $this->db->escape((string)$secretKey);

  if ($this->getPaymentMobipaidData($orderId)) {
   $this->db->query(
    "UPDATE `" . DB_PREFIX . "payment_mobipaid_data` SET transaction_id = '" . $transactionId
     . "', secret_key = '" . $secretKey . "' WHERE order_id = '" . $orderId . "'"
   );
   return;
  }

  $this->db->query(
   "INSERT INTO `" . DB_PREFIX . "payment_mobipaid_data` SET order_id = '" . $orderId
    . "', transaction_id = '" . $transactionId . "', secret_key = '" . $secretKey . "'"
  );
 }

 /**
  * Get the latest payment result of an order.
  *
  * Used to ignore repeated webhooks for a paid order
  * and to find the payment to refund.
  *
  * @param int $orderId Order ID.
  * @return array|false Payment result row, or false.
  */
 public function getMobipaidOrder($orderId)
 {
  $query = $this->db->query(
   "SELECT * FROM `" . DB_PREFIX . "payment_mobipaid_orders` WHERE order_id = '" . (int)$orderId
    . "' ORDER BY id DESC LIMIT 1"
  );

  return $query->num_rows ? $query->row : false;
 }

 /**
  * Save a payment result.
  *
  * Every value is cast or escaped, because the payment ID, amount
  * and currency come from the webhook body.
  *
  * @param array $data order_id, payment_id, amount, currency and result.
  * @return void
  */
 public function saveOrder($data): void
 {
  $this->db->query(
   "INSERT INTO `" . DB_PREFIX . "payment_mobipaid_orders` SET order_id = '" . (int)$data['order_id']
    . "', payment_id = '" . $this->db->escape((string)$data['payment_id'])
    . "', amount = '" . (float)$data['amount']
    . "', currency = '" . $this->db->escape(substr((string)$data['currency'], 0, 3))
    . "', result = '" . $this->db->escape(substr((string)$data['result'], 0, 8)) . "'"
  );
 }

 /**
  * Refund the Mobipaid payment of an order when it moves to the refund status.
  *
  * Called from the order history event; every other status
  * change passes through untouched, and a payment is refunded only once.
  *
  * @param array $orderInfo Order from checkout/order getOrder().
  * @param int $orderStatusId New order status ID.
  * @return array status, order_status_id and successMessage or errorMessage.
  */
 public function refundPayment($orderInfo, $orderStatusId): array
 {
  $result = ['status' => true, 'order_status_id' => (int)$orderStatusId, 'successMessage' => 'text_success'];

  if ((int)$orderStatusId !== $this->getOrderStatusId('refund')) {
   return $result;
  }

  $payment = $this->getMobipaidOrder($orderInfo['order_id'] ?? 0);

  if ($payment && 'refunded' === $payment['result']) {
   $result['successMessage'] = 'SUCCESS_MOBIPAID_REFUND_PAYMENT';
   return $result;
  }

  if (!$payment || 'success' !== $payment['result'] || !Security::isValidPaymentId($payment['payment_id'])) {
   return $this->refundError($orderStatusId, 'ERROR_MOBIPAID_REFUND_PAYMENT');
  }

  Api::configure($this->config->get('payment_mobipaid_access_key'));
  $response = Api::doRefund($payment['payment_id'], [
   'email' => (string)($orderInfo['email'] ?? ''),
   'amount' => (float)$payment['amount'],
  ]);
  $this->log('Mobipaid refund response for order #' . (int)$payment['order_id'], $response);

  if ('refund' !== ($response['body']['status'] ?? '')) {
   $this->warning('Mobipaid refund failed for order #' . (int)$payment['order_id'], $response);
   return $this->refundError($orderStatusId, 'FAILED_MOBIPAID_REFUND_PAYMENT');
  }

  $this->db->query(
   "UPDATE `" . DB_PREFIX . "payment_mobipaid_orders` SET result = 'refunded' WHERE id = '" . (int)$payment['id'] . "'"
  );
  $result['successMessage'] = 'SUCCESS_MOBIPAID_REFUND_PAYMENT';

  return $result;
 }

 /**
  * Build the result of a refund that did not happen.
  *
  * The order history API shows the message and keeps
  * the order in its current status.
  *
  * @param int $orderStatusId Requested order status ID.
  * @param string $message Language key of the error.
  * @return array status false, order_status_id and errorMessage.
  */
 protected function refundError($orderStatusId, string $message): array
 {
  return ['status' => false, 'order_status_id' => (int)$orderStatusId, 'errorMessage' => $message];
 }

 /**
  * Tell whether the address is in the configured geo zone.
  *
  * Without a geo zone every address is accepted; a store that asks for no
  * address cannot be limited by zone, as with OpenCart's own methods.
  *
  * @param array $address Payment address.
  * @return bool True when the method may be offered.
  */
 private function isInGeoZone(array $address): bool
 {
  $geoZoneId = (int)$this->config->get('payment_mobipaid_geo_zone_id');
  if (!$geoZoneId || !$address) {
   return true;
  }

  $this->load->model('localisation/geo_zone');
  $countryId = (int)($address['country_id'] ?? 0);
  $zoneId = (int)($address['zone_id'] ?? 0);

  return (bool)$this->model_localisation_geo_zone->getGeoZone($geoZoneId, $countryId, $zoneId);
 }

 /**
  * Append one redacted line to the Mobipaid log.
  *
  * Card numbers, keys, tokens and personal data are masked
  * before anything reaches the disk.
  *
  * @param string $level Log level.
  * @param string $message Message text.
  * @param array $context Extra data.
  * @return void
  */
 private function writeLog(string $level, string $message, array $context): void
 {
  $line = date('Y-m-d H:i:s') . ' ' . $level . ' ' . Security::redact($message);

  if ([] !== $context) {
   $line .= ' ' . json_encode(Security::redact($context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

  file_put_contents(DIR_LOGS . self::LOG_FILE, $line . "\n", FILE_APPEND | LOCK_EX);
 }
}
