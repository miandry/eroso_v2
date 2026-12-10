<template>
  <div class="relative z-[100]">
    <!-- Overlay -->
    <transition name="fade">
      <div v-if="isSidebarOpen" @click="uiStore.closeSidebar" class="fixed inset-0 bg-black/50 backdrop-blur-sm transition-opacity lg:hidden"></div>
    </transition>

    <!-- Sidebar Wrapper -->
    <div 
      :class="['fixed top-0 left-0 h-full w-64 bg-white shadow-2xl transform transition-transform duration-300 ease-in-out flex flex-col lg:translate-x-0 lg:shadow-none lg:border-r lg:border-gray-200', 
               isSidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0']"
    >
      <!-- Header / User Info -->
      <div class="shrink-0 p-4 sm:p-6 border-b border-gray-100 flex items-center justify-between">
        <div class="flex items-center space-x-3">
          <div class="w-10 h-10 bg-blue-600 rounded-full flex items-center justify-center text-white font-bold">
            {{ username ? username.charAt(0).toUpperCase() : 'U' }}
          </div>
          <div class="min-w-0">
            <h2 class="text-sm font-bold text-gray-900 truncate">{{ username || 'Utilisateur' }}</h2>
            <p class="text-[10px] text-gray-500 uppercase tracking-wider font-semibold">{{ roleLabel }}</p>
            <p v-if="spaceLabel" class="text-[11px] text-blue-600 font-medium truncate mt-0.5">{{ spaceLabel }}</p>
          </div>
        </div>
        <button @click="uiStore.closeSidebar" class="p-2 text-gray-400 hover:text-gray-600 lg:hidden">
          <i class="ri-close-line ri-lg"></i>
        </button>
      </div>

      <!-- Navigation scrollable -->
      <div v-if="isBoutiqueSpace" class="sidebar-nav-scroll flex-1 min-h-0 overflow-y-auto overscroll-contain p-4 space-y-2">
        <div class="px-2 py-2 text-[10px] font-bold text-gray-400 uppercase tracking-widest">Menu Principal</div>

        <router-link v-if="isAdmin" to="/statistics" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-blue-50 hover:text-blue-600 group">
          <i class="ri-home-4-line text-lg"></i>
          <span class="text-sm font-medium">Tableau de bord</span>
        </router-link>

        <router-link to="/products" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-blue-50 hover:text-blue-600 group">
          <i class="ri-box-3-line text-lg"></i>
          <span class="text-sm font-medium">Produits Disponibles</span>
        </router-link>

        <router-link to="/commandes" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-blue-50 hover:text-blue-600 group">
          <i class="ri-shopping-bag-line text-lg"></i>
          <span class="text-sm font-medium">Commandes</span>
        </router-link>

        <router-link to="/commandes/en-livraison" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-sky-50 hover:text-sky-700 group">
          <i class="ri-truck-line text-lg"></i>
          <span class="text-sm font-medium">Envoi livreur</span>
        </router-link>

        <router-link to="/caisse-locale" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-green-50 hover:text-green-600 group">
          <i class="ri-store-2-line text-lg"></i>
          <span class="text-sm font-medium">Caisse locale</span>
        </router-link>

        <router-link to="/stock-list" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-purple-50 hover:text-purple-600 group">
          <i class="ri-stack-line text-lg"></i>
          <span class="text-sm font-medium">Mouvements stock</span>
        </router-link>

        <router-link to="/stock-insert" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-purple-50 hover:text-purple-600 group">
          <i class="ri-arrow-up-down-line text-lg"></i>
          <span class="text-sm font-medium">Nouveau mouvement</span>
        </router-link>

        <div class="my-4 border-t border-gray-100"></div>
        <div class="px-2 py-2 text-[10px] font-bold text-gray-400 uppercase tracking-widest">Paramètres</div>

        <router-link to="/settings" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-blue-50 hover:text-blue-600 group">
          <i class="ri-settings-3-line text-lg"></i>
          <span class="text-sm font-medium">Réglages IA</span>
        </router-link>
      </div>

      <div v-else-if="isDashboardSpace" class="sidebar-nav-scroll flex-1 min-h-0 overflow-y-auto overscroll-contain p-4 space-y-2">
        <div class="px-2 py-2 text-[10px] font-bold text-gray-400 uppercase tracking-widest">Tableau de bord</div>

        <router-link to="/dashboard" active-class="" exact-active-class="router-link-active" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-amber-50 hover:text-amber-700 group">
          <i class="ri-line-chart-line text-lg"></i>
          <span class="text-sm font-medium">État financier</span>
        </router-link>

        <router-link to="/dashboard/commandes" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-amber-50 hover:text-amber-700 group">
          <i class="ri-file-list-3-line text-lg"></i>
          <span class="text-sm font-medium">Commandes</span>
        </router-link>

        <router-link to="/dashboard/caisse" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-amber-50 hover:text-amber-700 group">
          <i class="ri-safe-2-line text-lg"></i>
          <span class="text-sm font-medium">Caisse (avances)</span>
        </router-link>

        <router-link to="/dashboard/demandes-web" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-amber-50 hover:text-amber-700 group">
          <i class="ri-global-line text-lg"></i>
          <span class="text-sm font-medium">Demandes web</span>
        </router-link>

        <router-link to="/dashboard/categories" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-amber-50 hover:text-amber-700 group">
          <i class="ri-price-tag-3-line text-lg"></i>
          <span class="text-sm font-medium">Ventes par catégorie</span>
        </router-link>

        <router-link to="/dashboard/anomalies" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-amber-50 hover:text-amber-700 group">
          <i class="ri-alarm-warning-line text-lg"></i>
          <span class="text-sm font-medium">Anomalies</span>
        </router-link>

        <div class="my-4 border-t border-gray-100"></div>
        <div class="px-2 py-2 text-[10px] font-bold text-gray-400 uppercase tracking-widest">Paramètres</div>
        <router-link to="/settings" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-amber-50 hover:text-amber-700 group">
          <i class="ri-settings-3-line text-lg"></i>
          <span class="text-sm font-medium">Réglages IA</span>
        </router-link>

        <router-link to="/settings/prix-public" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-amber-50 hover:text-amber-700 group">
          <i class="ri-money-dollar-circle-line text-lg"></i>
          <span class="text-sm font-medium">Prix page publique</span>
        </router-link>
      </div>

      <div v-else-if="isLivraisonSpace" class="sidebar-nav-scroll flex-1 min-h-0 overflow-y-auto overscroll-contain p-4 space-y-2">
        <div class="px-2 py-2 text-[10px] font-bold text-gray-400 uppercase tracking-widest">Livraison</div>

        <router-link to="/livraison" active-class="" exact-active-class="router-link-active" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-sky-50 hover:text-sky-700 group">
          <i class="ri-home-4-line text-lg"></i>
          <span class="text-sm font-medium">Accueil livraison</span>
        </router-link>

        <router-link to="/livraison/commandes" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-sky-50 hover:text-sky-700 group">
          <i class="ri-truck-line text-lg"></i>
          <span class="text-sm font-medium">Commandes à livrer</span>
        </router-link>

        <router-link to="/livraison/livreurs" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-sky-50 hover:text-sky-700 group">
          <i class="ri-e-bike-2-line text-lg"></i>
          <span class="text-sm font-medium">Livreurs (colis)</span>
        </router-link>
      </div>

      <div v-else class="sidebar-nav-scroll flex-1 min-h-0 overflow-y-auto overscroll-contain p-4 space-y-2">
        <div class="px-2 py-2 text-[10px] font-bold text-gray-400 uppercase tracking-widest">Sur commande</div>

        <router-link to="/sur-commande" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-indigo-50 hover:text-indigo-700 group">
          <i class="ri-home-4-line text-lg"></i>
          <span class="text-sm font-medium">Accueil</span>
        </router-link>

        <router-link to="/sur-commande/products" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-indigo-50 hover:text-indigo-700 group">
          <i class="ri-box-3-line text-lg"></i>
          <span class="text-sm font-medium">Catalogue</span>
        </router-link>

        <router-link to="/sur-commande/product-insert" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-indigo-50 hover:text-indigo-700 group">
          <i class="ri-add-circle-line text-lg"></i>
          <span class="text-sm font-medium">Nouveau produit</span>
        </router-link>

        <router-link to="/sur-commande/caisse" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-violet-50 hover:text-violet-700 group">
          <i class="ri-store-2-line text-lg"></i>
          <span class="text-sm font-medium">Caisse sur commande</span>
        </router-link>

        <router-link to="/sur-commande/orders" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-indigo-50 hover:text-indigo-700 group">
          <i class="ri-file-list-3-line text-lg"></i>
          <span class="text-sm font-medium">Commandes (order_commande)</span>
        </router-link>

        <router-link to="/sur-commande/en-livraison" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-orange-50 hover:text-orange-700 group">
          <i class="ri-truck-line text-lg"></i>
          <span class="text-sm font-medium">En livraison</span>
        </router-link>

        <div class="my-4 border-t border-gray-100"></div>
        <div class="px-2 py-2 text-[10px] font-bold text-gray-400 uppercase tracking-widest">Paramètres</div>
        <router-link to="/settings" @click="uiStore.closeSidebar" class="flex items-center space-x-3 px-3 py-3 rounded-xl transition-colors text-gray-600 hover:bg-indigo-50 hover:text-indigo-700 group">
          <i class="ri-settings-3-line text-lg"></i>
          <span class="text-sm font-medium">Réglages IA</span>
        </router-link>
      </div>

      <!-- Footer / Logout -->
      <div class="shrink-0 w-full p-4 pb-[max(1rem,env(safe-area-inset-bottom))] bg-gray-50 border-t border-gray-100 space-y-2">
        <button
          type="button"
          @click="goChangeSpace"
          class="w-full flex items-center justify-center space-x-2 bg-white border border-gray-200 text-gray-700 py-2.5 rounded-xl text-sm font-semibold hover:bg-gray-50 transition-colors"
        >
          <i class="ri-exchange-line"></i>
          <span>Changer d’espace</span>
        </button>
        <button @click="handleLogout" class="w-full flex items-center justify-center space-x-2 bg-red-50 text-red-600 py-3 rounded-xl font-bold hover:bg-red-100 transition-colors">
          <i class="ri-logout-box-r-line"></i>
          <span>Déconnexion</span>
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useUIStore } from '../stores/useUIStore';
import { logout, logoutCrud } from '../services/api';
import { clearSelectedApp, getSelectedAppMeta, getSelectedAppId, SPACE_BOUTIQUE, SPACE_DASHBOARD, SPACE_LIVRAISON } from '../config/appContext';

const router = useRouter();
const route = useRoute();
const uiStore = useUIStore();
// The selected space lives in localStorage (not reactive): re-read it on every navigation.
const appId = computed(() => (route.fullPath, getSelectedAppId()));
const spaceLabel = computed(() => (appId.value, getSelectedAppMeta()?.title || ''));
const isBoutiqueSpace = computed(() => appId.value === SPACE_BOUTIQUE);
const isDashboardSpace = computed(() => appId.value === SPACE_DASHBOARD);
const isLivraisonSpace = computed(() => appId.value === SPACE_LIVRAISON);
const isSidebarOpen = computed(() => uiStore.isSidebarOpen);

const username = localStorage.getItem('username');

const roles = computed(() => {
  try {
    const parsed = JSON.parse(localStorage.getItem('roles') || '[]');
    return Array.isArray(parsed) ? parsed : [];
  } catch (e) {
    return [];
  }
});

const isAdmin = computed(() => roles.value.includes('administrator'));

const roleLabel = computed(() => {
  if (isAdmin.value) return 'Admin Panel';
  if (roles.value.includes('content_editor')) return 'Éditeur';
  return 'Utilisateur';
});

const goChangeSpace = () => {
  clearSelectedApp();
  uiStore.closeSidebar();
  router.push('/front-desk');
};

const handleLogout = async () => {
  // Best effort: invalidate server token + clear HTTP-only cookie.
  try {
    await logout();
  } catch (e) {
    try {
      await logoutCrud();
    } catch (_) {
      // ignore - local logout still happens
    }
  } finally {
    localStorage.removeItem('token');
    localStorage.removeItem('username');
    localStorage.removeItem('uid');
    localStorage.removeItem('roles');
    Object.keys(localStorage)
      .filter((k) => k.startsWith('eroso.livraison.selection.'))
      .forEach((k) => localStorage.removeItem(k));
    uiStore.closeSidebar();
    router.push('/login');
  }
};
</script>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.3s ease;
}

.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}

.router-link-active {
  background-color: rgb(239 246 255);
  color: rgb(37 99 235);
}

.router-link-active i {
  color: rgb(37 99 235);
}

.sidebar-nav-scroll {
  -webkit-overflow-scrolling: touch;
}
</style>
