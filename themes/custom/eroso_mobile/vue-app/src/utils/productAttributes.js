/**
 * Attributs produit (couleurs, modèles, pointures, tailles…).
 * Stockés en JSON dans field_attributs (texte long) :
 *   [{ "name": "Taille", "values": ["S", "M"],
 *      "details": { "M": { "price": 15000, "stock": 3 } } }, …]
 * `details` est optionnel : prix et quantité propres à une valeur.
 */

export const ATTRIBUTE_PRESETS = ['Couleur', 'Modèle', 'Pointure', 'Taille', 'Matière', 'Capacité'];

const toNumberOrNull = (v) => {
  if (v === null || v === undefined || v === '') return null;
  const n = Number(v);
  return Number.isFinite(n) && n >= 0 ? n : null;
};

/** Nettoie les détails (prix / quantité) d'une valeur ; null si vides. */
export function cleanValueDetail(d) {
  const price = toNumberOrNull(d?.price);
  const stock = toNumberOrNull(d?.stock);
  const out = {};
  if (price !== null) out.price = price;
  if (stock !== null) out.stock = Math.floor(stock);
  return Object.keys(out).length ? out : null;
}

/** Lit field_attributs quel que soit le format renvoyé par l'API. */
export function parseProductAttributes(raw) {
  let value = raw;
  if (Array.isArray(value) && value.length && typeof value[0] === 'object' && 'value' in value[0]) {
    value = value[0].value;
  } else if (value && typeof value === 'object' && !Array.isArray(value) && 'value' in value) {
    value = value.value;
  }
  if (typeof value === 'string') {
    const trimmed = value.trim();
    if (!trimmed) return [];
    try {
      value = JSON.parse(trimmed);
    } catch (e) {
      return [];
    }
  }
  if (!Array.isArray(value)) return [];
  return value
    .map((a) => {
      const values = (Array.isArray(a?.values) ? a.values : [])
        .map((v) => String(v ?? '').trim())
        .filter(Boolean);
      const details = {};
      const rawDetails = a?.details && typeof a.details === 'object' ? a.details : {};
      values.forEach((v) => {
        const d = cleanValueDetail(rawDetails[v]);
        if (d) details[v] = d;
      });
      return { name: String(a?.name ?? '').trim(), values, details };
    })
    .filter((a) => a.name || a.values.length);
}

/** Nettoie la liste (noms vides, doublons) avant l'envoi. */
export function cleanProductAttributes(list) {
  const out = [];
  (Array.isArray(list) ? list : []).forEach((a) => {
    const name = String(a?.name ?? '').trim();
    const seen = new Set();
    const values = [];
    const details = {};
    const rawDetails = a?.details && typeof a.details === 'object' ? a.details : {};
    (Array.isArray(a?.values) ? a.values : []).forEach((v) => {
      const s = String(v ?? '').trim();
      const k = s.toLowerCase();
      if (s && !seen.has(k)) {
        seen.add(k);
        values.push(s);
        const d = cleanValueDetail(rawDetails[s]);
        if (d) details[s] = d;
      }
    });
    if (name && values.length) {
      const item = { name, values };
      if (Object.keys(details).length) item.details = details;
      out.push(item);
    }
  });
  return out;
}

export function serializeProductAttributes(list) {
  const cleaned = cleanProductAttributes(list);
  return cleaned.length ? JSON.stringify(cleaned) : '';
}

/** Libellé court pour l'affichage : "15 000 Ar · 3 en stock". */
export function formatValueDetail(d) {
  if (!d) return '';
  const parts = [];
  if (d.price !== undefined) parts.push(`${Number(d.price).toLocaleString('fr-FR')} Ar`);
  if (d.stock !== undefined) parts.push(`${d.stock} en stock`);
  return parts.join(' · ');
}
