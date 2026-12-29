"use strict";

const catalogNotices = [];
const productCareIcons = [
  ["water", "Penyiraman"],
  ["sun", "Cahaya"],
  ["pets", "Hewan peliharaan"],
  ["beginner", "Perawatan umum"]
];
const productCareLimit = 12;
const catalogUnitOptions =
{
  plant: ["pot", "pcs", "pak"],
  florist: ["buket", "batang", "pcs"],
  customBouquet: ["buket"],
  pot: ["pcs", "set"],
  media: ["pak", "liter", "kg", "gram"],
  soil: ["kg", "pak", "liter"],
  fertilizer: ["pak", "gram", "kg", "ml", "liter"],
  tool: ["pcs", "set", "pak"],
  seed: ["pak", "pcs", "gram"],
  decor: ["pcs", "pak", "set", "batang"],
  kit: ["set", "pak"]
};
let productVariantOwnerId = "";
let productVariantEditorId = "";
let productEditBase = null;
const catalogTypes =
[
  ["plant", "Tanaman hias"], ["florist", "Florist siap jual"], ["customBouquet", "Buket Kustom"], ["pot", "Pot / vas"],
  ["media", "Media tanam"], ["soil", "Tanah / kompos"], ["fertilizer", "Pupuk / perawatan"],
  ["tool", "Alat berkebun"], ["seed", "Benih"], ["decor", "Perlengkapan / dekorasi"], ["kit", "Paket berkebun"]
];

function renderProductBreadcrumbTrail(trail, navigate)
{
  const root = document.getElementById("product-breadcrumb");
  const list = pNode("ol");

  trail.forEach((entry, index) =>
  {
    const item = pNode("li");
    const link = pNode(entry.href ? "a" : "span", "", entry.label);

    if (entry.href)
    {
      link.href = entry.href;

      if (entry.changes)
      {
        link.addEventListener("click", (event) =>
        {
          if (!event.ctrlKey && !event.metaKey && !event.shiftKey)
          {
            event.preventDefault();
            navigate(entry.changes);
          }
        });
      }
    }

    if (index === trail.length - 1)
    {
      link.setAttribute("aria-current", "page");
    }

    if (index > 0)
    {
      const separator = pNode("span", "product-breadcrumb-separator", "/");
      separator.setAttribute("aria-hidden", "true");
      item.append(separator);
    }

    item.append(link);
    list.append(item);
  });
  root.replaceChildren(list);
}

function confirmCatalog(title, paragraphs, label = "Konfirmasi")
{
  const catalogDialog = document.getElementById("product-confirm");
  if (catalogDialog.open)
  {
    return Promise.resolve(false);
  }

  document.getElementById("product-confirm-title").textContent = title;
  const content = document.getElementById("product-confirm-copy");
  content.replaceChildren(...paragraphs.map((paragraph) => paragraph instanceof Node ? paragraph : pNode("p", "", paragraph)));
  document.getElementById("product-confirm-submit").textContent = label;
  catalogDialog.returnValue = "";
  catalogDialog.showModal();
  return new Promise((resolve) =>
  {
    catalogDialog.addEventListener("close", () => resolve(catalogDialog.returnValue === "confirm"), { once: true });
  });
}

function markProductDirty()
{
  productDirty = true;
  const status = document.getElementById("product-save-state");

  if (status)
  {
    status.textContent = "Ada perubahan belum disimpan";
  }

  if (productDraft)
  {
    renderProductReadiness();
  }
}

function productField(name, label, type, value, options = {})
{
  const wrapper = pNode("div", options.wide ? "product-field product-field--wide" : "product-field");
  const id = `product-${name}`;
  const caption = pNode("label", "", `${label}${options.required ? " (wajib)" : ""}`);
  caption.htmlFor = id;
  const input = pNode(type === "textarea" ? "textarea" : type === "select" ? "select" : "input");
  input.id = id;
  input.name = name;

  if (!["textarea", "select"].includes(type))
  {
    input.type = type;
  }

  if (type === "select")
  {
    input.multiple = Boolean(options.multiple);
    for (const option of options.choices || [])
    {
      const [optionValue, optionLabel] = Array.isArray(option) ? option : [option, option];
      input.append(new Option(optionLabel, optionValue));
    }
  }

  if (options.multiple)
  {
    for (const option of input.options)
    {
      option.selected = value.includes(option.value);
    }
  }
  else
  {
    input.value = value ?? "";
  }
  input.required = Boolean(options.required);

  if (options.searchable)
  {
    input.dataset.searchable = "true";
  }

  if (type === "number")
  {
    input.step = options.step || "1";
    input.inputMode = "decimal";

    if (options.min !== undefined)
    {
      input.min = options.min;
    }

    if (options.max !== undefined)
    {
      input.max = options.max;
    }
  }

  if (options.maxLength)
  {
    input.maxLength = options.maxLength;
  }

  input.disabled = Boolean(options.disabled);
  const error = pNode("span", "product-field-error");
  error.id = `${id}-error`;
  error.hidden = true;
  const descriptions = [error.id];
  wrapper.append(caption, input);

  if (options.help)
  {
    const help = pNode("small", "product-help", options.help);
    help.id = `${id}-help`;
    descriptions.push(help.id);
    wrapper.append(help);
  }

  input.setAttribute("aria-describedby", descriptions.join(" "));
  input.addEventListener("input", () =>
  {
    const value = options.multiple ? [...input.selectedOptions].map((option) => option.value)
      : type === "number" && !(options.preserveEmpty && input.value === "") ? Number(input.value) : input.value;
    options.bind?.(value);
    markProductDirty();
    input.removeAttribute("aria-invalid");
    error.hidden = true;
  });

  if (options.change)
  {
    input.addEventListener("change", options.change);
  }

  wrapper.append(error);
  return wrapper;
}

function productCheck(name, label, checked, bind, disabled = false)
{
  const wrapper = pNode("label", "product-check");
  const input = pNode("input");
  input.id = `product-${name}`;
  input.type = "checkbox";
  input.checked = checked;
  input.disabled = disabled;
  input.addEventListener("change", () =>
  {
    bind(input.checked);
    markProductDirty();
  });
  wrapper.append(input, document.createTextNode(label));
  return wrapper;
}

function productFormSection(id, title, copy)
{
  const section = pNode("section", "product-form-section");
  section.id = `edit-${id}`;
  const heading = pNode("h2", "", title);
  heading.id = `edit-${id}-title`;
  section.setAttribute("aria-labelledby", heading.id);
  section.append(heading, pNode("p", "", copy));
  return section;
}

function blankCatalogVariant()
{
  productSequence += 1;
  return {
    id: `new-variant-${productSequence}`,
    name: "Varian utama",
    sku: "",
    price: 0,
    salePrice: 0,
    saleStart: "",
    saleEnd: "",
    unit: "pcs",
    active: true,
    weight: 0,
    length: 0,
    width: 0,
    height: 0,
    batchTracked: window.RylvaProductsLiveEditor?.defaultBatch() ?? false,
    batches: [],
    components: []
  };
}

function productUnitsFor(type)
{
  return type === "customBouquet" ? catalogUnitOptions[type] : [...new Set(["pcs", ...(catalogUnitOptions[type] || [])])];
}

function selectProductType(type)
{
  productDraft.type = type;
  const units = productUnitsFor(type);
  if (type === "customBouquet")
  {
    productDraft.stockMode = "independent";
  }

  for (const variant of productDraft.variants)
  {
    if (!units.includes(variant.unit) && !variant.primarySku && !catalogVariantReferenced(variant.id))
    {
      variant.unit = units[0];
    }
    if (type === "customBouquet" && !catalogVariantReferenced(variant.id))
    {
      variant.batchTracked = false;
    }
  }
}

function productVariantDisclosure(details, id)
{
  details.id = `variant-editor-${id}`;
  details.setAttribute("name", "product-variant-editor");
  details.open = productVariantEditorId === id;
  details.addEventListener("toggle", () =>
  {
    if (!details.isConnected)
    {
      return;
    }

    if (details.open)
    {
      productVariantEditorId = id;
      document.querySelectorAll("#edit-variants > details").forEach((other) =>
      {
        if (other !== details)
        {
          other.open = false;
        }
      });
    }
    else if (productVariantEditorId === id)
    {
      productVariantEditorId = "";
    }
  });
}

function newCatalogDraft()
{
  return catalogProduct(
  {
    id: `product-${++productSequence}`,
    name: "",
    type: "plant",
    status: "inactive",
    categories: [],
    primaryCategory: "",
    description: "",
    care: "",
    shippingNote: "",
    publishStart: "",
    publishEnd: "",
    promoLabel: "",
    photos: [],
    variants: [blankCatalogVariant()],
    variantOptions: [],
    editReason: ""
  });
}

function refreshProductEditor()
{
  const focusedId = document.activeElement?.id;
  const scrollPosition = scrollY;
  renderProductEditor();
  document.getElementById(focusedId)?.focus({ preventScroll: true });
  window.scrollTo(0, scrollPosition);
}

function renderProductAttribute(attribute, index)
{
  if (window.RylvaProductsLiveEditor)
  {
    return window.RylvaProductsLiveEditor.attributeRow(attribute, index);
  }
  const definitions = window.taxonomyFixture.attributes;
  const definition = definitions.find((entry) => entry.name === attribute.name);
  const names = definitions.filter((entry) => entry.active || entry.name === attribute.name)
    .map((entry) => entry.name).sort((first, second) => first.localeCompare(second, "id"));
  if (attribute.name && !names.includes(attribute.name))
  {
    names.unshift(attribute.name);
  }

  const select = productField(`attribute-${index}-name`, "Atribut", "select", attribute.name,
  {
    searchable: true,
    choices: [["", "Pilih atribut"], ...names],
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
  const valueOptions =
  {
    maxLength: 300,
    disabled: !attribute.name,
    bind: (value) => attribute.value = String(value)
  };
  let valueType = "text";
  if (definition?.type === "choice")
  {
    const values = definition.options.filter((option) => option.active || option.label === attribute.value)
      .map((option) => option.label);
    if (attribute.value && !values.includes(attribute.value))
    {
      values.unshift(attribute.value);
    }
    valueType = "select";
    valueOptions.searchable = true;
    valueOptions.choices = [["", "Pilih nilai"], ...values];
  }
  else if (definition?.type === "number")
  {
    valueType = "number";
    valueOptions.preserveEmpty = true;
    valueOptions.step = "any";
  }

  const row = pNode("div", "product-attribute-row");
  row.append(select, productField(`attribute-${index}-value`, "Nilai", valueType, attribute.value, valueOptions),
    pButton("Hapus", "remove-attribute", false, { index }));
  return row;
}

function renderProductEditor()
{
  if (!productDraft)
  {
    productEditBase = catalogState.mode === "new" ? null : structuredClone(findCatalogProduct());
    productDraft = productEditBase ? structuredClone(productEditBase) : newCatalogDraft();
    productDraft.variantOptions ||= [];
    productDraft.careSections = catalogCareSections(productDraft);
    delete productDraft.care;
    productDraft.editReason = "";
  }

  if (productVariantOwnerId !== productDraft.id)
  {
    productVariantOwnerId = productDraft.id;
    productVariantEditorId = catalogState.mode === "new" ? productDraft.variants[0]?.id || "" : "";
  }

  const root = document.getElementById("product-editor-view");
  root.replaceChildren();
  const navigation = pNode("nav", "product-editor-nav");
  navigation.setAttribute("aria-label", "Bagian form produk");

  const navItems = [
    ["basics", "Informasi"],
    ["categories", "Kategori & atribut"],
    ["variants", "Varian & harga"],
    ["photos", "Foto"],
    ["shipping", "Penanganan"],
    ...(window.RylvaProductsLiveEditor ? [["schedule", "Jadwal tayang"]] : [])
  ];
  for (const [key, label] of navItems)
  {
    const link = pNode("a", "", label);
    link.href = `#edit-${key}`;
    link.dataset.editorSection = key;
    link.addEventListener("click", (event) =>
    {
      event.preventDefault();
      document.getElementById(`edit-${key}`)?.scrollIntoView({ block: "start" });
      updateProductEditorNavigation();
    });
    navigation.append(link);
  }

  const form = pNode("form");
  form.id = "product-editor-form";
  form.noValidate = true;
  const error = pNode("div", "product-error-summary");
  error.id = "product-editor-errors";
  error.hidden = true;
  error.tabIndex = -1;
  error.setAttribute("role", "alert");
  form.append(error);
  const layout = pNode("div", "product-editor-layout");
  const fields = pNode("div");
  const basics = productFormSection("basics", "Informasi produk", "Nama yang jelas membantu Admin dan pelanggan mengenali produk.");
  const basicsFields = pNode("div", "product-fields");
  basicsFields.append(
    productField("name", "Nama produk", "text", productDraft.name,
    {
      required: true, wide: true, maxLength: 120,
      bind: (value) => productDraft.name = value
    }),
    productField("type", "Jenis produk", "select", productDraft.type,
    {
      required: true, choices: catalogTypes,
      help: "Menentukan pilihan satuan jual dan aturan stok, misalnya untuk benih atau paket.",
      bind: selectProductType,
      change: refreshProductEditor
    }),
    productField("brand", "Merek", "text", productDraft.brand,
    {
      maxLength: 80, bind: (value) => productDraft.brand = value
    }),
    productField("description", "Deskripsi", "textarea", productDraft.description,
    {
      wide: true, maxLength: Math.max(4000, productDraft.description.length),
      bind: (value) => productDraft.description = value
    })
  );
  basics.append(basicsFields);
  const categories = productFormSection("categories", "Kategori dan atribut", "Kategori membantu pelanggan menemukan produk di katalog. Satu produk bisa masuk beberapa kategori.");
  const categoryLabel = pNode("p", "product-field-label", "Kategori (wajib, pilih minimal satu)");
  const choices = pNode("div", "product-check-list");
  choices.id = "product-categories";

  const categorySearchLabel = pNode("label", "product-help", "Cari kategori");
  categorySearchLabel.htmlFor = "product-category-search";
  const categorySearch = pNode("input");
  categorySearch.id = "product-category-search";
  categorySearch.type = "search";
  categorySearch.placeholder = "Ketik nama kategori";
  categorySearch.addEventListener("input", () =>
  {
    const query = categorySearch.value.trim().toLocaleLowerCase("id");
    choices.querySelectorAll("label").forEach((label) =>
    {
      label.hidden = !label.textContent.toLocaleLowerCase("id").includes(query);
    });
  });

  const editorCategories = window.RylvaProductsLiveEditor?.categories() || catalogCategories;
  for (const category of editorCategories.filter((entry) => entry.active || productDraft.categories.includes(entry.id)))
  {
    choices.append(productCheck(`category-${category.id}`, category.name, productDraft.categories.includes(category.id), (checked) =>
    {
      productDraft.categories = checked ? [...new Set([...productDraft.categories, category.id])]
        : productDraft.categories.filter((id) => id !== category.id);

      if (!productDraft.categories.includes(productDraft.primaryCategory))
      {
        productDraft.primaryCategory = productDraft.categories[0] || "";
      }

      refreshProductEditor();
    }));
  }

  const primary = productField("primaryCategory", "Kategori utama", "select", productDraft.primaryCategory,
  {
    required: true, searchable: true,
    choices: [["", "Pilih kategori utama"], ...productDraft.categories.map((id) =>
    {
      return [id, editorCategories.find((category) => category.id === id)?.name || id];
    })],
    help: "Dipakai sebagai kategori utama; kategori tambahan tetap dapat difilter.",
    bind: (value) => productDraft.primaryCategory = value
  });
  categories.append(categoryLabel);
  if (window.RylvaProductsLiveEditor && !choices.childElementCount)
  {
    const setup = pNode("a", "queue-button", "Kelola kategori");
    const path = "/pages/staff/categories-attributes.html";
    setup.id = "product-category-setup";
    setup.href = window.RylvaQueryRouting?.physicalUrl(path) || path;
    setup.target = "_blank";
    setup.rel = "noopener";
    const reload = pButton("Muat ulang kategori", "reload-categories");
    reload.id = "product-category-reload";
    const actions = pNode("div", "product-inline-actions");
    actions.append(setup, reload);
    categories.append(pNote(editorCategories.length
      ? "Belum ada kategori aktif. Aktifkan kategori, lalu muat ulang daftar di sini."
      : "Belum ada kategori. Tambahkan kategori pertama, lalu muat ulang daftar di sini."), actions);
  }
  else
  {
    categories.append(categorySearchLabel, categorySearch, choices);
  }
  categories.append(primary);
  const attributeList = pNode("div");
  attributeList.append(...productDraft.attributes.map(renderProductAttribute));
  const attributeHelp = pNode("p", "product-help", "Atribut menjelaskan spesifikasi seperti warna daun atau isi kemasan. Pilih atribut dari daftar.");
  categories.append(attributeHelp, attributeList, pButton("Tambah atribut", "add-attribute"));
  const variants = productFormSection("variants", "Varian, harga, dan satuan", "Setiap kombinasi yang memiliki harga atau stok berbeda membutuhkan SKU unik.");
  const liveEditor = window.RylvaProductsLiveEditor;
  if (liveEditor && productDraft.variants.some((variant) => liveEditor.canGenerateSku(variant)))
  {
    variants.append(renderAutomaticSkuFields(productDraft));
  }

  if (productDraft.type === "kit")
  {
    const locked = window.RylvaProductsLiveEditor?.batchLocked()
      ?? productDraft.variants.some((variant) => catalogLedger.some((entry) => entry.variantId === variant.id));
    variants.append(productField("stockMode", "Aturan stok paket", "select", productDraft.stockMode,
    {
      choices: [["independent", "Stok paket mandiri"], ["components", "Mengikuti komponen"]],
      disabled: locked,
      help: locked ? "SKU dengan riwayat stok tidak dapat dikonversi melalui edit katalog."
        : "Stok komponen dihitung dari komponen paling terbatas; tidak memiliki saldo paket terpisah.",
      bind: (value) =>
      {
        productDraft.stockMode = value;

        if (value === "independent")
        {
          productDraft.variants.forEach((variant) => variant.components = []);
        }
      },
      change: refreshProductEditor
    }));
  }

  const customBouquet = productDraft.type === "customBouquet";
  const generator = pNode("details", "product-variant-editor");
  productVariantDisclosure(generator, "generator");
  generator.append(pNode("summary", "", "Buat kombinasi varian"));
  const generatorHelp = liveEditor
    ? "Pilih pembeda dan tambahkan nilai satu per satu. Saat membuat kombinasi pertama, pilih nilai varian utama terlebih dahulu agar harga dan ukuran kemasannya ikut terbawa."
    : "Isi nilai dengan koma. Contoh: ukuran S, M dan warna Putih, Mint menghasilkan empat varian. Lengkapi SKU, harga, dan ukuran kemasan tiap varian yang ditambahkan.";
  generator.append(pNode("p", "product-help", generatorHelp));

  for (let index = 0; index < 2; index += 1)
  {
    if (liveEditor)
    {
      generator.append(liveEditor.combinationFields(index));
      continue;
    }

    productDraft.variantOptions[index] ||= { name: "", values: "" };
    const option = productDraft.variantOptions[index];
    const row = pNode("div", "product-fields");
    row.append(
      productField(`option-${index}-name`, index === 0 ? "Pilihan pertama" : "Pilihan kedua (opsional)", "text", option.name,
      {
        help: index === 0 ? "Contoh: Ukuran" : "Contoh: Warna",
        bind: (value) => option.name = value
      }),
      productField(`option-${index}-values`, "Nilai pilihan", "text", option.values,
      {
        help: index === 0 ? "Contoh: S, M, L" : "Contoh: Putih, Mint",
        bind: (value) => option.values = value
      })
    );
    generator.append(row);
  }

  generator.append(pButton("Tambahkan kombinasi", "generate-variants"));
  if (liveEditor)
  {
    const announcements = pNode("div");
    announcements.setAttribute("role", "status");
    const feedback = pNode("p", "product-feedback");
    feedback.id = "product-combination-feedback";
    feedback.hidden = true;
    announcements.append(feedback);
    generator.append(announcements);
  }
  if (customBouquet)
  {
    variants.append(pNote("Gunakan satu SKU dengan satuan buket. Harga pilihan, resep, dan stok bahan dikelola melalui Buket & Produksi."));
  }
  else
  {
    variants.append(generator);
  }

  if (liveEditor && productDraft.primarySkuSize)
  {
    const allocation = pNode("div");
    allocation.append(pNote(`Saldo SKU ${productDraft.variants[0].sku} akan dipindahkan ke ${productDraft.primarySkuSize} saat produk disimpan.`),
      productCheck("confirm-primary-sku", `Saya memastikan stok SKU lama sesuai dengan ${productDraft.primarySkuSize}`,
        productDraft.primarySkuConfirmed, (checked) => productDraft.primarySkuConfirmed = checked));
    variants.append(allocation);
  }

  productDraft.variants.forEach((variant, index) => variants.append(renderCatalogVariantEditor(variant, index)));
  if (!customBouquet)
  {
    variants.append(pButton("Tambah satu varian", "add-variant"));
    variants.append(pNote(productDraft.primarySkuSize
      ? "Ukuran tambahan dimulai dengan stok 0. Gunakan Catat stok untuk menerima barang setelah produk disimpan."
      : "Stok awal varian baru adalah 0. Setelah produk disimpan, gunakan Catat stok untuk menerima barang."));
  }
  const livePhotos = window.RylvaProductsLiveEditor?.photoFeedback();
  const photos = productFormSection("photos", "Foto produk", livePhotos
    ? "Unggah 1–8 foto JPG, PNG, atau WebP. Maksimal 5 MB per foto."
    : "Unggah 1–8 foto JPG, PNG, atau WebP. Maksimal 5 MB per foto pada pratinjau ini.");
  const photoGrid = pNode("div", "product-photo-grid");

  productDraft.photos.forEach((photo, index) =>
  {
    const figure = pNode("figure");
    const image = pNode("img");
    image.src = photo.url;
    image.alt = photo.alt || productDraft.name || "Pratinjau foto produk";
    const caption = pNode("figcaption", "", index === 0 ? "Foto utama" : `Foto ${index + 1}`);
    const actions = pNode("div", "product-inline-actions");
    actions.append(pButton("Jadikan utama", "main-photo", false, { index }), pButton("Hapus", "remove-photo", false, { index }));
    actions.firstElementChild.disabled = index === 0;
    figure.append(image, caption,
      productField(`photo-${index}-alt`, "Deskripsi foto", "text", photo.alt,
      {
        maxLength: 180, bind: (value) => photo.alt = value
      }), actions);
    photoGrid.append(figure);
  });
  photos.append(photoGrid);

  if (!productDraft.photos.length)
  {
    photos.append(pNote("Minimal satu foto diperlukan untuk menyimpan produk.", true));
  }

  const uploadLabel = pNode("label", "product-upload-label", "Pilih foto produk");
  uploadLabel.htmlFor = "product-photo-files";
  uploadLabel.prepend(pIcon("photo"));
  const upload = pNode("input", "product-photo-file");
  upload.type = "file";
  upload.multiple = true;
  upload.accept = "image/jpeg,image/png,image/webp";
  upload.id = "product-photo-files";
  upload.disabled = livePhotos?.available === false;
  upload.setAttribute("aria-describedby", livePhotos ? "product-photo-status product-photo-error" : "product-photo-error");
  upload.addEventListener("change", uploadCatalogPhotos);
  const photoError = pNode("p", "product-field-error", livePhotos?.error);
  photoError.id = "product-photo-error";
  photoError.setAttribute("role", "alert");
  photos.append(uploadLabel, upload);
  if (livePhotos)
  {
    const status = pNode("p", "product-help product-photo-status", livePhotos.status);
    status.id = "product-photo-status";
    status.setAttribute("role", "status");
    photos.append(status);
  }
  const examplePhoto = pButton("Gunakan foto ilustrasi", "example-photo");
  examplePhoto.disabled = upload.disabled;
  photos.append(photoError, examplePhoto);
  const shipping = productFormSection("shipping", "Penanganan dan publikasi", "Berat dan dimensi ditetapkan pada setiap varian agar ongkir dapat dihitung dengan benar.");
  const shippingFields = pNode("div", "product-fields");
  shippingFields.append(
    productField("handling", "Jenis penanganan", "select", productDraft.handling,
    {
      required: true,
      choices: [["durable", "Tahan lama"], ["perishable", "Mudah layu"]],
      bind: (value) => productDraft.handling = value,
      change: refreshProductEditor
    }),
    productField("status", "Status katalog", "select", productDraft.status,
    {
      choices: [["active", "Aktif"], ["inactive", "Nonaktif"]],
      bind: (value) => productDraft.status = value
    }),
    renderProductCareEditor(),
    productField("shippingNote", "Catatan pengemasan / pengiriman", "textarea", productDraft.shippingNote,
    {
      wide: true, maxLength: 2000, bind: (value) => productDraft.shippingNote = value
    })
  );
  shipping.append(shippingFields);

  if (productDraft.handling === "perishable")
  {
    shipping.append(pNote("Mudah layu: wajib tanggal dan slot kirim serta layanan instan/same-day. Aturan ini mengikuti produk saat checkout.", true));
  }

  let schedule = null;
  if (window.RylvaProductsLiveEditor)
  {
    schedule = productFormSection(
      "schedule",
      "Jadwal tayang & edisi terbatas",
      "Kosongkan tanggal untuk tayang permanen. Setelah melewati tanggal akhir tayang, produk otomatis disembunyikan dari katalog tanpa menghapus data pesanan lama."
    );
    const scheduleSet = pNode("fieldset", "product-limited-schedule");
    scheduleSet.append(pNode("legend", "", "Periode tayang katalog (opsional)"));
    const scheduleFields = pNode("div", "product-fields");
    scheduleFields.append(
      productField("publishStart", "Mulai tayang (WIB)", "date", productDraft.publishStart || "",
      {
        help: "Kosongkan bila langsung tayang saat status aktif.",
        bind: (value) => productDraft.publishStart = value
      }),
      productField("publishEnd", "Akhir tayang (WIB)", "date", productDraft.publishEnd || "",
      {
        help: "Produk otomatis hilang dari katalog & pencarian setelah tanggal ini berakhir.",
        bind: (value) => productDraft.publishEnd = value
      }),
      productField("promoLabel", "Label edisi terbatas", "text", productDraft.promoLabel || "",
      {
        wide: true, maxLength: 50,
        help: "Contoh: Edisi Musim Gugur, Limited Edition, Paket Hemat. Kosongkan untuk memakai default Edisi Terbatas saat jadwal diisi.",
        bind: (value) => productDraft.promoLabel = value
      })
    );
    const presets = pNode("div", "product-schedule-presets");
    const applyPreset = (days) =>
    {
      if (days === 0)
      {
        productDraft.publishStart = "";
        productDraft.publishEnd = "";
      }
      else
      {
        const nowWib = new Date(Date.now() + 7 * 3600000);
        const endWib = new Date(nowWib.getTime() + days * 86400000);
        productDraft.publishStart = nowWib.toISOString().slice(0, 10);
        productDraft.publishEnd = endWib.toISOString().slice(0, 10);
      }
      markProductDirty();
      refreshProductEditor();
    };
    for (const [label, days] of [["Tayang 30 hari", 30], ["Edisi musiman 3 bulan", 90], ["Tayang permanen", 0]])
    {
      const presetBtn = pNode("button", "queue-button", label);
      presetBtn.type = "button";
      presetBtn.addEventListener("click", () => applyPreset(days));
      presets.append(presetBtn);
    }
    scheduleSet.append(scheduleFields, presets);
    schedule.append(scheduleSet);

    const promoBox = window.RylvaProductsLiveEditor.scheduleOfferPanel?.();
    if (promoBox)
    {
      schedule.append(promoBox);
    }
  }

  if (catalogState.mode === "edit")
  {
    (schedule || shipping).append(productField("editReason", "Alasan perubahan", "textarea", productDraft.editReason,
    {
      required: true, wide: true, maxLength: 1000,
      help: "Dicatat bersama pelaku dan rincian perubahan; pesanan lama mempertahankan snapshot.",
      bind: (value) => productDraft.editReason = value
    }));
  }

  fields.append(basics, categories, variants, photos, shipping, ...(schedule ? [schedule] : []));
  const aside = pNode("aside", "product-editor-context");
  aside.append(pNode("h2", "", "Kesiapan produk"));
  const readinessDisclosure = pNode("details", "product-readiness-disclosure");
  readinessDisclosure.open = innerWidth >= 640;
  const readinessTitle = pNode("summary");
  readinessTitle.id = "product-readiness-title";
  const readiness = pNode("ul", "product-readiness");
  readiness.id = "product-readiness";
  readinessDisclosure.append(readinessTitle, readiness,
    pNote("Perubahan disimpan sekaligus. Menyimpan katalog tidak mengubah stok atau harga pesanan lama."));
  aside.append(readinessDisclosure);
  layout.append(fields, aside);
  const saveBar = pNode("div", "product-save-bar");
  const saveState = pNode("p", "", productDirty ? "Ada perubahan belum disimpan" : "Belum ada perubahan");
  saveState.id = "product-save-state";
  const actions = pNode("div");
  const submit = pButton("Simpan produk", "");
  submit.removeAttribute("data-action");
  submit.classList.add("queue-button--primary");
  submit.type = "submit";
  submit.id = "save-product";
  actions.append(pButton("Batal", "cancel-editor"), submit);
  saveBar.append(saveState, actions);
  form.append(layout, saveBar);
  form.addEventListener("submit", window.RylvaProductsLiveEditor?.submit || saveCatalogProduct);
  form.addEventListener("focusin", (event) =>
  {
    if (!event.target.matches("input, select, textarea, button"))
    {
      return;
    }

    const control = event.target.getBoundingClientRect();
    const top = navigation.getBoundingClientRect().bottom + 12;
    const bottom = saveBar.getBoundingClientRect().top - 12;

    if (!saveBar.contains(event.target) && (control.top < top || control.bottom > bottom))
    {
      window.scrollBy(0, control.top < top ? control.top - top : control.bottom - bottom);
    }
  });
  root.append(navigation, form);
  renderProductReadiness();
  requestAnimationFrame(() =>
  {
    document.documentElement.style.setProperty("--product-editor-nav-height", `${navigation.offsetHeight}px`);
    updateProductEditorNavigation();
    window.adminControls?.enhanceSelects();
  });
}

function renderProductCareEditor()
{
  const editor = pNode("div", "product-field--wide product-care-editor");
  editor.append(
    pNode("h3", "", "Panduan perawatan"),
    pNode("p", "product-help", "Tambahkan judul dan isi untuk setiap bagian yang bisa dibuka pelanggan.")
  );
  for (const [index, section] of productDraft.careSections.entries())
  {
    const group = pNode("fieldset", "product-care-editor-section");
    const fields = pNode("div", "product-fields");
    fields.append(
      productField(`care-${index}-title`, "Judul", "text", section.title,
      {
        required: true,
        maxLength: 120,
        bind: (value) => section.title = value
      }),
      productField(`care-${index}-icon`, "Ikon", "select", section.icon,
      {
        choices: productCareIcons,
        bind: (value) => section.icon = value
      }),
      productField(`care-${index}-text`, "Petunjuk", "textarea", section.text,
      {
        required: true,
        wide: true,
        maxLength: Math.max(4000, section.text.length),
        bind: (value) => section.text = value
      })
    );
    group.append(pNode("legend", "", section.title || `Bagian ${index + 1}`), fields,
      pButton("Hapus bagian", "remove-care", false, { index }));
    editor.append(group);
  }
  const add = pButton("Tambah bagian perawatan", "add-care");
  add.disabled = productDraft.careSections.length >= productCareLimit;
  editor.append(add);
  return editor;
}

function updateProductEditorNavigation()
{
  const navigation = document.querySelector(".product-editor-nav");

  if (!navigation || document.getElementById("product-editor-view").hidden)
  {
    return;
  }

  const sections = [...document.querySelectorAll("#product-editor-form .product-form-section")];
  const offset = navigation.getBoundingClientRect().bottom + 24;
  const atBottom = scrollY + innerHeight >= document.documentElement.scrollHeight - 2;
  const current = atBottom ? sections.at(-1)
    : sections.filter((section) => section.getBoundingClientRect().top <= offset).at(-1) || sections[0];
  navigation.querySelectorAll("a").forEach((link) =>
  {
    if (`edit-${link.dataset.editorSection}` === current?.id)
    {
      link.setAttribute("aria-current", "location");
    }
    else
    {
      link.removeAttribute("aria-current");
    }
  });
}

let productEditorScrollQueued = false;
window.addEventListener("scroll", () =>
{
  if (!productEditorScrollQueued)
  {
    productEditorScrollQueued = true;
    requestAnimationFrame(() =>
    {
      productEditorScrollQueued = false;
      updateProductEditorNavigation();
    });
  }
}, { passive: true });

function renderCatalogVariantEditor(variant, index)
{
  const section = pNode("details", "product-variant-editor");
  productVariantDisclosure(section, variant.id);
  const automaticSku = Boolean(window.RylvaProductsLiveEditor?.canGenerateSku(variant));
  const summaryText = () => `${variant.name || "Varian tanpa nama"}, ${variant.sku
    || (automaticSku ? "SKU dibuat saat disimpan" : "SKU belum diisi")}`;
  const summary = pNode("summary", "", summaryText());
  section.append(summary);
  const fields = pNode("div", "product-fields");
  const field = (key, label, type, options = {}) => productField(`${variant.id}-${key}`, label, type, variant[key],
  {
    ...options,
    bind: (value) =>
    {
      variant[key] = value;

      if (key === "name" || key === "sku")
      {
        summary.textContent = summaryText();
      }
    }
  });
  const units = productUnitsFor(productDraft.type);
  const lockedUnit = Boolean(variant.primarySku) || catalogVariantReferenced(variant.id);
  const unitChoices = units.includes(variant.unit) ? units : [...units, variant.unit];
  fields.append(
    field("name", "Nama varian", "text", { required: true, maxLength: 100 }),
    field("sku", "SKU", "text", {
      required: !automaticSku,
      disabled: Boolean(variant.primarySku),
      maxLength: 64,
      help: variant.primarySku ? "Varian ini mempertahankan SKU lama."
        : automaticSku ? "Kosongkan untuk membuat SKU otomatis saat disimpan. Isi jika memakai SKU sendiri."
          : "Unik di seluruh produk, termasuk produk nonaktif."
    }),
    field("price", "Harga normal (Rp)", "number", { required: true, min: 1 }),
    field("unit", "Satuan jual", "select",
    {
      required: true,
      choices: unitChoices,
      disabled: lockedUnit || productDraft.type === "customBouquet",
      searchable: unitChoices.length > 4,
      help: lockedUnit ? "Satuan SKU dengan riwayat atau referensi tidak diubah melalui edit katalog."
        : "Pilihan satuan mengikuti jenis produk."
    }),
    field("salePrice", "Harga diskon (Rp)", "number", { min: 0, help: "Isi 0 jika tidak ada diskon." }),
    field("saleStart", "Mulai diskon", "date"),
    field("saleEnd", "Akhir diskon", "date"),
    field("weight", "Berat (gram)", "number", { required: true, min: 1 }),
    field("length", "Panjang (cm)", "number", { required: true, min: 0.1, step: "0.1" }),
    field("width", "Lebar (cm)", "number", { required: true, min: 0.1, step: "0.1" }),
    field("height", "Tinggi (cm)", "number", { required: true, min: 0.1, step: "0.1" })
  );
  const allocatingPrimarySku = Boolean(variant.primarySku && productDraft.primarySkuSize);
  section.append(fields, productCheck(`${variant.id}-active`, "Varian aktif", variant.active,
    (checked) => variant.active = checked, allocatingPrimarySku));
  const existing = findCatalogVariant(variant.id);
  const hasUnbatchedBalance = !variant.batchTracked && Object.keys(productLocations)
    .some((locationId) => catalogStock(variant, locationId).balance > 0);
  const canChangeBatch = !variant.batches.some((batch) => batch.quantity > 0) && !hasUnbatchedBalance;
  section.append(productCheck(`${variant.id}-batchTracked`, "Lacak batch dan tanggal kedaluwarsa", variant.batchTracked, (checked) =>
  {
    variant.batchTracked = checked;
    window.RylvaProductsLiveEditor?.syncBatch(checked);
  }, productDraft.type === "customBouquet" || !canChangeBatch || Boolean(window.RylvaProductsLiveEditor?.batchLocked())));

  if (hasUnbatchedBalance)
  {
    section.append(pNode("p", "product-help", "SKU bersaldo tanpa batch memerlukan pencatatan konversi terlebih dahulu. Pelacakan batch tidak diubah melalui edit katalog ini."));
  }

  if (variant.batchTracked)
  {
    section.append(pNode("p", "product-help", "Nomor batch dan kedaluwarsa dicatat saat penerimaan. Gunakan batch dengan kedaluwarsa terdekat saat relevan."));
  }

  if (productDraft.stockMode === "components")
  {
    const componentOptions = window.RylvaProductsLiveEditor ? [] : catalogProducts.filter((product) => product.id !== productDraft.id)
      .flatMap((product) => product.variants.filter((entry) => !entry.components.length)
        .map((entry) => [entry.id, `${entry.sku}, ${product.name}, ${entry.unit}`]));
    variant.components.forEach((component, componentIndex) =>
    {
      const row = pNode("div", "product-component-row");
      row.append(
        productField(`${variant.id}-component-${componentIndex}`, "SKU komponen", "select", component.variantId,
        {
          choices: [["", "Pilih komponen"], ...componentOptions],
          bind: (value) => component.variantId = value
        }),
        productField(`${variant.id}-quantity-${componentIndex}`, "Jumlah per paket", "number", component.quantity,
        {
          required: true, min: 1, bind: (value) => component.quantity = value
        }),
        pButton("Hapus", "remove-component", false, { variant: variant.id, index: componentIndex })
      );
      section.append(row);
    });
    section.append(pButton("Tambah komponen", "add-component", false, { variant: variant.id }));
  }

  const remove = pButton("Hapus varian", "remove-variant", false, { variant: variant.id });
  remove.disabled = Boolean(variant.primarySku || window.RylvaProductsLiveEditor?.isSavedVariant(variant.id)
    || existing && catalogVariantReferenced(variant.id));
  remove.setAttribute("aria-describedby", `variant-${variant.id}-help`);
  const help = pNode("p", "product-help", variant.primarySku ? "Varian ini terhubung dengan SKU lama."
    : remove.disabled
      ? "Varian memiliki riwayat, reservasi, pengajuan stok, atau dipakai paket. Gunakan Nonaktif agar referensinya tetap tersedia."
      : "Varian yang belum memiliki riwayat dapat dihapus dari produk.");
  help.id = `variant-${variant.id}-help`;
  section.append(remove, help);
  return section;
}

function renderAutomaticSkuFields(draft)
{
  const fields = pNode("div", "product-fields");
  fields.append(
    productField("skuName", "Nama pendek SKU", "text", draft.skuName,
    {
      maxLength: 16,
      help: "Contoh AUKSIN. Jika kosong, sistem memakai kata terakhir dari nama produk yang bisa dijadikan kode.",
      bind: (value) => draft.skuName = value
    }),
    productField("skuSuffix", "Kode merek SKU", "text", draft.skuSuffix,
    {
      maxLength: 8,
      help: "Opsional. Isi RG jika ingin menambahkan kode merek ke SKU baru.",
      bind: (value) => draft.skuSuffix = value
    })
  );
  return fields;
}

function missingProductCategoryField(product)
{
  if (product.categories.length)
  {
    return "primaryCategory";
  }
  return document.getElementById("product-category-setup") ? "category-setup" : "category-search";
}

function renderProductReadiness()
{
  const container = document.getElementById("product-readiness");

  if (!container || !productDraft)
  {
    return;
  }

  const skuIncomplete = productDraft.variants.find((variant) => missingProductSku(variant) || !hasProductPrice(variant));
  const sizeIncomplete = productDraft.variants.find((variant) => ["weight", "length", "width", "height"].some((key) => !(variant[key] > 0)));
  const checks =
  [
    ["Nama produk", productDraft.name.trim().length >= (window.RylvaProductsLiveEditor ? 2 : 3) ? "" : "name"],
    ["Kategori utama", productDraft.categories.includes(productDraft.primaryCategory) ? "" : missingProductCategoryField(productDraft)],
    ["SKU dan harga", skuIncomplete ? `${skuIncomplete.id}-${missingProductSku(skuIncomplete) ? "sku" : "price"}` : ""],
    ["Foto produk", productDraft.photos.length ? "" : "photo-files"],
    ["Berat dan dimensi", sizeIncomplete ? `${sizeIncomplete.id}-${["weight", "length", "width", "height"].find((key) => !(sizeIncomplete[key] > 0))}` : ""]
  ];
  container.replaceChildren();
  const missing = checks.filter(([, field]) => field).length;
  const title = document.getElementById("product-readiness-title");
  title.replaceChildren(
    pIcon(missing ? "alert" : "check"),
    pNode("span", "", missing ? `${missing} bagian belum lengkap` : "5 dari 5 bagian terisi"),
    pIcon("chevron")
  );
  title.classList.toggle("is-missing", missing > 0);

  for (const [label, field] of checks)
  {
    const row = pNode("li", field ? "is-missing" : "is-complete");
    const item = field ? productErrorLink(field, `${label}: belum lengkap`) : pNode("span", "", `${label}: terisi`);
    row.append(pIcon(field ? "alert" : "check"), item);
    container.append(row);
  }
  const preview = catalogPublishingLink(productDraft, true);
  if (preview)
  {
    const item = pNode("li", "product-readiness-preview");
    item.append(preview);
    container.append(item);
  }
}

function hasProductPrice(variant)
{
  return variant.price > 0 || Boolean(window.RylvaProductsLiveEditor && variant.price === 0 && variant.saved?.price === 0);
}

function missingProductSku(variant)
{
  return !variant.sku.trim() && !window.RylvaProductsLiveEditor?.canGenerateSku(variant);
}

function validateCatalogProduct(product)
{
  const live = window.RylvaProductsLiveEditor;
  const errors = [];
  const add = (field, message) => errors.push({ field, message });

  const minNameLength = live ? 2 : 3;
  const maxNameLength = live ? 150 : 120;
  if (product.name.trim().length < minNameLength || product.name.trim().length > maxNameLength)
  {
    add("name", `Nama produk harus berisi ${minNameLength}–${maxNameLength} karakter.`);
  }

  if (!product.categories.length || !product.categories.includes(product.primaryCategory))
  {
    const field = missingProductCategoryField(product);
    add(field, field === "category-setup" ? "Siapkan kategori aktif sebelum menyimpan produk."
      : "Pilih minimal satu kategori dan tetapkan kategori utama.");
  }
  if (live && product.description.trim().length < 5)
  {
    add("description", "Isi deskripsi produk minimal 5 karakter.");
  }

  if (product.photos.length < 1 || product.photos.length > productLimits.photos)
  {
    add("photo-files", "Tambahkan 1–8 foto produk.");
  }

  if (!product.variants.length)
  {
    add("name", "Produk harus mempunyai minimal satu varian.");
  }

  if (product.status === "active" && !product.variants.some((variant) => variant.active))
  {
    add("status", "Aktifkan minimal satu varian sebelum mengaktifkan produk.");
  }

  if (live && product.publishStart && product.publishEnd && product.publishStart > product.publishEnd)
  {
    add("publishEnd", "Tanggal akhir tayang harus sama atau setelah tanggal mulai tayang.");
  }

  if (product.stockMode === "components" && product.type !== "kit")
  {
    add("type", "Stok berbasis komponen memakai jenis Paket berkebun. Pilih jenis tersebut untuk mengatur aturan stok paket.");
  }

  if (product.type === "customBouquet"
    && (product.variants.length !== 1 || product.variants[0].unit !== "buket" || product.variants[0].batchTracked))
  {
    add("type", "Buket Kustom menggunakan satu SKU bersatuan buket tanpa batch produk. Kelola batch pada Bahan Produksi.");
  }

  const skus = new Set();
  const names = new Set();
  const skuPattern = live ? /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/ : /^[A-Za-z0-9][A-Za-z0-9._-]{1,63}$/;

  for (const variant of product.variants)
  {
    const sku = variant.sku.trim().toLocaleUpperCase("id");
    const name = variant.name.trim().toLocaleLowerCase("id");
    const outsideDuplicate = !live && catalogProducts.some((entry) => entry.id !== product.id
      && entry.variants.some((candidate) => candidate.sku.toLocaleUpperCase("id") === sku));

    if (missingProductSku(variant) || (sku && (!skuPattern.test(sku) || skus.has(sku) || outsideDuplicate)))
    {
      add(`${variant.id}-sku`, `${variant.name}: SKU harus unik, ${live ? 1 : 2}–64 karakter, memakai huruf, angka, titik, garis bawah, atau tanda hubung.`);
    }

    if (!name || names.has(name))
    {
      add(`${variant.id}-name`, "Nama setiap varian harus diisi dan berbeda dalam satu produk.");
    }

    if (sku)
    {
      skus.add(sku);
    }
    names.add(name);

    if (!Number.isSafeInteger(variant.price) || !hasProductPrice(variant))
    {
      add(`${variant.id}-price`, `${variant.name}: harga harus berupa rupiah bulat lebih dari 0.`);
    }

    const originalVariant = findCatalogVariant(variant.id)?.variant;
    if (!productUnitsFor(product.type).includes(variant.unit)
      && !(live && (variant.primarySku || originalVariant?.unit === variant.unit)))
    {
      add(`${variant.id}-unit`, `${variant.name}: satuan tidak sesuai jenis produk. Gunakan SKU baru untuk satuan berbeda pada barang yang sudah memiliki riwayat.`);
    }

    if (originalVariant && catalogVariantReferenced(variant.id) && originalVariant.unit !== variant.unit)
    {
      add(`${variant.id}-unit`, `${variant.name}: satuan dengan riwayat stok tidak dapat diganti tanpa proses konversi.`);
    }

    for (const [key, label] of [["weight", "Berat"], ["length", "Panjang"], ["width", "Lebar"], ["height", "Tinggi"]])
    {
      if (!Number.isFinite(variant[key]) || variant[key] <= 0)
      {
        add(`${variant.id}-${key}`, `${variant.name}: ${label} harus lebih dari 0.`);
      }
    }

    if (!Number.isSafeInteger(variant.salePrice) || variant.salePrice < 0 || variant.salePrice >= variant.price)
    {
      if (variant.salePrice !== 0)
      {
        add(`${variant.id}-salePrice`, `${variant.name}: harga diskon harus berupa rupiah bulat di bawah harga normal.`);
      }
    }

    if (variant.salePrice > 0 && (!variant.saleStart || !variant.saleEnd || variant.saleStart > variant.saleEnd))
    {
      add(`${variant.id}-saleEnd`, `${variant.name}: isi periode diskon dengan tanggal akhir setelah atau sama dengan tanggal mulai.`);
    }

    if (product.stockMode === "components" && !live)
    {
      const componentIds = new Set();

      if (!variant.components.length)
      {
        add(`${variant.id}-name`, `${variant.name}: tambahkan minimal satu komponen paket.`);
      }

      for (const component of variant.components)
      {
        const found = findCatalogVariant(component.variantId);

        if (!found || found.product.id === product.id || found.variant.components.length
          || componentIds.has(component.variantId) || !Number.isSafeInteger(component.quantity) || component.quantity <= 0)
        {
          add(`${variant.id}-name`, `${variant.name}: pilih komponen berbeda dengan jumlah bulat lebih dari 0. Paket bertingkat tidak didukung pada pratinjau.`);
        }

        componentIds.add(component.variantId);
      }
    }
  }

  for (const [index, attribute] of product.attributes.entries())
  {
    if (!attribute.name.trim() || !String(attribute.value).trim())
    {
      add(`attribute-${index}-${attribute.name ? "value" : "name"}`, "Nama dan nilai atribut harus diisi, atau hapus baris atribut tersebut.");
    }
  }

  for (const [index, section] of (product.careSections || catalogCareSections(product)).entries())
  {
    if (!section.title.trim() || section.title.length > 120)
    {
      add(`care-${index}-title`, "Isi judul panduan perawatan hingga 120 karakter.");
    }
    if (!section.text.trim() || section.text.length > (live ? 10000 : 4000))
    {
      add(`care-${index}-text`, `Isi petunjuk perawatan hingga ${live ? "10.000" : "4.000"} karakter.`);
    }
  }

  return errors;
}

function productErrorLink(field, message)
{
  const id = `product-${field}`;
  const link = pNode("a", "", message);
  link.href = `#${id}`;
  link.addEventListener("click", (event) =>
  {
    const input = document.getElementById(id);
    if (!input)
    {
      return;
    }
    event.preventDefault();
    input.closest("details")?.setAttribute("open", "");
    const control = window.adminControls?.getControl(input) || input;
    control.scrollIntoView({ block: "center", behavior: "instant" });
    control.focus({ preventScroll: true });
  });
  return link;
}

function showProductErrors(form, errors)
{
  form.querySelectorAll('[aria-invalid="true"]').forEach((input) => input.removeAttribute("aria-invalid"));
  form.querySelectorAll(".product-field-error").forEach((error) => error.hidden = true);
  const summary = form.querySelector(".product-error-summary");
  summary.hidden = false;
  summary.replaceChildren(pNode("strong", "", "Periksa isian berikut sebelum menyimpan."));
  const list = pNode("ul");

  for (const error of errors)
  {
    const input = document.getElementById(`product-${error.field}`);
    const item = pNode("li");
    item.append(productErrorLink(error.field, error.message));
    list.append(item);

    if (input)
    {
      input.setAttribute("aria-invalid", "true");
      const message = document.getElementById(`${input.id}-error`);

      if (message)
      {
        message.hidden = false;
        message.textContent = error.message;
      }
    }
  }

  summary.append(list);
  focusCatalogErrors(summary);
}

function focusCatalogErrors(summary)
{
  summary.focus({ preventScroll: true });
  summary.scrollIntoView({ block: "start", behavior: "instant" });
}

function catalogDraftIsStale()
{
  return productEditBase !== null
    && JSON.stringify(findCatalogProduct()) !== JSON.stringify(productEditBase);
}

function catalogConflictValue(value)
{
  if (value === "active" || value === "inactive")
  {
    return value === "active" ? "Aktif" : "Nonaktif";
  }

  if (Array.isArray(value))
  {
    return value.map((item) =>
    {
      if (typeof item !== "object")
      {
        return catalogCategories.find((category) => category.id === item)?.name || item;
      }

      return item.sku ? `${item.sku}: ${productMoney(item.price)}, ${item.active ? "aktif" : "nonaktif"}`
        : item.name || item.alt || JSON.stringify(item);
    }).join("; ") || "Belum diisi";
  }

  return String(value || "Belum diisi");
}

function showCatalogEditConflict()
{
  const summary = document.getElementById("product-editor-errors");
  const latest = findCatalogProduct();
  summary.hidden = false;
  summary.replaceChildren(
    pNode("h2", "", "Produk berubah saat Anda mengedit"),
    pNode("p", "", "Isian Anda belum disimpan dan tetap tersedia. Periksa perubahan terbaru sebelum melanjutkan.")
  );

  if (latest)
  {
    for (const [field, label] of Object.entries(
    {
      name: "Nama produk", description: "Deskripsi", status: "Status", brand: "Merek",
      categories: "Kategori", primaryCategory: "Kategori utama", handling: "Penanganan",
      care: "Perawatan", shippingNote: "Catatan pengiriman", attributes: "Atribut",
      stockMode: "Perhitungan stok", variants: "Varian dan harga", photos: "Foto"
    }))
    {
      if (JSON.stringify(latest[field]) !== JSON.stringify(productEditBase[field]))
      {
        summary.append(pNode("h3", "", label), catalogFacts(
        [
          ["Versi terbaru", catalogConflictValue(latest[field])],
          ["Isian Anda", catalogConflictValue(productDraft[field])]
        ]));
      }
    }
  }
  else
  {
    summary.append(pNode("p", "", "Produk tidak lagi tersedia. Salin isian yang masih Anda perlukan sebelum kembali ke daftar."));
  }

  const reload = pButton("Muat versi terbaru", "");
  reload.removeAttribute("data-action");
  reload.id = "product-reload-latest";
  reload.disabled = !latest;
  reload.addEventListener("click", async () =>
  {
    if (!await confirmCatalog("Ganti isian dengan versi terbaru?",
      ["Perubahan Anda yang belum disimpan akan dibuang. Pilih Kembali jika masih ingin menyalin atau memeriksa isian."], "Muat versi terbaru"))
    {
      return;
    }

    productDraft = null;
    productDirty = false;
    renderProductEditor();
    document.getElementById("product-name").focus();
  });
  summary.append(reload);
  focusCatalogErrors(summary);
}

async function saveCatalogProduct(event)
{
  event.preventDefault();
  if (productSaving)
  {
    return;
  }

  const conflictControl = document.getElementById("product-conflict-save");
  if (productEditBase && conflictControl.checked && window.RylvaCatalogPublishingPreview?.enabled)
  {
    conflictControl.checked = false;
    const latest = findCatalogProduct();
    if (latest)
    {
      latest.name += " — diperbarui";
      catalogHistory(latest, "Perubahan bersamaan contoh", "Simulasi perubahan oleh Admin lain, hanya di memori pratinjau.");
    }
  }

  if (catalogDraftIsStale())
  {
    showCatalogEditConflict();
    return;
  }

  const errors = validateCatalogProduct(productDraft);

  if (catalogState.mode === "edit" && productDraft.editReason.trim().length < 5)
  {
    errors.push({ field: "editReason", message: "Tuliskan alasan perubahan minimal 5 karakter." });
  }

  if (errors.length)
  {
    showProductErrors(event.currentTarget, errors);
    return;
  }

  const form = event.currentTarget;
  const original = findCatalogProduct();
  const priceChanges = [];
  const guardedChanges = [];

  if (original)
  {
    for (const variant of productDraft.variants)
    {
      const previous = original.variants.find((entry) => entry.id === variant.id);

      if (!previous)
      {
        continue;
      }

      const before = catalogFinalPrice(previous);
      const after = catalogFinalPrice(variant);

      if (previous.price !== variant.price || before !== after || previous.salePrice !== variant.salePrice
        || previous.saleStart !== variant.saleStart || previous.saleEnd !== variant.saleEnd)
      {
        const change = `${variant.sku}: harga normal ${productMoney(previous.price)} menjadi ${productMoney(variant.price)}; ` +
          `harga berlaku ${productMoney(before)} menjadi ${productMoney(after)}.` +
          (variant.salePrice > 0 ? ` Diskon ${productMoney(variant.salePrice)}, ${variant.saleStart} sampai ${variant.saleEnd}.` : "");
        priceChanges.push(change);
        const previousPlannedPrice = previous.salePrice > 0 ? previous.salePrice : previous.price;
        const plannedPrice = variant.salePrice > 0 ? variant.salePrice : variant.price;

        if (Math.abs(variant.price - previous.price) / previous.price > productLimits.priceChange
          || Math.abs(after - before) / before > productLimits.priceChange
          || Math.abs(plannedPrice - previousPlannedPrice) / previousPlannedPrice > productLimits.priceChange)
        {
          guardedChanges.push(change);
        }
      }
    }
  }

  const waiting = original ? catalogReservations.filter((entry) =>
  {
    return original.variants.some((variant) => variant.id === entry.variantId) && entry.status === "active";
  }).length : 0;
  const deactivating = original?.status === "active" && productDraft.status === "inactive";

  if (guardedChanges.length || deactivating)
  {
    const accepted = await confirmCatalog(guardedChanges.length ? "Perubahan harga lebih dari 50%" : "Nonaktifkan produk?",
    [
      ...guardedChanges,
      ...(deactivating ? ["Produk akan disembunyikan dari katalog pembelian baru."] : []),
      `${waiting} pesanan Menunggu Pembayaran tetap memakai harga snapshot. Reservasi dan stok pesanan lama tidak diubah.`,
      guardedChanges.length ? "Perubahan harga besar dicatat sebagai peringatan SuperAdmin pada pratinjau ini." : ""
    ].filter(Boolean), "Simpan perubahan");

    if (!accepted)
    {
      return;
    }
  }

  const saved = structuredClone(productDraft);
  saved.name = saved.name.trim();
  saved.careSections.forEach((section) =>
  {
    section.title = section.title.trim();
    section.text = section.text.trim();
  });
  saved.variants.forEach((variant) => variant.sku = variant.sku.trim().toLocaleUpperCase("id"));
  const reason = saved.editReason || "Produk baru ditambahkan melalui form katalog.";
  delete saved.editReason;
  const success = await saveCatalog(() =>
  {
    if (catalogDraftIsStale())
    {
      throw new Error("Produk berubah saat Anda mengedit. Isian Anda belum disimpan.");
    }

    if (original)
    {
      Object.assign(original, saved);
      delete original.care;
      catalogHistory(original, "Katalog diperbarui", [reason, ...priceChanges].join(" "));
    }
    else
    {
      catalogProducts.push(saved);
      catalogHistory(saved, "Produk ditambahkan", reason);
    }
    catalogPublishedProductIds.add(saved.id);

    if (guardedChanges.length)
    {
      catalogNotices.push({ productId: saved.id, text: guardedChanges.join(" "), actor: catalogActor() });
    }
  }, guardedChanges.length ? "Produk disimpan. Peringatan perubahan harga besar dicatat untuk SuperAdmin."
    : "Produk disimpan. Harga pesanan yang sudah dibuat tetap memakai snapshot.", form);

  if (success)
  {
    catalogState.product = saved.id;
    catalogState.mode = "view";
    catalogState.tab = "info";
    catalogLoadState = "full";
    productDraft = null;
    writeCatalogUrl();
    renderCatalog();
    window.scrollTo(0, 0);
  }
  else if (catalogDraftIsStale())
  {
    document.getElementById("product-feedback").hidden = true;
    showCatalogEditConflict();
  }
}

async function uploadCatalogPhotos(event)
{
  if (window.RylvaProductsLiveEditor)
  {
    await window.RylvaProductsLiveEditor.upload([...event.target.files]);
    return;
  }
  const files = [...event.target.files];
  const errorMessages = [];

  for (const file of files)
  {
    if (productDraft.photos.length >= productLimits.photos)
    {
      errorMessages.push("Maksimal delapan foto per produk.");
      break;
    }

    if (!["image/jpeg", "image/png", "image/webp"].includes(file.type) || file.size > productLimits.fileBytes)
    {
      errorMessages.push(`${file.name}: gunakan JPG, PNG, atau WebP maksimal 5 MB.`);
      continue;
    }

    const url = URL.createObjectURL(file);

    try
    {
      const image = new Image();
      image.src = url;
      await image.decode();
      catalogObjectUrls.add(url);
      productDraft.photos.push({ url, file, name: file.name, alt: productDraft.name || "Foto produk" });
      markProductDirty();
    }
    catch
    {
      URL.revokeObjectURL(url);
      errorMessages.push(`${file.name}: gambar tidak dapat dibaca. Pilih berkas lain.`);
    }
  }

  refreshProductEditor();
  document.getElementById("product-photo-error").textContent = errorMessages.join(" ");
}

async function productEditorAction(button)
{
  const action = button.dataset.action;

  if (!productDraft)
  {
    await productTaskAction(button);
    return;
  }

  const variant = productDraft.variants.find((entry) => entry.id === button.dataset.variant);
  const index = Number(button.dataset.index);
  let focusedVariant = "";

  if (action === "add-variant")
  {
    if (window.RylvaProductsLiveEditor)
    {
      const generator = document.getElementById("variant-editor-generator");
      productVariantEditorId = "generator";
      generator.open = true;
      const attribute = document.getElementById("product-option-0-name");
      const field = attribute.disabled ? document.getElementById("product-option-0-values") : attribute;
      (field.disabled ? generator.querySelector("summary") : window.adminControls?.getControl(field) || field).focus();
      return;
    }

    const next = blankCatalogVariant();
    next.name = `Varian ${productDraft.variants.length + 1}`;
    productDraft.variants.push(next);
    productVariantEditorId = next.id;
    focusedVariant = next.id;
  }
  else if (action === "remove-variant")
  {
    if (productDraft.variants.length <= 1)
    {
      catalogFeedback("Produk membutuhkan minimal satu varian.", true);
      return;
    }

    if (variant.primarySku || catalogVariantReferenced(variant.id))
    {
      return;
    }

    productDraft.variants = productDraft.variants.filter((entry) => entry.id !== variant.id);
  }
  else if (action === "add-attribute")
  {
    productDraft.attributes.push({ name: "", value: "" });
  }
  else if (action === "remove-attribute")
  {
    productDraft.attributes.splice(index, 1);
  }
  else if (action === "add-care" && productDraft.careSections.length < productCareLimit)
  {
    productDraft.careSections.push({ title: "", text: "", icon: "beginner" });
    markProductDirty();
    refreshProductEditor();
    document.getElementById(`product-care-${productDraft.careSections.length - 1}-title`).focus();
    return;
  }
  else if (action === "remove-care")
  {
    productDraft.careSections.splice(index, 1);
    markProductDirty();
    refreshProductEditor();
    document.querySelector('[data-action="add-care"]').focus();
    return;
  }
  else if (action === "example-photo")
  {
    if (productDraft.photos.length >= productLimits.photos)
    {
      catalogFeedback("Maksimal delapan foto per produk.", true);
      return;
    }

    const key = ["florist", "customBouquet"].includes(productDraft.type) ? "bouquet" : productDraft.type === "plant" ? "plant" : "garden";
    if (window.RylvaProductsLiveEditor)
    {
      await window.RylvaProductsLiveEditor.uploadExample(catalogPhotos[key]);
      return;
    }
    productDraft.photos.push(structuredClone(catalogPhotos[key]));
  }
  else if (action === "remove-photo")
  {
    productDraft.photos.splice(index, 1);
  }
  else if (action === "main-photo")
  {
    productDraft.photos.unshift(...productDraft.photos.splice(index, 1));
  }
  else if (action === "add-component")
  {
    variant.components.push({ variantId: "", quantity: 1 });
  }
  else if (action === "remove-component")
  {
    variant.components.splice(index, 1);
  }
  else if (action === "generate-variants")
  {
    const liveEditor = window.RylvaProductsLiveEditor;
    if (liveEditor)
    {
      const result = liveEditor.addCombinations();
      focusedVariant = result.variantId;
      if (!focusedVariant)
      {
        const feedback = document.getElementById("product-combination-feedback");
        feedback.classList.toggle("product-feedback--error", Boolean(result.error));
        feedback.hidden = false;
        feedback.textContent = result.message;
        feedback.scrollIntoView({ block: "center" });
        return;
      }
    }
    else
    {
      const options = productDraft.variantOptions.filter((option) => option.name.trim() || option.values.trim());
      const lists = options.map((option) => [...new Set(option.values.split(",").map((value) => value.trim()).filter(Boolean))]);
      if (!options.length || options.some((option, index) => !option.name.trim() || !lists[index].length))
      {
        catalogFeedback("Isi nama pilihan dan nilainya sebelum membuat kombinasi.", true);
        return;
      }

      const combinations = lists.reduce((rows, values) => rows.flatMap((row) => values.map((value) => [...row, value])), [[]]);
      if (combinations.length > 30)
      {
        catalogFeedback("Batasi kombinasi menjadi maksimal 30 varian per pembuatan pada pratinjau ini.", true);
        return;
      }

      for (const combination of combinations)
      {
        const name = combination.map((value, index) => `${options[index].name}: ${value}`).join(", ");
        if (!productDraft.variants.some((entry) => entry.name === name))
        {
          const next = blankCatalogVariant();
          next.name = name;
          next.sku = `RG-NEW-${productSequence}`;
          productDraft.variants.push(next);
          focusedVariant ||= next.id;
        }
      }
    }

    if (focusedVariant)
    {
      productVariantEditorId = focusedVariant;
    }
  }
  else
  {
    return;
  }

  markProductDirty();
  refreshProductEditor();

  if (focusedVariant)
  {
    document.getElementById(`variant-editor-${focusedVariant}`)?.scrollIntoView({ block: "start" });
    document.getElementById(`product-${focusedVariant}-name`)?.focus({ preventScroll: true });
  }
}

function renderProductTask()
{
  const root = document.getElementById("product-task-view");
  root.replaceChildren();
  const back = pButton("Kembali tanpa menyimpan", "cancel-task");
  back.className = "queue-text-button back-button";
  back.prepend(pIcon("chevron"));
  root.append(back);

  if (productTask.kind === "categories")
  {
    renderCategoryTask(root);
    return;
  }

  const form = pNode("form", "product-form-section");
  form.id = "product-stock-form";
  form.noValidate = true;
  const error = pNode("div", "product-error-summary");
  error.hidden = true;
  error.tabIndex = -1;
  error.setAttribute("role", "alert");
  form.append(error);
  const layout = pNode("div", "product-task-layout");
  const aside = pNode("aside");

  if (productTask.kind === "movement")
  {
    renderMovementTask(form, aside);
  }
  else
  {
    renderApprovalTask(form, aside);
  }

  layout.append(form, aside);
  root.append(layout);

  if (productTask.kind === "movement")
  {
    syncMovementQuantityBounds();
    renderMovementPreview();
  }

  window.adminControls?.enhanceSelects();
}

function taskField(key, label, type, options = {})
{
  return productField(`task-${key}`, label, type, productTask.values[key],
  {
    ...options,
    bind: (value) => productTask.values[key] = value
  });
}

function refreshProductTask()
{
  const focusedId = document.activeElement?.id;
  const scrollPosition = scrollY;
  renderProductTask();
  document.getElementById(focusedId)?.focus({ preventScroll: true });
  window.scrollTo(0, scrollPosition);
}

function renderMovementTask(form, aside)
{
  const receipt = productTask.receipt;
  const locations = receipt?.locations || productLocations;
  const variants = receipt?.variants || catalogProducts.flatMap((product) => product.variants
    .filter((variant) => !variant.components.length)
    .map((variant) => [variant.id, `${variant.sku}, ${product.name}, ${variant.unit}`]));
  productTask.values ||=
  {
    variant: productTask.variant || variants[0]?.[0] || "",
    type: "receipt",
    quantity: "",
    destination: receipt ? Object.keys(locations).find((key) => key !== catalogState.location) || ""
      : catalogState.location === "pusat" ? "toko" : "pusat",
    reason: "",
    reference: "",
    batch: "",
    expires: ""
  };
  const values = productTask.values;
  const found = findCatalogVariant(values.variant);
  form.append(pNode("h2", "", "Rincian mutasi"));
  form.append(pNode("p", "product-help", `Lokasi sumber: ${locations[catalogState.location]}. Setiap perubahan memerlukan alasan dan referensi.`));
  const fields = pNode("div", "product-fields");
  fields.append(
    taskField("variant", "Produk / SKU", "select",
    {
      required: true, wide: true, choices: variants,
      searchable: true,
      change: () =>
      {
        values.batch = "";
        values.expires = "";
        refreshProductTask();
      }
    }),
    taskField("type", "Jenis mutasi", "select",
    {
      required: true,
      choices: receipt ? receipt.types : [["receipt", "Barang masuk"], ["adjustment", "Penyesuaian stok"], ["damage", "Rusak / buang"], ["transfer", "Transfer lokasi"]],
      change: refreshProductTask
    }),
    taskField("quantity", values.type === "adjustment" ? "Perubahan jumlah (+/−)"
      : values.type === "transfer" ? "Jumlah dipindahkan"
      : values.type === "damage" ? "Jumlah dikurangi" : "Jumlah diterima", "number",
    {
      required: true, preserveEmpty: true,
      min: values.type === "adjustment" ? -catalogStock(found?.variant || { id: "", components: [] }).available : 1,
      help: values.type === "adjustment" ? "Gunakan angka positif untuk menambah, negatif untuk mengurangi."
        : `Bilangan bulat dalam satuan ${found?.variant.unit || "jual"}.`
    })
  );
  const quantityInput = fields.querySelector("#product-task-quantity");
  quantityInput.addEventListener("keydown", (event) =>
  {
    const blocked = ["e", "E", ".", ","];

    if (values.type !== "adjustment")
    {
      blocked.push("-", "+");
    }

    if (blocked.includes(event.key))
    {
      event.preventDefault();
    }
  });
  quantityInput.addEventListener("input", () => syncMovementQuantityBounds(true), { capture: true });

  if (values.type === "transfer")
  {
    fields.append(taskField("destination", "Lokasi tujuan", "select",
    {
      required: true,
      choices: Object.entries(locations).filter(([key]) => key !== catalogState.location)
    }));
  }

  if (found?.variant.batchTracked)
  {
    fields.append(
      taskField("batch", "Nomor batch / lot", "text",
      {
        required: true,
        help: values.type === "receipt" ? "Gunakan nomor batch yang tercantum pada barang yang diterima." : "Untuk pengurangan atau transfer, gunakan nomor batch yang tersedia di lokasi sumber."
      }),
      taskField("expires", "Tanggal kedaluwarsa", "date",
      {
        help: "Wajib saat menambah batch baru. Transfer mengikuti kedaluwarsa batch asal."
      })
    );
    const batches = found.variant.batches.filter((batch) => batch.location === catalogState.location && batch.quantity > 0)
      .sort((first, second) => first.expires.localeCompare(second.expires));
    form.append(pNote(batches.length ? `Batch tersedia: ${batches.map((batch) => `${batch.id} (${batch.quantity} ${found.variant.unit}, ${productDate(batch.expires)})`).join("; ")}.`
      : "Belum ada batch di lokasi ini. Penerimaan memerlukan nomor batch dan kedaluwarsa."));
  }

  fields.append(
    taskField("reference", "Referensi dokumen", "text",
    {
      required: true, maxLength: 100,
      help: "Contoh: nomor penerimaan, stok opname, atau dokumen transfer."
    }),
    taskField("reason", "Alasan / catatan", "textarea", { required: true, wide: true, maxLength: receipt ? 380 : 1000 })
  );
  form.append(fields);

  if (values.type === "adjustment")
  {
    form.append(pNote(receipt ? `Penyesuaian di atas ${receipt.adjustmentLimit} unit memerlukan keputusan SuperAdmin lain. Saldo belum berubah sebelum disetujui.` : catalogState.role === "admin"
      ? "Penyesuaian lebih dari 20 unit akan diajukan ke SuperAdmin. Saldo tidak berubah sebelum disetujui."
      : "SuperAdmin dapat mencatat penyesuaian. Alasan, jumlah, dan pelaku tetap dicatat dalam mutasi."));
  }

  const preview = pNode("div");
  preview.id = "stock-change-preview";
  const buttons = pNode("div", "work-form-footer");
  const submit = pNode("button", "queue-button queue-button--primary", "Periksa dan simpan");
  submit.type = "submit";
  submit.id = "save-movement";
  const quantityNotice = pNode("p", "product-quantity-limit");
  quantityNotice.id = "product-quantity-limit";
  quantityNotice.hidden = true;
  quantityNotice.setAttribute("role", "status");
  quantityInput.setAttribute("aria-describedby", `${quantityInput.getAttribute("aria-describedby")} product-quantity-limit`);
  quantityInput.parentElement.append(quantityNotice);
  buttons.append(pButton("Batal", "cancel-task"), submit);
  form.append(preview, buttons);
  form.addEventListener("input", () =>
  {
    syncMovementQuantityBounds();
    renderMovementPreview();
  });
  form.addEventListener("submit", receipt?.submit || submitCatalogMovement);
  aside.append(pNode("h2", "", "Saldo sebelum perubahan"));

  if (found)
  {
    const stock = catalogStock(found.variant);
    aside.append(catalogFacts(
    [
      ["SKU", found.variant.sku],
      ["Saldo stok jual", `${stock.balance} ${found.variant.unit}`],
      ["Reservasi aktif", `${stock.reserved} ${found.variant.unit}`],
      ["Tersedia", catalogStockBadge(found.variant)]
    ]));
  }

  aside.append(pNote("Mutasi tidak boleh membuat saldo kurang dari reservasi aktif. Bahan produksi buket tidak tercampur di sini."));
  renderMovementPreview();
}

function movementDelta(values)
{
  return ["damage", "transfer"].includes(values.type) ? -Number(values.quantity) : Number(values.quantity);
}

function movementQuantityBounds(values)
{
  const found = findCatalogVariant(values.variant);

  if (!found)
  {
    return { min: 0, max: 0, available: 0, disabled: true, unit: "unit" };
  }

  const stock = catalogStock(found.variant);
  const batch = found.variant.batches.find((entry) => entry.id === values.batch && entry.location === catalogState.location);
  const available = Math.min(stock.available, batch ? batch.quantity : stock.available);
  const reducing = ["damage", "transfer"].includes(values.type);
  return {
    min: values.type === "adjustment" ? -available : reducing && available === 0 ? 0 : 1,
    max: reducing ? available : (productTask?.receipt ? 2147483647 : Number.MAX_SAFE_INTEGER) - stock.balance,
    available,
    disabled: reducing && available === 0,
    unit: found.variant.unit
  };
}

function syncMovementQuantityBounds(report = false)
{
  const input = document.getElementById("product-task-quantity");

  if (!input || productTask?.kind !== "movement")
  {
    return;
  }

  const values = productTask.values;
  const bounds = movementQuantityBounds(values);
  const notice = document.getElementById("product-quantity-limit");
  input.min = bounds.min;
  input.max = bounds.max;
  input.step = "1";
  input.disabled = bounds.disabled;

  if (bounds.disabled)
  {
    input.value = "0";
    values.quantity = 0;
    notice.hidden = false;
    notice.textContent = "Stok bebas 0. Pengurangan atau transfer tidak tersedia; pilih SKU lain atau catat barang masuk.";
  }
  else if (input.value !== "" && Number.isFinite(Number(input.value)))
  {
    const quantity = Number(input.value);
    const bounded = Math.max(bounds.min, Math.min(bounds.max, Math.trunc(quantity)));

    if (bounded !== quantity)
    {
      input.value = String(bounded);
      values.quantity = bounded;
      notice.hidden = false;
      notice.textContent = !Number.isInteger(quantity)
        ? `Jumlah harus bilangan bulat. Nilai disesuaikan menjadi ${bounded} ${bounds.unit}.`
        : quantity < bounds.min && bounds.min === 1
          ? "Jumlah harus positif. Nilai dibatasi minimal 1."
          : quantity > bounds.max && !["damage", "transfer"].includes(values.type)
            ? "Jumlah melampaui batas bilangan bulat yang dapat disimpan dengan tepat."
            : `Jumlah dibatasi sesuai stok bebas: maksimal pengurangan ${bounds.available} ${bounds.unit}.`;
    }
    else if (report)
    {
      notice.hidden = true;
    }
  }
  else if (report)
  {
    notice.hidden = true;
  }

  const quantity = Number(input.value);
  const valid = input.value !== "" && Number.isSafeInteger(quantity) && quantity !== 0
    && quantity >= bounds.min && quantity <= bounds.max && !bounds.disabled;
  document.getElementById("save-movement").disabled = !valid || productSaving;
}

function renderMovementPreview()
{
  const root = document.getElementById("stock-change-preview");

  if (!root || !productTask?.values)
  {
    return;
  }

  const values = productTask.values;
  const found = findCatalogVariant(values.variant);
  root.replaceChildren();

  if (!found || !values.quantity)
  {
    return;
  }

  const stock = catalogStock(found.variant);
  const delta = movementDelta(values);
  const bounds = movementQuantityBounds(values);

  if (!Number.isSafeInteger(Number(values.quantity)) || Number(values.quantity) < bounds.min
    || Number(values.quantity) > bounds.max || stock.balance + delta < stock.reserved)
  {
    return;
  }
  const receipt = productTask.receipt;
  const pending = values.type === "adjustment" && (receipt ? Math.abs(delta) > receipt.adjustmentLimit
    : catalogState.role === "admin" && Math.abs(delta) > productLimits.adjustment);
  root.append(pNote(pending
    ? `Pengajuan ${delta > 0 ? "+" : ""}${delta} ${found.variant.unit}; saldo tetap ${stock.balance} sampai disetujui SuperAdmin.`
    : `Saldo ${stock.balance} menjadi ${stock.balance + delta} ${found.variant.unit}; tersedia setelah perubahan ${stock.balance + delta - stock.reserved}.`,
  stock.balance + delta < stock.reserved));
}

function validateCatalogMovement(values, locationId = catalogState.location)
{
  const errors = [];
  const add = (field, message) => errors.push({ field: `task-${field}`, message });
  const found = findCatalogVariant(values.variant);
  const quantity = Number(values.quantity);

  if (!["receipt", "adjustment", "damage", "transfer"].includes(values.type))
  {
    add("type", "Pilih jenis mutasi yang tersedia.");
  }

  if (!found || found.variant.components.length)
  {
    add("variant", "Pilih SKU dengan stok mandiri. Stok paket komponen tidak dapat diubah langsung.");
    return errors;
  }

  if (!Number.isSafeInteger(quantity) || quantity === 0 || (values.type !== "adjustment" && quantity < 0))
  {
    add("quantity", "Jumlah harus bilangan bulat bukan 0. Gunakan jumlah positif kecuali pada penyesuaian.");
  }

  if (values.reason.trim().length < 5)
  {
    add("reason", "Tuliskan alasan minimal 5 karakter.");
  }

  if (!values.reference.trim())
  {
    add("reference", "Isi referensi dokumen agar mutasi dapat ditelusuri.");
  }

  const stock = catalogStock(found.variant, locationId);
  const delta = movementDelta(values);

  if (!Number.isSafeInteger(stock.balance + delta))
  {
    add("quantity", "Jumlah melampaui batas bilangan bulat yang dapat disimpan dengan tepat.");
  }

  if (stock.balance + delta < stock.reserved)
  {
    add("quantity", `Pengurangan melampaui stok bebas. Maksimal ${stock.available} ${found.variant.unit}; ${stock.reserved} sedang direservasi.`);
  }

  if (values.type === "transfer" && (!productLocations[values.destination] || values.destination === locationId))
  {
    add("destination", "Lokasi tujuan harus berbeda dari lokasi sumber.");
  }

  if (found.variant.batchTracked)
  {
    const batch = found.variant.batches.find((entry) => entry.id === values.batch && entry.location === locationId);

    if (!values.batch.trim())
    {
      add("batch", "Isi nomor batch / lot.");
    }

    if (delta < 0 && (!batch || batch.quantity < Math.abs(delta)))
    {
      add("batch", "Batch tidak ditemukan atau jumlah pada batch tersebut tidak mencukupi.");
    }

    if (delta > 0 && !batch && (!values.expires || values.expires <= "2026-11-04"))
    {
      add("expires", "Batch baru memerlukan tanggal kedaluwarsa setelah tanggal contoh hari ini.");
    }

    if (delta > 0 && batch && values.expires && values.expires !== batch.expires)
    {
      add("expires", "Kedaluwarsa tidak cocok dengan batch yang sudah ada. Gunakan nomor batch berbeda.");
    }
  }

  return errors;
}

function updateCatalogBatch(variant, locationId, batchId, quantity, expires)
{
  if (!variant.batchTracked)
  {
    return;
  }

  const batch = variant.batches.find((entry) => entry.id === batchId && entry.location === locationId);

  if (batch)
  {
    batch.quantity += quantity;
  }
  else
  {
    variant.batches.push({ id: batchId, location: locationId, quantity, expires });
  }
}

function recordCatalogMovement(values, locationId = catalogState.location)
{
  const errors = validateCatalogMovement(values, locationId);

  if (errors.length)
  {
    throw new Error(errors[0].message);
  }

  const found = findCatalogVariant(values.variant);
  const quantity = movementDelta(values);
  const typeNames = { receipt: "Barang masuk", adjustment: "Penyesuaian", damage: "Rusak / buang", transfer: "Transfer keluar" };
  const batch = found.variant.batches.find((entry) => entry.id === values.batch && entry.location === locationId);
  const expires = batch?.expires || values.expires;
  const entry =
  {
    id: `movement-${++productSequence}`,
    variantId: values.variant,
    location: locationId,
    quantity,
    type: typeNames[values.type],
    reason: values.reason.trim(),
    reference: values.reference.trim(),
    actor: catalogActor(),
    at: productSnapshotAt.toISOString(),
    batch: found.variant.batchTracked ? values.batch : ""
  };
  catalogLedger.push(entry);
  updateCatalogBatch(found.variant, locationId, values.batch, quantity, expires);

  if (values.type === "transfer")
  {
    catalogLedger.push(
    {
      ...entry,
      id: `movement-${++productSequence}`,
      location: values.destination,
      quantity: -quantity,
      type: "Transfer masuk",
      linkedEntry: entry.id
    });
    updateCatalogBatch(found.variant, values.destination, values.batch, -quantity, expires);
  }

  catalogHistory(found.product, `${typeNames[values.type]} ${quantity > 0 ? "+" : ""}${quantity} ${found.variant.unit}`,
    `${values.reason}. Referensi ${values.reference}. Lokasi ${productLocations[locationId]}.`);
}

async function submitCatalogMovement(event)
{
  event.preventDefault();
  const values = structuredClone(productTask.values);
  const errors = validateCatalogMovement(values);

  if (errors.length)
  {
    showProductErrors(event.currentTarget, errors);
    return;
  }

  const form = event.currentTarget;
  const found = findCatalogVariant(values.variant);
  const pending = catalogState.role === "admin" && values.type === "adjustment"
    && Math.abs(Number(values.quantity)) > productLimits.adjustment;
  const stock = catalogStock(found.variant);
  const accepted = await confirmCatalog(pending ? "Ajukan penyesuaian ke SuperAdmin?" : "Simpan mutasi stok?",
  [
    `${found.variant.sku}, ${productLocations[catalogState.location]}.`,
    pending ? "Saldo belum berubah sampai penyesuaian disetujui."
      : `Saldo ${stock.balance} menjadi ${stock.balance + movementDelta(values)} ${found.variant.unit}.`,
    values.type === "transfer" ? `Lokasi tujuan ${productLocations[values.destination]} menerima ${values.quantity} ${found.variant.unit}.` : "",
    `Referensi: ${values.reference}. Alasan: ${values.reason}.`
  ].filter(Boolean), pending ? "Ajukan" : "Simpan mutasi");

  if (!accepted)
  {
    return;
  }

  const success = await saveCatalog(() =>
  {
    if (pending)
    {
      catalogApprovals.push(
      {
        ...values,
        id: `adjustment-${++productSequence}`,
        variantId: values.variant,
        location: catalogState.location,
        quantity: Number(values.quantity),
        actor: catalogActor(),
        at: productSnapshotAt.toISOString(),
        status: "pending"
      });
      catalogHistory(found.product, "Penyesuaian diajukan", `${values.quantity} ${found.variant.unit}; ${values.reason}; ${values.reference}.`);
    }
    else
    {
      recordCatalogMovement(values);
    }
  }, pending ? "Pengajuan tersimpan. Saldo menunggu persetujuan SuperAdmin." : "Mutasi tersimpan dan saldo diperbarui.", form);

  if (success)
  {
    productTask = null;
    catalogState.mode = "view";

    if (pending)
    {
      catalogState.product = "";
      catalogState.workspace = "approvals";
    }
    else if (catalogState.product)
    {
      catalogState.tab = "stock";
    }
    else
    {
      catalogState.workspace = "movements";
    }

    writeCatalogUrl();
    renderCatalog();
    window.scrollTo(0, 0);
  }
}

function renderApprovalTask(form, aside)
{
  const request = catalogApprovals.find((entry) => entry.id === productTask.request);

  if (!request || catalogState.role !== "superadmin" || request.status !== "pending")
  {
    form.append(pNote("Pengajuan ini tidak tersedia untuk diputuskan oleh profil saat ini.", true));
    return;
  }

  productTask.values ||= { decision: "approve", reason: "" };
  const found = findCatalogVariant(request.variantId);
  const stock = catalogStock(found.variant, request.location);
  form.append(pNode("h2", "", `${found.product.name}, ${found.variant.sku}`));
  form.append(pNote(`${request.actor} mengajukan ${request.quantity > 0 ? "+" : ""}${request.quantity} ${found.variant.unit}. ${request.reason}`));
  form.append(catalogFacts(
  [
    ["Lokasi", productLocations[request.location]],
    ["Referensi", request.reference],
    ["Saldo saat ini", `${stock.balance} ${found.variant.unit}`],
    ["Setelah disetujui", `${stock.balance + request.quantity} ${found.variant.unit}`]
  ]));
  const fields = pNode("div", "product-fields");
  fields.append(
    taskField("decision", "Keputusan", "select",
    {
      required: true, choices: [["approve", "Setujui penyesuaian"], ["reject", "Tolak pengajuan"]]
    }),
    taskField("reason", "Alasan keputusan", "textarea", { required: true, wide: true, maxLength: 1000 })
  );
  const actions = pNode("div", "work-form-footer");
  const submit = pNode("button", "queue-button queue-button--primary", "Simpan keputusan");
  submit.type = "submit";
  submit.id = "save-adjustment-decision";
  actions.append(pButton("Batal", "cancel-task"), submit);
  form.append(fields, actions);
  form.addEventListener("submit", submitCatalogApproval);
  aside.append(pNode("h2", "", "Pemeriksaan SuperAdmin"));
  aside.append(pNote("Persetujuan memeriksa kembali saldo dan reservasi terkini. Menolak pengajuan tidak mengubah stok."));
}

async function submitCatalogApproval(event)
{
  event.preventDefault();
  const form = event.currentTarget;
  const values = structuredClone(productTask.values);
  const request = catalogApprovals.find((entry) => entry.id === productTask.request);

  if (catalogState.role !== "superadmin" || !request || request.status !== "pending")
  {
    catalogFeedback("Keputusan tidak dapat diterapkan pada profil atau status pengajuan ini.", true);
    return;
  }

  const errors = [];

  if (values.reason.trim().length < 5)
  {
    errors.push({ field: "task-reason", message: "Tuliskan alasan keputusan minimal 5 karakter." });
  }

  if (values.decision === "approve")
  {
    errors.push(...validateCatalogMovement(
    {
      variant: request.variantId,
      type: "adjustment",
      quantity: request.quantity,
      reason: request.reason,
      reference: request.reference,
      batch: request.batch || "",
      expires: request.expires || ""
    }, request.location));
  }

  if (errors.length)
  {
    showProductErrors(form, errors);
    return;
  }

  if (!await confirmCatalog("Simpan keputusan penyesuaian?",
    [values.decision === "approve" ? "Saldo stok akan berubah dan mutasi dicatat sekali." : "Pengajuan ditolak. Saldo stok tidak berubah.", values.reason],
  values.decision === "approve" ? "Setujui" : "Tolak"))
  {
    return;
  }

  if (await saveCatalog(() =>
  {
    if (request.status !== "pending")
    {
      throw new Error("Pengajuan sudah diputuskan. Muat kembali daftar persetujuan.");
    }

    if (values.decision === "approve")
    {
      recordCatalogMovement(
      {
        variant: request.variantId,
        type: "adjustment",
        quantity: request.quantity,
        reason: `${request.reason}. Disetujui: ${values.reason}`,
        reference: request.reference,
        batch: request.batch || "",
        expires: request.expires || ""
      }, request.location);
    }

    request.status = values.decision === "approve" ? "approved" : "rejected";
    request.checker = catalogActor();
    request.decisionReason = values.reason.trim();
    catalogHistory(findCatalogVariant(request.variantId).product, "Keputusan penyesuaian stok", `${request.status}: ${values.reason}`);
  }, "Keputusan tersimpan dan riwayat diperbarui.", form))
  {
    productTask = null;
    catalogState.product = "";
    catalogState.workspace = "approvals";
    writeCatalogUrl();
    renderCatalog();
    window.scrollTo(0, 0);
  }
}

function renderCategoryTask(root)
{
  productTask.categories ||= structuredClone(catalogCategories);
  const form = pNode("form", "product-form-section");
  form.id = "product-category-form";
  form.noValidate = true;
  const error = pNode("div", "product-error-summary");
  error.hidden = true;
  error.tabIndex = -1;
  error.setAttribute("role", "alert");
  form.append(pNode("h2", "", "Kategori katalog"), pNode("p", "product-help", "Perubahan kategori disimpan sekaligus. Kategori yang dipakai produk tidak dapat dihapus."), error);

  productTask.categories.forEach((category, index) =>
  {
    const usage = catalogProducts.filter((product) => product.categories.includes(category.id)).length;
    const row = pNode("div", "product-attribute-row");
    const remove = pButton("Hapus", "remove-category", false, { index });
    remove.disabled = usage > 0;
    row.append(
      productField(`category-name-${index}`, "Nama kategori", "text", category.name,
      {
        required: true, maxLength: 80, bind: (value) => category.name = value
      }),
      pNode("p", "product-help", `${usage} produk terkait${usage > 0 ? "; hapus tidak tersedia" : ""}.`),
      remove
    );
    form.append(row);
  });
  form.append(pButton("Tambah kategori", "add-category"));
  const actions = pNode("div", "work-form-footer");
  const submit = pNode("button", "queue-button queue-button--primary", "Simpan kategori");
  submit.type = "submit";
  actions.append(pButton("Batal", "cancel-task"), submit);
  form.append(actions);
  form.addEventListener("submit", async (event) =>
  {
    event.preventDefault();
    const names = new Set();
    const errors = [];

    productTask.categories.forEach((category, index) =>
    {
      const name = category.name.trim().toLocaleLowerCase("id");

      if (name.length < 2 || names.has(name))
      {
        errors.push({ field: `category-name-${index}`, message: "Nama kategori minimal dua karakter dan tidak boleh duplikat." });
      }

      names.add(name);
    });

    if (errors.length)
    {
      showProductErrors(form, errors);
      return;
    }

    const saved = structuredClone(productTask.categories);

    if (await saveCatalog(() => catalogCategories.splice(0, catalogCategories.length, ...saved), "Kategori disimpan.", form))
    {
      productTask = null;
      renderCatalog();
    }
  });
  root.append(form);
}

async function productTaskAction(button)
{
  if (!productTask || productTask.kind !== "categories")
  {
    return;
  }

  if (button.dataset.action === "add-category")
  {
    productTask.categories.push({ id: `category-${++productSequence}`, name: "", active: true });
  }
  else if (button.dataset.action === "remove-category")
  {
    const index = Number(button.dataset.index);
    const category = productTask.categories[index];

    if (catalogProducts.some((product) => product.categories.includes(category.id)))
    {
      return;
    }

    productTask.categories.splice(index, 1);
  }
  else
  {
    return;
  }

  markProductDirty();
  refreshProductTask();
}
