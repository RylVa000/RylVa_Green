"use strict";

window.RylvaStaffAccountsAdapter = (() =>
{
  if (!window.RylvaBackend)
  {
    return null;
  }

  const client = window.RylvaBackend.channel("/staff/auth/config");
  const routes =
  {
    invite: "/staff/auth/invite",
    reissue: "/api/staff/accounts/resend-invitation",
    revoke: "/api/staff/accounts/revoke-invitation",
    deactivate: "/api/staff/accounts/deactivate",
    reactivate: "/api/staff/accounts/reactivate",
    "approve-recovery": "/api/staff/accounts/approve-recovery",
    "reject-recovery": "/api/staff/accounts/reject-recovery",
    "reset-mfa": "/api/staff/accounts/reset-mfa"
  };

  function toUser(account)
  {
    const pending = account.status === "BELUM_TERVERIFIKASI";
    const statuses =
    {
      AKTIF: "ACTIVE",
      BELUM_TERVERIFIKASI: "PENDING",
      DITANGGUHKAN: "SUSPENDED",
      DINONAKTIFKAN: "DEACTIVATED"
    };
    return {
      id: String(account.id),
      name: account.name,
      email: account.email,
      role: account.role,
      accountStatus: statuses[account.status] || "SUSPENDED",
      activationStatus: pending
        ? (account.invitationExpiresAt ? "PENDING" : "EXPIRED") : "COMPLETE",
      invitationExpiresAt: account.invitationExpiresAt,
      mfaStatus: account.mfaActive ? "ACTIVE" : "NOT_READY",
      lastLogin: account.lastLoginAt,
      deactivationReason: account.deactivationReason,
      note: account.deactivationReason || "Status akun diperoleh dari server.",
      activity: []
    };
  }

  async function load()
  {
    await client.loadConfiguration({ force: true });
    const session = await client.request("/staff/auth/session");
    if (session.account?.role !== "SUPERADMIN")
    {
      throw Object.assign(new Error("Hanya SuperAdmin yang dapat mengelola akun staf."),
      {
        code: "ACCESS_DENIED",
        status: 403
      });
    }
    const result = await client.request("/api/staff/accounts");
    if (!Array.isArray(result.staff))
    {
      throw new Error("Daftar staf belum dapat dibaca. Muat ulang halaman.");
    }
    return { actor: session.account, users: result.staff.map(toUser), recoveries: result.recoveries || [] };
  }

  async function perform(action, values)
  {
    if (!Object.hasOwn(routes, action))
    {
      throw new Error("Tindakan akun staf belum tersedia.");
    }
    try
    {
      return await client.request(routes[action], values);
    }
    catch (error)
    {
      if (error.code === "CSRF_EXPIRED")
      {
        client.recover();
      }
      throw error;
    }
  }

  return { load, perform };
})();
