"use strict";

(() =>
{
  const root = document.getElementById("audit-view");
  const reloadButton = document.getElementById("audit-reload");
  const client = window.RylvaBackend?.channel("/staff/auth/config");
  const resultLabels = { BERHASIL: "Berhasil", GAGAL: "Gagal", DITOLAK: "Ditolak" };
  const actionLabels =
  {
    STAFF_LOGIN_SUCCEEDED: "Login staf berhasil",
    STAFF_BACKUP_LOGIN_SUCCEEDED: "Login memakai kode cadangan",
    STAFF_LOGIN_FAILED: "Login staf gagal",
    STAFF_MFA_FAILED: "Verifikasi MFA gagal",
    STAFF_LOGOUT: "Staf keluar dari akun",
    STAFF_INVITATION_CREATED: "Undangan Admin dibuat",
    STAFF_INVITATION_REISSUED: "Undangan Admin diterbitkan ulang",
    STAFF_INVITATION_REVOKED: "Undangan Admin dibatalkan",
    STAFF_ACCOUNT_DEACTIVATED: "Akun Admin dinonaktifkan",
    STAFF_ACCOUNT_REACTIVATED: "Akun Admin diaktifkan kembali",
    STAFF_MFA_RESET: "MFA Admin direset",
    STAFF_PROFILE_UPDATED: "Profil staf diperbarui",
    STAFF_PASSWORD_CHANGED: "Kata sandi staf diubah",
    STAFF_SESSION_REVOKED: "Sesi perangkat staf diakhiri",
    SYSTEM_PARAMETERS_INITIALIZED: "Baseline parameter disiapkan",
    SYSTEM_PARAMETERS_UPDATED: "Pengaturan sistem diperbarui",
    SYSTEM_PARAMETERS_ACCESS_DENIED: "Akses pengaturan sistem ditolak",
    TAXONOMY_SAVE: "Definisi kategori atau atribut disimpan",
    TAXONOMY_DELETE: "Definisi kategori atau atribut dihapus",
    TAXONOMY_OPTION_SAVE: "Pilihan atribut disimpan",
    TAXONOMY_OPTION_DELETE: "Pilihan atribut dihapus",
    TAXONOMY_CHANGE_DENIED: "Perubahan kategori atau atribut ditolak",
    PRODUCT_SAVED: "Produk disimpan",
    PRODUCT_VARIANT_SAVED: "Varian produk disimpan",
    PRODUCT_ATTRIBUTE_SAVED: "Atribut produk disimpan",
    PRODUCT_DELETED: "Produk dihapus",
    PRODUCT_VARIANT_DELETED: "Varian produk dihapus",
    PRODUCT_CHANGE_DENIED: "Perubahan produk ditolak",
    SUPERADMIN_RECOVERY_PROOF_QUEUED: "Kode pemulihan SuperAdmin diantrekan",
    SUPERADMIN_RECOVERY_REQUESTED: "Pemulihan SuperAdmin diajukan",
    SUPERADMIN_RECOVERY_APPROVED: "Pemulihan SuperAdmin disetujui",
    SUPERADMIN_RECOVERY_REJECTED: "Pemulihan SuperAdmin ditolak",
    SUPERADMIN_EMERGENCY_CREDENTIAL_RESET: "Reset darurat kredensial SuperAdmin (CLI)",
    PAYMENT_RECONCILIATION_VERIFIED: "Status pembayaran diverifikasi ke gateway",
    PAYMENT_RECONCILIATION_PROPOSED: "Usulan penyelesaian selisih pembayaran diajukan",
    PAYMENT_RECONCILIATION_DECIDED: "Keputusan penyelesaian selisih pembayaran",
    FINANCIAL_REPORT_EXPORTED: "Laporan keuangan diekspor",
    SENSITIVE_APPROVAL_DECIDED: "Keputusan persetujuan sensitif dicatat",
    CUSTOMER_DEACTIVATED: "Akun pelanggan dinonaktifkan sementara",
    CUSTOMER_REACTIVATED: "Akun pelanggan diaktifkan kembali",
    CUSTOMER_EXPORTED: "Daftar pelanggan diekspor",
    AUDIT_LIST_VIEWED: "Daftar audit dibaca",
    AUDIT_ENTRY_VIEWED: "Detail audit dibaca",
    AUDIT_ENTRY_ACCESS_DENIED: "Akses catatan audit ditolak",
    CUSTOMER_DELETION_REQUESTED: "Penghapusan akun pelanggan diajukan",
    CUSTOMER_ANONYMIZED: "Akun pelanggan dianonimkan"
  };
  let parameters = new URLSearchParams(location.search);
  let busy = false;
  let actor = null;
  let loadVersion = 0;

  function node(tag, text = "", className = "")
  {
    const element = document.createElement(tag);
    element.textContent = text;
    element.className = className;
    return element;
  }

  function button(label, callback, disabled = false)
  {
    const control = node("button", label, "queue-button");
    control.type = "button";
    control.disabled = disabled;
    control.addEventListener("click", callback);
    return control;
  }

  function time(value)
  {
    return new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Jakarta" })
      .format(new Date(value)) + " WIB";
  }

  function navigate(values, fresh = false)
  {
    if (busy)
    {
      return;
    }
    if (fresh)
    {
      parameters.delete("snapshotId");
      parameters.delete("page");
      parameters.delete("entry");
    }
    for (const [key, value] of Object.entries(values))
    {
      if (value === null || value === "")
      {
        parameters.delete(key);
      }
      else
      {
        parameters.set(key, String(value));
      }
    }
    parameters.delete("role");
    history.pushState(null, "", location.pathname + "?" + parameters);
    load();
  }

  function panel(title, copy = "")
  {
    const section = node("section", "", "product-panel audit-panel");
    section.append(node("h2", title));
    if (copy)
    {
      section.append(node("p", copy, "secondary-text"));
    }
    return section;
  }

  function field(labelText, key, type)
  {
    const wrapper = node("div", "", "product-field");
    const label = node("label", labelText);
    const input = node("input");
    input.id = "audit-server-" + key;
    input.name = key;
    input.type = type;
    input.value = parameters.get(key) || "";
    if (type === "search")
    {
      input.maxLength = 100;
    }
    label.htmlFor = input.id;
    wrapper.append(label, input);
    return wrapper;
  }

  function renderFilters()
  {
    const form = node("form", "", "audit-server-filters");
    form.append(field("Cari tindakan atau objek", "search", "search"), field("Dari tanggal (WIB)", "from", "date"),
      field("Sampai tanggal (WIB)", "to", "date"));
    const wrapper = node("div", "", "product-field");
    const label = node("label", "Hasil tindakan");
    const select = node("select");
    select.name = "result";
    select.id = "audit-server-result";
    for (const [value, text] of [["", "Semua hasil"], ...Object.entries(resultLabels)])
    {
      const option = node("option", text);
      option.value = value;
      select.append(option);
    }
    select.value = parameters.get("result") || "";
    label.htmlFor = select.id;
    wrapper.append(label, select);
    const submit = node("button", "Terapkan filter", "queue-button queue-button--primary");
    submit.type = "submit";
    form.append(wrapper, submit, button("Reset filter", () => navigate({ search: null, from: null, to: null, result: null }, true)));
    form.addEventListener("submit", (event) =>
    {
      event.preventDefault();
      navigate(Object.fromEntries(new FormData(form)), true);
    });
    root.append(form);
  }

  function renderList(data)
  {
    parameters.set("snapshotId", String(data.snapshotId));
    parameters.set("page", String(data.page));
    history.replaceState(null, "", location.pathname + "?" + parameters);
    renderFilters();
    const section = panel("Riwayat aktivitas", `${data.total} catatan. Halaman ${data.page} dari ${data.pageCount}.`);
    if (!data.entries.length)
    {
      section.append(node("p", "Belum ada catatan yang sesuai. Ubah filter atau muat ulang untuk membaca aktivitas terbaru."));
    }
    else
    {
      const table = node("table", "", "audit-table");
      table.append(node("caption", "Catatan audit terbaru terlebih dahulu", "sr-only"));
      const headings = ["Waktu", "Pelaku", "Aktivitas", "Objek", "Hasil tindakan", "Tindakan"];
      const head = node("thead");
      const row = node("tr");
      for (const heading of headings)
      {
        const cell = node("th", heading);
        cell.scope = "col";
        row.append(cell);
      }
      head.append(row);
      const body = node("tbody");
      for (const entry of data.entries)
      {
        const row = node("tr");
        const values = [time(entry.at), `${entry.actorName} · ${entry.role}`, actionLabels[entry.action] || entry.action,
          `${entry.objectType} · ${entry.objectId}`, resultLabels[entry.result] || entry.result];
        values.forEach((value, index) =>
        {
          const cell = node("td", value);
          cell.dataset.label = headings[index];
          row.append(cell);
        });
        const action = node("td");
        action.dataset.label = "Tindakan";
        const open = button("Buka", () => navigate({ entry: entry.id }));
        open.setAttribute("aria-label", `Buka catatan ${entry.id}`);
        action.append(open);
        row.append(action);
        body.append(row);
      }
      table.append(head, body);
      section.append(table);
    }
    const pagination = node("nav", "", "audit-server-pagination");
    pagination.setAttribute("aria-label", "Halaman riwayat audit");
    pagination.append(button("Sebelumnya", () => navigate({ page: data.page - 1 }), data.page <= 1),
      node("span", `${data.page} / ${data.pageCount}`),
      button("Berikutnya", () => navigate({ page: data.page + 1 }), data.page >= data.pageCount));
    section.append(pagination);
    root.append(section);
  }

  function renderDetail(entry)
  {
    root.append(button("Kembali ke daftar", () => navigate({ entry: null })));
    const header = panel(actionLabels[entry.action] || entry.action, `${time(entry.at)} · ${resultLabels[entry.result] || entry.result}`);
    const details = node("dl", "", "audit-definition");
    for (const [label, value] of [["Kode tindakan", entry.action], ["Pelaku", entry.actorName], ["Peran saat tindakan", entry.role],
      ["Sumber", entry.source], ["Objek", `${entry.objectType} · ${entry.objectId}`],
      ["Alamat IP", entry.ip], ["ID permintaan", entry.requestId || "Tidak tercatat"]])
    {
      details.append(node("dt", label), node("dd", value));
    }
    header.append(details);
    root.append(header);
    const changes = panel("Perubahan yang tercatat");
    for (const [label, value] of [["Sebelum", entry.before], ["Sesudah", entry.after]])
    {
      changes.append(node("h3", label), node("pre", value === null ? "Tidak ada snapshot" : JSON.stringify(value, null, 2), "audit-server-snapshot"));
    }
    changes.append(node("h3", "Alasan"), node("p", entry.reason || "Tidak tercatat"));
    root.append(changes);
  }

  async function load()
  {
    const version = ++loadVersion;
    busy = true;
    reloadButton.disabled = true;
    root.setAttribute("aria-busy", "true");
    root.textContent = "Memuat riwayat…";
    try
    {
      if (!client)
      {
        throw new Error("Layanan audit belum dimuat. Muat ulang halaman.");
      }
      await client.loadConfiguration({ force: true });
      actor = (await client.request("/staff/auth/session")).account;
      document.documentElement.dataset.staffRole = actor.role;
      const title = actor.role === "SUPERADMIN" ? "Audit Log" : "Aktivitas Saya";
      document.getElementById("audit-title").textContent = title;
      document.getElementById("audit-subtitle").textContent = actor.role === "SUPERADMIN"
        ? "Telusuri pelaku, perubahan, dan hasil tindakan yang dicatat server."
        : "Riwayat ini hanya memuat tindakan milik akun Anda.";
      document.getElementById("preview-role").textContent = actor.name;
      document.getElementById("profile-name").textContent = actor.name;
      document.getElementById("audit-breadcrumb").querySelector('[aria-current="page"]').textContent = title;
      const initials = actor.name.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join("").toUpperCase();
      document.querySelectorAll(".profile-avatar").forEach((avatar) =>
      {
        avatar.textContent = initials;
        if (avatar.hasAttribute("aria-label"))
        {
          avatar.setAttribute("aria-label", actor.name);
        }
      });
      document.querySelectorAll("[data-superadmin-only]").forEach((element) => element.hidden = actor.role !== "SUPERADMIN");
      document.title = `${title} | RylVa Green`;
      const query = new URLSearchParams();
      for (const key of ["page", "snapshotId", "search", "from", "to", "result"])
      {
        if (parameters.has(key))
        {
          query.set(key, parameters.get(key));
        }
      }
      const entry = parameters.get("entry");
      const data = await client.request(entry ? "/api/staff/audit/entry?id=" + encodeURIComponent(entry)
        : "/api/staff/audit?" + query);
      if (version !== loadVersion)
      {
        return;
      }
      parameters.delete("role");
      root.replaceChildren();
      if (entry)
      {
        renderDetail(data.entry);
      }
      else
      {
        renderList(data);
      }
    }
    catch (error)
    {
      if (version !== loadVersion)
      {
        return;
      }
      root.replaceChildren();
      const message = panel("Riwayat belum dapat dibaca", error.message);
      message.setAttribute("role", "alert");
      message.append(button("Coba lagi", load));
      if (parameters.has("entry"))
      {
        message.append(button("Kembali ke daftar", () => navigate({ entry: null })));
      }
      if (error.status === 401 || error.status === 403)
      {
        const login = node("a", "Masuk dengan akun staf", "queue-text-button");
        login.href = "../auth/staff-login.html";
        message.append(login);
      }
      root.append(message);
    }
    finally
    {
      if (version === loadVersion)
      {
        busy = false;
        reloadButton.disabled = false;
        root.removeAttribute("aria-busy");
      }
    }
  }

  document.querySelector(".product-preview-controls").hidden = true;
  const footer = document.querySelector(".queue-footer p:last-child");
  if (footer)
  {
    footer.textContent = "Pembacaan audit dicatat oleh server. Tidak ada tindakan edit atau hapus.";
  }
  reloadButton.addEventListener("click", () => navigate({}, true));
  window.addEventListener("popstate", () =>
  {
    parameters = new URLSearchParams(location.search);
    load();
  });
  load();
})();
