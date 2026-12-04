<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

interface MailTransportInterface
{
  public function send(string $recipient, string $subject, string $body, string $messageId, ?string $htmlBody = null): void;
}
