"use strict";

(() =>
{
  const session = window.RylvaStaffSession;
  const root = document.getElementById("taxonomy-root");
  if (!session || !root || !window.RylvaBackend)
  {
    return;
  }
  const client = window.RylvaBackend.channel("/staff/auth/config");
  const dialog = document.getElementById("taxonomy-dialog");
  const dialogBody = document.getElementById("taxonomy-dialog-body");
  const dialogActions = document.getElementById("taxonomy-dialog-actions");
  const feedback = document.getElementById("taxonomy-feedback");
  const labels = {
    PILIHAN_TUNGGAL: "Pilihan tunggal", PILIHAN_GANDA: "Pilihan ganda", ANGKA_DESIMAL: "Angka desimal",
    ANGKA_BULAT: "Angka bulat", TEKS_PENDEK: "Teks pendek", BOOLEAN: "Ya / Tidak",
    FLORIST_DAN_BUKET: "Florist & Buket", POT_DAN_VAS: "Pot & Vas", MEDIA_TANAM: "Media tanam",
    TANAH_DAN_KOMPOS: "Tanah & Kompos", PUPUK_DAN_PERAWATAN: "Pupuk & Perawatan", ALAT_BERKEBUN: "Alat berkebun",
    BENIH_DAN_BIJI: "Benih & Biji", TANAMAN_HIAS: "Tanaman hias", PERLENGKAPAN_DEKORASI: "Dekorasi", PAKET_BERKEBUN: "Paket berkebun"
  };
  const actionLabels = { TAXONOMY_SAVE: "Definisi disimpan", TAXONOMY_DELETE: "Definisi dihapus",
    TAXONOMY_OPTION_SAVE: "Pilihan disimpan", TAXONOMY_OPTION_DELETE: "Pilihan dihapus", TAXONOMY_CHANGE_DENIED: "Perubahan ditolak" };
  const params = new URLSearchParams(location.search);
  let kind = params.get("kind") === "attributes" ? "attributes" : "categories";
  let page = 1;
  let detail = null;
  let metadata = null;
  let pending = null;
  let busy = false;
  let needsReview = false;
  let readVersion = 0;
  let readAbort = null;
  let searchTimer;
  let lastTrigger = null;
  document.querySelector(".product-preview-controls")?.setAttribute("hidden", "");

  function node(tag, text = "", className = "")
  {
    const element = document.createElement(tag);
    element.className = className;
    element.textContent = text;
    return element;
  }

  function button(text, action, className = "queue-button")
  {
    const element = node("button", text, className);
    element.type = "button";
    element.dataset.taxLive = action;
    return element;
  }

  function icon(name)
  {
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    const use = document.createElementNS(svg.namespaceURI, "use");
    svg.setAttribute("class", "icon icon--small");
    svg.setAttribute("aria-hidden", "true");
    use.setAttribute("href", `#i-${name}`);
    svg.append(use);
    return svg;
  }

  function notice(text, error = false)
  {
    feedback.textContent = text;
    feedback.hidden = !text;
    feedback.setAttribute("role", error ? "alert" : "status");
  }

  function select(options, value)
  {
    const element = document.createElement("select");
    options.forEach(([key, text]) =>
    {
      const option = node("option", text);
      option.value = key;
      element.append(option);
    });
    element.value = String(value);
    return element;
  }

  function field(form, label, name, control)
  {
    const wrapper = node("label", "", "report-field taxonomy-field");
    wrapper.append(node("span", label), control);
    control.name = name;
    form.append(wrapper);
    return control;
  }

  function textField(form, label, name, value = "", max = 100)
  {
    const control = document.createElement("input");
    control.value = value;
    control.maxLength = max;
    control.required = true;
    return field(form, label, name, control);
  }

  function fieldHelp(control, text)
  {
    const help = node("small", text);
    help.id = `taxonomy-${control.name}-help`;
    control.setAttribute("aria-describedby", help.id);
    control.parentElement.append(help);
  }

  function suggestIdentifiers(name, code, slug)
  {
    const fields = slug ? [code, slug] : [code];
    const suggestions = new Map(fields.map((control) => [control, ""]));
    name.addEventListener("input", () =>
    {
      const key = name.value.toLowerCase().normalize("NFKD").replace(/\p{Mark}/gu, "")
        .replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "");
      for (const control of fields)
      {
        if (control.value && control.value !== suggestions.get(control))
        {
          continue;
        }
        const suggestion = (control === code ? key.toUpperCase() : key)
          .slice(0, control.maxLength).replace(/-$/, "");
        control.value = suggestion;
        suggestions.set(control, suggestion);
      }
    });
  }

  function check(form, label, name, value)
  {
    const control = document.createElement("input");
    control.type = "checkbox";
    control.checked = value;
    field(form, label, name, control);
    control.parentElement.className = "taxonomy-check";
    control.parentElement.prepend(control);
    return control;
  }

  function table(headers, values)
  {
    const element = node("table", "", "report-table taxonomy-live-table");
    const head = document.createElement("thead");
    const headerRow = document.createElement("tr");
    headers.forEach((label) =>
    {
      const cell = node("th", label);
      cell.scope = "col";
      headerRow.append(cell);
    });
    head.append(headerRow);
    const body = document.createElement("tbody");
    values.forEach((cells) =>
    {
      const row = document.createElement("tr");
      cells.forEach((value, index) =>
      {
        const cell = node("td");
        cell.dataset.label = headers[index];
        if (value instanceof Node)
        {
          cell.append(value);
        }
        else
        {
          cell.textContent = String(value);
        }
        row.append(cell);
      });
      body.append(row);
    });
    element.append(head, body);
    return element;
  }

  const heading = node("div", "", "report-heading taxonomy-heading");
  const headingCopy = node("div");
  headingCopy.append(node("h1", "Kategori & Atribut"), node("p", "Atur pengelompokan dan informasi katalog dengan pemakaian yang jelas."));
  heading.append(headingCopy, button("Tambah kategori", "add", "queue-button queue-button--primary"));
  const tabs = node("nav", "", "product-detail-tabs report-tabs");
  tabs.setAttribute("aria-label", "Definisi katalog");
  tabs.append(button("Kategori", "categories"), button("Atribut", "attributes"));
  const stats = node("div", "", "taxonomy-stats");
  const tip = node("div", "", "taxonomy-hook");
  const filters = node("form", "", "report-tools taxonomy-live-filters");
  const search = textField(filters, "Pencarian", "q", "", 100);
  search.type = "search";
  search.required = false;
  search.placeholder = "Cari nama atau kode";
  const status = field(filters, "Status", "status", select(
    [["all", "Semua"], ["active", "Aktif"], ["inactive", "Nonaktif"], ["unused", "Belum dipakai"]], "all"
  ));
  const sort = field(filters, "Urutkan", "sort", select([["name", "Nama A–Z"], ["usage", "Pemakaian terbanyak"]], "name"));
  filters.append(button("Reset filter", "reset"));
  const content = node("div", "", "taxonomy-live-content");
  const sheet = node("section", "", "report-sheet");
  sheet.setAttribute("aria-label", "Daftar kategori dan atribut");
  sheet.append(filters, content);
  stats.hidden = true;
  tip.hidden = true;
  root.replaceChildren(heading, tabs, stats, tip, sheet);

  function query(id = null)
  {
    const values = new URLSearchParams({ kind });
    if (id)
    {
      values.set("id", id);
    }
    else
    {
      values.set("q", search.value);
      values.set("status", status.value);
      values.set("sort", sort.value);
      values.set("page", page);
      values.set("limit", 5);
    }
    return "/api/staff/taxonomy?" + values;
  }

  async function load(id = null)
  {
    if (busy || dialog.open)
    {
      return;
    }
    const requested = ++readVersion;
    readAbort?.abort();
    readAbort = new AbortController();
    content.setAttribute("aria-busy", "true");
    content.replaceChildren(node("p", "Memuat definisi katalog…"));
    try
    {
      const result = await client.request(query(id), null, { signal: readAbort.signal });
      if (requested !== readVersion)
      {
        return;
      }
      metadata = result;
      detail = result.item || null;
      tabs.querySelectorAll("button").forEach((tab) =>
      {
        tab.classList.toggle("active", tab.dataset.taxLive === kind);
        tab.setAttribute("aria-current", tab.dataset.taxLive === kind ? "page" : "false");
      });
      heading.querySelector("button").textContent = kind === "categories" ? "Tambah kategori" : "Tambah atribut";
      filters.hidden = Boolean(detail);
      stats.hidden = Boolean(detail);
      tip.hidden = Boolean(detail);
      sheet.classList.toggle("report-sheet", !detail);
      const url = new URL(location.href);
      url.searchParams.set("kind", kind);
      detail ? url.searchParams.set("item", detail.id) : url.searchParams.delete("item");
      history.replaceState(history.state, "", url);
      detail ? renderDetail() : renderList(result);
      session.applyIdentity();
    }
    catch (error)
    {
      if (requested === readVersion && error.code !== "aborted")
      {
        content.replaceChildren(node("p", error.message), button("Coba lagi", "retry"));
        content.dataset.retryId = id || "";
      }
    }
    finally
    {
      if (requested === readVersion)
      {
        content.removeAttribute("aria-busy");
      }
    }
  }

  function renderList(result)
  {
    page = result.page;
    const categories = kind === "categories";
    const label = categories ? "kategori" : "atribut";
    const summary = result.summary;
    stats.replaceChildren(...[
      ["Semua", summary.total, "Definisi dalam daftar"],
      ["Aktif", summary.activeCount, "Tersedia untuk pemakaian baru"],
      ["Nonaktif", summary.inactiveCount, "Riwayat dipertahankan"],
      ["Belum dipakai", summary.unusedCount, "Periksa sebelum menghapus"]
    ].map(([title, value, description]) =>
    {
      const card = node("div", "", "catalog-stat");
      card.append(node("span", title), node("strong", value), node("small", description));
      return card;
    }));
    tip.replaceChildren(icon("info"), node("p", categories
      ? "Satu produk dapat berada di beberapa kategori. Pemakaian dan kategori anak diperiksa sebelum penghapusan."
      : "Atribut deskriptif tidak otomatis membuat SKU. Aturan pembeda varian diterapkan melalui editor Produk & Varian."));
    content.replaceChildren();
    if (!result.items.length)
    {
      const filtered = Boolean(search.value.trim()) || status.value !== "all";
      const empty = node("section", "", "taxonomy-live-empty");
      empty.append(node("h2", filtered ? `${categories ? "Kategori" : "Atribut"} tidak ditemukan` : `Belum ada ${label}`),
        node("p", filtered ? "Coba kata kunci lain atau hapus filter." : `Tambahkan ${label} pertama untuk katalog Anda.`),
        button(filtered ? "Reset filter" : `Tambah ${label}`, filtered ? "reset" : "add"));
      content.append(empty);
      return;
    }
    const headers = categories ? ["Kategori", "Induk", "Pemakaian", "Urutan", "Status", "Tindakan"]
      : ["Atribut", "Tipe / fungsi", "Pilihan", "Pemakaian", "Status", "Tindakan"];
    content.append(table(headers, result.items.map((item) =>
    {
      const name = node("div");
      name.append(node("strong", item.name), node("small", categories ? item.slug : item.code));
      const used = node("span", `${item.usageCount} produk`, "taxonomy-used");
      const badge = node("span", "", `queue-badge queue-badge--${item.active ? "success" : "info"}`);
      badge.append(icon(item.active ? "check" : "info"), node("span", item.active ? "Aktif" : "Nonaktif"));
      const open = button("Buka detail", "open");
      open.dataset.id = item.id;
      return categories
        ? [name, metadata.categories.find((parent) => String(parent.id) === item.parent)?.name || "Tanpa induk",
          used, item.position, badge, open]
        : [name, `${labels[item.type]} / ${item.variant ? "Pembeda varian" : "Deskriptif"}`,
          item.type.startsWith("PILIHAN_") ? `${item.activeOptionCount} aktif` : "Tidak berlaku", used, badge, open];
    })));
    const navigation = node("div", "", "report-pagination");
    const first = (page - 1) * result.pageSize + 1;
    const count = node("span", `${first}–${first + result.items.length - 1} dari ${result.total}`, "report-muted");
    count.setAttribute("role", "status");
    const controls = node("div", "", "report-pagination-controls");
    const previous = button("", "previous", "icon-button");
    const next = button("", "next", "icon-button");
    previous.setAttribute("aria-label", "Halaman sebelumnya");
    next.setAttribute("aria-label", "Halaman berikutnya");
    previous.append(icon("chevron"));
    next.append(icon("chevron"));
    previous.disabled = page <= 1;
    next.disabled = page >= result.pages;
    controls.append(previous, node("span", `${page} dari ${result.pages}`), next);
    navigation.append(count, controls);
    content.append(navigation);
  }

  function renderDetail()
  {
    const section = node("section", "", "taxonomy-detail");
    const actions = node("div", "", "taxonomy-actions");
    actions.append(button("Kembali ke daftar", "back"), button("Edit definisi", "edit"), button("Hapus definisi", "delete"));
    section.append(actions, node("h2", detail.name), node("p", `${detail.code} · ${detail.active ? "Aktif" : "Nonaktif"}`));
    const definitions = node("dl", "", "taxonomy-definition");
    const fields = kind === "categories" ? [["Slug", detail.slug], ["Kelompok", labels[detail.domain]],
      ["Induk", metadata.categories.find((entry) => String(entry.id) === detail.parent)?.name || "Tanpa induk"],
      ["Deskripsi", detail.description || "Belum diisi"]]
      : [["Tipe", labels[detail.type]], ["Satuan", detail.unit || "Tanpa satuan"],
        ["Pembeda varian", detail.variant ? "Ya" : "Tidak"], ["Filter katalog", detail.filterable ? "Ya" : "Tidak"]];
    fields.forEach(([label, value]) =>
    {
      const row = node("div");
      row.append(node("dt", label), node("dd", value));
      definitions.append(row);
    });
    section.append(definitions, node("p", `Dipakai ${detail.usage.total} produk, termasuk ${detail.usage.active} produk aktif.`));
    if (detail.usage.products.length)
    {
      section.append(table(["Produk", "SKU", "Status"], detail.usage.products.map((product) => [product.name, product.sku, product.status === "AKTIF" ? "Aktif" : "Nonaktif"])));
      if (detail.usage.total > 50)
      {
        section.append(node("p", "Menampilkan 50 produk pertama. Jumlah pemakaian mencakup seluruh produk."));
      }
    }
    if (kind === "attributes" && detail.type.startsWith("PILIHAN_"))
    {
      section.append(node("h3", "Pilihan terkontrol"), button("Tambah pilihan", "option-add"));
      if (!detail.options.length)
      {
        section.append(node("p", "Belum ada pilihan. Tambahkan pilihan aktif sebelum mengaktifkan atribut."));
      }
      else
      {
        section.append(table(["Nama", "Kode", "Status", "Pemakaian", "Tindakan"], detail.options.map((option) =>
        {
          const actions = node("div", "", "taxonomy-actions");
          ["option-edit", "option-delete"].forEach((action) =>
          {
            const control = button(action === "option-edit" ? "Edit" : "Hapus", action);
            control.dataset.id = option.id;
            actions.append(control);
          });
          return [option.name, option.code, option.active ? "Aktif" : "Nonaktif", option.usage.total, actions];
        })));
      }
    }
    section.append(node("h3", "Aktivitas definisi"));
    section.append(detail.history.length ? table(["Waktu WIB", "Tindakan", "Alasan", "Hasil"], detail.history.map((entry) =>
      [new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Jakarta" })
        .format(new Date(entry.waktu_kejadian.replace(" ", "T") + "Z")), actionLabels[entry.kode_tindakan] || "Perubahan definisi",
      entry.alasan_tindakan || "—", entry.hasil_tindakan === "BERHASIL" ? "Berhasil" : "Ditolak"])) : node("p", "Belum ada aktivitas definisi."));
    content.replaceChildren(section);
  }

  function signature()
  {
    return JSON.stringify(Array.from(new FormData(dialogBody.querySelector("form"))).map(([key, value]) => [key, String(value)]));
  }

  function close(force = false)
  {
    if (busy)
    {
      return false;
    }
    if (!force && pending && signature() !== pending.initial)
    {
      const discard = dialogBody.querySelector(".taxonomy-discard");
      discard.hidden = false;
      discard.querySelector('[data-tax-live="keep-editing"]').focus();
      return false;
    }
    dialog.close();
    pending = null;
    lastTrigger?.focus();
    return true;
  }

  function editor(action, optionId = "")
  {
    readAbort?.abort();
    readVersion++;
    const option = optionId ? detail.options.find((entry) => entry.id === optionId) : null;
    const isOption = action.startsWith("option-");
    const value = action === "add" ? null : isOption ? option : detail;
    const deleting = action === "delete" || action === "option-delete";
    pending = { action, optionId, id: action === "add" ? null : detail.id, version: detail?.version };
    needsReview = false;
    const label = kind === "categories" ? "kategori" : "atribut";
    document.getElementById("taxonomy-dialog-title").textContent = deleting ? "Hapus definisi"
      : isOption ? (option ? "Edit pilihan" : "Tambah pilihan") : `${action === "add" ? "Tambah" : "Edit"} ${label}`;
    const form = node("form", "", "taxonomy-form taxonomy-live-form");
    form.id = "taxonomy-live-form";
    const error = node("div", "", "taxonomy-errors");
    error.id = "taxonomy-live-error";
    error.hidden = true;
    error.tabIndex = -1;
    error.setAttribute("role", "alert");
    form.append(error);
    if (!deleting && value && detail?.usage.total > 0)
    {
      form.append(node("p", isOption ? "Pilihan sudah dipakai. Nama, kode dan statusnya dilindungi server."
        : kind === "categories" ? "Kategori sudah dipakai. Kode dan slug dipertahankan agar referensi dan tautan tetap berlaku."
          : "Atribut sudah dipakai. Identitas, tipe, satuan dan fungsi varian dipertahankan.", "taxonomy-subtitle"));
    }
    if (deleting)
    {
      form.append(node("p", `Hapus ${value.name}? Server akan menolak jika definisi masih dipakai.`, "taxonomy-notice"));
    }
    else
    {
      const name = textField(form, "Nama", "name", value?.name || "");
      const code = textField(form, "Kode unik", "code", value?.code || "", 50);
      fieldHelp(code, value ? "Kode pengenal dalam katalog. Gunakan huruf, angka, tanda hubung, atau garis bawah."
        : "Kode pengenal terisi dari nama dan bisa diedit. Contoh POT-GANTUNG.");
      const position = textField(form, "Urutan tampil (0–9999)", "position", String(value?.position ?? 0), 4);
      position.type = "number";
      position.min = "0";
      position.max = "9999";
      position.step = "1";
      let slug;
      if (!isOption && kind === "categories")
      {
        slug = textField(form, "Slug URL", "slug", value?.slug || "", 120);
        fieldHelp(slug, value ? "Bagian dari URL kategori. Gunakan huruf kecil, angka, dan tanda hubung."
          : "Bagian dari URL kategori. Terisi dari nama dan bisa diedit.");
        const domain = field(form, "Kelompok kategori", "domain", select(
          [["", "Pilih kelompok kategori"], ...metadata.domains.map((key) => [key, labels[key]])], value?.domain || ""
        ));
        domain.required = true;
        fieldHelp(domain, "Kelompok menentukan menu katalog yang menampilkan kategori ini. Pilih sesuai jenis barang.");
        field(form, "Kategori induk", "parent", select([["", "Tanpa induk"], ...metadata.categories
          .filter((category) => String(category.id) !== value?.id).map((category) => [String(category.id), category.name + (category.status === "AKTIF" ? "" : " (nonaktif)")])], value?.parent || ""));
        const description = node("textarea");
        description.value = value?.description || "";
        description.maxLength = 2000;
        field(form, "Deskripsi (opsional)", "description", description);
      }
      else if (!isOption)
      {
        field(form, "Tipe atribut", "type", select(metadata.types.map((key) => [key, labels[key]]), value?.type || "TEKS_PENDEK"));
        textField(form, "Satuan (opsional)", "unit", value?.unit || "", 30).required = false;
        check(form, "Dapat menjadi pembeda varian (Pilihan tunggal)", "variant", value?.variant || false);
        check(form, "Dapat difilter di katalog", "filterable", value?.filterable ?? true);
        form.append(node("p", "Atribut pilihan baru disimpan nonaktif, lalu ditambahkan pilihan sebelum diaktifkan. Atribut deskriptif tidak otomatis membuat SKU.", "taxonomy-subtitle"));
      }
      if (!value)
      {
        suggestIdentifiers(name, code, slug);
      }
      check(form, "Aktif untuk pemakaian baru", "active", value?.active ?? (kind === "categories" || isOption));
    }
    const reason = node("textarea");
    reason.required = true;
    reason.minLength = 5;
    reason.maxLength = 500;
    field(form, "Alasan perubahan (5–500 karakter)", "reason", reason);
    const discard = node("div", "", "taxonomy-notice taxonomy-discard");
    discard.hidden = true;
    discard.append(node("p", "Perubahan belum disimpan."),
      button("Lanjutkan edit", "keep-editing", "queue-button queue-button--primary"),
      button("Buang perubahan", "discard"));
    dialogBody.replaceChildren(form, discard);
    const cancel = button("Batal", "cancel");
    const review = button("Periksa data terbaru", "review");
    review.hidden = true;
    const submit = node("button", deleting ? "Hapus" : "Simpan", "queue-button queue-button--primary");
    submit.type = "submit";
    submit.setAttribute("form", form.id);
    submit.dataset.taxLive = "submit";
    dialogActions.replaceChildren(cancel, review, submit);
    pending.initial = signature();
    dialog.showModal();
    dialogBody.scrollTop = 0;
    form.querySelector("input, textarea")?.focus({ preventScroll: true });
  }

  function lockForm()
  {
    dialog.querySelectorAll("button").forEach((control) => control.disabled = busy || (control.dataset.taxLive === "submit" && needsReview));
    dialog.setAttribute("aria-busy", String(busy));
  }

  dialogBody.addEventListener("submit", async (event) =>
  {
    event.preventDefault();
    if (busy || needsReview || !pending)
    {
      return;
    }
    const values = Object.fromEntries(new FormData(event.target));
    const deleting = pending.action === "delete" || pending.action === "option-delete";
    const isOption = pending.action.startsWith("option-");
    const input = { kind, reason: values.reason };
    if (pending.id)
    {
      Object.assign(input, { id: pending.id, expectedVersion: pending.version });
    }
    if (pending.optionId)
    {
      input.optionId = pending.optionId;
    }
    if (!deleting)
    {
      Object.assign(input, { name: values.name, code: values.code, position: Number(values.position), active: values.active === "on" });
      if (!isOption)
      {
        Object.assign(input, kind === "categories" ? { slug: values.slug, domain: values.domain, parent: values.parent, description: values.description }
          : { type: values.type, unit: values.unit, variant: values.variant === "on", filterable: values.filterable === "on" });
      }
    }
    const action = isOption ? deleting ? "option-delete" : "option-save" : deleting ? "delete" : "save";
    busy = true;
    lockForm();
    const errorBox = document.getElementById("taxonomy-live-error");
    errorBox.hidden = true;
    try
    {
      const result = await client.request("/api/staff/taxonomy/" + action, input);
      busy = false;
      close(true);
      notice("Perubahan tersimpan dan tercatat dalam audit.");
      await load(result.deleted ? null : result.id);
    }
    catch (error)
    {
      needsReview = ["TAXONOMY_CONFLICT", "CSRF_INVALID", "CSRF_EXPIRED", "timeout", "service", "offline"].includes(error.code)
        || error.status === 403 || error.status >= 500;
      errorBox.textContent = error.message;
      errorBox.hidden = false;
      dialogActions.querySelector('[data-tax-live="review"]').hidden = !needsReview;
      errorBox.focus();
    }
    finally
    {
      busy = false;
      lockForm();
    }
  });

  document.addEventListener("click", async (event) =>
  {
    const control = event.target.closest("[data-tax-live]");
    if (!control || busy)
    {
      return;
    }
    const action = control.dataset.taxLive;
    if (action === "submit")
    {
      return;
    }
    if (action === "cancel" || action === "discard")
    {
      close(action === "discard");
      return;
    }
    if (action === "keep-editing")
    {
      dialogBody.querySelector(".taxonomy-discard").hidden = true;
      pending.editFocus?.focus();
      return;
    }
    if (action === "review")
    {
      if (!confirm("Periksa versi terbaru? Draf ini akan dibuang setelah data terbaru berhasil dimuat. Tidak ada perubahan yang dikirim ulang."))
      {
        return;
      }
      busy = true;
      lockForm();
      try
      {
        client.recover();
        const latest = await client.request(query(pending.id));
        const actionToReopen = pending.action;
        const optionId = pending.optionId;
        busy = false;
        close(true);
        metadata = latest;
        detail = latest.item || null;
        if (detail)
        {
          renderDetail();
        }
        if (!optionId || detail?.options.some((option) => option.id === optionId))
        {
          editor(actionToReopen, optionId);
        }
        else
        {
          notice("Pilihan sudah tidak tersedia. Periksa daftar pilihan terbaru.", true);
        }
      }
      catch (error)
      {
        const errorBox = document.getElementById("taxonomy-live-error");
        errorBox.textContent = error.message;
        errorBox.hidden = false;
        errorBox.focus();
      }
      finally
      {
        busy = false;
        lockForm();
      }
      return;
    }
    if (dialog.open)
    {
      return;
    }
    lastTrigger = control;
    if (["add", "edit", "delete", "option-add", "option-edit", "option-delete"].includes(action))
    {
      if (metadata)
      {
        editor(action, control.dataset.id);
      }
      return;
    }
    notice("");
    if (action === "categories" || action === "attributes")
    {
      kind = action;
      page = 1;
      search.value = "";
      status.value = "all";
    }
    if (action === "previous" || action === "next")
    {
      page += action === "next" ? 1 : -1;
    }
    if (action === "reset")
    {
      page = 1;
      search.value = "";
      status.value = "all";
      sort.value = "name";
    }
    await load(action === "open" ? control.dataset.id : action === "retry" ? content.dataset.retryId : null);
  });
  filters.addEventListener("submit", (event) => event.preventDefault());
  search.addEventListener("input", () =>
  {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() =>
    {
      page = 1;
      load();
    }, 300);
  });
  status.addEventListener("change", () =>
  {
    page = 1;
    load();
  });
  sort.addEventListener("change", () =>
  {
    page = 1;
    load();
  });
  document.getElementById("taxonomy-dialog-close").addEventListener("click", () => close());
  dialogBody.addEventListener("focusin", (event) =>
  {
    if (pending && event.target.matches("input, select, textarea"))
    {
      pending.editFocus = event.target;
      requestAnimationFrame(() => event.target.scrollIntoView({ block: "nearest", inline: "nearest" }));
    }
  });
  dialog.addEventListener("cancel", (event) =>
  {
    event.preventDefault();
    close();
  });
  window.addEventListener("beforeunload", (event) =>
  {
    if (busy || (pending && signature() !== pending.initial))
    {
      event.preventDefault();
      event.returnValue = "";
    }
  });
  content.append(node("p", "Memeriksa akses staf…"));
  session.ready.then(() =>
  {
    if (session.account)
    {
      load(params.get("item"));
    }
  });
})();
