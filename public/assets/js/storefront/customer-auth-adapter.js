"use strict";

window.RylvaCustomerAuthAdapter = (() =>
{
  const client = window.RylvaBackend;
  let acceptedVersion = "";
  if (!client)
  {
    return null;
  }
  document.querySelector(".auth-preview-note")?.setAttribute("hidden", "");
  const target = new URL(location.href);
  const fragment = new URLSearchParams(target.hash.slice(1));
  const resetToken = fragment.get("token") || "";
  if (fragment.has("token") || target.searchParams.has("token"))
  {
    target.hash = "";
    target.searchParams.delete("token");
    history.replaceState(history.state, "", target.pathname + target.search);
  }
  const routes =
  {
    login: "login", register: "register", verify: "verify-email", resend: "resend-code",
    requestVerification: "request-verification", forgot: "forgot-password", reset: "reset-password"
  };

  function translate(error)
  {
    const codes =
    {
      INVALID_CREDENTIALS: "credentials", CSRF_EXPIRED: "csrfExpired", RATE_LIMITED: "rateLimited",
      CAPTCHA_REQUIRED: "captcha", CODE_LOCKED: "verifyLocked", INVALID_RESET: "invalidReset",
      MISSING_CHALLENGE: "missingChallenge", VALIDATION_FAILED: "validation",
      PASSWORD_INVALID: "validation", PASSWORD_COMMON: "validation", POLICY_CHANGED: "policyChanged",
      EMAIL_NOT_REGISTERED: "emailNotRegistered", ACCOUNT_BLOCKED: "accountBlocked"
    };
    const code = codes[error.code] || (error.status === 503 ? "serviceError" : error.code);
    const field = error.field || (["PASSWORD_INVALID", "PASSWORD_COMMON"].includes(error.code) ? "password" : undefined);
    return Object.assign(error, { serverCode: error.code, code, field });
  }

  async function load(view)
  {
    try
    {
      const settings = await client.loadConfiguration({ force: true });
      acceptedVersion = settings.policyVersion;
      if (view === "reset")
      {
        if (!/^[a-f0-9]{64}$/.test(resetToken))
        {
          throw Object.assign(new Error("Tautan pemulihan tidak valid. Minta tautan baru melalui Lupa Kata Sandi."), { code: "INVALID_RESET" });
        }
        await client.request("/auth/reset-context", { token: resetToken });
      }
      return { ...settings, isPreview: false };
    }
    catch (error)
    {
      throw translate(error);
    }
  }

  async function request(action, values = {})
  {
    if (action === "google")
    {
      return client.request("/auth/google/start",
      {
        returnTo: new URLSearchParams(location.search).get("returnTo") || "",
        remember: values.remember === true
      });
    }
    if (!Object.hasOwn(routes, action))
    {
      throw Object.assign(new Error("Masuk dengan Google belum tersedia. Gunakan email dan kata sandi."), { code: "googleUnavailable" });
    }
    try
    {
      return await client.request("/auth/" + routes[action],
        { ...values, ...(action === "reset" ? { token: resetToken } : {}),
          ...(action === "register" ? { policyVersion: acceptedVersion } : {}) });
    }
    catch (error)
    {
      throw translate(error);
    }
  }

  return { load, request, recover: client.recover, isPreview: false };
})();
