"use strict";

// Ruang kerja Kartu Promo Beranda di /staf/produk (live backend) + Quick Modal di Editor Produk.
window.RylvaProductsOffersWorkspace = (() =>
{
  const STATUS_META = {
    live: ["Tayang di Beranda", "success", "check"],
    queued: ["Aktif (urutan > 3)", "neutral", "clock"],
    scheduled: ["Terjadwal", "neutral", "clock"],
    expired: ["Periode berakhir", "critical", "clock"],
    product_hidden: ["Produk tidak tayang", "warning", "alert"],
    category_hidden: ["Kategori nonaktif", "warning", "alert"],
    inactive: ["Nonaktif", "neutral", "close"]
  };

  const DESTINATION_LABELS = [
    ["PRODUK", "Produk / Paket (Kit)"],
    ["BUKET_KUSTOM", "Halaman Buket Kustom"],
    ["KATEGORI", "Kategori Katalog"],
    ["PROMO_SPESIAL", "Halaman Promo Spesial"],
    ["KOLEKSI_BARU", "Halaman Koleksi Baru"]
  ];

  const IMAGE_SOURCE_LABELS = [
    ["OTOMATIS_PRODUK", "Otomatis dari foto produk tujuan"],
    ["BAWAAN", "Ilustrasi bawaan RylVa (tanpa unggah)"],
    ["UNGGAHAN", "Unggah foto kustom baru"]
  ];

  const wibFormatter = new Intl.DateTimeFormat("id-ID", {
    dateStyle: "medium",
    timeZone: "Asia/Jakarta"
  });

  const rupiahFormatter = new Intl.NumberFormat("id-ID");

  function formatRupiah(value)
  {
    return Number.isSafeInteger(value) && value > 0 ? "Rp " + rupiahFormatter.format(value) : "";
  }

  function isCircularBuiltinImage(url)
  {
    return /\/assets\/images\/homepage\/promo-(?:kit|bouquet|terrarium)\.webp(?:$|\?)/i.test(String(url || ""));
  }

  function node(tag, className = "", text = "")
  {
    const element = document.createElement(tag);
    if (className)
    {
      element.className = className;
    }
    if (text !== "")
    {
      element.textContent = text;
    }
    return element;
  }

  function normalizeHex(value, fallback)
  {
    const raw = String(value || "").trim();
    return /^#[0-9A-Fa-f]{6}$/.test(raw) ? raw.toUpperCase() : fallback;
  }

  function relativeLuminance(hex)
  {
    const safe = normalizeHex(hex, "#FFFFFF");
    const channel = (start) =>
    {
      const c = parseInt(safe.slice(start, start + 2), 16) / 255;
      return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    };
    return 0.2126 * channel(1) + 0.7152 * channel(3) + 0.0722 * channel(5);
  }

  function contrastRatio(hexA, hexB)
  {
    const l1 = relativeLuminance(hexA);
    const l2 = relativeLuminance(hexB);
    const hi = Math.max(l1, l2);
    const lo = Math.min(l1, l2);
    return (hi + 0.05) / (lo + 0.05);
  }

  function readableInk(hex)
  {
    return relativeLuminance(hex) < 0.42 ? "#FFFFFF" : "#142214";
  }

  function applyCustomStyle(element, bg, accent, text)
  {
    const safeBg = normalizeHex(bg, "#F4EFE6");
    const safeAccent = normalizeHex(accent, "#375534");
    const safeInk = normalizeHex(text, readableInk(safeBg));
    const safeCtaInk = readableInk(safeAccent);
    element.style.setProperty("--offer-custom-bg", safeBg);
    element.style.setProperty("--offer-custom-accent", safeAccent);
    element.style.setProperty("--offer-custom-ink", safeInk);
    element.style.setProperty("--offer-custom-cta-ink", safeCtaInk);
  }

  function wibDateInput(isoUtc)
  {
    if (!isoUtc)
    {
      return "";
    }
    const ms = Date.parse(isoUtc);
    return Number.isNaN(ms) ? "" : new Date(ms + 7 * 3600000).toISOString().slice(0, 10);
  }

  function wireUtcDate(dateString, originalIso, isEnd = false)
  {
    if (!dateString)
    {
      return null;
    }
    if (originalIso && dateString === wibDateInput(originalIso))
    {
      return originalIso;
    }
    return new Date(dateString + (isEnd ? "T23:59:59+07:00" : "T00:00:00+07:00")).toISOString().replace(".000Z", "Z");
  }

  function formatWibDateOnly(dateString)
  {
    if (!dateString)
    {
      return "";
    }
    const date = new Date(dateString + "T12:00:00+07:00");
    return Number.isNaN(date.getTime()) ? dateString : wibFormatter.format(date);
  }

  function formatSchedule(startIso, endIso)
  {
    if (!startIso && !endIso)
    {
      return "Tayang permanen (tanpa batas tanggal)";
    }
    const fmt = (iso) =>
    {
      const date = new Date(iso);
      return Number.isNaN(date.getTime()) ? "—" : wibFormatter.format(date);
    };
    if (startIso && endIso)
    {
      return `${fmt(startIso)} – ${fmt(endIso)} WIB`;
    }
    return startIso ? `Mulai ${fmt(startIso)} WIB` : `Berakhir ${fmt(endIso)} WIB`;
  }

  function formatDateInputRange(startStr, endStr)
  {
    if (!startStr && !endStr)
    {
      return "Tayang permanen";
    }
    if (startStr && endStr)
    {
      return `${formatWibDateOnly(startStr)} – ${formatWibDateOnly(endStr)} WIB`;
    }
    return startStr ? `Mulai ${formatWibDateOnly(startStr)} WIB` : `Berakhir ${formatWibDateOnly(endStr)} WIB`;
  }

  function addDaysWib(days)
  {
    const nowWib = new Date(Date.now() + 7 * 3600000);
    const start = nowWib.toISOString().slice(0, 10);
    const endDate = new Date(nowWib.getTime() + days * 86400000);
    const end = endDate.toISOString().slice(0, 10);
    return { start, end };
  }

  function physicalUrl(path)
  {
    if (!path)
    {
      return "";
    }
    if (path.startsWith("/catalog/image"))
    {
      return window.RylvaQueryRouting?.physicalUrl(path) || path;
    }
    if (path.startsWith("/assets/"))
    {
      return "../../" + path.slice(1);
    }
    return path;
  }

  function makeNewDraft(payload, preset = {})
  {
    const nextPos = (payload?.items?.reduce((max, item) => Math.max(max, Number(item.position) || 0), 0) || 0) + 1;
    const defaultProduct = preset.productId !== undefined
      ? String(preset.productId)
      : (payload?.products?.find((product) => product.active)?.id || "");
    return {
      id: "",
      badge: preset.badge || "Edisi Terbatas",
      title: preset.title || "",
      description: preset.description || "",
      ctaText: preset.ctaText || "Lihat Promo",
      theme: preset.theme || "sage",
      customBg: "#F4EFE6",
      customAccent: "#375534",
      customText: "#142214",
      destinationType: preset.destinationType || (defaultProduct ? "PRODUK" : "BUKET_KUSTOM"),
      productId: defaultProduct,
      categorySlug: payload?.categories?.[0]?.slug || "",
      imageSource: preset.imageSource || (defaultProduct ? "OTOMATIS_PRODUK" : "BAWAAN"),
      builtinImage: "promo-kit.webp",
      customImageKey: "",
      customImageProof: "",
      customImagePreviewUrl: "",
      imageAlt: preset.imageAlt || "",
      publishStart: preset.publishStart || "",
      publishEnd: preset.publishEnd || "",
      originalStart: null,
      originalEnd: null,
      position: Math.min(nextPos, 999),
      active: true,
      reason: preset.reason || "Menambahkan kartu promo baru untuk halaman Beranda."
    };
  }

  function makeEditDraft(item, context)
  {
    const cc = item.customColors || null;
    return {
      id: item.id,
      badge: item.badge || "",
      title: item.title || "",
      description: item.description || "",
      ctaText: item.ctaText || "Lihat Promo",
      theme: item.theme || "sage",
      customBg: normalizeHex(cc?.bg, "#F4EFE6"),
      customAccent: normalizeHex(cc?.accent, "#375534"),
      customText: normalizeHex(cc?.text, readableInk(cc?.bg || "#F4EFE6")),
      destinationType: item.destinationType || "PRODUK",
      productId: item.productId || "",
      categorySlug: item.categorySlug || "",
      imageSource: item.imageSource || "BAWAAN",
      builtinImage: item.builtinImage || "promo-kit.webp",
      customImageKey: item.customImageKey || "",
      customImageProof: "",
      customImagePreviewUrl: item.customImageKey ? context.imageUrl(item.customImageKey) : "",
      imageAlt: item.imageAlt || "",
      publishStart: wibDateInput(item.publishStart),
      publishEnd: wibDateInput(item.publishEnd),
      originalStart: item.publishStart,
      originalEnd: item.publishEnd,
      position: Number(item.position) || 1,
      active: Boolean(item.active),
      reason: ""
    };
  }

  function renderOfferEditorSurface(options)
  {
    const {
      host,
      payload,
      draft,
      context,
      lockedProductId = "",
      productScheduleOverride = null,
      cancelLabel = "Batal",
      backLabel = "Kembali ke daftar",
      onCancel,
      onSaved
    } = options;

    let busy = false;
    let uploadStatus = "";
    let uploadError = "";

    function resolveProductInfo(productId)
    {
      const found = payload?.products?.find((product) => String(product.id) === String(productId));
      if (!found)
      {
        return null;
      }
      if (productScheduleOverride && String(productId) === String(lockedProductId))
      {
        const startStr = productScheduleOverride.publishStart || "";
        const endStr = productScheduleOverride.publishEnd || "";
        const promoLabel = (productScheduleOverride.promoLabel || "").trim();
        return {
          ...found,
          overrideStart: startStr,
          overrideEnd: endStr,
          hasOverride: true,
          isLimited: Boolean(startStr || endStr),
          promoLabel: promoLabel || found.promoLabel || ""
        };
      }
      return {
        ...found,
        overrideStart: wibDateInput(found.publishStart),
        overrideEnd: wibDateInput(found.publishEnd),
        hasOverride: false,
        isLimited: Boolean(found.isLimited || found.publishStart || found.publishEnd)
      };
    }

    function previewImageUrl(state)
    {
      if (state.imageSource === "OTOMATIS_PRODUK")
      {
        const linked = payload?.products?.find((product) => String(product.id) === String(state.productId));
        if (linked?.imageUrl)
        {
          return physicalUrl(linked.imageUrl);
        }
      }
      if (state.imageSource === "UNGGAHAN")
      {
        if (state.customImagePreviewUrl)
        {
          return state.customImagePreviewUrl;
        }
        if (state.customImageKey)
        {
          return context.imageUrl(state.customImageKey);
        }
      }
      const chosen = state.builtinImage || "promo-kit.webp";
      return physicalUrl("/assets/images/homepage/" + chosen);
    }

    function previewPeriodLabel(state, linked)
    {
      const badgeLower = String(state.badge || "").trim().toLowerCase();
      const promoLabel = String(linked?.promoLabel || "").trim();
      const distinctPromoLabel = promoLabel && promoLabel.toLowerCase() !== badgeLower ? promoLabel : "";
      const endDates = [state.publishEnd, linked?.overrideEnd || wibDateInput(linked?.publishEnd)]
        .filter((value) => /^\d{4}-\d{2}-\d{2}$/.test(String(value || "")))
        .sort();
      const earliestEnd = endDates[0] || "";
      const isLimited = Boolean(
        state.publishStart || state.publishEnd || linked?.isLimited || linked?.overrideStart || linked?.overrideEnd
      );
      if (earliestEnd)
      {
        return `${distinctPromoLabel || "Edisi Terbatas"} · s.d. ${formatWibDateOnly(earliestEnd)}`;
      }
      if (isLimited)
      {
        return distinctPromoLabel || "Edisi Terbatas";
      }
      if (distinctPromoLabel)
      {
        return distinctPromoLabel;
      }
      if (linked?.type === "PAKET_BERKEBUN")
      {
        return "Paket Berkebun";
      }
      return "";
    }

    function buildPreviewCard(state)
    {
      const themeSlug = (state.theme || "sage").replace(/_/g, "-");
      const isDark = themeSlug === "forest" || (themeSlug === "custom" && relativeLuminance(state.customBg) < 0.42);
      const card = node("article", "offers-preview-card home-offer--" + themeSlug + (isDark ? " home-offer--dark" : ""));
      if (state.theme === "custom")
      {
        applyCustomStyle(card, state.customBg, state.customAccent, state.customText);
      }
      const linked = state.destinationType === "PRODUK" ? resolveProductInfo(state.productId) : null;
      const copy = node("div", "offers-preview-copy");
      const metaRow = node("div", "offers-preview-meta-row");
      metaRow.append(node("span", "offers-preview-badge", state.badge.trim() || "Badge Promo"));
      const periodLabel = previewPeriodLabel(state, linked);
      if (periodLabel)
      {
        metaRow.append(node("span", "offers-preview-period", periodLabel));
      }
      const actionRow = node("div", "offers-preview-action-row");
      actionRow.append(node("span", "offers-preview-cta", state.ctaText.trim() || "Lihat Promo"));
      if (linked && Number.isSafeInteger(linked.price) && linked.price > 0)
      {
        const priceBox = node("div", "offers-preview-price");
        if (Number.isSafeInteger(linked.basePrice) && linked.basePrice > linked.price)
        {
          priceBox.append(node("del", "", formatRupiah(linked.basePrice)));
        }
        priceBox.append(node("strong", "", formatRupiah(linked.price)));
        actionRow.append(priceBox);
      }
      copy.append(
        metaRow,
        node("h3", "", state.title.trim() || "Judul penawaran tampil di sini"),
        node("p", "", state.description.trim() || "Deskripsi singkat promo akan tampil rapi maksimal 2–3 baris di halaman Beranda."),
        actionRow
      );
      const media = node("div", "offers-preview-media");
      const imgUrl = previewImageUrl(state);
      const frame = node("div", "offers-preview-frame" + (isCircularBuiltinImage(imgUrl) ? " offers-preview-frame--contain" : ""));
      const img = node("img");
      img.src = imgUrl;
      img.alt = state.imageAlt.trim() || state.title.trim() || "Pratinjau visual kartu promo";
      frame.append(img);
      media.append(frame);
      card.append(copy, media);
      return card;
    }

    async function handleUpload(file)
    {
      if (!file || busy)
      {
        return;
      }
      if (file.size > 5 * 1024 * 1024 || (file.type && !["image/jpeg", "image/png", "image/webp"].includes(file.type)))
      {
        uploadError = "Gunakan foto JPG, PNG, atau WebP maksimal 5 MB.";
        draw();
        return;
      }
      busy = true;
      uploadStatus = "Mengunggah foto kartu promo…";
      uploadError = "";
      draw();
      try
      {
        const cfg = await context.client.loadConfiguration();
        const route = "/api/staff/products/upload";
        const response = await fetch(window.RylvaQueryRouting?.physicalUrl(route) || route, {
          method: "POST",
          credentials: "same-origin",
          cache: "no-store",
          body: file,
          headers: {
            Accept: "application/json",
            "Content-Type": file.type || "application/octet-stream",
            "X-CSRF-Token": cfg.csrfToken
          }
        });
        const result = await response.json().catch(() => null);
        if (!response.ok || !result?.key || !result?.proof)
        {
          throw new Error(result?.error?.message || "Foto promo belum dapat diunggah.");
        }
        draft.customImageKey = result.key;
        draft.customImageProof = result.proof;
        draft.customImagePreviewUrl = URL.createObjectURL(file);
        uploadStatus = "Foto berhasil diunggah dan siap disimpan.";
      }
      catch (error)
      {
        uploadError = error.message || "Foto belum dapat diunggah.";
        uploadStatus = "";
      }
      finally
      {
        busy = false;
        draw();
      }
    }

    async function saveDraft(errorNode)
    {
      if (busy)
      {
        return;
      }
      const errors = [];
      if (draft.badge.trim().length < 2)
      {
        errors.push("Label badge minimal 2 karakter.");
      }
      if (draft.title.trim().length < 3)
      {
        errors.push("Judul promo minimal 3 karakter.");
      }
      if (draft.description.trim().length < 5)
      {
        errors.push("Deskripsi singkat minimal 5 karakter.");
      }
      if (draft.ctaText.trim().length < 2)
      {
        errors.push("Teks tombol CTA minimal 2 karakter.");
      }
      if (draft.theme === "custom")
      {
        if (!/^#[0-9A-Fa-f]{6}$/.test(draft.customBg.trim()))
        {
          errors.push("Warna latar kustom harus berupa kode hex 6 digit (#RRGGBB).");
        }
        if (!/^#[0-9A-Fa-f]{6}$/.test(draft.customAccent.trim()))
        {
          errors.push("Warna tombol/lencana kustom harus berupa kode hex 6 digit (#RRGGBB).");
        }
        if (draft.customText.trim() && !/^#[0-9A-Fa-f]{6}$/.test(draft.customText.trim()))
        {
          errors.push("Warna teks kustom harus berupa kode hex 6 digit (#RRGGBB).");
        }
      }
      if (draft.destinationType === "PRODUK" && !draft.productId)
      {
        errors.push("Pilih produk atau paket/kit tujuan.");
      }
      if (draft.destinationType === "KATEGORI" && !draft.categorySlug)
      {
        errors.push("Pilih kategori tujuan.");
      }
      if (draft.imageSource === "OTOMATIS_PRODUK" && draft.destinationType !== "PRODUK")
      {
        errors.push("Gambar otomatis produk hanya tersedia bila tujuan adalah Produk / Paket.");
      }
      if (draft.imageSource === "UNGGAHAN" && !draft.customImageKey)
      {
        errors.push("Unggah foto terlebih dahulu atau pilih sumber gambar lain.");
      }
      if (draft.publishStart && draft.publishEnd && draft.publishStart > draft.publishEnd)
      {
        errors.push("Tanggal akhir tayang harus sama atau setelah tanggal mulai tayang.");
      }
      if (draft.reason.trim().length < 5)
      {
        errors.push("Isi alasan perubahan (minimal 5 karakter) untuk catatan audit.");
      }
      if (errors.length)
      {
        errorNode.textContent = errors.join(" ");
        errorNode.hidden = false;
        errorNode.focus();
        return;
      }
      busy = true;
      errorNode.hidden = true;
      try
      {
        const body = {
          ...(draft.id ? { id: draft.id } : {}),
          badge: draft.badge.trim(),
          title: draft.title.trim(),
          description: draft.description.trim(),
          ctaText: draft.ctaText.trim(),
          theme: draft.theme,
          ...(draft.theme === "custom" ? {
            customBg: normalizeHex(draft.customBg, "#F4EFE6"),
            customAccent: normalizeHex(draft.customAccent, "#375534"),
            customText: normalizeHex(draft.customText, readableInk(draft.customBg))
          } : {}),
          destinationType: draft.destinationType,
          productId: draft.destinationType === "PRODUK" ? draft.productId : "",
          categorySlug: draft.destinationType === "KATEGORI" ? draft.categorySlug : "",
          imageSource: draft.imageSource,
          builtinImage: draft.imageSource === "BAWAAN" ? draft.builtinImage : "",
          customImageKey: draft.imageSource === "UNGGAHAN" ? draft.customImageKey : "",
          ...(draft.imageSource === "UNGGAHAN" && draft.customImageProof ? { customImageProof: draft.customImageProof } : {}),
          imageAlt: draft.imageAlt.trim(),
          publishStart: wireUtcDate(draft.publishStart, draft.originalStart, false),
          publishEnd: wireUtcDate(draft.publishEnd, draft.originalEnd, true),
          position: Number(draft.position) || 1,
          active: Boolean(draft.active),
          reason: draft.reason.trim()
        };
        const result = await context.client.request("/api/staff/home-offers/save", body);
        await onSaved?.(result);
      }
      catch (error)
      {
        errorNode.textContent = error.message;
        errorNode.hidden = false;
        errorNode.focus();
      }
      finally
      {
        busy = false;
      }
    }

    function draw()
    {
      const wrapper = node("div", "offers-editor-layout");
      const form = node("form", "offers-editor-form");
      form.noValidate = true;

      const formTitle = node("div", "offers-editor-header");
      const backBtn = node("button", "queue-button", backLabel);
      backBtn.type = "button";
      backBtn.addEventListener("click", () => onCancel?.());
      formTitle.append(
        node("h3", "", draft.id ? "Edit kartu promo beranda" : "Tambah kartu promo beranda"),
        backBtn
      );

      const errorBox = node("p", "product-feedback product-feedback--error");
      errorBox.hidden = true;
      errorBox.tabIndex = -1;
      errorBox.setAttribute("role", "alert");

      const previewHolder = node("div", "offers-preview-slot");
      const previewStatusTags = node("div", "offers-preview-tags");
      let startInput = null;
      let endInput = null;
      let productStatusStrip = null;

      const renderProductStatusStrip = () =>
      {
        if (!productStatusStrip)
        {
          return;
        }
        productStatusStrip.replaceChildren();
        if (draft.destinationType !== "PRODUK" || !draft.productId)
        {
          productStatusStrip.hidden = true;
          return;
        }
        const info = resolveProductInfo(draft.productId);
        if (!info)
        {
          productStatusStrip.hidden = true;
          return;
        }
        productStatusStrip.hidden = false;
        const badgesRow = node("div", "offers-tag-row");
        if (info.isLimited)
        {
          badgesRow.append(node("span", "offers-tag offers-tag--limited", "Edisi Terbatas"));
          if (info.promoLabel)
          {
            badgesRow.append(node("span", "offers-tag offers-tag--label", info.promoLabel));
          }
        }
        else
        {
          badgesRow.append(node("span", "offers-tag offers-tag--permanent", "Tayang permanen"));
        }
        if (info.type === "PAKET_BERKEBUN")
        {
          badgesRow.append(node("span", "offers-tag offers-tag--kit", "Paket / Kit"));
        }
        if (!info.active)
        {
          badgesRow.append(node("span", "offers-tag offers-tag--warning", "Produk nonaktif"));
        }
        productStatusStrip.append(badgesRow);

        const scheduleCopy = info.hasOverride
          ? formatDateInputRange(info.overrideStart, info.overrideEnd)
          : formatSchedule(info.publishStart, info.publishEnd);
        productStatusStrip.append(node("p", "offers-status-schedule",
          info.isLimited
            ? `Jadwal tayang produk: ${scheduleCopy}${info.hasOverride ? " (dari form produk saat ini)" : ""}`
            : "Produk ini tayang tanpa batas tanggal. Kartu promo tetap dapat diberi jadwal sendiri di bawah."));

        if (info.isLimited)
        {
          const syncBtn = node("button", "queue-button offers-sync-dates-btn", "Samakan tanggal kartu dengan produk");
          syncBtn.type = "button";
          syncBtn.addEventListener("click", () =>
          {
            draft.publishStart = info.overrideStart || "";
            draft.publishEnd = info.overrideEnd || "";
            if (startInput)
            {
              startInput.value = draft.publishStart;
            }
            if (endInput)
            {
              endInput.value = draft.publishEnd;
            }
            updatePreview();
          });
          productStatusStrip.append(syncBtn);
        }
      };

      const updatePreview = () =>
      {
        previewHolder.replaceChildren(buildPreviewCard(draft));
        previewStatusTags.replaceChildren();
        const linked = draft.destinationType === "PRODUK" ? resolveProductInfo(draft.productId) : null;
        if (linked?.isLimited)
        {
          previewStatusTags.append(node("span", "offers-tag offers-tag--limited",
            linked.promoLabel ? `Produk Terbatas · ${linked.promoLabel}` : "Produk Terbatas"));
        }
        if (draft.publishStart || draft.publishEnd)
        {
          previewStatusTags.append(node("span", "offers-tag offers-tag--schedule",
            `Jadwal kartu: ${formatDateInputRange(draft.publishStart, draft.publishEnd)}`));
        }
        if (draft.theme === "custom")
        {
          previewStatusTags.append(node("span", "offers-tag offers-tag--custom", "Warna Kustom"));
        }
        previewStatusTags.hidden = !previewStatusTags.childElementCount;
      };

      const textField = (id, label, value, maxLength, onChange, multiline = false, placeholder = "") =>
      {
        const box = node("div", "product-field" + (multiline ? " product-field--wide" : ""));
        const lbl = node("label", "", label);
        lbl.htmlFor = id;
        const input = node(multiline ? "textarea" : "input");
        input.id = id;
        if (!multiline)
        {
          input.type = "text";
        }
        else
        {
          input.rows = 3;
        }
        input.maxLength = maxLength;
        input.value = value;
        if (placeholder)
        {
          input.placeholder = placeholder;
        }
        input.addEventListener("input", () =>
        {
          onChange(input.value);
          updatePreview();
        });
        box.append(lbl, input);
        return box;
      };

      const copyGrid = node("div", "product-fields");
      copyGrid.append(
        textField("offer-badge", "Label badge (wajib)", draft.badge, 40, (v) => draft.badge = v, false, "Contoh: Edisi Musim Gugur"),
        textField("offer-cta", "Teks tombol CTA (wajib)", draft.ctaText, 32, (v) => draft.ctaText = v, false, "Contoh: Lihat Paket"),
        textField("offer-title", "Judul promo (wajib)", draft.title, 80, (v) => draft.title = v, false, "Contoh: Paket Terrarium & Kit Pemula"),
        textField("offer-desc", "Deskripsi singkat (wajib)", draft.description, 180, (v) => draft.description = v, true, "Jelaskan penawaran dalam 1–2 kalimat ringkas.")
      );

      // Theme picker (6 curated themes + Warna Kustom)
      const themeFieldset = node("fieldset", "offers-theme-fieldset");
      themeFieldset.append(node("legend", "", "Tema warna kartu (terkurasi atau kustom)"));
      const themeGrid = node("div", "offers-theme-grid");
      const customPanel = node("div", "offers-custom-colors");
      customPanel.hidden = draft.theme !== "custom";

      const contrastMeter = node("div", "offers-contrast-meter");
      const updateContrastMeter = () =>
      {
        const ratio = contrastRatio(draft.customBg, draft.customText);
        const formatted = ratio.toFixed(1).replace(".", ",");
        const statusClass = ratio >= 7 ? "is-aaa" : ratio >= 4.5 ? "is-aa" : "is-low";
        const label = ratio >= 7
          ? `Kontras teks ${formatted}:1 · Sangat jelas (WCAG AAA)`
          : ratio >= 4.5
            ? `Kontras teks ${formatted}:1 · Mudah dibaca (WCAG AA)`
            : `Kontras teks ${formatted}:1 · Terlalu tipis — gunakan Otomatis kontras agar teks jelas`;
        contrastMeter.className = "offers-contrast-meter " + statusClass;
        contrastMeter.textContent = label;
      };

      const makeColorPickerRow = (id, label, getValue, setValue) =>
      {
        const field = node("div", "offers-color-field");
        const lbl = node("label", "", label);
        lbl.htmlFor = id + "-hex";
        const pair = node("div", "offers-color-inputs");
        const picker = node("input");
        picker.type = "color";
        picker.id = id;
        picker.value = normalizeHex(getValue(), "#375534");
        picker.setAttribute("aria-label", label);
        const hexInput = node("input");
        hexInput.type = "text";
        hexInput.id = id + "-hex";
        hexInput.maxLength = 7;
        hexInput.value = normalizeHex(getValue(), "#375534");
        hexInput.placeholder = "#375534";

        picker.addEventListener("input", () =>
        {
          const val = picker.value.toUpperCase();
          setValue(val);
          hexInput.value = val;
          updateContrastMeter();
          updatePreview();
        });
        hexInput.addEventListener("input", () =>
        {
          const val = hexInput.value.trim().toUpperCase();
          setValue(val);
          if (/^#[0-9A-F]{6}$/.test(val))
          {
            picker.value = val;
            updateContrastMeter();
            updatePreview();
          }
        });
        pair.append(picker, hexInput);
        field.append(lbl, pair);
        return { field, picker, hexInput };
      };

      const bgControl = makeColorPickerRow("offer-custom-bg", "Warna latar kartu", () => draft.customBg, (v) => draft.customBg = v);
      const accentControl = makeColorPickerRow("offer-custom-accent", "Warna tombol & lencana", () => draft.customAccent, (v) => draft.customAccent = v);
      const textControl = makeColorPickerRow("offer-custom-text", "Warna teks kartu", () => draft.customText, (v) => draft.customText = v);

      const customGrid = node("div", "offers-custom-grid");
      customGrid.append(bgControl.field, accentControl.field, textControl.field);

      const contrastBar = node("div", "offers-contrast-bar");
      const autoContrastBtn = node("button", "queue-button", "Sesuaikan kontras otomatis");
      autoContrastBtn.type = "button";
      autoContrastBtn.addEventListener("click", () =>
      {
        const ink = readableInk(draft.customBg);
        draft.customText = ink;
        textControl.picker.value = ink;
        textControl.hexInput.value = ink;
        updateContrastMeter();
        updatePreview();
      });
      contrastBar.append(contrastMeter, autoContrastBtn);
      customPanel.append(
        node("p", "product-help", "Pilih warna bebas sesuai tema kampanye. Warna tulisan tombol CTA otomatis menyesuaikan kontras."),
        customGrid,
        contrastBar
      );
      updateContrastMeter();

      for (const theme of payload.themes || [])
      {
        const label = node("label", "offers-theme-option" + (draft.theme === theme.key ? " is-selected" : ""));
        const radio = node("input");
        radio.type = "radio";
        radio.name = "offer-theme";
        radio.value = theme.key;
        radio.checked = draft.theme === theme.key;
        radio.addEventListener("change", () =>
        {
          draft.theme = theme.key;
          themeGrid.querySelectorAll(".offers-theme-option").forEach((el) => el.classList.remove("is-selected"));
          label.classList.add("is-selected");
          customPanel.hidden = draft.theme !== "custom";
          updatePreview();
        });
        const swatch = node("span", "offers-theme-swatch" + (theme.key === "custom" ? " offers-theme-swatch--custom" : ""));
        if (theme.key !== "custom")
        {
          swatch.style.background = theme.swatchBg;
          swatch.style.borderColor = theme.swatchAccent;
          const dot = node("span", "offers-theme-dot");
          dot.style.background = theme.swatchAccent;
          swatch.append(dot);
        }
        const textWrap = node("span", "offers-theme-text");
        textWrap.append(node("strong", "", theme.label), node("small", "", theme.description));
        label.append(radio, swatch, textWrap);
        themeGrid.append(label);
      }
      themeFieldset.append(themeGrid, customPanel);

      // Destination section
      const destGrid = node("div", "product-fields");
      const destField = node("div", "product-field");
      const destLabel = node("label", "", "Tujuan saat tombol diklik");
      destLabel.htmlFor = "offer-destination";
      const destSelect = node("select");
      destSelect.id = "offer-destination";
      for (const [value, label] of DESTINATION_LABELS)
      {
        destSelect.append(new Option(label, value));
      }
      destSelect.value = draft.destinationType;
      destSelect.disabled = Boolean(lockedProductId);
      destSelect.addEventListener("change", () =>
      {
        draft.destinationType = destSelect.value;
        if (draft.destinationType !== "PRODUK" && draft.imageSource === "OTOMATIS_PRODUK")
        {
          draft.imageSource = "BAWAAN";
        }
        draw();
      });
      destField.append(destLabel, destSelect);
      destGrid.append(destField);

      if (draft.destinationType === "PRODUK")
      {
        const prodField = node("div", "product-field");
        const prodLabel = node("label", "", "Pilih produk / paket (kit)");
        prodLabel.htmlFor = "offer-product";
        const prodSelect = node("select");
        prodSelect.id = "offer-product";
        prodSelect.disabled = Boolean(lockedProductId);
        prodSelect.append(new Option("— Pilih produk atau paket —", ""));
        for (const product of payload.products || [])
        {
          const info = resolveProductInfo(product.id);
          const prefixes = [];
          if (info?.isLimited)
          {
            prefixes.push("TERBATAS");
          }
          if (product.type === "PAKET_BERKEBUN")
          {
            prefixes.push("PAKET");
          }
          if (!product.active)
          {
            prefixes.push("NONAKTIF");
          }
          const prefix = prefixes.length ? `[${prefixes.join(" · ")}] ` : "";
          prodSelect.append(new Option(`${prefix}${product.name} (${product.sku})`, product.id));
        }
        prodSelect.value = draft.productId;
        prodSelect.addEventListener("change", () =>
        {
          draft.productId = prodSelect.value;
          renderProductStatusStrip();
          updatePreview();
        });
        productStatusStrip = node("div", "offers-product-status-strip");
        prodField.append(
          prodLabel,
          prodSelect,
          productStatusStrip,
          node("small", "product-help",
            "Jika masa tayang produk berakhir atau dinonaktifkan, kartu promo ini otomatis disembunyikan dari Beranda.")
        );
        destGrid.append(prodField);
      }
      else if (draft.destinationType === "KATEGORI")
      {
        const catField = node("div", "product-field");
        const catLabel = node("label", "", "Pilih kategori katalog");
        catLabel.htmlFor = "offer-category";
        const catSelect = node("select");
        catSelect.id = "offer-category";
        catSelect.append(new Option("— Pilih kategori —", ""));
        for (const cat of payload.categories || [])
        {
          catSelect.append(new Option(cat.name, cat.slug));
        }
        catSelect.value = draft.categorySlug;
        catSelect.addEventListener("change", () =>
        {
          draft.categorySlug = catSelect.value;
        });
        catField.append(catLabel, catSelect);
        destGrid.append(catField);
      }

      // Image source section
      const imgGrid = node("div", "product-fields");
      const srcField = node("div", "product-field");
      const srcLabel = node("label", "", "Sumber visual kartu");
      srcLabel.htmlFor = "offer-image-source";
      const srcSelect = node("select");
      srcSelect.id = "offer-image-source";
      for (const [value, label] of IMAGE_SOURCE_LABELS)
      {
        const option = new Option(label, value);
        if (value === "OTOMATIS_PRODUK" && draft.destinationType !== "PRODUK")
        {
          option.disabled = true;
        }
        srcSelect.append(option);
      }
      srcSelect.value = draft.imageSource;
      srcSelect.addEventListener("change", () =>
      {
        draft.imageSource = srcSelect.value;
        draw();
      });
      srcField.append(srcLabel, srcSelect);
      imgGrid.append(srcField);

      if (draft.imageSource === "BAWAAN")
      {
        const builtField = node("div", "product-field");
        const builtLabel = node("label", "", "Pilih ilustrasi bawaan RylVa");
        builtLabel.htmlFor = "offer-builtin-image";
        const builtSelect = node("select");
        builtSelect.id = "offer-builtin-image";
        for (const img of payload.builtinImages || [])
        {
          builtSelect.append(new Option(img.label, img.key));
        }
        builtSelect.value = draft.builtinImage || "promo-kit.webp";
        builtSelect.addEventListener("change", () =>
        {
          draft.builtinImage = builtSelect.value;
          updatePreview();
        });
        builtField.append(builtLabel, builtSelect);
        imgGrid.append(builtField);
      }
      else if (draft.imageSource === "UNGGAHAN")
      {
        const upField = node("div", "product-field");
        const upLabel = node("label", "", "Unggah foto kartu (JPG/PNG/WebP, maks 5 MB)");
        upLabel.htmlFor = "offer-custom-upload";
        const upInput = node("input");
        upInput.id = "offer-custom-upload";
        upInput.type = "file";
        upInput.accept = "image/jpeg,image/png,image/webp";
        upInput.disabled = payload.imageUploadAvailable === false || busy;
        upInput.addEventListener("change", () =>
        {
          if (upInput.files?.[0])
          {
            handleUpload(upInput.files[0]);
          }
        });
        upField.append(upLabel, upInput);
        if (payload.imageUploadAvailable === false)
        {
          upField.append(node("small", "product-field-error",
            "Ekstensi GD/WebP belum aktif di server. Gunakan Otomatis dari produk atau Ilustrasi bawaan RylVa."));
        }
        if (uploadStatus)
        {
          upField.append(node("small", "product-help", uploadStatus));
        }
        if (uploadError)
        {
          upField.append(node("small", "product-field-error", uploadError));
        }
        imgGrid.append(upField);
      }

      imgGrid.append(
        textField("offer-alt", "Teks alternatif gambar (alt SEO, opsional)", draft.imageAlt, 150, (v) => draft.imageAlt = v, false,
          "Contoh: Paket berkebun pemula RylVa Green")
      );

      // Schedule & ordering section
      const schedGrid = node("div", "product-fields");
      const startBox = node("div", "product-field");
      const startLbl = node("label", "", "Mulai tayang kartu (WIB, opsional)");
      startLbl.htmlFor = "offer-start";
      startInput = node("input");
      startInput.id = "offer-start";
      startInput.type = "date";
      startInput.value = draft.publishStart;
      startInput.addEventListener("input", () =>
      {
        draft.publishStart = startInput.value;
        updatePreview();
      });
      startBox.append(startLbl, startInput);

      const endBox = node("div", "product-field");
      const endLbl = node("label", "", "Akhir tayang kartu (WIB, opsional)");
      endLbl.htmlFor = "offer-end";
      endInput = node("input");
      endInput.id = "offer-end";
      endInput.type = "date";
      endInput.value = draft.publishEnd;
      endInput.addEventListener("input", () =>
      {
        draft.publishEnd = endInput.value;
        updatePreview();
      });
      endBox.append(endLbl, endInput);

      const posBox = node("div", "product-field");
      const posLbl = node("label", "", "Urutan tampil (1–999)");
      posLbl.htmlFor = "offer-position";
      const posInput = node("input");
      posInput.id = "offer-position";
      posInput.type = "number";
      posInput.min = "1";
      posInput.max = "999";
      posInput.value = String(draft.position);
      posInput.addEventListener("input", () => draft.position = Number(posInput.value) || 1);
      posBox.append(posLbl, posInput);

      const statusBox = node("div", "product-field");
      const statusLbl = node("label", "", "Status kartu promo");
      statusLbl.htmlFor = "offer-active";
      const statusSelect = node("select");
      statusSelect.id = "offer-active";
      statusSelect.append(new Option("Aktif (tayang sesuai jadwal)", "true"), new Option("Nonaktif (disembunyikan)", "false"));
      statusSelect.value = String(Boolean(draft.active));
      statusSelect.addEventListener("change", () => draft.active = statusSelect.value === "true");
      statusBox.append(statusLbl, statusSelect);

      schedGrid.append(startBox, endBox, posBox, statusBox);

      const presetRow = node("div", "offers-preset-row");
      for (const [label, days] of [["Tayang 30 hari", 30], ["Musiman 3 bulan", 90], ["Permanen", 0]])
      {
        const btn = node("button", "queue-button", label);
        btn.type = "button";
        btn.addEventListener("click", () =>
        {
          if (days === 0)
          {
            draft.publishStart = "";
            draft.publishEnd = "";
          }
          else
          {
            const range = addDaysWib(days);
            draft.publishStart = range.start;
            draft.publishEnd = range.end;
          }
          startInput.value = draft.publishStart;
          endInput.value = draft.publishEnd;
          updatePreview();
        });
        presetRow.append(btn);
      }

      const reasonField = textField("offer-reason", "Alasan perubahan untuk audit (wajib, 5–500 karakter)", draft.reason, 500,
        (v) => draft.reason = v, true, "Contoh: Menyiapkan promo paket musim gugur 3 bulan.");

      const footer = node("div", "work-form-footer");
      const cancelBtn = node("button", "queue-button", cancelLabel);
      cancelBtn.type = "button";
      cancelBtn.addEventListener("click", () => onCancel?.());
      const saveBtn = node("button", "queue-button queue-button--primary", draft.id ? "Simpan perubahan" : "Simpan kartu promo");
      saveBtn.type = "submit";
      saveBtn.id = "save-offer-button";
      saveBtn.disabled = busy;
      footer.append(cancelBtn, saveBtn);

      form.append(formTitle, errorBox, copyGrid, themeFieldset, destGrid, imgGrid, schedGrid, presetRow, reasonField, footer);
      form.addEventListener("submit", (event) =>
      {
        event.preventDefault();
        saveDraft(errorBox);
      });

      const aside = node("aside", "offers-preview-aside");
      aside.append(
        node("h3", "", "Pratinjau langsung di Beranda"),
        node("p", "product-help", "Bingkai kotak editorial terkunci agar Beranda selalu proporsional (1–3 kartu). Periode terbatas dan harga produk otomatis tampil pada mode 1–2 kartu aktif."),
        previewStatusTags,
        previewHolder
      );
      renderProductStatusStrip();
      updatePreview();

      wrapper.append(form, aside);
      host.replaceChildren(wrapper);
    }

    draw();
  }

  async function load(container, context)
  {
    if (!container)
    {
      return;
    }
    const view = window.RylvaProductsCatalogView;
    let payload = null;
    let draft = null;

    async function refresh()
    {
      container.replaceChildren(node("p", "product-help", "Memuat kartu promo beranda…"));
      try
      {
        payload = await context.client.request("/api/staff/home-offers");
        if (!container.isConnected)
        {
          return;
        }
        render();
      }
      catch (error)
      {
        if (!container.isConnected)
        {
          return;
        }
        const errBox = node("div", "product-empty offers-empty-box");
        const retry = node("button", "queue-button", "Coba lagi");
        retry.type = "button";
        retry.addEventListener("click", () => refresh());
        errBox.append(node("h2", "", "Kartu promo belum dapat dimuat"), node("p", "", error.message), retry);
        container.replaceChildren(errBox);
      }
    }

    function startNewDraft()
    {
      draft = makeNewDraft(payload);
      render();
    }

    function startEditDraft(item)
    {
      draft = makeEditDraft(item, context);
      render();
    }

    async function deleteItem(item)
    {
      const reason = prompt(`Hapus kartu promo "${item.title}"? Masukkan alasan audit (minimal 5 karakter):`, "Menghapus kartu promo yang sudah tidak digunakan.");
      if (!reason || reason.trim().length < 5)
      {
        return;
      }
      try
      {
        await context.client.request("/api/staff/home-offers/delete", {
          id: item.id,
          reason: reason.trim()
        });
        context.message("Kartu promo beranda telah dihapus.");
        await refresh();
      }
      catch (error)
      {
        context.message(error.message, true);
      }
    }

    function render()
    {
      if (!payload)
      {
        return;
      }
      if (draft)
      {
        renderOfferEditorSurface({
          host: container,
          payload,
          draft,
          context,
          onCancel: () =>
          {
            draft = null;
            render();
          },
          onSaved: async () =>
          {
            draft = null;
            context.message("Kartu promo beranda berhasil disimpan dan dicatat dalam audit.");
            await refresh();
          }
        });
        return;
      }

      const header = node("div", "product-section-heading");
      const headingCopy = node("div");
      const title = node("h2", "", "Kartu Promo Beranda");
      title.id = "offers-title";
      headingCopy.append(
        title,
        node("p", "", "Kelola maksimal 3 kartu penawaran dinamis di Beranda dengan 6 tema warna terkurasi atau warna kustom dan jadwal tayang otomatis.")
      );
      const addBtn = node("button", "queue-button queue-button--primary", "Tambah kartu promo");
      addBtn.type = "button";
      addBtn.id = "add-offer-button";
      addBtn.addEventListener("click", startNewDraft);
      header.append(headingCopy, addBtn);

      const list = node("div", "offers-admin-list");
      const items = payload.items || [];
      const liveCount = items.filter((item) => item.isShownOnHome).length;
      const summary = node("p", "product-help",
        liveCount > 0
          ? `${liveCount} dari maksimal ${payload.maxLiveCards} slot kartu promo saat ini tayang di Beranda.`
          : "Belum ada kartu promo aktif. Bagian kartu promo di Beranda otomatis disembunyikan hingga minimal 1 kartu aktif.");

      if (!items.length)
      {
        const empty = node("div", "product-empty offers-empty-box");
        const emptyAdd = node("button", "queue-button queue-button--primary", "Tambah kartu promo pertama");
        emptyAdd.type = "button";
        emptyAdd.addEventListener("click", startNewDraft);
        empty.append(
          node("h2", "", "Belum ada kartu promo beranda"),
          node("p", "", "Tambahkan kartu promo untuk menyorot produk terbatas, paket/kit berkebun, atau buket kustom di halaman Beranda."),
          emptyAdd
        );
        list.append(empty);
      }
      else
      {
        for (const item of items)
        {
          const statusKey = item.displayStatus === "live" && !item.isShownOnHome ? "queued" : item.displayStatus;
          const statusArgs = STATUS_META[statusKey] || [item.displayStatus, "neutral", "info"];
          const card = node("article", "offers-admin-item");
          const thumbWrap = node("div", "offers-admin-thumb home-offer--" + (item.theme || "sage").replace(/_/g, "-"));
          if (item.theme === "custom" && item.customColors)
          {
            applyCustomStyle(thumbWrap, item.customColors.bg, item.customColors.accent, item.customColors.text);
          }
          const thumb = node("img");
          thumb.src = physicalUrl(item.imageUrl);
          thumb.alt = item.imageAlt || item.title;
          thumbWrap.append(thumb);

          const body = node("div", "offers-admin-body");
          const top = node("div", "offers-admin-top");
          const titleWrap = node("div");
          titleWrap.append(
            node("span", "offers-admin-kicker", `#${item.position} · ${item.badge}`),
            node("h3", "", item.title)
          );
          const badgeGroup = node("div", "offers-admin-badges");
          if (item.isLimitedProduct || item.publishStart || item.publishEnd)
          {
            badgeGroup.append(node("span", "offers-tag offers-tag--limited",
              item.productPromoLabel ? `Terbatas · ${item.productPromoLabel}` : "Terbatas"));
          }
          if (item.theme === "custom")
          {
            badgeGroup.append(node("span", "offers-tag offers-tag--custom", "Warna Kustom"));
          }
          badgeGroup.append(view.badge(...statusArgs));
          top.append(titleWrap, badgeGroup);

          const meta = node("p", "product-movement-meta",
            `${item.targetLabel || item.destinationType} · ${formatSchedule(item.publishStart, item.publishEnd)}`);
          body.append(top, node("p", "", item.description), meta);

          const actions = node("div", "offers-admin-actions");
          const editBtn = node("button", "queue-button", "Edit");
          editBtn.type = "button";
          editBtn.dataset.offerEdit = item.id;
          editBtn.addEventListener("click", () => startEditDraft(item));

          const delBtn = node("button", "queue-button", "Hapus");
          delBtn.type = "button";
          delBtn.dataset.offerDelete = item.id;
          delBtn.addEventListener("click", () => deleteItem(item));

          actions.append(editBtn, delBtn);
          card.append(thumbWrap, body, actions);
          list.append(card);
        }
      }

      container.replaceChildren(header, summary, list);
    }

    await refresh();
  }

  async function openQuickModal(options)
  {
    const {
      product,
      existingOffer = null,
      scheduleDraft = null,
      client,
      imageUrl,
      message,
      onSaved
    } = options;

    let dialog = document.getElementById("offers-quick-dialog");
    if (!dialog)
    {
      dialog = node("dialog", "offers-quick-dialog");
      dialog.id = "offers-quick-dialog";
      dialog.setAttribute("aria-label", "Kelola Kartu Promo Beranda");
      document.body.append(dialog);
    }
    const body = node("div", "offers-quick-dialog-body");
    body.append(node("p", "product-help", "Memuat editor kartu promo…"));
    dialog.replaceChildren(body);
    if (!dialog.open)
    {
      dialog.showModal();
    }

    try
    {
      const payload = await client.request("/api/staff/home-offers");
      const linkedOffer = existingOffer
        ? (payload.items || []).find((item) => String(item.id) === String(existingOffer.id)) || existingOffer
        : (payload.items || []).find((item) => item.destinationType === "PRODUK" && String(item.productId) === String(product.id)) || null;

      const isLimitedNow = Boolean(scheduleDraft?.publishStart || scheduleDraft?.publishEnd);
      const draft = linkedOffer
        ? makeEditDraft(linkedOffer, { imageUrl })
        : makeNewDraft(payload, {
          productId: String(product.id),
          destinationType: "PRODUK",
          imageSource: "OTOMATIS_PRODUK",
          badge: (scheduleDraft?.promoLabel || "").trim() || (isLimitedNow ? "Edisi Terbatas" : "Penawaran Spesial"),
          title: (product.name || "").slice(0, 80),
          description: (product.description || "").trim().slice(0, 160) || `Penawaran menarik untuk ${product.name}.`,
          ctaText: "Lihat Produk",
          publishStart: scheduleDraft?.publishStart || "",
          publishEnd: scheduleDraft?.publishEnd || "",
          reason: `Membuat kartu promo Beranda untuk produk ${product.name}.`
        });

      renderOfferEditorSurface({
        host: body,
        payload,
        draft,
        context: { client, imageUrl, message },
        lockedProductId: String(product.id),
        productScheduleOverride: scheduleDraft,
        cancelLabel: "Tutup",
        backLabel: "Tutup",
        onCancel: () => dialog.close(),
        onSaved: async (result) =>
        {
          dialog.close();
          message?.("Kartu promo Beranda untuk produk ini berhasil disimpan.");
          await onSaved?.(result);
        }
      });
    }
    catch (error)
    {
      const errBox = node("div", "product-empty offers-empty-box");
      const closeBtn = node("button", "queue-button", "Tutup");
      closeBtn.type = "button";
      closeBtn.addEventListener("click", () => dialog.close());
      errBox.append(node("h2", "", "Editor kartu promo belum dapat dibuka"), node("p", "", error.message), closeBtn);
      body.replaceChildren(errBox);
    }
  }

  return { load, openQuickModal, formatSchedule };
})();
