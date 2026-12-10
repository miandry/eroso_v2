<template>
  <div class="fixed inset-0 z-[60] bg-black/40 flex items-end sm:items-center justify-center" @click.self="close">
    <div class="bg-white w-full sm:max-w-lg rounded-t-2xl sm:rounded-2xl shadow-xl max-h-[92vh] overflow-y-auto">
      <div class="sticky top-0 bg-white border-b px-5 py-3 flex items-center justify-between z-10">
        <h2 class="text-base font-bold text-gray-900">Livraison #{{ nid }}</h2>
        <button type="button" class="p-1 text-gray-400 hover:text-gray-600" :disabled="busy" @click="close">
          <i class="ri-close-line text-xl"></i>
        </button>
      </div>

      <div v-if="loading && !liv" class="py-12 text-center text-gray-400"><i class="ri-loader-4-line animate-spin text-3xl"></i></div>
      <div v-if="error" class="mx-5 mt-3 bg-red-50 border border-red-200 text-red-700 rounded-lg p-2 text-xs whitespace-pre-line">{{ error }}</div>
      <div v-if="notice" class="mx-5 mt-3 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-lg p-2 text-xs">{{ notice }}</div>

      <div v-if="liv" class="px-5 py-4 space-y-4">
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
          <div class="grid grid-cols-3 gap-3">
            <label class="block">
              <span class="text-xs font-semibold text-gray-600">Colis</span>
              <input v-model.number="head.nombre_colis" :disabled="!canEdit" type="number" min="0" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm" />
            </label>
            <div class="col-span-2 text-right">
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
          <p class="text-xs font-bold text-gray-500 uppercase tracking-wide mb-2">Commandes ({{ liv.orders.length }})</p>
          <p v-if="!liv.orders.length" class="text-sm text-gray-400 py-4 text-center">Plus aucune commande dans cette livraison.</p>
          <div class="space-y-2">
            <div v-for="o in liv.orders" :key="o.space + o.nid" class="border border-gray-100 rounded-xl p-3">
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <span :class="['px-1.5 py-0.5 rounded text-[9px] font-bold uppercase', o.space === 'boutique' ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700']">
                    {{ o.space === 'boutique' ? 'Boutique' : 'Sur commande' }}
                  </span>
                  <p class="text-sm font-semibold text-gray-900 mt-1 break-words">#{{ o.nid }} · {{ orderClientLabel(o) }}</p>
                  <p v-if="orderDateLabel(o)" class="text-[11px] text-gray-500">{{ orderDateLabel(o) }}</p>
                  <p class="text-[11px] text-gray-500">{{ statusLabel(o) }}</p>
                </div>
                <p class="text-sm font-black text-sky-700 shrink-0">{{ formatPrice(o.total) }} Ar</p>
              </div>

              <div v-if="canEdit && moving !== o.nid" class="flex gap-2 mt-2">
                <button type="button" class="flex-1 px-3 py-2 rounded-lg text-xs font-bold bg-indigo-50 text-indigo-700 hover:bg-indigo-100 disabled:opacity-50" :disabled="!!busy" @click="startMove(o)">
                  <i class="ri-swap-line"></i> Changer de livreur
                </button>
                <button type="button" class="flex-1 px-3 py-2 rounded-lg text-xs font-bold bg-red-50 text-red-700 hover:bg-red-100 disabled:opacity-50" :disabled="!!busy" @click="remove(o)">
                  <i v-if="busy === 'remove-' + o.nid" class="ri-loader-4-line animate-spin"></i>
                  <i v-else class="ri-delete-bin-line"></i> Retirer
                </button>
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
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import {
  getLivraisonDetail,
  updateLivraison,
  removeLivraisonOrder,
  moveLivraisonOrder,
  getLivreurs,
} from '../../services/api';
import { STATUS_LABELS as COMMANDE_STATUS_LABELS } from '../eroso_commande/orderCommandeShared';
import { getUserRoles, orderClientLabel, orderDateLabel } from './livraisonShared';

const props = defineProps({ nid: { type: Number, required: true } });
const emit = defineEmits(['close', 'changed']);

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
const dirty = ref(false);
const head = reactive({ livreur_id: '', nombre_colis: 0, notes: '' });

const otherLivreurs = computed(() => livreurs.value.filter((l) => String(l.nid) !== String(liv.value?.livreur_id || '')));
const headChanged = computed(() => {
  if (!liv.value) return false;
  return (
    head.livreur_id !== (liv.value.livreur_id ? String(liv.value.livreur_id) : '') ||
    Number(head.nombre_colis) !== Number(liv.value.nombre_colis) ||
    head.notes.trim() !== (liv.value.notes || '')
  );
});

function setLiv(data) {
  liv.value = data;
  Object.assign(head, {
    livreur_id: data.livreur_id ? String(data.livreur_id) : '',
    nombre_colis: data.nombre_colis,
    notes: data.notes || '',
  });
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [d, l] = await Promise.all([getLivraisonDetail(props.nid), getLivreurs({ actifs: 1 }).catch(() => null)]);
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
    const payload = { nid: props.nid, nombre_colis: Number(head.nombre_colis) || 0, notes: head.notes.trim() };
    if (head.livreur_id && head.livreur_id !== String(liv.value.livreur_id || '')) payload.livreur_id = Number(head.livreur_id);
    const res = await updateLivraison(payload);
    if (!res.data?.status) throw new Error(res.data?.message);
    setLiv(res.data.livraison);
    notice.value = 'Livraison mise à jour.';
    dirty.value = true;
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
    const res = await removeLivraisonOrder({ nid: props.nid, order_nid: o.nid, revert_status: true });
    if (!res.data?.status) throw new Error(res.data?.message);
    setLiv(res.data.livraison);
    notice.value = res.data.reverted ? `Commande retirée et remise « ${back} ».` : 'Commande retirée.';
    dirty.value = true;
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
    const res = await moveLivraisonOrder({ nid: props.nid, order_nid: o.nid, livreur_id: Number(moveTo.value) });
    if (!res.data?.status) throw new Error(res.data?.message);
    setLiv(res.data.livraison);
    const nl = res.data.new_livraison;
    notice.value = `Commande transférée à ${nl?.livreur_nom || 'l’autre livreur'} (livraison #${nl?.nid}).`;
    moving.value = null;
    dirty.value = true;
  } catch (e) {
    error.value = apiError(e, 'Erreur lors du transfert.');
  } finally {
    busy.value = '';
  }
}

function close() {
  if (busy.value) return;
  if (dirty.value) emit('changed');
  emit('close');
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

onMounted(load);
</script>
