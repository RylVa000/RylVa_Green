"use strict";

(() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true"
    || document.body.dataset.staffPage !== "status")
  {
    return;
  }

  document.querySelector(".product-preview-controls")?.setAttribute("hidden", "");

  const root = document.getElementById("support-root");
  const feedbackArea = document.getElementById("support-feedback");
  const session = window.RylvaStaffSession;
  const client = window.RylvaBackend?.channel("/staff/auth/config");
  if (!root || !session || !client)
  {
    return;
  }

  const destinations =
  {
    dashboard: "../staff/admin-dashboard.html",
    orders: "../staff/orders-queue.html",
    products: "../staff/products.html",
    materials: "../staff/production-materials.html"
  };

  const conditions =
  {
    forbidden:
    {
      title: "Akses tidak tersedia",
      label: "Kondisi 403",
      description: "Halaman atau tindakan ini memerlukan kewenangan peran yang sesuai.",
      steps:
      [
        "Kembali ke ruang kerja yang sesuai dengan kewenangan akun Anda.",
        "Jika memerlukan akses tambahan, hubungi SuperAdmin melalui kanal internal untuk memeriksa hak akses akun staf.",
        "Pemeriksaan hak akses selalu diverifikasi server dan tidak dapat diubah melalui parameter alamat."
      ]
    },
    "not-found":
    {
      title: "Halaman tidak ditemukan",
      label: "Kondisi 404",
      description: "Alamat mungkin berubah atau objek yang dituju sudah tidak tersedia.",
      steps:
      [
        "Periksa alamat atau buka kembali halaman melalui menu navigasi di sebelah kiri.",
        "Cari ulang pesanan, produk, atau entri terkait melalui daftar pada modulnya.",
        "Gunakan Pusat Bantuan jika tautan internal yang sama terus mengarah ke halaman tidak ditemukan."
      ]
    },
    "internal-error":
    {
      title: "Terjadi kesalahan sistem",
      label: "Kesalahan 500",
      description: "Permintaan belum dapat diproses. Periksa hasil tindakan terakhir sebelum mencoba ulang.",
      steps:
      [
        "Jika gangguan terjadi saat menyimpan data, buka daftar atau detail objek terlebih dahulu untuk memeriksa apakah perubahan sudah tersimpan.",
        "Jangan mengulang transaksi pembayaran, refund, atau koreksi stok sebelum hasil sebelumnya dipastikan.",
        "Catat halaman, waktu kejadian (WIB), dan pesan kesalahan untuk penanggung jawab sistem tanpa menyertakan kata sandi atau kode MFA."
      ]
    },
    "rate-limited":
    {
      title: "Terlalu banyak percobaan",
      label: "Batas percobaan 429",
      description: "Percobaan sementara dibatasi untuk melindungi akun dan kestabilan layanan.",
      steps:
      [
        "Hentikan percobaan berulang dan tunggu hingga jeda pembatasan dari server selesai.",
        "Periksa koneksi jaringan dan pastikan tidak ada beberapa tab menjalankan aksi sensitif secara bersamaan.",
        "Jika batas tetap muncul setelah menunggu, buka Pusat Bantuan dan laporkan melalui kanal internal."
      ]
    },
    unavailable:
    {
      title: "Layanan belum tersedia",
      label: "Kondisi 503",
      description: "Layanan tujuan sedang tidak dapat diakses sementara. Periksa status layanan di bawah sebelum mencoba lagi.",
      steps:
      [
        "Periksa status layanan basis data, pembayaran, pengiriman, dan email pada ringkasan aktual di bawah.",
        "Buka ulang halaman tujuan saat layanan kembali aktif; pastikan tindakan sebelumnya belum tersimpan sebelum mengulang.",
        "Laporkan waktu kejadian (WIB) dan modul terdampak jika gangguan berlangsung lebih dari beberapa menit."
      ]
    },
    maintenance:
    {
      title: "Pemeliharaan sistem",
      label: "Pemeliharaan",
      description: "Sebagian layanan sedang menjalani pemeliharaan terjadwal.",
      steps:
      [
        "Ikuti informasi pemeliharaan melalui kanal internal tim RylVa Green.",
        "Tunda perubahan data atau transaksi sensitif sampai pemeliharaan dinyatakan selesai.",
        "Muat ulang halaman ini setelah pemeliharaan selesai untuk memeriksa kesiapan layanan."
      ]
    },
    "session-expired":
    {
      title: "Sesi telah berakhir",
      label: "Perlu masuk kembali",
      description: "Sesi staf berakhir karena batas waktu idle atau durasi maksimum sesi.",
      steps:
      [
        "Masuk kembali melalui halaman masuk staf menggunakan kata sandi dan kode autentikator.",
        "Periksa kembali halaman serta hasil tindakan terakhir sebelum melanjutkan pekerjaan.",
        "Isian formulir yang belum sempat disimpan perlu dimasukkan ulang."
      ]
    }
  };

  let snapshot = null;
  let loadError = "";
  let loading = true;

  function queryState()
  {
    const params = new URLSearchParams(location.search);
    const stateParam = params.get("state") || "";
    const returnParam = params.get("return") || "dashboard";
    return {
      conditionKey: Object.hasOwn(conditions, stateParam) ? stateParam : "",
      destination: Object.hasOwn(destinations, returnParam) ? returnParam : "dashboard"
    };
  }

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

  function button(label, action, className = "queue-button")
  {
    const control = node("button", className, label);
    control.type = "button";
    control.dataset.statusAction = action;
    return control;
  }

  function badge(label, tone = "info")
  {
    const mark = node("span", `queue-badge queue-badge--${tone}`);
    mark.append(icon(tone === "success" ? "check" : tone === "warning" ? "alert" : "info"), node("span", "", label));
    return mark;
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

  function definition(values)
  {
    const list = node("dl", "support-definition");
    values.forEach(([label, value]) =>
    {
      const row = document.createElement("div");
      const detail = node("dd");
      detail.append(value instanceof Node ? value : document.createTextNode(String(value)));
      row.append(node("dt", "", label), detail);
      list.append(row);
    });
    return list;
  }

  function formatWib(iso)
  {
    if (!iso)
    {
      return "Belum tersedia";
    }
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime()))
    {
      return String(iso);
    }
    return new Intl.DateTimeFormat("id-ID",
    {
      dateStyle: "medium",
      timeStyle: "short",
      timeZone: "Asia/Jakarta"
    }).format(parsed) + " WIB";
  }

  function serviceTone(status)
  {
    if (status === "READY")
    {
      return "success";
    }
    if (status === "SANDBOX" || status === "PARTIAL")
    {
      return "info";
    }
    return "warning";
  }

  function envLabel(appEnv)
  {
    const labels =
    {
      production: "Produksi",
      staging: "Staging / UAT",
      development: "Pengembangan lokal",
      testing: "Pengujian otomatis"
    };
    return labels[appEnv] || appEnv;
  }

  function renderConditionPanel(conditionKey, destination)
  {
    const condition = conditions[conditionKey];
    if (!condition)
    {
      return null;
    }
    const area = panel("Langkah pemulihan", condition.description);
    area.append(badge(condition.label, "warning"));
    const steps = node("ol", "support-prose");
    condition.steps.forEach((step) => steps.append(node("li", "", step)));
    area.append(steps);
    const controls = node("div", "support-actions");
    if (conditionKey === "session-expired")
    {
      controls.append(link("Masuk kembali", "../auth/staff-login.html?view=login", "queue-button queue-button--primary"));
    }
    else if (["unavailable", "internal-error"].includes(conditionKey))
    {
      controls.append(link("Coba buka halaman tujuan", destinations[destination], "queue-button queue-button--primary"));
    }
    else
    {
      controls.append(link("Kembali ke ruang kerja", destinations.dashboard, "queue-button queue-button--primary"));
    }
    controls.append(link("Buka bantuan", "../staff/staff-help.html?article=outage"));
    area.append(controls);
    return area;
  }

  function render()
  {
    root.replaceChildren();
    const { conditionKey, destination } = queryState();
    const condition = conditionKey ? conditions[conditionKey] : null;

    const head = node("div", "report-heading");
    const headCopy = node("div");
    headCopy.append(
      node("h1", "", condition ? condition.title : "Kondisi Sistem"),
      node("p", "", condition
        ? condition.description
        : "Pantau kesiapan layanan inti, antrean email outbox, dan beban operasional secara langsung.")
    );
    const headActions = node("div", "support-actions");
    const reloadButton = button(loading ? "Memeriksa…" : "Muat ulang", "reload");
    reloadButton.disabled = loading;
    headActions.append(reloadButton, link("Pusat Bantuan", "../staff/staff-help.html"));
    head.append(headCopy, headActions);
    root.append(head);

    if (condition)
    {
      const conditionPanel = renderConditionPanel(conditionKey, destination);
      if (conditionPanel)
      {
        root.append(conditionPanel);
      }
    }

    if (loading && !snapshot)
    {
      const busyPanel = panel("Memeriksa kondisi sistem", "Mengambil status aktual dari server…");
      busyPanel.setAttribute("aria-busy", "true");
      const skeleton = node("div", "support-skeleton");
      skeleton.setAttribute("aria-hidden", "true");
      for (let index = 0; index < 4; index += 1)
      {
        skeleton.append(node("span"));
      }
      busyPanel.append(skeleton);
      root.append(busyPanel);
      return;
    }

    if (loadError && !snapshot)
    {
      const errorPanel = panel("Status sistem belum dapat dimuat", loadError);
      const actions = node("div", "support-actions");
      actions.append(button("Coba lagi", "reload", "queue-button queue-button--primary"),
        link("Buka Pusat Bantuan", "../staff/staff-help.html?article=outage"));
      errorPanel.append(actions);
      root.append(errorPanel);
      return;
    }

    if (!snapshot)
    {
      return;
    }

    const overallMap =
    {
      NORMAL: ["Layanan inti siap beroperasi", "success"],
      ATTENTION: ["Ada layanan atau antrean yang perlu diperhatikan", "warning"],
      DEGRADED: ["Terdapat gangguan layanan inti", "warning"]
    };
    const [overallTitle, overallTone] = overallMap[snapshot.overall] || overallMap.ATTENTION;
    root.append(banner(
      overallTitle,
      `Pemeriksaan server terakhir: ${formatWib(snapshot.checkedAt)} · Lingkungan ${envLabel(snapshot.environment.appEnv)}.`,
      overallTone
    ));

    const stats = node("div", "support-stats");
    const mailIssueText = snapshot.mailOutbox.permFailed24h > 0 || snapshot.mailOutbox.tempFailed > 0
      ? `${snapshot.mailOutbox.tempFailed} gagal sementara · ${snapshot.mailOutbox.permFailed24h} gagal permanen`
      : `${snapshot.mailOutbox.pending} menunggu kirim`;
    [
      [
        "Layanan terkonfigurasi",
        `${snapshot.summary.servicesReady} / ${snapshot.summary.servicesTotal}`,
        `Basis data ${snapshot.environment.databaseConnected ? "aktif" : "terganggu"}`
      ],
      [
        "Perlu tindak lanjut",
        String(snapshot.summary.operationalAlerts),
        `${snapshot.operationalQueue.ordersAttention} pesanan · ${snapshot.operationalQueue.openComplaints} komplain`
      ],
      [
        "Email outbox 24 jam",
        `${snapshot.mailOutbox.sent24h} terkirim`,
        mailIssueText
      ]
    ].forEach(([label, metric, description]) =>
    {
      const stat = node("div", "catalog-stat");
      stat.append(node("span", "", label), node("strong", "", metric), node("small", "", description));
      stats.append(stat);
    });
    root.append(stats);

    const servicesSection = panel(
      "Status layanan & integrasi",
      "Ringkasan konfigurasi dan kesiapan komponen server tanpa menampilkan kunci atau rahasia."
    );
    const serviceList = node("ul", "support-list");
    snapshot.services.forEach((service) =>
    {
      const row = node("li", "support-row");
      const copy = node("div", "support-row-copy");
      copy.append(node("strong", "support-item-title", service.label), node("p", "", service.detail));
      const actions = node("div", "support-row-actions");
      actions.append(badge(service.statusLabel, serviceTone(service.status)));
      row.append(copy, actions);
      serviceList.append(row);
    });
    servicesSection.append(serviceList);
    root.append(servicesSection);

    const grid = node("div", "support-grid");

    const queuePanel = panel(
      "Beban antrean operasional",
      "Angka aktual dari database untuk memprioritaskan penanganan harian."
    );
    const queueEntries =
    [
      ["Pesanan perlu penanganan", `${snapshot.operationalQueue.ordersAttention} pesanan`],
      ["Komplain belum selesai", `${snapshot.operationalQueue.openComplaints} tiket`],
      ["Pembayaran perlu tinjauan", `${snapshot.operationalQueue.paymentReview} kasus`],
      ["Produksi buket aktif", `${snapshot.operationalQueue.pendingBouquets} pekerjaan`],
      ["SKU stok rendah", `${snapshot.operationalQueue.lowStockItems} SKU`]
    ];
    if (snapshot.role === "SUPERADMIN" && snapshot.operationalQueue.pendingSensitiveApprovals !== null)
    {
      queueEntries.push(["Persetujuan sensitif menunggu", `${snapshot.operationalQueue.pendingSensitiveApprovals} pengajuan`]);
    }
    queuePanel.append(definition(queueEntries));
    const queueActions = node("div", "support-actions");
    queueActions.append(
      link("Manajemen Pesanan", "../staff/orders-queue.html?tab=attention"),
      link("Buket & Produksi", "../staff/bouquet-production.html")
    );
    if (snapshot.role === "SUPERADMIN")
    {
      queueActions.append(
        link("Rekonsiliasi", "../superadmin/payment-reconciliation.html"),
        link("Persetujuan Sensitif", "../superadmin/sensitive-approvals.html")
      );
    }
    queuePanel.append(queueActions);

    const securityPanel = panel(
      "Kebijakan sesi & integritas",
      "Aturan sesi aktif dari server serta diagnostik keamanan untuk peran Anda."
    );
    const policyEntries =
    [
      ["Peran aktif", snapshot.role === "SUPERADMIN" ? "SuperAdmin" : "Admin"],
      ["Batas idle / maksimum sesi", `${snapshot.sessionPolicy.idleMinutes} menit idle · maks ${snapshot.sessionPolicy.maxHours} jam`],
      ["Batas sesi bersamaan", `${snapshot.sessionPolicy.maxActiveSessions} perangkat aktif`],
      ["Zona waktu", `${snapshot.environment.timezoneDisplay} · penyimpanan ${snapshot.environment.timezoneStorage}`]
    ];
    if (snapshot.role === "SUPERADMIN" && snapshot.auditIntegrity)
    {
      const auditBadge = snapshot.auditIntegrity.chainHealthy
        ? badge(`Utuh (${snapshot.auditIntegrity.totalEntries} entri)`, "success")
        : badge(`Perlu pemeriksaan (ID #${snapshot.auditIntegrity.brokenAtId || "-"})`, "warning");
      policyEntries.push(["Rantai hash Audit Log", auditBadge]);
      policyEntries.push(["Entri audit terakhir", snapshot.auditIntegrity.latestAt ? formatWib(snapshot.auditIntegrity.latestAt) : "Belum ada"]);
      if (snapshot.mailOutbox.lastErrorCode)
      {
        policyEntries.push(["Kode kendala email terakhir (24 jam)", badge(snapshot.mailOutbox.lastErrorCode, "warning")]);
      }
    }
    securityPanel.append(definition(policyEntries));
    const securityActions = node("div", "support-actions");
    securityActions.append(link("Profil & Keamanan", "../staff/staff-profile.html?tab=sessions"));
    if (snapshot.role === "SUPERADMIN")
    {
      securityActions.append(
        link("Buka Audit Log", "../superadmin/audit-log.html"),
        link("Pusat Notifikasi", "../staff/staff-notifications.html")
      );
    }
    securityPanel.append(securityActions);

    grid.append(queuePanel, securityPanel);
    root.append(grid);
  }

  async function loadStatus(notify = false)
  {
    loading = true;
    loadError = "";
    render();
    try
    {
      snapshot = await client.request("/api/staff/system-status");
      if (notify && feedbackArea)
      {
        feedbackArea.className = "support-banner support-banner--success";
        feedbackArea.textContent = "Status layanan diperbarui dari server.";
        feedbackArea.hidden = false;
      }
    }
    catch (error)
    {
      loadError = error.message || "Status sistem belum dapat dimuat dari server.";
      if (feedbackArea)
      {
        feedbackArea.className = "support-banner support-banner--warning";
        feedbackArea.textContent = loadError;
        feedbackArea.hidden = false;
      }
    }
    finally
    {
      loading = false;
      render();
    }
  }

  root.addEventListener("click", (event) =>
  {
    const control = event.target.closest("[data-status-action]");
    if (!control || control.disabled)
    {
      return;
    }
    if (control.dataset.statusAction === "reload")
    {
      loadStatus(true);
    }
  });

  window.addEventListener("popstate", () => render());

  session.ready.then((actor) =>
  {
    if (!actor)
    {
      return;
    }
    loadStatus(false);
  });
})();
