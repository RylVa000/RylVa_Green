"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { spawn, spawnSync } = require("node:child_process");
const { freePort } = require("./verify-auth-http.cjs");
const ROOT = path.resolve(__dirname, "../..");

async function verify()
{
  const baseUrl = "http://127.0.0.1:" + await freePort();
  const environment = { ...process.env, BACKEND_ENABLED: "false",
    RYLVA_PREVIEW_PORT: new URL(baseUrl).port };
  const server = spawn(process.execPath, ["tools/preview/serve-dashboard.cjs"],
  {
    cwd: ROOT,
    env: environment,
    windowsHide: true,
    stdio: "ignore"
  });
  const directory = path.join(ROOT, "storage/reports/foundation/auth-preview",
    process.argv.includes("--orders") ? "orders" : "");
  fs.mkdirSync(directory, { recursive: true });
  const checks = [];
  try
  {
    let ready = false;
    for (let attempt = 0; attempt < 50; attempt++)
    {
      try
      {
        ready = (await fetch(baseUrl + "/pages/auth/customer-login.html",
          { signal: AbortSignal.timeout(1000) })).status === 200;
        if (ready)
        {
          break;
        }
      }
      catch
      {
      }
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    if (!ready)
    {
      throw new Error("The separate preview server did not start.");
    }
    const suites = process.argv.includes("--orders") ? ["my-orders"]
      : process.argv.includes("--account-only") ? ["account"]
        : process.argv.includes("--product-detail") ? ["product-detail"]
          : process.argv.includes("--products") ? ["products"]
            : (process.argv.includes("--auth-only") ? ["customer-auth"] : ["customer-auth", "account"]);
    for (const suite of suites)
    {
      const result = spawnSync(process.execPath, ["tests/e2e/browser/verify-" + suite + ".cjs"],
      {
        cwd: ROOT,
        env:
        {
          ...environment,
          RYLVA_AUTH_URL: baseUrl,
          RYLVA_ACCOUNT_URL: baseUrl + "/pages/customer/account.html",
          RYLVA_MY_ORDERS_URL: baseUrl + "/pages/customer/my-orders.html",
          RYLVA_PRODUCT_DETAIL_URL: baseUrl,
          RYLVA_PRODUCTS_URL: baseUrl + "/pages/staff/products.html"
        },
        encoding: "utf8",
        windowsHide: true,
        timeout: 300000
      });
      fs.writeFileSync(path.join(directory, suite + ".log"), result.stdout + result.stderr);
      if (result.status !== 0)
      {
        throw new Error("Preview regression failed: " + suite + "; see the local test log.");
      }
      checks.push(suite);
      console.log(suite + ": PASS");
    }
    fs.writeFileSync(path.join(directory, "tests.json"), JSON.stringify({ passed: true, checks }, null, 2));
  }
  finally
  {
    server.kill();
    if (server.exitCode === null)
    {
      await new Promise((resolve) => server.once("exit", resolve));
    }
  }
}

verify().catch((error) =>
{
  console.error(error.message);
  process.exitCode = 1;
});
