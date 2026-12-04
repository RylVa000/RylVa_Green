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
    sort: "attention", location: "", filtersOpen: false };
  const template = window.RylvaProductsTemplate;
  const view = window.RylvaProductsCatalogView;
  let readVersion = 0;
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
    productTask = { kind: "movement", variant: id, receipt: {
      product: { ...current, variants }, locations, submit: submitStockReceipt,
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
    if (!Number.isInteger(quantity) || quantity < 1 || quantity > 2147483647)
    {
      add("quantity", "Isi jumlah diterima dengan bilangan bulat positif.");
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
      else if (!values.expires && !variant.batches.some((item) => item.location === catalogState.location && item.id.toLowerCase() === values.batch.trim().toLowerCase()))
      {
        add("expires", "Isi tanggal kedaluwarsa untuk batch baru.");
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
    const fingerprint = JSON.stringify(body);
    if (receipt.pending && receipt.pending.fingerprint !== fingerprint)
    {
      message("Hasil pengiriman sebelumnya belum diketahui. Kembalikan isian sebelumnya dan ulangi, atau periksa Aktivitas produk.", true);
      return;
    }
    const before = catalogStock(variant).balance;
    const accepted = await confirmCatalog("Simpan mutasi stok?", [
      `${variant.sku}, ${receipt.locations[catalogState.location]}.`,
      ...(creatingLocation ? [`${receipt.locations.initial} akan dibuat sebagai lokasi stok pertama.`] : []),
      `Saldo ${before} menjadi ${before + quantity} ${variant.unit}.`,
      `Referensi: ${body.reference}. Alasan: ${body.reason}.`
    ], "Simpan mutasi");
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
    try
    {
      await client.request("/api/staff/products/stock-receipt", { ...body, idempotencyKey: receipt.pending.key });
      committed = true;
      productDirty = false;
      await load(body.productId);
    }
    catch (error)
    {
      if (committed)
      {
        productTask = null;
        message("Penerimaan tersimpan. Gunakan Coba lagi untuk membaca saldo terbaru.", true);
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
    message("Mutasi tersimpan dan saldo diperbarui.");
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
