<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/tests/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$insert = $connection->prepare("INSERT INTO akun_pengguna (email, nama_lengkap, peran, status_akun, hash_kata_sandi)
  VALUES (?, 'Local Google Proof', 'CUSTOMER', 'AKTIF', ?)");
$hash = (new RylvaGreen\Infrastructure\Security\PasswordHasher())->hash($fixture['password']);
foreach (['google-proof@auth.example.test', 'google-locked@auth.example.test',
  'google-browser-proof@auth.example.test', 'google-browser-password@auth.example.test'] as $email)
{
  $insert->execute([$email, $hash]);
}
echo json_encode(['prepared' => true, 'realAccountsCreated' => 0], JSON_THROW_ON_ERROR);
