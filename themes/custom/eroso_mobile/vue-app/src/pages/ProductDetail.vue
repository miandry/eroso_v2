<template>
  <div class="bg-gray-50 font-sans min-h-screen">
    <!-- Navigation Haute -->
    <nav class="fixed top-0 w-full bg-white shadow-sm z-50 lg:ml-64">
      <div class="flex items-center justify-between px-4 py-3">
        <div class="flex items-center space-x-3">
          <button @click="goBack" class="p-1 -ml-1 text-gray-600 cursor-pointer">
            <i class="ri-arrow-left-line ri-lg"></i>
          </button>
          <h1 class="text-lg font-semibold text-gray-900">Détails Produit</h1>
        </div>
        <div class="flex items-center space-x-2">
            <button @click="toggleEdit" class="w-8 h-8 flex items-center justify-center text-blue-600 bg-blue-50 rounded-lg cursor-pointer">
                <i :class="isEditing ? 'ri-eye-line' : 'ri-edit-line'"></i>
            </button>
        </div>
      </div>
    </nav>

    <main v-if="product" class="pt-16 pb-24 px-4 lg:ml-64">
      <div class="space-y-6">
        <!-- Image Section -->
        <div class="bg-white rounded-2xl shadow-sm p-4 border border-gray-100">
            <div
              class="relative group"
              :class="isEditing ? 'cursor-pointer' : 'cursor-zoom-in'"
              @click="onImageClick"
            >
                <img 
                    :src="displayImage" 
                    class="w-full h-64 object-cover rounded-xl bg-gray-50 transition-all"
                    :class="{'opacity-50 blur-[2px]': uploadingImage, 'hover:brightness-90': !isEditing}"
                    alt="Photo produit"
                >
                <div v-if="uploadingImage" class="absolute inset-0 flex items-center justify-center bg-white/40 z-20">
                    <i class="ri-loader-4-line animate-spin text-3xl text-blue-600"></i>
                </div>
                
                <div v-if="!isEditing" class="absolute top-3 right-3 flex gap-2 opacity-100 sm:opacity-0 sm:group-hover:opacity-100 transition-opacity">
                    <button
                      type="button"
                      class="bg-white/90 backdrop-blur-sm p-2 rounded-lg text-gray-700 hover:text-blue-600 shadow-sm"
                      title="Plein écran"
                      @click.stop="openLightbox"
                    >
                      <i class="ri-fullscreen-line ri-lg"></i>
                    </button>
                    <button
                      type="button"
                      class="bg-white/90 backdrop-blur-sm p-2 rounded-lg text-gray-700 hover:text-blue-600 shadow-sm"
                      title="Copier l'image"
                      @click.stop="copyProductImage"
                    >
                      <i :class="copyFeedback === 'image' ? 'ri-check-line text-emerald-600' : 'ri-file-copy-line'" class="ri-lg"></i>
                    </button>
                </div>

                <div v-if="isEditing" class="absolute inset-0 flex items-center justify-center bg-black/30 opacity-0 group-hover:opacity-100 transition-opacity rounded-xl cursor-pointer">
                    <i class="ri-camera-line text-white text-3xl"></i>
                    <input type="file" @change="handleImageUpload" accept="image/*" class="absolute inset-0 opacity-0 cursor-pointer">
                </div>
            </div>
            <div class="mt-4 flex items-center justify-between">
                <div>
                   <h2 class="text-sm font-bold text-gray-400 uppercase tracking-widest">{{ product.field_sku || 'N/A' }}</h2>
                   <h1 class="text-xl font-black text-gray-900 leading-tight">{{ product.title }}</h1>
                </div>
                <div v-if="!isEditing" @click="toggleEdit" class="group flex items-center space-x-2 cursor-pointer">
                    <div class="text-2xl font-black text-blue-600 group-hover:text-blue-700 transition-colors">
                        {{ formatPrice(product.field_prix_vente) }} <span class="text-xs">Ar</span>
                    </div>
                    <i class="ri-edit-line text-blue-400 opacity-0 group-hover:opacity-100 transition-opacity"></i>
                </div>
            </div>
        </div>

        <!-- Info Section -->
        <div class="bg-white rounded-2xl shadow-sm p-6 border border-gray-100 space-y-6">
            <div v-if="isEditing" class="space-y-4">
                <div v-if="isBoutiqueProduct">
                    <label class="block text-xs font-bold text-gray-400 uppercase mb-2">Catégorie</label>
                    <input
                        v-model="form.field_category"
                        list="product-detail-category-list"
                        type="text"
                        class="w-full px-4 py-3 bg-gray-50 border-none rounded-xl focus:ring-2 focus:ring-blue-500 font-medium"
                        placeholder="Choisir ou saisir une catégorie"
                    >
                    <datalist id="product-detail-category-list">
                        <option v-for="cat in categories" :key="cat.tid" :value="cat.name" />
                    </datalist>
                    <p v-if="isNewCategory" class="text-[10px] text-amber-600 mt-1 font-medium">
                        Nouvelle catégorie — sera créée à l'enregistrement.
                    </p>
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-400 uppercase mb-2">Nom du Produit</label>
                    <input v-model="form.title" type="text" class="w-full px-4 py-3 bg-gray-50 border-none rounded-xl focus:ring-2 focus:ring-blue-500 font-medium">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-400 uppercase mb-2">Prix de Vente (Ar)</label>
                    <input v-model="form.field_prix_vente" type="number" class="w-full px-4 py-3 bg-gray-50 border-none rounded-xl focus:ring-2 focus:ring-blue-500 font-bold text-blue-600 text-lg">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-400 uppercase mb-2">Description</label>
                    <textarea v-model="form.field_description" rows="4" class="w-full px-4 py-3 bg-gray-50 border-none rounded-xl focus:ring-2 focus:ring-blue-500 text-sm"></textarea>
                </div>
                <div v-if="isProductCommande">
                    <label class="block text-xs font-bold text-gray-400 uppercase mb-2">Lien Taobao / externe</label>
                    <input v-model="form.taobao_url" type="url" inputmode="url" class="w-full px-4 py-3 bg-gray-50 border-none rounded-xl focus:ring-2 focus:ring-blue-500 text-sm" placeholder="https://…">
                </div>

                <div class="pt-2 border-t border-gray-100">
                    <ProductAttributesEditor v-model="form.attributes" />
                </div>

                <div v-if="supportsSearchImage" class="space-y-3 pt-2 border-t border-gray-100">
                    <div class="flex items-center justify-between gap-2">
                        <label class="block text-xs font-bold text-gray-400 uppercase">Texte recherche image (IA)</label>
                        <button
                            type="button"
                            @click="handleGenerateSearchImage"
                            :disabled="generatingSearchImage || uploadingImage"
                            class="shrink-0 inline-flex items-center gap-1.5 px-3 py-2 rounded-xl text-xs font-bold bg-violet-600 text-white hover:bg-violet-700 disabled:opacity-50"
                        >
                            <i v-if="generatingSearchImage" class="ri-loader-4-line animate-spin"></i>
                            <i v-else class="ri-sparkling-2-line"></i>
                            <span>{{ generatingSearchImage ? 'Génération…' : 'Générer avec IA' }}</span>
                        </button>
                    </div>
                    <textarea
                        v-model="form.field_search_image"
                        rows="5"
                        class="w-full px-4 py-3 border border-violet-100 rounded-xl focus:ring-2 focus:ring-violet-500 text-sm bg-violet-50/30"
                        placeholder="Texte pour la recherche par photo sur le catalogue…"
                        :disabled="generatingSearchImage"
                    ></textarea>
                    <p class="text-[10px] text-gray-500">Analyse la photo et remplit nom, catégorie et texte recherche image.</p>
                    <div v-if="searchImageError" class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800 flex gap-2 items-start">
                      <i class="ri-error-warning-line shrink-0"></i>
                      <span>{{ searchImageError }}</span>
                    </div>
                </div>
                
                <button @click="handleSave" :disabled="loading || generatingSearchImage" class="w-full bg-blue-600 text-white py-4 rounded-xl font-bold text-lg shadow-lg shadow-blue-100 active:scale-95 transition-all disabled:opacity-50">
                    {{ loading ? 'Enregistrement...' : 'Enregistrer les modifications' }}
                </button>
            </div>

            <div v-else class="space-y-6">
                <div class="grid grid-cols-1 gap-4">
                    <div class="p-4 bg-orange-50 rounded-2xl">
                        <p class="text-[10px] font-bold text-orange-400 uppercase mb-1">Catégorie</p>
                        <p class="text-sm font-black text-orange-700 truncate">{{ getCategoryName(product) || 'Standard' }}</p>
                    </div>
                </div>

                <div v-if="product.field_description || true">
                    <div class="flex items-center justify-between mb-3 group cursor-pointer" @click="toggleEdit">
                        <h3 class="text-xs font-bold text-gray-400 uppercase">Description</h3>
                        <i class="ri-edit-line text-gray-300 opacity-0 group-hover:opacity-100 transition-opacity"></i>
                    </div>
                    <div class="text-sm text-gray-600 leading-relaxed italic" v-html="product.field_description || 'Aucune description disponible.'"></div>
                </div>

                <div v-if="productAttributes.length" class="space-y-3">
                    <div class="flex items-center justify-between group cursor-pointer" @click="toggleEdit">
                        <h3 class="text-xs font-bold text-gray-400 uppercase">Attributs</h3>
                        <i class="ri-edit-line text-gray-300 opacity-0 group-hover:opacity-100 transition-opacity"></i>
                    </div>
                    <div v-for="attr in productAttributes" :key="attr.name">
                        <p class="text-[11px] font-bold text-gray-500 mb-1.5">{{ attr.name }}</p>
                        <div class="flex flex-wrap gap-1.5">
                            <span v-for="val in attr.values" :key="val" class="px-2.5 py-1 rounded-full bg-blue-50 text-blue-700 text-xs font-medium">{{ val }}<span v-if="attr.details?.[val]" class="text-blue-500 font-normal"> · {{ formatValueDetail(attr.details[val]) }}</span></span>
                        </div>
                    </div>
                </div>

                <div v-if="isProductCommande && taobaoDisplayUrl" class="pt-2">
                    <p class="text-[10px] font-bold text-indigo-400 uppercase mb-2">Lien externe</p>
                    <a
                      :href="taobaoDisplayUrl"
                      target="_blank"
                      rel="noopener noreferrer"
                      class="inline-flex items-center space-x-2 text-sm font-semibold text-indigo-600 break-all"
                      @click.stop
                    >
                      <i class="ri-external-link-line"></i>
                      <span>{{ taobaoDisplayUrl }}</span>
                    </a>
                </div>

                <div class="pt-4 border-t border-gray-50 flex items-center justify-between text-[10px] text-gray-400 font-bold uppercase tracking-wider">
                   <span>Dernière modification: {{ formatDate(product.changed) }}</span>
                   <span class="flex items-center"><i class="ri-user-line mr-1"></i> {{ product.author || 'Admin' }}</span>
                </div>
            </div>
        </div>

        <!-- Stock history (boutique product only — product_commande has no stock field) -->
        <div v-if="!isEditing && isBoutiqueProduct" class="space-y-4">
            <div class="flex items-center justify-between px-2">
                <h3 class="text-xs font-bold text-gray-400 uppercase tracking-widest">Historique des Flux</h3>
                <span class="text-[10px] font-bold text-blue-600 bg-blue-50 px-2 py-0.5 rounded-full">{{ movements.length }} Opérations</span>
            </div>

            <div v-if="movements.length > 0" class="space-y-3">
                <div v-for="m in movements" :key="m.nid" class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center justify-between">
                    <div class="flex items-center space-x-4">
                        <div :class="['w-10 h-10 rounded-xl flex items-center justify-center', m.field_type === 'in' ? 'bg-green-50 text-green-600' : 'bg-red-50 text-red-600']">
                            <i :class="m.field_type === 'in' ? 'ri-arrow-right-down-line' : 'ri-arrow-left-up-line'" class="ri-lg"></i>
                        </div>
                        <div>
                            <p class="text-sm font-bold text-gray-900">{{ m.field_type === 'in' ? 'Entrée de Stock' : 'Sortie de Stock' }}</p>
                            <p class="text-[10px] text-gray-400 font-medium">{{ formatDate(m.created, true) }} • {{ m.author || 'Admin' }}</p>
                        </div>
                    </div>
                    <div class="text-right">
                        <p :class="['text-base font-black', m.field_type === 'in' ? 'text-green-600' : 'text-red-600']">
                            {{ m.field_type === 'in' ? '+' : '-' }}{{ m.field_quantite }}
                        </p>
                        <p class="text-[8px] font-bold text-gray-300 uppercase tracking-tighter truncate max-w-[80px]">{{ m.field_raison || 'Standard' }}</p>
                    </div>
                </div>
            </div>
            
            <div v-else class="bg-white/50 border-2 border-dashed border-gray-100 rounded-2xl py-8 flex flex-col items-center justify-center">
                <i class="ri-history-line text-3xl text-gray-200 mb-2"></i>
                <p class="text-xs text-gray-400 font-bold uppercase tracking-widest">Aucun historique</p>
            </div>
        </div>
      </div>
    </main>

    <!-- Adjustment Modal (boutique only) -->
    <div v-if="isBoutiqueProduct && showAdjustmentModal" class="fixed inset-0 z-[100] flex items-end sm:items-center justify-center bg-black/60 backdrop-blur-sm p-0 sm:p-4">
        <div class="bg-white w-full max-w-lg rounded-t-3xl sm:rounded-3xl p-6 space-y-6 animate-in slide-in-from-bottom duration-300">
            <div class="flex items-center justify-between">
                <div class="flex items-center space-x-3">
                    <div :class="['w-10 h-10 rounded-xl flex items-center justify-center', adjustmentForm.type === 'in' ? 'bg-green-100 text-green-600' : 'bg-red-100 text-red-600']">
                        <i :class="adjustmentForm.type === 'in' ? 'ri-add-line' : 'ri-subtract-line'" class="ri-xl"></i>
                    </div>
                    <div>
                        <h3 class="text-lg font-black text-gray-900">{{ adjustmentForm.type === 'in' ? 'Entrée de Stock' : 'Sortie de Stock' }}</h3>
                        <p class="text-xs text-gray-400 font-bold uppercase tracking-widest">{{ product.title }}</p>
                    </div>
                </div>
                <button @click="showAdjustmentModal = false" class="text-gray-400 hover:text-gray-600">
                    <i class="ri-close-line ri-2x"></i>
                </button>
            </div>

            <div class="space-y-4">
                <div>
                    <label class="block text-[10px] font-bold text-gray-400 uppercase mb-2">Quantité</label>
                    <input v-model="adjustmentForm.quantity" type="number" class="w-full px-5 py-4 bg-gray-50 border-none rounded-2xl focus:ring-2 focus:ring-blue-500 text-xl font-black text-gray-900" placeholder="0">
                </div>
                <div v-if="adjustmentForm.type === 'in'" class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-[10px] font-bold text-gray-400 uppercase mb-2">Prix d'Achat (Ar)</label>
                        <input v-model="adjustmentForm.unit_price" type="number" class="w-full px-5 py-4 bg-gray-50 border-none rounded-2xl focus:ring-2 focus:ring-blue-500 font-bold">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-gray-400 uppercase mb-2">Prix de Vente (Ar)</label>
                        <input v-model="adjustmentForm.sale_price" type="number" class="w-full px-5 py-4 bg-gray-50 border-none rounded-2xl focus:ring-2 focus:ring-blue-500 font-bold">
                    </div>
                </div>
                <div>
                    <label class="block text-[10px] font-bold text-gray-400 uppercase mb-2">Raison / Commentaire</label>
                    <input v-model="adjustmentForm.reason" type="text" class="w-full px-5 py-4 bg-gray-50 border-none rounded-2xl focus:ring-2 focus:ring-blue-500 font-medium" :placeholder="adjustmentForm.type === 'in' ? 'Réapprovisionnement, etc.' : 'Vente, casse, etc.'">
                </div>
            </div>

            <div v-if="adjustmentError" class="p-4 bg-red-50 text-red-600 text-xs font-bold rounded-2xl flex items-center">
                <i class="ri-error-warning-line mr-2"></i>
                {{ adjustmentError }}
            </div>

            <button @click="submitAdjustment" :disabled="loadingAdjustment" class="w-full py-4 rounded-2xl font-black text-lg transition-all active:scale-95 disabled:opacity-50" :class="adjustmentForm.type === 'in' ? 'bg-green-600 text-white shadow-lg shadow-green-100' : 'bg-red-600 text-white shadow-lg shadow-red-100'">
                {{ loadingAdjustment ? 'Traitement...' : 'Confirmer l\'opération' }}
            </button>
        </div>
    </div>

    <!-- Loading State -->
    <div v-else-if="loading" class="flex flex-col items-center justify-center h-screen space-y-4 lg:ml-64">
        <div class="w-12 h-12 border-4 border-blue-600 border-t-transparent rounded-full animate-spin"></div>
        <p class="text-gray-500 font-medium">Récupération des données...</p>
    </div>


    <!-- Success Feedback Overlay -->
    <div v-if="showSuccess" class="fixed inset-0 z-[100] flex items-center justify-center p-6 bg-black/20 pointer-events-none">
        <div class="bg-white rounded-3xl p-6 shadow-2xl flex items-center space-x-4 animate-in fade-in zoom-in duration-300">
            <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center">
                <i class="ri-check-line text-2xl text-green-600"></i>
            </div>
            <p class="font-bold text-gray-900">Modifications enregistrées !</p>
        </div>
    </div>

    <!-- Plein écran image -->
    <teleport to="body">
      <div
        v-if="showLightbox"
        class="fixed inset-0 z-[200] bg-black/95 flex flex-col"
        role="dialog"
        aria-modal="true"
        @keydown.esc="closeLightbox"
      >
        <div class="flex items-center justify-between gap-2 px-3 py-3 pt-[max(0.75rem,env(safe-area-inset-top))] text-white">
          <p class="text-sm font-medium truncate min-w-0">{{ product?.title || 'Photo produit' }}</p>
          <div class="flex items-center gap-1 shrink-0">
            <button
              type="button"
              class="px-3 py-2 rounded-xl text-xs font-semibold bg-white/10 hover:bg-white/20 inline-flex items-center gap-1.5"
              @click="copyProductImage"
            >
              <i :class="copyFeedback === 'image' ? 'ri-check-line text-emerald-400' : 'ri-file-copy-line'"></i>
              {{ copyFeedback === 'image' ? 'Copiée' : 'Copier' }}
            </button>
            <button
              type="button"
              class="px-3 py-2 rounded-xl text-xs font-semibold bg-white/10 hover:bg-white/20 inline-flex items-center gap-1.5"
              @click="copyProductImageUrl"
            >
              <i :class="copyFeedback === 'url' ? 'ri-check-line text-emerald-400' : 'ri-link'"></i>
              {{ copyFeedback === 'url' ? 'Lien copié' : 'Lien' }}
            </button>
            <a
              v-if="fullImageUrl"
              :href="fullImageUrl"
              target="_blank"
              rel="noopener noreferrer"
              class="px-3 py-2 rounded-xl text-xs font-semibold bg-white/10 hover:bg-white/20 inline-flex items-center gap-1.5"
            >
              <i class="ri-external-link-line"></i>
              Ouvrir
            </a>
            <button
              type="button"
              class="p-2 rounded-xl bg-white/10 hover:bg-white/20"
              aria-label="Fermer"
              @click="closeLightbox"
            >
              <i class="ri-close-line text-xl"></i>
            </button>
          </div>
        </div>
        <button
          type="button"
          class="flex-1 min-h-0 flex items-center justify-center p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] cursor-zoom-out"
          @click="closeLightbox"
        >
          <img
            :src="lightboxImage"
            alt="Photo produit plein écran"
            class="max-w-full max-h-full object-contain select-none"
            @click.stop
          >
        </button>
      </div>
    </teleport>
  </div>
</template>

<script setup>
import { ref, onMounted, computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useProductStore } from '../stores/useProductStore';
import { proxyImage, resolveImageUrl } from '../services/image';
import { generateProductSearchImage, getApiErrorMessage } from '../services/api';
import { getLinkFieldUri } from '../utils/drupalLink';
import { storeToRefs } from 'pinia';
import ProductAttributesEditor from '../components/ProductAttributesEditor.vue';
import { parseProductAttributes, formatValueDetail } from '../utils/productAttributes';

const route = useRoute();
const router = useRouter();
const productStore = useProductStore();
const { loading, categories } = storeToRefs(productStore);

const productBundle = computed(() => route.meta.productBundle || 'product');
const isBoutiqueProduct = computed(() => productBundle.value === 'product');
const isProductCommande = computed(() => productBundle.value === 'product_commande');
const supportsSearchImage = computed(() => isBoutiqueProduct.value || isProductCommande.value);
const taobaoDisplayUrl = computed(() => getLinkFieldUri(product.value?.field_taobao_url));
const productAttributes = computed(() => parseProductAttributes(product.value?.field_attributs));

const product = ref(null);
const movements = ref([]);
const isEditing = ref(false);
const uploadingImage = ref(false);
const generatingSearchImage = ref(false);
const searchImageError = ref('');
const pendingImageFile = ref(null);
const showSuccess = ref(false);
const showLightbox = ref(false);
const copyFeedback = ref('');
let copyFeedbackTimer = null;

// Stock Adjustment State
const showAdjustmentModal = ref(false);
const loadingAdjustment = ref(false);
const adjustmentError = ref('');
const adjustmentForm = ref({
    type: 'in', // 'in' or 'out'
    quantity: 0,
    unit_price: 0,
    sale_price: 0,
    reason: ''
});

const form = ref({
    title: '',
    field_prix_vente: 0,
    field_description: '',
    field_category: '',
    field_search_image: '',
    media_id: '',
    taobao_url: '',
    attributes: [],
});

const isNewCategory = computed(() => {
    const cat = (form.value.field_category || '').trim();
    if (!cat) return false;
    return !categories.value.some((c) => (c.name || '').trim().toLowerCase() === cat.toLowerCase());
});

const matchCategoryFromAi = (guess, categoryList) => {
    if (!guess || !categoryList?.length) return '';
    const normalized = guess.toLowerCase().trim();
    const exact = categoryList.find((c) => (c.name || '').toLowerCase().trim() === normalized);
    if (exact) return exact.name;
    const partial = categoryList.find((c) => {
        const name = (c.name || '').toLowerCase().trim();
        return name.includes(normalized) || normalized.includes(name);
    });
    if (partial) return partial.name;
    const guessParts = normalized.split(/[\s/|,;-]+/).filter((p) => p.length >= 3);
    for (const cat of categoryList) {
        const name = (cat.name || '').toLowerCase().trim();
        if (guessParts.some((part) => name.includes(part) || part.includes(name))) {
            return cat.name;
        }
    }
    return '';
};

const cleanCategoryGuess = (guess) => {
    if (!guess) return '';
    let name = guess.trim().replace(/^catégorie\s*:\s*/i, '');
    if (name.includes('/')) {
        const parts = name.split('/').map((p) => p.trim()).filter(Boolean);
        name = parts[0] || name;
    }
    if (!name) return '';
    return name.charAt(0).toUpperCase() + name.slice(1);
};

const resolveCategoryFromAi = (guess, categoryList) => {
    const matched = matchCategoryFromAi(guess, categoryList);
    if (matched) return matched;
    return cleanCategoryGuess(guess);
};

const applyAiAnalysis = (data) => {
    const analysis = data?.analysis;
    if (!analysis) return;

    if (data.field_search_image) {
        form.value.field_search_image = data.field_search_image;
    }
    if (analysis.title_guess) {
        form.value.title = analysis.title_guess.trim();
    }
    const resolvedCategory = resolveCategoryFromAi(analysis.category_guess, categories.value);
    if (resolvedCategory) {
        form.value.field_category = resolvedCategory;
    }
};

const productSearchImageDisplay = computed(() => {
    const raw = product.value?.field_search_image;
    if (!raw) return '';
    if (typeof raw === 'string') return raw.trim();
    if (typeof raw === 'object' && raw.value) return String(raw.value).trim();
    return '';
});

const displayImage = computed(() => {
    if (form.value.localImage) return form.value.localImage;
    return getProductImage(product.value);
});

const rawProductImageUrl = computed(() => {
  if (form.value.localImage) return form.value.localImage;
  return getRawProductImageUrl(product.value);
});

const fullImageUrl = computed(() => resolveImageUrl(rawProductImageUrl.value));

const lightboxImage = computed(() => {
  if (form.value.localImage) return form.value.localImage;
  const raw = getRawProductImageUrl(product.value);
  if (!raw) return displayImage.value;
  return proxyImage(raw, { w: 1600, fit: 'inside' });
});

const getRawProductImageUrl = (p) => {
  if (!p) return '';
  if (p.field_media_image?.image?.url) return p.field_media_image.image.url;
  if (p.field_images?.[0]?.image?.url) return p.field_images[0].image.url;
  return '';
};

const getProductImage = (p) => {
  const url = getRawProductImageUrl(p) || 'https://readdy.ai/api/search-image?query=icon%2C%20generic%20product';
  return proxyImage(url, { w: 400, h: 400, fit: 'cover' });
};

const onImageClick = () => {
  if (isEditing.value) return;
  openLightbox();
};

const openLightbox = () => {
  if (!displayImage.value) return;
  showLightbox.value = true;
};

const closeLightbox = () => {
  showLightbox.value = false;
};

const flashCopyFeedback = (kind) => {
  copyFeedback.value = kind;
  if (copyFeedbackTimer) clearTimeout(copyFeedbackTimer);
  copyFeedbackTimer = setTimeout(() => {
    copyFeedback.value = '';
  }, 1800);
};

const copyProductImageUrl = async () => {
  const url = fullImageUrl.value || lightboxImage.value;
  if (!url) return;
  try {
    await navigator.clipboard.writeText(url);
    flashCopyFeedback('url');
  } catch (e) {
    alert('Impossible de copier le lien.');
  }
};

const copyProductImage = async () => {
  const url = lightboxImage.value || displayImage.value;
  if (!url) return;
  try {
    if (url.startsWith('data:')) {
      const res = await fetch(url);
      const blob = await res.blob();
      await navigator.clipboard.write([new ClipboardItem({ [blob.type || 'image/png']: blob })]);
      flashCopyFeedback('image');
      return;
    }
    const res = await fetch(url, { mode: 'cors' });
    if (!res.ok) throw new Error('fetch failed');
    const blob = await res.blob();
    const type = blob.type && blob.type.startsWith('image/') ? blob.type : 'image/png';
    await navigator.clipboard.write([new ClipboardItem({ [type]: blob })]);
    flashCopyFeedback('image');
  } catch (e) {
    // Fallback: copy URL if image clipboard is blocked (CORS / browser).
    try {
      await navigator.clipboard.writeText(fullImageUrl.value || url);
      flashCopyFeedback('url');
    } catch (_) {
      alert('Impossible de copier l’image. Essayez « Lien ».');
    }
  }
};

const getCategoryName = (p) => {
  if (!p) return null;
  if (p.field_category && p.field_category.title) return p.field_category.title;
  if (Array.isArray(p.field_category) && p.field_category.length > 0) return p.field_category[0].title;
  return null;
};

const formatPrice = (price) => {
  if (!price) return '0';
  return Number(price).toLocaleString('fr-MG');
};

const formatDate = (timestamp, includeTime = false) => {
  if (!timestamp) return 'Jamais';
  const date = isNaN(timestamp) ? new Date(timestamp) : new Date(timestamp * 1000);
  
  if (includeTime) {
    return date.toLocaleString('fr-FR', { 
        day: 'numeric', 
        month: 'short', 
        hour: '2-digit', 
        minute: '2-digit' 
    });
  }
  
  return date.toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' });
};

const loadProduct = async () => {
    const id = route.params.id;
    const bundle = productBundle.value;
    let p = bundle === 'product' ? productStore.getProductById(id) : null;
    // La liste en cache peut ne pas contenir field_attributs : recharger le détail.
    if (!p || p.field_attributs === undefined) {
        p = (await productStore.fetchProductDetail(id, bundle)) || p;
    }
    product.value = p;
    
    if (p) {
        form.value = {
            title: p.title,
            field_prix_vente: p.field_prix_vente,
            field_description: p.field_description || '',
            field_category: getCategoryName(p) || '',
            field_search_image: extractSearchImage(p),
            localImage: null,
            media_id: '',
            taobao_url: getLinkFieldUri(p.field_taobao_url),
            attributes: parseProductAttributes(p.field_attributs),
        };
        pendingImageFile.value = null;
        searchImageError.value = '';
        if (bundle === 'product') {
            movements.value = await productStore.fetchProductMovements(id);
        } else {
            movements.value = [];
        }
    }
};

const toggleEdit = () => {
    isEditing.value = !isEditing.value;
};

const openAdjustment = (type) => {
    adjustmentForm.value = {
        type: type,
        quantity: 0,
        unit_price: 0,
        sale_price: product.value.field_prix_vente || 0,
        reason: ''
    };
    adjustmentError.value = '';
    showAdjustmentModal.value = true;
};

const submitAdjustment = async () => {
    if (adjustmentForm.value.quantity <= 0) {
        adjustmentError.value = "La quantité doit être supérieure à 0.";
        return;
    }

    if (adjustmentForm.value.type === 'out' && parseInt(product.value.field_quantite_disponible || 0) < adjustmentForm.value.quantity) {
        adjustmentError.value = "Stock insuffisant pour cette sortie.";
        return;
    }

    loadingAdjustment.value = true;
    adjustmentError.value = '';

    try {
        const result = await productStore.recordStockMovement({
            product_nid: product.value.nid,
            product_title: product.value.title,
            quantity: adjustmentForm.value.quantity,
            unit_price: adjustmentForm.value.unit_price,
            sale_price: adjustmentForm.value.sale_price,
            date: new Date().toISOString().split('T')[0],
            reason: adjustmentForm.value.reason,
            type: adjustmentForm.value.type
        });

        if (result.success) {
            showAdjustmentModal.value = false;
            // Success feedback already exists for edits, maybe we can reuse or just reload
            showSuccess.value = true;
            setTimeout(() => {
                showSuccess.value = false;
                loadProduct(); // Refresh data and history
            }, 1000);
        } else {
            adjustmentError.value = "Erreur lors de l'enregistrement.";
        }
    } catch (e) {
        console.error(e);
        adjustmentError.value = "Une erreur est survenue.";
    } finally {
        loadingAdjustment.value = false;
    }
};

const extractSearchImage = (p) => {
    const raw = p?.field_search_image;
    if (!raw) return '';
    if (typeof raw === 'string') return raw.trim();
    if (typeof raw === 'object' && raw.value) return String(raw.value).trim();
    return '';
};

const handleImageUpload = async (event) => {
    const file = event.target.files[0];
    if (file) {
        pendingImageFile.value = file;
        const reader = new FileReader();
        reader.onload = (e) => {
            form.value.localImage = e.target.result;
        };
        reader.readAsDataURL(file);

        uploadingImage.value = true;
        try {
            const result = await productStore.uploadImage(file);
            if (result.success) {
                form.value.media_id = result.id;
            } else {
                alert("Erreur de téléchargement");
            }
        } catch (e) {
            console.error(e);
        } finally {
            uploadingImage.value = false;
        }
    }
};

const handleGenerateSearchImage = async () => {
    if (!product.value?.nid || generatingSearchImage.value) return;
    generatingSearchImage.value = true;
    searchImageError.value = '';
    try {
        if (!categories.value?.length) {
            await productStore.fetchCategories();
        }
        const res = await generateProductSearchImage(product.value.nid, pendingImageFile.value);
        const data = res?.data;
        if (!data?.status) {
            throw new Error(data?.message || 'Génération IA échouée.');
        }
        applyAiAnalysis(data);
        if (product.value) {
            product.value.field_search_image = form.value.field_search_image;
        }
        showSuccess.value = true;
        setTimeout(() => { showSuccess.value = false; }, 1500);
    } catch (e) {
        searchImageError.value = getApiErrorMessage(e, 'Erreur lors de la génération IA.');
    } finally {
        generatingSearchImage.value = false;
    }
};

const handleSave = async () => {
    const result = await productStore.updateProduct(product.value.nid, form.value, productBundle.value);
    if (result.success) {
        if (isBoutiqueProduct.value) {
            await productStore.fetchCategories();
        }
        showSuccess.value = true;
        setTimeout(() => {
            showSuccess.value = false;
            isEditing.value = false;
            loadProduct();
        }, 1500);
    } else {
        alert(result.message);
    }
};

const goBack = () => {
    if (productBundle.value === 'product_commande') {
        router.push('/sur-commande/products');
    } else {
        router.back();
    }
};

onMounted(async () => {
    await productStore.fetchCategories();
    await loadProduct();
});
</script>

<style scoped>
.animate-in {
    animation: animate-in 0.3s ease-out;
}
@keyframes animate-in {
    from {
        opacity: 0;
        transform: scale(0.95) translateY(10px);
    }
    to {
        opacity: 1;
        transform: scale(1) translateY(0);
    }
}
</style>
