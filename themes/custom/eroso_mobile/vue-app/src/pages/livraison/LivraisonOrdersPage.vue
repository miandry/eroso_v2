<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 left-0 right-0 lg:left-64 bg-white shadow-sm z-40 border-b border-sky-100">
      <div class="flex items-center justify-between gap-2 px-4 py-3">
        <div class="flex items-center gap-2 min-w-0">
          <button type="button" class="p-1 -ml-1 text-gray-600 cursor-pointer lg:hidden" @click="uiStore.toggleSidebar">
            <i class="ri-menu-2-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900 truncate leading-tight">
            {{ view === 'historique' ? 'Livraisons' : 'Commandes' }}
            <span class="text-gray-400">({{ view === 'historique' ? histTotal : total }})</span>
          </h1>
        </div>
        <button
          type="button"
          :disabled="loading"
          class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-50 shrink-0"
          title="Actualiser"
          @click="refresh"
        >
          <i :class="['ri-refresh-line text-lg', loading ? 'animate-spin' : '']"></i>
        </button>
      </div>
      <div class="flex gap-2 px-4 pb-3">
        <button
          v-for="v in views"
          :key="v.id"
          type="button"
          :class="[
            'px-3 py-1.5 rounded-full text-xs font-bold transition-colors',
            view === v.id ? 'bg-sky-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200',
          ]"
          @click="setView(v.id)"
        >
          <i :class="v.icon"></i> {{ v.label }}
        </button>
      </div>
    </nav>

    <!-- Commandes -->
    <main v-if="view === 'commandes'" class="pt-28 pb-32 px-4 lg:ml-64 max-w-3xl">
      <div class="relative mb-3">
        <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
        <input
          v-model="searchQuery"
          type="search"
          placeholder="Commande, client, notes, produit ou SKU…"
          class="w-full pl-9 pr-4 py-2.5 border border-gray-200 rounded-xl text-base sm:text-sm text-gray-800 bg-white focus:outline-none focus:ring-2 focus:ring-sky-200"
        />
      </div>

      <div class="flex flex-wrap items-center gap-2 mb-3">
        <div class="inline-flex rounded-xl bg-gray-100 p-1">
          <button
            v-for="t in tabs"
            :key="t.id"
            type="button"
            :class="[
              'px-3 py-1.5 rounded-lg text-sm font-semibold transition-colors',
              tab === t.id ? 'bg-white shadow-sm ' + t.activeText : 'text-gray-500 hover:text-gray-700',
            ]"
            @click="setTab(t.id)"
          >
            {{ t.label }}
            <span class="text-xs font-normal text-gray-400">{{ counts[t.id] ?? '' }}</span>
          </button>
        </div>
        <select
          v-model="statusFilter"
          aria-label="Filtrer par statut"
          class="border border-gray-200 rounded-xl px-3 py-2 text-sm bg-white text-gray-700"
          @change="fetchRows(false)"
        >
          <option value="">Tous les statuts</option>
          <option value="etape:a_envoyer">À envoyer</option>
          <option value="etape:en_cours">Chez le livreur</option>
          <option v-for="(label, value) in statusOptions" :key="value" :value="value">{{ label }}</option>
          <option value="sans_statut">Sans statut</option>
        </select>
        <div class="ml-auto flex items-center gap-3">
          <button
            v-if="selectedCount"
            type="button"
            :class="[
              'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-sm font-semibold border transition-colors',
              showSelectedOnly
                ? 'bg-sky-600 border-sky-600 text-white hover:bg-sky-700'
                : 'bg-white border-sky-300 text-sky-700 hover:bg-sky-50',
            ]"
            :aria-pressed="showSelectedOnly"
            @click="showSelectedOnly = !showSelectedOnly"
          >
            <i :class="showSelectedOnly ? 'ri-list-check' : 'ri-checkbox-multiple-line'"></i>
            {{ showSelectedOnly ? 'Retour à la liste' : `Afficher la sélection (${selectedCount})` }}
          </button>
          <label v-if="selectableRows.length" class="flex items-center gap-2 text-sm text-gray-600 cursor-pointer select-none">
            <input type="checkbox" class="w-4 h-4 accent-sky-600" :checked="allVisibleSelected" @change="toggleAllVisible" />
            Tout sélectionner
          </label>
        </div>
      </div>

      <div v-if="notice" class="bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-xl p-3 text-sm mb-3 flex items-start gap-2">
        <i class="ri-checkbox-circle-line text-lg leading-5"></i>
        <span class="flex-1">{{ notice }}</span>
        <button type="button" class="text-emerald-600" @click="notice = ''"><i class="ri-close-line"></i></button>
      </div>

      <div class="space-y-3">
        <div v-if="error" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-sm whitespace-pre-line">{{ error }}</div>

        <div v-if="loading" class="py-12 text-center text-gray-400">
          <i class="ri-loader-4-line animate-spin text-3xl"></i>
        </div>

        <div v-if="showSelectedOnly" class="bg-sky-50 border border-sky-200 text-sky-800 rounded-xl px-3 py-2 text-sm flex items-center gap-2">
          <i class="ri-filter-3-line"></i>
          <span class="flex-1">Affichage des {{ selectedCount }} commande(s) sélectionnée(s)</span>
          <button type="button" class="text-xs font-semibold hover:underline" @click="showSelectedOnly = false">Retour à la liste</button>
        </div>

        <p v-else-if="!rows.length && !error && !loading" class="py-12 text-center text-sm text-gray-400">Aucune commande.</p>

        <article
          v-for="row in displayedRows"
          :key="keyOf(row)"
          :class="[
            'bg-white border rounded-2xl shadow-sm p-4 flex gap-3',
            isSelectable(row) && 'cursor-pointer',
            isSelected(row) ? 'border-sky-400 ring-2 ring-sky-100' : 'border-gray-100 hover:border-sky-200',
          ]"
          @click="toggleRow(row)"
        >
          <label v-if="isSelectable(row)" class="pt-0.5 -m-2 p-2 shrink-0 cursor-pointer" @click.stop>
            <input type="checkbox" class="w-5 h-5 accent-sky-600" :checked="isSelected(row)" @change="toggleRow(row)" />
          </label>
          <div class="min-w-0 flex-1">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0 flex-1">
                <span
                  :class="[
                    'inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wide',
                    row.space === 'boutique' ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700',
                  ]"
                >
                  {{ row.space === 'boutique' ? 'Boutique' : 'Sur commande' }}
                </span>
                <p class="text-sm font-bold text-gray-900 leading-snug break-words mt-1">
                  {{ orderClientLabel(row) }}
                </p>
                <p v-if="orderDateLabel(row)" class="text-[11px] text-gray-500">{{ orderDateLabel(row) }}</p>
              </div>
              <span class="shrink-0 text-[10px] text-gray-400 pt-0.5">#{{ row.nid }}</span>
            </div>
            <div class="flex items-center justify-between gap-2 mt-1">
              <div>
                <p class="text-xs text-gray-600">Avance payée · {{ formatPrice(row.avance) }} Ar</p>
                <p class="text-xs text-gray-600">Reste à payer <strong class="text-lg font-black text-sky-700">{{ formatPrice(remainingAmount(row)) }} Ar</strong></p>
              </div>
              <span :class="['text-xs font-semibold px-2 py-0.5 rounded-lg', statusClass(row)]">{{ statusLabel(row) }}</span>
            </div>
            <p v-if="row.client_name" class="text-xs text-gray-600 flex items-center gap-1 mt-1">
              <i class="ri-user-line text-gray-400"></i><span class="break-words">{{ row.client_name }}</span>
            </p>
            <p v-if="row.notes" class="text-xs text-gray-500 mt-0.5 line-clamp-3 break-words whitespace-pre-line">{{ row.notes }}</p>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-1 text-[11px] text-gray-400">
              <span>Modifiée le {{ formatDateTime(row.changed ?? row.created) }}</span>
              <span v-if="row.livraison" class="text-sky-700 font-semibold">
                <i class="ri-truck-line"></i> {{ row.livraison.livreur_nom }}
                <template v-if="row.livraison.livreur_telephone"> · {{ row.livraison.livreur_telephone }}</template>
              </span>
              <router-link
                :to="`/livraison/voir/${row.space}/${row.nid}`"
                class="text-sky-700 font-semibold hover:underline"
                @click.stop
              >
                <i class="ri-eye-line"></i> Voir
              </router-link>
              <button
                type="button"
                class="px-2 py-0.5 rounded-md bg-fuchsia-50 text-fuchsia-700 font-bold hover:bg-fuchsia-100"
                @click.stop="labelNid = row.nid"
              >
                <i class="ri-price-tag-3-line"></i> Prêt
              </button>
            </div>
          </div>
        </article>

        <div v-if="hasMore && !loading && !showSelectedOnly" class="text-center">
          <button
            type="button"
            class="px-4 py-2 rounded-lg text-sm font-semibold text-sky-700 hover:bg-sky-50 disabled:opacity-50"
            :disabled="loadingMore"
            @click="fetchRows(true)"
          >
            <i v-if="loadingMore" class="ri-loader-4-line animate-spin mr-1"></i>
            Charger plus
          </button>
        </div>
      </div>
    </main>

    <!-- Historique des livraisons -->
    <main v-else class="pt-28 pb-24 px-4 lg:ml-64 max-w-3xl">
      <div class="relative mb-3">
        <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
        <input
          v-model="histSearch"
          type="search"
          placeholder="Livreur, téléphone, produit, client / info, n°…"
          class="w-full pl-9 pr-4 py-2.5 border border-gray-200 rounded-xl text-base sm:text-sm text-gray-800 bg-white focus:outline-none focus:ring-2 focus:ring-sky-200"
        />
      </div>
      <div v-if="histError" class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-sm mb-3">{{ histError }}</div>
      <div v-if="loading && !history.length" class="py-12 text-center text-gray-400">
        <i class="ri-loader-4-line animate-spin text-3xl"></i>
      </div>
      <p v-else-if="!history.length" class="py-12 text-center text-sm text-gray-400">{{ histSearchParam() ? 'Aucune livraison pour cette recherche.' : 'Aucune livraison enregistrée.' }}</p>
      <div class="space-y-3">
        <article v-for="l in history" :key="l.nid" class="bg-white border border-sky-100 rounded-2xl shadow-sm p-4 cursor-pointer hover:border-sky-300" @click="router.push(`/livraison/livraisons/${l.nid}`)">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="text-sm font-bold text-gray-900 flex items-center gap-1">
                <i class="ri-truck-line text-sky-600"></i>
                <router-link v-if="l.livreur_id" :to="`/livraison/livreurs/${l.livreur_id}`" class="hover:underline" @click.stop>{{ l.livreur_nom || '—' }}</router-link>
                <span v-else>{{ l.livreur_nom || '—' }}</span>
              </p>
              <p v-if="l.livreur_telephone" class="text-xs text-gray-600 mt-0.5">
                <i class="ri-phone-line text-gray-400"></i>
                <a :href="`tel:${l.livreur_telephone}`" class="hover:underline">{{ l.livreur_telephone }}</a>
              </p>
            </div>
            <div class="text-right shrink-0">
              <p class="text-xs text-gray-600">Reste à payer <strong class="text-sm font-black text-sky-700">{{ formatPrice(sumRemaining(l.orders)) }} Ar</strong></p>
              <p class="text-[11px] text-gray-500">{{ l.nombre_colis }} colis · {{ l.orders_count }} commande(s)</p>
              <p v-if="l.date_livraison" class="text-xs font-semibold text-gray-800 mt-0.5"><i class="ri-calendar-line text-sky-600"></i> Livraison {{ ymdToFr(l.date_livraison) }}</p>
            </div>
          </div>
          <p v-if="l.notes" class="text-xs text-gray-600 mt-2 bg-gray-50 rounded-lg p-2 whitespace-pre-line">{{ l.notes }}</p>
          <ul class="mt-2 space-y-1">
            <li v-for="o in l.orders" :key="o.space + o.nid" class="text-[11px] text-gray-700 flex items-center gap-2">
              <span :class="['px-1.5 py-0.5 rounded text-[9px] font-bold uppercase', o.space === 'boutique' ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700']">
                {{ o.space === 'boutique' ? 'B' : 'C' }}
              </span>
              <span class="truncate flex-1">#{{ o.nid }} · {{ orderClientLabel(o) }} <span class="text-gray-400">{{ orderDateLabel(o) }}</span></span>
              <span :class="['shrink-0 px-1.5 py-0.5 rounded text-[10px] font-semibold', statusClass(o)]">{{ statusLabel(o) }}</span>
              <span class="tabular-nums text-gray-600 shrink-0 text-right">
                <span class="block">Avance payée · {{ formatPrice(o.avance) }} Ar</span>
                <span>Reste à payer <strong class="text-sky-700">{{ formatPrice(remainingAmount(o)) }} Ar</strong></span>
              </span>
            </li>
          </ul>
          <p class="text-[10px] text-gray-400 mt-2">
            {{ formatDateTime(l.created) }}<template v-if="l.author"> · par {{ l.author }}</template> · #{{ l.nid }}
            <span class="float-right text-sky-700 font-semibold">Voir / modifier <i class="ri-arrow-right-s-line"></i></span>
          </p>
        </article>
        <div v-if="history.length < histTotal" class="text-center">
          <button
            type="button"
            class="px-4 py-2 rounded-lg text-sm font-semibold text-sky-700 hover:bg-sky-50 disabled:opacity-50"
            :disabled="loadingMore"
            @click="fetchHistory(true)"
          >
            <i v-if="loadingMore" class="ri-loader-4-line animate-spin mr-1"></i>
            Charger plus
          </button>
        </div>
      </div>
    </main>

    <!-- Barre de sélection -->
    <div v-if="view === 'commandes' && selectedCount" class="fixed bottom-4 left-0 right-0 z-40 px-4 lg:pl-72 pointer-events-none">
      <div class="max-w-3xl mx-auto lg:mx-0 bg-gray-900 text-white rounded-2xl shadow-lg px-4 py-3 flex items-center gap-3 pointer-events-auto">
        <i class="ri-truck-line text-xl text-sky-400"></i>
        <div class="flex-1 min-w-0 text-sm">
          <span class="font-bold">{{ selectedCount }}</span> sélectionnée(s)
          <span class="text-gray-400 text-xs block sm:inline sm:ml-1">
            {{ selectedBoutique.length }} boutique · {{ selectedCommande.length }} sur commande
          </span>
        </div>
        <button type="button" class="px-3 py-2 rounded-lg text-sm text-gray-300 hover:bg-gray-800" @click="clearSelection">Vider</button>
        <button
          v-if="canEdit"
          type="button"
          class="px-4 py-2 rounded-lg bg-sky-500 text-white text-sm font-bold hover:bg-sky-400 text-left leading-tight disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:bg-sky-500"
          :disabled="!dispatchItems.length"
          :title="dispatchItems.length ? '' : 'Aucune commande « à envoyer » dans la sélection'"
          @click="openForm"
        >
          Envoyer au livreur
          <span class="block text-xs font-semibold text-sky-50">{{ formatPrice(selectedTotal) }} Ar</span>
        </button>
      </div>
    </div>

    <EtiquetteModal v-if="labelNid" :order-nid="labelNid" @close="labelNid = null" />

    <!-- Formulaire livreur -->
    <div v-if="formOpen" class="fixed inset-0 z-[60] bg-black/40 flex items-end sm:items-center justify-center" @click.self="closeForm">
      <div class="bg-white w-full sm:max-w-lg rounded-t-2xl sm:rounded-2xl shadow-xl max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between px-5 pt-4 pb-2">
          <h2 class="text-base font-bold text-gray-900">Livraison de {{ dispatchItems.length }} commande(s)</h2>
          <button type="button" class="p-1 text-gray-400 hover:text-gray-600" :disabled="saving" @click="closeForm">
            <i class="ri-close-line text-xl"></i>
          </button>
        </div>
        <div class="mx-5 mb-2 rounded-xl bg-sky-50 border border-sky-100 px-4 py-3">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-sky-800 uppercase tracking-wide">Reste à payer</span>
            <span class="text-xl font-black text-sky-700">{{ formatPrice(dispatchTotal) }} Ar</span>
          </div>
          <p class="text-xs text-gray-500 mt-1">
            Les commandes « à envoyer » passeront en <b>Envoi livreur</b> (boutique) / <b>En livraison</b> (sur commande).
          </p>
        </div>
        <div v-if="movedItems.length" class="mx-5 mb-2 rounded-xl bg-orange-50 border border-orange-200 px-4 py-3 text-xs text-orange-800">
          <p class="font-semibold">
            {{ movedItems.length }} commande(s) déjà chez un livreur : elles seront retirées de leur livraison actuelle et confiées à ce livreur.
          </p>
          <ul class="mt-1 space-y-0.5">
            <li v-for="r in movedItems.slice(0, 8)" :key="keyOf(r)">
              #{{ r.nid }} · {{ statusLabel(r) }} · {{ r.livraison?.livreur_nom || 'livreur' }}
            </li>
            <li v-if="movedItems.length > 8">… et {{ movedItems.length - 8 }} autre(s)</li>
          </ul>
        </div>
        <div v-if="keptStatusItems.length" class="mx-5 mb-2 rounded-xl bg-amber-50 border border-amber-200 px-4 py-3 text-xs text-amber-800">
          <p class="font-semibold">
            {{ keptStatusItems.length }} commande(s) ne sont pas « à envoyer » : elles seront ajoutées à la livraison sans changer de statut.
          </p>
          <ul class="mt-1 space-y-0.5">
            <li v-for="r in keptStatusItems.slice(0, 8)" :key="keyOf(r)">#{{ r.nid }} · {{ statusLabel(r) }}</li>
            <li v-if="keptStatusItems.length > 8">… et {{ keptStatusItems.length - 8 }} autre(s)</li>
          </ul>
        </div>

        <div class="px-5 py-4 space-y-4">
          <label class="block">
            <span class="text-xs font-semibold text-gray-600">Livreur *</span>
            <select
              v-model="form.livreur_id"
              class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm bg-white"
              @change="onLivreurChange"
            >
              <option value="">— Choisir un livreur —</option>
              <option v-for="l in livreurs" :key="l.nid" :value="String(l.nid)">
                {{ l.nom }}{{ l.telephone ? ` · ${l.telephone}` : '' }}{{ l.en_cours_commandes ? ` (${l.en_cours_commandes} en cours)` : '' }}
              </option>
              <option value="new">+ Nouveau livreur…</option>
            </select>
            <router-link to="/livraison/livreurs" class="text-[11px] text-sky-700 hover:underline mt-1 inline-block">Gérer les livreurs</router-link>
          </label>
          <template v-if="form.livreur_id === 'new'">
            <label class="block">
              <span class="text-xs font-semibold text-gray-600">Nom du nouveau livreur *</span>
              <input v-model="form.livreur_nom" type="text" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm" />
            </label>
            <label class="block">
              <span class="text-xs font-semibold text-gray-600">Téléphone</span>
              <input v-model="form.livreur_telephone" type="tel" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm" />
            </label>
          </template>
          <p v-else-if="form.livreur_telephone" class="text-xs text-gray-600 -mt-2">
            <i class="ri-phone-line text-gray-400"></i> {{ form.livreur_telephone }}
          </p>
          <label class="block">
            <span class="text-xs font-semibold text-gray-600">Date de livraison *</span>
            <input v-model="form.date_livraison" type="date" required class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm" />
          </label>
          <label class="block">
            <span class="text-xs font-semibold text-gray-600">Nombre de colis</span>
            <input v-model.number="form.nombre_colis" type="number" min="0" step="1" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2.5 text-base sm:text-sm" />
          </label>
          <label class="block">
            <span class="text-xs font-semibold text-gray-600">Notes</span>
            <textarea v-model="form.notes" rows="3" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-base sm:text-sm"></textarea>
          </label>

          <div v-if="formError" class="bg-red-50 border border-red-200 text-red-700 rounded-lg p-2 text-xs whitespace-pre-line">{{ formError }}</div>
        </div>

        <div class="px-5 pb-5 flex gap-2">
          <button type="button" class="flex-1 px-4 py-2.5 rounded-lg border border-gray-200 text-sm font-semibold text-gray-700" :disabled="saving" @click="closeForm">
            Annuler
          </button>
          <button
            type="button"
            class="flex-1 px-4 py-2.5 rounded-lg bg-sky-600 text-white text-sm font-semibold hover:bg-sky-700 disabled:opacity-50"
            :disabled="saving || !livreurReady || !form.date_livraison"
            @click="saveForm"
          >
            <i v-if="saving" class="ri-loader-4-line animate-spin mr-1"></i>
            {{ saving ? 'Enregistrement…' : 'Valider la livraison' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useUIStore } from '../../stores/useUIStore';
import { getLivraisonOrders, createLivraison, getLivraisonList, getLivreurs } from '../../services/api';
import { STATUS_LABELS as COMMANDE_STATUS_LABELS } from '../eroso_commande/orderCommandeShared';
import { getUserRoles, isOrderPaid, orderClientLabel, orderDateLabel, remainingAmount, todayYmd, ymdToFr } from './livraisonShared';
import EtiquetteModal from './EtiquetteModal.vue';

// Route : /livraison/commandes?space=total|boutique|commande&etape=a_envoyer|en_cours&statut=valeur_machine&vue=historique
const route = useRoute();
const router = useRouter();
const uiStore = useUIStore();

const PAGE_SIZE = 30;
const views = [
  { id: 'commandes', label: 'Commandes', icon: 'ri-file-list-3-line' },
  { id: 'historique', label: 'Livraisons', icon: 'ri-history-line' },
];
const tabs = [
  { id: 'total', label: 'Tout', activeText: 'text-sky-700' },
  { id: 'boutique', label: 'Boutique', activeText: 'text-emerald-700' },
  { id: 'commande', label: 'Sur commande', activeText: 'text-indigo-700' },
];
const BOUTIQUE_STATUS_LABELS = {
  sortie: 'Sortie',
  avance_payer: 'Avance payée',
  envoi_livreur: 'Envoi livreur',
  livre_np: 'Livré non payé',
  livre_p: 'Livré payé',
  annuler: 'Annulé',
};

const roles = getUserRoles();
const canEdit = roles.includes('administrator') || roles.includes('content_editor');

const q = route.query;
const view = ref(q.vue === 'historique' ? 'historique' : 'commandes');
const tab = ref(tabs.some((t) => t.id === q.space) ? q.space : 'total');
const allStatusLabels = { ...COMMANDE_STATUS_LABELS, ...BOUTIQUE_STATUS_LABELS };
const statusFilter = ref('');
if (q.statut === 'sans_statut' || (typeof q.statut === 'string' && Object.hasOwn(allStatusLabels, q.statut))) {
  statusFilter.value = q.statut;
} else if (q.etape === 'a_envoyer' || q.etape === 'en_cours') {
  statusFilter.value = `etape:${q.etape}`;
}
const statusOptions = computed(() => ({
  total: allStatusLabels,
  boutique: BOUTIQUE_STATUS_LABELS,
  commande: COMMANDE_STATUS_LABELS,
})[tab.value]);
const searchQuery = ref(typeof q.search === 'string' ? q.search : '');

const rows = ref([]);
const total = ref(0);
const counts = ref({});
const page = ref(0);
const loading = ref(false);
const loadingMore = ref(false);
const error = ref('');
const notice = ref('');
let searchTimer = null;
let requestId = 0;

const history = ref([]);
const histTotal = ref(0);
const histPage = ref(0);
const histError = ref('');
const labelNid = ref(null);
const histSearch = ref(typeof q.hsearch === 'string' ? q.hsearch : '');
let histTimer = null;
let histReq = 0;

// Sélection conservée (localStorage, par utilisateur) : elle survit au
// changement de page et au rechargement. Vidée par « Vider » / à la déconnexion.
const SELECTION_KEY = `eroso.livraison.selection.${localStorage.getItem('uid') || localStorage.getItem('username') || 'anon'}`;
function loadStoredSelection() {
  try {
    const list = JSON.parse(localStorage.getItem(SELECTION_KEY) || '[]');
    return new Map((Array.isArray(list) ? list : [])
      .filter((r) => r && r.space && r.nid)
      .map((r) => [`${r.space}-${r.nid}`, r]));
  } catch {
    return new Map();
  }
}
const selected = ref(loadStoredSelection());
watch(selected, (map) => {
  try {
    if (map.size) localStorage.setItem(SELECTION_KEY, JSON.stringify([...map.values()]));
    else localStorage.removeItem(SELECTION_KEY);
  } catch {
    // stockage plein / indisponible : la sélection reste en mémoire.
  }
});
// Met à jour les commandes cochées avec les données fraîches de la liste
// (statut, total…) et décoche celles devenues non cochables (déjà payées).
function syncSelection(list) {
  if (!selected.value.size || !list.length) return;
  let changed = false;
  const next = new Map(selected.value);
  list.forEach((row) => {
    const k = keyOf(row);
    if (!next.has(k)) return;
    changed = true;
    if (isSelectable(row)) next.set(k, row);
    else next.delete(k);
  });
  if (changed) selected.value = next;
}
const formOpen = ref(false);
const saving = ref(false);
const formError = ref('');
const form = reactive({ livreur_id: '', livreur_nom: '', livreur_telephone: '', nombre_colis: 0, notes: '', date_livraison: todayYmd() });

// Livreurs actifs (fiches « livreur » Drupal) pour le formulaire.
const livreurs = ref([]);
async function loadLivreurs() {
  try {
    const res = await getLivreurs({ actifs: 1 });
    livreurs.value = Array.isArray(res.data?.rows) ? res.data.rows : [];
  } catch {
    livreurs.value = [];
  }
}
function onLivreurChange() {
  const l = livreurs.value.find((x) => String(x.nid) === form.livreur_id);
  form.livreur_nom = l ? l.nom : '';
  form.livreur_telephone = l ? l.telephone || '' : '';
}
const livreurReady = computed(() => (form.livreur_id === 'new' ? !!form.livreur_nom.trim() : !!form.livreur_id));

const hasMore = computed(() => rows.value.length < total.value);
const selectedCount = computed(() => selected.value.size);
const selectedItems = computed(() => [...selected.value.values()]);
const selectedBoutique = computed(() => selectedItems.value.filter((r) => r.space === 'boutique'));
const selectedCommande = computed(() => selectedItems.value.filter((r) => r.space === 'commande'));
const selectedTotal = computed(() => sumRemaining(selectedItems.value));
// Tous les statuts sont cochables sauf les commandes déjà payées (Livré payé / Payée reçue).
// À l'envoi, seules les commandes « à envoyer » changent de statut ; les autres sont
// rattachées à la livraison sans changement de statut (comportement du serveur).
const dispatchItems = computed(() => selectedItems.value.filter(isSelectable));
const movedItems = computed(() => dispatchItems.value.filter((r) => r.livraison));
const keptStatusItems = computed(() => dispatchItems.value.filter((r) => !canDispatch(r) && !r.livraison));
const dispatchTotal = computed(() => sumRemaining(dispatchItems.value));
// « Afficher la sélection » : toutes les commandes cochées, hors filtres / recherche.
const showSelectedOnly = ref(false);
const displayedRows = computed(() => (showSelectedOnly.value ? selectedItems.value : rows.value));
watch(selectedCount, (n) => {
  if (!n) showSelectedOnly.value = false;
});
const selectableRows = computed(() => displayedRows.value.filter(isSelectable));
const allVisibleSelected = computed(() => selectableRows.value.length > 0 && selectableRows.value.every(isSelected));

function isSelectable(row) {
  return !isOrderPaid(row);
}

function sumRemaining(rows = []) {
  return rows.reduce((sum, row) => sum + remainingAmount(row), 0);
}

function canDispatch(row) {
  return row.status === (row.space === 'boutique' ? 'sortie' : 'recue_a_mada');
}

function keyOf(row) {
  return `${row.space}-${row.nid}`;
}
function isSelected(row) {
  return selected.value.has(keyOf(row));
}
function toggleRow(row) {
  if (!isSelectable(row)) return;
  const next = new Map(selected.value);
  const k = keyOf(row);
  if (next.has(k)) next.delete(k);
  else next.set(k, row);
  selected.value = next;
}
function toggleAllVisible() {
  const next = new Map(selected.value);
  if (allVisibleSelected.value) selectableRows.value.forEach((r) => next.delete(keyOf(r)));
  else selectableRows.value.forEach((r) => next.set(keyOf(r), r));
  selected.value = next;
}
function clearSelection() {
  selected.value = new Map();
}

function searchParam() {
  const s = searchQuery.value.trim();
  return s.length >= 2 || /^\d$/.test(s) ? s : '';
}

function histSearchParam() {
  const v = histSearch.value.trim();
  return v.length >= 2 ? v : '';
}

function syncUrl() {
  const query = {};
  if (view.value === 'historique') query.vue = 'historique';
  if (tab.value !== 'total') query.space = tab.value;
  if (statusFilter.value.startsWith('etape:')) query.etape = statusFilter.value.slice(6);
  else if (statusFilter.value) query.statut = statusFilter.value;
  if (searchParam()) query.search = searchParam();
  if (view.value === 'historique' && histSearchParam()) query.hsearch = histSearchParam();
  router.replace({ path: route.path, query });
}

async function fetchRows(append = false) {
  if (append && searchTimer !== null) return;
  clearTimeout(searchTimer);
  searchTimer = null;
  const id = ++requestId;
  if (append) loadingMore.value = true;
  else {
    loading.value = true;
    syncUrl();
  }
  error.value = '';
  const nextPage = append ? page.value + 1 : 0;
  try {
    const params = { space: tab.value, etape: 'tous', page: nextPage, limit: PAGE_SIZE };
    if (statusFilter.value.startsWith('etape:')) params.etape = statusFilter.value.slice(6);
    else if (statusFilter.value) params.statut = statusFilter.value;
    if (searchParam()) params.search = searchParam();
    const res = await getLivraisonOrders(params);
    if (id !== requestId) return;
    const list = Array.isArray(res.data?.rows) ? res.data.rows : [];
    rows.value = append ? [...rows.value, ...list] : list;
    syncSelection(list);
    total.value = res.data?.total ?? rows.value.length;
    counts.value = res.data?.counts || {};
    page.value = nextPage;
    if (append && !list.length) total.value = rows.value.length;
  } catch (e) {
    if (id !== requestId) return;
    error.value = e?.response?.data?.message || 'Impossible de charger les commandes.';
    if (!append) rows.value = [];
  } finally {
    if (id === requestId) {
      loading.value = false;
      loadingMore.value = false;
    }
  }
}

async function fetchHistory(append = false) {
  if (append) loadingMore.value = true;
  else {
    loading.value = true;
    syncUrl();
  }
  histError.value = '';
  const nextPage = append ? histPage.value + 1 : 0;
  try {
    const id = ++histReq;
    const params = { page: nextPage, limit: 20 };
    if (histSearchParam()) params.search = histSearchParam();
    const res = await getLivraisonList(params);
    if (id !== histReq) return;
    const list = Array.isArray(res.data?.rows) ? res.data.rows : [];
    history.value = append ? [...history.value, ...list] : list;
    histTotal.value = res.data?.total ?? history.value.length;
    histPage.value = nextPage;
    if (append && !list.length) histTotal.value = history.value.length;
  } catch (e) {
    histError.value = e?.response?.data?.message || 'Impossible de charger les livraisons.';
  } finally {
    loading.value = false;
    loadingMore.value = false;
  }
}

function refresh() {
  if (view.value === 'historique') fetchHistory(false);
  else fetchRows(false);
}

function setView(id) {
  if (view.value === id) return;
  view.value = id;
  refresh();
}

function setTab(id) {
  if (tab.value === id) return;
  tab.value = id;
  if (Object.hasOwn(allStatusLabels, statusFilter.value) && !Object.hasOwn(statusOptions.value, statusFilter.value)) {
    statusFilter.value = '';
  }
  fetchRows(false);
}

function openForm() {
  if (!dispatchItems.value.length) return;
  Object.assign(form, { livreur_id: '', livreur_nom: '', livreur_telephone: '', nombre_colis: dispatchItems.value.length, notes: '', date_livraison: todayYmd() });
  formError.value = '';
  formOpen.value = true;
  loadLivreurs();
}

function closeForm() {
  if (!saving.value) formOpen.value = false;
}

async function saveForm() {
  const nom = form.livreur_nom.trim();
  if (saving.value || !livreurReady.value || !form.date_livraison) return;
  saving.value = true;
  formError.value = '';
  const items = dispatchItems.value.map((r) => ({ space: r.space, nid: r.nid }));
  const sentKeys = new Set(dispatchItems.value.map(keyOf));
  try {
    const res = await createLivraison({
      items,
      livreur_id: form.livreur_id && form.livreur_id !== 'new' ? Number(form.livreur_id) : 0,
      livreur_nom: nom,
      livreur_telephone: form.livreur_telephone.trim(),
      nombre_colis: Number(form.nombre_colis) || 0,
      notes: form.notes.trim(),
      date_livraison: form.date_livraison,
    });
    const data = res.data || {};
    if (!data.livraison) throw new Error(data.message || "Erreur à l'enregistrement.");
    const errs = data.errors || [];
    const failed = new Set(errs.map((e) => `${e.space}-${e.nid}`));
    // Garder cochées les commandes en erreur et celles non envoyées (pas « à envoyer »).
    const next = new Map();
    selectedItems.value.forEach((r) => {
      if (failed.has(keyOf(r)) || !sentKeys.has(keyOf(r))) next.set(keyOf(r), r);
    });
    selected.value = next;
    if (errs.length) {
      formError.value = `Livraison #${data.livraison.nid} créée, mais ${errs.length} commande(s) en erreur :\n${errs.map((e) => `#${e.nid} : ${e.message}`).join('\n')}`;
    } else {
      formOpen.value = false;
      const moved = Array.isArray(data.moved) ? new Set(data.moved.map((m) => m.nid)).size : 0;
      notice.value = `Livraison #${data.livraison.nid} enregistrée : ${items.length} commande(s) confiée(s) à ${nom}.`
        + (moved ? ` ${moved} retirée(s) de leur ancienne livraison.` : '');
    }
    fetchRows(false);
  } catch (e) {
    formError.value = e?.response?.data?.message || e?.message || "Erreur à l'enregistrement.";
  } finally {
    saving.value = false;
  }
}

function statusLabel(row) {
  const labels = row.space === 'boutique' ? BOUTIQUE_STATUS_LABELS : COMMANDE_STATUS_LABELS;
  return labels[row.status] || row.status || 'Sans statut';
}

function statusClass(row) {
  const s = row.status;
  if (s === 'annuler') return 'bg-red-50 text-red-600';
  if (s === 'livre_p' || s === 'payer_recue') return 'bg-emerald-50 text-emerald-700';
  if (s === 'envoi_livreur' || s === 'en_livraison') return 'bg-sky-50 text-sky-700';
  if (s === 'livre_np') return 'bg-amber-50 text-amber-700';
  return 'bg-gray-100 text-gray-600';
}

function formatPrice(value) {
  return Math.round(Number(value) || 0).toLocaleString('fr-FR');
}

function formatDateTime(ts) {
  if (!ts) return '';
  return new Date(Number(ts) * 1000).toLocaleString('fr-FR', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

watch(searchParam, () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    searchTimer = null;
    if (view.value === 'commandes') fetchRows(false);
  }, 400);
});

watch(histSearch, (now, prev) => {
  if (histTimer) clearTimeout(histTimer);
  if (now.trim().length < 2 && (prev || '').trim().length < 2) return;
  histTimer = setTimeout(() => fetchHistory(false), 400);
});

onMounted(refresh);
onUnmounted(() => {
  if (searchTimer) clearTimeout(searchTimer);
  if (histTimer) clearTimeout(histTimer);
});
</script>
