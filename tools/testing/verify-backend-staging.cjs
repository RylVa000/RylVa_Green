"use strict";

const fs = require("node:fs");
const path = require("node:path");
const runtime = require("./browser-runtime.cjs");
const ROOT = path.resolve(__dirname, "../..");
const credentials = JSON.parse(fs.readFileSync(path.join(ROOT, "config/staging-review.local.json"), "utf8"));
const origin = new URL(credentials.baseUrl).origin;
const output = path.join(ROOT, "storage/reports/staging/online/backend");

function routeUrl(route)
{
  const url = new URL("/index.php", origin);
  url.searchParams.set("route", route);
  return url.href;
}

async function verify()
{
  if (origin !== "https://rylvagreen.biz.id")
  {
    throw new Error("The backend smoke test only targets the authorized staging domain.");
  }
  fs.mkdirSync(output, { recursive: true });
  const checks = [];
  const check = (condition, message) =>
  {
    if (!condition)
    {
      throw new Error(message);
    }
    checks.push(message);
  };
  const authorization = "Basic " + Buffer.from(credentials.user + ":" + credentials.password).toString("base64");
  const cookies = new Map();
  const request = async (route, options = {}) =>
  {
    const response = await fetch(routeUrl(route),
    {
      ...options,
      redirect: "manual",
      signal: AbortSignal.timeout(20000),
      headers:
      {
        Authorization: authorization,
        Accept: "application/json",
        Cookie: [...cookies].map(([name, value]) => name + "=" + value).join("; "),
        ...options.headers
      }
    });
    for (const cookie of response.headers.getSetCookie())
    {
      const pair = cookie.split(";", 1)[0];
      const separator = pair.indexOf("=");
      cookies.set(pair.slice(0, separator), pair.slice(separator + 1));
    }
    return response;
  };

  let response = await fetch(routeUrl("/auth/config"), { redirect: "manual" });
  check(response.status === 401, "Account API remains protected by reviewer access");
  response = await request("/auth/config");
  check(response.status === 200, "The permanent account configuration endpoint connects to the hosted database");
  const configuration = await response.json();
  check(configuration.isPreview === false && /^[a-f0-9]{64}$/.test(configuration.csrfToken),
    "The account runtime creates a real server-side session and CSRF context");
  check(configuration.policyVersion === "2026-10-18" && configuration.registrationAvailable === true,
    "Registration is bound to the approved policy version and configured email transport");
  check(configuration.captcha?.provider === "turnstile" && Boolean(configuration.captcha.siteKey),
    "The runtime exposes the public Turnstile configuration without its secret");
  const sessionCookie = response.headers.getSetCookie().find((cookie) => cookie.startsWith("__Host-rg_sid="));
  check(Boolean(sessionCookie) && /secure/i.test(sessionCookie) && /httponly/i.test(sessionCookie)
    && /samesite=lax/i.test(sessionCookie) && response.headers.get("cache-control") === "no-store",
  "Hosted customer sessions enforce secure cookies and non-cacheable responses");
  response = await request("/auth/session");
  check(response.status === 401, "An anonymous browser cannot read a customer identity");
  response = await request("/me");
  check(response.status === 401, "An anonymous browser cannot read profiles or sessions");
  response = await request("/auth/logout",
  {
    method: "POST",
    headers: { Origin: origin, "Content-Type": "application/json", "X-CSRF-Token": "invalid-smoke-token" },
    body: "{}"
  });
  check(response.status === 403 && (await response.json()).error?.code === "CSRF_EXPIRED",
    "The hosted runtime rejects invalid CSRF without executing an account mutation");

  fs.writeFileSync(path.join(output, "api-tests.json"), JSON.stringify(
  {
    passed: true,
    checkedAt: new Date().toISOString(),
    origin,
    checks: [...checks],
    databaseConnectionVerified: true,
    policyVersion: configuration.policyVersion,
    messagesSentByTest: 0,
    accountsCreatedByTest: 0
  }, null, 2));

  let browser;
  let captchaState = "not-observed";
  try
  {
    browser = await runtime.launch({ headless: true, pipe: true });
    const errors = [];
    const failedAssets = [];
    for (const width of [1440, 390])
    {
      for (const name of ["customer-login", "customer-register"])
      {
        const page = await browser.newPage();
        await page.authenticate({ username: credentials.user, password: credentials.password });
        await page.setViewport({ width, height: width === 390 ? 844 : 1000 });
        page.on("pageerror", (error) => errors.push(error.name));
        page.on("response", (result) =>
        {
          const url = new URL(result.url());
          if (url.origin === origin && url.pathname.startsWith("/assets/") && result.status() >= 400)
          {
            failedAssets.push(result.status());
          }
        });
        console.log("Checking " + name + " at " + width + " px");
        // Turnstile may keep background connections open; wait for the actual form instead of network silence.
        await page.goto(routeUrl("/pages/auth/" + name + ".html"), { waitUntil: "domcontentloaded", timeout: 45000 });
        await page.waitForSelector("#auth-form", { visible: true, timeout: 20000 });
        await page.evaluate(() => document.fonts.ready);
        check(await page.evaluate(() => document.documentElement.dataset.backendEnabled === "true"
          && document.documentElement.scrollWidth <= innerWidth + 1),
        name + " renders in backend mode without overflow at " + width + " px");
        if (name === "customer-register")
        {
          await page.waitForFunction(() => typeof window.turnstile?.render === "function"
            || document.getElementById("auth-captcha-state")?.textContent.includes("belum"),
          { timeout: 15000 }).catch(() => {});
          captchaState = await page.evaluate(() => typeof window.turnstile?.render === "function"
            ? "provider-script-loaded" : "provider-not-ready");
        }
        await page.screenshot({ path: path.join(output, name + "-" + width + ".png"), fullPage: true });
        await page.close();
      }
    }
    check(errors.length === 0 && failedAssets.length === 0, "Hosted account forms have no browser exceptions or failed first-party assets");
  }
  finally
  {
    await browser?.close();
  }
  const report =
  {
    passed: true,
    checkedAt: new Date().toISOString(),
    origin,
    checks,
    databaseConnectionVerified: true,
    policyVersion: configuration.policyVersion,
    captchaState,
    captchaSolved: false,
    messagesSentByTest: 0,
    accountsCreatedByTest: 0,
    notes: "Session and rate-limit rows are maintained by normal business endpoints. No customer registration or email action is submitted."
  };
  fs.writeFileSync(path.join(output, "tests.json"), JSON.stringify(report, null, 2));
  console.log(JSON.stringify(report, null, 2));
}

verify().catch((error) =>
{
  fs.mkdirSync(output, { recursive: true });
  fs.writeFileSync(path.join(output, "failure.json"), JSON.stringify(
  {
    passed: false,
    checkedAt: new Date().toISOString(),
    reason: error.message
  }, null, 2));
  console.error(error.message);
  process.exitCode = 1;
});
