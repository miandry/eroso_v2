/**
 * Eroso Livraison — étapes de livraison par type de commande.
 *  - boutique : order_local, champ field_status_local
 *  - commande : order_commande, champ field_status_commande
 */
export const LIVRAISON_TYPES = {
  boutique: {
    id: 'boutique',
    label: 'Boutique',
    subtitle: 'Ventes boutique (articles)',
    field: 'field_status_local',
    icon: 'ri-store-2-line',
    color: 'sky',
    stages: [
      { id: 'a_envoyer', label: 'À envoyer', status: 'sortie', hint: 'Ventes sorties, pas encore remises au livreur' },
      { id: 'en_cours', label: 'Chez le livreur', status: 'envoi_livreur', hint: 'Remises au livreur, en attente de livraison' },
      { id: 'livre_np', label: 'Livré NP', status: 'livre_np', hint: 'Livrées, paiement non reçu' },
    ],
  },
  commande: {
    id: 'commande',
    label: 'Sur commande',
    subtitle: 'Commandes order_commande',
    field: 'field_status_commande',
    icon: 'ri-shopping-bag-3-line',
    color: 'orange',
    stages: [
      { id: 'a_envoyer', label: 'À envoyer', status: 'recue_a_mada', hint: 'Reçues à Mada, prêtes à livrer' },
      { id: 'en_cours', label: 'En livraison', status: 'en_livraison', hint: 'Chez le livreur, paiement à encaisser' },
    ],
  },
};

const PAID_STATUSES = { boutique: ['livre_p', 'payer', 'finalisee'], commande: ['payer_recue'] };

export function isOrderPaid(order) {
  return (PAID_STATUSES[order.space] || []).includes(order.status);
}

export function remainingAmount(order, deliveryFee = 0) {
  const total = Number(order.total) || 0;
  const advance = Number(order.avance) || 0;
  const parcelBalance = isOrderPaid(order) ? 0 : total - advance;
  return Math.max(0, parcelBalance + (Number(deliveryFee) || 0));
}

export function getStage(type, stageId) {
  const t = LIVRAISON_TYPES[type];
  if (!t) return null;
  return t.stages.find((s) => s.id === stageId) || t.stages[0];
}

export function getUserRoles() {
  try {
    const roles = JSON.parse(localStorage.getItem('roles') || '[]');
    return Array.isArray(roles) ? roles : [];
  } catch {
    return [];
  }
}

/** Query string fragment filtering a list API on one status (same format as the existing pages). */
export function statusFilterParams(type, status) {
  let p = `&filters[${type.field}][val]=${encodeURIComponent(status)}`;
  if (type.id === 'boutique') p += `&filters[${type.field}][op]==`;
  return p;
}

/** Téléphone malgache dans un texte libre (034 84 042 76, +261 34…). */
const PHONE_RE = /(\+?261[\s.]?|0)3\d(?:[\s.]?\d){7}/;

export function parseClientNotes(notes) {
  const text = String(notes || '');
  const m = text.match(PHONE_RE);
  const phone = m ? m[0].trim() : '';
  const lines = text
    .split(/\n+/)
    .map((l) => (m ? l.replace(m[0], '') : l).replace(/^[\s,;:\-–]+|[\s,;:\-–]+$/g, ''))
    .filter(Boolean);
  return { phone, first: lines[0] || '', rest: lines.slice(1).join(', ') };
}

/**
 * Valeurs de l'étiquette colis : celles enregistrées sur la commande,
 * sinon le client (sur commande) ou les notes (boutique).
 */
export function etiquetteValues(d) {
  const p = parseClientNotes(d.notes);
  return {
    nom: d.colis_nom || d.client_name || p.first,
    contact: d.colis_contact || d.client_contact || p.phone,
    // Les lignes « Client : X — Tél. … » générées dans les notes ne sont pas une adresse.
    adresse: d.colis_adresse || d.client_adresse
      || (d.client_name ? [p.first, p.rest] : [p.rest]).filter((t) => t && !/^client\s*:/i.test(t)).join(', '),
    frais: Number(d.frais_livraison) || 0,
  };
}

/**
 * Affichage d'une commande dans les listes livraison (le titre Drupal
 * « Vente locale - jj/mm/aaaa hh:mm » n'est pas affiché) :
 * nom du client (client sur commande, nom d'étiquette, « Client : … » des notes).
 */
export function orderClientLabel(o) {
  const fromNotes = String(o?.notes || '').match(/client\s*:\s*([^\n—–]+)/i);
  return (o?.client_name || o?.colis_nom || (fromNotes ? fromNotes[1] : '') || '').trim() || 'Client non renseigné';
}

/** Date de la commande (jj/mm/aaaa hh:mm) : champ created, sinon lue dans le titre. */
export function orderDateLabel(o) {
  if (o?.created) {
    return new Date(o.created * 1000).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }).replace(',', '');
  }
  const m = String(o?.title || '').match(/\d{2}\/\d{2}\/\d{4}(?:\s+\d{1,2}:\d{2})?/);
  return m ? m[0] : '';
}

/** Date d'un article (jj/mm/aaaa). */
export function lineDateLabel(l) {
  return l?.created ? new Date(l.created * 1000).toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '';
}

/** Date du jour au format Y-m-d (heure locale), valeur par défaut d'un <input type="date">. */
export function todayYmd() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** « 2026-12-10 » → « 10/12/2026 ». */
export function ymdToFr(ymd) {
  const m = String(ymd || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
  return m ? `${m[3]}/${m[2]}/${m[1]}` : '';
}
