<?php
declare(strict_types=1);

/**
 * Peta tunggal alamat ramah SEO RylVa Green (URL bersih <-> berkas logis halaman).
 * Jalur API (/api/*, /auth/*, /staff/*, /super/*, /me*, /webhooks/*) tidak dipetakan di sini
 * dan selalu diteruskan apa adanya oleh router.
 */
return [
  'pages' => [
    // Halaman publik (dapat diindeks mesin pencari)
    '/' => '/pages/public/home.html',
    '/katalog' => '/pages/public/catalog.html',
    '/produk' => '/pages/public/product-detail.html',
    '/kategori' => '/pages/public/category.html',
    '/panduan-perawatan' => '/pages/public/care-guides.html',
    '/panduan-perawatan/detail' => '/pages/public/care-guide-detail.html',
    '/koleksi-baru' => '/pages/public/new-collection.html',
    '/promo-spesial' => '/pages/public/special-offers.html',
    '/mitra-florist' => '/pages/public/florist-partners.html',
    '/tentang-kami' => '/pages/public/about.html',
    '/cara-memesan' => '/pages/public/how-to-order.html',
    '/informasi-pengiriman' => '/pages/public/shipping-information.html',
    '/pembatalan-refund' => '/pages/public/cancellation-refund.html',
    '/faq' => '/pages/public/faq.html',
    '/kontak' => '/pages/public/contact.html',
    '/kebijakan-privasi' => '/pages/public/privacy-policy.html',
    '/syarat-ketentuan' => '/pages/public/terms-conditions.html',

    // Autentikasi & portal pelanggan (noindex)
    '/masuk' => '/pages/auth/customer-login.html',
    '/daftar' => '/pages/auth/customer-register.html',
    '/verifikasi-email' => '/pages/auth/verify-email.html',
    '/lupa-sandi' => '/pages/auth/forgot-password.html',
    '/reset-sandi' => '/pages/auth/reset-password.html',
    '/akun' => '/pages/customer/account.html',
    '/buket-kustom' => '/pages/customer/bouquet-customizer.html',
    '/keranjang' => '/pages/customer/cart.html',
    '/wishlist' => '/pages/customer/wishlist.html',
    '/checkout' => '/pages/customer/checkout.html',
    '/pembayaran' => '/pages/customer/payment.html',
    '/pesanan-saya' => '/pages/customer/my-orders.html',
    '/pesanan' => '/pages/customer/order-detail.html',
    '/invoice' => '/pages/customer/order-invoice.html',

    // Area staf & SuperAdmin (noindex, memakai prefiks /staf agar bebas bentrok dengan API /staff/*)
    '/staf/masuk' => '/pages/auth/staff-login.html',
    '/staf' => '/pages/staff/admin-dashboard.html',
    '/staf/pesanan' => '/pages/staff/orders-queue.html',
    '/staf/produk' => '/pages/staff/products.html',
    '/staf/kategori' => '/pages/staff/categories-attributes.html',
    '/staf/bahan' => '/pages/staff/production-materials.html',
    '/staf/buket' => '/pages/staff/bouquet-production.html',
    '/staf/pelanggan' => '/pages/staff/customers.html',
    '/staf/kalender' => '/pages/staff/closure-calendar.html',
    '/staf/laporan' => '/pages/staff/operational-report.html',
    '/staf/profil' => '/pages/staff/staff-profile.html',
    '/staf/notifikasi' => '/pages/staff/staff-notifications.html',
    '/staf/bantuan' => '/pages/staff/staff-help.html',
    '/staf/status' => '/pages/staff/staff-status.html',
    '/staf/audit' => '/pages/superadmin/audit-log.html',
    '/staf/keuangan' => '/pages/superadmin/financial-report.html',
    '/staf/rekonsiliasi' => '/pages/superadmin/payment-reconciliation.html',
    '/staf/persetujuan' => '/pages/superadmin/sensitive-approvals.html',
    '/staf/akun-staf' => '/pages/superadmin/staff-accounts.html',
    '/staf/pengaturan' => '/pages/superadmin/system-parameters.html',
  ],

  'dynamic' => [
    [
      'prefix' => '/produk/',
      'logical' => '/pages/public/product-detail.html',
      'param' => 'product',
      'skipIfParams' => ['preview'],
      'reserved' => [],
    ],
    [
      'prefix' => '/kategori/',
      'logical' => '/pages/public/category.html',
      'param' => 'category',
      'skipIfParams' => [],
      'reserved' => [],
    ],
    [
      'prefix' => '/panduan-perawatan/',
      'logical' => '/pages/public/care-guide-detail.html',
      'param' => 'guide',
      'skipIfParams' => [],
      'reserved' => ['detail'],
    ],
  ],

  'aliases' => [
    '/beranda' => '/',
    '/home' => '/',
    '/catalog' => '/katalog',
    '/bantuan' => '/faq',
    '/pusat-bantuan' => '/faq',
    '/hubungi-kami' => '/kontak',
    '/contact' => '/kontak',
    '/about' => '/tentang-kami',
    '/login' => '/masuk',
    '/register' => '/daftar',
    '/account' => '/akun',
    '/cart' => '/keranjang',
    '/orders' => '/pesanan-saya',
    '/staff' => '/staf',
    '/staff/login' => '/staf/masuk',
  ],
];
