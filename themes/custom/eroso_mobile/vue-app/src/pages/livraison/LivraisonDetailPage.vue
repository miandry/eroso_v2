<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 left-0 right-0 lg:left-64 bg-white shadow-sm z-40 border-b border-sky-100">
      <div class="flex items-center justify-between gap-2 px-4 py-3">
        <div class="flex items-center gap-2 min-w-0">
          <button type="button" class="p-1 -ml-1 text-gray-600" title="Retour" @click="goBack">
            <i class="ri-arrow-left-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900 truncate">Livraison #{{ nid }}<span v-if="liv?.livreur_nom" class="text-gray-400"> · {{ liv.livreur_nom }}</span></h1>
        </div>
        <button type="button" class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-50" :disabled="loading" title="Actualiser" @click="load">
          <i :class="['ri-refresh-line text-lg', loading ? 'animate-spin' : '']"></i>
        </button>
      </div>
    </nav>

    <main class="pt-20 pb-24 px-4 lg:ml-64 max-w-2xl">
      <div v-if="loading && !liv" class="py-12 text-center text-gray-400"><i class="ri-loader-4-line animate-spin text-3xl"></i></div>
      <div v-if="error" class="mt-3 bg-red-50 border border-red-200 text-red-700 rounded-lg p-2 text-xs whitespace-pre-line">{{ error }}</div>
      <div v-if="notice" class="mt-3 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-lg p-2 text-xs">{{ notice }}</div>

      <div v-if="liv" class="py-4 space-y-4">
        <p class="text-[11px] text-gray-400">{{ formatDateTime(liv.created) }}<template v-if="liv.author"> · par {{ liv.author }}</template></p>

        <!-- En-tête : livreur, colis, notes -->
        <div class="space-y-3 bg-sky-50/60 border border-sky-100 rounded-xl p-3">
          <label class="block">
            <span class="text-xs font-semibold text-gray-600">Livreur</span>
            <select v-model="head.livreur_id" :disabled="!canEdit" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm bg-white">
              <option v-if="!head.livreur_id" value="">{{ liv.livreur_nom || '—' }}</option>
              <option v-for="l in livreurs" :key="l.nid" :value="String(l.nid)">{{ l.nom }}{{ l.telephone ? ` · ${l.telephone}` : '' }}</option>
            </select>
            <span class="text-[11px] text-gray-500">Changer ici passe toute la livraison à un autre livreur.</span>
          </label>
          <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)_minmax(0,1.4fr)] gap-3">
            <label class="block">
              <span class="text-xs font-semibold text-gray-600">Colis</span>
              <input v-model.number="head.nombre_colis" :disabled="!canEdit" type="number" min="0" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm" />
            </label>
            <label class="block">
              <span class="text-xs font-semibold text-gray-600">Date de livraison</span>
              <input v-model="head.date_livraison" :disabled="!canEdit" type="date" required class="mt-1 w-full border border-gray-300 rounded-lg px-2 py-2 text-base sm:text-sm" />
            </label>
            <div class="text-right">
              <span class="text-xs font-semibold text-gray-600">Total</span>
              <p class="text-xl font-black text-sky-700 mt-1">{{ formatPrice(liv.orders_total) }} Ar</p>
            </div>
          </div>
          <label class="block">
            <span class="text-xs font-semibold text-gray-600">Notes</span>
            <textarea v-model="head.notes" :disabled="!canEdit" rows="2" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm"></textarea>
          </label>
          <button
            v-if="canEdit"
            type="button"
            class="w-full px-4 py-2.5 rounded-lg bg-sky-600 text-white text-sm font-semibold hover:bg-sky-700 disabled:opacity-50"
            :disabled="busy || !headChanged"
            @click="saveHead"
          >
            <i v-if="busy === 'head'" class="ri-loader-4-line animate-spin mr-1"></i>
            Enregistrer les modifications
          </button>
        </div>

        <!-- Commandes -->
        <div>
          <router-link
            v-if="liv.orders.length"
            :to="`/livraison/livraisons/${nid}/etiquettes`"
            class="mb-3 flex items-center justify-center gap-2 w-full px-4 py-3 rounded-xl bg-fuchsia-700 text-white text-sm font-bold hover:bg-fuchsia-800"
          >
            <i class="ri-checkbox-circle-line text-lg"></i> Tout est prêt
          </router-link>
          <p class="text-xs font-bold text-gray-500 uppercase tracking-wide mb-2">
            Commandes ({{ orderSearch.trim() ? `${filteredOrders.length} / ${liv.orders.length}` : liv.orders.length }})
          </p>
          <div v-if="liv.orders.length" class="relative mb-3">
            <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
            <input
              v-model="orderSearch"
              type="search"
              placeholder="Client, produit, montant, téléphone, notes…"
              aria-label="Rechercher dans les commandes de la livraison"
              class="w-full pl-9 pr-9 py-2.5 border border-gray-200 rounded-xl text-base sm:text-sm focus:outline-none focus:ring-2 focus:ring-sky-200"
            />
            <button
              v-if="orderSearch"
              type="button"
              aria-label="Effacer la recherche"
              class="absolute right-2 top-1/2 -translate-y-1/2 w-7 h-7 rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-700"
              @click="orderSearch = ''"
            >
              <i class="ri-close-line"></i>
            </button>
          </div>
          <p v-if="!liv.orders.length" class="text-sm text-gray-400 py-4 text-center">Plus aucune commande dans cette livraison.</p>
          <p v-else-if="!filteredOrders.length" class="text-sm text-gray-400 py-4 text-center">Aucune commande ne correspond à « {{ orderSearch.trim() }} ».</p>
          <div class="space-y-2">
            <div v-for="o in filteredOrders" :key="o.space + o.nid" class="border border-gray-100 rounded-xl p-3">
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0 flex-1">
                  <span :class="['px-1.5 py-0.5 rounded text-[9px] font-bold uppercase', o.space === 'boutique' ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700']">
                    {{ o.space === 'boutique' ? 'Boutique' : 'Sur commande' }}
                  </span>
                  <p class="text-sm font-semibold text-gray-900 mt-1 break-words">#{{ o.nid }} · {{ orderClientLabel(o) }}</p>
                  <p v-if="orderDateLabel(o)" class="text-[11px] text-gray-500">{{ orderDateLabel(o) }}</p>
                  <p class="text-[11px] text-gray-500">{{ statusLabel(o) }}</p>
                  <p v-if="o.client_name" class="text-xs text-gray-700 mt-1 flex items-center gap-1">
                    <i class="ri-user-line text-gray-400"></i><span class="break-words">{{ o.client_name }}</span>
                  </p>
                  <p v-if="o.notes" class="text-xs text-gray-600 mt-1 bg-gray-50 rounded-lg px-2 py-1.5 whitespace-pre-line break-words">
                    <i class="ri-sticky-note-line text-sky-500"></i> {{ o.notes }}
                  </p>
                </div>
                <p class="text-sm font-black text-sky-700 shrink-0">{{ formatPrice(o.total) }} Ar</p>
              </div>

              <div v-if="moving !== o.nid" class="flex flex-wrap gap-2 mt-2">
                <router-link
                  :to="`/livraison/voir/${o.space}/${o.nid}`"
                  class="flex-1 min-w-[5rem] text-center px-3 py-2 rounded-lg text-xs font-bold bg-sky-50 text-sky-700 hover:bg-sky-100"
                >
                  <i class="ri-eye-line"></i> Voir
                </router-link>
                <button
                  type="button"
                  class="flex-1 min-w-[5rem] px-3 py-2 rounded-lg text-xs font-bold bg-fuchsia-50 text-fuchsia-700 hover:bg-fuchsia-100"
                  @click="labelOrder = o"
                >
                  <i class="ri-price-tag-3-line"></i> Prêt
                </button>
                <template v-if="canEdit">
                <button type="button" class="flex-1 min-w-[5rem] px-3 py-2 rounded-lg text-xs font-bold bg-indigo-50 text-indigo-700 hover:bg-indigo-100 disabled:opacity-50" :disabled="!!busy" @click="startMove(o)">
                  <i class="ri-swap-line"></i> Changer de livreur
                </button>
                <button type="button" class="flex-1 min-w-[5rem] px-3 py-2 rounded-lg text-xs font-bold bg-red-50 text-red-700 hover:bg-red-100 disabled:opacity-50" :disabled="!!busy" @click="remove(o)">
                  <i v-if="busy === 'remove-' + o.nid" class="ri-loader-4-line animate-spin"></i>
                  <i v-else class="ri-delete-bin-line"></i> Retirer
                </button>
                </template>
              </div>

              <div v-if="moving === o.nid" class="mt-2 bg-indigo-50/60 rounded-lg p-2 space-y-2">
                <select v-model="moveTo" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm bg-white">
                  <option value="">— Nouveau livreur —</option>
                  <option v-for="l in otherLivreurs" :key="l.nid" :value="String(l.nid)">{{ l.nom }}{{ l.telephone ? ` · ${l.telephone}` : '' }}</option>
                </select>
                <div class="flex gap-2">
                  <button type="button" class="flex-1 px-3 py-2 rounded-lg text-xs font-semibold border border-gray-200 bg-white" :disabled="!!busy" @click="moving = null">Annuler</button>
                  <button type="button" class="flex-1 px-3 py-2 rounded-lg text-xs font-bold bg-indigo-600 text-white disabled:opacity-50" :disabled="!moveTo || !!busy" @click="move(o)">
                    <i v-if="busy === 'move-' + o.nid" class="ri-loader-4-line animate-spin mr-1"></i>
                    Transférer
                  </button>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Ajouter des commandes -->
        <div v-if="canEdit" class="border border-dashed border-sky-300 rounded-xl p-3">
          <button
            v-if="!adding"
            type="button"
            class="w-full px-4 py-2.5 rounded-lg bg-sky-50 text-sky-700 text-sm font-bold hover:bg-sky-100"
            @click="openAdd"
          >
            <i class="ri-add-circle-line"></i> Ajouter des commandes
          </button>
          <div v-else class="space-y-3">
            <div class="flex items-center justify-between">
              <p class="text-sm font-bold text-gray-900">Ajouter des commandes</p>
              <button type="button" class="text-gray-400 hover:text-gray-600" :disabled="busy === 'add'" @click="adding = false"><i class="ri-close-line text-lg"></i></button>
            </div>
            <div class="relative">
              <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
              <input v-model="pick.search" type="search" placeholder="Titre, notes, client, n°…" class="w-full pl-9 pr-3 py-2 border border-gray-200 rounded-lg text-base sm:text-sm" />
            </div>
            <div class="flex flex-wrap gap-2">
              <select v-model="pick.space" class="border border-gray-200 rounded-lg px-2 py-1.5 text-sm bg-white" @change="loadCandidates">
                <option value="total">Tout</option>
                <option value="boutique">Boutique</option>
                <option value="commande">Sur commande</option>
              </select>
              <select v-model="pick.etape" class="border border-gray-200 rounded-lg px-2 py-1.5 text-sm bg-white" @change="loadCandidates">
                <option value="a_envoyer">À envoyer</option>
                <option value="en_cours">Chez un livreur</option>
                <option value="all">Tout</option>
              </select>
            </div>
            <div v-if="pick.loading" class="py-6 text-center text-gray-400"><i class="ri-loader-4-line animate-spin text-2xl"></i></div>
            <p v-else-if="!candidates.length" class="py-4 text-center text-xs text-gray-400">Aucune commande à ajouter.</p>
            <div v-else class="max-h-80 overflow-y-auto space-y-1.5 -mx-1 px-1">
              <label
                v-for="c in candidates"
                :key="c.space + c.nid"
                :class="['flex items-start gap-2 p-2 rounded-lg border cursor-pointer', pick.selected[c.space + '-' + c.nid] ? 'border-sky-400 bg-sky-50' : 'border-gray-100 hover:border-sky-200']"
              >
                <input v-model="pick.selected[c.space + '-' + c.nid]" type="checkbox" class="mt-1 w-4 h-4 accent-sky-600" />
                <div class="min-w-0 flex-1">
                  <p class="text-xs font-semibold text-gray-900 break-words">
                    <span :class="['px-1 py-0.5 rounded text-[9px] font-bold mr-1', c.space === 'boutique' ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700']">{{ c.space === 'boutique' ? 'B' : 'C' }}</span>
                    #{{ c.nid }} · {{ orderClientLabel(c) }} <span class="text-gray-400 font-normal">{{ orderDateLabel(c) }}</span>
                  </p>
                  <p v-if="c.client_name || c.notes" class="text-[11px] text-gray-500 line-clamp-1">{{ c.client_name || c.notes }}</p>
                  <p v-if="c.livraison" class="text-[10px] text-amber-700">Déjà chez {{ c.livraison.livreur_nom }}</p>
                </div>
                <span class="text-xs font-bold text-sky-700 shrink-0">{{ formatPrice(c.total) }}</span>
              </label>
            </div>
            <button
              type="button"
              class="w-full px-4 py-2.5 rounded-lg bg-sky-600 text-white text-sm font-semibold hover:bg-sky-700 disabled:opacity-50"
              :disabled="!pickedItems.length || busy === 'add'"
              @click="addPicked"
            >
              <i v-if="busy === 'add'" class="ri-loader-4-line animate-spin mr-1"></i>
              Ajouter {{ pickedItems.length || '' }} commande(s)
            </button>
          </div>
        </div>
      </div>
    </main>

    <EtiquetteModal
      v-if="labelOrder && liv"
      :order-nid="labelOrder.nid"
      :livraison="liv"
      @close="labelOrder = null"
      @saved="onLabelSaved"
    />
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { filterOrders } from '../../utils/orderSearch';
import { useRoute, useRouter } from 'vue-router';
import {
  getLivraisonDetail,
  updateLivraison,
  removeLivraisonOrder,
  moveLivraisonOrder,
  getLivreurs,
  getLivraisonOrders,
  addLivraisonOrders,
} from '../../services/api';
import { STATUS_LABELS as COMMANDE_STATUS_LABELS } from '../eroso_commande/orderCommandeShared';
import { getUserRoles, orderClientLabel, orderDateLabel } from './livraisonShared';
import EtiquetteModal from './EtiquetteModal.vue';

const route = useRoute();
const router = useRouter();
const nid = computed(() => Number(route.params.nid));

const roles = getUserRoles();
const canEdit = roles.includes('administrator') || roles.includes('content_editor');
const BOUTIQUE_STATUS_LABELS = { sortie: 'Sortie', envoi_livreur: 'Envoi livreur', livre_np: 'Livré NP', livre_p: 'Livré P', annuler: 'Annulé' };

const liv = ref(null);
const livreurs = ref([]);
const loading = ref(false);
const busy = ref('');
const error = ref('');
const notice = ref('');
const moving = ref(null);
const moveTo = ref('');
const head = reactive({ livreur_id: '', nombre_colis: 0, notes: '', date_livraison: '' });
const labelOrder = ref(null);

function onLabelSaved(d) {
  const o = liv.value?.orders?.find((x) => x.nid === d.nid);
  if (o) o.frais_livraison = d.frais_livraison;
}

// Recherche dans les commandes de la livraison (règles : utils/orderSearch.js).
const orderSearch = ref('');
const filteredOrders = computed(() => filterOrders(liv.value?.orders || [], orderSearch.value));
const otherLivreurs = computed(() => livreurs.value.filter((l) => String(l.nid) !== String(liv.value?.livreur_id || '')));
const headChanged = computed(() => {
  if (!liv.value) return false;
  return (
    head.livreur_id !== (liv.value.livreur_id ? String(liv.value.livreur_id) : '') ||
    Number(head.nombre_colis) !== Number(liv.value.nombre_colis) ||
    (!!head.date_livraison && head.date_livraison !== (liv.value.date_livraison || '')) ||
    head.notes.trim() !== (liv.value.notes || '')
  );
});

function setLiv(data) {
  liv.value = data;
  Object.assign(head, {
    livreur_id: data.livreur_id ? String(data.livreur_id) : '',
    nombre_colis: data.nombre_colis,
    notes: data.notes || '',
    date_livraison: data.date_livraison || '',
  });
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [d, l] = await Promise.all([getLivraisonDetail(nid.value), getLivreurs({ actifs: 1 }).catch(() => null)]);
    setLiv(d.data.livraison);
    livreurs.value = Array.isArray(l?.data?.rows) ? l.data.rows : [];
    // Livreur actuel désactivé : le garder dans la liste.
    if (liv.value.livreur_id && !livreurs.value.some((x) => x.nid === liv.value.livreur_id)) {
      livreurs.value = [{ nid: liv.value.livreur_id, nom: liv.value.livreur_nom, telephone: liv.value.livreur_telephone }, ...livreurs.value];
    }
  } catch (e) {
    error.value = e?.response?.data?.message || 'Impossible de charger la livraison.';
  } finally {
    loading.value = false;
  }
}

function apiError(e, fallback) {
  return e?.response?.data?.message || e?.message || fallback;
}

async function saveHead() {
  if (busy.value || !headChanged.value) return;
  busy.value = 'head';
  error.value = '';
  notice.value = '';
  try {
    const payload = { nid: nid.value, nombre_colis: Number(head.nombre_colis) || 0, notes: head.notes.trim() };
    if (head.date_livraison && head.date_livraison !== liv.value.date_livraison) payload.date_livraison = head.date_livraison;
    if (head.livreur_id && head.livreur_id !== String(liv.value.livreur_id || '')) payload.livreur_id = Number(head.livreur_id);
    const res = await updateLivraison(payload);
    if (!res.data?.status) throw new Error(res.data?.message);
    setLiv(res.data.livraison);
    notice.value = 'Livraison mise à jour.';
  } catch (e) {
    error.value = apiError(e, "Erreur à l'enregistrement.");
  } finally {
    busy.value = '';
  }
}

async function remove(o) {
  if (busy.value) return;
  const enCours = o.status === 'envoi_livreur' || o.status === 'en_livraison';
  const back = o.space === 'boutique' ? 'Sortie' : 'Reçue à Mada';
  const msg = enCours
    ? `Retirer « ${o.title} » de cette livraison ? La commande repassera au statut « ${back} » (à envoyer).`
    : `Retirer « ${o.title} » de cette livraison ? Son statut ne change pas.`;
  if (!window.confirm(msg)) return;
  busy.value = 'remove-' + o.nid;
  error.value = '';
  notice.value = '';
  try {
    const res = await removeLivraisonOrder({ nid: nid.value, order_nid: o.nid, revert_status: true });
    if (!res.data?.status) throw new Error(res.data?.message);
    setLiv(res.data.livraison);
    notice.value = res.data.reverted ? `Commande retirée et remise « ${back} ».` : 'Commande retirée.';
  } catch (e) {
    error.value = apiError(e, 'Erreur lors du retrait.');
  } finally {
    busy.value = '';
  }
}

function startMove(o) {
  moving.value = o.nid;
  moveTo.value = '';
}

async function move(o) {
  if (busy.value || !moveTo.value) return;
  busy.value = 'move-' + o.nid;
  error.value = '';
  notice.value = '';
  try {
    const res = await moveLivraisonOrder({ nid: nid.value, order_nid: o.nid, livreur_id: Number(moveTo.value) });
    if (!res.data?.status) throw new Error(res.data?.message);
    setLiv(res.data.livraison);
    const nl = res.data.new_livraison;
    notice.value = `Commande transférée à ${nl?.livreur_nom || 'l’autre livreur'} (livraison #${nl?.nid}).`;
    moving.value = null;
  } catch (e) {
    error.value = apiError(e, 'Erreur lors du transfert.');
  } finally {
    busy.value = '';
  }
}

function goBack() {
  if (window.history.length > 1) router.back();
  else router.push({ path: '/livraison/commandes', query: { vue: 'historique' } });
}

// --- Ajouter des commandes ---
const adding = ref(false);
const candidates = ref([]);
const pick = reactive({ search: '', space: 'total', etape: 'a_envoyer', loading: false, selected: {} });
let pickTimer = null;
let pickReq = 0;

const pickedItems = computed(() =>
  candidates.value.filter((c) => pick.selected[`${c.space}-${c.nid}`]).map((c) => ({ space: c.space, nid: c.nid })),
);

function openAdd() {
  adding.value = true;
  pick.selected = {};
  loadCandidates();
}

async function loadCandidates() {
  const id = ++pickReq;
  pick.loading = true;
  try {
    const params = { space: pick.space, etape: pick.etape, page: 0, limit: 50 };
    if (pick.search.trim().length >= 2) params.search = pick.search.trim();
    const res = await getLivraisonOrders(params);
    if (id !== pickReq) return;
    const inLiv = new Set((liv.value?.orders || []).map((o) => o.nid));
    candidates.value = (Array.isArray(res.data?.rows) ? res.data.rows : []).filter((r) => !inLiv.has(r.nid));
  } catch (e) {
    if (id === pickReq) error.value = apiError(e, 'Impossible de charger les commandes.');
  } finally {
    if (id === pickReq) pick.loading = false;
  }
}

watch(() => pick.search, () => {
  if (!adding.value) return;
  if (pickTimer) clearTimeout(pickTimer);
  pickTimer = setTimeout(loadCandidates, 400);
});

async function addPicked() {
  if (busy.value || !pickedItems.value.length) return;
  busy.value = 'add';
  error.value = '';
  notice.value = '';
  try {
    const res = await addLivraisonOrders({ nid: nid.value, items: pickedItems.value });
    if (res.data?.livraison) setLiv(res.data.livraison);
    const errs = res.data?.errors || [];
    if (errs.length) error.value = errs.map((e) => `#${e.nid} : ${e.message}`).join('\n');
    if (!res.data?.livraison) throw new Error(res.data?.message);
    notice.value = `${res.data.added || 0} commande(s) ajoutée(s). Les commandes « à envoyer » sont passées chez le livreur.`;
    pick.selected = {};
    adding.value = false;
  } catch (e) {
    error.value = apiError(e, "Erreur lors de l'ajout.");
  } finally {
    busy.value = '';
  }
}

function statusLabel(o) {
  const labels = o.space === 'boutique' ? BOUTIQUE_STATUS_LABELS : COMMANDE_STATUS_LABELS;
  return labels[o.status] || o.status || '';
}
function formatPrice(v) {
  return Math.round(Number(v) || 0).toLocaleString('fr-FR');
}
function formatDateTime(ts) {
  if (!ts) return '';
  return new Date(Number(ts) * 1000).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

watch(nid, (v) => { if (v) { adding.value = false; load(); } });
onMounted(load);
</script>
