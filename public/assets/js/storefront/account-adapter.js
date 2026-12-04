"use strict";

window.RylvaAccountAdapter = (() =>
{
  const client = window.RylvaBackend;
  if (!client)
  {
    return null;
  }
  document.getElementById("storefront-preview-note")?.setAttribute("hidden", "");

  function translate(error)
  {
    const codes =
    {
      AUTHENTICATION_REQUIRED: "session", ACCESS_DENIED: "denied", ACCOUNT_CONFLICT: "conflict",
      CSRF_EXPIRED: "csrf", RATE_LIMITED: "rateLimit", WRONG_PASSWORD: "wrongPassword",
      SESSION_NOT_FOUND: "notFound", VALIDATION_FAILED: "validation", PASSWORD_COMMON: "validation",
      PASSWORD_INVALID: "validation", PASSWORD_REUSED: "validation",
      ADDRESS_NOT_FOUND: "notFound", ADDRESS_LIMIT: "validation", EMAIL_CONFLICT: "emailConflict",
      CODE_INVALID: "codeInvalid", CODE_EXPIRED: "codeExpired", CODE_LOCKED: "codeExpired"
    };
    const field = error.field || (["PASSWORD_COMMON", "PASSWORD_INVALID"].includes(error.code) ? "newPassword" : null);
    return Object.assign(error, { code: codes[error.code] || (error.status === 503 ? "service" : error.code),
      fields: field ? { [field]: error.message } : {} });
  }

  async function getSnapshot(options = {})
  {
    try
    {
      await client.loadConfiguration({ ...options, force: true });
      return (await client.request("/me", null, options)).account;
    }
    catch (error)
    {
      throw translate(error);
    }
  }

  async function perform(action, values, expectedVersion)
  {
    const routes = { profile: "/me", password: "/me/password", revokeSession: "/me/sessions/revoke",
      address: "/me/addresses/save", primary: "/me/addresses/primary", removeAddress: "/me/addresses/remove",
      email: "/me/email", verifyEmail: "/me/email/verify", resend: "/me/email/resend", deletion: "/me/deletion" };
    try
    {
      if (action === "logout")
      {
        await client.request("/auth/logout", {});
        return null;
      }
      if (!Object.hasOwn(routes, action))
      {
        throw Object.assign(new Error("Tindakan akun belum tersedia."), { code: "ACCESS_DENIED" });
      }
      if (action === "profile")
      {
        // A successful explicit refresh is required after CSRF expiry; never replay a mutation automatically.
        await client.loadConfiguration();
      }
      return (await client.request(routes[action], { ...values, expectedVersion },
        { method: action === "profile" ? "PATCH" : "POST" })).account;
    }
    catch (error)
    {
      throw translate(error);
    }
  }

  return { getSnapshot, perform, isPreview: false };
})();
