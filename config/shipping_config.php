<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;

return [
  'ratesEnabled' => AppConfig::boolean('SHIPPING_RATES_ENABLED'),
  'trackingEnabled' => AppConfig::boolean('SHIPPING_TRACKING_ENABLED'),
  'originPostalCode' => AppConfig::get('SHIPPING_ORIGIN_POSTAL_CODE', ''),
  'originDestinationId' => AppConfig::get('SHIPPING_ORIGIN_DESTINATION_ID', ''),
  'destinationIds' => json_decode(AppConfig::get('SHIPPING_DESTINATION_IDS_JSON', '{}'), true, 16, JSON_THROW_ON_ERROR),
  'rajaOngkirKey' => AppConfig::get('RAJAONGKIR_API_KEY', ''),
  'binderByteKey' => AppConfig::get('BINDERBYTE_API_KEY', ''),
  'sessionSecret' => AppConfig::get('SESSION_SECRET', ''),
  'checkoutCouriers' => array_values(array_unique(array_filter(array_map(
    static fn (string $code): string => strtolower(trim($code)),
    explode(',', AppConfig::get('SHIPPING_CHECKOUT_COURIERS', 'jne'))
  )))),
  'courierAliases' => ['j&t' => 'jnt', 'jnt' => 'jnt', 'jne' => 'jne', 'sicepat' => 'sicepat',
    'pos' => 'pos', 'tiki' => 'tiki', 'anteraja' => 'anteraja', 'wahana' => 'wahana',
    'ninja' => 'ninja', 'lion' => 'lion', 'ide' => 'ide', 'sap' => 'sap'],
  'rateCache' => ['table' => 'cache_ongkir', 'origin' => 'kode_pos_asal',
    'destination' => 'kode_pos_tujuan', 'weight' => 'berat_kg', 'courier' => 'kode_kurir',
    'response' => 'respons_json', 'expires' => 'kedaluwarsa_pada'],
  'tracking' => ['table' => 'pengiriman', 'id' => 'id', 'orderId' => 'pesanan_id', 'waybill' => 'nomor_resi_atau_referensi',
    'courier' => 'kode_kurir', 'created' => 'dibuat_pada', 'handoff' => 'waktu_diserahkan_ke_kurir',
    'shipmentStatus' => 'status_pengiriman', 'status' => 'status_pelacakan_terakhir',
    'history' => 'riwayat_pelacakan_json', 'lastChecked' => 'terakhir_dilacak_pada',
    'orders' => 'pesanan', 'ordersId' => 'id', 'customer' => 'akun_pengguna_id'],
];
