<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Auth;

use Closure;
use PDO;
use RylvaGreen\Config\AppConfig;
use RylvaGreen\Config\IntegrationConfiguration;
use RylvaGreen\Domain\Accounts\Services\AuthInput;
use RylvaGreen\Domain\Accounts\Services\GoogleIdentityService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Captcha\TurnstileVerifier;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Identity\GoogleOidcClient;
use RylvaGreen\Infrastructure\Integration\IntegrationFailure;
use RylvaGreen\Infrastructure\Mail\AuthMailDispatcher;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\MailTransportInterface;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\SecurityEventLogger;
use RylvaGreen\Infrastructure\Security\SessionService;
use Throwable;

final class GoogleOidcController
{
  private readonly Closure $captcha;
  private readonly AuthMailOutbox $outbox;
  private readonly GoogleIdentityService $identities;
  private readonly MySqlRateLimiter $limiter;

  public function __construct(private readonly PDO $connection, private readonly array $settings,
    private readonly GoogleOidcClient $provider, callable $captcha,
    private readonly ?MailTransportInterface $transport)
  {
    $this->captcha = Closure::fromCallable($captcha);
    $this->outbox = new AuthMailOutbox($connection, new SecretBoxCrypto($settings['appKey'], $settings['previousAppKey'] ?? null));
    $this->identities = new GoogleIdentityService($connection, $this->outbox, $settings['sessionSecret'],
      $settings['baseUrl'], $settings['policyVersion']);
    $this->limiter = new MySqlRateLimiter($connection, $settings['sessionSecret']);
  }

  public static function create(): self
  {
    try
    {
      $root = dirname(__DIR__, 4);
      $google = IntegrationConfiguration::googleFromEnvironment();
      $settings = require $root . '/config/security.php';
      $settings['baseUrl'] = AppConfig::get('APP_BASE_URL');
      $settings['previousAppKey'] = AppConfig::get('APP_KEY_PREVIOUS');
      if (!$settings['backendEnabled'] || !$google['enabled'] || strlen($settings['sessionSecret']) < 32)
      {
        throw new HttpException(503, 'GOOGLE_UNAVAILABLE', 'Masuk dengan Google belum tersedia. Gunakan email dan kata sandi.');
      }
      return new self(DatabaseConnection::get(), $settings,
        new GoogleOidcClient($google, $root . '/storage/cache/google-signing-keys.json'),
        new TurnstileVerifier($settings['captchaSecretKey'], parse_url($settings['baseUrl'], PHP_URL_HOST)),
        SmtpConfiguration::transport());
    }
    catch (HttpException $error)
    {
      throw $error;
    }
    catch (Throwable)
    {
      throw new HttpException(503, 'GOOGLE_UNAVAILABLE', 'Masuk dengan Google belum tersedia. Gunakan email dan kata sandi.');
    }
  }

  public function handle(Request $request, string $action): Response
  {
    $session = new SessionService($this->connection, 'PELANGGAN');
    try
    {
      $session->start();
      $this->rate('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60);
      if ($action === 'callback')
      {
        return $this->callback($request, $session);
      }
      if ($request->method !== 'GET')
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      }
      if (strlen($request->body) > 8192)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isian terlalu panjang. Periksa kembali formulir.');
      }
      if ($action === 'context')
      {
        $identity = $this->pending();
        $resolved = $this->identities->resolve($identity);
        return Response::json(['state' => $resolved['state'], 'email' => $identity['email'], 'name' => $identity['name'],
          'passwordAvailable' => !empty($resolved['account']['hash_kata_sandi']),
          'emailCodeAvailable' => $this->transport !== null, 'policyVersion' => $this->settings['policyVersion'],
          'expiresAt' => $identity['expiresAt'] * 1000, 'challenge' => $this->publicChallenge(),
          'csrfToken' => $_SESSION['csrfToken'], 'isPreview' => false]);
      }
      $input = $request->jsonObject();
      if ($action === 'start')
      {
        if (isset($_SESSION['accountId']))
        {
          $session->account();
          return Response::json(['outcome' => 'authenticated', 'isPreview' => false]);
        }
        unset($_SESSION['googleLinkChallenge']);
        $authorizationUrl = $this->provider->begin($_SESSION, AuthInput::text($input, 'returnTo', 2048));
        $_SESSION['googleAuthorization']['remember'] = ($input['remember'] ?? false) === true;
        return Response::json(['authorizationUrl' => $authorizationUrl, 'isPreview' => false]);
      }
      if ($action === 'cancel')
      {
        unset($_SESSION['googleIdentity'], $_SESSION['googleAuthorization'], $_SESSION['googleLinkChallenge']);
        return Response::json(['outcome' => 'cancelled', 'isPreview' => false]);
      }
      $identity = $this->pending();
      if ($action === 'create')
      {
        $this->rate('RL-03', 'ip:' . ClientIpResolver::resolve(), 5, 3600);
        ($this->captcha)(AuthInput::text($input, 'captchaToken', 2048, false), 'register');
        $account = $this->identities->create($identity, $input, $request);
        $session->authenticate($account, false, ($identity['remember'] ?? false) === true);
        return Response::json(['outcome' => 'authenticated', 'returnTo' => $identity['returnTo'], 'isPreview' => false]);
      }
      if ($action === 'request-code')
      {
        if ($this->transport === null)
        {
          throw new HttpException(503, 'EMAIL_UNAVAILABLE', 'Kode email belum dapat dikirim. Gunakan kata sandi atau coba lagi nanti.');
        }
        $challenge = $this->identities->requestCode($identity);
        $_SESSION['googleLinkChallenge'] = $challenge;
        $session->close();
        (new AuthMailDispatcher($this->outbox, $this->transport, parse_url($this->settings['baseUrl'], PHP_URL_HOST)))
          ->dispatch($challenge['messageId']);
        return Response::json(['challenge' => ['expiresAt' => $challenge['expiresAt'], 'resendAt' => $challenge['resendAt']],
          'outcome' => 'codeQueued', 'isPreview' => false]);
      }
      if ($action === 'link')
      {
        return $this->link($identity, $input, $request, $session);
      }
      throw new HttpException(404, 'NOT_FOUND', 'Layanan tidak ditemukan.');
    }
    finally
    {
      $session->close();
    }
  }

  private function callback(Request $request, SessionService $session): Response
  {
    try
    {
      $remember = ($_SESSION['googleAuthorization']['remember'] ?? false) === true;
      $result = $this->provider->finish($_SESSION, $request->query);
      $identity = $result['identity'];
      $resolved = $this->identities->resolve($identity);
      if ($resolved['state'] === 'linked')
      {
        $refresh = $this->connection->prepare("UPDATE identitas_eksternal SET email_penyedia = ?, status_email_terverifikasi = 1
          WHERE nama_penyedia = 'GOOGLE' AND BINARY subjek_penyedia_id = BINARY ?");
        $refresh->execute([$identity['email'], $identity['subject']]);
        $update = $this->connection->prepare('UPDATE akun_pengguna SET waktu_login_terakhir = UTC_TIMESTAMP(),
          waktu_aktivitas_terakhir = UTC_TIMESTAMP() WHERE id = ?');
        $update->execute([$resolved['account']['id']]);
        (new SecurityEventLogger($this->connection))->record('GOOGLE_SIGNIN_SUCCEEDED', $request,
          (int) $resolved['account']['id'], [], 'INFO');
        $session->authenticate($resolved['account'], false, $remember);
        return Response::redirect($result['returnTo']);
      }
      if (!session_regenerate_id(true))
      {
        throw new HttpException(503, 'SESSION_UNAVAILABLE', 'Sesi belum dapat diperbarui. Mulai kembali.');
      }
      $_SESSION['googleIdentity'] = [...$identity, 'flowId' => bin2hex(random_bytes(32)),
        'expiresAt' => time() + 600, 'returnTo' => $result['returnTo'], 'remember' => $remember];
      unset($_SESSION['googleLinkChallenge']);
      return Response::redirect('/pages/auth/customer-login.html?google=continue');
    }
    catch (IntegrationFailure|HttpException $error)
    {
      unset($_SESSION['googleIdentity'], $_SESSION['googleLinkChallenge']);
      $code = $error instanceof IntegrationFailure
        ? $error->errorCode
        : ($error->errorCode === 'ACCOUNT_BLOCKED' ? 'ACCOUNT_BLOCKED' : 'ACCOUNT_UNAVAILABLE');
      (new SecurityEventLogger($this->connection))->record('GOOGLE_SIGNIN_FAILED', $request, null, ['code' => $code]);
      $result = match ($code)
      {
        'CANCELLED' => 'cancelled',
        'EMAIL_UNVERIFIED' => 'unverified',
        'INVALID_STATE' => 'expired',
        'ACCOUNT_BLOCKED' => 'blocked',
        default => 'failed',
      };
      return Response::redirect('/pages/auth/customer-login.html?googleResult=' . $result);
    }
  }

  private function link(array $identity, array $input, Request $request, SessionService $session): Response
  {
    $challengeId = $_SESSION['googleLinkChallenge']['challengeId'] ?? null;
    $code = ($input['method'] ?? 'password') === 'code';
    $ip = 'ip:' . ClientIpResolver::resolve();
    $email = 'email:' . $identity['email'];
    if ($code)
    {
      if (!is_int($challengeId))
      {
        throw new HttpException(422, 'CODE_EXPIRED', 'Minta kode email terlebih dahulu.');
      }
      $this->rate('RL-06', 'google-link:' . $challengeId, 5, 600);
    }
    else
    {
      $ipBudget = $this->limiter->inspect('RL-01', $ip, 900);
      $accountBudget = $this->limiter->inspect('RL-01', $email, 900);
      if ($ipBudget['hits'] >= $this->settings['loginIpFailureLimit'] || $accountBudget['hits'] >= 5)
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak percobaan. Coba lagi nanti.', [],
          ['Retry-After' => (string) max(1, $ipBudget['retryAfter'], $accountBudget['retryAfter'])]);
      }
      if (max($ipBudget['hits'], $accountBudget['hits']) >= 1)
      {
        ($this->captcha)(AuthInput::text($input, 'captchaToken', 2048, false), 'google-link');
      }
    }
    try
    {
      $result = $this->identities->link($identity, $input, $challengeId, $request);
    }
    catch (HttpException $error)
    {
      if (!$code && $error->errorCode === 'INVALID_CREDENTIALS')
      {
        $this->limiter->consume('RL-01', $ip, $this->settings['loginIpFailureLimit'], 900);
        $this->limiter->consume('RL-01', $email, 5, 900);
        (new SecurityEventLogger($this->connection))->record('GOOGLE_LINK_PROOF_FAILED', $request, null);
      }
      throw $error;
    }
    $this->limiter->reset('RL-01', $email, 900);
    $session->authenticate($result['account'], false, ($identity['remember'] ?? false) === true);
    (new AuthMailDispatcher($this->outbox, $this->transport, parse_url($this->settings['baseUrl'], PHP_URL_HOST)))
      ->dispatch($result['messageId']);
    return Response::json(['outcome' => 'authenticated', 'returnTo' => $identity['returnTo'], 'isPreview' => false]);
  }

  private function pending(): array
  {
    $identity = $_SESSION['googleIdentity'] ?? null;
    if (!is_array($identity) || (int) ($identity['expiresAt'] ?? 0) <= time())
    {
      unset($_SESSION['googleIdentity'], $_SESSION['googleLinkChallenge']);
      throw new HttpException(422, 'GOOGLE_CONTEXT_EXPIRED', 'Sesi Google berakhir. Mulai kembali masuk dengan Google.');
    }
    return $identity;
  }

  private function publicChallenge(): ?array
  {
    $challenge = $_SESSION['googleLinkChallenge'] ?? null;
    if (!is_array($challenge))
    {
      return null;
    }
    $read = $this->connection->prepare("SELECT waktu_digunakan, waktu_dibatalkan, waktu_kedaluwarsa
      FROM kode_verifikasi WHERE id = ? AND tujuan_verifikasi = 'TAUTAN_AKUN_GOOGLE'");
    $read->execute([$challenge['challengeId']]);
    $stored = $read->fetch(PDO::FETCH_ASSOC);
    $available = $stored && $stored['waktu_digunakan'] === null && $stored['waktu_dibatalkan'] === null
      && strtotime($stored['waktu_kedaluwarsa'] . ' UTC') > time();
    return ['expiresAt' => $available ? $challenge['expiresAt'] : 0, 'resendAt' => $challenge['resendAt']];
  }

  private function rate(string $rule, string $subject, int $limit, int $seconds): void
  {
    $budget = $this->limiter->consume($rule, $subject, $limit, $seconds);
    if (!$budget['allowed'])
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi nanti.', [],
        ['Retry-After' => (string) $budget['retryAfter']]);
    }
  }
}
