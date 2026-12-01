import { defineConfig } from "vite";
import { fileURLToPath } from "url";
import path from "path";
import preact from "@preact/preset-vite";

// mermaid 核心 chunk 里的第三方依赖
const MERMAID_SUPPORT_PACKAGES = [
  "marked",
  "dompurify",
  "roughjs",
  "lodash-es",
  "khroma",
  "dayjs",
  "es-toolkit",
  "dagre-d3-es",
  "stylis",
  "@iconify/utils",
  "@braintree/sanitize-url",
  "fastdom",
  "ts-dedent",
];

export default ({ mode }: { mode: string }) => {
  const isProduction = mode === "production";

  return defineConfig({
    root: "./src",
    base: isProduction ? "./" : "",
    plugins: [preact()],
    css: {
      preprocessorOptions: {
        stylus: {
          additionalData: ``,
        },
      },
    },
    define: {
      "process.env.NODE_ENV": JSON.stringify(isProduction ? "production" : "development"),
    },
    build: {
      manifest: isProduction,
      minify: isProduction,
      rollupOptions: {
        input: path.resolve(__dirname, "src/main.ts"),
        output: {
          entryFileNames: "[name].js",
          chunkFileNames: "[name].js",
          assetFileNames: "[name][extname]",
          manualChunks(id) {
            if (!id.includes("node_modules")) return;
            if (id.includes("/node_modules/@mermaid-js/parser/")) {
              return "vendor-mermaid-parser";
            }
            if (id.includes("/node_modules/d3-")) return "vendor-d3";
            if (
              MERMAID_SUPPORT_PACKAGES.some((pkg) =>
                id.includes(`/node_modules/${pkg}/`),
              )
            ) {
              return "vendor-mermaid-support";
            }
          },
        },
        preserveEntrySignatures: "allow-extension",
      },
      // treeshake: false,
      outDir: fileURLToPath(new URL("./assets/dist", import.meta.url)),
      emptyOutDir: true,
    },
    server: {
      port: 5173,
      origin: "http://localhost:5173",
      proxy: {
        "^(?!/src/).+": {
          target: "http://localhost:8080",
          changeOrigin: true,
        },
      },
    },
  });
};
