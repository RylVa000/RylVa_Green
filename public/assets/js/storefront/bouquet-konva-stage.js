"use strict";

// Interactive photorealistic bouquet studio composer powered by Konva.js.
// Composites real multi-angle photographic cutouts (12 flowers, 6 foliage/fillers,
// 5 distinct wrap models, 4 ribbon models, 4 card styles, 7 depth-integrated add-ons)
// with botanical stems, unified Y-depth sorting so add-ons nestle naturally inside
// the flower cluster, and drag-and-drop placement. Prices, stock, and material
// requirements remain strictly server-authoritative.
window.RylvaBouquetKonvaStage = (() =>
{
  const LOGICAL_WIDTH = 460;
  const LOGICAL_HEIGHT = 440;

  const KOREAN_ROOT = "/assets/images/bouquet/korean/";
  const REAL_ROOT = "/assets/images/bouquet/real/";

  const COLOR_KEYWORDS =
  [
    [/merah|red|maroon|crimson|burgundy/i, "#B8293D"],
    [/putih|white|ivory|salju|panda/i, "#FAF6EE"],
    [/pink|merah muda|rose|blush|dusty/i, "#E48FA6"],
    [/peach|salem|aprikot|coral/i, "#F0A48A"],
    [/kuning|yellow|matahari|sunflower|emas|gold/i, "#E6AE2E"],
    [/oranye|orange|terakota|terracotta/i, "#D97548"],
    [/ungu|purple|lilac|lavender|violet/i, "#9D7EC7"],
    [/biru|blue|sky|navy/i, "#6D9BC3"],
    [/sage|hijau|green|olive|emerald|matcha/i, "#729478"],
    [/krem|cream|beige|champagne|nude|linen/i, "#E7D9C1"],
    [/cokelat|coklat|kraft|brown|mocha|goni|rustic/i, "#BC956B"],
    [/hitam|black|charcoal|gelap/i, "#333A37"],
    [/abu|grey|gray|silver/i, "#A6AEA9"],
    [/transparan|bening|clear|frosted|organza/i, "#EAF0EC"]
  ];

  const VISUAL_CATALOG =
  [
    { id: "auto", label: "Deteksi otomatis dari nama & kelompok" },
    { id: "flower-rose", label: "Bunga — Mawar" },
    { id: "flower-tulip", label: "Bunga — Tulip" },
    { id: "flower-sunflower", label: "Bunga — Matahari" },
    { id: "flower-lily", label: "Bunga — Lili" },
    { id: "flower-hydrangea", label: "Bunga — Hydrangea / Hortensia" },
    { id: "flower-peony", label: "Bunga — Peony" },
    { id: "flower-gerbera", label: "Bunga — Gerbera / Daisy" },
    { id: "flower-orchid", label: "Bunga — Anggrek" },
    { id: "flower-carnation", label: "Bunga — Anyelir / Carnation" },
    { id: "flower-chrysanthemum", label: "Bunga — Krisan Pompom" },
    { id: "flower-lavender", label: "Bunga — Lavender" },
    { id: "flower-anemone", label: "Bunga — Anemone" },
    { id: "foliage-eucalyptus", label: "Daun — Eucalyptus Silver" },
    { id: "foliage-babybreath", label: "Pengisi — Baby's Breath" },
    { id: "foliage-fern", label: "Daun — Pakis / Fern" },
    { id: "foliage-tropical", label: "Daun — Pakis Tropis Lebar" },
    { id: "foliage-ruscus", label: "Daun — Ruscus / Olive" },
    { id: "foliage-chamomile", label: "Pengisi — Chamomile / Aster Kecil" },
    { id: "wrap-korean", label: "Pembungkus — Model Korean Fan" },
    { id: "wrap-kraft", label: "Pembungkus — Model Kerucut Kraft Rustic" },
    { id: "wrap-transparent", label: "Pembungkus — Model Organza / Tile Puff" },
    { id: "wrap-linen", label: "Pembungkus — Model Kain Linen / Goni Berenda" },
    { id: "wrap-round", label: "Pembungkus — Model French Round Scalloped" },
    { id: "ribbon-satin", label: "Pita — Model Satin Ekor Panjang" },
    { id: "ribbon-organza", label: "Pita — Model Organza Lebar Transparan" },
    { id: "ribbon-twine", label: "Pita — Model Tali Goni / Jute Rustic" },
    { id: "ribbon-pearl", label: "Pita — Model Sutra + Bros & Rantai Mutiara" },
    { id: "card-greeting", label: "Kartu — Model Linen Minimalis" },
    { id: "card-arch", label: "Kartu — Model Lengkung Emas (Arch)" },
    { id: "card-kraft", label: "Kartu — Model Tag Kraft + Segel Lilin" },
    { id: "card-floral", label: "Kartu — Model Scalloped Floral Romantis" },
    { id: "addon-doll", label: "Pelengkap — Boneka Beruang Mini" },
    { id: "addon-chocolate", label: "Pelengkap — Cokelat Ferrero / Praline" },
    { id: "addon-topper", label: "Pelengkap — Topper Ucapan Akrilik" },
    { id: "addon-lights", label: "Pelengkap — Lampu LED Mini" },
    { id: "addon-butterfly", label: "Pelengkap — Kupu-Kupu 3D" },
    { id: "addon-crown", label: "Pelengkap — Mini Mahkota / Tiara Emas" },
    { id: "addon-pearls", label: "Pelengkap — Tusuk & Rantai Mutiara" }
  ];

  // Lower-anchored floral dome slots (relative to centerX=230, crownCenterY=196)
  // First slots nestle directly into the collar mouth so even 1–3 blooms NEVER float!
  const FOCAL_SLOTS =
  [
    [0, 14], [-38, 18], [40, 16], [-18, -12], [22, -14],
    [-64, 4], [66, 2], [2, 36], [-44, 38], [46, 36],
    [-16, -42], [26, -44], [-72, -24], [74, -22], [-84, 24],
    [86, 22], [-52, -48], [56, -46], [0, -64], [-86, -4],
    [88, -6], [-24, 42], [26, 40], [-36, -64]
  ];

  const FOLIAGE_SLOTS =
  [
    [-98, -32, -28], [98, -28, 28], [-62, -74, -14], [64, -72, 14],
    [-114, 14, -40], [114, 14, 40], [-20, -86, -6], [22, -86, 6],
    [-106, 42, -48], [106, 40, 48]
  ];

  const FILLER_SLOTS =
  [
    [-30, -24], [32, -22], [-60, 0], [62, 2], [0, 18],
    [-40, 26], [42, 26], [-16, -52], [18, -52], [-76, -20],
    [78, -18], [0, -12]
  ];

  const rawImageCache = new Map();
  const processedCache = new Map();

  function hashFloat(seed)
  {
    let hash = 2166136261;
    for (const ch of String(seed))
    {
      hash = Math.imul(hash ^ ch.charCodeAt(0), 16777619);
    }
    hash ^= hash >>> 16;
    hash = Math.imul(hash, 0x7feb352d);
    hash ^= hash >>> 15;
    hash = Math.imul(hash, 0x846ca68b);
    hash ^= hash >>> 16;
    return (hash >>> 0) / 4294967295;
  }

  function clamp(value, min, max)
  {
    return Math.min(max, Math.max(min, value));
  }

  function parseHex(hex)
  {
    const clean = String(hex || "").replace("#", "");
    if (!/^[0-9a-f]{6}$/i.test(clean))
    {
      return [184, 41, 61];
    }
    return [
      parseInt(clean.slice(0, 2), 16),
      parseInt(clean.slice(2, 4), 16),
      parseInt(clean.slice(4, 6), 16)
    ];
  }

  function shadeHex(hex, amount)
  {
    const [r, g, b] = parseHex(hex);
    const adj = (c) => amount >= 0 ? Math.round(c + (255 - c) * amount) : Math.round(c * (1 + amount));
    return "#" + [adj(r), adj(g), adj(b)].map((c) => clamp(c, 0, 255).toString(16).padStart(2, "0")).join("");
  }

  function rgbToHsl(r, g, b)
  {
    r /= 255; g /= 255; b /= 255;
    const max = Math.max(r, g, b), min = Math.min(r, g, b);
    let h = 0, s = 0;
    const l = (max + min) / 2;
    if (max !== min)
    {
      const d = max - min;
      s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
      switch (max)
      {
        case r: h = (g - b) / d + (g < b ? 6 : 0); break;
        case g: h = (b - r) / d + 2; break;
        default: h = (r - g) / d + 4; break;
      }
      h /= 6;
    }
    return [h, s, l];
  }

  function inferVisualType(option, group)
  {
    const explicit = String(option.visualType || "").trim();
    if (explicit && explicit !== "auto" && VISUAL_CATALOG.some((item) => item.id === explicit))
    {
      return explicit;
    }
    const text = `${option.name || ""} ${option.id || ""}`.toLowerCase();
    const groupText = `${group?.name || ""} ${group?.id || ""}`.toLowerCase();

    if (/boneka|doll|bear|teddy|beruang/.test(text)) return "addon-doll";
    if (/cokelat|coklat|chocolate|ferrero|praline/.test(text)) return "addon-chocolate";
    if (/kupu|butterfly/.test(text)) return "addon-butterfly";
    if (/mahkota|tiara|crown/.test(text)) return "addon-crown";
    if (/tusuk mutiara|rantai mutiara|pearl pick/.test(text)) return "addon-pearls";
    if (/topper|wisuda|ucapan kayu|akrilik/.test(text)) return "addon-topper";
    if (/lampu|led|fairy/.test(text)) return "addon-lights";
    if (/kartu.*arch|lengkung/.test(text)) return "card-arch";
    if (/kartu.*kraft|tag.*kraft|segel lilin|wax/.test(text)) return "card-kraft";
    if (/kartu.*floral|scalloped|romantis/.test(text)) return "card-floral";
    if (/kartu|card|greeting|ucapan/.test(text) || /kartu|card/.test(groupText)) return "card-greeting";
    if (/tali goni|twine|jute|rami/.test(text)) return "ribbon-twine";
    if (/pita.*mutiara|bros mutiara|ribbon.*pearl/.test(text)) return "ribbon-pearl";
    if (/pita.*organza|organza.*pita/.test(text)) return "ribbon-organza";
    if (/pita|ribbon|tali|satin/.test(text) || /pita|ribbon/.test(groupText)) return "ribbon-satin";
    if (/linen|goni|burlap|renda/.test(text)) return "wrap-linen";
    if (/french|round|bonnet|scalloped|bulat/.test(text)) return "wrap-round";
    if (/transparan|tile|tulle|bening|organza wrap|cellophane/.test(text)) return "wrap-transparent";
    if (/kraft|rustic|kerucut|koran/.test(text)) return "wrap-kraft";
    if (/kain|kertas|wrap|pembungkus|korean/.test(text) || /kain|kertas|wrap|pembungkus/.test(groupText)) return "wrap-korean";
    if (/chamomile|kamomil|aster kecil/.test(text)) return "foliage-chamomile";
    if (/baby|babys|breath|caspea|gypsophila/.test(text)) return "foliage-babybreath";
    if (/tropis|monstera|palem|palm/.test(text)) return "foliage-tropical";
    if (/ruscus|olive|zaitun/.test(text)) return "foliage-ruscus";
    if (/pakis|fern/.test(text)) return "foliage-fern";
    if (/eucalyptus|daun|leaf|foliage|hijau|pendamping/.test(text) || /daun|foliage|pendamping/.test(groupText)) return "foliage-eucalyptus";
    if (/anyelir|carnation/.test(text)) return "flower-carnation";
    if (/krisan|chrysant|pompom/.test(text)) return "flower-chrysanthemum";
    if (/lavender/.test(text)) return "flower-lavender";
    if (/anemone|ranunculus/.test(text)) return "flower-anemone";
    if (/matahari|sunflower/.test(text)) return "flower-sunflower";
    if (/tulip/.test(text)) return "flower-tulip";
    if (/lili|lily/.test(text)) return "flower-lily";
    if (/hydrangea|hortensia/.test(text)) return "flower-hydrangea";
    if (/peony/.test(text)) return "flower-peony";
    if (/gerbera|daisy/.test(text)) return "flower-gerbera";
    if (/anggrek|orchid/.test(text)) return "flower-orchid";
    if (/mawar|rose/.test(text)) return "flower-rose";
    if (/pelengkap|aksesori|addon|hiasan/.test(groupText)) return "addon-topper";
    return "flower-rose";
  }

  function inferColor(option, visualType)
  {
    const explicit = String(option.visualColor || "").trim();
    if (/^#[0-9a-f]{6}$/i.test(explicit))
    {
      return explicit.toUpperCase();
    }
    const text = `${option.name || ""} ${option.id || ""}`;
    for (const [pattern, hex] of COLOR_KEYWORDS)
    {
      if (pattern.test(text))
      {
        return hex;
      }
    }
    const defaults =
    {
      "flower-rose": "#B8293D",
      "flower-tulip": "#E48FA6",
      "flower-sunflower": "#E6AE2E",
      "flower-lily": "#FAF5EC",
      "flower-hydrangea": "#6D9BC3",
      "flower-peony": "#EB9BB0",
      "flower-gerbera": "#F08C5B",
      "flower-orchid": "#9D7EC7",
      "flower-carnation": "#F29CB0",
      "flower-chrysanthemum": "#F7E6A8",
      "flower-lavender": "#8B6FC2",
      "flower-anemone": "#FAF6EE",
      "foliage-eucalyptus": "#6D8E74",
      "foliage-babybreath": "#FBF9F4",
      "foliage-fern": "#4F7553",
      "foliage-tropical": "#48734C",
      "foliage-ruscus": "#5A7E56",
      "foliage-chamomile": "#FFFDF6",
      "wrap-korean": "#7E9C86",
      "wrap-kraft": "#BA8E62",
      "wrap-transparent": "#EAF0EC",
      "wrap-linen": "#D6C4A8",
      "wrap-round": "#DFB8C1",
      "ribbon-satin": "#E7DCC6",
      "ribbon-organza": "#F3D3DD",
      "ribbon-twine": "#A68259",
      "ribbon-pearl": "#D6A8B4",
      "card-greeting": "#375534",
      "card-arch": "#C99B3B",
      "card-kraft": "#A87C50",
      "card-floral": "#D4889E",
      "addon-doll": "#C7986F",
      "addon-chocolate": "#6E4126",
      "addon-topper": "#D5A848",
      "addon-lights": "#FFE082",
      "addon-butterfly": "#E6A935",
      "addon-crown": "#DFB145",
      "addon-pearls": "#FAF6EE"
    };
    return defaults[visualType] || "#B8293D";
  }

  function loadImage(url)
  {
    if (rawImageCache.has(url))
    {
      return rawImageCache.get(url);
    }
    const promise = new Promise((resolve, reject) =>
    {
      const img = new Image();
      img.decoding = "async";
      img.onload = () => resolve(img);
      img.onerror = () => reject(new Error("Gagal memuat aset: " + url));
      img.src = url;
    });
    rawImageCache.set(url, promise);
    return promise;
  }

  function getLoadedImage(url)
  {
    const entry = rawImageCache.get(url);
    return entry?._resolvedImage || null;
  }

  function ensureLoaded(urls, onReady)
  {
    const pending = [];
    for (const url of urls)
    {
      if (!rawImageCache.has(url))
      {
        const p = loadImage(url).then((img) =>
        {
          p._resolvedImage = img;
          return img;
        }).catch(() => null);
        rawImageCache.set(url, p);
        pending.push(p);
      }
      else
      {
        const existing = rawImageCache.get(url);
        if (!existing._resolvedImage)
        {
          pending.push(existing.then((img) =>
          {
            existing._resolvedImage = img;
            return img;
          }).catch(() => null));
        }
      }
    }
    if (pending.length && onReady)
    {
      Promise.all(pending).then(() => onReady());
    }
  }

  function getFlowerCanvas(visualType, hexColor, poseIndex)
  {
    const pose = clamp(poseIndex, 0, 2);
    const key = `fl|${visualType}|${hexColor}|${pose}`;
    if (processedCache.has(key))
    {
      return processedCache.get(key);
    }

    const [tr, tg, tb] = parseHex(hexColor);
    const [th, ts, tl] = rgbToHsl(tr, tg, tb);
    const isNearWhite = (Math.max(tr, tg, tb) - Math.min(tr, tg, tb)) <= 36 && tl > 0.84;

    let url = REAL_ROOT + "tulip.webp";
    let cols = 3, rows = 1, row = 0;
    let tintMode = "none";

    if (visualType === "flower-rose")
    {
      url = KOREAN_ROOT + "rose-heads.png";
      cols = 3; rows = 2;
      const isCrimson = (th < 0.06 || th > 0.90) && ts > 0.42 && tl < 0.54;
      row = isCrimson ? 0 : 1;
      tintMode = (isCrimson || isNearWhite) ? "none" : "petal-tint";
    }
    else if (visualType === "flower-tulip")
    {
      url = REAL_ROOT + "tulip.webp";
      const isNaturalPink = (th > 0.82 || th < 0.06) && tl > 0.55;
      tintMode = isNaturalPink ? "none" : "soft-wash";
    }
    else if (visualType === "flower-sunflower")
    {
      url = REAL_ROOT + "sunflower.webp";
      tintMode = "none";
    }
    else if (visualType === "flower-peony")
    {
      url = REAL_ROOT + "peony.webp";
      tintMode = isNearWhite ? "none" : "pastel-wash";
    }
    else if (visualType === "flower-hydrangea")
    {
      url = REAL_ROOT + "hydrangea.webp";
      tintMode = isNearWhite ? "none" : "pastel-wash";
    }
    else if (visualType === "flower-lily")
    {
      url = REAL_ROOT + "lily.webp";
      const isOrange = th >= 0.04 && th <= 0.14 && ts > 0.45 && !isNearWhite;
      tintMode = isNearWhite ? "lily-white" : (isOrange ? "none" : "soft-wash");
    }
    else if (visualType === "flower-orchid")
    {
      url = REAL_ROOT + "orchid.webp";
      const isPurple = th >= 0.68 && th <= 0.88;
      tintMode = isNearWhite ? "petal-white" : (isPurple ? "none" : "soft-wash");
    }
    else if (visualType === "flower-gerbera")
    {
      url = REAL_ROOT + "gerbera.webp";
      const isCoral = th <= 0.10 && ts > 0.45 && !isNearWhite;
      tintMode = isCoral ? "none" : "soft-wash";
    }
    else if (visualType === "flower-carnation")
    {
      url = REAL_ROOT + "carnation.webp";
      tintMode = isNearWhite ? "none" : "pastel-wash";
    }
    else if (visualType === "flower-chrysanthemum")
    {
      url = REAL_ROOT + "chrysanthemum.webp";
      const isGreen = th >= 0.18 && th <= 0.40 && ts > 0.35;
      tintMode = isGreen ? "none" : (isNearWhite ? "petal-white" : "petal-tint");
    }
    else if (visualType === "flower-anemone")
    {
      url = REAL_ROOT + "anemone.webp";
      const isRed = (th < 0.05 || th > 0.94) && ts > 0.5 && !isNearWhite;
      tintMode = isRed ? "none" : (isNearWhite ? "anemone-white" : "anemone-tint");
    }
    else if (visualType === "foliage-chamomile")
    {
      url = REAL_ROOT + "chamomile.webp";
      tintMode = "none";
    }

    const img = getLoadedImage(url);
    if (!img)
    {
      return null;
    }

    const cellW = Math.floor(img.naturalWidth / cols);
    const cellH = Math.floor(img.naturalHeight / rows);
    const targetSize = 256;
    const canvas = document.createElement("canvas");
    canvas.width = targetSize;
    canvas.height = targetSize;
    const ctx = canvas.getContext("2d", { willReadFrequently: true });
    ctx.drawImage(img, pose * cellW, row * cellH, cellW, cellH, 0, 0, targetSize, targetSize);

    if (tintMode !== "none")
    {
      const imgData = ctx.getImageData(0, 0, targetSize, targetSize);
      const d = imgData.data;
      for (let i = 0; i < d.length; i += 4)
      {
        if (d[i + 3] < 4) continue;
        const r = d[i], g = d[i + 1], b = d[i + 2];
        const lum = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
        if (tintMode === "lily-white")
        {
          const isStamen = lum < 0.44 || (r > 165 && g < 110 && b < 45);
          if (!isStamen)
          {
            const lift = clamp(0.70 + lum * 0.34, 0, 1);
            d[i] = clamp(Math.round(lift * 252), 0, 255);
            d[i + 1] = clamp(Math.round(lift * 249), 0, 255);
            d[i + 2] = clamp(Math.round(lift * 242), 0, 255);
          }
        }
        else if (tintMode === "anemone-white" || tintMode === "anemone-tint")
        {
          // Preserve anemone's iconic velvet dark-navy center!
          const isDarkCenter = lum < 0.24 || (r < 95 && b > r * 0.65);
          if (!isDarkCenter)
          {
            if (tintMode === "anemone-white")
            {
              const lift = clamp(0.68 + lum * 0.48, 0, 1);
              d[i] = clamp(Math.round(lift * 250), 0, 255);
              d[i + 1] = clamp(Math.round(lift * 247), 0, 255);
              d[i + 2] = clamp(Math.round(lift * 240), 0, 255);
            }
            else
            {
              const lCurve = clamp(0.55 + lum * 0.72, 0.35, 1.08);
              d[i] = clamp(Math.round(tr * lCurve), 0, 255);
              d[i + 1] = clamp(Math.round(tg * lCurve), 0, 255);
              d[i + 2] = clamp(Math.round(tb * lCurve), 0, 255);
            }
          }
        }
        else if (tintMode === "petal-white")
        {
          const lift = clamp(0.66 + lum * 0.36, 0, 1);
          d[i] = clamp(Math.round(lift * 252), 0, 255);
          d[i + 1] = clamp(Math.round(lift * 249), 0, 255);
          d[i + 2] = clamp(Math.round(lift * 243), 0, 255);
        }
        else if (tintMode === "petal-tint")
        {
          const lCurve = Math.pow(clamp(lum * 1.08, 0, 1), 0.90);
          const hi = Math.max(0, (lCurve - 0.78) / 0.22);
          d[i] = clamp(Math.round(tr * lCurve + (255 - tr) * hi * 0.38), 0, 255);
          d[i + 1] = clamp(Math.round(tg * lCurve + (255 - tg) * hi * 0.38), 0, 255);
          d[i + 2] = clamp(Math.round(tb * lCurve + (255 - tb) * hi * 0.38), 0, 255);
        }
        else if (tintMode === "pastel-wash")
        {
          const mix = 0.56;
          const mult = clamp(lum * 1.18, 0.28, 1.08);
          d[i] = clamp(Math.round(r * (1 - mix) + tr * mult * mix), 0, 255);
          d[i + 1] = clamp(Math.round(g * (1 - mix) + tg * mult * mix), 0, 255);
          d[i + 2] = clamp(Math.round(b * (1 - mix) + tb * mult * mix), 0, 255);
        }
        else if (tintMode === "soft-wash")
        {
          const mix = 0.44;
          const mult = clamp(lum * 1.15, 0.22, 1.1);
          d[i] = clamp(Math.round(r * (1 - mix) + tr * mult * mix), 0, 255);
          d[i + 1] = clamp(Math.round(g * (1 - mix) + tg * mult * mix), 0, 255);
          d[i + 2] = clamp(Math.round(b * (1 - mix) + tb * mult * mix), 0, 255);
        }
      }
      ctx.putImageData(imgData, 0, 0);
    }

    processedCache.set(key, canvas);
    return canvas;
  }

  function getKoreanWrapperCanvas(layerKind, hexColor)
  {
    const key = `kwr|${layerKind}|${hexColor}`;
    if (processedCache.has(key)) return processedCache.get(key);
    const url = layerKind === "back" ? KOREAN_ROOT + "back-wrapper.png" : KOREAN_ROOT + "front-collar.png";
    const img = getLoadedImage(url);
    if (!img) return null;

    const [tr, tg, tb] = parseHex(hexColor);
    const isDefaultSage = Math.abs(tr - 126) + Math.abs(tg - 156) + Math.abs(tb - 134) < 42;
    const targetW = 420;
    const targetH = Math.round((img.naturalHeight / img.naturalWidth) * targetW);
    const canvas = document.createElement("canvas");
    canvas.width = targetW; canvas.height = targetH;
    const ctx = canvas.getContext("2d", { willReadFrequently: true });
    ctx.drawImage(img, 0, 0, targetW, targetH);

    if (!isDefaultSage)
    {
      const imgData = ctx.getImageData(0, 0, targetW, targetH);
      const d = imgData.data;
      for (let i = 0; i < d.length; i += 4)
      {
        if (d[i + 3] < 4) continue;
        const r = d[i], g = d[i + 1], b = d[i + 2];
        const sat = Math.max(r, g, b) - Math.min(r, g, b);
        const lum = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
        const isInnerTissue = layerKind === "front" && sat < 13 && lum > 0.68 && (g - r) <= 5;
        if (isInnerTissue) continue;
        const fold = clamp((lum - 0.24) / 0.52, 0.08, 1.15);
        const shade = clamp(0.46 + fold * 0.68, 0.28, 1.18);
        let nr = tr * shade, ng = tg * shade, nb = tb * shade;
        if ((tr + tg + tb) < 220 && fold > 0.72)
        {
          const lift = (fold - 0.72) * 52;
          nr += lift; ng += lift; nb += lift;
        }
        d[i] = clamp(Math.round(nr), 0, 255);
        d[i + 1] = clamp(Math.round(ng), 0, 255);
        d[i + 2] = clamp(Math.round(nb), 0, 255);
      }
      ctx.putImageData(imgData, 0, 0);
    }

    processedCache.set(key, canvas);
    return canvas;
  }

  function getKraftConeCanvas(hexColor, part)
  {
    const key = `kcone|${part}|${hexColor}`;
    if (processedCache.has(key)) return processedCache.get(key);
    const img = getLoadedImage(REAL_ROOT + "wrap-cone.webp");
    if (!img) return null;

    const [tr, tg, tb] = parseHex(hexColor);
    const targetW = 320;
    const targetH = Math.round((img.naturalHeight / img.naturalWidth) * targetW);
    const canvas = document.createElement("canvas");
    canvas.width = targetW; canvas.height = targetH;
    const ctx = canvas.getContext("2d", { willReadFrequently: true });
    ctx.drawImage(img, 0, 0, targetW, targetH);

    const imgData = ctx.getImageData(0, 0, targetW, targetH);
    const d = imgData.data;
    for (let y = 0; y < targetH; y++)
    {
      for (let x = 0; x < targetW; x++)
      {
        const i = (y * targetW + x) * 4;
        if (d[i + 3] < 4) continue;
        // Split cone cleanly into back upper flap vs front V-wrap cuff!
        const splitY = targetH * 0.36 + Math.abs(x - targetW * 0.5) * 0.12;
        if (part === "front" && y < splitY)
        {
          // Feather front cuff edge cleanly
          const dist = splitY - y;
          if (dist > 6) { d[i + 3] = 0; continue; }
          d[i + 3] = Math.round(d[i + 3] * (1 - dist / 6));
        }
        const lum = (0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2]) / 255;
        const fold = clamp((lum - 0.22) / 0.58, 0.10, 1.15);
        const shade = clamp(0.48 + fold * 0.65, 0.30, 1.16);
        // Tactile rustic kraft matte fiber speckle
        const grain = (((i * 2654435761) >>> 24) / 255 - 0.5) * 18;
        d[i] = clamp(Math.round(tr * shade + grain), 0, 255);
        d[i + 1] = clamp(Math.round(tg * shade + grain * 0.85), 0, 255);
        d[i + 2] = clamp(Math.round(tb * shade + grain * 0.65), 0, 255);
      }
    }
    ctx.putImageData(imgData, 0, 0);
    processedCache.set(key, canvas);
    return canvas;
  }

  function getRibbonCanvas(hexColor)
  {
    const key = `rb|${hexColor}`;
    if (processedCache.has(key)) return processedCache.get(key);
    const img = getLoadedImage(KOREAN_ROOT + "ribbon.png");
    if (!img) return null;

    const [tr, tg, tb] = parseHex(hexColor);
    const isDefaultCream = Math.abs(tr - 231) + Math.abs(tg - 220) + Math.abs(tb - 198) < 55;
    const targetW = 220;
    const targetH = Math.round((img.naturalHeight / img.naturalWidth) * targetW);
    const canvas = document.createElement("canvas");
    canvas.width = targetW; canvas.height = targetH;
    const ctx = canvas.getContext("2d", { willReadFrequently: true });
    ctx.drawImage(img, 0, 0, targetW, targetH);

    if (!isDefaultCream)
    {
      const imgData = ctx.getImageData(0, 0, targetW, targetH);
      const d = imgData.data;
      for (let i = 0; i < d.length; i += 4)
      {
        if (d[i + 3] < 4) continue;
        const lum = (0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2]) / 255;
        const shade = clamp(lum * 1.16, 0.20, 1.14);
        const gleam = Math.max(0, (lum - 0.80) / 0.20);
        d[i] = clamp(Math.round(tr * shade + (255 - tr) * gleam * 0.55), 0, 255);
        d[i + 1] = clamp(Math.round(tg * shade + (255 - tg) * gleam * 0.55), 0, 255);
        d[i + 2] = clamp(Math.round(tb * shade + (255 - tb) * gleam * 0.55), 0, 255);
      }
      ctx.putImageData(imgData, 0, 0);
    }

    processedCache.set(key, canvas);
    return canvas;
  }

  // =========================================================================
  // DISTINCT PHYSICAL WRAP MODELS (5 Different Silhouettes!)
  // =========================================================================
  function drawBackWrapperModel(layer, wrapType, hexColor, centerX, collarTopY, wrapScale)
  {
    if (wrapType === "wrap-kraft")
    {
      // Model 2: Tall pointed rustic Kraft Cone + folded newspaper-style diagonal cuff
      const coneBack = getKraftConeCanvas(hexColor, "back");
      if (coneBack)
      {
        const cw = Math.round(256 * wrapScale);
        const ch = Math.round((coneBack.height / coneBack.width) * cw);
        layer.add(new window.Konva.Image(
        {
          image: coneBack,
          x: centerX - cw / 2,
          y: collarTopY - 122,
          width: cw,
          height: ch,
          shadowColor: "#0F2A1D",
          shadowBlur: 12,
          shadowOpacity: 0.16,
          shadowOffsetY: 4
        }));
      }
      return;
    }

    if (wrapType === "wrap-transparent")
    {
      // Model 3: Sheer Frosted Organza / Cellophane Cloud-Puff Silhouette (soft billowing translucent petals!)
      const g = new window.Konva.Group({ x: centerX, y: collarTopY - 10 });
      const puffSpecs = [
        [-84, -76, 62, 74, -28], [84, -76, 62, 74, 28],
        [-38, -104, 68, 72, -12], [40, -102, 68, 72, 12],
        [0, -110, 74, 68, 0], [-108, -22, 54, 66, -42], [108, -22, 54, 66, 42]
      ];
      puffSpecs.forEach(([px, py, rx, ry, rot]) =>
      {
        g.add(new window.Konva.Ellipse(
        {
          x: px * wrapScale,
          y: py * wrapScale,
          radiusX: rx * wrapScale,
          radiusY: ry * wrapScale,
          rotation: rot,
          fillRadialGradientStartPoint: { x: 0, y: -12 },
          fillRadialGradientStartRadius: 4,
          fillRadialGradientEndPoint: { x: 0, y: 0 },
          fillRadialGradientEndRadius: rx * 1.1,
          fillRadialGradientColorStops: [0, "rgba(255,255,255,0.22)", 0.72, "rgba(235,244,240,0.44)", 1, "rgba(255,255,255,0.78)"],
          stroke: "rgba(255,255,255,0.85)",
          strokeWidth: 1.4
        }));
      });
      // Translucent gathered lower skirt
      g.add(new window.Konva.Line(
      {
        points: [-136, -12, -26, 136, -54, 198, 54, 198, 26, 136, 136, -12],
        closed: true,
        fillLinearGradientStartPoint: { x: -120, y: 0 },
        fillLinearGradientEndPoint: { x: 120, y: 180 },
        fillLinearGradientColorStops: [0, "rgba(246,250,248,0.52)", 0.5, "rgba(225,235,230,0.34)", 1, "rgba(255,255,255,0.62)"],
        stroke: "rgba(255,255,255,0.8)",
        strokeWidth: 1.2
      }));
      layer.add(g);
      return;
    }

    if (wrapType === "wrap-linen")
    {
      // Model 4: Rustic Woven Linen / Burlap Criss-Cross Fold + Cream Cotton Lace Trim
      const base = hexColor || "#D6C4A8";
      const dark = shadeHex(base, -0.22);
      const light = shadeHex(base, 0.14);
      const g = new window.Konva.Group({ x: centerX, y: collarTopY - 8 });
      // Criss-cross overlapping woven linen flaps
      [
        { pts: [-126, -86, 22, -118, 68, 28, -42, 132], fill: dark },
        { pts: [126, -82, -20, -114, -68, 28, 42, 132], fill: base },
        { pts: [-144, -22, -48, -112, 0, 128, -32, 196, -74, 188], fill: light },
        { pts: [144, -18, 48, -108, 0, 128, 32, 196, 74, 188], fill: base }
      ].forEach((flap) =>
      {
        g.add(new window.Konva.Line(
        {
          points: flap.pts.map((v) => v * wrapScale),
          closed: true,
          fill: flap.fill,
          stroke: dark,
          strokeWidth: 1,
          shadowColor: "#0F2A1D",
          shadowBlur: 7,
          shadowOpacity: 0.14
        }));
      });
      // Woven burlap cross-hatch texture lines
      for (let i = -110; i <= 110; i += 10)
      {
        g.add(new window.Konva.Line(
        {
          points: [i, -96, i * 0.4, 128],
          stroke: dark,
          strokeWidth: 0.55,
          opacity: 0.22
        }));
      }
      layer.add(g);
      return;
    }

    if (wrapType === "wrap-round")
    {
      // Model 5: French Round Bonnet / Scalloped Halo European Bouquet Frame
      const base = hexColor || "#DFB8C1";
      const dark = shadeHex(base, -0.18);
      const light = shadeHex(base, 0.20);
      const g = new window.Konva.Group({ x: centerX, y: collarTopY - 26 });
      // Scalloped circular pleated halo around the entire floral crown
      const petals = 16;
      for (let i = 0; i < petals; i++)
      {
        const ang = (i / petals) * Math.PI * 2;
        const px = Math.cos(ang) * 98 * wrapScale;
        const py = Math.sin(ang) * 86 * wrapScale;
        g.add(new window.Konva.Circle(
        {
          x: px,
          y: py,
          radius: 42 * wrapScale,
          fillRadialGradientStartPoint: { x: 0, y: 0 },
          fillRadialGradientStartRadius: 6,
          fillRadialGradientEndPoint: { x: 0, y: 0 },
          fillRadialGradientEndRadius: 42 * wrapScale,
          fillRadialGradientColorStops: [0, dark, 0.72, base, 1, light],
          stroke: "#FFFFFF",
          strokeWidth: 0.9,
          opacity: 0.96
        }));
      }
      // Inner cream tulle liner halo
      g.add(new window.Konva.Ellipse(
      {
        x: 0,
        y: 4,
        radiusX: 108 * wrapScale,
        radiusY: 94 * wrapScale,
        fill: "#FBF8F3",
        stroke: light,
        strokeWidth: 2,
        opacity: 0.85
      }));
      // Pleated lower handle skirt
      g.add(new window.Konva.Line(
      {
        points: [-74, 68, -22, 152, -46, 212, 46, 212, 22, 152, 74, 68],
        closed: true,
        fillLinearGradientStartPoint: { x: -60, y: 70 },
        fillLinearGradientEndPoint: { x: 60, y: 200 },
        fillLinearGradientColorStops: [0, dark, 0.45, base, 1, light],
        shadowColor: "#0F2A1D",
        shadowBlur: 8,
        shadowOpacity: 0.14
      }));
      layer.add(g);
      return;
    }

    // Model 1 (default): Photorealistic Korean Fan Paper
    const backCanvas = getKoreanWrapperCanvas("back", hexColor);
    if (backCanvas)
    {
      const bw = Math.round(290 * wrapScale);
      const bh = Math.round((backCanvas.height / backCanvas.width) * bw);
      layer.add(new window.Konva.Image(
      {
        image: backCanvas,
        x: centerX - bw / 2,
        y: collarTopY - 166,
        width: bw,
        height: bh,
        shadowColor: "#0F2A1D",
        shadowBlur: 12,
        shadowOpacity: 0.14,
        shadowOffsetY: 4
      }));
    }
  }

  function drawFrontCollarModel(layer, wrapType, hexColor, centerX, collarTopY, wrapScale)
  {
    if (wrapType === "wrap-kraft")
    {
      const coneFront = getKraftConeCanvas(hexColor, "front");
      if (coneFront)
      {
        const cw = Math.round(256 * wrapScale);
        const ch = Math.round((coneFront.height / coneFront.width) * cw);
        // Subtle warm ivory kraft tissue tucked cleanly INSIDE the V-cone mouth
        layer.add(new window.Konva.Line(
        {
          points: [
            centerX - 78 * wrapScale, collarTopY + 22,
            centerX - 42 * wrapScale, collarTopY + 42,
            centerX, collarTopY + 48,
            centerX + 42 * wrapScale, collarTopY + 42,
            centerX + 78 * wrapScale, collarTopY + 22,
            centerX + 52 * wrapScale, collarTopY + 66,
            centerX - 52 * wrapScale, collarTopY + 66
          ],
          closed: true,
          tension: 0.35,
          fill: "#FAF5EB",
          stroke: "#E7DEC8",
          strokeWidth: 1,
          opacity: 0.90
        }));
        layer.add(new window.Konva.Image(
        {
          image: coneFront,
          x: centerX - cw / 2,
          y: collarTopY - 112,
          width: cw,
          height: ch,
          shadowColor: "#0F2A1D",
          shadowBlur: 9,
          shadowOpacity: 0.18,
          shadowOffsetY: 3
        }));
      }
      return;
    }

    if (wrapType === "wrap-transparent")
    {
      const g = new window.Konva.Group({ x: centerX, y: collarTopY + 16 });
      // Sheer pleated front organza waves overlapping lower stems
      [
        [-118, 0, -48, 36, 0, 96, -32, 118, -110, 48],
        [118, 0, 48, 36, 0, 96, 32, 118, 110, 48],
        [-84, 18, 0, 42, 84, 18, 38, 116, -38, 116]
      ].forEach((pts) =>
      {
        g.add(new window.Konva.Line(
        {
          points: pts.map((v) => v * wrapScale),
          closed: true,
          tension: 0.25,
          fillLinearGradientStartPoint: { x: 0, y: 0 },
          fillLinearGradientEndPoint: { x: 0, y: 118 },
          fillLinearGradientColorStops: [0, "rgba(255,255,255,0.62)", 0.55, "rgba(232,242,237,0.44)", 1, "rgba(255,255,255,0.72)"],
          stroke: "rgba(255,255,255,0.92)",
          strokeWidth: 1.4
        }));
      });
      layer.add(g);
      return;
    }

    if (wrapType === "wrap-linen")
    {
      const base = hexColor || "#D6C4A8";
      const dark = shadeHex(base, -0.22);
      const light = shadeHex(base, 0.16);
      const g = new window.Konva.Group({ x: centerX, y: collarTopY + 30 });
      // Delicate cream cotton lace hugging the LOWER V-shaped linen lip (never crossing blooms!)
      for (let lx = -96; lx <= 96; lx += 12)
      {
        const ratio = Math.abs(lx) / 96;
        const ly = 36 - ratio * 28;
        g.add(new window.Konva.Circle(
        {
          x: lx * wrapScale,
          y: ly * wrapScale,
          radius: 6.5 * wrapScale,
          fill: "rgba(251,247,238,0.88)",
          stroke: "rgba(218,204,180,0.75)",
          strokeWidth: 0.8
        }));
      }
      // Diagonal folded burlap front flaps
      g.add(new window.Konva.Line(
      {
        points: [-118, 6, -12, 42, 22, 102, -28, 104, -92, 58].map((v) => v * wrapScale),
        closed: true,
        fillLinearGradientStartPoint: { x: -115, y: 10 },
        fillLinearGradientEndPoint: { x: 20, y: 102 },
        fillLinearGradientColorStops: [0, light, 0.6, base, 1, dark],
        stroke: dark,
        strokeWidth: 1,
        shadowColor: "#0F2A1D",
        shadowBlur: 7,
        shadowOpacity: 0.18
      }));
      g.add(new window.Konva.Line(
      {
        points: [118, 6, -24, 48, -22, 104, 28, 104, 92, 58].map((v) => v * wrapScale),
        closed: true,
        fillLinearGradientStartPoint: { x: 115, y: 10 },
        fillLinearGradientEndPoint: { x: -20, y: 102 },
        fillLinearGradientColorStops: [0, base, 0.65, light, 1, dark],
        stroke: dark,
        strokeWidth: 1,
        shadowColor: "#0F2A1D",
        shadowBlur: 7,
        shadowOpacity: 0.2
      }));
      layer.add(g);
      return;
    }

    if (wrapType === "wrap-round")
    {
      const base = hexColor || "#DFB8C1";
      const dark = shadeHex(base, -0.18);
      const light = shadeHex(base, 0.20);
      const g = new window.Konva.Group({ x: centerX, y: collarTopY + 30 });
      // Graceful U-bowl translucent white tulle ruffle hugging BELOW the floral crown
      for (let lx = -96; lx <= 96; lx += 16)
      {
        const norm = lx / 96;
        const ly = 38 - (norm * norm) * 28;
        g.add(new window.Konva.Circle(
        {
          x: lx * wrapScale,
          y: ly * wrapScale,
          radius: 10.5 * wrapScale,
          fill: "rgba(255,253,250,0.72)",
          stroke: "rgba(255,255,255,0.88)",
          strokeWidth: 0.9
        }));
      }
      g.add(new window.Konva.Line(
      {
        points: [-118, 10, -56, 40, 0, 50, 56, 40, 118, 10, 76, 76, 22, 104, -22, 104, -76, 76].map((v) => v * wrapScale),
        closed: true,
        tension: 0.35,
        fillLinearGradientStartPoint: { x: 0, y: 12 },
        fillLinearGradientEndPoint: { x: 0, y: 104 },
        fillLinearGradientColorStops: [0, light, 0.55, base, 1, dark],
        stroke: "#FFFFFF",
        strokeWidth: 1.2,
        shadowColor: "#0F2A1D",
        shadowBlur: 9,
        shadowOpacity: 0.20
      }));
      layer.add(g);
      return;
    }

    // Model 1 (default): Photorealistic Korean Front Collar + crinkled white tissue
    const frontCanvas = getKoreanWrapperCanvas("front", hexColor);
    if (frontCanvas)
    {
      const fw = Math.round(284 * wrapScale);
      const fh = Math.round((frontCanvas.height / frontCanvas.width) * fw);
      layer.add(new window.Konva.Image(
      {
        image: frontCanvas,
        x: centerX - fw / 2,
        y: collarTopY,
        width: fw,
        height: fh,
        shadowColor: "#0F2A1D",
        shadowBlur: 10,
        shadowOpacity: 0.18,
        shadowOffsetY: 4
      }));
    }
  }

  // =========================================================================
  // DISTINCT PHYSICAL RIBBON MODELS (4 Different Bow/Tie Styles!)
  // =========================================================================
  function drawRibbonModel(layer, ribbonType, hexColor, centerX, tieY)
  {
    if (ribbonType === "ribbon-twine")
    {
      // Model 3: Multi-wrap Rustic Braided Jute / Hemp Twine Rope
      const base = hexColor || "#A68259";
      const dark = shadeHex(base, -0.32);
      const light = shadeHex(base, 0.22);
      const g = new window.Konva.Group({ x: centerX, y: tieY });
      // 5 wrapped horizontal rustic hemp rope strands
      [-8, -4, 0, 4, 8].forEach((oy, idx) =>
      {
        g.add(new window.Konva.Line(
        {
          points: [-28, oy - 1, 0, oy + 2, 28, oy - 1],
          stroke: idx % 2 === 0 ? base : dark,
          strokeWidth: 3.4,
          tension: 0.3,
          lineCap: "round"
        }));
        g.add(new window.Konva.Line(
        {
          points: [-26, oy - 1.5, 0, oy + 1.5, 26, oy - 1.5],
          stroke: light,
          strokeWidth: 1,
          dash: [4, 4],
          opacity: 0.7
        }));
      });
      // Twine bow loops & natural hanging cords
      [[-24, 6, -12], [24, 6, 12]].forEach(([lx, ly, rot]) =>
      {
        g.add(new window.Konva.Ellipse(
        {
          x: lx, y: ly, radiusX: 20, radiusY: 9, rotation: rot,
          stroke: base, strokeWidth: 3.6, fill: "transparent"
        }));
      });
      g.add(new window.Konva.Line({ points: [-4, 6, -18, 42, -26, 74], stroke: dark, strokeWidth: 3.2, tension: 0.3, lineCap: "round" }));
      g.add(new window.Konva.Line({ points: [4, 6, 16, 48, 28, 80], stroke: base, strokeWidth: 3.2, tension: 0.3, lineCap: "round" }));
      g.add(new window.Konva.Circle({ x: 0, y: 2, radius: 7, fill: dark, stroke: light, strokeWidth: 1 }));
      layer.add(g);
      return;
    }

    if (ribbonType === "ribbon-organza")
    {
      // Model 2: Sheer Wide Double-Loop Luminous Organza Bow
      const base = hexColor || "#F3D3DD";
      const rim = shadeHex(base, 0.36);
      const deep = shadeHex(base, -0.18);
      const g = new window.Konva.Group({ x: centerX, y: tieY + 2 });
      // Flowing sheer organza tails
      [
        [-6, 8, -36, 56, -54, 108, -28, 100, -10, 42],
        [6, 8, 38, 60, 56, 114, 28, 104, 10, 44]
      ].forEach((pts) =>
      {
        g.add(new window.Konva.Line(
        {
          points: pts, closed: true, tension: 0.3,
          fill: base, opacity: 0.56, stroke: rim, strokeWidth: 1.8
        }));
      });
      // Wide double translucent loops (back pair + front pair)
      [
        [-38, -6, 36, 19, -18, 0.44], [38, -6, 36, 19, 18, 0.44],
        [-30, 6, 30, 16, -6, 0.58], [30, 6, 30, 16, 6, 0.58]
      ].forEach(([lx, ly, rx, ry, rot, op]) =>
      {
        g.add(new window.Konva.Ellipse(
        {
          x: lx, y: ly, radiusX: rx, radiusY: ry, rotation: rot,
          fill: base, opacity: op, stroke: rim, strokeWidth: 2
        }));
      });
      g.add(new window.Konva.Rect({ x: -9, y: -8, width: 18, height: 18, cornerRadius: 5, fill: deep, opacity: 0.78, stroke: rim, strokeWidth: 1.2 }));
      layer.add(g);
      return;
    }

    // Model 1 (Satin) & Model 4 (Silk + Pearl Brooch & Draped Pearl Chain)
    const ribbonCanvas = getRibbonCanvas(hexColor);
    if (ribbonCanvas)
    {
      const rw = 104;
      const rh = Math.round((ribbonCanvas.height / ribbonCanvas.width) * rw);
      layer.add(new window.Konva.Image(
      {
        image: ribbonCanvas,
        x: centerX - rw / 2,
        y: tieY - 12,
        width: rw,
        height: rh,
        shadowColor: "#0F2A1D",
        shadowBlur: 8,
        shadowOpacity: 0.24,
        shadowOffsetY: 3
      }));
    }

    if (ribbonType === "ribbon-pearl")
    {
      const g = new window.Konva.Group({ x: centerX, y: tieY + 12 });
      // Graceful draped pearl strands looping below the bow
      const drawBeadArc = (x0, y0, cx, cy, x1, y1, count) =>
      {
        for (let i = 0; i <= count; i++)
        {
          const t = i / count;
          const bx = (1 - t) * (1 - t) * x0 + 2 * (1 - t) * t * cx + t * t * x1;
          const by = (1 - t) * (1 - t) * y0 + 2 * (1 - t) * t * cy + t * t * y1;
          g.add(new window.Konva.Circle(
          {
            x: bx, y: by, radius: 3.1,
            fillRadialGradientStartPoint: { x: -1, y: -1 },
            fillRadialGradientStartRadius: 0.5,
            fillRadialGradientEndPoint: { x: 0, y: 0 },
            fillRadialGradientEndRadius: 3.2,
            fillRadialGradientColorStops: [0, "#FFFFFF", 0.65, "#F6EFE4", 1, "#CFC4B3"],
            shadowColor: "#0F2A1D", shadowBlur: 3, shadowOpacity: 0.22
          }));
        }
      };
      drawBeadArc(-4, 4, -42, 44, -22, 74, 11);
      drawBeadArc(4, 4, 44, 42, 24, 72, 11);
      // Ornate central gold-rimmed pearl brooch at bow knot
      g.add(new window.Konva.Circle({ x: 0, y: 0, radius: 9.5, fill: "#DFB858", stroke: "#FFF4C8", strokeWidth: 1.2, shadowColor: "#0F2A1D", shadowBlur: 5, shadowOpacity: 0.28 }));
      g.add(new window.Konva.Circle(
      {
        x: 0, y: 0, radius: 6.8,
        fillRadialGradientStartPoint: { x: -2, y: -2 },
        fillRadialGradientStartRadius: 1,
        fillRadialGradientEndPoint: { x: 0, y: 0 },
        fillRadialGradientEndRadius: 7,
        fillRadialGradientColorStops: [0, "#FFFFFF", 0.6, "#F8F3EA", 1, "#CEC4B4"]
      }));
      layer.add(g);
    }
  }

  // =========================================================================
  // DISTINCT GREETING CARD MODELS (4 Different Card Styles!)
  // =========================================================================
  function drawGreetingCardModel(group, cardType, message, sender, accentColor)
  {
    const width = 104;
    const height = 78;
    const bodyText = message.trim()
      ? (message.trim().length > 50 ? message.trim().slice(0, 49) + "…" : message.trim())
      : "Tulis pesan kartu Anda…";
    const fromText = sender.trim()
      ? ("— " + (sender.trim().length > 16 ? sender.trim().slice(0, 15) + "…" : sender.trim()))
      : "";

    // Wooden florist pick stick
    group.add(new window.Konva.Line(
    {
      points: [width / 2, height - 4, width / 2 - 4, height + 40],
      stroke: "#C7A77E", strokeWidth: 2.2, lineCap: "round"
    }));

    if (cardType === "card-arch")
    {
      // Model 2: Architectural Gold-Foil Arch Card
      const r = width / 2;
      const archPath = `M 0 ${r} A ${r} ${r} 0 0 1 ${width} ${r} L ${width} ${height + 8} L 0 ${height + 8} Z`;
      const innerPath = `M 6 ${r} A ${r - 6} ${r - 6} 0 0 1 ${width - 6} ${r} L ${width - 6} ${height + 2} L 6 ${height + 2} Z`;
      group.add(new window.Konva.Path(
      {
        data: archPath,
        fillLinearGradientStartPoint: { x: 0, y: 0 },
        fillLinearGradientEndPoint: { x: width, y: height },
        fillLinearGradientColorStops: [0, "#FFFDF9", 1, "#F3ECE0"],
        stroke: "#D5B15A", strokeWidth: 1.4,
        shadowColor: "#0F2A1D", shadowBlur: 10, shadowOpacity: 0.22, shadowOffsetY: 4
      }));
      group.add(new window.Konva.Path({ data: innerPath, stroke: accentColor || "#C99B3B", strokeWidth: 0.9, opacity: 0.72 }));
      group.add(new window.Konva.Text({ x: 10, y: 18, width: width - 20, text: "✦ RylVa Green ✦", fontSize: 7.2, fontFamily: "Poppins, Arial, sans-serif", fontStyle: "600", fill: "#9E7822", align: "center" }));
      group.add(new window.Konva.Text({ x: 10, y: 31, width: width - 20, height: 32, text: bodyText, fontSize: 7.6, lineHeight: 1.25, fontFamily: "Poppins, Arial, sans-serif", fill: message.trim() ? "#0F2A1D" : "#8A958E", align: "center" }));
      if (fromText) group.add(new window.Konva.Text({ x: 10, y: 65, width: width - 20, text: fromText, fontSize: 7.2, fontStyle: "italic", fontFamily: "Poppins, Arial, sans-serif", fill: "#6D5B34", align: "right" }));
      return;
    }

    if (cardType === "card-kraft")
    {
      // Model 3: Rustic Brown Kraft Gift Tag + Brass Eyelet + Red Wax Seal
      const tagPts = [14, 0, width - 14, 0, width, 14, width, height, 0, height, 0, 14];
      group.add(new window.Konva.Line(
      {
        points: tagPts, closed: true,
        fillLinearGradientStartPoint: { x: 0, y: 0 },
        fillLinearGradientEndPoint: { x: width, y: height },
        fillLinearGradientColorStops: [0, "#D3B087", 1, "#B89062"],
        stroke: "#8C6842", strokeWidth: 1.1,
        shadowColor: "#0F2A1D", shadowBlur: 10, shadowOpacity: 0.24, shadowOffsetY: 4
      }));
      group.add(new window.Konva.Circle({ x: width / 2, y: 9, radius: 3.5, fill: "#FBF7F4", stroke: "#99733C", strokeWidth: 1.6 }));
      group.add(new window.Konva.Text({ x: 8, y: 17, width: width - 16, text: "RYLVA GREEN", fontSize: 7, letterSpacing: 1, fontFamily: "Poppins, Arial, sans-serif", fontStyle: "600", fill: "#462F18", align: "center" }));
      group.add(new window.Konva.Text({ x: 8, y: 29, width: width - 16, height: 30, text: bodyText, fontSize: 7.6, lineHeight: 1.25, fontFamily: "Poppins, Arial, sans-serif", fill: message.trim() ? "#2B1B0D" : "#6B5237", align: "center" }));
      if (fromText) group.add(new window.Konva.Text({ x: 8, y: 60, width: width - 30, text: fromText, fontSize: 7, fontStyle: "italic", fontFamily: "Poppins, Arial, sans-serif", fill: "#462F18", align: "left" }));
      // Embossed crimson wax seal at lower right
      group.add(new window.Konva.Circle({ x: width - 15, y: height - 13, radius: 9.5, fill: "#9E2231", stroke: "#751420", strokeWidth: 1, shadowColor: "#0F2A1D", shadowBlur: 4, shadowOpacity: 0.28 }));
      group.add(new window.Konva.Circle({ x: width - 15, y: height - 13, radius: 6.2, stroke: "#CE5B68", strokeWidth: 0.8 }));
      return;
    }

    if (cardType === "card-floral")
    {
      // Model 4: Romantic Blush Scalloped Card
      const blush = accentColor && accentColor !== "#375534" ? shadeHex(accentColor, 0.78) : "#FDF2F5";
      group.add(new window.Konva.Rect(
      {
        width, height, fill: blush, stroke: "#DDA9B8", strokeWidth: 1.3, cornerRadius: 12,
        shadowColor: "#0F2A1D", shadowBlur: 10, shadowOpacity: 0.20, shadowOffsetY: 4
      }));
      group.add(new window.Konva.Rect({ x: 5, y: 5, width: width - 10, height: height - 10, stroke: "#C97D94", strokeWidth: 0.8, dash: [4, 2.5], cornerRadius: 9 }));
      // Tiny rose corner dot accents
      [[10, 10], [width - 10, 10], [10, height - 10], [width - 10, height - 10]].forEach(([cx, cy]) =>
      {
        group.add(new window.Konva.Circle({ x: cx, y: cy, radius: 2.2, fill: "#C96A84", opacity: 0.75 }));
      });
      group.add(new window.Konva.Text({ x: 10, y: 10, width: width - 20, text: "RylVa Green", fontSize: 7.4, fontFamily: "Poppins, Arial, sans-serif", fontStyle: "600", fill: "#9B465F", align: "center" }));
      group.add(new window.Konva.Text({ x: 10, y: 24, width: width - 20, height: 30, text: bodyText, fontSize: 7.6, lineHeight: 1.25, fontFamily: "Poppins, Arial, sans-serif", fill: message.trim() ? "#3B1B24" : "#9E7883", align: "center" }));
      if (fromText) group.add(new window.Konva.Text({ x: 10, y: 58, width: width - 20, text: fromText, fontSize: 7.2, fontStyle: "italic", fontFamily: "Poppins, Arial, sans-serif", fill: "#854558", align: "right" }));
      return;
    }

    // Model 1 (default): Classic Embossed Linen Minimalist Card
    group.add(new window.Konva.Rect(
    {
      width, height: height - 4,
      fillLinearGradientStartPoint: { x: 0, y: 0 },
      fillLinearGradientEndPoint: { x: width, y: height },
      fillLinearGradientColorStops: [0, "#FFFDF9", 1, "#F5EFE3"],
      stroke: "#D4C9B6", strokeWidth: 1, cornerRadius: 5,
      shadowColor: "#0F2A1D", shadowBlur: 10, shadowOpacity: 0.22, shadowOffsetY: 4
    }));
    group.add(new window.Konva.Rect({ x: 5, y: 5, width: width - 10, height: height - 14, stroke: accentColor || "#375534", strokeWidth: 0.7, opacity: 0.48, cornerRadius: 3 }));
    group.add(new window.Konva.Text({ x: 8, y: 9, width: width - 16, text: "RylVa Green", fontSize: 7.5, fontFamily: "Poppins, Arial, sans-serif", fontStyle: "600", fill: "#375534", align: "center" }));
    group.add(new window.Konva.Text({ x: 9, y: 22, width: width - 18, height: 30, text: bodyText, fontSize: 7.8, lineHeight: 1.28, fontFamily: "Poppins, Arial, sans-serif", fill: message.trim() ? "#0F2A1D" : "#8A958E", align: "center" }));
    if (fromText) group.add(new window.Konva.Text({ x: 9, y: 56, width: width - 18, text: fromText, fontSize: 7.2, fontStyle: "italic", fontFamily: "Poppins, Arial, sans-serif", fill: "#5B6F61", align: "right" }));
  }

  function drawMetallicTopper(group)
  {
    group.add(new window.Konva.Line({ points: [0, 8, 0, 72], stroke: "#E4EAE6", strokeWidth: 2.4, opacity: 0.85, lineCap: "round" }));
    group.add(new window.Konva.Ring(
    {
      x: 0, y: -14, innerRadius: 18, outerRadius: 22,
      fillLinearGradientStartPoint: { x: -22, y: -22 },
      fillLinearGradientEndPoint: { x: 22, y: 22 },
      fillLinearGradientColorStops: [0, "#FFF2B2", 0.35, "#D9A83B", 0.7, "#9D6F15", 1, "#F7D97E"],
      shadowColor: "#0F2A1D", shadowBlur: 5, shadowOpacity: 0.25, shadowOffsetY: 2
    }));
    group.add(new window.Konva.Star(
    {
      x: 0, y: -14, numPoints: 6, innerRadius: 5, outerRadius: 11,
      fillLinearGradientStartPoint: { x: -10, y: -10 },
      fillLinearGradientEndPoint: { x: 10, y: 10 },
      fillLinearGradientColorStops: [0, "#FFF6C8", 0.5, "#E0B143", 1, "#A87718"]
    }));
  }

  function drawMiniCrown(group)
  {
    group.add(new window.Konva.Line({ points: [0, 12, 0, 62], stroke: "#E4EAE6", strokeWidth: 2.2, opacity: 0.8 }));
    group.add(new window.Konva.Line(
    {
      points: [-24, 12, -28, -12, -12, 0, 0, -22, 12, 0, 28, -12, 24, 12],
      closed: true,
      fillLinearGradientStartPoint: { x: -26, y: -22 },
      fillLinearGradientEndPoint: { x: 26, y: 14 },
      fillLinearGradientColorStops: [0, "#FFF4BA", 0.35, "#E2B242", 0.72, "#9F7116", 1, "#F8DC80"],
      stroke: "#8F630F", strokeWidth: 1,
      shadowColor: "#0F2A1D", shadowBlur: 7, shadowOpacity: 0.28, shadowOffsetY: 3
    }));
    // Pearls crowning the 3 tips
    [[-28, -14, 3.2], [0, -24, 4.2], [28, -14, 3.2]].forEach(([px, py, r]) =>
    {
      group.add(new window.Konva.Circle({ x: px, y: py, radius: r, fill: "#FFFDF8", stroke: "#D4B668", strokeWidth: 0.8 }));
    });
    group.add(new window.Konva.Rect({ x: -24, y: 9, width: 48, height: 6, cornerRadius: 3, fill: "#C9962B", stroke: "#FFF0B0", strokeWidth: 0.7 }));
  }

  function drawPearlPicks(group)
  {
    const beads = [
      [-68, -28], [-54, -44], [-34, -12], [-18, -56], [4, -22],
      [26, -54], [48, -14], [66, -38], [80, -8], [-76, 8], [16, 12], [-44, 14]
    ];
    beads.forEach(([bx, by], idx) =>
    {
      group.add(new window.Konva.Line({ points: [bx, by + 3, bx * 0.55, by + 36], stroke: "#D9DFDB", strokeWidth: 0.9, opacity: 0.6 }));
      const rad = idx % 3 === 0 ? 4.8 : 3.7;
      group.add(new window.Konva.Circle(
      {
        x: bx, y: by, radius: rad,
        fillRadialGradientStartPoint: { x: -1.4, y: -1.4 },
        fillRadialGradientStartRadius: 0.6,
        fillRadialGradientEndPoint: { x: 0, y: 0 },
        fillRadialGradientEndRadius: rad,
        fillRadialGradientColorStops: [0, "#FFFFFF", 0.62, "#F9F4EA", 1, "#CFC4B2"],
        shadowColor: "#0F2A1D", shadowBlur: 4, shadowOpacity: 0.24
      }));
    });
  }

  function drawFairyLights(group)
  {
    const wire = [-98, -28, -60, -64, -14, -34, 32, -62, 82, -30, 92, 16, 46, 36, -2, 20, -52, 38, -88, 14];
    group.add(new window.Konva.Line({ points: wire, stroke: "#D8BE7A", strokeWidth: 0.85, tension: 0.45, opacity: 0.65 }));
    for (let i = 0; i < wire.length; i += 2)
    {
      const lx = wire[i], ly = wire[i + 1];
      group.add(new window.Konva.Circle(
      {
        x: lx, y: ly, radius: 13,
        fillRadialGradientStartPoint: { x: 0, y: 0 },
        fillRadialGradientStartRadius: 1,
        fillRadialGradientEndPoint: { x: 0, y: 0 },
        fillRadialGradientEndRadius: 13,
        fillRadialGradientColorStops: [0, "rgba(255, 250, 214, 0.92)", 0.35, "rgba(255, 224, 128, 0.48)", 1, "rgba(255, 214, 102, 0)"]
      }));
      group.add(new window.Konva.Circle({ x: lx, y: ly, radius: 2.3, fill: "#FFFDF2" }));
    }
  }

  const thumbDataUrlCache = new Map();
  let thumbOffscreenStage = null;
  let thumbOffscreenLayer = null;

  const SINGLE_SPRITE_THUMBS =
  {
    "flower-lavender": REAL_ROOT + "lavender.webp",
    "foliage-eucalyptus": REAL_ROOT + "eucalyptus.webp",
    "foliage-babybreath": REAL_ROOT + "babybreath.webp",
    "foliage-fern": REAL_ROOT + "fern.webp",
    "foliage-tropical": REAL_ROOT + "foliage-tropical.webp",
    "foliage-ruscus": REAL_ROOT + "foliage-ruscus.webp",
    "addon-doll": REAL_ROOT + "addon-doll.webp",
    "addon-chocolate": REAL_ROOT + "addon-chocolate.webp",
    "addon-butterfly": REAL_ROOT + "addon-butterfly.webp"
  };

  function requiredUrlsForThumb(type)
  {
    const map =
    {
      "flower-rose": [KOREAN_ROOT + "rose-heads.png"],
      "flower-tulip": [REAL_ROOT + "tulip.webp"],
      "flower-sunflower": [REAL_ROOT + "sunflower.webp"],
      "flower-peony": [REAL_ROOT + "peony.webp"],
      "flower-hydrangea": [REAL_ROOT + "hydrangea.webp"],
      "flower-lily": [REAL_ROOT + "lily.webp"],
      "flower-orchid": [REAL_ROOT + "orchid.webp"],
      "flower-gerbera": [REAL_ROOT + "gerbera.webp"],
      "flower-carnation": [REAL_ROOT + "carnation.webp"],
      "flower-chrysanthemum": [REAL_ROOT + "chrysanthemum.webp"],
      "flower-anemone": [REAL_ROOT + "anemone.webp"],
      "foliage-chamomile": [REAL_ROOT + "chamomile.webp"],
      "wrap-korean": [KOREAN_ROOT + "back-wrapper.png", KOREAN_ROOT + "front-collar.png"],
      "wrap-kraft": [REAL_ROOT + "wrap-cone.webp"],
      "ribbon-satin": [KOREAN_ROOT + "ribbon.png"],
      "ribbon-pearl": [KOREAN_ROOT + "ribbon.png"]
    };
    return map[type] || [];
  }

  function ensureThumbStage()
  {
    if (!window.Konva)
    {
      return null;
    }
    if (!thumbOffscreenStage)
    {
      const el = document.createElement("div");
      el.style.cssText = "position:fixed;left:-9999px;top:-9999px;width:460px;height:440px;pointer-events:none;visibility:hidden;";
      el.setAttribute("aria-hidden", "true");
      document.body.appendChild(el);
      thumbOffscreenStage = new window.Konva.Stage({ container: el, width: LOGICAL_WIDTH, height: LOGICAL_HEIGHT });
      thumbOffscreenLayer = new window.Konva.Layer({ listening: false });
      thumbOffscreenStage.add(thumbOffscreenLayer);
    }
    return { stage: thumbOffscreenStage, layer: thumbOffscreenLayer };
  }

  function renderOptionThumbnailDataUrl(type, color)
  {
    const key = `${type}|${color}`;
    if (thumbDataUrlCache.has(key))
    {
      return thumbDataUrlCache.get(key);
    }
    if (SINGLE_SPRITE_THUMBS[type])
    {
      return SINGLE_SPRITE_THUMBS[type];
    }

    // 1. Exact tinted/processed real flower cutout (identical to Konva canvas!)
    if ((type.startsWith("flower-") && type !== "flower-lavender") || type === "foliage-chamomile")
    {
      const sprite = getFlowerCanvas(type, color, 1);
      if (!sprite)
      {
        return null;
      }
      const c = document.createElement("canvas");
      c.width = 88;
      c.height = 88;
      const ctx = c.getContext("2d");
      ctx.drawImage(sprite, 6, 6, 76, 76);
      const url = c.toDataURL("image/png");
      thumbDataUrlCache.set(key, url);
      return url;
    }

    // 2. Exact physical wrap, ribbon, card, or procedural add-on rendered by the SAME Konva drawers!
    const off = ensureThumbStage();
    if (!off)
    {
      return null;
    }
    const { stage, layer } = off;
    layer.destroyChildren();

    let crop = { x: 64, y: 20, width: 332, height: 396, pixelRatio: 0.28 };

    if (type.startsWith("wrap-"))
    {
      const needed = requiredUrlsForThumb(type);
      if (needed.some((u) => !getLoadedImage(u)))
      {
        return null;
      }
      if (type === "wrap-transparent")
      {
        layer.add(new window.Konva.Rect({ x: 54, y: 12, width: 352, height: 416, fill: "#D4DFD7" }));
      }
      drawBackWrapperModel(layer, type, color, 230, 198, 1.0);
      drawFrontCollarModel(layer, type, color, 230, 198, 1.0);
      crop = type === "wrap-round"
        ? { x: 76, y: 26, width: 308, height: 360, pixelRatio: 0.30 }
        : type === "wrap-kraft"
          ? { x: 96, y: 58, width: 268, height: 350, pixelRatio: 0.30 }
          : { x: 72, y: 24, width: 316, height: 386, pixelRatio: 0.28 };
    }
    else if (type.startsWith("ribbon-"))
    {
      const needed = requiredUrlsForThumb(type);
      if (needed.some((u) => !getLoadedImage(u)))
      {
        return null;
      }
      if (type === "ribbon-organza")
      {
        layer.add(new window.Konva.Rect({ x: 130, y: 130, width: 200, height: 200, fill: "#E4ECE6" }));
      }
      drawRibbonModel(layer, type, color, 230, 206);
      crop = type === "ribbon-twine"
        ? { x: 158, y: 168, width: 144, height: 144, pixelRatio: 0.62 }
        : { x: 148, y: 152, width: 164, height: 164, pixelRatio: 0.54 };
    }
    else if (type.startsWith("card-"))
    {
      const g = new window.Konva.Group({ x: 176, y: 178, rotation: -4 });
      drawGreetingCardModel(g, type, "Untukmu", "RylVa", color);
      layer.add(g);
      crop = { x: 154, y: 148, width: 152, height: 152, pixelRatio: 0.58 };
    }
    else if (type === "addon-crown")
    {
      const g = new window.Konva.Group({ x: 230, y: 220, scaleX: 1.45, scaleY: 1.45 });
      drawMiniCrown(g);
      layer.add(g);
      crop = { x: 156, y: 148, width: 148, height: 148, pixelRatio: 0.60 };
    }
    else if (type === "addon-topper")
    {
      const g = new window.Konva.Group({ x: 230, y: 204, scaleX: 1.5, scaleY: 1.5 });
      drawMetallicTopper(g);
      layer.add(g);
      crop = { x: 162, y: 144, width: 136, height: 136, pixelRatio: 0.65 };
    }
    else if (type === "addon-pearls")
    {
      layer.add(new window.Konva.Rect({ x: 100, y: 100, width: 260, height: 260, fill: "#DCE7DF" }));
      const g = new window.Konva.Group({ x: 230, y: 222, scaleX: 1.15, scaleY: 1.15 });
      drawPearlPicks(g);
      layer.add(g);
      crop = { x: 130, y: 138, width: 200, height: 200, pixelRatio: 0.44 };
    }
    else if (type === "addon-lights")
    {
      layer.add(new window.Konva.Rect({ x: 100, y: 100, width: 260, height: 260, fill: "#1F3724" }));
      const g = new window.Konva.Group({ x: 230, y: 215, scaleX: 1.1, scaleY: 1.1 });
      drawFairyLights(g);
      layer.add(g);
      crop = { x: 132, y: 132, width: 196, height: 196, pixelRatio: 0.45 };
    }
    else
    {
      return null;
    }

    layer.draw();
    const url = stage.toDataURL(crop);
    layer.destroyChildren();
    thumbDataUrlCache.set(key, url);
    return url;
  }

  function getOptionThumbnailHtml(option, className = "")
  {
    const type = option.visualType || "flower-rose";
    const color = option.visualColor || "#375534";

    if (SINGLE_SPRITE_THUMBS[type])
    {
      return `<span class="bq-option-thumb ${className}" aria-hidden="true"><img src="${SINGLE_SPRITE_THUMBS[type]}" alt="" width="38" height="38" loading="lazy"></span>`;
    }

    const key = `${type}|${color}`;
    const cached = thumbDataUrlCache.get(key) || renderOptionThumbnailDataUrl(type, color);
    if (cached)
    {
      return `<span class="bq-option-thumb ${className}" aria-hidden="true"><img src="${cached}" alt="" width="40" height="40"></span>`;
    }

    const safeType = String(type).replace(/"/g, "&quot;");
    const safeColor = String(color).replace(/"/g, "&quot;");
    return `<span class="bq-option-thumb ${className}" data-bq-thumb-type="${safeType}" data-bq-thumb-color="${safeColor}" aria-hidden="true"><span class="bq-swatch" style="--bq-swatch:${safeColor}"></span></span>`;
  }

  function hydrateOptionThumbnails(container)
  {
    if (!container)
    {
      return;
    }
    const placeholders = [...container.querySelectorAll("[data-bq-thumb-type]")];
    if (!placeholders.length)
    {
      return;
    }
    const urls = new Set();
    placeholders.forEach((node) =>
    {
      requiredUrlsForThumb(node.dataset.bqThumbType || "").forEach((u) => urls.add(u));
    });

    const applyAll = () =>
    {
      placeholders.forEach((node) =>
      {
        if (!node.isConnected) return;
        const type = node.dataset.bqThumbType || "";
        const color = node.dataset.bqThumbColor || "#375534";
        const url = renderOptionThumbnailDataUrl(type, color);
        if (url)
        {
          node.removeAttribute("data-bq-thumb-type");
          node.removeAttribute("data-bq-thumb-color");
          node.innerHTML = `<img src="${url}" alt="" width="40" height="40">`;
        }
      });
    };

    if (urls.size)
    {
      ensureLoaded([...urls], applyAll);
    }
    applyAll();
  }

  function create(container, { onDragHint, onOffsetsChange, onLayoutChange } = {})
  {
    if (!window.Konva || !container)
    {
      return null;
    }

    container.innerHTML = "";
    const host = document.createElement("div");
    host.className = "bq-konva-host";
    host.setAttribute("data-renderer", "konva-bouquet");
    container.appendChild(host);

    const contextMenu = document.createElement("div");
    contextMenu.className = "bq-context-menu";
    contextMenu.setAttribute("role", "menu");
    contextMenu.hidden = true;
    container.appendChild(contextMenu);

    const stage = new window.Konva.Stage(
    {
      container: host,
      width: LOGICAL_WIDTH,
      height: LOGICAL_HEIGHT
    });

    const backdropLayer = new window.Konva.Layer({ listening: false });
    const wrapperBackLayer = new window.Konva.Layer({ listening: false });
    const foliageLayer = new window.Konva.Layer({ listening: false });
    const flowerLayer = new window.Konva.Layer();
    const wrapperFrontLayer = new window.Konva.Layer({ listening: false });
    const overlayLayer = new window.Konva.Layer();

    stage.add(backdropLayer, wrapperBackLayer, foliageLayer, flowerLayer, wrapperFrontLayer, overlayLayer);

    const offsets = new Map();
    const layerOrder = new Map();
    let lastState = null;
    let tooltipNode = null;
    let contextTarget = null;
    let destroyed = false;

    function notifyLayout()
    {
      const layout = getLayout();
      onOffsetsChange?.(layout.offsets);
      onLayoutChange?.(layout);
    }

    function hideContextMenu()
    {
      contextTarget = null;
      contextMenu.hidden = true;
      contextMenu.innerHTML = "";
    }

    const onGlobalPointerDown = (event) =>
    {
      if (!contextMenu.hidden && !contextMenu.contains(event.target))
      {
        hideContextMenu();
      }
    };
    const onGlobalKeyDown = (event) =>
    {
      if (event.key === "Escape" && !contextMenu.hidden)
      {
        hideContextMenu();
      }
    };
    document.addEventListener("pointerdown", onGlobalPointerDown, true);
    document.addEventListener("keydown", onGlobalKeyDown);
    host.addEventListener("contextmenu", (event) => event.preventDefault());

    function fitStage()
    {
      if (destroyed) return;
      const rect = container.getBoundingClientRect();
      const availW = Math.max(240, rect.width || LOGICAL_WIDTH);
      const availH = Math.max(240, rect.height || LOGICAL_HEIGHT);
      const scale = Math.min(availW / LOGICAL_WIDTH, availH / LOGICAL_HEIGHT);
      stage.width(Math.round(LOGICAL_WIDTH * scale));
      stage.height(Math.round(LOGICAL_HEIGHT * scale));
      stage.scale({ x: scale, y: scale });
      stage.batchDraw();
    }

    const resizeObserver = typeof ResizeObserver === "function" ? new ResizeObserver(fitStage) : null;
    resizeObserver?.observe(container);
    fitStage();

    function showTooltip(label, x, y)
    {
      if (!tooltipNode)
      {
        tooltipNode = new window.Konva.Label({ listening: false });
        tooltipNode.add(new window.Konva.Tag(
        {
          fill: "#0F2A1D", cornerRadius: 6, pointerDirection: "down", pointerWidth: 8, pointerHeight: 5
        }));
        tooltipNode.add(new window.Konva.Text(
        {
          text: "", fontFamily: "Poppins, Arial, sans-serif", fontSize: 11, padding: 6, fill: "#FBF7F4"
        }));
        overlayLayer.add(tooltipNode);
      }
      tooltipNode.getText().text(label);
      tooltipNode.position({ x: clamp(x, 60, LOGICAL_WIDTH - 60), y: clamp(y - 30, 26, LOGICAL_HEIGHT - 20) });
      tooltipNode.visible(true);
      overlayLayer.batchDraw();
    }

    function hideTooltip()
    {
      if (tooltipNode)
      {
        tooltipNode.visible(false);
        overlayLayer.batchDraw();
      }
    }

    function effectiveSort(node)
    {
      const key = node.getAttr("itemKey");
      if (key && layerOrder.has(key))
      {
        return layerOrder.get(key);
      }
      return node.getAttr("sortY") ?? node.y();
    }

    function resortFlowerLayer()
    {
      const children = flowerLayer.getChildren().slice();
      children.sort((a, b) => effectiveSort(a) - effectiveSort(b));
      children.forEach((child, idx) => child.zIndex(idx));
      flowerLayer.batchDraw();
    }

    function boxesOverlap(a, b)
    {
      const ra = a.getClientRect({ relativeTo: stage });
      const rb = b.getClientRect({ relativeTo: stage });
      const pad = 4;
      return !(ra.x + ra.width - pad < rb.x || rb.x + rb.width - pad < ra.x
        || ra.y + ra.height - pad < rb.y || rb.y + rb.height - pad < ra.y);
    }

    function sortableSiblings()
    {
      return flowerLayer.getChildren().slice()
        .filter((child) => Boolean(child.getAttr("itemKey")))
        .sort((a, b) => effectiveSort(a) - effectiveSort(b));
    }

    function adjustLayer(node, direction)
    {
      if (!node || node.getLayer() !== flowerLayer)
      {
        return;
      }
      const siblings = sortableSiblings();
      const idx = siblings.indexOf(node);
      if (idx === -1 || siblings.length < 2)
      {
        return;
      }
      let targetIdx = idx;
      if (direction === "front")
      {
        targetIdx = siblings.length - 1;
      }
      else if (direction === "back")
      {
        targetIdx = 0;
      }
      else if (direction === "forward")
      {
        let nextOverlap = -1;
        for (let j = idx + 1; j < siblings.length; j++)
        {
          if (boxesOverlap(node, siblings[j]))
          {
            nextOverlap = j;
            break;
          }
        }
        targetIdx = nextOverlap !== -1 ? nextOverlap : Math.min(siblings.length - 1, idx + 1);
      }
      else if (direction === "backward")
      {
        let prevOverlap = -1;
        for (let j = idx - 1; j >= 0; j--)
        {
          if (boxesOverlap(node, siblings[j]))
          {
            prevOverlap = j;
            break;
          }
        }
        targetIdx = prevOverlap !== -1 ? prevOverlap : Math.max(0, idx - 1);
      }
      if (targetIdx === idx)
      {
        return;
      }
      siblings.splice(idx, 1);
      siblings.splice(targetIdx, 0, node);
      siblings.forEach((child, orderIndex) =>
      {
        const key = child.getAttr("itemKey");
        if (key)
        {
          layerOrder.set(key, (orderIndex + 1) * 10);
        }
      });
      resortFlowerLayer();
      notifyLayout();
      onDragHint?.();
    }

    function openContextMenu(node, key, label, clientX, clientY)
    {
      hideTooltip();
      contextTarget = { node, key, label };
      const inFlowerLayer = node.getLayer() === flowerLayer;
      const siblings = inFlowerLayer ? sortableSiblings() : [];
      const idx = inFlowerLayer ? siblings.indexOf(node) : -1;
      const atFront = idx >= siblings.length - 1;
      const atBack = idx <= 0;
      const hasCustomItem = offsets.has(key) || layerOrder.has(key);

      contextMenu.innerHTML = "";
      const title = document.createElement("div");
      title.className = "bq-context-title";
      title.textContent = label;
      contextMenu.appendChild(title);

      const addItem = (text, action, disabled = false) =>
      {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "bq-context-item";
        btn.setAttribute("role", "menuitem");
        btn.textContent = text;
        btn.disabled = disabled;
        btn.dataset.bqLayerAction = action;
        btn.addEventListener("click", (event) =>
        {
          event.stopPropagation();
          if (action === "reset-item")
          {
            offsets.delete(key);
            layerOrder.delete(key);
            hideContextMenu();
            if (lastState) update(lastState);
            notifyLayout();
            onDragHint?.();
          }
          else
          {
            adjustLayer(node, action);
            hideContextMenu();
          }
        });
        contextMenu.appendChild(btn);
      };

      if (inFlowerLayer && siblings.length > 1)
      {
        addItem("↑ Majukan 1 lapisan", "forward", atFront);
        addItem("⤒ Paling depan", "front", atFront);
        addItem("↓ Mundurkan 1 lapisan", "backward", atBack);
        addItem("⤓ Paling belakang", "back", atBack);
      }
      addItem("↺ Reset posisi & lapisan", "reset-item", !hasCustomItem);

      contextMenu.hidden = false;
      const box = container.getBoundingClientRect();
      const menuW = contextMenu.offsetWidth || 196;
      const menuH = contextMenu.offsetHeight || 168;
      const relX = clamp(clientX - box.left, 8, Math.max(8, box.width - menuW - 8));
      const relY = clamp(clientY - box.top, 8, Math.max(8, box.height - menuH - 8));
      contextMenu.style.left = `${Math.round(relX)}px`;
      contextMenu.style.top = `${Math.round(relY)}px`;
    }

    function bindInteractive(node, key, label, bounds, onPositionChanged = null, depthBias = 0)
    {
      node.setAttr("itemKey", key);
      node.setAttr("itemLabel", label);
      node.draggable(true);
      node.dragBoundFunc((pos) =>
      {
        const s = stage.scaleX() || 1;
        return {
          x: clamp(pos.x / s, bounds.minX, bounds.maxX) * s,
          y: clamp(pos.y / s, bounds.minY, bounds.maxY) * s
        };
      });
      node.on("mouseenter", () =>
      {
        stage.container().style.cursor = "grab";
        showTooltip(`${label} · klik kanan: atur lapisan`, node.x(), node.y());
      });
      node.on("mouseleave", () =>
      {
        stage.container().style.cursor = "default";
        hideTooltip();
      });
      node.on("contextmenu", (e) =>
      {
        e.evt.preventDefault();
        e.cancelBubble = true;
        openContextMenu(node, key, label, e.evt.clientX, e.evt.clientY);
      });
      let pressTimer = null;
      node.on("touchstart", (e) =>
      {
        clearTimeout(pressTimer);
        const touch = e.evt.touches?.[0];
        if (!touch) return;
        const cx = touch.clientX, cy = touch.clientY;
        pressTimer = setTimeout(() => openContextMenu(node, key, label, cx, cy), 550);
      });
      node.on("touchmove touchend touchcancel", () => clearTimeout(pressTimer));
      node.on("dragstart", () =>
      {
        clearTimeout(pressTimer);
        hideContextMenu();
        stage.container().style.cursor = "grabbing";
        const bs = node.getAttr("baseScale") || 1;
        node.to({ scaleX: bs * 1.06, scaleY: bs * 1.06, duration: 0.1 });
        hideTooltip();
      });
      node.on("dragend", () =>
      {
        stage.container().style.cursor = "grab";
        const bs = node.getAttr("baseScale") || 1;
        node.to({ scaleX: bs, scaleY: bs, duration: 0.12 });
        offsets.set(key, { x: node.x(), y: node.y() });
        node.setAttr("sortY", node.y() + depthBias);
        onPositionChanged?.(node.x(), node.y());
        if (node.getLayer() === flowerLayer)
        {
          resortFlowerLayer();
        }
        notifyLayout();
        onDragHint?.();
      });
    }

    function drawBackdrop()
    {
      backdropLayer.destroyChildren();
      backdropLayer.add(new window.Konva.Rect(
      {
        width: LOGICAL_WIDTH, height: LOGICAL_HEIGHT,
        fillRadialGradientStartPoint: { x: LOGICAL_WIDTH * 0.5, y: LOGICAL_HEIGHT * 0.42 },
        fillRadialGradientStartRadius: 20,
        fillRadialGradientEndPoint: { x: LOGICAL_WIDTH * 0.5, y: LOGICAL_HEIGHT * 0.48 },
        fillRadialGradientEndRadius: 280,
        fillRadialGradientColorStops: [0, "#FAF8F3", 0.72, "#EDF0E8", 1, "#E2E8DF"]
      }));
      backdropLayer.add(new window.Konva.Circle({ x: LOGICAL_WIDTH / 2, y: 222, radius: 174, fill: "#FBF7F4", opacity: 0.62 }));
      backdropLayer.add(new window.Konva.Ellipse({ x: LOGICAL_WIDTH / 2, y: 414, radiusX: 74, radiusY: 11, fill: "#0F2A1D", opacity: 0.12 }));
    }

    function drawEmptyState()
    {
      const cx = LOGICAL_WIDTH / 2;
      const g = new window.Konva.Group({ listening: false });
      const backImg = getKoreanWrapperCanvas("back", "#7E9C86");
      if (backImg)
      {
        g.add(new window.Konva.Image(
        {
          image: backImg,
          x: cx - 120, y: 52, width: 240,
          height: Math.round((backImg.height / backImg.width) * 240),
          opacity: 0.42
        }));
      }
      g.add(new window.Konva.Text(
      {
        x: 50, y: 344, width: LOGICAL_WIDTH - 100,
        text: "Pilih bunga utama, kain pembungkus, pita, atau pelengkap untuk mulai merakit buket",
        fontSize: 12.5, lineHeight: 1.45,
        fontFamily: "Poppins, Arial, sans-serif", fill: "#4A5E51", align: "center"
      }));
      overlayLayer.add(g);
    }

    function poseForX(x, centerX)
    {
      if (x < centerX - 24) return 0;
      if (x > centerX + 24) return 2;
      return 1;
    }

    function fanTilt(x, centerX, key)
    {
      const dist = (x - centerX) / 130;
      const jitter = (hashFloat(key + "-tilt") - 0.5) * 10;
      return clamp(dist * 16 + jitter, -22, 22);
    }

    function update(state)
    {
      if (destroyed) return;
      lastState = state;
      const { groups = [], options = [], selections = {}, draft = {} } = state;

      const requiredUrls = new Set(
      [
        KOREAN_ROOT + "back-wrapper.png",
        KOREAN_ROOT + "front-collar.png",
        KOREAN_ROOT + "ribbon.png"
      ]);
      const groupMap = new Map(groups.map((g) => [g.id, g]));
      const chosen = [];
      for (const opt of options)
      {
        const qty = Number(selections[opt.id] || 0);
        if (qty <= 0) continue;
        const group = groupMap.get(opt.groupId);
        const visualType = inferVisualType(opt, group);
        const visualColor = inferColor(opt, visualType);
        chosen.push({ option: opt, qty, visualType, visualColor });

        const urlMap =
        {
          "flower-rose": KOREAN_ROOT + "rose-heads.png",
          "flower-tulip": REAL_ROOT + "tulip.webp",
          "flower-sunflower": REAL_ROOT + "sunflower.webp",
          "flower-peony": REAL_ROOT + "peony.webp",
          "flower-hydrangea": REAL_ROOT + "hydrangea.webp",
          "flower-lily": REAL_ROOT + "lily.webp",
          "flower-orchid": REAL_ROOT + "orchid.webp",
          "flower-gerbera": REAL_ROOT + "gerbera.webp",
          "flower-carnation": REAL_ROOT + "carnation.webp",
          "flower-chrysanthemum": REAL_ROOT + "chrysanthemum.webp",
          "flower-lavender": REAL_ROOT + "lavender.webp",
          "flower-anemone": REAL_ROOT + "anemone.webp",
          "foliage-eucalyptus": REAL_ROOT + "eucalyptus.webp",
          "foliage-babybreath": REAL_ROOT + "babybreath.webp",
          "foliage-fern": REAL_ROOT + "fern.webp",
          "foliage-tropical": REAL_ROOT + "foliage-tropical.webp",
          "foliage-ruscus": REAL_ROOT + "foliage-ruscus.webp",
          "foliage-chamomile": REAL_ROOT + "chamomile.webp",
          "wrap-kraft": REAL_ROOT + "wrap-cone.webp",
          "addon-doll": REAL_ROOT + "addon-doll.webp",
          "addon-chocolate": REAL_ROOT + "addon-chocolate.webp",
          "addon-butterfly": REAL_ROOT + "addon-butterfly.webp"
        };
        if (urlMap[visualType]) requiredUrls.add(urlMap[visualType]);
      }

      ensureLoaded([...requiredUrls], () =>
      {
        if (!destroyed && lastState === state) update(lastState);
      });

      drawBackdrop();
      hideContextMenu();
      wrapperBackLayer.destroyChildren();
      foliageLayer.destroyChildren();
      flowerLayer.destroyChildren();
      wrapperFrontLayer.destroyChildren();
      overlayLayer.destroyChildren();
      tooltipNode = null;

      const hasCardText = Boolean((draft.message || "").trim() || (draft.sender || "").trim());
      if (!chosen.length && !hasCardText)
      {
        drawEmptyState();
        stage.batchDraw();
        return;
      }

      const wrapItem = chosen.find((item) => item.visualType.startsWith("wrap-"));
      const ribbonItem = chosen.find((item) => item.visualType.startsWith("ribbon-"));
      const cardItem = chosen.find((item) => item.visualType.startsWith("card-"));
      const flowerItems = chosen.filter((item) => item.visualType.startsWith("flower-") && item.visualType !== "flower-lavender");
      const lavenderItems = chosen.filter((item) => item.visualType === "flower-lavender");
      const foliageItems = chosen.filter((item) =>
        ["foliage-eucalyptus", "foliage-fern", "foliage-tropical", "foliage-ruscus"].includes(item.visualType));
      const fillerItems = chosen.filter((item) =>
        item.visualType === "foliage-babybreath" || item.visualType === "foliage-chamomile");
      const addonItems = chosen.filter((item) => item.visualType.startsWith("addon-"));

      const centerX = LOGICAL_WIDTH / 2;
      const crownCenterY = 198;

      // Expand focal blooms (generous minimum cluster so bouquets look full & grounded!)
      const flowerInstances = [];
      for (const item of flowerItems)
      {
        const perPack = item.visualType === "flower-hydrangea" ? 2 : 3;
        const count = clamp(item.qty * perPack, 2, 14);
        for (let i = 0; i < count; i++)
        {
          const key = `fl-${item.option.id}-${i}`;
          flowerInstances.push({ item, key, sort: hashFloat(key + "-s") });
        }
      }
      flowerInstances.sort((a, b) => a.sort - b.sort);
      const activeFlowers = flowerInstances.slice(0, FOCAL_SLOTS.length);
      const wrapScale = clamp(0.96 + Math.sqrt(Math.max(1, activeFlowers.length)) * 0.04, 0.96, 1.15);

      const verticalSpread = activeFlowers.length > 12 ? 0.88 : activeFlowers.length > 5 ? 0.96 : 0.82;
      const placedFlowers = activeFlowers.map((entry, idx) =>
      {
        const [dx, dy] = FOCAL_SLOTS[idx];
        const saved = offsets.get(entry.key);
        const x = saved ? saved.x : centerX + dx + (hashFloat(entry.key + "-x") - 0.5) * 8;
        const y = saved ? saved.y : crownCenterY + dy * verticalSpread + (hashFloat(entry.key + "-y") - 0.5) * 8;
        return { ...entry, x, y };
      });

      // Dynamic collar height: hugs snugly around lower blooms so they NEVER float!
      const lowestBloomY = placedFlowers.length
        ? Math.max(...placedFlowers.map((p) => p.y))
        : 218;
      const collarTopY = Math.round(clamp(lowestBloomY - 38, 178, 206));
      const tieY = collarTopY + 122;

      // 1. DISTINCT BACK WRAPPING PAPER MODEL
      if (wrapItem || flowerItems.length > 0 || lavenderItems.length > 0 || foliageItems.length > 0)
      {
        const wType = wrapItem ? wrapItem.visualType : "wrap-korean";
        const wColor = wrapItem ? wrapItem.visualColor : "#7E9C86";
        drawBackWrapperModel(wrapperBackLayer, wType, wColor, centerX, collarTopY, wrapScale);
      }

      // 2. BOTANICAL STEMS BACKING (connects every bloom down into the tie-neck — ZERO floating!)
      const stemGroup = new window.Konva.Group({ listening: false });
      stemGroup.setAttr("sortY", -999);
      placedFlowers.forEach((entry) =>
      {
        const midX = entry.x + (centerX - entry.x) * 0.35;
        const midY = (entry.y + tieY) * 0.5;
        stemGroup.add(new window.Konva.Line(
        {
          points: [entry.x, entry.y + 8, midX, midY, centerX + (entry.x - centerX) * 0.14, tieY - 6],
          stroke: "#3D5B39",
          strokeWidth: 3.4,
          tension: 0.28,
          lineCap: "round",
          opacity: 0.88
        }));
        // Small dark-green calyx leaf tuck right underneath bloom
        stemGroup.add(new window.Konva.Ellipse(
        {
          x: entry.x + (entry.x < centerX ? -12 : 12),
          y: entry.y + 26,
          radiusX: 14, radiusY: 6.5,
          rotation: entry.x < centerX ? -28 : 28,
          fill: "#4A6E46", opacity: 0.85
        }));
      });
      flowerLayer.add(stemGroup);

      // 3. UNIFIED DEPTH-SORTED FOLIAGE + FLOWERS + INTEGRATED ADD-ONS (BEHIND FRONT COLLAR!)
      //    Every leaf, flower & add-on shares `flowerLayer` so right-click layer ordering works freely across all elements!
      const depthItems = [];

      // 3a. Real Foliage & Lavender Spikes (default behind blooms at `y - 90`, freely layerable via right-click!)
      const foliageInstances = [];
      for (const item of [...foliageItems, ...lavenderItems])
      {
        const count = clamp(item.qty * 3, 2, 6);
        for (let i = 0; i < count; i++)
        {
          foliageInstances.push({ item, key: `fg-${item.option.id}-${i}` });
        }
      }
      foliageInstances.slice(0, FOLIAGE_SLOTS.length).forEach((entry, idx) =>
      {
        const [dx, dy, baseRot] = FOLIAGE_SLOTS[idx];
        const saved = offsets.get(entry.key);
        const x = saved ? saved.x : centerX + dx;
        const y = saved ? saved.y : crownCenterY + dy;
        const urlMap =
        {
          "foliage-fern": REAL_ROOT + "fern.webp",
          "foliage-tropical": REAL_ROOT + "foliage-tropical.webp",
          "foliage-ruscus": REAL_ROOT + "foliage-ruscus.webp",
          "flower-lavender": REAL_ROOT + "lavender.webp",
          "foliage-eucalyptus": REAL_ROOT + "eucalyptus.webp"
        };
        const img = getLoadedImage(urlMap[entry.item.visualType] || (REAL_ROOT + "eucalyptus.webp"));
        if (!img) return;
        const fh = entry.item.visualType === "foliage-tropical" ? 126
          : entry.item.visualType === "flower-lavender" ? 132
          : 138;
        const fw = Math.round((img.naturalWidth / img.naturalHeight) * fh);
        const mirror = dx < 0 ? -1 : 1;
        const g = new window.Konva.Group(
        {
          x, y,
          rotation: baseRot + (hashFloat(entry.key + "-r") - 0.5) * 10
        });
        g.setAttr("baseScale", 1);
        g.setAttr("sortY", y - 90);
        // Subtle green stem extension reaching down into collar
        g.add(new window.Konva.Line(
        {
          points: [0, fh * 0.25, (centerX - x) * 0.35, 110],
          stroke: "#42613F", strokeWidth: 2.2, opacity: 0.72, lineCap: "round"
        }));
        g.add(new window.Konva.Image(
        {
          image: img,
          x: -fw / 2, y: -fh / 2, width: fw, height: fh,
          scaleX: mirror, offsetX: mirror < 0 ? fw : 0,
          shadowColor: "#0F2A1D", shadowBlur: 5, shadowOpacity: 0.16, shadowOffsetY: 2
        }));
        bindInteractive(g, entry.key, entry.item.option.name, { minX: 60, maxX: LOGICAL_WIDTH - 60, minY: 42, maxY: 268 }, null, -90);
        depthItems.push(g);
      });

      // 4a. Focal Multi-Angle Flowers
      placedFlowers.forEach((entry) =>
      {
        const pose = poseForX(entry.x, centerX);
        const sprite = getFlowerCanvas(entry.item.visualType, entry.item.visualColor, pose);
        if (!sprite) return;
        const depth = clamp((entry.y - 120) / 130, 0, 1);
        const size = entry.item.visualType === "flower-hydrangea" ? 96
          : entry.item.visualType === "flower-peony" ? 86
          : entry.item.visualType === "flower-sunflower" ? 84
          : entry.item.visualType === "flower-lily" ? 86
          : entry.item.visualType === "flower-chrysanthemum" ? 78
          : 78;
        const baseScale = clamp(0.88 + hashFloat(entry.key + "-sc") * 0.14 + depth * 0.14, 0.86, 1.15);

        const g = new window.Konva.Group(
        {
          x: entry.x, y: entry.y,
          scaleX: baseScale, scaleY: baseScale,
          rotation: fanTilt(entry.x, centerX, entry.key)
        });
        g.setAttr("baseScale", baseScale);
        g.setAttr("sortY", entry.y);

        const imgNode = new window.Konva.Image(
        {
          image: sprite,
          x: -size / 2, y: -size / 2, width: size, height: size,
          shadowColor: "#0F2A1D", shadowBlur: 9, shadowOpacity: 0.25, shadowOffsetY: 4
        });
        g.add(imgNode);

        bindInteractive(g, entry.key, entry.item.option.name, { minX: 82, maxX: LOGICAL_WIDTH - 82, minY: 64, maxY: 256 }, (nx) =>
        {
          const nextPose = poseForX(nx, centerX);
          const nextSprite = getFlowerCanvas(entry.item.visualType, entry.item.visualColor, nextPose);
          if (nextSprite)
          {
            imgNode.image(nextSprite);
            g.rotation(fanTilt(nx, centerX, entry.key));
          }
        });
        depthItems.push(g);
      });

      // 4b. Fillers (Baby's Breath & Chamomile tucked naturally among blooms)
      const fillerInstances = [];
      for (const item of fillerItems)
      {
        const count = clamp(item.qty * 3, 2, 7);
        for (let i = 0; i < count; i++)
        {
          fillerInstances.push({ item, key: `fill-${item.option.id}-${i}` });
        }
      }
      fillerInstances.slice(0, FILLER_SLOTS.length).forEach((entry, idx) =>
      {
        const [dx, dy] = FILLER_SLOTS[idx];
        const saved = offsets.get(entry.key);
        const x = saved ? saved.x : centerX + dx;
        const y = saved ? saved.y : crownCenterY + dy;
        const g = new window.Konva.Group({ x, y, rotation: fanTilt(x, centerX, entry.key) });
        g.setAttr("baseScale", 1);
        g.setAttr("sortY", y - 6);

        if (entry.item.visualType === "foliage-chamomile")
        {
          const sp = getFlowerCanvas("foliage-chamomile", "#FFFDF6", poseForX(x, centerX));
          if (!sp) return;
          const sz = 44;
          g.add(new window.Konva.Image({ image: sp, x: -sz / 2, y: -sz / 2, width: sz, height: sz, shadowColor: "#0F2A1D", shadowBlur: 4, shadowOpacity: 0.2 }));
        }
        else
        {
          const bbImg = getLoadedImage(REAL_ROOT + "babybreath.webp");
          if (!bbImg) return;
          const sz = Math.round(74 + hashFloat(entry.key + "-sz") * 14);
          g.add(new window.Konva.Image({ image: bbImg, x: -sz / 2, y: -sz / 2, width: sz, height: Math.round((bbImg.naturalHeight / bbImg.naturalWidth) * sz) }));
        }
        bindInteractive(g, entry.key, entry.item.option.name, { minX: 74, maxX: LOGICAL_WIDTH - 74, minY: 56, maxY: 256 }, null, -6);
        depthItems.push(g);
      });

      // 4c. DEPTH-INTEGRATED ADD-ONS (nestle right INSIDE the flower cluster — behind front blooms & front tissue!)
      addonItems.forEach((item) =>
      {
        if (item.visualType === "addon-lights")
        {
          const lightsGroup = new window.Konva.Group({ x: centerX, y: crownCenterY - 6, listening: false });
          drawFairyLights(lightsGroup);
          overlayLayer.add(lightsGroup);
          return;
        }
        if (item.visualType === "addon-pearls")
        {
          const pearlsGroup = new window.Konva.Group({ x: centerX, y: crownCenterY, listening: false });
          pearlsGroup.setAttr("sortY", crownCenterY + 26);
          drawPearlPicks(pearlsGroup);
          depthItems.push(pearlsGroup);
          return;
        }

        if (item.visualType === "addon-butterfly")
        {
          const bfImg = getLoadedImage(REAL_ROOT + "addon-butterfly.webp");
          if (!bfImg) return;
          // 2 delicate butterflies perched naturally on opposite rims of the floral crown!
          [[-62, crownCenterY - 42, -22, 0], [58, crownCenterY - 26, 20, 1]].forEach(([bx, by, rot, idx]) =>
          {
            const key = `addon-${item.option.id}-${idx}`;
            const saved = offsets.get(key);
            const g = new window.Konva.Group({ x: saved ? saved.x : centerX + bx, y: saved ? saved.y : by, rotation: rot });
            g.setAttr("baseScale", 1);
            g.setAttr("sortY", (saved ? saved.y : by) + 45);
            const bw = 46, bh = Math.round((bfImg.naturalHeight / bfImg.naturalWidth) * bw);
            g.add(new window.Konva.Image(
            {
              image: bfImg, x: -bw / 2, y: -bh / 2, width: bw, height: bh,
              shadowColor: "#0F2A1D", shadowBlur: 6, shadowOpacity: 0.28, shadowOffsetY: 3
            }));
            bindInteractive(g, key, item.option.name, { minX: 64, maxX: LOGICAL_WIDTH - 64, minY: 48, maxY: 256 }, null, 45);
            depthItems.push(g);
          });
          return;
        }

        const key = `addon-${item.option.id}`;
        const saved = offsets.get(key);

        if (item.visualType === "addon-doll")
        {
          const img = getLoadedImage(REAL_ROOT + "addon-doll.webp");
          if (!img) return;
          // Nestled right BETWEEN back/mid roses and front roses (`sortY = y + 18`):
          // upper/back blooms frame behind its ears while front blooms + wrap collar cover its tummy & paws,
          // so its cute head, ears & red bow peek naturally right out of the rose cluster!
          const defX = centerX - 38;
          const defY = crownCenterY - 12;
          const x = saved ? saved.x : defX;
          const y = saved ? saved.y : defY;
          const g = new window.Konva.Group({ x, y, rotation: -6 });
          g.setAttr("baseScale", 1);
          g.setAttr("sortY", y + 18);
          const dw = 96, dh = Math.round((img.naturalHeight / img.naturalWidth) * dw);
          g.add(new window.Konva.Image(
          {
            image: img, x: -dw / 2, y: -dh / 2, width: dw, height: dh,
            shadowColor: "#0F2A1D", shadowBlur: 9, shadowOpacity: 0.25, shadowOffsetY: 4
          }));
          bindInteractive(g, key, item.option.name, { minX: 88, maxX: LOGICAL_WIDTH - 88, minY: 96, maxY: 248 }, null, 18);
          depthItems.push(g);
          return;
        }

        if (item.visualType === "addon-chocolate")
        {
          const img = getLoadedImage(REAL_ROOT + "addon-chocolate.webp");
          if (!img) return;
          // Nestled INSIDE the right side of the bloom cluster on wooden florist picks (`sortY = y + 20`):
          // back blooms frame behind the gold truffles while front-rim petals & wrap collar cover the lower picks!
          const defX = centerX + 42;
          const defY = crownCenterY - 6;
          const x = saved ? saved.x : defX;
          const y = saved ? saved.y : defY;
          const g = new window.Konva.Group({ x, y, rotation: 8 });
          g.setAttr("baseScale", 1);
          g.setAttr("sortY", y + 20);
          g.add(new window.Konva.Line({ points: [0, 14, -8, 76], stroke: "#C2A176", strokeWidth: 2, opacity: 0.8 }));
          const cw = 80, ch = Math.round((img.naturalHeight / img.naturalWidth) * cw);
          g.add(new window.Konva.Image(
          {
            image: img, x: -cw / 2, y: -ch / 2, width: cw, height: ch,
            shadowColor: "#0F2A1D", shadowBlur: 8, shadowOpacity: 0.26, shadowOffsetY: 3
          }));
          bindInteractive(g, key, item.option.name, { minX: 88, maxX: LOGICAL_WIDTH - 88, minY: 96, maxY: 248 }, null, 20);
          depthItems.push(g);
          return;
        }

        // Topper or Mini Gold Tiara Crown tucked behind upper-center blooms
        const defX = centerX + (item.visualType === "addon-crown" ? 0 : 12);
        const defY = crownCenterY - (item.visualType === "addon-crown" ? 68 : 74);
        const x = saved ? saved.x : defX;
        const y = saved ? saved.y : defY;
        const g = new window.Konva.Group({ x, y });
        g.setAttr("baseScale", 1);
        g.setAttr("sortY", y - 24);
        if (item.visualType === "addon-crown") drawMiniCrown(g);
        else drawMetallicTopper(g);
        bindInteractive(g, key, item.option.name, { minX: 80, maxX: LOGICAL_WIDTH - 80, minY: 48, maxY: 220 }, null, -24);
        depthItems.push(g);
      });

      // 4d. DISTINCT GREETING CARD MODEL (integrated in flowerLayer so right-click depth ordering works freely!)
      if (cardItem || hasCardText)
      {
        const cardKey = "greeting-card";
        const saved = offsets.get(cardKey);
        const cx = saved ? saved.x : 326;
        const cy = saved ? saved.y : 44;
        const g = new window.Konva.Group(
        {
          x: cx,
          y: cy,
          rotation: 8
        });
        g.setAttr("baseScale", 1);
        g.setAttr("sortY", cy + 380);
        drawGreetingCardModel(
          g,
          cardItem ? cardItem.visualType : "card-greeting",
          draft.message || "",
          draft.sender || "",
          cardItem ? cardItem.visualColor : "#375534"
        );
        bindInteractive(g, cardKey, cardItem ? cardItem.option.name : "Kartu Ucapan", { minX: 14, maxX: LOGICAL_WIDTH - 116, minY: 14, maxY: 260 }, null, 380);
        depthItems.push(g);
      }

      // Sort all foliage, flowers, fillers, add-ons & greeting card back-to-front by effectiveSort (honoring manual layer order!)
      depthItems.sort((a, b) => effectiveSort(a) - effectiveSort(b));
      depthItems.forEach((node) => flowerLayer.add(node));

      // 5. DISTINCT FRONT COLLAR MODEL (overlaps lower stems, front blooms & add-on bases!)
      if (wrapItem || flowerItems.length > 0 || lavenderItems.length > 0 || foliageItems.length > 0)
      {
        const wType = wrapItem ? wrapItem.visualType : "wrap-korean";
        const wColor = wrapItem ? wrapItem.visualColor : "#7E9C86";
        drawFrontCollarModel(wrapperFrontLayer, wType, wColor, centerX, collarTopY, wrapScale);
      }

      // 6. DISTINCT RIBBON MODEL
      if (ribbonItem || wrapItem || flowerItems.length > 0)
      {
        const rType = ribbonItem ? ribbonItem.visualType : "ribbon-satin";
        const rColor = ribbonItem ? ribbonItem.visualColor : "#E7DCC6";
        drawRibbonModel(wrapperFrontLayer, rType, rColor, centerX, tieY);
      }

      stage.batchDraw();
    }

    function getOffsets()
    {
      const result = {};
      offsets.forEach((value, key) =>
      {
        if (value && Number.isFinite(value.x) && Number.isFinite(value.y))
        {
          result[key] = { x: Math.round(value.x), y: Math.round(value.y) };
        }
      });
      return result;
    }

    function getLayers()
    {
      const result = {};
      layerOrder.forEach((value, key) =>
      {
        if (Number.isFinite(value))
        {
          result[key] = Math.round(value);
        }
      });
      return result;
    }

    function getLayout()
    {
      return { offsets: getOffsets(), layers: getLayers() };
    }

    function setOffsets(savedOffsets, redraw = false)
    {
      offsets.clear();
      if (savedOffsets && typeof savedOffsets === "object")
      {
        for (const [key, value] of Object.entries(savedOffsets))
        {
          if (typeof key === "string" && key.length <= 120 && value && Number.isFinite(value.x) && Number.isFinite(value.y))
          {
            offsets.set(key, {
              x: clamp(value.x, 10, LOGICAL_WIDTH - 10),
              y: clamp(value.y, 10, LOGICAL_HEIGHT - 10)
            });
          }
        }
      }
      if (redraw && lastState)
      {
        update(lastState);
      }
    }

    function setLayout(savedLayout, redraw = false)
    {
      setOffsets(savedLayout?.offsets || {}, false);
      layerOrder.clear();
      if (savedLayout?.layers && typeof savedLayout.layers === "object")
      {
        for (const [key, value] of Object.entries(savedLayout.layers))
        {
          if (typeof key === "string" && key.length <= 120 && Number.isFinite(value))
          {
            layerOrder.set(key, clamp(Math.round(value), -500, 5000));
          }
        }
      }
      if (redraw && lastState)
      {
        update(lastState);
      }
    }

    function resetArrangement()
    {
      offsets.clear();
      layerOrder.clear();
      hideContextMenu();
      notifyLayout();
      if (lastState) update(lastState);
    }

    function toDataURL(options = null)
    {
      hideTooltip();
      hideContextMenu();
      return stage.toDataURL(options && typeof options === "object" ? options : { pixelRatio: 2 });
    }

    function destroy()
    {
      destroyed = true;
      hideContextMenu();
      document.removeEventListener("pointerdown", onGlobalPointerDown, true);
      document.removeEventListener("keydown", onGlobalKeyDown);
      resizeObserver?.disconnect();
      stage.destroy();
      host.remove();
      contextMenu.remove();
    }

    return {
      update,
      resetArrangement,
      getOffsets,
      setOffsets,
      getLayout,
      setLayout,
      toDataURL,
      resize: fitStage,
      destroy,
      hasCustomOffsets: () => offsets.size > 0 || layerOrder.size > 0
    };
  }

  return { create, VISUAL_CATALOG, inferVisualType, inferColor, getOptionThumbnailHtml, hydrateOptionThumbnails };
})();
