<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Auth;

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Config\IntegrationConfiguration;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Captcha\TurnstileVerifier;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use RylvaGreen\Infrastructure\Security\PwnedPasswordChecker;

final class AuthControllerFactory
{
  public static function create(): AuthController
  {
    try
    {
      return self::configuredController();
    }
    catch (HttpException $error)
    {
      throw $error;
    }
    catch (\Throwable)
    {
      throw new HttpException(503, 'AUTH_UNAVAILABLE', 'Layanan akun belum tersedia. Silakan coba lagi nanti.');
    }
  }

  private static function configuredController(): AuthController
  {
    $settings = require dirname(__DIR__, 4) . '/config/security.php';
    $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
    $settings['previousAppKey'] = AppConfig::get('APP_KEY_PREVIOUS');
    $settings['googleAvailable'] = false;
    try
    {
      $settings['googleAvailable'] = $settings['policyVersion'] !== '' && AppConfig::boolean('GOOGLE_ENABLED')
        && IntegrationConfiguration::googleFromEnvironment()['enabled'];
    }
    catch (\InvalidArgumentException | \RuntimeException)
    {
      // Login dengan kata sandi tetap tersedia ketika konfigurasi opsional Google tidak valid.
    }
    if ($settings['appKey'] === '' || strlen($settings['sessionSecret']) < 32)
    {
      throw new HttpException(503, 'AUTH_UNAVAILABLE', 'Layanan akun belum dikonfigurasi. Silakan coba lagi nanti.');
    }
    return new AuthController(DatabaseConnection::get(), $settings,
      new TurnstileVerifier($settings['captchaSecretKey'], parse_url($settings['baseUrl'], PHP_URL_HOST)),
      new PwnedPasswordChecker(), SmtpConfiguration::transport());
  }
}
