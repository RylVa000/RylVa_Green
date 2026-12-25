"use strict";

(() =>
{
  const orderId = new URLSearchParams(location.search).get("orderId");
  const feedback = document.getElementById("invoice-feedback");
  const print = document.getElementById("invoice-print");
  const back = document.getElementById("invoice-back");
  const format = new Intl.NumberFormat("id-ID");
  const formatDate = new Intl.DateTimeFormat("id-ID", { dateStyle: "long", timeZone: "Asia/Jakarta" });
  const money = (amount) => "Rp " + format.format(amount);
  const text = (id, value) =>
  {
    document.getElementById(id).textContent = value;
  };
  const local = (url) => window.RylvaQueryRouting?.physicalUrl(url) || url;

  async function load()
  {
    if (!window.RylvaBackend || !/^(?:[1-9][0-9]{0,19}|[A-Za-z][A-Za-z0-9-]{3,31})$/.test(orderId || ""))
    {
      feedback.textContent = "Buka invoice dari detail pesanan yang sudah tervalidasi.";
      return;
    }

    back.href = local("/pages/customer/my-orders.html");
    try
    {
      const order = await window.RylvaBackend.request("/api/orders/detail?orderId=" + encodeURIComponent(orderId));
      if (!["Lunas", "Belum Lunas"].includes(order.invoiceStatus))
      {
        feedback.textContent = "Invoice belum tersedia untuk status pesanan ini.";
        return;
      }

      const orderRef = order.orderNo || orderId;
      back.href = local("/pages/customer/order-detail.html?orderId=" + encodeURIComponent(orderRef));
      back.textContent = "Detail Pesanan";
      text("invoice-reference", order.orderNo);
      document.getElementById("invoice-reference").hidden = false;
      text("invoice-date", formatDate.format(new Date(order.createdAt)));
      text("invoice-name", order.recipient?.name || "Data penerima tidak tersedia");
      text("invoice-address", order.recipient?.address || "");
      text("invoice-method", order.isCod ? "Bayar di tempat (COD)" : order.paymentMethod);
      text("invoice-status", order.invoiceStatus);
      text("invoice-watermark", order.invoiceStatus.toUpperCase());
      text("invoice-subtotal", money(order.subtotalAmount));
      text("invoice-shipping", money(order.shippingAmount));
      text("invoice-total", money(order.totalAmount));

      const items = document.getElementById("invoice-items");
      for (const item of order.items)
      {
        const row = items.insertRow();
        const product = document.createElement("strong");
        product.textContent = item.name;
        const variant = document.createElement("small");
        variant.textContent = [item.variant, item.sku].filter(Boolean).join(" · ");
        row.insertCell().append(product, variant);
        row.insertCell().textContent = item.quantity + " " + item.unit;
        row.insertCell().textContent = money(item.amount);
        row.insertCell().textContent = money(item.lineTotal);
      }
      if (order.invoiceStatus === "Belum Lunas")
      {
        text("invoice-note", "Bayar saat paket diterima. Status lunas muncul setelah setoran COD dikonfirmasi.");
        document.getElementById("invoice-note").hidden = false;
      }
      feedback.hidden = true;
      document.getElementById("invoice-content").hidden = false;
      print.hidden = false;
    }
    catch (error)
    {
      feedback.textContent = error.status === 401 ? "Masuk ke akun pelanggan untuk membuka invoice."
        : error.status === 404 ? "Invoice pesanan ini tidak ditemukan." : "Invoice belum dapat dimuat. Muat ulang halaman untuk mencoba lagi.";
    }
  }

  print.addEventListener("click", () => window.print());
  load();
})();
