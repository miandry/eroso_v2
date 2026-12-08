<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 w-full bg-white shadow-sm z-40 lg:ml-64">
      <div class="flex items-center gap-3 px-4 py-3">
        <button @click="uiStore.toggleSidebar" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden">
          <i class="ri-menu-2-line ri-lg"></i>
        </button>
        <router-link to="/settings" class="text-gray-500"><i class="ri-arrow-left-line"></i></router-link>
        <h1 class="text-lg font-semibold text-gray-900">Prix page publique</h1>
        <a href="/trouver" target="_blank" class="ml-auto text-sm text-blue-600 font-semibold">Voir la page <i class="ri-external-link-line"></i></a>
      </div>
    </nav>

    <main class="pt-16 pb-24 px-4 lg:ml-64 max-w-4xl space-y-5">
      <div v-if="loading" class="py-16 text-center text-gray-500">Chargement…</div>

      <template v-else>
        <p v-if="message" :class="['rounded-xl px-4 py-2 text-sm', messageError ? 'bg-red-50 text-red-700' : 'bg-green-50 text-green-700']">{{ message }}</p>

        <!-- Tarifs -->
        <section class="bg-white rounded-2xl border border-gray-200 p-4 space-y-4">
          <h2 class="font-bold text-gray-900">Tarifs</h2>
          <div class="grid sm:grid-cols-3 gap-3">
            <label class="text-sm">
              <span class="text-gray-600">Livraison Tana (Ar, par commande)</span>
              <input v-model.number="form.livraison_tana" type="number" min="0" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
            <label class="text-sm">
              <span class="text-gray-600">Avion : prix par kg (Ar)</span>
              <input v-model.number="form.avion_prix_kg" type="number" min="0" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
            <label class="text-sm">
              <span class="text-gray-600">Bateau : prix par m³ (Ar)</span>
              <input v-model.number="form.bateau_prix_m3" type="number" min="0" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
          </div>
          <p class="text-xs text-gray-500">Un tarif à 0 désactive ce mode de transport sur la page publique.</p>
        </section>

        <!-- Pourcentage -->
        <section class="bg-white rounded-2xl border border-gray-200 p-4 space-y-3">
          <h2 class="font-bold text-gray-900">Pourcentage</h2>
          <div class="grid sm:grid-cols-2 gap-3">
            <label class="text-sm">
              <span class="text-gray-600">Nom affiché au client</span>
              <input v-model="form.pourcentage_label" maxlength="60" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
            <label class="text-sm">
              <span class="text-gray-600">Pourcentage (% du prix de vente)</span>
              <input v-model.number="form.pourcentage" type="number" min="0" max="100" step="0.1" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
          </div>
          <div class="flex flex-wrap gap-4 text-sm">
            <label class="flex items-center gap-2"><input v-model="form.pourcentage_commande" type="checkbox"> Produits sur commande</label>
            <label class="flex items-center gap-2"><input v-model="form.pourcentage_boutique" type="checkbox"> Produits boutique</label>
          </div>
        </section>

        <!-- Sécurité -->
        <section class="bg-white rounded-2xl border border-gray-200 p-4 space-y-3">
          <h2 class="font-bold text-gray-900">Limites (anti-abus)</h2>
          <div class="grid sm:grid-cols-3 gap-3">
            <label class="text-sm">
              <span class="text-gray-600">Recherches / heure / visiteur</span>
              <input v-model.number="form.search_per_hour" type="number" min="1" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
            <label class="text-sm">
              <span class="text-gray-600">Demandes d'achat / heure / visiteur</span>
              <input v-model.number="form.orders_per_hour" type="number" min="1" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
            <label class="text-sm">
              <span class="text-gray-600">Appels IA max / jour (0 = illimité)</span>
              <input v-model.number="form.ai_daily_max" type="number" min="0" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
          </div>
          <p class="text-xs text-gray-500">Appels IA utilisés aujourd'hui : <span class="font-semibold">{{ aiToday }}</span> (une recherche ≈ 2 appels).</p>
        </section>

        <button type="button" :disabled="saving" class="w-full sm:w-auto rounded-xl bg-blue-600 text-white font-semibold px-6 py-2.5 disabled:opacity-60" @click="save">
          {{ saving ? 'Enregistrement…' : 'Enregistrer' }}
        </button>

        <!-- Estimations par catégorie -->
        <section class="bg-white rounded-2xl border border-gray-200 p-4 space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h2 class="font-bold text-gray-900">Poids et volume par catégorie</h2>
              <p class="text-xs text-gray-500">Pour UN article emballé. Sert au transport des produits sur commande. Sans valeur : « transport sur devis ».</p>
            </div>
            <button
              type="button"
              :disabled="estimating || !selected.length"
              class="rounded-xl bg-purple-600 text-white text-sm font-semibold px-4 py-2 disabled:opacity-50 flex items-center gap-2"
              @click="estimate"
            >
              <span v-if="estimating" class="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin"></span>
              <i v-else class="ri-sparkling-2-line"></i>
              Estimer avec l'IA ({{ selected.length }})
            </button>
          </div>
          <div class="flex gap-3 text-xs">
            <button type="button" class="text-blue-600" @click="selectMissing">Sélectionner les catégories sans valeur</button>
            <button type="button" class="text-gray-500" @click="selected = []">Tout désélectionner</button>
          </div>
          <p class="text-[11px] text-gray-400">L'IA traite 10 catégories maximum à la fois.</p>

          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead>
                <tr class="text-left text-xs text-gray-500 border-b">
                  <th class="py-2 pr-2"></th>
                  <th class="py-2 pr-2">Catégorie</th>
                  <th class="py-2 pr-2">Produits s/c</th>
                  <th class="py-2 pr-2">Poids (kg)</th>
                  <th class="py-2 pr-2">Volume (m³)</th>
                  <th class="py-2 pr-2">Source</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="cat in categories" :key="cat.tid" class="border-b last:border-0 align-top">
                  <td class="py-2 pr-2"><input v-model="selected" type="checkbox" :value="cat.tid" :disabled="!selected.includes(cat.tid) && selected.length >= 10"></td>
                  <td class="py-2 pr-2">
                    <p class="font-medium text-gray-900">{{ cat.title }}</p>
                    <p v-if="cat.note" class="text-[11px] text-gray-500 max-w-xs">{{ cat.note }}</p>
                  </td>
                  <td class="py-2 pr-2 text-gray-500">{{ cat.products_sur_commande }}</td>
                  <td class="py-2 pr-2"><input v-model.number="cat.poids_kg" type="number" min="0" step="0.01" class="w-24 rounded-lg border border-gray-300 px-2 py-1"></td>
                  <td class="py-2 pr-2"><input v-model.number="cat.volume_m3" type="number" min="0" step="0.0001" class="w-28 rounded-lg border border-gray-300 px-2 py-1"></td>
                  <td class="py-2 pr-2">
                    <span v-if="cat.source" :class="['text-[10px] font-semibold px-2 py-0.5 rounded-full', cat.source === 'ia' ? 'bg-purple-100 text-purple-700' : 'bg-gray-100 text-gray-600']">
                      {{ cat.source === 'ia' ? 'IA' : 'Manuel' }}
                    </span>
                    <p v-if="cat.updated" class="text-[10px] text-gray-400 mt-0.5">{{ cat.updated }}</p>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <button type="button" :disabled="saving" class="rounded-xl bg-blue-600 text-white font-semibold px-5 py-2 text-sm disabled:opacity-60" @click="save">
            Enregistrer les valeurs
          </button>
        </section>
      </template>
    </main>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { useUIStore } from '../stores/useUIStore';
import {
  getPublicPricingSettings,
  savePublicPricingSettings,
  estimateCategoryTransport,
  getApiErrorMessage,
} from '../services/api';

const uiStore = useUIStore();
const loading = ref(true);
const saving = ref(false);
const estimating = ref(false);
const message = ref('');
const messageError = ref(false);
const form = ref({});
const categories = ref([]);
const selected = ref([]);
const aiToday = ref(0);

function apply(data) {
  if (data.settings) form.value = { ...data.settings };
  if (data.categories) categories.value = data.categories;
  if (data.ai_today !== undefined) aiToday.value = data.ai_today;
}

function notify(text, isError = false) {
  message.value = text;
  messageError.value = isError;
}

async function load() {
  loading.value = true;
  try {
    const { data } = await getPublicPricingSettings();
    apply(data);
  } catch (e) {
    notify(getApiErrorMessage(e, 'Chargement impossible.'), true);
  } finally {
    loading.value = false;
  }
}

async function save() {
  saving.value = true;
  try {
    const { data } = await savePublicPricingSettings({
      ...form.value,
      categories: categories.value
        .filter((c) => c.poids_kg !== null || c.volume_m3 !== null)
        .map((c) => ({ tid: c.tid, poids_kg: c.poids_kg || 0, volume_m3: c.volume_m3 || 0, note: c.note })),
    });
    apply(data);
    notify('Réglages enregistrés.');
  } catch (e) {
    notify(getApiErrorMessage(e, 'Enregistrement impossible.'), true);
  } finally {
    saving.value = false;
  }
}

function selectMissing() {
  selected.value = categories.value
    .filter((c) => !c.poids_kg && !c.volume_m3)
    .sort((a, b) => b.products_sur_commande - a.products_sur_commande)
    .slice(0, 10)
    .map((c) => c.tid);
}

async function estimate() {
  estimating.value = true;
  try {
    const { data } = await estimateCategoryTransport(selected.value);
    apply(data);
    selected.value = [];
    notify(data.message || 'Estimation terminée.');
  } catch (e) {
    notify(getApiErrorMessage(e, 'Estimation impossible.'), true);
  } finally {
    estimating.value = false;
  }
}

onMounted(load);
</script>
