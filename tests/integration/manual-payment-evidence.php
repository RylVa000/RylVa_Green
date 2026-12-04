<?php
declare(strict_types=1);

use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Payments\Services\ManualPaymentEvidence;
use RylvaGreen\Domain\Payments\Services\PaymentReviewQueue;
use RylvaGreen\Http\HttpException;

require __DIR__ . '/../fixtures/auth-runtime.php';

$fixture = authFixture();
$db = authFixtureConnection($fixture);
$accounts = $db->query("SELECT email, id FROM akun_pengguna WHERE peran = 'SUPERADMIN' AND status_akun = 'AKTIF'")
  ->fetchAll(PDO::FETCH_KEY_PAIR);
$maker = (int) $accounts['superadmin@auth.example.test'];
$checker = (int) $accounts['recovery-owner@auth.example.test'];
$queue = new PaymentReviewQueue($db);
$item = $queue->page($argv[1], 1)['items'][0] ?? null;
if (($item['case'] ?? null) !== 'PH_03')
{
  throw new RuntimeException('The manual evidence scenario requires a payment discrepancy.');
}
$storage = new CatalogMediaStorage($fixture['directory'] . '/manual-payment-evidence', $fixture['settings']['sessionSecret']);
$service = new ManualPaymentEvidence($db, $storage);
$proposal = $service->propose($maker, ['id' => $item['id'], 'reference' => $item['reference'], 'expected' => $item['expected']],
  ['id' => $item['id'], 'reference' => $item['reference'], 'reason' => 'Bukti rekonsiliasi lokal dari dasbor gateway.',
    'amount' => $item['expected'], 'evidence' => base64_encode(file_get_contents(__DIR__ . '/../../public/assets/images/products/plant.jpg'))], false);
$decision = ['id' => $proposal['id'], 'approve' => true, 'reason' => 'Bukti dan tagihan uji sudah saya cocokkan.',
  'currentPassword' => $fixture['password']];
try
{
  $service->decide($maker, $decision);
  throw new RuntimeException('The maker was able to approve their own evidence.');
}
catch (HttpException $error)
{
  if ($error->errorCode !== 'SECOND_APPROVER_REQUIRED')
  {
    throw $error;
  }
}
if (!$service->pending((int) $item['id'], $checker)['canDecide']
  || !str_starts_with($service->image((int) $proposal['id']), 'RIFF')
  || $service->decide($checker, $decision)['status'] !== 'DISETUJUI_DAN_DIEKSEKUSI'
  || $queue->page($argv[1], 1)['total'] !== 0)
{
  throw new RuntimeException('A second SuperAdmin could not settle the case with the recorded evidence.');
}
echo json_encode(['passed' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
