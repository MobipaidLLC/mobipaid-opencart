<?php

// phpcs:ignoreFile

namespace Mobipaid\OpenCart\Test\Unit\OpenCart4;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/** Renders the templates with Twig as OpenCart 4 does (autoescape off). */
final class TemplateTest extends TestCase
{
 private function render(string $app, string $template, array $data): string
 {
  $loader = new FilesystemLoader(MOBIPAID_SRC4 . '/' . $app . '/view/template/payment');

  return (new Environment($loader, ['autoescape' => false]))->render($template, $data);
 }

 public function test_admin_form_has_a_field_and_error_slot_for_every_setting(): void
 {
  $html = $this->render('admin', 'mobipaid.twig', [
   'access_key_saved' => true,
   'payment_mobipaid_access_key' => 'mp_live_mustnotshow',
   'text_setup' => 'Setup hint',
   'order_statuses' => [['order_status_id' => '2', 'name' => 'Processing']],
   'payment_mobipaid_processing_status_id' => 2,
   'payment_mobipaid_status' => '1',
  ]);

  $this->assertStringNotContainsString('mp_live_mustnotshow', $html);
  $this->assertStringNotContainsString('Setup hint', $html);
  $this->assertStringContainsString('<option value="2" selected>Processing</option>', $html);
  $this->assertStringContainsString('value="1" id="input-status" class="form-check-input" checked/>', $html);
  $this->assertStringContainsString('value="1" id="input-debug" class="form-check-input"/>', $html);
  foreach (['title', 'description', 'access_key', 'processing_status_id', 'failed_status_id', 'refund_status_id', 'debug', 'geo_zone_id', 'status', 'sort_order'] as $field) {
   $this->assertStringContainsString('name="payment_mobipaid_' . $field . '"', $html);
  }
  $this->assertStringContainsString('id="error-access-key"', $html);
  $this->assertStringContainsString('id="error-order-status"', $html);
  $this->assertStringContainsString('Setup hint', $this->render('admin', 'mobipaid.twig', ['text_setup' => 'Setup hint']));
 }

 public function test_confirm_button_escapes_script_values(): void
 {
  $html = $this->render('catalog', 'mobipaid.twig', ['action' => "https://shop.test/'x", 'error_payment_link' => "Can't </script>"]);

  $this->assertStringContainsString('id="button-confirm"', $html);
  $this->assertStringNotContainsString("/'x", $html);
  $this->assertSame(1, substr_count($html, '</script>'));
  $this->assertStringNotContainsString('<p>', $html);
 }

 public function test_return_page_moves_on_to_the_store(): void
 {
  $html = $this->render('catalog', 'mobipaid_return.twig', ['url' => 'https://shop.test/?a=1&b="', 'button_continue' => 'Continue']);

  $this->assertStringContainsString('content="0;url=https://shop.test/?a=1&amp;b=&quot;"', $html);
  $this->assertStringContainsString('>Continue</a>', $html);
 }
}
