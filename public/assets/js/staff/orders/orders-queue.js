"use strict";

document.documentElement.classList.add("js");

const liveOrders = window.RylvaBackend;
let snapshotAt = new Date("2026-11-03T11:25:00+07:00");
let todayKey = "2026-11-03";
let tomorrowKey = "2026-11-04";
const pageSize = 5;
const slotDefinitions =
{
  morning:
  {
    label: "Pagi",
    hours: "08.00 sampai 12.00",
    endTime: "12:00:00"
  },
  afternoon:
  {
    label: "Siang",
    hours: "12.00 sampai 16.00",
    endTime: "16:00:00"
  },
  evening:
  {
    label: "Sore",
    hours: "16.00 sampai 20.00",
    endTime: "20:00:00"
  }
};

const orderStatusLabels =
{
  waiting: "Menunggu Pembayaran",
  ready: "Siap Diproses",
  preparing: "Sedang Disiapkan",
  attention: "Perlu Penanganan",
  shipping: "Dikirim",
  delivered: "Terkirim",
  cancelled: "Dibatalkan",
  complete: "Selesai"
};

const paymentStatusLabels =
{
  paid: "Berhasil",
  unpaid: "Menunggu",
  failed: "Gagal",
  expired: "Kedaluwarsa",
  cancelled: "Dibatalkan",
  review: "Perlu Ditinjau",
  refundProcessing: "Refund Diproses",
  refundedPartial: "Dikembalikan Sebagian",
  refundedFull: "Dikembalikan Penuh",
  dispute: "Sengketa"
};

const shippingStatusLabels =
{
  pending: "Belum Diserahkan",
  shipping: "Dalam Pengiriman",
  delivered: "Terkirim",
  issue: "Terkendala",
  returned: "Dikembalikan"
};

const tabDescriptions =
{
  ready: "siap diproses",
  preparing: "sedang disiapkan",
  attention: "perlu penanganan",
  all: "dalam daftar"
};

function makeItem(name, price, sku, variant, quantity = 1, unit = "pot")
{
  return {
    name,
    price,
    sku,
    variant,
    quantity,
    unit
  };
}

function makeOrder(orderData)
{
  return {
    status: "ready",
    payment: "paid",
    method: "Online",
    shipping: "pending",
    deliveryDay: todayKey,
    slot: "afternoon",
    courier: "Kurir instan",
    shippingCost: 20000,
    stockCommitted: true,
    codValidated: false,
    tracking: "Belum diisi",
    greeting: "",
    history: [],
    ...orderData
  };
}

const orders = liveOrders ? [] :
[
  makeOrder({
    id: "RV-261103-A7K9M2",
    customer: "Nadia Putri",
    recipient: "Alya Putri",
    createdAt: "2026-11-03T08:10:00+07:00",
    paidAt: "2026-11-03T08:12:00+07:00",
    slot: "morning",
    shippingCost: 25000,
    greeting: "Selamat atas hari istimewamu. Semoga selalu tumbuh bahagia.",
    items: [makeItem("Buket mawar pastel", 225000, "DEMO-FL-07", "12 tangkai, wrapping krem, pita sage", 1, "buket")]
  }),
  makeOrder({
    id: "RV-261103-C3F8R6",
    customer: "Raka Pratama",
    createdAt: "2026-11-03T08:35:00+07:00",
    paidAt: null,
    payment: "unpaid",
    method: "COD",
    codValidated: true,
    items:
    [
      makeItem("Monstera deliciosa", 128999, "DEMO-PL-02", "Ukuran M, pot nursery"),
      makeItem("Pot terakota", 45000, "DEMO-GD-04", "Diameter 18 cm", 1, "unit")
    ]
  }),
  makeOrder({
    id: "RV-261103-H4T6W8",
    customer: "Fitri Anjani",
    createdAt: "2026-11-03T09:15:00+07:00",
    paidAt: "2026-11-03T09:18:00+07:00",
    slot: "evening",
    shippingCost: 35000,
    courier: "Kurir same-day",
    items: [makeItem("Media tanam organik", 89000, "DEMO-GD-09", "Kemasan 10 liter", 2, "sak")]
  }),
  makeOrder({
    id: "RV-261103-J5N7P3",
    customer: "Wulan Maharani",
    createdAt: "2026-11-03T09:40:00+07:00",
    paidAt: "2026-11-03T09:42:00+07:00",
    deliveryDay: tomorrowKey,
    slot: "morning",
    items: [makeItem("Peace lily", 149000, "DEMO-PL-05", "Ukuran M, pot putih")]
  }),
  makeOrder({
    id: "RV-261103-D8V2X6",
    customer: "Jaya Saputra",
    createdAt: "2026-11-03T10:05:00+07:00",
    paidAt: null,
    payment: "unpaid",
    method: "COD",
    codValidated: true,
    deliveryDay: tomorrowKey,
    shippingCost: 25000,
    items: [makeItem("Pot keramik minimalis", 59000, "DEMO-GD-12", "Warna sand, diameter 15 cm", 2, "unit")]
  }),
  makeOrder({
    id: "RV-261103-K9B3S7",
    customer: "Sinta Larasati",
    createdAt: "2026-11-03T07:50:00+07:00",
    paidAt: "2026-11-03T07:53:00+07:00",
    status: "preparing",
    slot: "morning",
    shippingCost: 25000,
    items: [makeItem("Buket garden rose", 275000, "DEMO-FL-11", "15 tangkai, wrapping ivory", 1, "buket")],
    history: [{ label: "Mulai disiapkan", actor: "Admin RylVa", time: "2026-11-03T10:35:00+07:00" }]
  }),
  makeOrder({
    id: "RV-261103-F6L8Q4",
    customer: "Bima Aditya",
    createdAt: "2026-11-03T08:05:00+07:00",
    paidAt: "2026-11-03T08:08:00+07:00",
    status: "preparing",
    items:
    [
      makeItem("Set alat berkebun", 98000, "DEMO-GD-15", "Sekop dan garpu, 3 alat", 1, "set"),
      makeItem("Media tanam serbaguna", 45000, "DEMO-GD-16", "Kemasan 5 liter", 1, "sak")
    ],
    history: [{ label: "Mulai disiapkan", actor: "Admin RylVa", time: "2026-11-03T10:50:00+07:00" }]
  }),
  makeOrder({
    id: "RV-261103-M2Y6Z8",
    customer: "Dewi Kusuma",
    createdAt: "2026-11-03T09:00:00+07:00",
    paidAt: "2026-11-03T09:04:00+07:00",
    status: "preparing",
    slot: "evening",
    shippingCost: 25000,
    items: [makeItem("Anggrek bulan", 210000, "DEMO-PL-17", "2 tangkai, warna putih")],
    history: [{ label: "Mulai disiapkan", actor: "Admin RylVa", time: "2026-11-03T11:00:00+07:00" }]
  }),
  makeOrder({
    id: "RV-261103-R7C5G9",
    customer: "Livia Amanda",
    createdAt: "2026-11-03T08:00:00+07:00",
    paidAt: "2026-11-03T08:03:00+07:00",
    status: "attention",
    items: [makeItem("Peace lily", 149000, "DEMO-PL-05", "Ukuran M, pot putih")],
    caseInfo:
    {
      code: "PH-06",
      title: "Stok fisik tidak sesuai",
      description: "Peace lily yang dialokasikan ditemukan rusak saat pemeriksaan. Pesanan ditahan sampai solusi disepakati.",
      owner: "Admin RylVa",
      deadline: "2026-11-03T11:05:00+07:00",
      previousStatus: "Sedang Disiapkan",
      nextAction: "Tinjau substitusi atau pemenuhan sebagian dengan persetujuan pelanggan, atau ajukan refund sesuai kewenangan."
    },
    history: [{ label: "Masuk Perlu Penanganan PH-06", actor: "Admin RylVa", time: "2026-11-03T09:05:00+07:00" }]
  }),
  makeOrder({
    id: "RV-261103-T8D4H6",
    customer: "Andi Wijaya",
    createdAt: "2026-11-03T10:45:00+07:00",
    paidAt: null,
    status: "attention",
    payment: "review",
    stockCommitted: false,
    slot: "evening",
    items: [makeItem("Sukulen mix", 129000, "DEMO-PL-21", "3 tanaman dalam pot oval", 1, "set")],
    caseInfo:
    {
      code: "PH-03",
      title: "Nominal pembayaran tidak cocok",
      description: "Pembayaran memerlukan pencocokan dengan bukti transaksi. Pemenuhan belum boleh dilanjutkan.",
      owner: "SuperAdmin RylVa",
      deadline: "2026-11-03T13:00:00+07:00",
      previousStatus: "Menunggu Pembayaran",
      nextAction: "SuperAdmin melakukan rekonsiliasi manual berdasarkan bukti terverifikasi. Admin dapat memeriksa dan mengeskalasi kasus."
    },
    history: [{ label: "Pembayaran perlu ditinjau, PH-03", actor: "Sistem", time: "2026-11-03T11:00:00+07:00" }]
  }),
  makeOrder({
    id: "RV-261103-N6E9U2",
    customer: "Nisa Aulia",
    createdAt: "2026-11-03T07:05:00+07:00",
    paidAt: "2026-11-03T07:08:00+07:00",
    status: "shipping",
    shipping: "shipping",
    slot: "morning",
    tracking: "DEMO-KURIR-01",
    items: [makeItem("Lidah mertua", 99000, "DEMO-PL-23", "Ukuran S, pot nursery")],
    history: [{ label: "Diserahkan ke kurir", actor: "Admin RylVa", time: "2026-11-03T10:30:00+07:00" }]
  }),
  makeOrder({
    id: "RV-261102-P3J7W9",
    customer: "Dimas Prakoso",
    createdAt: "2026-11-02T09:05:00+07:00",
    paidAt: "2026-11-02T09:08:00+07:00",
    status: "complete",
    shipping: "delivered",
    deliveryDay: "2026-11-02",
    slot: "afternoon",
    tracking: "DEMO-KURIR-02",
    items: [makeItem("Pot keramik sage", 79000, "DEMO-GD-25", "Diameter 20 cm", 1, "unit")],
    history: [{ label: "Penerimaan dikonfirmasi", actor: "Pelanggan", time: "2026-11-02T14:30:00+07:00" }]
  })
];

const documentNodes =
{
  rows: document.getElementById("order-rows"),
  rowTemplate: document.getElementById("order-row-template"),
  search: document.getElementById("order-search"),
  filters: document.getElementById("advanced-filters"),
  filtersToggle: document.getElementById("filters-toggle"),
  queueView: document.getElementById("queue-view"),
  detailView: document.getElementById("detail-view"),
  prepareDialog: document.getElementById("prepare-dialog"),
  sidebar: document.getElementById("sidebar"),
  menuOpen: document.getElementById("mobile-open"),
  menuClose: document.getElementById("mobile-close"),
  backdrop: document.getElementById("mobile-backdrop")
};

let state = readUrlState();
let searchTimer;
let refreshTimer;
let lastOpenedOrderId = "";
let livePage = null;
let liveDetail = null;
let liveRequest = null;
let liveKey = "";
let liveState = "loading";
let missingOrder = false;

function readUrlState()
{
  const parameters = new URLSearchParams(window.location.search);
  const validValue = (name, options, fallback) =>
  {
    const value = parameters.get(name);
    return options.includes(value) ? value : fallback;
  };

  return {
    tab: validValue("tab", ["ready", "preparing", "attention", "all"], "ready"),
    stage: validValue("stage", ["all", ...Object.keys(orderStatusLabels)], "all"),
    query: parameters.get("q") || "",
    day: validValue("day", ["all", "today", "tomorrow"], "all"),
    slot: validValue("slot", ["all", "morning", "afternoon", "evening"], "all"),
    payment: validValue("payment", ["all", "paid", "cod", "review", "refundProcessing", "refundedPartial", "refundedFull"], "all"),
    shipping: validValue("shipping", ["all", "pending", "shipping", "delivered", "issue", "returned"], "all"),
    workspace: liveOrders ? "queue" : validValue("workspace", ["queue", "aftercare"], "queue"),
    detailTab: validValue("detailTab", ["overview", "fulfillment", "case", "aftercare", "activity"], "overview"),
    aftercareFilter: validValue("requests", ["all", "cancellation", "refund", "complaint"], "all"),
    page: Math.max(1, Number.parseInt(parameters.get("page"), 10) || 1),
    previewState: liveOrders ? "full" : validValue("state", ["full", "loading", "empty", "error"], "full"),
    role: parameters.get("role") === "superadmin" ? "superadmin" : "admin",
    orderId: parameters.get("order") || ""
  };
}

function writeUrlState(pushEntry = false)
{
  const url = new URL(window.location.href);
  const values =
  {
    tab: state.tab === "ready" ? "" : state.tab,
    stage: state.stage === "all" ? "" : state.stage,
    q: state.query,
    day: state.day === "all" ? "" : state.day,
    slot: state.slot === "all" ? "" : state.slot,
    payment: state.payment === "all" ? "" : state.payment,
    shipping: state.shipping === "all" ? "" : state.shipping,
    page: state.page === 1 ? "" : String(state.page),
    state: state.previewState === "full" ? "" : state.previewState,
    order: state.orderId,
    workspace: state.workspace === "queue" ? "" : state.workspace,
    detailTab: state.detailTab === "overview" ? "" : state.detailTab,
    requests: state.aftercareFilter === "all" ? "" : state.aftercareFilter,
    role: state.role === "superadmin" ? "superadmin" : ""
  };

  Object.entries(values).forEach(([name, value]) =>
  {
    if (value)
    {
      url.searchParams.set(name, value);
    }
    else
    {
      url.searchParams.delete(name);
    }
  });

  try
  {
    const method = pushEntry ? "pushState" : "replaceState";
    window.history[method](null, "", url);
  }
  catch (error)
  {
    console.info("Penyimpanan filter pada URL tidak tersedia.", error.name);
  }
}

function rupiah(value)
{
  return "Rp " + new Intl.NumberFormat("id-ID").format(value);
}

function formatTime(value)
{
  return new Intl.DateTimeFormat("id-ID", {
    hour: "2-digit",
    minute: "2-digit",
    timeZone: "Asia/Jakarta"
  }).format(new Date(value));
}

function formatDate(value)
{
  return new Intl.DateTimeFormat("id-ID", {
    day: "numeric",
    month: "short",
    year: "numeric",
    timeZone: "Asia/Jakarta"
  }).format(new Date(value));
}

function setText(id, value)
{
  document.getElementById(id).textContent = value;
}

function setField(fragment, field, value)
{
  fragment.querySelector(`[data-field="${field}"]`).textContent = value;
}

function getSubtotal(order)
{
  return order.subtotal ?? order.items.reduce((total, item) => total + item.price * item.quantity, 0);
}

function getTotal(order)
{
  return order.total ?? getSubtotal(order) + order.shippingCost;
}

function getFulfillmentItems(order)
{
  return order.operations?.fulfillmentItems || order.items;
}

function getFulfillmentSubtotal(order)
{
  return getFulfillmentItems(order).reduce((total, item) => total + item.price * item.quantity, 0);
}

function getCollectibleTotal(order)
{
  return getTotal(order) - (order.operations?.collectionAdjustment?.reduction || 0);
}

function getItemSummary(order)
{
  const firstItem = order.items[0]?.name || "Rincian item belum tersedia";
  return order.items.length > 1 ? `${firstItem} + ${order.items.length - 1} item` : firstItem;
}

function getSlotEnd(order)
{
  if (liveOrders)
  {
    return order.slotEnd ? new Date(order.slotEnd) : null;
  }
  return new Date(`${order.deliveryDay}T${slotDefinitions[order.slot].endTime}+07:00`);
}

function getRemainingMinutes(value)
{
  return Math.round((new Date(value).getTime() - snapshotAt.getTime()) / 60000);
}

function getUrgency(order)
{
  if (order.caseInfo)
  {
    if (!order.caseInfo.deadline)
    {
      return "";
    }
    const minutes = getRemainingMinutes(order.caseInfo.deadline);
    return minutes < 0 ? `Lewat tenggat ${Math.abs(minutes)} menit` : `Tenggat ${formatTime(order.caseInfo.deadline)} WIB`;
  }

  if (!["ready", "preparing"].includes(order.status))
  {
    return "";
  }

  const end = getSlotEnd(order);
  if (!end)
  {
    return "";
  }
  const minutes = getRemainingMinutes(end);

  if (minutes < 0)
  {
    return `Slot lewat ${Math.abs(minutes)} menit`;
  }

  return minutes <= 60 ? `${minutes} menit ke akhir slot` : "";
}

function getAvailableOrders()
{
  return state.previewState === "empty" ? [] : orders;
}

function getFilteredOrders()
{
  const normalizedQuery = state.query.trim().toLocaleLowerCase("id-ID");

  return getAvailableOrders().filter((order) =>
  {
    const matchesQuery = `${order.id} ${order.customer}`.toLocaleLowerCase("id-ID").includes(normalizedQuery);
    const matchesDay = state.day === "all" || order.deliveryDay === (state.day === "today" ? todayKey : tomorrowKey);
    const matchesSlot = state.slot === "all" || order.slot === state.slot;
    const matchesPayment = state.payment === "all" ||
      (state.payment === "cod" && order.method === "COD" && order.payment === "unpaid") ||
      order.payment === state.payment;
    const matchesShipping = state.shipping === "all" || order.shipping === state.shipping;
    const matchesStage = state.stage === "all" || order.status === state.stage;

    return matchesQuery && matchesDay && matchesSlot && matchesPayment && matchesShipping && matchesStage;
  });
}

function sortByDelivery(firstOrder, secondOrder)
{
  const dateDifference = getSlotEnd(firstOrder).getTime() - getSlotEnd(secondOrder).getTime();

  if (dateDifference !== 0)
  {
    return dateDifference;
  }

  const firstEvent = firstOrder.paidAt || firstOrder.createdAt;
  const secondEvent = secondOrder.paidAt || secondOrder.createdAt;
  return new Date(firstEvent).getTime() - new Date(secondEvent).getTime();
}

function renderAttentionHooks()
{
  if (liveOrders)
  {
    const overdueComplaint = livePage?.overdueComplaint;
    const overdue = overdueComplaint || livePage?.overdue;
    const morning = livePage?.morning;
    const overdueHook = document.getElementById("overdue-hook");
    const deliveryHook = document.getElementById("delivery-hook");
    overdueHook.disabled = !overdue;
    overdueHook.dataset.orderId = overdue?.id || "";
    deliveryHook.disabled = !morning?.count;
    overdueHook.closest(".priority-hook").classList.toggle("priority-hook--inactive", !overdue);
    deliveryHook.closest(".priority-hook").classList.toggle("priority-hook--inactive", !morning?.count);
    setText("case-hook-title", overdue
      ? `${overdue.count} ${overdueComplaint ? "komplain lewat tenggat" : "kasus melewati tenggat"}`
      : livePage ? "Tidak ada kasus lewat tenggat" : "Status tenggat belum tersedia");
    setText("case-hook-copy", overdue ? [overdue.id, overdue.code].filter(Boolean).join(" · ") : "");
    const minutes = morning?.end ? getRemainingMinutes(morning.end) : null;
    setText("delivery-hook-title", minutes === null
      ? livePage ? "Slot pagi hari ini" : "Status slot pagi belum tersedia"
      : minutes < 0 ? `Slot pagi lewat ${Math.abs(minutes)} menit` : `Slot pagi berakhir dalam ${minutes} menit`);
    setText("delivery-hook-copy", morning ? `${morning.count} pesanan belum diserahkan ke kurir.` : "");
    return;
  }
  const availableOrders = getAvailableOrders();
  const overdueOrders = availableOrders
    .filter((order) => order.caseInfo && getRemainingMinutes(order.caseInfo.deadline) < 0)
    .sort((firstOrder, secondOrder) =>
    {
      return new Date(firstOrder.caseInfo.deadline) - new Date(secondOrder.caseInfo.deadline);
    });
  const morningOrders = availableOrders.filter((order) =>
  {
    return order.deliveryDay === todayKey && order.slot === "morning" &&
      ["ready", "preparing"].includes(order.status);
  });
  const overdueHook = document.getElementById("overdue-hook");
  const deliveryHook = document.getElementById("delivery-hook");
  const overdueOrder = overdueOrders[0];

  overdueHook.disabled = !overdueOrder;
  deliveryHook.disabled = morningOrders.length === 0;
  overdueHook.closest(".priority-hook").classList.toggle("priority-hook--inactive", !overdueOrder);
  deliveryHook.closest(".priority-hook").classList.toggle("priority-hook--inactive", morningOrders.length === 0);
  setText("case-hook-title", overdueOrder
    ? `${overdueOrders.length} kasus terlambat ${Math.abs(getRemainingMinutes(overdueOrder.caseInfo.deadline))} menit`
    : "Tidak ada kasus lewat tenggat");
  setText("case-hook-copy", overdueOrder
    ? `${overdueOrder.caseInfo.code}: ${overdueOrder.caseInfo.title}.`
    : "Seluruh tenggat kasus masih terjaga.");
  setText("delivery-hook-title", morningOrders.length > 0
    ? `Slot pagi berakhir ${getRemainingMinutes(getSlotEnd(morningOrders[0]))} menit lagi`
    : "Slot pagi sudah ditangani");
  setText("delivery-hook-copy", `${morningOrders.length} pesanan belum diserahkan ke kurir.`);
  overdueHook.dataset.orderId = overdueOrder ? overdueOrder.id : "";
}

function renderCounts(filteredOrders)
{
  document.querySelectorAll("[data-count]").forEach((node) =>
  {
    const tab = node.dataset.count;
    node.textContent = liveOrders ? livePage?.counts[tab] ?? "—"
      : tab === "all" ? filteredOrders.length : filteredOrders.filter((order) => order.status === tab).length;
  });

  document.querySelectorAll("[data-tab]").forEach((button) =>
  {
    button.setAttribute("aria-pressed", String(button.dataset.tab === state.tab));
  });
}

function productionBadge(order)
{
  const production = order.production;
  if (!production)
  {
    return null;
  }
  if (order.status === "cancelled")
  {
    return { label: "Buket · Dibatalkan", tone: "info" };
  }
  if (order.status === "waiting")
  {
    return { label: "Buket · Menunggu bayar", tone: "info" };
  }
  if (production.completed === production.total)
  {
    return { label: "Produksi selesai", tone: "success" };
  }
  if (production.attention)
  {
    return { label: "Produksi perlu ditangani", tone: "warning" };
  }
  if (production.started || production.completed)
  {
    const label = production.total === 1 ? "Sedang diproduksi" : `Produksi berjalan · ${production.completed}/${production.total} selesai`;
    return { label, tone: "info" };
  }
  return { label: "Menunggu produksi", tone: "info" };
}

function createOrderRow(order)
{
  const fragment = documentNodes.rowTemplate.content.cloneNode(true);
  const slot = slotDefinitions[order.slot];
  const urgency = getUrgency(order);
  const dayLabel = !order.deliveryDay ? "Tanggal belum tersedia"
    : order.deliveryDay === todayKey ? "Hari ini"
    : order.deliveryDay === tomorrowKey ? "Besok" : formatDate(`${order.deliveryDay}T12:00:00+07:00`);

  setField(fragment, "id", order.id);
  setField(fragment, "itemSummary", getItemSummary(order));
  setField(fragment, "customer", order.customer);
  setField(fragment, "createdTime", `Dibuat ${formatTime(order.createdAt)}`);
  setField(fragment, "deliveryDay", dayLabel);
  setField(fragment, "slotLabel", liveOrders ? order.slotLabel || "Tanpa slot terjadwal" : `${slot.label}, ${slot.hours}`);
  if (order.scheduleClosed)
  {
    const badge = document.createElement("span");
    badge.className = "queue-badge queue-badge--warning";
    badge.textContent = "Tanggal tutup";
    fragment.querySelector('[data-field="slotLabel"]').after(badge);
  }
  setField(fragment, "orderStatus", orderStatusLabels[order.status]);
  const production = productionBadge(order);
  if (production)
  {
    const badge = document.createElement("span");
    badge.className = `queue-badge queue-badge--${production.tone}`;
    badge.textContent = production.label;
    fragment.querySelector('[data-field="orderStatus"]').after(badge);
  }
  setField(fragment, "paymentStatus", paymentStatusLabels[order.payment]);
  setField(fragment, "method", order.method === "COD"
    ? order.payment === "unpaid" ? "COD / UNPAID" : "COD"
    : "Online");
  setField(fragment, "shippingStatus", shippingStatusLabels[order.shipping]);
  setField(fragment, "courierShort", order.courier || "Kurir belum tercatat");
  setField(fragment, "total", rupiah(getCollectibleTotal(order)));

  const urgencyNode = fragment.querySelector('[data-field="urgency"]');
  urgencyNode.hidden = !urgency;
  urgencyNode.textContent = urgency;

  if (order.caseInfo || order.complaintOpen || order.complaintOverdue)
  {
    const caseNode = fragment.querySelector('[data-field="caseSummary"]');
    caseNode.hidden = false;
    caseNode.textContent = order.caseInfo ? `${order.caseInfo.code}: ${order.caseInfo.title}` : "Komplain terbuka";
    if (order.complaintOverdue)
    {
      caseNode.textContent = "Lewat Tenggat";
      caseNode.className = "queue-badge queue-badge--warning";
    }
    fragment.querySelector('[data-field="orderStatus"]').classList.add("queue-badge--warning");
  }

  const paymentClass = order.payment === "paid" ? "queue-badge--success" :
    order.payment === "review" ? "queue-badge--warning" : "queue-badge--info";
  fragment.querySelector('[data-field="paymentStatus"]').classList.add(paymentClass);

  const openButton = fragment.querySelector("[data-open-order]");
  openButton.dataset.openOrder = order.id;
  openButton.setAttribute("aria-label", `Buka pesanan ${order.id}`);
  return fragment;
}

function renderActiveFilters()
{
  const container = document.getElementById("active-filters");
  const labels =
  {
    stage: orderStatusLabels,
    day: { today: "Hari ini", tomorrow: "Besok" },
    slot: { morning: "Slot pagi", afternoon: "Slot siang", evening: "Slot sore" },
    payment:
    {
      paid: "Pembayaran berhasil",
      cod: "COD menunggu",
      review: "Pembayaran ditinjau",
      refundProcessing: "Refund diproses",
      refundedPartial: "Refund sebagian",
      refundedFull: "Refund penuh"
    },
    shipping:
    {
      pending: "Belum diserahkan",
      shipping: "Dalam pengiriman",
      delivered: "Terkirim",
      issue: "Terkendala",
      returned: "Dikembalikan"
    }
  };
  const filterEntries = Object.entries(labels).filter(([name]) => state[name] !== "all");
  container.replaceChildren();

  filterEntries.forEach(([name, options]) =>
  {
    const button = document.createElement("button");
    button.type = "button";
    button.className = "filter-chip";
    button.textContent = `${options[state[name]]} ×`;
    button.setAttribute("aria-label", `Hapus filter ${options[state[name]]}`);
    button.addEventListener("click", () =>
    {
      state[name] = "all";
      state.page = 1;
      updateView();
    });
    container.append(button);
  });

  container.hidden = filterEntries.length === 0;
  setText("filter-count", String(filterEntries.length));
  document.getElementById("filter-count").hidden = filterEntries.length === 0;
}

function renderQueue()
{
  const filteredOrders = getFilteredOrders();
  const visibleOrders = filteredOrders
    .filter((order) => state.tab === "all" || order.status === state.tab)
    .sort(sortByDelivery);
  const pageCount = liveOrders ? livePage?.pages || 1 : Math.max(1, Math.ceil(visibleOrders.length / pageSize));
  if (!liveOrders || livePage)
  {
    state.page = liveOrders ? livePage.page : Math.min(state.page, pageCount);
  }

  const startIndex = liveOrders ? livePage?.offset || 0 : (state.page - 1) * pageSize;
  const currentOrders = liveOrders ? livePage?.records || [] : visibleOrders.slice(startIndex, startIndex + pageSize);
  const total = liveOrders ? livePage?.total || 0 : visibleOrders.length;
  const isLoading = (liveOrders ? liveState : state.previewState) === "loading";
  const isError = (liveOrders ? liveState : state.previewState) === "error";
  const isEmpty = total === 0 && !isError && !isLoading;
  const showTable = !isLoading && !isError && !isEmpty;

  renderAttentionHooks();
  renderCounts(filteredOrders);
  renderActiveFilters();
  documentNodes.rows.replaceChildren(...currentOrders.map(createOrderRow));
  document.getElementById("orders-table").hidden = !showTable;
  document.getElementById("list-loading").hidden = !isLoading;
  document.getElementById("list-error").hidden = !isError;
  document.getElementById("list-empty").hidden = !isEmpty;
  document.getElementById("queue-pagination").hidden = !showTable;
  document.querySelector(".queue-sheet").setAttribute("aria-busy", String(isLoading));
  setText("result-summary", isLoading ? "Memuat antrean…" : isError ? "Antrean belum dimuat" :
    `${total} pesanan ${tabDescriptions[state.tab]}`);
  setText("pagination-summary", `Menampilkan ${startIndex + 1} sampai ${startIndex + currentOrders.length} dari ${total} pesanan`);
  setText("page-label", `${state.page} dari ${pageCount}`);
  document.getElementById("previous-page").disabled = state.page <= 1;
  document.getElementById("next-page").disabled = state.page >= pageCount;

  const noOrders = liveOrders ? !livePage?.hasOrders : getAvailableOrders().length === 0;
  setText("empty-title", noOrders ? "Belum ada pesanan masuk" : "Tidak ada pesanan yang sesuai");
  setText("empty-copy", noOrders
    ? "Pesanan baru yang tervalidasi akan muncul di antrean ini."
    : "Coba kata pencarian lain atau hapus filter yang aktif.");
  setText("empty-reset", noOrders && !liveOrders ? "Lihat contoh antrean" : "Hapus pencarian dan filter");
  document.getElementById("empty-reset").hidden = Boolean(liveOrders && noOrders);
}

function canStartPreparation(order)
{
  if (liveOrders || !order || order.status !== "ready" || !order.stockCommitted || order.caseInfo ||
    order.operations?.cancellation?.status === "requested")
  {
    return false;
  }

  if (order.method === "COD" && order.payment === "unpaid" && order.codValidated)
  {
    return true;
  }

  const paidAmount = order.operations?.paidAmount ?? (order.payment === "paid" ? getTotal(order) : 0);
  const refundLiability = (order.operations?.refunds || [])
    .filter((refund) => refund.status !== "rejected")
    .reduce((total, refund) => total + refund.amount, 0);
  const fulfillmentAmount = getFulfillmentSubtotal(order) + order.shippingCost;

  return ["paid", "refundProcessing", "refundedPartial"].includes(order.payment) &&
    paidAmount - refundLiability >= fulfillmentAmount;
}

function renderDetail(order)
{
  const slot = slotDefinitions[order.slot];
  const detailItems = document.getElementById("detail-items");
  const itemTemplate = document.getElementById("detail-item-template");
  const historyTemplate = document.getElementById("history-template");
  const canPrepare = canStartPreparation(order);

  setText("detail-order-id", order.id);
  setText("detail-created", `Dibuat ${formatDate(order.createdAt)}, ${formatTime(order.createdAt)} WIB`);
  setText("detail-order-status", orderStatusLabels[order.status]);
  setText("detail-payment-status", `${paymentStatusLabels[order.payment]} (${order.method})`);
  setText("detail-shipping-status", shippingStatusLabels[order.shipping]);
  setText("detail-customer", order.customer);
  setText("detail-recipient", order.recipient || order.customer);
  setText("detail-address", liveOrders ? order.address || "Alamat belum tersedia"
    : "Alamat demonstrasi, Kebayoran Baru, Jakarta Selatan. Kontak pelanggan disamarkan pada pratinjau.");
  setText("detail-delivery-date", order.deliveryDay ? formatDate(`${order.deliveryDay}T12:00:00+07:00`) : "Tanggal belum tersedia");
  setText("detail-delivery-slot", liveOrders ? order.slotLabel || "Tanpa slot terjadwal" : `${slot.label}, ${slot.hours}`);
  setText("detail-courier", order.courier || "Kurir belum tercatat");
  setText("detail-tracking", order.tracking || "Belum diisi");
  setText("detail-subtotal", rupiah(getSubtotal(order)));
  setText("detail-shipping-cost", rupiah(order.shippingCost));
  setText("detail-total", rupiah(getTotal(order)));
  setText("detail-payment-note", order.method === "COD" && order.payment === "unpaid"
    ? "COD belum lunas. Status pembayaran menunggu konfirmasi penerimaan uang dengan bukti."
    : order.payment === "review" ? "Pembayaran perlu ditinjau sebelum pemenuhan dapat dilanjutkan."
    : liveOrders ? "Harga mengikuti rincian yang tercatat saat pesanan dibuat."
    : "Pembayaran contoh terverifikasi. Harga mengikuti snapshot saat pesanan dibuat.");

  const urgency = order.complaint?.status === "Lewat Tenggat" ? "Lewat Tenggat" : getUrgency(order);
  setText("detail-urgency", urgency || (liveOrders ? orderStatusLabels[order.status]
    : order.stockCommitted ? "Stok sudah dialokasikan" : "Alokasi stok belum dikomit"));
  const urgencyBadge = document.getElementById("detail-urgency");
  urgencyBadge.className = `queue-badge ${urgency ? "queue-badge--warning" : "queue-badge--info"}`;
  document.getElementById("detail-production-status")?.remove();
  const productionStatus = productionBadge(order);
  if (productionStatus)
  {
    if (!urgencyBadge.parentElement.classList.contains("work-actions"))
    {
      const group = document.createElement("div");
      group.className = "work-actions";
      urgencyBadge.before(group);
      group.append(urgencyBadge);
    }
    const badge = document.createElement("span");
    badge.id = "detail-production-status";
    badge.className = `queue-badge queue-badge--${productionStatus.tone}`;
    badge.textContent = productionStatus.label;
    urgencyBadge.after(badge);
  }
  document.getElementById("detail-case").hidden = !order.caseInfo;

  if (order.caseInfo)
  {
    setText("detail-case-title", `${order.caseInfo.code}: ${order.caseInfo.title}`);
    setText("detail-case-description", order.caseInfo.description || "");
    setText("detail-case-owner", liveOrders
      ? order.previousStatus ? "Status sebelumnya " + order.previousStatus : ""
      : `Penanggung jawab: ${order.caseInfo.owner}. Tenggat ${formatTime(order.caseInfo.deadline)} WIB. Status sebelumnya: ${order.caseInfo.previousStatus}.`);
    setText("detail-case-next", liveOrders ? urgency : order.caseInfo.nextAction);
  }
  if (liveOrders)
  {
    document.querySelector('[data-detail-tab="case"]').disabled = !order.caseInfo;
  }

  detailItems.replaceChildren(...order.items.map((item) =>
  {
    const fragment = itemTemplate.content.cloneNode(true);
    if (liveOrders && item.image?.startsWith("/catalog/image?"))
    {
      const photo = fragment.querySelector("[data-item-image]");
      photo.addEventListener("error", () => photo.hidden = true, { once: true });
      photo.src = window.RylvaQueryRouting?.physicalUrl(item.image) || item.image;
      photo.hidden = false;
    }
    setField(fragment, "name", item.name);
    setField(fragment, "variant", item.variant);
    setField(fragment, "sku", `SKU ${item.sku}`);
    setField(fragment, "lineTotal", rupiah(item.lineTotal ?? item.price * item.quantity));
    setField(fragment, "quantity", `${item.quantity} ${item.unit} × ${rupiah(item.price)}`);
    return fragment;
  }));

  document.getElementById("detail-greeting").hidden = !order.greeting;
  setText("greeting-text", order.greeting);

  const history = liveOrders ? order.history.map((event) =>
    ({ label: event.title, actor: event.actor, time: event.at, isCurrent: event.isCurrent,
      detail: event.title === "Jadwal pengiriman diperbarui" ? event.detail : null })) :
  [
    { label: "Pesanan dibuat", actor: "Pelanggan", time: order.createdAt },
    {
      label: order.method === "COD" ? "Checkout COD tervalidasi, stok dikomit" :
        order.payment === "paid" ? "Pembayaran terverifikasi, stok dikomit" : "Pembayaran diterima untuk ditinjau",
      actor: "Sistem",
      time: order.paidAt || order.createdAt
    },
    ...order.history
  ];

  document.getElementById("detail-history").replaceChildren(...history.map((event) =>
  {
    const fragment = historyTemplate.content.cloneNode(true);
    if (event.isCurrent ?? (!liveOrders && event === history.at(-1)))
    {
      fragment.querySelector("li").setAttribute("aria-current", "step");
    }
    setField(fragment, "label", event.label);
    setField(fragment, "actor", event.actor);
    if (event.detail)
    {
      const description = document.createElement("span");
      description.className = "secondary-text";
      description.textContent = event.detail;
      fragment.querySelector('[data-field="actor"]').after(description);
    }
    setField(fragment, "time", `${formatTime(event.time)} WIB`);
    fragment.querySelector("time").dateTime = event.time;
    return fragment;
  }));

  document.getElementById("prepare-button").hidden = liveOrders ? !order.workflowAvailable || order.status !== "ready" : !canPrepare;
  if (liveOrders)
  {
    const production = order.production;
    const productionPending = Boolean(production && production.completed < production.total);
    document.getElementById("handoff-order").hidden = !order.workflowAvailable || order.status !== "preparing" || productionPending || order.scheduleClosed;
    document.getElementById("deliver-order").hidden = !order.workflowAvailable || order.status !== "shipping";
    document.getElementById("confirm-cod").hidden = !order.workflowAvailable || order.method !== "COD" || order.payment !== "unpaid"
      || !["delivered", "complete"].includes(order.status);
    if (order.cancellationRequest?.status === "Diajukan")
    {
      document.getElementById("prepare-button").hidden = true;
      document.getElementById("handoff-order").hidden = true;
    }
    const messages = [];
    if (order.cancellationRequest)
    {
      const request = order.cancellationRequest;
      messages.push("Pembatalan · " + request.status + " · " + (request.decision || request.reason));
    }
    if (order.returnInspection)
    {
      messages.push("Inspeksi paket kembali · " + order.returnInspection);
    }
    for (const refund of order.refunds || [])
    {
      messages.push("Refund · " + refund.status + " · " + rupiah(refund.amount));
    }
    const summary = document.getElementById("detail-aftercare-summary");
    summary.textContent = messages.join(" · ");
    summary.hidden = messages.length === 0;
    renderLiveComplaint(order.complaint, order.aftercare?.["complaint-replacement"]);
    for (const control of document.querySelectorAll("[data-aftercare-action]"))
    {
      control.hidden = !order.aftercare?.[control.dataset.aftercareAction];
    }
    document.getElementById("open-order-tracking").hidden = !order.trackingAvailable;
    document.getElementById("open-order-aftercare").hidden = !order.complaint && !messages.length
      && !Object.values(order.aftercare || {}).some(Boolean);
    document.getElementById("staff-aftercare-empty").hidden = Boolean(order.complaint || messages.length);
    setText("staff-aftercare-reference", order.id);
    document.dispatchEvent(new Event("orders:detail-rendered"));
  }
  setText("detail-action-copy", liveOrders ? (order.complaint
    ? "Komplain · " + order.complaint.status
    : order.status === "attention" && order.caseInfo?.nextAction
      ? order.caseInfo.nextAction
    : order.status === "shipping" && order.trackingAvailable
      ? "Status kedatangan yang terverifikasi dari kurir akan dicatat otomatis."
      : "") : canPrepare
    ? "Periksa varian, jumlah, dan kartu ucapan. Persiapan akan mencatat waktu mulai dan penanggung jawab."
    : order.status === "attention" ? "Selesaikan kasus terlebih dahulu. Pemenuhan ditahan sampai prasyarat terpenuhi."
    : order.status === "preparing" ? "Pesanan sedang disiapkan. Penyerahan ke kurir memerlukan layanan, resi, waktu serah, dan foto paket untuk produk Mudah Layu."
    : order.status === "shipping" ? "Paket sudah diserahkan. Pantau pelacakan dan catat bukti jika pengiriman terkendala."
    : "Pesanan telah selesai. Riwayat tetap tersimpan.");
  document.getElementById("open-case-action")?.remove();
  if (liveOrders && order.status === "attention" && order.caseInfo?.actionHref && order.caseInfo?.actionLabel)
  {
    const actionLink = document.createElement("a");
    actionLink.id = "open-case-action";
    actionLink.className = "queue-button queue-button--primary";
    actionLink.textContent = order.caseInfo.actionLabel;
    actionLink.href = window.RylvaQueryRouting?.physicalUrl(order.caseInfo.actionHref) || order.caseInfo.actionHref;
    document.getElementById("detail-action-buttons").append(actionLink);
  }
  const previousProductionLink = document.getElementById("open-bouquet-production");
  previousProductionLink?.remove();
  document.getElementById("prepare-button").classList.add("queue-button--primary");
  if (liveOrders && order.production && order.status !== "cancelled" && order.status !== "waiting")
  {
    const production = order.production;
    const pending = production.completed < production.total;
    if (["ready", "preparing"].includes(order.status) && !order.complaint)
    {
      setText("detail-action-copy", pending
        ? `${production.completed} dari ${production.total} pekerjaan buket selesai. Buka produksi untuk merangkai dan mencatat bahan sebelum penyerahan ke kurir.`
        : "Seluruh pekerjaan buket selesai. Siapkan dan periksa seluruh isi paket sebelum menyerahkannya ke kurir.");
    }
    if (production.jobIds.length && (order.payment === "paid" || order.method === "COD"))
    {
      const link = document.createElement("a");
      const primary = pending && !order.scheduleClosed && order.cancellationRequest?.status !== "Diajukan" && ["ready", "preparing"].includes(order.status);
      link.id = "open-bouquet-production";
      link.className = `queue-button${primary ? " queue-button--primary" : ""}`;
      link.textContent = pending ? "Buka produksi buket" : "Lihat hasil produksi";
      const params = new URLSearchParams({ role: state.role, workspace: "production" });
      if (production.jobIds.length === 1)
      {
        params.set("job", production.jobIds[0]);
      }
      else
      {
        params.set("search", order.id);
      }
      const path = "/pages/staff/bouquet-production.html?" + params;
      link.href = window.RylvaQueryRouting?.physicalUrl(path) || path;
      document.getElementById("detail-action-buttons").append(link);
      if (primary)
      {
        document.getElementById("prepare-button").classList.remove("queue-button--primary");
      }
    }
  }
  document.getElementById("open-delivery-calendar")?.remove();
  if (liveOrders && (order.scheduleClosed || ["ready", "preparing"].includes(order.status)))
  {
    const link = document.createElement("a");
    link.id = "open-delivery-calendar";
    link.className = `queue-button${order.scheduleClosed ? " queue-button--primary" : ""}`;
    link.textContent = order.scheduleClosed ? "Jadwalkan ulang pengiriman" : order.deliveryDay ? "Kelola jadwal" : "Atur jadwal pengiriman";
    const params = new URLSearchParams({ role: state.role, order: order.id });
    if (order.deliveryDay)
    {
      params.set("date", order.deliveryDay);
    }
    const path = "/pages/staff/closure-calendar.html?" + params;
    link.href = window.RylvaQueryRouting?.physicalUrl(path) || path;
    document.getElementById("detail-action-buttons").append(link);
    if (order.scheduleClosed)
    {
      setText("detail-action-copy", "Tanggal pengiriman ditandai tutup. Sepakati jadwal pengganti dengan pelanggan sebelum menyerahkan paket ke kurir.");
      document.getElementById("prepare-button").classList.remove("queue-button--primary");
    }
  }
  document.getElementById("detail-action-result").hidden = !order.wasSimulated;
  setText("detail-action-result", "Status contoh menjadi Sedang Disiapkan. Pembayaran tetap mengikuti status sebelumnya.");
}

function renderLiveComplaint(complaint, replacementPending)
{
  const panel = document.getElementById("detail-complaint-summary");
  panel.hidden = !complaint;
  if (!complaint)
  {
    return;
  }
  setText("detail-complaint-ticket", complaint.number);
  setText("detail-complaint-status", complaint.status);
  setText("detail-complaint-category", complaint.category);
  setText("detail-complaint-description", complaint.description);
  setText("detail-complaint-deadline", ["Diajukan", "Lewat Tenggat"].includes(complaint.status) && complaint.deadline
    ? "Tenggat respons " + formatDate(complaint.deadline) + ", " + formatTime(complaint.deadline) + " WIB" : "");
  const awaitingDecision = ["Diajukan", "Dalam Tinjauan", "Banding Ditinjau", "Lewat Tenggat"].includes(complaint.status);
  setText("detail-complaint-resolution", awaitingDecision ? "" : complaint.resolution || "");
  setText("detail-complaint-decision", awaitingDecision ? "" : complaint.decision || "");
  setText("detail-complaint-appeal", complaint.appealReason ? "Alasan banding · " + complaint.appealReason : "");
  const nextSteps =
  {
    Diajukan: "Periksa laporan dan foto bukti sebelum mencatat keputusan.",
    "Dalam Tinjauan": "Pelanggan menunggu keputusan. Isi keputusan akan tampil di akun pelanggan setelah disimpan.",
    "Banding Ditinjau": "SuperAdmin dapat mencatat keputusan akhir atas banding pelanggan.",
    "Lewat Tenggat": "Tenggat respons sudah lewat. SuperAdmin menangani tiket ini dan penyelesaian pesanan tetap ditahan.",
    Selesai: "Tiket sudah ditutup. Pesanan yang masih Terkirim akan diproses oleh penyelesaian otomatis.",
  };
  setText("detail-complaint-next", replacementPending
    ? "Catat penyelesaian setelah pengiriman pengganti selesai." : nextSteps[complaint.status] || "");
  const photos = document.getElementById("detail-complaint-photos");
  const evidence = complaint.photos || [];
  document.getElementById("staff-complaint-evidence").hidden = evidence.length === 0;
  photos.replaceChildren(...evidence.map((photo) =>
  {
    const item = document.createElement("li");
    const link = document.createElement("a");
    const path = "/api/staff/orders/complaint-photo?id=" + encodeURIComponent(photo.id);
    link.href = window.RylvaQueryRouting?.physicalUrl(path) || path;
    link.target = "_blank";
    link.rel = "noopener";
    link.setAttribute("aria-label", "Perbesar " + photo.name);
    const thumbnail = document.createElement("img");
    thumbnail.alt = "";
    thumbnail.loading = "lazy";
    thumbnail.addEventListener("error", () =>
    {
      thumbnail.hidden = true;
    }, { once: true });
    thumbnail.src = link.href;
    const caption = document.createElement("span");
    caption.textContent = photo.name;
    link.append(thumbnail, caption);
    item.append(link);
    return item;
  }));
}

function syncControls()
{
  documentNodes.search.value = state.query;
  ["stage", "day", "slot", "payment", "shipping"].forEach((name) =>
  {
    document.getElementById(`${name}-filter`).value = state[name];
  });
}

function updateView(writeHistory = true)
{
  if (liveOrders)
  {
    readLiveOrders();
  }
  syncControls();
  renderQueue();
  const selectedOrder = liveOrders ? liveDetail : orders.find((order) => order.id === state.orderId);
  documentNodes.queueView.hidden = Boolean(selectedOrder);
  documentNodes.detailView.hidden = !selectedOrder;
  setText("page-title", selectedOrder ? "Detail pesanan" : "Antrean pesanan");
  setText("view-intro", selectedOrder
    ? "Periksa isi pesanan dan prasyarat sebelum melanjutkan."
    : "Dahulukan jadwal kirim terdekat dan kasus yang tertunda.");
  document.title = `${selectedOrder ? selectedOrder.id : "Antrean Pesanan"} | RylVa Green`;

  if (selectedOrder)
  {
    renderDetail(selectedOrder);
  }
  else if (!liveOrders)
  {
    state.orderId = "";
  }

  if (writeHistory)
  {
    writeUrlState();
  }

  document.dispatchEvent(new CustomEvent("orders:render"));
}

function openOrder(orderId)
{
  lastOpenedOrderId = orderId;
  state.detailTab = "overview";
  state.orderId = orderId;
  writeUrlState(true);
  updateView(false);
  document.getElementById("page-title").focus({ preventScroll: true });
  window.scrollTo({ top: 0, behavior: "instant" });
}

function resetFilters()
{
  state.query = "";
  state.day = "all";
  state.slot = "all";
  state.payment = "all";
  state.shipping = "all";
  state.stage = "all";
  state.page = 1;
  if (liveOrders)
  {
    state.orderId = "";
  }
  state.previewState = "full";
  updateView();
}

function refreshOrders()
{
  if (liveOrders)
  {
    if (missingOrder)
    {
      state.orderId = "";
    }
    liveKey = "";
    updateView();
    return;
  }
  clearTimeout(refreshTimer);
  state.previewState = "loading";
  updateView();
  refreshTimer = setTimeout(() =>
  {
    state.previewState = "full";
    updateView();
  }, 500);
}

async function readLiveOrders()
{
  const filters = new URLSearchParams(
  {
    q: state.query,
    tab: state.tab,
    stage: state.stage,
    day: state.day,
    slot: state.slot,
    payment: state.payment,
    shipping: state.shipping,
    page: state.page
  });
  const url = state.orderId ? "/api/staff/orders/detail?order=" + encodeURIComponent(state.orderId)
    : "/api/staff/orders?" + filters;
  if (liveKey === url)
  {
    return;
  }

  liveKey = url;
  liveState = "loading";
  missingOrder = false;
  livePage = null;
  liveDetail = null;
  liveRequest?.abort();
  const request = new AbortController();
  liveRequest = request;
  document.querySelector("#list-error p").textContent = "Coba muat kembali untuk melihat antrean.";
  setText("retry-button", "Coba lagi");
  try
  {
    const result = await liveOrders.request(url, null, { signal: request.signal });
    if (request.signal.aborted)
    {
      return;
    }
    if (state.orderId)
    {
      liveDetail = result;
    }
    else
    {
      livePage = result;
      state.page = result.page;
      filters.set("page", result.page);
      liveKey = "/api/staff/orders?" + filters;
    }
    snapshotAt = new Date(result.serverNow);
    const formatDay = (date) => new Intl.DateTimeFormat("sv-SE", { timeZone: "Asia/Jakarta" }).format(date);
    todayKey = formatDay(snapshotAt);
    tomorrowKey = formatDay(new Date(snapshotAt.valueOf() + 86400000));
    document.querySelector(".queue-date span").textContent = formatDate(snapshotAt);
    document.querySelector(".queue-date small").textContent = "Diperbarui " + formatTime(snapshotAt) + " WIB";
    liveState = "full";
  }
  catch (error)
  {
    if (request.signal.aborted)
    {
      return;
    }
    liveState = "error";
    missingOrder = Boolean(state.orderId && error.status === 404);
    document.querySelector("#list-error p").textContent = missingOrder
      ? "Pesanan tidak ditemukan. Buka kembali antrean untuk memilih pesanan lain."
      : error.message || "Coba muat kembali untuk melihat antrean.";
    if (missingOrder)
    {
      setText("retry-button", "Kembali ke antrean");
    }
  }
  updateView();
}

function setMobileMenu(isOpen)
{
  documentNodes.sidebar.classList.toggle("-translate-x-full", !isOpen);
  documentNodes.backdrop.classList.toggle("hidden", !isOpen);
  documentNodes.menuOpen.setAttribute("aria-expanded", String(isOpen));
  document.body.classList.toggle("overflow-hidden", isOpen);
  documentNodes.sidebar.inert = !isOpen && window.innerWidth < 1024;
  (isOpen ? documentNodes.menuClose : documentNodes.menuOpen).focus();
}

function applySearch()
{
  state.query = documentNodes.search.value;
  if (liveOrders && /^KP-[A-Z0-9-]*$/i.test(state.query.trim()))
  {
    state.tab = "all";
    for (const filter of ["stage", "day", "slot", "payment", "shipping"])
    {
      state[filter] = "all";
    }
  }
  state.page = 1;
  updateView();
}

document.getElementById("search-form").addEventListener("submit", (event) =>
{
  event.preventDefault();
  clearTimeout(searchTimer);
  applySearch();
});

documentNodes.search.addEventListener("input", () =>
{
  clearTimeout(searchTimer);
  searchTimer = setTimeout(applySearch, 180);
});

documentNodes.filtersToggle.addEventListener("click", () =>
{
  const isOpen = documentNodes.filters.hidden;
  documentNodes.filters.hidden = !isOpen;
  documentNodes.filtersToggle.setAttribute("aria-expanded", String(isOpen));
});

documentNodes.filters.addEventListener("submit", (event) =>
{
  event.preventDefault();
  ["stage", "day", "slot", "payment", "shipping"].forEach((name) =>
  {
    state[name] = document.getElementById(`${name}-filter`).value;
  });
  if (state.stage !== "all")
  {
    state.tab = "all";
  }
  state.page = 1;
  updateView();
});

document.querySelectorAll("[data-tab]").forEach((button) =>
{
  button.addEventListener("click", () =>
  {
    state.tab = button.dataset.tab;
    state.page = 1;
    updateView();
  });
});

documentNodes.rows.addEventListener("click", (event) =>
{
  const button = event.target.closest("[data-open-order]");

  if (button)
  {
    openOrder(button.dataset.openOrder);
  }
});

document.getElementById("overdue-hook").addEventListener("click", (event) =>
{
  openOrder(event.currentTarget.dataset.orderId);
});

document.getElementById("delivery-hook").addEventListener("click", () =>
{
  resetFilters();
  state.tab = "all";
  state.day = "today";
  state.slot = "morning";
  state.shipping = "pending";
  updateView();
  document.getElementById("result-summary").scrollIntoView({ block: "center" });
});

document.getElementById("back-to-queue").addEventListener("click", () =>
{
  state.orderId = "";
  writeUrlState(true);
  updateView(false);
  if (state.workspace === "aftercare")
  {
    const heading = document.getElementById("aftercare-title");
    heading.tabIndex = -1;
    heading.focus();
    return;
  }

  const returnButton = [...documentNodes.rows.querySelectorAll("[data-open-order]")]
    .find((button) => button.dataset.openOrder === lastOpenedOrderId);

  if (returnButton)
  {
    returnButton.focus();
  }
  else
  {
    document.getElementById("page-title").focus();
  }
});

document.getElementById("prepare-button").addEventListener("click", () =>
{
  if (liveOrders)
  {
    return;
  }
  const order = orders.find((candidate) => candidate.id === state.orderId);
  setText("prepare-dialog-copy", `${order.id} akan berubah dari Siap Diproses menjadi Sedang Disiapkan. Status pembayaran ${paymentStatusLabels[order.payment]} tetap dipertahankan.`);
  documentNodes.prepareDialog.returnValue = "cancel";
  documentNodes.prepareDialog.showModal();
});

documentNodes.prepareDialog.addEventListener("click", (event) =>
{
  if (event.target !== documentNodes.prepareDialog)
  {
    return;
  }

  const bounds = documentNodes.prepareDialog.getBoundingClientRect();
  const outside = event.clientX < bounds.left || event.clientX > bounds.right ||
    event.clientY < bounds.top || event.clientY > bounds.bottom;

  if (outside)
  {
    documentNodes.prepareDialog.close("cancel");
  }
});

documentNodes.prepareDialog.addEventListener("close", () =>
{
  if (documentNodes.prepareDialog.returnValue !== "prepare")
  {
    return;
  }

  const order = orders.find((candidate) => candidate.id === state.orderId);
  const allowed = canStartPreparation(order);

  if (!allowed)
  {
    return;
  }

  order.status = "preparing";
  order.wasSimulated = true;
  order.history.push({
    label: "Simulasi mulai disiapkan",
    actor: state.role === "superadmin" ? "SuperAdmin RylVa" : "Admin RylVa",
    time: snapshotAt.toISOString()
  });
  document.dispatchEvent(new CustomEvent("orders:prepared", { detail: { orderId: order.id } }));
  updateView();
  const result = document.getElementById("detail-action-result");
  result.tabIndex = -1;
  result.focus();
});

document.getElementById("reset-filters").addEventListener("click", resetFilters);
document.getElementById("empty-reset").addEventListener("click", resetFilters);
document.getElementById("refresh-button").addEventListener("click", refreshOrders);
document.getElementById("retry-button").addEventListener("click", refreshOrders);

["previous", "next"].forEach((direction) =>
{
  document.getElementById(`${direction}-page`).addEventListener("click", () =>
  {
    state.page += direction === "next" ? 1 : -1;
    updateView();
    document.getElementById("result-summary").scrollIntoView({ block: "center" });
  });
});

document.getElementById("sidebar-toggle").addEventListener("click", (event) =>
{
  const collapsed = documentNodes.sidebar.classList.toggle("sidebar-collapsed");
  event.currentTarget.setAttribute("aria-expanded", String(!collapsed));
  event.currentTarget.setAttribute("aria-label", collapsed ? "Besarkan sidebar" : "Kecilkan sidebar");
});

documentNodes.menuOpen.addEventListener("click", () => setMobileMenu(true));
documentNodes.menuClose.addEventListener("click", () => setMobileMenu(false));
documentNodes.backdrop.addEventListener("click", () => setMobileMenu(false));

document.addEventListener("keydown", (event) =>
{
  if (event.key === "Escape" && documentNodes.menuOpen.getAttribute("aria-expanded") === "true")
  {
    setMobileMenu(false);
  }

  if (event.key === "Tab" && documentNodes.menuOpen.getAttribute("aria-expanded") === "true")
  {
    const focusableNodes = [...documentNodes.sidebar.querySelectorAll('a[href], button:not([disabled])')]
      .filter((node) => !node.hidden && node.getClientRects().length > 0);
    const firstNode = focusableNodes[0];
    const lastNode = focusableNodes.at(-1);

    if (event.shiftKey && document.activeElement === firstNode)
    {
      event.preventDefault();
      lastNode.focus();
    }
    else if (!event.shiftKey && document.activeElement === lastNode)
    {
      event.preventDefault();
      firstNode.focus();
    }
  }
});

window.addEventListener("resize", () =>
{
  const isDesktop = window.innerWidth >= 1024;
  documentNodes.sidebar.inert = !isDesktop && documentNodes.menuOpen.getAttribute("aria-expanded") !== "true";

  if (isDesktop && documentNodes.menuOpen.getAttribute("aria-expanded") === "true")
  {
    setMobileMenu(false);
    documentNodes.sidebar.inert = false;
  }
});

window.addEventListener("popstate", () =>
{
  state = readUrlState();
  updateView(false);
});

document.querySelectorAll("[data-role-link]").forEach((link) =>
{
  if (state.role === "superadmin")
  {
    const url = new URL(link.href);
    url.searchParams.set("role", "superadmin");
    link.href = url.href;
  }
});

document.querySelectorAll("[data-superadmin-only]").forEach((node) =>
{
  node.hidden = state.role !== "superadmin";
});

setText("preview-role", state.role === "superadmin" ? "Pratinjau SuperAdmin" : "Pratinjau Admin");
setText("profile-name", state.role === "superadmin" ? "SuperAdmin RylVa" : "Admin RylVa");
documentNodes.sidebar.inert = window.innerWidth < 1024;
if (liveOrders)
{
  document.getElementById("detail-view").classList.add("live-order-detail");
  const aftercareContent = document.getElementById("staff-aftercare-content");
  aftercareContent.prepend(document.getElementById("detail-complaint-summary"));
  aftercareContent.append(document.getElementById("detail-aftercare-summary"));
  document.getElementById("staff-aftercare-actions").append(...document.querySelectorAll("[data-aftercare-action]"));
  const stage = document.getElementById("stage-filter");
  stage.add(new Option(orderStatusLabels.waiting, "waiting"), 1);
  documentNodes.search.maxLength = 100;
  document.querySelector(".queue-footer span:last-child").textContent = "Data pesanan toko";
  document.querySelector(".queue-date span").textContent = "Waktu Jakarta";
  document.querySelector(".queue-date small").textContent = "Memuat pesanan…";
  document.querySelector("#list-loading p").textContent = "Memuat pesanan…";
  document.querySelector("#detail-address").previousElementSibling.textContent = "Alamat pengiriman";
  document.getElementById("refresh-button").setAttribute("aria-label", "Muat ulang pesanan");
  document.querySelector('[data-workspace="aftercare"]').disabled = true;
  document.getElementById("aftercare-count").hidden = true;
  const sections =
  {
    overview: "detail-items-title",
    fulfillment: "detail-delivery-title",
    case: "detail-case",
    activity: "detail-history-title"
  };
  for (const control of document.querySelectorAll("[data-detail-tab]"))
  {
    const target = document.getElementById(sections[control.dataset.detailTab]);
    control.disabled = !target || control.dataset.detailTab === "case";
    if (control.dataset.detailTab === "aftercare")
    {
      control.disabled = false;
      control.addEventListener("click", () => document.getElementById("open-order-aftercare").click());
      continue;
    }
    control.addEventListener("click", () =>
    {
      document.querySelector("[data-detail-tab][aria-current]")?.removeAttribute("aria-current");
      control.setAttribute("aria-current", "page");
      target?.scrollIntoView({ block: "start" });
    });
  }
}
document.addEventListener("DOMContentLoaded", () => updateView(), { once: true });
