<?php

// phpcs:ignoreFile

namespace Mobipaid\OpenCart\Test\Doubles;

/** The OpenCart 4 checkout/order, catalog/product and localisation/geo_zone models. */
final class FakeModels4
{
 public array $orders = [];
 public array $history = [];
 public ?\Throwable $historyError = null;
 public array $orderProducts = [];
 public array $products = [];
 public array $codes = [];
 public array $geoZone = [];

 /** OpenCart 4 proxies hold model methods as properties; 4.1.0.0 - 4.1.0.2 have no getCodes. */
 public ?bool $getCodes = true;

 public function getOrder(int $orderId): array
 {
  return $this->orders[$orderId] ?? [];
 }

 public function getProducts(int $orderId): array
 {
  return $this->orderProducts;
 }

 public function getProduct(int $productId): array
 {
  return $this->products[$productId] ?? [];
 }

 public function getCodes(int $productId): array
 {
  return $this->codes[$productId] ?? [];
 }

 public function getGeoZone(int $geoZoneId, int $countryId, int $zoneId): array
 {
  return [$geoZoneId, $countryId, $zoneId] === [3, 222, 7] ? ['geo_zone_id' => 3] : [];
 }

 public function addHistory(int $orderId, int $statusId, string $comment = '', bool $notify = false): void
 {
  if (null !== $this->historyError) {
   throw $this->historyError;
  }
  $this->history[] = ['order_id' => $orderId, 'status_id' => $statusId, 'comment' => $comment, 'notify' => $notify];
 }
}
