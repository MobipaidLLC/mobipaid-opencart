<?php

// phpcs:ignoreFile

namespace Mobipaid\OpenCart\Test\Unit\OpenCart4;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The two OpenCart versions ship separately, so what they share is copied; this keeps the copies equal. */
final class ParityTest extends TestCase
{
 public static function libraries(): array
 {
  return [['mobipaidapi', 'api'], ['mobipaidsecurity', 'security'], ['mobipaidposlink', 'pos_link']];
 }

 #[DataProvider('libraries')]
 public function test_library_equals_the_opencart_3_class(string $three, string $four): void
 {
  $this->assertSame(
   self::code(MOBIPAID_SRC . '/catalog/controller/mobipaid/' . $three . '.php'),
   self::code(MOBIPAID_SRC4 . '/system/library/' . $four . '.php')
  );
 }

 public function test_translations_equal_opencart_3(): void
 {
  foreach (['admin', 'catalog'] as $app) {
   $files = glob(MOBIPAID_SRC . '/' . $app . '/language/*/extension/payment/mobipaid.php');
   $this->assertCount(19, $files);
   foreach ($files as $file) {
    $copy = MOBIPAID_SRC4 . '/' . $app . '/language/' . basename(dirname($file, 3)) . '/payment/mobipaid.php';
    $expected = self::strings($file);
    if ('admin' === $app) {
     $expected = array_combine(str_replace('text_success', 'text_setup', array_keys($expected)), $expected);
     $expected['text_mobipaid'] = str_replace('src="', 'src="../extension/mobipaid/admin/', $expected['text_mobipaid']);
    }
    $this->assertSame($expected, self::strings($copy), $copy);
   }
  }
 }

 public function test_install_json_has_the_extension_version(): void
 {
  $install = json_decode((string)file_get_contents(MOBIPAID_SRC4 . '/install.json'), true);

  $this->assertSame(\Opencart\System\Library\Extension\Mobipaid\Api::VERSION, $install['version']);
 }

 private static function strings(string $file): array
 {
  $_ = [];
  require $file;

  return $_;
 }

 /** PHP source without what has to differ: namespace, includes, class prefix and spacing. */
 private static function code(string $file): string
 {
  $code = (string)file_get_contents($file);
  $code = (string)preg_replace('/^(namespace|require_once) .*$/m', '', $code);

  return (string)preg_replace(['/\bMobipaid(Api|Security|PosLink)\b/', '/\s+/'], ['$1', ' '], $code);
 }
}
