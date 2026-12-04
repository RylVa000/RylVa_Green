"use strict";

const fs = require("node:fs");
const path = require("node:path");
const ROOT = path.resolve(__dirname, "../..");

function inspectReadiness(root = ROOT)
{
  const invalidFiles = [];
  const read = (name) =>
  {
    const file = path.join(root, "config", name);
    if (!fs.existsSync(file))
    {
      return {};
    }
    try
    {
      const value = JSON.parse(fs.readFileSync(file, "utf8").replace(/^\uFEFF/, ""));
      if (!value || typeof value !== "object" || Array.isArray(value))
      {
        throw new Error("Invalid configuration object");
      }
      return value;
    }
    catch
    {
      invalidFiles.push(name);
      return {};
    }
  };
  const backend = read("backend.local.json");
  const integrations = read("integrations.local.json");
  const present = (value) => typeof value === "string" && value.trim().length > 0
    && !/[\r\n\0]/.test(value);
  const group = (source, fields) =>
  {
    const missing = fields.filter((field) => !present(source?.[field]));
    return { configurationPresent: missing.length === 0, missing, credentialValidityTested: false };
  };
  const google = group(integrations.google, ["clientId", "clientSecret", "redirectUri"]);
  let googleCallbackValid = false;
  try
  {
    const callback = new URL(integrations.google?.redirectUri);
    googleCallbackValid = callback.href === "https://rylvagreen.biz.id/index.php?route=%2Fauth%2Fgoogle%2Fcallback"
      && integrations.google.redirectUri === callback.href;
  }
  catch
  {
  }
  return {
    checkedAt: new Date().toISOString(),
    invalidFiles,
    networkRequestsMade: 0,
    smtp: group(backend.smtp, ["host", "username", "password", "fromAddress"]),
    captcha: group(backend.captcha, ["siteKey", "secretKey"]),
    application: group(backend, ["appKey", "sessionSecret"]),
    google: { ...google, callbackMatchesHostingRoute: googleCallbackValid,
      enabledRequested: integrations.google?.enabled === true },
    payment: { ...group(integrations.payment, ["merchantId", "clientKey", "serverKey", "signatureSecretKey"]),
      sandboxSelected: integrations.payment?.mode === "sandbox", providerSelected: integrations.payment?.provider === "midtrans",
      enabledRequested: integrations.payment?.enabled === true },
    courier: { ...group(integrations.courier, ["apiKey"]),
      billableRequestsAllowed: integrations.courier?.allowBillableRequests === true,
      mockSelected: integrations.courier?.mode === "mock" },
    note: "Hanya memeriksa kelengkapan konfigurasi; bukan bukti integrasi atau kelulusan layanan nyata. Tidak menampilkan nilai key."
  };
}

if (require.main === module)
{
  const report = inspectReadiness();
  const output = path.join(ROOT, "storage/reports/service-readiness.json");
  fs.mkdirSync(path.dirname(output), { recursive: true });
  fs.writeFileSync(output, JSON.stringify(report, null, 2));
  console.log(JSON.stringify(report, null, 2));
  process.exitCode = report.invalidFiles.length ? 1 : 0;
}

module.exports = { inspectReadiness };
