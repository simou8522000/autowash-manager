import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";

// The dev server proxies /api to the WordPress REST base so the same code runs
// against mock data (default) or a live backend when VITE_API_BASE is set.
export default defineConfig({
  plugins: [react()],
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
