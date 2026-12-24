"use strict";

(() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true"
    || document.body.dataset.staffPage !== "approvals")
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
  const API_BASE = "/api/superadmin/sensitive-approvals";
  const TABS = [
    ["overview", "Ringkasan"],
    ["impact", "Dampak"],
    ["evidence", "Bukti"],
    ["activity", "Aktivitas"]
  ];
  const FILTER_OPTIONS = [
    ["all", "Semua status"],
    ["pending", "Menunggu keputusan"],
    ["reviewable", "Dapat saya tinjau"],
    ["own", "Pengajuan saya"],
    ["approved", "Disetujui"],
    ["rejected", "Ditolak"],
    ["expired", "Kedaluwarsa"]
  ];
  const CATEGORY_OPTIONS = [
    ["all", "Semua jenis"],
    ["refund", "Refund"],
    ["product-stock", "Stok produk"],
    ["material-stock", "Bahan produksi"],
    ["terminal-correction", "Koreksi status akhir"],
    ["reconciliation", "Rekonsiliasi"],
    ["mfa-recovery", "Pemulihan MFA"]
  ];
  const SORT_OPTIONS = [
    ["newest", "Terbaru dahulu"],
    ["attention", "Prioritas dahulu"]
  ];

  const state = readUrlState();
  let currentActor = null;
  let listData = null;
  let detailData = null;
  let terminalData = null;
  let listShell = null;
  let listController = null;
  let searchTimer = null;
  let requestGeneration = 0;
  let activeDialogSubmit = null;

  function readUrlState()
  {
    const params = new URLSearchParams(location.search);
    const filter = FILTER_OPTIONS.some(([id]) => id === params.get("filter")) ? params.get("filter") : "all";
    const category = CATEGORY_OPTIONS.some(([id]) => id === params.get("category")) ? params.get("category") : "all";
    const sort = params.get("sort") === "attention" ? "attention" : "newest";
    const tab = TABS.some(([id]) => id === params.get("tab")) ? params.get("tab") : "overview";
    return {
      query: params.get("q") || "",
      filter,
      category,
      sort,
      page: Math.max(1, Number.parseInt(params.get("page"), 10) || 1),
      item: params.get("item") || "",
      tab,
      source: params.get("source") || ""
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
    else if (state.source)
    {
      url.searchParams.set("source", state.source);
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
      if (state.category !== "all")
      {
        url.searchParams.set("category", state.category);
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

  function link(label, relativePath, className = "queue-button")
  {
    const control = node("a", className, label);
    control.href = pageHref(relativePath);
    return control;
  }

  function badge(label, tone = "info")
  {
    const mark = node("span", `queue-badge queue-badge--${tone}`);
    mark.append(icon(tone === "success" ? "check" : tone === "warning" ? "alert" : "info"), node("span", "", label));
    return mark;
  }

  function statusBadge(status, label)
  {
    const tone = status === "approved" ? "success" : status === "pending" ? "warning" : "info";
    return badge(label, tone);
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

  function isIsoTimestamp(value)
  {
    return typeof value === "string" && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/.test(value);
  }

  function definition(rows)
  {
    const list = node("dl", "support-definition");
    rows.forEach(([label, raw]) =>
    {
      const row = document.createElement("div");
      const detail = node("dd");
      if (raw instanceof Node)
      {
        detail.append(raw);
      }
      else
      {
        const text = isIsoTimestamp(raw) ? formatDate(raw) : String(raw ?? "-");
        detail.append(document.createTextNode(text));
      }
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

  function passwordField(label, name, hint)
  {
    const control = document.createElement("input");
    control.type = "password";
    control.name = name;
    control.maxLength = 128;
    control.autocomplete = "current-password";
    const area = field(label, `approval-${name}`, control, hint, true);
    const group = node("div", "support-password");
    const toggle = button("Tampilkan", () =>
    {
      const show = control.type === "password";
      control.type = show ? "text" : "password";
      toggle.textContent = show ? "Sembunyikan" : "Tampilkan";
      toggle.setAttribute("aria-pressed", String(show));
    });
    toggle.setAttribute("aria-label", `Tampilkan ${label.toLocaleLowerCase("id-ID")}`);
    toggle.setAttribute("aria-pressed", "false");
    control.replaceWith(group);
    group.append(control, toggle);
    return area;
  }

  function checkboxField(name, labelText)
  {
    const wrapper = node("label", "review-check");
    const control = document.createElement("input");
    control.type = "checkbox";
    control.name = name;
    control.value = "yes";
    wrapper.append(control, node("span", "", labelText));
    return wrapper;
  }

  function showFeedback(text, warning = false)
  {
    feedbackBar.className = `support-banner support-banner--${warning ? "warning" : "success"}`;
    feedbackBar.textContent = text;
    feedbackBar.hidden = false;
  }

  function clearFeedback()
  {
    feedbackBar.hidden = true;
    feedbackBar.textContent = "";
  }

  function table(headers, rows)
  {
    const element = node("table", "report-table review-table");
    const head = node("thead");
    const headerRow = node("tr");
    headers.forEach((header) =>
    {
      const cell = node("th", "", header);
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

  function openDialog(config)
  {
    dialogTitle.textContent = config.title;
    dialogBody.replaceChildren();
    const form = node("form", "support-form");
    form.id = "approval-dialog-form";
    form.noValidate = true;
    const errorsBox = node("div", "support-errors");
    errorsBox.hidden = true;
    errorsBox.tabIndex = -1;
    errorsBox.setAttribute("role", "alert");
    form.append(errorsBox);
    config.build(form);
    dialogBody.append(form);

    dialogActions.replaceChildren();
    const cancel = button("Batal", () => closeDialog());
    const submit = node("button", "queue-button queue-button--primary", config.submitLabel || "Simpan");
    submit.type = "submit";
    submit.setAttribute("form", form.id);
    dialogActions.append(cancel, submit);

    activeDialogSubmit = async (event) =>
    {
      event.preventDefault();
      errorsBox.hidden = true;
      errorsBox.replaceChildren();
      const validationErrors = config.validate ? config.validate(form) : [];
      if (validationErrors.length)
      {
        showDialogErrors(errorsBox, validationErrors);
        return;
      }
      submit.disabled = true;
      cancel.disabled = true;
      const originalLabel = submit.textContent;
      submit.textContent = "Menyimpan…";
      try
      {
        await config.commit(form);
        closeDialog();
      }
      catch (error)
      {
        showDialogErrors(errorsBox, [error?.message || "Permintaan belum dapat diproses."]);
      }
      finally
      {
        submit.disabled = false;
        cancel.disabled = false;
        submit.textContent = originalLabel;
      }
    };
    form.addEventListener("submit", activeDialogSubmit);
    dialog.showModal();
    (form.querySelector("select, input:not([type='checkbox']), textarea") || submit).focus();
  }

  function showDialogErrors(container, errors)
  {
    const list = node("ul");
    errors.forEach((error) => list.append(node("li", "", error)));
    container.replaceChildren(list);
    container.hidden = false;
    container.focus();
  }

  function closeDialog()
  {
    if (dialog.open)
    {
      dialog.close();
    }
    dialogBody.replaceChildren();
    dialogActions.replaceChildren();
    activeDialogSubmit = null;
  }

  dialogClose.addEventListener("click", () => closeDialog());
  dialog.addEventListener("cancel", (event) =>
  {
    event.preventDefault();
    closeDialog();
  });

  function ensureListShell()
  {
    if (listShell && root.contains(listShell.register))
    {
      return listShell;
    }
    root.replaceChildren();
    const controls = [
      button("Ajukan koreksi status", () => navigate({ item: "", source: "select", tab: "overview" }),
        "queue-button queue-button--primary"),
      link("Buka rekonsiliasi", "../superadmin/payment-reconciliation.html")
    ];
    root.append(
      heading("Persetujuan Sensitif", "Tinjau pengajuan lintas modul dengan dampak dan kewenangan yang jelas.", controls),
      identityBar()
    );

    const stats = node("div", "support-stats review-stats");
    const statDefs = [
      ["pending", "Menunggu keputusan", "Seluruh pengajuan aktif"],
      ["reviewable", "Dapat saya tinjau", "Siap diputuskan oleh Anda"],
      ["own", "Pengajuan saya", "Perlu penyetuju berbeda"],
      ["decided", "Sudah diputuskan", "Disetujui, ditolak, atau kedaluwarsa"]
    ];
    const statNodes = {};
    statDefs.forEach(([key, label, caption]) =>
    {
      const card = node("div", "catalog-stat");
      const valueNode = node("strong", "", "0");
      statNodes[key] = valueNode;
      card.append(node("span", "", label), valueNode, node("small", "", caption));
      stats.append(card);
    });
    root.append(
      stats,
      banner(
        "Persetujuan berbeda dari pelaksanaan",
        "Pengaju tidak dapat memutuskan usulannya sendiri. Refund yang disetujui belum berarti dana telah dicairkan."
      )
    );

    const register = node("section", "support-register");
    register.setAttribute("aria-label", "Persetujuan Sensitif");
    const tools = node("div", "report-tools");

    const searchInput = document.createElement("input");
    searchInput.type = "search";
    searchInput.maxLength = 120;
    searchInput.placeholder = "Cari pengajuan, pesanan atau pengaju";
    searchInput.value = state.query;
    searchInput.addEventListener("input", () =>
    {
      state.query = searchInput.value;
      state.page = 1;
      writeUrlState(false);
      clearTimeout(searchTimer);
      searchTimer = setTimeout(() => fetchList(), 350);
    });

    const filterSelect = selectControl(FILTER_OPTIONS, state.filter, "approval-filter");
    filterSelect.addEventListener("change", () =>
    {
      state.filter = filterSelect.value;
      state.page = 1;
      writeUrlState(false);
      fetchList();
    });

    const categorySelect = selectControl(CATEGORY_OPTIONS, state.category, "approval-category");
    categorySelect.addEventListener("change", () =>
    {
      state.category = categorySelect.value;
      state.page = 1;
      writeUrlState(false);
      fetchList();
    });

    const sortSelect = selectControl(SORT_OPTIONS, state.sort, "approval-sort");
    sortSelect.addEventListener("change", () =>
    {
      state.sort = sortSelect.value;
      state.page = 1;
      writeUrlState(false);
      fetchList();
    });

    const resetButton = button("Reset filter", () =>
    {
      clearTimeout(searchTimer);
      state.query = "";
      state.filter = "all";
      state.category = "all";
      state.sort = "newest";
      state.page = 1;
      syncListControls();
      writeUrlState(false);
      fetchList();
    });
    const refreshButton = button("Muat ulang", () => fetchList());

    tools.append(
      field("Pencarian", "approval-search", searchInput),
      field("Kondisi", "approval-filter", filterSelect),
      field("Jenis", "approval-category", categorySelect),
      field("Urutan", "approval-sort", sortSelect),
      resetButton,
      refreshButton
    );

    const resultsRegion = node("div", "approval-results-region");
    register.append(tools, resultsRegion);
    root.append(register);

    listShell = {
      register,
      stats: statNodes,
      searchInput,
      filterSelect,
      categorySelect,
      sortSelect,
      resultsRegion
    };
    return listShell;
  }

  function syncListControls()
  {
    if (!listShell)
    {
      return;
    }
    if (document.activeElement !== listShell.searchInput)
    {
      listShell.searchInput.value = state.query;
    }
    listShell.filterSelect.value = state.filter;
    listShell.categorySelect.value = state.category;
    listShell.sortSelect.value = state.sort;
  }

  function renderListResults(loading = false, errorMessage = "")
  {
    const shell = ensureListShell();
    syncListControls();
    const region = shell.resultsRegion;
    region.setAttribute("aria-busy", String(loading));

    if (listData?.summary)
    {
      shell.stats.pending.textContent = String(listData.summary.pending ?? 0);
      shell.stats.reviewable.textContent = String(listData.summary.reviewable ?? 0);
      shell.stats.own.textContent = String(listData.summary.own ?? 0);
      shell.stats.decided.textContent = String(listData.summary.decided ?? 0);
    }

    if (errorMessage)
    {
      const stateBox = node("div", "report-state");
      stateBox.setAttribute("role", "alert");
      stateBox.append(
        node("h2", "", "Pengajuan belum dapat dimuat"),
        node("p", "support-meta", errorMessage),
        button("Coba lagi", () => fetchList(), "queue-button queue-button--primary")
      );
      region.replaceChildren(stateBox);
      return;
    }

    if (loading && !listData)
    {
      const skeleton = node("div", "support-skeleton");
      skeleton.setAttribute("aria-hidden", "true");
      for (let index = 0; index < 4; index += 1)
      {
        skeleton.append(node("span"));
      }
      const loadingNote = node("p", "report-note", "Memuat pengajuan sensitif…");
      loadingNote.setAttribute("role", "status");
      region.replaceChildren(loadingNote, skeleton);
      return;
    }

    const items = listData?.items || [];
    const total = listData?.total || 0;
    const currentPage = listData?.page || 1;
    const totalPages = listData?.pages || 1;
    const pageSize = listData?.pageSize || 5;

    const fragment = document.createDocumentFragment();
    if (loading)
    {
      const updating = node("p", "support-meta", "Memperbarui daftar pengajuan…");
      updating.setAttribute("role", "status");
      fragment.append(updating);
    }

    if (items.length)
    {
      const rows = items.map((item) =>
      {
        const identity = node("div");
        identity.append(node("strong", "", item.code), node("small", "", item.title));
        if (item.sourceLabel)
        {
          identity.append(node("small", "", item.sourceLabel));
        }
        const impact = node("div");
        impact.append(node("strong", "review-money", item.impactHeadline), node("small", "", item.impactCaption));
        const maker = node("div");
        maker.append(node("span", "", item.makerName));
        if (item.priority === "urgent")
        {
          maker.append(node("small", "", "Prioritas tinggi"));
        }
        const open = button("Buka detail", () => navigate({ item: item.id, tab: "overview", source: "" }));
        return [identity, impact, maker, statusBadge(item.status, item.statusLabel), open];
      });
      fragment.append(table(["Pengajuan", "Nilai / dampak", "Pengaju", "Status", "Tindakan"], rows));
    }
    else
    {
      const hasFilter = Boolean(state.query.trim() || state.filter !== "all" || state.category !== "all");
      const empty = node("div", "report-state");
      empty.append(
        node("h2", "", hasFilter ? "Tidak ada hasil yang cocok" : "Belum ada pengajuan sensitif"),
        node("p", "support-meta", hasFilter
          ? "Ubah pencarian atau reset filter untuk melihat pengajuan lainnya."
          : "Pengajuan refund, penyesuaian stok di atas P-23, rekonsiliasi manual, pemulihan MFA, atau koreksi status akhir akan tampil di sini.")
      );
      if (hasFilter)
      {
        empty.append(button("Reset filter", () =>
        {
          state.query = "";
          state.filter = "all";
          state.category = "all";
          state.sort = "newest";
          state.page = 1;
          syncListControls();
          writeUrlState(false);
          fetchList();
        }));
      }
      fragment.append(empty);
    }

    const pagination = node("div", "report-pagination");
    const start = total ? (currentPage - 1) * pageSize + 1 : 0;
    const range = node("span", "report-muted", `${start}–${Math.min(currentPage * pageSize, total)} dari ${total}`);
    range.setAttribute("role", "status");
    const navControls = node("div", "report-pagination-controls");
    const prev = button("", () =>
    {
      if (state.page > 1)
      {
        state.page -= 1;
        writeUrlState(false);
        fetchList();
      }
    }, "icon-button");
    prev.setAttribute("aria-label", "Halaman sebelumnya");
    prev.disabled = currentPage <= 1;
    prev.append(icon("chevron"));

    const next = button("", () =>
    {
      if (state.page < totalPages)
      {
        state.page += 1;
        writeUrlState(false);
        fetchList();
      }
    }, "icon-button");
    next.setAttribute("aria-label", "Halaman berikutnya");
    next.disabled = currentPage >= totalPages;
    next.append(icon("chevron"));

    navControls.append(prev, node("span", "", `${currentPage} dari ${totalPages}`), next);
    pagination.append(range, navControls);
    fragment.append(pagination);

    region.replaceChildren(fragment);
  }

  async function fetchList()
  {
    if (state.item || state.source)
    {
      return;
    }
    if (listController)
    {
      listController.abort();
    }
    listController = new AbortController();
    const signal = listController.signal;
    const gen = ++requestGeneration;
    renderListResults(true);

    const params = new URLSearchParams({
      q: state.query.trim(),
      filter: state.filter,
      category: state.category,
      sort: state.sort,
      page: String(state.page)
    });
    try
    {
      const data = await client.request(`${API_BASE}?${params.toString()}`, null, { signal });
      if (gen !== requestGeneration)
      {
        return;
      }
      listData = data;
      state.page = data.page || 1;
      if (data.actor)
      {
        currentActor = data.actor;
      }
      renderListResults(false);
    }
    catch (error)
    {
      if (error?.code === "aborted" || error?.name === "AbortError" || gen !== requestGeneration)
      {
        return;
      }
      renderListResults(false, error?.message || "Layanan persetujuan sensitif belum merespons.");
    }
  }

  function renderDetailView(loading = false, errorMessage = "")
  {
    listShell = null;
    root.replaceChildren();
    const back = button("Kembali ke daftar", () => navigate({ item: "", tab: "overview" }), "queue-text-button support-back");
    back.prepend(icon("chevron"));
    root.append(back);

    if (loading)
    {
      root.append(heading("Memuat detail pengajuan", "Mengambil rincian dan status terbaru dari server."));
      const skeleton = node("div", "support-skeleton");
      skeleton.setAttribute("aria-hidden", "true");
      for (let index = 0; index < 4; index += 1)
      {
        skeleton.append(node("span"));
      }
      root.append(skeleton);
      return;
    }

    if (errorMessage || !detailData?.item)
    {
      root.append(
        heading("Pengajuan tidak ditemukan", "Kembali ke daftar untuk memilih pengajuan yang tersedia."),
        banner("Gagal memuat rincian", errorMessage || "Pengajuan tidak ditemukan.", "warning", [
          button("Muat ulang", () => fetchDetail(state.item))
        ])
      );
      return;
    }

    const record = detailData.item;
    const approveBtn = button("Setujui", () => openDecisionDialog(record, true), "queue-button queue-button--primary");
    approveBtn.disabled = !record.canApprove;
    const rejectBtn = button("Tolak", () => openDecisionDialog(record, false));
    rejectBtn.disabled = !record.canReject;

    root.append(
      heading(record.title, `${record.code} — ${record.sourceLabel}`, [approveBtn, rejectBtn]),
      identityBar()
    );

    const marks = node("div", "support-inline review-note");
    marks.append(statusBadge(record.status, record.statusLabel));
    if (record.priority === "urgent")
    {
      marks.append(badge("Prioritas tinggi", "warning"));
    }
    root.append(marks);

    if (record.approvalBlock)
    {
      root.append(banner("Batas keputusan", record.approvalBlock, "warning"));
    }
    else
    {
      root.append(banner(
        "Prasyarat terpenuhi",
        "Periksa bukti dan dampak terlebih dahulu. Keputusan memerlukan alasan tertulis dan konfirmasi kata sandi SuperAdmin Anda.",
        "info"
      ));
    }

    const tabNav = node("nav", "product-detail-tabs report-tabs");
    tabNav.setAttribute("aria-label", "Bagian persetujuan");
    TABS.forEach(([tabId, tabLabel]) =>
    {
      const tabControl = button(tabLabel, () =>
      {
        state.tab = tabId;
        writeUrlState(false);
        renderDetailView(false);
      }, "");
      if (state.tab === tabId)
      {
        tabControl.setAttribute("aria-current", "page");
      }
      tabNav.append(tabControl);
    });
    root.append(tabNav);

    if (state.tab === "impact")
    {
      const section = panel("Dampak keputusan", "Periksa data dan prasyarat sebelum memberikan keputusan.");
      section.append(definition(record.impactRows || []), banner("Hasil saat ini", record.outcome));
      root.append(section);
    }
    else if (state.tab === "evidence")
    {
      const section = panel("Bukti dan referensi", "Cocokkan referensi dan bukti dari modul sumber sebelum memutuskan.");
      const evidence = record.evidence || [];
      if (evidence.length)
      {
        const list = node("ul", "support-timeline");
        evidence.forEach((entry) =>
        {
          const row = node("li", "review-attachment");
          row.append(node("strong", "", entry.title), node("p", "support-meta", entry.detail));
          if (entry.url)
          {
            const proofLink = node("a", "queue-button", "Buka foto bukti");
            proofLink.href = window.RylvaQueryRouting?.physicalUrl
              ? window.RylvaQueryRouting.physicalUrl(entry.url) : entry.url;
            proofLink.target = "_blank";
            proofLink.rel = "noopener noreferrer";
            row.append(proofLink);
          }
          list.append(row);
        });
        section.append(list);
      }
      else
      {
        section.append(banner("Belum ada lampiran", "Periksa modul sumber terkait untuk rincian tambahan."));
      }
      section.append(banner("Catatan verifikasi", record.evidenceNote, "info"));
      root.append(section);
    }
    else if (state.tab === "activity")
    {
      const section = panel("Aktivitas & jejak audit", "Riwayat pengajuan, keputusan, dan entri audit log yang tercatat di server.");
      const events = record.activity || [];
      if (events.length)
      {
        const list = node("ol", "support-timeline");
        events.forEach((event) =>
        {
          const row = node("li");
          row.append(
            node("strong", "", event.title),
            node("p", "", event.detail || "-"),
            node("small", "support-meta", event.actor || "Sistem"),
            node("small", "support-meta", formatDate(event.at))
          );
          list.append(row);
        });
        section.append(list);
      }
      else
      {
        section.append(node("p", "support-meta", "Belum ada catatan aktivitas tambahan."));
      }
      root.append(section);
    }
    else
    {
      const section = panel("Ringkasan pengajuan");
      section.append(definition(record.summaryRows || []));
      if (record.links?.length)
      {
        const related = node("div", "support-actions review-note");
        record.links.forEach((entry) =>
        {
          related.append(link(entry.label, entry.href, entry.primary ? "queue-button queue-button--primary" : "queue-button"));
        });
        section.append(related);
      }
      root.append(section);
    }
  }

  async function fetchDetail(id)
  {
    const gen = ++requestGeneration;
    renderDetailView(true);
    try
    {
      const result = await client.request(`${API_BASE}/detail?id=${encodeURIComponent(id)}`);
      if (gen !== requestGeneration)
      {
        return;
      }
      detailData = result;
      if (result.actor)
      {
        currentActor = result.actor;
      }
      renderDetailView(false);
    }
    catch (error)
    {
      if (gen !== requestGeneration)
      {
        return;
      }
      detailData = null;
      renderDetailView(false, error?.message || "Rincian pengajuan belum dapat dimuat.");
    }
  }

  function openDecisionDialog(record, approve)
  {
    openDialog({
      title: approve ? "Setujui pengajuan?" : "Tolak pengajuan?",
      submitLabel: approve ? "Setujui pengajuan" : "Tolak pengajuan",
      build(form)
      {
        form.append(
          node("p", "review-form-reference", `${record.code} — ${record.title}`),
          banner("Dampak keputusan", approve ? record.approveEffect : record.rejectEffect, "warning")
        );
        const reason = document.createElement("textarea");
        reason.name = "reason";
        reason.maxLength = 500;
        reason.minLength = record.minReasonLength || 5;
        form.append(
          field(
            "Alasan keputusan",
            "approval-decision-reason",
            reason,
            `${record.minReasonLength || 5}–500 karakter. Dicatat permanen pada audit log.`,
            true
          ),
          passwordField(
            "Kata sandi SuperAdmin",
            "currentPassword",
            "Masukkan kata sandi akun SuperAdmin Anda untuk konfirmasi keamanan."
          )
        );
        if (approve && record.requiresIdentityVerification)
        {
          form.append(checkboxField(
            "identityVerified",
            "Saya telah memverifikasi secara langsung identitas pemilik akun SuperAdmin pemohon pemulihan MFA."
          ));
        }
        form.append(checkboxField(
          "acknowledgement",
          "Saya memahami keputusan ini dicatat permanen pada audit log dan diterapkan langsung ke sistem."
        ));
      },
      validate(form)
      {
        const errors = [];
        const reasonValue = (form.elements.namedItem("reason")?.value || "").trim();
        const minLen = record.minReasonLength || 5;
        if (reasonValue.length < minLen || reasonValue.length > 500)
        {
          errors.push(`Alasan keputusan harus terdiri dari ${minLen}–500 karakter.`);
        }
        const passwordValue = form.elements.namedItem("currentPassword")?.value || "";
        if (!passwordValue)
        {
          errors.push("Masukkan kata sandi SuperAdmin Anda.");
        }
        if (approve && record.requiresIdentityVerification && !form.elements.namedItem("identityVerified")?.checked)
        {
          errors.push("Konfirmasikan bahwa identitas pemilik akun telah diperiksa secara langsung.");
        }
        if (!form.elements.namedItem("acknowledgement")?.checked)
        {
          errors.push("Konfirmasikan pemahaman dampak keputusan sebelum menyimpan.");
        }
        return errors;
      },
      async commit(form)
      {
        const payload = {
          id: record.id,
          approve,
          reason: (form.elements.namedItem("reason")?.value || "").trim(),
          currentPassword: form.elements.namedItem("currentPassword")?.value || "",
          version: record.version
        };
        if (approve && record.requiresIdentityVerification)
        {
          payload.identityVerified = true;
        }
        const result = await client.request(`${API_BASE}/decide`, payload);
        detailData = { ...detailData, item: result.detail };
        listData = null;
        renderDetailView(false);
        showFeedback(approve
          ? `Pengajuan ${record.code} disetujui dan dicatat pada audit log.`
          : `Pengajuan ${record.code} ditolak dan dicatat pada audit log.`);
      }
    });
  }

  function renderCorrectionView(loading = false, errorMessage = "")
  {
    listShell = null;
    root.replaceChildren();
    const back = button("Kembali ke persetujuan", () => navigate({ source: "", item: "" }), "queue-text-button support-back");
    back.prepend(icon("chevron"));
    root.append(back);

    if (loading)
    {
      root.append(heading("Koreksi status akhir", "Memuat daftar pesanan berstatus Selesai atau Dibatalkan."));
      const skeleton = node("div", "support-skeleton");
      skeleton.setAttribute("aria-hidden", "true");
      for (let index = 0; index < 4; index += 1)
      {
        skeleton.append(node("span"));
      }
      root.append(skeleton);
      return;
    }

    if (errorMessage)
    {
      root.append(
        heading("Koreksi status akhir", "Sumber pesanan belum dapat dimuat."),
        banner("Gagal memuat data", errorMessage, "warning", [
          button("Muat ulang", () => fetchTerminalOrders())
        ])
      );
      return;
    }

    const orders = terminalData?.orders || [];
    const selected = orders.find((order) => order.orderNo === state.source) || null;
    const controls = [];
    if (selected && selected.isTerminal && !selected.pendingApprovalId && selected.allowedTargets.length)
    {
      controls.push(button("Ajukan koreksi", () => openCorrectionDialog(selected), "queue-button queue-button--primary"));
    }

    root.append(
      heading("Koreksi status akhir", "Tinjau riwayat asli sebelum mengajukan catatan koreksi T-19.", controls),
      identityBar()
    );

    const selectorPanel = panel("Sumber koreksi", "Pilih pesanan berstatus Selesai atau Dibatalkan yang perlu catatan koreksi status.");
    selectorPanel.classList.add("review-source-selector");
    const options = [["select", "Pilih sumber pesanan"], ...orders.map((order) => [
      order.orderNo,
      `${order.orderNo} — ${order.customerName} (${order.statusLabel})`
    ])];
    const select = selectControl(options, selected?.orderNo || "select", "correction-source");
    select.addEventListener("change", () =>
    {
      state.source = select.value;
      writeUrlState(false);
      renderCorrectionView(false);
    });
    selectorPanel.append(field("Pesanan", "correction-source", select));
    root.append(selectorPanel);

    if (!orders.length)
    {
      root.append(banner("Belum ada pesanan terminal", "Belum ditemukan pesanan berstatus Selesai atau Dibatalkan untuk dikoreksi."));
      return;
    }

    if (!selected)
    {
      root.append(banner("Pilih sumber terlebih dahulu", "Pilih pesanan di atas untuk meninjau riwayat aslinya sebelum mengajukan koreksi."));
      return;
    }

    const original = panel("Riwayat asli", "Catatan ini tetap dipertahankan secara imutabel setelah keputusan koreksi.");
    const mark = node("div", "support-inline review-note");
    mark.append(badge(selected.statusLabel, "info"), badge(`Pembayaran: ${selected.paymentLabel}`, "info"));
    const event = selected.latestEvent;
    original.append(mark, definition([
      ["Pesanan", selected.orderNo],
      ["Pelanggan", selected.customerName],
      ["Status saat ini", selected.statusLabel],
      ["Pembayaran", selected.paymentLabel],
      ["Pengiriman", selected.shippingLabel],
      ["Versi pesanan", `v${selected.version}`],
      ["Referensi catatan asli", event ? `Riwayat #${event.id} (${event.transition})` : "Snapshot pesanan"],
      ["Isi catatan asli", event ? (event.reason || "-") : "-"],
      ["Pelaku asli", event ? event.actorName : "-"],
      ["Waktu catatan", event ? event.at : null]
    ]));
    const orderLink = link("Buka detail pesanan", `../staff/orders-queue.html?tab=all&order=${encodeURIComponent(selected.orderNo)}`);
    original.append(orderLink);
    root.append(original);

    if (selected.pendingApprovalId)
    {
      root.append(banner(
        "Ada pengajuan aktif",
        "Selesaikan pengajuan koreksi yang sudah ada sebelum membuat usulan baru.",
        "warning",
        [button("Buka pengajuan aktif", () => navigate({ item: selected.pendingApprovalId, source: "", tab: "overview" }))]
      ));
    }
    else if (!selected.allowedTargets.length)
    {
      root.append(banner(
        "Koreksi status langsung belum dapat diajukan",
        selected.correctionBlockReason
          || "Status pembayaran pesanan ini belum terverifikasi lunas sehingga tidak boleh dikoreksi langsung melalui T-19.",
        "warning",
        [link("Buka Rekonsiliasi Pembayaran", "../superadmin/payment-reconciliation.html")]
      ));
    }
    else if (selected.isRecoveryFromCorrection)
    {
      root.append(banner(
        "Pemulihan status hasil koreksi T-19",
        `Pesanan ini sebelumnya dikoreksi melalui T-19 dari status ${selected.previousStatusLabel || "akhir"}. Anda dapat mengajukan pemulihan status melalui persetujuan SuperAdmin kedua.`
      ));
    }
    else if (selected.isTerminal)
    {
      root.append(banner(
        "Persetujuan kedua diperlukan",
        "Usulan hanya menambahkan catatan koreksi T-19 dan memperbarui status pesanan. Pembayaran, pengiriman, stok, dan refund tidak dijalankan ulang."
      ));
    }
    else
    {
      root.append(banner(
        "Status pesanan bukan status akhir",
        "Koreksi T-19 hanya berlaku untuk pesanan berstatus Selesai atau Dibatalkan.",
        "warning"
      ));
    }

    const notesPanel = panel("Catatan koreksi", "Catatan koreksi T-19 yang telah disetujui dan tertaut ke riwayat asli.");
    if (!selected.corrections.length)
    {
      notesPanel.append(node("p", "support-meta", "Belum ada koreksi disetujui untuk pesanan ini. Riwayat asli tetap utuh."));
    }
    selected.corrections.forEach((correction) =>
    {
      const row = node("div", "review-correction-note");
      row.append(
        node("strong", "", `${correction.beforeLabel} menjadi ${correction.afterLabel}`),
        node("p", "", correction.reason),
        node("p", "support-meta", `Pengaju: ${correction.maker}. Penyetuju: ${correction.checker}.`),
        node("p", "support-meta", `Catatan asli: ${correction.originalEventId ? "Riwayat #" + correction.originalEventId : "Snapshot pesanan"} · Rujukan: ${correction.reference}`),
        node("p", "support-meta", formatDate(correction.at)),
        button("Buka keputusan", () => navigate({ item: correction.requestId, source: "", tab: "overview" }))
      );
      notesPanel.append(row);
    });
    root.append(notesPanel);
  }

  async function fetchTerminalOrders()
  {
    const gen = ++requestGeneration;
    renderCorrectionView(true);
    try
    {
      const query = state.source && state.source !== "select"
        ? `?source=${encodeURIComponent(state.source)}` : "";
      const result = await client.request(`${API_BASE}/terminal-orders${query}`);
      if (gen !== requestGeneration)
      {
        return;
      }
      terminalData = result;
      renderCorrectionView(false);
    }
    catch (error)
    {
      if (gen !== requestGeneration)
      {
        return;
      }
      terminalData = null;
      renderCorrectionView(false, error?.message || "Daftar pesanan terminal belum dapat dimuat.");
    }
  }

  function openCorrectionDialog(order)
  {
    openDialog({
      title: "Ajukan koreksi status akhir",
      submitLabel: "Ajukan koreksi",
      build(form)
      {
        form.append(
          banner(
            "Catatan asli tidak ditimpa",
            "Diperlukan persetujuan SuperAdmin berbeda (D-18). Usulan tidak mengubah status pembayaran, stok, atau pengiriman.",
            "warning"
          ),
          node("p", "review-form-reference", `${order.orderNo} — status asal: ${order.statusLabel}`)
        );
        const choices = [["", "Pilih status yang benar"], ...order.allowedTargets.map((item) => [item.value, item.label])];
        const targetSelect = selectControl(choices, "", "correction-target-status");
        targetSelect.name = "targetStatus";
        const referenceInput = document.createElement("input");
        referenceInput.type = "text";
        referenceInput.name = "reference";
        referenceInput.maxLength = 160;
        const reasonInput = document.createElement("textarea");
        reasonInput.name = "reason";
        reasonInput.maxLength = 500;
        form.append(
          field("Status usulan", "correction-target-status", targetSelect,
            "Hanya status yang sesuai dengan status pembayaran saat ini yang ditampilkan.", true),
          field("Rujukan pemeriksaan", "correction-reference", referenceInput,
            "5–160 karakter: nomor dokumen pemeriksaan, tiket internal, atau hasil rekonsiliasi.", true),
          field("Alasan pengajuan", "correction-reason", reasonInput,
            "10–500 karakter. Jelaskan dasar koreksi secara jelas.", true),
          passwordField("Kata sandi SuperAdmin", "currentPassword",
            "Masukkan kata sandi SuperAdmin Anda untuk mengonfirmasi pengajuan."),
          checkboxField("acknowledgement",
            "Saya memahami pengajuan ini menunggu keputusan SuperAdmin lain dan tidak mengubah pembayaran atau stok secara otomatis.")
        );
      },
      validate(form)
      {
        const errors = [];
        if (!(form.elements.namedItem("targetStatus")?.value || ""))
        {
          errors.push("Pilih status usulan koreksi.");
        }
        const reference = (form.elements.namedItem("reference")?.value || "").trim();
        if (reference.length < 5 || reference.length > 160)
        {
          errors.push("Rujukan pemeriksaan harus terdiri dari 5–160 karakter.");
        }
        const reason = (form.elements.namedItem("reason")?.value || "").trim();
        if (reason.length < 10 || reason.length > 500)
        {
          errors.push("Alasan pengajuan harus terdiri dari 10–500 karakter.");
        }
        if (!(form.elements.namedItem("currentPassword")?.value || ""))
        {
          errors.push("Masukkan kata sandi SuperAdmin Anda.");
        }
        if (!form.elements.namedItem("acknowledgement")?.checked)
        {
          errors.push("Konfirmasikan pemahaman prosedur koreksi T-19 sebelum mengajukan.");
        }
        return errors;
      },
      async commit(form)
      {
        const result = await client.request(`${API_BASE}/propose-correction`, {
          orderNo: order.orderNo,
          orderVersion: order.version,
          targetStatus: form.elements.namedItem("targetStatus").value,
          reference: form.elements.namedItem("reference").value.trim(),
          reason: form.elements.namedItem("reason").value.trim(),
          currentPassword: form.elements.namedItem("currentPassword").value
        });
        listData = null;
        terminalData = null;
        detailData = { actor: currentActor, item: result.detail };
        state.item = result.id;
        state.source = "";
        state.tab = "overview";
        writeUrlState(true);
        renderDetailView(false);
        showFeedback(`Pengajuan koreksi ${result.code} berhasil dibuat dan menunggu keputusan SuperAdmin lain.`);
      }
    });
  }

  function navigate(next, push = true)
  {
    Object.assign(state, next);
    clearFeedback();
    writeUrlState(push);
    loadCurrentView();
    window.scrollTo(0, 0);
  }

  function loadCurrentView()
  {
    if (state.item)
    {
      fetchDetail(state.item);
    }
    else if (state.source)
    {
      fetchTerminalOrders();
    }
    else
    {
      fetchList();
    }
  }

  window.addEventListener("popstate", () =>
  {
    if (dialog.open)
    {
      closeDialog();
    }
    Object.assign(state, readUrlState());
    clearFeedback();
    loadCurrentView();
  });

  async function boot()
  {
    if (!client)
    {
      root.replaceChildren(banner("Layanan belum siap", "Muat ulang halaman untuk menghubungkan ke layanan persetujuan.", "warning"));
      return;
    }
    if (window.RylvaStaffSession?.ready)
    {
      const actor = await window.RylvaStaffSession.ready;
      if (!actor || actor.role !== "SUPERADMIN")
      {
        return;
      }
      currentActor = { id: actor.id, name: actor.name, role: actor.role };
    }
    loadCurrentView();
  }

  boot();
})();
