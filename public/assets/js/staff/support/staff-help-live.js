"use strict";

(() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true"
    || document.body.dataset.staffPage !== "help")
  {
    return;
  }

  document.querySelector(".product-preview-controls")?.setAttribute("hidden", "");

  const root = document.getElementById("support-root");
  const feedbackArea = document.getElementById("support-feedback");
  const session = window.RylvaStaffSession;
  if (!root || !session)
  {
    return;
  }

  const pageSize = 5;
  const categories =
  {
    access: "Akses & keamanan",
    orders: "Pesanan & purnajual",
    catalog: "Katalog & stok",
    production: "Produksi buket",
    finance: "Keuangan & persetujuan",
    system: "Kondisi & gangguan sistem"
  };

  const articles =
  [
    {
      id: "login",
      category: "access",
      title: "Masuk & kebijakan kata sandi staf",
      summary: "Masuk melalui halaman khusus staf menggunakan email terdaftar, kata sandi minimal 12 karakter, dan kode autentikator.",
      steps:
      [
        "Buka halaman masuk staf (/pages/auth/staff-login.html). Akun pelanggan dan tombol Masuk dengan Google tidak digunakan untuk ruang kerja staf.",
        "Masukkan email staf dan kata sandi, selesaikan pemeriksaan keamanan, lalu verifikasi kode 6 digit dari aplikasi autentikator.",
        "Halaman Lupa kata sandi publik hanya berlaku untuk pelanggan. Jika Admin lupa kata sandi, hubungi SuperAdmin agar melakukan Reset MFA & kredensial pada menu Akun Staf.",
        "Jika SuperAdmin lupa kata sandi atau undangan aktivasi kedaluwarsa, ikuti panduan pemulihan darurat SuperAdmin melalui CLI server privat (bin/staff-recovery.php)."
      ],
      important: "Jangan pernah membagikan kata sandi, kode OTP, secret QR autentikator, atau kode cadangan melalui pesan maupun tangkapan layar.",
      target: "../staff/staff-profile.html",
      targetLabel: "Buka Profil & Keamanan",
      related: ["mfa", "sessions"]
    },
    {
      id: "mfa",
      category: "access",
      title: "Akses autentikator hilang & pemulihan darurat SuperAdmin",
      summary: "Pilih jalur pemulihan yang aman sesuai peran dan kondisi kehilangan akses tanpa mematikan kewajiban MFA.",
      steps:
      [
        "Pastikan waktu pada perangkat autentikator sudah sinkron otomatis dan periksa apakah kode masih tersedia pada perangkat utama.",
        "Admin kehilangan autentikator atau lupa sandi: hubungi SuperAdmin melalui kanal internal untuk verifikasi identitas. SuperAdmin mereset kredensial & MFA melalui menu Akun Staf sehingga tautan aktivasi 24 jam dikirim ke email Admin.",
        "SuperAdmin kehilangan autentikator saja (masih ingat kata sandi): gunakan salah satu kode cadangan 20 karakter, atau pada tahap verifikasi MFA pilih Ajukan pemulihan ke SuperAdmin lain untuk disetujui SuperAdmin kedua.",
        "SuperAdmin lupa kata sandi ATAU kehilangan kata sandi sekaligus autentikator: klik Lupa kata sandi? di halaman masuk staf untuk mengajukan banding ke SuperAdmin kedua (masukkan email + Turnstile, verifikasi kode 6 digit email, tulis alasan, lalu SuperAdmin kedua memverifikasi identitas langsung dan menyetujui lewat Akun Staf atau Persetujuan Sensitif). Tautan aktivasi 24 jam dikirim ke email SuperAdmin pemohon.",
        "Jika KEDUA SuperAdmin sama-sama kehilangan akses: pemilik menjalankan perintah CLI php bin/staff-recovery.php --apply --email=\"<email>\" --reason=\"...\" --confirm-owner --send-now dari server privat hosting. Seluruh sesi dicabut, kejadian dicatat ke audit log, dan tautan aktivasi 24 jam dikirim hanya ke email SuperAdmin terdaftar."
      ],
      important: "Tidak ada tombol menonaktifkan MFA di aplikasi web dan tidak ada reset akun SuperAdmin lewat formulir publik. Setelah aktivasi ulang selesai, segera simpan daftar kode cadangan baru di tempat privat.",
      target: "../staff/staff-profile.html?tab=sessions",
      targetLabel: "Periksa sesi & keamanan",
      related: ["login", "sessions"]
    },
    {
      id: "sessions",
      category: "access",
      title: "Memeriksa perangkat & sesi aktif",
      summary: "Tinjau perangkat yang sedang masuk dan akhiri sesi lain yang tidak dikenali.",
      steps:
      [
        "Buka menu Profil & Keamanan, lalu pilih tab Perangkat & sesi.",
        "Periksa nama perangkat, waktu aktivitas terakhir (WIB), dan penanda Sesi ini sebelum mencabut sesi lain.",
        "Akhiri sesi perangkat yang tidak lagi dipakai dengan konfirmasi kata sandi saat ini.",
        "Jika ada aktivitas masuk yang tidak Anda kenali, segera ubah kata sandi dan laporkan kepada SuperAdmin."
      ],
      important: "Kebijakan server: Admin idle 30 menit / maksimum 8 jam; SuperAdmin idle 15 menit / maksimum 4 jam; keduanya dibatasi maksimum 2 sesi aktif secara bersamaan.",
      target: "../staff/staff-profile.html?tab=sessions",
      targetLabel: "Buka Perangkat & sesi",
      related: ["mfa", "login"]
    },
    {
      id: "orders",
      category: "orders",
      title: "Status pesanan, pengiriman & booking Biteship",
      summary: "Status pesanan, pembayaran, dan pengiriman dikelola terpisah agar tidak terjadi kesalahan serah kurir.",
      steps:
      [
        "Buka Manajemen Pesanan dan prioritaskan tab Perlu penanganan serta pesanan dengan tenggat kirim hari ini.",
        "Buka detail pesanan untuk memeriksa status pembayaran terverifikasi, snapshot item, jadwal kirim, dan kelengkapan alamat penerima.",
        "Untuk produk buket, pastikan pekerjaan produksi buket telah berstatus Selesai dirangkai sebelum melakukan booking atau serah kurir.",
        "Gunakan tombol booking kurir (simulasi Biteship pada UAT) atau perbarui resi pada tab Pemenuhan sesuai layanan pengiriman."
      ],
      important: "Menandai notifikasi sebagai dibaca tidak mengubah status pesanan. Pastikan jadwal dan slot pengiriman juga selaras dengan Kalender Tutup.",
      target: "../staff/orders-queue.html?tab=attention",
      targetLabel: "Buka Manajemen Pesanan",
      related: ["refund", "production"]
    },
    {
      id: "refund",
      category: "orders",
      title: "Pembatalan, komplain, refund & eskalasi",
      summary: "Pastikan bukti, sisa nominal hak refund, dan pemisahan pengaju dari penyetuju diperiksa sebelum eksekusi.",
      steps:
      [
        "Buka detail pesanan lalu pilih tab Purnajual untuk meninjau permintaan pembatalan, tiket komplain, atau pengajuan refund.",
        "Komplain terbuka menahan penyelesaian pesanan secara otomatis. Komplain yang melewati tenggat respons dieskalasi ke SuperAdmin.",
        "Pengaju refund tidak dapat menyetujui pengajuannya sendiri (maker-checker). Nominal refund di atas Rp 500.000 memerlukan persetujuan SuperAdmin.",
        "Jika status akhir pesanan (Selesai atau Dibatalkan) perlu dikoreksi karena kasus luar biasa, ajukan melalui Pusat Persetujuan Sensitif (T-19) oleh SuperAdmin."
      ],
      important: "Persetujuan refund bukan bukti dana sudah terkirim; selalu periksa status transaksi refund terverifikasi dari gateway atau bukti transfer resmi.",
      target: "../staff/orders-queue.html",
      targetLabel: "Buka Purnajual Pesanan",
      related: ["orders", "outage"]
    },
    {
      id: "catalog",
      category: "catalog",
      title: "Kategori, atribut & Produk/Varian",
      summary: "Kelola struktur katalog dan varian produk di database tanpa merusak SKU yang sudah dipakai pesanan.",
      steps:
      [
        "Gunakan Kategori & Atribut untuk mengelola kategori produk dan pilihan atribut. Periksa tab Pemakaian sebelum menonaktifkan definisi.",
        "Atribut deskriptif menjelaskan spesifikasi produk, sedangkan pembeda varian membentuk SKU pada editor Produk & Varian.",
        "Di Produk & Varian, SKU dibuat otomatis secara konsisten; pastikan harga rupiah, diskon, foto produk, dan stok awal sudah benar sebelum mengaktifkan produk.",
        "Perubahan harga signifikan (N-19) dan perubahan produk tercatat otomatis pada audit log."
      ],
      important: "Semua perubahan di Produk & Varian maupun Kategori & Atribut langsung memengaruhi katalog storefront secara real-time.",
      target: "../staff/products.html",
      targetLabel: "Buka Produk & Varian",
      related: ["stock", "production"]
    },
    {
      id: "stock",
      category: "catalog",
      title: "Stok, reservasi, mutasi & bahan produksi",
      summary: "Pisahkan saldo fisik dari stok bebas checkout dan periksa kelayakan batch bahan segar.",
      steps:
      [
        "Buka Produk & Varian (tab Stok) atau Bahan Produksi untuk membaca saldo per lokasi gudang.",
        "Perhatikan perbedaan antara saldo fisik dan stok tersedia setelah dikurangi reservasi pesanan atau alokasi produksi buket.",
        "Batch bahan bunga segar yang melewati batas pakai tidak dihitung sebagai stok bebas dan wajib diproses melalui pencatatan kerusakan/penghapusan.",
        "Setiap penerimaan, koreksi, kerusakan, dan penyesuaian stok wajib menyertakan alasan jelas; koreksi di atas ambang kebijakan memerlukan persetujuan kedua."
      ],
      important: "Semua pergerakan stok dicatat pada ledger stok secara atomik; jangan melakukan penyesuaian berulang tanpa mengecek mutasi terakhir.",
      target: "../staff/production-materials.html",
      targetLabel: "Buka Bahan Produksi",
      related: ["catalog", "production"]
    },
    {
      id: "production",
      category: "production",
      title: "Menyiapkan produksi buket",
      summary: "Alokasikan bahan sesuai snapshot resep pekerjaan dan tuntaskan QC sebelum serah kurir.",
      steps:
      [
        "Buka Buket & Produksi dan urutkan pekerjaan berdasarkan target waktu selesai terdekat.",
        "Periksa ketersediaan bahan berdasarkan snapshot resep pesanan (perubahan resep master tidak mengubah pesanan yang sudah masuk).",
        "Lakukan alokasi bahan untuk menahan stok bagi pekerjaan tersebut, lalu catat konsumsi bahan saat perangkaian selesai.",
        "Tandai produksi Selesai dirangkai setelah pemeriksaan kualitas agar pesanan dapat diserahkan ke kurir."
      ],
      important: "Jika stok bahan kurang, jangan mengganti komposisi secara diam-diam tanpa mengikuti prosedur penanganan pesanan dan konfirmasi pelanggan.",
      target: "../staff/bouquet-production.html",
      targetLabel: "Buka Buket & Produksi",
      related: ["stock", "orders"]
    },
    {
      id: "finance",
      category: "finance",
      superadminOnly: true,
      title: "Rekonsiliasi pembayaran, persetujuan sensitif & laporan keuangan",
      summary: "Verifikasi silang gateway pembayaran, kelola dual-control SuperAdmin, dan ekspor laporan CSV atau PDF berdesain.",
      steps:
      [
        "Buka Rekonsiliasi Pembayaran untuk mengecek status pembayaran langsung ke Midtrans dan meninjau selisih pembayaran manual dengan maker-checker.",
        "Buka Persetujuan Sensitif untuk meninjau antrean keputusan kedua (koreksi status terminal T-19, reset MFA SuperAdmin, rekonsiliasi manual, penyesuaian stok besar).",
        "Buka Laporan Keuangan untuk memantau omzet kotor, refund, pendapatan bersih, tren mingguan, dan rincian transaksi per periode tanggal WIB.",
        "Gunakan tombol Ekspor CSV untuk olah data spreadsheet atau Ekspor PDF untuk laporan keuangan berdesain lengkap dengan grafik dan tabel transaksi."
      ],
      important: "Penyetuju kedua pada operasi sensitif dan rekonsiliasi manual wajib SuperAdmin yang berbeda dari pengaju dan memerlukan konfirmasi kata sandi serta kode MFA.",
      target: "../superadmin/payment-reconciliation.html",
      targetLabel: "Buka Rekonsiliasi Pembayaran",
      related: ["refund", "outage"]
    },
    {
      id: "outage",
      category: "system",
      title: "Kondisi sistem, outbox email & penanganan gangguan",
      summary: "Periksa status aktual layanan sebelum mengulang aksi transaksi dan laporkan kendala secara aman.",
      steps:
      [
        "Buka halaman Kondisi Sistem untuk memeriksa status aktual basis data, Midtrans, pengiriman, SMTP/outbox email, dan beban antrean operasional.",
        "Jika email notifikasi tertunda, sistem akan mencoba ulang secara bertahap dengan jeda backoff (hingga 6 percobaan) sebelum mengirim peringatan terpadu ke SuperAdmin.",
        "Bila terjadi gangguan saat menyimpan pesanan, refund, atau mutasi stok, muat ulang halaman daftar atau detail terlebih dahulu untuk memastikan apakah data sudah tersimpan.",
        "Gunakan tombol Salin format laporan di bawah panduan ini untuk mengirim laporan kendala terstruktur ke penanggung jawab teknis melalui kanal internal."
      ],
      important: "Jangan mengirim ulang pembayaran, refund, atau penyesuaian stok sebelum hasil percobaan sebelumnya dipastikan. Jangan sertakan kata sandi, kode MFA, atau data sensitif pelanggan pada laporan.",
      target: "../staff/staff-status.html",
      targetLabel: "Buka Kondisi Sistem",
      related: ["login", "orders"]
    }
  ];

  const state =
  {
    role: "ADMIN",
    query: new URLSearchParams(location.search).get("q") || "",
    category: new URLSearchParams(location.search).get("category") || "all",
    article: new URLSearchParams(location.search).get("article") || "",
    pageIndex: Math.max(1, Number.parseInt(new URLSearchParams(location.search).get("page"), 10) || 1)
  };

  let searchTimer = null;
  let resultsContainer = null;

  function node(tag, className = "", text)
  {
    const element = document.createElement(tag);
    if (className)
    {
      element.className = className;
    }
    if (text !== undefined)
    {
      element.textContent = String(text);
    }
    return element;
  }

  function icon(name)
  {
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
    svg.setAttribute("class", "icon icon--small");
    svg.setAttribute("aria-hidden", "true");
    use.setAttribute("href", `#i-${name}`);
    svg.append(use);
    return svg;
  }

  function resolveHref(target)
  {
    const resolved = new URL(target, location.href).href;
    return window.RylvaQueryRouting?.physicalUrl ? window.RylvaQueryRouting.physicalUrl(resolved) : resolved;
  }

  function link(label, target, className = "queue-button")
  {
    const control = node("a", className, label);
    control.href = resolveHref(target);
    return control;
  }

  function button(label, action, data = {}, className = "queue-button")
  {
    const control = node("button", className, label);
    control.type = "button";
    control.dataset.helpAction = action;
    Object.entries(data).forEach(([key, value]) =>
    {
      control.dataset[key] = value;
    });
    return control;
  }

  function banner(title, description, tone = "info", controls = [])
  {
    const area = node("div", `support-banner support-banner--${tone}`);
    const copy = node("div", "support-banner-copy");
    copy.append(node("strong", "", title));
    if (description)
    {
      copy.append(node("p", "", description));
    }
    area.append(icon(tone === "warning" ? "alert" : "info"), copy);
    if (controls.length)
    {
      const actionsArea = node("div", "support-actions");
      actionsArea.append(...controls);
      area.append(actionsArea);
    }
    return area;
  }

  function heading(title, description, controls = [])
  {
    const area = node("div", "report-heading");
    const copy = node("div");
    copy.append(node("h1", "", title), node("p", "", description));
    const actionsArea = node("div", "support-actions");
    actionsArea.append(...controls);
    area.append(copy, actionsArea);
    root.append(area);
  }

  function panel(title, description = "")
  {
    const section = node("section", "support-panel");
    section.append(node("h2", "", title));
    if (description)
    {
      section.append(node("p", "support-meta", description));
    }
    return section;
  }

  function showFeedback(text, warning = false)
  {
    if (!feedbackArea)
    {
      return;
    }
    feedbackArea.className = `support-banner support-banner--${warning ? "warning" : "success"}`;
    feedbackArea.textContent = text;
    feedbackArea.hidden = false;
  }

  function clearFeedback()
  {
    if (feedbackArea)
    {
      feedbackArea.hidden = true;
    }
  }

  function visibleArticles()
  {
    return articles.filter((entry) => !entry.superadminOnly || state.role === "SUPERADMIN");
  }

  function visibleCategories()
  {
    return Object.entries(categories).filter(([key]) => key !== "finance" || state.role === "SUPERADMIN");
  }

  function writeUrl(push = false)
  {
    const url = new URL(location.href);
    url.searchParams.delete("role");
    url.searchParams.delete("actor");
    if (state.article)
    {
      url.searchParams.set("article", state.article);
      url.searchParams.delete("q");
      url.searchParams.delete("category");
      url.searchParams.delete("page");
    }
    else
    {
      url.searchParams.delete("article");
      if (state.query.trim())
      {
        url.searchParams.set("q", state.query.trim());
      }
      else
      {
        url.searchParams.delete("q");
      }
      if (state.category !== "all")
      {
        url.searchParams.set("category", state.category);
      }
      else
      {
        url.searchParams.delete("category");
      }
      if (state.pageIndex > 1)
      {
        url.searchParams.set("page", String(state.pageIndex));
      }
      else
      {
        url.searchParams.delete("page");
      }
    }
    history[push ? "pushState" : "replaceState"](null, "", url.href);
  }

  function renderResultsOnly()
  {
    if (!resultsContainer)
    {
      return;
    }
    resultsContainer.replaceChildren();
    const query = state.query.trim().toLocaleLowerCase("id-ID");
    const rows = visibleArticles().filter((article) =>
    {
      const content = `${article.title} ${article.summary} ${article.steps.join(" ")} ${article.important}`.toLocaleLowerCase("id-ID");
      return content.includes(query) && (state.category === "all" || state.category === article.category);
    });

    const pages = Math.max(1, Math.ceil(rows.length / pageSize));
    state.pageIndex = Math.min(state.pageIndex, pages);

    if (!rows.length)
    {
      const empty = node("div", "report-state");
      empty.append(
        node("h2", "", "Panduan belum ditemukan"),
        node("p", "support-meta", "Coba kata kunci yang lebih umum atau reset filter topik."),
        button("Reset filter", "reset")
      );
      resultsContainer.append(empty);
    }
    else
    {
      const list = node("ul", "support-list");
      rows.slice((state.pageIndex - 1) * pageSize, state.pageIndex * pageSize).forEach((article) =>
      {
        const row = node("li", "support-row");
        const copy = node("div", "support-row-copy");
        copy.append(
          node("strong", "support-item-title", article.title),
          node("p", "", article.summary),
          node("small", "support-meta", categories[article.category] || "Operasional")
        );
        const controls = node("div", "support-row-actions");
        controls.append(button("Baca panduan", "open-article", { id: article.id }));
        row.append(copy, controls);
        list.append(row);
      });
      resultsContainer.append(list);
    }

    const footer = node("div", "report-pagination");
    const start = rows.length ? (state.pageIndex - 1) * pageSize + 1 : 0;
    const count = node("span", "report-muted", `${start}–${Math.min(state.pageIndex * pageSize, rows.length)} dari ${rows.length}`);
    count.setAttribute("role", "status");
    const controls = node("div", "report-pagination-controls");
    const previous = button("", "previous", {}, "icon-button");
    previous.setAttribute("aria-label", "Halaman sebelumnya");
    previous.disabled = state.pageIndex === 1;
    previous.append(icon("chevron"));
    const next = button("", "next", {}, "icon-button");
    next.setAttribute("aria-label", "Halaman berikutnya");
    next.disabled = state.pageIndex >= pages;
    next.append(icon("chevron"));
    controls.append(previous, node("span", "", `${state.pageIndex} dari ${pages}`), next);
    footer.append(count, controls);
    resultsContainer.append(footer);
    writeUrl(false);
  }

  function renderList()
  {
    root.replaceChildren();
    heading(
      "Pusat Bantuan",
      "Panduan kerja operasional, batas kewenangan, dan pemulihan akses akun staf RylVa Green.",
      [link("Kondisi Sistem", "../staff/staff-status.html")]
    );
    root.append(banner(
      "Kendala masuk atau kehilangan autentikator?",
      "Lihat panduan akses staf atau buka halaman kondisi sistem untuk memantau kesiapan layanan secara langsung.",
      "info",
      [
        button("Pemulihan akses & MFA", "open-article", { id: "mfa" }),
        link("Halaman masuk staf", "../auth/staff-login.html?view=help")
      ]
    ));

    const area = node("section", "support-register");
    area.setAttribute("aria-label", "Panduan operasional staf");
    const tools = node("div", "report-tools");

    const searchWrap = node("div", "report-field");
    const searchLabel = node("label", "", "Pencarian");
    const searchInput = document.createElement("input");
    searchInput.type = "search";
    searchInput.id = "help-live-search";
    searchInput.name = "search";
    searchInput.value = state.query;
    searchInput.placeholder = "Cari topik, status, MFA, atau kendala";
    searchLabel.htmlFor = searchInput.id;
    searchWrap.append(searchLabel, searchInput);

    const topicWrap = node("div", "report-field");
    const topicLabel = node("label", "", "Topik");
    const topicSelect = document.createElement("select");
    topicSelect.id = "help-live-category";
    topicSelect.name = "category";
    [["all", "Semua topik"], ...visibleCategories()].forEach(([value, label]) =>
    {
      const option = node("option", "", label);
      option.value = value;
      topicSelect.append(option);
    });
    topicSelect.value = state.category;
    topicLabel.htmlFor = topicSelect.id;
    topicWrap.append(topicLabel, topicSelect);

    tools.append(searchWrap, topicWrap, button("Reset filter", "reset"));
    resultsContainer = node("div");
    resultsContainer.id = "help-list-results";
    area.append(tools, resultsContainer);
    root.append(area);

    searchInput.addEventListener("input", (event) =>
    {
      if (event.isComposing)
      {
        return;
      }
      state.query = searchInput.value;
      state.pageIndex = 1;
      window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(() => renderResultsOnly(), 150);
    });
    topicSelect.addEventListener("change", () =>
    {
      state.category = topicSelect.value;
      state.pageIndex = 1;
      renderResultsOnly();
    });

    renderResultsOnly();
  }

  function renderArticle()
  {
    resultsContainer = null;
    root.replaceChildren();
    const back = button("Kembali ke bantuan", "back-help", {}, "queue-text-button support-back");
    back.prepend(icon("chevron"));
    root.append(back);

    const available = visibleArticles();
    const article = available.find((entry) => entry.id === state.article);
    if (!article)
    {
      heading("Panduan tidak ditemukan", "Kembali ke daftar untuk memilih topik operasional yang tersedia.");
      return;
    }

    heading(article.title, categories[article.category] || "Operasional");
    const section = panel("Langkah yang dapat dilakukan", article.summary);
    const layout = node("div", "support-article-layout");
    const prose = node("div", "support-prose");
    const steps = node("ol");
    article.steps.forEach((step) => steps.append(node("li", "", step)));
    prose.append(steps);

    const related = node("aside", "support-related");
    related.setAttribute("aria-label", "Tautan terkait panduan");
    related.append(node("h3", "", "Buka modul terkait"), link(article.targetLabel, article.target));
    related.append(node("h3", "", "Panduan terkait"));
    article.related.forEach((id) =>
    {
      const target = available.find((entry) => entry.id === id);
      if (target)
      {
        related.append(button(target.title, "open-article", { id: target.id }));
      }
    });
    layout.append(prose, related);
    section.append(layout, banner("Hal yang perlu diperhatikan", article.important, "warning"));
    root.append(section);

    const support = panel(
      "Masih membutuhkan bantuan?",
      "Hubungi SuperAdmin atau penanggung jawab teknis melalui kanal internal yang disepakati. Tidak ada pesan yang dikirim otomatis dari halaman ini."
    );
    support.append(node("p", "", "Sertakan waktu kejadian (WIB), halaman terkait, langkah yang dilakukan, dan pesan kesalahan. Jangan sertakan kata sandi, kode MFA, secret QR, atau data pribadi pelanggan."));
    const controls = node("div", "support-actions");
    controls.append(button("Salin format laporan", "copy-report"), link("Cek Kondisi Sistem", "../staff/staff-status.html"));
    const label = node("label", "sr-only", "Format laporan kendala");
    label.htmlFor = "support-report-draft";
    const draft = node("textarea", "support-draft");
    draft.id = "support-report-draft";
    draft.readOnly = true;
    draft.hidden = true;
    draft.value = `Topik: ${article.title}\nHalaman yang bermasalah:\nWaktu kejadian (WIB):\nLangkah yang dilakukan:\nPesan kesalahan:\nHasil yang diharapkan:\nHasil yang terjadi:\n\nJangan sertakan kata sandi, OTP, secret MFA, kode cadangan, atau data pelanggan yang tidak diperlukan.`;
    support.append(controls, label, draft);
    root.append(support);
    writeUrl(false);
  }

  function render()
  {
    const allowedCategories = new Set(["all", ...visibleCategories().map(([key]) => key)]);
    if (!allowedCategories.has(state.category))
    {
      state.category = "all";
    }
    if (state.article)
    {
      renderArticle();
    }
    else
    {
      renderList();
    }
  }

  async function copyReport()
  {
    const draft = document.getElementById("support-report-draft");
    if (!draft)
    {
      return;
    }
    try
    {
      await navigator.clipboard.writeText(draft.value);
      showFeedback("Format laporan disalin. Lengkapi sendiri sebelum mengirimkannya melalui kanal internal.");
    }
    catch
    {
      draft.hidden = false;
      draft.focus();
      draft.select();
      showFeedback("Salin otomatis belum tersedia. Format laporan ditampilkan agar dapat disalin manual.", true);
    }
  }

  root.addEventListener("click", (event) =>
  {
    const control = event.target.closest("[data-help-action]");
    if (!control || control.disabled)
    {
      return;
    }
    const action = control.dataset.helpAction;
    if (action === "open-article")
    {
      clearFeedback();
      state.article = control.dataset.id || "";
      writeUrl(true);
      render();
      const title = root.querySelector("h1");
      if (title)
      {
        title.tabIndex = -1;
        title.focus({ preventScroll: true });
      }
      window.scrollTo(0, 0);
    }
    else if (action === "back-help")
    {
      clearFeedback();
      state.article = "";
      writeUrl(true);
      render();
      const title = root.querySelector("h1");
      if (title)
      {
        title.tabIndex = -1;
        title.focus({ preventScroll: true });
      }
      window.scrollTo(0, 0);
    }
    else if (action === "reset")
    {
      clearFeedback();
      state.query = "";
      state.category = "all";
      state.pageIndex = 1;
      const searchInput = document.getElementById("help-live-search");
      const topicSelect = document.getElementById("help-live-category");
      if (searchInput)
      {
        searchInput.value = "";
      }
      if (topicSelect)
      {
        topicSelect.value = "all";
      }
      renderResultsOnly();
    }
    else if (action === "previous" || action === "next")
    {
      state.pageIndex = Math.max(1, state.pageIndex + (action === "next" ? 1 : -1));
      renderResultsOnly();
    }
    else if (action === "copy-report")
    {
      copyReport();
    }
  });

  window.addEventListener("popstate", () =>
  {
    const params = new URLSearchParams(location.search);
    state.query = params.get("q") || "";
    state.category = params.get("category") || "all";
    state.article = params.get("article") || "";
    state.pageIndex = Math.max(1, Number.parseInt(params.get("page"), 10) || 1);
    render();
    window.scrollTo(0, 0);
  });

  session.ready.then((actor) =>
  {
    if (!actor)
    {
      return;
    }
    state.role = actor.role === "SUPERADMIN" ? "SUPERADMIN" : "ADMIN";
    render();
  });
})();
