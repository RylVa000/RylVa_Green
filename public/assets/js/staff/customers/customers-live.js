"use strict";

(() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true")
  {
    return;
  }

  document.documentElement.classList.add("js");

  const root = document.getElementById("customer-view");
  const dialog = document.getElementById("customer-dialog");
  const dialogForm = document.getElementById("customer-dialog-form");
  const dialogTitle = document.getElementById("customer-dialog-title");
  const dialogBody = document.getElementById("customer-dialog-body");
  const dialogSubmit = document.getElementById("customer-dialog-submit");
  const dialogCancel = document.getElementById("customer-dialog-cancel");
  const feedbackNode = document.getElementById("customer-feedback");
  const headingActions = document.getElementById("customer-heading-actions");
  const breadcrumb = document.getElementById("customer-breadcrumb");
  const titleNode = document.getElementById("customer-title");
  const subtitleNode = document.getElementById("customer-subtitle");
  const client = window.RylvaBackend?.channel("/staff/auth/config");

  const STATUS_LABELS =
  {
    active: "Aktif",
    unverified: "Belum Terverifikasi",
    suspended: "Ditangguhkan",
    inactive: "Dinonaktifkan",
    anonymized: "Dianonimkan"
  };

  let actor = null;
  let state = readState();
  let listData = null;
  let detailData = null;
  let loading = false;
  let loadError = "";
  let loadErrorStatus = 0;
  let saving = false;
  let draftDirty = false;
  let dialogContext = null;
  let requestToken = 0;
  let searchTimer = null;
  let activeFetchController = null;
  let listShell = null;

  function node(tag, className = "", text = "")
  {
    const element = document.createElement(tag);
    if (className)
    {
      element.className = className;
    }
    if (text !== "")
    {
      element.textContent = String(text);
    }
    return element;
  }

  function icon(name)
  {
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    svg.setAttribute("class", "icon icon--small");
    svg.setAttribute("aria-hidden", "true");
    const use = document.createElementNS(svg.namespaceURI, "use");
    use.setAttribute("href", `#i-${name}`);
    svg.append(use);
    return svg;
  }

  function actionButton(label, action, primary = false, data = {})
  {
    const button = node("button", `queue-button${primary ? " queue-button--primary" : ""}`, label);
    button.type = "button";
    button.dataset.customerAction = action;
    Object.assign(button.dataset, data);
    return button;
  }

  function badge(label, tone = "neutral", iconName = "info")
  {
    const span = node("span", `queue-badge queue-badge--${tone} customer-badge`);
    span.append(icon(iconName), node("span", "", label));
    return span;
  }

  function accountBadge(status)
  {
    const styles =
    {
      active: ["success", "check"],
      unverified: ["warning", "clock"],
      suspended: ["critical", "alert"],
      inactive: ["neutral", "close"],
      anonymized: ["neutral", "info"]
    };
    const [tone, iconName] = styles[status] || ["neutral", "info"];
    return badge(STATUS_LABELS[status] || status, tone, iconName);
  }

  function notice(text, tone = "info")
  {
    const box = node("div", `product-note product-note--${tone}`);
    box.append(icon(tone === "warning" || tone === "critical" ? "alert" : "info"), node("p", "", text));
    return box;
  }

  function formatMoney(amount)
  {
    return new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", maximumFractionDigits: 0 }).format(Number(amount) || 0);
  }

  function formatDate(value, withTime = false)
  {
    if (!value)
    {
      return "Belum tersedia";
    }
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime()))
    {
      return String(value);
    }
    return new Intl.DateTimeFormat("id-ID",
    {
      day: "numeric",
      month: "short",
      year: "numeric",
      timeZone: "Asia/Jakarta",
      ...(withTime ? { hour: "2-digit", minute: "2-digit" } : {})
    }).format(parsed);
  }

  function formatPeriodDate(isoDate)
  {
    if (!isoDate)
    {
      return "";
    }
    const parsed = new Date(`${isoDate}T00:00:00+07:00`);
    if (Number.isNaN(parsed.getTime()))
    {
      return isoDate;
    }
    return new Intl.DateTimeFormat("id-ID",
    {
      day: "numeric",
      month: "short",
      year: "numeric",
      timeZone: "Asia/Jakarta"
    }).format(parsed);
  }

  function isSuperAdmin()
  {
    return actor?.role === "SUPERADMIN";
  }

  function readState()
  {
    const params = new URLSearchParams(location.search);
    const allowed = (key, options, fallback) => options.includes(params.get(key)) ? params.get(key) : fallback;
    return {
      customer: params.get("customer") || "",
      tab: allowed("tab", ["overview", "orders", "addresses", "notes", "activity"], "overview"),
      search: params.get("search") || "",
      segment: allowed("segment", ["all", "recent", "new", "attention"], "all"),
      status: allowed("status", ["all", ...Object.keys(STATUS_LABELS)], "all"),
      sort: allowed("sort", ["attention", "name", "newest", "lastOrder"], "attention"),
      page: Math.max(1, Number.parseInt(params.get("page"), 10) || 1)
    };
  }

  function currentUrl()
  {
    const params = new URLSearchParams();
    if (state.customer)
    {
      params.set("customer", state.customer);
      if (state.tab !== "overview")
      {
        params.set("tab", state.tab);
      }
    }
    if (state.search)
    {
      params.set("search", state.search);
    }
    if (state.segment !== "all")
    {
      params.set("segment", state.segment);
    }
    if (state.status !== "all")
    {
      params.set("status", state.status);
    }
    if (state.sort !== "attention")
    {
      params.set("sort", state.sort);
    }
    if (state.page > 1)
    {
      params.set("page", String(state.page));
    }
    const query = params.toString();
    return query ? `${location.pathname}?${query}` : location.pathname;
  }

  function showFeedback(message, isError = false)
  {
    feedbackNode.replaceChildren(icon(isError ? "alert" : "check"), node("span", "", message));
    feedbackNode.hidden = false;
    feedbackNode.classList.toggle("customer-feedback-error", isError);
    feedbackNode.focus();
  }

  function clearFeedback()
  {
    feedbackNode.hidden = true;
    feedbackNode.classList.remove("customer-feedback-error");
  }

  function orderLink(reference, label = "Buka pesanan")
  {
    const link = node("a", "queue-button", label);
    link.href = `../staff/orders-queue.html?order=${encodeURIComponent(reference)}`;
    return link;
  }

  function field(labelText, control, help = "")
  {
    const wrapper = node("div", "product-field");
    const caption = node("label", "", labelText);
    caption.htmlFor = control.id;
    wrapper.append(caption, control);
    if (help)
    {
      const hint = node("p", "product-help", help);
      hint.id = `${control.id}-help`;
      control.setAttribute("aria-describedby", hint.id);
      wrapper.append(hint);
    }
    return wrapper;
  }

  function selectControl(id, options, value)
  {
    const select = node("select");
    select.id = id;
    for (const [key, label] of options)
    {
      const option = node("option", "", label);
      option.value = key;
      select.append(option);
    }
    select.value = value;
    return select;
  }

  function dataTable(headings, rows, className = "")
  {
    const table = node("table", `customer-table ${className}`);
    const caption = node("caption", "sr-only", headings.join(", "));
    const head = node("thead");
    const headRow = node("tr");
    headings.forEach((heading) =>
    {
      const cell = node("th", "", heading);
      cell.scope = "col";
      headRow.append(cell);
    });
    head.append(headRow);
    const body = node("tbody");
    rows.forEach((cells) =>
    {
      const row = node("tr");
      cells.forEach((content, index) =>
      {
        const cell = node("td");
        cell.dataset.label = headings[index];
        if (typeof content === "string")
        {
          cell.textContent = content;
        }
        else
        {
          cell.append(content);
        }
        row.append(cell);
      });
      body.append(row);
    });
    table.append(caption, head, body);
    return table;
  }

  function customerIdentity(customer)
  {
    const identity = node("div", "customer-identity");
    const initials = customer.status === "anonymized"
      ? "—"
      : customer.name.trim().split(/\s+/u).slice(0, 2).map((part) => Array.from(part)[0] || "").join("").toUpperCase() || "?";
    const avatar = node("span", "profile-avatar", initials);
    avatar.setAttribute("aria-hidden", "true");
    const text = node("div");
    text.append(node("strong", "", customer.name), node("span", "secondary-text", customer.code));
    identity.append(avatar, text);
    return identity;
  }

  function emptyState(title, text, action = null, role = "")
  {
    const section = node("section", "customer-empty");
    if (role)
    {
      section.setAttribute("role", role);
    }
    section.append(icon(role === "alert" ? "alert" : "info"), node("h2", "", title), node("p", "", text));
    if (action)
    {
      section.append(action);
    }
    return section;
  }

  function dataList(entries)
  {
    const list = node("dl", "customer-data-list");
    entries.forEach(([label, value]) =>
    {
      const group = node("div");
      group.append(node("dt", "", label), node("dd", "", value));
      list.append(group);
    });
    return list;
  }

  function panel(title, description = "")
  {
    const section = node("section", "product-panel customer-panel");
    section.append(node("h2", "", title));
    if (description)
    {
      section.append(node("p", "secondary-text", description));
    }
    return section;
  }

  function appendCases(cases, target)
  {
    cases.forEach((entry) =>
    {
      const item = node("article", "customer-case");
      item.append(
        badge(entry.badgeLabel, entry.tone || "warning", "alert"),
        node("h3", "", entry.title),
        node("p", "", entry.description),
        node("p", "secondary-text", `${entry.code} — Penanggung jawab: ${entry.owner}`),
        orderLink(entry.orderReference, "Buka penanganan pesanan")
      );
      target.append(item);
    });
  }

  function revealActiveTab()
  {
    const tabs = root.querySelector(".customer-tabs");
    const activeTab = tabs?.querySelector('[aria-current="page"]');
    if (!activeTab)
    {
      return;
    }
    const tabBounds = activeTab.getBoundingClientRect();
    const navBounds = tabs.getBoundingClientRect();
    if (tabBounds.right > navBounds.right)
    {
      tabs.scrollLeft += tabBounds.right - navBounds.right;
    }
    else if (tabBounds.left < navBounds.left)
    {
      tabs.scrollLeft -= navBounds.left - tabBounds.left;
    }
  }

  function updateChrome()
  {
    const detail = Boolean(state.customer);
    const selected = detailData?.customer || null;
    titleNode.textContent = detail
      ? (loading ? "Memuat detail pelanggan…" : selected ? selected.name : "Pelanggan tidak ditemukan")
      : "Pelanggan";
    subtitleNode.textContent = detail
      ? "Periksa informasi, pesanan, dan tindak lanjut pelanggan."
      : "Temukan pelanggan dan tindak lanjuti kebutuhan pesanannya.";

    headingActions.replaceChildren();
    if (!detail && isSuperAdmin())
    {
      const exportButton = actionButton("Ekspor hasil filter", "export");
      exportButton.disabled = loading || !listData || listData.total === 0;
      headingActions.append(exportButton);
    }

    breadcrumb.replaceChildren();
    const home = node("a", "", "Ruang kerja");
    home.href = "../staff/admin-dashboard.html";
    breadcrumb.append(home, node("span", "", "/"));
    if (detail)
    {
      const backLink = node("a", "", "Pelanggan");
      const listUrl = new URL(currentUrl(), location.href);
      listUrl.searchParams.delete("customer");
      listUrl.searchParams.delete("tab");
      backLink.href = listUrl.href;
      backLink.dataset.customerAction = "back";
      breadcrumb.append(backLink, node("span", "", "/"));
    }
    const current = node("span", "", detail ? (selected ? selected.name : loading ? "Memuat…" : "Tidak ditemukan") : "Pelanggan");
    current.setAttribute("aria-current", "page");
    breadcrumb.append(current);
  }

  function ensureListShell()
  {
    if (listShell && listShell.sheet.isConnected)
    {
      return listShell;
    }
    root.replaceChildren();
    const summary = node("section", "catalog-summary customer-summary");
    summary.setAttribute("aria-label", "Ringkasan pelanggan");
    const segmentNodes = {};
    const segments =
    [
      ["all", "Semua pelanggan"],
      ["recent", "Bertransaksi 30 hari"],
      ["new", "Pelanggan baru 30 hari"],
      ["attention", "Perlu tindak lanjut"]
    ];
    segments.forEach(([segment, label]) =>
    {
      const button = actionButton("", "segment", false, { segment });
      button.className = `queue-tab${segment === "attention" ? " customer-summary-attention" : ""}`;
      const countEl = node("strong", "", "0");
      button.append(node("span", "", label), countEl);
      summary.append(button);
      segmentNodes[segment] = { button, countEl };
    });

    const periodNode = node(
      "p",
      "customer-period",
      "Tindak lanjut dihitung dari penanganan pesanan, komplain terbuka, dan catatan yang masih terbuka."
    );

    const sheet = node("section", "catalog-sheet customer-sheet");
    sheet.setAttribute("aria-label", "Daftar pelanggan");
    const toolbar = node("div", "customer-toolbar");
    const search = node("input");
    search.type = "search";
    search.id = "customer-search";
    search.placeholder = "Nama, ID, kontak, atau nomor pesanan";
    search.value = state.search;
    search.maxLength = 100;
    search.autocomplete = "off";
    toolbar.append(field("Cari pelanggan", search));

    const status = selectControl(
      "customer-status-filter",
      [["all", "Semua status akun"], ...Object.entries(STATUS_LABELS)],
      state.status
    );
    const sort = selectControl(
      "customer-sort",
      [
        ["attention", "Tindak lanjut dahulu"],
        ["name", "Nama A–Z"],
        ["newest", "Terbaru bergabung"],
        ["lastOrder", "Pesanan terbaru"]
      ],
      state.sort
    );
    toolbar.append(field("Status akun", status), field("Urutkan", sort));

    const resultsRegion = node("div", "customer-results-region");
    sheet.append(toolbar, resultsRegion);

    const footerCaption = node(
      "p",
      "customer-period",
      "Pembayaran bersih = pembayaran terverifikasi dikurangi refund berhasil. COD yang belum dibayar tidak dihitung."
    );

    root.append(summary, periodNode, sheet, footerCaption);

    search.addEventListener("input", () =>
    {
      state.search = search.value;
      state.page = 1;
      history.replaceState({}, "", currentUrl());
      clearTimeout(searchTimer);
      if (activeFetchController)
      {
        activeFetchController.abort();
        activeFetchController = null;
      }
      searchTimer = setTimeout(() => fetchCurrent(), 350);
    });
    search.addEventListener("keydown", (event) =>
    {
      if (event.key === "Enter")
      {
        event.preventDefault();
        clearTimeout(searchTimer);
        state.search = search.value;
        state.page = 1;
        history.replaceState({}, "", currentUrl());
        fetchCurrent();
      }
    });
    status.addEventListener("change", () =>
    {
      if (status.value !== state.status)
      {
        navigate({ status: status.value, page: 1 });
      }
    });
    sort.addEventListener("change", () =>
    {
      if (sort.value !== state.sort)
      {
        navigate({ sort: sort.value, page: 1 });
      }
    });

    listShell = { summary, segmentNodes, periodNode, sheet, search, status, sort, resultsRegion };
    return listShell;
  }

  function renderList()
  {
    const shell = ensureListShell();
    const data = listData;
    const summaryData = data?.summary || { all: 0, recent: 0, new: 0, attention: 0 };

    for (const [segment, refs] of Object.entries(shell.segmentNodes))
    {
      refs.button.setAttribute("aria-pressed", String(state.segment === segment));
      refs.countEl.textContent = String(summaryData[segment] ?? 0);
    }

    shell.periodNode.textContent = data?.period
      ? `30 hari: ${formatPeriodDate(data.period.start)}–${formatPeriodDate(data.period.end)}. `
        + "Tindak lanjut dihitung dari penanganan pesanan, komplain terbuka, dan catatan yang masih terbuka."
      : "Tindak lanjut dihitung dari penanganan pesanan, komplain terbuka, dan catatan yang masih terbuka.";

    if (document.activeElement !== shell.search && shell.search.value !== state.search)
    {
      shell.search.value = state.search;
    }
    if (shell.status.value !== state.status)
    {
      shell.status.value = state.status;
      shell.status.dispatchEvent(new Event("change"));
    }
    if (shell.sort.value !== state.sort)
    {
      shell.sort.value = state.sort;
      shell.sort.dispatchEvent(new Event("change"));
    }

    const meta = node("div", "customer-list-meta");
    const countLabel = loading
      ? (data ? "Mencari pelanggan…" : "Memuat daftar pelanggan…")
      : `${data?.total ?? 0} pelanggan ditemukan`;
    const countNode = node("p", "", countLabel);
    countNode.setAttribute("role", "status");
    const metaActions = node("div", "customer-inline");
    const clear = actionButton("Hapus filter", "clear");
    clear.className = "queue-text-button";
    clear.hidden = !state.search && state.status === "all" && state.segment === "all";
    const reload = actionButton("Muat ulang", "reload");
    reload.className = "queue-text-button";
    reload.disabled = loading;
    metaActions.append(clear, reload);
    meta.append(countNode, metaActions);

    let bodyNode;
    if (loadError)
    {
      bodyNode = emptyState(
        "Data pelanggan gagal dimuat",
        loadError,
        actionButton("Coba lagi", "reload"),
        "alert"
      );
    }
    else if (loading && !data)
    {
      bodyNode = emptyState(
        "Memuat pelanggan…",
        "Mengambil daftar pelanggan dan ringkasan operasional dari server.",
        null,
        "status"
      );
    }
    else if (!data || !data.items.length)
    {
      const hasAny = (data?.summary?.all ?? 0) > 0;
      bodyNode = emptyState(
        hasAny ? "Pelanggan tidak ditemukan" : "Belum ada pelanggan",
        hasAny ? "Coba nama, kontak, atau nomor pesanan lain, atau hapus filter." : "Pelanggan akan tercatat setelah melakukan registrasi akun.",
        hasAny ? actionButton("Hapus filter", "clear") : null
      );
    }
    else
    {
      const rows = data.items.map((customer) =>
      {
        const contact = node("div", "customer-stack");
        contact.append(
          node("span", "", customer.phone || "Telepon belum tersedia"),
          node("span", "secondary-text", customer.maskedEmail || "Email tidak tersedia")
        );
        const historyCell = node("div", "customer-stack");
        historyCell.append(
          node("strong", "", `${customer.orderCount} pesanan`),
          node("span", "secondary-text", customer.lastOrderAt ? formatDate(customer.lastOrderAt) : "Belum memesan")
        );
        const condition = node("div", "customer-stack");
        condition.append(accountBadge(customer.status));
        if (customer.attentionCount > 0)
        {
          condition.append(badge(`${customer.attentionCount} tindak lanjut`, "warning", "alert"));
        }
        if (customer.deletionRequested)
        {
          condition.append(badge("Permintaan penghapusan", "warning", "info"));
        }
        const money = node("strong", "customer-money", formatMoney(customer.netPaidRupiah));
        const openButton = actionButton("Buka", "open", false, { id: String(customer.id) });
        openButton.setAttribute("aria-label", `Buka pelanggan ${customer.name}`);
        openButton.append(icon("chevron"));
        return [customerIdentity(customer), contact, historyCell, money, condition, openButton];
      });
      bodyNode = dataTable(
        ["Pelanggan", "Kontak", "Pesanan terakhir", "Pembayaran bersih", "Kondisi", "Tindakan"],
        rows,
        "customer-directory"
      );
    }

    const total = data?.total ?? 0;
    const page = data?.page ?? 1;
    const pageCount = data?.pageCount ?? 1;
    const pageSize = data?.pageSize ?? 5;
    const pagination = node("div", "customer-pagination");
    pagination.append(node(
      "p",
      "",
      total ? `Menampilkan ${(page - 1) * pageSize + 1}–${Math.min(page * pageSize, total)} dari ${total} pelanggan` : "0 pelanggan"
    ));
    const controls = node("div", "customer-pagination-controls");
    const previous = actionButton("", "page", false, { page: String(page - 1) });
    previous.className = "icon-button";
    previous.setAttribute("aria-label", "Halaman sebelumnya");
    previous.append(icon("chevron"));
    previous.disabled = loading || page <= 1;
    const next = actionButton("", "page", false, { page: String(page + 1) });
    next.className = "icon-button";
    next.setAttribute("aria-label", "Halaman berikutnya");
    next.append(icon("chevron"));
    next.disabled = loading || page >= pageCount;
    controls.append(previous, node("span", "tabular", `${page} dari ${pageCount}`), next);
    pagination.append(controls);

    shell.resultsRegion.setAttribute("aria-busy", String(loading));
    shell.resultsRegion.replaceChildren(meta, bodyNode, pagination);
  }

  function renderOverview(data)
  {
    const customer = data.customer;
    const grid = node("div", "customer-detail-grid");
    const profile = panel("Informasi pelanggan", "Data profil dan alamat dikelola oleh pelanggan.");
    const verificationLabel = customer.status === "unverified"
      ? "Belum terverifikasi"
      : customer.status === "anonymized"
        ? "Data dianonimkan"
        : "Email terverifikasi";
    const profileEntries =
    [
      ["ID pelanggan", customer.code],
      ["Nomor telepon", customer.phone || "Belum tersedia"],
      ["Email", customer.maskedEmail || "Email tidak tersedia"],
      ["Kota", customer.city || "Belum tersedia"],
      ["Bergabung", formatDate(customer.joinedAt)],
      ["Login terakhir", customer.lastLoginAt ? `${formatDate(customer.lastLoginAt, true)} WIB` : "Belum pernah masuk"],
      ["Verifikasi", verificationLabel]
    ];
    if (customer.deactivationReason)
    {
      profileEntries.push(["Alasan penonaktifan", customer.deactivationReason]);
    }
    if (customer.deletionRequested && customer.deletionRequestedAt)
    {
      profileEntries.push(["Permintaan penghapusan", `${formatDate(customer.deletionRequestedAt, true)} WIB`]);
    }
    profile.append(dataList(profileEntries));
    grid.append(profile);

    const work = panel("Yang perlu ditindaklanjuti");
    appendCases(data.cases, work);
    const openNotes = data.notes.filter((entry) => entry.followup && !entry.resolved && !entry.anonymized);
    openNotes.forEach((entry) =>
    {
      const row = node("article", "customer-case");
      row.append(
        badge("Catatan terbuka", "info", "orders"),
        node("p", "customer-note-text", entry.text),
        actionButton("Lihat catatan", "tab", false, { tab: "notes" })
      );
      work.append(row);
    });
    if (!data.cases.length && !openNotes.length)
    {
      work.append(notice("Tidak ada tindak lanjut yang masih terbuka.", "success"));
    }
    const latestOrder = data.orders[0];
    if (latestOrder)
    {
      const latest = node("div", "customer-latest");
      latest.append(
        node("h3", "", "Pesanan terakhir"),
        node("p", "", latestOrder.reference),
        node("p", "secondary-text", `${latestOrder.itemSummary} — ${formatDate(latestOrder.createdAt)}`),
        orderLink(latestOrder.reference)
      );
      work.append(latest);
    }
    grid.append(work);
    root.append(grid);
  }

  function renderOrders(data)
  {
    const section = panel("Riwayat pesanan", "Status pesanan, pembayaran, dan pengiriman ditampilkan terpisah.");
    if (!data.orders.length)
    {
      section.append(emptyState("Belum ada pesanan", "Pesanan akan muncul setelah pelanggan menyelesaikan checkout."));
    }
    else
    {
      const rows = data.orders.map((order) =>
      {
        const identity = node("div", "customer-stack");
        identity.append(
          node("strong", "", order.reference),
          node("span", "secondary-text", order.itemSummary),
          node("span", "secondary-text", formatDate(order.createdAt))
        );
        const paymentTone = order.paymentStatus === "BERHASIL"
          ? "success"
          : order.paymentStatus === "MENUNGGU"
            ? "info"
            : ["GAGAL", "SENGKETA"].includes(order.paymentStatus)
              ? "critical"
              : "warning";
        const paymentIcon = order.paymentStatus === "BERHASIL"
          ? "check"
          : ["GAGAL", "SENGKETA", "PERLU_DITINJAU"].includes(order.paymentStatus)
            ? "alert"
            : "clock";
        const paymentCell = node("div", "customer-stack");
        paymentCell.append(
          badge(order.paymentStatusLabel, paymentTone, paymentIcon),
          node("span", "secondary-text", order.methodLabel)
        );
        const orderTone = order.orderStatus === "PERLU_PENANGANAN"
          ? "warning"
          : order.orderStatus === "SELESAI"
            ? "success"
            : order.orderStatus === "DIBATALKAN"
              ? "neutral"
              : "info";
        const shippingTone = order.shippingStatus === "TERKIRIM"
          ? "success"
          : order.shippingStatus === "TERKENDALA"
            ? "warning"
            : "neutral";
        const shippingIcon = order.shippingStatus === "TERKIRIM"
          ? "check"
          : order.shippingStatus === "TERKENDALA"
            ? "alert"
            : "clock";
        return [
          identity,
          badge(order.orderStatusLabel, orderTone, "orders"),
          paymentCell,
          badge(order.shippingStatusLabel, shippingTone, shippingIcon),
          node("strong", "customer-money", formatMoney(order.totalRupiah)),
          orderLink(order.reference, "Buka")
        ];
      });
      section.append(dataTable(
        ["Pesanan", "Status pesanan", "Pembayaran", "Pengiriman", "Total", "Tindakan"],
        rows,
        "customer-orders"
      ));
    }
    root.append(section);
  }

  function renderAddresses(data)
  {
    const customer = data.customer;
    const section = panel(
      "Alamat tersimpan",
      "Untuk kebutuhan operasional. Mengubah alamat akun tidak mengubah snapshot alamat pesanan lama."
    );
    if (!data.addresses.length)
    {
      section.append(emptyState(
        "Belum ada alamat tersimpan",
        customer.status === "anonymized"
          ? "Alamat pribadi telah dihapus dari profil ini."
          : "Alamat akan tersedia setelah pelanggan menambahkannya."
      ));
    }
    data.addresses.forEach((address) =>
    {
      const item = node("article", "customer-address");
      const heading = node("div", "customer-inline");
      heading.append(node("h3", "", address.label));
      if (address.primary)
      {
        heading.append(badge("Alamat utama", "success", "check"));
      }
      item.append(heading, dataList([
        ["Penerima", address.recipient],
        ["Telepon penerima", address.phone],
        ["Alamat", address.formattedAddress || "Alamat belum lengkap"],
        ["Petunjuk pengiriman", address.instructions],
        ["Pin koordinat kurir", address.hasCoordinates ? "Tersedia" : "Belum disetel"]
      ]));
      section.append(item);
    });
    root.append(section);
  }

  function renderNotes(data)
  {
    const customer = data.customer;
    const grid = node("div", "customer-detail-grid");
    const historyPanel = panel(
      "Catatan & penanganan",
      "Catatan internal membantu pergantian shift. Keputusan komplain tetap dilakukan pada pesanan terkait."
    );
    appendCases(data.cases, historyPanel);
    data.notes.forEach((entry) =>
    {
      const article = node("article", "customer-case");
      const noteLabel = entry.anonymized
        ? "Catatan dianonimkan"
        : entry.followup
          ? (entry.resolved ? "Sudah ditindaklanjuti" : "Perlu tindak lanjut")
          : "Catatan internal";
      const noteTone = entry.anonymized
        ? "neutral"
        : entry.followup && !entry.resolved
          ? "warning"
          : entry.resolved
            ? "success"
            : "neutral";
      const noteIcon = entry.resolved ? "check" : entry.followup && !entry.anonymized ? "alert" : "info";
      article.append(
        badge(noteLabel, noteTone, noteIcon),
        node("p", "customer-note-text", entry.text),
        node("p", "secondary-text", `${entry.code} — ${entry.actorName} — ${formatDate(entry.createdAt, true)} WIB`)
      );
      if (entry.followup && !entry.resolved && !entry.anonymized)
      {
        article.append(actionButton("Catat hasil tindak lanjut", "resolve", false, { note: String(entry.id) }));
      }
      if (entry.resolution)
      {
        const resolvedMeta = entry.resolvedAt
          ? ` (${entry.resolvedByName || "Staf"} — ${formatDate(entry.resolvedAt, true)} WIB)`
          : "";
        article.append(node("p", "customer-note-text", `Hasil: ${entry.resolution}${resolvedMeta}`));
      }
      historyPanel.append(article);
    });
    if (!data.notes.length && !data.cases.length)
    {
      historyPanel.append(emptyState("Belum ada catatan", "Catat informasi yang diperlukan untuk penanganan pelanggan."));
    }
    grid.append(historyPanel);

    const entryPanel = panel("Tambah catatan");
    if (customer.status === "anonymized")
    {
      entryPanel.append(notice("Profil telah dianonimkan. Penambahan catatan pribadi dinonaktifkan."));
    }
    else if (!data.notesAvailable)
    {
      entryPanel.append(notice("Penyimpanan catatan operasional menunggu pembaruan tabel database.", "warning"));
    }
    else
    {
      const form = node("form", "customer-note-form");
      form.noValidate = true;
      const text = node("textarea");
      text.id = "customer-note-text";
      text.name = "note";
      text.maxLength = 1000;
      text.rows = 6;
      const checkLabel = node("label", "product-check");
      const check = node("input");
      check.type = "checkbox";
      check.name = "followup";
      checkLabel.append(check, node("span", "", "Tandai perlu tindak lanjut"));
      const counter = node("p", "product-help", "0/1.000 karakter");
      const error = node("p", "customer-form-error");
      error.setAttribute("role", "alert");
      error.hidden = true;
      error.id = "customer-note-error";
      form.append(
        field("Catatan operasional (wajib)", text, "5–1.000 karakter. Hindari data pribadi yang tidak diperlukan."),
        counter,
        checkLabel,
        error
      );
      text.setAttribute("aria-describedby", `${text.id}-help ${error.id}`);
      const submit = node("button", "queue-button queue-button--primary", "Simpan catatan");
      submit.type = "submit";
      form.append(submit);

      text.addEventListener("input", () =>
      {
        draftDirty = Boolean(text.value.trim());
        counter.textContent = `${text.value.length}/1.000 karakter`;
        text.removeAttribute("aria-invalid");
        error.hidden = true;
      });
      check.addEventListener("change", () =>
      {
        if (text.value.trim())
        {
          draftDirty = true;
        }
      });
      form.addEventListener("submit", async (event) =>
      {
        event.preventDefault();
        if (saving)
        {
          return;
        }
        const value = text.value.trim();
        if (value.length < 5 || value.length > 1000)
        {
          error.textContent = "Tulis catatan antara 5 dan 1.000 karakter.";
          error.hidden = false;
          text.setAttribute("aria-invalid", "true");
          text.focus();
          return;
        }
        const result = await commit(form, async () =>
        {
          return sendWrite("/api/staff/customers/note",
          {
            accountId: customer.id,
            note: value,
            followup: check.checked
          });
        });
        if (result)
        {
          draftDirty = false;
          detailData = result.detail;
          render();
          showFeedback("Catatan operasional berhasil disimpan.");
        }
      });
      entryPanel.append(form);
    }
    grid.append(entryPanel);
    root.append(grid);
  }

  function renderActivity(data)
  {
    const section = panel(
      "Aktivitas pelanggan",
      isSuperAdmin()
        ? "Riwayat audit operasional semua akun staf untuk pelanggan ini."
        : "Menampilkan aktivitas milik akun Anda untuk pelanggan ini. Audit penuh khusus SuperAdmin."
    );
    if (!data.activities.length)
    {
      section.append(emptyState(
        "Belum ada aktivitas yang dapat ditampilkan",
        "Aktivitas baru akan tercatat otomatis pada audit log setelah tindakan dilakukan."
      ));
    }
    else
    {
      const list = node("ol", "customer-activity");
      data.activities.forEach((entry) =>
      {
        const row = node("li");
        const isRejected = entry.result !== "BERHASIL";
        const titleText = isRejected ? `${entry.label} (${entry.result})` : entry.label;
        row.append(
          icon(isRejected ? "alert" : "check"),
          node("strong", "", titleText),
          node("p", "", entry.detail),
          node("span", "secondary-text", `${entry.actorName} — ${formatDate(entry.at, true)} WIB`)
        );
        list.append(row);
      });
      section.append(list);
    }
    if (isSuperAdmin())
    {
      const auditLink = node("a", "queue-text-button", "Buka Audit Log penuh");
      auditLink.href = "../superadmin/audit-log.html";
      section.append(auditLink);
    }
    root.append(section);
  }

  function renderDetail()
  {
    const backButton = actionButton("Kembali ke pelanggan", "back");
    backButton.className = "queue-text-button back-button";
    backButton.prepend(icon("chevron"));
    root.append(backButton);

    if (loadError)
    {
      const notFound = loadErrorStatus === 404;
      root.append(emptyState(
        notFound ? "Pelanggan tidak ditemukan" : "Detail pelanggan gagal dimuat",
        loadError,
        notFound ? actionButton("Kembali ke daftar", "back") : actionButton("Coba lagi", "reload"),
        notFound ? "" : "alert"
      ));
      return;
    }
    if (loading || !detailData)
    {
      root.append(emptyState(
        "Memuat detail pelanggan…",
        "Mengambil profil operasional, riwayat pesanan, alamat, catatan, dan aktivitas dari server.",
        null,
        "status"
      ));
      return;
    }

    const customer = detailData.customer;
    const hero = node("section", "customer-detail-heading");
    hero.setAttribute("aria-label", "Identitas dan kondisi pelanggan");
    hero.append(customerIdentity(customer));

    const statuses = node("div", "customer-inline");
    statuses.append(accountBadge(customer.status));
    if (customer.activeOrderCount > 0)
    {
      statuses.append(badge(`${customer.activeOrderCount} pesanan aktif`, "info", "orders"));
    }
    if (customer.attentionCount > 0)
    {
      statuses.append(badge(`${customer.attentionCount} tindak lanjut`, "warning", "alert"));
    }
    if (customer.deletionRequested)
    {
      statuses.append(badge("Permintaan penghapusan data", "warning", "info"));
    }
    hero.append(statuses);

    const actions = node("div", "customer-inline");
    if (["active", "unverified", "suspended"].includes(customer.status))
    {
      actions.append(actionButton("Nonaktifkan sementara", "deactivate", false, { id: String(customer.id) }));
    }
    if (isSuperAdmin() && ["inactive", "suspended"].includes(customer.status))
    {
      actions.append(actionButton("Aktifkan kembali", "reactivate", false, { id: String(customer.id) }));
    }
    if (isSuperAdmin() && customer.status !== "anonymized")
    {
      actions.append(actionButton("Tinjau anonimisasi", "anonymize", false, { id: String(customer.id) }));
    }
    hero.append(actions);
    root.append(hero);

    if (customer.status === "inactive")
    {
      const reasonSuffix = customer.deactivationReason ? ` Alasan: ${customer.deactivationReason}` : "";
      root.append(notice(
        `Akun dinonaktifkan sementara dan seluruh sesi pelanggan telah dicabut. Pesanan yang sudah dibuat tetap perlu ditangani. Pengaktifan kembali hanya oleh SuperAdmin.${reasonSuffix}`,
        "warning"
      ));
    }

    const tabs = node("nav", "product-detail-tabs customer-tabs");
    tabs.setAttribute("aria-label", "Bagian detail pelanggan");
    [
      ["overview", "Ringkasan"],
      ["orders", "Pesanan"],
      ["addresses", "Alamat"],
      ["notes", "Catatan & penanganan"],
      ["activity", "Aktivitas"]
    ].forEach(([tab, label]) =>
    {
      const button = actionButton(label, "tab", false, { tab });
      button.className = "";
      if (state.tab === tab)
      {
        button.setAttribute("aria-current", "page");
      }
      tabs.append(button);
    });
    root.append(tabs);
    requestAnimationFrame(revealActiveTab);

    const renderers =
    {
      overview: renderOverview,
      orders: renderOrders,
      addresses: renderAddresses,
      notes: renderNotes,
      activity: renderActivity
    };
    renderers[state.tab](detailData);
  }

  function render()
  {
    updateChrome();
    if (state.customer)
    {
      listShell = null;
      root.replaceChildren();
      renderDetail();
    }
    else
    {
      renderList();
    }
  }

  async function sendWrite(endpoint, payload)
  {
    try
    {
      return await client.request(endpoint, payload);
    }
    catch (error)
    {
      if (error.code === "CSRF_EXPIRED")
      {
        client.recover();
        await client.loadConfiguration({ force: true });
      }
      throw error;
    }
  }

  async function commit(container, operation)
  {
    if (saving)
    {
      return null;
    }
    saving = true;
    container.setAttribute("aria-busy", "true");
    container.querySelector(".customer-save-error")?.remove();
    const controls = [...container.querySelectorAll("button, input, textarea, select")];
    const disabledBefore = controls.map((control) => control.disabled);
    controls.forEach((control) => control.disabled = true);
    try
    {
      return await operation();
    }
    catch (error)
    {
      const scope = node("p", "customer-form-error customer-save-error", error.message || "Tindakan belum berhasil. Coba lagi.");
      scope.setAttribute("role", "alert");
      scope.tabIndex = -1;
      container.append(scope);
      scope.focus();
      if (error.code === "ACCOUNT_CONFLICT" || !error.status || error.status >= 500)
      {
        const recoverBtn = actionButton("Tutup dan muat ulang", "recover-dialog");
        container.append(recoverBtn);
      }
      return null;
    }
    finally
    {
      saving = false;
      container.removeAttribute("aria-busy");
      controls.forEach((control, index) => control.disabled = disabledBefore[index]);
    }
  }

  function downloadCsv(filename, csv)
  {
    const blob = new Blob([csv], { type: "text/csv;charset=utf-8" });
    const url = URL.createObjectURL(blob);
    const link = node("a");
    link.href = url;
    link.download = filename || "rylva-pelanggan.csv";
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  function openDialog(action, targetId = "")
  {
    const customer = detailData?.customer || null;
    const note = detailData?.notes?.find((entry) => String(entry.id) === String(targetId)) || null;
    const titles =
    {
      deactivate: "Nonaktifkan sementara akun?",
      reactivate: "Aktifkan kembali akun?",
      anonymize: "Tinjau anonimisasi pelanggan",
      resolve: "Catat hasil tindak lanjut",
      export: "Ekspor data pelanggan"
    };
    dialogBody.replaceChildren();
    dialogForm.querySelector(".customer-save-error")?.remove();
    dialogContext = { action, customer, note, trigger: document.activeElement };
    dialogTitle.textContent = titles[action] || "Konfirmasi tindakan";
    dialogSubmit.hidden = false;
    dialogSubmit.disabled = false;
    dialogSubmit.textContent = action === "export"
      ? "Unduh CSV"
      : action === "anonymize"
        ? "Anonimkan profil"
        : "Konfirmasi";

    const messages =
    {
      deactivate: "Pelanggan tidak dapat login dan seluruh sesi serta perangkat diingat akan dicabut segera. Pesanan aktif dan riwayat transaksi tetap dipertahankan untuk ditangani.",
      reactivate: "Akun pelanggan akan dipulihkan sesuai status verifikasi sebelumnya. Tindakan khusus SuperAdmin dan tercatat di audit log.",
      anonymize: "Profil, kontak, alamat, identitas Google, sesi, dan catatan pribadi akan dianonimkan permanen. Referensi dan nominal transaksi historis tetap disimpan sesuai kebijakan retensi.",
      resolve: "Catat hasil penanganan catatan ini. Tindakan ini tidak menyelesaikan komplain atau mengubah status pesanan.",
      export: `${listData?.total ?? 0} pelanggan sesuai filter aktif akan diekspor ke CSV dengan email tersamarkan. Tindakan dicatat pada audit log.`
    };
    dialogBody.append(node("p", "", messages[action] || ""));

    if (action === "anonymize")
    {
      const blockers = detailData?.anonymize?.blockers || [];
      if (blockers.length)
      {
        blockers.forEach((reasonText) => dialogBody.append(notice(reasonText, "warning")));
        dialogSubmit.hidden = true;
        dialog.showModal();
        dialogCancel.focus();
        return;
      }
    }

    if (action === "export" && (!listData || listData.total === 0))
    {
      dialogBody.append(notice("Tidak ada hasil filter untuk diekspor."));
      dialogSubmit.hidden = true;
      dialog.showModal();
      dialogCancel.focus();
      return;
    }

    const minReason = action === "anonymize" ? 10 : 5;
    const reason = node("textarea");
    reason.id = "customer-action-reason";
    reason.name = "reason";
    reason.rows = 3;
    reason.maxLength = 500;
    dialogBody.append(field(
      action === "resolve" ? "Hasil tindak lanjut (wajib)" : "Alasan tindakan (wajib)",
      reason,
      `${minReason}–500 karakter. Tercatat pada audit log bersama pelaku dan waktu.`
    ));

    if (["reactivate", "anonymize", "export"].includes(action))
    {
      const password = node("input");
      password.id = "customer-action-password";
      password.name = "currentPassword";
      password.type = "password";
      password.autocomplete = "current-password";
      password.maxLength = 128;
      dialogBody.append(field(
        "Kata sandi SuperAdmin Anda (wajib)",
        password,
        "Konfirmasi ulang identitas SuperAdmin sebelum menjalankan tindakan sensitif."
      ));
    }

    if (action === "anonymize")
    {
      const phrase = node("input");
      phrase.id = "customer-action-phrase";
      phrase.name = "confirmationPhrase";
      phrase.autocomplete = "off";
      phrase.maxLength = 32;
      dialogBody.append(field("Ketik ANONIMKAN untuk melanjutkan", phrase));

      const confirmLabel = node("label", "product-check");
      const confirmBox = node("input");
      confirmBox.type = "checkbox";
      confirmBox.id = "customer-action-confirmed";
      confirmBox.name = "confirmed";
      confirmLabel.append(confirmBox, node("span", "", "Saya telah memeriksa permintaan dan memahami bahwa anonimisasi tidak dapat dibatalkan."));
      dialogBody.append(confirmLabel);
    }

    dialog.showModal();
    reason.focus();
  }

  async function fetchCurrent()
  {
    const token = ++requestToken;
    if (activeFetchController)
    {
      activeFetchController.abort();
    }
    const controller = new AbortController();
    activeFetchController = controller;
    loading = true;
    loadError = "";
    loadErrorStatus = 0;
    render();
    try
    {
      if (!client)
      {
        throw new Error("Layanan akun belum dimuat. Muat ulang halaman.");
      }
      await client.loadConfiguration();
      if (token !== requestToken)
      {
        return;
      }
      if (state.customer)
      {
        const query = new URLSearchParams({ id: state.customer });
        const result = await client.request(`/api/staff/customers/detail?${query}`, null, { signal: controller.signal });
        if (token !== requestToken)
        {
          return;
        }
        detailData = result;
      }
      else
      {
        const query = new URLSearchParams(
        {
          search: state.search,
          segment: state.segment,
          status: state.status,
          sort: state.sort,
          page: String(state.page)
        });
        const result = await client.request(`/api/staff/customers?${query}`, null, { signal: controller.signal });
        if (token !== requestToken)
        {
          return;
        }
        listData = result;
        state.page = result.page;
      }
    }
    catch (error)
    {
      if (token !== requestToken || error.code === "aborted")
      {
        return;
      }
      if (error.status === 401)
      {
        window.RylvaStaffSession?.check();
        return;
      }
      loadError = error.message || "Data pelanggan belum dapat dimuat. Coba lagi.";
      loadErrorStatus = error.status || 0;
      if (state.customer)
      {
        detailData = null;
      }
      else
      {
        listData = null;
      }
    }
    finally
    {
      if (activeFetchController === controller)
      {
        activeFetchController = null;
      }
      if (token === requestToken)
      {
        loading = false;
        render();
      }
    }
  }

  function navigate(changes, replace = false)
  {
    if (draftDirty && !window.confirm("Catatan belum disimpan. Tinggalkan perubahan ini?"))
    {
      return;
    }
    clearTimeout(searchTimer);
    draftDirty = false;
    const prevCustomer = state.customer;
    const onlyTabChanged = Boolean(state.customer)
      && Object.keys(changes).length === 1
      && Object.hasOwn(changes, "tab")
      && detailData !== null;
    Object.assign(state, changes);
    history[replace ? "replaceState" : "pushState"]({}, "", currentUrl());
    clearFeedback();
    if (onlyTabChanged)
    {
      render();
      root.querySelector('.customer-tabs [aria-current="page"]')?.focus({ preventScroll: true });
      return;
    }
    if (prevCustomer !== state.customer)
    {
      detailData = null;
    }
    fetchCurrent();
    document.getElementById("main-content")?.focus({ preventScroll: true });
  }

  dialogForm.addEventListener("submit", async (event) =>
  {
    event.preventDefault();
    if (dialogSubmit.hidden || !dialogContext || saving)
    {
      return;
    }
    const { action, customer, note } = dialogContext;
    dialogForm.querySelector(".customer-save-error")?.remove();
    const reason = document.getElementById("customer-action-reason");
    const password = document.getElementById("customer-action-password");
    const phrase = document.getElementById("customer-action-phrase");
    const confirmed = document.getElementById("customer-action-confirmed");
    const minReason = action === "anonymize" ? 10 : 5;

    let invalid = null;
    let errorMessage = "";
    if (!reason || reason.value.trim().length < minReason || reason.value.trim().length > 500)
    {
      invalid = reason;
      errorMessage = `Tulis alasan atau hasil antara ${minReason} dan 500 karakter.`;
    }
    else if (password && password.value.length === 0)
    {
      invalid = password;
      errorMessage = "Masukkan kata sandi SuperAdmin Anda untuk melanjutkan.";
    }
    else if (phrase && phrase.value.trim() !== "ANONIMKAN")
    {
      invalid = phrase;
      errorMessage = "Ketik ANONIMKAN persis untuk mengonfirmasi.";
    }
    else if (confirmed && !confirmed.checked)
    {
      invalid = confirmed;
      errorMessage = "Centang pernyataan konfirmasi sebelum melanjutkan anonimisasi.";
    }

    if (invalid)
    {
      const errorNode = node("p", "customer-form-error customer-save-error", errorMessage);
      errorNode.id = "customer-dialog-error";
      errorNode.setAttribute("role", "alert");
      dialogForm.append(errorNode);
      invalid.setAttribute("aria-invalid", "true");
      invalid.setAttribute("aria-describedby", errorNode.id);
      invalid.focus();
      return;
    }

    const reasonText = reason.value.trim();
    const passwordValue = password ? password.value : "";
    let result = null;
    try
    {
      result = await commit(dialogForm, async () =>
      {
        if (action === "deactivate")
        {
          return sendWrite("/api/staff/customers/deactivate",
          {
            accountId: customer.id,
            reason: reasonText,
            expectedVersion: customer.version
          });
        }
        if (action === "reactivate")
        {
          return sendWrite("/api/staff/customers/reactivate",
          {
            accountId: customer.id,
            reason: reasonText,
            currentPassword: passwordValue,
            expectedVersion: customer.version
          });
        }
        if (action === "anonymize")
        {
          return sendWrite("/api/staff/customers/anonymize",
          {
            accountId: customer.id,
            reason: reasonText,
            currentPassword: passwordValue,
            confirmationPhrase: phrase.value.trim(),
            confirmed: confirmed.checked,
            expectedVersion: customer.version
          });
        }
        if (action === "resolve")
        {
          return sendWrite("/api/staff/customers/note-resolve",
          {
            noteId: note.id,
            resolution: reasonText
          });
        }
        if (action === "export")
        {
          return sendWrite("/api/staff/customers/export",
          {
            search: state.search,
            segment: state.segment,
            status: state.status,
            sort: state.sort,
            reason: reasonText,
            currentPassword: passwordValue
          });
        }
        throw new Error("Tindakan tidak dikenal.");
      });
    }
    finally
    {
      if (password)
      {
        password.value = "";
      }
    }

    if (!result)
    {
      return;
    }
    dialog.close();
    if (action === "export")
    {
      downloadCsv(result.filename, result.csv);
      showFeedback(`Ekspor CSV berhasil (${result.rowCount} pelanggan) dan tercatat pada audit log.`);
      return;
    }
    if (result.detail)
    {
      detailData = result.detail;
      render();
    }
    const successMessages =
    {
      deactivate: `Akun pelanggan dinonaktifkan sementara dan ${result.sessionsRevoked ?? 0} sesi aktif dicabut.`,
      reactivate: "Akun pelanggan berhasil diaktifkan kembali dan tercatat pada audit log.",
      anonymize: "Akun pelanggan telah dianonimkan dan sesi dicabut. Riwayat transaksi tetap disimpan sesuai retensi.",
      resolve: "Hasil tindak lanjut catatan berhasil disimpan."
    };
    showFeedback(successMessages[action] || "Tindakan berhasil disimpan.");
  });

  dialogCancel.addEventListener("click", () =>
  {
    if (!saving)
    {
      dialog.close();
    }
  });
  dialog.addEventListener("cancel", (event) =>
  {
    if (saving)
    {
      event.preventDefault();
    }
  });
  dialog.addEventListener("close", () =>
  {
    if (dialogContext?.trigger?.isConnected)
    {
      dialogContext.trigger.focus();
    }
  });

  document.addEventListener("click", (event) =>
  {
    const button = event.target.closest("[data-customer-action]");
    if (!button || saving)
    {
      return;
    }
    event.preventDefault();
    const action = button.dataset.customerAction;
    if (action === "segment")
    {
      navigate({ segment: button.dataset.segment, page: 1 });
    }
    else if (action === "clear")
    {
      navigate({ segment: "all", status: "all", search: "", page: 1 });
    }
    else if (action === "page")
    {
      navigate({ page: Math.max(1, Number(button.dataset.page) || 1) });
    }
    else if (action === "open")
    {
      navigate({ customer: button.dataset.id, tab: "overview" });
    }
    else if (action === "back")
    {
      navigate({ customer: "", tab: "overview" });
    }
    else if (action === "tab")
    {
      navigate({ tab: button.dataset.tab });
    }
    else if (action === "reload")
    {
      fetchCurrent();
    }
    else if (action === "recover-dialog")
    {
      dialog.close();
      fetchCurrent();
    }
    else if (["deactivate", "reactivate", "anonymize", "resolve", "export"].includes(action))
    {
      openDialog(action, button.dataset.id || button.dataset.note || "");
    }
  });

  window.addEventListener("beforeunload", (event) =>
  {
    if (draftDirty || saving)
    {
      event.preventDefault();
      event.returnValue = "";
    }
  });
  window.addEventListener("popstate", () =>
  {
    if (draftDirty && !window.confirm("Tinggalkan catatan yang belum disimpan?"))
    {
      history.pushState({}, "", currentUrl());
      return;
    }
    draftDirty = false;
    state = readState();
    detailData = null;
    fetchCurrent();
  });

  const previewControls = document.querySelector(".product-preview-controls");
  if (previewControls)
  {
    previewControls.hidden = true;
  }
  const footerNote = document.querySelector(".queue-footer p:last-child");
  if (footerNote)
  {
    footerNote.textContent = "Data operasional pelanggan RylVa Green.";
  }

  document.fonts.ready.then(revealActiveTab);
  window.addEventListener("resize", revealActiveTab);

  (async () =>
  {
    actor = await window.RylvaStaffSession?.ready;
    if (!actor)
    {
      return;
    }
    await fetchCurrent();
  })();
})();
