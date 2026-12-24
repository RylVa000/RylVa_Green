<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Auth;

use Closure;
use PDO;
use PDOException;
use RylvaGreen\Domain\Accounts\Services\AuthInput;
use RylvaGreen\Domain\Accounts\Services\CustomerAuthService;
use RylvaGreen\Domain\Accounts\Services\EmailChallengeService;
use RylvaGreen\Domain\Accounts\Services\StaffMfaService;
use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Accounts\Services\SuperAdminRecoveryService;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\AuthMailDispatcher;
use RylvaGreen\Infrastructure\Mail\MailTransportInterface;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;
use RylvaGreen\Infrastructure\Security\CsrfTokenManager;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\SecurityEventLogger;
use RylvaGreen\Infrastructure\Security\SessionService;

final class AuthController
{
  private readonly Closure $captcha;
  private readonly CustomerAuthService $accounts;
  private readonly EmailChallengeService $challenges;
  private readonly MySqlRateLimiter $limiter;
  private readonly AuthMailOutbox $outbox;
  private readonly SecurityEventLogger $logger;
  private readonly SecretBoxCrypto $crypto;
  private readonly PasswordPolicy $passwordPolicy;

  public function __construct(private readonly PDO $connection, private readonly array $settings,
    callable $captcha, callable $breachChecker, private readonly ?MailTransportInterface $mailTransport = null)
  {
    $this->captcha = Closure::fromCallable($captcha);
    $this->passwordPolicy = new PasswordPolicy($breachChecker);
    $this->crypto = new SecretBoxCrypto($settings['appKey'], $settings['previousAppKey'] ?? null);
    $this->limiter = new MySqlRateLimiter($connection, $settings['sessionSecret']);
    $this->logger = new SecurityEventLogger($connection);
    $this->outbox = new AuthMailOutbox($connection, $this->crypto);
    $this->challenges = new EmailChallengeService($connection, $this->outbox,
      $settings['sessionSecret'], $settings['baseUrl']);
    $this->accounts = new CustomerAuthService($connection, new PasswordHasher(), $this->passwordPolicy,
      $this->challenges, $this->outbox, $settings['policyVersion'] ?? '', $settings['baseUrl']);
  }

  public function handle(Request $request, string $action, string $channel = 'PELANGGAN'): Response
  {
    $session = new SessionService($this->connection, $channel);
    try
    {
      $global = $this->limiter->consume('RL-15', 'ip:' . ClientIpResolver::resolve(), 300, 60);
      if (!$global['allowed'])
      {
        throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak permintaan. Coba lagi sebentar.',
          [], ['Retry-After' => (string) $global['retryAfter']]);
      }
      $session->start();
      if ($request->method !== 'GET' && $request->method !== 'HEAD')
      {
        CsrfTokenManager::validate($request, $_SESSION, $this->settings['baseUrl']);
      }
      if ($action === 'config')
      {
        return $this->configuration($request, $channel);
      }
      if ($action === 'session')
      {
        $account = $session->account();
        return Response::json(['account' => ['id' => (string) $account['id'], 'name' => $account['nama_lengkap'],
          'email' => $account['email'], 'phone' => $account['nomor_telepon'], 'role' => $account['peran']],
          'csrfToken' => $_SESSION['csrfToken'], 'isPreview' => false]);
      }
      if ($action === 'logout')
      {
        if ($channel === 'STAF' && isset($_SESSION['accountId']))
        {
          $this->recordStaffAudit($request, 'STAFF_LOGOUT', (int) $_SESSION['accountId'], $_SESSION['role'] ?? 'ANONIM');
        }
        $session->logout();
        return Response::json(['outcome' => 'signedOut', 'isPreview' => false]);
      }
      if (strlen($request->body) > 8192)
      {
        throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Isian terlalu panjang. Periksa kembali formulir Anda.');
      }
      $input = $request->jsonObject();
      if ($action === 'reset-context')
      {
        $token = AuthInput::text($input, 'token', 64, false);
        if ($this->challenges->resetAccount($token) === false)
        {
          throw new HttpException(422, 'INVALID_RESET', 'Tautan pemulihan tidak valid atau sudah kedaluwarsa. Minta tautan baru.');
        }
        return Response::json(['resetAvailable' => true, 'isPreview' => false]);
      }
      if ($action === 'login')
      {
        return $this->login($request, $input, $session, $channel);
      }
      if ($channel === 'STAF' && in_array($action, ['recovery-code', 'recovery-request'], true))
      {
        return $this->recoverSuperAdmin($input, $session, $action);
      }
      if ($channel === 'STAF' && in_array($action, ['lost-access-code', 'lost-access-request'], true))
      {
        return $this->recoverSuperAdminLostAccess($input, $session, $action);
      }
      if ($action === 'mfa')
      {
        return $this->mfa($request, $input, $session);
      }
      if ($channel === 'STAF' && in_array($action, ['invite', 'enrollment-begin', 'enrollment-complete'], true))
      {
        return $this->enrollment($request, $input, $session, $action);
      }
      if ($channel === 'STAF')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Tindakan tidak tersedia pada portal staf.');
      }
      if ($action === 'verify')
      {
        $email = $_SESSION['verificationEmail'] ?? '';
        $challengeId = $this->challenges->verificationId($email);
        $budget = $this->limiter->consume('RL-06', 'verify:' . ($challengeId ?? hash('sha256', $email)), 5, 600);
        if (!$budget['allowed'])
        {
          $this->challenges->cancelVerification($challengeId);
          throw new HttpException(422, 'CODE_LOCKED', 'Kode tidak dapat digunakan lagi. Minta kode baru.', ['field' => 'code']);
        }
        try
        {
          $account = $this->challenges->verify($email, AuthInput::text($input, 'code', 6, false));
        }
        catch (HttpException $error)
        {
          if ($budget['hits'] >= 5)
          {
            $this->challenges->cancelVerification($challengeId);
            throw new HttpException(422, 'CODE_LOCKED', 'Batas kesalahan kode tercapai. Minta kode baru.', ['field' => 'code']);
          }
          throw $error;
        }
        $session->authenticate($account);
        return Response::json(['outcome' => 'emailVerified', 'isPreview' => false]);
      }
      if ($action === 'reset')
      {
        $this->requireEmail();
        $token = AuthInput::text($input, 'token', 64, false);
        $this->rate('RL-06', 'reset:' . $token, 5, 900);
        $messageId = $this->accounts->resetPassword($input);
        $session->logout();
        $this->dispatchMail($session, $messageId);
        return Response::json(['outcome' => 'passwordReset', 'isPreview' => false]);
      }
      $this->requireEmail();
      $email = $action === 'resend' ? ($_SESSION['verificationEmail'] ?? '') : AuthInput::email($input);
      if ($email === '')
      {
        throw new HttpException(422, 'MISSING_CHALLENGE', 'Mulai verifikasi email untuk meminta kode baru.');
      }
      if ($action === 'register')
      {
        $this->rate('RL-03', 'ip:' . ClientIpResolver::resolve(), 5, 3600);
        $this->rate('RL-03', 'ip:' . ClientIpResolver::resolve(), 20, 86400);
        ($this->captcha)(AuthInput::text($input, 'captchaToken', 2048, false), 'register');
        $messageId = $this->accounts->register($input);
      }
      elseif ($action === 'forgot')
      {
        $ipBudget = $this->limiter->consume('RL-05', 'ip:' . ClientIpResolver::resolve(), 10, 3600);
        $emailBudget = $this->limiter->consume('RL-05', 'email:' . $email, 3, 3600);
        if (!$ipBudget['allowed'] || !$emailBudget['allowed'])
        {
          $retryAfter = max($ipBudget['allowed'] ? 0 : $ipBudget['retryAfter'],
            $emailBudget['allowed'] ? 0 : $emailBudget['retryAfter']);
          throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak percobaan. Tunggu sebelum mencoba kembali.',
            [], ['Retry-After' => (string) $retryAfter]);
        }
        $messageId = $this->accounts->requestChallenge($email, 'reset');
        $this->dispatchMail($session, $messageId);
        return Response::json(['outcome' => 'recoveryRequested', 'isPreview' => false]);
      }
      else
      {
        $this->rate('RL-04', 'ip:' . ClientIpResolver::resolve(), 10, 3600);
        $this->rate('RL-04', 'email:' . $email, 5, 3600);
        $messageId = $this->accounts->requestChallenge($email, 'verify');
      }
      $_SESSION['verificationEmail'] = $email;
      $_SESSION['verificationChallenge'] = $this->challengeDescription($email);
      $this->dispatchMail($session, $messageId, $action === 'resend');
      return Response::json(['outcome' => 'verificationPending', 'challenge' => $_SESSION['verificationChallenge'],
        'isPreview' => false, 'storageAvailable' => true], 202);
    }
    catch (HttpException $error)
    {
      if ($error->errorCode === 'CSRF_EXPIRED')
      {
        $this->logger->record('CSRF_GAGAL', $request);
      }
      throw $error;
    }
    catch (PDOException)
    {
      throw new HttpException(503, 'AUTH_UNAVAILABLE', 'Layanan akun belum tersedia. Isian Anda tetap dapat digunakan setelah mencoba kembali.');
    }
    finally
    {
      $session->close();
    }
  }

  private function enrollment(Request $request, array $input, SessionService $session, string $action): Response
  {
    $service = new StaffEnrollmentService($this->connection, $this->crypto,
      $this->passwordPolicy, $this->outbox,
      $this->settings['sessionSecret'], $this->settings['baseUrl']);
    if ($action === 'invite')
    {
      $account = $session->account();
      if ($account['peran'] !== 'SUPERADMIN')
      {
        throw new HttpException(403, 'ACCESS_DENIED', 'Hanya SuperAdmin yang dapat mengundang Admin.');
      }
      $this->requireEmail();
      $this->rate('RL-03', 'staff-invite:' . $account['id'], 10, 3600);
      $id = $service->invite($account, $input);
      $this->logger->record('UNDANGAN_ADMIN_DIBUAT', $request, (int) $account['id'], [], 'INFO');
      $this->dispatchMail($session, $id);
      return Response::json(['outcome' => 'invitationQueued', 'isPreview' => false]);
    }
    if ($action === 'enrollment-begin')
    {
      $this->rate('RL-03', 'staff-activation:' . ClientIpResolver::resolve(), 10, 3600);
      $prepared = $service->prepare(AuthInput::text($input, 'token', 64, false), AuthInput::password($input));
      if (!session_regenerate_id(true))
      {
        throw new HttpException(503, 'SESSION_UNAVAILABLE', 'Sesi aktivasi belum dapat dibuat. Silakan coba kembali.');
      }
      $_SESSION = ['staffEnrollment' => $prepared['pending'], 'issuedAt' => time(),
        'csrfToken' => bin2hex(random_bytes(32))];
      return Response::json([...$prepared['public'], 'outcome' => 'enrollmentRequired', 'csrfToken' => $_SESSION['csrfToken']]);
    }
    $pending = $_SESSION['staffEnrollment'] ?? [];
    if (!is_array($pending) || $pending === [])
    {
      throw new HttpException(401, 'ACTIVATION_REQUIRED', 'Buka kembali tautan undangan untuk melanjutkan aktivasi.');
    }
    try
    {
      $result = $service->complete($pending, AuthInput::text($input, 'code', 6, false));
    }
    catch (HttpException $error)
    {
      if (in_array($error->errorCode, ['CODE_LOCKED', 'INVITATION_UNAVAILABLE'], true))
      {
        unset($_SESSION['staffEnrollment']);
      }
      throw $error;
    }
    unset($_SESSION['staffEnrollment']);
    $this->logger->record('AKTIVASI_STAF_BERHASIL', $request, $result['accountId'], [], 'INFO');
    return Response::json(['outcome' => 'activated', 'role' => $result['role'],
      'backupCodes' => $result['backupCodes'], 'isPreview' => false]);
  }

  private function recoverSuperAdmin(array $input, SessionService $session, string $action): Response
  {
    $accountId = $_SESSION['pendingAccountId'] ?? null;
    if (!is_int($accountId) || ($_SESSION['pendingRole'] ?? '') !== 'SUPERADMIN'
      || (int) ($_SESSION['pendingExpiresAt'] ?? 0) <= time())
    {
      throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Masuk dengan kata sandi SuperAdmin sebelum mengajukan pemulihan.');
    }
    $this->requireEmail();
    $enrollment = new StaffEnrollmentService($this->connection, $this->crypto, $this->passwordPolicy,
      $this->outbox, $this->settings['sessionSecret'], $this->settings['baseUrl']);
    $service = new SuperAdminRecoveryService($this->connection, $enrollment, $this->outbox,
      $this->settings['sessionSecret'], $this->settings['baseUrl']);
    if ($action === 'recovery-code')
    {
      $this->rate('RL-03', 'superadmin-recovery-minute:' . $accountId, 1, 60);
      $this->rate('RL-03', 'superadmin-recovery-hour:' . $accountId, 3, 3600);
      $issued = $service->issue($accountId, (string) ($_SESSION['pendingCredentialProof'] ?? ''));
      $_SESSION['staffRecoveryProof'] = $issued['proof'];
      $this->dispatchMail($session, $issued['messageId']);
      return Response::json(['outcome' => 'recoveryCodeQueued', 'isPreview' => false]);
    }
    $proof = $_SESSION['staffRecoveryProof'] ?? [];
    if (($proof['accountId'] ?? null) !== $accountId || (int) ($proof['attempts'] ?? 5) >= 5)
    {
      throw new HttpException(422, 'RECOVERY_PROOF_INVALID', 'Minta kode pemulihan baru setelah masuk kembali.');
    }
    $_SESSION['staffRecoveryProof']['attempts']++;
    $requestId = $service->request($_SESSION['staffRecoveryProof'],
      AuthInput::text($input, 'code', 6, false), AuthInput::text($input, 'reason', 500));
    unset($_SESSION['staffRecoveryProof'], $_SESSION['pendingAccountId'], $_SESSION['pendingRole'],
      $_SESSION['pendingEmail'], $_SESSION['pendingExpiresAt']);
    return Response::json(['outcome' => 'mfaRecoveryRequested', 'requestId' => $requestId, 'isPreview' => false]);
  }

  private function recoverSuperAdminLostAccess(array $input, SessionService $session, string $action): Response
  {
    $enrollment = new StaffEnrollmentService($this->connection, $this->crypto, $this->passwordPolicy,
      $this->outbox, $this->settings['sessionSecret'], $this->settings['baseUrl']);
    $service = new SuperAdminRecoveryService($this->connection, $enrollment, $this->outbox,
      $this->settings['sessionSecret'], $this->settings['baseUrl']);
    if ($action === 'lost-access-code')
    {
      $this->requireEmail();
      $email = AuthInput::email($input);
      $ip = ClientIpResolver::resolve();
      $this->rate('RL-03', 'superadmin-lost-ip:' . $ip, 10, 3600);
      $this->rate('RL-03', 'superadmin-lost-minute:' . $email, 1, 60);
      $this->rate('RL-03', 'superadmin-lost-hour:' . $email, 3, 3600);
      ($this->captcha)(AuthInput::text($input, 'captchaToken', 2048, false), 'staff-recovery');
      $issued = $service->issueLostCredentials($email);
      if ($issued !== null)
      {
        $_SESSION['staffLostAccessProof'] = $issued['proof'];
        $this->dispatchMail($session, $issued['messageId']);
      }
      else
      {
        $_SESSION['staffLostAccessProof'] = [
          'accountId' => 0,
          'digest' => '',
          'expiresAt' => time() + 300,
          'attempts' => 0,
          'identityProof' => 'NONE',
        ];
      }
      return Response::json(['outcome' => 'lostAccessCodeSent', 'isPreview' => false]);
    }
    $this->rate('RL-03', 'superadmin-lost-submit:' . ClientIpResolver::resolve(), 15, 3600);
    $proof = $_SESSION['staffLostAccessProof'] ?? [];
    if (!is_array($proof) || (int) ($proof['expiresAt'] ?? 0) <= time() || (int) ($proof['attempts'] ?? 5) >= 5)
    {
      throw new HttpException(422, 'RECOVERY_PROOF_INVALID', 'Kode tidak sesuai atau kedaluwarsa. Minta kode verifikasi baru.');
    }
    $_SESSION['staffLostAccessProof']['attempts']++;
    $code = AuthInput::text($input, 'code', 6, false);
    $reason = AuthInput::text($input, 'reason', 500);
    $requestId = $service->requestLostCredentials($proof, $code, $reason);
    unset($_SESSION['staffLostAccessProof']);
    return Response::json(['outcome' => 'mfaRecoveryRequested', 'requestId' => $requestId, 'isPreview' => false]);
  }

  private function configuration(Request $request, string $channel): Response
  {
    return Response::json(['csrfToken' => $_SESSION['csrfToken'], 'isPreview' => false,
      'challenge' => $_SESSION['verificationChallenge'] ?? null, 'storageAvailable' => true,
      'captcha' => ['provider' => $this->settings['captchaProvider'] ?? '', 'siteKey' => $this->settings['captchaSiteKey'] ?? ''],
      'registrationAvailable' => $this->mailTransport !== null && ($this->settings['policyVersion'] ?? '') !== '',
          'googleAvailable' => $channel === 'PELANGGAN' && !empty($this->settings['googleAvailable']),
        'staffMfaPending' => !empty($_SESSION['pendingAccountId']) && (int) ($_SESSION['pendingExpiresAt'] ?? 0) > time(),
        'staffPendingRole' => $_SESSION['pendingRole'] ?? null,
      'policyVersion' => $this->settings['policyVersion'] ?? '']);
  }

  private function dispatchMail(SessionService $session, ?int $messageId, bool $deferToWorker = false): void
  {
    $session->close();
    if ($deferToWorker)
    {
      // The committed resend is delivered by the scheduled worker without holding the HTTP response.
      return;
    }
    (new AuthMailDispatcher($this->outbox, $this->mailTransport, parse_url($this->settings['baseUrl'], PHP_URL_HOST)))
      ->dispatch($messageId);
  }

  private function login(Request $request, array $input, SessionService $session, string $channel): Response
  {
    $email = AuthInput::email($input);
    $password = AuthInput::text($input, 'password', 128, false);
    $rule = $channel === 'STAF' ? 'RL-02' : 'RL-01';
    $ipLimit = $channel === 'STAF' ? 10 : (int) ($this->settings['loginIpFailureLimit'] ?? 0);
    if ($ipLimit < 1)
    {
      throw new HttpException(503, 'AUTH_POLICY_UNCONFIGURED', 'Layanan masuk belum tersedia. Silakan coba kembali nanti.');
    }
    $subject = 'ip:' . ClientIpResolver::resolve();
    $ip = $this->limiter->inspect($rule, $subject, 900);
    $account = $this->limiter->inspect($rule, 'email:' . $email, 900);
    if ($ip['hits'] >= $ipLimit || $account['hits'] >= 5)
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak percobaan. Tunggu sebelum mencoba kembali.',
        [], ['Retry-After' => (string) max($ip['retryAfter'], $account['retryAfter'])]);
    }
    if (max($ip['hits'], $account['hits']) >= ($channel === 'STAF' ? 1 : 2))
    {
      ($this->captcha)(AuthInput::text($input, 'captchaToken', 2048, false), $channel === 'STAF' ? 'staff-login' : 'login');
    }
    try
    {
      $account = $this->accounts->login($email, $password, $channel);
    }
    catch (HttpException $error)
    {
      $this->limiter->consume($rule, $subject, $ipLimit, 900);
      $this->limiter->consume($rule, 'email:' . $email, 5, 900);
      $this->logger->record('LOGIN_GAGAL', $request, null, ['channel' => $channel]);
      if ($channel === 'STAF')
      {
        $this->recordStaffAudit($request, 'STAFF_LOGIN_FAILED', null, 'ANONIM', 'GAGAL');
      }
      throw $error;
    }
    if ($channel === 'STAF')
    {
      if (!session_regenerate_id(true))
      {
        throw new HttpException(503, 'SESSION_UNAVAILABLE', 'Sesi belum dapat diperbarui. Silakan coba lagi.');
      }
      $_SESSION = ['pendingAccountId' => (int) $account['id'], 'pendingEmail' => $email,
        'pendingCredentialProof' => hash_hmac('sha256', 'staff-pending-password:' . $account['hash_kata_sandi'], $this->settings['sessionSecret']),
        'pendingRole' => $account['peran'], 'pendingExpiresAt' => time() + 300,
        'mfaAttempts' => 0, 'issuedAt' => time(), 'csrfToken' => bin2hex(random_bytes(32))];
      return Response::json(['outcome' => 'mfaRequired', 'csrfToken' => $_SESSION['csrfToken'], 'isPreview' => false]);
    }
    $this->limiter->reset($rule, 'email:' . $email, 900);
    $session->authenticate($account, false, ($input['remember'] ?? false) === true);
    return Response::json(['outcome' => 'authenticated', 'isPreview' => false]);
  }

  private function mfa(Request $request, array $input, SessionService $session): Response
  {
    $accountId = $_SESSION['pendingAccountId'] ?? null;
    if (!is_int($accountId) || (int) ($_SESSION['pendingExpiresAt'] ?? 0) < time()
      || (int) ($_SESSION['mfaAttempts'] ?? 0) >= 5)
    {
      throw new HttpException(401, 'AUTHENTICATION_REQUIRED', 'Mulai kembali proses masuk staf.');
    }
    $_SESSION['mfaAttempts']++;
    $emailSubject = 'email:' . ($_SESSION['pendingEmail'] ?? '');
    $ipSubject = 'ip:' . ClientIpResolver::resolve();
    $accountBudget = $this->limiter->inspect('RL-02', $emailSubject, 900);
    $ipBudget = $this->limiter->inspect('RL-02', $ipSubject, 900);
    if ($accountBudget['hits'] >= 5 || $ipBudget['hits'] >= 10)
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak percobaan. Mulai kembali setelah masa tunggu berakhir.',
        [], ['Retry-After' => (string) max($accountBudget['retryAfter'], $ipBudget['retryAfter'])]);
    }
    if (max($accountBudget['hits'], $ipBudget['hits']) >= 1)
    {
      ($this->captcha)(AuthInput::text($input, 'captchaToken', 2048, false), 'staff-mfa');
    }
    try
    {
      $mfa = new StaffMfaService($this->connection, $this->crypto, $this->settings['sessionSecret']);
      $backup = ($input['method'] ?? 'totp') === 'backup';
      $proof = $_SESSION['pendingCredentialProof'] ?? '';
      $account = $backup
        ? $mfa->verifyBackup($accountId, AuthInput::text($input, 'code', 24, false), $proof)
        : $mfa->verify($accountId, AuthInput::text($input, 'code', 6, false), $proof);
    }
    catch (HttpException $error)
    {
      if ($error->errorCode === 'AUTHENTICATION_REQUIRED')
      {
        $session->logout();
        throw $error;
      }
      $accountBudget = $this->limiter->consume('RL-02', $emailSubject, 5, 900);
      $this->limiter->consume('RL-02', $ipSubject, 10, 900);
      $this->logger->record('MFA_GAGAL', $request, $accountId);
      $this->recordStaffAudit($request, 'STAFF_MFA_FAILED', $accountId, $_SESSION['pendingRole'] ?? 'ANONIM', 'GAGAL');
      if ($_SESSION['mfaAttempts'] >= 5 || $accountBudget['hits'] >= 5)
      {
        $lock = $this->connection->prepare('UPDATE akun_pengguna SET waktu_terkunci_hingga = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 MINUTE) WHERE id = ?');
        $lock->execute([$accountId]);
        $session->logout();
      }
      throw $error;
    }
    $this->limiter->reset('RL-02', $emailSubject, 900);
    $this->logger->record($backup ? 'MFA_CADANGAN_DIGUNAKAN' : 'MFA_BERHASIL', $request, $accountId, [], 'INFO');
    $session->authenticate($account, true);
    try
    {
      $this->recordStaffAudit($request, $backup ? 'STAFF_BACKUP_LOGIN_SUCCEEDED' : 'STAFF_LOGIN_SUCCEEDED',
        $accountId, $account['peran'], required: true);
    }
    catch (\Throwable $error)
    {
      $session->logout();
      throw $error;
    }
    return Response::json(['outcome' => 'authenticated', 'isPreview' => false]);
  }

  private function rate(string $rule, string $subject, int $limit, int $seconds): void
  {
    $result = $this->limiter->consume($rule, $subject, $limit, $seconds);
    if (!$result['allowed'])
    {
      throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak percobaan. Tunggu sebelum mencoba kembali.',
        [], ['Retry-After' => (string) $result['retryAfter']]);
    }
  }

  private function recordStaffAudit(Request $request, string $action, ?int $accountId, string $role,
    string $result = 'BERHASIL', bool $required = false): void
  {
    $entry = ['actorId' => $accountId, 'role' => $role, 'action' => $action,
      'objectType' => 'autentikasi_staf', 'objectId' => $accountId === null ? 'login' : (string) $accountId,
      'result' => $result, 'requestId' => $request->headers['x-request-id'] ?? null];
    $audit = new AuditLogService($this->connection);
    if ($required)
    {
      $audit->recordStandalone($entry);
    }
    else
    {
      $audit->recordBestEffort($entry);
    }
  }

  private function requireEmail(): void
  {
    if ($this->mailTransport === null)
    {
      throw new HttpException(503, 'EMAIL_UNAVAILABLE', 'Layanan email akun belum tersedia. Silakan coba lagi nanti.');
    }
  }

  private function challengeDescription(string $email): array
  {
    [$name, $domain] = explode('@', $email, 2);
    return ['purpose' => 'verify', 'email' => mb_substr($name, 0, 1) . '•••@' . $domain,
      'expiresAt' => (time() + 600) * 1000, 'resendAt' => (time() + 60) * 1000, 'used' => false];
  }
}
