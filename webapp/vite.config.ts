import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";

// The dev server proxies /api to the WordPress REST base so the same code runs
// against mock data (default) or a live backend when VITE_API_BASE is set.
export default defineConfig({
  plugins: [react()],
  // Base is set so the plugin can serve built assets from webapp/dist/ under the
  // plugin URL; the wp-admin mount reads .vite/manifest.json to find the hashed
  // entry files. Kept relative-safe by resolving URLs in PHP from the manifest.
  base: "",
  build: {
    manifest: true,
  },
  server: {
    port: 5173,
    proxy: {
      "/wp-json": {
        target: process.env.VITE_WP_URL ?? "http://localhost:8080",
        changeOrigin: true,
      },
    },
  },
});
