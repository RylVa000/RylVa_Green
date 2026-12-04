"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const puppeteer = require("./browser-runtime.cjs");
const BASE_URL = process.env.RYLVA_HOME_URL || "http://127.0.0.1:4185";
const OUTPUT = path.resolve("storage/reports/auth-artwork-ui");

async function verify()
{
  fs.mkdirSync(OUTPUT, { recursive: true });
  const browser = await puppeteer.launch({ headless: true, pipe: true });
  const page = await browser.newPage();
  const checks = [];
  const errors = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.emulateMediaFeatures([{ name: "prefers-reduced-motion", value: "reduce" }]);
  try
  {
    for (const view of ["login", "register"])
    {
      for (const width of [320, 390, 768, 1440, 1920])
      {
        await page.setViewport({ width, height: width > 1100 ? 1080 : 900 });
        await page.goto(BASE_URL + "/pages/auth/customer-" + view + ".html", { waitUntil: "networkidle0" });
        await page.waitForFunction(() => document.getElementById("customer-auth-root").getAttribute("aria-busy") === "false");
        // Reproduce the PHP response's backend layout flag without submitting authentication or calling providers.
        await page.evaluate(() =>
        {
          document.documentElement.dataset.backendEnabled = "true";
          document.querySelector(".auth-preview-note").hidden = true;
        });
        await page.evaluate(() => document.fonts.ready);
        const layout = await page.evaluate(() =>
        {
          const scene = document.querySelector(".auth-scene");
          const box = scene.getBoundingClientRect();
          const art = scene.querySelector(".auth-art").getBoundingClientRect();
          const note = document.querySelector(".auth-preview-note");
          const sources = [...scene.querySelectorAll(".auth-photo-source image")];
          return {
            viewport: innerHeight,
            sceneMinimum: parseFloat(getComputedStyle(scene).minHeight),
            sceneBottom: box.bottom,
            documentBottom: document.documentElement.scrollHeight,
            artBottom: art.bottom,
            noteHidden: getComputedStyle(note).display === "none",
            overflow: document.documentElement.scrollWidth > innerWidth,
            hdSources: sources.length === 2 && sources.every((image) => image.href.baseVal.includes("-hd-v2.png")),
            naturalCoordinateWidth: sources[0]?.width.baseVal.value,
            naturalCoordinateHeight: sources[0]?.height.baseVal.value
          };
        });
        assert.ok(layout.noteHidden && layout.sceneMinimum >= layout.viewport - 1,
          view + " fills the backend viewport at " + width);
        assert.ok(Math.abs(layout.sceneBottom - layout.documentBottom) <= 1,
          view + " has no unused bottom strip at " + width);
        if (width > 1100)
        {
          assert.ok(Math.abs(layout.artBottom - layout.sceneBottom) <= 1,
            view + " photo reaches the desktop scene's bottom");
        }
        assert.equal(layout.overflow, false);
        assert.equal(layout.hdSources, true);
        assert.ok(layout.naturalCoordinateWidth >= 900 && layout.naturalCoordinateHeight >= 1500);
        checks.push(view + " " + width + ": full backend scene, no bottom gap, HD source, no horizontal overflow");
        if ([390, 1920].includes(width))
        {
          await page.screenshot({ path: path.join(OUTPUT, view + "-" + width + ".png"), fullPage: true });
        }
      }
    }
    assert.deepEqual(errors, []);
    checks.push("No uncaught browser errors");
    fs.writeFileSync(path.join(OUTPUT, "tests.json"), JSON.stringify(
    {
      passed: true, count: checks.length, checks,
      evidence: "Chromium headless; backend CSS flag simulated; no authentication submission or provider requests",
      remoteOperations: 0
    }, null, 2));
    console.log(JSON.stringify({ passed: true, count: checks.length, output: OUTPUT }));
  }
  finally
  {
    await browser.close();
  }
}

verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
