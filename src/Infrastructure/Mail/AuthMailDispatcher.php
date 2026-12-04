<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

final class AuthMailDispatcher
{
  public function __construct(private readonly AuthMailOutbox $outbox,
    private readonly ?MailTransportInterface $transport, private readonly string $hostname)
  {
  }

  public function dispatch(?int $messageId): void
  {
    if ($messageId === null || $this->transport === null)
    {
      return;
    }
    $send = function () use ($messageId): void
    {
      try
      {
        $this->outbox->deliverNext($this->transport, $this->hostname, $messageId);
      }
      catch (\Throwable)
      {
        // The committed outbox row remains recoverable by the worker. Never log provider credentials.
        error_log('AUTH_MAIL_DISPATCH_DEFERRED');
      }
    };
    if (function_exists('fastcgi_finish_request'))
    {
      register_shutdown_function(static function () use ($send): void
      {
        fastcgi_finish_request();
        $send();
      });
      return;
    }
    $send();
  }
}
