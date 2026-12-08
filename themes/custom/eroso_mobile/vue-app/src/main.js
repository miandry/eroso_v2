import { createApp } from 'vue'
import { createRouter, createWebHistory } from 'vue-router'

import App from './App.vue'
import About from './pages/About.vue'
import LoginPage from './pages/LoginPage.vue'
import ProductList from './pages/ProductList.vue'
import ProductInsert from './pages/ProductInsert.vue'
import ProductDetail from './pages/ProductDetail.vue'
import StockInsertPage from './pages/StockInsertPage.vue'
import StockListPage from './pages/StockListPage.vue'
import StatisticsPage from './pages/StatisticsPage.vue'
import CommandesPage from './pages/CommandesPage.vue'
import OrderLocalLivraisonPage from './pages/OrderLocalLivraisonPage.vue'
import CaisseLocalePage from './pages/CaisseLocalePage.vue'
import FrontDeskPage from './pages/FrontDeskPage.vue'
import SurCommandeHomePage from './pages/eroso_commande/SurCommandeHomePage.vue'
import ProductListCommande from './pages/eroso_commande/ProductListCommande.vue'
import ProductInsertCommande from './pages/eroso_commande/ProductInsertCommande.vue'
import CaisseCommandePage from './pages/eroso_commande/CaisseCommandePage.vue'
import OrderListCommande from './pages/eroso_commande/OrderListCommande.vue'
import OrderCommandeLivraisonPage from './pages/eroso_commande/OrderCommandeLivraisonPage.vue'
import OrderDetailCommande from './pages/eroso_commande/OrderDetailCommande.vue'
import AiSettingsPage from './pages/AiSettingsPage.vue'
import PublicCatalogPage from './pages/PublicCatalogPage.vue'
import PublicProductPage from './pages/PublicProductPage.vue'
import PublicFindPage from './pages/PublicFindPage.vue'
import PublicPricingSettingsPage from './pages/PublicPricingSettingsPage.vue'
import DemandesWebPage from './pages/dashboard/DemandesWebPage.vue'
import CaisseJournalPage from './pages/dashboard/CaisseJournalPage.vue'
import FinanceDashboardPage from './pages/dashboard/FinanceDashboardPage.vue'
import CategorySalesPage from './pages/dashboard/CategorySalesPage.vue'
import AnomaliesPage from './pages/dashboard/AnomaliesPage.vue'
import StatusOrdersPage from './pages/dashboard/StatusOrdersPage.vue'
import OrderDetailDashboardPage from './pages/dashboard/OrderDetailDashboardPage.vue'
import ClientOrdersPage from './pages/dashboard/ClientOrdersPage.vue'
import LivraisonHomePage from './pages/livraison/LivraisonHomePage.vue'
import LivraisonOrdersPage from './pages/livraison/LivraisonOrdersPage.vue'
import LivreursPage from './pages/livraison/LivreursPage.vue'
import LivreurDetailPage from './pages/livraison/LivreurDetailPage.vue'
import LivraisonDetailPage from './pages/livraison/LivraisonDetailPage.vue'
import LivraisonEtiquettesPage from './pages/livraison/LivraisonEtiquettesPage.vue'
import { EROSO_APP_STORAGE_KEY, EROSO_APPS, getHomePathForApp, clearSelectedApp, isAdminUser } from './config/appContext'

const spaceBoutique = { space: 'boutique' }
const spaceSurCommande = { space: 'sur_commande' }
const spaceDashboard = { space: 'dashboard', requiresAdmin: true }
const spaceLivraison = { space: 'livraison' }

const routes = [
  { path: '/home', component: PublicCatalogPage, name: 'public-home', meta: { public: true } },
  { path: '/home/:id', component: PublicProductPage, name: 'public-product', meta: { public: true } },
  { path: '/trouver', component: PublicFindPage, name: 'public-find', meta: { public: true } },
  { path: '/front-desk', component: FrontDeskPage, name: 'front-desk' },
  { path: '/', component: StatisticsPage, meta: spaceBoutique },
  { path: '/login', component: LoginPage, name: 'login' },
  { path: '/about', component: About, meta: spaceBoutique },
  { path: '/products', component: ProductList, meta: spaceBoutique },
  { path: '/stock-insert', component: StockInsertPage, meta: spaceBoutique },
  { path: '/stock-list', component: StockListPage, meta: spaceBoutique },
  { path: '/caisse-locale', component: CaisseLocalePage, meta: spaceBoutique },
  { path: '/product-insert', component: ProductInsert, meta: spaceBoutique },
  { path: '/product/:id', component: ProductDetail, meta: spaceBoutique },
  { path: '/statistics', component: StatisticsPage, meta: spaceBoutique },
  { path: '/commandes', component: CommandesPage, meta: spaceBoutique },
  { path: '/commandes/en-livraison', component: OrderLocalLivraisonPage, meta: spaceBoutique },
  { path: '/settings', component: AiSettingsPage },
  { path: '/settings/prix-public', component: PublicPricingSettingsPage },
  { path: '/sur-commande/products', component: ProductListCommande, meta: spaceSurCommande },
  { path: '/sur-commande/caisse', component: CaisseCommandePage, meta: spaceSurCommande },
  { path: '/sur-commande/orders', component: OrderListCommande, meta: spaceSurCommande },
  { path: '/sur-commande/en-livraison', component: OrderCommandeLivraisonPage, meta: spaceSurCommande },
  { path: '/sur-commande/order/:nid', component: OrderDetailCommande, meta: spaceSurCommande },
  { path: '/sur-commande/product-insert', component: ProductInsertCommande, meta: spaceSurCommande },
  { path: '/sur-commande/product/:id', component: ProductDetail, meta: { space: 'sur_commande', productBundle: 'product_commande' } },
  { path: '/sur-commande', component: SurCommandeHomePage, name: 'sur-commande-home', meta: spaceSurCommande },
  { path: '/dashboard', component: FinanceDashboardPage, meta: spaceDashboard },
  { path: '/dashboard/categories', component: CategorySalesPage, meta: spaceDashboard },
  { path: '/dashboard/anomalies', component: AnomaliesPage, meta: spaceDashboard },
  { path: '/dashboard/commandes', component: ClientOrdersPage, meta: spaceDashboard },
  { path: '/dashboard/demandes-web', component: DemandesWebPage, meta: spaceDashboard },
  { path: '/dashboard/caisse', component: CaisseJournalPage, meta: spaceDashboard },
  { path: '/dashboard/statut/:space/:status', component: StatusOrdersPage, meta: spaceDashboard },
  { path: '/dashboard/commande/:space/:nid', component: OrderDetailDashboardPage, meta: spaceDashboard },
  { path: '/livraison', component: LivraisonHomePage, meta: spaceLivraison },
  { path: '/livraison/commandes', component: LivraisonOrdersPage, meta: spaceLivraison },
  { path: '/livraison/voir/:space(boutique|commande)/:nid(\\d+)', component: OrderDetailDashboardPage, meta: spaceLivraison },
  { path: '/livraison/livraisons/:nid(\\d+)', component: LivraisonDetailPage, meta: spaceLivraison },
  { path: '/livraison/livraisons/:nid(\\d+)/etiquettes', component: LivraisonEtiquettesPage, meta: spaceLivraison },
  { path: '/livraison/livreurs', component: LivreursPage, meta: spaceLivraison },
  { path: '/livraison/livreurs/:nid(\\d+)', component: LivreurDetailPage, meta: spaceLivraison },
  { path: '/livraison/commande/:nid(\\d+)', component: OrderDetailCommande, meta: spaceLivraison },
]

const router = createRouter({
  history: createWebHistory(),
  routes,
})

// Navigation Guard: public /home for guests; commercial space + auth when logged in.
router.beforeEach((to, from, next) => {
  const token = localStorage.getItem('token');
  const app = localStorage.getItem(EROSO_APP_STORAGE_KEY);

  if (to.meta.public) {
    next();
    return;
  }

  // Not logged in: default entry is the public catalogue (/home).
  if (!token) {
    if (to.path === '/login' || to.path === '/front-desk') {
      next();
      return;
    }
    next('/home');
    return;
  }

  // Space stored for a previous (admin) session but not allowed for this user.
  if (app && EROSO_APPS[app]?.adminOnly && !isAdminUser()) {
    clearSelectedApp();
    next('/front-desk');
    return;
  }

  if (!app && to.path !== '/front-desk') {
    next('/front-desk');
    return;
  }

  // Logged-in users with an app already chosen should not stay on the picker (bookmark / back).
  if (to.path === '/front-desk' && token && app) {
    next(getHomePathForApp(app));
    return;
  }

  if (to.path === '/login' && token) {
    next(getHomePathForApp(app));
    return;
  }

  // Boutique routes vs Eroso sur commande — each space only sees its own screens.
  if (token && app && to.meta.space && to.meta.space !== app) {
    next(getHomePathForApp(app));
    return;
  }

  if (to.meta.requiresAdmin && !isAdminUser()) {
    next(getHomePathForApp(app));
    return;
  }

  next();
});
import { createPinia } from 'pinia'

const pinia = createPinia()

document.addEventListener("DOMContentLoaded", () => {
  const el = document.querySelector('#vue-app')
  if (el) {
    createApp(App).use(router).use(pinia).mount('#vue-app')
  }
})
