<template>
  <div class="min-h-screen bg-[#fdf2f9] font-sans pb-16">
    <header class="sticky top-0 z-40 bg-[#fdf2f9]/95 backdrop-blur-md border-b border-[#e8d4f0]/60 px-3 py-2 flex items-center gap-3">
      <router-link to="/home" class="w-9 h-9 rounded-full bg-white border border-[#e8d4f0] flex items-center justify-center text-[#5e35b1]" aria-label="Retour au catalogue">
        <i class="ri-arrow-left-line text-lg"></i>
      </router-link>
      <div class="min-w-0">
        <p class="font-extrabold text-[#4b2c82] leading-tight">Trouver mon produit</p>
        <p class="text-[11px] text-[#8e44ad]">Photo ou description → prix total livré à Tana</p>
      </div>
    </header>

    <main class="max-w-2xl mx-auto px-3 pt-4 space-y-4">
      <!-- Formulaire -->
      <form class="bg-white rounded-2xl border border-[#f0e4f7] shadow-sm p-4 space-y-3" @submit.prevent="runSearch">
        <div>
          <p class="text-sm font-bold text-[#4b2c82] mb-2">1. Photo du produit (facultatif)</p>
          <div v-if="previewUrl" class="flex items-center gap-3">
            <img :src="previewUrl" alt="Votre photo" class="w-20 h-20 rounded-xl object-cover border border-[#f0e4f7]">
            <button type="button" class="text-xs text-red-600 font-semibold" @click="clearImage">
              <i class="ri-close-line"></i> Retirer la photo
            </button>
          </div>
          <button
            v-else
            type="button"
            class="w-full border-2 border-dashed border-[#d9b8ea] rounded-xl py-5 text-[#8e44ad] font-semibold flex flex-col items-center gap-1 active:scale-[0.99]"
            @click="fileInput?.click()"
          >
            <i class="ri-camera-line text-2xl"></i>
            Prendre ou choisir une photo
          </button>
          <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="onFile">
        </div>

        <div>
          <label class="text-sm font-bold text-[#4b2c82]" for="find-text">2. Décrivez le produit (facultatif)</label>
          <textarea
            id="find-text"
            v-model="text"
            maxlength="300"
            rows="2"
            class="mt-1 w-full rounded-xl border border-[#e8d4f0] px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#9b59b6]/40"
            placeholder="Ex. : sac à dos noir pour ordinateur, robe rouge longue taille M…"
          ></textarea>
        </div>

        <div class="flex flex-wrap items-end gap-3">
          <div>
            <label class="text-xs font-semibold text-[#5a4a6a]" for="find-qty">Quantité</label>
            <input id="find-qty" v-model.number="quantity" type="number" min="1" max="20" class="mt-1 w-20 rounded-xl border border-[#e8d4f0] px-3 py-2 text-sm">
          </div>
          <div v-if="options.modes.avion || options.modes.bateau">
            <p class="text-xs font-semibold text-[#5a4a6a]">Transport (produits sur commande)</p>
            <div class="mt-1 flex rounded-xl overflow-hidden border border-[#e8d4f0]">
              <button
                v-for="m in availableModes"
                :key="m.id"
                type="button"
                :class="['px-3 py-2 text-sm font-semibold', mode === m.id ? 'bg-[#5e35b1] text-white' : 'bg-white text-[#5e35b1]']"
                @click="setMode(m.id)"
              >
                <i :class="m.icon"></i> {{ m.label }}
              </button>
            </div>
          </div>
        </div>

        <p v-if="formError" class="text-sm text-red-600">{{ formError }}</p>

        <button
          type="submit"
          :disabled="searching || preparing"
          class="w-full rounded-xl bg-gradient-to-r from-[#9b59b6] to-[#4b2c82] text-white font-bold py-3 disabled:opacity-60 flex items-center justify-center gap-2"
        >
          <span v-if="searching || preparing" class="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin"></span>
          <i v-else class="ri-sparkling-2-line"></i>
          {{ preparing ? 'Préparation de la photo…' : searching ? 'L\'IA cherche votre produit…' : 'Rechercher et calculer le prix' }}
        </button>
        <p class="text-[11px] text-center text-[#9b59b6]">Livraison : {{ options.livraison_zone }}</p>
      </form>

      <!-- Résultats -->
      <section v-if="searched" class="space-y-3">
        <p v-if="understood" class="text-xs text-[#8e44ad]">
          <i class="ri-robot-2-line"></i> L'IA a compris : <span class="font-semibold">{{ understood }}</span>
        </p>
        <p v-if="!rows.length" class="bg-white rounded-2xl p-4 text-sm text-[#5a4a6a] border border-[#f0e4f7]">
          {{ emptyMessage }}
        </p>

        <article v-for="row in rows" :key="row.nid" class="bg-white rounded-2xl border border-[#f0e4f7] shadow-sm overflow-hidden">
          <div class="flex gap-3 p-3">
            <img v-if="row.image" :src="row.image" :alt="row.title" class="w-24 h-24 rounded-xl object-cover bg-gray-100 shrink-0">
            <div v-else class="w-24 h-24 rounded-xl bg-[#f6eefa] flex items-center justify-center text-[#c39bd3] shrink-0">
              <i class="ri-image-line text-2xl"></i>
            </div>
            <div class="min-w-0 flex-1">
              <p class="font-bold text-[#2d1b4e] leading-snug">{{ row.title }}</p>
              <p class="text-[11px] text-[#8e44ad] mt-0.5">
                {{ row.type === 'sur_commande' ? 'Sur commande (import Chine)' : 'En stock à Madagascar' }}
                <span v-if="row.category"> · {{ row.category }}</span>
              </p>
              <p v-if="row.reason" class="text-[11px] text-gray-500 mt-1">{{ row.reason }}</p>
              <span class="inline-block mt-1 text-[10px] font-semibold px-2 py-0.5 rounded-full bg-[#f3e8fa] text-[#5e35b1]">
                Correspondance {{ row.score }} %
              </span>
            </div>
          </div>

          <div v-if="row.price.prix_sur_devis" class="px-3 pb-3 text-sm text-[#5a4a6a]">Prix sur demande.</div>
          <div v-else class="px-3 pb-3">
            <dl class="text-sm divide-y divide-[#f6eefa] rounded-xl bg-[#fbf7fd] px-3">
              <div class="flex justify-between py-1.5">
                <dt class="text-[#5a4a6a]">Prix de vente ({{ row.price.quantity }} × {{ ar(row.price.prix_unitaire) }})</dt>
                <dd class="font-semibold">{{ ar(row.price.prix_vente) }}</dd>
              </div>
              <div v-if="row.price.type === 'sur_commande'" class="flex justify-between py-1.5">
                <dt class="text-[#5a4a6a]">
                  Transport {{ row.price.mode === 'bateau' ? 'bateau' : 'avion' }}
                  <span v-if="row.price.mode === 'bateau' && row.price.volume_m3" class="text-[11px]">(≈ {{ row.price.volume_m3 }} m³)</span>
                  <span v-else-if="row.price.poids_kg" class="text-[11px]">(≈ {{ row.price.poids_kg }} kg)</span>
                </dt>
                <dd class="font-semibold">{{ row.price.transport_sur_devis ? 'sur devis' : ar(row.price.transport) }}</dd>
              </div>
              <div v-if="row.price.frais_pourcentage > 0" class="flex justify-between py-1.5">
                <dt class="text-[#5a4a6a]">{{ row.price.pourcentage_label }} ({{ row.price.pourcentage }} %)</dt>
                <dd class="font-semibold">{{ ar(row.price.frais_pourcentage) }}</dd>
              </div>
              <div class="flex justify-between py-1.5">
                <dt class="text-[#5a4a6a]">Livraison {{ row.price.livraison_zone }}</dt>
                <dd class="font-semibold">{{ ar(row.price.livraison) }}</dd>
              </div>
              <div class="flex justify-between py-2 text-base">
                <dt class="font-bold text-[#4b2c82]">Prix total</dt>
                <dd class="font-extrabold text-[#4b2c82]">
                  {{ ar(row.price.total) }}<span v-if="row.price.transport_sur_devis" class="text-xs font-semibold"> + transport</span>
                </dd>
              </div>
            </dl>
            <button
              type="button"
              class="mt-3 w-full rounded-xl bg-[#27ae60] text-white font-bold py-2.5 flex items-center justify-center gap-2 active:scale-[0.99]"
              @click="openBuy(row)"
            >
              <i class="ri-shopping-cart-2-line"></i> Acheter
            </button>
          </div>
        </article>
      </section>
    </main>

    <!-- Formulaire d'achat -->
    <div v-if="buyRow" class="fixed inset-0 z-50 bg-black/40 flex items-end sm:items-center justify-center" @click.self="closeBuy">
      <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl p-4 max-h-[90vh] overflow-y-auto">
        <div v-if="orderDone" class="text-center py-6 space-y-3">
          <div class="w-14 h-14 mx-auto rounded-full bg-green-100 text-green-600 flex items-center justify-center text-3xl">
            <i class="ri-check-line"></i>
          </div>
          <p class="font-bold text-[#2d1b4e]">{{ orderDone.message }}</p>
          <p class="text-sm text-[#5a4a6a]">Référence : <span class="font-semibold">#{{ orderDone.reference }}</span></p>
          <button type="button" class="rounded-xl bg-[#5e35b1] text-white font-semibold px-5 py-2" @click="closeBuy">Fermer</button>
        </div>

        <form v-else class="space-y-3" @submit.prevent="submitOrder">
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="font-bold text-[#2d1b4e]">{{ buyRow.title }}</p>
              <p class="text-sm text-[#4b2c82] font-semibold">
                {{ buyRow.price.quantity }} article(s) · Total {{ ar(buyRow.price.total) }}
                <span v-if="buyRow.price.transport_sur_devis" class="text-xs">+ transport</span>
              </p>
            </div>
            <button type="button" class="text-gray-400" aria-label="Fermer" @click="closeBuy"><i class="ri-close-line text-xl"></i></button>
          </div>
          <input v-model="buyer.nom" required maxlength="80" class="w-full rounded-xl border border-[#e8d4f0] px-3 py-2 text-sm" placeholder="Nom complet">
          <input v-model="buyer.telephone" required inputmode="tel" class="w-full rounded-xl border border-[#e8d4f0] px-3 py-2 text-sm" placeholder="Téléphone (034 12 345 67)">
          <textarea v-model="buyer.adresse" required maxlength="255" rows="2" class="w-full rounded-xl border border-[#e8d4f0] px-3 py-2 text-sm" placeholder="Adresse de livraison à Tana (quartier, repère)"></textarea>
          <textarea v-model="buyer.notes" maxlength="500" rows="2" class="w-full rounded-xl border border-[#e8d4f0] px-3 py-2 text-sm" placeholder="Message (taille, couleur…) facultatif"></textarea>
          <!-- Champ caché anti-robot -->
          <input v-model="buyer.website" type="text" tabindex="-1" autocomplete="off" class="hidden" aria-hidden="true">
          <p class="text-[11px] text-[#8e44ad]">Paiement à la livraison. Nous vous appelons pour confirmer la commande.</p>
          <p v-if="orderError" class="text-sm text-red-600">{{ orderError }}</p>
          <button type="submit" :disabled="ordering" class="w-full rounded-xl bg-[#27ae60] text-white font-bold py-2.5 disabled:opacity-60">
            {{ ordering ? 'Envoi…' : 'Confirmer ma demande' }}
          </button>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { publicFindSearch, publicFindPrice, publicFindOrder, getApiErrorMessage } from '../services/api';

const fileInput = ref(null);
const imageFile = ref(null);
const previewUrl = ref('');
const text = ref('');
const quantity = ref(1);
const mode = ref('avion');
const options = ref({ livraison_zone: 'Antananarivo uniquement pour le moment', modes: { avion: true, bateau: true } });

const preparing = ref(false);
const searching = ref(false);
const searched = ref(false);
const formError = ref('');
const understood = ref('');
const emptyMessage = ref('');
const rows = ref([]);

const buyRow = ref(null);
const buyer = ref({ nom: '', telephone: '', adresse: '', notes: '', website: '' });
const ordering = ref(false);
const orderError = ref('');
const orderDone = ref(null);

let abort = null;

const availableModes = computed(() => [
  { id: 'avion', label: 'Avion', icon: 'ri-flight-takeoff-line', on: options.value.modes.avion },
  { id: 'bateau', label: 'Bateau', icon: 'ri-ship-line', on: options.value.modes.bateau },
].filter((m) => m.on));

function ar(value) {
  return `${Math.round(Number(value) || 0).toLocaleString('fr-FR')} Ar`;
}

function revokePreview() {
  if (previewUrl.value.startsWith('blob:')) URL.revokeObjectURL(previewUrl.value);
}

async function onFile(event) {
  const file = event.target.files?.[0];
  event.target.value = '';
  if (!file) return;
  formError.value = '';
  preparing.value = true;
  try {
    const { prepareImageForSearch } = await import('../utils/imageSearchPrepare');
    const prepared = await prepareImageForSearch(file);
    revokePreview();
    imageFile.value = prepared.file;
    previewUrl.value = prepared.previewUrl;
  } catch (e) {
    imageFile.value = file;
    revokePreview();
    previewUrl.value = URL.createObjectURL(file);
  } finally {
    preparing.value = false;
  }
}

function clearImage() {
  revokePreview();
  imageFile.value = null;
  previewUrl.value = '';
}

function clampQty() {
  quantity.value = Math.min(20, Math.max(1, parseInt(quantity.value, 10) || 1));
}

async function runSearch() {
  clampQty();
  if (!imageFile.value && text.value.trim().length < 2) {
    formError.value = 'Ajoutez une photo ou décrivez le produit.';
    return;
  }
  formError.value = '';
  abort?.abort();
  abort = new AbortController();
  searching.value = true;
  try {
    const { data } = await publicFindSearch({
      file: imageFile.value,
      text: text.value.trim(),
      quantity: quantity.value,
      mode: mode.value,
      signal: abort.signal,
    });
    rows.value = data.rows || [];
    understood.value = data.understood || '';
    emptyMessage.value = data.message || 'Aucun produit trouvé.';
    if (data.options) options.value = data.options;
    searched.value = true;
  } catch (e) {
    if (e?.name === 'CanceledError') return;
    formError.value = getApiErrorMessage(e, 'Recherche impossible, réessayez.');
  } finally {
    searching.value = false;
  }
}

async function refreshPrices() {
  clampQty();
  await Promise.all(rows.value.map(async (row) => {
    try {
      const { data } = await publicFindPrice(row.nid, quantity.value, mode.value);
      row.price = data.price;
    } catch {
      // Garde l'ancien prix.
    }
  }));
}

function setMode(id) {
  if (mode.value === id) return;
  mode.value = id;
  if (rows.value.length) refreshPrices();
}

let qtyTimer = null;
function onQtyChange() {
  clearTimeout(qtyTimer);
  qtyTimer = setTimeout(() => rows.value.length && refreshPrices(), 400);
}

function openBuy(row) {
  buyRow.value = row;
  orderError.value = '';
  orderDone.value = null;
}

function closeBuy() {
  buyRow.value = null;
}

async function submitOrder() {
  orderError.value = '';
  ordering.value = true;
  try {
    const { data } = await publicFindOrder({
      nid: buyRow.value.nid,
      quantity: buyRow.value.price.quantity,
      mode: buyRow.value.price.mode || mode.value,
      ...buyer.value,
    });
    orderDone.value = data;
  } catch (e) {
    orderError.value = getApiErrorMessage(e, 'Envoi impossible, réessayez.');
  } finally {
    ordering.value = false;
  }
}

watch(quantity, onQtyChange);

onMounted(() => {
  document.title = 'Trouver mon produit – e-roso';
});

onUnmounted(() => {
  abort?.abort();
  clearTimeout(qtyTimer);
  revokePreview();
});
</script>
