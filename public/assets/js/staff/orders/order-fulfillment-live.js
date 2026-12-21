"use strict";

(() =>
{
  if (!window.RylvaBackend)
  {
    return;
  }
  const client = window.RylvaBackend.channel("/staff/auth/config");
  const dialog = document.getElementById("order-fulfillment-dialog");
  const form = dialog.querySelector("form");
  form.noValidate = true;
  const submit = form.querySelector('[type="submit"]');
  const errorRegion = document.getElementById("order-fulfillment-error");
  const cancel = form.querySelector("[data-fulfillment-cancel]");
  let action;
  let order;
  let aftercare;
  const trackingDialog = document.getElementById("staff-tracking-dialog");
  const aftercareDialog = document.getElementById("staff-aftercare-dialog");
  const { carrierLocationLabel, carrierTimestamp } = window.RylvaCarrierTimeline;
  let trackingView;

  function renderTracking(view)
  {
    if (!trackingDialog.open || view !== trackingView || state.orderId !== view.order.id)
    {
      return;
    }
    const data = view.data;
    const events = (data?.history || []).filter((entry) => entry && typeof entry === "object")
      .sort((first, second) => (carrierTimestamp(second.date) || 0) - (carrierTimestamp(first.date) || 0));
    const waybill = data?.waybill || view.order.tracking || "";
    setText("staff-tracking-courier", data?.courierName || view.order.courier);
    setText("staff-tracking-waybill", waybill || "Resi belum tersedia");
    document.getElementById("copy-staff-waybill").hidden = !waybill;
    document.getElementById("retry-order-tracking").hidden = !view.error;
    const status = document.getElementById("staff-tracking-status");
    const labels = { DELIVERED: "Paket telah diterima", RETURNED: "Paket dikembalikan",
      ON_PROCESS: "Dalam pengiriman", IN_TRANSIT: "Dalam pengiriman", ON_DELIVERY: "Sedang diantar" };
    const carrierStatus = data?.carrierStatus || "";
    const verified = !["older_waybill", "unconfirmed"].includes(data?.deliveryState);
    status.textContent = verified && carrierStatus ? data.statusLabel || labels[carrierStatus] || carrierStatus.replace(/_/g, " ") : "";
    status.hidden = !status.textContent;
    status.className = "queue-badge " + (carrierStatus === "DELIVERED" ? "queue-badge--success" : "queue-badge--info");
    const updatedAt = carrierTimestamp(data?.updatedAt || events[0]?.date || data?.lastTrackedAt);
    setText("staff-tracking-updated", Number.isFinite(updatedAt)
      ? "Pembaruan " + formatDate(updatedAt) + ", " + formatTime(updatedAt) + " WIB" : "");
    let message = view.pending ? "Memuat riwayat kurir…" : view.error || data?.message || "";
    if (data?.deliveryState === "older_waybill")
    {
      message = "Riwayat resi ini tercatat sebelum paket diserahkan. Periksa nomor resi pesanan.";
    }
    else if (data?.deliveryState === "unconfirmed")
    {
      message = "Waktu kedatangan belum dapat dicocokkan. Periksa bukti sebelum mencatat paket terkirim secara manual.";
    }
    else if (data?.deliveryState === "recorded")
    {
      message = "Kedatangan terverifikasi. Status pesanan diperbarui menjadi Terkirim.";
    }
    setText("staff-tracking-message", message || (events.length ? "" : "Riwayat pengiriman belum tersedia."));
    const list = document.getElementById("staff-tracking-events");
    list.setAttribute("aria-busy", String(view.pending));
    list.replaceChildren(...events.map((entry, index) =>
    {
      const item = document.createElement("li");
      if (index === 0)
      {
        item.setAttribute("aria-current", "step");
      }
      const heading = document.createElement("strong");
      heading.textContent = carrierLocationLabel(entry.description || "Pembaruan kurir");
      const time = document.createElement("time");
      const timestamp = carrierTimestamp(entry.date);
      time.textContent = Number.isFinite(timestamp) ? formatDate(timestamp) + ", " + formatTime(timestamp) + " WIB" : "Waktu belum tersedia";
      item.append(heading, time);
      if (entry.location)
      {
        const location = document.createElement("p");
        location.textContent = carrierLocationLabel(entry.location);
        item.append(location);
      }
      return item;
    }));
  }

  function track(selected, retry = false)
  {
    if (!selected?.trackingAvailable)
    {
      return;
    }
    const key = selected.id + ":" + (selected.tracking || "");
    if (trackingView?.key === key && (trackingView.pending || (!retry && Date.now() - trackingView.startedAt < 60000)))
    {
      renderTracking(trackingView);
      return;
    }
    const view = { key, order: selected, startedAt: Date.now(), pending: true };
    trackingView = view;
    renderTracking(view);
    client.request("/api/staff/orders/action", { action: "track", order: selected.id })
      .then((result) =>
      {
        view.data = result.tracking;
        if (result.order && liveDetail === selected && state.orderId === selected.id)
        {
          liveDetail = result.order;
          renderDetail(liveDetail);
        }
      })
      .catch((error) =>
      {
        view.error = error.message || "Riwayat kurir belum dapat diperiksa.";
      })
      .finally(() =>
      {
        view.pending = false;
        renderTracking(view);
      });
  }

  document.addEventListener("orders:detail-rendered", () =>
  {
    if (liveDetail?.status === "shipping")
    {
      track(liveDetail);
    }
  });
  document.getElementById("open-order-tracking").addEventListener("click", () =>
  {
    setText("staff-tracking-copy-result", "");
    trackingDialog.showModal();
    track(liveDetail);
  });
  document.getElementById("retry-order-tracking").addEventListener("click", () => track(liveDetail, true));
  document.getElementById("copy-staff-waybill").addEventListener("click", async () =>
  {
    const reference = document.getElementById("staff-tracking-waybill").textContent;
    try
    {
      await navigator.clipboard.writeText(reference);
      setText("staff-tracking-copy-result", "Nomor resi disalin.");
    }
    catch
    {
      setText("staff-tracking-copy-result", "Pilih dan salin nomor resi secara manual.");
    }
  });
  document.getElementById("open-order-aftercare").addEventListener("click", () =>
  {
    document.getElementById("staff-aftercare-result").hidden = true;
    aftercareDialog.showModal();
  });

  function showField(name, required = true)
  {
    const field = form.querySelector('[data-fulfillment-field="' + name + '"]');
    field.hidden = false;
    const control = form.elements.namedItem(name);
    control.disabled = false;
    control.required = required;
  }

  function encodePhoto(file)
  {
    return new Promise((resolve, reject) =>
    {
      const reader = new FileReader();
      reader.onload = () => resolve(reader.result.split(",")[1]);
      reader.onerror = () => reject(new Error("Foto bukti belum dapat dibaca. Pilih kembali fotonya."));
      reader.readAsDataURL(file);
    });
  }

  function validateFulfillment()
  {
    const messages = [];
    for (const control of form.elements)
    {
      control.removeAttribute("aria-invalid");
      if (!control.willValidate)
      {
        continue;
      }

      let message = "";
      if (control.name === "biteshipOriginPhone" && !/^08[0-9]{7,12}$/.test(control.value.trim().replace(/^\+?62/, "0")))
      {
        message = "Masukkan nomor HP gudang yang valid, misalnya 081234567890.";
      }
      else if (control.name === "evidence" && control.validity.valueMissing)
      {
        message = "Unggah foto bukti (JPG, PNG, atau WebP, maksimal 5 MB).";
      }
      else if (control.name === "evidence" && control.files[0]?.size > 5 * 1024 * 1024)
      {
        message = "Ukuran foto bukti maksimal 5 MB.";
      }
      else if (!control.validity.valid)
      {
        const label = control.closest("label")?.textContent.trim().split("\n")[0] || "Isian";
        message = `${label}: ${control.validity.valueMissing ? "wajib diisi." : control.validationMessage}`;
      }
      if (message)
      {
        control.setAttribute("aria-invalid", "true");
        messages.push(message);
      }
    }
    errorRegion.textContent = messages.join("\n");
    if (messages.length)
    {
      errorRegion.focus();
    }
    return messages.length === 0;
  }

  const fulfillmentActions = [
    ["prepare-button", "prepare"], ["handoff-order", "handoff"], ["deliver-order", "delivered"], ["confirm-cod", "cod-paid"]
  ].map(([id, name]) => [document.getElementById(id), name, false]);
  const aftercareActions = [...document.querySelectorAll("[data-aftercare-action]")]
    .map((control) => [control, control.dataset.aftercareAction, true]);
  for (const [control, name, isAftercare] of [...fulfillmentActions, ...aftercareActions])
  {
    control.addEventListener("click", () =>
    {
      if (!liveDetail?.workflowAvailable || dialog.open)
      {
        return;
      }
      order = liveDetail;
      action = name;
      aftercare = isAftercare;
      form.reset();
      errorRegion.textContent = "";
      for (const field of form.querySelectorAll("[data-fulfillment-field]"))
      {
        field.hidden = true;
        const control = field.querySelector("input, textarea, select");
        control.disabled = true;
        control.removeAttribute("aria-invalid");
      }
      setText("order-fulfillment-title", control.textContent.trim());
      setText("order-fulfillment-copy", order.id + (action === "handoff" ? " · " + order.courier : ""));
      setText("order-evidence-label", "Foto bukti (maksimal 5 MB)");
      if (action === "handoff")
      {
        if (order.perishable && order.deliveryDay && order.slotLabel)
        {
          setText("order-fulfillment-copy", `${order.id} · ${order.courier}\nJadwal penjemputan ${formatDate(`${order.deliveryDay}T12:00:00+07:00`)} · ${order.slotLabel}`);
        }
        showField("tracking");
        if (order.biteshipBookingAvailable && form.elements.bookWithBiteship)
        {
          showField("bookWithBiteship", false);
        }
        showField("evidence", order.perishable);
      }
      if (action === "delivered")
      {
        showField("recipient");
        showField("evidence");
      }
      if (action === "cod-paid")
      {
        setText("order-fulfillment-copy", order.id + " · Total " + rupiah(order.total));
        setText("order-evidence-label", "Foto bukti setor (maksimal 5 MB)");
        setText("order-amount-label", "Nominal setoran (Rp)");
        showField("amount");
        showField("evidence");
      }
      if (action === "complaint-review")
      {
        setText("order-fulfillment-copy", "Pelanggan akan melihat status Dalam Tinjauan sampai toko mencatat keputusan.");
      }
      if (aftercare && !["check-refund", "complaint-review"].includes(action))
      {
        showField("reason");
      }
      if (action === "complaint-decision")
      {
        setText("order-fulfillment-copy", "Pilih keputusan dan tulis alasan yang dapat dipahami pelanggan.");
        showField("resolution");
        showField("responsibility");
        const resolution = form.elements.namedItem("resolution");
        for (const option of resolution.options)
        {
          option.disabled = !order.canRefundComplaint && ["full", "partial"].includes(option.value);
        }
        const item = form.elements.namedItem("item");
        item.replaceChildren(new Option("Pilih item", ""), ...order.items.map((entry) =>
          new Option(entry.name + " · " + entry.variant + " · " + rupiah(entry.lineTotal), entry.itemId)));
        setText("order-amount-label", "Nominal refund (Rp)");
      }
      if (action === "complaint-replacement")
      {
        setText("order-fulfillment-copy", "Catat penyelesaian pengganti untuk menutup tiket. Pesanan akan selesai melalui cron.");
      }
      if (action === "approve-cancel")
      {
        showField("unpacked");
      }
      if (action === "return-received")
      {
        setText("order-evidence-label", "Foto kondisi paket kembali (maksimal 5 MB)");
        showField("evidence");
      }
      dialog.showModal();
    });
  }

  cancel.addEventListener("click", () => dialog.close());
  form.elements.namedItem("resolution")?.addEventListener("change", (event) =>
  {
    const partial = event.target.value === "partial";
    for (const name of ["amount", "item"])
    {
      const control = form.elements.namedItem(name);
      control.disabled = !partial;
      control.required = partial;
      control.closest("[data-fulfillment-field]").hidden = !partial;
    }
  });
  form.elements.bookWithBiteship?.addEventListener("change", (event) =>
  {
    for (const [field, visible] of [["tracking", !event.target.checked], ["biteshipOriginPhone", event.target.checked]])
    {
      const control = form.elements.namedItem(field);
      control.disabled = !visible;
      control.required = visible;
      control.closest("[data-fulfillment-field]").hidden = !visible;
      control.removeAttribute("aria-invalid");
    }
    errorRegion.textContent = "";
  });
  form.addEventListener("input", (event) =>
  {
    event.target.removeAttribute("aria-invalid");
  });
  dialog.addEventListener("cancel", (event) =>
  {
    if (submit.disabled)
    {
      event.preventDefault();
    }
  });
  form.addEventListener("submit", async (event) =>
  {
    event.preventDefault();
    if (submit.disabled)
    {
      return;
    }
    if (!validateFulfillment())
    {
      return;
    }
    submit.disabled = true;
    cancel.disabled = true;
    const originalLabel = submit.textContent;
    submit.textContent = "Memproses…";
    form.setAttribute("aria-busy", "true");
    try
    {
      const values = new FormData(form);
      const payload = { order: order.id, action, version: order.version };
      for (const field of ["tracking", "recipient", "reason", "resolution", "responsibility", "item"])
      {
        if (values.has(field))
        {
          payload[field] = values.get(field);
        }
      }
      if (values.has("amount"))
      {
        payload.amount = Number(values.get("amount"));
      }
      if (values.has("unpacked"))
      {
        payload.unpacked = true;
      }
      if (values.has("bookWithBiteship"))
      {
        payload.bookWithBiteship = true;
        payload.biteshipOriginPhone = values.get("biteshipOriginPhone");
      }
      const photo = values.get("evidence");
      if (photo?.size)
      {
        payload.evidence = await encodePhoto(photo);
      }
      const updated = await client.request(aftercare ? "/api/staff/orders/aftercare" : "/api/staff/orders/action", payload);
      dialog.close();
      if (state.orderId === updated.id)
      {
        liveDetail = updated;
        renderDetail(updated);
        const result = document.getElementById(aftercareDialog.open ? "staff-aftercare-result" : "detail-action-result");
        result.hidden = false;
        result.textContent = action === "complaint-review" ? "Komplain masuk Dalam Tinjauan."
          : action === "complaint-decision" ? "Keputusan tersimpan dan dapat dilihat pelanggan."
          : action === "complaint-replacement" ? "Tiket ditutup. Pesanan menunggu penyelesaian otomatis."
          : action === "cod-paid" ? "Setoran COD dikonfirmasi."
          : action === "check-refund" ? "Status refund sudah diperiksa."
          : payload.bookWithBiteship ? "Booking Biteship Sandbox sudah tercatat." : "Status pesanan diperbarui.";
        result.focus();
      }
    }
    catch (error)
    {
      errorRegion.textContent = error.message || "Perubahan belum dapat dikonfirmasi. Periksa kembali status pesanan.";
      errorRegion.focus();
      if (error.status === 409)
      {
        refreshOrders();
      }
    }
    finally
    {
      submit.disabled = false;
      cancel.disabled = false;
      submit.textContent = originalLabel;
      form.removeAttribute("aria-busy");
    }
  });
})();
