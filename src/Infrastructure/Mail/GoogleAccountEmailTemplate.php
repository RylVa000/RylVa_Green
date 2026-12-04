<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

use InvalidArgumentException;

final class GoogleAccountEmailTemplate
{
  public static function linkCode(string $name, string $code, string $baseUrl): array
  {
    if (!preg_match('/^[0-9]{6}$/D', $code))
    {
      throw new InvalidArgumentException('A Google linking code requires six digits.');
    }
    $body = '<p>' . AccountEmailLayout::greeting($name) . '</p>'
      . '<p>Gunakan kode ini untuk membuktikan kepemilikan akun RylVa Green sebelum menautkan Google.</p>'
      . '<p style="padding:24px;background:#F8F9FA;text-align:center;font-size:36px;font-weight:700;letter-spacing:8px;">'
      . $code . '</p><p>Berlaku 10 menit dan hanya dapat digunakan sekali. Jangan bagikan kode ini.</p>';
    return ['subject' => $code . ' - Tautkan Google ke RylVa Green',
      'text' => 'Kode penautan Google RylVa Green: ' . $code . "\n\n"
        . "Masukkan kode di halaman penautan akun. Berlaku 10 menit dan hanya sekali pakai.\n"
        . 'Jika Anda tidak meminta penautan ini, abaikan email ini.',
      'html' => AccountEmailLayout::render('Tautkan akun Google', 'Kode penautan akun Anda: ' . $code . '.',
        $body, 'Jika Anda tidak meminta penautan ini, abaikan email ini. Akun belum ditautkan.', $baseUrl)];
  }

  public static function linked(string $name, string $baseUrl): array
  {
    $helpUrl = AccountEmailLayout::pageUrl($baseUrl, '/pages/public/contact.html');
    $body = '<p>' . AccountEmailLayout::greeting($name) . '</p>'
      . '<p>Identitas Google baru saja ditautkan ke akun RylVa Green Anda setelah pembuktian kepemilikan.</p>'
      . '<p>Jika ini bukan tindakan Anda, segera pulihkan akun dan hubungi bantuan.</p>'
      . AccountEmailLayout::action('Hubungi Bantuan', $helpUrl);
    return ['subject' => 'Google ditautkan ke akun RylVa Green',
      'text' => "Google baru saja ditautkan ke akun RylVa Green Anda.\n"
        . 'Jika Anda tidak melakukannya, segera pulihkan akun dan hubungi bantuan: ' . $helpUrl,
      'html' => AccountEmailLayout::render('Google berhasil ditautkan', 'Pemberitahuan keamanan akun RylVa Green.',
        $body, 'Jika Anda melakukan tindakan ini, tidak diperlukan tindakan tambahan.', $baseUrl)];
  }
}
