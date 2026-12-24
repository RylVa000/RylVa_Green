"use strict";

(() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true")
  {
    return;
  }

  const client = window.RylvaBackend?.channel("/staff/auth/config");
  const API_BASE = "/api/superadmin/financial-report";
  const periodSelect = document.getElementById("period-select");
  const customRangeBar = document.getElementById("finance-custom-range");
  const customStart = document.getElementById("finance-start-date");
  const customEnd = document.getElementById("finance-end-date");
  const customApply = document.getElementById("finance-apply-range");
  const exportBtn = document.getElementById("finance-export-btn");
  const exportPdfBtn = document.getElementById("finance-export-pdf-btn");
  const exportDialog = document.getElementById("finance-export-dialog");
  const exportDialogClose = document.getElementById("finance-export-close");
  const exportForm = document.getElementById("finance-export-form");
  const exportFormat = document.getElementById("finance-export-format");
  const exportTitle = document.getElementById("finance-export-title");
  const exportError = document.getElementById("finance-export-error");
  const exportSubmit = document.getElementById("finance-export-submit");
  const exportCancel = document.getElementById("finance-export-cancel");
  const section = document.getElementById("finance-report-content");
  const note = document.getElementById("finance-data-note");
  const reconLink = document.getElementById("recon-open-link");
  const channelList = document.getElementById("channel-breakdown");
  const extraNotes = document.getElementById("finance-extra-notes");

  const PERIOD_OPTIONS = [
    ["current", "28 hari terakhir"],
    ["previous", "28 hari sebelumnya"],
    ["month", "Bulan ini (WIB)"],
    ["prev_month", "Bulan lalu (WIB)"],
    ["custom", "Rentang kustom"]
  ];

  const REASON_NAMES = {
    BATAL_SIAP_DIPROSES: "Pembatalan sebelum disiapkan",
    BATAL_DISETUJUI: "Pembatalan disetujui",
    BATAL_TOKO: "Pembatalan oleh toko",
    PH_PENUH: "Penanganan pesanan penuh",
    PH_SEBAGIAN: "Penanganan pesanan sebagian",
    PH_TIMEOUT: "Batas waktu penanganan",
    PEMBAYARAN_GANDA: "Pembayaran ganda",
    KELEBIHAN_BAYAR: "Kelebihan bayar",
    HILANG_RUSAK: "Hilang atau rusak",
    KOMPLAIN: "Komplain",
    RETUR_LAYAK: "Retur",
    PEMBAYARAN_TERLAMBAT: "Pembayaran terlambat"
  };

  const rupiah = (value) => "Rp " + new Intl.NumberFormat("id-ID").format(Number(value || 0));
  const decimal = (value) => new Intl.NumberFormat("id-ID", { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(Number(value || 0));
  const displayDate = new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short", timeZone: "UTC" });
  const dateLabel = (iso) => displayDate.format(new Date(iso + "T00:00:00Z"));
  const rangeLabel = (start, end) => start === end ? dateLabel(start) : `${dateLabel(start)}–${dateLabel(end)}`;

  let requestSeq = 0;
  let lastReport = null;

  function setText(id, value)
  {
    const element = document.getElementById(id);
    if (element)
    {
      element.textContent = String(value);
    }
  }

  function physicalHref(relativePath)
  {
    const resolved = new URL(relativePath, location.href);
    const logical = resolved.pathname + resolved.search + resolved.hash;
    return window.RylvaQueryRouting?.physicalUrl ? window.RylvaQueryRouting.physicalUrl(logical) : resolved.href;
  }

  function readInitialPeriod()
  {
    const params = new URLSearchParams(location.search);
    const raw = params.get("period");
    if (raw === "sep" || raw === "previous")
    {
      return "previous";
    }
    if (PERIOD_OPTIONS.some(([id]) => id === raw))
    {
      return raw;
    }
    return "current";
  }

  function syncUrl()
  {
    const url = new URL(location.href);
    if (periodSelect.value === "current")
    {
      url.searchParams.delete("period");
      url.searchParams.delete("start");
      url.searchParams.delete("end");
    }
    else
    {
      url.searchParams.set("period", periodSelect.value);
      if (periodSelect.value === "custom")
      {
        if (customStart.value)
        {
          url.searchParams.set("start", customStart.value);
        }
        if (customEnd.value)
        {
          url.searchParams.set("end", customEnd.value);
        }
      }
      else
      {
        url.searchParams.delete("start");
        url.searchParams.delete("end");
      }
    }
    history.replaceState(null, "", url.href);
  }

  function renderChart(weeks, currentLabel, previousLabel, grossTotal)
  {
    const count = Math.max(1, weeks.length);
    const maxVal = Math.max(...weeks.map((week) => Math.max(week.paid, week.previous)), 0);
    const scale = maxVal > 0 ? Math.max(3000, Math.ceil(maxVal / 3000) * 3000) : 3000;

    const grid = [0, scale / 3, (scale * 2) / 3, scale].map((value) =>
    {
      const y = 209 - (value / scale) * 174;
      const tick = value >= 1000000 ? `${decimal(value / 1000000)} jt` : `${Math.round(value / 1000)} rb`;
      return `
        <line x1="54" y1="${y}" x2="710" y2="${y}" stroke="#E5EBE4" stroke-width="1"/>
        <text x="45" y="${y + 4}" text-anchor="end" fill="#5B6B5D" font-size="11">${tick}</text>
      `;
    }).join("");

    const plotLeft = 72;
    const plotWidth = 620;
    const step = plotWidth / count;
    const barWidth = Math.min(30, Math.max(18, Math.floor(step * 0.24)));
    const barGap = 6;

    const bars = weeks.map((week, index) =>
    {
      const centerX = plotLeft + step * index + step / 2;
      const x = centerX - barWidth - barGap / 2;
      const py = 209 - (week.previous / scale) * 174;
      const cy = 209 - (week.paid / scale) * 174;
      const label = rangeLabel(week.start, week.end);
      return `
        <rect x="${x}" y="${py}" width="${barWidth}" height="${209 - py}" rx="4" fill="#CBD5CD">
          <title>${label} (${previousLabel}): ${rupiah(week.previous)}</title>
        </rect>
        <rect x="${x + barWidth + barGap}" y="${cy}" width="${barWidth}" height="${209 - cy}" rx="4" fill="#6B9071">
          <title>${label} (${currentLabel}): ${rupiah(week.paid)}</title>
        </rect>
        <text x="${centerX}" y="238" text-anchor="middle" fill="#5B6B5D" font-size="11">${label}</text>
      `;
    }).join("");

    document.getElementById("revenue-chart").innerHTML = `
      <svg viewBox="0 0 720 252" xmlns="http://www.w3.org/2000/svg" role="img" aria-labelledby="finance-chart-title finance-chart-desc" class="block h-auto w-full min-w-[560px] sm:min-w-0">
        <title id="finance-chart-title">Pembayaran tercatat per periode</title>
        <desc id="finance-chart-desc">Perbandingan ${currentLabel} dan ${previousLabel}. Total periode aktif ${rupiah(grossTotal)}.</desc>
        <g font-family="Poppins, sans-serif">
          ${grid}
          ${bars}
        </g>
      </svg>
    `;
  }

  function renderDonut(online, codPaid, gross)
  {
    const share = gross > 0 ? (online / gross) * 100 : 0;
    const circumference = 2 * Math.PI * 58;
    const arc = circumference * (share / 100);
    document.getElementById("mix-donut").innerHTML = `
      <svg viewBox="0 0 160 160" xmlns="http://www.w3.org/2000/svg" role="img" aria-labelledby="mix-chart-title mix-chart-desc" class="h-full w-full">
        <title id="mix-chart-title">Komposisi pembayaran tercatat</title>
        <desc id="mix-chart-desc">Online ${decimal(share)} persen (${rupiah(online)}); COD lunas ${decimal(gross > 0 ? 100 - share : 0)} persen (${rupiah(codPaid)}).</desc>
        <circle cx="80" cy="80" r="58" fill="none" stroke="${gross > 0 ? "#AFC5B2" : "#E5EBE4"}" stroke-width="18"/>
        <circle cx="80" cy="80" r="58" fill="none" stroke="#375534" stroke-width="18" stroke-dasharray="${arc} ${circumference}" transform="rotate(-90 80 80)"/>
        <text x="80" y="76" text-anchor="middle" font-family="Poppins, sans-serif" font-size="23" font-weight="600" fill="#0F2A1D">${decimal(share)}%</text>
        <text x="80" y="96" text-anchor="middle" font-family="Poppins, sans-serif" font-size="11" fill="#5B6B5D">Online</text>
      </svg>
    `;
  }

  function renderReport(data)
  {
    lastReport = data;
    const weeks = data.weeks || [];
    const totals = data.totals || {};
    const gross = Number(totals.paid ?? 0);
    const prior = Number(totals.previousPaid ?? 0);
    const refunds = Number(totals.refund ?? 0);
    const afterRefund = Number(totals.afterRefund ?? (gross - refunds));
    const online = Number(totals.online ?? 0);
    const codPaid = Number(totals.codPaid ?? 0);
    const review = data.review || { count: 0, difference: 0 };

    const currentLabel = rangeLabel(data.start, data.end);
    const previousLabel = rangeLabel(data.previousStart, data.previousEnd);
    const delta = prior > 0 ? ((gross - prior) / prior) * 100 : 0;
    const isPositive = gross >= prior;
    const percent = (amount, total) => total > 0 ? `${decimal((amount * 100) / total)}%` : "0,0%";

    const reconHeadline = review.count > 0
      ? `${review.count} kasus rekonsiliasi (${rupiah(review.difference)}) memerlukan pemeriksaan.`
      : "Tidak ada kasus rekonsiliasi terbuka saat ini.";
    const trendHeadline = prior > 0
      ? `Pembayaran tercatat ${isPositive ? "naik" : "turun"} ${rupiah(Math.abs(gross - prior))} dibanding periode sebelumnya; `
      : `Pembayaran tercatat ${rupiah(gross)} pada periode ${currentLabel} (WIB); `;
    setText("headline-finding", trendHeadline + reconHeadline);
    setText("revenue-subtitle", `${currentLabel} dibanding ${previousLabel} · WIB`);
    setText("legend-current", currentLabel);
    setText("legend-previous", previousLabel);

    setText("gross-total", rupiah(gross));
    setText("gross-change", prior > 0 ? `${decimal(Math.abs(delta))}%` : "—");
    setText("gross-label", `vs ${previousLabel}`);
    const badgeElement = document.getElementById("gross-badge");
    const iconElement = document.getElementById("gross-dir-icon");
    if (isPositive)
    {
      badgeElement.className = "inline-flex items-center gap-0.5 rounded-md bg-soft-green px-1.5 py-0.5 text-[12px] font-semibold text-primary";
      iconElement.innerHTML = '<path d="M12 19V5M5 12l7-7 7 7"/>';
    }
    else
    {
      badgeElement.className = "inline-flex items-center gap-0.5 rounded-md bg-[#F9E8DF] px-1.5 py-0.5 text-[12px] font-semibold text-[#7B351F]";
      iconElement.innerHTML = '<path d="M12 5v14m7-7l-7 7-7-7"/>';
    }

    setText("after-refund-total", rupiah(afterRefund));
    setText("refund-total", rupiah(refunds));
    setText("refund-share", percent(refunds, gross));

    setText("unmatched-total", rupiah(review.difference || 0));
    setText("recon-case", review.count > 0
      ? `${review.count} kasus terbuka${review.firstCaseCode ? " · " + review.firstCaseCode : ""}`
      : "Tidak ada kasus terbuka");
    if (reconLink)
    {
      const reconTarget = review.firstCaseId
        ? `../superadmin/payment-reconciliation.html?item=${encodeURIComponent(review.firstCaseId)}`
        : "../superadmin/payment-reconciliation.html";
      reconLink.href = physicalHref(reconTarget);
    }

    setText("matched-label", "Dana terverifikasi");
    setText("matched-total", rupiah(gross));
    setText("matched-rate", review.count > 0 ? `${review.count} kasus rekonsiliasi terbuka` : "Seluruh antrean rekonsiliasi bersih");

    setText("online-total", rupiah(online));
    setText("cod-total", rupiah(codPaid));
    setText("online-share", percent(online, gross));
    setText("cod-share", percent(codPaid, gross));
    setText("mix-period", `${currentLabel} · WIB`);
    renderDonut(online, codPaid, gross);

    if (channelList)
    {
      const channels = (data.channels || []).filter((entry) => entry.amount > 0);
      channelList.replaceChildren();
      if (channels.length > 0)
      {
        channels.forEach((entry) =>
        {
          const pill = document.createElement("span");
          pill.className = "inline-flex items-center gap-1.5 rounded-lg border border-[#E5EBE4] bg-[#F8FAF7] px-2.5 py-1 text-[11px] font-medium text-primary-dark";
          pill.textContent = `${entry.label}: ${rupiah(entry.amount)} (${entry.count})`;
          channelList.append(pill);
        });
        channelList.hidden = false;
      }
      else
      {
        channelList.hidden = true;
      }
    }

    setText(
      "pending-cod",
      `COD menunggu ${rupiah(data.codPending || 0)} (${data.codPendingCount || 0} pesanan) · tidak termasuk total pembayaran tercatat.`
    );

    if (extraNotes)
    {
      const alerts = [];
      if ((data.refundPending || 0) > 0 || (data.refundPendingCount || 0) > 0)
      {
        alerts.push(`Refund belum cair: ${rupiah(data.refundPending)} (${data.refundPendingCount} pengajuan aktif) — tidak dihitung sebagai refund selesai.`);
      }
      if ((data.disputedCount || 0) > 0)
      {
        alerts.push(`Sengketa pembayaran: ${rupiah(data.disputedTotal)} (${data.disputedCount} pesanan) — memerlukan penanganan SuperAdmin.`);
      }
      if (alerts.length > 0)
      {
        extraNotes.textContent = alerts.join(" ");
        extraNotes.hidden = false;
      }
      else
      {
        extraNotes.hidden = true;
      }
    }

    if (weeks.length > 0)
    {
      const paidSeries = weeks.map((week) => week.paid);
      const strongestIdx = paidSeries.indexOf(Math.max(...paidSeries));
      const weakestIdx = paidSeries.indexOf(Math.min(...paidSeries));
      setText("strongest-value", rupiah(weeks[strongestIdx].paid));
      setText("strongest-label", rangeLabel(weeks[strongestIdx].start, weeks[strongestIdx].end));
      setText("weakest-value", rupiah(weeks[weakestIdx].paid));
      setText("weakest-label", rangeLabel(weeks[weakestIdx].start, weeks[weakestIdx].end));
      setText("chart-note", gross > 0
        ? `Rentang ${rangeLabel(weeks[weakestIdx].start, weeks[weakestIdx].end)} mencatat ${rupiah(weeks[weakestIdx].paid)}.`
        : "Belum ada pembayaran terverifikasi pada periode ini.");
    }
    renderChart(weeks, currentLabel, previousLabel, gross);

    const reasonsContainer = document.getElementById("refund-reasons");
    const reasonEntries = Object.entries(data.refundReasons || {});
    reasonsContainer.replaceChildren();
    if (!reasonEntries.length)
    {
      const emptyReason = document.createElement("p");
      emptyReason.className = "text-[12px] text-muted-ink";
      emptyReason.textContent = "Belum ada refund selesai pada periode ini.";
      reasonsContainer.append(emptyReason);
    }
    else
    {
      reasonEntries.forEach(([key, value]) =>
      {
        const row = document.createElement("div");
        const top = document.createElement("div");
        top.className = "flex justify-between gap-2 text-[12px]";
        const nameSpan = document.createElement("span");
        nameSpan.className = "text-muted-ink";
        nameSpan.textContent = REASON_NAMES[key] || "Refund";
        const valStrong = document.createElement("strong");
        valStrong.className = "tabular font-medium";
        valStrong.textContent = rupiah(value);
        top.append(nameSpan, valStrong);

        const track = document.createElement("div");
        track.className = "mt-1.5 h-1.5 rounded-full bg-[#E9EEE8]";
        const bar = document.createElement("div");
        bar.className = "h-1.5 rounded-full bg-primary-light";
        bar.style.width = `${refunds > 0 ? Math.min(100, (Number(value) / refunds) * 100) : 0}%`;
        track.append(bar);
        row.append(top, track);
        reasonsContainer.append(row);
      });
    }

    const tbody = document.getElementById("weekly-rows");
    tbody.replaceChildren();
    weeks.forEach((week) =>
    {
      const tr = document.createElement("tr");
      tr.className = "border-b border-[#EDF0EA]";
      const th = document.createElement("th");
      th.scope = "row";
      th.className = "px-4 py-3 font-medium";
      th.textContent = rangeLabel(week.start, week.end);

      const tdPaid = document.createElement("td");
      tdPaid.className = "tabular px-2 py-3 text-right";
      tdPaid.textContent = rupiah(week.paid);

      const tdRefund = document.createElement("td");
      tdRefund.className = "tabular px-2 py-3 text-right";
      tdRefund.textContent = rupiah(week.refund);

      const tdNet = document.createElement("td");
      tdNet.className = "tabular px-4 py-3 text-right font-semibold";
      tdNet.textContent = rupiah(week.paid - week.refund);

      tr.append(th, tdPaid, tdRefund, tdNet);
      tbody.append(tr);
    });

    const tfoot = document.getElementById("weekly-foot");
    tfoot.replaceChildren();
    const footRow = document.createElement("tr");
    const footLabel = document.createElement("th");
    footLabel.scope = "row";
    footLabel.className = "px-4 py-3";
    footLabel.textContent = "Total";
    const footPaid = document.createElement("td");
    footPaid.className = "tabular px-2 py-3 text-right";
    footPaid.textContent = rupiah(gross);
    const footRefund = document.createElement("td");
    footRefund.className = "tabular px-2 py-3 text-right";
    footRefund.textContent = rupiah(refunds);
    const footNet = document.createElement("td");
    footNet.className = "tabular px-4 py-3 text-right";
    footNet.textContent = rupiah(afterRefund);
    footRow.append(footLabel, footPaid, footRefund, footNet);
    tfoot.append(footRow);

    const mobileContainer = document.getElementById("weekly-mobile");
    mobileContainer.replaceChildren();
    weeks.forEach((week) =>
    {
      const card = document.createElement("div");
      card.className = "rounded-xl border border-[#E3EAE1] bg-white p-3";
      const title = document.createElement("p");
      title.className = "font-semibold";
      title.textContent = rangeLabel(week.start, week.end);

      const dl = document.createElement("dl");
      dl.className = "mt-2 grid grid-cols-2 gap-2 text-[12px]";
      const entries = [
        ["Pembayaran", rupiah(week.paid), false],
        ["Refund", rupiah(week.refund), false],
        ["Setelah refund", rupiah(week.paid - week.refund), true]
      ];
      entries.forEach(([dtText, ddText, fullSpan]) =>
      {
        const cell = document.createElement("div");
        if (fullSpan)
        {
          cell.className = "col-span-2 border-t border-[#EDF0EA] pt-2";
        }
        const dt = document.createElement("dt");
        dt.className = "text-muted-ink";
        dt.textContent = dtText;
        const dd = document.createElement("dd");
        dd.className = `tabular ${fullSpan ? "font-semibold" : "font-medium"}`;
        dd.textContent = ddText;
        cell.append(dt, dd);
        dl.append(cell);
      });
      card.append(title, dl);
      mobileContainer.append(card);
    });
    const mobileTotal = document.createElement("div");
    mobileTotal.className = "rounded-xl bg-[#EDF2EC] p-3 text-[12px] font-semibold";
    mobileTotal.textContent = `Total setelah refund · ${rupiah(afterRefund)}`;
    mobileContainer.append(mobileTotal);

    note.textContent = `Data nyata WIB (${data.start} s.d. ${data.end}). Posisi COD menunggu, refund diproses, dan antrean rekonsiliasi dihitung saat laporan dimuat.`;
    section.dataset.ready = "true";
    if (exportBtn)
    {
      exportBtn.disabled = false;
    }
    if (exportPdfBtn)
    {
      exportPdfBtn.disabled = false;
    }
  }

  async function loadReport()
  {
    if (!client)
    {
      note.textContent = "Klien backend belum siap.";
      return;
    }
    const seq = ++requestSeq;
    const period = periodSelect.value;
    section.dataset.ready = "false";
    if (exportBtn)
    {
      exportBtn.disabled = true;
    }
    if (exportPdfBtn)
    {
      exportPdfBtn.disabled = true;
    }
    setText("headline-finding", "Memuat ringkasan pembayaran, refund, dan rekonsiliasi…");
    note.textContent = "Memuat laporan keuangan…";

    const params = new URLSearchParams({ period });
    if (period === "custom")
    {
      if (!customStart.value || !customEnd.value)
      {
        note.textContent = "Pilih tanggal awal dan tanggal akhir lalu klik Terapkan.";
        return;
      }
      params.set("start", customStart.value);
      params.set("end", customEnd.value);
    }

    try
    {
      const data = await client.request(`${API_BASE}?${params}`);
      if (seq !== requestSeq)
      {
        return;
      }
      if (customStart && !customStart.value)
      {
        customStart.value = data.start;
      }
      if (customEnd && !customEnd.value)
      {
        customEnd.value = data.end;
      }
      renderReport(data);
    }
    catch (error)
    {
      if (seq !== requestSeq)
      {
        return;
      }
      if (error?.status === 403)
      {
        setText("headline-finding", "Akses khusus SuperAdmin.");
        note.textContent = error.message || "Laporan keuangan hanya tersedia untuk SuperAdmin.";
        const back = document.createElement("a");
        back.href = physicalHref("../staff/admin-dashboard.html");
        back.className = "ml-3 font-semibold text-primary underline";
        back.textContent = "Kembali ke ruang kerja";
        note.append(" ", back);
      }
      else
      {
        note.textContent = error?.message || "Laporan keuangan belum dapat dimuat.";
        const retry = document.createElement("button");
        retry.type = "button";
        retry.className = "ml-3 font-semibold text-primary underline";
        retry.textContent = "Muat ulang";
        retry.addEventListener("click", loadReport);
        note.append(" ", retry);
      }
    }
  }

  function downloadBlob(filename, blob)
  {
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement("a");
    anchor.href = url;
    anchor.download = filename;
    document.body.append(anchor);
    anchor.click();
    anchor.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  function downloadCsv(filename, content)
  {
    downloadBlob(filename, new Blob([content], { type: "text/csv;charset=utf-8;" }));
  }

  function downloadPdfBase64(filename, base64)
  {
    const binary = atob(base64);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i += 1)
    {
      bytes[i] = binary.charCodeAt(i);
    }
    downloadBlob(filename, new Blob([bytes], { type: "application/pdf" }));
  }

  function setupExportDialog()
  {
    if ((!exportBtn && !exportPdfBtn) || !exportDialog || !exportForm)
    {
      return;
    }
    if (exportBtn)
    {
      exportBtn.hidden = false;
    }
    if (exportPdfBtn)
    {
      exportPdfBtn.hidden = false;
    }
    const close = () =>
    {
      if (exportDialog.open)
      {
        exportDialog.close();
      }
    };
    const syncFormatLabels = () =>
    {
      const isPdf = (exportFormat?.value || "csv") === "pdf";
      if (exportTitle)
      {
        exportTitle.textContent = isPdf ? "Ekspor laporan keuangan (PDF)" : "Ekspor laporan keuangan (CSV)";
      }
      if (exportSubmit)
      {
        exportSubmit.textContent = isPdf ? "Unduh PDF" : "Unduh CSV";
      }
    };
    const openForFormat = (format) =>
    {
      exportError.hidden = true;
      exportError.textContent = "";
      exportForm.reset();
      if (exportFormat)
      {
        exportFormat.value = format;
      }
      syncFormatLabels();
      const summary = document.getElementById("finance-export-period");
      if (summary && lastReport)
      {
        summary.textContent = `Periode: ${lastReport.start} s.d. ${lastReport.end} (WIB)`;
      }
      exportDialog.showModal();
    };
    exportBtn?.addEventListener("click", () => openForFormat("csv"));
    exportPdfBtn?.addEventListener("click", () => openForFormat("pdf"));
    exportFormat?.addEventListener("change", syncFormatLabels);
    exportDialogClose?.addEventListener("click", close);
    exportCancel?.addEventListener("click", close);
    exportForm.addEventListener("submit", async (event) =>
    {
      event.preventDefault();
      exportError.hidden = true;
      exportError.textContent = "";
      const format = (exportFormat?.value || "csv") === "pdf" ? "pdf" : "csv";
      const reason = exportForm.elements.namedItem("reason").value.trim();
      const currentPassword = exportForm.elements.namedItem("currentPassword").value;
      if (reason.length < 5 || reason.length > 500)
      {
        exportError.textContent = "Alasan ekspor harus terdiri dari 5–500 karakter.";
        exportError.hidden = false;
        return;
      }
      if (!currentPassword)
      {
        exportError.textContent = "Masukkan kata sandi SuperAdmin untuk mengekspor laporan.";
        exportError.hidden = false;
        return;
      }
      exportSubmit.disabled = true;
      exportCancel.disabled = true;
      const original = exportSubmit.textContent;
      exportSubmit.textContent = format === "pdf" ? "Menyiapkan PDF…" : "Menyiapkan CSV…";
      try
      {
        const payload = {
          period: periodSelect.value,
          reason,
          currentPassword
        };
        if (periodSelect.value === "custom")
        {
          payload.start = customStart.value;
          payload.end = customEnd.value;
        }
        const endpoint = format === "pdf" ? `${API_BASE}/export-pdf` : `${API_BASE}/export`;
        const result = await client.request(endpoint, payload);
        if (format === "pdf")
        {
          downloadPdfBase64(result.filename, result.pdfBase64);
        }
        else
        {
          downloadCsv(result.filename, result.csv);
        }
        close();
        note.textContent = `Ekspor ${result.filename} (${result.rowCount} baris transaksi) selesai dan dicatat pada audit log.`;
      }
      catch (error)
      {
        exportError.textContent = error?.message || "Ekspor laporan keuangan gagal diproses.";
        exportError.hidden = false;
      }
      finally
      {
        exportSubmit.disabled = false;
        exportCancel.disabled = false;
        exportSubmit.textContent = original;
      }
    });
  }

  function init()
  {
    periodSelect.replaceChildren();
    PERIOD_OPTIONS.forEach(([value, label]) =>
    {
      const opt = document.createElement("option");
      opt.value = value;
      opt.textContent = label;
      periodSelect.append(opt);
    });

    const params = new URLSearchParams(location.search);
    periodSelect.value = readInitialPeriod();
    if (params.get("start") && customStart)
    {
      customStart.value = params.get("start");
    }
    if (params.get("end") && customEnd)
    {
      customEnd.value = params.get("end");
    }
    if (customRangeBar)
    {
      customRangeBar.hidden = periodSelect.value !== "custom";
    }

    setText("finance-footer", "Khusus SuperAdmin · Data WIB terverifikasi");

    periodSelect.addEventListener("change", () =>
    {
      const isCustom = periodSelect.value === "custom";
      if (customRangeBar)
      {
        customRangeBar.hidden = !isCustom;
      }
      syncUrl();
      if (!isCustom || (customStart?.value && customEnd?.value))
      {
        loadReport();
      }
    });

    customApply?.addEventListener("click", () =>
    {
      syncUrl();
      loadReport();
    });

    setupExportDialog();
    loadReport();
  }

  if (document.readyState === "loading")
  {
    document.addEventListener("DOMContentLoaded", init);
  }
  else
  {
    init();
  }
})();
