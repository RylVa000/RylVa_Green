"use strict";

(() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true"
    || document.body.dataset.staffPage !== "reconciliation")
  {
    return;
  }

  const root = document.getElementById("support-root");
  const feedbackBar = document.getElementById("support-feedback");
  const dialog = document.getElementById("support-dialog");
  const dialogTitle = document.getElementById("support-dialog-title");
  const dialogClose = document.getElementById("support-dialog-close");
  const dialogBody = document.getElementById("support-dialog-body");
  const dialogActions = document.getElementById("support-dialog-actions");
  const previewControls = document.querySelector(".product-preview-controls");
  if (previewControls)
  {
    previewControls.hidden = true;
  }

  const client = window.RylvaBackend?.channel("/staff/auth/config");
  const API_BASE = "/api/superadmin/payment-reconciliation";
  const TABS = [
    ["overview", "Ringkasan"],
    ["comparison", "Perbandingan"],
    ["evidence", "Bukti"],
    ["activity", "Aktivitas"]
  ];
  const FILTER_OPTIONS = [
    ["all", "Semua status"],
    ["review", "Perlu ditinjau"],
    ["awaiting", "Menunggu keputusan"],
    ["resolved", "Selesai"],
    ["urgent", "Prioritas tinggi"]
  ];
  const SORT_OPTIONS = [
    ["newest", "Terbaru dahulu"],
    ["attention", "Prioritas dahulu"]
  ];
  const CASE_LABELS = {
    review: "Perlu ditinjau",
    awaiting: "Menunggu keputusan",
    resolved: "Selesai"
  };
  const CHECK_LABELS = {
    none: "Belum diperiksa",
    match: "Data cocok",
    mismatch: "Data berbeda",
    pending: "Masih menunggu",
    unavailable: "API tidak tersedia"
  };
  const CASE_REASONS = {
    PH_01: "Pembayaran terverifikasi, namun stok tidak mencukupi. Koordinasikan penyelesaian di Manajemen Pesanan setelah pembayaran dipastikan sah.",
    PH_02: "Pembayaran terverifikasi setelah batas waktu reservasi berakhir. Periksa kesesuaian transaksi lalu koordinasikan jadwal baru atau refund penuh.",
    PH_03: "Nominal, mata uang, atau identitas pembayaran berbeda dari tagihan. Periksa status gateway sebelum mengubah status pesanan."
  };
  const METHOD_LABELS = {
    QRIS: "QRIS",
    VIRTUAL_ACCOUNT: "Virtual Account",
    E_WALLET: "E-Wallet",
    TRANSFER_BANK: "Transfer Bank",
    KARTU_KREDIT_DEBIT: "Kartu Kredit / Debit",
    COD: "COD"
  };
  const PROPOSAL_STATUS_LABELS = {
    pending: "Menunggu keputusan",
    approved: "Disetujui",
    rejected: "Ditolak",
    expired: "Kedaluwarsa"
  };

  const state = readUrlState();
  let currentActor = null;
  let listData = null;
  let detailData = null;
  let listShell = null;
  let listController = null;
  let searchTimer = null;
  let requestGeneration = 0;
  let activeDialogSubmit = null;

  function readUrlState()
  {
    const params = new URLSearchParams(location.search);
    const filter = FILTER_OPTIONS.some(([id]) => id === params.get("filter")) ? params.get("filter") : "all";
    const sort = params.get("sort") === "attention" ? "attention" : "newest";
    const tab = TABS.some(([id]) => id === params.get("tab")) ? params.get("tab") : "overview";
    return {
      query: params.get("q") || "",
      filter,
      sort,
      page: Math.max(1, Number.parseInt(params.get("page"), 10) || 1),
      item: params.get("item") || "",
      tab
    };
  }

  function writeUrlState(push = false)
  {
    const url = new URL(location.href);
    const keepKeys = ["route"];
    Array.from(url.searchParams.keys()).forEach((key) =>
    {
      if (!keepKeys.includes(key))
      {
        url.searchParams.delete(key);
      }
    });
    if (state.item)
    {
      url.searchParams.set("item", state.item);
      if (state.tab !== "overview")
      {
        url.searchParams.set("tab", state.tab);
      }
    }
    else
    {
      if (state.query)
      {
        url.searchParams.set("q", state.query);
      }
      if (state.filter !== "all")
      {
        url.searchParams.set("filter", state.filter);
      }
      if (state.sort !== "newest")
      {
        url.searchParams.set("sort", state.sort);
      }
      if (state.page > 1)
      {
        url.searchParams.set("page", String(state.page));
      }
    }
    history[push ? "pushState" : "replaceState"](null, "", url.href);
  }

  function node(tag, className = "", text)
  {
    const element = document.createElement(tag);
    if (className)
    {
      element.className = className;
    }
    if (text !== undefined && text !== null)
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

  function button(label, onClick, className = "queue-button")
  {
    const control = node("button", className, label);
    control.type = "button";
    if (onClick)
    {
      control.addEventListener("click", onClick);
    }
    return control;
  }

  function pageHref(relativePath)
  {
    const resolved = new URL(relativePath, location.href);
    const logical = resolved.pathname + resolved.search + resolved.hash;
    return window.RylvaQueryRouting?.physicalUrl ? window.RylvaQueryRouting.physicalUrl(logical) : resolved.href;
  }

  function apiHref(logicalPath)
  {
    return window.RylvaQueryRouting?.physicalUrl ? window.RylvaQueryRouting.physicalUrl(logicalPath) : logicalPath;
  }

  function link(label, relativePath, className = "queue-button")
  {
    const control = node("a", className, label);
    control.href = pageHref(relativePath);
    return control;
  }

  function money(amount)
  {
    if (amount === null || amount === undefined)
    {
      return "Belum tersedia";
    }
    return "Rp " + new Intl.NumberFormat("id-ID").format(Number(amount));
  }

  function formatStatus(value)
  {
    if (!value)
    {
      return "Belum tersedia";
    }
    return String(value)
      .toLowerCase()
      .replaceAll("_", " ")
      .replace(/^\p{L}/u, (first) => first.toUpperCase());
  }

  function formatDate(value)
  {
    if (!value)
    {
      return "-";
    }
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime()))
    {
      return String(value);
    }
    return new Intl.DateTimeFormat("id-ID", {
      dateStyle: "medium",
      timeStyle: "short",
      timeZone: "Asia/Jakarta"
    }).format(parsed) + " WIB";
  }

  function badge(label, tone = "info")
  {
    const mark = node("span", `queue-badge queue-badge--${tone}`);
    mark.append(icon(tone === "success" ? "check" : tone === "warning" ? "alert" : "info"), node("span", "", label));
    return mark;
  }

  function caseStatusBadge(caseStatus)
  {
    const tone = caseStatus === "resolved" ? "success" : "warning";
    return badge(CASE_LABELS[caseStatus] || caseStatus, tone);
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
    return area;
  }

  function identityBar()
  {
    const identity = node("div", "support-inline review-identity");
    identity.append(
      badge("SuperAdmin", "success"),
      node("span", "support-meta", `Pelaku aktif: ${currentActor?.name || "SuperAdmin"}`)
    );
    return identity;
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

  function definition(rows)
  {
    const list = node("dl", "support-definition");
    rows.forEach(([label, raw]) =>
    {
      const row = document.createElement("div");
      const detail = node("dd");
      detail.append(raw instanceof Node ? raw : document.createTextNode(String(raw ?? "-")));
      row.append(node("dt", "", label), detail);
      list.append(row);
    });
    return list;
  }

  function field(label, id, control, hint = "", required = false)
  {
    const area = node("div", "report-field");
    const caption = node("label", "", `${label}${required ? " (wajib)" : ""}`);
    control.id = id;
    control.required = required;
    caption.htmlFor = id;
    area.append(caption, control);
    if (hint)
    {
      const helper = node("small", "", hint);
      helper.id = `${id}-help`;
      control.setAttribute("aria-describedby", helper.id);
      area.append(helper);
    }
    return area;
  }

  function selectControl(entries, value, id)
  {
    const control = document.createElement("select");
    control.id = id;
    entries.forEach(([entryValue, entryLabel]) =>
    {
      const option = node("option", "", entryLabel);
      option.value = entryValue;
      control.append(option);
    });
    control.value = value;
    return control;
  }

  function table(headers, rows, detail = false)
  {
    const element = node("table", `report-table review-table${detail ? " review-detail-table" : ""}`);
    const head = node("thead");
    const headerRow = node("tr");
    headers.forEach((label) =>
    {
      const cell = node("th", "", label);
      cell.scope = "col";
      headerRow.append(cell);
    });
    head.append(headerRow);
    const body = node("tbody");
    rows.forEach((values) =>
    {
      const row = node("tr");
      values.forEach((content, index) =>
      {
        const cell = node("td");
        cell.dataset.label = headers[index];
        cell.append(content instanceof Node ? content : document.createTextNode(String(content)));
        row.append(cell);
      });
      body.append(row);
    });
    element.append(head, body);
    return element;
  }

  function showFeedback(message, warning = false)
  {
    feedbackBar.className = `support-banner support-banner--${warning ? "warning" : "success"}`;
    feedbackBar.textContent = message;
    feedbackBar.hidden = false;
  }

  function clearFeedback()
  {
    feedbackBar.hidden = true;
    feedbackBar.textContent = "";
  }

  function closeDialog()
  {
    activeDialogSubmit = null;
    if (dialog.open)
    {
      dialog.close();
    }
  }

  dialogClose.addEventListener("click", closeDialog);
  dialog.addEventListener("cancel", (event) =>
  {
    event.preventDefault();
    closeDialog();
  });

  function openDialog({ title, submitLabel, build, onSubmit })
  {
    dialogTitle.textContent = title;
    dialogBody.replaceChildren();
    dialogActions.replaceChildren();

    const form = node("form");
    form.id = "reconciliation-live-form";
    form.noValidate = true;

    const errorBox = node("div", "support-banner support-banner--warning");
    errorBox.setAttribute("role", "alert");
    errorBox.hidden = true;
    form.append(errorBox);

    build(form);
    dialogBody.append(form);

    const cancelBtn = button("Batal", closeDialog, "queue-button");
    const submitBtn = node("button", "queue-button queue-button--primary", submitLabel);
    submitBtn.type = "submit";
    submitBtn.setAttribute("form", form.id);
    dialogActions.append(cancelBtn, submitBtn);

    activeDialogSubmit = async (event) =>
    {
      event.preventDefault();
      errorBox.hidden = true;
      errorBox.textContent = "";
      submitBtn.disabled = true;
      cancelBtn.disabled = true;
      const originalLabel = submitBtn.textContent;
      submitBtn.textContent = "Memproses…";
      try
      {
        await onSubmit(form);
        closeDialog();
      }
      catch (error)
      {
        errorBox.textContent = error?.message || "Tindakan belum dapat diproses.";
        errorBox.hidden = false;
      }
      finally
      {
        submitBtn.disabled = false;
        cancelBtn.disabled = false;
        submitBtn.textContent = originalLabel;
      }
    };
    form.addEventListener("submit", activeDialogSubmit);
    dialog.showModal();
  }

  function fileToBase64(file)
  {
    return new Promise((resolve, reject) =>
    {
      const reader = new FileReader();
      reader.onload = () => resolve(String(reader.result).split(",", 2)[1]);
      reader.onerror = () => reject(new Error("Berkas foto bukti tidak dapat dibaca."));
      reader.readAsDataURL(file);
    });
  }

  function renderAccessDenied(message)
  {
    listShell = null;
    root.replaceChildren(
      heading("Akses khusus SuperAdmin", "Halaman ini memerlukan kewenangan SuperAdmin."),
      banner(
        "Akses tidak tersedia",
        message || "Rekonsiliasi pembayaran hanya tersedia untuk akun SuperAdmin terautentikasi.",
        "warning",
        [link("Kembali ke ruang kerja", "../staff/admin-dashboard.html")]
      )
    );
  }

  function renderErrorState(message, retry)
  {
    listShell = null;
    root.replaceChildren(
      heading("Rekonsiliasi Pembayaran", "Bandingkan transaksi dan selesaikan selisih melalui jalur yang tepat.", [
        link("Buka persetujuan", "../superadmin/sensitive-approvals.html")
      ]),
      banner("Data belum dapat dimuat", message || "Terjadi kendala saat mengambil data rekonsiliasi.", "warning", [
        button("Muat ulang", retry, "queue-button queue-button--primary")
      ])
    );
  }

  function ensureListShell()
  {
    if (listShell && root.contains(listShell.container))
    {
      return listShell;
    }

    root.replaceChildren();
    const controls = [
      link("Buka persetujuan", "../superadmin/sensitive-approvals.html"),
      link("Laporan keuangan", "../superadmin/financial-report.html")
    ];
    root.append(heading(
      "Rekonsiliasi Pembayaran",
      "Bandingkan transaksi dan selesaikan selisih melalui jalur yang tepat.",
      controls
    ));

    const identitySlot = node("div");
    const statsSlot = node("div");
    const guideBanner = banner(
      "Pemeriksaan sebelum perubahan",
      "Periksa gateway terlebih dahulu. Bukti manual memerlukan SuperAdmin berbeda dan tidak boleh melewati selisih nominal."
    );

    const register = node("section", "support-register");
    register.setAttribute("aria-label", "Rekonsiliasi Pembayaran");

    const tools = node("div", "report-tools");
    const searchInput = document.createElement("input");
    searchInput.type = "search";
    searchInput.placeholder = "Cari kasus, pesanan atau referensi";
    searchInput.maxLength = 128;
    searchInput.value = state.query;

    const filterSelect = selectControl(FILTER_OPTIONS, state.filter, "live-reconciliation-filter");
    const sortSelect = selectControl(SORT_OPTIONS, state.sort, "live-reconciliation-sort");
    const resetBtn = button("Reset filter", () =>
    {
      state.query = "";
      state.filter = "all";
      state.sort = "newest";
      state.page = 1;
      searchInput.value = "";
      filterSelect.value = "all";
      sortSelect.value = "newest";
      writeUrlState(false);
      loadList();
    });
    const refreshBtn = button("Muat ulang", () => loadList());

    tools.append(
      field("Pencarian", "live-reconciliation-search", searchInput),
      field("Kondisi", "live-reconciliation-filter", filterSelect),
      field("Urutan", "live-reconciliation-sort", sortSelect),
      resetBtn,
      refreshBtn
    );

    const statusLine = node("p", "report-note");
    statusLine.setAttribute("role", "status");
    statusLine.style.marginInline = "var(--space-md)";
    const tableSlot = node("div");
    const paginationSlot = node("div");

    register.append(tools, statusLine, tableSlot, paginationSlot);
    root.append(identitySlot, statsSlot, guideBanner, register);

    searchInput.addEventListener("input", () =>
    {
      state.query = searchInput.value;
      state.page = 1;
      clearTimeout(searchTimer);
      searchTimer = setTimeout(() =>
      {
        writeUrlState(false);
        loadList({ keepShell: true });
      }, 350);
    });
    searchInput.addEventListener("keydown", (event) =>
    {
      if (event.key === "Enter")
      {
        event.preventDefault();
        clearTimeout(searchTimer);
        state.query = searchInput.value;
        state.page = 1;
        writeUrlState(false);
        loadList({ keepShell: true });
      }
    });
    filterSelect.addEventListener("change", () =>
    {
      state.filter = filterSelect.value;
      state.page = 1;
      writeUrlState(false);
      loadList({ keepShell: true });
    });
    sortSelect.addEventListener("change", () =>
    {
      state.sort = sortSelect.value;
      state.page = 1;
      writeUrlState(false);
      loadList({ keepShell: true });
    });

    listShell = {
      container: register,
      identitySlot,
      statsSlot,
      searchInput,
      filterSelect,
      sortSelect,
      statusLine,
      tableSlot,
      paginationSlot
    };
    return listShell;
  }

  function renderStats(summary)
  {
    const stats = node("div", "support-stats review-stats");
    const items = [
      ["Perlu ditinjau", summary.review ?? 0, "Belum selesai diperiksa"],
      ["Menunggu keputusan", summary.awaiting ?? 0, "Usulan manual aktif"],
      ["Selesai", summary.resolved ?? 0, "Rekonsiliasi tercatat"],
      ["Prioritas tinggi", summary.urgent ?? 0, "Periksa lebih dahulu"]
    ];
    items.forEach(([label, count, description]) =>
    {
      const stat = node("div", "catalog-stat");
      stat.append(node("span", "", label), node("strong", "", count), node("small", "", description));
      stats.append(stat);
    });
    return stats;
  }

  function renderPagination(data)
  {
    const area = node("div", "report-pagination");
    const total = data.total ?? 0;
    const pageSize = data.pageSize ?? 5;
    const page = data.page ?? 1;
    const pages = data.pages ?? 1;
    const start = total ? (page - 1) * pageSize + 1 : 0;
    const end = Math.min(page * pageSize, total);
    const count = node("span", "report-muted", `${start}–${end} dari ${total}`);
    count.setAttribute("role", "status");

    const controls = node("div", "report-pagination-controls");
    const previous = button("", () =>
    {
      if (state.page > 1)
      {
        state.page -= 1;
        writeUrlState(false);
        loadList({ keepShell: true });
      }
    }, "icon-button");
    previous.setAttribute("aria-label", "Halaman sebelumnya");
    previous.disabled = page <= 1;
    previous.append(icon("chevron"));

    const next = button("", () =>
    {
      if (state.page < pages)
      {
        state.page += 1;
        writeUrlState(false);
        loadList({ keepShell: true });
      }
    }, "icon-button");
    next.setAttribute("aria-label", "Halaman berikutnya");
    next.disabled = page >= pages;
    next.append(icon("chevron"));

    controls.append(previous, node("span", "", `${page} dari ${pages}`), next);
    area.append(count, controls);
    return area;
  }

  function renderListContents(data)
  {
    const shell = ensureListShell();
    shell.identitySlot.replaceChildren(identityBar());
    shell.statsSlot.replaceChildren(renderStats(data.summary || {}));
    shell.statusLine.textContent = data.total
      ? `${data.total} kasus ditemukan`
      : "Tidak ada kasus yang sesuai filter saat ini.";

    if (!data.items || !data.items.length)
    {
      const empty = node("div", "report-state");
      const hasFilter = Boolean(state.query.trim()) || state.filter !== "all";
      empty.append(
        node("h2", "", hasFilter ? "Tidak ada hasil yang cocok" : "Belum ada pembayaran yang perlu ditinjau"),
        node("p", "support-meta", hasFilter
          ? "Ubah kata kunci pencarian atau reset filter untuk melihat seluruh kasus."
          : "Seluruh transaksi pembayaran yang tercatat saat ini tidak memiliki selisih atau antrean pemeriksaan terbuka.")
      );
      if (hasFilter)
      {
        empty.append(button("Reset filter", () =>
        {
          state.query = "";
          state.filter = "all";
          state.sort = "newest";
          state.page = 1;
          shell.searchInput.value = "";
          shell.filterSelect.value = "all";
          shell.sortSelect.value = "newest";
          writeUrlState(false);
          loadList({ keepShell: true });
        }));
      }
      shell.tableSlot.replaceChildren(empty);
      shell.paginationSlot.replaceChildren(renderPagination(data));
      return;
    }

    const rows = data.items.map((item) =>
    {
      const identity = node("div");
      identity.append(
        node("strong", "", item.code || ("REC-" + item.id)),
        node("small", "", item.title),
        node("small", "", `${item.orderNo} · ${item.reference}`)
      );

      const amount = node("div");
      amount.append(
        node("strong", "review-money", money(item.expected)),
        node("small", "", item.verified !== null
          ? `Terverifikasi: ${money(item.verified)}`
          : (METHOD_LABELS[item.method] || item.method))
      );

      const checkCell = node("div");
      checkCell.append(node("span", "", CHECK_LABELS[item.lastCheck] || item.lastCheckLabel || "Belum diperiksa"));
      if (item.priority === "urgent" && item.caseStatus !== "resolved")
      {
        checkCell.append(node("small", "", "Prioritas tinggi"));
      }
      else if (item.case)
      {
        checkCell.append(node("small", "", item.case.replace("_", "-")));
      }

      const openBtn = button("Buka detail", () =>
      {
        clearFeedback();
        state.item = item.id;
        state.tab = "overview";
        writeUrlState(true);
        loadDetail(item.id);
      });
      openBtn.dataset.caseId = item.id;

      return [identity, amount, checkCell, caseStatusBadge(item.caseStatus), openBtn];
    });

    shell.tableSlot.replaceChildren(table(
      ["Kasus & pesanan", "Nilai / dampak", "Pemeriksaan", "Status", "Tindakan"],
      rows
    ));
    shell.paginationSlot.replaceChildren(renderPagination(data));
  }

  async function loadList({ keepShell = false } = {})
  {
    if (!client)
    {
      renderErrorState("Klien backend belum siap.", () => loadList());
      return;
    }
    if (listController)
    {
      listController.abort();
    }
    listController = new AbortController();
    const generation = ++requestGeneration;

    if (keepShell && listShell && root.contains(listShell.container))
    {
      listShell.statusLine.textContent = "Memuat daftar rekonsiliasi…";
    }
    else
    {
      const shell = ensureListShell();
      shell.statusLine.textContent = "Memuat daftar rekonsiliasi…";
      const skeleton = node("div", "support-skeleton");
      skeleton.setAttribute("aria-hidden", "true");
      for (let i = 0; i < 4; i += 1)
      {
        skeleton.append(node("span"));
      }
      shell.tableSlot.replaceChildren(skeleton);
    }

    const params = new URLSearchParams({
      q: state.query.trim(),
      filter: state.filter,
      sort: state.sort,
      page: String(state.page),
      pageSize: "5",
      includeResolved: "1"
    });

    try
    {
      const data = await client.request(`${API_BASE}?${params}`, undefined, { signal: listController.signal });
      if (generation !== requestGeneration)
      {
        return;
      }
      currentActor = data.actor || currentActor;
      listData = data;
      state.page = data.page || 1;
      renderListContents(data);
    }
    catch (error)
    {
      if (error?.name === "AbortError" || generation !== requestGeneration)
      {
        return;
      }
      if (error?.status === 403)
      {
        renderAccessDenied(error.message);
      }
      else if (error?.status === 401)
      {
        renderErrorState("Sesi staf belum aktif atau sudah berakhir. Silakan masuk kembali.", () => location.reload());
      }
      else
      {
        renderErrorState(error?.message || "Daftar rekonsiliasi belum dapat dimuat.", () => loadList());
      }
    }
  }

  function openGatewayCheckDialog(item)
  {
    openDialog({
      title: "Periksa gateway",
      submitLabel: "Periksa sekarang",
      build(form)
      {
        form.append(banner(
          "Verifikasi server ke gateway",
          "Hanya kecocokan pesanan, nominal, mata uang, metode, dan status berhasil yang mengonfirmasi pembayaran. Status pesanan tidak diubah secara manual."
        ));
        const reference = document.createElement("input");
        reference.type = "text";
        reference.name = "reference";
        reference.value = item.reference;
        reference.maxLength = 128;

        const reason = document.createElement("textarea");
        reason.name = "reason";
        reason.rows = 3;
        reason.maxLength = 500;
        reason.placeholder = "Jelaskan dasar pemeriksaan transaksi ini (minimal 5 karakter)";

        form.append(
          field("Referensi transaksi gateway", "recon-verify-ref", reference, "Harus cocok dengan referensi transaksi pada ringkasan kasus.", true),
          field("Alasan pemeriksaan", "recon-verify-reason", reason, "5–500 karakter; dicatat pada audit log.", true)
        );
      },
      async onSubmit(form)
      {
        const reference = form.elements.namedItem("reference").value.trim();
        const reason = form.elements.namedItem("reason").value.trim();
        if (!reference)
        {
          throw new Error("Referensi transaksi gateway wajib diisi.");
        }
        if (reason.length < 5 || reason.length > 500)
        {
          throw new Error("Alasan pemeriksaan harus terdiri dari 5–500 karakter.");
        }
        try
        {
          const result = await client.request(`${API_BASE}/verify`, {
            id: item.id,
            reference,
            reason
          });
          const summary = `Gateway: ${formatStatus(result.gatewayStatus)} (${money(result.amount)}) · Pembayaran: ${formatStatus(result.paymentStatus)} · Pesanan: ${formatStatus(result.orderStatus)}.`;
          showFeedback(summary, !result.matched && result.orderStatus !== "DIBATALKAN");
          await loadDetail(item.id);
        }
        catch (error)
        {
          // Muat ulang detail agar status 'API tidak tersedia' langsung membuka tombol jalur bukti manual bila relevan.
          if (error?.status === 503 || error?.status === 404)
          {
            await loadDetail(item.id);
          }
          throw error;
        }
      }
    });
  }

  function openManualProposalDialog(item)
  {
    openDialog({
      title: "Ajukan bukti manual",
      submitLabel: "Ajukan bukti",
      build(form)
      {
        form.append(
          banner(
            "Menunggu persetujuan SuperAdmin kedua",
            "Pengajuan belum mengubah status pembayaran. SuperAdmin berbeda wajib memeriksa foto bukti dan memberikan keputusan.",
            "warning"
          ),
          node("p", "review-form-reference", `${item.reference} — ${money(item.expected)}`)
        );

        const amount = document.createElement("input");
        amount.type = "number";
        amount.name = "amount";
        amount.min = "1";
        amount.step = "1";
        amount.value = String(item.expected);

        const fileInput = document.createElement("input");
        fileInput.type = "file";
        fileInput.name = "evidence";
        fileInput.accept = "image/jpeg,image/png,image/webp";

        const fileNote = node("small", "review-file-note support-meta", "Belum ada berkas dipilih.");
        fileNote.setAttribute("role", "status");
        fileInput.addEventListener("change", () =>
        {
          const picked = fileInput.files?.[0];
          fileNote.textContent = picked ? `${picked.name} (${Math.ceil(picked.size / 1024)} KB)` : "Belum ada berkas dipilih.";
        });

        const reason = document.createElement("textarea");
        reason.name = "reason";
        reason.rows = 3;
        reason.maxLength = 500;
        reason.placeholder = "Jelaskan bukti dari dasbor resmi payment gateway (minimal 5 karakter)";

        form.append(
          field("Nominal pada bukti (Rp)", "recon-manual-amount", amount, "Harus cocok persis dengan tagihan pesanan.", true),
          field("Foto bukti dasbor gateway", "recon-manual-file", fileInput, "JPG/PNG/WebP, maksimal 5 MB. Disimpan terenkripsi di penyimpanan privat.", true),
          fileNote,
          field("Alasan pengajuan", "recon-manual-reason", reason, "5–500 karakter; dicatat pada audit log.", true)
        );
      },
      async onSubmit(form)
      {
        const amountValue = Number(form.elements.namedItem("amount").value);
        const file = form.elements.namedItem("evidence").files?.[0];
        const reason = form.elements.namedItem("reason").value.trim();

        if (!Number.isInteger(amountValue) || amountValue !== item.expected)
        {
          throw new Error(`Nominal bukti harus sama persis dengan tagihan (${money(item.expected)}).`);
        }
        if (!file)
        {
          throw new Error("Pilih foto bukti dari dasbor resmi gateway.");
        }
        if (!["image/jpeg", "image/png", "image/webp"].includes(file.type) || file.size <= 0 || file.size > 5 * 1024 * 1024)
        {
          throw new Error("Foto bukti harus berupa JPG/PNG/WebP dengan ukuran maksimal 5 MB.");
        }
        if (reason.length < 5 || reason.length > 500)
        {
          throw new Error("Alasan pengajuan harus terdiri dari 5–500 karakter.");
        }

        const encoded = await fileToBase64(file);
        const created = await client.request(`${API_BASE}/propose`, {
          id: item.id,
          reference: item.reference,
          amount: amountValue,
          reason,
          evidence: encoded
        });
        showFeedback(`Bukti manual ${created.approvalCode || ""} berhasil diajukan. Menunggu keputusan SuperAdmin lain.`);
        await loadDetail(item.id);
      }
    });
  }

  function openManualDecisionDialog(item, proposal, approve)
  {
    openDialog({
      title: approve ? "Setujui bukti manual?" : "Tolak bukti manual?",
      submitLabel: approve ? "Setujui & terapkan" : "Tolak pengajuan",
      build(form)
      {
        form.append(
          node("p", "review-form-reference", `${proposal.approvalCode || ("SEN-" + proposal.id)} — ${item.orderNo} (${money(proposal.amount)})`),
          banner(
            "Dampak keputusan",
            approve
              ? "Pembayaran dikonfirmasi sah, stok dikomit atomik, dan pesanan masuk antrean pemenuhan."
              : "Pengajuan bukti manual ditolak. Status pembayaran dan pesanan tetap menunggu peninjauan.",
            "warning"
          )
        );
        const reason = document.createElement("textarea");
        reason.name = "reason";
        reason.rows = 3;
        reason.maxLength = 500;
        reason.placeholder = "Tuliskan hasil pencocokan bukti (minimal 5 karakter)";

        const password = document.createElement("input");
        password.type = "password";
        password.name = "currentPassword";
        password.autocomplete = "current-password";
        password.maxLength = 128;

        form.append(
          field("Alasan keputusan", "recon-decide-reason", reason, "5–500 karakter; dicatat pada audit log.", true),
          field("Kata sandi SuperAdmin", "recon-decide-password", password, "Konfirmasi ulang identitas penyetuju kedua.", true)
        );
      },
      async onSubmit(form)
      {
        const reason = form.elements.namedItem("reason").value.trim();
        const currentPassword = form.elements.namedItem("currentPassword").value;
        if (reason.length < 5 || reason.length > 500)
        {
          throw new Error("Alasan keputusan harus terdiri dari 5–500 karakter.");
        }
        if (!currentPassword)
        {
          throw new Error("Masukkan kata sandi SuperAdmin untuk mengonfirmasi keputusan.");
        }
        const response = await client.request(`${API_BASE}/decide`, {
          id: proposal.id,
          approve,
          reason,
          currentPassword
        });
        showFeedback(response.status === "DISETUJUI_DAN_DIEKSEKUSI"
          ? "Bukti manual disetujui. Pembayaran terverifikasi dan pesanan siap diproses."
          : "Pengajuan bukti manual telah ditolak.");
        await loadDetail(item.id);
      }
    });
  }

  function buildOverviewTab(item, proposal)
  {
    const section = panel("Ringkasan kasus");
    section.append(definition([
      ["Kode kasus", item.code || ("REC-" + item.id)],
      ["Nomor pesanan", item.orderNo],
      ["Referensi gateway", item.reference],
      ["Metode & penyedia", `${METHOD_LABELS[item.method] || item.method} · ${formatStatus(item.provider)}`],
      ["Nilai tagihan", money(item.expected)],
      ["Dana terverifikasi", item.verified === null ? "Belum terverifikasi" : money(item.verified)],
      ["Mata uang", item.currency],
      ["Status pembayaran", formatStatus(item.paymentStatus || item.status)],
      ["Status pesanan", formatStatus(item.orderStatus)],
      ["Hasil pemeriksaan", CHECK_LABELS[item.lastCheck] || "Belum diperiksa"],
      ["Diperbarui", formatDate(item.updatedAt)]
    ]));
    const related = node("div", "support-actions review-note");
    const orderTab = item.orderStatus === "PERLU_PENANGANAN" ? "attention" : "all";
    related.append(link("Buka Manajemen Pesanan", `../staff/orders-queue.html?tab=${orderTab}&order=${encodeURIComponent(item.orderNo)}`));
    if (proposal?.approvalId || item.activeApprovalId)
    {
      const approvalId = proposal?.approvalId || item.activeApprovalId;
      related.append(link("Buka pengajuan terkait", `../superadmin/sensitive-approvals.html?item=${encodeURIComponent(approvalId)}`));
    }
    related.append(link("Buka Laporan Keuangan", "../superadmin/financial-report.html"));
    section.append(related);
    return section;
  }

  function buildComparisonTab(item)
  {
    const section = panel(
      "Perbandingan transaksi",
      "Perbandingan data pesanan pada sistem terhadap respons pemeriksaan gateway atau webhook terakhir."
    );
    const comp = item.comparison || {};
    const unavailable = item.lastCheck === "unavailable";
    const rows = [
      ["Pesanan", item.orderNo, unavailable || !comp.gatewayOrder ? "Belum tersedia" : comp.gatewayOrder],
      ["Nominal", money(item.expected), unavailable || comp.gatewayAmount === null || comp.gatewayAmount === undefined ? "Belum tersedia" : money(comp.gatewayAmount)],
      ["Mata uang", item.currency, unavailable || !comp.gatewayCurrency ? "Belum tersedia" : comp.gatewayCurrency],
      ["Metode", METHOD_LABELS[item.method] || item.method, unavailable || !comp.gatewayMethod ? "Belum tersedia" : (METHOD_LABELS[comp.gatewayMethod] || comp.gatewayMethod)],
      ["Status pembayaran", formatStatus(item.status), unavailable || !comp.gatewayStatus ? "Belum tersedia" : formatStatus(comp.gatewayStatus)]
    ];
    section.append(table(["Bidang", "Sistem", "Gateway"], rows, true));
    const checkSummary = item.lastCheck === "none"
      ? "Belum ada pemeriksaan manual ke gateway. Jalankan 'Periksa gateway' terlebih dahulu."
      : `${CHECK_LABELS[item.lastCheck] || item.lastCheck}${comp.checkedAt ? " · " + formatDate(comp.checkedAt) : ""}`;
    section.append(banner(
      "Hasil pemeriksaan terakhir",
      checkSummary,
      item.lastCheck === "match" ? "success" : item.lastCheck === "none" ? "info" : "warning"
    ));
    return section;
  }

  function buildEvidenceTab(item, proposals)
  {
    const section = panel(
      "Bukti dan pengajuan manual",
      "Lampiran bukti dari dasbor resmi payment gateway disimpan di penyimpanan privat terverifikasi."
    );
    if (!proposals || !proposals.length)
    {
      section.append(banner(
        "Belum ada lampiran bukti manual",
        "Jalur bukti manual hanya digunakan apabila API gateway tidak tersedia saat pemeriksaan."
      ));
    }
    else
    {
      const list = node("ul", "support-timeline");
      proposals.forEach((proposal) =>
      {
        const row = node("li", "review-attachment");
        const header = node("div", "support-inline");
        header.append(
          node("strong", "", `${proposal.approvalCode} · ${money(proposal.amount)}`),
          badge(
            PROPOSAL_STATUS_LABELS[proposal.status] || proposal.status,
            proposal.status === "approved" ? "success" : proposal.status === "pending" ? "warning" : "info"
          )
        );
        row.append(
          header,
          node("p", "", proposal.reason),
          node("small", "support-meta", `Pengaju: ${proposal.makerName} · ${formatDate(proposal.createdAt)}`)
        );
        if (proposal.checkerName)
        {
          row.append(node("small", "support-meta", `Keputusan oleh ${proposal.checkerName}: ${proposal.decisionReason || "-"} (${formatDate(proposal.decidedAt)})`));
        }
        const actions = node("div", "support-actions review-note");
        if (proposal.hasPhoto)
        {
          const viewPhoto = node("a", "queue-button", "Buka foto bukti");
          viewPhoto.href = apiHref(`${API_BASE}/evidence?id=${encodeURIComponent(proposal.id)}`);
          viewPhoto.target = "_blank";
          viewPhoto.rel = "noopener noreferrer";
          actions.append(viewPhoto);
        }
        actions.append(link("Buka di Persetujuan Sensitif", `../superadmin/sensitive-approvals.html?item=${encodeURIComponent(proposal.approvalId)}`));
        if (proposal.canDecide)
        {
          actions.append(
            button("Setujui bukti", () => openManualDecisionDialog(item, proposal, true), "queue-button queue-button--primary"),
            button("Tolak bukti", () => openManualDecisionDialog(item, proposal, false))
          );
        }
        row.append(actions);
        list.append(row);
      });
      section.append(list);
    }
    section.append(banner(
      "Kebijakan verifikasi bukti nyata",
      "Cocokkan referensi gateway, nomor pesanan, dan nominal pada foto bukti asli sebelum menyetujui. Pengaju tidak dapat menyetujui usulannya sendiri.",
      "warning"
    ));
    return section;
  }

  function buildActivityTab(item)
  {
    const section = panel("Aktivitas pemeriksaan", "Riwayat pemeriksaan gateway, peristiwa webhook, dan keputusan bukti manual dalam WIB.");
    const entries = item.timeline || [];
    if (!entries.length)
    {
      section.append(node("p", "support-meta", "Belum ada aktivitas pemeriksaan yang tercatat untuk transaksi ini."));
      return section;
    }
    const list = node("ol", "support-timeline");
    entries.forEach((entry) =>
    {
      const row = node("li");
      row.append(
        node("strong", "", entry.title),
        node("p", "", entry.reason),
        node("small", "support-meta", `${entry.actor} · ${formatDate(entry.at)}`)
      );
      list.append(row);
    });
    section.append(list);
    return section;
  }

  function renderDetailView(payload)
  {
    listShell = null;
    root.replaceChildren();
    const { item, gatewayAvailable, canProposeManual, manualProposal, manualProposals } = payload;

    const back = button("Kembali ke daftar", () =>
    {
      clearFeedback();
      state.item = "";
      state.tab = "overview";
      writeUrlState(true);
      loadList();
    }, "queue-text-button support-back");
    back.prepend(icon("chevron"));
    root.append(back);

    const controls = [];
    const checkBtn = button("Periksa gateway", () => openGatewayCheckDialog(item), "queue-button queue-button--primary");
    checkBtn.disabled = item.caseStatus !== "review" || !gatewayAvailable;
    const manualBtn = button("Ajukan bukti manual", () => openManualProposalDialog(item));
    manualBtn.disabled = !canProposeManual;
    controls.push(checkBtn, manualBtn);

    if (manualProposal && manualProposal.canDecide)
    {
      controls.push(
        button("Setujui bukti", () => openManualDecisionDialog(item, manualProposal, true), "queue-button queue-button--primary"),
        button("Tolak bukti", () => openManualDecisionDialog(item, manualProposal, false))
      );
    }

    root.append(
      heading(item.title, `${item.code || ("REC-" + item.id)} — ${item.orderNo}`, controls),
      identityBar()
    );

    const marks = node("div", "support-inline review-note");
    marks.append(caseStatusBadge(item.caseStatus));
    if (item.priority === "urgent" && item.caseStatus !== "resolved")
    {
      marks.append(badge("Prioritas tinggi", "warning"));
    }
    if (item.case)
    {
      marks.append(badge(item.case.replace("_", "-"), "info"));
    }
    root.append(marks);

    if (item.caseStatus === "resolved")
    {
      root.append(banner(
        "Rekonsiliasi selesai",
        `Status pembayaran saat ini ${formatStatus(item.paymentStatus || item.status)} dan status pesanan ${formatStatus(item.orderStatus)}.`,
        "success"
      ));
    }
    else if (item.caseStatus === "awaiting")
    {
      root.append(banner(
        manualProposal?.canDecide ? "Siap diputuskan oleh Anda" : "Menunggu SuperAdmin berbeda",
        manualProposal?.canDecide
          ? `Usulan bukti manual ${manualProposal.approvalCode} diajukan oleh ${manualProposal.makerName}. Periksa tab Bukti sebelum memutuskan.`
          : `Usulan bukti manual ${manualProposal?.approvalCode || ""} aktif dan wajib diputuskan SuperAdmin lain.`,
        "warning",
        manualProposal?.approvalId ? [link("Buka di Persetujuan Sensitif", `../superadmin/sensitive-approvals.html?item=${encodeURIComponent(manualProposal.approvalId)}`)] : []
      ));
    }
    else
    {
      const caseHint = CASE_REASONS[item.case] || "Batas waktu pembayaran telah berlalu. Periksa status transaksi ke gateway terlebih dahulu.";
      const gatewayHint = !gatewayAvailable
        ? " Gateway belum terhubung pada konfigurasi saat ini, sehingga jalur bukti manual dapat digunakan."
        : (canProposeManual
          ? " Pemeriksaan gateway terakhir gagal dijangkau; jalur bukti manual telah terbuka."
          : " Jalur manual hanya dibuka apabila API gateway tidak tersedia saat pemeriksaan.");
      root.append(banner("Ikuti jalur pemeriksaan", caseHint + gatewayHint, "info"));
    }

    const tabNav = node("nav", "product-detail-tabs report-tabs");
    tabNav.setAttribute("aria-label", "Bagian rekonsiliasi");
    TABS.forEach(([id, label]) =>
    {
      const tabBtn = button(label, () =>
      {
        state.tab = id;
        writeUrlState(false);
        renderDetailView(payload);
      }, "");
      tabBtn.dataset.tab = id;
      if (state.tab === id)
      {
        tabBtn.setAttribute("aria-current", "page");
      }
      tabNav.append(tabBtn);
    });
    root.append(tabNav);

    if (state.tab === "comparison")
    {
      root.append(buildComparisonTab(item));
    }
    else if (state.tab === "evidence")
    {
      root.append(buildEvidenceTab(item, manualProposals));
    }
    else if (state.tab === "activity")
    {
      root.append(buildActivityTab(item));
    }
    else
    {
      root.append(buildOverviewTab(item, manualProposal));
    }
  }

  async function loadDetail(id)
  {
    if (!client)
    {
      renderErrorState("Klien backend belum siap.", () => loadDetail(id));
      return;
    }
    const generation = ++requestGeneration;
    listShell = null;
    root.replaceChildren(
      heading("Memuat detail rekonsiliasi…", "Mengambil data transaksi, bukti manual, dan riwayat pemeriksaan."),
      panel("Memuat data", "Mohon tunggu sebentar.")
    );
    try
    {
      const payload = await client.request(`${API_BASE}?id=${encodeURIComponent(id)}`);
      if (generation !== requestGeneration)
      {
        return;
      }
      currentActor = payload.actor || currentActor;
      detailData = payload;
      renderDetailView(payload);
    }
    catch (error)
    {
      if (generation !== requestGeneration)
      {
        return;
      }
      if (error?.status === 403)
      {
        renderAccessDenied(error.message);
      }
      else if (error?.status === 404)
      {
        root.replaceChildren(
          heading("Kasus tidak ditemukan", "Kasus rekonsiliasi yang diminta tidak tersedia."),
          banner("Tidak ditemukan", error.message || "Kembali ke daftar untuk memilih kasus yang tersedia.", "warning", [
            button("Kembali ke daftar", () =>
            {
              state.item = "";
              state.tab = "overview";
              writeUrlState(true);
              loadList();
            }, "queue-button queue-button--primary")
          ])
        );
      }
      else
      {
        renderErrorState(error?.message || "Detail kasus belum dapat dimuat.", () => loadDetail(id));
      }
    }
  }

  window.addEventListener("popstate", () =>
  {
    Object.assign(state, readUrlState());
    clearFeedback();
    if (state.item)
    {
      loadDetail(state.item);
    }
    else
    {
      loadList();
    }
  });

  if (state.item)
  {
    loadDetail(state.item);
  }
  else
  {
    loadList();
  }
})();
