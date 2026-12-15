<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <nav class="fixed top-0 w-full bg-white shadow-sm z-50 lg:ml-64">
      <div class="flex items-center justify-between px-4 py-3">
        <div class="flex items-center space-x-3">
          <button type="button" class="p-1 -ml-1 text-gray-600 cursor-pointer" @click="goBack">
            <i class="ri-arrow-left-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900">Détail commande</h1>
        </div>
        <button
          type="button"
          class="w-8 h-8 flex items-center justify-center text-indigo-600 bg-indigo-50 rounded-lg cursor-pointer"
          :disabled="loading"
          @click="loadOrder"
        >
          <i class="ri-refresh-line" :class="loading ? 'animate-spin' : ''"></i>
        </button>
      </div>
    </nav>

    <main class="pt-16 pb-12 px-3 sm:px-4 sm:pb-24 lg:ml-64">
      <div v-if="loadError" class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
        Impossible de charger cette commande.
      </div>

      <div v-if="loading && !order" class="flex flex-col items-center justify-center py-20 space-y-4">
        <div class="w-12 h-12 border-4 border-indigo-600 border-t-transparent rounded-full animate-spin"></div>
        <p class="text-sm text-gray-500 font-medium">Chargement…</p>
      </div>

      <template v-else-if="order">
        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-3 mb-3 sm:p-4 sm:mb-4">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0 flex-1">
              <p class="text-sm font-bold leading-snug">
                <span
                  :class="[
                    'inline-flex items-center rounded-full px-2.5 py-1 text-xs font-bold tracking-tight',
                    statusPillClass(order.status),
                  ]"
                >
                  {{ statusLabel(order.status) }}
                </span>
              </p>
              <p class="text-[10px] text-gray-400 mt-2">
                <span class="font-mono text-gray-500">#{{ order.nid }}</span>
                · {{ formatDate(order.created) }}
              </p>
              <p v-if="order.title" class="text-xs text-gray-500 mt-1">{{ order.title }}</p>
              <p v-if="order.clientLabel" class="text-xs text-gray-600 mt-3 flex items-center gap-1">
                <i class="ri-user-line text-gray-400"></i>
                {{ order.clientLabel }}
              </p>

              <div class="mt-3">
                <div class="flex items-center justify-between gap-2 mb-1">
                  <span class="text-xs font-bold text-gray-500 uppercase tracking-wide">Notes</span>
                  <button
                    v-if="canEditNotes && !editingNotes"
                    type="button"
                    class="text-xs font-semibold text-indigo-600 hover:text-indigo-800"
                    @click="startEditNotes"
                  >
                    Modifier
                  </button>
                </div>
                <template v-if="!editingNotes">
                  <p
                    v-if="order.infoPreview"
                    class="text-sm text-gray-600 whitespace-pre-wrap bg-gray-50 rounded-xl p-3"
                  >
                    {{ order.infoPreview }}
                  </p>
                  <p v-else class="text-xs text-gray-400 italic">Aucune note.</p>
                </template>
                <div v-else class="space-y-2">
                  <textarea
                    v-model="notesDraft"
                    rows="4"
                    class="w-full text-sm text-gray-800 border border-gray-200 rounded-xl p-3 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                    placeholder="Notes internes…"
                    :disabled="savingNotes"
                  />
                  <div class="flex flex-wrap gap-2">
                    <button
                      type="button"
                      class="px-3 py-1.5 rounded-lg text-xs font-bold bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50"
                      :disabled="savingNotes"
                      @click="saveNotes"
                    >
                      <i v-if="savingNotes" class="ri-loader-4-line animate-spin mr-1"></i>
                      Enregistrer
                    </button>
                    <button
                      type="button"
                      class="px-3 py-1.5 rounded-lg text-xs font-bold bg-gray-100 text-gray-800 hover:bg-gray-200"
                      :disabled="savingNotes"
                      @click="cancelEditNotes"
                    >
                      Annuler
                    </button>
                  </div>
                  <p v-if="notesError" class="text-xs text-red-600">{{ notesError }}</p>
                </div>
              </div>
            </div>
            <div class="text-right shrink-0">
              <p class="text-base font-black text-indigo-600">{{ formatPrice(order.total) }} Ar</p>
              <div class="mt-2 text-[11px] space-y-0.5">
                <template v-if="!editingAvance">
                  <p v-if="order.avance > 0" class="text-green-700 font-semibold">Avance : {{ formatPrice(order.avance) }} Ar</p>
                  <p v-if="order.avance > 0" class="text-orange-600 font-bold">Reste : {{ formatPrice(Math.max(0, Number(order.total || 0) - order.avance)) }} Ar</p>
                  <button
                    v-if="canEditNotes"
                    type="button"
                    class="text-indigo-600 font-semibold hover:text-indigo-800"
                    @click="startEditAvance"
                  >
                    {{ order.avance > 0 ? "Modifier l'avance" : 'Ajouter une avance' }}
                  </button>
                </template>
                <div v-else class="flex flex-col items-end gap-1">
                  <input
                    v-model.number="avanceDraft"
                    type="number"
                    min="0"
                    step="1"
                    inputmode="numeric"
                    class="w-28 px-2 py-1 border border-gray-200 rounded-lg text-xs text-right focus:outline-none focus:ring-2 focus:ring-indigo-500"
                    placeholder="Avance (Ar)"
                    :disabled="savingAvance"
                  >
                  <div class="flex gap-1">
                    <button type="button" class="px-2 py-1 rounded-lg text-[11px] font-bold bg-indigo-600 text-white disabled:opacity-50" :disabled="savingAvance" @click="saveAvance">OK</button>
                    <button type="button" class="px-2 py-1 rounded-lg text-[11px] font-bold bg-gray-100 text-gray-800" :disabled="savingAvance" @click="editingAvance = false">Annuler</button>
                  </div>
                  <p v-if="avanceEditError" class="text-red-600 max-w-[9rem]">{{ avanceEditError }}</p>
                </div>
              </div>
            </div>
          </div>

          <ul
            v-if="order.cartLines && order.cartLines.length > 0"
            class="mt-3 border-t border-gray-100 pt-2 sm:mt-4 sm:pt-4"
          >
            <li
              v-for="(line, idx) in order.cartLines"
              :key="line.nid || idx"
              class="border-b border-gray-100 pb-2 mb-2 sm:pb-3 sm:mb-3 last:border-0 last:pb-0 last:mb-0"
            >
              <div class="flex items-start gap-3">
                <label
                  v-if="canTransferToBoutique && line.nid && isLineTransferable(line)"
                  class="shrink-0 pt-1 cursor-pointer"
                  @click.stop
                >
                  <input
                    type="checkbox"
                    class="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                    :checked="isLineSelected(line)"
                    :aria-label="`Sélectionner ${line.productTitle || line.title}`"
                    :disabled="splitting || transferring"
                    @change="toggleLineSelection(line)"
                  >
                </label>
                <div class="shrink-0 w-10 h-10 sm:w-14 sm:h-14 rounded-lg bg-gray-100 border border-gray-200 overflow-hidden flex items-center justify-center">
                  <img
                    v-if="getLineImage(line)"
                    :src="getLineImage(line)"
                    :alt="line.title"
                    class="w-full h-full object-cover"
                    loading="lazy"
                    @error="onImageError(line)"
                  />
                  <i v-else class="ri-image-2-line text-gray-400 text-xl"></i>
                </div>
                <div class="flex-1 min-w-0 grid grid-cols-[1fr_auto_auto] gap-x-2 gap-y-0.5 items-baseline text-xs text-gray-700">
                  <span class="min-w-0 font-medium leading-snug break-words flex items-center gap-1">
                    <span class="min-w-0 break-words">{{ line.productTitle || line.title }}</span>
                  </span>
                  <span class="tabular-nums text-gray-500 text-right whitespace-nowrap">
                    <form
                      v-if="qtyEditCart != null && qtyEditCart === lineCartNid(line)"
                      class="inline-flex items-center gap-1"
                      @submit.prevent="saveLineQty(line)"
                      @keyup.esc="cancelQtyEdit"
                    >
                      <input
                        v-model="qtyDraft"
                        type="number"
                        min="1"
                        step="1"
                        inputmode="numeric"
                        class="w-14 rounded-md border border-indigo-300 px-1.5 py-0.5 text-base sm:text-xs text-gray-900 text-right focus:outline-none focus:ring-2 focus:ring-indigo-200"
                        :disabled="savingQty"
                        aria-label="Quantité"
                      />
                      <button
                        type="submit"
                        class="rounded-md bg-indigo-600 px-1.5 py-0.5 text-[10px] font-bold text-white hover:bg-indigo-700 disabled:opacity-50"
                        :disabled="savingQty"
                        title="Enregistrer la quantité"
                      >
                        <i v-if="savingQty" class="ri-loader-4-line animate-spin"></i>
                        <template v-else>OK</template>
                      </button>
                      <button
                        type="button"
                        class="rounded-md bg-gray-100 px-1.5 py-0.5 text-[10px] font-bold text-gray-600 hover:bg-gray-200 disabled:opacity-50"
                        :disabled="savingQty"
                        title="Annuler"
                        @click="cancelQtyEdit"
                      >
                        <i class="ri-close-line"></i>
                      </button>
                    </form>
                    <template v-else>
                      {{ line.qty != null ? `×${line.qty}` : '' }}
                      <button
                        v-if="canEditLinePrice && lineCartNid(line)"
                        type="button"
                        class="ml-0.5 inline-flex items-center gap-0.5 rounded-md bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold text-indigo-700 hover:bg-indigo-100 disabled:opacity-50"
                        title="Modifier la quantité"
                        :disabled="savingQty"
                        @click="startQtyEdit(line)"
                      >
                        <i class="ri-pencil-line text-xs"></i>
                        Qté
                      </button>
                    </template>
                  </span>
                  <span class="font-semibold text-gray-900 tabular-nums text-right whitespace-nowrap inline-flex items-center gap-1 justify-end">
                    <template v-if="line.lineTotal != null">{{ formatPrice(line.lineTotal) }} Ar</template>
                    <button
                      v-if="canEditLinePrice && lineCartNid(line)"
                      type="button"
                      class="shrink-0 inline-flex items-center gap-0.5 rounded-md bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold text-indigo-700 hover:bg-indigo-100"
                      title="Modifier le prix"
                      @click="openPriceEditModal(line)"
                    >
                      <i class="ri-pencil-line text-xs"></i>
                      Prix
                    </button>
                  </span>
                </div>
              </div>
              <p
                v-if="qtyError && qtyErrorCart === lineCartNid(line)"
                class="mt-1 ml-[4.25rem] text-xs text-red-600"
              >
                {{ qtyError }}
              </p>
              <div class="mt-1 flex flex-wrap items-center gap-1.5 sm:mt-1.5 sm:ml-[4.25rem] sm:gap-2">
                <span
                  :class="[
                    'inline-flex px-2 py-0.5 rounded-full text-[10px] font-bold',
                    cartStatusPillClass(line.cartStatus),
                  ]"
                >
                  {{ cartStatusLabel(line.cartStatus) }}
                </span>
                <span v-if="line.unitPrice != null" class="text-[10px] text-gray-500 tabular-nums">
                  {{ formatPrice(line.unitPrice) }} Ar/u
                </span>
                <span v-if="canSeePurchasePrice" class="text-[10px] text-amber-700 tabular-nums">
                  Achat : {{ linePurchasePrice(line) != null ? `${formatPrice(linePurchasePrice(line))} Ar/u` : '—' }}
                </span>
                <span v-if="line.productId" class="text-[10px] text-gray-400 font-mono">
                  product_commande #{{ line.productId }}
                </span>
                <button
                  v-if="canEditLinePrice && lineCartNid(line)"
                  type="button"
                  class="inline-flex items-center gap-1 rounded-md border border-indigo-200 bg-white px-2 py-1 text-[11px] font-semibold text-indigo-700 hover:bg-indigo-50"
                  @click="openPriceEditModal(line)"
                >
                  <i class="ri-pencil-line"></i>
                  Modifier prix
                </button>
                <button
                  v-if="canEditLinePrice && lineCartNid(line) && order.cartLines.length > 1"
                  type="button"
                  class="inline-flex items-center gap-1 rounded-md border border-red-200 bg-white px-2 py-1 text-[11px] font-semibold text-red-600 hover:bg-red-50 disabled:opacity-50"
                  title="Supprimer cette ligne"
                  :disabled="deletingLine != null"
                  @click="removeLine(line)"
                >
                  <i :class="deletingLine === lineCartNid(line) ? 'ri-loader-4-line animate-spin' : 'ri-delete-bin-line'"></i>
                  Supprimer
                </button>
                <label
                  v-if="canTransferToBoutique && line.nid && isLineTransferable(line)"
                  class="items-center gap-1.5 text-[11px] text-indigo-700 sm:ml-auto sm:inline-flex"
                  :class="isLineSelected(line) ? 'inline-flex' : 'hidden'"
                  @click.stop
                >
                  <span class="font-semibold">Transférer</span>
                  <input
                    type="number"
                    min="1"
                    :max="line.qty || 1"
                    class="w-14 px-1.5 py-0.5 border border-indigo-200 rounded-md text-center tabular-nums font-bold bg-white"
                    :value="getTransferQty(line)"
                    @input="setTransferQty(line, $event.target.value)"
                  >
                  <span class="text-gray-400">/ {{ line.qty }}</span>
                </label>
              </div>
            </li>
          </ul>

          <p v-if="lineActionError" class="mt-2 text-xs text-red-600">{{ lineActionError }}</p>

          <div v-if="canEditLinePrice" class="mt-3">
            <button
              v-if="!addOpen"
              type="button"
              class="inline-flex items-center gap-1.5 rounded-lg border border-dashed border-indigo-300 px-3 py-2 text-xs font-semibold text-indigo-700 hover:bg-indigo-50"
              @click="openAddPanel"
            >
              <i class="ri-add-line"></i>
              Ajouter un article
            </button>

            <div v-else class="rounded-xl border border-indigo-100 bg-indigo-50/40 p-3 space-y-3">
              <div class="flex items-center justify-between">
                <h3 class="text-xs font-bold text-gray-800">Ajouter un article</h3>
                <button type="button" class="p-1 text-gray-400 hover:text-gray-700" :disabled="addingLine" aria-label="Fermer" @click="closeAddPanel">
                  <i class="ri-close-line text-lg"></i>
                </button>
              </div>

              <template v-if="!addProduct">
                <div class="relative">
                  <i class="ri-search-line absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                  <input
                    v-model="addQuery"
                    type="search"
                    placeholder="Rechercher un produit sur commande…"
                    class="w-full pl-9 pr-9 py-2 border border-gray-200 rounded-lg text-base sm:text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-200"
                  />
                  <i v-if="addSearching" class="ri-loader-4-line animate-spin absolute right-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                </div>
                <p v-if="addQuery.trim().length >= 2 && !addSearching && !addResults.length" class="text-xs text-gray-400">Aucun produit.</p>
                <ul v-if="addResults.length" class="max-h-64 overflow-y-auto divide-y divide-gray-100 rounded-lg border border-gray-100 bg-white">
                  <li v-for="p in addResults" :key="p.nid">
                    <button type="button" class="w-full flex items-center gap-3 px-3 py-2 text-left hover:bg-indigo-50" @click="pickAddProduct(p)">
                      <span class="shrink-0 w-10 h-10 rounded-md bg-gray-100 border border-gray-200 overflow-hidden flex items-center justify-center">
                        <img v-if="p.image" :src="p.image" :alt="p.title" class="w-full h-full object-cover" loading="lazy" />
                        <i v-else class="ri-image-2-line text-gray-400"></i>
                      </span>
                      <span class="flex-1 min-w-0 text-sm text-gray-800 truncate">{{ p.title }}</span>
                      <span class="shrink-0 text-xs font-semibold text-indigo-700 tabular-nums">{{ formatPrice(p.price) }} Ar</span>
                    </button>
                  </li>
                </ul>
              </template>

              <form v-else class="space-y-3" @submit.prevent="submitAddLine">
                <div class="flex items-center gap-3">
                  <span class="shrink-0 w-12 h-12 rounded-md bg-gray-100 border border-gray-200 overflow-hidden flex items-center justify-center">
                    <img v-if="addProduct.image" :src="addProduct.image" :alt="addProduct.title" class="w-full h-full object-cover" />
                    <i v-else class="ri-image-2-line text-gray-400"></i>
                  </span>
                  <span class="flex-1 min-w-0 text-sm font-semibold text-gray-900 break-words">{{ addProduct.title }}</span>
                  <button type="button" class="text-xs font-semibold text-indigo-700 hover:underline" :disabled="addingLine" @click="addProduct = null">Changer</button>
                </div>

                <div v-for="attr in addProduct.attributes" :key="attr.name">
                  <span class="text-xs font-semibold text-gray-600">{{ attr.name }}</span>
                  <div class="mt-1 flex flex-wrap gap-1.5">
                    <button
                      v-for="val in attr.values"
                      :key="val"
                      type="button"
                      :class="[
                        'px-2.5 py-1 rounded-lg border text-xs font-semibold',
                        addSelection[attr.name] === val ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-gray-200 text-gray-700 hover:border-indigo-300',
                      ]"
                      :disabled="addingLine"
                      @click="chooseAddAttribute(attr.name, val)"
                    >
                      {{ val }}
                      <span v-if="attr.details?.[val]?.price !== undefined" class="block text-[10px] font-medium opacity-80">{{ formatPrice(attr.details[val].price) }} Ar</span>
                    </button>
                  </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                  <label class="block text-xs font-semibold text-gray-600">
                    Quantité
                    <input
                      v-model="addQty"
                      type="number"
                      min="1"
                      step="1"
                      inputmode="numeric"
                      required
                      class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-base sm:text-sm bg-white"
                      :disabled="addingLine"
                    />
                  </label>
                  <label class="block text-xs font-semibold text-gray-600">
                    Prix unitaire (Ar)
                    <input
                      v-model="addPrice"
                      type="number"
                      min="0"
                      step="1"
                      required
                      class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-base sm:text-sm bg-white"
                      :disabled="addingLine"
                    />
                  </label>
                </div>
                <p class="text-sm text-gray-600">
                  Total ligne :
                  <span class="font-bold text-indigo-600">{{ formatPrice(addLinePreview) }} Ar</span>
                </p>

                <p v-if="addError" class="text-xs text-red-600">{{ addError }}</p>

                <div class="flex justify-end gap-2">
                  <button type="button" class="rounded-lg bg-gray-100 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-200 disabled:opacity-50" :disabled="addingLine" @click="closeAddPanel">
                    Annuler
                  </button>
                  <button type="submit" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50" :disabled="addingLine">
                    <i v-if="addingLine" class="ri-loader-4-line animate-spin"></i>
                    {{ addingLine ? 'Ajout…' : 'Ajouter' }}
                  </button>
                </div>
              </form>
            </div>
          </div>

          <div
            v-if="canTransferToBoutique && order.cartLines && order.cartLines.length > 0"
            class="mt-3 border-t border-indigo-100 pt-2 sm:mt-4 sm:pt-4"
          >
            <div class="flex flex-wrap items-center gap-2 mb-2">
              <button
                type="button"
                class="text-[11px] font-semibold text-indigo-600 hover:text-indigo-800"
                @click="selectAllTransferableLines"
              >
                Tout sélectionner
              </button>
              <button
                type="button"
                class="text-[11px] font-semibold text-gray-500 hover:text-gray-700"
                @click="clearLineSelection"
              >
                Effacer
              </button>
            </div>
            <div v-if="order.status !== 'payer_recue'" class="mb-2 sm:mb-4">
              <button
                type="button"
                class="inline-flex max-w-full rounded-lg border border-indigo-300 px-3 py-2 text-xs sm:text-sm font-bold text-indigo-800 disabled:opacity-50"
                :disabled="splitting || transferring || !selectedCartNids.length || selectedCartNids.length >= order.cartLines.length"
                @click="createOrderFromSelection"
              >
                {{ splitting ? 'Création…' : 'Créer une commande' }}
              </button>
              <p v-if="selectedCartNids.length >= order.cartLines.length" class="mt-1 text-xs text-gray-600">Gardez au moins un article dans la commande d’origine.</p>
              <p v-if="splitError" role="alert" class="mt-1 text-xs text-red-600">{{ splitError }}</p>
              <router-link v-if="newOrderNid" :to="`/sur-commande/order/${newOrderNid}`" class="mt-1 inline-block text-sm font-semibold text-green-700 underline">
                Ouvrir la nouvelle commande #{{ newOrderNid }}
              </router-link>
            </div>
            <h3 class="text-xs font-bold text-indigo-800 uppercase tracking-wide mb-1">
              Transfert vers catalogue boutique
            </h3>
            <p class="hidden sm:block text-[11px] text-gray-500 mb-3">
              Indiquez la quantité à transférer par ligne. Le stock boutique est crédité ; le product_commande est décrémenté et supprimé si son stock atteint 0.
            </p>
            <button
              type="button"
              class="inline-flex max-w-full rounded-lg bg-indigo-600 text-white px-3 py-2 text-xs sm:text-sm font-bold hover:bg-indigo-700 disabled:opacity-50 transition-colors items-center justify-center gap-2"
              :disabled="splitting || transferring || selectedCartNids.length === 0"
              @click="transferSelectedToBoutique"
            >
              <i v-if="transferring" class="ri-loader-4-line animate-spin"></i>
              <i v-else class="ri-store-2-line"></i>
              <span>
                {{ transferring
                  ? 'Transfert en cours…'
                  : `Transférer ${totalSelectedTransferQty()} unité(s) (${selectedCartNids.length} ligne(s))` }}
              </span>
            </button>
            <p v-if="transferError" class="mt-2 text-xs text-red-600">{{ transferError }}</p>
            <p v-if="transferSuccess" class="mt-2 text-xs text-green-700 bg-green-50 rounded-lg px-3 py-2">{{ transferSuccess }}</p>
          </div>
        </div>

        <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
          <div>
            <h2 class="text-xs font-bold text-gray-500 uppercase tracking-wide mb-1">Statut de la commande</h2>
            <p class="text-[11px] text-gray-500 mb-3">Choisissez directement le statut voulu.</p>
          <p
            v-if="isLegacyOrderStatus(order.status)"
            class="text-[11px] text-indigo-900 bg-indigo-50 rounded-xl px-3 py-2 mb-4"
          >
            Cette commande a un statut de l’ancien flux ; le suivi courant se fait par <strong>statut article</strong> ci-dessus.
          </p>
          <p v-if="saveError" class="mb-3 text-sm text-red-700">{{ saveError }}</p>

          <p v-if="order.status === 'annuler'" class="text-sm text-red-800 bg-red-50 rounded-xl px-3 py-2 mb-4">
            Cette commande est annulée. Choisissez un statut ci-dessous pour la réactiver.
          </p>
          <p v-else-if="unknownWorkflowStatus" class="text-xs text-amber-900 bg-amber-50 rounded-xl px-3 py-2 mb-4">
            Statut actuel « {{ order.status }} » inconnu. Choisissez un statut ci-dessous.
          </p>

          <div v-if="showMainOrderWorkflow" class="grid grid-cols-2 gap-2">
            <button
              v-for="step in workflowSteps"
              :key="step.value"
              type="button"
              class="text-left rounded-lg px-2.5 py-2 text-[11px] font-bold transition-all border border-transparent min-w-0"
              :class="[
                statusPillClass(step.value),
                step.isCurrent ? 'ring-2 ring-indigo-500 ring-offset-2 cursor-default' : '',
                step.clickable
                  ? 'cursor-pointer shadow-sm hover:opacity-95 active:scale-[0.99]'
                  : 'opacity-55 cursor-not-allowed',
              ]"
              :disabled="saving || !step.clickable || step.isCurrent"
              @click="applyStatus(step.value)"
            >
              <span class="block leading-snug">{{ step.label }}</span>
              <span v-if="step.isCurrent" class="block text-[9px] font-semibold opacity-90 mt-0.5">Statut actuel</span>
              <span
                v-else-if="step.adminOnly && !isAdmin"
                class="block text-[9px] font-semibold opacity-90 mt-0.5"
              >Réservé admin</span>
            </button>
          </div>

          </div>

          <p v-if="saving || savingCart != null || savingNotes || savingPrice" class="mt-3 text-xs text-gray-500 flex items-center gap-2">
            <i class="ri-loader-4-line animate-spin"></i>
            {{
              savingPrice
                ? 'Mise à jour du prix…'
                : savingCart != null
                  ? 'Mise à jour d’une ligne…'
                  : savingNotes
                    ? 'Enregistrement des notes…'
                    : 'Enregistrement…'
            }}
          </p>
        </div>
        <div v-if="order.status !== 'annuler' || isAdmin" class="mt-3 flex items-stretch gap-2">
          <button
            v-if="order.status !== 'annuler'"
            type="button"
            class="inline-flex items-center rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-2 text-xs font-bold text-amber-900 hover:bg-amber-100 disabled:opacity-50 sm:text-sm"
            :disabled="saving"
            @click="applyStatus('annuler')"
          >
            Annuler la commande
          </button>
          <button
            v-if="isAdmin"
            type="button"
            class="inline-flex items-center gap-1 rounded-lg border border-red-300 bg-red-50 px-2.5 py-2 text-xs font-bold text-red-800 hover:bg-red-100 disabled:opacity-50 sm:text-sm"
            :disabled="deletingOrder"
            @click="deleteThisOrder"
          >
            <i :class="deletingOrder ? 'ri-loader-4-line animate-spin' : 'ri-delete-bin-line'"></i>
            {{ deletingOrder ? 'Suppression…' : 'Supprimer la commande' }}
          </button>
        </div>
      </template>
    </main>

    <!-- Edit line price modal (admin) -->
    <div
      v-if="editingLine"
      class="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-4"
      @click.self="closePriceEditModal"
    >
      <form
        class="w-full max-w-md rounded-xl bg-white shadow-xl"
        @submit.prevent="saveLinePrice"
        @keyup.esc="closePriceEditModal"
      >
        <div class="flex items-center justify-between border-b border-gray-200 px-5 py-4">
          <div class="min-w-0">
            <h2 class="text-base font-bold text-gray-900">Modifier le prix</h2>
            <p class="truncate text-xs text-gray-500">
              {{ editingLine.productTitle || editingLine.title }}
            </p>
          </div>
          <button
            type="button"
            class="p-1 text-gray-400 hover:text-gray-700 disabled:opacity-50"
            aria-label="Fermer"
            :disabled="savingPrice"
            @click="closePriceEditModal"
          >
            <i class="ri-close-line text-xl"></i>
          </button>
        </div>

        <div class="space-y-4 p-5">
          <p class="text-xs text-gray-500">
            Quantité : <span class="font-semibold text-gray-800">{{ editingLine.qty ?? 1 }}</span>
          </p>
          <label class="block text-sm font-medium text-gray-700">
            Prix unitaire (Ar)
            <input
              v-model="priceDraft"
              type="number"
              min="0"
              step="1"
              required
              class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200"
              :disabled="savingPrice"
            />
          </label>
          <p class="text-sm text-gray-600">
            Total ligne :
            <span class="font-bold text-indigo-600">{{ formatPrice(priceDraftPreview) }} Ar</span>
          </p>
          <label class="block text-sm font-medium text-gray-700">
            Prix d’achat unitaire (Ar)
            <input
              v-model="purchaseDraft"
              type="number"
              min="0"
              step="1"
              placeholder="Non renseigné"
              class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200"
              :disabled="savingPrice"
            />
            <span class="mt-1 block text-[11px] font-normal text-gray-500">
              Prix d’achat du produit (catalogue sur commande). Repris comme coût du stock lors du transfert vers la boutique.
            </span>
          </label>
          <p v-if="marginPreview != null" class="text-sm text-gray-600">
            Marge ligne :
            <span class="font-bold" :class="marginPreview >= 0 ? 'text-green-600' : 'text-red-600'">
              {{ formatPrice(marginPreview) }} Ar
            </span>
          </p>
          <p v-if="priceError" class="text-sm text-red-600">{{ priceError }}</p>
        </div>

        <div class="flex justify-end gap-2 border-t border-gray-200 px-5 py-4">
          <button
            type="button"
            class="rounded-lg bg-gray-100 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-200 disabled:opacity-50"
            :disabled="savingPrice"
            @click="closePriceEditModal"
          >
            Annuler
          </button>
          <button
            type="submit"
            class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
            :disabled="savingPrice"
          >
            <i v-if="savingPrice" class="ri-loader-4-line animate-spin"></i>
            {{ savingPrice ? 'Enregistrement…' : 'Enregistrer' }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, watch, computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  getDetail,
  saveItem,
  setOrderAvance,
  deleteOrder,
  transferOrderCommandeToBoutique,
  updateOrderCommandeCartPrice,
  updateOrderCommandeCartQuantity,
  deleteOrderCommandeCartLine,
  splitOrderCommandeCartLines,
  addOrderCommandeCartLine,
  getLists,
} from '../../services/api';
import { parseProductAttributes } from '../../utils/productAttributes';
import { proxyImage } from '../../services/image';
import {
  normalizeOrderRow,
  statusLabel,
  statusPillClass,
  STATUS_WORKFLOW,
  STATUS_ANNULER,
  ADMIN_ONLY_STATUSES,
  CART_STATUS_WORKFLOW,
  isKnownOrderStatus,
  isLegacyOrderStatus,
  isCartStatusTransitionAllowed,
  cartWorkflowIndex,
  cartStatusLabel,
  cartStatusPillClass,
  isStatusTransitionAllowed,
  canApplyStatusTransition,
  workflowIndex,
  formatOrderCommandeDate,
  formatOrderCommandePrice,
  extractProductImageUrl,
} from './orderCommandeShared';

const BUNDLE = 'order_commande';
const BUNDLE_CART = 'cart_commande';

const route = useRoute();
const router = useRouter();

const order = ref(null);
const loading = ref(false);
const loadError = ref(false);
const saving = ref(false);
/** Nid de la ligne cart_commande en cours d’enregistrement, ou null. */
const savingCart = ref(null);
const saveError = ref('');

/**
 * Cache local des URLs d’image de product_commande, indexé par nid.
 * - undefined : produit pas encore demandé
 * - '' : produit demandé mais sans image (ou introuvable)
 * - string : URL d’image
 */
const productImages = reactive({});
/** Nids de product_commande en cours de récupération (évite les doubles fetch). */
const productImagesPending = new Set();
/** Prix d’achat (product_commande.field_price) par nid produit ; null = non renseigné. */
const productPurchasePrices = reactive({});

function linePurchasePrice(line) {
  if (!line || line.productId == null) return null;
  const value = productPurchasePrices[line.productId];
  return value === undefined ? null : value;
}

/** Rôle Drupal « administrator » (stocké au login, cf. Sidebar / LoginPage). */
const isAdmin = computed(() => {
  try {
    const rolesStr = localStorage.getItem('roles');
    if (!rolesStr) return false;
    const roles = JSON.parse(rolesStr);
    return Array.isArray(roles) && roles.includes('administrator');
  } catch {
    return false;
  }
});

const isContentEditor = computed(() => {
  try {
    const rolesStr = localStorage.getItem('roles');
    if (!rolesStr) return false;
    const roles = JSON.parse(rolesStr);
    return Array.isArray(roles) && roles.includes('content_editor');
  } catch {
    return false;
  }
});

/** Notes (field_info) : édition pour admin / content_editor, pas si commande annulée. */
const canEditNotes = computed(() => {
  if (!order.value || order.value.status === 'annuler') return false;
  return isAdmin.value || isContentEditor.value;
});

/** Prix ligne : mêmes droits que notes / transfert (admin + content_editor). */
const canEditLinePrice = computed(() => {
  if (!order.value || order.value.status === 'annuler') return false;
  return isAdmin.value || isContentEditor.value;
});

const canSeePurchasePrice = computed(() => isAdmin.value || isContentEditor.value);

const editingNotes = ref(false);
const notesDraft = ref('');
const savingNotes = ref(false);
const editingAvance = ref(false);
const avanceDraft = ref('');
const savingAvance = ref(false);
const avanceEditError = ref('');

function readAvance(raw) {
  let v = raw?.field_avance;
  if (Array.isArray(v)) v = v[0]?.value;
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
  if (!order.value || nid.value == null || savingAvance.value) return;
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
    const res = await setOrderAvance({ space: 'commande', nid: nid.value, avance: n });
    if (res.data?.status === true) {
      order.value = {
        ...order.value,
        avance: n,
        status: res.data.order?.status || order.value.status,
      };
      editingAvance.value = false;
    } else {
      avanceEditError.value = res.data?.message || "Échec de l'enregistrement.";
    }
  } catch (e) {
    avanceEditError.value = e.response?.data?.message || e.message || 'Erreur réseau.';
    if (e.response?.data?.message === 'Aucun changement.') editingAvance.value = false;
  } finally {
    savingAvance.value = false;
  }
}
const notesError = ref('');

const editingLine = ref(null);
const priceDraft = ref('');
const savingPrice = ref(false);
const priceError = ref('');

const purchaseDraft = ref('');

const parseAmount = (value) => {
  const raw = String(value ?? '').trim().replace(/\s/g, '').replace(',', '.');
  if (raw === '') return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : NaN;
};

const priceDraftPreview = computed(() => {
  const unit = Number(String(priceDraft.value).trim().replace(/\s/g, '').replace(',', '.'));
  const qty = Number(editingLine.value?.qty) || 1;
  if (!Number.isFinite(unit) || unit < 0) return 0;
  return unit * qty;
});

const marginPreview = computed(() => {
  const purchase = parseAmount(purchaseDraft.value);
  if (purchase == null || Number.isNaN(purchase) || purchase < 0) return null;
  const qty = Number(editingLine.value?.qty) || 1;
  return priceDraftPreview.value - purchase * qty;
});

const selectedCartNids = ref([]);
/** Quantité à transférer par cart_nid (défaut = qty restante de la ligne). */
const transferQuantities = reactive({});
const transferring = ref(false);
const transferError = ref('');
const transferSuccess = ref('');
const splitting = ref(false);
const splitError = ref('');
const newOrderNid = ref(null);

const canTransferToBoutique = computed(() => {
  if (!order.value || order.value.status === 'annuler') return false;
  return isAdmin.value || isContentEditor.value;
});

function isLineTransferred(line) {
  return String(line?.cartStatus || '') === 'transfer_vers_boutique';
}

function isLineTransferable(line) {
  if (!line?.nid || isLineTransferred(line)) return false;
  const q = Number(line.qty);
  return Number.isFinite(q) && q > 0;
}

function getTransferQty(line) {
  if (!line?.nid) return 1;
  const stored = transferQuantities[line.nid];
  if (stored != null && stored !== '') return stored;
  const max = Number(line.qty);
  return Number.isFinite(max) && max > 0 ? max : 1;
}

function setTransferQty(line, raw) {
  if (!line?.nid) return;
  const max = Number(line.qty) || 1;
  let n = parseInt(String(raw), 10);
  if (!Number.isFinite(n) || n < 1) n = 1;
  if (n > max) n = max;
  transferQuantities[line.nid] = n;
}

function syncTransferQuantitiesFromOrder() {
  if (!order.value?.cartLines) return;
  for (const line of order.value.cartLines) {
    if (!line?.nid || !isLineTransferable(line)) continue;
    if (transferQuantities[line.nid] == null) {
      transferQuantities[line.nid] = Number(line.qty) || 1;
    } else {
      const max = Number(line.qty) || 1;
      if (transferQuantities[line.nid] > max) {
        transferQuantities[line.nid] = max;
      }
    }
  }
}

function isLineSelected(line) {
  return line?.nid != null && selectedCartNids.value.includes(line.nid);
}

function toggleLineSelection(line) {
  if (!line?.nid || !isLineTransferable(line)) return;
  const id = line.nid;
  const idx = selectedCartNids.value.indexOf(id);
  if (idx === -1) {
    selectedCartNids.value = [...selectedCartNids.value, id];
    if (transferQuantities[id] == null) {
      transferQuantities[id] = Number(line.qty) || 1;
    }
  } else {
    selectedCartNids.value = selectedCartNids.value.filter((n) => n !== id);
  }
}

function selectAllTransferableLines() {
  if (!order.value?.cartLines) return;
  selectedCartNids.value = order.value.cartLines
    .filter((line) => isLineTransferable(line))
    .map((line) => line.nid);
  syncTransferQuantitiesFromOrder();
}

function clearLineSelection() {
  selectedCartNids.value = [];
  for (const key of Object.keys(transferQuantities)) {
    delete transferQuantities[key];
  }
}

async function createOrderFromSelection() {
  if (splitting.value || transferring.value || !selectedCartNids.value.length) return;
  const sourceNid = order.value.nid;
  splitting.value = true;
  splitError.value = '';
  try {
    const { data } = await splitOrderCommandeCartLines(sourceNid, selectedCartNids.value.map(Number));
    if (order.value?.nid === sourceNid) {
      await loadOrder();
      newOrderNid.value = data.order_nid;
    }
  } catch (e) {
    splitError.value = e.response?.data?.message || 'Impossible de créer la nouvelle commande.';
  } finally {
    splitting.value = false;
  }
}

function totalSelectedTransferQty() {
  return selectedCartNids.value.reduce((sum, cartNid) => {
    const line = order.value?.cartLines?.find((l) => l.nid === cartNid);
    return sum + (line ? getTransferQty(line) : 0);
  }, 0);
}

async function transferSelectedToBoutique() {
  if (!order.value || nid.value == null || transferring.value) return;
  if (selectedCartNids.value.length === 0) return;

  const lines = selectedCartNids.value.map((cartNid) => {
    const line = order.value.cartLines.find((l) => l.nid === cartNid);
    return {
      cart_nid: cartNid,
      quantity: line ? getTransferQty(line) : 1,
    };
  });
  const totalQty = lines.reduce((s, l) => s + l.quantity, 0);

  const ok = window.confirm(
    `Transférer ${totalQty} unité(s) (${lines.length} ligne(s)) vers le catalogue boutique ?`,
  );
  if (!ok) return;

  transferring.value = true;
  transferError.value = '';
  transferSuccess.value = '';
  try {
    const res = await transferOrderCommandeToBoutique({
      order_nid: nid.value,
      lines,
    });
    const data = res?.data;
    if (!data?.status) {
      throw new Error(data?.message || 'Échec du transfert.');
    }
    const parts = [data.message || 'Transfert effectué.'];
    if (Array.isArray(data.errors) && data.errors.length) {
      parts.push(data.errors.join(' '));
    }
    transferSuccess.value = parts.join(' ');
    selectedCartNids.value = [];
    await loadOrder();
  } catch (e) {
    transferError.value =
      e?.response?.data?.message ||
      (Array.isArray(e?.response?.data?.errors) ? e.response.data.errors.join(' ') : '') ||
      e.message ||
      'Erreur réseau.';
  } finally {
    transferring.value = false;
  }
}

const nid = computed(() => {
  const n = Number(route.params.nid);
  return Number.isFinite(n) ? n : null;
});

/** Statut commande absent des valeurs connues (ni annuler). */
const unknownWorkflowStatus = computed(() => {
  if (!order.value) return false;
  const s = order.value.status;
  if (s === 'annuler') return false;
  return !isKnownOrderStatus(s);
});

const showMainOrderWorkflow = computed(() => Boolean(order.value));

/** Après réception à Mada (ou ancien flux), afficher le suivi par ligne. */
const showCartLineWorkflow = computed(() => {
  if (!order.value || order.value.status === 'annuler') return false;
  const s = order.value.status;
  if (s === 'recue_a_mada') return true;
  return isLegacyOrderStatus(s);
});

const workflowSteps = computed(() => {
  if (!order.value) return [];
  const cur = order.value.status;

  return STATUS_WORKFLOW.map((value, idx) => ({
    value,
    label: statusLabel(value),
    stepNo: idx + 1,
    isCurrent: value === cur,
    adminOnly: ADMIN_ONLY_STATUSES.has(value),
    clickable: !saving.value && canApplyStatusTransition(cur, value, isAdmin.value),
  }));
});

function formatPrice(v) {
  return formatOrderCommandePrice(v);
}
function formatDate(v) {
  return formatOrderCommandeDate(v);
}

/** URL d’image (proxy CDN) à afficher pour une ligne panier. */
function getLineImage(line) {
  if (!line) return '';
  let raw = line.productImage || '';
  if (!raw && line.productId != null) {
    const cached = productImages[line.productId];
    if (cached) raw = cached;
  }
  if (!raw) return '';
  if (raw.startsWith('data:')) return raw;
  return proxyImage(raw, { w: 120, h: 120, fit: 'cover' });
}

/** Fallback silencieux : image cassée -> on vide le cache et on repart sur l’icône. */
function onImageError(line) {
  if (line && line.productId != null) {
    productImages[line.productId] = '';
  }
  if (line) {
    line.productImage = '';
  }
}

/**
 * Normalise le champ `field_product_id` du JSON cart_commande en nid numérique.
 */
function extractProductNidFromCart(cartData) {
  if (!cartData || typeof cartData !== 'object') return null;
  const raw = cartData.field_product_id;
  if (raw == null || raw === '') return null;
  if (typeof raw === 'number') return raw;
  if (typeof raw === 'string' && /^\d+$/.test(raw)) return Number(raw);
  let obj = raw;
  if (Array.isArray(raw) && raw.length > 0) obj = raw[0];
  if (obj && typeof obj === 'object') {
    const cand = obj.nid ?? obj.id ?? obj.target_id ?? null;
    if (cand != null && cand !== '' && !Number.isNaN(Number(cand))) {
      return Number(cand);
    }
  }
  return null;
}

/**
 * Pour chaque ligne panier, résout en deux étapes :
 *  1. Si `productId` manque, charge le cart_commande pour en extraire le
 *     nid du product_commande (et compléter qty / prix / total si absents).
 *  2. Si l’image manque, charge le product_commande pour lire
 *     `field_media_image` / `field_images`.
 *
 * Les lignes sont mutées en place (reactive) pour rafraîchir l’affichage.
 */
async function resolveProductImages(lines) {
  if (!Array.isArray(lines) || lines.length === 0) return;

  // --- Étape 1 : résoudre productId via cart_commande. ---
  await Promise.all(
    lines.map(async (line) => {
      if (!line || line.productId != null) return;
      if (line.nid == null) return;
      try {
        const res = await getDetail('node', 'cart_commande', line.nid);
        const data = res.data?.rows ?? res.data ?? null;
        const cart = Array.isArray(data) ? data[0] : data;
        const pid = extractProductNidFromCart(cart);
        if (pid != null) {
          line.productId = pid;
        }
        if (cart && typeof cart === 'object') {
          if (!line.productTitle) {
            const raw = cart.field_product_id;
            let pTitle = '';
            if (raw && typeof raw === 'object' && !Array.isArray(raw) && raw.title) {
              pTitle = String(raw.title);
            } else if (Array.isArray(raw) && raw[0] && raw[0].title) {
              pTitle = String(raw[0].title);
            }
            if (pTitle) line.productTitle = pTitle;
          }
          if (line.qty == null && cart.field_quantite != null && cart.field_quantite !== '') {
            const n = Number(cart.field_quantite);
            if (!Number.isNaN(n)) line.qty = n;
          }
          if (line.lineTotal == null && cart.field_total != null && cart.field_total !== '') {
            const n = Number(cart.field_total);
            if (!Number.isNaN(n)) line.lineTotal = n;
          }
          if (line.unitPrice == null && cart.field_prix_unitaire != null && cart.field_prix_unitaire !== '') {
            const n = Number(cart.field_prix_unitaire);
            if (!Number.isNaN(n)) line.unitPrice = n;
          }
          if (
            line.unitPrice == null &&
            line.lineTotal != null &&
            line.qty != null &&
            Number(line.qty) > 0
          ) {
            line.unitPrice = Number(line.lineTotal) / Number(line.qty);
          }
        }
      } catch (e) {
        // Ligne toujours affichable sans image/détails.
      }
    }),
  );

  // --- Étape 2 : récupérer l’image de chaque produit unique. ---
  const toFetch = [];
  for (const line of lines) {
    if (!line) continue;
    const pid = line.productId;
    if (pid == null) continue;
    const needsImage = !line.productImage && productImages[pid] === undefined;
    const needsPurchase = productPurchasePrices[pid] === undefined;
    if (!needsImage && !needsPurchase) continue;
    if (productImagesPending.has(pid) || toFetch.includes(pid)) continue;
    toFetch.push(pid);
  }
  if (toFetch.length === 0) return;

  await Promise.all(
    toFetch.map(async (pid) => {
      productImagesPending.add(pid);
      try {
        const res = await getDetail('node', 'product_commande', pid);
        const data = res.data?.rows ?? res.data ?? null;
        const product = Array.isArray(data) ? data[0] : data;
        const url = extractProductImageUrl(product || {});
        if (productImages[pid] === undefined || productImages[pid] === '') {
          productImages[pid] = url || '';
        }
        const rawPurchase = product?.field_price;
        const purchase = Array.isArray(rawPurchase) ? rawPurchase[0]?.value : rawPurchase;
        productPurchasePrices[pid] =
          purchase != null && purchase !== '' && !Number.isNaN(Number(purchase)) ? Number(purchase) : null;
      } catch (e) {
        if (productImages[pid] === undefined) productImages[pid] = '';
        productPurchasePrices[pid] = null;
      } finally {
        productImagesPending.delete(pid);
      }
    }),
  );
}

function lineCartNid(line) {
  if (!line) return null;
  const id = line.nid ?? line.id ?? line.target_id ?? null;
  return id != null && id !== '' ? id : null;
}

function openPriceEditModal(line) {
  if (!canEditLinePrice.value || !lineCartNid(line)) return;
  editingLine.value = line;
  let unit = line.unitPrice;
  if (unit == null && line.lineTotal != null && line.qty != null && Number(line.qty) > 0) {
    unit = Number(line.lineTotal) / Number(line.qty);
  }
  priceDraft.value = unit != null && Number.isFinite(Number(unit)) ? String(unit) : '';
  const purchase = linePurchasePrice(line);
  purchaseDraft.value = purchase != null ? String(purchase) : '';
  priceError.value = '';
}

// Suppression / ajout de lignes.
const deletingLine = ref(null);
const lineActionError = ref('');

async function removeLine(line) {
  const cartNid = lineCartNid(line);
  if (!canEditLinePrice.value || cartNid == null || !order.value || deletingLine.value != null) return;
  if ((order.value.cartLines || []).length < 2) return;
  if (!window.confirm(`Supprimer cette ligne ?\n${line.productTitle || line.title || ''}`)) return;
  deletingLine.value = cartNid;
  lineActionError.value = '';
  try {
    const res = await deleteOrderCommandeCartLine({ order_nid: order.value.nid, cart_nid: cartNid });
    if (!res?.data?.status) throw new Error(res?.data?.message || 'Échec de la suppression.');
    await loadOrder();
  } catch (e) {
    lineActionError.value = e.response?.data?.message || e.message || 'Erreur réseau.';
  } finally {
    deletingLine.value = null;
  }
}

const addOpen = ref(false);
const addQuery = ref('');
const addResults = ref([]);
const addSearching = ref(false);
const addProduct = ref(null);
const addSelection = reactive({});
const addQty = ref('1');
const addPrice = ref('');
const addingLine = ref(false);
const addError = ref('');
let addSearchTimer = null;
let addSearchId = 0;

const fieldValue = (raw) => (Array.isArray(raw) ? raw[0]?.value ?? raw[0] : raw);
const productBasePrice = (p) => Number(fieldValue(p?.field_prix_vente) || fieldValue(p?.field_price) || 0) || 0;

const addLinePreview = computed(() => {
  const q = Number(addQty.value);
  const u = Number(addPrice.value);
  return Number.isFinite(q) && Number.isFinite(u) && q > 0 && u >= 0 ? q * u : 0;
});

function openAddPanel() {
  addOpen.value = true;
  addQuery.value = '';
  addResults.value = [];
  addProduct.value = null;
  addError.value = '';
}

function closeAddPanel() {
  if (addingLine.value) return;
  addOpen.value = false;
  addProduct.value = null;
  addQuery.value = '';
  addResults.value = [];
  addError.value = '';
}

async function searchAddProducts(term) {
  const id = ++addSearchId;
  addSearching.value = true;
  try {
    const params = `filters[title][val]=${encodeURIComponent(term)}&filters[title][op]=CONTAINS&offset=10`;
    const res = await getLists('node', 'product_commande', params);
    if (id !== addSearchId) return;
    const raw = res?.data?.rows ?? [];
    addResults.value = (Array.isArray(raw) ? raw : [])
      .map((r) => {
        const img = extractProductImageUrl(r || {});
        return {
          nid: Number(r?.nid ?? r?.id),
          title: String(r?.title ?? ''),
          price: productBasePrice(r),
          image: img ? (img.startsWith('data:') ? img : proxyImage(img, { w: 80, h: 80, fit: 'cover' })) : '',
          attributes: parseProductAttributes(r?.field_attributs).filter((a) => a.name && a.values.length),
        };
      })
      .filter((p) => p.nid > 0);
  } catch (e) {
    if (id === addSearchId) addResults.value = [];
  } finally {
    if (id === addSearchId) addSearching.value = false;
  }
}

function addSelectionPrice() {
  for (const attr of addProduct.value?.attributes || []) {
    const val = addSelection[attr.name];
    const p = val !== undefined ? attr.details?.[val]?.price : undefined;
    if (p !== undefined && p !== null) return Number(p);
  }
  return addProduct.value?.price ?? 0;
}

function pickAddProduct(p) {
  addProduct.value = p;
  Object.keys(addSelection).forEach((k) => delete addSelection[k]);
  addQty.value = '1';
  addPrice.value = String(p.price ?? 0);
  addError.value = '';
}

function chooseAddAttribute(name, val) {
  addSelection[name] = val;
  addPrice.value = String(addSelectionPrice());
}

async function submitAddLine() {
  if (!addProduct.value || !order.value || addingLine.value) return;
  const qty = Number(String(addQty.value).trim());
  if (!Number.isInteger(qty) || qty < 1) {
    addError.value = 'La quantité doit être un nombre entier ≥ 1.';
    return;
  }
  const price = Number(String(addPrice.value).trim().replace(/\s/g, '').replace(',', '.'));
  if (!Number.isFinite(price) || price < 0) {
    addError.value = 'Le prix unitaire doit être un nombre positif ou nul.';
    return;
  }
  const missing = addProduct.value.attributes.filter((a) => !addSelection[a.name]).map((a) => a.name);
  if (missing.length) {
    addError.value = `Choisir ${missing.join(', ')}.`;
    return;
  }
  addingLine.value = true;
  addError.value = '';
  try {
    const res = await addOrderCommandeCartLine({
      order_nid: order.value.nid,
      product_nid: addProduct.value.nid,
      quantite: qty,
      prix_unitaire: price,
      attributes: { ...addSelection },
    });
    if (!res?.data?.status) throw new Error(res?.data?.message || 'Échec de l’ajout.');
    addingLine.value = false;
    closeAddPanel();
    await loadOrder();
  } catch (e) {
    addError.value = e.response?.data?.message || e.message || 'Erreur réseau.';
  } finally {
    addingLine.value = false;
  }
}

watch(addQuery, (q) => {
  if (addSearchTimer) clearTimeout(addSearchTimer);
  const term = q.trim();
  if (term.length < 2) {
    addSearchId++;
    addResults.value = [];
    addSearching.value = false;
    return;
  }
  addSearchTimer = setTimeout(() => searchAddProducts(term), 300);
});

// Édition de la quantité d'une ligne (inline).
const qtyEditCart = ref(null);
const qtyDraft = ref('');
const savingQty = ref(false);
const qtyError = ref('');
const qtyErrorCart = ref(null);

function startQtyEdit(line) {
  const cartNid = lineCartNid(line);
  if (!canEditLinePrice.value || cartNid == null || savingQty.value) return;
  qtyEditCart.value = cartNid;
  qtyDraft.value = String(Number(line.qty) || 1);
  qtyError.value = '';
  qtyErrorCart.value = null;
}

function cancelQtyEdit() {
  if (savingQty.value) return;
  qtyEditCart.value = null;
  qtyDraft.value = '';
}

async function saveLineQty(line) {
  const cartNid = lineCartNid(line);
  if (!canEditLinePrice.value || cartNid == null || !order.value || savingQty.value) return;
  const qty = Number(String(qtyDraft.value).trim());
  qtyErrorCart.value = cartNid;
  if (!Number.isInteger(qty) || qty < 1) {
    qtyError.value = 'La quantité doit être un nombre entier ≥ 1.';
    return;
  }
  if (qty === Number(line.qty)) {
    qtyEditCart.value = null;
    qtyError.value = '';
    return;
  }
  savingQty.value = true;
  qtyError.value = '';
  try {
    const res = await updateOrderCommandeCartQuantity({
      order_nid: order.value.nid,
      cart_nid: cartNid,
      quantite: qty,
    });
    const data = res?.data;
    if (!data?.status) throw new Error(data?.message || 'Échec de la mise à jour de la quantité.');
    line.qty = Number(data.quantite ?? qty);
    if (data.prix_unitaire != null) line.unitPrice = Number(data.prix_unitaire);
    if (data.field_total != null) line.lineTotal = Number(data.field_total);
    if (data.title) line.title = data.title;
    if (data.order_total != null) order.value.total = Number(data.order_total);
    // La quantité transférable par défaut suit la nouvelle quantité.
    if (transferQuantities[cartNid] != null) {
      transferQuantities[cartNid] = Math.min(Number(transferQuantities[cartNid]) || 1, line.qty);
    }
    qtyEditCart.value = null;
    qtyDraft.value = '';
  } catch (e) {
    qtyError.value = e.response?.data?.message || e.message || 'Erreur réseau.';
  } finally {
    savingQty.value = false;
  }
}

function closePriceEditModal() {
  if (savingPrice.value) return;
  editingLine.value = null;
  priceDraft.value = '';
  purchaseDraft.value = '';
  priceError.value = '';
}

async function saveLinePrice() {
  const line = editingLine.value;
  const cartNid = lineCartNid(line);
  if (!canEditLinePrice.value || cartNid == null || !order.value || savingPrice.value) return;

  const unitPrice = Number(String(priceDraft.value).trim().replace(/\s/g, '').replace(',', '.'));
  if (!Number.isFinite(unitPrice) || unitPrice < 0) {
    priceError.value = 'Le prix unitaire doit être un nombre positif ou nul.';
    return;
  }
  const purchasePrice = parseAmount(purchaseDraft.value);
  if (purchasePrice != null && (Number.isNaN(purchasePrice) || purchasePrice < 0)) {
    priceError.value = 'Le prix d’achat doit être un nombre positif ou nul.';
    return;
  }

  savingPrice.value = true;
  priceError.value = '';
  try {
    const payload = {
      order_nid: order.value.nid,
      cart_nid: cartNid,
      prix_unitaire: unitPrice,
    };
    if (purchasePrice != null) {
      payload.prix_achat = purchasePrice;
    }
    const res = await updateOrderCommandeCartPrice(payload);
    const data = res?.data;
    if (!data?.status) {
      throw new Error(data?.message || 'Échec de la mise à jour du prix.');
    }

    line.unitPrice = Number(data.prix_unitaire ?? unitPrice);
    const productNid = data.product_nid ?? line.productId;
    if (productNid != null && data.prix_achat !== undefined) {
      productPurchasePrices[productNid] = data.prix_achat != null ? Number(data.prix_achat) : null;
    }
    if (data.field_total != null) line.lineTotal = Number(data.field_total);
    if (data.quantite != null) line.qty = Number(data.quantite);
    if (data.order_total != null) order.value.total = Number(data.order_total);

    editingLine.value = null;
    priceDraft.value = '';
    purchaseDraft.value = '';
  } catch (e) {
    priceError.value = e.response?.data?.message || e.message || 'Erreur réseau.';
  } finally {
    savingPrice.value = false;
  }
}

function startEditNotes() {
  if (!canEditNotes.value || !order.value) return;
  notesError.value = '';
  notesDraft.value = order.value.infoPreview != null ? String(order.value.infoPreview) : '';
  editingNotes.value = true;
}

function cancelEditNotes() {
  editingNotes.value = false;
  notesDraft.value = '';
  notesError.value = '';
}

async function saveNotes() {
  if (!order.value || nid.value == null || savingNotes.value) return;
  savingNotes.value = true;
  notesError.value = '';
  const value = String(notesDraft.value ?? '');
  try {
    const res = await saveItem({
      entity_type: 'node',
      bundle: BUNDLE,
      nid: nid.value,
      field_info: value,
    });
    if (res.data?.status === true) {
      order.value = { ...order.value, infoPreview: value };
      editingNotes.value = false;
    } else {
      notesError.value = res.data?.message || 'Échec de l’enregistrement des notes.';
    }
  } catch (e) {
    notesError.value =
      e.response?.data?.message || e.message || 'Erreur réseau.';
  } finally {
    savingNotes.value = false;
  }
}

const deletingOrder = ref(false);
async function deleteThisOrder() {
  if (!order.value || deletingOrder.value) return;
  if (!window.confirm(`Supprimer définitivement la commande #${order.value.nid} ?\nLes lignes et les mouvements de caisse liés seront supprimés. Action irréversible.`)) return;
  deletingOrder.value = true;
  try {
    const res = await deleteOrder({ space: 'commande', nid: order.value.nid });
    if (res?.data?.status !== true) throw new Error(res?.data?.message || 'Erreur lors de la suppression.');
    goBack();
  } catch (e) {
    alert(e?.response?.data?.message || e?.message || 'Erreur lors de la suppression.');
  } finally {
    deletingOrder.value = false;
  }
}

function goBack() {
  // Opened from Eroso Livraison: stay in that space.
  if (route.path.startsWith('/livraison')) {
    router.push('/livraison/commandes');
    return;
  }
  router.push('/sur-commande/orders');
}

function cartLineSteps(line) {
  const raw = line?.cartStatus;
  const cur =
    raw && CART_STATUS_WORKFLOW.includes(String(raw))
      ? String(raw)
      : 'process';
  const curIdx = cartWorkflowIndex(cur);
  const busy = savingCart.value != null;
  return CART_STATUS_WORKFLOW.map((value, idx) => ({
    value,
    label: cartStatusLabel(value),
    isCurrent: value === cur,
    isPast: curIdx >= 0 && idx < curIdx,
    isNext: curIdx >= 0 && idx === curIdx + 1,
    clickable:
      Boolean(line?.nid) && !busy && isCartStatusTransitionAllowed(cur, value),
  }));
}

async function applyCartLineStatus(line, nextStatus) {
  if (!order.value || !line?.nid || savingCart.value != null || saving.value) return;
  const cur =
    line.cartStatus && CART_STATUS_WORKFLOW.includes(line.cartStatus)
      ? line.cartStatus
      : 'process';
  if (!isCartStatusTransitionAllowed(cur, nextStatus)) return;

  savingCart.value = line.nid;
  saveError.value = '';
  try {
    const res = await saveItem({
      entity_type: 'node',
      bundle: BUNDLE_CART,
      nid: line.nid,
      field_status_cart_commande: nextStatus,
    });
    if (res.data?.status === true) {
      await loadOrder();
    } else {
      saveError.value = res.data?.message || 'Échec de la mise à jour de la ligne.';
    }
  } catch (e) {
    saveError.value =
      e.response?.data?.message || e.message || 'Erreur réseau.';
  } finally {
    savingCart.value = null;
  }
}

async function loadOrder() {
  cancelEditNotes();
  clearLineSelection();
  transferError.value = '';
  transferSuccess.value = '';
  if (nid.value == null) {
    order.value = null;
    loadError.value = true;
    return;
  }
  loading.value = true;
  loadError.value = false;
  try {
    const res = await getDetail('node', BUNDLE, nid.value);
    const raw = res.data;
    if (!raw || (raw.nid == null && raw.id == null)) {
      order.value = null;
      loadError.value = true;
      return;
    }
    order.value = normalizeOrderRow(raw);
    if (order.value) order.value.avance = readAvance(raw);
    if (order.value && Array.isArray(order.value.cartLines)) {
      resolveProductImages(order.value.cartLines);
      syncTransferQuantitiesFromOrder();
    }
  } catch (e) {
    console.error('order_commande detail:', e);
    order.value = null;
    loadError.value = true;
  } finally {
    loading.value = false;
  }
}

async function applyStatus(nextStatus) {
  if (!order.value || nid.value == null || saving.value) return;
  if (nextStatus === order.value.status) return;

  if (!canApplyStatusTransition(order.value.status, nextStatus, isAdmin.value)) {
    if (ADMIN_ONLY_STATUSES.has(nextStatus) && !isAdmin.value) {
      saveError.value =
        'Seuls les administrateurs peuvent appliquer ce statut.';
    } else {
      saveError.value = 'Cette transition n’est pas autorisée dans le flux.';
    }
    return;
  }

  if (nextStatus === STATUS_ANNULER) {
    const ok = window.confirm(
      'Passer cette commande au statut « Annuler » ?',
    );
    if (!ok) return;
  }

  saving.value = true;
  saveError.value = '';
  try {
    const res = await saveItem({
      entity_type: 'node',
      bundle: BUNDLE,
      nid: nid.value,
      field_status_commande: nextStatus,
    });
    if (res.data?.status === true) {
      order.value = { ...order.value, status: nextStatus };
      await loadOrder();
    } else {
      saveError.value = res.data?.message || 'Échec de la mise à jour.';
    }
  } catch (e) {
    saveError.value =
      e.response?.data?.message || e.message || 'Erreur réseau.';
  } finally {
    saving.value = false;
  }
}

watch(
  nid,
  () => {
    newOrderNid.value = null;
    splitError.value = '';
    loadOrder();
  },
  { immediate: true },
);
</script>
