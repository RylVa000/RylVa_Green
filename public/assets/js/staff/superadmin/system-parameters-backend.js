"use strict";

(() =>
{
  const root = document.getElementById("settings-view");
  const tabs = document.getElementById("settings-tabs");
  const dialog = document.getElementById("settings-dialog");
  const feedback = document.getElementById("settings-feedback");
  const client = window.RylvaBackend.channel("/staff/auth/config");
  const drafts = new Map();
  const pageSize = 10;
  let snapshot = null;
  let view = "list";
  let search = "";
  let group = "all";
  let page = 1;
  let busy = false;
  let needsRecheck = false;
  let editorInitial = "";
  let reviewNotes = { reason: "", reference: "" };
  document.querySelector(".settings-demo-note")?.setAttribute("hidden", "");
  const footer = document.querySelector(".queue-footer p:last-child");
  if (footer)
  {
    footer.textContent = "Waktu WIB. Perubahan dicatat pada audit.";
  }

  function node(tag, text = "", className = "")
  {
    const element = document.createElement(tag);
    element.className = className;
    element.textContent = text;
    return element;
  }

  function button(label, action, code = "", primary = false)
  {
    const control = node("button", label, "queue-button" + (primary ? " queue-button--primary" : ""));
    control.type = "button";
    control.dataset.parameterAction = action;
    control.dataset.code = code;
    control.disabled = busy;
    return control;
  }

  function notify(message, state = "status")
  {
    feedback.replaceChildren(node("p", message));
    feedback.dataset.state = state;
    feedback.setAttribute("role", state === "error" ? "alert" : "status");
    feedback.hidden = !message;
  }

  function parameter(code)
  {
    return snapshot.parameters.find((item) => item.code === code);
  }

  function display(field, value)
  {
    if (field.type === "boolean")
    {
      return value ? "Ya" : "Tidak";
    }
    const text = field.type === "number" ? new Intl.NumberFormat("id-ID").format(value) : value;
    return `${text}${field.unit ? " " + field.unit : ""}`;
  }

  function heading(title, copy)
  {
    const section = node("section", "", "product-panel settings-panel settings-live-section");
    section.append(node("h2", title), node("p", copy, "secondary-text"));
    return section;
  }

  function renderTabs()
  {
    tabs.replaceChildren();
    for (const [name, label] of [["list", "Parameter"], ["review", `Tinjau (${drafts.size})`], ["history", "Riwayat"]])
    {
      const control = button(label, name);
      if (name === view)
      {
        control.setAttribute("aria-current", "page");
      }
      tabs.append(control);
    }
  }

  function renderList()
  {
    view = "list";
    renderTabs();
    root.replaceChildren();
    const section = heading("Kebijakan operasional", "Tinjau nilai aktif, susun perubahan, lalu konfirmasikan keamanan akun Anda.");
    const filters = node("form", "", "settings-live-controls");
    filters.id = "settings-live-filter";
    const queryLabel = node("label", "Cari parameter", "product-field");
    const query = document.createElement("input");
    query.name = "search";
    query.type = "search";
    query.maxLength = 150;
    query.value = search;
    queryLabel.append(query);
    const groupLabel = node("label", "Kelompok", "product-field");
    const select = document.createElement("select");
    select.name = "group";
    for (const item of [{ id: "all", label: "Semua kelompok" }, ...snapshot.groups])
    {
      const option = node("option", item.label);
      option.value = item.id;
      option.selected = group === item.id;
      select.append(option);
    }
    groupLabel.append(select);
    const apply = button("Terapkan", "filter");
    apply.type = "submit";
    filters.append(queryLabel, groupLabel, apply, button("Muat terbaru", "reload"));
    section.append(filters);
    section.append(node("p", "Geser tabel ke samping untuk melihat semua kolom.", "settings-live-scroll-hint secondary-text"));
    const items = snapshot.parameters.filter((item) => (group === "all" || item.group === group)
      && `${item.code} ${item.name} ${item.key}`.toLocaleLowerCase("id-ID").includes(search.toLocaleLowerCase("id-ID")));
    const pages = Math.max(1, Math.ceil(items.length / pageSize));
    page = Math.min(page, pages);
    const table = node("table", "", "settings-live-table");
    const head = document.createElement("thead");
    const header = document.createElement("tr");
    for (const text of ["Parameter", "Nilai aktif", "Sumber", "Tindakan"])
    {
      const cell = node("th", text);
      cell.scope = "col";
      header.append(cell);
    }
    head.append(header);
    const body = document.createElement("tbody");
    for (const item of items.slice((page - 1) * pageSize, page * pageSize))
    {
      const row = document.createElement("tr");
      const name = document.createElement("td");
      name.append(node("strong", `${item.code} · ${item.name}`));
      if (drafts.has(item.code))
      {
        name.append(node("small", "Ada draf", "secondary-text"));
      }
      const value = node("td", item.fields.map((field) => `${field.label}: ${display(field, item.values[field.key])}`).join("; "));
      const source = node("td", item.persisted ? `Database · revisi ${item.version}` : "Baseline bawaan");
      const action = document.createElement("td");
      action.append(button(item.readonly ? "Detail" : "Ubah", "edit", item.code));
      row.append(name, value, source, action);
      body.append(row);
    }
    table.append(node("caption", `${items.length} parameter · Halaman ${page} dari ${pages}`), head, body);
    const wrap = node("div", "", "settings-live-table-wrap");
    wrap.tabIndex = 0;
    wrap.setAttribute("role", "region");
    wrap.setAttribute("aria-label", "Daftar parameter. Geser mendatar untuk melihat seluruh kolom.");
    wrap.append(table);
    const navigation = node("div", "", "product-dialog-actions");
    const previous = button("Sebelumnya", "previous");
    previous.disabled ||= page === 1;
    const next = button("Berikutnya", "next");
    next.disabled ||= page === pages;
    const review = button(`Tinjau ${drafts.size} draf`, "review", "", true);
    review.disabled ||= drafts.size === 0;
    navigation.append(previous, next, review);
    section.append(wrap, navigation);
    root.append(section);
  }

  function editorValues()
  {
    const form = document.getElementById("settings-live-editor");
    if (!form)
    {
      return null;
    }
    return Object.fromEntries(parameter(form.dataset.code).fields.map((field) =>
    {
      const input = form.elements.namedItem(field.key);
      return [field.key, field.type === "boolean" ? input.checked : field.type === "number" ? input.valueAsNumber : input.value];
    }));
  }

  function edit(code)
  {
    const item = parameter(code);
    const form = node("form", "", "settings-live-editor");
    form.id = "settings-live-editor";
    form.dataset.code = code;
    const values = drafts.get(code)?.values || item.values;
    form.append(node("h2", `${item.code} · ${item.name}`), node("p", item.description));
    form.append(node("p", item.readonly ? item.lockedReason || "Parameter ini hanya dapat dilihat." : item.effect, "secondary-text"));
    for (const field of item.fields)
    {
      const label = node("label", field.label + (field.unit ? ` (${field.unit})` : ""), "product-field");
      const input = document.createElement("input");
      input.name = field.key;
      input.type = field.type === "boolean" ? "checkbox" : field.type;
      input.disabled = item.readonly;
      if (field.type === "boolean")
      {
        input.checked = values[field.key];
      }
      else
      {
        input.value = values[field.key];
        input.required = true;
        if (field.type === "number")
        {
          input.min = field.min;
          input.max = field.max;
          input.step = field.step;
        }
      }
      label.append(input);
      form.append(label);
    }
    const actions = node("div", "", "product-dialog-actions");
    actions.append(button("Tutup", "close"));
    if (!item.readonly)
    {
      const add = button("Tambahkan ke tinjauan", "stage", code, true);
      add.type = "submit";
      actions.append(add);
    }
    form.append(actions);
    dialog.replaceChildren(form);
    dialog.setAttribute("aria-label", item.name);
    dialog.removeAttribute("aria-labelledby");
    dialog.showModal();
    editorInitial = JSON.stringify(editorValues());
  }

  function closeEditor()
  {
    if (JSON.stringify(editorValues()) === editorInitial)
    {
      dialog.close();
      return;
    }
    if (!document.getElementById("settings-discard-warning"))
    {
      const warning = node("div", "", "settings-live-change");
      warning.id = "settings-discard-warning";
      warning.setAttribute("role", "alert");
      warning.append(node("p", "Isian belum ditambahkan ke tinjauan. Buang isian ini?"),
        button("Lanjut mengedit", "keep"), button("Buang isian", "discard"));
      dialog.append(warning);
    }
  }

  function renderReview()
  {
    const previousForm = document.getElementById("settings-live-review");
    if (previousForm)
    {
      reviewNotes = { reason: previousForm.elements.reason.value, reference: previousForm.elements.reference.value };
    }
    view = "review";
    renderTabs();
    const section = heading("Tinjau perubahan", "Perubahan disimpan bersama. Nilai baru dipakai pada tindakan berikutnya yang memakai parameter terkait.");
    root.replaceChildren(section);
    if (!drafts.size)
    {
      section.append(node("p", "Belum ada draf. Pilih parameter operasional yang ingin diubah."), button("Buka parameter", "list"));
      return;
    }
    let sensitive = false;
    let conflicts = false;
    for (const [code, draft] of drafts)
    {
      const item = parameter(code);
      const entry = node("div", "", "settings-live-change");
      entry.append(node("h3", `${code} · ${item.name}`));
      for (const field of item.fields.filter((field) => item.values[field.key] !== draft.values[field.key]))
      {
        entry.append(node("p", `${field.label}: ${display(field, item.values[field.key])} → ${display(field, draft.values[field.key])}`));
      }
      if (draft.expectedVersion !== item.version)
      {
        conflicts = true;
        entry.append(node("p", "Nilai aktif sudah berubah. Periksa perbedaannya sebelum memakai revisi terbaru."),
          button("Gunakan revisi terbaru", "rebase", code));
      }
      entry.append(button("Ubah draf", "edit", code), button("Hapus draf", "remove", code));
      section.append(entry);
      sensitive ||= item.sensitive;
    }
    const form = node("form", "", "settings-live-editor");
    form.id = "settings-live-review";
    for (const [name, label, type, minimum, maximum] of [
      ["reason", "Alasan perubahan", "text", 5, 500], ["reference", "Referensi CR/ADR", "text", 3, 150],
      ["currentPassword", "Kata sandi SuperAdmin", "password", 1, 128],
      ...(sensitive ? [["mfaCode", "Kode autentikator baru", "text", 6, 6]] : [])])
    {
      const field = node("label", label, "product-field");
      const input = document.createElement("input");
      input.name = name;
      input.type = type;
      input.required = true;
      input.minLength = minimum;
      input.maxLength = maximum;
      input.value = reviewNotes[name] || "";
      input.autocomplete = name === "currentPassword" ? "current-password" : name === "mfaCode" ? "one-time-code" : "off";
      if (name === "mfaCode")
      {
        input.inputMode = "numeric";
        input.pattern = "[0-9]{6}";
      }
      field.append(input);
      form.append(field);
    }
    if (sensitive)
    {
      const label = node("label", "", "product-check");
      const check = document.createElement("input");
      check.type = "checkbox";
      check.name = "reviewed";
      check.required = true;
      label.append(check, document.createTextNode("Dampak perubahan telah ditinjau. Gunakan kode autentikator yang belum dipakai saat login."));
      form.append(label);
    }
    const submit = button("Simpan pengaturan", "save", "", true);
    submit.type = "submit";
    submit.disabled ||= needsRecheck || conflicts;
    form.append(submit, button("Periksa nilai terbaru", "reload"));
    section.append(form);
  }

  async function read()
  {
    if (busy)
    {
      return;
    }
    busy = true;
    root.setAttribute("aria-busy", "true");
    try
    {
      await client.loadConfiguration({ force: true });
      snapshot = await client.request("/super/parameters");
      needsRecheck = false;
      for (const [code, draft] of drafts)
      {
        if (JSON.stringify(draft.values) === JSON.stringify(parameter(code).values))
        {
          drafts.delete(code);
        }
      }
      busy = false;
      view === "review" ? renderReview() : renderList();
    }
    catch (error)
    {
      busy = false;
      notify(error.message, "error");
      if (!snapshot)
      {
        root.replaceChildren(heading("Pengaturan belum tersedia", "Muat kembali untuk memeriksa layanan dan akses akun."));
        root.append(button("Coba lagi", "reload"));
      }
    }
    finally
    {
      busy = false;
      root.setAttribute("aria-busy", "false");
    }
  }

  async function save(form)
  {
    if (busy || needsRecheck)
    {
      return;
    }
    busy = true;
    const submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    submit.textContent = "Menyimpan pengaturan…";
    const values = Object.fromEntries(new FormData(form));
    reviewNotes = { reason: values.reason, reference: values.reference };
    try
    {
      snapshot = await client.request("/super/parameters", { ...values, reviewed: values.reviewed === "on",
        changes: [...drafts].map(([code, draft]) => ({ code, ...draft })) }, { method: "PUT" });
      drafts.clear();
      reviewNotes = { reason: "", reference: "" };
      busy = false;
      renderList();
      notify("Pengaturan tersimpan dan perubahan telah dicatat pada audit.");
    }
    catch (error)
    {
      needsRecheck = ["PARAMETER_CONFLICT", "CSRF_EXPIRED", "timeout", "service"].includes(error.code) || error.status === 503;
      notify(error.message + (needsRecheck ? " Periksa nilai terbaru sebelum menyimpan lagi. Draf tetap tersedia." : ""), "error");
    }
    finally
    {
      busy = false;
      for (const name of ["currentPassword", "mfaCode"])
      {
        if (form.elements.namedItem(name))
        {
          form.elements.namedItem(name).value = "";
        }
      }
      submit.disabled = needsRecheck;
      submit.textContent = "Simpan pengaturan";
    }
  }

  async function history()
  {
    if (busy)
    {
      return;
    }
    view = "history";
    renderTabs();
    const section = heading("Riwayat pengaturan", "Menampilkan hingga 100 peristiwa terbaru yang dicatat server.");
    root.replaceChildren(section);
    try
    {
      const result = await client.request("/super/parameters/history");
      if (!result.entries.length)
      {
        section.append(node("p", "Belum ada perubahan pengaturan yang tercatat."));
      }
      for (const entry of result.entries)
      {
        const details = document.createElement("details");
        const at = new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Jakarta" })
          .format(new Date(entry.at));
        details.append(node("summary", `${at} WIB · ${entry.actor} · ${entry.result}`));
        details.append(node("p", entry.reason || "Inisialisasi atau penolakan tindakan."));
        for (const change of entry.after?.changes || [])
        {
          const before = entry.before?.changes?.find((item) => item.code === change.code);
          details.append(node("h3", `${change.code} · revisi ${change.version}`));
          for (const field of change.fields)
          {
            const oldValue = before?.fields.find((item) => item.name === field.name)?.value ?? "—";
            details.append(node("p", `${field.name}: ${oldValue} → ${field.value}`));
          }
        }
        if (entry.after?.reference)
        {
          details.append(node("p", "Referensi: " + entry.after.reference));
        }
        section.append(details);
      }
    }
    catch (error)
    {
      section.append(node("p", error.message), button("Coba lagi", "history"));
    }
  }

  document.addEventListener("submit", (event) =>
  {
    const form = event.target;
    if (!["settings-live-editor", "settings-live-review", "settings-live-filter"].includes(form.id))
    {
      return;
    }
    event.preventDefault();
    if (busy)
    {
      return;
    }
    if (form.id === "settings-live-review")
    {
      save(form);
    }
    else if (form.id === "settings-live-filter")
    {
      search = form.elements.search.value.trim();
      group = form.elements.group.value;
      page = 1;
      renderList();
    }
    else
    {
      const code = form.dataset.code;
      drafts.set(code, { values: editorValues(), expectedVersion: drafts.get(code)?.expectedVersion ?? parameter(code).version });
      dialog.close();
      renderList();
      notify(`${code} ditambahkan ke tinjauan; belum disimpan.`);
    }
  });
  document.addEventListener("click", (event) =>
  {
    const control = event.target.closest("[data-parameter-action]");
    if (!control || control.disabled || busy)
    {
      return;
    }
    const action = control.dataset.parameterAction;
    const code = control.dataset.code;
    if (action === "edit")
    {
      edit(code);
    }
    else if (action === "review")
    {
      renderReview();
    }
    else if (action === "history")
    {
      history();
    }
    else if (action === "reload")
    {
      read();
    }
    else if (action === "list")
    {
      renderList();
    }
    else if (action === "close")
    {
      closeEditor();
    }
    else if (action === "discard")
    {
      dialog.close();
    }
    else if (action === "keep")
    {
      document.getElementById("settings-discard-warning")?.remove();
    }
    else if (action === "previous" || action === "next")
    {
      page += action === "next" ? 1 : -1;
      renderList();
    }
    else if (action === "remove")
    {
      drafts.delete(code);
      renderReview();
    }
    else if (action === "rebase")
    {
      drafts.get(code).expectedVersion = parameter(code).version;
      renderReview();
    }
  });
  dialog.addEventListener("cancel", (event) =>
  {
    event.preventDefault();
    closeEditor();
  });
  window.addEventListener("beforeunload", (event) =>
  {
    if (drafts.size || (dialog.open && JSON.stringify(editorValues()) !== editorInitial))
    {
      event.preventDefault();
      event.returnValue = "";
    }
  });
  root.replaceChildren(heading("Memuat pengaturan", "Memeriksa sesi dan nilai aktif…"));
  window.RylvaStaffSession.ready.then((account) =>
  {
    if (account?.role === "SUPERADMIN")
    {
      read();
    }
  });
})();
