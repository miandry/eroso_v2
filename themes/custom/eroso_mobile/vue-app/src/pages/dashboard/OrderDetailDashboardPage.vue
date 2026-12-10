<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 w-full bg-white shadow-sm z-50 lg:pl-64">
      <div class="flex items-center justify-between gap-2 px-4 py-3">
        <div class="flex items-center gap-2 min-w-0">
          <button type="button" @click="goBack" class="p-1 -ml-1 text-gray-600 cursor-pointer" title="Retour">
            <i class="ri-arrow-left-line ri-lg"></i>
          </button>
          <div class="min-w-0">
            <h1 class="text-lg font-semibold text-gray-900 truncate leading-tight">Détail commande</h1>
            <p class="text-[11px] text-gray-500 truncate">{{ spaceLabel }} · #{{ nid }}</p>
          </div>
        </div>
        <button
          type="button"
          @click="load"
          :disabled="loading"
          class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-50 shrink-0"
          title="Actualiser"
        >
          <i :class="['ri-refresh-line text-lg', loading ? 'animate-spin' : '']"></i>
        </button>
      </div>
    </nav>

    <main class="pt-20 pb-24 px-4 lg:ml-64 max-w-3xl space-y-4">
      <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-sm">{{ error }}</div>
      <div v-if="message" class="bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-xl p-3 text-sm">{{ message }}</div>

      <div v-if="loading && !order" class="py-16 text-center text-gray-400">
        <i class="ri-loader-4-line animate-spin text-3xl"></i>
      </div>

      <template v-if="order">
        <!-- Résumé -->
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
          <div class="flex items-start justify-between gap-2">
            <h2 class="text-base font-bold text-gray-900 leading-snug break-words min-w-0">{{ order.title }}</h2>
            <span :class="['shrink-0 px-2 py-0.5 rounded-full text-[11px] font-bold', statusClass]">{{ statusText }}</span>
          </div>
          <p class="text-2xl font-black text-amber-700 mt-2">{{ formatPrice(order.total) }} Ar</p>
          <div class="mt-1 text-xs space-y-0.5">
            <template v-if="!editingAvance">
              <p v-if="order.avance > 0" class="text-green-700 font-semibold">Avance : {{ formatPrice(order.avance) }} Ar</p>
              <p v-if="order.avance > 0" class="text-orange-600 font-bold">
                Reste : {{ formatPrice(Math.max(0, Number(order.total || 0) - order.avance)) }} Ar
              </p>
              <button
                v-if="canEditAvance"
                type="button"
                class="text-indigo-600 font-semibold hover:text-indigo-800"
                @click="startEditAvance"
              >
                {{ order.avance > 0 ? "Modifier l'avance" : 'Ajouter une avance' }}
              </button>
            </template>
            <div v-else class="flex flex-col items-start gap-1">
              <input
                v-model.number="avanceDraft"
                type="number"
                min="0"
                step="1"
                inputmode="numeric"
                class="w-36 px-2 py-1 border border-gray-200 rounded-lg text-base sm:text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500"
                placeholder="Avance (Ar)"
                :disabled="savingAvance"
                @keyup.enter="saveAvance"
              />
              <div class="flex gap-1">
                <button type="button" class="px-2 py-1 rounded-lg text-[11px] font-bold bg-indigo-600 text-white disabled:opacity-50" :disabled="savingAvance" @click="saveAvance">
                  <i v-if="savingAvance" class="ri-loader-4-line animate-spin"></i>
                  OK
                </button>
                <button type="button" class="px-2 py-1 rounded-lg text-[11px] font-bold bg-gray-100 text-gray-800" :disabled="savingAvance" @click="editingAvance = false">Annuler</button>
              </div>
              <p v-if="avanceEditError" class="text-red-600">{{ avanceEditError }}</p>
            </div>
          </div>
          <dl class="mt-3 space-y-2 text-sm">
            <div class="flex gap-2">
              <dt class="w-20 shrink-0 text-gray-400">Date</dt>
              <dd class="text-gray-800">{{ order.date }}</dd>
            </div>
            <div v-if="order.who" class="flex gap-2">
              <dt class="w-20 shrink-0 text-gray-400">{{ isCommande ? 'Client' : 'Vendeur' }}</dt>
              <dd class="text-gray-800 break-words min-w-0">{{ order.who }}</dd>
            </div>
            <div class="flex gap-2">
              <dt class="w-20 shrink-0 text-gray-400">Infos</dt>
              <dd class="flex-1 min-w-0">
                <template v-if="!editingNotes">
                  <p v-if="order.notes" class="text-gray-800 break-words whitespace-pre-line">{{ order.notes }}</p>
                  <p v-else class="text-gray-400 italic">Aucune note</p>
                  <button
                    v-if="canEditNotes"
                    type="button"
                    class="mt-1 text-xs font-semibold text-sky-700 hover:underline"
                    @click="startEditNotes"
                  >
                    <i class="ri-edit-line"></i> Modifier les notes
                  </button>
                </template>
                <template v-else>
                  <textarea
                    v-model="notesDraft"
                    rows="4"
                    class="w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm"
                    placeholder="Infos client, adresse, remarques…"
                  ></textarea>
                  <p v-if="notesError" class="text-xs text-red-600 mt-1">{{ notesError }}</p>
                  <div class="flex gap-2 mt-2">
                    <button type="button" class="flex-1 px-3 py-2 rounded-lg border border-gray-200 text-xs font-semibold text-gray-700" :disabled="savingNotes" @click="editingNotes = false">
                      Annuler
                    </button>
                    <button type="button" class="flex-1 px-3 py-2 rounded-lg bg-sky-600 text-white text-xs font-semibold hover:bg-sky-700 disabled:opacity-50" :disabled="savingNotes" @click="saveNotes">
                      <i v-if="savingNotes" class="ri-loader-4-line animate-spin mr-1"></i>
                      Enregistrer
                    </button>
                  </div>
                </template>
              </dd>
            </div>
          </dl>
        </section>

        <!-- Changer le statut -->
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
          <h3 class="text-sm font-bold text-gray-900 mb-3">Changer le statut</h3>
          <div class="flex flex-col sm:flex-row gap-2">
            <select
              v-model="nextStatus"
              class="w-full sm:flex-1 border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm text-gray-800 bg-white"
              :disabled="saving"
            >
              <option value="" disabled>Nouveau statut…</option>
              <option v-for="opt in statusChoices" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
            </select>
            <button
              type="button"
              class="w-full sm:w-auto px-4 py-2.5 rounded-lg bg-amber-600 text-white text-sm font-semibold hover:bg-amber-700 disabled:opacity-50"
              :disabled="!nextStatus || saving"
              @click="changeStatus"
            >
              <i v-if="saving" class="ri-loader-4-line animate-spin mr-1"></i>
              Enregistrer
            </button>
          </div>
        </section>

        <!-- Articles -->
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
          <h3 class="text-sm font-bold text-gray-900 mb-3">Articles ({{ lines.length }})</h3>
          <p v-if="!lines.length" class="text-sm text-gray-400">Aucun article.</p>
          <ul class="divide-y divide-gray-100">
            <li v-for="line in lines" :key="line.nid" class="py-3 flex items-start gap-3">
              <div class="shrink-0 w-14 h-14 rounded-lg bg-gray-50 border border-gray-200 overflow-hidden flex items-center justify-center">
                <img v-if="line.image" :src="line.image" :alt="line.title" class="w-full h-full object-cover" loading="lazy" @error="line.image = ''" />
                <i v-else class="ri-image-2-line text-gray-400 text-xl"></i>
              </div>
              <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-gray-900 break-words">{{ line.title }}</p>
                <p class="text-xs text-gray-500 mt-0.5">
                  Qté : {{ line.qty ?? '—' }}
                  <template v-if="line.unit != null"> · {{ formatPrice(line.unit) }} Ar/u</template>
                </p>
                <p v-if="line.status" class="text-[11px] text-gray-400 mt-0.5">{{ line.status }}</p>
              </div>
              <p class="shrink-0 text-sm font-bold text-gray-900 whitespace-nowrap">
                {{ line.total != null ? formatPrice(line.total) + ' Ar' : '—' }}
              </p>
            </li>
          </ul>
          <div class="flex items-center justify-between border-t border-gray-100 pt-3 mt-1">
            <span class="text-sm font-semibold text-gray-500">Total commande</span>
            <span class="text-base font-black text-gray-900">{{ formatPrice(order.total) }} Ar</span>
          </div>
        </section>
      </template>
    </main>
  </div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { getDetail, saveItem, updateOrderLocalStatus, cancelOrderLocal, setOrderAvance } from '../../services/api';
import { proxyImage } from '../../services/image';
import {
  normalizeOrderRow,
  formatOrderCommandeDate,
  statusOptions as commandeStatusOptions,
  canApplyStatusTransition,
  statusLabel as commandeStatusLabel,
  statusPillClass as commandeStatusPillClass,
  cartStatusLabel,
  extractProductImageUrl,
} from '../eroso_commande/orderCommandeShared';
import {
  ORDER_LOCAL_STATUS_OPTIONS,
  getOrderLocalStatusLabel,
  getOrderLocalStatusClass,
  getOrderLocalStatus,
  getOrderCarts,
  rawOrderNotes,
  formatOrderLocalDate,
} from '../orderLocalShared';

// Routes : /dashboard/commande/:space/:nid et /livraison/voir/:space/:nid — space = 'commande' | 'boutique'
const route = useRoute();
const router = useRouter();

const space = computed(() => String(route.params.space || ''));
const nid = computed(() => String(route.params.nid || ''));
const isCommande = computed(() => space.value === 'commande');
const spaceLabel = computed(() => (isCommande.value ? 'Sur commande' : 'Boutique'));
const cfg = computed(() =>
  isCommande.value
    ? { bundle: 'order_commande', cart: 'cart_commande', product: 'product_commande' }
    : { bundle: 'order_local', cart: 'cart', product: 'product' },
);

const order = ref(null);
const lines = ref([]);
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const message = ref('');
const nextStatus = ref('');
const editingNotes = ref(false);
const notesDraft = ref('');
const savingNotes = ref(false);
const notesError = ref('');
const canEditNotes = (() => {
  try {
    const roles = JSON.parse(localStorage.getItem('roles') || '[]');
    return Array.isArray(roles) && (roles.includes('administrator') || roles.includes('content_editor'));
  } catch {
    return false;
  }
})();

function startEditNotes() {
  notesDraft.value = order.value?.notes || '';
  notesError.value = '';
  editingNotes.value = true;
}

// Notes (field_info) : même enregistrement que les pages Commandes boutique / sur commande.
async function saveNotes() {
  if (!order.value || savingNotes.value) return;
  savingNotes.value = true;
  notesError.value = '';
  const value = String(notesDraft.value ?? '');
  try {
    const res = await saveItem({ entity_type: 'node', bundle: cfg.value.bundle, nid: Number(nid.value), field_info: value });
    if (res.data?.status !== true) throw new Error(res.data?.message || 'Échec de l’enregistrement des notes.');
    order.value = { ...order.value, notes: value };
    editingNotes.value = false;
    message.value = 'Notes enregistrées.';
  } catch (e) {
    notesError.value = e?.response?.data?.message || e?.message || 'Erreur réseau.';
  } finally {
    savingNotes.value = false;
  }
}

const isAdmin = (() => {
  try {
    const roles = JSON.parse(localStorage.getItem('roles') || '[]');
    return Array.isArray(roles) && roles.includes('administrator');
  } catch {
    return false;
  }
})();

// Avance (field_avance) : même affichage / édition que la page détail sur commande.
const editingAvance = ref(false);
const avanceDraft = ref('');
const savingAvance = ref(false);
const avanceEditError = ref('');
const canEditAvance = computed(() => canEditNotes && !!order.value && order.value.status !== 'annuler');

function readAvance(raw) {
  let v = raw?.field_avance;
  if (Array.isArray(v)) v = v[0]?.value ?? v[0];
  else if (v && typeof v === 'object') v = v.value;
  const n = Number(v);
  return Number.isFinite(n) && n > 0 ? n : 0;
}

function startEditAvance() {
  avanceDraft.value = order.value?.avance > 0 ? order.value.avance : '';
  avanceEditError.value = '';
  editingAvance.value = true;
}

async function saveAvance() {
  if (!order.value || savingAvance.value) return;
  const n = avanceDraft.value === '' || avanceDraft.value === null ? 0 : Number(avanceDraft.value);
  if (!Number.isFinite(n) || n < 0) {
    avanceEditError.value = 'Montant invalide.';
    return;
  }
  if (n > Number(order.value.total || 0)) {
    avanceEditError.value = "L'avance dépasse le total.";
    return;
  }
  savingAvance.value = true;
  avanceEditError.value = '';
  try {
    // Passe par la caisse : chaque changement crée une ligne « caisse ».
    const res = await setOrderAvance({ space: isCommande.value ? 'commande' : 'boutique', nid: Number(nid.value), avance: n });
    if (res.data?.status === true) {
      const st = res.data.order?.status;
      order.value = {
        ...order.value,
        avance: n,
        status: st ? (isCommande.value ? st : getOrderLocalStatus(st)) : order.value.status,
      };
      editingAvance.value = false;
    } else {
      avanceEditError.value = res.data?.message || "Échec de l'enregistrement.";
    }
  } catch (e) {
    avanceEditError.value = e?.response?.data?.message || "Échec de l'enregistrement.";
  } finally {
    savingAvance.value = false;
  }
}

const statusText = computed(() =>
  isCommande.value ? commandeStatusLabel(order.value?.status) : getOrderLocalStatusLabel(order.value?.status),
);
const statusClass = computed(() =>
  isCommande.value ? commandeStatusPillClass(order.value?.status) : getOrderLocalStatusClass(order.value?.status),
);
const statusChoices = computed(() => {
  const current = order.value?.status || '';
  if (isCommande.value) {
    return commandeStatusOptions().filter((o) => canApplyStatusTransition(current, o.value, isAdmin));
  }
  return ORDER_LOCAL_STATUS_OPTIONS.filter((o) => o.value !== current);
});

function scalar(v) {
  if (v == null || v === '') return null;
  if (Array.isArray(v)) return v.length ? scalar(v[0]) : null;
  if (typeof v === 'object') return v.value ?? v.target_id ?? null;
  return v;
}
function num(v) {
  const s = scalar(v);
  if (s == null || s === '') return null;
  const n = Number(s);
  return Number.isNaN(n) ? null : n;
}
function productRef(cart) {
  let raw = cart?.field_product_id;
  if (Array.isArray(raw)) raw = raw[0];
  if (raw == null || raw === '') return { pid: null, title: '', image: '' };
  if (typeof raw !== 'object') return { pid: Number(raw) || null, title: '', image: '' };
  const obj = raw.entity && typeof raw.entity === 'object' ? { ...raw.entity, ...raw } : raw;
  const pid = obj.nid ?? obj.id ?? obj.target_id ?? null;
  return { pid: pid != null ? Number(pid) : null, title: obj.title || '', image: extractProductImageUrl(obj) };
}
function unwrap(res) {
  const data = res?.data?.rows ?? res?.data ?? null;
  return Array.isArray(data) ? data[0] : data;
}

function toLine(cart) {
  if (cart == null) return null;
  if (typeof cart !== 'object') {
    return { nid: Number(cart), title: `Ligne #${cart}`, qty: null, unit: null, total: null, image: '', pid: null, status: '', partial: true };
  }
  const p = productRef(cart);
  const qty = num(cart.field_quantite);
  let unit = num(cart.field_prix_unitaire);
  let total = num(cart.field_total);
  if (unit == null && isCommande.value) unit = num(cart.field_price);
  if (total == null && unit != null && qty != null) total = unit * qty;
  if (unit == null && total != null && qty) unit = total / qty;
  return {
    nid: cart.nid ?? cart.target_id ?? Math.random(),
    title: p.title || cart.title || 'Article',
    qty,
    unit,
    total,
    image: p.image ? proxyImage(p.image, { w: 120, h: 120, fit: 'cover' }) : '',
    pid: p.pid,
    status: isCommande.value && cart.field_status_cart_commande ? cartStatusLabel(scalar(cart.field_status_cart_commande)) : '',
    partial: qty == null && total == null,
  };
}

async function enrichLine(line) {
  try {
    if (line.partial || line.pid == null) {
      const cart = unwrap(await getDetail('node', cfg.value.cart, line.nid));
      if (cart && typeof cart === 'object') {
        const full = toLine({ ...cart, nid: line.nid });
        Object.assign(line, full, { image: line.image || full.image });
      }
    }
    if (!line.image && line.pid != null) {
      const product = unwrap(await getDetail('node', cfg.value.product, line.pid));
      const url = extractProductImageUrl(product || {});
      if (url) line.image = proxyImage(url, { w: 120, h: 120, fit: 'cover' });
      if ((!line.title || line.title.startsWith('Ligne #')) && product?.title) line.title = product.title;
    }
  } catch (e) {
    // Détail facultatif : on garde la ligne telle quelle.
  }
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const raw = unwrap(await getDetail('node', cfg.value.bundle, nid.value));
    if (!raw || (raw.nid == null && raw.id == null)) throw new Error('Commande introuvable.');
    if (isCommande.value) {
      const o = normalizeOrderRow(raw);
      const who = o.clientLabel;
      order.value = {
        title: o.title,
        status: o.status,
        total: o.total,
        date: formatOrderCommandeDate(o.created),
        who,
        notes: o.infoPreview,
        avance: readAvance(raw),
      };
    } else {
      order.value = {
        title: raw.title || `Vente #${raw.nid}`,
        status: getOrderLocalStatus(scalar(raw.field_status_local) ?? raw.field_status_local),
        total: num(raw.field_total) ?? 0,
        date: formatOrderLocalDate(raw.field_date || raw.created),
        who: raw.uid?.name || '',
        notes: rawOrderNotes(raw),
        avance: readAvance(raw),
      };
    }
    const carts = getOrderCarts(raw).length ? getOrderCarts(raw) : (Array.isArray(raw.field_carts) ? raw.field_carts : []);
    const list = (Array.isArray(carts) ? carts : Object.values(carts || {})).map(toLine).filter(Boolean);
    lines.value = list;
    await Promise.all(lines.value.map((l) => enrichLine(l)));
  } catch (e) {
    order.value = null;
    error.value = e?.response?.data?.message || e?.message || 'Impossible de charger la commande.';
  } finally {
    loading.value = false;
  }
}

async function changeStatus() {
  const target = nextStatus.value;
  if (!target || saving.value || !order.value) return;
  if (target === 'annuler') {
    const msg = isCommande.value
      ? 'Passer cette commande au statut « Annuler » ?'
      : "Confirmer l'annulation ? Le stock sera remis à disposition.";
    if (!window.confirm(msg)) return;
  }
  saving.value = true;
  error.value = '';
  message.value = '';
  try {
    if (isCommande.value) {
      const res = await saveItem({ entity_type: 'node', bundle: 'order_commande', nid: Number(nid.value), field_status_commande: target });
      if (res.data?.status !== true) throw new Error(res.data?.message || 'Échec de la mise à jour.');
    } else {
      const token = localStorage.getItem('token') || '';
      const res = target === 'annuler'
        ? await cancelOrderLocal({ nid: Number(nid.value), token })
        : await updateOrderLocalStatus({ nid: Number(nid.value), status: target, token });
      if (!res?.data?.status) throw new Error(res?.data?.message || 'Erreur mise à jour.');
    }
    order.value.status = target;
    nextStatus.value = '';
    message.value = 'Statut mis à jour.';
  } catch (e) {
    error.value = e?.response?.data?.message || e?.message || 'Erreur lors de la mise à jour.';
  } finally {
    saving.value = false;
  }
}

function goBack() {
  if (window.history.length > 1) router.back();
  else router.push(route.path.startsWith('/livraison') ? '/livraison/commandes' : '/dashboard');
}

function formatPrice(value) {
  return Math.round(Number(value) || 0).toLocaleString('fr-FR');
}

watch(() => route.fullPath, () => {
  editingNotes.value = false;
  editingAvance.value = false;
  if (route.params.nid) load();
});
onMounted(load);
</script>
