"use strict";

(() =>
{
  if (!window.RylvaStaffSession || !window.RylvaBackend)
  {
    return;
  }
  const dashboard = document.getElementById("Operasional");
  const notice = document.getElementById("dashboard-data-notice");
  const client = window.RylvaBackend.channel("/staff/auth/config");
  const tabs = [...dashboard.querySelectorAll(".filter-tab")];
  const input = document.getElementById("search-orders");
  const filters = { all: "all", "Siap Diproses": "ready", "Sedang Disiapkan": "preparing", Dikirim: "shipping" };
  const orderLabels = { ready: "Siap Diproses", preparing: "Sedang Disiapkan", shipping: "Dikirim", attention: "Perlu Penanganan" };
  const paymentLabels = { paid: "Berhasil", unpaid: "Menunggu", review: "Perlu Ditinjau", refundProcessing: "Refund Diproses",
    refundedPartial: "Dikembalikan Sebagian", refundedFull: "Dikembalikan Penuh", dispute: "Sengketa", failed: "Gagal", expired: "Kedaluwarsa" };
  const shippingLabels = { pending: "Belum Diserahkan", shipping: "Dalam Pengiriman", delivered: "Terkirim", issue: "Terkendala", returned: "Dikembalikan" };
  const stockLabels = { PRODUK_STANDAR: "Produk standar", BUKET_KUSTOM: "Buket kustom", TANAMAN_HIAS: "Tanaman hias",
    PERLENGKAPAN_BERKEBUN: "Perlengkapan berkebun", BENIH_DAN_PUPUK: "Benih dan pupuk", PAKET_BERKEBUN: "Paket berkebun" };
  let account = null;
  const state = { tab: "all", q: "", page: 1 };
  let version = 0;
  let timer = null;
  let loaded = false;
  const money = (amount) => "Rp " + new Intl.NumberFormat("id-ID").format(amount);

  function node(tag, className = "", text = null)
  {
    const result = document.createElement(tag);
    result.className = className;
    if (text !== null)
    {
      result.textContent = String(text);
    }
    return result;
  }

  function link(target, label, className = "text-link")
  {
    const result = node("a", className, label);
    result.href = target.startsWith("#") ? target : window.RylvaQueryRouting?.physicalUrl(target) || target;
    return result;
  }

  function orderLink(order, section = "overview")
  {
    return "/pages/staff/orders-queue.html?order=" + encodeURIComponent(order) + "&detailTab=" + section;
  }

  function date(value)
  {
    return value ? new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeZone: "Asia/Jakarta" }).format(new Date(value + "T00:00:00+07:00"))
      : "Belum terjadwal";
  }

  function badges(order)
  {
    const group = node("div", "status-stack");
    for (const [text, tone] of [[orderLabels[order.status] || order.status, order.status === "ready" ? "success" : "info"],
      [`${order.method}, ${paymentLabels[order.payment] || order.payment}`, order.payment === "paid" ? "success" : "warning"],
      [shippingLabels[order.shipping] || order.shipping, ["issue", "returned"].includes(order.shipping) ? "error" : "info"]])
    {
      group.append(node("span", "status-badge status-" + tone, text));
    }
    return group;
  }

  function renderOrders(data)
  {
    const table = document.getElementById("orders-table");
    const cards = document.getElementById("orders-cards");
    table.replaceChildren();
    cards.replaceChildren();
    if (!data.records.length)
    {
      const row = node("tr");
      const cell = node("td", "empty-state", "Tidak ada pesanan yang sesuai.");
      cell.colSpan = 5;
      row.append(cell);
      table.append(row);
      cards.append(node("p", "empty-state", "Tidak ada pesanan yang sesuai."));
    }
    for (const order of data.records)
    {
      const title = order.items?.[0]?.name || "Rincian pesanan";
      const product = title + (order.items?.length > 1 ? ` +${order.items.length - 1} produk lain` : "");
      const destination = orderLink(order.id);
      const row = node("tr", "order-row");
      const reference = node("td");
      reference.append(link(destination, order.id, "order-number tabular"), node("span", "order-secondary", product),
        node("span", "order-secondary order-customer-fallback", order.customer));
      const schedule = node("td");
      schedule.append(node("span", "order-date", date(order.deliveryDay)), node("span", "order-secondary", order.slotLabel || "Tanpa slot"));
      const status = node("td");
      status.append(badges(order));
      row.append(reference, node("td", "", order.customer), schedule, status, node("td", "order-total tabular", money(order.total)));
      table.append(row);
      const card = node("article", "mobile-order");
      const head = node("div", "mobile-order-head");
      const copy = node("div");
      copy.append(link(destination, order.id, "order-number tabular"), node("p", "", product + " · " + order.customer));
      head.append(copy, node("strong", "tabular", money(order.total)));
      card.append(head, node("p", "", `${date(order.deliveryDay)} · ${order.slotLabel || "Tanpa slot"}`), badges(order));
      cards.append(card);
    }
    document.getElementById("order-count").textContent = `${data.total} pesanan`;
    document.getElementById("order-summary").textContent = data.total === 0 ? "Tidak ada pesanan" : `Menampilkan ${data.offset + 1}–${data.offset + data.records.length} dari ${data.total} pesanan`;
    const pager = document.getElementById("dashboard-order-pagination");
    pager.replaceChildren();
    for (const [label, delta, disabled] of [["Sebelumnya", -1, data.page <= 1], ["Berikutnya", 1, data.page >= data.pages]])
    {
      const button = node("button", "clear-filter", label);
      button.type = "button";
      button.disabled = disabled;
      button.addEventListener("click", () =>
      {
        state.page += delta;
        load();
      });
      pager.append(button);
    }
  }

  function deadline(value, serverTime)
  {
    if (!value)
    {
      return "Tenggat belum tersedia";
    }
    const minutes = Math.ceil((Date.parse(value) - Date.parse(serverTime)) / 60000);
    if (minutes <= 0)
    {
      return `Lewat ${Math.max(1, Math.abs(minutes))} menit`;
    }
    return minutes >= 60 ? `Sisa ${Math.ceil(minutes / 60)} jam` : `Sisa ${minutes} menit`;
  }

  function renderTasks(data)
  {
    const section = document.querySelector('[aria-labelledby="tasks-title"]');
    section.querySelector(".count-label").textContent = `${data.tasks.total} tugas`;
    const urgent = section.querySelector(".urgent-task");
    urgent.replaceChildren();
    const list = section.querySelector(".task-list");
    list.replaceChildren();
    const first = data.tasks.items[0];
    urgent.hidden = !first || !first.deadline || Date.parse(first.deadline) > Date.parse(data.serverNow);
    if (!urgent.hidden)
    {
      const row = node("div", "urgent-title");
      row.append(node("h3", "", first.title), node("span", "deadline", deadline(first.deadline, data.serverNow)));
      urgent.append(row, link(orderLink(first.orderNo), first.orderNo));
    }
    for (const task of data.tasks.items.slice(urgent.hidden ? 0 : 1))
    {
      const row = node("li");
      const description = node("span");
      description.append(node("strong", "", task.title), node("small", "", `${task.orderNo} · ${deadline(task.deadline, data.serverNow)}`));
      row.append(description, link(orderLink(task.orderNo), "Tinjau", "task-action"));
      list.append(row);
    }
    if (!data.tasks.total)
    {
      list.append(node("li", "empty-state", "Tidak ada tugas yang perlu ditindaklanjuti."));
    }
  }

  function renderPayments(data)
  {
    const section = document.querySelector('[aria-labelledby="payment-review-title"]');
    section.querySelector(".section-heading p").textContent = `${data.summary.paymentReview} kasus menunggu pemeriksaan.`;
    const list = section.querySelector(".review-list");
    list.replaceChildren();
    for (const item of data.paymentItems)
    {
      const row = node("li");
      const copy = node("span");
      copy.append(node("strong", "", item.id), node("small", "", item.case?.replaceAll("_", "-") || item.status.replaceAll("_", " ")));
      row.append(copy, link(orderLink(item.id), "Periksa"));
      list.append(row);
    }
    if (!data.paymentItems.length)
    {
      list.append(node("li", "empty-state", "Tidak ada pembayaran yang perlu ditinjau."));
    }
    document.getElementById("payment-review-note").textContent = account.role === "SUPERADMIN"
      ? "Rekonsiliasi manual tersedia melalui menu Rekonsiliasi." : "Rekonsiliasi manual diteruskan ke SuperAdmin.";
  }

  function stockMeter(label, available, total)
  {
    const track = node("div", "stock-track");
    const level = total > 0 ? Math.round(available / total * 100) : 0;
    track.style.setProperty("--stock-level", `${level}%`);
    track.setAttribute("role", "meter");
    track.setAttribute("aria-label", label);
    track.setAttribute("aria-valuemin", "0");
    track.setAttribute("aria-valuemax", "100");
    track.setAttribute("aria-valuenow", String(level));
    track.setAttribute("aria-valuetext", `${available} dari ${total}`);
    track.append(node("span"));
    return track;
  }

  function renderStock(data)
  {
    const total = data.stockGroups.reduce((sum, group) => sum + Number(group.total), 0);
    const inventory = document.getElementById("inventory");
    const summary = inventory.querySelector(".stock-summary");
    summary.replaceChildren();
    for (const [value, name] of [[total, "SKU aktif merchandise"], [data.material.total, "Jenis bahan produksi aktif"]])
    {
      const line = node("p");
      line.append(node("strong", "tabular", value), node("small", "", name));
      summary.append(line);
    }
    inventory.querySelector(".stock-domain-note").textContent = "Stok jual dan bahan produksi";
    inventory.querySelector(".stock-domain-head span").textContent = "SKU tersedia / aktif";
    const rows = inventory.querySelector(".stock-rows");
    rows.replaceChildren();
    for (const group of data.stockGroups)
    {
      const label = stockLabels[group.kind] || group.kind;
      const row = node("div", "stock-row");
      const heading = node("div", "stock-row-head");
      heading.append(node("span", "", label), node("strong", "tabular", `${group.available} / ${group.total}`));
      row.append(heading, stockMeter(label, Number(group.available), Number(group.total)));
      rows.append(row);
    }
    if (!data.stockGroups.length)
    {
      rows.append(node("p", "empty-state", "Belum ada SKU aktif."));
    }
    const material = inventory.querySelector(".stock-materials");
    material.querySelector(".stock-domain-head span").textContent = `${data.material.available} / ${data.material.total}`;
    material.querySelector(".stock-track").replaceWith(stockMeter("Jenis bahan tersedia", data.material.available, data.material.total));
    material.querySelector("p").textContent = `${data.material.lowCount} jenis bahan mencapai ambang rendah.`;
    const restock = document.querySelector(".restock-section");
    restock.querySelector(".section-heading p").textContent = `${data.summary.lowStock} SKU perlu diperiksa.`;
    restock.querySelector(".stock-threshold").textContent = "Ambang stok mengikuti konfigurasi SKU.";
    const list = restock.querySelector(".restock-list");
    list.replaceChildren();
    for (const item of data.restock)
    {
      const row = node("li");
      const name = node("span");
      name.append(link("/pages/staff/products.html?product=" + encodeURIComponent(item.productId), item.name + (item.variant ? " · " + item.variant : "")),
        node("code", "sku", item.sku));
      row.append(name, node("strong", "tabular", `${item.available} ${String(item.unit).toLowerCase()}`));
      list.append(row);
    }
    if (!data.restock.length)
    {
      list.append(node("li", "empty-state", "Tidak ada SKU di bawah ambang stok."));
    }
    const plant = data.stockGroups.filter((group) => group.kind === "TANAMAN_HIAS").reduce((sum, group) => sum + Number(group.low), 0);
    const totals = restock.querySelectorAll(".restock-totals strong");
    totals[0].textContent = String(plant);
    totals[1].textContent = String(data.summary.lowStock - plant);
    restock.querySelector(".stock-rule").textContent = "Stok tersedia dihitung setelah reservasi aktif.";
    restock.querySelector(".stock-rule").append(" ", link("/pages/staff/products.html?availability=attention", "Lihat stok rendah"));
  }

  function render(data)
  {
    const metrics = [["ready", "/pages/staff/orders-queue.html?tab=ready"], ["dueToday", "/pages/staff/orders-queue.html?tab=all&day=today&shipping=pending"],
      ["paymentReview", account.role === "SUPERADMIN" ? "/pages/superadmin/payment-reconciliation.html" : "#payment-review-title"],
      ["lowStock", "/pages/staff/products.html?availability=attention"]];
    dashboard.querySelectorAll(".stat-strip .stat").forEach((element, index) =>
    {
      const [key, target] = metrics[index];
      const value = element.querySelector(".stat-value");
      value.textContent = String(data.summary[key]);
      if (!value.closest("a"))
      {
        const anchor = link(target, null, "dashboard-metric-link");
        value.replaceWith(anchor);
        anchor.append(value);
      }
    });
    dashboard.querySelectorAll(".stat-strip .stat")[3].querySelector("p span:last-child").textContent = "Ambang masing-masing SKU";
    dashboard.querySelector(".date-label").replaceChildren(node("span", "", date(data.date) + ", WIB"));
    dashboard.querySelector(".attention-strip p").replaceChildren(node("strong", "", "Perlu perhatian sekarang: "), document.createTextNode(`${data.tasks.overdue} tugas lewat tenggat, ${data.summary.complaints} komplain terbuka, dan ${data.summary.lowStock} SKU stok rendah.`));
    dashboard.querySelector('#pesanan .section-heading > a').href = link("/pages/staff/orders-queue.html?tab=all", "").href;
    renderOrders(data.orders);
    renderTasks(data);
    renderPayments(data);
    renderStock(data);
    dashboard.querySelector(".dashboard-footer span:last-child").textContent = "Data operasional toko";
    dashboard.dataset.dashboardReady = "true";
    document.dispatchEvent(new CustomEvent("rylva-dashboard-summary", { detail: data.summary }));
  }

  async function load()
  {
    if (!account)
    {
      return;
    }
    const current = ++version;
    notice.hidden = false;
    notice.textContent = "Memuat data operasional…";
    try
    {
      const result = await client.request("/api/staff/dashboard?" + new URLSearchParams(state));
      if (current !== version)
      {
        return;
      }
      state.page = result.orders.page;
      render(result);
      loaded = true;
      notice.hidden = true;
    }
    catch (error)
    {
      if (current !== version)
      {
        return;
      }
      if (!loaded)
      {
        delete dashboard.dataset.dashboardReady;
      }
      notice.replaceChildren(node("span", "", "Data operasional belum dapat dimuat. "));
      const retry = node("button", "clear-filter", "Coba lagi");
      retry.type = "button";
      retry.addEventListener("click", load);
      notice.append(retry);
    }
  }

  const pager = node("div", "dashboard-order-pagination");
  pager.id = "dashboard-order-pagination";
  document.querySelector(".orders-footer").append(pager);
  const refresh = node("button", "clear-filter", "Perbarui");
  refresh.type = "button";
  refresh.addEventListener("click", load);
  document.querySelector(".heading-actions").append(refresh);
  tabs.forEach((tab) => tab.addEventListener("click", () =>
  {
    state.tab = filters[tab.dataset.filter];
    state.page = 1;
    load();
  }));
  input.maxLength = 100;
  input.addEventListener("input", () =>
  {
    clearTimeout(timer);
    state.q = input.value.trim();
    state.page = 1;
    timer = setTimeout(load, 250);
  });
  document.getElementById("clear-filter").addEventListener("click", () =>
  {
    state.q = "";
    state.tab = "all";
    state.page = 1;
    load();
  });
  window.RylvaStaffSession.ready.then((actor) =>
  {
    account = actor;
    load();
  });
})();
