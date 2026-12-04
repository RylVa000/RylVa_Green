<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

use InvalidArgumentException;

final class VerificationEmailTemplate
{
  public static function create(string $name, string $code, string $baseUrl): array
  {
    if (!preg_match('/^[0-9]{6}$/D', $code))
    {
      throw new InvalidArgumentException('A verification email requires exactly six digits.');
    }
    $theme = AccountEmailLayout::THEME;
    $greeting = AccountEmailLayout::greeting($name);
    $helpUrl = AccountEmailLayout::pageUrl($baseUrl, '/pages/public/contact.html');
    $body = <<<HTML
              <p style="margin:0 0 20px;font-size:16px;line-height:1.7;overflow-wrap:anywhere;">{$greeting}</p>
              <p style="margin:0 0 24px;font-size:16px;line-height:1.7;">
                Gunakan kode berikut untuk memverifikasi alamat email dan mengaktifkan akun RylVa Green Anda.
              </p>
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                <tr>
                  <td align="center" style="padding:24px 12px;background:{$theme['soft']};border-radius:12px;">
                    <p style="margin:0 0 12px;color:{$theme['muted']};font-size:14px;">Kode verifikasi Anda</p>
                    <p style="margin:0;color:{$theme['ink']};font-size:36px;font-weight:700;letter-spacing:8px;line-height:1.4;">{$code}</p>
                  </td>
                </tr>
              </table>
              <p style="margin:20px 0 0;font-size:15px;line-height:1.7;text-align:center;">
                Berlaku selama <strong>10 menit</strong> dan hanya dapat digunakan sekali.
              </p>
              <p style="margin:20px 0 0;font-size:15px;line-height:1.7;">
                Masukkan kode pada halaman verifikasi yang sedang Anda buka. Jangan bagikan kode ini kepada siapa pun.
              </p>
HTML;
    $plainName = trim($name) !== '' ? trim($name) : 'Pelanggan RylVa Green';
    return [
      'subject' => $code . ' - Kode verifikasi RylVa Green',
      'text' => 'Kode verifikasi RylVa Green Anda: ' . $code . "\n\nHalo, " . $plainName . ".\n\n"
        . "Masukkan kode di atas pada halaman verifikasi untuk mengaktifkan akun RylVa Green.\n"
        . "Kode berlaku 10 menit dan hanya dapat digunakan sekali.\n\n"
        . "Jangan bagikan kode ini. Jika Anda tidak meminta pendaftaran ini, abaikan email ini.\n\n"
        . 'Butuh bantuan? ' . $helpUrl . "\nRylVa Green",
      'html' => AccountEmailLayout::render('Verifikasi email Anda',
        'Kode verifikasi Anda: ' . $code . '. Berlaku 10 menit untuk verifikasi email RylVa Green.',
        $body, 'Jika Anda tidak meminta pendaftaran ini, abaikan email ini.', $baseUrl),
    ];
  }
}
