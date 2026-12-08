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
  const submit = form.querySelector('[type="submit"]');
  const errorRegion = document.getElementById("order-fulfillment-error");
  const cancel = form.querySelector("[data-fulfillment-cancel]");
  let action;
  let order;
  let aftercare;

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
        field.querySelector("input, textarea").disabled = true;
      }
      setText("order-fulfillment-title", control.textContent.trim());
      setText("order-fulfillment-copy", order.id + (action === "handoff" ? " · " + order.courier : ""));
      setText("order-evidence-label", "Foto bukti (maksimal 5 MB)");
      if (action === "handoff")
      {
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
        showField("amount");
        showField("evidence");
      }
      if (aftercare && action !== "check-refund")
      {
        showField("reason");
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
  form.elements.bookWithBiteship?.addEventListener("change", (event) =>
  {
    for (const [field, visible] of [["tracking", !event.target.checked], ["biteshipOriginPhone", event.target.checked]])
    {
      const control = form.elements.namedItem(field);
      control.disabled = !visible;
      control.required = visible;
      control.closest("[data-fulfillment-field]").hidden = !visible;
    }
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
    submit.disabled = true;
    cancel.disabled = true;
    errorRegion.textContent = "";
    try
    {
      const values = new FormData(form);
      const payload = { order: order.id, action, version: order.version };
      for (const field of ["tracking", "recipient", "reason"])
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
        if (photo.size > 5 * 1024 * 1024)
        {
          throw new Error("Ukuran foto bukti maksimal 5 MB.");
        }
        payload.evidence = await encodePhoto(photo);
      }
      const updated = await client.request(aftercare ? "/api/staff/orders/aftercare" : "/api/staff/orders/action", payload);
      dialog.close();
      if (state.orderId === updated.id)
      {
        liveDetail = updated;
        renderDetail(updated);
        const result = document.getElementById("detail-action-result");
        result.hidden = false;
        result.textContent = action === "cod-paid" ? "Setoran COD dikonfirmasi."
          : action === "check-refund" ? "Status refund sudah diperiksa."
          : payload.bookWithBiteship ? "Booking Biteship Sandbox sudah tercatat." : "Status pesanan diperbarui.";
        result.focus();
      }
    }
    catch (error)
    {
      errorRegion.textContent = error.message;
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
    }
  });
})();
