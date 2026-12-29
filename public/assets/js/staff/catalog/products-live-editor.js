"use strict";

// The approved editor owns the markup. This adapter translates database records and commands.
let catalogState = { mode: "view" };
let productDraft = null;
let productTask = null;
let productDirty = false;
let productSaving = false;
let productSequence = 0;
const catalogObjectUrls = new Set();
let catalogEditorContext = null;

function pNode(tag, className = "", text = "")
{
  return window.RylvaProductsCatalogView.node(tag, className, text);
}

function pIcon(name)
{
  return window.RylvaProductsCatalogView.icon(name);
}

function pButton(label, action, primary = false, values = {})
{
  const button = pNode("button", primary ? "queue-button queue-button--primary" : "queue-button", label);
  button.type = "button";
  button.dataset.action = action;
  Object.assign(button.dataset, values);
  return button;
}

function pNote(text, warning = false)
{
  const note = pNode("p", "product-note" + (warning ? " product-note--warning" : ""));
  note.append(pIcon(warning ? "alert" : "info"), pNode("span", "", text));
  return note;
}

function findCatalogVariant(id)
{
  const product = productTask?.receipt?.product || catalogEditorContext?.base;
  const variant = product?.variants.find((item) => item.id === id);
  return variant ? { product, variant } : null;
}

function catalogVariantReferenced(id)
{
  const stock = findCatalogVariant(id)?.variant.liveStock;
  return Boolean(stock?.balance || stock?.reserved || stock?.reservedQuantity);
}

function catalogStock(variant, locationId = catalogState.location)
{
  if (productTask?.receipt)
  {
    const row = variant.stockByLocation?.find((item) => String(item.locationId) === locationId);
    const balance = Number(row?.balance || 0);
    const reserved = Number(row?.reserved || 0);
    return { balance, reserved, available: Math.max(0, balance - reserved) };
  }
  const stock = variant.liveStock;
  return stock?.locations?.find((location) => String(location.locationId) === String(locationId))
    || { balance: stock?.balance || 0, reserved: stock?.reserved || 0, available: stock?.available || 0 };
}

function catalogFacts(entries)
{
  return window.RylvaProductsCatalogView.facts(entries);
}

function catalogStockBadge(variant)
{
  const available = catalogStock(variant).available;
  return window.RylvaProductsCatalogView.badge(available ? `${available} ${variant.unit}` : "Habis",
    available ? "neutral" : "critical", available ? "box" : "alert");
}

function productDate(date)
{
  return date ? new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeZone: "Asia/Jakarta" })
    .format(new Date(date + "T12:00:00+07:00")) : "tanpa kedaluwarsa";
}

function catalogFeedback(message, error = false)
{
  catalogEditorContext?.message(message, error);
}

function catalogPublishingLink(product)
{
  return window.RylvaProductsLiveEditor.previewLink(product);
}

window.RylvaProductsLiveEditor = (() =>
{
  const typeCodes = {
    plant: "TANAMAN_HIAS", florist: "PRODUK_STANDAR", customBouquet: "BUKET_KUSTOM", pot: "PERLENGKAPAN_BERKEBUN",
    media: "BENIH_DAN_PUPUK", soil: "BENIH_DAN_PUPUK", fertilizer: "BENIH_DAN_PUPUK",
    tool: "PERLENGKAPAN_BERKEBUN", seed: "BENIH_DAN_PUPUK", decor: "PRODUK_STANDAR", kit: "PAKET_BERKEBUN"
  };
  const typeNames = {
    TANAMAN_HIAS: "plant", PRODUK_STANDAR: "decor", PERLENGKAPAN_BERKEBUN: "tool",
    BENIH_DAN_PUPUK: "seed", PAKET_BERKEBUN: "kit", BUKET_KUSTOM: "customBouquet"
  };
  const unitNames = { KILOGRAM: "kg", MILILITER: "ml" };
  const unitCodes = { kg: "KILOGRAM", ml: "MILILITER" };
  const icons = { PENYIRAMAN: "water", CAHAYA_MATAHARI: "sun", KELEMBAPAN: "water", MEDIA_DAN_PUPUK: "beginner",
    RAMAH_HEWAN: "pets", PERINGATAN_TOKSIK: "pets", COCOK_PEMULA: "beginner", TIPS_KESEGARAN_BUKET: "water", INFO_UMUM: "beginner" };
  const iconCodes = { water: "PENYIRAMAN", sun: "CAHAYA_MATAHARI", pets: "PERINGATAN_TOKSIK", beginner: "INFO_UMUM" };
  let uploadInProgress = false;

  function wibDate(value)
  {
    return value ? new Date(Date.parse(value) + 7 * 3600000).toISOString().slice(0, 10) : "";
  }

  function wireDate(value, original, end = false)
  {
    if (!value)
    {
      return null;
    }
    return value === wibDate(original) ? original
      : new Date(value + (end ? "T23:59:59+07:00" : "T00:00:00+07:00")).toISOString().replace(".000Z", "Z");
  }

  function editorVariant(value, parent, id)
  {
    return {
      ...blankCatalogVariant(), id, name: value === parent ? "Varian utama" : value.name, sku: value.sku,
      price: value.price, unit: unitNames[value.unit] || value.unit.toLowerCase(),
      weight: value.weight, length: value.length / 10, width: value.width / 10, height: value.height / 10,
      salePrice: value.salePrice ?? 0, saleStart: wibDate(value.saleStart), saleEnd: wibDate(value.saleEnd),
      active: value === parent || value.active, batchTracked: parent.batchRequired, liveStock: value.stock,
      liveAttributes: value.attributes && value !== parent ? structuredClone(value.attributes) : [], saved: value,
      primarySku: value !== parent && value.sku === parent.sku
    };
  }

  function toEditorAttribute(value)
  {
    const definition = catalogEditorContext.metadata.attributes.find((item) => String(item.id) === String(value.attributeId));
    return {
      name: String(value.attributeId),
      value: definition?.tipe_data_atribut === "PILIHAN_GANDA" ? value.optionIds.map(String)
        : String(value.optionIds[0] ?? value.text ?? value.number ?? value.boolean ?? "")
    };
  }

  function open(context)
  {
    const current = context.current;
    catalogEditorContext = { ...context, key: crypto.randomUUID().slice(0, 8) };
    catalogState.mode = current ? "edit" : "new";
    productDraft = null;
    productDirty = false;
    const draft = newCatalogDraft();
    if (current)
    {
      const legacyCare = current.care?.trim()
        ? [{ title: "Perawatan dan penggunaan", text: current.care, icon: "CAHAYA_MATAHARI", open: true }] : [];
      Object.assign(draft,
      {
        id: "db-product-" + current.id,
        name: current.name, type: typeNames[current.type] || "decor", brand: current.brand || "",
        description: current.description || "", categories: current.categoryIds.map(String),
        primaryCategory: String(current.primaryCategory), attributes: current.attributes.map(toEditorAttribute),
        handling: current.handling === "MUDAH_LAYU" ? "perishable" : "durable",
        status: current.active ? "active" : "inactive", shippingNote: current.completeness || "",
        publishStart: wibDate(current.publishStart),
        publishEnd: wibDate(current.publishEnd),
        promoLabel: current.promoLabel || "",
        stockMode: current.stockPolicy === "STOK_DARI_KOMPONEN" ? "components" : "independent",
        photos: current.images.map((image) => ({ ...image, url: context.imageUrl(image.key) })),
        careSections: (current.careSections?.length ? current.careSections : legacyCare).map((section) =>
          ({ ...section, savedIcon: section.icon, icon: icons[section.icon] || "beginner" })),
        variants: current.hasVariants ? current.variants.map((variant) => editorVariant(variant, current, "db-variant-" + variant.id))
          : [editorVariant(current, current, "db-primary-" + current.id)]
      });
    }
    draft.variantOptions = (current?.variants[0]?.attributes || []).slice(0, 2).map(({ attributeId }) =>
      ({ attributeId: String(attributeId), optionIds: [] }));
    draft.careSections ||= [];
    draft.skuName = "";
    draft.skuSuffix = "";
    catalogEditorContext.base = structuredClone(draft);
    productDraft = draft;
    renderProductEditor();
  }

  function categories()
  {
    return catalogEditorContext.metadata.categories.map((item) =>
      ({ id: String(item.id), name: item.name, active: item.status === "AKTIF" }));
  }

  function attributeRow(attribute, index)
  {
    const definitions = catalogEditorContext.metadata.attributes;
    const item = definitions.find((definition) => String(definition.id) === attribute.name);
    const field = "attribute-" + index;
    const selector = productField(field + "-name", "Atribut", "select", attribute.name,
    {
      choices: [["", "Pilih atribut"], ...definitions.filter((definition) => definition.status_aktif === "AKTIF" || definition === item)
        .map((definition) => [String(definition.id), definition.nama_atribut])],
      searchable: true,
      change: (event) =>
      {
        if (attribute.name !== event.target.value)
        {
          attribute.name = event.target.value;
          attribute.value = "";
          markProductDirty();
          refreshProductEditor();
        }
      }
    });
    const options = { disabled: !item, bind: (value) => attribute.value = value, maxLength: 255 };
    let value = attribute.value;
    let type = "text";
    if (item?.tipe_data_atribut.startsWith("PILIHAN_"))
    {
      type = "select";
      options.multiple = item.tipe_data_atribut === "PILIHAN_GANDA";
      options.searchable = !options.multiple;
      value = options.multiple && !Array.isArray(value) ? [] : value;
      options.choices = item.options.filter((option) => option.status_aktif === "AKTIF" || (options.multiple
        ? value.includes(String(option.id)) : value === String(option.id)))
        .map((option) => [String(option.id), option.nilai_tampil_pilihan]);
      if (!options.multiple)
      {
        options.choices.unshift(["", "Pilih nilai"]);
      }
    }
    else if (item?.tipe_data_atribut === "BOOLEAN")
    {
      type = "select";
      options.choices = [["", "Pilih nilai"], ["true", "Ya"], ["false", "Tidak"]];
    }
    else if (item?.tipe_data_atribut.startsWith("ANGKA_"))
    {
      type = "number";
      options.preserveEmpty = true;
      options.step = item.tipe_data_atribut === "ANGKA_BULAT" ? "1" : "0.01";
    }
    const row = pNode("div", "product-attribute-row");
    row.append(selector, productField(field + "-value", "Nilai", type, value, options), pButton("Hapus", "remove-attribute", false, { index }));
    return row;
  }

  function readAttributes()
  {
    return productDraft.attributes.map((attribute) =>
    {
      const definition = catalogEditorContext.metadata.attributes.find((item) => String(item.id) === attribute.name);
      if (!definition || String(attribute.value).trim() === "")
      {
        throw new Error("Lengkapi atribut dan nilainya, atau hapus baris atribut yang kosong.");
      }
      const result = { attributeId: attribute.name, optionIds: [] };
      switch (definition.tipe_data_atribut)
      {
        case "PILIHAN_TUNGGAL": result.optionIds = [attribute.value]; break;
        case "PILIHAN_GANDA": result.optionIds = attribute.value; break;
        case "BOOLEAN": result.boolean = attribute.value === "true"; break;
        case "ANGKA_BULAT":
        case "ANGKA_DESIMAL": result.number = String(attribute.value); break;
        default: result.text = attribute.value;
      }
      return result;
    });
  }

  function variantDefinitions()
  {
    return catalogEditorContext.metadata.attributes.filter((item) =>
      item.status_aktif === "AKTIF" && Number(item.dapat_menjadi_pembeda_varian) === 1
      && item.tipe_data_atribut === "PILIHAN_TUNGGAL" && item.options.some((option) => option.status_aktif === "AKTIF"));
  }

  function combinationFields(index)
  {
    productDraft.variantOptions[index] ||= { attributeId: "", optionIds: [] };
    const draft = productDraft.variantOptions[index];
    const otherId = productDraft.variantOptions[1 - index]?.attributeId;
    const definitions = variantDefinitions();
    const current = catalogEditorContext.metadata.attributes.find((item) => String(item.id) === draft.attributeId);
    const options = definitions.includes(current) ? current.options.filter((item) => item.status_aktif === "AKTIF") : [];
    const locked = Boolean(catalogEditorContext.current?.variants[0]?.attributes.length);
    const attributeChoices = locked ? (current ? [[draft.attributeId, current.nama_atribut]] : [])
      : definitions.filter((item) => String(item.id) !== otherId).map((item) => [String(item.id), item.nama_atribut]);
    const field = `option-${index}`;
    const attribute = productField(field + "-name", index === 0 ? "Pilihan pertama" : "Pilihan kedua (opsional)",
      "select", draft.attributeId,
    {
      searchable: true,
      disabled: locked || !attributeChoices.length,
      choices: [["", index === 0 ? "Pilih pembeda" : "Tanpa pembeda kedua"], ...attributeChoices],
      help: index === 0 && !definitions.length ? "Aktifkan pembeda dengan pilihan aktif di Kategori & Atribut." : "",
      change: (event) =>
      {
        if (draft.attributeId !== event.target.value)
        {
          draft.attributeId = event.target.value;
          draft.optionIds = [];
          refreshProductEditor();
        }
      }
    });
    const available = options.filter((item) => !draft.optionIds.includes(String(item.id)));
    const values = productField(field + "-values", current ? `Nilai ${current.nama_atribut}` : "Nilai pilihan", "select", "",
    {
      searchable: true,
      disabled: !available.length,
      choices: [["", !current ? "Pilih pembeda dahulu" : options.length && !available.length ? "Semua nilai dipilih" : "Pilih nilai"],
        ...available.map((item) => [String(item.id), item.nilai_tampil_pilihan])],
      help: current && !options.length ? "Aktifkan pembeda dan nilainya di Kategori & Atribut." : "",
      change: (event) =>
      {
        if (available.some((item) => String(item.id) === event.target.value))
        {
          draft.optionIds.push(event.target.value);
          refreshProductEditor();
          if (available.length === 1)
          {
            document.getElementById("product-" + field + "-values").parentElement
              .querySelector(".product-combination-values li:last-child button").focus({ preventScroll: true });
          }
        }
      }
    });
    values.querySelector("option").disabled = true;

    if (draft.optionIds.length)
    {
      const list = pNode("ul", "product-combination-values");
      list.setAttribute("aria-label", "Nilai yang dipilih");
      for (const id of draft.optionIds)
      {
        const label = options.find((item) => String(item.id) === id)?.nilai_tampil_pilihan || id;
        const entry = pNode("li");
        const remove = pNode("button", "queue-button", label);
        remove.type = "button";
        remove.setAttribute("aria-label", "Hapus pilihan " + label);
        remove.append(pIcon("close"));
        remove.addEventListener("click", () =>
        {
          draft.optionIds = draft.optionIds.filter((optionId) => optionId !== id);
          markProductDirty();
          refreshProductEditor();
          window.adminControls?.enhanceSelects();
          const select = document.getElementById("product-" + field + "-values");
          (window.adminControls?.getControl(select) || select).focus({ preventScroll: true });
        });
        entry.append(remove);
        list.append(entry);
      }
      values.append(list);
    }
    const row = pNode("div", "product-fields");
    row.append(attribute, values);
    return row;
  }

  function addCombinations()
  {
    const selections = productDraft.variantOptions.filter(({ attributeId }) => attributeId);
    const definitions = variantDefinitions();
    const dimensions = selections.map(({ attributeId, optionIds }) =>
    {
      const definition = definitions.find((item) => String(item.id) === attributeId);
      return optionIds.map((id) =>
      {
        const option = definition?.options.find((item) => String(item.id) === id && item.status_aktif === "AKTIF");
        return option && {
          label: `${definition.nama_atribut}: ${option.nilai_tampil_pilihan}`,
          attribute: { attributeId: definition.id, optionIds: [option.id] }
        };
      });
    });
    if (!productDraft.variantOptions[0]?.attributeId || dimensions.some((options) => !options.length || options.some((item) => !item)))
    {
      return { message: "Pilih pembeda pertama dan minimal satu nilai aktif untuk setiap pembeda.", error: true };
    }
    if (dimensions.reduce((count, options) => count * options.length, 1) > 30)
    {
      return { message: "Pilih nilai yang menghasilkan maksimal 30 kombinasi sekali tambah.", error: true };
    }
    const rows = dimensions.reduce((combinations, options) =>
      combinations.flatMap((row) => options.map((option) => [...row, option])), [[]]);

    const [first] = productDraft.variants;
    const original = productDraft.variants.length === 1 && !first.liveAttributes?.length ? first : null;
    const current = catalogEditorContext.current;
    const preservePrimarySku = Boolean(original?.saved && !current?.hasVariants
      && (current?.primarySkuConversionRequired || catalogVariantReferenced(original.id)));
    if (preservePrimarySku && findCatalogVariant(original.id)?.variant.liveStock?.reserved > 0)
    {
      return {
        message: "SKU utama memiliki reservasi aktif. Periksa tab Stok & reservasi, lalu selesaikan pesanan terkait sebelum konversi.",
        error: true
      };
    }
    if (preservePrimarySku)
    {
      if (original.batchTracked || current.stockPolicy !== "BUKAN_PAKET" || current.type === "BUKET_KUSTOM")
      {
        return { message: "Konversi SKU utama tersedia untuk produk jual biasa tanpa pelacakan batch.", error: true };
      }
      if (rows.length < 2)
      {
        return { message: "Pilih ukuran untuk SKU lama terlebih dahulu, lalu pilih minimal satu ukuran baru.", error: true };
      }
    }

    const existing = original ? [] : productDraft.variants;
    const attributeKey = (attributes) => attributes.map(({ attributeId }) => String(attributeId)).sort().join(",");
    const combinationKey = (attributes) => attributes.map(({ attributeId, optionIds }) => `${attributeId}:${optionIds[0]}`).sort().join(",");
    const expected = attributeKey(rows[0].map(({ attribute }) => attribute));
    if (existing.some((variant) => attributeKey(variant.liveAttributes || []) !== expected))
    {
      return { message: "Pakai kelompok pembeda yang sama dengan varian yang sudah ada.", error: true };
    }

    const used = new Set(existing.map((variant) => combinationKey(variant.liveAttributes)));
    const added = [];
    for (const row of rows)
    {
      const attributes = row.map(({ attribute }) => attribute);
      const code = combinationKey(attributes);
      if (used.has(code))
      {
        continue;
      }
      const next = blankCatalogVariant();
      next.name = row.map(({ label }) => label).join(", ");
      next.liveAttributes = attributes;
      if (original && added.length === 0)
      {
        const { price, unit, weight, length, width, height, active, salePrice, saleStart, saleEnd } = original;
        Object.assign(next, {
          price, weight, length, width, height, active, salePrice, saleStart, saleEnd,
          unit: preservePrimarySku ? (unitNames[current.unit] || current.unit.toLowerCase()) : unit,
          sku: preservePrimarySku || !original.saved ? original.sku : "",
          primarySku: preservePrimarySku
        });
        if (preservePrimarySku)
        {
          productDraft.primarySkuSize = next.name;
          productDraft.primarySkuConfirmed = false;
        }
      }
      added.push(next);
      used.add(code);
    }
    if (!added.length)
    {
      return { message: "Kombinasi yang dipilih sudah ada di daftar varian." };
    }
    productDraft.variants = [...existing, ...added];
    return { variantId: added[0].id };
  }

  function readSku(variant)
  {
    const saved = variant.saved;
    const discount = variant.salePrice > 0;
    return {
      sku: variant.sku.trim(), name: variant.name, unit: unitCodes[variant.unit] || variant.unit.toUpperCase(),
      price: Number(variant.price), weight: Number(variant.weight),
      length: Math.round(variant.length * 10), width: Math.round(variant.width * 10), height: Math.round(variant.height * 10),
      lowStock: saved?.lowStock ?? 5, active: variant.active,
      salePrice: discount ? variant.salePrice : null,
      saleStart: discount ? wireDate(variant.saleStart, saved?.saleStart) : null,
      saleEnd: discount ? wireDate(variant.saleEnd, saved?.saleEnd, true) : null
    };
  }

  function input()
  {
    const { current, key, base } = catalogEditorContext;
    const draft = productDraft;
    const primary = draft.variants[0];
    const hasVariants = Boolean(current?.hasVariants || draft.variants.length > 1
      || draft.variants.some((variant) => variant.liveAttributes?.length));
    if (draft.variants.some((variant) => variant.components.length))
    {
      throw new Error("Penyimpanan komponen paket belum tersedia di formulir PHP.");
    }
    const variants = hasVariants ? draft.variants.map((variant) =>
    {
      if (!variant.liveAttributes?.length)
      {
        throw new Error("Lengkapi pembeda untuk " + variant.name + " melalui Buat kombinasi varian.");
      }
      return { ...readSku(variant), attributes: variant.liveAttributes,
        ...(variant.id.startsWith("db-variant-") ? { id: variant.saved.id } : {}) };
    }) : [];
    const fields = hasVariants && current
      ? { ...readSku(editorVariant(current, current, "base")), sku: current.sku }
      : { ...readSku(primary), ...(hasVariants ? { sku: "" } : {}) };
    const slugName = draft.name.normalize("NFKD").replace(/[\u0300-\u036f]/g, "").toLowerCase()
      .replace(/[^a-z0-9]+/g, "-").slice(0, 155).replace(/^-+|-+$/g, "") || "produk";
    const result = {
      ...fields, name: draft.name, slug: current?.slug || slugName + "-" + key,
      type: current && draft.type === base.type ? current.type : typeCodes[draft.type],
      handling: draft.handling === "perishable" ? "MUDAH_LAYU" : "TAHAN_LAMA",
      stockPolicy: draft.type !== "kit" ? "BUKAN_PAKET"
        : draft.stockMode === "components" ? "STOK_DARI_KOMPONEN" : "STOK_PAKET_MANDIRI",
      brand: draft.brand, material: current?.material || "", species: current?.species || "", warning: current?.warning || "",
      completeness: draft.shippingNote, description: draft.description, care: current?.care || "",
      publishStart: wireDate(draft.publishStart, current?.publishStart, false),
      publishEnd: wireDate(draft.publishEnd, current?.publishEnd, true),
      promoLabel: (draft.promoLabel || "").trim(),
      categoryIds: draft.categories, primaryCategory: draft.primaryCategory, attributes: readAttributes(), variants,
      hasVariants, batchRequired: primary.batchTracked, active: draft.status === "active" && (hasVariants || primary.active),
      images: draft.photos.map(({ key, alt, proof }) => ({ key, alt, ...(proof ? { proof } : {}) })),
      reason: current ? draft.editReason : "Produk baru dibuat melalui form katalog."
    };
    if (draft.primarySkuSize)
    {
      result.preservePrimarySku = true;
    }
    if (!fields.sku || variants.some((variant) => !variant.sku))
    {
      result.skuName = draft.skuName.trim();
      result.skuSuffix = draft.skuSuffix.trim();
    }
    if (!current && !hasVariants && !fields.sku && primary.name.trim().toLowerCase() !== "varian utama")
    {
      result.skuVariant = primary.name.trim();
    }
    if (JSON.stringify(draft.careSections) !== JSON.stringify(base.careSections))
    {
      result.care = "";
      result.careSections = draft.careSections.map((section, index) => ({
        title: section.title, text: section.text, open: section.open ?? index === 0,
        icon: icons[section.savedIcon] === section.icon ? section.savedIcon : iconCodes[section.icon]
      }));
    }
    if (current)
    {
      Object.assign(result, { id: current.id, expectedVersion: current.version });
    }
    return result;
  }

  async function upload(files)
  {
    if (uploadInProgress || !files.length)
    {
      return;
    }
    if (productDraft.photos.length + files.length > productLimits.photos)
    {
      setPhotoFeedback("", "Maksimal delapan foto per produk.");
      document.getElementById("product-photo-files").value = "";
      return;
    }
    uploadInProgress = true;
    const context = catalogEditorContext;
    const errors = [];
    let uploaded = 0;
    setPhotoFeedback("Mengunggah foto…");
    context.lock(true);
    try
    {
      const configuration = await context.client.loadConfiguration();
      for (const file of files)
      {
        if (!file.size || file.size > productLimits.fileBytes
          || (file.type && !["image/jpeg", "image/png", "image/webp"].includes(file.type)))
        {
          errors.push(`${file.name}: gunakan JPG, PNG, atau WebP maksimal 5 MB.`);
          continue;
        }
        try
        {
          const result = await uploadPhoto(file, configuration.csrfToken);
          const url = URL.createObjectURL(file);
          catalogObjectUrls.add(url);
          productDraft.photos.push({ ...result, url, name: file.name, alt: productDraft.name || "Foto produk" });
          uploaded++;
          markProductDirty();
        }
        catch (error)
        {
          errors.push(`${file.name}: ${error.message}`);
          if (![413, 422].includes(error.status))
          {
            break;
          }
        }
      }
    }
    catch (error)
    {
      errors.push(error.message);
    }
    finally
    {
      uploadInProgress = false;
      setPhotoFeedback(uploaded ? `${uploaded} foto berhasil diunggah.` : "", errors.join(" "));
      refreshProductEditor();
      context.lock(false);
    }
  }

  async function uploadPhoto(file, csrfToken)
  {
    const route = "/api/staff/products/upload";
    const signal = AbortSignal.timeout(35000);
    let response;
    try
    {
      response = await fetch(window.RylvaQueryRouting?.physicalUrl(route) || route,
      {
        method: "POST", credentials: "same-origin", cache: "no-store", body: file, signal,
        headers: { Accept: "application/json", "Content-Type": file.type || "application/octet-stream", "X-CSRF-Token": csrfToken }
      });
    }
    catch
    {
      throw new Error(signal.aborted ? "Unggah foto melewati batas waktu. Pilih kembali foto untuk mencoba lagi."
        : "Koneksi ke server terputus. Pilih kembali foto untuk mencoba lagi.");
    }
    const result = await response.json().catch(() => null);
    if (!response.ok)
    {
      const fallback = response.status === 413 ? "Batas ukuran unggahan hosting tercapai. Coba foto yang lebih kecil."
        : "Foto belum dapat diunggah. Pilih kembali foto untuk mencoba lagi.";
      throw Object.assign(new Error(result?.error?.message || fallback), { status: response.status });
    }
    if (!result?.key || !result?.proof)
    {
      throw new Error("Server belum mengonfirmasi bahwa foto tersimpan. Pilih kembali foto untuk mencoba lagi.");
    }
    return result;
  }

  function setPhotoFeedback(status, error = "")
  {
    catalogEditorContext.photoFeedback = { status, error };
    document.getElementById("product-photo-status").textContent = status;
    document.getElementById("product-photo-error").textContent = error;
  }

  function photoFeedback()
  {
    const available = catalogEditorContext.metadata.imageUploadAvailable !== false;
    return { available, status: "", error: available ? "" : "Fitur pemrosesan foto GD/WebP belum aktif di PHP server.",
      ...catalogEditorContext.photoFeedback };
  }

  async function uploadExample(photo)
  {
    try
    {
      const response = await fetch(new URL(photo.url, location.href));
      if (!response.ok)
      {
        throw new Error("Foto ilustrasi belum dapat dimuat.");
      }
      const file = await response.blob();
      await upload([new File([file], photo.name, { type: file.type })]);
    }
    catch (error)
    {
      setPhotoFeedback("", error.message);
    }
  }

  function previewLink(product)
  {
    const preview = pNode("a", "queue-button product-draft-preview-link", "Pratinjau Draf di Storefront");
    preview.href = "#";
    const note = pNode("span", "product-help product-draft-preview-feedback");
    note.id = "product-draft-preview-feedback";
    note.setAttribute("role", "status");
    preview.setAttribute("aria-describedby", note.id);
    preview.addEventListener("click", (event) =>
    {
      event.preventDefault();
      if (!product.photos.length || !product.variants.length)
      {
        note.textContent = "Tambahkan foto dan varian untuk membuka pratinjau.";
        return;
      }
      try
      {
        const variants = product.variants.filter((variant) => variant.active);
        const selected = variants.length ? variants : product.variants.slice(0, 1);
        const today = wibDate(new Date());
        const display = {
          productId: "staff-draft", slug: "staff-draft", name: product.name.trim() || "Nama produk belum diisi",
          category: categories().filter((category) => product.categories.includes(category.id)).map((category) => category.name).join(", "),
          description: product.description, available: product.status === "active" && Boolean(variants.length),
          sku: selected[0].sku, packaging: product.shippingNote,
          gallery: product.photos.map((photo) => ({ src: photo.url, alt: photo.alt || product.name })),
          care: product.careSections.filter((section) => section.title.trim() && section.text.trim()).map(({ title, icon, text }) => ({ title, icon, text })),
          variants: selected.map((variant) => ({ id: variant.id, name: variant.name, sku: variant.sku, unit: variant.unit,
            price: variant.salePrice > 0 && variant.saleStart <= today && variant.saleEnd >= today
              ? variant.salePrice : variant.price, basePrice: variant.price, stock: variant.liveStock?.available || 0, attributes: [] }))
        };
        window.RylvaCatalogPublishingPreview.openStaffDraft(display);
        note.textContent = "";
      }
      catch (error)
      {
        note.textContent = error.message;
      }
    });
    const actions = pNode("div", "product-draft-preview");
    actions.append(preview, note);
    return actions;
  }

  function submit(event)
  {
    event.preventDefault();
    const draft = productDraft;
    if (!draft.primaryCategory && draft.categories.length === 1)
    {
      draft.primaryCategory = draft.categories[0];
      refreshProductEditor();
    }
    const errors = validateCatalogProduct(draft);
    if (catalogState.mode === "edit" && (draft.editReason.trim().length < 5 || draft.editReason.trim().length > 500))
    {
      errors.push({ field: "editReason", message: "Isi alasan perubahan dengan 5–500 karakter." });
    }
    if (draft.primarySkuSize && (!draft.primarySkuConfirmed || draft.variants.length < 2))
    {
      errors.push({ field: "confirm-primary-sku",
        message: "Sisakan minimal dua varian dan konfirmasikan ukuran untuk SKU lama." });
    }
    const hasVariants = Boolean(catalogEditorContext.current?.hasVariants || draft.variants.length > 1
      || draft.variants.some((variant) => variant.liveAttributes?.length));
    if (draft.type === "customBouquet" && hasVariants)
    {
      errors.push({ field: "type", message: "Buat produk Buket Kustom baru tanpa kombinasi varian. Pilihan pelanggan dikelola dalam resep." });
    }
    if (hasVariants)
    {
      for (const variant of draft.variants.filter((item) => !item.liveAttributes?.length))
      {
        errors.push({ field: "option-0-name", message: `Lengkapi pembeda untuk ${variant.name || "varian"} melalui Buat kombinasi varian.` });
      }
    }
    if (errors.length)
    {
      showProductErrors(document.getElementById("product-editor-form"), errors);
      return;
    }
    return catalogEditorContext.submit(input);
  }

  function scheduleOfferPanel()
  {
    const box = pNode("div", "product-schedule-offer-panel");
    box.id = "product-schedule-offer-panel";
    const head = pNode("div", "product-schedule-offer-head");
    const copy = pNode("div");
    copy.append(
      pNode("h3", "", "Kartu Promo Beranda untuk produk ini"),
      pNode("p", "product-help", "Atur atau perbarui kartu promo Beranda langsung saat mengubah jadwal tayang tanpa kehilangan perubahan produk.")
    );
    head.append(copy);
    box.append(head);

    const current = catalogEditorContext?.current;
    if (!current)
    {
      box.append(pNode("p", "product-help", "Simpan produk ini terlebih dahulu agar dapat ditautkan ke Kartu Promo Beranda."));
      return box;
    }

    const body = pNode("div", "product-schedule-offer-body");
    body.append(pNode("p", "product-help", "Memeriksa kartu promo tertaut…"));
    box.append(body);

    const openModalFor = (offer) =>
    {
      if (!window.RylvaProductsOffersWorkspace?.openQuickModal)
      {
        return;
      }
      window.RylvaProductsOffersWorkspace.openQuickModal({
        product: { ...current, name: productDraft?.name || current.name, description: productDraft?.description || current.description },
        existingOffer: offer,
        scheduleDraft: {
          publishStart: productDraft?.publishStart || "",
          publishEnd: productDraft?.publishEnd || "",
          promoLabel: productDraft?.promoLabel || ""
        },
        client: catalogEditorContext.client,
        imageUrl: catalogEditorContext.imageUrl,
        message: catalogEditorContext.message,
        onSaved: () => refreshLinkedOffers()
      });
    };

    const renderOffersState = (items) =>
    {
      if (!body.isConnected)
      {
        return;
      }
      const linked = (items || []).filter((item) => item.destinationType === "PRODUK" && String(item.productId) === String(current.id));
      body.replaceChildren();
      if (!linked.length)
      {
        const createBtn = pNode("button", "queue-button queue-button--primary", "Buat kartu promo untuk produk ini");
        createBtn.type = "button";
        createBtn.id = "schedule-create-offer-btn";
        createBtn.addEventListener("click", () => openModalFor(null));
        body.append(
          pNode("p", "product-help", "Belum ada kartu promo Beranda yang menautkan produk ini."),
          createBtn
        );
        return;
      }
      for (const item of linked)
      {
        const row = pNode("div", "product-schedule-offer-row");
        const info = pNode("div");
        const badges = pNode("div", "offers-tag-row");
        badges.append(pNode("span", "offers-tag " + (item.isShownOnHome ? "offers-tag--live" : "offers-tag--permanent"),
          item.isShownOnHome ? "Tayang di Beranda" : (item.active ? "Aktif / Terjadwal" : "Nonaktif")));
        if (item.isLimitedProduct || productDraft?.publishStart || productDraft?.publishEnd || item.publishStart || item.publishEnd)
        {
          badges.append(pNode("span", "offers-tag offers-tag--limited", "Terbatas"));
        }
        if (item.theme === "custom")
        {
          badges.append(pNode("span", "offers-tag offers-tag--custom", "Warna Kustom"));
        }
        const schedText = window.RylvaProductsOffersWorkspace?.formatSchedule
          ? window.RylvaProductsOffersWorkspace.formatSchedule(item.publishStart, item.publishEnd)
          : "";
        info.append(
          badges,
          pNode("strong", "", `${item.badge} — ${item.title}`),
          pNode("p", "product-help", `Jadwal kartu: ${schedText}`)
        );
        const editBtn = pNode("button", "queue-button", "Edit kartu promo");
        editBtn.type = "button";
        editBtn.dataset.scheduleEditOffer = item.id;
        editBtn.addEventListener("click", () => openModalFor(item));
        row.append(info, editBtn);
        body.append(row);
      }
    };

    const refreshLinkedOffers = async () =>
    {
      try
      {
        const data = await catalogEditorContext.client.request("/api/staff/home-offers");
        catalogEditorContext.linkedOffersCache = data.items || [];
        renderOffersState(catalogEditorContext.linkedOffersCache);
      }
      catch
      {
        if (body.isConnected)
        {
          body.replaceChildren(pNode("p", "product-help", "Status kartu promo belum dapat dimuat saat ini."));
        }
      }
    };

    if (Array.isArray(catalogEditorContext.linkedOffersCache))
    {
      renderOffersState(catalogEditorContext.linkedOffersCache);
    }
    else
    {
      refreshLinkedOffers();
    }
    return box;
  }

  return {
    open, categories, attributeRow, combinationFields, addCombinations, submit, upload, uploadExample, photoFeedback, previewLink, scheduleOfferPanel,
    canGenerateSku: (variant) => !variant.saved && !variant.primarySku,
    isSavedVariant: (id) => id.startsWith("db-variant-"),
    defaultBatch: () => productDraft?.variants[0]?.batchTracked ?? false,
    batchLocked: () => Boolean(productDraft?.primarySkuSize) || catalogEditorContext.base.variants
      .some((variant) => catalogVariantReferenced(variant.id)),
    syncBatch(checked)
    {
      productDraft.variants.forEach((variant) => variant.batchTracked = checked);
      refreshProductEditor();
    }
  };
})();
