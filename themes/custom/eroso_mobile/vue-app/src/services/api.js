import axios from 'axios'

const isLocal = typeof window !== 'undefined' &&
  (window.location.hostname === 'localhost' ||
    window.location.hostname.endsWith('.local') ||
    window.location.hostname.includes('127.0.0.1'));

// Same origin as the page so the MAMP port (e.g. :8888) is kept.
const BASE_URL_LOCAL = typeof window !== 'undefined' ? window.location.origin : 'http://eroso.local:8888';
const BASE_URL_ONLINE = 'https://eroso-madagascar.com';
const BASE_URL_TEST = 'https://eroso-test.platforme.site';

const API_BASE_URL = isLocal ? BASE_URL_LOCAL : (window.location.hostname === 'eroso-test.platforme.site' ? BASE_URL_TEST : BASE_URL_ONLINE);

const api = axios.create({
  baseURL: API_BASE_URL,
  // Allow HTTP-only cookie auth (auth_token) for mz_crud/api_solutions.
  withCredentials: true,
  headers: {
    Accept: 'application/json',
  },
})

api.interceptors.request.use((config) => {
  const app = typeof localStorage !== 'undefined' ? localStorage.getItem('eroso_app') : null;
  if (app) {
    config.headers = config.headers || {};
    config.headers['X-Eroso-App'] = app;
  }

  // Attach bearer token header on every request when a token exists in storage.
  const token = typeof localStorage !== 'undefined' ? localStorage.getItem('token') : null;
  if (token) {
    config.headers = config.headers || {};
    if (!config.headers['Authorization']) {
      config.headers['Authorization'] = `Bearer ${token}`;
    }
    if (!config.headers['X-Auth-Token']) {
      config.headers['X-Auth-Token'] = token;
    }
  }

  return config;
})

// Global 401 handler: token expired/invalid → clear session and redirect to /login.
api.interceptors.response.use(
  (response) => response,
  (error) => {
    const status = error?.response?.status;
    const data   = error?.response?.data;

    const isTokenError =
      status === 401 &&
      typeof data === 'object' &&
      data !== null &&
      (
        String(data.message || '').toLowerCase().includes('token') ||
        String(data.message || '').toLowerCase().includes('session') ||
        String(data.error   || '').toLowerCase().includes('token')
      );

    if (isTokenError && typeof localStorage !== 'undefined') {
      localStorage.removeItem('token');
      localStorage.removeItem('username');
      localStorage.removeItem('uid');
      localStorage.removeItem('roles');
      localStorage.setItem('login_redirect_message', 'Votre session a expiré. Veuillez vous reconnecter.');
      if (typeof window !== 'undefined') {
        window.location.href = '/login';
      }
    }

    return Promise.reject(error);
  }
)

// /api/v2/[entity]/[content_type]


export function getListUser(parameters = null) {
  let path = '/api/v2/users';
  if (parameters) {
    path = path + (path.includes('?') ? '&' : '?') + parameters;
  }
  return api.get(path);
}



export function getLists(entity, content_type, parameters = null) {
  let path = 'api_solutions/api/v2/' + entity + '/' + content_type;
  if (parameters) {
    path = path + (path.includes('?') ? '&' : '?') + parameters;
  }
  return api.get(path);
}

export function getDetail(entity, content_type, id, parameters = null) {
  let path = 'api_solutions/api/v2/' + entity + '/' + content_type + '/' + id;
  if (parameters) {
    path = path + (path.includes('?') ? '&' : '?') + parameters;
  }
  return api.get(path);
}

export function saveItem(data) {
  const payload = {
    ...data,
    author: data.author || localStorage.getItem('username') || '',
    token: data.token || localStorage.getItem('token') || ''
  };
  return api.post('/api_solutions/save', payload);
}

export function login(credentials) {
  return api.post('/api_solutions/user/login', credentials);
}

export function logout() {
  // Prefer api_solutions endpoint; some environments expose /crud/logout instead.
  return api.post('/api_solutions/user/logout');
}

export function logoutCrud() {
  return api.post('/crud/logout');
}

export function loginCrud(credentials) {
  return api.post('/crud/login', credentials);
}

// mz_eroso_v2 - cancel an order_local + rollback stock
export function cancelOrderLocal(payload) {
  // payload example: { nid: 123, token?: '...' }
  return api.post('/api/v2/order-local/cancel', payload);
}

/** Suppression définitive d'une commande (admin). space: boutique | commande */
export function deleteOrder({ space, nid, restore_stock }) {
  return api.post('/api/v2/order/delete', { space, nid, restore_stock });
}

// mz_eroso_v2 - update field_status_local (admin only)
export function updateOrderLocalStatus(payload) {
  // payload example: { nid: 123, status: 'payer', token: '...' }
  return api.post('/api/v2/order-local/update-status', payload);
}

// mz_eroso_v2 - update a cart line's unit price on an order_local (admin only).
// Also recomputes and persists the parent order's field_total.
export function updateOrderLocalCartPrice(payload) {
  // payload example: { order_nid: 123, cart_nid: 456, prix_unitaire: 7500, token: '...' }
  return api.post('/api/v2/order-local/update-cart-price', payload);
}

// mz_eroso_v2 - update order_local field_total (admin only).
// If the order has a single cart line, that line's unit price/total are synced.
export function updateOrderLocalTotal(payload) {
  // payload example: { order_nid: 123, field_total: 35000, token: '...' }
  return api.post('/api/v2/order-local/update-total', payload);
}

// Update a cart line's purchase price without changing the order total.
export function updateOrderLocalCartPurchasePrice(payload) {
  return api.post('/api/v2/order-local/update-cart-purchase-price', payload);
}

// mz_eroso_v2 - update a cart line quantity on an order_local (admin only).
export function updateOrderLocalCartQuantity(payload) {
  return api.post('/api/v2/order-local/update-cart-quantity', payload);
}

// mz_eroso_v2 - supprime une ligne panier order_local + remise en stock (admin only).
export function deleteOrderLocalCartLine(payload) {
  // payload example: { order_nid: 123, cart_nid: 456, token: '...' }
  return api.post('/api/v2/order-local/delete-cart-line', payload);
}

export function uploadFile(file) {
  const formData = new FormData();
  formData.append('file', file);
  return api.post('/api_solutions/action/uploader', formData, {
    headers: {
      'Content-Type': 'multipart/form-data'
    }
  });
}

export function getCategories() {
  return api.get('/api_solutions/api/v2/taxonomy_term/category');
}

// Catalogue public — sans authentification.
export function getPublicProducts(parameters = null) {
  let path = 'api_solutions/api/v2/mz_eroso/public_products/list';
  if (parameters) {
    path = path + (path.includes('?') ? '&' : '?') + parameters;
  }
  return api.get(path);
}

export function getPublicProduct(nid) {
  return api.get(`api_solutions/api/v2/mz_eroso/public_products/view/${nid}`);
}

export function getPublicCategories() {
  return api.get('api_solutions/api/v2/mz_eroso/public_products/categories');
}

function buildPublicImageSearchPath(options = {}) {
  let path = 'api_solutions/api/v2/mz_eroso/public_products/search-by-image';
  const params = new URLSearchParams();
  if (options.category) {
    params.set('category', String(options.category));
  }
  if (options.limit) {
    params.set('limit', String(options.limit));
  }
  const qs = params.toString();
  return qs ? `${path}?${qs}` : path;
}

/** Recherche par image — catalogue public /home (sans auth). */
export async function searchPublicProductsByImage(file, options = {}) {
  let uploadFile = file;
  let previewUrl = null;

  if (!options.skipPrepare) {
    const { prepareImageForSearch } = await import('../utils/imageSearchPrepare');
    const prepared = await prepareImageForSearch(file, options.prepare);
    uploadFile = prepared.file;
    previewUrl = prepared.previewUrl;
  }

  const formData = new FormData();
  formData.append('image', uploadFile);
  const response = await api.post(buildPublicImageSearchPath(options), formData, {
    signal: options.signal,
  });
  if (previewUrl?.startsWith('blob:')) {
    response._imagePreviewUrl = previewUrl;
  }
  return response;
}

// Stock Statistics API from mz_eroso_v2 module
export function getStockStats(period = 'today') {
  return api.get(`/api/v2/stock/stats?period=${period}`);
}

export function getStockEntries(period = 'today', limit = 50, offset = 0) {
  return api.get(`/api/v2/stock/entries?period=${period}&limit=${limit}&offset=${offset}`);
}

export function getStockExits(period = 'today', limit = 50, offset = 0) {
  return api.get(`/api/v2/stock/exits?period=${period}&limit=${limit}&offset=${offset}`);
}

/**
 * Liste order_local — mz_eroso_v2 OrderLocalApiController::list.
 * Query: offset, pager, sort[val|op], filters[field_status_local][val], search (≥2 chars — produit nom/description, notes),
 * date_from / date_to (Y-m-d, created entre ces jours inclus, timezone site).
 */
export function getOrderLocalList(parameters = null) {
  let path = 'api_solutions/api/v2/mz_eroso/order_local/list';
  if (parameters) {
    path = path + (path.includes('?') ? '&' : '?') + parameters;
  }
  return api.get(path);
}

export function getOrderCommandeStats(parameters = null) {
  let path = 'api_solutions/api/v2/mz_eroso/order_commande/stats';
  if (parameters) {
    path += `?${parameters}`;
  }
  return api.get(path);
}

/** Récapitulatif financier boutique + sur commande. params: { period, date_from, date_to } */
export function getFinanceSummary(params = {}) {
  return api.get('api_solutions/api/v2/mz_eroso/finance/summary', { params });
}

/** Commandes boutique + sur commande, plus récentes d'abord. params: { space, client, page, limit } */
export function getFinanceOrders(params = {}) {
  return api.get('api_solutions/api/v2/mz_eroso/finance/orders', { params });
}

/** Journal de caisse (avances). params: { date_from, date_to, space, q, page, limit } */
export function getCaisseEntries(params = {}) {
  return api.get('api_solutions/api/v2/mz_eroso/caisse/list', { params });
}

/** Résumé d'une commande pour la caisse. space: boutique | commande */
export function getCaisseOrder(space, nid) {
  return api.get('api_solutions/api/v2/mz_eroso/caisse/order', { params: { space, nid } });
}

/** Fixe l'avance totale d'une commande ; la différence est enregistrée en caisse. */
export function setOrderAvance({ space, nid, avance, note = '' }) {
  return api.post('api_solutions/api/v2/mz_eroso/caisse/avance', { space, nid, avance, note });
}

/** Statut d'une ligne de caisse : en_confirmation | payement_recue | cancel (cancel retire le montant de l'avance). */
export function setCaisseStatus(nid, status) {
  return api.post('api_solutions/api/v2/mz_eroso/caisse/status', { nid, status });
}

/** Mise à jour groupée notes / date de paiement. payload: { items, notes, notes_mode, date_paiement, clear_date_paiement } */
export function bulkUpdateFinanceOrders(payload) {
  return api.post('api_solutions/api/v2/mz_eroso/finance/orders/bulk_update', payload);
}

/** Contrôles d'anomalies : commandes, stock, catalogue. */
export function getFinanceAnomalies() {
  return api.get('api_solutions/api/v2/mz_eroso/finance/anomalies');
}

/** Ventes par catégorie. params: { space, date_from, date_to } */
export function getFinanceCategories(params = {}) {
  return api.get('api_solutions/api/v2/mz_eroso/finance/categories', { params });
}

/** Eroso Livraison : commandes à livrer. params: { space, etape, search, page, limit } */
export function getLivraisonOrders(params = {}) {
  return api.get('api_solutions/api/v2/mz_eroso/livraison/orders', { params });
}

/** Crée une fiche livraison. payload: { items, livreur_nom, livreur_telephone, nombre_colis, notes } */
export function createLivraison(payload) {
  return api.post('api_solutions/api/v2/mz_eroso/livraison/create', payload);
}

/** Historique des fiches livraison. params: { page, limit, livreur } */
export function getLivraisonList(params = {}) {
  return api.get('api_solutions/api/v2/mz_eroso/livraison/list', { params });
}

/** Une fiche livraison avec ses commandes. */
export function getLivraisonDetail(nid) {
  return api.get('api_solutions/api/v2/mz_eroso/livraison/detail', { params: { nid } });
}

/** Modifie une fiche livraison. payload: { nid, livreur_id?, nombre_colis?, notes? } */
export function updateLivraison(payload) {
  return api.post('api_solutions/api/v2/mz_eroso/livraison/update', payload);
}

/** Retire une commande d'une livraison. payload: { nid, order_nid, revert_status } */
export function removeLivraisonOrder(payload) {
  return api.post('api_solutions/api/v2/mz_eroso/livraison/remove_order', payload);
}

/** Passe une commande à un autre livreur. payload: { nid, order_nid, livreur_id } */
export function moveLivraisonOrder(payload) {
  return api.post('api_solutions/api/v2/mz_eroso/livraison/move_order', payload);
}

/** Ajoute des commandes à une livraison. payload: { nid, items: [{ space, nid }] } */
export function addLivraisonOrders(payload) {
  return api.post('api_solutions/api/v2/mz_eroso/livraison/add_orders', payload);
}

/** Frais de livraison d'une commande. payload: { order_nid, frais } */
export function setLivraisonFrais(payload) {
  return api.post('api_solutions/api/v2/mz_eroso/livraison/set_frais', payload);
}

/** Étiquette colis d'une commande (infos client, articles, frais, livreur). */
export function getEtiquette(orderNid) {
  return api.get('api_solutions/api/v2/mz_eroso/livraison/etiquette', { params: { order_nid: orderNid } });
}

/** Enregistre l'étiquette. payload: { order_nid, nom, contact, adresse, frais } */
export function saveEtiquette(payload) {
  return api.post('api_solutions/api/v2/mz_eroso/livraison/set_etiquette', payload);
}

/** Livreurs + chiffres. params: { actifs } */
export function getLivreurs(params = {}) {
  return api.get('api_solutions/api/v2/mz_eroso/livreurs', { params });
}

/** Un livreur + ses commandes en cours. */
export function getLivreurDetail(nid) {
  return api.get('api_solutions/api/v2/mz_eroso/livreurs/detail', { params: { nid } });
}

/** Crée / modifie un livreur. payload: { nid?, nom, telephone, notes, actif } */
export function saveLivreur(payload) {
  return api.post('api_solutions/api/v2/mz_eroso/livreurs/save', payload);
}

export function getOrderLocalStats(parameters = null) {
  let path = 'api_solutions/api/v2/mz_eroso/order_local/stats';
  if (parameters) {
    path += `?${parameters}`;
  }
  return api.get(path);
}

export function saveOrderLocal(data) {
  const payload = {
    ...data,
    token: data.token || localStorage.getItem('token') || '',
    author: data.author || localStorage.getItem('username') || '',
  };
  return api.post('/api/v2/order-local/save', payload);
}

/** product_commande + cart_commande + order_commande (mz_eroso_v2). */
// Commandes semblables (48 h, boutique + sur commande) avant d'enregistrer.
// Ne bloque jamais une vente : en cas d'erreur, renvoie [].
export async function findSimilarOrders(data) {
  try {
    const res = await api.post('/api/v2/order/check-similar', {
      ...data,
      token: data.token || localStorage.getItem('token') || '',
    });
    return res.data?.status && Array.isArray(res.data.matches) ? res.data.matches : [];
  } catch (e) {
    return [];
  }
}

export function saveOrderCommande(data) {
  const payload = {
    ...data,
    token: data.token || localStorage.getItem('token') || '',
    author: data.author || localStorage.getItem('username') || '',
  };
  return api.post('/api/v2/order-commande/save', payload);
}

/** Transfère des lignes cart_commande → product boutique + entrée stock.
 *  payload: { order_nid, lines: [{ cart_nid, quantity }] } ou cart_nids (legacy).
 */
export function transferOrderCommandeToBoutique(data) {
  const payload = {
    ...data,
    token: data.token || localStorage.getItem('token') || '',
  };
  return api.post('/api/v2/order-commande/transfer-to-boutique', payload);
}

/** Met à jour le prix unitaire d'une ligne cart_commande (admin only). */
export function updateOrderCommandeCartPrice(payload) {
  // payload: { order_nid, cart_nid, prix_unitaire, token? }
  return api.post('/api/v2/order-commande/update-cart-price', {
    ...payload,
    token: payload.token || localStorage.getItem('token') || '',
  });
}

export function updateOrderCommandeCartQuantity(payload) {
  // payload: { order_nid, cart_nid, quantite, token? }
  return api.post('/api/v2/order-commande/update-cart-quantity', {
    ...payload,
    token: payload.token || localStorage.getItem('token') || '',
  });
}

export function deleteOrderCommandeCartLine(payload) {
  // payload: { order_nid, cart_nid, token? }
  return api.post('/api/v2/order-commande/delete-cart-line', {
    ...payload,
    token: payload.token || localStorage.getItem('token') || '',
  });
}

export function splitOrderCommandeCartLines(orderNid, cartNids) {
  return api.post('/api/v2/order-commande/split-cart-lines', {
    order_nid: orderNid,
    cart_nids: cartNids,
    token: localStorage.getItem('token') || '',
  });
}

export function addOrderCommandeCartLine(payload) {
  // payload: { order_nid, product_nid, quantite, prix_unitaire?, attributes?, token? }
  return api.post('/api/v2/order-commande/add-cart-line', {
    ...payload,
    token: payload.token || localStorage.getItem('token') || '',
  });
}

/**
 * Liste order_commande — mz_eroso_v2 OrderCommandeApiController::list.
 * Query: offset, pager, sort[val|op], filters[field_status_commande][val], search (≥2 chars),
 * date_from / date_to (Y-m-d, created entre ces jours inclus, timezone site).
 */
export function getOrderCommandeList(parameters = null) {
  let path = 'api_solutions/api/v2/mz_eroso/order_commande/list';
  if (parameters) {
    path = path + (path.includes('?') ? '&' : '?') + parameters;
  }
  return api.get(path);
}

/** Recherche produits par image (IA — mz_api_integration). */
export async function searchProductsByImage(file, bundle = 'product', options = {}) {
  let uploadFile = file;
  let previewUrl = null;

  if (!options.skipPrepare) {
    const { prepareImageForSearch } = await import('../utils/imageSearchPrepare');
    const prepared = await prepareImageForSearch(file, options.prepare);
    uploadFile = prepared.file;
    previewUrl = prepared.previewUrl;
  }

  const formData = new FormData();
  formData.append('image', uploadFile);
  formData.append('bundle', bundle);
  const token = localStorage.getItem('token') || '';
  if (token) {
    formData.append('token', token);
  }
  const path = token
    ? `/api_solutions/api/v2/product/search-by-image?token=${encodeURIComponent(token)}`
    : '/api_solutions/api/v2/product/search-by-image';
  const response = await api.post(path, formData, { signal: options.signal });
  if (previewUrl?.startsWith('blob:')) {
    response._imagePreviewUrl = previewUrl;
  }
  return response;
}

/** Calcule le vecteur Jina CLIP d'un produit (après insert / mise à jour image). */
export function indexProductImageEmbedding(nid, force = false) {
  const token = localStorage.getItem('token') || '';
  const path = token
    ? `/api_solutions/api/v2/product/${nid}/index-image-embedding?token=${encodeURIComponent(token)}`
    : `/api_solutions/api/v2/product/${nid}/index-image-embedding`;
  return api.post(path, { force: force ? 1 : 0, token });
}

/** Génère field_search_image depuis une photo produit (Claude Vision). */
export function analyzeProductImageForSearch(file) {
  const formData = new FormData();
  formData.append('image', file);
  const token = localStorage.getItem('token') || '';
  if (token) {
    formData.append('token', token);
  }
  const path = token
    ? `/api_solutions/api/v2/product/analyze-image-for-search?token=${encodeURIComponent(token)}`
    : '/api_solutions/api/v2/product/analyze-image-for-search';
  return api.post(path, formData);
}

/** Génère et enregistre field_search_image pour un produit (nid). Fichier optionnel. */
export function generateProductSearchImage(nid, file = null) {
  const token = localStorage.getItem('token') || '';
  const basePath = `/api_solutions/api/v2/product/${nid}/generate-search-image`;

  if (file) {
    const formData = new FormData();
    formData.append('image', file);
    if (token) {
      formData.append('token', token);
    }
    const path = token
      ? `${basePath}?token=${encodeURIComponent(token)}`
      : basePath;
    return api.post(path, formData);
  }

  // Sans fichier : JSON (comme saveItem) — plus fiable en prod que multipart vide.
  const path = token
    ? `${basePath}?token=${encodeURIComponent(token)}`
    : basePath;
  return api.post(path, { token });
}

const AI_SETTINGS_PATH = 'api_solutions/api/v2/mz_eroso/ai_settings/list';

/** Réglages IA — fournisseur actif (admin). */
export function getAiSettings() {
  const token = typeof localStorage !== 'undefined' ? localStorage.getItem('token') : '';
  const path = token
    ? `${AI_SETTINGS_PATH}?token=${encodeURIComponent(token)}`
    : AI_SETTINGS_PATH;
  return api.get(path);
}

/** Enregistre le fournisseur IA actif : gemini | claude | chatgpt | groq. */
export function saveAiSettings(aiProvider) {
  return api.post(AI_SETTINGS_PATH, {
    ai_provider: aiProvider,
    token: localStorage.getItem('token') || '',
  });
}

/** Extrait le message d'erreur d'une réponse API (axios ou JSON status:false). */
export function getApiErrorMessage(error, fallback = 'Une erreur est survenue.') {
  if (!error) return fallback;
  const data = error?.response?.data;
  if (data && typeof data === 'object' && data.message) {
    return String(data.message);
  }
  if (typeof data === 'string' && data.trim() !== '') {
    try {
      const parsed = JSON.parse(data);
      if (parsed?.message) return String(parsed.message);
    } catch {
      // Not JSON — use raw string if short enough.
      if (data.length < 500) return data;
    }
  }
  if (error.message) {
    return String(error.message);
  }
  return fallback;
}
/* ---------- Page publique « Trouver mon produit » (/trouver) ---------- */
const PUBLIC_FIND = 'api_solutions/api/v2/mz_eroso/public_find';

/** Recherche IA (photo et/ou texte). Renvoie 5 produits max avec prix. */
export function publicFindSearch({ file = null, text = '', quantity = 1, mode = 'avion', signal } = {}) {
  const formData = new FormData();
  if (file) formData.append('image', file);
  formData.append('text', text || '');
  formData.append('quantity', String(quantity));
  formData.append('mode', mode);
  return api.post(`${PUBLIC_FIND}/search`, formData, { signal });
}

/** Prix d'un produit pour une quantité / un mode (avion | bateau). */
export function publicFindPrice(nid, quantity = 1, mode = 'avion') {
  return api.get(`${PUBLIC_FIND}/price`, { params: { nid, quantity, mode } });
}

/** Bouton Acheter. payload: { nid, quantity, mode, nom, telephone, adresse, notes, website } */
export function publicFindOrder(payload) {
  return api.post(`${PUBLIC_FIND}/order`, payload);
}

/** Réglages prix public (admin). */
export function getPublicPricingSettings() {
  return api.get(`${PUBLIC_FIND}/settings`);
}

export function savePublicPricingSettings(payload) {
  return api.post(`${PUBLIC_FIND}/settings`, payload);
}

/** L'IA estime poids / volume par catégorie. tids: number[] (max 10). */
export function estimateCategoryTransport(tids) {
  return api.post(`${PUBLIC_FIND}/estimate`, { tids });
}

/** Demandes web à traiter. */
export function getDemandesWeb() {
  return api.get(`${PUBLIC_FIND}/demandes`);
}

/** action: confirm | cancel */
export function demandeWebAction(space, nid, action) {
  return api.post(`${PUBLIC_FIND}/demandes/action`, { space, nid, action });
}
