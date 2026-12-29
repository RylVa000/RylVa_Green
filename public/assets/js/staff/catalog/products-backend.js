"use strict";

(() =>
{
  const root = document.getElementById("queue-main");
  const session = window.RylvaStaffSession;
  if (!root || !session || !window.RylvaBackend)
  {
    return;
  }
  const client = window.RylvaBackend.channel("/staff/auth/config");
  let metadata = null;
  let current = null;
  let editing = false;
  let busy = false;
  let loading = false;
  let needsReview = false;
  let page = 1;
  let query = "";
  let status = "all";
  let category = "";
  const listState = { q: "", status: "all", category: "", availability: "all", handling: "all",
    sort: "attention", location: "", filtersOpen: false, workspace: "catalog" };
  const initialWorkspace = new URLSearchParams(location.search).get("workspace");
  if (["movements", "approvals", "offers"].includes(initialWorkspace))
  {
    listState.workspace = initialWorkspace;
  }
  const initialAvailability = new URLSearchParams(location.search).get("availability");
  if (["all", "attention", "low", "empty", "available"].includes(initialAvailability))
  {
    listState.availability = initialAvailability;
  }
  const template = window.RylvaProductsTemplate;
  const view = window.RylvaProductsCatalogView;
  let readVersion = 0;
  let workspaceVersion = 0;
  let searchTimer;
  const node = (tag, text = "", className = "") =>
  {
    const element = document.createElement(tag);
    element.textContent = text;
    element.className = className;
    return element;
  };
  function button(label, action, id = "")
  {
    const control = node("button", label, "queue-button");
    control.type = "button";
    control.dataset.productLive = action;
    control.dataset.id = id;
    return control;
  }
  const heading = template.querySelector(".product-heading").cloneNode(true);
  const title = heading.querySelector("h1");
  const headingActions = heading.querySelector("#catalog-actions");
  const addButton = heading.querySelector('[data-action="new-product"]');
  addButton.dataset.productLive = "add";
  addButton.disabled = true;
  const locationControl = heading.querySelector("#stock-location");
  locationControl.replaceChildren(new Option("Semua lokasi", ""));
  locationControl.addEventListener("change", () =>
  {
    if (productTask?.receipt)
    {
      catalogState.location = locationControl.value;
      const values = productTask.values;
      if (values)
      {
        values.batch = "";
        values.expires = "";
        if (values.destination === catalogState.location)
        {
          values.destination = Object.keys(productTask.receipt.locations).find((key) => key !== catalogState.location) || "";
        }
      }
      refreshProductTask();
      return;
    }
    filterChanged("location", locationControl.value);
  });
  const feedback = node("div", "", "product-feedback");
  feedback.hidden = true;
  feedback.id = "catalog-live-feedback";
  feedback.setAttribute("role", "status");
  const content = node("div");
  content.id = "catalog-live-content";
  root.replaceChildren(heading, feedback, content);
  function message(text, error = false)
  {
    feedback.textContent = text;
    feedback.hidden = !text;
    feedback.classList.toggle("product-feedback--error", error);
    feedback.setAttribute("role", error ? "alert" : "status");
  }

  function renderBreadcrumb()
  {
    const route = (path) => window.RylvaQueryRouting?.physicalUrl(path) || path;
    const listPath = "/pages/staff/products.html";
    const trail = [
      { label: "Ruang kerja", href: route("/pages/staff/admin-dashboard.html") },
      { label: "Produk & Varian", ...(current || editing ? { href: route(listPath), changes: { id: null } } : {}) }
    ];
    if (current)
    {
      const detail = listPath + "?product=" + encodeURIComponent(current.id);
      trail.push({ label: current.name,
        ...(editing || productTask?.receipt ? { href: route(detail), changes: { id: current.id } } : {}) });
    }
    if (editing || productTask?.receipt)
    {
      trail.push({ label: title.textContent });
    }
    renderProductBreadcrumbTrail(trail, async ({ id }) =>
    {
      if (busy || (editing || productTask?.receipt) && productDirty && !confirm("Buang perubahan yang belum disimpan?"))
      {
        return;
      }
      editing = false;
      await load(id).catch(() => {});
    });
  }
  async function load(id = null)
  {
    clearTimeout(searchTimer);
    const version = ++readVersion;
    loading = true;
    content.setAttribute("aria-busy", "true");
    const values = new URLSearchParams(id ? { id } : { q: query, status, category, page,
      availability: listState.availability, handling: listState.handling, sort: listState.sort, location: listState.location });
    try
    {
      const data = await client.request("/api/staff/products?" + values);
      if (version !== readVersion)
      {
        return null;
      }
      metadata = data.metadata;
      current = data.item || null;
      editing = false;
      productTask = null;
      const url = new URL(location.href);
      id ? url.searchParams.set("product", id) : url.searchParams.delete("product");
      url.searchParams.delete("mode");
      history.replaceState(history.state, "", url);
      headingActions.hidden = Boolean(current);
      addButton.hidden = false;
      addButton.disabled = false;
      title.textContent = current ? "Detail produk" : "Produk & Varian";
      heading.querySelector("#product-page-intro").textContent = current
        ? "Periksa katalog, varian, dan persediaan sebelum melakukan perubahan."
        : template.querySelector("#product-page-intro").textContent;
      current ? renderDetail() : renderList(data);
      renderBreadcrumb();
      session.applyIdentity();
      return data;
    }
    catch (error)
    {
      if (version !== readVersion)
      {
        return null;
      }
      message(error.message, true);
      if (!editing)
      {
        content.replaceChildren(node("p", "Data produk belum dapat dimuat."), button("Coba lagi", "retry", id || ""));
      }
      throw error;
    }
    finally
    {
      if (version === readVersion)
      {
        loading = false;
        lock();
      }
    }
  }
  function filterChanged(name, value)
  {
    listState[name] = value;
    query = listState.q;
    status = listState.status;
    category = listState.category;
    page = 1;
    clearTimeout(searchTimer);
    if (name === "q")
    {
      searchTimer = setTimeout(() => load().catch(() => {}), 350);
    }
    else
    {
      load().catch(() => undefined);
    }
  }
  function renderList(data)
  {
    const searchFocused = document.activeElement?.id === "product-search";
    const searchSelection = searchFocused ? document.activeElement.selectionStart : null;
    page = data.page;
    Object.assign(listState, { q: query, status, category });
    locationControl.replaceChildren(new Option("Semua lokasi", ""),
      ...data.locations.map((location) => new Option(location.name, location.id)));
    locationControl.value = listState.location;
    const catalog = view.list({ template, data, state: listState, imageUrl,
      onFilter: filterChanged,
      onWorkspace: (workspace) =>
      {
        listState.workspace = workspace;
        const url = new URL(location.href);
        workspace === "catalog" ? url.searchParams.delete("workspace") : url.searchParams.set("workspace", workspace);
        history.replaceState(history.state, "", url);
        loadStockWorkspace(workspace);
      },
      onSummary: (summary) =>
      {
        listState.status = "active";
        if (summary === "active")
        {
          listState.availability = "all";
        }
        else
        {
          listState.availability = summary;
        }
        filterChanged("status", "active");
      }
    });
    content.replaceChildren(catalog);
    loadStockWorkspace(listState.workspace);
    if (data.alerts.length)
    {
      const alerts = node("div", "", "product-note product-note--warning");
      data.alerts.forEach((alert) => alerts.append(node("p", alert.message)));
      content.prepend(alerts);
    }
    if (searchFocused)
    {
      const search = document.getElementById("product-search");
      search.focus({ preventScroll: true });
      search.setSelectionRange(searchSelection, searchSelection);
    }
  }
  function imageUrl(key)
  {
    const logical = "/catalog/image?" + new URLSearchParams({ key });
    return window.RylvaQueryRouting?.physicalUrl(logical) || logical;
  }

  function stockDate(value)
  {
    return new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Jakarta" })
      .format(new Date(value.replace(" ", "T") + "Z")) + " WIB";
  }

  async function loadStockWorkspace(workspace, stockPage = 1)
  {
    const version = ++workspaceVersion;
    const catalog = content.querySelector("#catalog-view");
    if (!catalog)
    {
      return;
    }
    if (workspace === "offers")
    {
      const offersContainer = catalog.querySelector("#offers-view");
      if (offersContainer && window.RylvaProductsOffersWorkspace)
      {
        window.RylvaProductsOffersWorkspace.load(offersContainer, { client, imageUrl, message });
      }
      return;
    }
    const container = catalog.querySelector(workspace === "movements" ? "#movement-list" : "#approval-list");
    if (workspace !== "catalog")
    {
      container.replaceChildren(node("p", "Memuat data stok…", "product-help"));
    }
    try
    {
      const params = new URLSearchParams({ workspace: workspace === "catalog" ? "summary" : workspace,
        location: listState.location, page: stockPage });
      const data = await client.request("/api/staff/products/stock-workspace?" + params);
      if (version !== workspaceVersion || !catalog.isConnected)
      {
        return;
      }
      const count = catalog.querySelector("#approval-count");
      count.textContent = String(data.pending);
      count.hidden = data.pending === 0;
      catalog.querySelector("#approvals-view .product-section-heading p").textContent =
        `Penyesuaian di atas ${data.adjustmentLimit} unit menunggu keputusan SuperAdmin lain.`;
      if (workspace === "catalog")
      {
        return;
      }
      container.replaceChildren(node("p", `${data.total} catatan`, "product-help"));
      if (!data.items.length)
      {
        container.append(pNote(workspace === "movements" ? "Belum ada mutasi persediaan pada lokasi ini." : "Belum ada pengajuan penyesuaian stok."));
      }
      for (const item of data.items)
      {
        const article = node("article", "", workspace === "movements" ? "product-movement" : "product-request");
        const heading = node("div", "", "product-request-heading");
        const identity = node("div");
        identity.append(node("h3", item.product), node("p", `${item.sku} · ${item.location}`, "product-movement-meta"));
        const quantity = Number(item.quantity);
        heading.append(identity, view.badge(`${quantity > 0 ? "+" : ""}${quantity} ${item.unit.toLowerCase()}`, "neutral", quantity > 0 ? "plus" : "minus"));
        article.append(heading);
        if (workspace === "movements")
        {
          const types = { BARANG_MASUK: "Barang masuk", PENYESUAIAN: "Penyesuaian stok", BARANG_RUSAK_BUANG: "Rusak / buang",
            TRANSFER_MASUK: "Transfer masuk", TRANSFER_KELUAR: "Transfer keluar", PENJUALAN: "Penjualan", KOMIT_COD: "Komit COD",
            PEMBATALAN_RESTOK: "Restok pembatalan", RETUR_LAYAK: "Retur layak", KONVERSI_KE_BAHAN_PRODUKSI: "Konversi bahan" };
          article.append(node("p", `${types[item.type] || item.type} · Saldo setelah mutasi ${item.balance}`));
          if (item.batch)
          {
            article.append(node("p", `Batch ${item.batch}`, "product-movement-meta"));
          }
        }
        else
        {
          const statuses = { MENUNGGU_PERSETUJUAN_KEDUA: ["Menunggu SuperAdmin", "warning", "clock"],
            DISETUJUI_DAN_DIEKSEKUSI: ["Disetujui", "success", "check"], DITOLAK: ["Ditolak", "critical", "close"], KEDALUWARSA: ["Kedaluwarsa", "neutral", "clock"] };
          article.append(view.badge(...(statuses[item.status] || [item.status])));
          if (item.checker)
          {
            article.append(node("p", `${item.checker} · ${item.decisionReason || ""}`, "product-movement-meta"));
          }
          if (item.canDecide)
          {
            const review = button("Tinjau penyesuaian", "review-stock", item.id);
            review.addEventListener("click", () => openStockReview(item));
            article.append(review);
          }
          else if (item.status === "MENUNGGU_PERSETUJUAN_KEDUA")
          {
            article.append(node("p", "Saldo belum berubah sampai SuperAdmin lain memberi keputusan.", "product-help"));
          }
        }
        article.append(node("p", item.reason || "—"), node("p", `${item.actor || "Sistem"} · ${stockDate(item.createdAt)}`, "product-movement-meta"));
        container.append(article);
      }
      const controls = node("div", "", "work-form-footer");
      const previous = button("Sebelumnya", "workspace-page", String(data.page - 1));
      previous.disabled = data.page <= 1;
      const next = button("Berikutnya", "workspace-page", String(data.page + 1));
      next.disabled = data.page >= data.pages;
      controls.append(previous, node("span", `${data.page} dari ${data.pages}`), next);
      container.append(controls);
    }
    catch (error)
    {
      if (version === workspaceVersion && catalog.isConnected && workspace !== "catalog")
      {
        container.replaceChildren(node("p", error.message, "product-note product-note--warning"), button("Coba lagi", "workspace-page", String(stockPage)));
      }
    }
  }

  function openStockPicker()
  {
    const container = content.querySelector("#movement-list");
    const form = node("form", "", "product-form-section");
    const label = node("label", "Cari produk atau SKU");
    const search = node("input");
    search.type = "search";
    search.id = "stock-product-search";
    label.htmlFor = search.id;
    search.placeholder = "Nama produk atau SKU";
    const field = node("div", "", "product-field");
    field.append(label, search);
    const submit = node("button", "Cari", "queue-button queue-button--primary");
    submit.type = "submit";
    const results = node("div");
    const actions = node("div", "", "work-form-footer");
    actions.append(button("Kembali", "workspace-page", "1"), submit);
    form.append(node("h3", "Pilih produk untuk mutasi"), field, actions, results);
    container.replaceChildren(form);
    let requestVersion = 0;
    async function show(pageNumber = 1)
    {
      const version = ++requestVersion;
      results.replaceChildren(node("p", "Memuat produk…", "product-help"));
      try
      {
        const data = await client.request("/api/staff/products?" + new URLSearchParams({ q: search.value, page: pageNumber, sort: "name" }));
        if (!form.isConnected || version !== requestVersion)
        {
          return;
        }
        results.replaceChildren();
        for (const product of data.items)
        {
          const row = node("div", "", "product-request-heading product-movement");
          row.append(node("strong", `${product.name} · ${product.sku}`), button("Pilih", "select-stock-product", product.id));
          results.append(row);
        }
        if (!data.items.length)
        {
          results.append(pNote("Produk tidak ditemukan."));
        }
        const controls = node("div", "", "work-form-footer");
        for (const [label, target, disabled] of [["Sebelumnya", data.page - 1, data.page <= 1], ["Berikutnya", data.page + 1, data.page >= data.pages]])
        {
          const control = node("button", label, "queue-button");
          control.type = "button";
          control.disabled = disabled;
          control.addEventListener("click", () => show(target));
          controls.append(control);
        }
        results.append(controls);
      }
      catch (error)
      {
        if (form.isConnected && version === requestVersion)
        {
          results.replaceChildren(pNote(error.message, true));
        }
      }
    }
    form.addEventListener("submit", (event) =>
    {
      event.preventDefault();
      show();
    });
    show();
    search.focus();
  }

  function openStockReview(item)
  {
    const dialog = document.getElementById("product-confirm");
    const copy = document.getElementById("product-confirm-copy");
    const submit = document.getElementById("product-confirm-submit");
    document.getElementById("product-confirm-title").textContent = "Tinjau penyesuaian stok";
    const decisionLabel = node("label", "Keputusan");
    const decision = node("select");
    decision.append(new Option("Setujui dan catat mutasi", "approve"), new Option("Tolak pengajuan", "reject"));
    decisionLabel.append(decision);
    const reasonLabel = node("label", "Alasan keputusan");
    const reason = node("textarea");
    reason.required = true;
    reason.minLength = 5;
    reason.maxLength = 500;
    reasonLabel.append(reason);
    const passwordLabel = node("label", "Kata sandi SuperAdmin");
    const password = node("input");
    password.type = "password";
    password.required = true;
    password.autocomplete = "current-password";
    passwordLabel.htmlFor = "stock-review-password";
    password.id = passwordLabel.htmlFor;
    decisionLabel.htmlFor = "stock-review-decision";
    decision.id = decisionLabel.htmlFor;
    reasonLabel.htmlFor = "stock-review-reason";
    reason.id = reasonLabel.htmlFor;
    const fields = node("div", "", "product-fields");
    for (const [label, control] of [[decisionLabel, decision], [reasonLabel, reason], [passwordLabel, password]])
    {
      const field = node("div", "", "product-field product-field--wide");
      field.append(label, control);
      fields.append(field);
    }
    const errorBox = node("p", "", "product-feedback product-feedback--error");
    errorBox.hidden = true;
    copy.replaceChildren(node("p", `${item.product} · ${item.sku} · ${item.location}`), node("p", `Perubahan ${item.quantity} ${item.unit}. ${item.reason}`),
      fields, errorBox);
    submit.textContent = "Simpan keputusan";
    const form = dialog.querySelector("form");
    const cancel = form.querySelector('[value="cancel"]');
    cancel.formNoValidate = true;
    const preventCancel = (event) =>
    {
      if (submit.disabled)
      {
        event.preventDefault();
      }
    };
    dialog.addEventListener("cancel", preventCancel);
    const handle = async (event) =>
    {
      if (event.submitter !== submit)
      {
        return;
      }
      event.preventDefault();
      if (submit.disabled || !form.reportValidity())
      {
        return;
      }
      submit.disabled = true;
      cancel.disabled = true;
      try
      {
        await client.request("/api/staff/products/stock-decision", { id: item.id, approve: decision.value === "approve",
          reason: reason.value.trim(), currentPassword: password.value });
        dialog.close();
        message("Keputusan penyesuaian stok tersimpan.");
        loadStockWorkspace("approvals");
      }
      catch (error)
      {
        errorBox.hidden = false;
        errorBox.textContent = error.message;
      }
      finally
      {
        password.value = "";
        submit.disabled = false;
        cancel.disabled = false;
      }
    };
    form.addEventListener("submit", handle);
    dialog.addEventListener("close", () =>
    {
      form.removeEventListener("submit", handle);
      dialog.removeEventListener("cancel", preventCancel);
      copy.replaceChildren();
    }, { once: true });
    dialog.showModal();
  }
  function renderDetail()
  {
    content.replaceChildren(view.detail({ product: current, metadata, imageUrl,
      canDelete: session.account.role === "SUPERADMIN" }));
  }
  function renderEditor(data)
  {
    clearTimeout(searchTimer);
    readVersion++;
    loading = false;
    editing = true;
    needsReview = false;
    headingActions.hidden = true;
    title.textContent = data ? "Edit produk" : "Tambah produk";
    renderBreadcrumb();
    heading.querySelector("#product-page-intro").textContent = "Lengkapi informasi, varian, dan foto. Stok dicatat melalui mutasi.";
    const editor = node("div", "", "product-editor-view");
    editor.id = "product-editor-view";
    content.replaceChildren(editor);
    window.RylvaProductsLiveEditor.open({
      current: data, metadata, imageUrl, client, message, submit: submitForm,
      lock(value)
      {
        busy = value;
        lock();
      }
    });
  }

  function openStockReceipt(id)
  {
    const locations = Object.fromEntries(metadata.locations.map((location) => [String(location.id), location.name]));
    if (metadata.initialStockLocation)
    {
      locations.initial = metadata.initialStockLocation;
    }
    const variants = current.skus.map((sku) =>
    {
      const key = String(sku.variantId ?? "");
      return {
        id: key || "primary", dbId: sku.variantId, sku: sku.sku, unit: sku.unit.toLowerCase(),
        batchTracked: current.batchRequired,
        stockByLocation: current.stockByLocation.filter((row) => String(row.sku ?? "") === key),
        batches: current.stockBatches.filter((row) => String(row.sku ?? "") === key)
          .map((row) => ({ ...row, location: String(row.location), expires: row.expires || "" }))
      };
    });
    const firstLocation = Object.keys(locations)[0];
    if (!firstLocation || !variants.some((variant) => variant.id === id))
    {
      message("Lokasi stok atau SKU tidak tersedia. Muat ulang detail produk.", true);
      return;
    }
    clearTimeout(searchTimer);
    readVersion++;
    catalogState.location = locations[listState.location] ? listState.location : firstLocation;
    productDirty = false;
    productDraft = null;
    const types = [["receipt", "Barang masuk"]];
    if (!locations.initial)
    {
      types.push(["adjustment", "Penyesuaian stok"], ["damage", "Rusak / buang"]);
      if (Object.keys(locations).length > 1)
      {
        types.push(["transfer", "Transfer lokasi"]);
      }
    }
    productTask = { kind: "movement", variant: id, receipt: {
      product: { ...current, variants }, locations, submit: submitStockReceipt,
      adjustmentLimit: Number(metadata.stockAdjustmentLimit),
      types,
      variants: variants.map((sku) => [sku.id, `${sku.sku}, ${current.name}, ${sku.unit}`])
    } };
    headingActions.hidden = false;
    addButton.hidden = true;
    locationControl.replaceChildren(...Object.entries(locations).map(([id, name]) => new Option(name, id)));
    locationControl.value = catalogState.location;
    title.textContent = "Catat mutasi stok";
    heading.querySelector("#product-page-intro").textContent = "Periksa rincian dan alasan sebelum menyimpan.";
    message("");
    renderBreadcrumb();
    const task = node("div");
    task.id = "product-task-view";
    content.replaceChildren(task);
    renderProductTask();
    window.scrollTo({ top: 0, behavior: "instant" });
  }

  async function submitStockReceipt(event)
  {
    event.preventDefault();
    if (busy || !productTask?.receipt)
    {
      return;
    }
    const { values, receipt } = productTask;
    const variant = findCatalogVariant(values.variant)?.variant;
    const quantity = Number(values.quantity);
    const form = event.currentTarget;
    const errors = [];
    const add = (field, message) => errors.push({ field: "task-" + field, message });
    if (!variant)
    {
      add("variant", "Pilih SKU untuk penerimaan ini.");
    }
    const delta = movementDelta(values);
    if (!Number.isInteger(quantity) || quantity === 0 || Math.abs(quantity) > 2147483647 || (values.type !== "adjustment" && quantity < 1))
    {
      add("quantity", "Isi jumlah mutasi dengan bilangan bulat bukan nol.");
    }
    if (variant && delta < -catalogStock(variant).available)
    {
      add("quantity", "Stok bebas di lokasi tidak mencukupi.");
    }
    if (values.type === "transfer" && (!receipt.locations[values.destination] || values.destination === catalogState.location))
    {
      add("destination", "Pilih lokasi tujuan yang berbeda.");
    }
    if (!values.reference.trim() || values.reference.trim().length > 100)
    {
      add("reference", "Isi referensi dokumen maksimal 100 karakter.");
    }
    if (!values.reason.trim() || values.reason.trim().length > 380)
    {
      add("reason", "Isi alasan penerimaan maksimal 380 karakter.");
    }
    if (variant?.batchTracked)
    {
      if (!values.batch.trim() || values.batch.trim().length > 64)
      {
        add("batch", "Isi nomor batch maksimal 64 karakter.");
      }
      else if (!variant.batches.some((item) => item.location === catalogState.location && item.id.toLowerCase() === values.batch.trim().toLowerCase()))
      {
        if (delta < 0)
        {
          add("batch", "Pilih batch yang tercatat di lokasi sumber.");
        }
        else if (!values.expires)
        {
          add("expires", "Isi tanggal kedaluwarsa untuk batch baru.");
        }
      }
    }
    if (errors.length)
    {
      showProductErrors(form, errors);
      return;
    }
    const creatingLocation = catalogState.location === "initial";
    const body = { productId: current.id, variantId: variant.dbId,
      locationId: creatingLocation ? null : catalogState.location, quantity,
      reference: values.reference.trim(), reason: values.reason.trim(), batch: values.batch.trim(), expires: values.expires };
    const isReceipt = values.type === "receipt";
    const approvalRequired = values.type === "adjustment" && Math.abs(delta) > receipt.adjustmentLimit;
    if (!isReceipt)
    {
      body.type = values.type;
      if (values.type === "transfer")
      {
        body.destinationId = values.destination;
      }
    }
    const fingerprint = JSON.stringify(body);
    if (receipt.pending && receipt.pending.fingerprint !== fingerprint)
    {
      message("Hasil pengiriman sebelumnya belum diketahui. Kembalikan isian sebelumnya dan ulangi, atau periksa Aktivitas produk.", true);
      return;
    }
    const before = catalogStock(variant).balance;
    const accepted = await confirmCatalog(approvalRequired ? "Ajukan penyesuaian stok?" : "Simpan mutasi stok?", [
      `${variant.sku}, ${receipt.locations[catalogState.location]}.`,
      ...(creatingLocation ? [`${receipt.locations.initial} akan dibuat sebagai lokasi stok pertama.`] : []),
      ...(values.type === "transfer" ? [`Tujuan ${receipt.locations[values.destination]}.`] : []),
      approvalRequired ? `Permintaan ${delta} ${variant.unit}. Saldo tetap sampai disetujui.` : `Saldo ${before} menjadi ${before + delta} ${variant.unit}.`,
      `Referensi: ${body.reference}. Alasan: ${body.reason}.`
    ], approvalRequired ? "Ajukan" : "Simpan mutasi");
    if (!accepted)
    {
      return;
    }
    receipt.pending ||= { fingerprint, key: crypto.randomUUID() };
    busy = true;
    productSaving = true;
    locationControl.disabled = true;
    lock();
    let committed = false;
    let result;
    try
    {
      result = await client.request("/api/staff/products/" + (isReceipt ? "stock-receipt" : "stock-movement"), { ...body, idempotencyKey: receipt.pending.key });
      committed = true;
      productDirty = false;
      await load(body.productId);
    }
    catch (error)
    {
      if (committed)
      {
        productTask = null;
        message("Mutasi atau pengajuan tersimpan. Gunakan Coba lagi untuk membaca saldo terbaru.", true);
        return;
      }
      if (error.status >= 400 && error.status < 500)
      {
        receipt.pending = null;
      }
      const field = { LOCATION_INACTIVE: "location", BATCH_AMBIGUOUS: "batch", BATCH_REQUIRED: "batch", VARIANT_MISMATCH: "variant" }[error.code];
      if (field && field !== "location")
      {
        showProductErrors(form, [{ field: "task-" + field, message: error.message }]);
      }
      else
      {
        const summary = form.querySelector(".product-error-summary");
        summary.hidden = false;
        summary.textContent = error.message + (receipt.pending ? " Ulangi dengan isian yang sama untuk memeriksa hasilnya." : "");
        focusCatalogErrors(summary);
      }
      return;
    }
    finally
    {
      busy = false;
      productSaving = false;
      locationControl.disabled = false;
      lock();
    }
    content.querySelector('[data-detail-tab="stock"]')?.click();
    message(result.approvalId ? `Pengajuan #${result.approvalId} tercatat. Lihat tab Persetujuan stok untuk statusnya.` : "Mutasi tersimpan dan saldo diperbarui.");
  }

  function formError(error)
  {
    const box = document.getElementById("product-editor-errors");
    box.replaceChildren(node("p", error.message));
    box.hidden = false;
    if (needsReview)
    {
      box.append(button("Periksa data terbaru", "review"));
    }
    focusCatalogErrors(box);
  }

  function lock()
  {
    content.querySelectorAll("button, input, select, textarea").forEach((control) =>
    {
      if (busy)
      {
        control.dataset.catalogLock ??= control.disabled ? "disabled" : "enabled";
        control.disabled = true;
      }
      else if (control.dataset.catalogLock)
      {
        control.disabled = control.dataset.catalogLock === "disabled";
        delete control.dataset.catalogLock;
      }
      if (control.id === "save-product")
      {
        control.disabled = busy || needsReview;
      }
    });
    content.setAttribute("aria-busy", String(busy || loading));
  }
  async function submitForm(readInput)
  {
    if (busy || needsReview)
    {
      return;
    }
    busy = true;
    lock();
    let savedId = null;
    try
    {
      const input = readInput();
      let result;
      try
      {
        result = await client.request("/api/staff/products/save", input);
      }
      catch (error)
      {
        if (error.code !== "PRICE_REVIEW_REQUIRED")
        {
          throw error;
        }
        if (!await confirmCatalog("Perubahan harga lebih dari 50%", [error.message], "Simpan perubahan"))
        {
          return;
        }
        result = await client.request("/api/staff/products/save", { ...input, priceConfirmed: true });
      }
      savedId = result.id;
      editing = false;
      busy = false;
      await load(result.id);
      message("Produk tersimpan dan tercatat dalam audit." + (result.priceWarningQueued ? " Peringatan harga sudah dicatat dan email diantrekan." : ""));
    }
    catch (error)
    {
      if (savedId)
      {
        message("Produk sudah tersimpan. Detail belum dapat dimuat; gunakan Coba lagi untuk membaca hasilnya.", true);
        return;
      }
      needsReview = error.code === "PRODUCT_CONFLICT" || error.status === 403 || error.status >= 500
        || ["timeout", "service", "offline"].includes(error.code);
      formError(error);
    }
    finally
    {
      busy = false;
      lock();
    }
  }
  root.addEventListener("click", async (event) =>
  {
    const control = event.target.closest("[data-product-live], #product-editor-view [data-action], #product-task-view [data-action]");
    if (!control || busy)
    {
      return;
    }
    const action = control.dataset.productLive || control.dataset.action;
    try
    {
      if (action === "review-stock")
      {
        return;
      }
      if (action === "workspace-page")
      {
        await loadStockWorkspace(listState.workspace, Number(control.dataset.id));
        return;
      }
      if (action === "new-movement")
      {
        workspaceVersion++;
        openStockPicker();
        return;
      }
      if (action === "select-stock-product")
      {
        const data = await load(control.dataset.id);
        if (data?.item.stockPolicy === "STOK_DARI_KOMPONEN" || data?.item.type === "BUKET_KUSTOM")
        {
          message("Catat stok pada SKU komponen atau bahan produksi.", true);
          return;
        }
        if (data?.item.skus.length)
        {
          openStockReceipt(String(data.item.skus[0].variantId ?? "primary"));
        }
        return;
      }
      if (action === "review")
      {
        if (!confirm("Periksa versi terbaru? Draf dibuang hanya setelah pembacaan berhasil. Perubahan tidak dikirim ulang."))
        {
          return;
        }
        client.recover();
        const id = current?.id || null;
        const result = await client.request("/api/staff/products" + (id ? "?id=" + id : ""));
        metadata = result.metadata;
        current = result.item || null;
        renderEditor(current);
        return;
      }
      if (action === "edit" || action === "add" || action === "toggle-active")
      {
        if (editing && productDirty && !confirm("Buang perubahan yang belum disimpan?"))
        {
          return;
        }
        if (action === "add")
        {
          current = null;
        }
        renderEditor(current);
        if (action === "toggle-active")
        {
          productDraft.status = current.active ? "inactive" : "active";
          markProductDirty();
          refreshProductEditor();
        }
        return;
      }
      if (action === "cancel-editor")
      {
        if (productDirty && !confirm("Buang perubahan yang belum disimpan?"))
        {
          return;
        }
        editing = false;
        await load(current?.id || null);
        return;
      }
      if (action === "stock-receipt")
      {
        openStockReceipt(control.dataset.id || "primary");
        return;
      }
      if (action === "cancel-task")
      {
        if (!productDirty || confirm("Buang perubahan yang belum disimpan?"))
        {
          productTask = null;
          await load(current?.id || null);
          content.querySelector('[data-detail-tab="stock"]')?.click();
        }
        return;
      }
      if (action === "delete" || action === "variant-delete")
      {
        const reason = prompt("Alasan penghapusan (5â€“500 karakter). Data berreferensi akan ditolak.");
        if (!reason)
        {
          return;
        }
        busy = true;
        lock();
        const result = await client.request("/api/staff/products/" + action,
          { id: current.id, expectedVersion: current.version, reason, ...(action === "variant-delete" ? { variantId: control.dataset.id } : {}) });
        busy = false;
        await load(result.deleted ? null : result.id);
        message("Penghapusan tersimpan dan tercatat dalam audit.");
        return;
      }
      if (editing)
      {
        if (action === "reload-categories")
        {
          busy = true;
          lock();
          const result = await client.request("/api/staff/taxonomy?kind=categories");
          metadata.categories = result.categories;
          refreshProductEditor();
          const target = document.getElementById("product-category-search") || document.getElementById("product-category-reload");
          target?.focus();
          return;
        }
        if (control.dataset.action)
        {
          await productEditorAction(control);
        }
        return;
      }
      if (action === "reset")
      {
        query = "";
        status = "all";
        category = "";
        Object.assign(listState, { q: "", status: "all", category: "", availability: "all", handling: "all" });
        page = 1;
      }
      if (action === "next" || action === "previous")
      {
        page += action === "next" ? 1 : -1;
      }
      await load(action === "open" || action === "retry" ? control.dataset.id || null : null);
    }
    catch (error)
    {
      editing ? formError(error) : message(error.message, true);
    }
    finally
    {
      busy = false;
      lock();
    }
  });
  window.addEventListener("beforeunload", (event) =>
  {
    if (busy || (editing || productTask?.receipt) && productDirty)
    {
      event.preventDefault();
      event.returnValue = "";
    }
  });
  window.addEventListener("pagehide", () => catalogObjectUrls.forEach((url) => URL.revokeObjectURL(url)));
  content.append(node("p", "Memeriksa akses stafâ€¦"));
  session.ready.then(() =>
  {
    if (session.account)
    {
      load(new URL(location.href).searchParams.get("product")).catch(() => {});
    }
  });
})();
