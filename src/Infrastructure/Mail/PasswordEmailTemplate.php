<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

use InvalidArgumentException;

final class PasswordEmailTemplate
{
  public static function staffChanged(string $name, string $baseUrl): array
  {
    $url = AccountEmailLayout::pageUrl($baseUrl, '/pages/auth/staff-login.html') . '&view=help';
    $greeting = AccountEmailLayout::greeting($name);
    $action = AccountEmailLayout::action('Bantuan Akses Staf', $url);
    $body = <<<HTML
              <p style="margin:0 0 20px;font-size:16px;line-height:1.7;">{$greeting}</p>
              <p style="margin:0 0 20px;font-size:16px;line-height:1.7;">
                Kata sandi akun staf RylVa Green Anda telah diubah. Sesi perangkat lain sudah diakhiri.
                Autentikator dan kode cadangan Anda tetap berlaku.
              </p>
              <p style="margin:0;font-size:16px;line-height:1.7;">
                Jika perubahan ini bukan dari Anda, segera hubungi SuperAdmin lain melalui prosedur bantuan akun staf.
              </p>
{$action}
HTML;
    return ['subject' => 'Kata sandi akun staf RylVa Green diubah',
      'text' => "Kata sandi akun staf Anda telah diubah. Sesi perangkat lain sudah diakhiri.\n\n"
        . "Jika bukan Anda, segera hubungi SuperAdmin lain melalui prosedur bantuan akun staf:\n" . $url,
      'html' => AccountEmailLayout::render('Kata sandi staf telah diubah', 'Pemberitahuan keamanan akun staf RylVa Green.',
        $body, 'Jangan bagikan kata sandi atau kode autentikator melalui balasan email.', $baseUrl)];
  }

  public static function recovery(string $name, string $token, string $baseUrl): array
  {
    if (!preg_match('/^[a-f0-9]{64}$/D', $token))
    {
      throw new InvalidArgumentException('A password recovery email requires a valid token.');
    }
    $url = AccountEmailLayout::pageUrl($baseUrl, '/pages/auth/reset-password.html') . '#token=' . $token;
    $greeting = AccountEmailLayout::greeting($name);
    $action = AccountEmailLayout::action('Atur Ulang Kata Sandi', $url);
    $body = <<<HTML
              <p style="margin:0 0 20px;font-size:16px;line-height:1.7;overflow-wrap:anywhere;">{$greeting}</p>
              <p style="margin:0 0 20px;font-size:16px;line-height:1.7;">
                Kami menerima permintaan untuk mengatur ulang kata sandi akun RylVa Green Anda.
                Gunakan tombol di bawah untuk membuat kata sandi baru.
              </p>
              <p style="margin:0;font-size:15px;line-height:1.7;">
                Tautan berlaku <strong>15 menit</strong> dan hanya dapat digunakan sekali.
              </p>
{$action}
HTML;
    return [
      'subject' => 'Pemulihan kata sandi RylVa Green',
      'text' => "Atur ulang kata sandi akun RylVa Green Anda.\n\n"
        . "Gunakan tautan berikut dalam 15 menit. Tautan hanya dapat digunakan sekali:\n" . $url
        . "\n\nJangan bagikan tautan ini. Abaikan email ini jika Anda tidak meminta pemulihan.\n"
        . 'Bantuan: ' . AccountEmailLayout::pageUrl($baseUrl, '/pages/public/contact.html'),
      'html' => AccountEmailLayout::render('Atur ulang kata sandi Anda',
        'Pulihkan akses akun RylVa Green. Tautan berlaku 15 menit.', $body,
        'Jika Anda tidak meminta pemulihan, abaikan email ini. Jangan bagikan tautan ini kepada siapa pun.', $baseUrl),
    ];
  }

  public static function changed(string $name, string $baseUrl): array
  {
    $url = AccountEmailLayout::pageUrl($baseUrl, '/pages/auth/forgot-password.html');
    $greeting = AccountEmailLayout::greeting($name);
    $action = AccountEmailLayout::action('Amankan Akun', $url);
    $body = <<<HTML
              <p style="margin:0 0 20px;font-size:16px;line-height:1.7;overflow-wrap:anywhere;">{$greeting}</p>
              <p style="margin:0 0 20px;font-size:16px;line-height:1.7;">
                Kata sandi akun RylVa Green Anda baru saja diubah.
                Jika Anda melakukan perubahan ini, tidak ada tindakan lain yang perlu dilakukan.
              </p>
              <h2 style="margin:28px 0 12px;font-size:18px;line-height:1.5;">Jika perubahan ini bukan dari Anda</h2>
              <p style="margin:0;font-size:16px;line-height:1.7;">
                Segera pulihkan akses akun dan buat kata sandi baru yang belum pernah Anda gunakan.
                Hubungi kami jika Anda masih mengalami kendala.
              </p>
{$action}
HTML;
    return [
      'subject' => 'Kata sandi RylVa Green diubah',
      'text' => "Kata sandi akun Anda baru saja diubah.\n\n"
        . "Jika Anda melakukannya, tidak ada tindakan lain yang diperlukan.\n"
        . "Jika bukan Anda, pulihkan akses akun melalui tautan berikut:\n" . $url
        . "\n\nBantuan: " . AccountEmailLayout::pageUrl($baseUrl, '/pages/public/contact.html'),
      'html' => AccountEmailLayout::render('Kata sandi Anda telah diubah',
        'Pemberitahuan keamanan akun RylVa Green Anda.', $body,
        'Kami tidak pernah meminta kata sandi atau kode verifikasi melalui balasan email.', $baseUrl),
    ];
  }
}
