"use strict";

(() =>
{
  const root = document.getElementById("customer-view");
  const dialog = document.getElementById("customer-dialog");
  const form = document.getElementById("customer-dialog-form");
  const body = document.getElementById("customer-dialog-body");
  const feedback = document.getElementById("customer-feedback");
  const submit = document.getElementById("customer-dialog-submit");
  const cancel = document.getElementById("customer-dialog-cancel");
  const client = window.RylvaBackend?.channel("/staff/auth/config");
  let busy = false;
  let selected = null;
  let uncertain = false;

  function node(tag, text, className = "")
  {
    const element = document.createElement(tag);
    element.textContent = text;
    element.className = className;
    return element;
  }

  function button(label, callback)
  {
    const element = node("button", label, "queue-button");
    element.type = "button";
    element.addEventListener("click", callback);
    return element;
  }

  function field(labelText, name, type = "text")
  {
    const label = node("label", labelText, "customer-privacy-field");
    const input = document.createElement("input");
    input.id = "privacy-" + name;
    input.name = name;
    input.type = type;
    input.required = true;
    input.maxLength = type === "password" ? 128 : 500;
    if (name === "reason")
    {
      input.minLength = 10;
    }
    if (type === "password")
    {
      input.autocomplete = "current-password";
    }
    label.htmlFor = input.id;
    if (type === "checkbox")
    {
      label.prepend(input);
    }
    else
    {
      label.append(input);
    }
    return label;
  }

  function open(request)
  {
    selected = request;
    uncertain = false;
    document.getElementById("customer-dialog-title").textContent = "Anonimkan akun pelanggan";
    body.replaceChildren(
      node("p", `Akun ${request.name} akan dianonimkan. Data profil dan alamat dihapus identitasnya, identitas Google diputus, serta sesi dicabut. Tindakan ini tidak dapat dibatalkan.`),
      node("p", "Riwayat transaksi dan snapshot pesanan tetap disimpan sesuai kebijakan retensi. Server memeriksa ulang pesanan, refund, dan komplain sebelum menjalankan tindakan."),
      field("Alasan pemrosesan (10–500 karakter)", "reason"),
      field("Kata sandi SuperAdmin Anda", "currentPassword", "password")
    );
    const confirmation = field("Saya telah memeriksa permintaan dan memahami bahwa anonimisasi tidak dapat dibatalkan.", "confirmed", "checkbox");
    body.append(confirmation);
    submit.disabled = false;
    submit.textContent = "Anonimkan akun";
    dialog.showModal();
    document.getElementById("privacy-reason").focus();
  }

  async function load()
  {
    if (busy)
    {
      return;
    }
    busy = true;
    root.setAttribute("aria-busy", "true");
    const toolbar = node("div", "", "customer-deletion-toolbar");
    const status = node("p", "Memuat permintaan penghapusan…");
    status.setAttribute("role", "status");
    const reload = button("Muat ulang permintaan", load);
    reload.disabled = true;
    toolbar.append(status, reload);
    root.replaceChildren(toolbar);
    try
    {
      if (!client)
      {
        throw new Error("Layanan akun belum dimuat. Muat ulang halaman.");
      }
      await client.loadConfiguration({ force: true });
      const result = await client.request("/api/staff/customer-deletions");
      if (!result.available)
      {
        status.textContent = "Layanan penghapusan akun menunggu pembaruan database.";
      }
      else if (!result.requests.length)
      {
        status.textContent = "Belum ada permintaan penghapusan akun yang menunggu.";
      }
      else
      {
        status.textContent = `${result.requests.length} permintaan penghapusan akun menunggu.`;
      }
      for (const request of result.requests)
      {
        const section = node("section", "", "product-panel");
        const date = new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeZone: "Asia/Jakarta" }).format(new Date(request.requestedAt));
        section.append(node("h2", request.name), node("p", `Diajukan ${date}.`),
          node("p", request.hasActiveTransactions ? "Menunggu penyelesaian pesanan, refund, atau komplain." : "Siap diperiksa oleh SuperAdmin."));
        const action = button("Tinjau anonimisasi", () => open(request));
        action.disabled = request.hasActiveTransactions;
        section.append(action);
        root.append(section);
      }
    }
    catch (error)
    {
      status.textContent = error.message;
      if (error.status === 401 || error.status === 403)
      {
        const link = node("a", "Masuk sebagai SuperAdmin", "queue-text-button");
        link.href = "../auth/staff-login.html";
        root.append(link);
      }
    }
    finally
    {
      busy = false;
      root.removeAttribute("aria-busy");
      reload.disabled = false;
    }
  }

  form.addEventListener("submit", async (event) =>
  {
    event.preventDefault();
    if (busy || uncertain || !selected)
    {
      return;
    }
    if (!form.reportValidity() || form.elements.reason.value.trim().length < 10)
    {
      return;
    }
    busy = true;
    submit.disabled = true;
    cancel.disabled = true;
    try
    {
      await client.request("/api/staff/customer-deletions/anonymize",
      {
        accountId: selected.id,
        reason: form.elements.reason.value.trim(),
        currentPassword: form.elements.currentPassword.value,
        confirmed: form.elements.confirmed.checked
      });
      dialog.close();
      feedback.textContent = "Akun pelanggan telah dianonimkan dan sesi dicabut. Riwayat transaksi tetap disimpan sesuai kebijakan.";
      feedback.hidden = false;
    }
    catch (error)
    {
      let summary = document.getElementById("privacy-error");
      if (!summary)
      {
        summary = node("p", "");
        summary.id = "privacy-error";
        summary.setAttribute("role", "alert");
        summary.tabIndex = -1;
        body.prepend(summary);
      }
      summary.textContent = error.message;
      summary.focus();
      uncertain = !error.status || error.status >= 500 || error.status === 409;
      if (error.code === "CSRF_EXPIRED")
      {
        client.recover();
      }
      if (uncertain)
      {
        body.append(button("Tutup dan periksa status", () =>
        {
          dialog.close();
          load();
        }));
      }
    }
    finally
    {
      form.elements.currentPassword.value = "";
      busy = false;
      cancel.disabled = false;
      submit.disabled = uncertain;
      if (!dialog.open)
      {
        load();
      }
    }
  });
  cancel.addEventListener("click", () =>
  {
    if (!busy)
    {
      dialog.close();
    }
  });
  dialog.addEventListener("cancel", (event) =>
  {
    if (busy)
    {
      event.preventDefault();
    }
  });
  document.querySelector(".product-preview-controls").hidden = true;
  document.getElementById("preview-role").textContent = "Tinjauan SuperAdmin";
  document.getElementById("customer-title").textContent = "Penghapusan akun pelanggan";
  document.getElementById("customer-subtitle").textContent = "Tinjau permintaan pelanggan dan selesaikan transaksi sebelum anonimisasi.";
  document.querySelector(".queue-footer p:last-child").textContent = "Permintaan penghapusan akun ditinjau oleh SuperAdmin.";
  load();
})();
