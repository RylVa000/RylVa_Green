"use strict";

const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { pathToFileURL } = require("node:url");
const browserRuntime = require("../testing/browser-runtime.cjs");
const ROOT = path.resolve(__dirname, "../..");
const DIRECTORY = path.join(ROOT, "public/assets/images/social");
const assetUrl = (relative) => pathToFileURL(path.join(ROOT, "public/assets", relative)).href;

async function build()
{
  fs.mkdirSync(DIRECTORY, { recursive: true });
  const browser = await browserRuntime.launch({ headless: true, pipe: true });
  try
  {
    const page = await browser.newPage();
    await page.setViewport({ width: 1200, height: 630, deviceScaleFactor: 1 });
    const html = `<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <style>
    @font-face
    {
      font-family: Poppins;
      src: url("${assetUrl("fonts/poppins/poppins-600.woff2")}");
      font-weight: 600;
    }
    :root
    {
      --sage: #4D725C;
      --cream: #FBF7F4;
      --font: Poppins, Arial, sans-serif;
    }
    html, body
    {
      width: 1200px;
      height: 630px;
      margin: 0;
      overflow: clip;
      background: var(--sage);
      color: var(--cream);
      font-family: var(--font);
    }
    main
    {
      position: relative;
      height: 100%;
    }
    .copy
    {
      position: relative;
      z-index: 1;
      width: 525px;
      padding: 64px 0 0 72px;
    }
    .logo
    {
      display: block;
      width: 270px;
      height: auto;
    }
    h1
    {
      margin: 48px 0 36px;
      font-size: 46px;
      line-height: 1.35;
      font-weight: 600;
    }
    p
    {
      margin: 0;
      font-size: 23px;
    }
    .plant
    {
      position: absolute;
      inset: 0 0 0 660px;
      border-radius: 120px 0 0 120px;
      overflow: clip;
      background: var(--cream);
    }
    .plant img
    {
      width: 100%;
      height: 100%;
      object-fit: cover;
      object-position: 54% center;
    }
  </style>
</head>
<body>
  <main>
    <div class="copy">
      <img class="logo" src="${assetUrl("images/storefront/logo-navbar.svg")}" alt="RylVa Green">
      <h1>Tanaman hias &amp;<br>kebutuhan botani</h1>
      <p>rylvagreen.biz.id</p>
    </div>
    <div class="plant">
      <img src="${assetUrl("images/homepage/hero-monstera.webp")}" alt="Tanaman Monstera dalam pot anyaman">
    </div>
  </main>
</body>
</html>`;
    const previewPath = path.join(ROOT, "storage/cache/share-image-preview.html");
    fs.writeFileSync(previewPath, html);
    await page.goto(pathToFileURL(previewPath).href);
    await page.evaluate(async () =>
    {
      await document.fonts.ready;
      await Promise.all([...document.images].map((image) => image.decode()));
    });
    const output = path.join(DIRECTORY, "rylva-green-share.png");
    await page.screenshot({ path: output });
    fs.writeFileSync(output + ".json", JSON.stringify({ sourceAssets: [
      "public/assets/images/storefront/logo-navbar.svg", "public/assets/images/homepage/hero-monstera.webp"],
      method: "Browser render of native brand layout; original assets unchanged", width: 1200, height: 630,
      sha256: crypto.createHash("sha256").update(fs.readFileSync(output)).digest("hex") }, null, 2) + "\n");
    console.log(JSON.stringify({ image: path.relative(ROOT, output), width: 1200, height: 630 }));
  }
  finally
  {
    await browser.close();
  }
}

build().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
