import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { VitePWA } from 'vite-plugin-pwa'
import { resolve } from 'path'
import { createHash } from 'crypto'
import { readFileSync, writeFileSync, existsSync } from 'fs'

// spa.html is served as a static file, so the bundle URL needs a content hash
// or browsers / the service worker keep running the previous app.js.
function spaHtmlCacheBust() {
  return {
    name: 'spa-html-cache-bust',
    apply: 'build',
    closeBundle() {
      const appJs = resolve(__dirname, '../dist/app.js')
      const spaHtml = resolve(__dirname, '../spa.html')
      if (!existsSync(appJs) || !existsSync(spaHtml)) return
      const hash = createHash('md5').update(readFileSync(appJs)).digest('hex').slice(0, 10)
      const html = readFileSync(spaHtml, 'utf8')
      const updated = html.replace(
        /(\/themes\/custom\/eroso_mobile\/dist\/app\.js)(\?v=[\w-]+)?/g,
        `$1?v=${hash}`,
      )
      if (updated !== html) writeFileSync(spaHtml, updated)
    },
  }
}

export default defineConfig({
  plugins: [
    vue(),
    spaHtmlCacheBust(),
    VitePWA({
      registerType: 'autoUpdate',
      includeAssets: ['favicon.ico', 'apple-touch-icon.png', 'masked-icon.svg'],
      manifest: {
        name: 'Eroso Stock Manager',
        short_name: 'Eroso',
        description: 'Application de gestion de stock pour Eroso',
        theme_color: '#2563eb',
        background_color: '#ffffff',
        display: 'standalone',
        orientation: 'portrait',
        scope: '/',
        start_url: '/',
        icons: [
          {
            src: 'pwa-192x192.png',
            sizes: '192x192',
            type: 'image/png'
          },
          {
            src: 'pwa-512x512.png',
            sizes: '512x512',
            type: 'image/png'
          },
          {
            src: 'pwa-512x512.png',
            sizes: '512x512',
            type: 'image/png',
            purpose: 'any maskable'
          }
        ]
      },
      workbox: {
        globPatterns: ['**/*.{js,css,html,ico,png,svg,woff,woff2}'],
        runtimeCaching: [
          {
            urlPattern: /^https:\/\/fonts\.googleapis\.com\/.*/i,
            handler: 'CacheFirst',
            options: {
              cacheName: 'google-fonts-cache',
              expiration: {
                maxEntries: 10,
                maxAgeSeconds: 60 * 60 * 24 * 365 // 1 year
              },
              cacheableResponse: {
                statuses: [0, 200]
              }
            }
          },
          {
            urlPattern: /^https:\/\/cdn\.jsdelivr\.net\/.*/i,
            handler: 'CacheFirst',
            options: {
              cacheName: 'jsdelivr-cache',
              expiration: {
                maxEntries: 10,
                maxAgeSeconds: 60 * 60 * 24 * 30 // 30 days
              },
              cacheableResponse: {
                statuses: [0, 200]
              }
            }
          },
          {
            urlPattern: /\/api\/.*/i,
            handler: 'NetworkFirst',
            options: {
              cacheName: 'api-cache',
              expiration: {
                maxEntries: 50,
                maxAgeSeconds: 60 * 5 // 5 minutes
              },
              cacheableResponse: {
                statuses: [0, 200]
              },
              networkTimeoutSeconds: 10
            }
          }
        ]
      },
      devOptions: {
        enabled: true
      }
    })
  ],
  build: {
    outDir: resolve(__dirname, '../dist'),
    emptyOutDir: true,
    rollupOptions: {
      input: resolve(__dirname, 'src/main.js'),
      output: {
        entryFileNames: 'app.js',
        assetFileNames: 'assets/[name].[ext]',
      }
    }
  }
})
