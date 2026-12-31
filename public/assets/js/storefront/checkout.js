"use strict";

(() =>
{
  const repository = window.RylvaCheckoutAdapter || window.RylvaCheckoutPreviewRepository;
  if (repository.live)
  {
    document.getElementById("storefront-preview-note")?.setAttribute("hidden", "");
  }
  const root = document.getElementById("checkout-root");
  const notice = document.getElementById("checkout-notice");
  const announcement = document.getElementById("checkout-announcement");
  const dialog = document.getElementById("checkout-dialog");
  const dialogContent = document.getElementById("checkout-dialog-content");
  const dialogTitle = document.getElementById("checkout-dialog-title");
  const source = window.RylvaCheckoutPreviewData;
  const quantityDrafts = new Map();
  const fieldErrors = new Map();
  const courierPreviewLimit = 3;
  let context = null;
  let quote = null;
  let destinationAreas = [];
  let consent = false;
  let approvedPurchaseFingerprint = null;
  let quoteRevision = 0;
  let pendingQuote = false;
  let submitting = false;
  let uncertain = false;
  let intent = null;
  let order = null;
  let retryAt = 0;
  let dialogTrigger = null;
  let dialogKind = null;
  let confirmAction = null;
  let confirmCancel = null;
  let originalDraft = "";
  let bypassLeave = false;
  let addressDialog;
  let snapScript;
  let paymentCheckTimer;
  let checkingPayment = false;
  let paymentRefreshQueued = false;
  let lastGatewayCheckAt = 0;
  let calendarMonth = "";

  function escapeHtml(value)
  {
    return String(value ?? "").replace(/[&<>"']/g, (character) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[character]);
  }

  function money(value)
  {
    return Number.isSafeInteger(value) && value >= 0
      ? window.RylvaStorefrontFormat.money(value) : "Belum dihitung";
  }

  function icon(name)
  {
    return `<svg class="icon" aria-hidden="true"><use href="#icon-${name}"></use></svg>`;
  }

  function button(action, label, secondary = true, extra = "")
  {
    return `<button class="button ${secondary ? "button-secondary" : "button-primary"}" type="button"
      data-checkout-action="${action}" ${extra}>${label}</button>`;
  }

  function announce(message)
  {
    announcement.textContent = message;
  }

  function feedback(message, tone = "info", action = null)
  {
    notice.hidden = !message;
    notice.dataset.tone = tone;
    notice.innerHTML = message ? `
      <div>${icon(tone === "danger" || tone === "warning" ? "alert" : "help")}<p>${escapeHtml(message)}</p></div>
      ${action ? button(action, action === "inspect" ? "Periksa Hasil" : action === "orders" ? "Lihat Pesanan" : "Coba Lagi") : ""}
      ${action === "inspect" ? button("orders", "Pesanan Saya") : ""}` : "";
    announce(message || "Rincian diperbarui.");
  }

  function showDialog(title, html)
  {
    dialog.classList.toggle("checkout-payment-dialog", dialogKind === "methods");
    dialog.classList.toggle("checkout-date-dialog", dialogKind === "date-picker");
    dialogTitle.textContent = title;
    dialogContent.innerHTML = html;
    if (!dialog.open)
    {
      dialogTrigger = document.activeElement;
      dialog.showModal();
      document.body.classList.add("checkout-modal-open");
    }
    dialog.scrollTop = 0;
    dialogTitle.focus();
  }

  function closeDialog()
  {
    addressDialog?.reset();
    dialog.close();
    dialog.classList.remove("checkout-payment-dialog");
    dialog.classList.remove("checkout-date-dialog");
    document.body.classList.remove("checkout-modal-open");
    dialogContent.replaceChildren();
    dialogKind = null;
    (dialogTrigger?.isConnected ? dialogTrigger : document.getElementById("checkout-title"))?.focus({ preventScroll: true });
  }

  function confirm(title, description, action, cancel = closeDialog)
  {
    dialogKind = "confirm";
    confirmAction = action;
    confirmCancel = cancel;
    showDialog(title, `
      <p>${escapeHtml(description)}</p>
      <div class="checkout-dialog-actions">
        ${button("confirm-cancel", "Tetap Mengedit")}
        ${button("confirm", "Lanjutkan", false)}
      </div>`);
  }

  function selectedAddress()
  {
    return context.addresses.find((address) => address.id === context.addressId);
  }

  function selectedService()
  {
    return availableServices().find((service) => service.id === context.serviceId);
  }

  function perishable()
  {
    return context.items.some((item) => item.handling === "perishable");
  }

  function availableServices()
  {
    return context.services.filter((service) => !perishable() || service.kind !== "regular");
  }

  function availableMethods()
  {
    return context.methods.filter((method) => (method.id !== "cod" || selectedService()?.cod)
      && (!method.providers || method.providers.some((provider) => provider.available !== false)));
  }

  function selectedProvider(method)
  {
    if (!method?.providers)
    {
      return null;
    }
    return method.id === context.method && context.paymentProviderId
      ? method.providers.find((provider) => provider.id === context.paymentProviderId && provider.available !== false)
      : method.providers.find((provider) => provider.available !== false);
  }

  function paymentLogo(provider)
  {
    return provider.image ? `<img class="checkout-payment-logo ${provider.inverseLogo ? "is-inverse" : ""} ${provider.image === "cod.png" ? "is-cod" : ""}"
      src="../../assets/images/checkout/${escapeHtml(provider.image)}" alt="" width="64" height="24">`
      : '<span aria-hidden="true"></span>';
  }

  function paymentOption(method, provider, disabled)
  {
    const unavailable = disabled || provider.available === false;
    const selected = !unavailable && context.method === method.id
      && (!method.providers || selectedProvider(method)?.id === provider.id);
    const value = method.providers && provider.id !== method.providers[0]?.id
      ? method.id + ":" + provider.id : method.id;
    const description = unavailable
      ? provider.unavailableReason || (disabled ? "Tidak tersedia untuk kurir ini" : "Belum tersedia")
      : provider.description;
    return `
      <label class="checkout-payment-option ${unavailable ? "is-disabled" : ""}">
        ${paymentLogo(provider)}
        <span>
          <strong>${escapeHtml(provider.name)}</strong>
          ${description ? `<span class="checkout-helper">${escapeHtml(description)}</span>` : ""}
        </span>
        <input type="radio" name="checkoutChoice" value="${escapeHtml(value)}"
          data-method-id="${escapeHtml(method.id)}" data-provider-id="${method.providers ? escapeHtml(provider.id) : ""}"
          ${selected ? "checked" : ""} ${unavailable ? "disabled" : ""}>
      </label>`;
  }

  function showPaymentMethods()
  {
    dialogKind = "methods";
    const categories =
    {
      va: "Transfer ke Virtual Account",
      cod: "Bayar di Tempat",
      qris: "Bayar dengan QRIS",
      wallet: "Uang Elektronik",
      transfer: "Transfer Bank",
      card: "Kartu Kredit / Debit"
    };
    const categoryOrder = Object.keys(categories);
    const methods = [...context.methods].sort((first, second) =>
      categoryOrder.indexOf(first.id) - categoryOrder.indexOf(second.id));
    showDialog("Metode Pembayaran", `
      <div class="checkout-payment-body">
        <fieldset class="checkout-payment-categories">
          <legend class="visually-hidden">Pilih metode pembayaran</legend>
          ${methods.map((method) =>
          {
            const title = categories[method.id] || method.name;
            const disabled = method.id === "cod" && !selectedService()?.cod;
            const emptyProviders = method.providers && method.providers.length === 0;
            const selected = !disabled && context.method === method.id;
            const providers = method.providers || [{ ...method, description: method.detail }];
            return `
              <div class="checkout-payment-category ${disabled ? "is-unavailable" : ""} ${selected ? "is-selected" : ""}"
                data-payment-category="${escapeHtml(method.id)}">
                <button class="checkout-payment-toggle" type="button"
                  id="payment-category-${escapeHtml(method.id)}"
                  data-checkout-action="toggle-payment" aria-expanded="${selected}"
                  aria-controls="payment-options-${escapeHtml(method.id)}">
                  <span class="checkout-payment-category-heading">
                    <span>${escapeHtml(title)}</span>
                    <span class="checkout-payment-selected" ${selected ? "" : "hidden"}>${icon("check")}Dipilih</span>
                  </span>
                  ${icon("chevron")}
                  <span class="checkout-payment-logos" aria-hidden="true">
                    ${providers.map(paymentLogo).join("\n")}
                  </span>
                  ${disabled ? '<span class="checkout-payment-unavailable">Tidak tersedia untuk kurir ini</span>' : ""}
                  ${emptyProviders ? '<span class="checkout-payment-unavailable">Pilihan dalam kategori ini belum tersedia</span>' : ""}
                </button>
                <div class="checkout-payment-options" id="payment-options-${escapeHtml(method.id)}" ${selected ? "" : "hidden"}>
                  ${providers.map((provider) => paymentOption(method, provider, disabled)).join("\n") || `
                    <div class="checkout-payment-empty">
                      <p>Belum ada pilihan dalam kategori ini. Pilih metode lain atau muat kembali.</p>
                      ${button("retry-payment-methods", "Coba Lagi")}
                    </div>`}
                </div>
              </div>`;
          }).join("") || `
            <div class="checkout-payment-empty" role="status">
              <p>${repository.scenario === "methodError" ? "Layanan pembayaran sedang bermasalah." : "Metode pembayaran belum tersedia."}</p>
              <p>Coba muat kembali pilihan pembayaran.</p>
              ${button("retry-payment-methods", "Coba Lagi")}
            </div>`}
        </fieldset>
      </div>
      <div class="checkout-payment-footer">
        <p class="checkout-payment-current" aria-live="polite">
          <span>Pilihanmu</span>
          <strong id="checkout-payment-current"></strong>
        </p>
        <div class="checkout-dialog-actions">
          ${button("close", "Batal")}
          ${button("use-choice", "Gunakan Metode", false, "disabled")}
        </div>
      </div>`);
    updatePaymentChoice();
  }

  function updatePaymentChoice()
  {
    const chosen = dialogContent.querySelector('input[name="checkoutChoice"]:checked:not(:disabled)');
    const method = context.methods.find((candidate) => candidate.id === chosen?.dataset.methodId);
    const provider = method?.providers?.find((candidate) => candidate.id === chosen?.dataset.providerId);
    document.getElementById("checkout-payment-current").textContent = method
      ? [method.name, provider?.name || method.detail].join(" — ") : "Belum ada metode dipilih";
    dialogContent.querySelector('[data-checkout-action="use-choice"]').disabled = !method;
    dialogContent.querySelectorAll("[data-payment-category]").forEach((category) =>
    {
      const selected = category.dataset.paymentCategory === method?.id;
      category.classList.toggle("is-selected", selected);
      category.querySelector(".checkout-payment-selected").hidden = !selected;
    });
  }

  function togglePaymentCategory(target)
  {
    const expand = target.getAttribute("aria-expanded") !== "true";
    dialogContent.querySelectorAll(".checkout-payment-toggle").forEach((toggle) =>
    {
      const expanded = toggle === target && expand;
      toggle.setAttribute("aria-expanded", String(expanded));
      document.getElementById(toggle.getAttribute("aria-controls")).hidden = !expanded;
    });
  }

  function preparationHours()
  {
    const values = context.items.filter((item) => item.handling === "perishable")
      .map((item) => Number(context.schedule?.leadByProduct?.[item.productId] ?? context.schedule?.lead?.perishableHours ?? 4));
    return values.length ? Math.max(...values) : 0;
  }

  function slotProblem(slot, date = context.date)
  {
    if (!repository.live || !date || !slot)
    {
      return "";
    }
    const detail = context.schedule?.slotDetails?.[slot];
    if (context.schedule?.closedDates?.includes(date))
    {
      return "Toko tutup pada tanggal ini.";
    }
    if (context.schedule?.slotDetails && !detail)
    {
      return "Slot tidak tersedia.";
    }
    if ((context.schedule?.capacityByDate?.[date]?.[slot] ?? detail?.capacity) === 0)
    {
      return "Slot ditutup.";
    }
    if (context.schedule?.availability?.[date]?.[slot] === 0)
    {
      return "Slot penuh.";
    }
    const end = detail?.end || { PAGI: "12:00", SIANG: "16:00", SORE: "20:00" }[slot];
    const ready = Math.ceil((Date.now() + preparationHours() * 3600000) / 900000) * 900000;
    if (end && Date.parse(`${date}T${end}:00+07:00`) <= ready)
    {
      return "Batas waktu pemesanan slot telah lewat.";
    }
    return "";
  }

  function scheduleBounds()
  {
    const minimum = source.dateInWib(perishable() ? Date.now() : Date.now() + (context.schedule?.lead.durableDays ?? 1) * 86400000);
    const maximum = source.dateInWib(Date.now() + (context.schedule?.days ?? 30) * 86400000);
    return { minimum, maximum };
  }

  function dateProblem(date, bounds = scheduleBounds())
  {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || date < bounds.minimum || date > bounds.maximum)
    {
      return "Di luar jadwal pemesanan";
    }
    if (context.schedule?.closedDates?.includes(date))
    {
      return "Toko tutup";
    }
    if (perishable() && Object.keys(context.schedule?.slots ?? {}).every((slot) => slotProblem(slot, date)))
    {
      return "Slot tidak tersedia";
    }
    return "";
  }

  function nearestDate()
  {
    const bounds = scheduleBounds();
    return Object.keys(context.schedule?.availability ?? {}).sort().find((date) => !dateProblem(date, bounds));
  }

  function openDatePicker(month = context.date.slice(0, 7) || nearestDate()?.slice(0, 7) || scheduleBounds().minimum.slice(0, 7))
  {
    const bounds = scheduleBounds();
    if (month < bounds.minimum.slice(0, 7) || month > bounds.maximum.slice(0, 7))
    {
      month = bounds.minimum.slice(0, 7);
    }
    calendarMonth = month;
    const first = new Date(month + "-01T00:00:00Z");
    const year = first.getUTCFullYear();
    const monthIndex = first.getUTCMonth();
    const previous = new Date(Date.UTC(year, monthIndex - 1, 1)).toISOString().slice(0, 7);
    const next = new Date(Date.UTC(year, monthIndex + 1, 1)).toISOString().slice(0, 7);
    const offset = (first.getUTCDay() + 6) % 7;
    const days = new Date(Date.UTC(year, monthIndex + 1, 0)).getUTCDate();
    const title = new Intl.DateTimeFormat("id-ID", { month: "long", year: "numeric", timeZone: "UTC" }).format(first);
    const cells = Array.from({ length: offset }, () => '<span aria-hidden="true"></span>');
    for (let day = 1; day <= days; day++)
    {
      const date = month + "-" + String(day).padStart(2, "0");
      const reason = dateProblem(date, bounds);
      const selected = context.date === date;
      const label = date.split("-").reverse().join("/") + (reason ? " · " + reason : "");
      cells.push(`<button type="button" class="checkout-calendar-day" data-checkout-action="select-date"
        data-date="${date}" aria-label="${escapeHtml(label)}" aria-pressed="${selected}" title="${escapeHtml(reason)}"
        ${reason ? "disabled" : ""}>${day}</button>`);
    }
    dialogKind = "date-picker";
    showDialog("Tanggal pengiriman", `
      <div class="checkout-calendar-navigation">
        ${button("calendar-previous", "‹", true, `aria-label="Bulan sebelumnya" ${previous < bounds.minimum.slice(0, 7) ? "disabled" : ""}`)}
        <strong aria-live="polite">${escapeHtml(title)}</strong>
        ${button("calendar-next", "›", true, `aria-label="Bulan berikutnya" ${next > bounds.maximum.slice(0, 7) ? "disabled" : ""}`)}
      </div>
      <div class="checkout-calendar-grid">
        ${["Sen", "Sel", "Rab", "Kam", "Jum", "Sab", "Min"].map((day) => `<span class="checkout-calendar-weekday">${day}</span>`).join("")}
        ${cells.join("")}
      </div>
      <p class="checkout-helper">Tanggal abu-abu tidak tersedia atau toko tutup.</p>
      ${perishable() ? "" : `<div class="checkout-dialog-actions">${button("clear-date", "Tanpa jadwal khusus")}</div>`}`);
  }

  function selectDeliveryDate(date)
  {
    context.date = date;
    context.slot = "";
    context.serviceId = "";
    context.services = [];
    quote = null;
    closeDialog();
    render();
    changed();
    root.querySelector("#checkout-date")?.focus({ preventScroll: true });
  }

  function scheduleProblem()
  {
    if (!context.date)
    {
      return perishable() ? "Pilih tanggal dan slot pengiriman untuk produk Mudah Layu." : "";
    }
    const { minimum, maximum } = scheduleBounds();
    if (!/^\d{4}-\d{2}-\d{2}$/.test(context.date) || context.date < minimum || context.date > maximum)
    {
      return `Pilih tanggal yang memenuhi jadwal, paling jauh ${context.schedule?.days ?? 30} hari ke depan.`;
    }
    if (repository.live && context.schedule?.closedDates?.includes(context.date))
    {
      return "Toko tutup pada tanggal ini. Pilih tanggal pengiriman lain.";
    }
    if (perishable() && !context.slot)
    {
      return "Pilih slot pengiriman untuk produk Mudah Layu.";
    }
    if (perishable() && slotProblem(context.slot))
    {
      return slotProblem(context.slot) + " Pilih slot atau tanggal lain.";
    }
    if (["calendarClosed", "noSlots"].includes(repository.scenario) && !context.scheduleRecovered)
    {
      return repository.scenario === "calendarClosed" ? "Tanggal ini termasuk kalender tutup contoh. Pilih tanggal lain."
        : "Slot pada tanggal ini penuh. Pilih tanggal lain.";
    }
    const startHour = { PAGI: "08", SIANG: "12", SORE: "16" }[context.slot];
    if (!repository.live && perishable() && Date.parse(context.date + "T" + startHour + ":00:00+07:00") < Date.now() + 4 * 3600000)
    {
      return "Slot membutuhkan jeda minimal 4 jam. Pilih slot yang lebih akhir atau tanggal berikutnya.";
    }
    return "";
  }

  function maximumFor(item)
  {
    const siblings = context.items.filter((candidate) => candidate.lineId !== item.lineId && candidate.productId === item.productId)
      .reduce((sum, candidate) => sum + candidate.quantity, 0);
    const otherUnits = context.items.filter((candidate) => candidate.lineId !== item.lineId)
      .reduce((sum, candidate) => sum + candidate.quantity, 0);
    return Math.max(0, Math.min(item.availableStock, context.limits.perProduct - siblings, context.limits.total - otherUnits));
  }

  function problem()
  {
    if (!context?.items.length)
    {
      return "Pilih produk dari Keranjang untuk melanjutkan.";
    }
    if (context.orderLimit && context.method !== "cod")
    {
      return "Selesaikan pesanan Menunggu Pembayaran melalui Pesanan Saya.";
    }
    if (quantityDrafts.size || fieldErrors.size)
    {
      return "Perbaiki isian yang ditandai sebelum melanjutkan.";
    }
    if (context.items.some((item) => !item.available || !Number.isSafeInteger(item.price) || item.price < 0
      || item.quantity > maximumFor(item) || item.configurationValid === false))
    {
      return "Periksa produk, konfigurasi dan jumlah yang belum tersedia.";
    }
    const address = selectedAddress();
    if (!address)
    {
      return "Pilih alamat pengiriman.";
    }
    if (quote?.need_area_selection)
    {
      return "Pilih kelurahan atau area tujuan pada Metode Pengiriman.";
    }
    const addressErrors = window.RylvaAccountValidation.validate("address", address, { addressNote: 50 });
    if (quote?.destination_id)
    {
      for (const field of ["village", "district", "city", "province"])
      {
        delete addressErrors[field];
      }
    }
    if (Object.keys(addressErrors).length)
    {
      return "Lengkapi alamat, wilayah dan kode pos melalui Ganti Alamat.";
    }
    const scheduleError = scheduleProblem();
    if (scheduleError)
    {
      return scheduleError;
    }
    const service = selectedService();
    if (!service)
    {
      return "Pilih layanan kurir yang tersedia untuk seluruh produk.";
    }
    if (service.kind !== "regular" && (!address.point || !Number.isFinite(address.point.latitude)
      || !Number.isFinite(address.point.longitude) || Math.abs(address.point.latitude) > 90 || Math.abs(address.point.longitude) > 180))
    {
      return "Tambahkan titik lokasi untuk kurir instan/same-day, atau pilih reguler jika tersedia.";
    }
    if (!availableMethods().some((method) => method.id === context.method))
    {
      return "Pilih metode pembayaran yang tersedia.";
    }
    const paymentMethod = context.methods.find((method) => method.id === context.method);
    if (paymentMethod.providers && !selectedProvider(paymentMethod))
    {
      return "Pilihan bank atau e-wallet tidak lagi tersedia. Pilih kembali metode pembayaran.";
    }
    if (context.gift.enabled && !context.gift.message.trim())
    {
      return "Isi pesan kartu ucapan atau matikan opsi kartu.";
    }
    if (context.gift.enabled && Array.from(context.gift.message).length > context.limits.gift)
    {
      return `Pesan kartu ucapan maksimal ${context.limits.gift} karakter.`;
    }
    return "";
  }

  function panelHeading(title, symbol = null, action = "")
  {
    return `<div class="checkout-panel-heading">
      <h2>${symbol ? icon(symbol) : ""}${title}</h2>${action}
    </div>`;
  }

  function renderAddress()
  {
    const address = selectedAddress();
    return `
      <section class="checkout-panel checkout-address" data-figma-node="393:153">
        ${panelHeading("Alamat Pengiriman", "pin", button("address", address ? "Ganti" : "Tambah Alamat"))}
        ${address ? `
          <p class="checkout-recipient"><strong>${escapeHtml(address.label)} — ${escapeHtml(address.recipient)}</strong>
            <span>${escapeHtml(address.recipientPhone)}</span>
          </p>
          <p class="checkout-address-summary">${escapeHtml(addressDialog.fullAddress(address))}</p>
          ${!address.postcode ? '<p class="checkout-error">Kode pos belum lengkap. Ganti atau ubah alamat.</p>' : ""}
        ` : '<p>Belum ada alamat pengiriman. Tambahkan alamat untuk melihat pilihan kurir.</p>'}
      </section>`;
  }

  function renderSchedule()
  {
    const durableDays = context.schedule?.lead.durableDays ?? 1;
    const perishableHours = repository.live ? preparationHours() : context.schedule?.lead.perishableHours ?? 4;
    const { minimum, maximum } = scheduleBounds();
    const slots = context.schedule?.slots ?? { PAGI: "08.00–12.00 WIB", SIANG: "12.00–16.00 WIB", SORE: "16.00–20.00 WIB" };
    const labels = Object.fromEntries(Object.entries(slots).map(([code, label]) =>
      [code, context.schedule?.slotDetails?.[code]?.end
        ? `${context.schedule.slotDetails[code].start}–${context.schedule.slotDetails[code].end} WIB` : label]));
    const nearest = repository.live && perishable() ? nearestDate() : null;
    const scheduleError = scheduleProblem();
    return `
      <section class="checkout-panel checkout-schedule" data-figma-node="395:158">
        ${panelHeading("Jadwal Pengiriman", "calendar")}
        <p class="checkout-helper">${perishable() ? `Produk Mudah Layu memerlukan waktu persiapan ${perishableHours} jam. Penjemputan dapat dilakukan dalam slot yang masih tersedia.`
          : `Tanggal opsional untuk produk Tahan Lama. Pengiriman paling awal H+${durableDays}.`}</p>
        <div class="checkout-form-grid">
          <div class="checkout-field">
            <label for="checkout-date">Tanggal pengiriman${perishable() ? "" : " (opsional)"}</label>
            ${repository.live ? `<button id="checkout-date" class="checkout-date-trigger" type="button"
              data-checkout-action="date-picker" aria-haspopup="dialog" aria-describedby="checkout-schedule-help">
              <span>${escapeHtml(context.date ? context.date.split("-").reverse().join("/") : "Pilih tanggal pengiriman")}</span>
              ${icon("calendar")}
            </button>` : `<input id="checkout-date" type="date" value="${escapeHtml(context.date)}" min="${minimum}" max="${maximum}"
              aria-describedby="checkout-schedule-help">`}
          </div>
          ${perishable() ? `
          <div class="checkout-field">
            <label for="checkout-slot">Slot pengiriman (WIB)</label>
            <select id="checkout-slot" aria-describedby="checkout-schedule-help" ${repository.live && !context.date ? "disabled" : ""}>
              <option value="">Pilih slot pengiriman</option>
              ${Object.entries(labels).map(([value, label]) =>
              {
                const problem = slotProblem(value);
                return `<option value="${escapeHtml(value)}" ${context.slot === value ? "selected" : ""} ${problem ? "disabled" : ""}>${escapeHtml(label + (problem ? " · " + problem : ""))}</option>`;
              }).join("")}
            </select>
          </div>` : '<p class="checkout-helper checkout-schedule-optional">Slot tidak diperlukan untuk produk ini.</p>'}
        </div>
        <p id="checkout-schedule-help" class="${scheduleError ? "checkout-error" : "checkout-helper"}">${escapeHtml(scheduleError || "Semua waktu menggunakan WIB. Jadwal mengikuti ketersediaan layanan.")}</p>
        ${nearest ? `<p class="checkout-helper">Tanggal terdekat tersedia: ${nearest.split("-").reverse().join("/")}.</p>` : ""}
        ${repository.live && quote?.pickupAt && !scheduleError ? `<p class="checkout-helper">Penjemputan paling awal: ${escapeHtml(new Intl.DateTimeFormat("id-ID", { timeZone: "Asia/Jakarta", hour: "2-digit", minute: "2-digit" }).format(new Date(quote.pickupAt)))} WIB.</p>` : ""}
        ${context.schedule?.closedDates?.length ? `<p class="checkout-helper">Tanggal toko tutup: ${escapeHtml(context.schedule.closedDates.map((date) => date.split("-").reverse().join("/")).join(", "))}.</p>` : ""}
      </section>`;
  }

  function renderProducts()
  {
    return `
      <section class="checkout-panel checkout-products" data-figma-node="395:157">
        ${panelHeading("Produk Pesanan", "bag")}
        ${context.items.map((item) =>
        {
          const maxQty = maximumFor(item);
          const shortageReason = item.stockIssue?.reason
            || (!item.available || item.configurationValid === false
              ? "Produk tidak tersedia. Hapus atau sesuaikan di Keranjang."
              : (item.quantity > maxQty
                ? (maxQty <= 0 ? "Stok di gudang asal sedang habis." : "Stok tersedia hanya " + maxQty + " unit.")
                : ""));
          const isShortage = Boolean(shortageReason);
          const badgeLabel = isShortage
            ? ((item.stockIssue?.available ?? maxQty) <= 0 ? "Stok habis" : "Stok kurang")
            : "";
          return `
          <article class="checkout-product ${isShortage ? "is-stock-shortage" : ""}" data-line-id="${escapeHtml(item.lineId)}">
            <div class="checkout-product-row">
              <div class="checkout-product-image">
                <img src="${escapeHtml(item.image)}" alt="${escapeHtml(item.name)}" width="104" height="120">
              </div>
              <div class="checkout-product-copy">
                <div class="checkout-product-title-row">
                  <h3>${escapeHtml(item.name)}</h3>
                  ${isShortage ? `<span class="checkout-shortage-badge">${escapeHtml(badgeLabel)}</span>` : ""}
                </div>
                <p class="checkout-helper">${escapeHtml([item.variant, item.attributes].filter(Boolean).join(", "))}</p>
                ${item.configuration ? `
                  <details>
                    <summary>Konfigurasi buket</summary>
                    ${Array.isArray(item.configuration)
                      ? `<ul>${item.configuration.map((value) => `<li>${escapeHtml(value)}</li>`).join("")}</ul>`
                      : `<p>${escapeHtml(item.configuration)}</p>`}
                    ${button("cart", "Ubah di Keranjang")}
                  </details>` : ""}
                <p class="checkout-unit-price">${money(item.price)}<span> / ${escapeHtml(item.unit)}</span></p>
                ${isShortage ? `<p class="checkout-error checkout-shortage-reason">${escapeHtml(shortageReason)} ${(item.stockIssue?.available ?? maxQty) > 0 ? "Kurangi jumlah atau hapus item ini untuk melanjutkan." : "Hapus item ini agar pengiriman dapat dihitung."}</p>` : ""}
              </div>
              <div class="checkout-product-controls">
                <button class="checkout-icon-button" type="button" data-checkout-action="remove-item" data-id="${escapeHtml(item.lineId)}"
                  aria-label="Hapus ${escapeHtml(item.name)}">${icon("trash")}</button>
                <div class="checkout-quantity">
                  <button type="button" data-checkout-action="decrease" data-id="${escapeHtml(item.lineId)}"
                    aria-label="Kurangi jumlah ${escapeHtml(item.name)}" ${item.quantity <= 1 ? "disabled" : ""}>−</button>
                  <label class="visually-hidden" for="quantity-${escapeHtml(item.lineId)}">Jumlah ${escapeHtml(item.name)}</label>
                  <input id="quantity-${escapeHtml(item.lineId)}" data-quantity="${escapeHtml(item.lineId)}" type="text"
                    inputmode="numeric" value="${escapeHtml(quantityDrafts.get(item.lineId) ?? item.quantity)}"
                    aria-invalid="${fieldErrors.has(item.lineId) || isShortage}" aria-describedby="quantity-error-${escapeHtml(item.lineId)}">
                  <button type="button" data-checkout-action="increase" data-id="${escapeHtml(item.lineId)}"
                    aria-label="Tambah jumlah ${escapeHtml(item.name)}" ${item.quantity >= maxQty ? "disabled" : ""}>+</button>
                </div>
                <p class="checkout-line-total">${money(item.price * item.quantity)}</p>
              </div>
            </div>
            <p class="checkout-error" id="quantity-error-${escapeHtml(item.lineId)}">${escapeHtml(fieldErrors.get(item.lineId) || "")}</p>
            <details class="checkout-note" ${item.note ? "open" : ""}>
              <summary>${icon("note")}Tambah catatan untuk kami<span id="note-count-${escapeHtml(item.lineId)}">${Array.from(item.note || "").length}/200</span></summary>
              <label class="visually-hidden" for="note-${escapeHtml(item.lineId)}">Catatan untuk ${escapeHtml(item.name)}</label>
              <textarea id="note-${escapeHtml(item.lineId)}" data-note="${escapeHtml(item.lineId)}" rows="2" maxlength="200">${escapeHtml(item.note || "")}</textarea>
            </details>
          </article>`;
        }).join("")}
        <div class="checkout-gift">
          ${context.items.some((item) => item.hasBouquetCard)
            ? '<p class="checkout-helper">Pesan kartu buket sudah tercantum pada rincian rakitan. Kartu pesanan di bawah terpisah dan bersifat opsional.</p>' : ""}
          <label class="checkout-check"><input id="gift-enabled" type="checkbox" ${context.gift.enabled ? "checked" : ""}>Tambahkan kartu ucapan</label>
          <div id="checkout-gift-fields" ${context.gift.enabled ? "" : "hidden"}>
            <div class="checkout-gift-grid">
              <div class="checkout-field">
                <label for="gift-message">Pesan kartu ucapan</label>
                <textarea id="gift-message" rows="3" maxlength="200" placeholder="Sampaikan pesan Anda kepadanya"
                  aria-invalid="${context.gift.enabled && !context.gift.message.trim()}" aria-describedby="gift-count gift-error">${escapeHtml(context.gift.message)}</textarea>
                <p class="checkout-helper" id="gift-count">${Array.from(context.gift.message).length}/200 karakter</p>
                <p class="checkout-error" id="gift-error">${context.gift.enabled && !context.gift.message.trim() ? "Isi pesan atau matikan opsi kartu ucapan." : ""}</p>
              </div>
              <div>
                <div class="checkout-form-grid">
                  <div class="checkout-field"><label for="gift-from">Dari (opsional)</label><input id="gift-from" value="${escapeHtml(context.gift.from)}" maxlength="100" ${context.gift.anonymous ? "disabled" : ""}></div>
                  <div class="checkout-field"><label for="gift-to">Kepada (opsional)</label><input id="gift-to" value="${escapeHtml(context.gift.to)}" maxlength="100"></div>
                </div>
                <label class="checkout-check"><input id="gift-anonymous" type="checkbox" ${context.gift.anonymous ? "checked" : ""}>Kirim sebagai anonim</label>
              </div>
            </div>
          </div>
        </div>
      </section>`;
  }

  function courierOptions(choices, fieldName)
  {
    return choices.map((choice) => `
      <label>
        <input type="radio" name="${fieldName}" value="${escapeHtml(choice.id)}"
          ${fieldName === "shippingService" ? `id="checkout-courier-${escapeHtml(choice.id)}"` : ""}
          ${context.serviceId === choice.id ? "checked" : ""}>
        <span>
          <strong>${escapeHtml(choice.name)}</strong>
          ${choice.cod && repository.live ? '<small class="checkout-primary-tag">Bisa COD</small>' : ""}
          <span class="checkout-helper">${escapeHtml(choice.eta || "Estimasi tiba belum tersedia")}</span>
        </span>
        <strong>${money(choice.price)}</strong>
      </label>`).join("");
  }

  function renderShipping()
  {
    const service = selectedService();
    if (repository.live)
    {
      const choices = availableServices();
      const visible = choices.slice(0, courierPreviewLimit);
      if (service && !visible.includes(service))
      {
        visible[visible.length - 1] = service;
      }
      return `
        <section class="checkout-panel checkout-shipping" data-figma-node="401:246">
          ${panelHeading("Metode Pengiriman", "truck", choices.length > visible.length ? button("couriers", "Lihat Semua Kurir") : "")}
          ${destinationAreas.length ? `
            <div class="checkout-field">
              <label for="checkout-destination-area">Pilih Kelurahan / Area Tujuan</label>
              <select id="checkout-destination-area">
                <option value="">Pilih area</option>
                ${destinationAreas.map(({ id, label }) => `<option value="${escapeHtml(id)}"
                  ${String(id) === context.destinationId ? "selected" : ""}>${escapeHtml(label)}</option>`).join("")}
              </select>
            </div>` : ""}
          ${choices.length && Number.isSafeInteger(quote?.packageWeightGrams)
            ? '<p class="checkout-helper">Satu paket · ' + new Intl.NumberFormat("id-ID").format(quote.packageWeightGrams) + ' g total</p>' : ""}
          ${visible.length ? `<fieldset class="checkout-options checkout-courier-options">
            <legend class="visually-hidden">Pilih layanan pengiriman</legend>
            ${courierOptions(visible, "shippingService")}
          </fieldset>` : `<p id="checkout-shipping-message" class="checkout-helper" role="status">${pendingQuote
            ? "Memuat pilihan kurir…" : quote?.need_area_selection ? "Tarif akan dimuat setelah area dipilih."
              : context.addressId ? escapeHtml(quote?.shippingNotice || "Belum ada layanan tersedia untuk alamat, jadwal, dan isi pesanan ini.")
              : "Pilih alamat untuk melihat pilihan kurir."}</p>`}
        </section>`;
    }
    return `
      <section class="checkout-panel checkout-shipping" data-figma-node="401:246">
        ${panelHeading("Metode Pengiriman", "truck", button("couriers", "Lihat Semua Kurir"))}
        ${service ? `
          <div class="checkout-shipping-choice"><div>
            <strong>${escapeHtml(service.name)}</strong>
            ${service.cod ? '<span class="checkout-primary-tag">Bisa COD</span>' : ""}
            <p class="checkout-helper">${escapeHtml(service.eta || "Estimasi tiba belum tersedia")}</p>
          </div><strong>${money(service.price)}</strong></div>
        ` : `<p class="checkout-error">
          ${repository.scenario === "mixed" ? "Tidak ada layanan yang cocok untuk seluruh produk. Pisahkan pilihan di Keranjang."
              : "Belum ada layanan tersedia untuk alamat dan isi pesanan ini."}</p>
          ${button("address", "Ganti Alamat")}`}
      </section>`;
  }

  function renderMethods()
  {
    return `
      <section class="checkout-panel checkout-methods" data-figma-node="403:353">
        ${panelHeading("Metode Pembayaran", null, button("methods", "Lihat Semua"))}
        <fieldset><legend class="visually-hidden">Pilih metode pembayaran</legend>
          ${context.methods.length ? context.methods.map((method) =>
          {
            const disabled = (method.id === "cod" && !selectedService()?.cod)
              || (method.providers && !method.providers.some((provider) => provider.available !== false));
            const provider = selectedProvider(method);
            const unavailableSelection = method.id === context.method && method.providers
              && context.paymentProviderId && !provider;
            let description = provider?.name || method.detail;
            if (disabled)
            {
              description = method.id === "cod" ? "Tidak tersedia untuk kurir ini"
                : "Pilihan dalam kategori ini belum tersedia";
            }
            else if (unavailableSelection)
            {
              description = "Pilihan sebelumnya tidak tersedia. Pilih kembali.";
            }
            return `
              <label class="checkout-method ${disabled ? "is-disabled" : ""}">
                ${paymentLogo(provider || method)}
                <span>
                  <strong>${escapeHtml(method.name)}</strong>
                  <span class="checkout-helper">${escapeHtml(description)}</span>
                </span>
                <input id="payment-${method.id}" type="radio" name="paymentMethod" value="${method.id}" ${context.method === method.id ? "checked" : ""} ${disabled ? "disabled" : ""}>
              </label>`;
          }).join("") : `<p class="checkout-error">${repository.scenario === "methodError" ? "Layanan pembayaran sedang bermasalah." : "Metode pembayaran belum tersedia."}</p>${button("retry-services", "Coba Lagi")}`}
        </fieldset>
      </section>`;
  }

  function policyMarkup()
  {
    return `
      <ul class="checkout-policy-list">
        <li>Sebelum disiapkan, pembatalan dapat dilakukan sendiri dengan refund penuh. Setelah disiapkan perlu persetujuan toko; tidak berlaku untuk produk mudah layu yang telah dirangkai.</li>
        <li>Komplain kondisi barang maksimal <strong>24 jam setelah terkirim</strong>, dengan foto sebagai bukti.</li>
        <li>Refund diproses maksimal <strong>3 hari kerja setelah disetujui</strong>; waktu dana masuk mengikuti bank atau penyedia pembayaran.</li>
      </ul>
      <details class="checkout-policy-details"><summary>Risiko pengiriman dan kebijakan lengkap</summary>
        <p>Alamat salah atau penerima tidak tersedia pada produk Mudah Layu dapat memengaruhi refund atas biaya atau kerusakan yang wajar, setelah bukti upaya pengiriman dicatat.</p>
        <p>Kesalahan toko atau kurir tetap ditangani melalui investigasi dan penyelesaian yang proporsional. Refund tidak ditolak otomatis hanya karena jenis produk.</p>
        <p>
          Baca
          <a class="checkout-policy-link" href="/pages/public/terms-conditions.html" target="_blank" rel="noopener">Syarat dan Ketentuan</a>
          serta
          <a class="checkout-policy-link" href="/pages/public/cancellation-refund.html" target="_blank" rel="noopener">Pembatalan &amp; Refund</a>
          di tab baru agar rincian Checkout tetap tersedia.
        </p>
      </details>`;
  }

  function summaryMarkup()
  {
    const blocking = problem();
    const totalUnits = context.items.reduce((sum, item) => sum + item.quantity, 0);
    const disabled = blocking || pendingQuote || !quote || !consent || submitting || uncertain || Date.now() < retryAt;
    return `
      ${panelHeading("Detail Pembayaran")}
      <dl class="checkout-totals">
        <div><dt>Subtotal produk <small>(${context.items.length} jenis, ${totalUnits} barang)</small></dt><dd>${quote ? money(quote.subtotal) : "Menghitung…"}</dd></div>
        <div><dt>Ongkos kirim</dt><dd>${quote ? money(quote.shipping) : "Belum dihitung"}</dd></div>
        <div class="checkout-grand-total"><dt>Total pembayaran</dt><dd>${quote ? money(quote.total) : "Belum dihitung"}</dd></div>
      </dl>
      <p class="checkout-quote-status" role="status">${pendingQuote ? "Menghitung ulang rincian…"
        : quote?.need_area_selection ? "Pilih area tujuan untuk menghitung ongkir."
          : quote ? (repository.live ? quote.liveRates ? (perishable() ? "Tarif pengiriman Biteship." : "Tarif pengiriman RajaOngkir.") : "Ongkir simulasi untuk pengujian lokal."
          : "Rincian contoh sudah diperbarui.")
          : "Perbarui rincian sebelum membuat pesanan."}</p>
      ${!quote && !pendingQuote ? button("requote", "Perbarui Rincian") : ""}
      ${policyMarkup()}
      <label class="checkout-consent checkout-check">
        <input id="checkout-consent" type="checkbox" ${consent ? "checked" : ""} ${!quote || quote.need_area_selection || pendingQuote || submitting || uncertain ? "disabled" : ""}>
        <span>Saya telah memeriksa rincian pesanan dan menyetujui kebijakan pembelian.</span>
      </label>
      <button id="checkout-submit" class="button button-primary" type="button"
        data-checkout-action="create" aria-describedby="checkout-submit-help" ${disabled ? "disabled" : ""}>
        ${submitting ? "Sedang Membuat Pesanan…" : uncertain ? "Memeriksa Hasil Pemesanan" : context.method === "cod" ? "Buat Pesanan — Bayar di Tempat" : "Buat Pesanan &amp; Bayar"}
      </button>
      <p class="checkout-helper" id="checkout-submit-help">${escapeHtml(uncertain ? "Hasil belum diketahui. Gunakan Periksa Hasil sebelum mencoba membuat pesanan lagi."
        : blocking || (pendingQuote ? "Tunggu perhitungan terbaru." : !quote ? "Rincian belum siap." : !consent ? "Tinjau rincian, lalu centang persetujuan." : context.method === "cod" ? "Pembayaran dilakukan saat pesanan diterima." : "Anda akan melanjutkan ke instruksi pembayaran."))}</p>`;
  }

  function renderSummary()
  {
    const target = document.getElementById("checkout-summary");
    if (!target || !context || order)
    {
      return;
    }
    const focusId = target.contains(document.activeElement) ? document.activeElement.id : null;
    const policyOpen = target.querySelector(".checkout-policy-details")?.open;
    target.innerHTML = summaryMarkup();
    if (policyOpen)
    {
      target.querySelector(".checkout-policy-details").open = true;
    }
    if (focusId)
    {
      document.getElementById(focusId)?.focus({ preventScroll: true });
    }
  }

  function render()
  {
    const activeId = document.activeElement?.id;
    root.setAttribute("aria-busy", "false");
    if (!context.items.length)
    {
      pageState("Keranjang kosong", "Belum ada produk untuk dipesan. Pilih produk dari Keranjang atau lanjut menjelajah.", "empty");
      return;
    }
    root.innerHTML = `
      <div class="checkout-layout">
        ${renderAddress()}${renderSchedule()}${renderProducts()}${renderShipping()}${renderMethods()}
        <aside class="checkout-panel checkout-summary" id="checkout-summary" aria-label="Detail pembayaran">${summaryMarkup()}</aside>
      </div>
      <div class="checkout-back">${button("cart", icon("back") + "Kembali ke Keranjang")}</div>`;
    if (activeId)
    {
      document.getElementById(activeId)?.focus({ preventScroll: true });
    }
  }

  function pageState(title, message, code)
  {
    const access = ["login", "session", "verification", "denied"].includes(code);
    root.setAttribute("aria-busy", "false");
    root.innerHTML = `
      <section class="checkout-page-state">
        ${icon(access ? "shield" : "bag")}
        <h2 id="checkout-state-title">${escapeHtml(title)}</h2><p>${escapeHtml(message)}</p>
        <div class="checkout-dialog-actions">
          ${["login", "session", "verification"].includes(code) ? button("account", code === "verification" ? "Buka Akun" : "Masuk untuk Checkout", false)
            : !access && !["empty", "notFound"].includes(code) ? button("reload", "Coba Lagi", false) : ""}
          ${button("cart", "Kembali ke Keranjang")}
          ${code === "empty" ? button("catalog", "Lihat Produk") : ""}
        </div>
      </section>`;
  }

  async function requestQuote(preserveConsent = false)
  {
    const previousQuote = quote;
    const previousConsent = consent;
    const previousApproval = approvedPurchaseFingerprint;
    const revision = ++quoteRevision;
    pendingQuote = true;
    const shippingMessage = document.getElementById("checkout-shipping-message");
    if (shippingMessage && context.addressId)
    {
      shippingMessage.textContent = "Memuat pilihan kurir…";
    }
    consent = false;
    approvedPurchaseFingerprint = null;
    quote = null;
    renderSummary();
    try
    {
      const next = await repository.quote(structuredClone(context));
      if (revision !== quoteRevision || order)
      {
        return;
      }
      quote = next;
      if (repository.live)
      {
        const latest = new Map(next.items.map((item) => [item.lineId, item]));
        context.items.forEach((item) =>
        {
          const { price, basePrice, availableStock, available } = latest.get(item.lineId);
          Object.assign(item, { price, basePrice, availableStock, available, stockIssue: null });
        });
        context.services = next.services;
        if (next.need_area_selection)
        {
          destinationAreas = next.areas;
          context.destinationId = null;
          context.serviceId = "";
        }
        repository.acceptQuote(next);
        pendingQuote = false;
        render();
      }
      const sameAmounts = previousQuote?.subtotal === next.subtotal
        && previousQuote?.shipping === next.shipping && previousQuote?.total === next.total;
      if (preserveConsent && previousConsent && sameAmounts && previousApproval === JSON.stringify(context))
      {
        consent = true;
        approvedPurchaseFingerprint = previousApproval;
      }
    }
    catch (error)
    {
      if (revision === quoteRevision)
      {
        if (error.code === "SHIPPING_AREA_MISMATCH")
        {
          context.destinationId = null;
          await requestQuote();
          return;
        }
        if (repository.live && error.code === "cutoffChanged" && repository.refreshSchedule)
        {
          const updated = await repository.refreshSchedule().catch(() => null);
          if (updated && revision === quoteRevision)
          {
            context.schedule = updated;
            render();
          }
          if (revision !== quoteRevision)
          {
            return;
          }
        }
        const unavailableList = Array.isArray(error.unavailableItems) ? error.unavailableItems : [];
        if (unavailableList.length)
        {
          const issueMap = new Map(unavailableList.map((entry) => [entry.lineId, entry]));
          context.items.forEach((item) =>
          {
            const issue = issueMap.get(item.lineId) || null;
            item.stockIssue = issue;
            if (issue && Number.isSafeInteger(issue.available))
            {
              item.availableStock = Math.max(0, issue.available);
            }
          });
          pendingQuote = false;
          render();
        }
        const refreshedShippingMessage = document.getElementById("checkout-shipping-message");
        if (refreshedShippingMessage)
        {
          refreshedShippingMessage.textContent = unavailableList.length
            ? "Kurangi jumlah atau hapus produk bertanda abu-abu agar pilihan kurir dapat dimuat."
            : "Pilihan kurir belum dapat dimuat. Perbarui rincian untuk mencoba lagi.";
        }
        feedback(error.message, "warning", "requote");
      }
    }
    finally
    {
      if (revision === quoteRevision)
      {
        pendingQuote = false;
        renderSummary();
      }
    }
  }

  function changed(requote = true)
  {
    consent = false;
    approvedPurchaseFingerprint = null;
    repository.syncCart?.(context);
    if (context.method === "cod" && !selectedService()?.cod)
    {
      context.method = "";
      feedback("Kurir yang dipilih tidak mendukung COD. Pilih metode pembayaran lain.", "warning");
    }
    if (requote)
    {
      requestQuote();
    }
    else
    {
      quote = null;
      renderSummary();
    }
  }

  function changeQuantity(lineId, value)
  {
    const item = context.items.find((candidate) => candidate.lineId === lineId);
    if (!item || submitting || uncertain)
    {
      return;
    }
    if (!/^\d+$/.test(value) || Number(value) < 1 || Number(value) > maximumFor(item))
    {
      quantityDrafts.set(lineId, value);
      fieldErrors.set(lineId, "Isi jumlah bulat 1–" + maximumFor(item) + " sesuai stok dan batas pesanan.");
      consent = false;
      render();
      return;
    }
    quantityDrafts.delete(lineId);
    fieldErrors.delete(lineId);
    item.quantity = Number(value);
    consent = false;
    render();
    changed();
  }

  function draftSignature()
  {
    return JSON.stringify({ notes: context?.items.map((item) => item.note), gift: context?.gift, quantities: [...quantityDrafts] });
  }

  function goCart()
  {
    const navigate = () =>
    {
      bypassLeave = true;
      if (context)
      {
        repository.syncCart?.(context, Boolean(order));
      }
      location.assign(repository.returnToCart?.() || "/pages/customer/cart.html");
    };
    if (!order && context && (draftSignature() !== originalDraft || quantityDrafts.size))
    {
      confirm("Kembali ke Keranjang?", "Catatan atau kartu yang belum menjadi pesanan akan ditinggalkan. Isi keranjang yang sudah tersimpan tetap ada.", navigate);
    }
    else
    {
      navigate();
    }
  }

  function loadSnap(clientKey, production)
  {
    snapScript ||= new Promise((resolve, reject) =>
    {
      const script = document.createElement("script");
      script.src = production ? "https://app.midtrans.com/snap/snap.js" : "https://app.sandbox.midtrans.com/snap/snap.js";
      script.dataset.clientKey = clientKey;
      script.onload = () => resolve(window.snap);
      script.onerror = reject;
      document.head.append(script);
    });
    return snapScript;
  }

  function awaitingOnlinePayment()
  {
    return repository.live && order && !order.isCod && order.paymentStatus === "Menunggu"
      && order.orderStatus === "Menunggu Pembayaran";
  }

  function schedulePaymentCheck(delay = 5000, priority = false)
  {
    clearTimeout(paymentCheckTimer);
    if (awaitingOnlinePayment() && !document.hidden && navigator.onLine)
    {
      paymentCheckTimer = setTimeout(() => checkPaymentStatus(priority), delay);
    }
  }

  function showPaymentRevalidation(message)
  {
    const status = document.getElementById("checkout-payment-revalidation");
    if (!status)
    {
      return;
    }
    status.textContent = message;
    status.hidden = !message;
    root.querySelector(".checkout-payment-panel")?.toggleAttribute("hidden", Boolean(message));
    root.querySelector(".checkout-payment-fallback")?.toggleAttribute("hidden", Boolean(message));
  }

  async function checkPaymentStatus(priority = false, revalidate = false)
  {
    if (!repository.live || !order || !intent || (!revalidate && !awaitingOnlinePayment()) || document.hidden)
    {
      return;
    }
    if (revalidate)
    {
      showPaymentRevalidation(navigator.onLine ? "Memeriksa status pesanan…"
        : "Sambungkan kembali untuk memeriksa status pesanan.");
    }
    if (checkingPayment)
    {
      paymentRefreshQueued ||= priority || revalidate;
      return;
    }
    if (!navigator.onLine)
    {
      return;
    }
    clearTimeout(paymentCheckTimer);
    checkingPayment = true;
    let delay = 5000;
    let prioritizeNext = false;
    try
    {
      // Read the database first so a verified webhook updates the UI without a gateway call.
      let updated = await repository.inspectIntent(intent);
      if (awaitingOnlinePayment()
        && updated.orderStatus === order.orderStatus && updated.paymentStatus === order.paymentStatus
        && order.paymentUrl)
      {
        const immediate = priority || revalidate;
        const remaining = (immediate ? 5000 : 30000) - (Date.now() - lastGatewayCheckAt);
        if (remaining <= 0)
        {
          lastGatewayCheckAt = Date.now();
          updated = await repository.payment(order.orderId, "refresh");
        }
        else if (immediate)
        {
          delay = remaining;
          prioritizeNext = true;
        }
      }
      if (updated.orderStatus !== order.orderStatus || updated.paymentStatus !== order.paymentStatus)
      {
        order = { ...order, orderStatus: updated.orderStatus, paymentStatus: updated.paymentStatus };
        renderResult();
      }
      else
      {
        showPaymentRevalidation("");
      }
    }
    catch (error)
    {
      if (revalidate || [401, 403, 404].includes(error.status))
      {
        showPaymentRevalidation("Status pesanan belum dapat diperiksa. Buka Detail Pesanan untuk melanjutkan.");
      }
      if ([401, 403, 404].includes(error.status))
      {
        return;
      }
      delay = Math.max(10000, (error.retryAt || 0) - Date.now());
    }
    finally
    {
      checkingPayment = false;
    }
    const priorityCheck = prioritizeNext || paymentRefreshQueued;
    paymentRefreshQueued = false;
    schedulePaymentCheck(delay, priorityCheck);
  }

  async function showEmbeddedPayment(session, production, isQris)
  {
    const target = document.getElementById("checkout-snap");
    const status = document.getElementById("checkout-snap-status");
    const fallback = document.querySelector(".checkout-payment-fallback");
    const unavailable = () =>
    {
      if (!target.isConnected)
      {
        return;
      }
      target.hidden = true;
      status.textContent = "Instruksi pembayaran belum dapat dimuat. Buka pembayaran di tab baru untuk pesanan ini.";
      fallback?.classList.replace("button-secondary", "button-primary");
    };
    try
    {
      const snap = await loadSnap(session.clientKey, production);
      if (!target.isConnected)
      {
        return;
      }
      target.hidden = false;
      status.textContent = isQris ? "Pindai kode QRIS untuk menyelesaikan pembayaran." : "";
      snap.embed(session.token,
      {
        embedId: target.id,
        language: "id",
        uiMode: isQris ? "qr" : "auto",
        onSuccess: () => checkPaymentStatus(true),
        onPending: () => checkPaymentStatus(),
        onError: unavailable,
        onClose: unavailable
      });
      const revealPayment = () =>
      {
        const heading = document.getElementById("checkout-payment-title");
        if (heading && !target.hidden && target.getBoundingClientRect().top > innerHeight / 2)
        {
          const headerBottom = document.querySelector(".storefront-header")?.getBoundingClientRect().bottom ?? 0;
          const top = window.scrollY + heading.getBoundingClientRect().top - Math.max(0, headerBottom) - 16;
          window.scrollTo({ top, behavior: "instant" });
        }
      };
      target.querySelector("iframe")?.addEventListener("load", () => requestAnimationFrame(revealPayment), { once: true });
      requestAnimationFrame(revealPayment);
    }
    catch
    {
      unavailable();
    }
  }

  function renderResult()
  {
    quoteRevision++;
    submitting = false;
    uncertain = false;
    feedback("", "success");
    const orderRef = repository.live && order.orderNo ? order.orderNo : order.orderId;
    const paymentUrl = "/pages/customer/payment.html?orderId=" + encodeURIComponent(orderRef);
    const detailUrl = "/pages/customer/order-detail.html?orderId=" + encodeURIComponent(orderRef);
    const production = order.paymentMode === "production";
    const isQris = (order.paymentMethod || "QRIS") === "QRIS";
    const paymentLabel = {
      E_WALLET: "E-Wallet", VIRTUAL_ACCOUNT: "Virtual Account", TRANSFER_BANK: "Transfer Bank",
      KARTU_KREDIT_DEBIT: "Kartu Kredit / Debit"
    }[order.paymentMethod] || "QRIS";
    const paymentPattern = production ? /^https:\/\/app\.midtrans\.com\/snap\/[^\s\\]+$/ : /^https:\/\/app\.sandbox\.midtrans\.com\/snap\/[^\s\\]+$/;
    const snapUrl = paymentPattern.test(order.paymentUrl || "") ? order.paymentUrl : null;
    const paymentStatus = repository.live ? order.paymentStatus || "Menunggu" : "Menunggu";
    const awaitingPayment = !order.isCod && paymentStatus === "Menunggu" && order.orderStatus === "Menunggu Pembayaran";
    const canEmbed = awaitingPayment && snapUrl && order.snap?.token && order.snap?.clientKey;
    let title = repository.live ? (awaitingPayment ? "Selesaikan pembayaran" : "Pesanan berhasil dibuat") : "Pesanan contoh berhasil dibuat";
    let resultIcon = awaitingPayment ? "clock" : "check";
    let finalMessage = "";
    if (paymentStatus === "Perlu Ditinjau")
    {
      title = "Pembayaran sedang diperiksa";
      resultIcon = "clock";
      finalMessage = "Lihat perkembangan pemeriksaan di Detail Pesanan.";
    }
    else if (paymentStatus === "Kedaluwarsa")
    {
      title = "Waktu pembayaran berakhir";
      resultIcon = "clock";
      finalMessage = "Instruksi pembayaran kedaluwarsa. Buka Detail Pesanan untuk melihat status terakhir.";
    }
    else if (order.orderStatus === "Dibatalkan" || paymentStatus === "Dibatalkan")
    {
      title = "Pesanan dibatalkan";
      resultIcon = "close";
      finalMessage = "Instruksi pembayaran pesanan ini sudah ditutup.";
    }
    else if (paymentStatus === "Gagal")
    {
      title = "Pembayaran gagal";
      resultIcon = "close";
      finalMessage = "Buka Detail Pesanan untuk memeriksa tindakan yang tersedia.";
    }
    else if (paymentStatus === "Berhasil")
    {
      title = "Pembayaran berhasil";
    }
    root.innerHTML = `
      <section class="checkout-result${canEmbed ? " checkout-result--payment" : ""}">
        ${canEmbed ? "" : `<div class="checkout-result-icon">${icon(resultIcon)}</div>`}
        <h2 tabindex="-1" id="checkout-result-title">${title}</h2>
        ${finalMessage ? `<p>${finalMessage}</p>` : ""}
        ${order.isCod && !finalMessage ? "<p>Pesanan siap diproses. Pembayaran dilakukan saat pesanan diterima.</p>" : ""}
        ${!repository.live && !order.isCod ? "<p>Lanjutkan ke instruksi pembayaran untuk menyelesaikan pesanan.</p>" : ""}
        ${canEmbed ? `<section class="checkout-payment-panel" aria-labelledby="checkout-payment-title">
          <h3 id="checkout-payment-title" tabindex="-1">${paymentLabel}</h3>
          <p class="checkout-helper" id="checkout-snap-status" role="status">${isQris ? "Memuat kode QRIS…" : "Memuat instruksi pembayaran…"}</p>
          <div id="checkout-snap" hidden></div>
        </section>` : ""}
        ${repository.live && awaitingPayment ? '<p id="checkout-payment-revalidation" class="checkout-helper" role="status" hidden></p>' : ""}
        ${repository.live && awaitingPayment ? '<p class="checkout-helper">Stok dicadangkan sampai pembayaran terkonfirmasi.</p>' : ""}
        ${!repository.live ? '<p class="checkout-helper">Ini simulasi pratinjau. Tidak ada transaksi, pengiriman atau pengurangan stok nyata.</p>' : ""}
        ${repository.live && awaitingPayment && !snapUrl ? '<p class="checkout-helper">Instruksi pembayaran dapat disiapkan dari Detail Pesanan.</p>' : ""}
        <dl class="checkout-result-details">
          <div><dt>${repository.live ? "Nomor pesanan" : "Nomor pesanan contoh"}</dt><dd>${escapeHtml(order.orderNo)}</dd></div>
          <div><dt>Status pesanan</dt><dd><span class="badge" data-status="${escapeHtml(order.orderStatus)}">${escapeHtml(order.orderStatus)}</span></dd></div>
          <div><dt>Status pembayaran</dt><dd><span class="badge" data-status="${escapeHtml(paymentStatus)}">${escapeHtml(paymentStatus)}${order.isCod && paymentStatus === "Menunggu" ? " — Bayar saat diterima" : ""}</span></dd></div>
          <div><dt>${finalMessage ? "Total pesanan" : "Total pembayaran"}</dt><dd><strong>${money(order.totalAmount)}</strong></dd></div>
        </dl>
        ${repository.scenario === "paymentInitError" ? '<p class="checkout-feedback">Pesanan contoh sudah dibuat, tetapi instruksi pembayaran belum tersedia. Buka Pembayaran untuk menyiapkan instruksi pada pesanan yang sama.</p>' : ""}
        <div class="checkout-dialog-actions${repository.live ? " checkout-result-actions" : ""}">
          ${!order.isCod && !repository.live ? `<a class="button button-primary" href="${paymentUrl}">Lanjut ke Pembayaran</a>` : ""}
          ${awaitingPayment && snapUrl ? `<a class="button ${canEmbed ? "button-secondary" : "button-primary"} checkout-payment-fallback"
            href="${escapeHtml(snapUrl)}" target="_blank" rel="noopener noreferrer">Buka pembayaran di tab baru</a>` : ""}
          <a class="button ${order.isCod || (repository.live && !snapUrl) ? "button-primary" : "button-secondary"}" href="${detailUrl}">Detail Pesanan</a>
          <a class="button button-secondary" href="/pages/customer/my-orders.html">Pesanan Saya</a>
        </div>
      </section>`;
    root.setAttribute("aria-busy", "false");
    announce(repository.live ? title + ". Status pembayaran " + paymentStatus + "." : "Pesanan contoh dibuat. Status pembayaran masih menunggu.");
    schedulePaymentCheck();
    if (canEmbed)
    {
      document.getElementById("checkout-payment-title").focus({ preventScroll: true });
      showEmbeddedPayment(order.snap, production, isQris);
      return;
    }
    window.scrollTo(0, 0);
    document.getElementById("checkout-result-title").focus({ preventScroll: true });
  }

  async function inspect()
  {
    if (submitting || !intent)
    {
      return;
    }
    submitting = true;
    renderSummary();
    try
    {
      order = await repository.inspectIntent(intent);
      renderResult();
    }
    catch (error)
    {
      if (repository.live && error.code === "notCreated")
      {
        intent = null;
        uncertain = false;
        render();
        feedback(error.message, "warning", "requote");
      }
      else
      {
        feedback(error.message, "warning", "inspect");
      }
    }
    finally
    {
      submitting = false;
      renderSummary();
    }
  }

  async function createOrder()
  {
    if (submitting || uncertain || problem() || !quote || pendingQuote || !consent || Date.now() < retryAt)
    {
      return;
    }
    submitting = true;
    intent ||= crypto.randomUUID();
    root.querySelectorAll("button, input, select, textarea").forEach((element) => element.disabled = true);
    renderSummary();
    feedback(repository.live ? "Sedang membuat pesanan…" : "Sedang membuat pesanan contoh. Tunggu hasil sebelum mencoba lagi.");
    try
    {
      order = await repository.createOrder(structuredClone(context), intent, approvedPurchaseFingerprint);
      renderResult();
    }
    catch (error)
    {
      if (["uncertain", "offline"].includes(error.code))
      {
        uncertain = true;
        feedback(error.message, "warning", "inspect");
      }
      else
      {
        intent = null;
        consent = false;
        if (error.code === "priceChanged")
        {
          const previous = context.items[0].price;
          context.items[0].price = error.price;
          feedback("Harga " + context.items[0].name + " berubah dari " + money(previous) + " menjadi " + money(error.price) + ". Tinjau total dan setujui ulang.", "warning");
        }
        else if (error.code === "stockChanged")
        {
          context.items[0].availableStock = 0;
          context.items[0].available = false;
          feedback(error.message, "danger");
        }
        else if (error.code === "rateLimited")
        {
          retryAt = error.retryAt;
          feedback("Terlalu banyak percobaan. Tunggu " + Math.ceil((retryAt - Date.now()) / 1000) + " detik sebelum mencoba lagi.", "warning");
          setTimeout(renderSummary, Math.max(0, retryAt - Date.now()) + 30);
        }
        else if (error.code === "orderLimit")
        {
          feedback("Sudah ada 3 pesanan Menunggu Pembayaran. Selesaikan atau batalkan melalui Pesanan Saya.", "warning", "orders");
          context.orderLimit = true;
        }
        else if (error.code === "addressChanged")
        {
          context.addressId = null;
          resetDestination();
          feedback("Alamat terpilih sudah berubah. Pilih alamat dan periksa ongkir kembali.", "warning");
        }
        else if (error.code === "cutoffChanged")
        {
          context.date = "";
          context.slot = "";
          if (repository.refreshSchedule)
          {
            context.schedule = await repository.refreshSchedule().catch(() => context.schedule);
          }
          feedback("Batas waktu jadwal sudah berubah. Pilih tanggal dan slot kembali.", "warning");
        }
        else
        {
          feedback(error.code === "policyChanged" ? "Kebijakan diperbarui. Baca rincian dan setujui ulang."
            : error.code === "csrf" ? "Sesi perlu diperbarui. Muat ulang aman sebelum melanjutkan."
              : error.message, "warning", "requote");
        }
        quote = null;
      }
    }
    finally
    {
      submitting = false;
      if (!order)
      {
        render();
        if (uncertain)
        {
          root.querySelectorAll("button, input, select, textarea").forEach((element) => element.disabled = true);
        }
        else
        {
          await requestQuote();
        }
      }
    }
  }

  function resetDestination()
  {
    if (!repository.live)
    {
      return;
    }
    destinationAreas = [];
    context.destinationId = null;
    context.serviceId = "";
    context.services = [];
    quote = null;
  }

  addressDialog = window.RylvaCheckoutAddress({ dialog, content: dialogContent, repository, escapeHtml, icon,
    show: showDialog, close: closeDialog, announce, confirm,
    select(id)
    {
      if (context.addressId !== id)
      {
        resetDestination();
      }
      context.addressId = id;
      render();
      changed();
    },
    addressesChanged(addresses)
    {
      const previousAddress = selectedAddress();
      context.addresses = addresses;
      if (!addresses.some((address) => address.id === context.addressId))
      {
        context.addressId = null;
      }
      if (JSON.stringify(previousAddress) !== JSON.stringify(selectedAddress()))
      {
        resetDestination();
      }
      render();
      changed();
    }
  });

  async function load()
  {
    root.setAttribute("aria-busy", "true");
    root.innerHTML = '<section class="checkout-panel checkout-loading"><h2>Memuat Checkout…</h2><div class="skeleton"></div><div class="skeleton"></div><p>Menyiapkan rincian pesanan.</p></section>';
    try
    {
      context = await repository.load();
      if (!repository.live && window.RylvaCustomerPreviewAccess?.isSignedOut())
      {
        pageState("Masuk untuk Checkout", "Sesi contoh telah keluar. Masuk dengan akun pelanggan untuk melanjutkan.", "login");
        return;
      }
      if (!repository.live && !repository.workbench && new URLSearchParams(location.search).get("from") === "cart")
      {
        try
        {
          const handoff = JSON.parse(sessionStorage.getItem("rylva-cart-checkout-preview-v1"));
          if (handoff?.mode === "guest")
          {
            pageState("Masuk untuk Checkout", "Keranjang tamu tetap tersimpan. Autentikasi pelanggan belum terhubung pada pratinjau ini; belum ada pesanan dibuat.", "login");
            return;
          }
        }
        catch
        {
          pageState("Pilihan belum dapat dimuat", "Kembali ke Keranjang untuk memilih barang lagi.", "notFound");
          return;
        }
      }
      originalDraft = draftSignature();
      const savedIntent = !repository.workbench ? repository.readIntent() : null;
      if (savedIntent?.key)
      {
        intent = savedIntent.key;
        uncertain = true;
        render();
        await inspect();
        return;
      }
      render();
      if (context.mergeNotice)
      {
        feedback(context.mergeNotice, "info");
      }
      if (!context.items.length)
      {
        return;
      }
      await requestQuote();
      if (["success", "alreadyCreated"].includes(repository.scenario))
      {
        context.method = "qris";
        await requestQuote();
        consent = true;
        approvedPurchaseFingerprint = JSON.stringify(context);
        await createOrder();
      }
      if (!repository.storageAvailable)
      {
        feedback("Penyimpanan tab dibatasi. Rincian contoh hanya tersedia selama halaman ini terbuka.", "warning");
      }
    }
    catch (error)
    {
      const messages = { login: "Masuk dengan akun pelanggan terverifikasi untuk melanjutkan.",
        verification: "Verifikasi akun sebelum membuat pesanan.", session: "Sesi berakhir. Masuk kembali untuk melanjutkan.",
        denied: "Akun ini tidak memiliki akses Checkout.", notFound: "Data Checkout tidak ditemukan." };
      pageState(["login", "session", "verification", "denied"].includes(error.code) ? "Akses Checkout" : "Checkout belum dapat dimuat",
        messages[error.code] || error.message, error.code);
    }
  }

  async function action(name, target)
  {
    if (name === "confirm-cancel")
    {
      dialogKind = "address";
      confirmCancel?.();
      return;
    }
    if (name === "confirm")
    {
      const callback = confirmAction;
      closeDialog();
      await callback?.();
      return;
    }
    if (name === "close")
    {
      if (dialogKind === "address")
      {
        addressDialog.requestClose();
      }
      else
      {
        closeDialog();
      }
      return;
    }
    if (name === "cart")
    {
      goCart();
    }
    else if (name === "orders")
    {
      bypassLeave = true;
      location.assign("/pages/customer/my-orders.html");
    }
    else if (name === "account")
    {
      const destination = new URL("/pages/auth/customer-login.html", location.origin);
      destination.searchParams.set("returnTo", location.pathname + location.search);
      bypassLeave = true;
      location.assign(destination.pathname + destination.search);
    }
    else if (name === "catalog")
    {
      showDialog("Lihat Produk", '<p>Katalog belum terhubung pada pratinjau ini. Isi keranjang contoh dapat diperiksa dari halaman Keranjang.</p>' + button("cart", "Buka Keranjang"));
    }
    else if (name === "reload")
    {
      repository.recover();
      feedback("");
      await load();
    }
    else if (name === "inspect")
    {
      await inspect();
    }
    else if (submitting || uncertain || !context)
    {
      return;
    }
    else if (name === "date-picker")
    {
      openDatePicker();
    }
    else if (dialogKind === "date-picker" && ["calendar-previous", "calendar-next"].includes(name))
    {
      const month = new Date(calendarMonth + "-01T00:00:00Z");
      month.setUTCMonth(month.getUTCMonth() + (name === "calendar-next" ? 1 : -1));
      openDatePicker(month.toISOString().slice(0, 7));
    }
    else if (dialogKind === "date-picker" && name === "select-date" && !dateProblem(target.dataset.date))
    {
      selectDeliveryDate(target.dataset.date);
    }
    else if (dialogKind === "date-picker" && name === "clear-date" && !perishable())
    {
      selectDeliveryDate("");
    }
    else if (name === "address")
    {
      dialogKind = "address";
      addressDialog.open(context);
    }
    else if (name === "requote" || name === "retry-services")
    {
      if (name === "retry-services" && !repository.live)
      {
        const fresh = source.create("normal");
        context.methods = fresh.methods;
        context.services = fresh.services;
        render();
      }
      feedback("");
      await requestQuote();
    }
    else if (name === "methods" || name === "retry-payment-methods")
    {
      if (name === "retry-payment-methods")
      {
        target.disabled = true;
        target.textContent = "Memuat...";
        await action("retry-services");
        if (!dialog.open || dialogKind !== "methods" || !target.isConnected)
        {
          return;
        }
      }
      showPaymentMethods();
    }
    else if (name === "toggle-payment")
    {
      togglePaymentCategory(target);
    }
    else if (name === "couriers")
    {
      dialogKind = name;
      const choices = availableServices();
      showDialog("Pilih Kurir", `
        <fieldset class="checkout-options">
          <legend class="visually-hidden">Layanan pengiriman</legend>
          ${courierOptions(choices, "checkoutChoice") || '<p class="checkout-error">Belum ada pilihan tersedia. Ganti alamat/jadwal atau kembali ke Keranjang.</p>'}
        </fieldset>
        <div class="checkout-dialog-actions">
          ${button("close", "Batal")}
          ${choices.length ? button("use-choice", "Gunakan Kurir", false) : ""}
        </div>`);
    }
    else if (name === "use-choice")
    {
      const chosen = dialogContent.querySelector('input[name="checkoutChoice"]:checked');
      if (!chosen || chosen.disabled)
      {
        announce("Pilih salah satu opsi sebelum melanjutkan.");
        return;
      }
      const methodId = chosen.dataset.methodId || chosen.value;
      const paymentMethod = context.methods.find((method) => method.id === methodId);
      const providerId = chosen.dataset.providerId || null;
      if (dialogKind === "methods" && (!availableMethods().some((method) => method.id === methodId)
        || (paymentMethod?.providers && !paymentMethod.providers.some((provider) => provider.id === providerId && provider.available !== false))))
      {
        showPaymentMethods();
        announce("Metode ini tidak lagi tersedia. Pilih metode pembayaran lain.");
        return;
      }
      const returnAction = dialogKind;
      if (dialogKind === "methods")
      {
        context.method = methodId;
        context.paymentProviderId = providerId;
      }
      else
      {
        context.serviceId = chosen.value;
      }
      closeDialog();
      render();
      changed();
      root.querySelector(`[data-checkout-action="${returnAction}"]`)?.focus({ preventScroll: true });
    }
    else if (name === "increase" || name === "decrease")
    {
      const item = context.items.find((candidate) => candidate.lineId === target.dataset.id);
      changeQuantity(item.lineId, String(item.quantity + (name === "increase" ? 1 : -1)));
    }
    else if (name === "remove-item")
    {
      confirm("Hapus produk dari Checkout?", "Produk ini tidak akan termasuk dalam pesanan. Periksa kembali isi Keranjang setelah kembali.", () =>
      {
        context.items = context.items.filter((item) => item.lineId !== target.dataset.id);
        fieldErrors.delete(target.dataset.id);
        quantityDrafts.delete(target.dataset.id);
        render();
        changed();
      });
    }
    else if (name === "create")
    {
      await createOrder();
    }
  }

  document.addEventListener("click", (event) =>
  {
    const addressAction = event.target.closest("[data-address-action]");
    if (addressAction)
    {
      addressDialog.action(addressAction.dataset.addressAction, addressAction);
      return;
    }
    const target = event.target.closest("[data-checkout-action]");
    if (target)
    {
      action(target.dataset.checkoutAction, target);
    }
  });
  dialog.addEventListener("cancel", (event) =>
  {
    event.preventDefault();
    action("close");
  });
  dialog.addEventListener("keydown", (event) =>
  {
    if (event.key !== "Tab")
    {
      return;
    }
    const focusable = [...dialog.querySelectorAll("button, a[href], input, select, textarea, [tabindex]")]
      .filter((element) => !element.disabled && element.tabIndex >= 0 && element.getClientRects().length);
    const first = focusable[0];
    const last = focusable.at(-1);
    if (!first)
    {
      event.preventDefault();
      dialogTitle.focus();
      return;
    }
    if (!focusable.includes(document.activeElement)
      || (!event.shiftKey && document.activeElement === last)
      || (event.shiftKey && document.activeElement === first))
    {
      event.preventDefault();
      (event.shiftKey ? last : first).focus();
    }
  });
  dialogContent.addEventListener("submit", (event) =>
  {
    event.preventDefault();
    addressDialog.submit(event.target);
  });
  dialogContent.addEventListener("change", (event) =>
  {
    if (dialogKind === "methods" && event.target.name === "checkoutChoice")
    {
      updatePaymentChoice();
    }
  });
  dialogContent.addEventListener("error", (event) =>
  {
    if (event.target.tagName === "IMG")
    {
      event.target.hidden = true;
    }
  }, true);
  root.addEventListener("change", (event) =>
  {
    const target = event.target;
    if (submitting || uncertain || !context)
    {
      return;
    }
    if (target.dataset.quantity)
    {
      changeQuantity(target.dataset.quantity, target.value);
      return;
    }
    if (target.id === "checkout-consent")
    {
      consent = target.checked;
      approvedPurchaseFingerprint = consent ? JSON.stringify(context) : null;
      renderSummary();
      return;
    }
    if (target.name === "paymentMethod")
    {
      context.method = target.value;
      context.paymentProviderId = null;
      context.paymentProviderId = selectedProvider(context.methods.find((method) => method.id === target.value))?.id || null;
    }
    else if (target.name === "shippingService" && availableServices().some((service) => service.id === target.value))
    {
      context.serviceId = target.value;
    }
    else if (target.id === "checkout-destination-area")
    {
      context.destinationId = target.value || null;
      context.serviceId = "";
      context.services = [];
      quote = null;
    }
    else if (target.id === "checkout-date" || target.id === "checkout-slot")
    {
      const key = target.id === "checkout-date" ? "date" : "slot";
      if (key === "date" && context.date && context.date !== target.value)
      {
        context.scheduleRecovered = true;
      }
      context[key] = target.value;
      if (repository.live && key === "date")
      {
        context.slot = "";
      }
      if (repository.live)
      {
        context.serviceId = "";
        context.services = [];
        quote = null;
      }
    }
    else if (target.id === "gift-enabled")
    {
      context.gift.enabled = target.checked;
    }
    else if (target.id === "gift-anonymous")
    {
      context.gift.anonymous = target.checked;
    }
    else
    {
      return;
    }
    render();
    changed();
  });
  root.addEventListener("input", (event) =>
  {
    if (submitting || uncertain || !context)
    {
      return;
    }
    const target = event.target;
    if (target.dataset.quantity)
    {
      quantityDrafts.set(target.dataset.quantity, target.value);
      consent = false;
      renderSummary();
      return;
    }
    if (target.dataset.note)
    {
      const item = context.items.find((candidate) => candidate.lineId === target.dataset.note);
      item.note = target.value;
      document.getElementById("note-count-" + item.lineId).textContent = Array.from(target.value).length + "/200";
    }
    else if (["gift-message", "gift-from", "gift-to"].includes(target.id))
    {
      const key = { "gift-message": "message", "gift-from": "from", "gift-to": "to" }[target.id];
      context.gift[key] = target.value;
      document.getElementById("gift-count").textContent = Array.from(context.gift.message).length + "/200 karakter";
      const invalidMessage = context.gift.enabled && !context.gift.message.trim();
      document.getElementById("gift-message").setAttribute("aria-invalid", String(invalidMessage));
      document.getElementById("gift-error").textContent = invalidMessage ? "Isi pesan atau matikan opsi kartu ucapan." : "";
    }
    else
    {
      return;
    }
    consent = false;
    approvedPurchaseFingerprint = null;
    renderSummary();
  });
  root.addEventListener("keydown", (event) =>
  {
    if (event.key === "Enter" && event.target.dataset.quantity)
    {
      event.preventDefault();
      changeQuantity(event.target.dataset.quantity, event.target.value);
    }
  });
  root.addEventListener("error", (event) =>
  {
    if (event.target.tagName === "IMG")
    {
      event.target.hidden = true;
      event.target.parentElement.classList.add("checkout-image-failed");
    }
  }, true);
  window.addEventListener("offline", () =>
  {
    if (!order)
    {
      quote = null;
      consent = false;
      feedback("Koneksi terputus. Sambungkan kembali lalu perbarui rincian.", "warning", "requote");
      renderSummary();
    }
  });
  document.addEventListener("visibilitychange", () =>
  {
    if (document.hidden)
    {
      clearTimeout(paymentCheckTimer);
    }
    else if (order)
    {
      checkPaymentStatus(false, true);
    }
    else if (context && !submitting && !uncertain)
    {
      requestQuote(true);
    }
  });
  window.addEventListener("pagehide", () =>
  {
    clearTimeout(paymentCheckTimer);
    showPaymentRevalidation("Memeriksa status pesanan…");
  });
  window.addEventListener("pageshow", (event) =>
  {
    if (event.persisted)
    {
      checkPaymentStatus(false, true);
    }
  });
  window.addEventListener("online", () => checkPaymentStatus(false, true));
  document.addEventListener("rylva:before-search", (event) =>
  {
    if (submitting || uncertain)
    {
      event.preventDefault();
      feedback("Tunggu hingga proses pesanan selesai sebelum membuka pencarian.", "warning");
    }
    else if (!order && context && (draftSignature() !== originalDraft || addressDialog.dirty()))
    {
      event.preventDefault();
      confirm("Buka pencarian produk?", "Perubahan Checkout yang belum menjadi pesanan akan ditinggalkan.", () =>
      {
        bypassLeave = true;
        event.detail.proceed();
      });
    }
  });

  window.addEventListener("beforeunload", (event) =>
  {
    if (!bypassLeave && !order && context && (draftSignature() !== originalDraft || addressDialog.dirty()))
    {
      event.preventDefault();
      event.returnValue = "";
    }
  });
  load();
})();
