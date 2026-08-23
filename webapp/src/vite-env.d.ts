/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_API_MODE?: "mock" | "rest";
  readonly VITE_API_BASE?: string;
  readonly VITE_WP_URL?: string;
}
interface ImportMeta {
  readonly env: ImportMetaEnv;
}
