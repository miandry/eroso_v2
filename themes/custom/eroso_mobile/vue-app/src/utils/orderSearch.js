// Recherche de commandes (pages livraison / livreur) : client, produits,
// montant, téléphone, notes.
// - sans casse ni accents ; plusieurs mots = tous requis ;
// - un terme en chiffres (« 12 000 », « 12.000 », « 12000 ») = montant EXACT
//   (total, avance, frais, ligne, montant écrit dans les notes) ou n° exact ;
// - un téléphone peut être partiel (« 034 45 » trouve 0344527745).

export const foldText = (v) => String(v ?? '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
const digitsOnly = (v) => String(v ?? '').replace(/\D+/g, '');
// Nombres d'un texte, groupes de milliers recollés : « 3 000 Ar » → 3000.
const numbersIn = (v) => (String(v ?? '').replace(/(\d)[\s.,](?=\d{3}\b)/g, '$1').match(/\d+/g) || []);

function haystack(o) {
  const text = [
    o.title, o.client_name, o.colis_nom, o.notes, o.client_adresse, o.colis_adresse,
    ...(o.lines || []).map((l) => l.title),
  ].map(foldText).join(' \n ');
  const amounts = new Set([
    o.nid, o.total, o.avance, o.frais_livraison, ...(o.lines || []).map((l) => l.total),
  ].filter((v) => Number(v) > 0).map((v) => String(Math.round(Number(v)))));
  numbersIn(o.notes).forEach((n) => amounts.add(String(Number(n))));
  const phones = [o.client_contact, o.colis_contact, ...numbersIn(o.notes).filter((n) => n.length >= 8)]
    .map(digitsOnly).filter((d) => d.length >= 6);
  return { text, amounts, phones };
}

/** Termes de recherche (« 12 000 » / « 034 45 » recollés en un seul terme). */
export function searchTerms(query) {
  return String(query ?? '').trim().replace(/(\d)[\s.,]+(?=\d)/g, '$1').split(/\s+/).filter(Boolean);
}

function termMatches(h, t) {
  if (/^\+?\d+$/.test(t)) {
    const d = digitsOnly(t);
    return h.amounts.has(String(Number(d))) || (d.length >= 3 && h.phones.some((p) => p.includes(d)));
  }
  return h.text.includes(foldText(t));
}

/** La commande correspond-elle à tous les termes ? */
export function orderMatches(order, terms) {
  if (!terms.length) return true;
  const h = haystack(order);
  return terms.every((t) => termMatches(h, t));
}

/** Filtre une liste de commandes selon la recherche saisie. */
export function filterOrders(orders, query) {
  const terms = searchTerms(query);
  return terms.length ? (orders || []).filter((o) => orderMatches(o, terms)) : (orders || []);
}
