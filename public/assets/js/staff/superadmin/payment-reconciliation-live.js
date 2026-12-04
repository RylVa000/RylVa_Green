"use strict";

(() =>
{
  if (!window.RylvaBackend || document.body.dataset.staffPage !== "reconciliation")
  {
    return;
  }
  const hub = window.staffHub;
  const { root, node, badge } = hub;
  const endpoint = "/api/superadmin/payment-reconciliation";
  const client = window.RylvaBackend.channel("/staff/auth/config");
  const currency = new Intl.NumberFormat("id-ID");
  const money = (amount) => amount === null ? "Belum terverifikasi" : "Rp " + currency.format(amount);
  const label = (status) => status.toLowerCase().replaceAll("_", " ").replace(/^\p{L}/u, (first) => first.toUpperCase());
  const reasons = {
    PH_01: "Pembayaran perlu diperiksa bersama ketersediaan stok.",
    PH_02: "Pembayaran terverifikasi setelah masa reservasi berakhir.",
    PH_03: "Nominal, mata uang, atau identitas pembayaran berbeda dari tagihan."
  };
  let query = "";
  let page = 1;
  let generation = 0;
  let cases = null;
  document.querySelector(".product-preview-controls").hidden = true;

  function button(title, action, primary = false)
  {
    const control = node("button", "queue-button" + (primary ? " queue-button--primary" : ""), title);
    control.type = "button";
    control.addEventListener("click", action);
    return control;
  }

  function feedback(message)
  {
    const status = node("p", "report-note", message);
    status.setAttribute("role", "status");
    return status;
  }

  function heading(description)
  {
    root.replaceChildren();
    hub.heading("Rekonsiliasi Pembayaran", description, []);
  }

  function list()
  {
    heading("Periksa pembayaran yang memerlukan verifikasi.");
    const area = node("section", "support-register");
    const tools = node("form", "report-tools");
    const search = node("input");
    search.id = "live-payment-search";
    search.type = "search";
    search.maxLength = 128;
    search.value = query;
    const submit = node("button", "queue-button", "Cari");
    submit.type = "submit";
    tools.append(hub.field("Nomor pesanan atau referensi", search.id, search), submit);
    tools.addEventListener("submit", (event) =>
    {
      event.preventDefault();
      query = search.value.trim();
      page = 1;
      loadPage();
    });
    area.append(tools);
    root.append(area);
    if (!cases)
    {
      area.append(feedback("Memuat pembayaran…"));
      return;
    }
    if (!cases.items.length)
    {
      area.append(feedback(query ? "Pembayaran yang cocok tidak ditemukan." : "Belum ada pembayaran yang perlu diperiksa."));
      return;
    }
    const table = node("table", "report-table review-table");
    const fields = ["Pesanan", "Status", "Tagihan", "Dana terverifikasi", "Tindakan"];
    const head = table.createTHead().insertRow();
    for (const field of fields)
    {
      const cell = node("th", "", field);
      cell.scope = "col";
      head.append(cell);
    }
    const body = table.createTBody();
    for (const item of cases.items)
    {
      const row = body.insertRow();
      const details = node("div");
      details.append(node("strong", "", item.orderNo), node("p", "support-meta", item.reference));
      const values = [details, badge(label(item.status), "warning"), money(item.expected), money(item.verified),
        button("Buka detail", () => loadDetail(item.id))];
      values.forEach((value, index) =>
      {
        const cell = row.insertCell();
        cell.dataset.label = fields[index];
        cell.append(value);
      });
    }
    const pagination = node("div", "report-tools");
    const back = button("Sebelumnya", () =>
    {
      page--;
      loadPage();
    });
    const next = button("Berikutnya", () =>
    {
      page++;
      loadPage();
    });
    back.disabled = cases.page === 1;
    next.disabled = cases.page >= cases.pages;
    pagination.append(back, node("p", "support-meta", cases.page + " dari " + cases.pages), next);
    area.append(table, pagination);
  }

  async function loadPage()
  {
    const version = ++generation;
    cases = null;
    list();
    const params = new URLSearchParams({ q: query, page: String(page) });
    try
    {
      const result = await client.request(endpoint + "?" + params);
      if (version === generation)
      {
        cases = result;
        page = result.page;
        list();
      }
    }
    catch (error)
    {
      if (version === generation)
      {
        showError(error, loadPage);
      }
    }
  }

  function showError(error, retry)
  {
    heading("Pembayaran belum dapat dimuat.");
    root.append(feedback(error.message), button("Muat ulang", retry));
  }

  function verification(item)
  {
    const form = node("form", "support-register");
    const reference = node("input");
    reference.id = "live-payment-reference";
    reference.value = item.reference;
    reference.maxLength = 128;
    reference.required = true;
    const reason = node("textarea");
    reason.id = "live-payment-reason";
    reason.minLength = 5;
    reason.maxLength = 500;
    reason.required = true;
    const submit = node("button", "queue-button queue-button--primary", "Verifikasi ke gateway");
    submit.type = "submit";
    const status = feedback("");
    status.hidden = true;
    form.append(hub.field("Referensi gateway", reference.id, reference), hub.field("Alasan pemeriksaan", reason.id, reason), submit, status);
    form.addEventListener("submit", async (event) =>
    {
      event.preventDefault();
      submit.disabled = true;
      status.hidden = false;
      status.textContent = "Memeriksa transaksi di gateway…";
      try
      {
        const result = await client.request(endpoint + "/verify", { id: item.id, reference: reference.value.trim(), reason: reason.value.trim() });
        status.textContent = "Gateway " + label(result.gatewayStatus) + " · " + money(result.amount)
          + " · Pembayaran " + label(result.paymentStatus) + " · Pesanan " + label(result.orderStatus);
        if (result.orderStatus === "SIAP_DIPROSES")
        {
          form.replaceChildren(status);
        }
      }
      catch (error)
      {
        status.textContent = error.message;
      }
      finally
      {
        submit.disabled = false;
      }
    });
    return form;
  }

  function fileData(file)
  {
    return new Promise((resolve, reject) =>
    {
      const reader = new FileReader();
      reader.onload = () => resolve(String(reader.result).split(",", 2)[1]);
      reader.onerror = () => reject(new Error("Foto bukti belum dapat dibaca."));
      reader.readAsDataURL(file);
    });
  }

  function manualEvidence(item, proposal)
  {
    const section = hub.panel("Bukti manual");
    const result = feedback("");
    result.hidden = true;
    const reason = node("textarea");
    reason.id = "manual-payment-reason";
    reason.required = true;
    reason.minLength = 5;
    reason.maxLength = 500;
    const form = node("form", "support-register");
    form.append(hub.field("Alasan", reason.id, reason));
    const submit = node("button", "queue-button queue-button--primary", proposal ? "Simpan keputusan" : "Ajukan bukti");
    submit.type = "submit";
    let body;
    if (proposal)
    {
      const url = endpoint + "/evidence?id=" + encodeURIComponent(proposal.id);
      const link = node("a", "queue-button", "Buka foto bukti");
      link.href = window.RylvaQueryRouting?.physicalUrl(url) || url;
      link.target = "_blank";
      link.rel = "noopener noreferrer";
      section.append(feedback(proposal.reason), link);
      if (!proposal.canDecide)
      {
        section.append(feedback("Pengajuan menunggu keputusan SuperAdmin lain."));
        return section;
      }
      const password = node("input");
      password.id = "manual-payment-password";
      password.type = "password";
      password.autocomplete = "current-password";
      password.required = true;
      const decision = node("select");
      decision.id = "manual-payment-decision";
      decision.append(new Option("Tolak", "reject"), new Option("Setujui setelah memeriksa bukti", "approve"));
      form.prepend(hub.field("Keputusan", decision.id, decision));
      form.append(hub.field("Kata sandi SuperAdmin", password.id, password));
      body = async () => ({ id: proposal.id, approve: decision.value === "approve",
        reason: reason.value.trim(), currentPassword: password.value });
    }
    else
    {
      const file = node("input");
      file.id = "manual-payment-proof";
      file.type = "file";
      file.accept = "image/jpeg,image/png,image/webp";
      file.required = true;
      const amount = node("input");
      amount.id = "manual-payment-amount";
      amount.type = "number";
      amount.required = true;
      amount.min = "1";
      section.append(feedback("Gunakan bukti dasbor resmi jika API gateway tidak dapat dijangkau."));
      form.prepend(hub.field("Nominal pada bukti (Rp)", amount.id, amount), hub.field("Foto bukti (maksimal 5 MB)", file.id, file));
      body = async () =>
      {
        const image = file.files[0];
        if (!image || image.size > 5 * 1024 * 1024)
        {
          throw new Error("Pilih foto bukti hingga 5 MB.");
        }
        return { id: item.id, reference: item.reference, reason: reason.value.trim(),
          amount: Number(amount.value), evidence: await fileData(image) };
      };
    }
    form.append(submit, result);
    form.addEventListener("submit", async (event) =>
    {
      event.preventDefault();
      submit.disabled = true;
      result.hidden = false;
      result.textContent = "Menyimpan bukti dan keputusan…";
      try
      {
        const action = proposal ? "/decide" : "/propose";
        const response = await client.request(endpoint + action, await body());
        if (response.status === "DISETUJUI_DAN_DIEKSEKUSI")
        {
          form.replaceChildren(feedback("Pembayaran terverifikasi dan pesanan siap diproses."));
        }
        else
        {
          await loadDetail(item.id);
        }
      }
      catch (error)
      {
        result.textContent = error.message;
      }
      finally
      {
        submit.disabled = false;
      }
    });
    section.append(form);
    return section;
  }

  async function loadDetail(id)
  {
    const version = ++generation;
    heading("Memuat pemeriksaan pembayaran…");
    try
    {
      const { item, gatewayAvailable, manualProposal } = await client.request(endpoint + "?id=" + encodeURIComponent(id));
      if (version !== generation)
      {
        return;
      }
      heading(item.orderNo);
      root.append(button("Kembali ke daftar", loadPage));
      const summary = hub.panel("Rincian pemeriksaan");
      summary.append(feedback(reasons[item.case] || "Batas pembayaran telah berlalu. Cocokkan status dengan gateway."));
      summary.append(hub.definition([
        ["Referensi", item.reference], ["Metode", item.method], ["Tagihan", money(item.expected)],
        ["Dana terverifikasi", money(item.verified)], ["Status pembayaran", label(item.status)]
      ]));
      root.append(summary);
      root.append(gatewayAvailable ? verification(item) : feedback("Gateway transaksi belum terhubung."));
      if (item.provider === "MIDTRANS_SANDBOX")
      {
        root.append(manualEvidence(item, manualProposal));
      }
      const activity = hub.panel("Riwayat pemeriksaan");
      const rows = [...item.checks.map((check) => check.waktu_kejadian + " UTC · " + check.hasil + " · " + check.alasan),
        ...item.activity.map((event) => event.waktu_selesai_diproses + " UTC · " + event.jenis_peristiwa + " · " + event.hasil_pemrosesan)];
      if (rows.length)
      {
        const history = node("ul");
        rows.forEach((entry) => history.append(node("li", "", entry)));
        activity.append(history);
      }
      else
      {
        activity.append(feedback("Belum ada pemeriksaan yang tercatat."));
      }
      root.append(activity);
    }
    catch (error)
    {
      if (version === generation)
      {
        showError(error, loadPage);
      }
    }
  }

  loadPage();
})();
