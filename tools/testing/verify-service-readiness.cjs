"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const { inspectReadiness } = require("../maintenance/check-service-readiness.cjs");
const ROOT = path.resolve(__dirname, "../..");
fs.mkdirSync(path.join(ROOT, "storage/cache"), { recursive: true });
const fixture = fs.mkdtempSync(path.join(ROOT, "storage/cache/service-readiness-"));
fs.mkdirSync(path.join(fixture, "config"));
const write = (name, value) => fs.writeFileSync(path.join(fixture, "config", name), JSON.stringify(value));
const sentinel = "PRIVATE-EXAMPLE-NOT-A-REAL-KEY";
const checks = [];
const check = (condition, message) =>
{
  assert.ok(condition, message);
  checks.push(message);
};

let result = inspectReadiness(fixture);
check(!result.google.configurationPresent && result.google.missing.includes("clientSecret"),
  "Missing Google credentials are reported without activating a service");
write("backend.local.json", { appKey: sentinel, sessionSecret: sentinel,
  smtp: { host: "smtp.example.test", username: sentinel, password: sentinel, fromAddress: "sender@example.test" },
  captcha: { siteKey: sentinel, secretKey: sentinel } });
const configuration = {
  google: { clientId: sentinel, clientSecret: sentinel,
    redirectUri: "https://rylvagreen.biz.id/index.php?route=%2Fauth%2Fgoogle%2Fcallback" },
  payment: { provider: "midtrans", mode: "sandbox", merchantId: sentinel, clientKey: sentinel, serverKey: sentinel,
    signatureSecretKey: sentinel },
  courier: { mode: "mock", allowBillableRequests: false }
};
write("integrations.local.json", configuration);
result = inspectReadiness(fixture);
check(result.google.configurationPresent && result.google.callbackMatchesHostingRoute,
  "The Google callback matches the exact hosting query route");
check(result.payment.sandboxSelected && result.payment.providerSelected,
  "The owner's selected Midtrans sandbox mode is distinguished from production");
check(result.courier.mockSelected && !result.courier.billableRequestsAllowed && result.networkRequestsMade === 0,
  "The free development configuration makes no billable courier or provider requests");
check(!JSON.stringify(result).includes(sentinel), "The readiness report never includes configured secret values");
check(result.google.credentialValidityTested === false, "Present keys are not misrepresented as a successful provider test");
configuration.google.redirectUri = "https://owner@rylvagreen.biz.id/index.php?route=%2Fauth%2Fgoogle%2Fcallback";
write("integrations.local.json", configuration);
check(!inspectReadiness(fixture).google.callbackMatchesHostingRoute, "Callback URLs containing credentials are rejected");
configuration.google.redirectUri = "https://rylvagreen.biz.id/index.php?route=%2Fauth%2Fgoogle%2Fcallback&route=%2Fother";
write("integrations.local.json", configuration);
check(!inspectReadiness(fixture).google.callbackMatchesHostingRoute, "Duplicate callback route parameters are rejected");
fs.writeFileSync(path.join(fixture, "config", "integrations.local.json"), '{"clientSecret":"' + sentinel);
result = inspectReadiness(fixture);
check(result.invalidFiles.includes("integrations.local.json") && !JSON.stringify(result).includes(sentinel),
  "Malformed configuration is reported without leaking JSON source or secrets");
const output = path.join(ROOT, "storage/reports/service-readiness-tests.json");
fs.writeFileSync(output, JSON.stringify({ passed: true, checks, count: checks.length }, null, 2));
console.log(JSON.stringify({ passed: true, count: checks.length }));
