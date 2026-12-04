<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Infrastructure\Security\PolicyRelease;

return [
  'backendEnabled' => AppConfig::boolean('BACKEND_ENABLED'),
  'policyVersion' => PolicyRelease::activeVersion(dirname(__DIR__), AppConfig::get('POLICY_VERSION', '')),
  'appKey' => AppConfig::get('APP_KEY', ''),
  'sessionSecret' => AppConfig::get('SESSION_SECRET', ''),
  'loginIpFailureLimit' => (int) AppConfig::get('AUTH_LOGIN_IP_LIMIT', '20'),
  'captchaProvider' => AppConfig::get('CAPTCHA_PROVIDER', ''),
  'captchaSiteKey' => AppConfig::get('CAPTCHA_SITE_KEY', ''),
  'captchaSecretKey' => AppConfig::get('CAPTCHA_SECRET_KEY', ''),
];
