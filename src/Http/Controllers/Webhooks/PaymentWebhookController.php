<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\Webhooks;

use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Domain\Notifications\BusinessNotifications;
use RylvaGreen\Http\Controllers\Customer\CheckoutController;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Integration\IntegrationFailure;
use RylvaGreen\Infrastructure\Security\ClientIpResolver;

final class PaymentWebhookController
{
  public function __construct(private readonly ?PaymentConfirmationAlgorithm $payments)
  {
  }

  public static function create(): self
  {
    $gateway = CheckoutController::paymentGateway();
    return new self($gateway === null ? null : new PaymentConfirmationAlgorithm(DatabaseConnection::get(), $gateway));
  }

  public function handle(Request $request): Response
  {
    if ($this->payments === null || !CheckoutController::available())
    {
      throw new HttpException(404, 'NOT_FOUND', 'Layanan ini tidak tersedia.');
    }
    if (strlen($request->body) > 65536)
    {
      throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'Notifikasi terlalu panjang.');
    }
    try
    {
      $this->payments->notify($request->body, $request->headers, ClientIpResolver::resolve());
    }
    catch (IntegrationFailure $error)
    {
      if (in_array($error->errorCode, ['INVALID_SIGNATURE', 'INVALID_WEBHOOK', 'INVALID_REQUEST'], true))
      {
        try
        {
          // Aggregate untrusted invalid requests to one alert per hour per recipient.
          (new BusinessNotifications(DatabaseConnection::get()))->staff('payment-webhook-invalid:' . gmdate('YmdH'),
            'N_18', 'Notifikasi gateway pembayaran ditolak', 'Sistem menolak notifikasi pembayaran yang tidak dapat diverifikasi.',
            BusinessNotifications::PAYMENT_QUEUE, BusinessNotifications::SUPERVISORS);
        }
        catch (\Throwable)
        {
          error_log('PAYMENT_WEBHOOK_NOTIFICATION_FAILED');
        }
        throw new HttpException(400, 'PAYMENT_EVENT_INVALID', 'Notifikasi pembayaran tidak valid.');
      }
      throw new HttpException(503, 'PAYMENT_UNAVAILABLE', 'Notifikasi belum dapat diverifikasi.');
    }
    return Response::json(['received' => true]);
  }
}
