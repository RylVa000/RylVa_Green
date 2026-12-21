"use strict";

(() =>
{
  const gatewayCities =
  {
    AMQ_GATEWAY: "Ambon",
    BDJ_GATEWAY: "Banjarmasin",
    BDO_GATEWAY: "Bandung",
    BGR_GATEWAY: "Bogor",
    BIK_GATEWAY: "Biak",
    BKI_GATEWAY: "Bekasi",
    BKS_GATEWAY: "Bengkulu",
    BMU_GATEWAY: "Bima",
    BPN_GATEWAY: "Balikpapan",
    BTH_GATEWAY: "Batam",
    BTJ_GATEWAY: "Banda Aceh",
    BTN_GATEWAY: "Banten (Serang)",
    CGK_GATEWAY: "Jakarta",
    CIM_GATEWAY: "Cimahi",
    CRN_GATEWAY: "Cirebon",
    DJB_GATEWAY: "Jambi",
    DJJ_GATEWAY: "Jayapura",
    DPS_GATEWAY: "Denpasar",
    GTO_GATEWAY: "Gorontalo",
    JBR_GATEWAY: "Jember",
    JKT_GATEWAY: "Jakarta",
    JOG_GATEWAY: "Yogyakarta",
    KDI_GATEWAY: "Kendari",
    KDR_GATEWAY: "Kediri",
    KOE_GATEWAY: "Kupang",
    LOP_GATEWAY: "Mataram",
    MDC_GATEWAY: "Manado",
    MES_GATEWAY: "Medan",
    MLG_GATEWAY: "Malang",
    NBX_GATEWAY: "Nabire",
    PDG_GATEWAY: "Padang",
    PGK_GATEWAY: "Pangkalpinang",
    PKU_GATEWAY: "Pekanbaru",
    PLM_GATEWAY: "Palembang",
    PLW_GATEWAY: "Palu",
    PNK_GATEWAY: "Pontianak",
    PWT_GATEWAY: "Purwokerto",
    SEG_GATE: "Serang",
    SEG_GATEWAY: "Serang",
    SMI_GATEWAY: "Sukabumi",
    SMQ_GATEWAY: "Sampit",
    SOC_GATEWAY: "Solo",
    SOQ_GATEWAY: "Sorong",
    SRG_GATEWAY: "Semarang",
    SUB_GATEWAY: "Surabaya",
    TGL_GATEWAY: "Tegal",
    TGR_GATEWAY: "Tangerang",
    TIM_GATEWAY: "Timika",
    TJQ_GATEWAY: "Tanjungpandan",
    TKG_GATEWAY: "Bandar Lampung",
    TNJ_GATEWAY: "Tanjungpinang",
    TRK_GATEWAY: "Tarakan",
    TSK_GATEWAY: "Tasikmalaya",
    TTE_GATEWAY: "Ternate",
    UPG_GATEWAY: "Makassar"
  };
  const courierFacilities =
  {
    BGR02: "Cabang Cibinong",
    BGR04: "Cabang Cileungsi",
    BGR05: "Cabang Dramaga",
    BKI61: "DC Bekasi Utara",
    BKI62: "DC Tambun",
    BKI66: "DC Bekasi Timur",
    BKI67: "DC Cibitung",
    DC_BALEENDAH: "DC Baleendah",
    DC_BANDUNG_BARAT: "DC Bandung Barat",
    DC_BANDUNG_SELATAN: "DC Bandung Selatan",
    DC_BEKASI_TIMUR: "DC Bekasi Timur",
    DC_BEKASI_UTARA: "DC Bekasi Utara",
    DC_CAKUNG: "DC Cakung",
    DC_CIAMPELAS: "DC Cihampelas",
    DC_CIBITUNG: "DC Cibitung",
    DC_KATAPANG: "DC Katapang",
    DC_LEMBANG: "DC Lembang",
    DC_MAJALAYA: "DC Majalaya",
    DC_MARGAASIH: "DC Margaasih",
    DC_NGAMPRAH: "DC Ngamprah",
    DC_PADALARANG: "DC Padalarang",
    DC_PANYAWANGAN: "DC Panyawangan",
    DC_PULO_GADUNG: "DC Pulo Gadung",
    DC_SARIWANGI: "DC Sariwangi",
    DC_SOREANG: "DC Soreang",
    DC_TAMBUN: "DC Tambun",
    JKT16: "Cabang Cakung",
    JKT16O: "DC Pulo Gadung",
    JKT16P: "DC Cakung",
    NGP01: "Cabang Gadobangkong",
    NGP05: "Cabang Jaya Mekar",
    NGP05B: "Area Ngamprah",
    NGP06: "DC Sariwangi",
    NGP07: "DC Bandung Barat",
    NGP08: "DC Lembang",
    NGP12: "DC Cihampelas",
    NGP13: "DC Padalarang",
    NGP14: "DC Ngamprah",
    SEG02: "Cabang Cipocok",
    SEG03: "Cabang Taktakan",
    SEG09: "Cabang Walantaka",
    SOG19: "DC Bandung Selatan",
    SOG23: "DC Panyawangan",
    SOG26: "DC Baleendah",
    SOG27: "DC Majalaya",
    SOG30: "DC Margaasih",
    SOG31: "DC Soreang",
    SOG32: "DC Katapang",
    TGR03: "Cabang Ciputat",
    TGR09: "Cabang Karawaci",
    TGR15: "Cabang Balaraja",
    UNYUR_JAYA: "Unyur Jaya"
  };

  function carrierLocationLabel(text)
  {
    const original = String(text);
    const translated = original.replace(
      /((?:pusat sortir|gudang sortir)\s+)?(?:\(([A-Z0-9_]+)\)|\b([A-Z0-9_]+)\b)/gi,
      (match, sortingPrefix, wrapped, bare) =>
      {
        const code = (wrapped || bare).toUpperCase();
        if (Object.hasOwn(gatewayCities, code))
        {
          return "Gudang Sortir " + gatewayCities[code];
        }
        if (Object.hasOwn(courierFacilities, code))
        {
          return (sortingPrefix || "") + courierFacilities[code];
        }
        return match;
      });
    return translated === original ? original : translated.replace(/^paket telah sampai\b/i, "Paket telah tiba");
  }

  function carrierTimestamp(value)
  {
    if (typeof value !== "string" || !/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/.test(value))
    {
      return NaN;
    }
    const timezone = /(?:Z|[+-]\d{2}:?\d{2})$/i.test(value) ? "" : "+07:00";
    return Date.parse(value.replace(" ", "T") + timezone);
  }

  window.RylvaCarrierTimeline = Object.freeze({ carrierLocationLabel, carrierTimestamp });
})();
