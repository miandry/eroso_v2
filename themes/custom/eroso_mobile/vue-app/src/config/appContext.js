/** Selected commercial space — drives UI labels and optional API header. */
export const EROSO_APP_STORAGE_KEY = 'eroso_app';

/** All existing stock / caisse / produits screens belong to this space. */
export const SPACE_BOUTIQUE = 'boutique';
/** Order-driven flows (en construction). */
export const SPACE_SUR_COMMANDE = 'sur_commande';
/** Récapitulatif financier boutique + sur commande (administrateurs). */
export const SPACE_DASHBOARD = 'dashboard';
/** Suivi des livraisons : ventes boutique (order_local) + commandes (order_commande). */
export const SPACE_LIVRAISON = 'livraison';

export const EROSO_APPS = {
  boutique: {
    id: 'boutique',
    title: 'Eroso boutique',
    description: 'Vente en magasin, stock et caisse locale.',
    icon: 'ri-store-2-line',
    accent: 'from-emerald-600 to-teal-700',
  },
  sur_commande: {
    id: 'sur_commande',
    title: 'Eroso sur commande',
    description: 'Commandes, préparation et suivi des commandes.',
    icon: 'ri-shopping-bag-3-line',
    accent: 'from-indigo-600 to-violet-800',
  },
  dashboard: {
    id: 'dashboard',
    title: 'Tableau de bord financier',
    description: 'Récapitulatif boutique et sur commande : CA, encaissé, coût et marge par semaine, mois ou année.',
    icon: 'ri-line-chart-line',
    accent: 'from-amber-500 to-orange-700',
    adminOnly: true,
  },
  livraison: {
    id: 'livraison',
    title: 'Eroso Livraison',
    description: 'Livraison des ventes boutique et des commandes : à envoyer, chez le livreur, livré.',
    icon: 'ri-truck-line',
    accent: 'from-sky-500 to-cyan-700',
  },
};

export function isAdminUser() {
  if (typeof window === 'undefined') return false;
  try {
    const roles = JSON.parse(localStorage.getItem('roles') || '[]');
    return Array.isArray(roles) && roles.includes('administrator');
  } catch {
    return false;
  }
}

/** Espaces visibles pour l'utilisateur courant. */
export function getAvailableApps() {
  const admin = isAdminUser();
  return Object.values(EROSO_APPS).filter((app) => !app.adminOnly || admin);
}

export function getSelectedAppId() {
  if (typeof window === 'undefined') return null;
  return localStorage.getItem(EROSO_APP_STORAGE_KEY);
}

export function setSelectedAppId(id) {
  if (typeof window === 'undefined') return;
  if (id && EROSO_APPS[id]) {
    localStorage.setItem(EROSO_APP_STORAGE_KEY, id);
  }
}

export function clearSelectedApp() {
  if (typeof window === 'undefined') return;
  localStorage.removeItem(EROSO_APP_STORAGE_KEY);
}

export function getSelectedAppMeta() {
  const id = getSelectedAppId();
  return id ? EROSO_APPS[id] : null;
}

/** Default route after login / front-desk for the selected space. */
export function getHomePathForApp(appId) {
  if (appId === SPACE_SUR_COMMANDE) {
    return '/sur-commande/products';
  }
  if (appId === SPACE_DASHBOARD) {
    return '/dashboard';
  }
  if (appId === SPACE_LIVRAISON) {
    return '/livraison/commandes';
  }
  return '/products';
}

/** Tableau de bord (statistiques) par espace. */
export function getDashboardPathForApp(appId) {
  if (appId === SPACE_SUR_COMMANDE) {
    return '/sur-commande';
  }
  if (appId === SPACE_DASHBOARD) {
    return '/dashboard';
  }
  if (appId === SPACE_LIVRAISON) {
    return '/livraison';
  }
  return '/statistics';
}

export function isBoutiqueApp(appId) {
  return appId === SPACE_BOUTIQUE;
}
