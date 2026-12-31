"use strict";

// Populate the approved product layout. Data and mutations remain in the backend controller.
window.RylvaProductsCatalogView = (() =>
{
  const expanded = new Set();
  const money = (value) => "Rp " + new Intl.NumberFormat("id-ID").format(Number(value));
  const activityDateTime = new Intl.DateTimeFormat("id-ID",
  {
    dateStyle: "medium",
    timeStyle: "medium",
    timeZone: "Asia/Jakarta"
  });

  function formatActivityTime(utcDateTime)
  {
    // Audit dates are UTC DATETIME values without an offset.
    const instant = new Date(utcDateTime?.replace(" ", "T") + "Z");
    return Number.isNaN(instant.getTime()) ? "Waktu tidak tersedia" : activityDateTime.format(instant) + " WIB";
  }

  function formatBatchDate(ymd)
  {
    if (!ymd || !/^\d{4}-\d{2}-\d{2}$/.test(String(ymd)))
    {
      return "";
    }
    const parsed = new Date(String(ymd) + "T00:00:00Z");
    return Number.isNaN(parsed.getTime())
      ? String(ymd)
      : new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeZone: "UTC" }).format(parsed);
  }

  function batchDaysUntil(ymd)
  {
    if (!ymd || !/^\d{4}-\d{2}-\d{2}$/.test(String(ymd)))
    {
      return null;
    }
    const now = new Date();
    const todayUtc = Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate());
    const targetUtc = Date.parse(String(ymd) + "T00:00:00Z");
    return Number.isNaN(targetUtc) ? null : Math.round((targetUtc - todayUtc) / 86400000);
  }

  function node(tag, className = "", text = "")
  {
    const element = document.createElement(tag);
    element.className = className;
    element.textContent = text;
    return element;
  }
  function icon(name)
  {
    const element = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
    element.setAttribute("class", "icon work-signal-icon");
    element.setAttribute("aria-hidden", "true");
    use.setAttribute("href", "#i-" + name);
    element.append(use);
    return element;
  }
  function badge(text, tone = "neutral", name = "box")
  {
    const element = node("span", "work-signal work-signal--" + tone);
    element.append(icon(name), document.createTextNode(text));
    return element;
  }
  function button(text, action, id = "", className = "queue-button")
  {
    const element = node("button", className, text);
    element.type = "button";
    element.dataset.productLive = action;
    element.dataset.id = id;
    return element;
  }
  function cell(label, ...children)
  {
    const element = node("td");
    element.dataset.label = label;
    element.append(...children);
    return element;
  }
  function thumbnail(item, imageUrl)
  {
    if (item.image)
    {
      const image = node("img", "product-thumbnail");
      image.src = imageUrl(item.image);
      image.alt = item.name;
      image.width = 52;
      image.height = 52;
      return image;
    }
    const placeholder = node("span", "product-thumbnail-empty");
    placeholder.setAttribute("aria-label", "Foto belum tersedia");
    placeholder.append(icon("photo"));
    return placeholder;
  }
  function skuTable(item, canDelete = false, canReceive = false)
  {
    const table = node("table", "variant-table");
    const header = node("thead");
    const heading = node("tr");
    const labels = ["Varian / SKU", "Harga / satuan", "Saldo", "Direservasi", "Tersedia", "Status"];
    if (canDelete || canReceive)
    {
      labels.push("Aksi");
    }
    for (const label of labels)
    {
      const column = node("th", "", label);
      column.scope = "col";
      heading.append(column);
    }
    header.append(heading);
    const body = node("tbody");
    for (const sku of item.skus)
    {
      const row = node("tr");
      const identity = cell("Varian / SKU", node("strong", "", sku.name), node("small", "", sku.sku));
      const price = cell("Harga / satuan", node("span", "product-price", money(sku.price) + " / " + sku.unit.toLowerCase()));
      if (Number(sku.price) < Number(sku.basePrice))
      {
        price.append(node("del", "product-price-old", money(sku.basePrice)));
      }
      const availableNum = Number(sku.available ?? 0);
      const expiredQty = Number(sku.expiredBatchQty ?? 0);
      const batchRequired = Number(sku.batchRequired ?? item.batchRequired ?? 0) === 1;
      const availableCell = cell("Tersedia", node("strong", availableNum === 0 ? "product-avail-zero" : "", String(availableNum)));
      if (availableNum === 0 && expiredQty > 0)
      {
        const expLabel = formatBatchDate(sku.latestExpiredDate);
        availableCell.append(node("small", "product-batch-note product-batch-note--expired",
          `Habis — ${expiredQty} unit kedaluwarsa${expLabel ? " (" + expLabel + ")" : ""}`));
      }
      else if (expiredQty > 0)
      {
        const expLabel = formatBatchDate(sku.latestExpiredDate);
        availableCell.append(node("small", "product-batch-note product-batch-note--expired",
          `${expiredQty} unit kedaluwarsa${expLabel ? " (" + expLabel + ")" : ""}`));
      }
      else if (batchRequired && availableNum === 0 && Number(sku.balance ?? 0) > 0)
      {
        availableCell.append(node("small", "product-batch-note product-batch-note--expired", "Habis — belum ada batch aktif layak jual"));
      }
      if (sku.nextExpiryDate)
      {
        const days = batchDaysUntil(sku.nextExpiryDate);
        const soon = days !== null && days <= 7;
        availableCell.append(node("small", "product-batch-note" + (soon ? " product-batch-note--soon" : ""),
          `Exp. terdekat: ${formatBatchDate(sku.nextExpiryDate)}${soon && days >= 0 ? " (" + (days === 0 ? "hari ini" : days + " hr lagi") + ")" : ""}`));
      }
      row.append(identity, price, cell("Saldo", String(sku.balance)), cell("Direservasi", String(sku.reserved)),
        availableCell, cell("Status", badge(Number(sku.active) ? "Aktif" : "Nonaktif",
          Number(sku.active) ? "success" : "neutral", Number(sku.active) ? "check" : "close")));
      if (canDelete || canReceive)
      {
        const actions = node("div", "product-inline-actions");
        if (canReceive)
        {
          actions.append(button("Catat stok", "stock-receipt", sku.variantId ?? ""));
        }
        if (canDelete && sku.variantId)
        {
          actions.append(button("Hapus varian", "variant-delete", sku.variantId));
        }
        row.append(cell("Aksi", actions.childElementCount ? actions : "—"));
      }
      body.append(row);
    }
    table.append(header, body);
    return table;
  }
  function productRows(item, imageUrl)
  {
    const row = node("tr", "product-row");
    row.dataset.productId = item.id;
    const identity = node("div", "product-identity");
    const copy = node("div");
    const skuLabel = Number(item.hasVariants) ? item.variantCount + " varian" : "1 SKU";
    const toggle = node("button", "product-expand", item.type === "PAKET_BERKEBUN" ? skuLabel + " · Paket/Kit" : skuLabel);
    toggle.type = "button";
    toggle.prepend(icon("chevron"));
    toggle.setAttribute("aria-expanded", String(expanded.has(item.id)));
    toggle.setAttribute("aria-controls", "variants-" + item.id);
    copy.append(node("strong", "product-name-button", item.name), toggle);
    identity.append(thumbnail(item, imageUrl), copy);
    const price = node("div", "product-price", money(item.minPrice ?? item.price));
    if (item.maxPrice !== null && Number(item.maxPrice) !== Number(item.minPrice))
    {
      price.append(node("span", "product-cell-caption", "s.d. " + money(item.maxPrice)));
    }
    const availability = cell("Ketersediaan");
    const empty = Number(item.emptyCount);
    const low = Number(item.lowCount);
    const expiredEmpty = Number(item.expiredEmptyCount ?? 0);
    const expiredTotal = Number(item.expiredBatchTotal ?? 0);
    availability.append(empty ? badge(empty + " varian habis", "critical", "alert")
      : low ? badge(low + " varian menipis", "warning", "alert")
        : Number(item.activeSkus) ? badge("Tersedia") : badge("Varian nonaktif", "neutral", "close"));
    if (empty && expiredEmpty > 0)
    {
      const expText = formatBatchDate(item.latestExpiredDate);
      availability.append(node("small", "product-batch-note product-batch-note--expired",
        (expiredEmpty === empty ? "Habis karena batch kedaluwarsa" : `${expiredEmpty} varian habis karena kedaluwarsa`)
        + (expText ? ` (${expText})` : "")));
    }
    else if (expiredTotal > 0)
    {
      const expText = formatBatchDate(item.latestExpiredDate);
      availability.append(node("small", "product-batch-note product-batch-note--expired",
        `${expiredTotal} unit batch kedaluwarsa${expText ? " (" + expText + ")" : ""}`));
    }
    if (item.nearestExpiryDate)
    {
      const days = batchDaysUntil(item.nearestExpiryDate);
      const soon = days !== null && days <= 7;
      availability.append(node("small", "product-batch-note" + (soon ? " product-batch-note--soon" : ""),
        `Exp. terdekat: ${formatBatchDate(item.nearestExpiryDate)}`));
    }
    if (empty && low)
    {
      availability.append(node("small", "product-cell-caption", low + " varian juga menipis"));
    }
    const perishable = item.handling === "MUDAH_LAYU";
    const active = item.status === "AKTIF";
    const formatShortWib = (iso) =>
    {
      if (!iso)
      {
        return "";
      }
      const date = new Date(iso);
      return Number.isNaN(date.getTime()) ? "" : new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeZone: "Asia/Jakarta" }).format(date);
    };
    const statusStack = node("div", "product-catalog-status-stack");
    statusStack.append(badge(active ? "Aktif" : "Nonaktif", active ? "success" : "neutral", active ? "check" : "close"));
    if (item.scheduleStatus === "expired")
    {
      statusStack.append(badge("Periode selesai", "critical", "clock"),
        node("small", "product-cell-caption", "Tersembunyi dari katalog"));
    }
    else if (item.scheduleStatus === "scheduled")
    {
      statusStack.append(badge("Terjadwal", "neutral", "clock"),
        node("small", "product-cell-caption", "Mulai " + formatShortWib(item.publishStart)));
    }
    else if (item.scheduleStatus === "limited_active")
    {
      statusStack.append(badge(item.promoLabel || "Edisi terbatas", "warning", "clock"));
      if (item.publishEnd)
      {
        statusStack.append(node("small", "product-cell-caption", "s.d. " + formatShortWib(item.publishEnd)));
      }
    }
    row.append(cell("Produk", identity), cell("Kategori", node("span", "product-category-list", item.categories.map((category) => category.name).join(", "))),
      cell("Harga", price), availability,
      cell("Penanganan", badge(perishable ? "Mudah layu" : "Tahan lama", perishable ? "warning" : "neutral", perishable ? "leaf" : "box")),
      cell("Katalog", statusStack),
      cell("Aksi", button("Buka", "open", item.id, "queue-open-button")));
    const expansion = node("tr", "variant-expansion");
    expansion.id = "variants-" + item.id;
    expansion.hidden = !expanded.has(item.id);
    const body = cell("Varian");
    body.colSpan = 7;
    const heading = node("div", "variant-disclosure-heading");
    heading.append(node("strong", "", "Varian / SKU"), button("Kelola varian", "open", item.id));
    body.append(heading, skuTable(item));
    expansion.append(body);
    toggle.addEventListener("click", () =>
    {
      expansion.hidden = !expansion.hidden;
      toggle.setAttribute("aria-expanded", String(!expansion.hidden));
      expansion.hidden ? expanded.delete(item.id) : expanded.add(item.id);
    });
    return [row, expansion];
  }
  function list({ template, data, state, imageUrl, onFilter, onSummary, onWorkspace })
  {
    const view = template.querySelector("#catalog-view").cloneNode(true);
    const find = (selector) => view.querySelector(selector);
    const summary = data.summary;
    for (const [id, key] of [["active-product-count", "activeProducts"], ["all-product-count", "totalProducts"],
      ["active-variant-count", "activeSkus"], ["low-stock-count", "lowSkus"], ["empty-stock-count", "emptySkus"]])
    {
      find("#" + id).textContent = summary[key];
    }
    find("#approval-count").hidden = true;
    const locationName = data.locations.find((location) => String(location.id) === state.location)?.name || "semua lokasi";
    find("#catalog-priority").hidden = summary.lowSkus + summary.emptySkus === 0;
    find("#catalog-priority-title").textContent = `${summary.emptySkus} varian habis, ${summary.lowSkus} varian menipis`;
    find("#catalog-priority-copy").textContent = `Produk aktif di ${locationName}. Periksa SKU sebelum mencatat barang masuk.`;
    find('[data-action="filter-attention"]').addEventListener("click", () => onSummary("attention"));
    view.querySelectorAll("[data-summary]").forEach((control) =>
    {
      control.setAttribute("aria-pressed", String(control.dataset.summary === "active"
        ? state.status === "active" : state.availability === control.dataset.summary));
      control.addEventListener("click", () => onSummary(control.dataset.summary));
    });
    for (const [id, name] of [["product-search", "q"], ["status-filter", "status"], ["category-filter", "category"],
      ["availability-filter", "availability"], ["handling-filter", "handling"], ["product-sort", "sort"]])
    {
      const control = find("#" + id);
      control.name = name;
      if (name === "category")
      {
        control.replaceChildren(new Option("Semua kategori", ""), ...data.metadata.categories.map((category) => new Option(category.name, category.id)));
      }
      if (name === "status" && !control.querySelector('option[value="limited"]'))
      {
        control.append(new Option("Edisi terbatas (aktif)", "limited"), new Option("Periode selesai", "expired"));
      }
      control.value = state[name];
      control.addEventListener(name === "q" ? "input" : "change", () => onFilter(name, control.value));
    }
    const filters = find("#catalog-filters");
    filters.hidden = !state.filtersOpen;
    const toggle = find("#product-filter-toggle");
    toggle.setAttribute("aria-expanded", String(state.filtersOpen));
    toggle.addEventListener("click", () =>
    {
      state.filtersOpen = !state.filtersOpen;
      filters.hidden = !state.filtersOpen;
      toggle.setAttribute("aria-expanded", String(state.filtersOpen));
    });
    const manage = find('[data-action="manage-categories"]');
    manage.addEventListener("click", () =>
    {
      const target = "/pages/staff/categories-attributes.html";
      location.assign(window.RylvaQueryRouting?.physicalUrl(target) || target);
    });
    const chips = find("#active-product-filters");
    const filtered = Boolean(state.q || state.category || state.status !== "all" || state.availability !== "all" || state.handling !== "all");
    chips.hidden = !filtered;
    if (filtered)
    {
      chips.append(button("Reset filter", "reset"));
    }
    find("#catalog-result").textContent = `${data.total} produk di ${locationName}`;
    find("#catalog-page-copy").textContent = `${data.total ? (data.page - 1) * 20 + 1 : 0}–${Math.min(data.page * 20, data.total)} dari ${data.total} produk`;
    find("#product-page-number").textContent = data.page + " dari " + data.pages;
    find("#products-table").hidden = data.items.length === 0;
    find("#catalog-pagination").hidden = data.items.length === 0;
    find("#catalog-empty").hidden = data.items.length > 0;
    find("#catalog-empty-title").textContent = filtered ? "Produk tidak ditemukan" : "Belum ada produk";
    find("#catalog-empty-copy").textContent = filtered ? "Coba kata kunci lain atau hapus filter untuk melihat produk lainnya."
      : "Tambahkan produk beserta varian pertamanya untuk memulai.";
    const emptyAction = find("#catalog-empty-action");
    emptyAction.dataset.productLive = filtered ? "reset" : "add";
    emptyAction.textContent = filtered ? "Reset filter" : "Tambah produk";
    find("#product-rows").replaceChildren(...data.items.flatMap((item) => productRows(item, imageUrl)));
    for (const [id, action, disabled] of [["previous-product-page", "previous", data.page <= 1], ["next-product-page", "next", data.page >= data.pages]])
    {
      const control = find("#" + id);
      control.dataset.productLive = action;
      control.disabled = disabled;
    }
    const workspaceNav = find(".product-workspaces");
    if (workspaceNav && !workspaceNav.querySelector('[data-workspace="offers"]'))
    {
      const offersTab = node("button", "", "Kartu Promo Beranda");
      offersTab.type = "button";
      offersTab.dataset.workspace = "offers";
      workspaceNav.append(offersTab);
    }
    if (!find("#offers-view"))
    {
      const offersSection = node("section", "catalog-sheet workspace-sheet");
      offersSection.id = "offers-view";
      offersSection.setAttribute("aria-labelledby", "offers-title");
      offersSection.hidden = true;
      view.append(offersSection);
    }
    function activateWorkspace(workspace)
    {
      view.querySelectorAll("[data-workspace]").forEach((tab) =>
      {
        tab.removeAttribute("aria-current");
        if (tab.dataset.workspace === workspace)
        {
          tab.setAttribute("aria-current", "page");
        }
      });
      find("#catalog-list-view").hidden = workspace !== "catalog";
      find("#movements-view").hidden = workspace !== "movements";
      find("#approvals-view").hidden = workspace !== "approvals";
      const offersView = find("#offers-view");
      if (offersView)
      {
        offersView.hidden = workspace !== "offers";
      }
    }
    view.querySelectorAll("[data-workspace]").forEach((control) => control.addEventListener("click", () =>
    {
      activateWorkspace(control.dataset.workspace);
      onWorkspace(control.dataset.workspace);
    }));
    find('[data-action="new-movement"]').dataset.productLive = "new-movement";
    activateWorkspace(state.workspace || "catalog");
    return view;
  }
  function facts(entries)
  {
    const list = node("dl", "product-facts");
    for (const [label, value] of entries)
    {
      const group = node("div");
      const text = node("dd");
      text.append(value instanceof Node ? value : document.createTextNode(String(value || "—")));
      group.append(node("dt", "", label), text);
      list.append(group);
    }
    return list;
  }
  function detail({ product, metadata, imageUrl, canDelete })
  {
    const root = node("section");
    root.id = "product-detail-view";
    const back = button("Kembali ke daftar produk", "back", "", "queue-text-button back-button");
    back.prepend(icon("chevron"));
    const heading = node("div", "product-detail-heading");
    const identity = node("div", "product-identity");
    const categories = product.categoryIds.map((id) => metadata.categories.find((category) => Number(category.id) === id)?.name).filter(Boolean);
    const copy = node("div");
    copy.append(node("h2", "", product.name), node("p", "", categories.join(", ")));
    identity.append(thumbnail({ name: product.name, image: product.images[0]?.key }, imageUrl), copy);
    const actions = node("div", "product-detail-actions");
    actions.append(badge(product.active ? "Aktif" : "Nonaktif", product.active ? "success" : "neutral", product.active ? "check" : "close"),
      button("Edit produk", "edit", "", "queue-button queue-button--primary"),
      button(product.active ? "Nonaktifkan" : "Aktifkan", "toggle-active"));
    const preview = node("a", "queue-button", "Pratinjau Storefront");
    const target = "/pages/public/product-detail.html?" + new URLSearchParams({
      product: product.slug,
      preview: "staff-published"
    });
    preview.href = window.RylvaQueryRouting?.physicalUrl(target) || target;
    actions.append(preview);
    if (canDelete)
    {
      actions.append(button("Hapus permanen", "delete"));
    }
    heading.append(identity, actions);
    root.append(back, heading);
    const tabs = node("nav", "product-detail-tabs");
    tabs.setAttribute("aria-label", "Bagian detail produk");
    const panels = node("div");
    panels.id = "product-detail-content";
    const info = node("div", "product-detail-layout");
    const photo = thumbnail({ name: product.name, image: product.images[0]?.key }, imageUrl);
    if (photo instanceof HTMLImageElement)
    {
      photo.className = "product-detail-photo";
      photo.width = 400;
      photo.height = 400;
    }
    const description = node("div", "product-detail-copy");
    const perishable = product.handling === "MUDAH_LAYU";
    const care = product.careSections?.map((section) => `${section.title}\n${section.text}`).join("\n\n") || product.care;
    const formatWibDate = (iso) => iso ? new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeZone: "Asia/Jakarta" }).format(new Date(iso)) : "";
    const scheduleLabel = !product.publishStart && !product.publishEnd
      ? "Tayang permanen"
      : `${product.publishStart ? formatWibDate(product.publishStart) : "Sekarang"} – ${product.publishEnd ? formatWibDate(product.publishEnd) : "Tanpa batas"} WIB`;
    description.append(node("p", "", product.description), facts([
      ["Penanganan", badge(perishable ? "Mudah layu" : "Tahan lama", perishable ? "warning" : "neutral", perishable ? "leaf" : "box")],
      ["Kategori utama", metadata.categories.find((category) => Number(category.id) === product.primaryCategory)?.name],
      ["Varian", product.skus.length + " SKU"], ["Merek", product.brand], ["Aturan stok", "Stok per SKU"],
      ["Jadwal tayang", scheduleLabel],
      ...(product.promoLabel ? [["Label edisi", product.promoLabel]] : []),
      ["Terakhir diubah", new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeZone: "Asia/Jakarta" }).format(new Date(product.updatedAt))]
    ]), node("h3", "", "Perawatan / penggunaan"), node("p", "product-detail-notes", care || "Belum diisi"),
      node("h3", "", "Pengiriman"), node("p", "", product.warning || "Belum diisi"));
    if (product.attributes.length)
    {
      const attributes = product.attributes.map((attribute) =>
      {
        const definition = metadata.attributes.find((item) => Number(item.id) === Number(attribute.attributeId));
        const value = attribute.optionIds.length ? attribute.optionIds.map((id) =>
          definition?.options.find((option) => Number(option.id) === Number(id))?.nilai_tampil_pilihan || "Pilihan tidak tersedia").join(", ")
          : attribute.text ?? attribute.number ?? (attribute.boolean ? "Ya" : "Tidak");
        return [definition?.nama_atribut || "Atribut", value];
      });
      description.append(facts(attributes));
    }
    info.append(photo, description);
    const variants = node("section", "product-panel");
    const hasLocation = Boolean(metadata.locations?.length || metadata.initialStockLocation);
    const canReceive = hasLocation && product.stockPolicy !== "STOK_DARI_KOMPONEN" && product.type !== "BUKET_KUSTOM";
    variants.append(node("h2", "", "Harga dan satuan per varian"), skuTable(product, canDelete, canReceive));
    variants.append(node("p", "product-note", `${product.unpaidOrders} pesanan Menunggu Pembayaran tetap memakai snapshot. Harga baru berlaku untuk pembelian berikutnya.`));
    const stock = node("section", "product-panel");
    stock.append(node("h2", "", "Saldo di semua lokasi"), skuTable(product, false, canReceive),
      node("p", "product-help", product.batchRequired
        ? "Stok tersedia = saldo batch layak jual (belum kedaluwarsa) − reservasi aktif. Batch kedaluwarsa otomatis dihitung habis (0) agar tidak bentrok dengan Checkout."
        : "Stok tersedia = saldo stok jual − reservasi aktif. Saldo dibaca dari buku besar."));
    if (product.batchRequired)
    {
      stock.append(node("h3", "product-batch-heading", "Daftar batch & tanggal kedaluwarsa"));
      const batches = Array.isArray(product.stockBatches) ? product.stockBatches : [];
      if (!batches.length)
      {
        stock.append(node("p", "product-help", "Belum ada catatan batch aktif. Catat penerimaan stok dengan nomor batch dan tanggal kedaluwarsa agar produk dapat dijual."));
      }
      else
      {
        const batchTable = node("table", "variant-table product-batch-table");
        const bHead = node("thead");
        const bHeadRow = node("tr");
        for (const label of ["Varian / SKU", "Nomor Batch", "Lokasi", "Kedaluwarsa", "Sisa", "Status Batch"])
        {
          const th = node("th", "", label);
          th.scope = "col";
          bHeadRow.append(th);
        }
        bHead.append(bHeadRow);
        const bBody = node("tbody");
        const skuMap = new Map(product.skus.map((s) => [s.variantId === null ? "" : String(s.variantId), s]));
        for (const batch of batches)
        {
          const tr = node("tr");
          const skuInfo = skuMap.get(batch.sku === null || batch.sku === undefined ? "" : String(batch.sku));
          const qty = Number(batch.quantity ?? 0);
          const days = batchDaysUntil(batch.expires);
          const expired = Boolean(Number(batch.isExpired)) || (days !== null && days < 0);
          const soon = !expired && qty > 0 && days !== null && days <= 7;
          const statusEl = qty <= 0
            ? badge("Habis", "neutral", "box")
            : expired
              ? badge("Kedaluwarsa", "critical", "alert")
              : soon
                ? badge("Segera kedaluwarsa", "warning", "clock")
                : badge("Layak jual", "success", "check");
          const expDisplay = batch.expires ? formatBatchDate(batch.expires) : "Tanpa kedaluwarsa";
          tr.append(
            cell("Varian / SKU", node("strong", "", skuInfo?.name || product.name), node("small", "", skuInfo?.sku || product.sku || "")),
            cell("Nomor Batch", String(batch.id || "—")),
            cell("Lokasi", String(batch.locationName || ("Lokasi #" + batch.location))),
            cell("Kedaluwarsa", expDisplay),
            cell("Sisa", String(qty)),
            cell("Status Batch", statusEl)
          );
          if (expired && qty > 0)
          {
            tr.className = "is-batch-expired";
          }
          bBody.append(tr);
        }
        batchTable.append(bHead, bBody);
        stock.append(batchTable);
      }
    }
    if (!canReceive)
    {
      const receiptNote = hasLocation
        ? "Catat stok pada SKU komponen atau bahan yang digunakan."
        : "Belum ada lokasi stok aktif. Hubungi SuperAdmin untuk menyiapkan lokasi.";
      variants.append(node("p", "product-note", receiptNote));
      stock.append(node("p", "product-note", receiptNote));
    }
    const activity = node("section", "product-panel");
    activity.append(node("h2", "", "Aktivitas produk"));
    if (!product.history.length)
    {
      activity.append(node("p", "product-help", "Belum ada perubahan tercatat."));
    }
    const activityLabels = {
      STOCK_RECEIPT_RECORDED: "Barang masuk dicatat",
      PRODUCT_SAVED: "Produk disimpan",
      PRODUCT_PRIMARY_SKU_CONVERTED: "Saldo SKU utama dialokasikan ke varian"
    };
    product.history.forEach((entry) =>
    {
      const item = node("article", "product-movement");
      item.append(node("h3", "", activityLabels[entry.kode_tindakan] ?? "Perubahan produk"),
        node("p", "", entry.alasan_tindakan), node("p", "product-movement-meta", formatActivityTime(entry.waktu_kejadian)));
      activity.append(item);
    });
    const sections = [info, variants, stock, activity];
    ["Informasi", "Varian & harga", "Stok & reservasi", "Aktivitas"].forEach((label, index) =>
    {
      const tab = node("button", "", label);
      tab.type = "button";
      tab.dataset.detailTab = ["info", "variants", "stock", "activity"][index];
      if (!index)
      {
        tab.setAttribute("aria-current", "page");
      }
      sections[index].hidden = index !== 0;
      tab.addEventListener("click", () =>
      {
        sections.forEach((panel, position) => panel.hidden = position !== index);
        tabs.querySelectorAll("button").forEach((control) => control.removeAttribute("aria-current"));
        tab.setAttribute("aria-current", "page");
      });
      tabs.append(tab);
    });
    panels.append(...sections);
    root.append(tabs, panels);
    return root;
  }
  return { list, detail, node, icon, badge, button, thumbnail, skuTable, facts };
})();
