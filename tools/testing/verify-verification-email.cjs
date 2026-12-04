"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const browserRuntime = require("./browser-runtime.cjs");
const { runPhp } = require("./verify-auth-http.cjs");
const DIRECTORY = path.resolve(__dirname, "../../storage/reports/foundation/verification-email");

async function verify()
{
  runPhp("tests/integration/verification-email.php");
  runPhp("tests/integration/password-email.php");
  const browser = await browserRuntime.launch({ headless: true, pipe: true, timeout: 30000 });
  const checks = [];
  try
  {
    const page = await browser.newPage();
    const cases = [["preview", 800], ["preview", 390], ["preview", 320], ["long-name", 320],
      ["recovery", 800], ["recovery", 390], ["recovery", 320],
      ["password-changed", 800], ["password-changed", 390], ["password-changed", 320], ["long-recovery-name", 320]];
    for (const [name, width] of cases)
    {
      await page.setViewport({ width, height: 950 });
      await page.setContent(fs.readFileSync(path.join(DIRECTORY, name + ".html"), "utf8"));
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "Email overflows at " + width);
      if (["preview", "long-name"].includes(name))
      {
        assert.equal(await page.$$eval("p", (elements) => elements.filter((element) => element.textContent === "123456").length), 1);
      }
      await page.screenshot({ path: path.join(DIRECTORY, name + "-" + width + ".png"), fullPage: true });
      checks.push(name + " renders without clipping at " + width + "px");
    }
    fs.writeFileSync(path.join(DIRECTORY, "render.json"), JSON.stringify({ passed: true, checks,
      realEmailSent: false, nativeGmailChipVerified: false }, null, 2));
    console.log(JSON.stringify({ passed: true, renderChecks: checks.length, realEmailSent: false }));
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
