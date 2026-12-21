"use strict";

window.RylvaNotificationCenter = (() =>
{
  const categories = { all: "Semua jenis", orders: "Pesanan & pengiriman", finance: "Pembayaran & refund",
    stock: "Stok & bahan", security: "Keamanan akun", system: "Informasi sistem" };
  const filters = { all: "Semua", unread: "Belum dibaca", read: "Sudah dibaca", attention: "Perlu tindak lanjut" };
  const deliveryLabels = { MENUNGGU_KIRIM: "Email dalam antrean", SEDANG_DIKIRIM: "Email sedang dikirim",
    GAGAL_SEMENTARA: "Email akan dicoba ulang", TERKIRIM: "Email terkirim", GAGAL_PERMANEN: "Email gagal", DIANTREKAN: "Email dalam antrean", GAGAL: "Email gagal" };

  function node(tag, className = "", value = null)
  {
    const element = document.createElement(tag);
    element.className = className;
    if (value !== null)
    {
      element.textContent = String(value);
    }
    return element;
  }

  function mount(root, staff = false)
  {
    const client = staff ? window.RylvaBackend?.channel("/staff/auth/config") : window.RylvaBackend;
    const endpoint = staff ? "/api/staff/notifications" : "/api/customer/notifications";
    const initialGroup = new URLSearchParams(location.search).get("group");
    const state = { q: "", category: "all", filter: "all", sort: "newest", page: 1,
      group: initialGroup === "system" ? "system" : "orders" };
    const buttonClass = staff ? "queue-button" : "button button-secondary";
    let revision = 0;
    let data = null;
    let busy = false;
    let feedback = "";
    let failed = false;
    let announcementOpen = false;
    let announcementDraft = { title: "", message: "", key: "" };
    root.classList.add("notification-center");

    function button(label, callback, disabled = false, primary = false)
    {
      const control = node("button", primary ? (staff ? "queue-button queue-button--primary" : "button button-primary") : buttonClass, label);
      control.type = "button";
      control.disabled = disabled;
      control.addEventListener("click", callback);
      return control;
    }

    function field(label, values, name)
    {
      const container = node("label", "notification-field");
      const select = node("select");
      for (const [key, text] of Object.entries(values))
      {
        const option = node("option", "", text);
        option.value = key;
        select.append(option);
      }
      select.value = state[name];
      select.addEventListener("change", () =>
      {
        state[name] = select.value;
        state.page = 1;
        load();
      });
      container.append(node("span", "", label), select);
      return container;
    }

    function markBadge(text, tone)
    {
      return node("span", `notification-badge notification-badge--${tone}`, text);
    }

    function render()
    {
      root.replaceChildren();
      const heading = node("div", "notification-heading");
      const copy = node("div");
      const title = node(staff ? "h1" : "h2", "", "Pusat Notifikasi");
      if (!staff)
      {
        title.id = "account-panel-title";
        title.tabIndex = -1;
      }
      copy.append(title,
        node("p", "notification-muted", staff ? "Pantau pemberitahuan dan pekerjaan yang memerlukan perhatian." : "Pantau pembaruan pesanan, pembayaran, dan akun Anda."));
      heading.append(copy, button("Perbarui", load, busy));
      root.append(heading);
      if (feedback)
      {
        const message = node("p", `notification-feedback${failed ? " notification-feedback--error" : ""}`, feedback);
        message.setAttribute("role", failed ? "alert" : "status");
        root.append(message);
      }
      if (!data)
      {
        const status = node("div", "notification-empty");
        status.setAttribute("role", "status");
        status.append(node("strong", "", busy ? "Memuat notifikasi…" : "Notifikasi belum dapat dimuat"));
        if (busy)
        {
          status.append(node("div", "notification-skeleton"), node("div", "notification-skeleton"));
        }
        else
        {
          status.append(button("Coba lagi", load, false, true));
        }
        root.append(status);
        return;
      }
      const tabs = node("nav", "notification-group-tabs");
      tabs.setAttribute("aria-label", "Jenis pemberitahuan");
      for (const [group, label, count] of [["orders", "Pesanan", data.counts.unreadOrders], ["system", "Sistem", data.counts.unreadSystem]])
      {
        const tab = button(count > 0 ? `${label} (${count})` : label, () =>
        {
          state.group = group;
          state.category = "all";
          state.page = 1;
          load();
        }, busy);
        tab.classList.add("notification-group-tab");
        tab.setAttribute("aria-current", state.group === group ? "page" : "false");
        tabs.append(tab);
      }
      root.append(tabs);
      if (staff && state.group === "system" && document.documentElement.dataset.staffRole === "SUPERADMIN")
      {
        root.append(button(announcementOpen ? "Tutup formulir pengumuman" : "Buat pengumuman toko", () =>
        {
          announcementOpen = !announcementOpen;
          render();
        }, busy, true));
        if (announcementOpen)
        {
          const form = node("form", "notification-announcement-form");
          form.append(node("h3", "", "Pengumuman toko"), node("p", "notification-muted", "Informasi pemeliharaan atau pembaruan toko tampil pada tab Sistem akun aktif."));
          const title = node("input");
          title.value = announcementDraft.title;
          title.setAttribute("aria-label", "Judul pengumuman");
          title.placeholder = "Contoh: Pemeliharaan terjadwal";
          title.required = true;
          title.minLength = 3;
          title.maxLength = 100;
          const message = node("textarea");
          message.value = announcementDraft.message;
          message.setAttribute("aria-label", "Isi pengumuman");
          message.placeholder = "Informasi yang perlu diketahui pelanggan dan staf";
          message.required = true;
          message.minLength = 5;
          message.maxLength = 400;
          message.rows = 3;
          const submit = node("button", "queue-button queue-button--primary", "Terbitkan pengumuman");
          submit.type = "submit";
          submit.disabled = busy;
          form.append(title, message, submit);
          form.addEventListener("submit", async (event) =>
          {
            event.preventDefault();
            if (busy)
            {
              return;
            }
            announcementDraft = { title: title.value.trim(), message: message.value.trim().replace(/\s+/g, " "),
              key: announcementDraft.key || crypto.randomUUID() };
            busy = true;
            submit.disabled = true;
            try
            {
              await client.request(endpoint + "/announcement", announcementDraft);
              announcementOpen = false;
              announcementDraft = { title: "", message: "", key: "" };
              await load();
              if (!failed)
              {
                feedback = "Pengumuman toko telah diterbitkan.";
              }
            }
            catch (error)
            {
              feedback = error.message || "Pengumuman belum dapat diterbitkan.";
              failed = true;
            }
            busy = false;
            render();
          });
          form.addEventListener("input", () =>
          {
            announcementDraft.title = title.value;
            announcementDraft.message = message.value;
          });
          root.append(form);
        }
      }
      const stats = node("div", "notification-stats");
      const metrics = [["Belum dibaca", data.counts.unread], ["Semua notifikasi", data.counts.total]];
      if (staff)
      {
        metrics.splice(1, 0, ["Perlu tindak lanjut", data.counts.attention]);
      }
      for (const [label, value] of metrics)
      {
        const stat = node("div", "notification-stat");
        stat.append(node("span", "notification-muted", label), node("strong", "", value));
        stats.append(stat);
      }
      root.append(stats);
      const controls = node("div", "notification-controls");
      const form = node("form", "notification-search");
      const search = node("input");
      search.type = "search";
      search.maxLength = 100;
      search.placeholder = "Nomor pesanan, tiket, atau judul";
      search.value = state.q;
      search.setAttribute("aria-label", "Cari notifikasi");
      const submit = node("button", buttonClass, "Cari");
      submit.type = "submit";
      form.append(search, submit);
      form.addEventListener("submit", (event) =>
      {
        event.preventDefault();
        state.q = search.value.trim();
        state.page = 1;
        load();
      });
      const filterOptions = staff ? filters : { all: filters.all, unread: filters.unread, read: filters.read };
      const groupCategories = state.group === "orders" ? { all: categories.all, orders: categories.orders, finance: categories.finance }
        : { all: categories.all, system: categories.system, stock: categories.stock, security: categories.security, finance: categories.finance };
      controls.append(form, field("Status", filterOptions, "filter"), field("Jenis", groupCategories, "category"));
      if (staff)
      {
        controls.append(field("Urutan", { newest: "Terbaru dahulu", attention: "Tindak lanjut dahulu" }, "sort"));
      }
      root.append(controls);
      const actions = node("div", "notification-list-head");
      actions.append(node("span", "notification-muted", `${data.total} notifikasi`), button("Tandai hasil dibaca", () =>
        mark({ ...state, all: true, read: true }), busy || data.total === 0 || state.filter === "read"));
      root.append(actions);
      const list = node("ul", "notification-list");
      for (const item of data.items)
      {
        const row = node("li", `notification-row${item.read ? "" : " notification-row--unread"}`);
        const content = node("div", "notification-copy");
        const marks = node("div", "notification-marks");
        marks.append(markBadge(item.read ? "Sudah dibaca" : "Belum dibaca", item.read ? "neutral" : "info"));
        if (staff && item.attention)
        {
          marks.append(markBadge("Perlu tindak lanjut", "warning"));
        }
        if (staff && item.email)
        {
          marks.append(markBadge(deliveryLabels[item.delivery] || "Status email tersedia", item.delivery.includes("GAGAL") ? "error" : "neutral"));
        }
        const time = new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Jakarta" }).format(new Date(item.at));
        content.append(node("h3", "", item.title), marks, node("p", "", item.description),
          node("small", "notification-muted", `${categories[item.category] || categories.system} · ${time} WIB`));
        const rowActions = node("div", "notification-row-actions");
        if (item.target)
        {
          const target = node("a", buttonClass, "Buka detail");
          target.href = window.RylvaQueryRouting?.physicalUrl(item.target) || item.target;
          target.addEventListener("click", async (event) =>
          {
            if (item.read || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)
            {
              return;
            }
            event.preventDefault();
            try
            {
              await client.request(endpoint + "/read", { id: item.id, read: true });
              location.assign(target.href);
            }
            catch (error)
            {
              feedback = error.message || "Notifikasi belum berhasil ditandai.";
              failed = true;
              render();
            }
          });
          rowActions.append(target);
        }
        rowActions.append(button(item.read ? "Tandai belum dibaca" : "Tandai dibaca", () => mark({ id: item.id, read: !item.read }), busy));
        row.append(content, rowActions);
        list.append(row);
      }
      if (!data.items.length)
      {
        const empty = node("div", "notification-empty");
        empty.append(node("strong", "", "Tidak ada notifikasi"), node("p", "notification-muted", "Pemberitahuan baru atau hasil filter akan muncul di sini."));
        root.append(empty);
      }
      else
      {
        root.append(list);
      }
      const pages = Math.max(1, Math.ceil(data.total / data.pageSize));
      const pagination = node("div", "notification-pagination");
      pagination.append(button("Sebelumnya", () =>
      {
        state.page--;
        load();
      }, busy || state.page === 1), node("span", "notification-muted", `${state.page} dari ${pages}`), button("Berikutnya", () =>
      {
        state.page++;
        load();
      }, busy || state.page >= pages));
      root.append(pagination);
    }

    async function load()
    {
      const current = ++revision;
      busy = true;
      failed = false;
      feedback = "";
      render();
      try
      {
        if (!client)
        {
          throw new Error("Layanan notifikasi belum terhubung.");
        }
        const result = await client.request(endpoint + "?" + new URLSearchParams(state));
        if (current !== revision || !root.isConnected)
        {
          return;
        }
        data = result;
        state.page = data.page;
        document.dispatchEvent(new CustomEvent("rylva-notification-count", { detail: { staff, unread: data.counts.unread } }));
      }
      catch (error)
      {
        if (current !== revision || !root.isConnected)
        {
          return;
        }
        feedback = error.message || "Layanan notifikasi belum tersedia.";
        failed = true;
        data = null;
      }
      busy = false;
      render();
    }

    async function mark(values)
    {
      if (busy)
      {
        return;
      }
      busy = true;
      render();
      try
      {
        await client.request(endpoint + "/read", values);
        await load();
        if (!failed)
        {
          feedback = "Status baca diperbarui.";
          render();
        }
      }
      catch (error)
      {
        feedback = error.message || "Perubahan belum tersimpan.";
        failed = true;
        busy = false;
        render();
      }
    }

    load();
  }

  return { mount };
})();
