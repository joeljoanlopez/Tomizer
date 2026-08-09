import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";
import tailwindcss from "@tailwindcss/vite";

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    // En desarrollo el backend corre aparte; sin este proxy las llamadas
    // saldrían al puerto de Vite y darían 404.
    proxy: {
      "/api": {
        target: process.env.VITE_API_TARGET || "http://localhost:8092",
        changeOrigin: true,
      },
    },
  },
  build: {
    outDir: "dist",
    sourcemap: false,
  },
});
