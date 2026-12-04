"use strict";

const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");
const { spawnSync } = require("node:child_process");
const acorn = require("../testing/node_modules/acorn");
const ROOT = path.resolve(__dirname, "../..");
if (!fs.existsSync(path.join(ROOT, "public/assets/images/social/rylva-green-share.png")))
{
  throw new Error("Build the shared image before preparing page metadata.");
}
const PHP = process.env.RYLVA_PHP_BIN || (process.platform === "win32"
  ? path.join(ROOT, "storage/cache/php-8.2.36/php.exe") : "php");
const overrides =
{
  "catalog.html": { description: "Temukan tanaman hias, buket bunga, pot, media tanam, dan alat berkebun dalam katalog RylVa Green." },
  "category.html": { description: "Pilih kategori tanaman hias, buket bunga, pot dan vas, media tanam, serta perlengkapan berkebun RylVa Green." },
  "contact.html": { description: "Hubungi RylVa Green untuk pertanyaan produk, bantuan pesanan, perawatan tanaman, dan rencana kerja sama." },
  "faq.html": { description: "Temukan jawaban seputar akun, pemesanan, pembayaran, pengiriman, dan perawatan tanaman di Pusat Bantuan RylVa Green." },
  "privacy-policy.html": { description: "Pelajari cara RylVa Green mengelola dan melindungi data pribadi, penggunaan informasi, serta hak privasi Anda." },
  "product-detail.html": { title: "Detail Produk | RylVa Green", description: "Lihat rincian produk, pilihan ukuran dan pot, serta informasi perawatan RylVa Green." },
  "care-guide-detail.html": { title: "Detail Panduan Perawatan | RylVa Green", description: "Baca panduan cahaya, penyiraman, media tanam dan perawatan tanaman RylVa Green." }
};

function decode(value)
{
  return value.replace(/&(?:amp|quot|apos|lt|gt);|&#(?:\d+|x[0-9a-f]+);/gi, (entity) =>
  {
    if (entity.startsWith("&#"))
    {
      return String.fromCodePoint(entity[2].toLowerCase() === "x" ? parseInt(entity.slice(3), 16) : parseInt(entity.slice(2), 10));
    }
    return { "&amp;": "&", "&quot;": '"', "&apos;": "'", "&lt;": "<", "&gt;": ">" }[entity.toLowerCase()];
  });
}

function collect(directory)
{
  const pages = {};
  for (const entry of fs.readdirSync(directory, { withFileTypes: true }))
  {
    if (entry.name.startsWith("."))
    {
      continue;
    }
    const filename = path.join(directory, entry.name);
    if (entry.isDirectory())
    {
      Object.assign(pages, collect(filename));
    }
    else if (entry.name.endsWith(".html"))
    {
      const source = fs.readFileSync(filename, "utf8");
      const title = decode(source.match(/<title>(.*?)<\/title>/s)[1]);
      const description = decode(source.match(/<meta name="description" content="([^"]*)"/)?.[1] || "Halaman " + title + ".");
      const route = "/" + path.relative(path.join(ROOT, "public"), filename).split(path.sep).join("/");
      pages[route] = { title, description, indexable: route.startsWith("/pages/public/")
        && !/^error-|^maintenance\./.test(entry.name), ...(overrides[entry.name] || {}) };
    }
  }
  return pages;
}

function readRegistry(filename, property)
{
  const source = fs.readFileSync(path.join(ROOT, "public/assets/js/storefront", filename), "utf8");
  const ast = acorn.parse(source, { ecmaVersion: "latest", sourceType: "script" });
  const statement = ast.body.find((node) => node.type === "ExpressionStatement"
    && node.expression.type === "AssignmentExpression" && node.expression.left.property?.name === property);
  if (!statement)
  {
    throw new Error("Missing existing content registry: " + property);
  }
  const context = { window: {} };
  vm.runInNewContext(source.slice(statement.start, statement.end), context, { timeout: 1000 });
  return context.window[property];
}

const products = readRegistry("storefront-product-preview-data.js", "RylvaStorefrontProductPreviewData").products;
const categories = readRegistry("storefront-shell.js", "RylvaStorefrontCategories").categories;
const guides = readRegistry("care-guides-data.js", "RylvaCareGuidesData").guides;
const items = (records, identify, title) => Object.fromEntries(records.map((record) => [record[identify],
  { title: title(record) + " | RylVa Green", description: record.description }]));
const data =
{
  origin: "https://rylvagreen.biz.id",
  siteName: "RylVa Green",
  image: "/assets/images/social/rylva-green-share.png",
  imageAlt: "RylVa Green — tanaman hias, buket bunga, dan perlengkapan berkebun.",
  pages: collect(path.join(ROOT, "public/pages")),
  variants:
  {
    "/pages/public/category.html": { parameter: "category", directory: true,
      directoryName: "Kategori Produk", missingTitle: "Kategori tidak ditemukan",
      items: items(categories, "id", (category) => category.name) },
    "/pages/public/product-detail.html": { parameter: "product", default: "monstera",
      directoryName: "Katalog", missingTitle: "Produk tidak ditemukan",
      items: items(products, "slug", (product) => product.name) },
    "/pages/public/care-guide-detail.html": { parameter: "guide", type: "article",
      directoryName: "Panduan Perawatan", missingTitle: "Panduan tidak ditemukan",
      items: items(guides, "id", (guide) => "Perawatan " + guide.name) }
  }
};
const output = path.join(ROOT, "config/page-metadata.json");
fs.mkdirSync(path.dirname(output), { recursive: true });
fs.writeFileSync(output, JSON.stringify(data, null, 2) + "\n");
const result = spawnSync(PHP, ["tools/maintenance/prepare-page-metadata.php"],
{ cwd: ROOT, windowsHide: true, encoding: "utf8" });
if (result.status !== 0)
{
  throw new Error("Page metadata generation failed: " + result.stderr);
}
console.log(result.stdout.trim());
